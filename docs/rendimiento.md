# Rendimiento del panel (hub)

> Medición y arreglos de noviembre de 2026 sobre la 0.1.10, con las metas de `docs/diseno/rediseno-v2.md` §9
> (API de cada pantalla p95 < 300 ms con la demo, sin N+1; Inicio útil en < 2 s en 4G con caché fría; < 1 s al
> navegar; paquetes por ruta < 150 kB gzip; CLS < 0,1) y de `hub/CLAUDE.md` §16. Las cifras son de una máquina de
> desarrollo (4 vCPU, compartida con otras tareas: hay picos de p95 que son ruido); en el VPS de producción
> (1,6 GB, 2 hilos de PHP) los tiempos absolutos serán mayores, las proporciones se mantienen.

## 1. Metodología

**Datos.** `igr:seed-demo --process` (2.000 clientes, 10.000 pedidos en COP, 4.189 contactos, 1,78 M eventos de
navegación en ClickHouse) y encima, para que ninguna pantalla mida vacía: 6 flujos de la biblioteca con 2.400
recorridos, 12 campañas, 33.600 mensajes salientes en 90 días (600 pedidos atribuidos), 300 conversaciones de
WhatsApp con 12 mensajes cada una, los 17 segmentos del sistema recalculados y las predicciones. Para `/api/me` y
la plataforma, además, una agencia con 40 clientes.

**Servidor.** Como producción: `APP_ENV=production`, sin depuración, cachés de configuración, rutas, eventos y vistas,
OPcache con `validate_timestamps=0`; `php -S` (lo mismo que `artisan serve`, un solo hilo) con un *router* de medición
que agrega a cada respuesta el tiempo en PHP y las consultas de MariaDB (`QueryExecuted`) y de ClickHouse (eventos del
cliente HTTP de `Ch`), y delante un borde de prueba que imita a Caddy (gzip, ETag y `Last-Modified`, y en el «después»
el `Cache-Control` de §4). MariaDB 11, ClickHouse 25.8 y Redis 7 locales.

**API.** Cada endpoint por separado: una petición de calentamiento y 10 seguidas (p50 y p95 medidos en el cliente).
«En frío»: antes de cada petición se borra la caché de la app en Redis (5 veces). «Fallo de minuto»: solo la caché de
1 minuto de los tableros (lo que pasa con tráfico en vivo, `MetricQueryRunner::remember`).

**Navegador.** Playwright con Chromium. Escritorio 1440×900 sin limitar; celular 390×844 con 4G lento (150 ms de RTT,
1,6 Mbps de bajada, 750 kbps de subida) y CPU 4× más lenta. Carga fría (contexto nuevo sin caché, con sesión),
visita repetida (misma pestaña) y navegación dentro de la SPA (clic en el menú desde Inicio). Se toman LCP, CLS, TBT
(suma de tareas largas − 50 ms, aproximado), «listo» (hay contenido y no quedan skeletons: tiempo hasta interactivo
aproximado), peticiones y bytes transferidos.

**Scripts** (fuera del repositorio, en el *scratchpad* de la sesión, `perf/`): `serve.sh`/`stop.sh` (servidor y
borde), `router.php` (contadores), `edge.cjs` (borde tipo Caddy), `capture.cjs` (qué pide cada pantalla),
`endpoints.json` y `api.cjs` (API), `browser.cjs` (navegador), `route-sizes.cjs` y `chunk-sources.cjs` (build),
`compare.cjs` (tablas), `seed-extras.php`, `seed-agency.php`, `setup-user.php` y `fix-extras.php` (datos),
`ch-timeline.sh` (variantes de la consulta del perfil).

## 2. API

### 2.1 Lo que se arregló

| Problema | Dónde | Arreglo |
|---|---|---|
| **Bandeja: una consulta por conversación para su último mensaje, sin índice** (cada una recorría todos los mensajes del espacio: 130 ms × 30) | `InboxQuery::list` | Dos consultas para toda la página (`lastMessages`: la fecha máxima por conversación sale del índice y, con empate, gana el id mayor) e índice `messages (workspace_id, conversation_id, created_at)`, que usan también el chat, el panel, el agente de ventas, la ficha del lead y la reactivación |
| `/api/me`: 5 consultas por espacio de trabajo (rol directo, rol por la cuenta, facturación, marca y dominio del panel) | `MeController`, `Presenters`, `AgencyBranding` | Roles con las dos membresías ya cargadas (`ResolveWorkspace::roleFrom`), facturación en lote (`Presenters::billingFor`) y marca y dominio por cuenta (los clientes de una agencia los comparten) |
| `/api/me`: ~500 ms de CPU en Pennant con muchos espacios (su caché en memoria es una lista que recorre entera en cada lectura: 40 espacios × 14 módulos) | `WorkspaceFeatures::forMany` | Lee los valores ya guardados de la tabla de Pennant con una consulta; lo que falta sigue por `Entitlements::allows`, que lo resuelve y lo guarda como siempre |
| Plataforma: dos consultas de uso por espacio de trabajo | `PlatformController::overview`, `UsageSummary` | `UsageSummary::forMany` (contadores y costo de IA de todos con dos consultas) |
| Reporte de campaña, analítica de flujo y tablero de mensajería por flujo o campaña: recorrían todos los mensajes y pedidos | migración `2026_11_28_300100` | `messages (workspace_id, campaign_id, created_at)`, `messages (workspace_id, flow_id, created_at)`, `orders (workspace_id, attributed_flow_id)` y `orders (workspace_id, attributed_campaign_id)` |
| Tableros de clientes y canales: el primer pedido de cada contacto se buscaba fila por fila (cohortes y valor a 90 y 365 días) | migración `2026_11_28_300100` | `orders (workspace_id, contact_id, is_first_order, created_at)` (cubre el lado del primer pedido; reemplaza a `(workspace_id, contact_id)`, su prefijo): 310 → 70 ms y 240 → 40 ms esas consultas |
| Lista de contactos: ordenaba todos los contactos por última visita | migración `2026_11_28_300100` | `contacts (workspace_id, last_seen_at)` |
| Tableros: cohortes (12 meses), recompra, concentración, valor por canal (25 meses), productos de entrada y comprados juntos se recalculaban con cada periodo, filtro o minuto de tráfico aunque no dependen de ellos | `CustomersDashboard`, `ChannelsDashboard`, `ProductsDashboard` | `MetricQueryRunner::rememberHourly`: una vez por hora (versión por la hora del último evento; respeta `igr.analytics.cache`) |
| Tablero de mensajería: leía los mensajes del periodo seis veces para el total, la tabla por canal y la de flujos y campañas | `MessagingDashboard` | Un desglose por canal y origen (conteos y costo) del que salen las tres; de 9 a 5 lecturas |
| Perfil 360: la línea de tiempo leía `properties` (JSON) de cada bloque con algún evento del contacto (~480 MB para un cliente con dos años) | `ProfileQuery::timeline` | Dos pasos: qué eventos van (columnas livianas) y su detalle por la clave primaria (evento y rango de fechas): ~115 MB |
| Inicio, estrategias y asistente: cada estrategia preguntaba 2 o 3 veces a `FlowLibrary::find`, que arma los 36 grafos de la biblioteca en cada llamada (~0,5 ms; ~50 ms por petición) | `Strategies\Blocks\FlowBlock` | La biblioteca se lee una vez por proceso (si existe cada flujo, su nombre y sus canales) |
| Inicio de un negocio de servicios: «Para hoy» armaba la lista «Hoy» completa (descifrando contactos y fichas) solo para contarla | `HomeOverview::today`, `SectionSummary` | `TodayList::counts`: los mismos conteos sin armar las tarjetas. `GET home` de la clínica demo: 309 → 223 ms en frío y 170 → 115 ms en caliente (los ~770 ms que se veían en el navegador eran la cola del servidor de desarrollo de un solo proceso: la pantalla de antes pedía 7 llamadas a la vez; la nueva, 2) |
| «Hoy» traía y descifraba hasta 1.000 leads abiertos para clasificarlos, y con más se perdían los olvidados (0.84.0, K19) | `TodayList::leads`, `leads.brief_temperature` | Una consulta que clasifica todos los leads abiertos, descuenta las marcas y numera cada motivo. Con 5.000 leads abiertos y 1.000 marcas: 24 ms y 14 consultas toda la petición, con el conteo exacto (`tests/Feature/Leads/TodayAtScaleTest.php`) |

