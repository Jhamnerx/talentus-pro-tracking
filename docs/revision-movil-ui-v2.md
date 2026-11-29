# Revisión UI/UX móvil — UI v2

**Fecha:** 28-nov-2026 · **Viewport:** 375×812 (iPhone X/11/12 mini) · **Rama:** master

Método: recorrido real de las pantallas en el navegador emulando un móvil (sesión con 20 vehículos
de prueba), más una auditoría del CSS/JS de `resources/assets/ui-v2/` y de las vistas `resources/views/ui/v2/`.
Rutas abreviadas: **CSS** = `resources/assets/ui-v2/css/`, **JS** = `resources/assets/ui-v2/js/`,
**V** = `resources/views/ui/v2/`.

---

## Resumen

La v2 *se puede abrir* en móvil (hay menú hamburguesa, la mayoría de tablas hacen scroll horizontal y no hay
desbordes de página), pero **no está pensada para el móvil**: es la maqueta de escritorio apilada. Los
problemas se agrupan en cinco patrones que se repiten en todas las pantallas:

1. **Tablas de escritorio en 375 px** (`tp-svc-table`): 540–1133 px de ancho, la columna de acciones queda
   fuera de pantalla y el usuario tiene que descubrir que hay que deslizar.
2. **Paneles que tapan el mapa**: en Mapa, Historial y Eventos el panel y el mapa compiten por el espacio y
   pierde el que importa.
3. **`100vh` en lugar de `100dvh`**: en Safari iOS / Chrome Android el pie de pantallas y modales queda bajo
   la barra del navegador.
4. **Objetivos táctiles pequeños y acciones con `:hover`**: botones de 24–30 px, checkboxes de 15 px,
   acciones que solo aparecen al pasar el ratón.
5. **Inputs de 12–14 px**: iOS hace zoom en cada campo al enfocarlo.

Además hay **3 fallos funcionales** (cosas que en móvil no se pueden hacer): Chat, listas de
Geocercas/POI/Rutas y el menú Herramientas.

---

## 1. Fallos funcionales (bloqueantes)

| # | Pantalla | Qué pasa (comprobado en navegador) | Causa | Corrección |
|---|---|---|---|---|
| F1 | **Chat** | Solo se ve «Selecciona un vehículo para ver la conversación» y el campo de mensaje; **no hay forma de elegir vehículo**. | `CSS/chat.css:253-259` pone `.tp-chat__list{display:none}` en móvil y nada la vuelve a mostrar. | Patrón lista ⇄ conversación con botón «atrás» (`data-view="list\|thread"`). |
| F2 | **Geocercas / POI / Rutas** | Desde el menú se llega a `live?panel=zones`, pero la lista queda oculta: el usuario solo ve el mapa. El menú lateral además no se cierra. | `JS/live.js:4749-4769`: `switchPanel()` cambia el panel pero en móvil no llama a `abreLista()` ni cierra el rail. | En móvil, tras `switchPanel()`: `abreLista()` + `data-rail="compact"` y ocultar el velo. |
| F3 | **Menú Herramientas** (llave del topbar) | El menú se abre en x = **−43 px**: la columna izquierda queda cortada. | `V/partials/topbar.blade.php:56-58` + `CSS/shell.css:109` (`absolute; right:0; min-width:240px`). | En ≤639 px: `position:fixed; left:8px; right:8px`, o recolocarlo por JS como el menú de usuario (`shell.js:93`). |

---

## 2. Hallazgos por pantalla

### Mapa en vivo (`/live`) — la pantalla más importante
- **Al tocar un vehículo no se ve en el mapa.** La ficha ocupa el 90 % del ancho y se apila **encima** de la
  lista (85 %), así que quedan ~40 px de mapa. Deberían ser excluyentes: al elegir vehículo, cerrar la lista
  (`JS/live.js:1695-1707`) y mostrar la ficha como **hoja inferior** (bottom sheet) a media altura,
  con el vehículo visible arriba.
- **La ficha empieza con un velocímetro de ~330 px de alto.** Las acciones útiles (Centrar en mapa, Última
  hora/Hoy/Ayer, Reporte de rutas) quedan abajo y **saltan** cuando termina de cargar el bloque
  «Cargando…» (el botón pasó de y≈636 a y≈1504; un toque en ese momento cae en otro sitio). En móvil:
  velocímetro compacto o en pestaña, acciones primero y alto reservado para el bloque que carga.
- **No hay velo** al abrir lista o ficha, ni cierre al tocar el mapa.
- **Tirador de la lista** (`›`): 22×56 px, difícil de acertar (`CSS/live-ops.css:1258-1276`). Mejor un botón
  «Lista» de 44 px en la columna de controles.
