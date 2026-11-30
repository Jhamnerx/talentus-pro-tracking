<?php

namespace Tobuli\Services\Integrations;

use Illuminate\Support\Facades\DB;
use Tobuli\Entities\WebservicesLogs;

/**
 * Único punto por el que los jobs de reenvío reportan lo que pasó con un lote.
 *
 * Uso: se crea uno por lote (un POST, o una corrida del job cuando el ente
 * recibe trama a trama), se anotan las tramas con sent()/discarded()/failed()
 * y al final flush() escribe UNA fila en `logs` y un upsert por vehículo en
 * `integration_send_stats`. flush() nunca lanza: un fallo al registrar no debe
 * romper el envío.
 *
 * La fila de `logs` respeta la casilla «Logs» del usuario en sus webservices
 * ($writeLog). Las stats se escriben siempre: alimentan el panel de
 * cumplimiento, que debe ver los fallos aunque el usuario no guarde logs.
 */
class IntegrationReporter
{
    /** Clave de integración (bandera de devices) => service_name en `logs`. */
    public const SERVICE_NAMES = [
        'mtc'        => 'Sutran',
        'osinergmin' => 'Osinergmin',
        'mininter'   => 'Mininter',
        'consatel'   => 'Consatel',
        'wisetrack'  => 'Wisetrack',
        'sidersales' => 'Sidersales',
        'epscenter'  => 'EpsCenter',
        'unigis'     => 'Unigis',
        'securitas'  => 'Securitas',
    ];

    /** Máximo de tramas detalladas por fila de log (motivo por placa). */
    private const MAX_DETAILS = 100;

    /** Claves que nunca se guardan en claro en `request`. */
    private const SECRET_KEYS = '/token|password|pass|api_?key|authorization|secret|idmunicipalidad/i';

    private string $integration;
    private ?int $userId;
    private bool $writeLog;

    private array $request = [];
    private ?int $httpCode = null;
    private ?string $response = null;

    private int $accepted = 0;
    private int $rejected = 0;
    private int $failed = 0;
    /** Llamadas a failed(), aunque sean con $n = 0 (fallo sin tramas). */
    private int $failures = 0;
    private ?string $firstError = null;
    private array $details = [];
    private array $plates = [];

    /** device_id => [sent, discarded, errors, last_error, last_discard] */
    private array $devices = [];

    public function __construct(string $integration, ?int $userId = null, bool $writeLog = true)
    {
        $this->integration = $integration;
        $this->userId = $userId;
        $this->writeLog = $writeLog;
    }

    /** Muestra de lo enviado: total + primeras 5 tramas, sin secretos. */
    public function request(array $tramas): self
    {
        $tramas = array_values($tramas);

        $this->request = [
            'total'   => count($tramas),
            'muestra' => self::sanitize(array_slice($tramas, 0, 5)),
        ];

        return $this;
    }

    /** Respuesta del ente (la última si hubo varias peticiones). */
    public function response(?int $httpCode, $body = null): self
    {
        $this->httpCode = $httpCode;

        if ($body !== null) {
            $texto = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE);
            $this->response = mb_substr((string) $texto, 0, 2000);
        }

