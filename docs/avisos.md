# Avisos: qué se envía, a quién y qué pasa si falta algo

> Lote 0.4.0. Auditoría de todos los avisos de la plataforma y cómo se ve lo que salió y lo que no. Código: `hub/app/Domain/Notices`,
> `Bookings\Actions\AppointmentNotifier`, `Bookings\Support\AppointmentNoticeLog`, `Messaging\Channels\Drivers\PlatformMailDriver`.

## 1. Auditoría (estado antes y después del lote 0.4.0)

| Aviso | Lo dispara | Canal | Necesita | Si falta… antes | Ahora |
|---|---|---|---|---|---|
| Confirmación de la cita al cliente | `BookAppointment` → `AppointmentNotifier` | WhatsApp (plantilla elegida en la agenda) o correo | WhatsApp oficial + plantilla aprobada, o correo del cliente + canal de correo del negocio | **No salía nada y nadie se enteraba** (sin canal de correo el despachador negaba `channel_unavailable`); la página decía «Te enviamos…» igual | Sin correo propio sale por el **correo de la plataforma** (transaccional, con el nombre del negocio y respuestas a su contacto). Lo que no sale queda en `notice_log` con el motivo; la página solo dice «te enviamos» por el canal que salió |
| Recordatorios 24 h y 2 h, cambio y cancelación | `igr:bookings:tick`, `ChangeAppointment` | igual que la confirmación | igual | igual (fallaban en silencio) | igual que la confirmación |
| **Nueva cita / movida / cancelada / confirmada al equipo** | — | — | — | **No existía** | `AppointmentTeamListener` (eventos `appointment.*`) → `NotifyAppointmentTeam` → `NotifyTeam`: campana, correo de la plataforma, navegador y WhatsApp según «Mis avisos»; a quien atiende (por correo si no usa el panel) y a dueños/administradores |
| Lead nuevo / caliente / calificado | `CaptureLead`, `LeadWriter`, `ApplyQualificationRoute` → `AlertSeller` | WhatsApp `team_alert` al vendedor o correo por el canal de correo del negocio | reglas de avisos encendidas y canal | Sin canal de correo no salía; con la regla «lead nuevo» apagada, nada | Además la **campana** (aunque la regla esté apagada); el correo de `AlertSeller` ya tiene el respaldo de la plataforma (es de utilidad). Queda en `notice_log` |
| Conversación asignada | `AssignConversation` | navegador (Web Push si hay llaves VAPID) | VAPID + suscripción del navegador | Sin VAPID (`LogPushNotifier`) nadie se enteraba | Además la **campana** |
| Conexión por vencer, vencida o desconectada | `ConnectionAlerts` | correo de la plataforma a dueños y administradores | correo de la plataforma configurado | Bien (ya usaba el correo de la plataforma) | Además la **campana** |
| Canal que dejó de enviar o que Meta restringió, y cuando ya funciona (0.77.0) | `ConnectionAlerts::channelProblem`, `channelRestricted` | correo de la plataforma y campana, a dueños y administradores | correo de la plataforma configurado | Nuevo: una vez por problema y otra al resolverse. El mismo problema, como mucho una vez por hora; si vuelve antes y se queda, sale cuando pasa la hora (0.87.0, `igr:connections:pending-alerts` cada 5 minutos) | — |
| A una dirección del negocio dejaron de llegarle correos, y cuando vuelven (0.96.0) | `Email\Mailbox\MailSilence` (`igr:mail:silence`, cada hora) → `ConnectionAlerts::channelProblem` | correo de la plataforma, campana e Inicio, a dueños y administradores; y a la agencia | correo de la plataforma configurado | Nuevo: una vez, entre las 9 a. m. y las 6 p. m. de un día hábil del negocio, con la causa más probable según dónde esté el buzón y a dónde ir a probarlo. Qué es raro lo dicen sus propias cuatro semanas (`MailRhythm`, `docs/diseno/correo-que-entra.md` §2.1); los festivos, los días que cerró la agenda y el fin de año no cuentan. Cuando vuelve a llegar uno reenviado se quita solo y se dice. Si a varios negocios les pasa a la vez, no se les avisa a ellos: falla la plataforma, y lo sabe quien la administra | — |
| Campaña en pausa porque algo no la deja salir, o ya lista para reanudar (0.77.0) | `HoldCampaign` | campana (`campaign.held`, `campaign.ready`) | — | Nuevo: antes los que faltaban se perdían | — |
| **Campañas por aprobar (0.94.0)**: te piden aprobar una, el recordatorio, la aprobaron, pidieron un cambio, llegó la hora sin respuesta o cambió después de aprobada | `Approvals\Support\ApprovalNotices` (`RequestApproval`, `AnswerApproval`, `ApprovalGate` y el reloj `igr:approvals:tick`) | al equipo, «Mis avisos» → Campañas por aprobar (`campaign.approval_*`): campana, correo de la plataforma, celular y WhatsApp. A quien aprueba sin tener cuenta, un correo de la plataforma con el enlace; si es por WhatsApp, no sale nada solo | correo de la plataforma configurado | Nuevo: antes se pedía un «dale» en un chat y nadie sabía qué pasó (§2) | — |
| Meta pausó, rechazó o desactivó la plantilla de una automatización activa (0.84.0) | `WarnTemplateDownJob` | «Mis avisos» → Conexiones (`flow.template_down`), a dueños y administradores, una vez por plantilla y estado al día | — | Nuevo: antes esos mensajes se perdían y la automatización seguía «Activa», sin una marca | — |
| Otro sistema no recibe los avisos de una automatización (0.84.0) | `WebhookDown` (paso «Avisar a otro sistema») | «Mis avisos» → Conexiones (`flow.webhook_down`), a dueños y administradores, una vez hasta que vuelva a responder | — | Nuevo: antes se intentaba una sola vez y el aviso se perdía sin decirlo | — |
| Una acción propia del agente se pausó porque el sistema del negocio está fallando, o ya funciona (0.87.0) | `ActionHealth` | «Mis avisos» → Conexiones (`agent.action_down`, `agent.action_back`), a dueños y administradores, una vez al pausarse y otra al volver | — | Nuevo: dice qué revisar según el error y abre esa acción en la prueba. Antes el agente seguía llamando a un sistema caído y nadie se enteraba | — |
| Una app conectada al agente cambió algo que él usaba, dejó de contestar, ya no nos deja entrar, o ya volvió (0.90.0) | `AgentApps\AppNotices` (lo anota `AppState`) | «Mis avisos» → Conexiones (`agent.app_changed`, `agent.app_down`, `agent.app_login`, `agent.app_back`), a dueños y administradores, uno por la app y no por cada cosa que hace | — | Nuevo: dice qué cambió o qué pasó y abre esa app con el botón que lo arregla. Sin nada prendido en ella no avisa. Quien la arregló desde la pantalla no recibe el de que volvió | — |
| Hay que borrar a mano lo que el agente anotó de una persona en una hoja (0.90.0) | `ForgetSheetRows` (al borrar sus datos o al vencer el plazo) | «Mis avisos» → Conexiones (`privacy.sheet_rows`), a dueños y administradores, una vez por hoja y solicitud | — | Nuevo: solo si la hoja ya no se puede abrir. Trae el nombre de la hoja y los códigos de las filas, nunca un dato de la persona | — |
| A un cliente de una agencia se le cayó un canal, la IA o su web, o ya volvió (0.87.0) | `AgencyAlerts` (lo anota cuando avisan `ConnectionAlerts` y `SiteAlerts`), `AlertWatch` y `DeliverAgencyAlerts` | campana, correo de la plataforma y celular, a la gente de la agencia, según «Mis avisos» → «Clientes de tu agencia» (`agency.client_down`, `agency.client_back`) | correo de la plataforma configurado | Nuevo: lleva el nombre del cliente y a dónde ir, una vez al caerse y otra al volver, y todo junto si son varios. Antes la agencia solo lo sabía si alguien suyo era también dueño en ese negocio, con un correo por cada cliente | — |
| **Los casos (0.91.0)**: entra uno, te lo pasan, el cliente agrega algo o dice que no quedó resuelto, y se va a vencer o se venció | `CaseDesk` y su reloj (`igr:cases:tick`) → `CaseMoved` → `Cases\Support\CaseTeamNotices` | campana, correo de la plataforma, celular y WhatsApp, según «Mis avisos» → Casos (`case.*`) | correo de la plataforma configurado | Nuevo: a quien lo tiene, a su equipo o, si ya nadie lo tiene, a quien administra (§2) | — |
| **Hoy te toca cobrarle a… (0.94.0)** | `igr:agency:charges` (cada hora) → `Agency\Earnings\TellCharges` | campana (`agency.charge_due`) y correo de la plataforma, solo a los dueños de la agencia | correo de la plataforma configurado | Nuevo: uno solo con todos los de ese día, desde las 8:00 de la agencia | — |
| Muchas personas escriben por lo mismo, o ya nadie escribe por eso (0.93.0) | `Incidents\ReviewIncidents` → `IncidentNotices` | «Mis avisos» → Conversaciones (`conversation.incident`, `conversation.incident_over`), a quien administra la bandeja y a quien está disponible | — | Nuevo: uno por problema y otro al terminar, no uno por persona que escribe | — |
| Terminó una acción del chat (0.79.0) | `EndChatTask` | «Mis avisos» → Conversaciones (`conversation.task_ended`), a quien la inició y, si sigue una persona, a quien atiende el chat | — | Nuevo: dice cómo terminó. Si agendó, sale el de la cita y no este | — |
| Comprobó quién es en el chat de la web (0.90.0) | `AfterCheck::tellTeam` | «Mis avisos» → Conversaciones (`conversation.identity_verified`), a quien atiende el chat y a quien se lo pidió | — | Nuevo: solo si le contesta una persona; si atiende la IA, ella sigue y no se avisa | — |
| Los productos de una web no se están actualizando, o su archivo trae algo que solo el dueño sabe si está bien (0.95.0) | `UpdateProductFeed` → `Feed\Support\FeedNotices` | «Mis avisos» → Conexiones (`product_feed.failing`, `product_feed.question`), a dueños y administradores | — | Nuevo: uno por problema, al segundo intento automático fallido, con la causa, qué hacer y de cuándo son los que usa el agente; y uno por pregunta (vienen menos de la mitad, los precios cambiaron de golpe, falta la moneda). Lleva a «Tus productos» de esa web | — |
| Pagó y le falta hora (0.79.0) | `ConfirmPaidHold` | «Mis avisos» → Citas (`appointment.unplaced`), a dueños, administradores y quien atiende | — | Nuevo: el pago llegó tarde y la hora ya estaba ocupada | — |
| Pago repetido (0.79.0) | `ApplyGatewayPayment` | «Mis avisos» → Conversaciones (`payment.duplicate`), a quienes reciben `payment.received` | — | Nuevo: un enlace pagado dos veces, para devolver uno | — |
| Quedaron enlaces de cobro abiertos al desconectar la pasarela (0.84.0) | `CloseAccountLinks` | «Mis avisos» → Conexiones (`payment.links_open`), a dueños y administradores, una vez por cuenta | — | Nuevo: solo si la pasarela no respondió en unas horas; antes un pago por uno de esos enlaces no lo veía nadie | — |
| Una web sin el plugin perdió el código, o ya lo tiene otra vez (0.95.0) | `SiteAlerts` (`line_gone`, `line_back`), con lo que anota la revisión diaria (`igr:sites:web-line`) | «Mis avisos» → Conexiones (`connection.alert`): campana y correo de la plataforma a dueños y administradores, y a su agencia (`AgencyAlerts`) | correo de la plataforma configurado | Nuevo: dos días seguidos sin verlo y sin visitas, y solo si ahí estaba encendido el chat, el botón o un formulario. Dice qué suele pasar en esa plataforma y lleva a los pasos. No avisa porque la web no abra ni porque no tenga visitas | — |
| No se pudo crear el enlace de pago de una cita (0.79.0) | `HoldSlot` | «Mis avisos» → Conexiones (`connection.alert`), a dueños y administradores, una vez al día por causa | — | Nuevo: dice el motivo y qué revisar en Conexiones → Cobros, sin datos de la persona | — |
| Pasó algo con una cotización (0.92.0) | `SalesQuotes\TellQuoteTeam` (de `QuoteMoved`) y `QuoteTeamNotice` | «Mis avisos» → Conversaciones: la abrió (`quote.viewed`, la primera vez y como mucho una al día), la aceptó (`quote.accepted`), dijo que no (`quote.declined`), se vence mañana (`quote.expiring`), pide que la actualicen (`quote.renew`), pagó y no quedó aceptada (`quote.paid_anyway`), quiso pagar y no pudo (`quote.pay_failed`) o el código no le llegó (`quote.no_code`). A quien la mandó y a quien atiende el chat; si ninguno sigue en el equipo, a quien vería un chat sin dueño | — | Nuevo: lleva al chat o a la cotización. Si la aceptó pagando, lo dice `payment.received`. De alguien marcado como familia, equipo o proveedor no se avisa | — |
| Copias de seguridad, Horizon o colas con problemas (0.77.0); a ningún negocio le entran los correos (0.96.0) | `PlatformAlerts` (`growth:monitor --ping`) | correo, solo a quienes administran la plataforma | correo de la plataforma configurado | Nuevo: una vez por problema y otra al resolverse; sale sin pasar por las colas | — |
| Clave de IA propia que dejó de servir, o ya funciona (0.77.0) | `ConnectionAlerts::aiKey` | correo de la plataforma y campana, a dueños y administradores | correo de la plataforma configurado | Nuevo: una vez por problema y otra al resolverse; nunca lleva la clave | — |
| IA del mes al 80 % y al 100 % (0.77.0) | `UsageAlerts::ai` | correo de la plataforma y campana (aviso `ai.budget`) | correo de la plataforma configurado | Nuevo: una vez por umbral, mes y tope | — |
| Resultado del cotizador, gracias de la landing | la página pública | se muestra en pantalla; la cotización, además, una copia por WhatsApp o correo (0.78.0, `SendQuoteCopy`) | WhatsApp no oficial, plantilla aprobada elegida o correo | La página ofrecía enviarla y no salía nada | Transaccional: es la respuesta a lo que pidió la persona |
| Reseñas y NPS (también tras una cita cumplida o un lead ganado, 0.78.0) | `igr:reviews:send` (`ChannelCascade`) | correo, WhatsApp o SMS | canal y consentimiento | Bien (cascada por canal) | Sin cambios |
| Referidos (premio, enlace de creador) | M14 | correo de la plataforma | correo de la plataforma | Bien | Sin cambios |
| Plan, facturación, uso al 80/100 %, informe semanal y mensual | M21, `igr:report:weekly`, `igr:agency:monthly-reports` | correo de la plataforma | correo de la plataforma | Bien | Sin cambios |
| Invitaciones y recuperar contraseña | `InviteToWorkspace`, Fortify | correo de la plataforma (y enlace copiable) | correo de la plataforma | Bien | Sin cambios |

