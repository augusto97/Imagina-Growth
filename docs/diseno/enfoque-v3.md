# Enfoque v3: la conversación que vende al centro (0.15.0)

> Aplica la orientación de [`../estrategia.md`](../estrategia.md) a la interfaz. Reemplaza la arquitectura de
> información de [`rediseno-v2.md`](rediseno-v2.md) §3 (ocho secciones) y la primera vez de §4; el sistema visual, el
> diseño adaptable y el resto de ese documento siguen vigentes. Se valida con clientes en paralelo
> ([`../validacion-clientes.md`](../validacion-clientes.md)) y se ajusta con lo que salga antes de cerrar la 0.15.0.
>
> **Estado: implementado en la 0.15.0** (diciembre de 2026). Lo que cambió respecto a la propuesta va marcado como
> «Cómo quedó» en cada sección; lo de la investigación de competencia
> ([`../competencia-experiencia.md`](../competencia-experiencia.md) §3) que entró y lo que quedó para después, en §9.

---

## 1. Qué cambia y qué no

**Cambia:**
1. El menú pasa de ocho entradas a **seis**: Inicio, **Conversaciones**, Clientes, Resultados, **Estrategias** y
   Configuración. Conversaciones queda arriba, debajo del Inicio. Desde la 0.25.1 su entrada del menú abre la bandeja
   directamente (no su página de entrada), con el número de chats que esperan a una persona o, si no hay, sin leer, y en el
   celular y la tableta va, como «Chats», en una barra de abajo con Inicio, Clientes, Resultados y «Menú» (`rediseno-v4.md` §9). La
   página de entrada `conversaciones` sigue en su URL, en la miga y en ⌘K.
2. **Mensajes** y **En tu web** dejan de ser secciones: sus herramientas pasan a Estrategias, agrupadas por para qué
   sirven.
3. **Lo que no se usa no aparece en el menú:** una herramienta sale en la subnavegación de Estrategias solo si se está
   usando (§3). Todas siguen a un clic desde el catálogo de Estrategias y desde ⌘K.
4. **El Inicio empieza por las conversaciones** y el dinero que salió de ellas (§4).
5. **La primera vez termina con el agente atendiendo** en unos 10 minutos de trabajo del dueño (§5).

**No cambia:**
- Ninguna URL. Las secciones agrupan rutas que ya existen (`locate()` en `components/layout/nav.ts`); los enlaces, los
  avisos y los atajos «g x» de antes siguen sirviendo.
- Los permisos (`ability`), el plan (`module`), lo que necesita cada pantalla (`requires`) y el tipo de negocio
  (`audience`): los bloqueos que enseñan de rediseno-v2.md §3 siguen igual.
- El sistema visual, el diseño adaptable y las pantallas por dentro.

---

## 2. El menú nuevo

| # | Sección | Para qué (texto bajo el título) | Contiene |
|---|---|---|---|
| 1 | **Inicio** | Lo que vendiste por tus conversaciones y qué hacer hoy | `/` |
| 2 | **Conversaciones** | Atiende y vende por WhatsApp, Messenger e Instagram con tu equipo y tu agente con IA | Bandeja `bandeja` · Agente con IA `bandeja/agente` · Cobros `cobros` (0.81.0, solo si el negocio cobra por enlace) |
| 3 | **Clientes** (o la palabra de la vertical) | Quién te compra, quién está por volver y en qué va cada uno | Personas `contactos` · Grupos `segmentos` · servicios: Hoy `hoy`, Leads `leads`, Agenda `agenda` |
| 4 | **Resultados** | Cuánto vendiste, desde dónde y qué hacer para vender más | Resumen `analitica` · Informes `reportes` · Recomendaciones `hallazgos` · Analista con IA `inteligencia` · Predicciones `inteligencia/predicciones` · Anuncios y conversiones `medicion` · ¿Cómo nos conociste? `encuesta` |
| 5 | **Estrategias** | Prende lo que vende en automático y ajusta sus herramientas | Catálogo `estrategias` + las herramientas en uso (§3) |
| 6 | **Configuración** | Conexiones, equipo y tu negocio | Igual que hoy |
| — | Agencia, Plataforma | Con su permiso | Igual que hoy |

### 2.1 Estrategias por dentro

La página de entrada sigue siendo el catálogo (objetivos, activas, recomendadas). Debajo, la subnavegación agrupa las
herramientas por para qué sirven:

| Grupo | Herramientas (ruta de hoy) |
|---|---|
| **Mensajes automáticos y campañas** | Automatizaciones `flujos` · Campañas `campanas` · Calendario comercial `campanas/calendario` · Plantillas `plantillas` (desde la 0.34.0, «Crear con IA» `copiloto` ya no va en el menú: se abre desde Plantillas y desde los botones «Crear con IA» de cada pantalla) |
| **Captar contactos** | Popups y formularios `en-el-sitio` · Páginas de captura `paginas-de-captura` · WhatsApp con QR `whatsapp-qr` · Leads de anuncios `leads-de-anuncios` · Cotizador `en-el-sitio/cotizador` |
| **Vender más en tu web** | Productos recomendados `en-el-sitio/recomendaciones` · Avisos de stock y precio `en-el-sitio/avisos` · Banners personalizados `en-el-sitio/banners` |
| **Fidelizar y reputación** | Puntos y recompensas `fidelizacion` · Referidos y afiliados `referidos` · Reseñas `resenas` |

