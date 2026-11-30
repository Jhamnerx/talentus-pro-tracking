<?php

namespace App\Jobs;

use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Tobuli\Entities\Comsatel;
use Tobuli\Services\Integrations\IntegrationReporter;

/**
 * Comsatel recibe trama a trama: el "lote" que se registra en `logs` es la
 * corrida completa del job (hasta $batchSize tramas).
 */
class SendDataComsatelJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    const RETRY_4XX = [401, 403, 408, 429];

    protected $offset;
    protected $batchSize;
    protected $plates;
    protected $service;
    protected $userId;

    public $tries = 3;
    public $timeout = 150;

    public function __construct($offset, $batchSize, $service, $plates, $userId = null)
    {
        $this->offset = $offset;
        $this->batchSize = $batchSize;
        $this->plates = $plates;
        $this->service = $service;
        $this->userId = $userId;

        $this->onQueue('web-services-comsatel');
    }

    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('consatel', $this->userId, ! empty($this->service['logs'])))
            ->failed(null, null, 'Job fallido definitivamente: ' . $exception->getMessage(), 0)
            ->flush();
    }

    public function handle()
    {
        $positions = Comsatel::offset($this->offset)
            ->limit($this->batchSize)
            ->whereIn('placa', $this->plates)
            ->with('device')
            ->orderBy('created_at')
            ->get();

        if ($positions->isEmpty()) {
            return;
        }

        $url = config('app.url_comsatel_prod');
        $r = new IntegrationReporter('consatel', $this->userId, ! empty($this->service['logs']));

        // IPv4 forzado (autorizan por IP) y timeouts explícitos.
        $client = new Client(['connect_timeout' => 10, 'timeout' => 20, 'force_ip_resolve' => 'v4']);

        $enviadas = [];
        $deadline = microtime(true) + ($this->timeout - 25);

        try {
            foreach ($positions as $position) {
                if (microtime(true) >= $deadline) {
                    break; // el resto queda para la siguiente corrida
                }

                $json = [
                    'posicionId'   => $position->id,
                    'vehiculoId'   => str_replace('-', '', $position->placa),
                    'velocidad'    => intval($position->velocidad),
                    'satelites'    => intval($position->satelites),
                    'rumbo'        => intval($position->rumbo),
                    'latitud'      => doubleval($position->latitud),
                    'longitud'     => doubleval($position->longitud),
                    'altitud'      => floatval($position->altitud),
                    'gpsDateTime'  => Carbon::createFromTimestamp($position->timestamp)->format('YmdHis'),
                    'sendDateTime' => gmdate('YmdHis'),
                    'evento'       => intval($position->evento),
                    'ignition'     => intval($position->ignition),
                    'odometro'     => intval($position->odometro),
                    'horometro'    => intval($position->horometro),
                    'nivelBateria' => intval($position->batery_level),
                    'valido'       => intval($position->valid),
                    'fuente'       => $position->fuente,
                ];

                $enviadas[] = $json;

                $seguir = $this->enviar($client, $url, $position, $json, $r);

                if (! $seguir) {
                    break; // sin conexión: el resto queda para la siguiente corrida
                }
            }
        } finally {
            $r->request($enviadas)->flush();
        }
    }

    /** @return bool false si no hay conexión con Comsatel (cortar la corrida). */
    protected function enviar(Client $client, string $url, Comsatel $position, array $json, IntegrationReporter $r): bool
    {
        $deviceId = optional($position->device)->id;
        $placa = $json['vehiculoId'];

        try {
            $response = $client->post($url, [
                'headers' => [
                    'Content-Type'  => 'application/json;charset=utf-8',
                    'Authorization' => 'Basic ' . base64_encode($this->service['user'] . ':' . $this->service['pass']),
                    'Aplicacion'    => 'SERVICIO_RECOLECTOR',
                ],
                'body' => json_encode([$json], JSON_PRESERVE_ZERO_FRACTION),
            ]);

            $raw = (string) $response->getBody();
            $body = json_decode($raw, true);
            $r->response($response->getStatusCode(), $raw);

            $codigo = is_array($body) ? (int) ($body['statusCode'] ?? 0) : 0;
            $mensaje = is_array($body) ? (string) ($body['mensaje'] ?? '') : '';

            if ($codigo === 200) {
                $position->delete();
                $r->sent($deviceId, $placa);
            } elseif ($codigo === 400) {
                $position->delete();
                $r->discarded($deviceId, $placa, 'Comsatel 400: ' . $mensaje);
            } else {
                $r->failed($deviceId, $placa, 'Comsatel statusCode ' . ($codigo ?: '?') . ': ' . $mensaje);
            }

            return true;
        } catch (RequestException $e) {
            if (! $e->hasResponse()) {
                $r->failed($deviceId, $placa, 'Sin respuesta de Comsatel: ' . $e->getMessage());
                return false;
            }

            $code = $e->getResponse()->getStatusCode();
            $body = (string) $e->getResponse()->getBody();
            $r->response($code, $body);

            if ($code >= 400 && $code < 500 && ! in_array($code, self::RETRY_4XX, true)) {
                $position->delete();
                $r->discarded($deviceId, $placa, 'Comsatel HTTP ' . $code . ': ' . mb_substr($body, 0, 150));
            } else {
                $r->failed($deviceId, $placa, 'Comsatel HTTP ' . $code);
            }

            return true;
        } catch (TransferException $e) {
            $r->failed($deviceId, $placa, 'Sin respuesta de Comsatel: ' . $e->getMessage());
            return false;
        }
    }
}
