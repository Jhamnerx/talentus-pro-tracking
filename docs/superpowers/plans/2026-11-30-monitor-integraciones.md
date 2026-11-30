# Monitor de integraciones regulatorias — Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que el panel `admin/integrations_status` muestre en vivo el estado de envío, descartes, fallos, colas/workers y vehículos sin transmisión, y que la tabla `logs` (WebService Logs) sea la única bitácora de envíos (una fila por lote), con botón para vaciarla.

**Architecture:** Un único `IntegrationReporter` por el que todos los `SendData*` jobs reportan aceptadas / descartadas / fallidas; al hacer `flush()` escribe una fila en `logs` y un upsert por vehículo en `integration_send_stats`. Un `QueueMonitor` escucha eventos de cola (latido de workers, procesados, fallidos) en Redis y lee el tamaño de las colas. El controlador del panel junta `integration_status` + `integration_send_stats` + `QueueMonitor` y la vista se refresca cada 30 s.

**Tech Stack:** Laravel 8 (PHP 8.3 en dev), MySQL 8 dev / MariaDB 10.5 prod, Redis (predis, sin prefijo), Guzzle 7, Blade + jQuery (`tables.js`).

**Spec:** `docs/superpowers/specs/2026-11-30-monitor-integraciones-design.md`

**Rama:** `feature/monitor-integraciones` (ya creada).

---

## Convenciones para todo el plan

- **Sin tests automáticos** (decisión del proyecto: no hay suite PHPUnit funcional). Cada tarea se verifica con `php -l`, comandos artisan y el script de prueba `scratch` descrito abajo. No usar `php artisan tinker` (se cuelga en Windows).
- **Script de prueba** — para ejecutar PHP con Laravel arrancado, crear un archivo fuera del repo, p. ej. `%TEMP%\probe.php`:

  ```php
  <?php
  require 'C:/laragon/www/talentus-pro-tracking/vendor/autoload.php';
  $app = require 'C:/laragon/www/talentus-pro-tracking/bootstrap/app.php';
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  // ... código de la prueba ...
  ```
  y ejecutarlo con `php %TEMP%\probe.php`.
- **Regla rechazo / fallo** (de la spec), que aplica cada job:
  - aceptada ⇒ borrar fila + `sent()`
  - rechazada por contenido (4xx salvo 401/403/408/429, resultado negativo del ente, validación local) ⇒ borrar fila + `discarded()`
  - sin respuesta / timeout / 5xx / 401 / 403 / 408 / 429 ⇒ **conservar** fila + `failed()`
- **Claves de integración** = nombre de la bandera en `devices`: `mtc` (tabla `sutran`), `osinergmin`, `mininter`, `consatel` (tabla `comsatel`), `wisetrack`, `sidersales`, `epscenter`, `unigis`, `securitas`.
- Migraciones: clase anónima, portables a MariaDB 10.5, `dateTime` en vez de `timestamp`.
- Commits con la línea `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Mapa de archivos

| Archivo | Acción | Responsabilidad |
| ------- | ------ | --------------- |
| `database/migrations/2026_11_30_000001_integration_monitor.php` | crear | columnas nuevas en `logs` e `integration_status`; tabla `integration_send_stats` |
| `Tobuli/Services/Integrations/IntegrationReporter.php` | crear | acumular resultados de un lote y escribirlos (logs + stats) |
| `Tobuli/Services/Integrations/QueueMonitor.php` | crear | latido de workers, contadores de jobs, foto de colas |
| `Tobuli/Entities/WebservicesLogs.php` | modificar | casts `details`, filtros nuevos |
| `app/Enums/WebServices.php` | modificar | etiquetas Unigis / Securitas |
| `app/Jobs/SendData*.php` (9) | modificar | usar `IntegrationReporter`, regla rechazo/fallo, sin archivos |
| `app/Jobs/DispatchWisetrackJobs.php` | modificar | despacho por rango de ids |
| `app/Jobs/Dispatch*Jobs.php`, `RenewSidersalesToken.php`, `SidersalesTokenService.php`, `PositionsWriter.php` | modificar | quitar `Log::channel(<integración>)` |
| `app/Services/LogService.php` | borrar | reemplazado por el reporter |
| `config/logging.php` | modificar | quitar canales de integraciones |
| `app/Providers/AppServiceProvider.php` | modificar | registrar listeners de `QueueMonitor` |
| `Tobuli/Services/IntegrationStatusService.php` | modificar | EpsCenter, `last_position_at`, semáforo `sin_transmision` |
| `app/Console/Kernel.php` | modificar | `integrations:status` cada 2 min |
| `app/Http/Controllers/Admin/IntegrationsStatusController.php` | reescribir | datos del panel |
| `Tobuli/Views/Admin/IntegrationsStatus/index.blade.php`, `table.blade.php` | reescribir | panel con alertas, integraciones, colas, vehículos, auto-refresh |
| `app/Http/Controllers/Admin/ObjectsController.php` | modificar | filtros de logs + `clearLogs()` |
| `routes/web.php` | modificar | ruta `objects.logs.clear` |
| `Tobuli/Views/Admin/Objects/logs/index.blade.php`, `table.blade.php` | modificar | columnas nuevas, filtros, botón Vaciar |
| `resources/lang/{es,en}/admin.php` | modificar | textos nuevos |

---

### Task 1: Migración

**Files:**
- Create: `database/migrations/2026_11_30_000001_integration_monitor.php`

- [ ] **Step 1: Crear la migración**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monitor de integraciones: la tabla `logs` pasa a guardar una fila por lote
 * enviado (con conteos), `integration_send_stats` guarda el último resultado
 * por vehículo e integración, e `integration_status` la última posición.
 */
return new class extends Migration {
    public function up()
    {
        Schema::table('logs', function (Blueprint $table) {
            $table->unsignedInteger('frames')->default(0)->after('status');
            $table->unsignedInteger('accepted')->default(0)->after('frames');
            $table->unsignedInteger('rejected')->default(0)->after('accepted');
            $table->unsignedInteger('failed')->default(0)->after('rejected');
            $table->unsignedSmallInteger('http_code')->nullable()->after('failed');
            $table->string('error', 255)->nullable()->after('http_code');
            $table->text('details')->nullable()->after('error');

            $table->index(['service_name', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('integration_send_stats', function (Blueprint $table) {
            $table->increments('id');
            // 0 = fallo del lote entero sin vehículo identificado (token, red…)
            $table->unsignedInteger('device_id');
            $table->string('integration', 32);
            $table->date('day');
            $table->unsignedInteger('sent_today')->default(0);
            $table->unsignedInteger('discarded_today')->default(0);
            $table->unsignedInteger('errors_today')->default(0);
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->dateTime('last_discard_at')->nullable();
            $table->string('last_discard_reason', 255)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['device_id', 'integration']);
            $table->index('integration');
        });

        Schema::table('integration_status', function (Blueprint $table) {
            $table->dateTime('last_position_at')->nullable()->after('last_at');
        });
    }

    public function down()
    {
        Schema::table('integration_status', function (Blueprint $table) {
            $table->dropColumn('last_position_at');
        });

        Schema::dropIfExists('integration_send_stats');

        Schema::table('logs', function (Blueprint $table) {
            $table->dropIndex(['service_name', 'created_at']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn(['frames', 'accepted', 'rejected', 'failed', 'http_code', 'error', 'details']);
        });
    }
};
```

- [ ] **Step 2: Ejecutar y comprobar**

Run: `php artisan migrate`
Expected: `Migrated: 2026_11_30_000001_integration_monitor`

Run: `php artisan migrate:rollback --step=1` y luego `php artisan migrate` otra vez.
Expected: ambos sin error (el `down()` funciona).

- [ ] **Step 3: Commit**

```bash
git add database/migrations/2026_11_30_000001_integration_monitor.php
git commit -m "feat(integraciones): migración del monitor (logs por lote, send_stats, última posición)"
```

---

### Task 2: IntegrationReporter

**Files:**
- Create: `Tobuli/Services/Integrations/IntegrationReporter.php`
- Modify: `Tobuli/Entities/WebservicesLogs.php`
- Modify: `app/Enums/WebServices.php`

- [ ] **Step 1: Crear el reporter**

```php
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
    private const SECRET_KEYS = '/token|password|pass|api_?key|authorization|secret/i';

    private string $integration;
    private ?int $userId;

    private array $request = [];
    private ?int $httpCode = null;
    private ?string $response = null;

    private int $accepted = 0;
    private int $rejected = 0;
    private int $failed = 0;
    private ?string $firstError = null;
    private array $details = [];
    private array $plates = [];

    /** device_id => [sent, discarded, errors, last_error, last_discard] */
    private array $devices = [];

    public function __construct(string $integration, ?int $userId = null)
    {
        $this->integration = $integration;
        $this->userId = $userId;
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

        try {
            $this->writeLog();
            $this->writeStats();
        } catch (\Throwable $e) {
            report($e);
        }

        $this->reset();
    }

    public function status(): string
    {
        if ($this->failed && ! $this->accepted && ! $this->rejected) {
            return 'error';
        }

        if ($this->rejected && ! $this->accepted && ! $this->failed) {
            return 'rejected';
        }

        if (! $this->rejected && ! $this->failed) {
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
            'plate_number' => count($plates) === 1 ? $plates[0] : count($plates) . ' placas',
            'imei'         => null,
            'user_id'      => $this->userId,
            'request'      => json_encode($this->request, JSON_UNESCAPED_UNICODE),
            'response'     => $this->response,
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
            $this->details[] = ['tipo' => $tipo, 'placa' => $plate, 'motivo' => $reason];
        }
    }

    private function reset(): void
    {
        $this->request = [];
        $this->httpCode = null;
        $this->response = null;
        $this->accepted = $this->rejected = $this->failed = 0;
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
```

