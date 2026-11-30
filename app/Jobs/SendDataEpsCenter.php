<?php

namespace App\Jobs;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Tobuli\Entities\EpsCenter;
use Tobuli\Services\Integrations\IntegrationReporter;

class SendDataEpsCenter implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** 4xx que se reintentan (429 se trata aparte). */
    const RETRY_4XX = [401, 403, 408];

    public $tries   = 3;
    public $timeout = 120;

    protected $offset;
    protected $batchSize;
    protected $url;
    protected $service;
    protected $imeis;
    protected $userId;

    public function __construct(int $offset, int $batchSize, string $url, array $service = [], array $imeis = [], ?int $userId = null)
    {
        $this->offset    = $offset;
        $this->batchSize = $batchSize;
        $this->url       = $url;
        $this->service   = $service;
        $this->imeis     = $imeis;
        $this->userId    = $userId;
        $this->onQueue('web-services-epscenter');
    }

    public function handle()
    {
        $registros = EpsCenter::whereNotNull('id_transporte')
            ->offset($this->offset)
            ->limit($this->batchSize)
            ->get();

        $r = new IntegrationReporter('epscenter', $this->userId, ! empty($this->service['logs']));

        // IPv4 forzado (autorizan por IP) y timeouts explícitos.
        $client = new Client(['verify' => false, 'connect_timeout' => 10, 'timeout' => 20, 'force_ip_resolve' => 'v4']);

        $enviados = [];
        $deadline = microtime(true) + ($this->timeout - 25);
        $reintentar = false;

        try {
            foreach ($registros as $registro) {
                if (microtime(true) >= $deadline) {
                    break; // el resto queda para la siguiente corrida
                }

                $params = [
                    'id_empresa'    => $registro->id_empresa,
                    'id_transporte' => $registro->id_transporte,
                    'telefono'      => $registro->telefono,
                    'latitud'       => $registro->latitud,
                    'longitud'      => $registro->longitud,
                    'fecha'         => $registro->fecha,
                    'hora'          => $registro->hora,
                    'velocidad'     => $registro->velocidad,
                    'bateria'       => $registro->bateria,
                    'mensaje'       => $registro->mensaje,
                ];

                $enviados[] = $params;
                $resultado = $this->enviarRegistro($client, $registro, $params, $r);

                if ($resultado === 'rate_limit') {
                    $reintentar = true;
                    break;
                }

                if ($resultado === 'sin_conexion') {
                    break;
                }
            }
        } finally {
            $r->request($enviados)->flush();
        }

        if ($reintentar) {
            $this->release(60);
        }
    }

    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('epscenter', $this->userId, ! empty($this->service['logs'])))
            ->failed(null, null, 'Job fallido definitivamente: ' . $exception->getMessage(), 0)
            ->flush();
    }

    /** @return string ok | rate_limit | sin_conexion */
    protected function enviarRegistro(Client $client, EpsCenter $registro, array $params, IntegrationReporter $r): string
    {
        $placa = (string) $registro->id_transporte;

        try {
            $response = $client->request('POST', $this->url, [
                'query'   => $params,
                'body'    => '',  // la API exige body (aunque vacío) en POST
                'headers' => ['Accept' => 'application/json'],
            ]);

            $status = $response->getStatusCode();
            $r->response($status, (string) $response->getBody());

            if ($status === 200 || $status === 201) {
                $registro->delete();
                $r->sent($registro->device_id, $placa);
            } else {
                $r->failed($registro->device_id, $placa, 'Respuesta inesperada de EPS Center: HTTP ' . $status);
            }

            return 'ok';
        } catch (RequestException $e) {
            if (! $e->hasResponse()) {
                $r->failed($registro->device_id, $placa, 'Sin respuesta de EPS Center: ' . $e->getMessage());
                return 'sin_conexion';
            }

            $code = $e->getResponse()->getStatusCode();
            $body = (string) $e->getResponse()->getBody();
            $r->response($code, $body);

            if ($code === 429) {
                $r->failed($registro->device_id, $placa, 'EPS Center: límite de peticiones (429)');
                return 'rate_limit';
            }

            if ($code >= 400 && $code < 500 && ! in_array($code, self::RETRY_4XX, true)) {
                $registro->delete();
                $r->discarded($registro->device_id, $placa, 'EPS Center HTTP ' . $code . ': ' . mb_substr($body, 0, 150));
            } else {
                $r->failed($registro->device_id, $placa, 'EPS Center HTTP ' . $code);
            }

            return 'ok';
        } catch (TransferException $e) {
            $r->failed($registro->device_id, $placa, 'Sin respuesta de EPS Center: ' . $e->getMessage());
            return 'sin_conexion';
        }
    }
}