### 2.2 Antes y después (con la demo; ms; p50 / p95)

Caché caliente (lo normal al navegar):

| Endpoint (pantalla) | Antes | Después | Consultas MariaDB |
|---|---:|---:|---:|
| `inbox/conversations` (Bandeja) | 4.326 / 4.500 | **44 / 48** | 40 → 12 |
| `inbox/conversations/{id}` (chat) | 167 / 167 | **31 / 43** | 10 → 11 |
| `campaigns/{id}/report` | 234 / 267 | **68 / 83** | 14 |
| `flows/{id}/analytics` | 93 / 109 | **61 / 73** | 13 |
| `contacts/{id}/timeline` (Perfil, el cliente con más historia) | 280 / 305 | **187 / 214** | 6 (ClickHouse: 1 → 2, más livianas) |
| `contacts` (lista) | 47 / 68 | **29 / 43** | 5 |
| `contacts/search` (⌘K) | 49 / 68 | **24 / 34** | 4 |
| `/api/me` (agencia con 40 clientes) | 671 / 708 | **40 / 53** | 208 → 14 |
| `/api/me` (un espacio) | 41 / 45 | 29 / 35 | 15 → 14 |
| `getting-started`, `overview` (Inicio) | 81 / 97, 81 / 99 | 77 / 92, 74 / 85 | 9, 11 |
| `sites/{id}` | 105 / 113 | 97 / 116 | 6 |
| `segments/preview` | 47–67 / 50–72 | 44–72 / 53–94 | 13 |
| Resto (segmentos, flujos, campañas, hallazgos, canales, plataforma, tableros en caché) | 15–48 | 14–41 | sin cambios |

Tableros de Analítica sin caché (primera vez, o el minuto siguiente con tráfico):

| Tablero | Antes (frío) | Después (frío) | Después (fallo de minuto, lo de cada hora ya en caché) |
|---|---:|---:|---:|
| Mensajería | 485 / 512 | 318 / 735\* | 303 / 346 |
| Canales | 398 / 475 | 213 / 235 | 79 |
| Clientes | 384 / 479 | 151 / 527\* | 58 |
| Productos | 313 / 365 | 324 / 705\* | 76 |
| Resumen (30 días / 12 meses) | 100 / 197 | 116 / 198 | 62 / 73 |
| Embudo, búsquedas, geografía, cupones, rentabilidad, servicios, «¿cómo nos conociste?» | 28–75 | 27–89 | 27–98 |

\* Picos de p95 por otras tareas que corrían en la misma máquina; el p50 es el representativo.

Plataforma con 41 espacios: `GET /api/platform/overview` de 96 consultas y 95 ms a 16 consultas y 44 ms (ya no crece con la cantidad de espacios).

**Meta p95 < 300 ms:** se cumple en todas las pantallas con caché caliente y en los tableros en el caso de todos los
días (fallo de minuto), salvo Mensajería, que queda en ~300 ms sin caché (antes ~490; §7.2, 1). Productos pasa de
300 ms solo la primera vez de cada hora (comprados juntos; §7.2, 4).

### 2.3 Pruebas que lo fijan

`tests/Feature/Performance/QueryBudgetTest.php`: la bandeja con 2 o 12 conversaciones, `/api/me` con 3 o 12 espacios
(directos y por la agencia, con el rol y la facturación de cada uno) y la plataforma con 2 u 8 espacios hacen las
mismas consultas, y cada una devuelve lo correcto (el último mensaje de cada conversación con empate de fecha, el rol
`admin` por la agencia, el estado de facturación de cada cuenta, el uso del mes). `tests/Feature/SpaRuntimeTest.php`
fija las precargas del HTML (§3.3).

## 3. SPA: build y arranque

### 3.1 Qué se baja al entrar (gzip nivel 9)

| Archivo | kB gzip | Qué es |
|---|---:|---|
| `locale` | 120 | Todos los textos de es-CO (y lo que cambia en es-MX y es-VE): 355 kB sin comprimir |
| `react` | 66 | react-dom |
| `ui` | 64 | Radix, cmdk, íconos de lucide, tailwind-merge |
| `data` | 58 | React Router, TanStack Query, i18next, Zustand |
| `forms` | 35 | zod y react-hook-form: los trae `LoginPage`, que es la única pantalla que no carga perezosa |
| `main` + otros | 25 | Menú, guardas, rutas, utilidades |
| CSS | 13 | Tailwind |
| **Arranque** | **381** | antes 380 (el mismo código en 13 archivos en vez de 12) |

Por pantalla (lo que se suma al arranque): Inicio 136 kB (incluye `charts`, Recharts, 117 kB), Perfil 153, Analítica
146, constructor de flujos 132 (React Flow), Bandeja 44, Plataforma 29, el resto entre 2 y 19; el editor de correo
(GrapesJS + MJML, 637 kB) solo al abrir una plantilla de correo. Ninguna pantalla trae las librerías pesadas de otra.