## 2. Centro de avisos y «Mis avisos»

- Campana en la barra lateral (y en la barra del celular) con los no leídos; el centro de avisos (perezoso) lista los últimos 40, marca
  leídos y lleva a la cita (`agenda?fecha=…&cita=ap_…`, que abre sus avisos), al lead, a la conversación o a la conexión.
- Tiempo real con Reverb por `workspace.{ws_…}.notices.{usr_…}` (`NoticeCreated`, solo el ID); sin Reverb, consulta cada minuto.
- «Mis avisos» por persona (`notice_preferences`): citas (en la app, correo, navegador, WhatsApp; de todo el negocio o solo las mías),
  leads (en la app, navegador; todo o solo los míos), conversaciones (en la app, navegador, correo y WhatsApp; de todo el negocio o solo
  las mías, 0.9.0; y «Mostrar el mensaje en el aviso», 0.77.0), casos (los cuatro canales; de todo el negocio o solo los míos, 0.91.0),
  campañas por aprobar (los cuatro canales, 0.94.0),
  conexiones (en la app, solo dueños y administradores) y, para la gente de una agencia, «Clientes de tu agencia» (en la app, correo y navegador, 0.87.0, más abajo).
  De fábrica: dueños y administradores reciben todo; los demás, solo lo suyo. WhatsApp al equipo necesita un WhatsApp oficial y la
  plantilla `team_alert` aprobada; el número es el de «Mis avisos» o el de la ficha de vendedor.