- [ ] **Step 2: Ajustar la entidad de logs**

En `Tobuli/Entities/WebservicesLogs.php` reemplazar el bloque `$casts` por:

```php
    protected $casts = [
        'fecha_hora_posicion' => 'datetime',
        'created_at'          => 'datetime',
        'updated_at'          => 'datetime',
        'details'             => 'array',
    ];
```

y agregar `'error'` al final del array `$searchable`.

- [ ] **Step 3: Etiquetas nuevas**

En `app/Enums/WebServices.php` agregar constantes y casos:

```php
    const UNIGIS = "Unigis";
    const SECURITAS = "Securitas";
```

```php
            self::UNIGIS => "🧭 Unigis",
            self::SECURITAS => "🛡️ Securitas",
```

(los casos van antes de `default`).

- [ ] **Step 4: Verificar con el script de prueba**

`%TEMP%\probe.php` (con la cabecera de arranque) + :

```php
use Tobuli\Services\Integrations\IntegrationReporter;
use Illuminate\Support\Facades\DB;

$dev = DB::table('devices')->value('id');
$r = new IntegrationReporter('osinergmin', 1);
$r->request([['plate' => 'ABC-123', 'tokenTrama' => 'secreto']])->response(202, '{"ok":true}');
$r->sent($dev, 'ABC-123', 3)->discarded($dev, 'ABC-123', 'Placa no registrada')->failed(null, null, 'Token vencido', 0);
echo $r->status(), PHP_EOL;            // partial
$r->flush();
$log = DB::table('logs')->orderByDesc('id')->first();
echo $log->status, ' ', $log->frames, ' ', $log->accepted, ' ', $log->rejected, PHP_EOL; // partial 4 3 1
echo str_contains($log->request, 'secreto') ? 'FUGA' : 'sin secreto', PHP_EOL;            // sin secreto
print_r(DB::table('integration_send_stats')->where('integration', 'osinergmin')->get()->toArray());
// device $dev: sent_today=3, discarded_today=1; device 0: last_error='Token vencido'
DB::table('logs')->where('id', $log->id)->delete();
DB::table('integration_send_stats')->where('integration', 'osinergmin')->delete();
```

Run: `php %TEMP%\probe.php`
Expected: las salidas indicadas en los comentarios.

- [ ] **Step 5: Commit**

```bash
git add Tobuli/Services/Integrations/IntegrationReporter.php Tobuli/Entities/WebservicesLogs.php app/Enums/WebServices.php
git commit -m "feat(integraciones): IntegrationReporter (una fila de logs por lote + stats por vehículo)"
```

---

### Task 3: MTC / SUTRAN

**Files:**
- Modify: `app/Jobs/SendDataSutranBatch.php` (archivo completo)

Corrige: un `status` ≠ 200 ya no borra; las rechazadas se borran y se cuentan; rumbo > 360 se reporta; `ConnectException` ya no aborta los grupos restantes; el token deja de guardarse en `response`.

- [ ] **Step 1: Reemplazar el archivo**

```php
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
        $locales = new IntegrationReporter('mtc', $this->userId);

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

        // Máximo 150 tramas por petición según la documentación
        foreach (array_chunk($tramas, 150) as $grupo) {
            $this->enviarTramas($grupo, $this->service['token']);
        }
    }

    public function enviarTramas(array $tramas, $token): void
    {
        $r = (new IntegrationReporter('mtc', $this->userId))->request($tramas);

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
                $r->response($code, (string) $e->getResponse()->getBody());
                $this->fallaLote($r, $tramas, 'SUTRAN respondió HTTP ' . $code);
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
```

- [ ] **Step 2: Sintaxis**

Run: `php -l app/Jobs/SendDataSutranBatch.php`
Expected: `No syntax errors detected`

- [ ] **Step 3: Probar el camino de fallo en dev**

En dev SUTRAN no autoriza la IP, así que el envío falla: es justo lo que hay que ver (no se borra nada y queda un log `error`). `%TEMP%\probe.php`:

```php
use Illuminate\Support\Facades\DB;
$fila = DB::table('sutran')->orderBy('id')->first();
if (! $fila) { exit("Sin filas en sutran en dev: insertar una a mano para probar\n"); }
$antes = DB::table('sutran')->count();
(new App\Jobs\SendDataSutranBatch($fila->id, $fila->id, ['token' => 'x', 'logs' => 0], [$fila->plate], 1))->handle();
echo 'filas: ', $antes, ' -> ', DB::table('sutran')->count(), PHP_EOL;   // iguales
print_r(DB::table('logs')->orderByDesc('id')->first(['service_name', 'status', 'frames', 'failed', 'http_code', 'error']));
```

Expected: mismo número de filas; log `Sutran` con `status=error`, `failed=1`.

- [ ] **Step 4: Commit**

```bash
git add app/Jobs/SendDataSutranBatch.php
git commit -m "fix(mtc): no borrar tramas si SUTRAN no responde 200; reportar envíos y descartes"
```

---

### Task 4: Osinergmin

**Files:**
- Modify: `app/Jobs/SendDataOsinergmin.php`

Se mantiene toda la lógica de envío (uuid, bisección 422, reintento). Solo cambia el registro.

- [ ] **Step 1: Imports y propiedades**

Reemplazar `use App\Services\LogService;` por `use Tobuli\Services\Integrations\IntegrationReporter;`.

Borrar la constante `MAX_ERROR_LOGS` (y su comentario), y las propiedades `protected $logService;` y `protected $errorLogs = 0;`. Agregar:

```php
    /** Reporter del grupo (250 tramas) que se está enviando. */
    protected $reporter;
```

- [ ] **Step 2: `handle()` y `getTramas()`**

```php
    public function handle()
    {
        $this->deadline = microtime(true) + ($this->timeout - self::DEADLINE_MARGIN);

        // Sin token PMGO rechaza el lote entero con 422: mejor no gastar la corrida.
        if (empty($this->service['token'])) {
            (new IntegrationReporter('osinergmin', $this->userId))
                ->failed(null, null, 'Usuario sin token Osinergmin configurado, envío omitido', 0)
                ->flush();
            return;
        }

        $this->getTramas();
    }
```

En `getTramas()`: borrar la llamada `$this->logService->logStart(...)` completa, y en `$this->meta[$uuid]` agregar el vehículo:

```php
            $this->meta[$uuid] = [
                'id'        => $position->id,
                'imei'      => optional($position->device)->imei,
                'device_id' => $position->device_id,
            ];
```

- [ ] **Step 3: `sendDataOsinergmin()` — un reporter por grupo**

Reemplazar el `foreach` por:

```php
        foreach (array_chunk($tramas, self::CHUNK_SIZE) as $grupo) {
            if (microtime(true) >= $this->deadline) {
                break; // las filas restantes quedan para el siguiente dispatch
            }

            $this->reporter = (new IntegrationReporter('osinergmin', $this->userId))->request($grupo);
            $this->enviarTramas($client, $grupo);
            $this->reporter->flush();
        }
```

- [ ] **Step 4: `enviarTramas()` — guardar la respuesta**

Dentro del `try`, reemplazar la llamada a `actionAfterSend` por:

```php
            $raw = (string) $response->getBody();
            $this->reporter->response($response->getStatusCode(), $raw);

            $this->actionAfterSend($response->getStatusCode(), json_decode($raw, true), $tramas);
```

- [ ] **Step 5: `handleSinRespuesta()`**

Reemplazar el `$this->logService->logError(...)` final por:

```php
        $this->fallaLote($tramas, 'Sin respuesta de PMGO: ' . $e->getMessage());
```

- [ ] **Step 6: `actionAfterSend()`**

Reemplazar el bloque `if ($httpStatus < 200 ...)` por:

```php
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $this->fallaLote($tramas, "Respuesta inesperada de PMGO (HTTP {$httpStatus})");
            return;
        }
```

En el `foreach ($tramas as $trama)`, reemplazar `$this->handleSuccess(...)` y `$this->handleError(...)` por:

```php
            if (is_null($item) || in_array($estado, self::OK_STATUSES, true)) {
                $ok[] = $trama['uuid'];
                $this->reporter->sent($this->deviceOf($trama), $trama['plate']);
            } else {
                $err[] = $trama['uuid'];
                $this->reporter->discarded($this->deviceOf($trama), $trama['plate'], $this->motivo($item));
            }
```

Borrar la llamada `$this->logService->logStart('Osinergmin', 'Respuesta PMGO procesada', ...)` completa.

- [ ] **Step 7: `handleRequestException()` y `aislarTramaRechazada()`**

```php
    protected function handleRequestException(Client $client, RequestException $e, array $tramas): void
    {
        $status = $e->getResponse()->getStatusCode();
        $body   = (string) $e->getResponse()->getBody();

        $this->reporter->response($status, $body);

        if ($status == 422) {
            $this->aislarTramaRechazada($client, $tramas, $body);
            return;
        }

        // 401/403 (token o IP fuera de la lista blanca) y 5xx no son culpa de la trama:
        // no se borra nada y se reintenta en el siguiente dispatch.
        $this->fallaLote($tramas, "PMGO respondió HTTP {$status}");
    }
```

En `aislarTramaRechazada()`:
- el bloque `if ($this->poison >= self::MAX_POISON)` queda:

```php
        if ($this->poison >= self::MAX_POISON) {
            // Ya no parece una fila puntual sino el token, la IP o el contrato:
            // se corta para no borrar tramas buenas.
            $this->fallaLote($tramas, 'Demasiados 422 seguidos (token, IP o contrato); no se descarta más');
            return;
        }
```

- en el caso `count($tramas) === 1`, reemplazar `$this->handleError($trama, [...]);` por:

```php
            $this->reporter->discarded(
                $this->deviceOf($trama),
                $trama['plate'],
                'Rechazada por PMGO (422): ' . mb_substr($body, 0, 150)
            );
```

- [ ] **Step 8: Helpers nuevos y borrado de los viejos**

Borrar `handleSuccess()`, `handleError()` y `logRow()`. Agregar:

```php
    protected function fallaLote(array $tramas, string $motivo): void
    {
        foreach ($tramas as $trama) {
            $this->reporter->failed($this->deviceOf($trama), $trama['plate'], $motivo);
        }
    }

    protected function deviceOf(array $trama): ?int
    {
        return $this->meta[$trama['uuid']]['device_id'] ?? null;
    }

    /** Motivo legible del rechazo de una trama en la respuesta de PMGO. */
    protected function motivo(array $item): string
    {
        $detalle = $item['message'] ?? $item['errors'] ?? $item['error'] ?? null;

        if (is_array($detalle)) {
            $detalle = json_encode($detalle, JSON_UNESCAPED_UNICODE);
        }

        return 'PMGO ' . ($item['status'] ?? 'ERROR') . ($detalle ? ': ' . $detalle : '');
    }
```

- [ ] **Step 9: Sintaxis y que no queden referencias**

Run: `php -l app/Jobs/SendDataOsinergmin.php`
Expected: `No syntax errors detected`

Run (Grep): buscar `logService|handleSuccess|handleError|logRow|MAX_ERROR_LOGS` en `app/Jobs/SendDataOsinergmin.php`
Expected: 0 coincidencias.

- [ ] **Step 10: Commit**

```bash
git add app/Jobs/SendDataOsinergmin.php
git commit -m "feat(osinergmin): reportar envíos, descartes y fallos por lote"
```

---

### Task 5: Mininter

**Files:**
- Modify: `app/Jobs/SendDataMininter.php` (archivo completo)

Corrige: un 4xx de contenido se borra (antes quedaba reintentándose para siempre y bloqueaba el `offset 0`); un 2xx distinto de 201 se descarta en el acto en vez de marcarse `error` y borrarse de madrugada; 5xx/red/401/403 se conservan.

- [ ] **Step 1: Reemplazar el archivo**

```php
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
        $tramas = Mininter::offset($this->offset)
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

        $r = (new IntegrationReporter('mininter', $this->userId))->request($payloads);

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
```

- [ ] **Step 2: Sintaxis**

Run: `php -l app/Jobs/SendDataMininter.php`
Expected: `No syntax errors detected`

- [ ] **Step 3: Quitar el log de archivo del despachador**

En `app/Jobs/DispatchMininterJobs.php` borrar las dos sentencias `Log::channel('mininter')->info(...)` (la de "omitido" y la de "Iniciando dispatch"); dejar el `return` del caso omitido. Borrar `use Illuminate\Support\Facades\Log;` si queda sin uso.

`CleanMininterErrorsCommand` se deja: limpia las filas `status='error'` que ya existen; desde ahora no se crean nuevas.

- [ ] **Step 4: Commit**

```bash
git add app/Jobs/SendDataMininter.php app/Jobs/DispatchMininterJobs.php
git commit -m "fix(mininter): borrar solo aceptadas y rechazadas por contenido; conservar fallos de envío"
```

---

### Task 6: WiseTrack

**Files:**
- Modify: `app/Jobs/SendDataWisetrackJob.php` (archivo completo)
- Modify: `app/Jobs/DispatchWisetrackJobs.php` (archivo completo)

Corrige: estados 3 (token) y 6 (error interno) ya no borran; despacho por rango de ids en vez de N jobs con `offset 0` (duplicados y, ahora que hay filas que se conservan, bucles).

- [ ] **Step 1: Reemplazar el despachador**

```php
<?php

namespace App\Jobs;

use CustomFacades\Repositories\UserRepo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Queue;
use Tobuli\Entities\WiseTrack;

class DispatchWisetrackJobs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    const QUEUE_NAME = 'web-services-wisetrack';
    const BATCH_SIZE = 500;

    public function handle()
    {
        // Mientras quede trabajo encolado no se despacha más: evita que dos jobs
        // tomen las mismas filas.
        if (Queue::size(self::QUEUE_NAME) > 0) {
            return;
        }

        $users = UserRepo::getActiveServiceManagers(1, 'wisetrack');

        foreach ($users as $user) {
            $plates = $user->devices()->where('wisetrack', 1)->pluck('plate_number')
                ->map(fn ($plate) => trim($plate))
                ->filter()
                ->values()
                ->all();

            if (empty($plates)) {
                continue;
            }

            $service = $user->services['wisetrack'];

            // Rango de ids por job (no offset): resiste los borrados y las filas
            // que se conservan para reintento.
            WiseTrack::whereIn('patente', $plates)
                ->select('id')
                ->chunkById(self::BATCH_SIZE, function ($rows) use ($service, $plates, $user) {
                    SendDataWisetrackJob::dispatch($rows->first()->id, $rows->last()->id, $service, $plates, $user->id);
                });
        }
    }
}
```

- [ ] **Step 2: Reemplazar el job**

```php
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
        (new IntegrationReporter('wisetrack', $this->userId))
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
        $r = (new IntegrationReporter('wisetrack', $this->userId))->request($tramas);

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
                $r->response($code, (string) $e->getResponse()->getBody());
                $this->fallaLote($r, $tramas, 'Wisetrack respondió HTTP ' . $code);
            } else {
                $this->fallaLote($r, $tramas, 'Sin respuesta de Wisetrack: ' . $e->getMessage());
            }
        } catch (TransferException $e) {
            $this->fallaLote($r, $tramas, 'Sin respuesta de Wisetrack: ' . $e->getMessage());
        }

        $r->flush();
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
```

- [ ] **Step 3: Sintaxis**

Run: `php -l app/Jobs/SendDataWisetrackJob.php` y `php -l app/Jobs/DispatchWisetrackJobs.php`
Expected: `No syntax errors detected` en ambos.

- [ ] **Step 4: Commit**

```bash
git add app/Jobs/SendDataWisetrackJob.php app/Jobs/DispatchWisetrackJobs.php
git commit -m "fix(wisetrack): conservar tramas con error de token/interno y despachar por rango de ids"
```

---

### Task 7: Comsatel

**Files:**
- Modify: `app/Jobs/SendDataComsatelJob.php` (archivo completo)

Corrige: 400/500 dejan de registrarse como `success`; 400 (rechazo) se borra; un fallo de conexión corta la corrida sin abortar el registro; timeouts explícitos.

- [ ] **Step 1: Reemplazar el archivo**

```php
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
        $r = new IntegrationReporter('consatel', $this->userId);

        // IPv4 forzado (autorizan por IP) y timeouts explícitos.
        $client = new Client(['connect_timeout' => 10, 'timeout' => 20, 'force_ip_resolve' => 'v4']);

        $enviadas = [];

        foreach ($positions as $position) {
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

        $r->request($enviadas)->flush();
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
```

- [ ] **Step 2: Sintaxis + despachador**

Run: `php -l app/Jobs/SendDataComsatelJob.php`
Expected: `No syntax errors detected`

En `app/Jobs/DispatchComsatelJobs.php` borrar las sentencias `Log::channel('comsatel')->...;` y el `use ...Log;` si queda sin uso. `php -l` del archivo.

- [ ] **Step 3: Commit**

```bash
git add app/Jobs/SendDataComsatelJob.php app/Jobs/DispatchComsatelJobs.php
git commit -m "fix(comsatel): 400 es descarte, 500 se reintenta y ya no se registra como success"
```

---

### Task 8: Sidersales

**Files:**
- Modify: `app/Jobs/SendDataSidersales.php` (métodos `handle()` y `enviarTrama()`, imports)
- Modify: `app/Jobs/RenewSidersalesToken.php`, `app/Services/Api/SidersalesTokenService.php`, `app/Jobs/DispatchSidersalesJobs.php`

- [ ] **Step 1: Imports**

En `SendDataSidersales.php`: reemplazar `use App\Services\LogService;` por `use Tobuli\Services\Integrations\IntegrationReporter;`, agregar `use GuzzleHttp\Exception\TransferException;`, borrar `use Illuminate\Support\Facades\Log;` y la propiedad `protected $logService;`. Agregar la constante:

```php
    const RETRY_4XX = [401, 403, 408, 429];
```

- [ ] **Step 2: `handle()`**

```php
    public function handle()
    {
        $r = new IntegrationReporter('sidersales', $this->userId);

        try {
            $accessToken = app(SidersalesTokenService::class)->getToken($this->userId, $this->service);
        } catch (\RuntimeException $e) {
            $r->failed(null, null, 'Sin access_token: ' . $e->getMessage(), 0)->flush();
            return;
        }

        // Rango de ids (no offset): resiste los borrados de los jobs en paralelo.
        $tramas = Sidersales::whereBetween('id', [$this->minId, $this->maxId])
            ->whereIn('placa', $this->plates)
            ->with('device')
            ->get();

        // Timeouts explícitos e IPv4 forzado (autorizan por IP).
        $client = new Client([
            'verify'           => false,
            'connect_timeout'  => 10,
            'timeout'          => 30,
            'force_ip_resolve' => 'v4',
        ]);

        $deadline = microtime(true) + ($this->timeout - self::DEADLINE_MARGIN);
        $enviadas = [];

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

        $r->request($enviadas)->flush();
    }
```

- [ ] **Step 3: `enviarTrama()`**

```php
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
```

- [ ] **Step 4: Token**

`app/Jobs/RenewSidersalesToken.php`: reemplazar el `Log::channel('sidersales')->error(...)` del `catch` por:

```php
                (new \Tobuli\Services\Integrations\IntegrationReporter('sidersales', $user->id))
                    ->failed(null, null, 'No se pudo renovar el token: ' . $e->getMessage(), 0)
                    ->flush();
```