En el catálogo se agrega una pestaña **«Herramientas»** con todas, en uso o no, con su para qué sirve y la estrategia
que la usa. Así nada queda escondido para quien lo busca.

**Cómo quedó:** `NavItem.group` (`messages`, `capture`, `sell`, `loyalty`; nombres en `nav.groups.<grupo>`) arma la
subnavegación de Estrategias en esos cuatro grupos. La pestaña es `estrategias?vista=herramientas&grupo=…`
(`features/strategies/ToolsCatalog.tsx`): cada herramienta con su para qué sirve, si está en uso, la estrategia que la
usa (`StrategyCatalog` responde `tools` por estrategia) y «Fijar en el menú». Las páginas de entrada de antes
(`/mensajes` y `/en-tu-web`) llevan a esa pestaña con su grupo. La lista de herramientas es una sola para el hub y la
SPA (`Workspaces\Support\NavTools::KEYS` y `tests/fixtures/nav/tools.json`; las dos pruebas la revisan).

### 2.2 Estrategias sugeridas en cada sección (0.20.0, competencia #13)

En las páginas de entrada de Conversaciones y Clientes, debajo de las cifras, una franja discreta con 1 o 2 tarjetas
compactas: la estrategia que más ayuda ahí, lo que hay en juego con los datos del negocio (la frase de su potencial o,
si no hay, su promesa), «Activar» y «Ahora no». No es un banner: el título de la franja va en letra pequeña y las
tarjetas no llevan color de marca.

**Qué se sugiere** (`App\Domain\Strategies\Queries\SectionStrategies`, `GET sections/{section}/strategies`): cada
sección tiene puestos y cada puesto, sus candidatas del catálogo en orden. Gana la primera que le sirve al negocio
(tipo y vertical), está disponible o le falta configurar algo (`available`, `needs_setup`), no está en «Para hoy», la
persona no la dejó para después y no ocupa ya otro puesto. Un puesto sin candidata no se muestra; sin ninguna, no hay
franja.

| Sección | Puesto | Candidatas, en orden |
|---|---|---|
| Conversaciones | Seguimiento (de quien no respondió) | `service_lead` · `quote_followup` · `ai_reactivate` |
| Conversaciones | Cobrar lo pendiente | `payment_pending` · `abandoned_checkout` |
| Clientes | Que vuelvan a comprar | `replenishment` · `second_purchase` · `periodic_service` · `services_reactivation` |
| Clientes | Recuperar a quien se va | `winback` · `services_reactivation` · `lost_lead_revival` |
| Automatizaciones (0.34.0) | Recuperar ventas | `abandoned_cart` · `payment_pending` · `cod_confirm` · `abandoned_checkout` · `service_lead` · `quote_followup` · `lead_nurture` |
| Automatizaciones (0.34.0) | Que vuelvan a comprar | `second_purchase` · `replenishment` · `winback` · `cross_sell` · `periodic_service` · `services_reactivation` · `lost_lead_revival` · `renewal` |
| Automatizaciones (0.34.0) | Cuidar al cliente | `birthday` · `delivery_check` · `first_purchase_anniversary` · `appointment_confirmation` · `post_service` · `no_show_recovery` · `new_client_welcome` · `ai_reactivate` |

Automatizaciones (revisión de módulos M8) las muestra debajo de la lista, hasta tres en columnas. Ahí sí puede salir
lo que está en «Para hoy»: es la pantalla donde se prende.

- **Sin repetir «Para hoy»:** la misma lista que arma el Inicio (`HomeOverview::todayStrategies`, con los descartes de
  esa persona), no una copia de sus reglas.
- **«Ahora no»:** por persona y 30 días, guardado en el hub con el mismo mecanismo de «Para hoy» (`home_dismissals`,
  clave `section:<sección>:<estrategia>`, `DismissTodayItem`): no hace falta una tabla nueva y funciona igual en el
  celular y en la computadora. Descartarla en una sección no la quita de «Para hoy» ni de otra persona del equipo. Sale
  con «Deshacer» (`toast.undo`), que la devuelve (`DELETE …/dismiss`).
- **«Activar»** abre la hoja de la estrategia (`StrategySheet`) sin salir de la página.
- **En la SPA** (`features/strategies/SectionStrategies.tsx`, montada en `SectionHomePage`): solo con el permiso de
  estrategias (`manageMarketing`) y las que la persona puede activar (`canManage`); nunca la misma que ya propone
  «Empieza por aquí»; espera las cifras de la sección para no saltar el diseño; con la sección bloqueada (sin web, sin
  canal, fuera del plan) no sale.

