# Monitor de integraciones regulatorias — diseño

Fecha: 30-nov-2026 · Rama: `feature/monitor-integraciones`

## Problema

El panel `admin/integrations_status` («Cumplimiento regulatorio») solo mide el **atraso de la cola**
(filas pendientes y su antigüedad). No dice:

- si los envíos fallan (token vencido, ente sin respuesta, 5xx),
- cuántas tramas se **borraron** porque el ente las rechazó, ni por qué,
- si un vehículo dejó de transmitir (sale «Al día» porque no tiene nada pendiente),
- el estado de las colas Laravel / workers (¿corren?, ¿atascadas?),
- y el resumen solo se refresca cada 10 min.

Además el registro de envíos está disperso: la tabla `logs` («WebService Logs») solo la usan algunas
integraciones (y a veces solo si `service['logs']`), el resto va a archivos `storage/logs/<integración>.log`.

## Decisiones tomadas con el usuario

- **Rechazo del ente ⇒ se borra la trama** (no se guardan rechazadas), pero se registra el descarte.
- **Fallo de envío ⇒ NO se borra**, se reintenta y se registra el error.
- Alertas **solo en el panel** (sin correo ni otros canales).
- La tabla **`logs` es la única bitácora** de envíos: todas las integraciones escriben ahí, **una fila por
  lote**; se elimina la escritura a archivos `.log` de integraciones.
- Botón **«Vaciar logs»** en `admin/objects/logs`.

## Regla rechazo / fallo (todas las integraciones)

| Situación | Trama | Registro |
| --------- | ----- | -------- |
| Aceptada por el ente | se borra | contador `sent` |
| Rechazada por contenido (placa no registrada, dato inválido, 4xx de contenido, resultado negativo del ente) | **se borra** | contador `discarded` + motivo |
| Descartada antes de enviar por validación local (ej. MTC rumbo > 360) | se borra | contador `discarded` + motivo |
| Sin respuesta, timeout, 5xx, 401/403 (token) | **se conserva** | contador `errors` + motivo |

### Correcciones por integración

- **MTC/SUTRAN (`SendDataSutranBatch`)**: corregir el borrado (`in_array($index, $errored_rows)` compara contra
  valores): borrar aceptadas + rechazadas identificadas, **conservar** todo si el status ≠ 200 sin
  `error_plates`. Rumbo > 360 se reporta como descarte. No guardar el token en `response`.
- **Mininter (`SendDataMininter`)**: 201 ⇒ borrar; 4xx de contenido ⇒ borrar + descarte; 5xx/401/403/red ⇒
  conservar sin marcar `status='error'`. `CleanMininterErrorsCommand` queda solo para limpiar filas
  `error` heredadas (o se retira cuando ya no haya).
- **WiseTrack (`SendDataWisetrackJob`)**: Estado 3 (token) y 6 (error interno) ⇒ conservar; 2 y 4 ⇒ descarte.
  Corregir el despacho: los N jobs leen todos offset 0 (duplicados) ⇒ repartir por `chunkById`/ids.
- **Comsatel (`SendDataComsatelJob`)**: `statusCode` 400/500 dejan de registrarse como `success`; ConnectException
  no aborta el lote completo sin registrar.
- **Osinergmin, Unigis, Securitas**: mantienen su descarte actual (rechazos/poison), ahora reportado.
- **EpsCenter**: entra en `IntegrationStatusService::MAPA` y en el panel.

## Componentes

### 1. `IntegrationReporter` (nuevo, `Tobuli/Services/Integrations/IntegrationReporter.php`)

Único punto por el que los jobs reportan. Se instancia por job/lote y acumula en memoria:

```php
$r = new IntegrationReporter('osinergmin', $userId);
$r->batch($request, $response, $httpCode);   // datos del lote para la fila de logs
$r->sent($deviceId, $n = 1);
$r->discarded($deviceId, $plate, $motivo, $n = 1);
$r->failed($deviceId, $motivo, $n = 1);       // deviceId null = fallo del lote entero
$r->flush();                                   // escribe logs + integration_send_stats
```

`flush()` hace **una** fila en `logs` por lote y un upsert por vehículo afectado en
`integration_send_stats`. Nunca lanza excepción (un fallo de registro no debe romper el envío).

### 2. Tabla `logs` (reutilizada, ampliada)

Migración que agrega columnas (clase anónima, compatible MariaDB 10.5):

- `frames` (int) — tramas del lote, `accepted`, `rejected`, `failed` (int)
- `http_code` (smallint, nullable)
- `error` (string 255, nullable) — motivo resumido
- `details` (json/text, nullable) — por trama rechazada/fallida: placa, motivo
- índices: `(service_name, created_at)`, `(status, created_at)`

