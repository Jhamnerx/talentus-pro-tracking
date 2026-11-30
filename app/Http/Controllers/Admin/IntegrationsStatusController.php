<?php

namespace App\Http\Controllers\Admin;

use Carbon\Carbon;
use Formatter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View as FacadeView;
use Tobuli\Services\Integrations\IntegrationReporter;
use Tobuli\Services\Integrations\QueueMonitor;
use Tobuli\Services\IntegrationStatusService;

/**
 * Cumplimiento regulatorio: atraso de cada cola (integration_status, lo
 * refresca integrations:status), resultado de los envíos
 * (integration_send_stats, lo escriben los jobs) y estado de las colas Laravel
 * (QueueMonitor, Redis). Nunca consulta las tablas de cola directamente.
 */
class IntegrationsStatusController extends BaseController
{
    /** Minutos sin envío aceptado (con pendientes) para alertar. */
    const SIN_EXITO_MIN = 30;

    /** Minutos de vigencia de un error para alertar. */
    const ERROR_RECIENTE_MIN = 30;

    /** Descartes del día por integración a partir de los cuales se alerta. */
    const UMBRAL_DESCARTES = 50;

    /** Máximo de vehículos en el detalle. */
    const MAX_DETALLE = 2000;

    public function index(Request $request)
    {
        $integracion = (string) $request->get('search_integration', '');
        $estado = (string) $request->get('search_status', '');

        $stats = $this->stats();
        $todas = $this->todas($stats['devices']);
        $resumen = $this->resumen($todas, $stats['integrations']);
        $colas = (new QueueMonitor())->snapshot();

        $seleccion = array_filter($todas, function ($f) use ($integracion, $estado) {
            if ($integracion !== '' && $f['integration'] !== $integracion) {
                return false;
            }

            if ($estado === 'failing') {
                return ! in_array($f['status'], ['ok', 'curso'], true);
            }

            return $estado === '' || $f['status'] === $estado;
        });

        // Los más atrasados primero; el tope se aplica ya filtrado
        usort($seleccion, function ($a, $b) {
            return $b['pending'] <=> $a['pending'];
        });

        $items = $this->detalle(array_slice($seleccion, 0, self::MAX_DETALLE), $stats['devices']);

        $integraciones = [];
        foreach (array_keys($resumen) as $clave) {
            $integraciones[$clave] = $clave;
        }

        $colaPorIntegracion = [];
        foreach ($colas as $c) {
            if (! empty($c['integration'])) {
                $colaPorIntegracion[$c['integration']] = $c;
            }
        }

        $calculado = DB::table('integration_status')->max('computed_at');

        $data = [
            'items'         => array_values($items),
            'resumen'       => array_values($resumen),
            'colas'         => $colas,
            'fallidos'      => $this->fallidosPorCola($colas),
            'alertas'       => $this->alertas($resumen, $colas),
            'colaPorIntegracion' => $colaPorIntegracion,
            'integraciones' => $integraciones,
            'calculado'     => $calculado ? Formatter::time()->human($calculado) : null,
            'umbrales'      => [
                'aviso'   => IntegrationStatusService::AVISO_MIN,
                'critico' => IntegrationStatusService::CRITICO_MIN,
            ],
        ];

        return FacadeView::make(
            'admin::IntegrationsStatus.' . ($request->ajax() ? 'table' : 'index')
        )->with($data);
    }

    /**
     * Stats de envío: por "device_id|integración" y agregadas por integración.
     * Los contadores solo valen si `day` es hoy.
     */
    private function stats(): array
    {
        $hoy = now()->toDateString();
        $devices = [];
        $integrations = [];

        foreach (DB::table('integration_send_stats')->get() as $s) {
            $esHoy = $s->day === $hoy;
            $fila = [
                'sent'           => $esHoy ? (int) $s->sent_today : 0,
                'discarded'      => $esHoy ? (int) $s->discarded_today : 0,
                'errors'         => $esHoy ? (int) $s->errors_today : 0,
                'last_success'   => $s->last_success_at,
                'last_error_at'  => $s->last_error_at,
                'last_error'     => $s->last_error,
                'last_discard_at' => $s->last_discard_at,
                'last_discard'   => $s->last_discard_reason,
            ];

            $devices[$s->device_id . '|' . $s->integration] = $fila;

            $i = &$integrations[$s->integration];
            $i = $i ?? ['sent' => 0, 'discarded' => 0, 'errors' => 0, 'last_success' => null,
                        'last_error_at' => null, 'last_error' => null, 'last_discard' => null, 'last_discard_at' => null];
            $i['sent'] += $fila['sent'];
            $i['discarded'] += $fila['discarded'];
            $i['errors'] += $fila['errors'];
            $i['last_success'] = max($i['last_success'], $fila['last_success']);

            if ($fila['last_error_at'] && $fila['last_error_at'] > $i['last_error_at']) {
                $i['last_error_at'] = $fila['last_error_at'];
                $i['last_error'] = $fila['last_error'];
            }

            if ($fila['last_discard_at'] && $fila['last_discard_at'] > $i['last_discard_at']) {
                $i['last_discard_at'] = $fila['last_discard_at'];
                $i['last_discard'] = $fila['last_discard'];
            }

            unset($i);
        }

        return ['devices' => $devices, 'integrations' => $integrations];
    }