### 2.3 El paso pendiente dentro de cada herramienta (0.20.0, competencia #15)

Con una estrategia prendida, la herramienta que usa (Automatizaciones, Popups y formularios, Puntos, Referidos,
Reseñas, Avisos, Cotizador, el estudio del agente, Anuncios y conversiones, Leads, Agenda) muestra arriba lo que le
falta: una línea («Recupera carritos abandonados: mientras Meta aprueba las plantillas, los mensajes salen por correo»)
y el botón que lo resuelve («Ver plantillas»). Se ven dos; el resto, con «Ver N más».

- **Sin reglas nuevas** (`App\Domain\Strategies\Queries\PendingSteps`, `GET strategies/pending-steps?screen=`): sale de
  lo que ya calcula el catálogo (`StrategyCatalog::evaluate`), uno por estrategia y en este orden: un problema del
  bloque prendido (canal caído, plantilla rechazada, web desconectada, IA apagada, el envío a los anuncios con error,
  con su arreglo), un requisito que falta (los obligatorios primero) o un flujo de apoyo que no se pudo prender, con lo
  que le falta. Lo que frena va antes que lo que conviene.
- **No repite lo que la pantalla ya avisa** (`PendingSteps::SELF_EXPLAINED`): el estudio del agente ya dice «El agente
  no puede responder todavía» cuando la IA no está disponible, así que arriba no sale otra vez y pasa al paso
  siguiente, si hay. Una pantalla que gane su propio aviso suma ahí sus códigos.
- **Qué pantalla:** las herramientas de cada bloque (`NavTools::BLOCK_TOOLS`) más las de otras secciones (el agente,
  anuncios, la agenda, los leads). La bandeja es un lienzo y no monta el aviso: lo de la asignación sale también en el
  estudio del agente. La lista de pantallas es la misma en `PendingSteps::screens()` y en el tipo `PendingScreen` de la
  SPA (una prueba la revisa).
- **En la SPA:** `StrategyPendingSteps` (`features/strategies/PendingSteps.tsx`), que cada herramienta monta debajo de
  su `PageHeader` con su clave: `<StrategyPendingSteps screen="flows" />`. Sin pasos o sin permiso de ver estrategias
  (`viewDashboards`), no pinta nada.

---

## 3. Lo que no se usa no aparece

Una herramienta sale en la subnavegación de Estrategias (y en la barra lateral expandida) si cumple **una** de estas:

1. **Tiene algo:** al menos una automatización, campaña, plantilla propia, popup, página de captura, QR, fuente de
   leads de anuncios, regla de recomendación o banner; o el programa de puntos, de referidos, de reseñas, de avisos o
   el cotizador está activo.
2. **La usa una estrategia activa o en pausa** (`workspace_strategies.refs`).
3. **Alguien la fijó** con «Fijar en el menú» (por persona).

Si no cumple ninguna, no aparece en el menú, pero sigue en el catálogo («Herramientas»), en ⌘K y en su URL. Al activar
una estrategia, sus herramientas aparecen solas y el menú lo muestra con un punto de «nuevo» la primera vez.

**Datos:** `GET /api/me` suma `workspace.in_use` (las claves de `NavItem` con algo, en lote para todos los espacios de
trabajo, en `Workspaces\Queries\WorkspaceFeatures`, sin una consulta por fila: `QueryBudgetTest`) y la persona,
`nav_pins`. La regla vive en un solo lugar en la SPA (`itemInUse()` en `nav.ts`, junto a `itemVisible` e `itemLock`).

Conversaciones, Clientes, Resultados y Configuración no se esconden: son el centro y la base. Lo que no aplica al tipo
de negocio ya se oculta hoy (`audience`).

**Cómo quedó:** `NavTools::inUse` calcula, en lote para todos los espacios de trabajo de la persona, qué herramientas
tienen algo y cuáles usa una estrategia activa o en pausa (`NavTools::BLOCK_TOOLS`: el bloque de cada estrategia →
la herramienta; `FOLLOWS`: lo que sirve a otra, como Plantillas y el Copiloto con Automatizaciones o Campañas y el Calendario con Campañas). `/api/me` responde
`workspace.in_use` y `workspace.nav_pins` (las mismas consultas con 1 o con 20 espacios: `QueryBudgetTest`).
«Fijar en el menú» se guarda por persona en `onboarding_user_states.nav_pins` (`PUT nav-pins {keys}`,
`Workspaces\Actions\SaveNavPins`, solo claves de `NavTools::KEYS`). La herramienta que se está viendo sale siempre en
el menú aunque no se use, para no perder el lugar. El punto de «nuevo» se recuerda en el navegador por herramienta.

### 3.1 El aviso de que el menú cambió (0.20.0)

