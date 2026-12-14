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
| Resultado del cotizador, gracias de la landing | la página pública | se muestra en pantalla | — | Bien (no se envía mensaje) | Sin cambios |
| Reseñas y NPS | `igr:reviews:send` (`ChannelCascade`) | correo, WhatsApp o SMS | canal y consentimiento | Bien (cascada por canal) | Sin cambios |
| Referidos (premio, enlace de creador) | M14 | correo de la plataforma | correo de la plataforma | Bien | Sin cambios |
| Plan, facturación, uso al 80/100 %, informe semanal y mensual | M21, `igr:report:weekly`, `igr:agency:monthly-reports` | correo de la plataforma | correo de la plataforma | Bien | Sin cambios |
| Invitaciones y recuperar contraseña | `InviteToWorkspace`, Fortify | correo de la plataforma (y enlace copiable) | correo de la plataforma | Bien | Sin cambios |

## 2. Centro de avisos y «Mis avisos»

- Campana en la barra lateral (y en la barra del celular) con los no leídos; el centro de avisos (perezoso) lista los últimos 40, marca
  leídos y lleva a la cita (`agenda?fecha=…&cita=ap_…`, que abre sus avisos), al lead, a la conversación o a la conexión.
- Tiempo real con Reverb por `workspace.{ws_…}.notices.{usr_…}` (`NoticeCreated`, solo el ID); sin Reverb, consulta cada minuto.
- «Mis avisos» por persona (`notice_preferences`): citas (en la app, correo, navegador, WhatsApp; de todo el negocio o solo las mías),
  leads (en la app, navegador; todo o solo los míos), conversaciones (en la app, navegador, correo y WhatsApp; de todo el negocio o solo
  las mías, 0.9.0) y conexiones (en la app, solo dueños y administradores).
  De fábrica: dueños y administradores reciben todo; los demás, solo lo suyo. WhatsApp al equipo necesita un WhatsApp oficial y la
  plantilla `team_alert` aprobada; el número es el de «Mis avisos» o el de la ficha de vendedor.
- Una persona recibe cada aviso una sola vez (`dedupe` en la caché) y nunca el que provocó ella misma desde el panel.
- Conversaciones (0.9.0, modulos.md M11): un mensaje nuevo avisa por push al dueño del chat o, sin dueño, a quien ve todos los chats y
  eligió «De todo el negocio» (si nadie, a todos los que ven todos los chats), como mucho uno por chat y persona cada 2 minutos y sin el
  texto; el chat que la IA pasa a una persona llega por el centro de avisos con los canales que eligió cada uno. Con la app abierta,
  la bandeja avisa por su cuenta en cualquier pantalla (sonido, tarjeta, aviso del sistema y el número en la pestaña); «Sonido y
  avisos» en la bandeja lleva directo a «Mis avisos».
- Preguntas del agente con IA (0.13.0, inteligencia.md §6.10): cuando el agente tiene preguntas nuevas para el negocio, avisa a
  quienes administran la bandeja (dueños y administradores) por los canales de Conversaciones que eligió cada uno (aviso
  `agent.questions`, «Tu agente con IA tiene N preguntas para ti», con la primera pregunta, sin datos de clientes); lleva a
  Conversaciones → Agente con IA → «Por revisar» → «Te pregunta». Como mucho uno por hora y por espacio de trabajo.
- El agente ordena lo que sabe (0.14.0, inteligencia.md §6.11): cuando la revisión diaria deja propuestas nuevas (algo que choca, se
  repite, está en otro lugar o no se entiende), avisa a quienes administran la bandeja por los canales de Conversaciones (aviso
  `agent.knowledge`, «Tu agente con IA ordenó lo que sabe: N cambios para revisar», con el título de la primera); lleva a «Por
  revisar» → «Para ordenar». Como mucho uno por hora y por espacio de trabajo.
- La IA concretó algo en un chat (0.14.0, «Te avisa y sigue atendiendo»): cuando el cliente decide comprar o contratar, deja los
  datos del pedido o pide que lo contacten, la IA sigue en el chat y avisa (aviso `agent.notify`, «Un cliente decidió comprar (la
  IA sigue en el chat)», «Un cliente dejó los datos de su pedido» o «Un cliente pide que lo contacten», con el resumen sin correos
  ni teléfonos) a quien atiende el chat o, sin dueño, a quienes ven todos los chats y eligieron «De todo el negocio», por los
  canales de Conversaciones; lleva al chat. Una vez por chat, motivo y día.
- Resumen de cada mañana (0.15.0, grupo `daily_summary` de «Mis avisos», `Home\Support\DailySummary`): desde las 7:00 en la
  hora del negocio, una vez al día (`igr:home:daily-summary` cada hora), a dueños y administradores, lo de las últimas 24
  horas de las conversaciones: chats que atendió la IA, cuántos resolvió sola, ventas desde conversaciones y quién espera a
  una persona, con el enlace al Inicio. Por correo (encendido de fábrica para dueños y administradores) o por WhatsApp
  (plantilla de utilidad `team_alert`, si lo elige y tiene su número). Solo hechos calculados y sin datos de clientes; si no
  pasó nada, no sale.
- Llegó un comprobante de pago (0.16.0, inteligencia.md §6.13): cuando la IA ve un comprobante en una foto o un PDF del
  cliente, avisa (aviso `inbox.payment_receipt`, «Llegó un comprobante de pago», con lo visible: monto, banco y
  referencia, siempre «sin verificar») a quien atiende el chat o, sin dueño, a quienes ven todos los chats y eligieron
  «De todo el negocio», por los canales de Conversaciones; lleva al chat. Una vez por mensaje, también con «avisar al
  concretar» apagado: verificar un pago es del equipo.
- La IA no respondió (0.16.0): si la IA debía responder sola y el cliente lleva 90 s sin respuesta
  (`igr-ai.agent.no_reply_notice_seconds`, 0 lo apaga), avisa (aviso `conversation.no_reply`, «Un cliente espera
  respuesta», con el motivo en palabras: sin saldo de IA, IA apagada, horario del equipo, no pudo leer el archivo…) a
  quien atiende el chat o, sin dueño, a quienes ven todos los chats, por los canales de Conversaciones; lleva al chat
  con «Tomar el chat». Una vez por mensaje; si el cliente escribe otra vez, mira el último.

- No se pudo cambiar un pedido (0.48.0, modulos.md M11 «Pedidos desde el chat»): el cliente confirmó en el chat cancelar,
  cambiar la dirección o pagar ya y la tienda dijo que no (se despachó mientras tanto, ya estaba pagado, el sitio no
  respondió…). Avisa (aviso `order.action_failed`, «No se pudo cambiar el pedido #…», con qué pidió el cliente y por qué
  no se pudo) a quien atiende el chat o a su equipo, por los canales de Conversaciones; lleva al chat, que queda esperando
  a una persona. Una vez por acción.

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