- Una persona recibe cada aviso una sola vez (`dedupe` en la caché) y nunca el que provocó ella misma desde el panel.
- Conversaciones (0.9.0, modulos.md M11): un mensaje nuevo avisa por push al dueño del chat o, sin dueño, a quien ve todos los chats y
  eligió «De todo el negocio» (si nadie, a todos los que ven todos los chats), con quién escribió y qué dijo («Lo que dice el aviso del
  celular», más abajo); el chat que la IA pasa a una persona llega por el centro de avisos con los canales que eligió cada uno. Con la app abierta,
  la bandeja avisa por su cuenta en cualquier pantalla (sonido, tarjeta, aviso del sistema y el número en la pestaña); «Sonido y
  avisos» en la bandeja lleva directo a «Mis avisos».
- Preguntas del agente con IA (0.13.0, inteligencia.md §6.10): cuando el agente tiene preguntas nuevas para el negocio, avisa a
  quienes administran la bandeja (dueños y administradores) por los canales de Conversaciones que eligió cada uno (aviso
  `agent.questions`, «Tu agente con IA tiene N preguntas para ti», con la primera pregunta, sin datos de clientes); lleva a
  Conversaciones → Agente con IA → «Por revisar» → «Te pregunta». Como mucho uno por hora y por espacio de trabajo.