- **Columna de controles del mapa**: 16 botones de 28 px en una sola columna que ocupa todo el alto. En
  móvil, dejar zoom/capas/mi ubicación y agrupar el resto (visibilidad de capas) en un menú «Capas».
- **Lista de vehículos**: checkbox de 15 px y kebab de 24 px por fila; el botón flotante de IA tapa
  «Refrescar» y el kebab de la última fila.
- Filtro de búsqueda a 13 px → zoom de iOS.

### Tablero (`/dashboard`)
- **6.392 px de alto** (≈8 pantallas). Las tarjetas KPI miden ~170 px para un solo número. En móvil: KPIs en
  rejilla 2×N de 80 px, y los widgets plegables o en carrusel.
- Códigos crudos en «últimos eventos»: `zone_in`, `zone_out` (traducir).
- Tabla «Top 5» sin contenedor con scroll, recortada por `.tp-widget{overflow:hidden}`
  (`V/pages/dashboard.blade.php:293`, `CSS/dashboard.css:246-250`).

### Vehículos (`/fleet`)
- **Los filtros ocupan toda la primera pantalla** (búsqueda + 5 selects); la tabla empieza abajo. En móvil:
  buscador visible + botón «Filtros» que abre una hoja.
- Tabla de 436 px dentro de una página que también hace scroll → **scroll anidado** (vertical y horizontal a
  la vez). Nombres truncados («AUT-01 · Toyota …»), estado cortado («SIN CONEXIÓ»), acciones fuera de
  pantalla. Mejor **tarjetas** en móvil (nombre, placa, estado, última conexión, kebab).

### Eventos (`/events`)
- **Solo se ve un evento.** Los 4 filtros + búsqueda ocupan la mitad superior y el mapa la inferior
  (`CSS/events.css:390-406`, 45vh fijos). En móvil: lista a pantalla completa, filtros plegados y el mapa
  al tocar un evento (o pestañas Lista | Mapa).

### Alertas (`/alerts`)
- Tabla de 614 px: nombres en 4 líneas, acciones fuera de pantalla.
- Tipos sin traducir o mezclados: «fuel change», «geofence in», «geofence out» junto a «Exceso de velocidad».
- Editar/borrar regla con `opacity:0` y solo `:hover` (22 px) → invisibles en táctil (`CSS/alerts.css:132-148`).
- El horario de la regla se pinta con mousedown/mouseover → no funciona con el dedo (`JS/alerts.js:1052`).

### Historial (`/history`)
- El panel flotante (348 px, z-index 500) tapa casi todo el mapa y el pie de gráfico/datos
  (`CSS/history.css:27-35`, `:938-943`). En móvil: hoja inferior plegable (`max-height:60dvh`) que se pliega
  sola al pulsar «Mostrar historial».
- El gráfico no tiene gestos táctiles: paneo con ratón y zoom con rueda (`JS/history.js:1169-1190`).
- El botón de reproducir un tramo solo aparece con `:hover` (`CSS/history.css:652-666`).
- Regla CSS muerta: `CSS/history.css:1481-1483`.

### Reportes (`/reports`) y modal «Nuevo reporte»
- Tabla de 640 px, acciones fuera de pantalla.
- **Pie del modal desbordado**: «Nuevo · Guardar · Cancelar · Generar» no cabe y «Nuevo» sale cortado
  («evo»). `CSS/modal.css:97-104` sin `flex-wrap` + `.tp-btn{white-space:nowrap}`.
- **Orden de campos roto**: al pasar la rejilla de 2 columnas a 1 queda *Fecha desde → Geocercas →
  Fecha hasta*. Revisar el orden del DOM o usar `order` en móvil.

### Mantenimiento, Conductores, Gastos, Tareas, Compartir, Enviar comando, Operaciones
Todas usan `tp-svc-table` con el mismo problema. Anchos medidos a 375 px:

| Pantalla | Ancho de tabla |
|---|---|
| Mantenimiento | 1.133 px |
| Conductores | 900 px |
| Compartir | 852 px (el enlace, que es lo que se quiere copiar, queda cortado) |
| Operaciones | 753 px |
| Gastos | 749 px |
| Tareas | 540 px |
| Enviar comando | 511 px + pestañas que se salen («Plantillas de GP…») |

Arreglarlo **una vez en el componente** (ver §3.1) arregla las ocho pantallas.

- Operaciones: KPIs a ancho completo (cuatro tarjetas de ~90 px para un guion cada una) → rejilla 2×2.
- Monitoreo de grupo: ofrece 2–32 celdas; en móvil solo tiene sentido 1–4.

