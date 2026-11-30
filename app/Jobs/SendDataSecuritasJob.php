<?php

namespace App\Jobs;

use Tobuli\Services\Integrations\IntegrationReporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Tobuli\Entities\Securitas;
use Tobuli\Services\Securitas\SecuritasClient;
use Tobuli\Services\Securitas\SecuritasTransportException;

/**
 * Envia a Securitas GlobalAVL un rango de filas de la cola `securitas` en una
 * sola peticion (hasta 300 eventos).
 *
 *   200          -> se borran las filas en el acto (GlobalAVL no deduplica).
 *   401 / 403    -> credenciales: se conservan las filas, error en log.
 *   500 / otro   -> se conservan las filas y el job se reintenta.
 *   Sin respuesta (red, timeout) -> igual que 500.
 *
 * En el ultimo intento, si el lote sigue devolviendo error, se parte en mitades
 * para aislar los eventos que GlobalAVL rechaza: solo se descartan si en esta
 * misma ejecucion otra parte del lote fue aceptada (si nada pasa, el servicio
 * esta caido y no se borra nada).
 */
class SendDataSecuritasJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 170;
    public $failOnTimeout = true;
    public $backoff = 30;

    /** Tope de peticiones durante el aislamiento (rate limit y timeout del job). */
    private const MAX_ISOLATION_REQUESTS = 40;

    protected int $fromId;
    protected int $toId;
    protected array $service;
    protected array $deviceIds;
    protected ?int $userId;

    private SecuritasClient $client;
    private bool $sawSuccess = false;
    private int $isolationRequests = 0;
    /** @var Securitas[] */
    private array $suspects = [];
    private array $accepted = [];

    /** @var IntegrationReporter */
    private $reporter;

    public function __construct(int $fromId, int $toId, array $service, array $deviceIds, ?int $userId = null)
    {
        $this->fromId    = $fromId;
        $this->toId      = $toId;
        $this->service   = $service;
        $this->deviceIds = $deviceIds;
        $this->userId    = $userId;
        $this->onQueue(DispatchSecuritasJobs::QUEUE_NAME);
    }

    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('securitas', $this->userId, ! empty($this->service['logs'])))
            ->failed(null, null, 'Job fallido definitivamente: ' . $exception->getMessage(), 0)
            ->flush();
    }

    public function handle()
    {
        $rows = Securitas::whereIn('device_id', $this->deviceIds)
            ->whereBetween('id', [$this->fromId, $this->toId])
            ->orderBy('event_time')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $this->client = new SecuritasClient($this->service['url'], $this->service['api_key']);
        $this->reporter = (new IntegrationReporter('securitas', $this->userId, ! empty($this->service['logs'])))
            ->request($rows->map(fn (Securitas $row) => $row->event())->all());

        try {
            $status = $this->post($rows);
        } catch (SecuritasTransportException $e) {
            $this->fallaFilas($rows, 'Sin respuesta de GlobalAVL: ' . $e->getMessage());
            $this->reporter->flush();
            throw $e;
        }

        if ($status === 200) {
            $this->reporter->flush();
            return;
        }

        if (in_array($status, [401, 403], true)) {
            $this->fallaFilas($rows, "GlobalAVL rechazó la API key (HTTP {$status})");
            $this->reporter->flush();
            return;
        }

        if ($this->attempts() < $this->tries) {
            $this->fallaFilas($rows, "GlobalAVL respondió HTTP {$status}; se reintentará");
            $this->reporter->flush();
            throw new \RuntimeException("GlobalAVL respondio {$status}; se reintentara el lote.");
        }

        // Último intento: aislar los eventos rechazados.
        try {
            $this->isolate($rows);
        } catch (\Throwable $e) {
            $this->fallaFilas($rows->filter(fn ($row) => ! isset($this->accepted[$row->id])), $e->getMessage());
            $this->reporter->flush();
            throw $e;
        }

        if (! $this->sawSuccess) {
            $this->fallaFilas($rows, "GlobalAVL sigue respondiendo {$status}; se conservan las filas");
            $this->reporter->flush();
            throw new \RuntimeException("GlobalAVL sigue respondiendo {$status} y no acepto ninguna parte del lote; se conservan las filas.");
        }

        foreach ($this->suspects as $row) {
            $row->delete();
            $this->reporter->discarded($row->device_id, $row->event()['device'] ?? null, 'Evento rechazado por GlobalAVL');
        }

        $this->reporter->flush();
    }

    private function fallaFilas($rows, string $motivo): void
    {
        foreach ($rows as $row) {
            $this->reporter->failed($row->device_id, $row->event()['device'] ?? null, $motivo);
        }
    }

    /**
     * POST de las filas. 200 -> se borran en el acto. Devuelve el codigo HTTP.
     *
     * @throws SecuritasTransportException
     */
    private function post(Collection $rows): int
    {
        $status = $this->client->send($rows->map(fn (Securitas $row) => $row->event())->all());

        $this->reporter->response($status, $this->client->lastResponse());

        if ($status === 200) {
            Securitas::whereIn('id', $rows->pluck('id')->all())->delete();
            $this->sawSuccess = true;

            foreach ($rows as $row) {
                $this->accepted[$row->id] = true;
                $this->reporter->sent($row->device_id, $row->event()['device'] ?? null);
            }
        }

        return $status;
    }

    /**
     * Biseccion: envia mitades; un evento suelto que falla queda como sospechoso.
     * Si aun no hubo ningun exito y se pasa el tope de peticiones, se aborta
     * (lo mas probable es que GlobalAVL este caido).
     */
    private function isolate(Collection $rows): void
    {
        if ($rows->count() === 1) {
            $this->suspects[] = $rows->first();
            return;
        }

        $half  = intdiv($rows->count(), 2);
        $parts = [$rows->slice(0, $half)->values(), $rows->slice($half)->values()];

        foreach ($parts as $part) {
            if (++$this->isolationRequests > self::MAX_ISOLATION_REQUESTS) {
                throw new \RuntimeException('Tope de peticiones de aislamiento alcanzado; se conservan las filas pendientes.');
            }

            $status = $this->post($part);

            if (in_array($status, [401, 403, 408, 429], true)) {
                throw new \RuntimeException("GlobalAVL respondió {$status} durante el aislamiento; se conservan las filas");
            }

            if ($status !== 200) {
                $this->isolate($part);
            }
        }
    }
}