- La IA necesita algo de tu equipo **en un chat** (`agent.question`, 0.87.0): lo que no sabe («Ana pregunta algo que la IA no sabe», con «Responder») o, desde la 0.90.0, el permiso para hacer algo
  («La IA pide permiso en el chat de Ana», con «Revisar»). Le llega a quien tiene ese chat o, si no es de nadie, a su equipo o a quienes ven todos los chats, por los canales de Conversaciones; abre el chat
  en la tarjeta. Uno por petición; en la pantalla bloqueada no sale lo que pide.
- El agente ordena lo que sabe (0.14.0, inteligencia.md §6.11): cuando la revisión diaria deja propuestas nuevas (algo que choca, se
  repite, está en otro lugar o no se entiende), avisa a quienes administran la bandeja por los canales de Conversaciones (aviso
  `agent.knowledge`, «Tu agente con IA ordenó lo que sabe: N cambios para revisar», con el título de la primera); lleva a «Por
  revisar» → «Para ordenar». Como mucho uno por hora y por espacio de trabajo.
- La IA concretó algo en un chat (0.14.0, «Te avisa y sigue atendiendo»): cuando el cliente decide comprar o contratar, deja los
  datos del pedido o pide que lo contacten, la IA sigue en el chat y avisa (aviso `agent.notify`, «Ana Gómez decidió comprar (la
  IA sigue en el chat)», «… dejó los datos de su pedido» o «… pide que alguien le escriba o le llame», con el resumen sin correos
  ni teléfonos) a quien atiende el chat o, sin dueño, a quienes ven todos los chats y eligieron «De todo el negocio», por los
  canales de Conversaciones; lleva al chat. Una vez por chat, motivo y día.
- Muchos escriben por lo mismo (0.93.0, modulos.md M11, `diseno/reglas-y-ritmo.md` §4.1): cuando varias personas escriben por el mismo problema en una hora y eso no es normal, avisa a quienes administran la bandeja y a quienes
  están disponibles, por los canales de Conversaciones y en las horas que eligió cada uno (aviso `conversation.incident`, «12 personas escriben porque el cupón NAVIDAD no funciona», con desde cuándo y lo normal a esa hora, sin datos de
  nadie). Lleva a la bandeja con justo esos chats. **Uno por problema:** mientras siga, la cifra se pone al día en la pantalla y no vuelve a avisar; cuando ya nadie escribe por eso sale otro (`conversation.incident_over`), que recuerda
  quitar el aviso que se le dejó al agente, si sigue puesto. Si vuelve a subir en 24 horas es el mismo problema y dice que volvió. «Ya lo sé» lo calla para esa persona, también el del final, y en Ajustes de la bandeja se apaga para
  todos.
- Resumen de cada mañana (0.15.0; desde la 0.89.0 con los puntos de «Para hoy», `diseno/se-mantiene-solo.md` §2; grupo `daily_summary`
  de «Mis avisos», `Home\Morning\DailySummary`): a dueños y administradores, cómo fue ayer (chats que atendió la IA, cuántos resolvió
  sola, ventas desde conversaciones), lo que grita en rojo arriba del Inicio, quién espera a una persona y los mismos tres puntos del
  Inicio, en su orden y con su botón.
  - **Hora:** la que elige cada persona, de 6 a 11 de la mañana en la zona del negocio (7 de fábrica). `igr:home:daily-summary` corre cada
    hora y encola un trabajo por negocio; si no pudo salir, lo intenta a la hora siguiente hasta el mediodía. «Solo días hábiles» calla los
    fines de semana y los festivos del país, y el primer día hábil cuenta todo ese tramo.
  - **Cuándo sale:** si ayer hubo movimiento o hay algo nuevo. Cada punto se avisa una vez y vuelve si su cifra creció la mitad o a los 7
    días (a quien lleva 30 sin entrar al panel, no); lo que se arregló y vuelve a pasar es nuevo. Se decide una vez al día: lo que pase
    después espera a mañana. Nunca más de uno por persona, negocio y día (`home_brief_notices`).
  - **Por dónde:** correo (encendido de fábrica), por el de la plataforma o, si no hay, por el del negocio con `team_alert`; WhatsApp, en una
    línea, con la plantilla de utilidad `team_alert` (si salió por ahí, no va además el correo); y el celular o el navegador (0.89.0), además
    de lo anterior y apagado de fábrica. Al actualizar solo se prendió a quien ya recibía el resumen y tenía activos los avisos del celular
    en ese negocio.
  - **Qué abre:** el arreglo listo en el Inicio (`?punto=<clave>`); en el correo, lo que se arregla en su propia pantalla va directo.
  - Solo hechos calculados y sin datos de clientes; lo que haya escrito un cliente sale sin enlaces ni formato.
- Llegó un comprobante de pago (0.16.0, inteligencia.md §6.13): cuando la IA ve un comprobante en una foto o un PDF del
  cliente, avisa (aviso `inbox.payment_receipt`, «Ana Gómez mandó un comprobante de pago», con lo visible: monto, banco y
  referencia, siempre «sin verificar») a quien atiende el chat o, sin dueño, a quienes ven todos los chats y eligieron
  «De todo el negocio», por los canales de Conversaciones; lleva al chat. Una vez por mensaje, también con «avisar al
  concretar» apagado: verificar un pago es del equipo.
- La IA no respondió (0.16.0): si la IA debía responder sola y el cliente lleva 90 s sin respuesta
  (`igr-ai.agent.no_reply_notice_seconds`, 0 lo apaga), avisa (aviso `conversation.no_reply`, «Ana Gómez espera
  respuesta», con el motivo en palabras: sin saldo de IA, IA apagada, horario del equipo, no pudo leer el archivo…) a
  quien atiende el chat o, sin dueño, a quienes ven todos los chats, por los canales de Conversaciones; lleva al chat
  con «Tomar el chat». Una vez por mensaje; si el cliente escribe otra vez, mira el último.
  Desde la 0.77.0 los 90 s cuentan desde que le toca a la IA (si espera a que responda el equipo, después de esa espera).