    /**
     * Todas las filas de integration_status (solo columnas livianas) con su
     * semáforo resuelto. Base del resumen, de los conteos y del filtro.
     */
    private function todas(array $stats): array
    {
        $filas = DB::table('integration_status AS s')
            ->join('devices AS d', 'd.id', '=', 's.device_id')
            ->select(['s.device_id', 's.integration', 's.pending', 's.oldest_at', 's.last_position_at'])
            ->get();

        $salida = [];

        foreach ($filas as $f) {
            $st = $stats[$f->device_id . '|' . $f->integration] ?? null;
            $status = IntegrationStatusService::semaforo((int) $f->pending, $f->oldest_at, $f->last_position_at);

            if ($status === 'ok' && $st && $st['discarded'] > 0) {
                $status = 'con_rechazos';
            }

            $salida[] = [
                'device_id'        => (int) $f->device_id,
                'integration'      => (string) $f->integration,
                'pending'          => (int) $f->pending,
                'oldest_at'        => $f->oldest_at,
                'last_position_at' => $f->last_position_at,
                'status'           => $status,
            ];
        }

        return $salida;
    }

    /** Detalle (nombres y fechas legibles) solo de las filas que se muestran. */
    private function detalle(array $filas, array $stats): array
    {
        if (! $filas) {
            return [];
        }

        $devices = DB::table('devices')
            ->whereIn('id', array_values(array_unique(array_column($filas, 'device_id'))))
            ->get(['id', 'name', 'plate_number'])
            ->keyBy('id');

        $salida = [];

        foreach ($filas as $f) {
            $st = $stats[$f['device_id'] . '|' . $f['integration']] ?? null;
            $d = $devices[$f['device_id']] ?? null;

            // El problema más reciente: error o descarte
            $problema = null;
            if ($st && ($st['last_error_at'] || $st['last_discard_at'])) {
                $problema = ($st['last_error_at'] > $st['last_discard_at'])
                    ? ['tipo' => 'error', 'at' => $st['last_error_at'], 'motivo' => $st['last_error']]
                    : ['tipo' => 'descarte', 'at' => $st['last_discard_at'], 'motivo' => $st['last_discard']];
                $problema['at'] = Formatter::time()->human($problema['at']);
            }

            $salida[] = [
                'device_id'     => $f['device_id'],
                'name'          => (string) ($d->name ?? ''),
                'plate'         => (string) ($d->plate_number ?? ''),
                'integration'   => $f['integration'],
                'pending'       => $f['pending'],
                'oldest_at'     => $f['oldest_at'] ? Formatter::time()->human($f['oldest_at']) : null,
                'last_position' => $f['last_position_at'] ? Formatter::time()->human($f['last_position_at']) : null,
                'last_success'  => ($st && $st['last_success']) ? Formatter::time()->human($st['last_success']) : null,
                'sent'          => $st['sent'] ?? 0,
                'discarded'     => $st['discarded'] ?? 0,
                'errors'        => $st['errors'] ?? 0,
                'problema'      => $problema,
                'status'        => $f['status'],
            ];
        }

        usort($salida, function ($a, $b) {
            return [$b['pending'], $a['name']] <=> [$a['pending'], $b['name']];
        });

        return $salida;
    }