### Programaciones de ruta
- La rejilla de puntos de control mide ~610 px fijos y el archivo no tiene `@media`
  (`CSS/route-schedules.css:70-75`).

### Modal de vehículo
- Las tablas de Cámaras, Gastos, Sensores y Servicios no tienen scroll propio: el scroll horizontal lo hace
  todo el cuerpo del modal, cabecera y pestañas incluidas (`CSS/device-modal.css:728-735`).

---

## 3. Problemas transversales (arreglarlos una vez arregla todas las pantallas)

### 3.1 Tablas → tarjetas en móvil (prioridad alta)
`tp-svc-table` (8 pantallas) y la tabla de Flota. Propuesta: en ≤640 px, cada `<tr>` como tarjeta
(`display:block`), con `data-label` en cada `<td>` para la etiqueta, la primera columna como título y el
kebab arriba a la derecha. Si no se quiere tocar el marcado: al menos **fijar la columna de acciones**
(`position:sticky; right:0`) y una sombra que indique que hay más contenido a la derecha.

### 3.2 `100vh` → `100dvh` (alta)
`CSS/components.css:1330` (`.tp-app`), `.tp-workspace--full` redefinido en `live-ops.css:30-34`,
`history.css:5-9` y `events.css:7-11`, modales (`modal.css:15`, `:49`, `:653`), `device-modal.css:203-210`,
paleta de comandos (`shell.css:187`, `:213`, `:630`), panel IA (`ai-chat.css:12`), `fleet.css:621`,
`auth.css:25`, `:58`. Dejar `100vh` como respaldo y añadir `100dvh` detrás.

### 3.3 Botón flotante del asistente IA (alta)
`#tpai-fab` con `z-index:2147483000` (`CSS/ai-chat.css:30-34`) queda encima de todo: tapa «Refrescar» de la
lista, los controles del mapa, el pie de la ficha del vehículo, la bandeja de notificaciones y el tirador de
widgets. En móvil: bajarlo a un token de z-index, ocultarlo cuando hay un panel/modal/bandeja abierto
(`body:has(...)`) y subirlo por encima de la barra de widgets en el mapa.

### 3.4 Zoom de iOS en los campos (alta)
Inputs a 12–14 px en todo el sistema (`components.css:517-527`, `device-modal.css:317`, `chat.css:53`,
`history.css:114`, `dashboard.css:93`, `services.css:87`, `ai-chat.css:202-211`…). Una sola regla:
```css
@media (pointer: coarse) { input, select, textarea { font-size: 16px; } }
```

### 3.5 Modales (alta/media)
`<dialog>` sin ningún `@media`: a 375 px queda una caja de 343 px con márgenes, X de 28 px y pie sin wrap.
En ≤640 px: modal a pantalla completa (o hoja inferior), `max-height:100dvh`, pie con `flex-wrap` y
botones a ancho completo, X de 44 px.

### 3.6 Objetivos táctiles y `:hover` (media)
- Botones de icono de 18–32 px en `components.css:368-385`, `:1861`, `modal.css:76`, `services.css:156`,
  `live-ops.css:649/2564/3534`, `history.css:83/997/1127/1639`, `device-modal.css:904`, `operations.css:125`.
  Regla `@media (pointer:coarse)` con `min-width/min-height:44px` (o área ampliada con `::before`).
- Acciones visibles solo con `:hover`: Alertas, Historial, nombres de marcadores (`live-ops.css:3172`).
  Envolver en `@media (hover:hover)` y mostrarlas siempre en táctil.
- Tooltips que se quedan pegados tras el toque (`components.css:1189-1216`).

### 3.7 Topbar y menú (media)
- Topbar saturado: menú, búsqueda, herramientas, tema, ajustes, notificaciones, avatar (+ admin) en 355 px.
  Mover tema y cuenta al menú del avatar en ≤639 px.
- Menú lateral: 21 entradas de 27 px de alto sin agrupar y sin velo sobre el mapa. Agrupar (Monitoreo /
  Gestión / Configuración) y subir a 44 px por entrada.
- Toasts (`modal.css:379-399`, definido dos veces con `shell.css:524`): a 375 px se cortan por la izquierda
  y tapan la píldora de estados. En móvil `left:8px; right:8px`.

### 3.8 Scroll y gestos (media/baja)
- Sin `overscroll-behavior`: al llegar arriba en una lista, Chrome Android hace pull-to-refresh y recarga el
  mapa. `html,body{overscroll-behavior:none}` y `contain` en paneles/modales.