`app/Services/Api/SidersalesTokenService.php`: borrar las dos sentencias `Log::channel('sidersales')->...;` (la excepción que se lanza después ya llega al job, que la reporta). Borrar `use ...Log;` si queda sin uso.

`app/Jobs/DispatchSidersalesJobs.php`: borrar todas las sentencias `Log::channel('sidersales')->...;` (5) y el `use` si queda sin uso; mantener los `return`/`continue` que las acompañan.

- [ ] **Step 5: Sintaxis**

Run: `php -l` sobre los 4 archivos.
Expected: `No syntax errors detected` en todos.

- [ ] **Step 6: Commit**

```bash
git add app/Jobs/SendDataSidersales.php app/Jobs/RenewSidersalesToken.php app/Services/Api/SidersalesTokenService.php app/Jobs/DispatchSidersalesJobs.php
git commit -m "feat(sidersales): regla rechazo/fallo y registro por lote"
```

---

### Task 9: EpsCenter

**Files:**
- Modify: `app/Jobs/SendDataEpsCenter.php` (`handle()`, `enviarRegistro()`, imports)
- Modify: `app/Jobs/DispatchEpsCenterJobs.php`

- [ ] **Step 1: Imports**

Reemplazar `use App\Services\LogService;` por `use Tobuli\Services\Integrations\IntegrationReporter;`, agregar `use GuzzleHttp\Exception\TransferException;`, borrar `use Illuminate\Support\Facades\Log;` y `protected $logService;`. Agregar `const RETRY_4XX = [401, 403, 408];` (429 se trata aparte).

- [ ] **Step 2: `handle()` y `enviarRegistro()`**

```php
    public function handle()
    {
        $registros = EpsCenter::whereNotNull('id_transporte')
            ->offset($this->offset)
            ->limit($this->batchSize)
            ->get();

        $r = new IntegrationReporter('epscenter', $this->userId);

        // IPv4 forzado (autorizan por IP) y timeouts explícitos.
        $client = new Client(['verify' => false, 'connect_timeout' => 10, 'timeout' => 20, 'force_ip_resolve' => 'v4']);

        $enviados = [];

        foreach ($registros as $registro) {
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
                $r->request($enviados)->flush();
                $this->release(60);
                return;
            }

            if ($resultado === 'sin_conexion') {
                break;
            }
        }

        $r->request($enviados)->flush();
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
```

- [ ] **Step 3: Despachador y sintaxis**

`app/Jobs/DispatchEpsCenterJobs.php`: borrar las sentencias `Log::channel('epscenter')->...;` y el `use` si queda sin uso.

Run: `php -l` sobre ambos archivos.
Expected: `No syntax errors detected`.

- [ ] **Step 4: Commit**

```bash
git add app/Jobs/SendDataEpsCenter.php app/Jobs/DispatchEpsCenterJobs.php
git commit -m "feat(epscenter): regla rechazo/fallo y registro por lote"
```

---

### Task 10: Unigis

**Files:**
- Modify: `app/Jobs/SendDataUnigisJob.php` (`failed()`, `handle()`, imports)
- Modify: `app/Jobs/DispatchUnigisJobs.php`, `app/Console/PositionsWriter.php`

- [ ] **Step 1: Imports**

Reemplazar `use App\Services\LogService;` por `use Tobuli\Services\Integrations\IntegrationReporter;` y borrar `use Illuminate\Support\Facades\Log;`.

- [ ] **Step 2: `failed()` y `handle()`**

```php
    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('unigis', $this->userId))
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

        $r = new IntegrationReporter('unigis', $this->userId);
        $enviados = [];

        foreach ($rows as $row) {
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
                $r->request($enviados)->response(null, $client->lastResponse())->flush();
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

        $r->request($enviados)->flush();
    }
```

- [ ] **Step 3: Despachador y PositionsWriter**

`app/Jobs/DispatchUnigisJobs.php`: borrar las sentencias `Log::channel('unigis')->...;` (5) y el `use` si queda sin uso.

`app/Console/PositionsWriter.php` línea ~790: reemplazar el bloque

```php
            \Log::channel('unigis')->error('No se pudo encolar la posicion para UNIGIS', [
                'device_id' => $device->id,
                'plate'     => $device->plate_number,
                'message'   => $e->getMessage(),
            ]);
```

por `report($e);`.

- [ ] **Step 4: Sintaxis**

Run: `php -l` sobre los 3 archivos.
Expected: `No syntax errors detected`.

- [ ] **Step 5: Commit**

```bash
git add app/Jobs/SendDataUnigisJob.php app/Jobs/DispatchUnigisJobs.php app/Console/PositionsWriter.php
git commit -m "feat(unigis): registro por lote en logs en vez de archivo"
```

---

### Task 11: Securitas

**Files:**
- Modify: `app/Jobs/SendDataSecuritasJob.php`
- Modify: `app/Jobs/DispatchSecuritasJobs.php`, `app/Console/PositionsWriter.php`

Se mantiene la lógica (200 borra, 401/403 conserva, reintentos con `throw`, bisección en el último intento).

- [ ] **Step 1: Imports y propiedades**

Reemplazar `use App\Services\LogService;` por `use Tobuli\Services\Integrations\IntegrationReporter;`, borrar `use Illuminate\Support\Facades\Log;`. Agregar la propiedad:

```php
    /** @var IntegrationReporter */
    private $reporter;
```

- [ ] **Step 2: `failed()` y `handle()`**

```php
    public function failed(\Throwable $exception)
    {
        (new IntegrationReporter('securitas', $this->userId))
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
        $this->reporter = (new IntegrationReporter('securitas', $this->userId))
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
```

Agregar la propiedad `private $accepted = [];` (ids aceptados) junto a las demás.

- [ ] **Step 3: `post()` y borrar `logDone()`**

```php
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
```

Borrar `requestForLog()`, `logDone()` y la propiedad `$stats` si ya no se usa (comprobar con Grep `stats` en el archivo).

- [ ] **Step 4: Despachador y PositionsWriter**

`app/Jobs/DispatchSecuritasJobs.php`: borrar las sentencias `Log::channel('securitas')->...;` y el `use` si queda sin uso.

`app/Console/PositionsWriter.php` línea ~815: reemplazar el `\Log::channel('securitas')->error(...)` del `catch` por `report($e);`.

- [ ] **Step 5: Sintaxis**

Run: `php -l` sobre los 3 archivos.
Expected: `No syntax errors detected`.

- [ ] **Step 6: Commit**

```bash
git add app/Jobs/SendDataSecuritasJob.php app/Jobs/DispatchSecuritasJobs.php app/Console/PositionsWriter.php
git commit -m "feat(securitas): registro por lote en logs en vez de archivo"
```

---

### Task 12: Quitar LogService y los canales de archivo

**Files:**
- Delete: `app/Services/LogService.php`
- Modify: `config/logging.php`, `app/Jobs/DispatchOsinergminJobs.php`, `app/Jobs/DispatchSutranJobs.php`

- [ ] **Step 1: Despachadores restantes**

En `DispatchOsinergminJobs.php` (2) y `DispatchSutranJobs.php` (6) borrar las sentencias `Log::channel('<integración>')->...;` y el `use ...Log;` si queda sin uso. Mantener los `return`/`continue` asociados.

- [ ] **Step 2: Comprobar que no queda nada**

Run (Grep): `LogService|Log::channel\('(sutran|osinergmin|comsatel|mininter|wisetrack|epscenter|unigis|securitas|sidersales)'\)` en `app/` y `Tobuli/`
Expected: solo `app/Services/LogService.php`.

- [ ] **Step 3: Borrar**

Borrar `app/Services/LogService.php`. En `config/logging.php` borrar los bloques de canal `osinergmin`, `sutran`, `comsatel`, `mininter`, `wisetrack`, `sidersales`, `unigis`, `securitas`, `epscenter` (líneas ~100-170; comprobar que no hay otro canal intercalado antes de borrar).

- [ ] **Step 4: Verificar arranque**

Run: `php artisan config:clear` y `php artisan route:list --name=objects.logs`
Expected: sin errores; lista la ruta.

Run: `php -l` sobre los dos despachadores.

- [ ] **Step 5: Commit**

```bash
git add -A app/Services/LogService.php config/logging.php app/Jobs/DispatchOsinergminJobs.php app/Jobs/DispatchSutranJobs.php
git commit -m "refactor(integraciones): quitar LogService y los logs en archivo de integraciones"
```

---

### Task 13: QueueMonitor

**Files:**
- Create: `Tobuli/Services/Integrations/QueueMonitor.php`
- Modify: `app/Providers/AppServiceProvider.php`

- [ ] **Step 1: Crear el monitor**

