<?php

namespace App\Jobs;

use GuzzleHttp\Client;
use Illuminate\Bus\Queueable;
use Tobuli\Entities\Sidersales;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Queue\InteractsWithQueue;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use App\Services\Api\SidersalesTokenService;
use Tobuli\Services\Integrations\IntegrationReporter;

class SendDataSidersales implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 120;

    /** Margen antes del $timeout: al agotarse el job corta y deja las tramas
     *  restantes en la tabla (solo se borran al enviarse OK), asi no muere a
     *  medias por SIGKILL del worker ni se reintenta el lote completo. */
    const DEADLINE_MARGIN = 20;

    const RETRY_4XX = [401, 403, 408, 429];

    protected $minId;
    protected $maxId;
    protected $url;
    protected $service;
    protected $plates;
    protected $userId;

    public function __construct(int $minId, int $maxId, string $url, array $service, array $plates, ?int $userId = null)
    {
        $this->minId   = $minId;
        $this->maxId   = $maxId;
        $this->url     = $url;
        $this->service = $service;
        $this->plates  = $plates;
        $this->userId  = $userId;
        $this->onQueue('web-services-sidersales');
    }

    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('sidersales', $this->userId, ! empty($this->service['logs'])))
            ->failed(null, null, 'Job fallido definitivamente: ' . $exception->getMessage(), 0)
            ->flush();
    }

    public function handle()
    {
        $r = new IntegrationReporter('sidersales', $this->userId, ! empty($this->service['logs']));

        try {
            $accessToken = app(SidersalesTokenService::class)->getToken($this->userId, $this->service);
        } catch (\RuntimeException $e) {
            $r->failed(null, null, 'Sin access_token: ' . $e->getMessage(), 0)->flush();
            return;
        }

        // Rango de ids (no offset): resiste los borrados de los jobs en paralelo
        // y usa la PK en vez de escanear millones de filas.
        $tramas = Sidersales::whereBetween('id', [$this->minId, $this->maxId])
            ->whereIn('placa', $this->plates)
            ->with('device')
            ->get();

        // Un solo cliente para todo el lote (antes se instanciaba uno por trama).
        // Sin timeout explicito Guzzle usa 0 = infinito: si Gerdau deja el socket
        // colgado el worker se bloquea para siempre y no lo saca ni queue:restart.
        // IPv4 forzado: los receptores autorizan por IP y solo tienen registrada la IPv4
        // del servidor; por IPv6 responden 403 o cortan la conexion.
        $client = new Client([
            'verify'           => false,
            'connect_timeout'  => 10,
            'timeout'          => 30,
            'force_ip_resolve' => 'v4',
        ]);

        $deadline = microtime(true) + ($this->timeout - self::DEADLINE_MARGIN);
        $enviadas = [];

        try {
            foreach ($tramas as $trama) {
                if (microtime(true) >= $deadline) {
                    break; // el resto queda para el siguiente dispatch
                }

                $payload = [
                    'placa'            => $trama->placa,
                    'latitud'          => (string) $trama->latitud,
                    'longitud'         => (string) $trama->longitud,
                    'velocidadKPH'     => (string) $trama->velocidadKPH,
                    'fechaHoraGPS'     => $trama->fechaHoraGPS,
                    'rucTransportista' => $trama->rucTransportista,
                    'ProveedorGPS'     => 'TALENTUS TECHNOLOGY SAC',
                ];

                $enviadas[] = $payload;

                if (! $this->enviarTrama($client, $trama, $payload, $accessToken, $r)) {
                    break; // sin conexión
                }
            }
        } finally {
            $r->request($enviadas)->flush();
        }
    }

    /** @return bool false si no hay conexión (cortar la corrida). */
    protected function enviarTrama(Client $client, Sidersales $trama, array $payload, string $accessToken, IntegrationReporter $r): bool
    {
        $deviceId = optional($trama->device)->id;

        try {
            $response = $client->request('POST', $this->url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $accessToken,
                    'Content-Type'  => 'application/json',
                ],
                'json' => $payload,
            ]);

            $status = $response->getStatusCode();
            $r->response($status, (string) $response->getBody());

            if ($status === 200 || $status === 201) {
                $trama->delete();
                $r->sent($deviceId, $trama->placa);
            } else {
                $r->failed($deviceId, $trama->placa, 'Respuesta inesperada de Sidersales: HTTP ' . $status);
            }

            return true;
        } catch (RequestException $e) {
            if (! $e->hasResponse()) {
                $r->failed($deviceId, $trama->placa, 'Sin respuesta de Sidersales: ' . $e->getMessage());
                return false;
            }

            $code = $e->getResponse()->getStatusCode();
            $body = (string) $e->getResponse()->getBody();
            $r->response($code, $body);

            if ($code === 401) {
                // Token vencido o revocado: se descarta para que el próximo job pida uno nuevo
                Cache::forget(SidersalesTokenService::cacheKey((int) $this->userId));
                $r->failed($deviceId, $trama->placa, 'Sidersales HTTP 401: token rechazado, se renovará');
                return false;
            }

            if ($code >= 400 && $code < 500 && ! in_array($code, self::RETRY_4XX, true)) {
                $trama->delete();
                $r->discarded($deviceId, $trama->placa, 'Sidersales HTTP ' . $code . ': ' . mb_substr($body, 0, 150));
            } else {
                $r->failed($deviceId, $trama->placa, 'Sidersales HTTP ' . $code);
            }

            return true;
        } catch (TransferException $e) {
            $r->failed($deviceId, $trama->placa, 'Sin respuesta de Sidersales: ' . $e->getMessage());
            return false;
        }
    }
}