`status` pasa a valores fijos: `success` (todo aceptado), `partial` (algún rechazo), `rejected` (todo
rechazado), `error` (fallo de envío). `plate_number`/`imei` se llenan cuando el lote es de un solo
vehículo; si no, `plate_number` = `"N placas"`. `request` se guarda **resumido** (primeras 5 tramas +
total) para no inflar la tabla.

`LogService`: `logToDatabase()` se reemplaza por `IntegrationReporter`; `logStart/logError` y
`CHANNEL_MAP` se eliminan, así como los canales de integración en `config/logging.php`. Se ignora
`service['logs']` para las filas de lote (siempre se registran). Retención: `CleanOldLogsJob(10)` sigue.

### 3. Tabla `integration_send_stats` (nueva)

Una fila por `(device_id, integration)` (unique):
`last_success_at`, `last_error_at`, `last_error` (255), `last_discard_at`, `last_discard_reason` (255),
`day` (date), `sent_today`, `discarded_today`, `errors_today`, timestamps. Si `day` ≠ hoy al hacer
upsert, los contadores se reinician. Además una fila por integración con `device_id = 0` para fallos de
lote sin vehículo (ej. token vencido).

### 4. Estado de colas (`IntegrationQueueMonitor`, nuevo)

- **Latido de workers**: en un service provider, `Queue::looping` guarda en Redis
  `qmon:worker:{cola}:{host}:{pid}` con TTL 90 s (se dispara aunque el worker esté ocioso).
- **Eventos**: `Queue::after` ⇒ contador por minuto `qmon:ok:{cola}:{YmdHi}` (TTL 2 h), `qmon:last_ok:{cola}`
  (+ duración); `Queue::failing` ⇒ `qmon:fail:{cola}:{YmdH}` (TTL 25 h). Throttle: 1 escritura de
  latido cada 15 s por proceso.
- **Lectura**: `LLEN queues:{cola}`, `ZCARD queues:{cola}:reserved`, `ZCARD queues:{cola}:delayed`.
- Colas monitoreadas: las `web-services-*` de `laravel-worker-webservices.ini` + `default`.
- **Estados**: Corriendo · Inactivo (workers, nada en espera) · Worker detenido (0 workers y en espera > 0) ·
  Atascado (reserved con antigüedad > timeout del job) · Reintentando (delayed > 0 o fallidos última hora).

### 5. «Sin transmisión»

`integration_status` gana `last_position_at` (de `traccar_devices.server_time`, en el mismo refresh).
Semáforo ampliado: `sin_transmision` si pending = 0 y última posición > 60 min. Estado `con_rechazos`
si `discarded_today > 0` y no hay atraso (informativo).

`integrations:status` pasa de cada 10 min a **cada 2 min**.

### 6. Panel `admin/integrations_status`

Todo se refresca solo cada **30 s** por AJAX (parcial `table`), conservando filtros.

1. **Alertas** (tarjetas, solo si hay): integración sin envío ok hace > 30 min con pendientes; cola con
   worker detenido/atascada; descartes del día > umbral; errores de token.
2. **Integraciones**: columnas actuales + último envío ok, enviadas/descartadas/errores hoy, cola (en
   espera), estado del worker.
3. **Colas**: cola · workers · en espera · en ejecución · retrasados · último job ok · procesados 1 h ·
   fallidos 24 h · estado. Clic ⇒ últimos fallidos de esa cola (`jobs_failed` filtrado por `queue`:
   clase, hora, primera línea de la excepción).
4. **Vehículos**: + último envío ok, último error/descarte con motivo (tooltip), última transmisión,
   estado ampliado. Filtro por estado.
5. Enlace «Ver logs» por integración ⇒ `admin/objects/logs?search=<integración>`.

### 7. WebService Logs (`admin/objects/logs`)

- Columnas nuevas: tramas, aceptadas, rechazadas, http, error; `details` en el modal/expandible.
- Filtros por servicio y estado; orden por defecto `id desc`.
- Botón **«Vaciar logs»** (solo admin o `webservice_logs.edit`): modal de confirmación con selector
  «Todos / <integración>»; `DELETE` en lotes de 5000 (o `TRUNCATE` si es «Todos»). Ruta POST nueva
  `objects.logs.clear`.

## Fuera de alcance

- Notificaciones por correo/Telegram.
- Guardar o reenviar tramas rechazadas.
- Cambios en «Reenvío WS» (sigue devolviendo sus logs en el JSON).

## Verificación

Sin suite de tests automática (por decisión del proyecto). Verificación manual en dev:
`php artisan integrations:status`, jobs de envío con colas en `sync` y en Redis con un worker,
simulando rechazo / 5xx / timeout por integración (respuestas mockeadas con Guzzle MockHandler en
tinker), y revisión del panel y de WebService Logs en el navegador.