- No salió una respuesta del chat (0.84.0, modulos.md M11 «Una respuesta que no salió»): WhatsApp, Messenger, Instagram o una
  regla la detuvo y el cliente sigue esperando (aviso `conversation.undelivered`, «No salió tu respuesta a Ana Gómez», con el
  motivo en palabras). Le llega a quien la escribió, si sigue en el equipo; si la escribió la IA («No salió la respuesta de la IA
  a Ana Gómez»), a quien atiende el chat o a su equipo, por los canales de Conversaciones; lleva al chat, donde se puede volver a
  enviar. Una vez por espera, y otra si la vuelven a enviar y tampoco sale. Si el problema es de la conexión (sin saldo, el
  permiso venció…), lo de la IA no avisa por chat: lo dice el aviso de la conexión.

- El equipo en orden (0.88.0, modulos.md M11, `docs/diseno/equipo-en-orden.md` §2, §5 y §6), por los canales de Conversaciones:
  - **«¿Ya volviste?»** a la hora en que la persona dijo que volvía, solo a su celular, con «Sí, disponible» y «15 minutos más» en el mismo
    aviso (`Jobs\AskIfBack`, sin guardar nada en la campana: es una pregunta, no una noticia).
  - `conversation.status_changed`: alguien que administra le cambió el estado. `conversation.marked_absent`: quedó «Ausente» porque sus chats
    pasaron el tiempo máximo, a ella y a quienes administran la bandeja.
  - `conversation.assigned_many`: «Te pasaron 12 chats de Laura», con cuántos esperan respuesta; uno solo por vez, no uno por chat, y lleva a
    sus chats. `conversation.passed_on`: a quien los tenía, «Marta le pasó 12 de tus chats a Mateo», y lo mismo si se deshace.
  - **Varios chats a la vez (`Support\ManyChats`):** quien recibe varios tiene un solo aviso, «Te asignaron 20 chats» (`conversation.assigned_many`), y con uno, el de siempre. Si van a un equipo
    donde nadie puede recibirlos, uno a cada miembro: «20 chats esperan en Ventas» (`conversation.team_queue`). Si se deshace, a quien los había recibido: «Marta deshizo el cambio: 20 chats ya no están
    contigo» (`conversation.passed_on`).
  - **Los chats pospuestos que vuelven** (`conversation.reminder`): «Vuelve al chat de Ana Gómez» o, si vuelven varios a la vez, uno solo: «Volvieron 12 chats que estaban pospuestos». A quien los tiene o, sin
    dueño, a quien los pospuso.
  - `conversation.bulk_interrupted`: una respuesta rápida a varios chats no pudo terminar en 15 minutos; dice a cuántos salió y lleva a la lista de los que faltan. Solo a quien la mandó. Si a algunos no les
    llegó porque WhatsApp los rechazó, un solo `conversation.undelivered` por envío.
  - `conversation.queue_waiting` («Avísame» de la pestaña «Ahora», apagado de fábrica): «5 clientes llevan más de 15 minutos esperando», con
    cuánto lleva el que más y si nadie está disponible. A quien lo pidió, en el horario de atención y como mucho uno por hora
    (`igr:inbox:queue-watch`); lleva a «Ahora».
  - `conversation.mentioned`: «Ana te nombró en el chat de Carlos», con el comienzo de la nota, o «Ana nombró a Ventas en el chat de Carlos» a cada miembro del
    equipo. Uno por nota y persona aunque la nombren dos veces, nunca a quien la escribe; abre el chat en esa nota. El texto de la nota no sale en el celular de quien apagó
    «Mostrar el mensaje en el aviso».
  - `conversation.held_failed`: lo que alguien mandó y todavía podía deshacer no pudo salir, y ya no estaba viendo el chat para notarlo. Solo a esa persona.
  - `conversation.file_erased`: «Laura borró una foto de Ana Gómez», con el motivo y sin el contenido. A quienes administran la bandeja, si quien la borró no administra.
  - `conversation.quality_comment`: «Paola te dejó un comentario» sobre un chat que atendió. Queda en su campana aunque haya apagado los avisos de
    Conversaciones (`TeamNotice::$always`): se lo escribieron a ella. Abre el chat en ese comentario o, si ya no puede abrirlo, Métricas → Calidad.
    `conversation.quality_reply`: a quien lo escribió, cuando se lo contestan.
  - `conversation.quality_recheck`: alguien pide que revisen la nota de un chat. A quienes administran la bandeja; lleva a Métricas → Calidad.
    `conversation.quality_rechecked`: a quien lo pidió, si se quedó como estaba o ya no cuenta. Ninguno dice la nota ni lo que se escribió.

- **Los casos (0.91.0, `docs/diseno/casos-pqr-ayuda.md` §2.2):** grupo `cases` de «Mis avisos», que se ve cuando el negocio usa casos. De fábrica, en la app, el
  celular y el correo: un plazo se vence aunque nadie haya entrado. Lo decide `CaseTeamNotices` y lleva a la hoja del caso (`casos?caso=case_…`).
  - **A quien lo tiene** (la persona o, si es de un equipo, las que atienden): se lo pasaron o lo abrieron a su nombre (`case.assigned`), el cliente agregó algo
    (`case.added`, uno solo hasta que alguien lo mira), otra persona le dejó una nota (`case.note`), se vence en tres días hábiles o el siguiente (`case.soon`,
    `case.tomorrow`, diciendo «hoy», «mañana» o «el lunes 18 de enero»), se venció (`case.late`) y el día en que había que volver a mirarlo (`case.check`).
  - **Si ya nadie lo tiene** —la persona salió del equipo, o en el equipo no queda quien atienda— le llega a quienes administran y eligieron «De todo el
    negocio»; si nadie lo eligió, a todos los que administran.
  - **«De todo el negocio» no son todos los avisos de todos los casos:** son los que entran (`case.opened`), los que se vencen, los que el cliente dice que no
    quedaron resueltos (`case.reopened`) y los que califica con 1 o 2 (`case.rated`). Lo demás es de quien lo tiene.
  - Nunca a quien lo hizo, y una vez cada cosa. Los del plazo salen en un día hábil desde las 9 a. m. (`CaseDeadline::stage`) y vuelven a salir si se cambia la
    fecha. Al abrir el caso, los suyos quedan leídos. Al borrar los datos de una persona se van.
