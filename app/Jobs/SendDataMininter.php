<?php

namespace App\Jobs;

use DateTime;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Tobuli\Entities\Mininter;
use Tobuli\Services\Integrations\IntegrationReporter;

class SendDataMininter implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Códigos 4xx que NO son culpa de la trama: se conserva y se reintenta. */
    const RETRY_4XX = [401, 403, 408, 429];

    protected $offset;
    protected $batchSize;
    protected $url_mininter;
    protected $service;
    protected $userId;

    public function __construct($offset, $batchSize, $url_mininter, $service, $userId = null)
    {
        $this->offset = $offset;
        $this->batchSize = $batchSize;
        $this->url_mininter = $url_mininter;
        $this->service = $service;
        $this->userId = $userId;
        $this->onQueue('web-services-mininter');
    }

    public function handle()
    {
        $tramas = Mininter::orderBy('id')
            ->offset($this->offset)
            ->limit($this->batchSize)
            ->whereNull('status')
            ->with('device', 'device.users')
            ->get();

        $payloads = [];
        $devices = [];

        foreach ($tramas as $trama) {
            $idMunicipalidad = $trama->idMunicipalidad;
            $ubigeo          = $trama->ubigeo;

            if ($idMunicipalidad == '' || $ubigeo == '') {
                $user = optional($trama->device)->users
                    ? $trama->device->users->where('is_municipalidad', true)->first()
                    : null;

                if ($user && $user->is_municipalidad) {
                    if ($idMunicipalidad == '') $idMunicipalidad = $user->token_muni;
                    if ($ubigeo == '')          $ubigeo          = $user->ubigeo_muni;
                }
            }

            $datetime = new DateTime('@' . $trama['timestamp']);
            $datetime->setTimezone(new DateTimeZone('America/Lima'));

            $devices[$trama->id] = optional($trama->device)->id;

            $payloads[$trama->id] = [
                'id'              => $trama->id,
                'alarma'          => $trama->alarma,
                'altitud'         => $trama->altitud,
                'angulo'          => $trama->angulo,
                'distancia'       => doubleval($trama->other['distance'] ?? 0),
                'fechaHora'       => $datetime->format('d/m/Y H:i:s'),
                'horasMotor'      => $trama->horasMotor,
                'idMunicipalidad' => $idMunicipalidad,
                'ignition'        => $trama->ignition,
                'imei'            => $trama->imei,
                'latitud'         => $trama->latitud,
                'longitud'        => $trama->longitud,
                'motion'          => $trama->motion,
                'placa'           => $trama->placa,
                'totalDistancia'  => $trama->totalDistancia,
                'totalHorasMotor' => $trama->totalHorasMotor,
                'ubigeo'          => $ubigeo,
                'valid'           => $trama->valid,
                'velocidad'       => $trama->velocidad,
            ];
        }

        if (empty($payloads)) {
            return;
        }

        $this->enviarTramasConcurrente($payloads, $devices, $this->url_mininter);
    }

    public function enviarTramasConcurrente(array $payloads, array $devices, string $ip)
    {
        // IPv4 forzado: el receptor autoriza por IP y solo tiene registrada la IPv4.
        $client = new Client(['verify' => false, 'timeout' => 15, 'connect_timeout' => 5, 'force_ip_resolve' => 'v4']);

        $r = (new IntegrationReporter('mininter', $this->userId, ! empty($this->service['logs'])))->request($payloads);

        $borrar = [];

        $requests = function () use ($payloads, $ip, $client) {
            foreach ($payloads as $id => $json) {
                yield $id => function () use ($client, $ip, $json) {
                    return $client->requestAsync('POST', $ip, [
                        'headers' => ['Content-Type' => 'application/json'],
                        'body'    => json_encode($json),
                    ]);
                };
            }
        };

        $pool = new Pool($client, $requests(), [
            'concurrency' => 20,
            'fulfilled'   => function ($response, $id) use ($payloads, $devices, $r, &$borrar) {
                $code = $response->getStatusCode();
                $borrar[] = $id;

                $r->response($code);

                if ($code == 201) {
                    $r->sent($devices[$id] ?? null, $payloads[$id]['placa']);
                } else {
                    // 2xx que no es 201: el ente respondió pero no registró la trama.
                    $r->response($code, (string) $response->getBody());
                    $r->discarded($devices[$id] ?? null, $payloads[$id]['placa'], 'Mininter respondió HTTP ' . $code . ' (no registrada)');
                }
            },
            'rejected' => function ($reason, $id) use ($payloads, $devices, $r, &$borrar) {
                $placa = $payloads[$id]['placa'];
                $device = $devices[$id] ?? null;

                if ($reason instanceof RequestException && $reason->hasResponse()) {
                    $code = $reason->getResponse()->getStatusCode();
                    $body = (string) $reason->getResponse()->getBody();
                    $r->response($code, $body);

                    if ($code >= 400 && $code < 500 && ! in_array($code, self::RETRY_4XX, true)) {
                        $borrar[] = $id;
                        $r->discarded($device, $placa, 'Mininter HTTP ' . $code . ': ' . mb_substr($body, 0, 150));
                        return;
                    }

                    $r->failed($device, $placa, 'Mininter HTTP ' . $code);
                    return;
                }

                $r->failed($device, $placa, 'Sin respuesta de Mininter: ' . $reason->getMessage());
            },
        ]);

        $pool->promise()->wait();

        if (! empty($borrar)) {
            Mininter::whereIn('id', $borrar)->delete();
        }

        $r->flush();
    }
}