```php
<?php

namespace Tobuli\Services\Integrations;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/**
 * Estado de las colas de reenvío visto desde la web, sin supervisorctl.
 *
 * - Latido: cada worker, en cada vuelta (aunque esté ocioso), deja su marca en
 *   el hash qmon:workers:{cola}. Un worker con un job largo no late mientras lo
 *   procesa: por eso un job "en ejecución" cuenta como worker vivo.
 * - Contadores: jobs ok por minuto (2 h) y fallidos por hora (25 h).
 * - Tamaños: las listas/zsets que usa el driver redis de Laravel (sin prefijo).
 */
class QueueMonitor
{
    /** Cola => integración (null = despachadores / general). */
    public const QUEUES = [
        'default'                 => null,
        'web-services'            => null,
        'web-services-osinergmin' => 'osinergmin',
        'web-services-sutran'     => 'mtc',
        'web-services-mininter'   => 'mininter',
        'web-services-comsatel'   => 'consatel',
        'web-services-wisetrack'  => 'wisetrack',
        'web-services-sidersales' => 'sidersales',
        'web-services-epscenter'  => 'epscenter',
        'web-services-unigis'     => 'unigis',
        'web-services-securitas'  => 'securitas',
    ];

    const WORKER_TTL = 90;
    const BEAT_EVERY = 15;

    private static array $lastBeat = [];

    public static function listen(): void
    {
        Queue::looping(function (Looping $event) {
            foreach (explode(',', (string) $event->queue) as $queue) {
                self::beat(trim($queue));
            }
        });

        Queue::after(function (JobProcessed $event) {
            self::safe(function () use ($event) {
                $queue = $event->job->getQueue();
                $redis = Redis::connection();
                $key = 'qmon:ok:' . $queue . ':' . now()->format('YmdHi');
                $redis->incr($key);
                $redis->expire($key, 7200);
                $redis->set('qmon:last_ok:' . $queue, time());
                self::beat($queue);
            });
        });

        Queue::failing(function (JobFailed $event) {
            self::safe(function () use ($event) {
                $key = 'qmon:fail:' . $event->job->getQueue() . ':' . now()->format('YmdH');
                $redis = Redis::connection();
                $redis->incr($key);
                $redis->expire($key, 90000);
            });
        });
    }

    private static function beat(string $queue): void
    {
        if ($queue === '' || (self::$lastBeat[$queue] ?? 0) > time() - self::BEAT_EVERY) {
            return;
        }

        self::$lastBeat[$queue] = time();

        self::safe(function () use ($queue) {
            Redis::connection()->hset('qmon:workers:' . $queue, gethostname() . ':' . getmypid(), time());
        });
    }

    /** Foto de todas las colas para el panel. */
    public function snapshot(): array
    {
        $salida = [];

        foreach (self::QUEUES as $queue => $integration) {
            try {
                $salida[] = $this->queue($queue, $integration);
            } catch (\Throwable $e) {
                $salida[] = ['queue' => $queue, 'integration' => $integration, 'status' => 'sin_datos', 'error' => $e->getMessage()];
            }
        }

        return $salida;
    }

    private function queue(string $queue, ?string $integration): array
    {
        $redis = Redis::connection();
        $now = time();

        $waiting = (int) $redis->llen('queues:' . $queue);
        $reserved = (int) $redis->zcard('queues:' . $queue . ':reserved');
        $delayed = (int) $redis->zcard('queues:' . $queue . ':delayed');
        // Reservas vencidas: el job superó retry_after sin terminar
        $stuck = (int) $redis->zcount('queues:' . $queue . ':reserved', '-inf', (string) $now);

        $workers = 0;
        foreach ((array) $redis->hgetall('qmon:workers:' . $queue) as $worker => $ts) {
            if ((int) $ts >= $now - self::WORKER_TTL) {
                $workers++;
            } else {
                $redis->hdel('qmon:workers:' . $queue, [$worker]);
            }
        }

        $minutos = [];
        for ($i = 0; $i < 60; $i++) {
            $minutos[] = 'qmon:ok:' . $queue . ':' . date('YmdHi', $now - $i * 60);
        }
        $processed = array_sum(array_map('intval', (array) $redis->mget($minutos)));

        $horas = [];
        for ($i = 0; $i < 24; $i++) {
            $horas[] = 'qmon:fail:' . $queue . ':' . date('YmdH', $now - $i * 3600);
        }
        $fallas = array_map('intval', (array) $redis->mget($horas));
        $failed24 = array_sum($fallas);
        $failed1 = $fallas[0] ?? 0;

        $lastOk = $redis->get('qmon:last_ok:' . $queue);

        return [
            'queue'          => $queue,
            'integration'    => $integration,
            'workers'        => $workers,
            'waiting'        => $waiting,
            'reserved'       => $reserved,
            'delayed'        => $delayed,
            'stuck'          => $stuck,
            'processed_1h'   => $processed,
            'failed_24h'     => $failed24,
            'last_ok_at'     => $lastOk ? date('Y-m-d H:i:s', (int) $lastOk) : null,
            'status'         => self::status($workers, $waiting, $reserved, $delayed, $stuck, $failed1),
        ];
    }

    public static function status(int $workers, int $waiting, int $reserved, int $delayed, int $stuck, int $failed1h): string
    {
        if ($stuck > 0) {
            return 'atascada';
        }

        if ($workers === 0 && $reserved === 0 && $waiting > 0) {
            return 'detenida';
        }

        if ($delayed > 0 || $failed1h > 0) {
            return 'reintentando';
        }

        if ($waiting > 0 || $reserved > 0) {
            return 'corriendo';
        }

        return $workers > 0 ? 'inactiva' : 'sin_worker';
    }

    private static function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            // El monitor nunca debe tumbar un worker.
        }
    }
}
```

- [ ] **Step 2: Registrar en el provider**

En `app/Providers/AppServiceProvider.php`, al final de `boot()`:

```php
        \Tobuli\Services\Integrations\QueueMonitor::listen();
```

- [ ] **Step 3: Verificar**

Run (terminal aparte, en segundo plano): `php artisan queue:work redis --queue=web-services-mininter --sleep=3 --max-time=40`

Mientras corre, `%TEMP%\probe.php`:

```php
print_r((new Tobuli\Services\Integrations\QueueMonitor)->snapshot());
```

Expected: la entrada `web-services-mininter` con `workers => 1` y `status => inactiva` (o `corriendo`). Las demás con `workers => 0`. Al terminar el worker y pasar 90 s, `workers => 0`.

- [ ] **Step 4: Commit**

```bash
git add Tobuli/Services/Integrations/QueueMonitor.php app/Providers/AppServiceProvider.php
git commit -m "feat(integraciones): QueueMonitor (latido de workers y estado de colas en Redis)"
```

---

### Task 14: IntegrationStatusService — EpsCenter, última posición, sin transmisión

**Files:**
- Modify: `Tobuli/Services/IntegrationStatusService.php`
- Modify: `app/Console/Kernel.php`

- [ ] **Step 1: MAPA y umbral**

Agregar a `MAPA`: `'epscenter'  => 'epscenter',`. Agregar la constante:

```php
    /** Minutos sin posición para marcar «sin transmisión». */
    public const SIN_TX_MIN = 60;
```

- [ ] **Step 2: Última posición en `refresh()`**

Después de calcular `$cola` (dentro del `foreach`), agregar:

```php
            $posiciones = DB::table('devices')
                ->leftJoin('traccar_devices', 'devices.traccar_device_id', '=', 'traccar_devices.id')
                ->whereIn('devices.id', $obligados)
                ->pluck('traccar_devices.server_time', 'devices.id');
```

En `$filas[] = [...]` agregar `'last_position_at' => $posiciones->get($deviceId),` y en el `upsert` agregar `'last_position_at'` a la lista de columnas a actualizar.

- [ ] **Step 3: Semáforo**

```php
    public static function semaforo(?int $pending, $oldestAt, $lastPositionAt = null): string
    {
        if (! $pending) {
            if ($lastPositionAt && now()->diffInMinutes(\Carbon\Carbon::parse($lastPositionAt)) >= self::SIN_TX_MIN) {
                return 'sin_transmision';
            }

            return 'ok';
        }

        if (! $oldestAt) {
            return 'aviso';
        }

        $minutos = now()->diffInMinutes(\Carbon\Carbon::parse($oldestAt));

        if ($minutos >= self::CRITICO_MIN) {
            return 'critico';
        }

        if ($minutos >= self::AVISO_MIN) {
            return 'aviso';
        }

        return 'curso';
    }
```

Actualizar el docblock con el nuevo estado.

- [ ] **Step 4: Cada 2 minutos**

En `app/Console/Kernel.php` cambiar:

```php
        $schedule->command('integrations:status')->everyTenMinutes()->withoutOverlapping();
```

por

```php
        $schedule->command('integrations:status')->everyTwoMinutes()->withoutOverlapping();
```

- [ ] **Step 5: Verificar**

Run: `php artisan integrations:status`
Expected: lista de integraciones (incluye `epscenter` si hay vehículos con la bandera) y "Resumen actualizado en N ms".

`%TEMP%\probe.php`:

```php
print_r(Illuminate\Support\Facades\DB::table('integration_status')->whereNotNull('last_position_at')->limit(3)->get(['device_id', 'integration', 'last_position_at'])->toArray());
```

Expected: filas con `last_position_at` poblado (si en dev hay `traccar_devices.server_time`).

- [ ] **Step 6: Commit**

```bash
git add Tobuli/Services/IntegrationStatusService.php app/Console/Kernel.php
git commit -m "feat(integraciones): EpsCenter, última posición y estado sin transmisión; refresco cada 2 min"
```

---

### Task 15: Textos

**Files:**
- Modify: `resources/lang/es/admin.php`, `resources/lang/en/admin.php`

- [ ] **Step 1: Agregar claves**

En `es/admin.php`, debajo de `'integrations_thresholds' => ...`:

```php
    'status_sin_transmision' => 'Sin transmisión',
    'status_con_rechazos' => 'Con rechazos',
    'integrations_alerts' => 'Alertas',
    'integrations_queues' => 'Colas',
    'integrations_vehicles' => 'Vehículos',
    'queue' => 'Cola',
    'workers' => 'Workers',
    'queue_waiting' => 'En espera',
    'queue_running' => 'En ejecución',
    'queue_delayed' => 'Retrasados',
    'queue_last_ok' => 'Último job ok',
    'queue_processed_1h' => 'Procesados 1 h',
    'queue_failed_24h' => 'Fallidos 24 h',
    'queue_corriendo' => 'Corriendo',
    'queue_inactiva' => 'Inactiva',
    'queue_detenida' => 'Worker detenido',
    'queue_atascada' => 'Atascada',
    'queue_reintentando' => 'Reintentando',
    'queue_sin_worker' => 'Sin worker',
    'queue_sin_datos' => 'Sin datos',
    'last_success' => 'Último envío ok',
    'last_problem' => 'Último error / descarte',
    'last_position' => 'Última transmisión',
    'sent_today' => 'Enviadas hoy',
    'discarded_today' => 'Descartadas hoy',
    'errors_today' => 'Errores hoy',
    'view_logs' => 'Ver logs',
    'alert_no_success' => ':integration: sin envíos aceptados desde :since (:pending tramas pendientes).',
    'alert_last_error' => ':integration: último error hace :min min — :error',
    'alert_discards' => ':integration: :count tramas descartadas hoy (último motivo: :reason).',
    'alert_queue' => 'Cola :queue: :status.',
    'clear_logs' => 'Vaciar logs',
    'clear_logs_confirm' => '¿Vaciar los logs seleccionados? No se puede deshacer.',
    'logs_cleared' => 'Logs eliminados: :count.',
```

En `en/admin.php`, debajo de su `'integrations_thresholds'`:

```php
    'status_sin_transmision' => 'Not transmitting',
    'status_con_rechazos' => 'With rejections',
    'integrations_alerts' => 'Alerts',
    'integrations_queues' => 'Queues',
    'integrations_vehicles' => 'Vehicles',
    'queue' => 'Queue',
    'workers' => 'Workers',
    'queue_waiting' => 'Waiting',
    'queue_running' => 'Running',
    'queue_delayed' => 'Delayed',
    'queue_last_ok' => 'Last ok job',
    'queue_processed_1h' => 'Processed 1 h',
    'queue_failed_24h' => 'Failed 24 h',
    'queue_corriendo' => 'Running',
    'queue_inactiva' => 'Idle',
    'queue_detenida' => 'Worker stopped',
    'queue_atascada' => 'Stuck',
    'queue_reintentando' => 'Retrying',
    'queue_sin_worker' => 'No worker',
    'queue_sin_datos' => 'No data',
    'last_success' => 'Last ok send',
    'last_problem' => 'Last error / discard',
    'last_position' => 'Last transmission',
    'sent_today' => 'Sent today',
    'discarded_today' => 'Discarded today',
    'errors_today' => 'Errors today',
    'view_logs' => 'View logs',
    'alert_no_success' => ':integration: no accepted sends since :since (:pending pending frames).',
    'alert_last_error' => ':integration: last error :min min ago — :error',
    'alert_discards' => ':integration: :count frames discarded today (last reason: :reason).',
    'alert_queue' => 'Queue :queue: :status.',
    'clear_logs' => 'Clear logs',
    'clear_logs_confirm' => 'Clear the selected logs? This cannot be undone.',
    'logs_cleared' => 'Logs deleted: :count.',
```

- [ ] **Step 2: Sintaxis y commit**

Run: `php -l resources/lang/es/admin.php` y `php -l resources/lang/en/admin.php`

```bash
git add resources/lang/es/admin.php resources/lang/en/admin.php
git commit -m "feat(integraciones): textos del monitor"
```

---

### Task 16: Controlador del panel

**Files:**
- Modify: `app/Http/Controllers/Admin/IntegrationsStatusController.php` (archivo completo)

- [ ] **Step 1: Reemplazar el archivo**

```php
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

    public function index(Request $request)
    {
        $integracion = (string) $request->get('search_integration', '');
        $estado = (string) $request->get('search_status', '');

        $stats = $this->stats();
        $filas = $this->filas($stats['devices']);
        $resumen = $this->resumen($filas, $stats['integrations']);
        $colas = (new QueueMonitor())->snapshot();

        $items = array_filter($filas, function ($f) use ($integracion, $estado) {
            if ($integracion !== '' && $f['integration'] !== $integracion) {
                return false;
            }

            if ($estado === 'failing') {
                return ! in_array($f['status'], ['ok', 'curso'], true);
            }

            return $estado === '' || $f['status'] === $estado;
        });

        $integraciones = [];
        foreach (array_keys($resumen) as $clave) {
            $integraciones[$clave] = $clave;
        }

        $calculado = DB::table('integration_status')->max('computed_at');

        $data = [
            'items'         => array_values($items),
            'resumen'       => array_values($resumen),
            'colas'         => $colas,
            'fallidos'      => $this->fallidosPorCola($colas),
            'alertas'       => $this->alertas($resumen, $colas),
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

    /** Una fila por vehículo e integración, con su semáforo ya resuelto. */
    private function filas(array $stats): array
    {
        $filas = DB::table('integration_status AS s')
            ->join('devices AS d', 'd.id', '=', 's.device_id')
            ->select([
                's.device_id', 's.integration', 's.pending', 's.oldest_at',
                's.last_at', 's.last_position_at', 'd.name', 'd.plate_number',
            ])
            ->orderBy('s.pending', 'desc')
            ->orderBy('d.name')
            ->limit(2000)
            ->get();

        $salida = [];

        foreach ($filas as $f) {
            $st = $stats[$f->device_id . '|' . $f->integration] ?? null;
            $status = IntegrationStatusService::semaforo((int) $f->pending, $f->oldest_at, $f->last_position_at);

            if ($status === 'ok' && $st && $st['discarded'] > 0) {
                $status = 'con_rechazos';
            }

            // El problema más reciente: error o descarte
            $problema = null;
            if ($st && ($st['last_error_at'] || $st['last_discard_at'])) {
                $problema = ($st['last_error_at'] > $st['last_discard_at'])
                    ? ['tipo' => 'error', 'at' => $st['last_error_at'], 'motivo' => $st['last_error']]
                    : ['tipo' => 'descarte', 'at' => $st['last_discard_at'], 'motivo' => $st['last_discard']];
                $problema['at'] = Formatter::time()->human($problema['at']);
            }

            $salida[] = [
                'device_id'    => (int) $f->device_id,
                'name'         => (string) $f->name,
                'plate'        => (string) ($f->plate_number ?? ''),
                'integration'  => (string) $f->integration,
                'pending'      => (int) $f->pending,
                'oldest_at'    => $f->oldest_at ? Formatter::time()->human($f->oldest_at) : null,
                'last_position' => $f->last_position_at ? Formatter::time()->human($f->last_position_at) : null,
                'last_success' => ($st && $st['last_success']) ? Formatter::time()->human($st['last_success']) : null,
                'sent'         => $st['sent'] ?? 0,
                'discarded'    => $st['discarded'] ?? 0,
                'errors'       => $st['errors'] ?? 0,
                'problema'     => $problema,
                'status'       => $status,
            ];
        }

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
                $alertas[] = ['nivel' => 'danger', 'texto' => trans('admin.alert_no_success', [
                    'integration' => $r['integration'],
                    'since'       => $r['last_success'] ?: '—',
                    'pending'     => number_format($r['pending']),
                ])];
            }

            if ($r['last_error_at_raw']) {
                $min = Carbon::parse($r['last_error_at_raw'])->diffInMinutes($ahora);

                if ($min < self::ERROR_RECIENTE_MIN && (! $exito || $exito->lt(Carbon::parse($r['last_error_at_raw'])))) {
                    $alertas[] = ['nivel' => 'warning', 'texto' => trans('admin.alert_last_error', [
                        'integration' => $r['integration'], 'min' => $min, 'error' => $r['last_error'],
                    ])];
                }
            }

            if ($r['discarded'] > 0) {
                $alertas[] = ['nivel' => 'info', 'texto' => trans('admin.alert_discards', [
                    'integration' => $r['integration'],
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
```

- [ ] **Step 2: Sintaxis y commit**

Run: `php -l app/Http/Controllers/Admin/IntegrationsStatusController.php`

```bash
git add app/Http/Controllers/Admin/IntegrationsStatusController.php
git commit -m "feat(integraciones): controlador del panel con stats de envío, colas y alertas"
```

---

### Task 17: Vistas del panel

**Files:**
- Modify: `Tobuli/Views/Admin/IntegrationsStatus/index.blade.php` (archivo completo)
- Modify: `Tobuli/Views/Admin/IntegrationsStatus/table.blade.php` (archivo completo)

Todo lo que cambia (alertas, resumen, colas, vehículos) va en `table.blade.php`, que es lo que `tables.js` recarga cada 30 s.

- [ ] **Step 1: `index.blade.php`**

```blade
@extends('admin::Layouts.default')

@section('content')
    <div class="panel panel-default" id="table_integrations_status">

        <div class="panel-heading">
            <div class="panel-title">
                {{ trans('admin.integrations_status') }}
                @if ($calculado)
                    <small class="text-muted">· {{ trans('front.last_update') }}: {{ $calculado }}</small>
                @endif
            </div>

            <div class="panel-form">
                <div class="form-group" style="width: 200px">
                    {!! Form::select('search_integration', ['' => trans('front.all')] + $integraciones, request('search_integration'), [
                            'class' => 'form-control',
                            'title' => trans('admin.integration'),
                            'data-filter' => 'true']) !!}
                </div>
                <div class="form-group" style="width: 200px">
                    {!! Form::select('search_status', [
                            ''                => trans('front.all'),
                            'failing'         => trans('admin.only_failing'),
                            'critico'         => trans('admin.status_critico'),
                            'aviso'           => trans('admin.status_aviso'),
                            'sin_transmision' => trans('admin.status_sin_transmision'),
                            'con_rechazos'    => trans('admin.status_con_rechazos'),
                        ], request('search_status'), [
                            'class' => 'form-control',
                            'data-filter' => 'true']) !!}
                </div>
            </div>
        </div>

        <div class="panel-body" data-table>
            @include('admin::IntegrationsStatus.table')
        </div>
    </div>
@stop

@section('javascript')
    <script>
        tables.set_config('table_integrations_status', {
            url: '{{ route('admin.integrations_status.index') }}'
        });

        // Refresco automático (conserva los filtros: tables.get los lee del panel)
        setInterval(function () {
            if (! document.hidden) {
                tables.get('table_integrations_status');
            }
        }, 30000);

        $(document).on('click', '[data-toggle-failed]', function () {
            $('[data-failed="' + $(this).data('toggle-failed') + '"]').toggle();
        });
    </script>
@stop
```