    /** Totales por integración. Se calculan sobre TODO, no sobre lo filtrado. */
    private function resumen(array $filas, array $stats): array
    {
        $resumen = [];

        foreach ($filas as $f) {
            $clave = $f['integration'];

            $resumen[$clave] = $resumen[$clave] ?? [
                'integration'  => $clave,
                'service_name' => IntegrationReporter::SERVICE_NAMES[$clave] ?? $clave,
                'devices'      => 0,
                'ok'           => 0, 'curso' => 0, 'aviso' => 0, 'critico' => 0,
                'sin_transmision' => 0, 'con_rechazos' => 0,
                'pending'      => 0,
                'sent'         => $stats[$clave]['sent'] ?? 0,
                'discarded'    => $stats[$clave]['discarded'] ?? 0,
                'errors'       => $stats[$clave]['errors'] ?? 0,
                'last_success_raw' => $stats[$clave]['last_success'] ?? null,
                'last_error_at_raw' => $stats[$clave]['last_error_at'] ?? null,
                'last_error'   => $stats[$clave]['last_error'] ?? null,
                'last_discard' => $stats[$clave]['last_discard'] ?? null,
            ];

            $resumen[$clave]['devices']++;
            $resumen[$clave][$f['status']]++;
            $resumen[$clave]['pending'] += $f['pending'];
        }

        foreach ($resumen as &$r) {
            $r['last_success'] = $r['last_success_raw'] ? Formatter::time()->human($r['last_success_raw']) : null;
        }
        unset($r);

        return $resumen;
    }

    private function alertas(array $resumen, array $colas): array
    {
        $alertas = [];
        $ahora = now();

        foreach ($colas as $c) {
            if (in_array($c['status'], ['detenida', 'atascada'], true)) {
                $alertas[] = ['nivel' => 'danger', 'texto' => trans('admin.alert_queue', [
                    'queue' => $c['queue'], 'status' => trans('admin.queue_' . $c['status']),
                ])];
            } elseif ($c['status'] === 'reintentando') {
                $alertas[] = ['nivel' => 'warning', 'texto' => trans('admin.alert_queue', [
                    'queue' => $c['queue'], 'status' => trans('admin.queue_reintentando'),
                ])];
            }
        }

        foreach ($resumen as $r) {
            $exito = $r['last_success_raw'] ? Carbon::parse($r['last_success_raw']) : null;

            if ($r['pending'] > 0 && (! $exito || $exito->diffInMinutes($ahora) >= self::SIN_EXITO_MIN)) {
                $alertas[] = ['nivel' => 'danger', 'texto' => $exito
                    ? trans('admin.alert_no_success', [
                        'integration' => $r['service_name'],
                        'since'       => $r['last_success'],
                        'pending'     => number_format($r['pending']),
                    ])
                    : trans('admin.alert_never_success', [
                        'integration' => $r['service_name'],
                        'pending'     => number_format($r['pending']),
                    ])];
            }

            if ($r['last_error_at_raw']) {
                $min = Carbon::parse($r['last_error_at_raw'])->diffInMinutes($ahora);

                if ($min < self::ERROR_RECIENTE_MIN && (! $exito || $exito->lt(Carbon::parse($r['last_error_at_raw'])))) {
                    $alertas[] = ['nivel' => 'warning', 'texto' => trans('admin.alert_last_error', [
                        'integration' => $r['service_name'], 'min' => $min, 'error' => $r['last_error'],
                    ])];
                }
            }

            if ($r['discarded'] > self::UMBRAL_DESCARTES) {
                $alertas[] = ['nivel' => 'info', 'texto' => trans('admin.alert_discards', [
                    'integration' => $r['service_name'],
                    'count'       => number_format($r['discarded']),
                    'reason'      => $r['last_discard'] ?: '—',
                ])];
            }
        }

        return $alertas;
    }

    /** Últimos 5 jobs fallidos (24 h) de cada cola que tenga fallos. */
    private function fallidosPorCola(array $colas): array
    {
        $salida = [];

        foreach ($colas as $c) {
            if (empty($c['failed_24h'])) {
                continue;
            }

            try {
                $jobs = DB::table('jobs_failed')
                    ->where('queue', $c['queue'])
                    ->where('failed_at', '>=', now()->subDay())
                    ->orderByDesc('failed_at')
                    ->limit(5)
                    ->get(['payload', 'exception', 'failed_at']);
            } catch (\Throwable $e) {
                continue;
            }

            foreach ($jobs as $j) {
                $payload = json_decode($j->payload, true);
                $salida[$c['queue']][] = [
                    'job'       => class_basename($payload['displayName'] ?? '?'),
                    'failed_at' => Formatter::time()->human($j->failed_at),
                    'error'     => mb_substr(strtok((string) $j->exception, "\n"), 0, 300),
                ];
            }
        }

        return $salida;
    }
}
