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
use Illuminate\Support\Arr;
use Tobuli\Entities\WiseTrack;
use Tobuli\Services\Integrations\IntegrationReporter;

class SendDataWisetrackJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Estados de la doc Buenaventura (pág. 12). */
    const ACEPTADOS = [1, 5];          // exitosa, duplicado (ya la tenían)
    const DESCARTADOS = [2, 4];        // error de conversión, móvil no existe

    protected $offset;
    protected $batchSize;
    protected $service;
    protected $plates;
    protected $userId;

    /** id de fila => device_id */
    protected $devices = [];

    public $tries = 3;
    public $timeout = 300;
    public $failOnTimeout = true;

    public function __construct($minId, $maxId, $service, $plates, $userId = null)
    {
        $this->offset = $minId;    // reusa $offset para minId (serialización compatible)
        $this->batchSize = $maxId; // reusa $batchSize para maxId
        $this->service = $service;
        $this->plates = $plates;
        $this->userId = $userId;
        $this->onQueue('web-services-wisetrack');
    }

    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('wisetrack', $this->userId, ! empty($this->service['logs'])))
            ->failed(null, null, 'Job fallido definitivamente: ' . $exception->getMessage(), 0)
            ->flush();
    }

    public function handle()
    {
        $positions = WiseTrack::whereBetween('id', [$this->offset, $this->batchSize])
            ->whereIn('patente', $this->plates)
            ->with('device')
            ->orderBy('id')
            ->get();

        $tramas = [];

        foreach ($positions as $position) {
            $device = $position->device;
            $this->devices[$position->id] = optional($device)->id;

            $tramas[] = [
                'id'              => $position->id,
                'patente'         => trim($position->patente),
                'fecha_hora'      => $position->fecha_hora, // ya está en UTC en la BD
                'latitud'         => str_replace('.', ',', $position->latitud),
                'longitud'        => str_replace('.', ',', $position->longitud),
                'direccion'       => strval(intval($position->direccion) % 360), // entero 0-359 (doc)
                'velocidad'       => strval($position->velocidad),
                'estado_registro' => $position->estado_registro ? '1' : '0',
                'estado_ignicion' => $position->estado_ignicion ? '1' : '0',
                'numero_evento'   => strval($position->numero_evento),
                'odometro'        => str_replace('.', ',', $position->odometro),
                'transportista'   => $device ? $device->object_owner : 'Desconocido',
            ];
        }

        // Máximo 300 posiciones por envío
        foreach (array_chunk($tramas, 300) as $grupo) {
            $this->enviarTramas($grupo);
        }
    }

    public function enviarTramas(array $tramas): void
    {
        $r = (new IntegrationReporter('wisetrack', $this->userId, ! empty($this->service['logs'])))->request($tramas);

        try {
            $this->enviarGrupo($r, $tramas);
        } finally {
            $r->flush();
        }
    }

    private function enviarGrupo(IntegrationReporter $r, array $tramas): void
    {
        try {
            // IPv4 forzado (autorizan por IP) y timeouts explícitos.
            $client = new Client([
                'verify'           => false,
                'connect_timeout'  => 10,
                'timeout'          => 60,
                'force_ip_resolve' => 'v4',
            ]);

            $response = $client->request('POST', $this->service['url'], [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->service['token'],
                    'Content-Type'  => 'application/json',
                ],
                'body' => json_encode(['posicion' => $tramas], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);

            $body = (string) $response->getBody();
            $r->response($response->getStatusCode(), $body);

            $this->actionAfterSend($tramas, json_decode($body, true), $r);
        } catch (RequestException $e) {
            if ($e->hasResponse()) {
                $code = $e->getResponse()->getStatusCode();
                $body = (string) $e->getResponse()->getBody();
                $r->response($code, $body);

                if ($code >= 400 && $code < 500 && ! in_array($code, [401, 403, 408, 429], true)) {
                    // Rechazo por contenido: se descarta el grupo
                    WiseTrack::destroy(array_column($tramas, 'id'));

                    foreach ($tramas as $trama) {
                        $r->discarded(
                            $this->devices[$trama['id']] ?? null,
                            $trama['patente'],
                            'Wisetrack HTTP ' . $code . ': ' . mb_substr($body, 0, 150)
                        );
                    }
                } else {
                    $this->fallaLote($r, $tramas, 'Wisetrack respondió HTTP ' . $code);
                }
            } else {
                $this->fallaLote($r, $tramas, 'Sin respuesta de Wisetrack: ' . $e->getMessage());
            }
        } catch (TransferException $e) {
            $this->fallaLote($r, $tramas, 'Sin respuesta de Wisetrack: ' . $e->getMessage());
        }
    }

    public function actionAfterSend(array $tramas, $response, IntegrationReporter $r): void
    {
        $operaciones = $response['RespuestaServicioWeb']['RespuestaOperacion'] ?? null;

        if ($operaciones === null) {
            $this->fallaLote($r, $tramas, 'Respuesta no válida de Wisetrack');
            return;
        }

        // Una sola operación llega como objeto, no como lista
        if (! is_array($operaciones) || ! isset($operaciones[0])) {
            $operaciones = [$operaciones];
        }

        $borrar = [];

        foreach ($tramas as $index => $trama) {
            $deviceId = $this->devices[$trama['id']] ?? null;
            $resultado = $operaciones[$index]['ResultadoTransaccion'] ?? null;

            if ($resultado === null) {
                $r->failed($deviceId, $trama['patente'], 'Wisetrack no devolvió resultado para la trama');
                continue;
            }

            $estado = (int) Arr::get($resultado, 'Estado', 0);
            $detalle = (string) Arr::get($resultado, 'DetalleEjecucion', '');

            if (in_array($estado, self::ACEPTADOS, true)) {
                $borrar[] = $trama['id'];
                $r->sent($deviceId, $trama['patente']);
            } elseif (in_array($estado, self::DESCARTADOS, true)) {
                $borrar[] = $trama['id'];
                $r->discarded($deviceId, $trama['patente'], "Wisetrack estado {$estado}: {$detalle}");
            } else {
                // 3 = token, 6 = error interno, otros: no es culpa de la trama
                $r->failed($deviceId, $trama['patente'], "Wisetrack estado {$estado}: {$detalle}");
            }
        }

        if ($borrar) {
            WiseTrack::destroy($borrar);
        }
    }

    private function fallaLote(IntegrationReporter $r, array $tramas, string $motivo): void
    {
        foreach ($tramas as $trama) {
            $r->failed($this->devices[$trama['id']] ?? null, $trama['patente'], $motivo);
        }
    }
}