- [ ] **Step 2: `table.blade.php`**

```blade
@php
    $etiquetas = [
        'ok'              => ['default', trans('admin.status_ok')],
        'curso'           => ['info', trans('admin.status_curso')],
        'aviso'           => ['warning', trans('admin.status_aviso')],
        'critico'         => ['danger', trans('admin.status_critico')],
        'sin_transmision' => ['default', trans('admin.status_sin_transmision')],
        'con_rechazos'    => ['warning', trans('admin.status_con_rechazos')],
    ];
    $colaEtiqueta = [
        'corriendo'    => 'success',
        'inactiva'     => 'default',
        'detenida'     => 'danger',
        'atascada'     => 'danger',
        'reintentando' => 'warning',
        'sin_worker'   => 'default',
        'sin_datos'    => 'default',
    ];
@endphp

{{-- 1. Alertas --}}
@foreach ($alertas as $a)
    <div class="alert alert-{{ $a['nivel'] }}" style="margin-bottom: 6px; padding: 8px 12px;">{{ $a['texto'] }}</div>
@endforeach

{{-- 2. Integraciones --}}
<h5><strong>{{ trans('admin.integration') }}</strong></h5>
<div class="table-responsive">
    <table class="table table-list">
        <thead>
            <tr>
                {!! tableHeader(trans('admin.integration')) !!}
                {!! tableHeader(trans('front.objects')) !!}
                {!! tableHeader(trans('admin.status_ok')) !!}
                {!! tableHeader(trans('admin.status_curso')) !!}
                {!! tableHeader(trans('admin.status_aviso')) !!}
                {!! tableHeader(trans('admin.status_critico')) !!}
                {!! tableHeader(trans('admin.status_sin_transmision')) !!}
                {!! tableHeader(trans('admin.pending_frames')) !!}
                {!! tableHeader(trans('admin.last_success')) !!}
                {!! tableHeader(trans('admin.sent_today')) !!}
                {!! tableHeader(trans('admin.discarded_today')) !!}
                {!! tableHeader(trans('admin.errors_today')) !!}
                {!! tableHeader('') !!}
            </tr>
        </thead>
        <tbody>
            @forelse ($resumen as $r)
                <tr>
                    <td><strong>{{ $r['integration'] }}</strong></td>
                    <td>{{ $r['devices'] }}</td>
                    <td>{{ $r['ok'] + $r['con_rechazos'] }}</td>
                    <td>{{ $r['curso'] }}</td>
                    <td>@if ($r['aviso'])<span class="label label-warning">{{ $r['aviso'] }}</span>@else 0 @endif</td>
                    <td>@if ($r['critico'])<span class="label label-danger">{{ $r['critico'] }}</span>@else 0 @endif</td>
                    <td>{{ $r['sin_transmision'] }}</td>
                    <td>{{ number_format($r['pending']) }}</td>
                    <td>{{ $r['last_success'] ?: '—' }}</td>
                    <td>{{ number_format($r['sent']) }}</td>
                    <td>@if ($r['discarded'])<span class="label label-warning" title="{{ $r['last_discard'] }}">{{ number_format($r['discarded']) }}</span>@else 0 @endif</td>
                    <td>@if ($r['errors'])<span class="label label-danger" title="{{ $r['last_error'] }}">{{ number_format($r['errors']) }}</span>@else 0 @endif</td>
                    <td>
                        <a href="{{ route('admin.objects.logs', ['service_name' => $r['service_name']]) }}" target="_blank">
                            {{ trans('admin.view_logs') }}
                        </a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="13">{{ trans('admin.no_integrations_active') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- 3. Colas --}}
<h5><strong>{{ trans('admin.integrations_queues') }}</strong></h5>
<div class="table-responsive">
    <table class="table table-list">
        <thead>
            <tr>
                {!! tableHeader(trans('admin.queue')) !!}
                {!! tableHeader(trans('admin.workers')) !!}
                {!! tableHeader(trans('admin.queue_waiting')) !!}
                {!! tableHeader(trans('admin.queue_running')) !!}
                {!! tableHeader(trans('admin.queue_delayed')) !!}
                {!! tableHeader(trans('admin.queue_last_ok')) !!}
                {!! tableHeader(trans('admin.queue_processed_1h')) !!}
                {!! tableHeader(trans('admin.queue_failed_24h')) !!}
                {!! tableHeader(trans('front.status')) !!}
            </tr>
        </thead>
        <tbody>
            @foreach ($colas as $c)
                <tr>
                    <td>{{ $c['queue'] }}</td>
                    <td>{{ $c['workers'] ?? '—' }}</td>
                    <td>{{ $c['waiting'] ?? '—' }}</td>
                    <td>{{ $c['reserved'] ?? '—' }}</td>
                    <td>{{ $c['delayed'] ?? '—' }}</td>
                    <td>{{ $c['last_ok_at'] ?? '—' }}</td>
                    <td>{{ $c['processed_1h'] ?? '—' }}</td>
                    <td>
                        @if (! empty($c['failed_24h']))
                            <a href="javascript:" data-toggle-failed="{{ $c['queue'] }}">{{ $c['failed_24h'] }}</a>
                        @else
                            0
                        @endif
                    </td>
                    <td>
                        <span class="label label-{{ $colaEtiqueta[$c['status']] ?? 'default' }}">
                            {{ trans('admin.queue_' . $c['status']) }}
                        </span>
                    </td>
                </tr>
                @foreach ($fallidos[$c['queue']] ?? [] as $f)
                    <tr data-failed="{{ $c['queue'] }}" style="display: none;" class="text-muted">
                        <td colspan="2">↳ {{ $f['job'] }}</td>
                        <td colspan="2">{{ $f['failed_at'] }}</td>
                        <td colspan="5"><small>{{ $f['error'] }}</small></td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</div>

{{-- 4. Vehículos --}}
<h5><strong>{{ trans('admin.integrations_vehicles') }}</strong></h5>
<div class="table-responsive">
    <table class="table table-list">
        <thead>
            <tr>
                {!! tableHeader(trans('validation.attributes.name')) !!}
                {!! tableHeader(trans('validation.attributes.plate_number')) !!}
                {!! tableHeader(trans('admin.integration')) !!}
                {!! tableHeader(trans('admin.pending_frames')) !!}
                {!! tableHeader(trans('admin.oldest_pending')) !!}
                {!! tableHeader(trans('admin.last_success')) !!}
                {!! tableHeader(trans('admin.last_problem')) !!}
                {!! tableHeader(trans('admin.last_position')) !!}
                {!! tableHeader(trans('front.status')) !!}
            </tr>
        </thead>
        <tbody>
            @forelse ($items as $item)
                @php
                    [$clase, $texto] = $etiquetas[$item['status']] ?? ['default', $item['status']];
                @endphp
                <tr>
                    <td>{{ $item['name'] }}</td>
                    <td>{{ $item['plate'] }}</td>
                    <td>{{ $item['integration'] }}</td>
                    <td>{{ number_format($item['pending']) }}</td>
                    <td>{{ $item['oldest_at'] ?: '—' }}</td>
                    <td>{{ $item['last_success'] ?: '—' }}</td>
                    <td>
                        @if ($item['problema'])
                            <span class="label label-{{ $item['problema']['tipo'] === 'error' ? 'danger' : 'warning' }}"
                                  title="{{ $item['problema']['motivo'] }}">
                                {{ $item['problema']['tipo'] }}
                            </span>
                            <small>{{ $item['problema']['at'] }} — {{ \Illuminate\Support\Str::limit($item['problema']['motivo'], 60) }}</small>
                        @else
                            —
                        @endif
                    </td>
                    <td>{{ $item['last_position'] ?: '—' }}</td>
                    <td><span class="label label-{{ $clase }}">{{ $texto }}</span></td>
                </tr>
            @empty
                <tr><td colspan="9">{{ trans('front.nothing_found_request') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<p class="text-muted" style="margin: 6px 2px 0;">
    {{ trans('admin.integrations_thresholds', ['aviso' => $umbrales['aviso'], 'critico' => $umbrales['critico']]) }}
</p>
```

- [ ] **Step 3: Ver en el navegador**

Levantar la app de dev (Laragon) y abrir `/admin/integrations_status` con un admin. Comprobar:
- se ven las cuatro secciones; sin errores en consola (`read_console_messages`) ni 500 en la petición AJAX;
- cambiar el filtro de estado recarga la tabla;
- a los 30 s se dispara sola una petición AJAX (`read_network_requests`);
- con fallidos en alguna cola, el clic en el número despliega las filas.

- [ ] **Step 4: Commit**

```bash
git add Tobuli/Views/Admin/IntegrationsStatus/index.blade.php Tobuli/Views/Admin/IntegrationsStatus/table.blade.php
git commit -m "feat(integraciones): panel con alertas, colas, stats de envío y refresco automático"
```

---

### Task 18: WebService Logs — columnas, filtros y «Vaciar logs»

**Files:**
- Modify: `app/Http/Controllers/Admin/ObjectsController.php` (método `logs()` + nuevo `clearLogs()`)
- Modify: `routes/web.php:736`
- Modify: `Tobuli/Views/Admin/Objects/logs/index.blade.php`, `table.blade.php`

- [ ] **Step 1: Controlador**

Reemplazar `logs()` y agregar `clearLogs()`:

```php
    public function logs()
    {
        if (! $this->user->isAdmin() && ! $this->user->perm('webservice_logs', 'view')) {
            throw new AuthorizationException(trans('front.dont_have_permission'));
        }

        $input = array_merge(['limit' => 25], request()->input());

        $sort = $input['sorting'] ?? ['sort_by' => 'id', 'sort' => 'desc'];

        $items = WebservicesLogs::query()
            ->select(['logs.*'])
            ->with('user')
            ->when($input['service_name'] ?? null, fn ($q, $v) => $q->where('logs.service_name', $v))
            ->when($input['status'] ?? null, fn ($q, $v) => $q->where('logs.status', $v))
            ->search($input['search_phrase'] ?? '')
            ->toPaginator($input['limit'], $sort['sort_by'], $sort['sort']);

        $section = $this->section;
        $servicios = array_combine(
            array_values(IntegrationReporter::SERVICE_NAMES),
            array_values(IntegrationReporter::SERVICE_NAMES)
        );

        return View::make('admin::' . ucfirst($this->section) . '.logs.' . (Request::ajax() ? 'table' : 'index'))
            ->with(compact('items', 'section', 'servicios'));
    }

    /** Vacía la tabla `logs`: toda, o solo un servicio. Solo admin. */
    public function clearLogs()
    {
        if (! $this->user->isAdmin()) {
            throw new AuthorizationException(trans('front.dont_have_permission'));
        }

        $servicio = (string) request()->input('service_name', '');

        if ($servicio === '') {
            $total = DB::table('logs')->count();
            DB::table('logs')->truncate();
        } else {
            $total = 0;
            do {
                $borradas = DB::table('logs')->where('service_name', $servicio)->limit(5000)->delete();
                $total += $borradas;
            } while ($borradas > 0);
        }

        return redirect()->route('admin.objects.logs')
            ->with('messages', [trans('admin.logs_cleared', ['count' => number_format($total)])]);
    }
```

Agregar los imports si faltan: `use Illuminate\Support\Facades\DB;` y `use Tobuli\Services\Integrations\IntegrationReporter;`.

- [ ] **Step 2: Ruta**

En `routes/web.php`, debajo de la línea de `objects.logs`:

```php
        Route::post('objects/logs/clear', ['as' => 'objects.logs.clear', 'uses' => 'ObjectsController@clearLogs']);
```

Run: `php artisan route:list --name=objects.logs`
Expected: aparecen `admin.objects.logs` y `admin.objects.logs.clear`.

- [ ] **Step 3: `logs/index.blade.php`**

Reemplazar el bloque `<ul class="nav nav-tabs nav-icons pull-right">…</ul>` (el de bulk delete, que apunta a dispositivos y no aplica aquí) y el `panel-form` por:

```blade
            @if (Auth::User()->isAdmin())
                {!! Form::open(['route' => 'admin.objects.logs.clear', 'method' => 'POST', 'class' => 'pull-right form-inline',
                                'onsubmit' => "return confirm('" . e(trans('admin.clear_logs_confirm')) . "')"]) !!}
                    {!! Form::select('service_name', ['' => trans('front.all')] + $servicios, null, ['class' => 'form-control input-sm']) !!}
                    <button type="submit" class="btn btn-danger btn-sm">
                        <i class="fa fa-trash"></i> {{ trans('admin.clear_logs') }}
                    </button>
                {!! Form::close() !!}
            @endif

            <div class="panel-title"><i class="icon device"></i> Web Service Logs</div>

            <div class="panel-form">
                <div class="form-group search">
                    {!! Form::text('search_phrase', null, [
                        'class' => 'form-control',
                        'placeholder' => trans('admin.search_it'),
                        'data-filter' => 'true',
                    ]) !!}
                </div>
                <div class="form-group" style="width: 180px">
                    {!! Form::select('service_name', ['' => trans('front.all')] + $servicios, request('service_name'), [
                        'class' => 'form-control', 'data-filter' => 'true']) !!}
                </div>
                <div class="form-group" style="width: 150px">
                    {!! Form::select('status', ['' => trans('front.all'), 'success' => 'success', 'partial' => 'partial',
                                                'rejected' => 'rejected', 'error' => 'error'], request('status'), [
                        'class' => 'form-control', 'data-filter' => 'true']) !!}
                </div>
            </div>
```

En el `<script>`, cambiar `url: '{{ route("admin.{$section}.logs") }}'` por `url: '{{ request()->fullUrl() }}'` (para que el enlace «Ver logs» del panel abra ya filtrado) y borrar los bloques `do_destroy`, `logs_delete_modal_callback` y el handler `bulk_delete_object` (eran de dispositivos).

- [ ] **Step 4: `logs/table.blade.php`**

Cabecera: reemplazar las columnas `JSON ENVIADO`, `RESPUESTA` y `STATUS` por:

```blade
                {!! tableHeader('TRAMAS') !!}
                {!! tableHeader('OK / RECH. / ERR.') !!}
                {!! tableHeader('HTTP') !!}
                {!! tableHeader('ERROR') !!}
                {!! tableHeader('DETALLE') !!}
                {!! tableHeaderSort($items->sorting, 'logs.status', 'STATUS') !!}
```

Cuerpo: reemplazar las celdas del botón «Ver», de `response` y de `status` por:

```blade
                        <td>{{ $item->frames }}</td>
                        <td>{{ $item->accepted }} / {{ $item->rejected }} / {{ $item->failed }}</td>
                        <td>{{ $item->http_code ?: '—' }}</td>
                        <td style="max-width: 260px"><small>{{ \Illuminate\Support\Str::limit($item->error, 120) }}</small></td>
                        <td>
                            <button type="button" class="btn btn-xs btn-default btn-show-json"
                                data-json="{{ base64_encode(json_encode([
                                    'request'  => json_decode($item->request, true) ?? $item->request,
                                    'response' => json_decode($item->response, true) ?? $item->response,
                                    'detalle'  => $item->details,
                                ], JSON_UNESCAPED_UNICODE)) }}">
                                <i class="fa fa-code"></i> Ver
                            </button>
                        </td>
                        <td>
                            @php
                                $color = ['success' => 'success', 'partial' => 'warning', 'rejected' => 'warning'][$item->status] ?? 'danger';
                            @endphp
                            <span class="label label-sm label-{{ $color }}">{{ $item->status }}</span>
                        </td>
```

Borrar la celda `actions` (el menú vacío) y cambiar el `colspan` de "no data" a `12`. En el modal cambiar el título a `Envío al webservice`.

En la celda de servicio, `WebServices::labels()` lanza `match` sin `default` para los nombres nuevos: ya se agregaron Unigis/Securitas en la Task 2 y hay `default`, así que no hace falta más.

- [ ] **Step 5: Ver en el navegador**

Abrir `/admin/objects/logs`:
- filas nuevas (generadas en las pruebas de las tareas anteriores) muestran tramas, conteos, http y error; «Ver» muestra request/response/detalle;
- filtros de servicio y estado recargan la tabla;
- «Vaciar logs» con un servicio pide confirmación, borra solo ese servicio y muestra el mensaje con el conteo;
- con un usuario no admin con permiso `webservice_logs.view` el botón no aparece y un POST directo a `/admin/objects/logs/clear` devuelve error de permiso.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/Admin/ObjectsController.php routes/web.php Tobuli/Views/Admin/Objects/logs/index.blade.php Tobuli/Views/Admin/Objects/logs/table.blade.php
git commit -m "feat(logs): columnas por lote, filtros y botón Vaciar logs en WebService Logs"
```

---

### Task 19: Verificación final de punta a punta

- [ ] **Step 1: Grep de restos**

Buscar en `app/` y `Tobuli/`: `LogService`, `logToDatabase`, `logStart`, `logError(`, `Log::channel('` seguido de cualquier integración.
Expected: 0 coincidencias.

- [ ] **Step 2: Sintaxis de todo lo tocado**

Run: `git diff --name-only master...HEAD -- '*.php' | xargs -n1 php -l`
Expected: `No syntax errors detected` en todos.

- [ ] **Step 3: Ciclo completo en dev**

1. `php artisan integrations:status`
2. Worker en segundo plano para una cola con filas en dev (p. ej. `php artisan queue:work redis --queue=web-services-mininter --max-time=120`).
3. Despachar manualmente desde el script de prueba: `dispatch(new App\Jobs\DispatchMininterJobs);` (o el despachador de una integración con filas en dev).
4. Abrir `/admin/integrations_status`: la cola aparece `corriendo`/`inactiva` con 1 worker; la integración muestra errores hoy (en dev los entes no responden) y la alerta correspondiente; el vehículo muestra el último error con su motivo.
5. Abrir `/admin/objects/logs`: hay filas `error` con el motivo, una por lote.
6. Parar el worker, encolar un job y esperar 90 s: la cola pasa a `Worker detenido` y aparece la alerta roja.

- [ ] **Step 4: Documentación**

Agregar a `CLAUDE.md` una sección corta **«Monitor de integraciones»** con: reporter único (`IntegrationReporter`, regla rechazo/fallo), `logs` = una fila por lote (sin archivos), `integration_send_stats`, `QueueMonitor` (latido en `qmon:workers:{cola}`), panel cada 30 s y `integrations:status` cada 2 min.

```bash
git add CLAUDE.md
git commit -m "docs: monitor de integraciones en CLAUDE.md"
```

- [ ] **Step 5: Notas de despliegue (para el usuario)**

- `php artisan migrate` (tabla nueva + columnas en `logs`; en tablas `logs` grandes el `ALTER` puede tardar: conviene vaciarla antes con el botón o un `TRUNCATE`).
- Reiniciar los workers (`supervisorctl restart all` o `php artisan queue:restart`) para que carguen el código nuevo y empiecen a latir.
- Borrar los `.log` viejos de integraciones en `storage/logs/` cuando ya no se necesiten.
```