- No se pudo cambiar un pedido (0.48.0, modulos.md M11 «Pedidos desde el chat»): el cliente confirmó en el chat cancelar,
  cambiar la dirección o pagar ya y la tienda dijo que no (se despachó mientras tanto, ya estaba pagado, el sitio no
  respondió…). Avisa (aviso `order.action_failed`, «No se pudo cambiar el pedido #… de Ana Gómez», con qué pidió el cliente y por qué
  no se pudo) a quien atiende el chat o a su equipo, por los canales de Conversaciones; lleva al chat, que queda esperando
  a una persona. Una vez por acción.

### Lo que se les cae a los clientes de una agencia (0.87.0)

- **A quién:** a la gente de la agencia (`account_user`), como esté en el momento de entregarlo. A quien ya salió no le llega, aunque la caída
  sea de antes; tampoco a quien quitaron de un equipo y todavía conserva el acceso, hasta que el dueño de la agencia decida en Agencia → Equipo
  que siga entrando. De su propio negocio cada quien recibe el aviso de siempre; de los clientes donde también es dueño, este en vez de un correo
  suelto por cada uno.
- **Qué es una caída:** un canal que se desconectó, no vuelve, no envía o Meta restringió; una dirección a la que dejaron de llegarle correos
  (0.96.0); otro asistente en el número; un acceso vencido; la clave de IA; los leads de anuncios; y la web que dejó de enviar datos. Lo que está por vencer, el poco saldo, una infracción sin castigo, el
  calendario de una persona o el tope de cupones se queda en el negocio.
- **Cuándo:** a los 5 minutos de caerse (si vuelve antes, no se dice nada) y otra vez a los 5 minutos de volver. Todo lo que haya pendiente de la
  agencia va junto, y como mucho sale un aviso cada 15 minutos; lo que se cayó y lo que volvió, en avisos aparte. Que volvió se sabe mirando
  la conexión de verdad (`AlertStates`), también si se arregló por otro lado. Lo que alguien quita a propósito se cierra sin avisar.
- **Qué dice:** con un cliente, su nombre, qué se cayó y qué revisar, y abre esa pantalla suya. Con varios, cuántos y cuáles, y abre la lista
  de clientes de la agencia, que dice lo mismo de cada uno. El correo los trae todos, con lo de cada uno y su enlace.
- **Por dónde:** la campana, el correo de la plataforma y el celular, los tres de fábrica. Se elige una vez y vale para todos los clientes
  (`account_user.notices`), desde «Mis avisos» de cualquiera de sus negocios. El celular suena de 7 a. m. a 9 p. m. y nunca al volver.
- **«Mis avisos» dentro de un cliente:** quien entra por la agencia sin ser de su equipo no recibe los avisos de ese negocio, así que ahí ve
  solo «Clientes de tu agencia», con una línea que lo explica. Lo demás que mande no se guarda. Quien entra como soporte de la plataforma ve
  que esos avisos le llegan al equipo.
- **Al negocio no le cambia nada:** sus dueños y administradores reciben lo de siempre, aunque lo de la agencia falle.

### Cobros a tus clientes (0.94.0)

Grupo `agency_charges` de «Mis avisos», solo para quien es dueño de una agencia: en la app y por correo, prendidos de fábrica. Sale el día elegido en «Lo que le cobras» (si ese mes no lo tiene, el último), con el valor. Va al correo de cada dueño y nunca a
un buzón compartido, y no lo ve quien entra como esa persona. Marcado con «Ya le cobré», no sale; sin marcar, queda a la vista 31 días en Agencia → Clientes y no cambia ninguna cuenta.

### Campañas por aprobar (0.94.0)

Grupo `campaigns` de «Mis avisos» (`docs/diseno/para-la-agencia.md` §3): en la app, el correo y el celular, prendidos de fábrica, y WhatsApp, apagado. Lo decide `Approvals\Support\ApprovalNotices`.

- **A quien aprueba, si es del equipo** (`campaign.approval_asked`): «Camila te pide aprobar 2 campañas de Café La Montaña». Abre `aprobar/{pedido}` en la app; el correo lleva además el enlace que abre sin entrar.
- **A quien aprueba, si no tiene cuenta:** un correo de la plataforma con la marca de la agencia (o la de la plataforma), con las campañas, hasta cuándo puede responder y **un** botón. Si contesta ese correo, le llega a quien la pidió. Si se eligió su WhatsApp no sale nada solo: el mensaje
  queda listo para que lo mande quien la pide, desde el suyo, y así no gasta mensajes ni sale del número del negocio.
- **El recordatorio** (`campaign.approval_reminder`): uno solo, el día antes, entre las 8:00 y las 20:00 del negocio. A quien aprueba, por donde se le pidió; a quien la pidió, «Laura todavía no aprueba “Rebajas de enero”» y, si se la mandó por WhatsApp, que se lo recuerde él.
- **A quien la pidió**, lo que pasó: la aprobaron y qué sigue (`campaign.approval_approved`; si no quedó programada, por qué), pidieron un cambio, con sus palabras (`campaign.approval_changes`), llegó la hora sin respuesta y no salió (`campaign.approval_expired`) o cambió después de aprobada
  (`campaign.approval_outdated`: con más personas de las que aprobó dice cuántas eran y cuántas son). Varias a la vez van en un solo aviso.