**Cambio en `vite.config.ts`:** los textos en su propio chunk (`locale`). El código de la app pesa 19 kB gzip sin
ellos: una versión que no cambie textos ya no hace bajar de nuevo los 120 kB (y al revés), y el navegador los baja
en paralelo. Se probó sacar los íconos y los componentes que no usa el arranque del grupo `ui` (con `tags:
['$initial']`): el arranque baja 13 kB pero cada pantalla sube lo mismo, así que no se dejó. **Bajar de verdad el
arranque necesita tocar rutas y pantallas** (§7.1, 1 a 3).

### 3.2 TanStack Query (`resources/js/app/queryClient.ts`)

- `staleTime` 15 s → **60 s**: volver a una pantalla o a la pestaña dentro del minuto pinta lo que hay en memoria sin
  repetir sus 3 a 7 consultas (con 2 hilos de PHP en el servidor pequeño, cada ráfaga cuenta). Lo que tiene que estar
  al día ya lo dice su consulta (la bandeja con `refetchInterval`, `/api/me` y el panel con `staleTime` propio) y cada
  mutación invalida lo que cambia.
- `gcTime` 5 → **10 min**: al volver a una pantalla se ve lo último mientras se actualiza, sin skeleton.
- Se mantienen `refetchOnWindowFocus` (solo lo vencido) y los reintentos (2, nunca en 4xx).

### 3.3 HTML de la SPA (`resources/views/app.blade.php`)

- **Precarga de la fuente** (`SpaRuntime::fontPreloads`): el subconjunto latino de Inter (48 kB) se pide junto con el
  CSS y no cuando React pinta el primer texto. Sale del manifiesto del build (si el sistema visual cambia de fuente
  variable, toma la nueva; sin build no precarga nada).
- **Precarga de `/api/me`** (solo con sesión): la petición que la SPA hace antes de pintar nada sale en paralelo con
  el código en vez de después de que corra (en cada carga fría se ahorra la espera de esa petición: un viaje de ida y
  vuelta, 150 ms en 4G lento, más lo que tarda `/api/me`). Se comprobó que la SPA usa la precarga (una sola petición).

## 4. Servido y caché (infra)

`infra/config/frankenphp/Caddyfile`: los archivos de `/build/assets/*` (llevan el hash en el nombre) salen con
`Cache-Control: public, max-age=31536000, immutable`, **solo si el archivo existe** (el 404 de un hash viejo, con una
pestaña abierta durante una actualización, no se guarda). Antes no llevaban `Cache-Control`: el navegador y Cloudflare
aplicaban una frescura heurística (`Last-Modified`) y después de un rato revalidaban cada archivo (13 en el arranque,
de 4 a 20 más por pantalla): en el celular, una ida y vuelta por archivo. El HTML sigue con `no-cache, private`
(Laravel). La compresión ya la hacía el Caddy del borde (`encode zstd gzip`). `docs/despliegue.md` §1 lo dice.

## 5. Navegador: antes y después

Mediana de 3 cargas frías por pantalla. «Listo»: hay contenido y no quedan skeletons. En escritorio la diferencia de
±30 % entre corridas en las pantallas que no cambiaron es ruido de la máquina (otras tareas pesadas en paralelo):
los bytes son los mismos y la API igual o más rápida.

**Celular, 4G lento y CPU 4×:**

| Pantalla | LCP antes → después | Listo antes → después | CLS | TBT antes → después | Transferido |
|---|---:|---:|---:|---:|---:|
| Inicio | 4.308 → 4.280 | 4.959 → 4.825 | 0,257 | 882 → 648 | 586 → 589 kB |
| Contactos | 3.132 → 3.232 | 3.441 → 3.516 | 0,216 | 329 → 295 | 448 → 450 kB |
| Perfil 360 | 5.088 → 5.128 | 5.313 → 5.260 | 0,207 | 1.108 → 1.049 | 605 → 608 kB |
| Segmentos / segmento | 3.552 / 3.568 → 3.588 / 3.692 | 3.543 / 3.733 → 3.577 / 3.824 | 0 | ~350 | 452–465 kB |
| Flujos / constructor | 3.236 / 3.932 → 3.236 / 4.116 | 3.471 / 3.929 → 3.533 / 4.107 | 0 | ~300 | 456–580 kB |
| Campañas | 3.300 → 3.416 | 3.612 → 3.712 | 0,018 → 0 | 410 → 389 | 451 kB |
| **Bandeja** | 3.504 → 3.548 | **8.809 → 3.843** | 0 | 437 → 414 | 487 kB |
| Analítica / tablero de ventas | 4.100 / 4.076 → 4.264 / 4.292 | 4.915 / 4.077 → 4.919 / 4.292 | 0 | 996 / 389 → 807 / 420 | 590 kB |
| Hallazgos | 3.260 → 3.332 | 3.639 → 3.593 | 0,308 | 424 → 363 | 448 kB |
| Canales, sitios, plataforma | 3.164–3.692 → 3.356–3.636 | 3.348–3.687 → 3.511–3.677 | ≤ 0,02 | ~300–480 | 445–474 kB |

Primera navegación desde Inicio a cada pantalla (chunk + API): Bandeja **5.161 → 815–1.044 ms**; el resto entre 230 y
720 ms antes y después (cada pantalla espera su chunk y sus consultas; ver §7.1, 5). Las siguientes visitas a la
misma pantalla: 70–115 ms sin peticiones (datos en memoria).

**Escritorio sin limitar:**

| Pantalla | LCP antes → después | Listo antes → después |
|---|---:|---:|
| **Bandeja** | 356 → 436 | **4.812 → 523** |
| Inicio | 672 → 812 | 665 → 801 |
| Perfil 360 | 528 → 636 | 800 → 856 |
| Resto | 284–548 → 304–556 | 294–529 → 362–626 |

Navegación: Bandeja **4.496 → 212–234 ms**; el resto 76–237 → 117–281 ms la primera vez y 21–170 ms después.

**Lo que dicen las cifras:** la carga fría en el celular la decide el peso (~450–600 kB gzip a 1,6 Mbps son 2,5–3,5 s
antes de pintar nada útil) y la CPU (TBT de 300 a 1.100 ms): nada de lo que se cambió aquí baja esos bytes, porque
lo pesado del arranque son los textos, `LoginPage` y las gráficas, y moverlos toca rutas y pantallas (§7.1, 1 a 3).
Lo que sí cambió en el navegador: la Bandeja dejó de esperar 4 s a la API; `/api/me` se pide una sola vez y en
paralelo con el código (se comprobó que la SPA usa la precarga: una sola petición); la fuente llega con el CSS (se
pide solo el subconjunto latino); y en producción los assets ya no se revalidan (§4). El CLS de Inicio, Contactos,
Perfil y Hallazgos no viene de la fuente sino del contenido que llega después (§7.1, 4).

## 6. Backend general (revisado)