Quien ya usaba la app con el menú de ocho entradas ve **una sola vez** una tarjeta discreta abajo a la derecha (abajo
y de lado a lado en el celular): «El menú cambió», una línea de por qué y «Ver qué cambió», que despliega en cuatro
líneas dónde quedó cada cosa (Conversaciones primero; Clientes y Resultados; los mensajes, campañas, popups, puntos y
reseñas en Estrategias → Herramientas; ⌘K para buscar). «Entendido» o la X la cierran para siempre.

**Criterio (en un solo lugar, `Workspaces\Support\MenuNotice::pending`):** la persona se registró antes de que saliera
la 0.15.0 (`users.created_at` < `MenuNotice::SINCE`, 2026-12-06 09:54 UTC, la publicación de la v0.15.0) y no lo ha
cerrado (`users.menu_notice_seen_at` vacío). Es **por persona**, no por espacio de trabajo: quien está en varios
negocios lo ve una vez. Quien llegó después nunca lo ve, porque nunca conoció el otro menú, y terminar la bienvenida
(`PUT onboarding {welcome_seen: true}`, `UpdateOnboarding::welcome`) lo da por visto. Caso límite aceptado: si un
servidor instaló la 0.15.0 días después de su publicación, quien se registró en ese hueco tampoco lo ve (conoció el menú
viejo pocos días).

**Cómo quedó:** migración `2026_12_17_200100_add_menu_notice_to_users` (`users.menu_notice_seen_at`), `/api/me`
responde `user.menu_notice` y `POST /api/me/menu-notice` (`MenuNoticeController`, 30 por minuto) lo cierra sin cambiar
la fecha si ya estaba cerrado. En la SPA, `components/layout/MenuNotice.tsx` dentro de `WorkspaceLayout` (textos en
`sections.menuNotice`, módulo que ya carga el marco); se esconde en el momento, sin esperar al hub. Pruebas:
`tests/Feature/Workspaces/MenuNoticeTest.php` y `components/layout/MenuNotice.test.tsx`.

---

## 4. El Inicio

### 4.1 Lo que se propuso

En este orden:

1. **Tus conversaciones hoy:** chats que esperan a una persona (con «Atender»), chats que la IA atendió hoy y cuántos
   resolvió sola, y **ventas desde conversaciones este mes** (la métrica que guía, estrategia.md §5). Para servicios:
   leads nuevos y citas de hoy.
2. **Tu agente necesita:** lo que espera en «Por revisar» (preguntas, propuestas para ordenar, reglas nuevas), con el
   número y un botón. No aparece si no hay nada.
3. **Lo que generó la plataforma este mes**, con el desglose por estrategia (como hoy).
4. **Para hoy** (como hoy).
5. **Tus estrategias:** activas, en pausa y una o dos recomendadas.

Sin un canal de conversación conectado, el primer bloque es «Conecta tu WhatsApp para que tu agente empiece a
atender», con el botón al asistente.

### 4.2 Cómo quedó

`GET home` (`HomeOverview` + `Home\Queries\HomeConversations`, consultas en lote) y `features/home`.

**El orden desde la 0.84.0** (auditoría 84, R26 y M1: en el celular «Para hoy» quedaba a tres pantallas y el aviso de que el
sitio no manda datos, al final de todo). En el celular, de arriba abajo:

1. Lo que frena el negocio, en **una sola tarjeta** con la misma fila para todo (`HomeNotices`): los avisos de `alerts`, un
   sitio que dejó de mandar datos y una conexión o un canal que ya se cayó. `noticesFor('urgent' | 'soon', …)` decide qué va
   en cada lugar y que nada se diga dos veces (el WhatsApp caído, la clave de IA). Lo que solo avisa (un sitio con retraso,
   una conexión por vencer) queda al final. Con más de cuatro se ven los tres primeros y un botón trae el resto.
2. «Tus conversaciones hoy» (quién espera y lo último que escribió, para quien usa la bandeja) y «Para hoy».
3. «Generado este mes» (antes «Tu dinero del mes»).
4. Los chats juntos: «Mientras dormías», «Mientras no estabas» y «Tus chats este mes».
5. «La primera semana de tu agente», «Tus estrategias» y las cifras del negocio.

En el escritorio, después de los avisos va la franja de «Mientras dormías» y «Mientras no estabas» y **«Para hoy» a todo el
ancho** (0.89.0: antes quedaba en la columna de la derecha, debajo del dinero, y en un portátil había que bajar para verla; es lo
que hay que hacer, así que va primero); después, una fila con las conversaciones y el dinero, y dos columnas: a la izquierda los
chats del mes; a la derecha la primera semana del agente y las estrategias. Lo que hace cada bloque:

1. **Lo que frena ventas** (`alerts`): WhatsApp desconectado, plantillas rechazadas o el tope de IA alcanzado, con el
   botón para resolverlo. No aparece si no hay nada.