- **Si quien la pidió entra por la agencia**, le llega a la campana de su propio negocio, a su correo y a su celular, con el nombre del cliente (`TellRequester`), según «Clientes de tu agencia». Si ya no está, a los dueños del negocio: una campaña que no salió nunca se queda sin que alguien lo sepa.
- **El enlace que da acceso va en el correo y nunca en la campana,** donde quedaría guardado.
- «Dejársela a quien administra», de «Para hoy» (0.89.0), es otro aviso: pasa un arreglo a alguien del equipo. Esto es el sí a una campaña.

### Lo que dice el aviso del celular (0.77.0)

Antes el aviso solo decía «Nuevo mensaje en la bandeja»: había que entrar a ciegas. Ahora dice de qué se trata, como WhatsApp.

| Aviso | Título | Texto |
|---|---|---|
| Mensaje nuevo | Ana Gómez · Instagram | ¿Tienen la pintura azul? |
| Varios seguidos | Ana Gómez | 3 mensajes · La necesito para el viernes |
| Sin texto | Ana Gómez | «Foto: así quedó», «Nota de voz: quería saber…», «Documento: cotización.pdf», «Ubicación: Parque 93», «Sticker», «Video», «Contacto: Luis Pérez» |
| La IA pasó el chat | La IA te pasó el chat de Ana Gómez | El cliente pide hablar con alguien. · «Quiero un asesor» |
| Te asignaron un chat | Te asignaron el chat de Ana Gómez | «Lo último que escribió» |
| Espera en un equipo | Un chat espera en Ventas: Ana Gómez | «Lo último que escribió» |
| Espera respuesta | Ana Gómez espera respuesta | Por qué la IA no respondió · «lo último que escribió» |
| Pasó el tiempo máximo | Ana Gómez lleva mucho esperando | Pasó el tiempo máximo de respuesta (15 min). Respóndele ya. · «…» |
| Espera tu aprobación | Ana Gómez: la IA espera tu aprobación (Reembolso) | Por qué · «…» (botón «Revisar») |
| «Recuérdame» | Vuelve al chat de Ana Gómez | Tu nota · «…» |
| Calificación mala | Ana Gómez calificó mal la atención | Revisa el chat y escríbele si hace falta. |
| Pago recibido | Ana Gómez pagó $ 150.000 | «Diseño del logo»: Mercado Pago aprobó el pago. |
| Pago devuelto | Devolvieron el pago de Ana Gómez por $ 150.000 | Qué pasó y si el lead volvió a otra etapa |
| Comprobante | Ana Gómez mandó un comprobante de pago | Por $ 85.000, según la imagen. La IA no lo confirma… |
| Se le cayó algo a un cliente de la agencia (0.87.0) | Café Sierra: WhatsApp +57 300 111 2233 se desconectó | Qué pasó y qué revisar |
| A varios clientes a la vez (0.87.0) | 3 clientes de tu agencia tienen algo caído | Café Sierra · Pinturas La 14 · Estudio Luna |
| Terminó una acción (0.79.0) | Carlos respondió «Datos para soporte» | Sitio: mitienda.com · Necesita: no carga el pago |
| Pagó y le falta hora (0.79.0) | Mario pagó y le falta elegir hora | Soporte por horas, $80.000. Su hora se ocupó mientras llegaba el pago. |
| Pago repetido (0.79.0) | Mario pagó dos veces «Soporte por horas» | $80.000. Devuélvele uno en Mercado Pago: pago 123456790. |
| Abrió la cotización (0.92.0) | Ana Gómez abrió tu cotización | Pintar la casa, $1.200.000. Es buen momento para escribirle. |
| La aceptó (0.92.0) | Ana Gómez aceptó tu cotización | Pintar la casa, $1.200.000. Ya puede pagar el anticipo de $600.000 en la misma página; te avisamos cuando entre. |
| Dijo que no (0.92.0) | Ana Gómez dijo que no por ahora | «Es más de lo que quiero gastar». Pintar la casa, $1.200.000. |
| Se vence mañana (0.92.0) | Mañana se vence tu cotización para Ana Gómez | Pintar la casa, $1.200.000. La abrió y todavía no contesta. |
| No le llegó el código (0.92.0) | Ana Gómez quiso aceptar tu cotización y no pudo | No salió el código que le pides para aceptar. Escríbele y, si está de acuerdo, anota tú que la aceptó. |
| Comentarios por revisar (0.78.0) | Una queja en los comentarios de Facebook | Luz: Me estafaron, no llegó mi pedido |
| Mensaje programado que no salió | No salió tu mensaje programado para Ana Gómez | El motivo |
| Caso nuevo (0.91.0) | Caso nuevo 1042: reclamo de Ana Gómez | La silla llegó rota. Hay que responder a más tardar el 19 de enero. |
| Caso por vencerse (0.91.0) | El caso 1042 de Ana Gómez se vence mañana | La silla llegó rota. |
| Caso vencido (0.91.0) | Se venció el caso 1042 de Ana Gómez | La silla llegó rota. Había que responder el 19 de enero. |
| El cliente agregó algo a su caso (0.91.0) | Ana Gómez agregó algo al caso 1042 | Aquí va la foto de la caja. |
| Cita | Nueva cita: Valoración inicial | Ana Gómez agendó para el viernes 27… |
| Lead | Lead nuevo: Ana Gómez | Bogotá, le interesa Asesoría laboral. Vino de Google Ads. Puntaje 72. |

- **Quién y por dónde:** el nombre; si no tiene, el teléfono (completo solo para dueños y administradores; los demás lo ven enmascarado,
  como en la lista). El canal, o el nombre del número, solo si el negocio atiende por más de uno. Lo arma `Inbox\Support\ChatPreview`,
  que solo mira los mensajes **del cliente**: una nota interna o una respuesta del equipo nunca sale en un aviso.
- **Uno por chat:** cada mensaje actualiza el aviso de ese chat (`tag` `chat-cnv_…`) con lo último y cuántos van. **Suena como mucho una
  vez cada 2 minutos** por chat y persona (`ring`); entre tanto se actualiza en silencio. Citas, leads y casos tienen su propia etiqueta; un pago,
  un comprobante o una calificación queda aparte, para que un mensaje nuevo no lo tape.