- **Producción ya está bien en lo básico:** `growth-update` corre `config:cache`, `route:cache`, `view:cache` y
  `event:cache`; OPcache encendido con `validate_timestamps=0` y 256 MB; sesión y caché en Redis (la caché en su propia
  instancia, `allkeys-lru`); colas en Redis con Horizon y el perfil pequeño de procesos.
- **Arranque por petición:** ~15 ms de PHP en `/up` (sin consultas): 30 proveedores de módulo, Fortify, Horizon,
  Pennant, Sanctum, MCP. Los ajustes de la plataforma se leen de Redis (una ida en el arranque y otra en
  `RefreshPlatformSettings`); el middleware de espacio de trabajo hace 3 consultas (persona, espacio, membresía). No
  hay consultas pesadas en el arranque. Lo que más bajaría este piso es el modo *worker* (§7.2, 2).
- `GET inbox/metrics` sin `?days=` responde 500 (`validate()` no devuelve la clave): la SPA siempre la manda, pero un
  cliente de la API no.

## 7. Recomendaciones pendientes (priorizadas)

### 7.1 SPA (tocan rutas, pantallas o el menú: para el rediseño)

**Estado (rediseño v2, frente base):** 1, 2, 3, 4, 5, 7 y 8 hechos. Arranque 381 → 248 kB gzip (textos 120 → 15 kB);
Inicio en frío ≈ 264 kB más sus textos (≈ 15 kB), la gráfica llega después; CLS medido en celular con 4G lento y CPU
4×: Inicio 0,205 → 0, Perfil 0,148 → 0, Recomendaciones (hallazgos) 0,265 → 0, Tableros 0,074 → 0, Contactos 0. El 6
no se pudo reproducir aquí: Canales ya pide `/channels` una sola vez y en esta base ningún espacio tiene un canal de
conversación, así que la Bandeja muestra su bloqueo y no pide conversaciones; queda por medir con un canal conectado.
Las gráficas de Avisos de stock y Fidelización usan las perezosas `TrendChart` y `StackedBars` (frente En tu web), y
las de Predicciones y Encuestas (NPS y CSAT), `CategoryBars` y `LineTrend` (frente de Resultados): ninguna pantalla
importa Recharts directo salvo la gráfica mensual del perfil, que ya se carga aparte con `lazy`.

1. **Textos por módulo con su pantalla** (−100 kB gzip del arranque, ~−0,5 s en 4G lento). Hoy `lib/i18n.ts` mete
   los 39 archivos de `locales/es-CO/` en el arranque. El arranque necesita solo `es-CO.json` (menú, comunes: ~10 kB
   gzip). Cada `lazy` de `features/*/routes.tsx` puede esperar sus textos junto con la pantalla
   (`await Promise.all([import('./Página'), cargarTextos('contactos')])`, con `i18n.addResourceBundle(lng,
   'translation', textos, true, true)`), y lo que usa el menú o ⌘K de otro módulo pasa a `es-CO.json`.
2. **`LoginPage` perezosa** en `app/router.tsx` (como las demás): saca zod y react-hook-form (35 kB gzip) del arranque
   de quien ya tiene sesión.
3. **Gráficas perezosas dentro de Inicio, Perfil y Analítica** (Recharts, 117 kB gzip): primero los KPI y el texto,
   la gráfica cuando llega su chunk (o al entrar en pantalla). Inicio pasaría de 136 a ~20 kB.
   Con 1 a 3 el Inicio en frío baja de ~517 a ~265 kB gzip antes de pintar (la gráfica llega después): es lo que hace
   falta para acercarse a «< 2 s en 4G».
4. **Saltos de diseño (CLS)** medidos: Inicio 0,125 (escritorio) y 0,257 (celular), Contactos 0,216, Perfil 0,207 y
   Hallazgos 0,308 (celular). Vienen de contenido que llega después y empuja lo de abajo (las rejillas de KPI y las
   tarjetas de Inicio, la barra de filtros de Contactos, avisos que aparecen arriba de Hallazgos). Skeletons con la
   altura final, avisos con su espacio reservado (o debajo) y filtros pintados desde el primer render.
5. **Precarga al pasar el puntero o enfocar** un enlace del menú (`queryClient.prefetchQuery` de las consultas de la
   pantalla y el `import()` de su chunk): hoy la primera visita a cada pantalla espera chunk + API (150–250 ms en
   escritorio, 250–650 ms en 4G).
6. **Hecho (frente de Conversaciones y Configuración):** con un canal desconectado con historial la clínica de la demo abre la bandeja; al abrirla sale cada consulta una vez (la lista la pide la página, una sola). Lo que se repetía eran las acciones: cada una invalidaba todo `['ws', ws, 'inbox']` (chat, perfil, plantillas, respuestas rápidas, equipo y métricas). Ahora la respuesta deja el chat en la caché y solo se refresca la lista (cambiar el modo de la IA: un PATCH y la lista), el tiempo real refresca listas y chats, las plantillas se piden solo con la ventana cerrada o al abrir «Plantilla» y «Disponible» ya no avisa al entrar si está apagado. Canales es ahora una tarjeta de Conexiones (`/channels` una vez). Antes decía: **Peticiones duplicadas** al abrir la Bandeja (`inbox/conversations` dos veces y, con un chat abierto, también el
   chat y el panel) y Canales (`/channels` dos veces): revisar las claves y las invalidaciones de esas pantallas.
7. **La paleta ⌘K (cmdk) y los diálogos del menú** pueden cargar al abrirse (unos 15 kB del grupo `ui`).
8. **Consola limpia:** React Router avisa «No `HydrateFallback` element provided» en cada carga (rutas perezosas sin
   `HydrateFallback`; `app/router.tsx`).

### 7.2 Backend

1. **Tablero de mensajería** (~300 ms sin caché): un resumen diario por canal y origen (como `message_archive_daily`)
   para los días cerrados, y solo hoy desde `messages`.
2. **FrankenPHP en modo *worker*** (Laravel Octane): el arranque por petición baja de ~15 ms a ~2 ms. Antes, revisar el
   estado entre peticiones (singletons, estáticas, `CurrentWorkspace` es *scoped*).
3. **OPcache:** revisar `opcache_get_status()` en producción (`interned_strings_usage`, `cache_full`) y, si se llena,
   subir `opcache.interned_strings_buffer` (8 MB por defecto; con Laravel y sus paquetes suele quedarse corto) en
   `infra/config/php/90-growth.ini`.
4. **Cohortes, comprados juntos y productos de entrada** a las tablas del cálculo nocturno, como pide
   `hub/CLAUDE.md` §10 (hoy en caché por hora).
5. **Línea de tiempo del perfil** (~190 ms para el cliente con más historia): una proyección en ClickHouse ordenada
   por contacto (vista materializada por `contact_id` y `anonymous_id`) la llevaría a pocos ms.