2. **«Mientras no estabas»** (`away`): lo que atendió la IA, lo que resolvió sola, las ventas desde chats y quién
   espera, desde la visita anterior de la persona (`onboarding_user_states.away_from`: cuenta desde la visita anterior
   si pasaron más de 30 minutos y hasta 7 días; recargar no lo reinicia, y pasar el puntero por «Inicio» en el menú
   tampoco: la precarga va con `prefetch=1` y no marca la visita, 0.84.0). Solo si pasó algo. Encima, desde la 0.33.0
   (R10), **«Mientras dormías»** (`night`): lo que atendió, resolvió sola y vendió la IA en el último tramo fuera del
   horario del equipo y el tiempo que le ahorró, con cada cifra abriendo ese tramo (`period=night`). Solo si la IA
   atendió o vendió algo.
3. **Tus conversaciones hoy** (`ConversationsHero`): los tres que más llevan esperando a una persona con «Atender» (el
   que pasó la IA, marcado), si el agente está atendiendo y en qué modo, lo que atendió y resolvió sola la IA hoy y,
   en servicios, los contactos y las citas del día. «Abrir la bandeja» lleva su atajo (G B) a la vista. Sin canal de
   conversación, la invitación a conectar WhatsApp (a quien no puede conectar, pedírselo al dueño). Los nombres salen solo
   para quien puede ver los contactos (`viewAllContacts`); los demás ven cuántos esperan y desde cuándo (0.84.0).
4. ~~**Tu agente necesita**~~: desde la 0.89.0 es un punto de «Para hoy» (la pregunta del agente se contesta ahí mismo; lo que
   aprendió, se revisa en el estudio), no una tarjeta aparte (`se-mantiene-solo.md` §2). Las acciones propias que fallan porque el sistema del
   negocio no contesta bien (0.87.0) también, y van primero.
5. **La primera semana de tu agente** (`first_week`): en un canal, la ficha que cubre los temas clave y 10 respuestas
   revisadas («Así está bien» o corregida). Desaparece al completarse.
6. **Ventas desde conversaciones** (`ConversationSales`): el total del mes junto a las ventas del negocio (con el
   porcentaje), partido en lo que cerró la IA, lo que cerró el equipo y, en servicios, los clientes ganados por chat;
   «Cómo lo contamos» dice la ventana de días y qué cuenta (inteligencia.md §1). Debajo, el embudo corto del mes
   (chats → los atendió la IA → resolvió sola → compraron → dinero) y el tiempo que ahorró la IA: desde la 0.33.0 (R10)
   cada respuesta vale lo que tarda tu equipo en responder cuando está en el chat (la mediana de sus respuestas, dicha
   con la cifra); sin respuestas suficientes para medir, el supuesto de 1 minuto, dicho como supuesto
   (inteligencia.md §1).
7. **El dinero que generó la plataforma**, **Para hoy** y **Tus estrategias**. Desde la 0.89.0 «Para hoy» son tres puntos como
   mucho, con su cifra y el arreglo listo (`se-mantiene-solo.md` §2); se quita de un toque con su motivo («Más tarde», 3 días; «Ya
   lo hice», 30; «No me interesa», 90; `home_dismissals`) y el aviso trae «Deshacer» en lugar de preguntar. «Tus estrategias» son
   las prendidas, con la flecha del cambio frente al mes anterior; la que conviene prender es un punto de «Para hoy» y todas están
   en «Ver todas».

**Cada cifra se abre** (`GET home/detail?metric=&period=`, `Home\Queries\HomeDetail`, hasta 100 filas): las de chats
(`waiting`, `chats`, `attended`, `resolved_alone`) abren los chats, solo con la bandeja; las de dinero
(`conversation_sales`, `ai_sales`, `team_sales`, `lead_sales`, `generated`) abren las ventas con quién las cerró, en
una hoja lateral (`DetailSheet`), con el enlace a cada chat, pedido o lead. Desde la 0.33.0 (R6) Resultados abre la
misma hoja con sus fechas (`period=range&from=&to=`) y los pasos de su embudo (`replied`, `linked`), y «Mientras
dormías» con el tramo fuera de horario (`period=night`, R10).

**El resumen de cada mañana** (`igr:home:daily-summary`): a dueños y administradores, una vez al día y a la hora que
eligieron, cómo fue ayer y los puntos de «Para hoy», por correo (encendido de fábrica), WhatsApp o celular según «Mis
avisos» → «Resumen de cada mañana» (`daily_summary`, avisos.md; cambió en la 0.89.0, `se-mantiene-solo.md` §2.2). Si no
hay nada nuevo que contar, no sale.

---

## 5. La primera vez: agente atendiendo en 10 minutos

El asistente (`/w/:ws/configurar`) cambia de orden y suma un paso «Tu agente». Hoy: tu negocio → tu web → tu
historial → tus canales → estrategias → listo. Propuesta:

| Paso | Tienda | Servicios |
|---|---|---|
| 1 | Tu negocio | Tu negocio |
| 2 | Conecta tu web (el plugin; el historial se importa en segundo plano y su avance se ve en el Inicio) | Conecta tu WhatsApp |
| 3 | Conecta tu WhatsApp | Conecta tu web (opcional: «No tengo web» sigue sin ella) |
| 4 | **Tu agente aprende** | **Tu agente aprende** |
| 5 | **Pruébalo y elige cómo atiende** | **Pruébalo y elige cómo atiende** |
| 6 | Tus primeras estrategias (2 recomendadas) | Tus primeras estrategias (2 recomendadas) |
| 7 | Listo | Listo |

**Paso «Tu agente aprende»** (nuevo):
- Lee la web conectada (sus páginas, como «Traer páginas de mi web») y, si hay historial de WhatsApp
  (coexistencia o Imagina Whats), las conversaciones de los últimos meses.
- Propone **la ficha** (de qué se trata, qué ofrece, horario, pagos, envíos o cómo se agenda) y **las preguntas
  frecuentes** con las respuestas que ya dio el equipo. Nada se guarda sin que el dueño lo apruebe; cada parte se
  puede editar.
- Usa las mismas reglas que «Te pregunta» y «Ordena lo que sabe»: sin datos de clientes, las cifras solo si están en
  lo que leyó, y lo que no sabe queda como pregunta para después.

**Paso «Pruébalo y elige cómo atiende»:**
- Tres preguntas típicas del negocio para tocar y ver la respuesta, y un campo para escribir la propia.
- Cómo atiende en una elección: siempre / si tu equipo no responde en unos minutos / solo fuera de tu horario.
- Al terminar, el agente queda prendido en el modo elegido.

**Meta:** el 70 % de quienes conectan WhatsApp termina con el agente atendiendo el mismo día; el trabajo del dueño
(sin contar las esperas de Meta o de la importación) es de unos 10 minutos.

**Cómo quedó:**
- **El orden lo da el servidor** (`OnboardingState`): tienda (y los dos) negocio → web → WhatsApp → agente → pruébalo →
  estrategias → listo; servicios, WhatsApp antes que la web. El historial ya no es un paso: su avance y lo que aprendió
  van dentro de «Tu web» (`HistoryProgress`) y siguen en el Inicio; `?paso=history` abre «Tu web». Cada paso dice
  «Paso N de M».
- **«Tu agente aprende»** (`AgentStep`, `POST/GET onboarding/agent/learn`, `POST onboarding/agent/apply`): primero la
  plantilla del oficio (`Onboarding\Support\AgentTemplates`: vendedor, recepcionista, asesor comercial o atención al
  cliente; la recomendada por la vertical va marcada), que pone el tono, las habilidades y las instrucciones (solo si
  no había escritas). «Aprender de mi negocio» encola `LearnAgentSetupJob` (cola `ai`, uno a la vez) →
  `LearnAgentSetup` (función `agent_setup`, inteligencia.md §6.12): hasta 6 páginas del sitemap y 30 intercambios de
  los chats de los últimos 180 días. La propuesta vive un día en la caché, cifrada (`AgentSetupStatus`), y la pantalla
  la muestra editable: lo que sabe por tema (con «Propuesta» donde vino de la lectura; lo ya guardado manda), las
  preguntas frecuentes con casillas y lo que todavía no sabe, con un campo para responder ya. `ApplyAgentSetup` guarda
  solo lo aprobado (ficha con `SaveAgentProfile`, preguntas frecuentes con `SaveKnowledgeSource` sin repetir y hasta el
  tope del plan, lo que no sabe como preguntas en «Por revisar»). **No necesita un canal conectado:** se puede hacer
  mientras Meta termina de conectar.
- **«Pruébalo y elige cómo atiende»** (`TryStep`): las preguntas de práctica del oficio (`onboarding.agent_practice`)
  como chips y un campo propio, con la respuesta real del agente (`agent/sandbox`). Cada respuesta se marca «Así está
  bien» o «Yo lo diría así» (queda como pregunta frecuente con `teach`). Cuándo responde: siempre (recomendado), si tu
  equipo no responde en unos minutos o solo fuera de tu horario; «Dejarlo atendiendo» (`POST onboarding/agent/start
  {when}`, `StartAgent`, auditoría `agent.started`). Con el número conectado, «Pruébalo desde tu celular» abre
  `wa.me` con un saludo; sin canal, avisa que empieza a responder al conectar WhatsApp y lleva a ese paso.
  **Desde la 0.20.0** el paso trae el QR de ese enlace (`TryPhone`: el enlace con el saludo de
  `onboarding.try_greeting` y su QR en SVG con `QrImage`, como data URI en `GET onboarding`, sin librerías nuevas en la
  SPA): en el escritorio el QR es lo principal y el botón queda como «O ábrelo en este equipo»; en el celular, el botón.
  Debajo, **«Tu chat de prueba»** se llena en vivo: «Esperando tu mensaje…», el mensaje que llega, «Tu agente está
  escribiendo…» (o, si todavía no atiende, que falta «Dejarlo atendiendo») y «¡Listo! Así responde tu agente» con la
  respuesta y «Abrir en la bandeja». Es una consulta cada 3 s mientras espera y cada 6 s después (`useTryLive`, se
  detiene con la pestaña en segundo plano) a `GET onboarding/agent/live?since=` (`TryChat`): el último chat de WhatsApp
  del negocio con un mensaje del cliente desde `since`, con sus mensajes y quién escribió cada uno (cliente, agente,
  equipo o el celular). El primer llamado va sin `since` y el hub responde su hora, que la SPA reutiliza (el reloj del
  navegador no cuenta); `since` nunca pasa de ahora ni va más de 120 minutos atrás. Solo chats que la persona ve en la
  bandeja (`InboxQuery::visible`), filtrados por `workspace_id`, con el mismo permiso del paso (`manageInbox` y el
  agente en el plan), y nada en los registros. Sin WhatsApp, el paso queda como antes. Pruebas:
  `tests/Feature/Strategies/OnboardingTryPhoneTest.php` y `features/onboarding/agentSteps.test.tsx`.
