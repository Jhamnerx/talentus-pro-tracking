<?php

namespace App\Jobs;

use Tobuli\Services\Integrations\IntegrationReporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Tobuli\Entities\Unigis;
use Tobuli\Services\Unigis\UnigisSoapClient;
use Tobuli\Services\Unigis\UnigisTransportException;

/**
 * Envia a UNIGIS un rango de filas de la cola `unigis`, una llamada SOAP por fila.
 *
 * Retorno de UNIGIS:
 *   > 0  aceptado                        -> se borra la fila
 *   = 0  vehiculo deshabilitado en UNIGIS -> se borra la fila, aviso en log
 *   < 0  rechazado (protocolo / codigo)  -> se borra la fila, error en log con el XML
 * Fallo de transporte (red, timeout, SoapFault) -> se conservan las filas restantes
 * y el job se relanza para que la cola reintente.
 */
class SendDataUnigisJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 170;
    public $failOnTimeout = true;
    public $backoff = 30;

    protected int $fromId;
    protected int $toId;
    protected array $service;
    protected array $deviceIds;
    protected ?int $userId;

    public function __construct(int $fromId, int $toId, array $service, array $deviceIds, ?int $userId = null)
    {
        $this->fromId    = $fromId;
        $this->toId      = $toId;
        $this->service   = $service;
        $this->deviceIds = $deviceIds;
        $this->userId    = $userId;
        $this->onQueue(DispatchUnigisJobs::QUEUE_NAME);
    }

    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('unigis', $this->userId, ! empty($this->service['logs'])))
            ->failed(null, null, 'Job fallido definitivamente: ' . $exception->getMessage(), 0)
            ->flush();
    }

    public function handle()
    {
        $rows = Unigis::whereIn('device_id', $this->deviceIds)
            ->whereBetween('id', [$this->fromId, $this->toId])
            ->orderBy('fecha_hora_evento')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $client = new UnigisSoapClient(
            $this->service['url'],
            $this->service['user'],
            $this->service['password']
        );

        $r = new IntegrationReporter('unigis', $this->userId, ! empty($this->service['logs']));
        $enviados = [];
        $deadline = microtime(true) + ($this->timeout - 25);

        try {
            foreach ($rows as $row) {
                if (microtime(true) >= $deadline) {
                    break; // el resto queda para la siguiente corrida
                }

                $payload = [
                    'dominio'              => $row->dominio,
                    'codigo'               => $row->codigo,
                    'latitud'              => $row->latitud,
                    'longitud'             => $row->longitud,
                    'altitud'              => $row->altitud,
                    'velocidad'            => $row->velocidad,
                    'fecha_hora_evento'    => $row->fecha_hora_evento,
                    'fecha_hora_recepcion' => $row->fecha_hora_recepcion,
                ];

                $enviados[] = $payload;

                try {
                    $result = $client->loginYInsertarEvento($payload);
                } catch (UnigisTransportException $e) {
                    // La posición no llegó: se conservan esta fila y las siguientes.
                    $r->failed($row->device_id, $row->dominio, 'Fallo de transporte con UNIGIS: ' . $e->getMessage());
                    $r->response(null, $client->lastResponse());
                    throw $e;
                }

                $r->response(null, $client->lastResponse());

                if ($result > 0) {
                    $r->sent($row->device_id, $row->dominio);
                } elseif ($result === 0) {
                    $r->discarded($row->device_id, $row->dominio, 'Vehículo deshabilitado en UNIGIS');
                } else {
                    $r->discarded($row->device_id, $row->dominio, 'Rechazada por UNIGIS (código ' . $result . ')');
                }

                // En los tres casos UNIGIS ya respondió: la fila sale de la cola.
                $row->delete();
            }
        } finally {
            $r->request($enviados)->flush();
        }
    }
}