6. **Primeros pasos** (~60 ms de SQL): la venta recuperada con `OR id IN (subconsulta)` no usa índices; partirla en dos
   consultas.

## 8. Auditoría de diciembre de 2026 (0.42.0)

Revisión de velocidad y memoria de toda la app sobre la 0.41.0, en tres frentes: la SPA, las peticiones a la API y los
trabajos en segundo plano.

### 8.1 SPA

Tamaños gzip del build final:

| | Antes | Después | Cambio |
|---|---|---|---|
| Arranque | 297.182 B (31 archivos) | 272.914 B (32) | −8,2 % |
| Bandeja (lo que suma la ruta) | 104.327 B | 90.946 B | −12,8 % |
| Automatizaciones (lo que suma la ruta) | 132.118 B | 47.298 B | −64 % |
| Estudio del agente (lo que suma la ruta) | 133.436 B | 117.278 B | −12 % |

1. **Bandeja en tiempo real.** Los avisos se juntan cada 750 ms (`createEventBatcher` y `applyInboxBatch` en
   `features/inbox/api.ts`): el primero se aplica enseguida y los demás van en un solo lote. Solo se vuelve a pedir el
   chat que cambió, no todos. El contador del menú usa el mismo lote y una confirmación de entrega ya no lo recarga. La
   lista conserva todas sus páginas (sin `maxPages`), para que subir en ella no se rompa.
2. **Chat.** Lo que se calcula a partir de los mensajes se guarda mientras no cambian, los formateadores de hora y de
   día se crean una sola vez (`chatTime`, `dayKey` en `features/inbox/lib.ts`) y cada mensaje se vuelve a dibujar solo
   si cambió (`MessageRow` y `ChatPane` con `memo`).
3. **Formatos.** `lib/format.ts` reutiliza los objetos `Intl` desde una caché con tope (`lib/intlCache.ts`); el
   resultado es el mismo.
4. **Automatizaciones.** Los colores de las categorías viven en `flows/builder/categoryTone.ts`: la lista ya no descarga
   el editor de flujos (React Flow). `features/flows/noReactFlow.test.ts` lo vigila.
5. **Tiempo real bajo demanda.** `laravel-echo` y `pusher-js` (unos 26 kB) se cargan con `import()` en
   `lib/realtime.ts` solo cuando una pantalla los necesita; si la carga falla, se reintenta.
6. **Lista de chats.** Filas con `memo`, `useRowViewers` con `useShallow` y `content-visibility: auto` en las filas
   (no en el chat, porque movería el desplazamiento).
7. **Audios y videos del chat** con `preload="none"`: no se bajan hasta reproducirlos; la duración aparece al tocarlos.
8. **Llamadas.** La frecuencia de consulta cambia en el momento en que se cae o vuelve el tiempo real (`usePollInterval`, 0.84.0): antes se
   leía al terminar la vuelta que corría, y con 30 s de espera una llamada, que suena 45, podía no sonar.
9. **Asignar un chat.** `useInboxAgents(ws, poll)` consulta la lista de personas solo con el menú abierto.
10. **Diálogos y pestañas de la bandeja perezosos** (`lazyDialog`): Preferencias, Plantilla, Producto, Cupón y las
    pestañas Métricas y Ajustes se bajan la primera vez que se abren.
11. **Estudio del agente.** Revisar, Conocimiento, Entrenar, Agentes y Versiones se bajan solo al abrir su
    `?seccion=` (con `Suspense`); `useReviewCounts` vive en `reviewCounts.ts`.
12. **Service worker.** `inbox-sw.js` ya no tiene un manejador de `fetch` vacío: el navegador no pasa cada petición
    por él.
13. **Reseñas.** Las fotos llevan `loading="lazy"` y `decoding="async"`.

Pruebas: `features/inbox/performance.test.tsx`, `lib/intlCache.test.ts` y `features/flows/noReactFlow.test.ts`.


### 8.2 API

Medido con 3.000 chats, 60.000 eventos de chat, 20.000 pedidos, 20.000 carritos, 60.000 turnos de la IA y 2.000 leads,
con la caché vacía:

| Petición | Consultas | ms de SQL | ms en total |
|---|---|---|---|
| `GET home` (Inicio) | 268 → 223 | 2.629 → 1.052 | 3.176 → 1.423 |
| Bandeja, página siguiente (`before=`) | 17 → 10 | 19 → 13 | 33 → 26 |
| `inbox/metrics?days=30` | 15 → 27 | 312 → 287 | 948 → 385 |
| `leads/board` | 58 → 32 | 79 → 56 | 152 → 114 |

La memoria pico bajó de 580 a 524 MB. Las métricas de la bandeja hacen más consultas porque los carritos se buscan por
lotes, pero tardan menos de la mitad.

1. **Memo por petición** (`App\Support\Cache\RequestMemo`, `scoped`): solo lo enciende `MemoizeSafeRequests` en los
   GET y HEAD de la API, y lo apaga y vacía al terminar, aunque haya una excepción. En los jobs, la consola y las
   escrituras siempre calcula. Guarda las ventas del periodo de `MoneyGenerated` (hasta 6 periodos y listas de hasta
   20.000 filas), `AgentSettings::current`, `AiAvailability::reason`, `InboxTeam::idsOf`, `InboxQuery::workspaceOf` y
   el `MAX(sites.last_event_at)` de `MetricQueryRunner`.
2. **«Dinero generado»** busca los carritos y el último turno de la IA solo de los pedidos del periodo, por lotes de
   1.000, con las mismas cifras.
3. **Quién escribió cada mensaje:** la columna virtual `conversation_events.message_id` con índice reemplaza
   `JSON_VALUE(data, '$.message') IN (…)` en la bandeja, sus métricas, «Dinero generado» y el seguimiento del agente.
4. **Métricas de la bandeja** agrupadas en SQL por tipo y autor, sin cargar modelos.
5. **Cifras de la IA** (Inicio, resumen del día, informes, «Hoy»): `AgentPerformance::counts` cuenta en SQL, sin traer
   IDs a PHP.
6. **Bandeja, páginas siguientes:** solo `data` y `next_before`; la SPA ya toma los conteos, los números y los equipos
   de la primera página. La última vista en ClickHouse se busca en 90 días.
7. **Tablero de Leads:** las filas de todas las columnas en una pasada. **`/api/me`:** las llamadas de WhatsApp de
   todos los espacios de trabajo en una consulta.
8. **Audios y videos de la bandeja** con `Range` (206) desde el disco local, sin cambiar los permisos.
9. **Índices nuevos** (migración `2027_02_23_420100`): `contacts (workspace_id, merged_into_id)`, cuatro en
   `conversations`, dos en `carts`, `ai_agent_turns (workspace_id, cart_id)` y `conversation_events (workspace_id,
   message_id)`.