- **Sin IA, sin el agente en el plan o sin permiso,** cada paso lo explica (qué hace, por qué no está y a quién
  pedírselo) y deja seguir; sin IA, la ficha se llena a mano y la usa igual en cuanto se encienda.
- **Estrategias:** siguen siendo 3 recomendadas (`StrategyCatalog::recommended(…, 3)`), no 2: se deja así hasta ver
  en la validación si la tercera se prende o se queda sin usar.
- **Lo que falta se ve (0.84.0):** el asistente solo marca ✓ lo que está hecho; un paso saltado queda «Pendiente» y se abre con
  un clic. Al elegir a qué se dedica el negocio, el paso que sigue lo da el servidor para ese tipo (`PUT onboarding {after}`), y
  «Continuar» guarda el horario que se cambió en ese paso (si no se pudo, no avanza). «Listo» dice «Te faltan N pasos» con
  «Hacerlo ahora» en cada uno y solo celebra cuando no falta nada; la tarjeta del Inicio nombra el primer paso pendiente. Los
  ejemplos de la ficha del agente son del oficio del negocio (salud, educación, inmobiliaria…), no de una tienda.
- **Lo del oficio, en un toque (0.89.0, [`se-mantiene-solo.md`](se-mantiene-solo.md) §5):** en «Tu negocio», debajo del tipo, se elige el oficio que más se parece y quedan en borrador el agente, las situaciones, las
  preguntas, el embudo, las etiquetas, las automatizaciones y las plantillas. Va dentro del primer paso: el asistente sigue teniendo los mismos y la meta de 10 minutos baja, porque «Tu agente aprende» ya no pide la plantilla
  y solo completa lo que falta, y «Pruébalo» trae preguntas de ese oficio. «Ninguno de estos» sigue como antes.
- **La bienvenida** (`WelcomePage`) promete «Atiende y vende por WhatsApp con IA» (tienda) o «Responde, califica y
  agenda por WhatsApp con IA» (servicios), con los pilares en el orden nuevo.

---

## 6. Textos

- Las secciones se llaman igual que hoy salvo que **Mensajes** y **En tu web** desaparecen como secciones (sus nombres
  quedan como grupos en Estrategias).
- `sections.conversations.purpose`, `sections.strategies.purpose` y el texto del Inicio cambian según §2 y §4.
- La bienvenida (`/w/:ws/bienvenida`) cambia la promesa a la de estrategia.md §3.1, con los pilares en el orden
  nuevo: atiende y vende, conoce a tus clientes, mira lo que ganaste.

---

## 7. Cómo se implementa (0.15.0) — hecho

Todo lo de esta lista entró en la 0.15.0 (ver «Cómo quedó» en §2.1, §3, §4.2 y §5, y `hub/CLAUDE.md` §12, §14 y §20).
El recorrido de Playwright en escritorio y en 390 px, claro y oscuro, quedó en las capturas del cierre (CHANGELOG).

1. `components/layout/nav.ts`: `SECTIONS` con el orden y los grupos nuevos (un campo `group` en `NavItem` para la
   subnavegación de Estrategias), `itemInUse()` y sus pruebas; `locate()` sigue igual porque las rutas no cambian.
2. Backend: `workspace.in_use` en `WorkspaceFeatures` (lote, con su prueba en `QueryBudgetTest`), `nav_pins` por
   persona y la pestaña «Herramientas» del catálogo (`StrategyCatalog`).
3. Inicio (`HomeOverview`): el bloque de conversaciones y el de «Tu agente necesita»; la métrica «ventas desde
   conversaciones» con su prueba.