- **Varios negocios en el mismo navegador (0.78.0):** se activan en cada uno, y si los recibe de más de uno el título termina con el
  nombre del negocio («Ana Gómez · Pinturas del Valle»). Con la app abierta en segundo plano suena una sola vez: calla el aviso de la
  página solo si este navegador recibe el push de ese negocio. Al cerrar sesión, el navegador deja de recibirlos.
- **Los que estaban activos siguen activos (0.84.0, `usePushKeeper`):** al cerrar sesión se quitan, el navegador también los vence por
  su cuenta y, si la plataforma cambia sus llaves, los de antes no sirven. El navegador recuerda dónde los tenía cada persona y al abrir
  la app los enciende solo, sin preguntar. Si hace falta el permiso, la bandeja lo dice en una línea: «Este celular ya no recibe avisos ·
  Activar» (la X, para quien ya no los quiere ahí). Con la app cerrada, un último aviso pide abrirla. Desactivarlos
  es definitivo.
- **Dónde se activan (0.85.0):** en «App en el celular» (`/celular`), que también instala la app, manda una de prueba y dice cómo permitirlas si
  están bloqueadas (modulos.md M11). En el iPhone solo llegan a la app instalada: por eso instalarla es el paso 1. Los ajustes de la bandeja y
  «Mis avisos» enlazan ahí. Quien entra como otra persona no puede activar las de ella en su propio navegador.
- **Una nota de voz** espera hasta 20 s a su transcripción para decir qué dijo; si no llega, sale «Nota de voz».
- **Al tocarlo** se abre justo ese chat, cita o lead, en el negocio que es, sin recargar la app si ya está abierta. Al abrir un chat, sus
  avisos se quitan de la pantalla del celular.
- **«Mostrar el mensaje en el aviso»** («Mis avisos» → Conversaciones, `conversations.preview`, encendido de fábrica): apagado, el aviso
  dice «Mensaje nuevo de Ana Gómez» y cuántos van. Tampoco sale lo que dijo el cliente en los demás avisos (los de comentarios
  incluidos); el nombre sí.
- **Privacidad:** el contenido viaja **cifrado de extremo a extremo** del hub al navegador de cada persona (Web Push, RFC 8291,
  `aes128gcm`): Google, Apple y Mozilla solo lo entregan, no lo pueden leer. No queda en los registros; en la cola, `PushInboundMessage`
  lleva solo los ID y los demás avisos van cifrados (`DeliverTeamNotice`). Lo último que escribió el cliente («…») va solo en el celular,
  no en la campana ni en el correo. A quien no puede abrir el chat no le llega (`InboxAlerts::targets`, `canSee`). Ver cumplimiento.md §10.9.
- **Topes:** título de 80 caracteres y texto de 240 (140 de lo que escribió el cliente), sin partir palabras ni emojis; el contenido queda
  siempre por debajo de 2.8 KB (el límite de Apple es 4 KB). `PushMessage` nunca lo manda vacío.
- **Si el servicio del navegador falla un momento (0.84.0, `ResendPush`)** —429, 5xx o sin red— el aviso se repite solo en ese
  navegador a los 15 segundos, al minuto y a los 5 minutos, o cuando el servicio pida (hasta 15 minutos). No sale si mientras tanto
  alguien leyó el chat, si ya llegó otro aviso del mismo chat, cita o lead, o si la persona salió del equipo. Lo que no se pudo
  entregar queda en el registro (`igr.push.failed`) con el servicio y el código, sin la dirección ni lo que decía. En la cola va cifrado.
- **Si el push llega sin datos o no se puede leer,** el celular muestra «Tienes mensajes sin leer en Conversaciones» y abre la bandeja.
  `inbox-sw.js` muestra **siempre** un aviso por cada push: Safari le quita el permiso a la app que no lo hace.
- **iPhone:** Safari no reemplaza un aviso por su etiqueta (WebKit 258922), así que el service worker cierra el anterior del mismo chat
  antes de mostrar el nuevo. No tiene botones («Tomar», «Responder») en el aviso; en Android y el computador sí.
- **La versión nueva del service worker** se instala sola: el navegador la busca al abrir la app y, si pasó un día, al llegar un push
  (`skipWaiting` y `clients.claim`). `/inbox-sw.js` sale con `Cache-Control: no-cache` para que Cloudflare no entregue la anterior.

## 3. Correo transaccional de respaldo

Si el espacio de trabajo no tiene un canal de correo activo, un mensaje **transaccional o de utilidad** (nunca marketing) sale por el
correo de la plataforma (`provider = platform_mail`, sin `channel_account_id`): remitente visible = nombre del negocio, dirección = la de
la plataforma, «Responder a» = el contacto de `BusinessProfile` si es un correo o el del primer dueño. Pasa por `SendPolicy` como cualquier
otro (supresión incluida), cuenta en el uso del plan (`emails`) y solo aplica si el correo de la plataforma está configurado
(`PlatformMail::available`) y el plan incluye correo por la plataforma (`PlatformSending::emailAllowed`).

## 4. Qué se ve

- **Avisos de una cita** (Agenda → menú de la cita → «Ver avisos», o desde la campana): al cliente y al equipo, canal, estado vivo del
  mensaje y, si no salió, el motivo (`no_phone`, `no_whatsapp_channel`, `no_whatsapp_template`, `no_email`, `channel_unavailable`,
  `plan_no_platform_email`, `platform_mail_off`…) con «Arreglarlo».
- **Avisos de un lead** (ficha del lead): los del lead y los de sus citas.
- **«Así avisamos»** (Agenda → Página de reservas): cómo le llega la confirmación al cliente (WhatsApp, correo propio o de la plataforma),
  a quién del equipo y por dónde, y los arreglos: conectar WhatsApp, elegir la plantilla, conectar el correo, configurar el correo de la
  plataforma (solo administradores de la plataforma) y «Pedir el correo siempre» cuando no hay WhatsApp.
