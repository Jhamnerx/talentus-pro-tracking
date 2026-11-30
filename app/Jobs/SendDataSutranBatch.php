<?php

namespace App\Jobs;

use DateTime;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Tobuli\Entities\Sutran;
use Tobuli\Services\Integrations\IntegrationReporter;

class SendDataSutranBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    const URL = 'https://ws03.sutran.gob.pe/api/v1.0/transmisiones';

    protected $offset;
    protected $batchSize;
    protected $service;
    protected $plates;
    protected $userId;

    /** id de fila => device_id, para reportar por vehículo. */
    protected $devices = [];

    public $tries = 3;
    public $timeout = 120;

    public function __construct($minId, $maxId, $service, $plates, $userId = null)
    {
        $this->offset = $minId;   // reusa $offset para almacenar minId (sin romper serialización)
        $this->batchSize = $maxId; // reusa $batchSize para almacenar maxId
        $this->service = $service;
        $this->plates = $plates;
        $this->userId = $userId;
        $this->onQueue('web-services-sutran');
    }

    public function handle()
    {
        $positions = Sutran::whereBetween('id', [$this->offset, $this->batchSize])
            ->whereIn('plate', $this->plates)
            ->with('device')
            ->get();

        $tramas = [];
        $locales = new IntegrationReporter('mtc', $this->userId, ! empty($this->service['logs']));

        foreach ($positions as $position) {
            $deviceId = optional($position->device)->id;

            if ($position->direction > 360) {
                $locales->discarded($deviceId, $position->plate, 'Rumbo inválido (' . $position->direction . '), no se envía');
                $position->delete();
                continue;
            }

            $estado = $position['speed'] == 0 ? 'PA' : ($position['speed'] > 5 ? 'ER' : 'PA');
            $date = new DateTime();
            $date->setTimestamp(strtotime($position['time_device']));
            $date->setTimezone(new DateTimeZone('America/Lima')); // GMT-5

            $this->devices[$position->id] = $deviceId;

            $tramas[] = [
                'id'          => $position->id,
                'plate'       => trim(str_replace('-', '', $position->plate)),
                'geo'         => [$position->latitud, $position->longitud],
                'direction'   => intval($position->direction ?? 0),
                'event'       => $estado,
                'speed'       => intval($position->speed),
                'time_device' => $date->format('Y-m-d H:i:s'),
                'imei'        => intval(optional($position->device)->imei),
            ];
        }

        $locales->flush();

        $token = $this->service['token'] ?? null;

        if (empty($token) && $tramas) {
            (new IntegrationReporter('mtc', $this->userId, ! empty($this->service['logs'])))
                ->failed(null, null, 'Usuario sin token SUTRAN configurado, envío omitido', 0)
                ->flush();
            return;
        }

        // Máximo 150 tramas por petición según la documentación
        foreach (array_chunk($tramas, 150) as $grupo) {
            $this->enviarTramas($grupo, $token);
        }
    }

    public function enviarTramas(array $tramas, $token): void
    {
        $r = (new IntegrationReporter('mtc', $this->userId, ! empty($this->service['logs'])))->request($tramas);

        try {
            // Timeouts explícitos (sin ellos Guzzle espera para siempre) e IPv4
            // forzado: SUTRAN solo tiene autorizada la IPv4 del servidor.
            $client = new Client([
                'verify'           => false,
                'connect_timeout'  => 10,
                'timeout'          => 30,
                'force_ip_resolve' => 'v4',
            ]);

            $response = $client->request('POST', self::URL, [
                'headers' => [
                    'access-token' => $token,
                    'Content-Type' => 'application/json',
                ],
                'json' => $tramas,
            ]);

            $body = (string) $response->getBody();
            $r->response($response->getStatusCode(), $body);

            $this->actionAfterSend($tramas, json_decode($body, true), $r);
        } catch (RequestException $e) {
            if ($e->hasResponse()) {
                $code = $e->getResponse()->getStatusCode();
                $body = (string) $e->getResponse()->getBody();
                $r->response($code, $body);

                // 4xx de contenido: SUTRAN no aceptó el lote y reenviarlo daría lo mismo
                if ($code >= 400 && $code < 500 && ! in_array($code, [401, 403, 408, 429], true)) {
                    foreach ($tramas as $trama) {
                        $r->discarded($this->devices[$trama['id']] ?? null, $trama['plate'], 'SUTRAN HTTP ' . $code . ': ' . mb_substr($body, 0, 150));
                    }
                    Sutran::destroy(array_column($tramas, 'id'));
                } else {
                    $this->fallaLote($r, $tramas, 'SUTRAN respondió HTTP ' . $code);
                }
            } else {
                $this->fallaLote($r, $tramas, 'Sin respuesta de SUTRAN: ' . $e->getMessage());
            }
        } catch (TransferException $e) {
            $this->fallaLote($r, $tramas, 'Sin respuesta de SUTRAN: ' . $e->getMessage());
        }

        $r->flush();
    }

    /**
     * status 200: las aceptadas y las rechazadas (error_plates, "F:<índice>") salen
     * de la tabla; las rechazadas se cuentan como descarte. Cualquier otro status
     * o respuesta ilegible: no se borra nada (se reintenta en el siguiente ciclo).
     */
    public function actionAfterSend(array $tramas, $response, IntegrationReporter $r): void
    {
        if (! is_array($response) || ! isset($response['status'])) {
            $this->fallaLote($r, $tramas, 'Respuesta no válida de SUTRAN');
            return;
        }

        if ((int) $response['status'] !== 200) {
            $this->fallaLote($r, $tramas, 'SUTRAN status ' . $response['status']);
            return;
        }

        $rechazadas = [];

        foreach ((array) ($response['error_plates'] ?? []) as $error) {
            $mensaje = (string) ($error['message'] ?? json_encode($error));

            if (preg_match('/F:(\d+)/', $mensaje, $m)) {
                $rechazadas[(int) $m[1]] = $mensaje;
            }
        }

        $ids = [];

        foreach ($tramas as $index => $trama) {
            $ids[] = $trama['id'];
            $deviceId = $this->devices[$trama['id']] ?? null;

            if (isset($rechazadas[$index])) {
                $r->discarded($deviceId, $trama['plate'], $rechazadas[$index]);
            } else {
                $r->sent($deviceId, $trama['plate']);
            }
        }

        Sutran::destroy($ids);
    }

    private function fallaLote(IntegrationReporter $r, array $tramas, string $motivo): void
    {
        foreach ($tramas as $trama) {
            $r->failed($this->devices[$trama['id']] ?? null, $trama['plate'], $motivo);
        }
    }
}