- Sin `touch-action:manipulation` en botones del mapa y del reproductor (doble toque = zoom).
- Sin `viewport-fit=cover` ni `env(safe-area-inset-*)`: en horizontal con notch o como PWA, FAB, panel IA,
  bandeja y pies de modal quedan bajo la barra de inicio.

### 3.9 Breakpoints incoherentes (baja, pero ordena todo lo demás)
15 valores distintos de `max-width` (1280, 1100, 1023, 960, 900, 860, 780, 767, 760, 720, 640, 639, 560,
520, 480). El armazón cambia en 767 y el mapa en 900. Fijar una escala (480 / 640 / 768 / 1024) y
documentarla en `tokens.css`. Archivos sin ninguna regla móvil: `modal.css`, `monitor.css`,
`route-schedules.css`, `routes-table.css`, `commands.css`.

---

## 4. Lo que está bien

- Meta viewport correcto (sin bloquear el zoom).
- No hay desborde horizontal de página: todo lo ancho está dentro de contenedores con scroll.
- Menú hamburguesa con velo, cierre con Esc y al tocar fuera.
- Historial: el panel flota sobre el mapa con atajos (Última hora / Hoy / Ayer / Esta semana) cómodos.
- Monitoreo de grupo pasa a 1 columna automáticamente.
- Seguridad y Flota ya tienen contenedores con scroll y reglas móviles propias.

---

## 5. Orden de trabajo sugerido

| Ola | Qué | Esfuerzo | Impacto |
|---|---|---|---|
| 1 | F1 Chat, F2 Geocercas/POI/Rutas, F3 menú Herramientas | Bajo | Desbloquea funciones |
| 2 | Reglas globales: `dvh`, inputs 16 px, FAB, `overscroll-behavior`, objetivos táctiles, `:hover` | Bajo (CSS) | Todas las pantallas |
| 3 | Modales en móvil (pantalla completa + pie) | Bajo-medio | Todos los formularios |
| 4 | Mapa en vivo: ficha como hoja inferior, lista y ficha excluyentes, controles agrupados | Medio | La pantalla principal |
| 5 | `tp-svc-table` y Flota → tarjetas | Medio | 9 pantallas |
| 6 | Eventos, Historial, Tablero, Alertas (maquetación móvil propia) | Medio | Pantallas de consulta |
| 7 | Breakpoints, z-index en tokens, safe-area | Bajo | Mantenimiento |

---

## 6. Estado — aplicado en la rama `fix/movil-ui-v2` (28-nov-2026)

| Ola | Aplicado |
|---|---|
| 1 | Chat lista ⇄ conversación con «volver»; Geocercas/POI/Rutas abren su lista y cierran el menú; menú Herramientas de borde a borde. |
| 2 | Hoja global `css/mobile.css` (cargada la última): `dvh` junto a cada `vh`; inputs a 16 px en táctil; `overscroll-behavior`; `touch-action: manipulation`; objetivos de 40–44 px; acciones y nombres que dependían de `:hover` visibles en táctil; tooltips solo con hover; botón IA oculto con paneles abiertos y recolocado en mapa/chat/eventos; toasts de borde a borde; `viewport-fit=cover` + safe-area. |
| 3 | Modales a pantalla completa en teléfono, pie con wrap y botones de 44 px; formulario de reportes con Desde/Hasta en la misma fila. |
| 4 | Mapa: ficha del vehículo como hoja inferior (el vehículo queda centrado encima), lista y ficha excluyentes, tocar el mapa cierra la lista, acciones antes que las esferas, interruptores de capa plegados tras «Mostrar en el mapa», tirador de 40 px. |
| 5 | `tp-svc-table`, Vehículos y las tablas del modal de vehículo pasan a tarjetas (etiquetas desde el `<th>` vía `shell.js`); celdas vacías ocultas; filtros de Vehículos plegables. |
| 6 | Eventos con conmutador Lista \| Mapa y filtros plegables; Historial con panel superior que se pliega al cargar, pie a todo el ancho y gestos táctiles en el gráfico; Tablero con KPI compactas, Top 5 con scroll y mensajes traducidos (`zone_in`); Alertas con tipos traducidos y horario pintable con el dedo; ayudas «?» con toque; Operaciones KPI 2×2; Monitoreo sin tamaños >4; Programaciones de ruta en dos líneas; pestañas con scroll; selector de chips limitado al ancho. |
| 7 | Escala de breakpoints y tokens `--z-popover`/`--z-fab` documentados en `tokens.css`; regla muerta de `history.css` eliminada. |

Pendiente (no abordado): el tablero sigue siendo largo por los widgets (≈6.150 px; plegarlos o
pasarlos a carrusel), la paleta de comandos con el teclado virtual abierto y la reorganización por
grupos del menú lateral.