        return $this;
    }

    public function sent(?int $deviceId, ?string $plate = null, int $n = 1): self
    {
        $this->accepted += $n;

        $d = &$this->touch($deviceId, $plate);
        $d['sent'] += $n;

        return $this;
    }

    public function discarded(?int $deviceId, ?string $plate, string $reason, int $n = 1): self
    {
        $reason = mb_substr($reason, 0, 255);
        $this->rejected += $n;

        $d = &$this->touch($deviceId, $plate);
        $d['discarded'] += $n;
        $d['last_discard'] = $reason;

        $this->detail('descarte', $plate, $reason);

        return $this;
    }

    /** $n = 0 permite registrar un fallo sin tramas (ej. job sin token). */
    public function failed(?int $deviceId, ?string $plate, string $reason, int $n = 1): self
    {
        $reason = mb_substr($reason, 0, 255);
        $this->failed += $n;
        $this->failures++;

        $d = &$this->touch($deviceId, $plate);
        $d['errors'] += $n;
        $d['last_error'] = $reason;

        $this->detail('error', $plate, $reason);

        return $this;
    }

    public function flush(): void
    {
        if (! $this->devices && ! $this->accepted && ! $this->rejected && ! $this->failed) {
            return;
        }

        // Por separado: si falla el log no se pierden las stats, y viceversa
        try {
            if ($this->writeLog) {
                $this->writeLog();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            $this->writeStats();
        } catch (\Throwable $e) {
            report($e);
        }

        $this->reset();
    }

    public function status(): string
    {
        $fallo = $this->failed || $this->failures;

        if ($fallo && ! $this->accepted && ! $this->rejected) {
            return 'error';
        }

        if ($this->rejected && ! $this->accepted && ! $fallo) {
            return 'rejected';
        }

        if (! $this->rejected && ! $fallo) {
            return 'success';
        }

        return 'partial';
    }

    private function writeLog(): void
    {
        $plates = array_keys($this->plates);

        WebservicesLogs::create([
            'service_name' => self::SERVICE_NAMES[$this->integration] ?? $this->integration,
            'method'       => 'POST',
            'date'         => now()->format('Y-m-d H:i:s'),
            'plate_number' => count($plates) === 1 ? $plates[0] : (count($plates) ? count($plates) . ' placas' : '-'),
            'imei'         => null,
            'user_id'      => $this->userId,
            'request'      => json_encode($this->request, JSON_UNESCAPED_UNICODE),
            'response'     => $this->response ?? '', // la columna `response` es NOT NULL
            'status'       => $this->status(),
            'frames'       => $this->accepted + $this->rejected + $this->failed,
            'accepted'     => $this->accepted,
            'rejected'     => $this->rejected,
            'failed'       => $this->failed,
            'http_code'    => $this->httpCode,
            'error'        => $this->firstError,
            'details'      => $this->details ?: null, // el cast `array` de la entidad lo codifica
        ]);
    }

    /**
     * Un INSERT … ON DUPLICATE KEY UPDATE por vehículo. Los contadores del día
     * se reinician cuando cambia `day`; por eso `day` se asigna AL FINAL (MySQL y
     * MariaDB evalúan las asignaciones en orden y las anteriores ven el día viejo).
     */
    private function writeStats(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $today = now()->toDateString();

        foreach ($this->devices as $deviceId => $d) {
            DB::statement(
                'INSERT INTO integration_send_stats
                    (device_id, integration, day, sent_today, discarded_today, errors_today,
                     last_success_at, last_error_at, last_error, last_discard_at, last_discard_reason,
                     created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    sent_today      = IF(day = VALUES(day), sent_today + VALUES(sent_today), VALUES(sent_today)),
                    discarded_today = IF(day = VALUES(day), discarded_today + VALUES(discarded_today), VALUES(discarded_today)),
                    errors_today    = IF(day = VALUES(day), errors_today + VALUES(errors_today), VALUES(errors_today)),
                    last_success_at = COALESCE(VALUES(last_success_at), last_success_at),
                    last_error      = IF(VALUES(last_error_at) IS NULL, last_error, VALUES(last_error)),
                    last_error_at   = COALESCE(VALUES(last_error_at), last_error_at),
                    last_discard_reason = IF(VALUES(last_discard_at) IS NULL, last_discard_reason, VALUES(last_discard_reason)),
                    last_discard_at = COALESCE(VALUES(last_discard_at), last_discard_at),
                    updated_at      = VALUES(updated_at),
                    day             = VALUES(day)',
                [
                    (int) $deviceId,
                    $this->integration,
                    $today,
                    $d['sent'],
                    $d['discarded'],
                    $d['errors'],
                    $d['sent'] ? $now : null,
                    $d['last_error'] !== null ? $now : null,
                    $d['last_error'],
                    $d['last_discard'] !== null ? $now : null,
                    $d['last_discard'],
                    $now,
                    $now,
                ]
            );
        }
    }

    private function &touch(?int $deviceId, ?string $plate): array
    {
        if ($plate !== null && $plate !== '') {
            $this->plates[$plate] = true;
        }

        $key = (int) ($deviceId ?? 0);

        if (! isset($this->devices[$key])) {
            $this->devices[$key] = [
                'sent' => 0, 'discarded' => 0, 'errors' => 0,
                'last_error' => null, 'last_discard' => null,
            ];
        }

        return $this->devices[$key];
    }

    private function detail(string $tipo, ?string $plate, string $reason): void
    {
        $this->firstError = $this->firstError ?? $reason;

        if (count($this->details) < self::MAX_DETAILS) {
            $this->details[] = ['tipo' => $tipo, 'placa' => $plate, 'motivo' => mb_substr($reason, 0, 150)];
        }
    }

    private function reset(): void
    {
        $this->request = [];
        $this->httpCode = null;
        $this->response = null;
        $this->accepted = $this->rejected = $this->failed = $this->failures = 0;
        $this->firstError = null;
        $this->details = [];
        $this->plates = [];
        $this->devices = [];
    }

    /** Reemplaza por *** los valores cuyas claves parecen secretos. */
    public static function sanitize($data)
    {
        if (! is_array($data)) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEYS, $key)) {
                $data[$key] = '***';
            } elseif (is_array($value)) {
                $data[$key] = self::sanitize($value);
            }
        }

        return $data;
    }
}