4. Asistente: el orden por tipo de negocio, los pasos «Tu agente aprende» (acción nueva que propone ficha y preguntas
   frecuentes desde la web y el historial, con las validaciones de §5) y «Pruébalo y elige cómo atiende».
5. Textos en `locales/es-CO` (y lo regional que cambie), `routeTexts` regenerado, la base del asistente
   (`resources/assistant/knowledge.md` y `pages.json`) y `hub/CLAUDE.md` §14.
6. Recorrido con Playwright en escritorio y celular, con una cuenta nueva (tienda y servicios) y con la demo.

---

## 8. Preguntas abiertas (se resuelven con la validación)

- ¿El dueño busca las herramientas por su nombre («Automatizaciones») o por lo que logran («Recupera carritos»)? Si
  es lo primero, los grupos de §2.1 pueden subir al menú principal como accesos.
- ¿Resultados se usa sin ayuda o solo a través del Inicio y el reporte mensual? Si es lo segundo, puede ir después de
  Estrategias.
- ¿Las agencias necesitan ver todas las herramientas siempre? Si es así, «Fijar en el menú» puede venir activado para
  quien entra por la agencia.

---

## 9. Cómo se ve en la competencia (lo que entró en la 0.15.0)

Contra la lista priorizada de [`../competencia-experiencia.md`](../competencia-experiencia.md) §3 (los números son los
de esa tabla):

| # | Recomendación | Cómo quedó |
|---|---|---|
| 1 | «Mientras no estabas» y el resumen de cada mañana | Bloque del Inicio desde la visita anterior y `daily_summary` por correo o WhatsApp a las 7:00 (§4.2) |
| 2 | Toda cifra se abre | `GET home/detail`: chats o ventas de cada cifra del Inicio en una hoja lateral (§4.2) |
| 3 | Embudo corto | Chats → los atendió la IA → resolvió sola → compraron → dinero, del mes (§4.2) |
| 4 | El agente aprende y se prueba mientras Meta conecta | «Tu agente aprende» y la práctica no piden canal (§5) |
| 5 | Práctica con «Así está bien» / «Yo lo diría así» | En «Pruébalo»; la corrección queda como pregunta frecuente (§5) |
| 6 | Último paso con tu WhatsApp | «Pruébalo desde tu celular» con `wa.me` y un saludo; desde la 0.20.0, con el QR y el chat de prueba entrando en vivo con la respuesta del agente (§5) |
| 7 | «La primera semana de tu agente» | En el Inicio: canal, ficha con los temas clave y 10 respuestas revisadas (§4.2) |
| 8 | Ventas desde conversaciones junto a las totales, con «Cómo lo contamos» | `MoneyGenerated::fromConversations` y el bloque del Inicio (§4.2, inteligencia.md §1) |
| 9 | IA frente a equipo y tiempo ahorrado | Partido en IA, equipo y leads; tiempo ahorrado con su supuesto a la vista (§4.2) |
| 10 | Plantilla del agente por oficio | Vendedor, recepcionista, asesor comercial y atención al cliente, con la recomendada por vertical (§5) |
| 11 | «Probar el agente» visible | En el asistente (paso propio); el estudio ya tenía «Pruébalo» y no se tocó (lo cambian las versiones del estudio) |
| 12 | Descartar «Para hoy» con motivo | De un toque, con «Deshacer»; 3, 30 o 90 días según el motivo desde la 0.89.0 (§4.2) |
| 13 | Estrategias sugeridas según la sección | 0.20.0: franja en Conversaciones y Clientes, sin repetir «Para hoy», con «Ahora no» por persona (§2.2) |
| 14 | Estrategias con flecha frente al mes anterior | En «Tus estrategias» del Inicio |
| 15 | Paso pendiente dentro de la herramienta | 0.20.0: arriba de cada herramienta, lo que le falta a cada estrategia prendida con su botón (§2.3) |
| 16 | Lo que frena ventas, arriba del Inicio | `alerts`: WhatsApp caído, plantillas rechazadas, tope de IA (§4.2) |
| Transversal | «Deshacer» en lugar de confirmar; esqueletos con retraso; atajo a la vista | `toast.undo` (descartar en «Para hoy»; la bandeja desde la 0.19.0); `Delayed` (`components/ui/skeleton.tsx`: el esqueleto sale solo si la carga pasa de 200 ms) en el Inicio; el atajo junto a la acción (G B en «Abrir la bandeja») |

**Para después:**
- ~~**#6 completo** (QR y el chat de prueba entrando en vivo)~~: hecho en la 0.20.0 (§5), con consultas cada pocos
  segundos en lugar del tiempo real, que el asistente no abre.
- ~~**El aviso en la app del menú nuevo**~~: hecho en la 0.20.0 (§3.1).
- De #17 en adelante son de la 0.16.0 a la 0.19.0 (bandeja, estudio y calidad), ya hechas.
- Queda por decidir con clientes reales si la primera vez recomienda 2 o 3 estrategias ([`validacion-clientes.md`](../validacion-clientes.md)).