Queda propuesto, sin hacer: buscar por nombre con una tabla de prefijos (`contact_name_prefixes`) en lugar de
`JSON_CONTAINS` sobre `name_prefix_bidx`, que hoy recorre todos los contactos del espacio de trabajo.

Pruebas: `tests/Feature/Performance/RequestMemoTest.php` y las nuevas de `MoneyGeneratedTest`, `AgentTodayTest`,
`InboxPagingTest` e `InboxMediaTest`.

### 8.3 Trabajos en segundo plano y memoria

Los trabajos de fondo y los listeners salen temprano y barato:

| Caso | Antes → después |
|---|---|
| Un evento que ningún destino de anuncios envía | Carga el espacio de trabajo y los destinos → 0 consultas |
| Un mensaje entrante de solo texto | 5 jobs y 13 consultas → ninguno |
| 20 vistas de producto con un run vivo en el flujo | 60 consultas → 0 |
| 10 eventos de un contacto viejo (webhooks) | 10 lecturas del contacto → 1 |
| Niveles VIP de 25 contactos | 158 consultas → 60 (sin cambios: 103 → 5) |
| N.º de compra de los pedidos de un contacto | Una actualización por pedido → 2 consultas, y ninguna escritura si nada cambió |

1. **Conversiones:** `ConversionRouter` pregunta primero a `Measurement\Support\DestinationEvents` (los eventos de los
   destinos activos en la caché `ws:{id}:conv:events`, que se borra al guardar o borrar un destino).
2. **Entrantes:** `InboundMessageReceived` lleva `InboundHints` (sin datos personales: si es WhatsApp, si trae botón,
   `ref:` o si es corto) y sus listeners deciden con `shouldQueue()` antes de encolar.
3. **Leads y webhooks:** `LeadSignalsListener` mira la bandera `ws:{id}:leads:any` antes de `Workspace::find`;
   `FanOutWebhooks` lee solo cuatro columnas del contacto y recuerda los ya vistos.
4. **Ráfagas:** `EnterFlowJob` es único por flujo y contacto y `Flows\Support\LiveRunHint`
   (`ws:{id}:flowlive:{flujo}:{contacto}`, 10 min) evita encolar entradas mientras hay un run vivo.
   `SyncImaginaWhatsReplies` es único por conversación. `DailySummary` revisa si ya se envió antes de calcular.
5. **Vueltas programadas:** `igr:sessions` salta los espacios de trabajo sin eventos en la ventana y `SessionsBuilder`
   limita `identity_map` a los `anonymous_id` de la ventana. `igr:billing:usage --changed` reutiliza el conteo de
   contactos guardado. `igr:attribution:backfill` usa `orders.attribution_attempted_at` y ya no repite cada noche los
   pedidos viejos sin canal. `igr:flows:date-triggers` usa rangos de fecha que aprovechan los índices y deja fuera a
   quien ya entró con su clave (también destraba los umbrales con más de 5.000 personas). La calificación de las
   conversaciones (`AgentScoreCommand`) correlaciona por `workspace_id` y usa su índice.
6. **Por lotes:** los niveles VIP salen por lotes de 1.000 con dos consultas agrupadas (`EvaluateTier::metricsFor`) y
   el n.º de compra se escribe con un solo `UPDATE … ROW_NUMBER()` por contacto. Con la misma fecha, ahora desempata el
   ID del pedido.
7. **Memoria:** `SyncAudience` compara lo ya enviado por páginas de 1.000 por clave y manda las altas y bajas por
   lotes, sin tener la audiencia completa dos veces en memoria. Queda una idea: guardar en `audience_members` una huella
   sin cifrar para no descifrar a quien no cambió.

Pruebas: `tests/Feature/Messaging/InboundHintsTest.php`, `tests/Feature/Loyalty/TierBatchTest.php`,
`tests/Feature/Contacts/RecalculateContactStatsTest.php` y las nuevas de `ConversionRouterTest`,
`AnalyticsSessionsTest`, `AttributionTest`, `UsageIncrementalTest`, `AudienceSyncTest`, `ConversationQualityTest`,
`FlowEngineTest`, `WebhooksTest` e `ImaginaWhatsTest`.

---

## 9. Muchos clientes a la vez (0.72.0)

La pregunta era si la plataforma aguanta cientos o miles de negocios sin ponerse lenta y sin que uno frene a los demás.
Se midió con una copia armada como producción (FrankenPHP con 8 hilos, MariaDB 11.4 con `flush = 1` y binlog, ClickHouse,
Redis, Horizon con los supervisores del perfil estándar y 24 procesos de IA) en una máquina de **4 núcleos y 16 GB**, con
1.000 negocios, 100.000 conversaciones y 1.000.000 de mensajes.

**La hora pico de un negocio** en la simulación: 15 mensajes de WhatsApp que la IA contesta (entender, responder y
clasificar; 4,5 s el modelo principal y 1,2 s el económico), los 3 estados de cada respuesta, 6 de cada 10 con el panel
abierto en la bandeja, un visitante con el chat de la web abierto y 180 envíos del navegador con 4 eventos. Todos en su
hora pico a la vez: más de lo que pasa de verdad.

### 9.1 Resultados

| | 100 negocios | 300 | 500 | 1.000 |
|---|---|---|---|---|
| Peticiones por segundo | 13 | 38 | 62 | (la máquina no alcanza) |
| Lista de chats, p50 / p95 | 77 / 109 ms | 98 / 210 ms | 1,2 / 3,6 s | más de 10 s |
| Eventos del navegador, p50 / p95 | 24 / 37 ms | 30 / 62 ms | 54 / 129 ms | 84 / 220 ms |
| Respuesta de la IA, p50 (incluye la espera a que terminen de escribir) | 10,8 s | 10,8 s | 11,8 s | 22 s |
| Núcleos en uso | 1,3 | 2,6 | 3,8 | 4 (llena) |
| Errores | 0 | 0 | 0 | 0 |

- Crece parejo: cada 100 negocios en hora pico piden **unos 0,8 núcleos** (0,45 las páginas, 0,13 MariaDB, 0,1 las colas,
  0,06 la ingesta y el resto ClickHouse y Redis). El límite es el procesador, no la base de datos.
- Llena, la máquina responde más lento pero no pierde nada: los eventos del navegador (otro proceso) casi no lo notan.
- **Disco:** un millón de mensajes ocupa 2,6 GB en MariaDB.
- **Memoria:** cada proceso de cola usa ~63 MB propios (79 MB con OPcache en la línea de comandos: por eso va
  `opcache.enable_cli = 0`, que además baja cada tarea programada de 0,51 a 0,27 s de CPU).
- JIT y más memoria de textos en OPcache: sin diferencia medible, así que no se pusieron.

### 9.2 Reparto justo entre negocios (`App\Support\Queue`, hub/CLAUDE.md §15)
Cada negocio tiene un cupo de trabajos por cola. Con la campaña de uno (miles de envíos), los demás siguen saliendo al
llegar; antes esperaban a que terminara. El costo es un script de Lua por operación (~50 µs).

### 9.3 La IA que contesta en el chat
`ai:live` tiene sus procesos: cada uno atiende un mensaje en unos 7 s, así que **N procesos contestan unos N × 510 mensajes
por hora**. Los pone `growth-system` según la RAM (docs/despliegue.md §7): 6 con 4 GB, 12 con 8 GB, 24 con 16 GB, 49 con
32 GB. Con menos de 2 GB hay uno solo: dos personas que escriben a la vez esperan una detrás de la otra.

### 9.4 El chat de la web y el panel
- **Chat de la web** (docs/diseno/chat-web.md §9): consultar sin novedades pasó de ~12 consultas y 40 ms de CPU a **cero
  consultas y 13 ms**, y con la conexión abierta se consulta cada minuto y no cada 8 segundos. 500 chats abiertos: de
  2,5 núcleos a 0,1. Se probaron 2.000 conexiones a la vez por el borde: 129 KB cada una (43 en la app y 83 en Caddy), y
  un aviso llega en ~50 ms.
- **Bandeja:** los siete conteos de la lista salen de una sola consulta (`InboxQuery::openCounts`; la lista pasó de 22 a
  16 consultas) y con el tiempo real conectado la vuelta de respaldo es cada 60 s, no 30.
- **Bandeja con miles de chats abiertos (0.84.0):** quién es personal se compara con la lista de esos contactos (hasta 500) en
  vez de buscarlo por cada chat: con 15.000 abiertos, contar pasó de 370 a 60 ms y la lista completa de 400 a 80. No se
  guardan los conteos unos segundos: el número se quedaría viejo hasta la siguiente vuelta. **Ráfagas:** un aviso ya no
  cancela la petición que viene en camino (la lista no cargaba nunca con mensajes cada 0,4 s); los que llegan mientras tanto
  se juntan y se pide una vez más al terminar (`refreshLive`). Con varias páginas cargadas, un aviso pide solo la primera
  (`withFirstPage`): con 25 páginas eran 26 peticiones y 683 KB por mensaje.
- **Los botones de IA del panel (0.84.0, `PanelAi`):** esperan a la IA en los mismos hilos que la bandeja. Con 2 hilos y dos
  personas tocando «Sugerir» con la IA lenta, la lista de chats y `/up` daban 503. Ahora solo la mitad de los hilos
  (`GROWTH_PHP_MAX_THREADS`; `IGR_AI_PANEL_REQUESTS` para otro número) puede estar esperándola, y cada petición la espera
  45 segundos como máximo. Lo que contesta el agente en los chats va por la cola: no usa estos cupos.
- **«Con tiempo real» es que los avisos llegan (0.84.0, `lib/realtime.ts`):** no basta con el websocket. Si el hub no contesta el
  permiso de un canal (ocupado, una actualización), pusher-js no lo repite: el panel se quedaba sin avisos y consultando cada
  minuto hasta recargar. Ahora ese canal cuenta como «sin tiempo real» (se consulta cada 5 s), y el permiso se vuelve a pedir a los 2,
  4, 8, 16 y 30 s, con algo de azar para que no vuelvan todos juntos; si el hub dice que no (403), cada 5 minutos.
- **Tiempo real del panel (Reverb):** PHP sin una extensión de eventos no pasa de 1.024 conexiones (medido: 1.017
  pestañas). Con `php-zts-uv`, que el instalador pone desde la 0.72.0, se probaron 4.000 a 15 KB cada una. En un servidor
  instalado antes: docs/despliegue.md §10.

### 9.5 Qué servidor para cuántos negocios
Con los negocios en su hora pico a la vez y un 30 % de margen:

| Servidor | Negocios | Mensajes por hora que contesta la IA |
|---|---|---|
| 2 núcleos, 2 a 4 GB | hasta 15 (2 GB) o 50 (4 GB) | 500 a 3.000 |
| 4 núcleos, 8 GB | hasta 300 | 6.000 |
| 8 núcleos, 16 GB | hasta 600 | 12.000 |
| 16 núcleos, 32 GB | hasta 1.200 | 25.000 |
| Más | separar la base de datos de la aplicación (docs/despliegue.md §10.3) | |

Un negocio muy activo cuenta por varios: 150 mensajes en su hora pico son 10 de los de la tabla.

### 9.6 Saber cuándo crecer (`App\Support\Monitor\ServerLoad`)
`growth:monitor` toma una muestra por minuto (procesador, memoria disponible y respuestas de la IA en fila) y guarda la
suma de cada hora. Plataforma → Instalación (e `igr:doctor`) dice si el servidor da abasto, con el pico de 24 horas, y
avisa con qué ampliar si pasó más de 30 minutos al límite.

### 9.7 Lo que sigue si hace falta
- **PHP que no arranca en cada petición** (modo *worker* de FrankenPHP): 11 ms de los ~45 de una petición son arrancar
  Laravel. Pide revisar que nada quede en memoria entre un negocio y otro; vale la pena desde unos 600 negocios.
- **Base de datos aparte** y réplicas de la app: docs/despliegue.md §10.3.

Pruebas: `FairRedisQueueTest`, `WebChatLiveTest`, `ServerLoadTest`, `HorizonProfileTest`, `infra/tests/system`. Los guiones
de carga (datos, simulador, costo por petición y conexiones) quedaron fuera del repositorio, como los de §1.

## 10. Nadie hace fila detrás de la IA ni de una tienda lenta (0.84.0)

Con 2 hilos por proceso (servidor pequeño) bastaban dos personas esperando un texto de la IA para que el panel y los avisos de
WhatsApp de **todos** los negocios hicieran fila; y dos visitas que pidieran un cupón a una tienda lenta, para que la hicieran
los eventos y el chat de la web. Qué proceso atiende cada cosa y por qué: docs/despliegue.md §7.

Se midió con el borde y los tres procesos web de verdad (FrankenPHP 1.14, la app con su base) mientras varias peticiones
esperaban 6 segundos a otro sistema, 4 pedidos por segundo de cada tipo durante 14 s. Tiempo a la mitad / el más lento:

| Servidor y espera | | Panel | Avisos de WhatsApp | Chat de la web | Eventos |
|---|---|---|---|---|---|
| 2 núcleos, 4 esperando a la IA | antes | 10,6 / 13,9 s | 10,6 / 13,9 s | 39 / 89 ms | 34 / 130 ms |
| | ahora | 50 / 165 ms | 50 / 107 ms | 47 / 100 ms | 35 / 114 ms |
| 2 núcleos, 8 esperando a la IA | antes | 6 de cada 10 con error 503 | 6 de cada 10 con error 503 | 52 / 139 ms | 47 / 141 ms |
| | ahora | 52 / 238 ms | 45 / 82 ms | 46 / 94 ms | 29 / 87 ms |
| 2 núcleos, 14 esperando a la IA | ahora | 57 / 714 ms | 51 / 92 ms | 54 / 106 ms | 35 / 95 ms |
| 2 núcleos, 4 esperando a una tienda | antes | 51 / 169 ms | 44 / 149 ms | 4,6 / 8,9 s | 4,4 / 15,2 s |
| | ahora | 100 / 362 ms | 96 / 202 ms | 94 / 242 ms | 69 / 174 ms |
| 4 núcleos, 12 esperando a la IA | antes | 4,7 / 7,5 s | 4,6 / 7,5 s | 42 / 279 ms | 38 / 290 ms |
| | ahora | 40 / 172 ms | 39 / 90 ms | 45 / 99 ms | 33 / 76 ms |

**Memoria.** Los tres procesos juntos ocupan 246 MB en reposo, igual que antes; con 8 esperando, 304 MB, y con 14, 330 MB
(antes, 274 MB con la fila llena). Cada hilo de más son unos 5 MB y se suelta cuando pasa.

**Reiniciar `growth-app` con dos chats de la web abiertos** (lo que hace cada actualización), con gente usando el panel:

| | Tarda en salir | Panel | Avisos de WhatsApp |
|---|---|---|---|
| antes | 30,9 s (systemd lo corta) | 80 de 216 peticiones con error 502, la mitad espera 10,9 s | 48 de 130 con error 502 |
| ahora | 15,1 s | ninguna falla, la más lenta 288 ms | ninguna falla, la más lenta 82 ms |

Pruebas: `hub/tests/Unit/Config/EdgeRoutingTest.php` (a dónde va cada dirección) e `infra/tests/system` (los hilos de cada
perfil y el arranque con una FrankenPHP que no los entiende).

## 11. Campañas y automatizaciones con mucha historia (0.84.0)

Quién respondió a una campaña se sacaba cruzando todos los mensajes de cada persona, de todas las campañas, tres veces por
visita (toda la vida, este mes y el mismo tramo del anterior). El tiempo crecía con cada envío. Medido con un negocio de
30 campañas de 10.000 personas (300.000 mensajes y 15.000 respuestas), en una máquina compartida con 128 MB de memoria para
la base: los tiempos reales son menores, la proporción es la misma.

| Qué | Antes | Después |
|---|---:|---:|
| `GET campaigns`, primera visita | 15,8–17,1 s | 2,2–3,2 s |
| `GET campaigns`, las siguientes | igual que la primera | 0,01–0,25 s |
| Respuestas del mes de las automatizaciones (300.000 mensajes) | 3,7 s | 0,35 s |

- **`ReplySales`** parte de los mensajes que llegaron en los días de cada campaña (inicio, fin y ventana; los que se tocan se
  juntan) y de ahí va al destinatario (`campaign_recipients`, llave campaña y contacto) y al mensaje que recibió. En
  automatizaciones, que no tienen lista de destinatarios, acota las fechas de los dos lados.
- **`CampaignList`** trae una página de 20 y **`CampaignListResults`** calcula solo esas, en lote, y guarda lo pesado por
  campaña: horas para las cerradas, cinco minutos para las recientes y nada para la que está saliendo.
- Pruebas: `CampaignListPagesTest` (páginas, filtros, solo lo visible y lo guardado) y `CampaignMoneyTest` (mismas cifras).

## 12. El tablero de la agencia con muchos clientes (0.84.0)

Cada cliente eran unas 54 consultas mientras la persona esperaba: su dinero del mes y del anterior, sus ventas por chat, su plan, si la
IA puede responder y cómo va su configuración. Medido con 51 clientes de 40 pedidos cada uno (con más historia, cada uno pesa más):

| `GET agency/overview` | Tiempo | Consultas |
|---|---:|---:|
| Antes, todo en la visita | 2,4 s | 3.630 |
| Primera vez (3 calculados y los demás por la cola) | 0,13 s | 182 |
| Con lo último calculado | 0,03 s | 9 |

- **`ClientFigures`** guarda un día lo que pesa de cada cliente. Con más de 2 minutos se muestra igual y `RefreshClientFigures` lo
  vuelve a calcular en la cola `default`, 20 clientes por trabajo. Si la cola no corre, cada visita calcula otros tres. Lo que cambia de un
  momento a otro (chats por contestar, WhatsApp, la web, los hallazgos, el uso y, desde la 0.87.0, lo que se le cayó a cada uno) se lee de
  todos los clientes a la vez.
- La pantalla vuelve a preguntar cada 3 segundos mientras falte alguno y cada 30 si ya va un minuto. Uno que falla no frena a los demás:
  se anota (`igr.agency.figures_failed`), la pantalla lo dice y se intenta otra vez a los 2 minutos.
- Pruebas: `tests/Feature/Agency/AgencyOverviewSpeedTest.php` (10 clientes cuestan las mismas consultas que 2).

## 13. Los productos del archivo de una tienda (0.95.0)

El archivo se baja a un temporal, se abre como flujo (nunca entero en memoria) y se guarda una vez en limpio, comprimido, en el disco privado. Medido con un XML de 80 MB: 50.000 artículos, que son 10.000 productos de cinco tallas (60.000 filas en `products`), con 256 MB de memoria para PHP:

| Paso | Tiempo | Memoria |
|---|---:|---:|
| Leerlo y armar la muestra | 8,2 s | 30 MB |
| Guardarlo la primera vez | 10,9 s | 30 MB |
| Comparar uno sin cambios | 4,3 s | 80 MB |
| Uno con 100 productos distintos | 6,1 s | 80 MB |
| Lo que ocupa guardado | 1,1 MB | — |

- **Topes:** 20 MB al subirlo, 100 MB ya abierto, 50.000 artículos y 300 segundos de descarga. Un archivo comprimido que al abrirse pasa del tope se corta ahí.
- **Si no cambió, casi no cuesta:** se le pregunta a la tienda con `If-None-Match` y, si igual lo manda, se compara la huella. Sin cambios solo se escribe la hora, en una fila. Con cambios se escriben los productos distintos (`content_hash`), de a 500.
- **Dos veces al día, cada web a su hora:** el minuto sale del ID de la web, así que mil tiendas no se actualizan a la vez (`igr:products:refresh`, cada diez minutos). Todo va por la cola `analytics`; una colección de Shopify se lee por tandas de un minuto para no quedarse con un trabajador.
- **Dos a la vez no se pisan:** un candado por web; el segundo trabajo se va.
- Pruebas: `ProductFeedSourceTest`, `ProductFeedUpdateTest` y `FeedReaderTest`.
