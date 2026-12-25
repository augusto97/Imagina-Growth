# 0.96.0 · Parte A: recibir los correos

Migraciones `2027_11_27_9601xx`. Textos en `email-in.json`. Diseño: `docs/diseno/correo-que-entra.md` §2, §3, §6 y §9. Reglas: `$S/a96/REGLAS.md` (léelas completas). Hechos: `$S/a96/correo-hechos.md` (única fuente; lo «sin confirmar» no se afirma en ninguna pantalla).
Lo que ya está hecho (§9 del diseño dice para qué sirve cada clase): el lector, `ReceiveEmail::accept` (la única puerta), `HandleInboundEmail` (qué es un chat), `Mailboxes` (las direcciones), `MailThread`, `MailFiles`, `MailVault`, `MailTaker`, la salida (`MailReply`) y las listas del panel donde el correo es un canal más. Las pruebas usan `Tests\Feature\Messaging\Support\MailboxFixtures` (`setUpMailbox`, `mail`, `arrives`, `replies`, `mailChats`).

## Qué tiene que poder hacer cada quien
1. **Quien administra la plataforma** deja lista la recepción en Plataforma → Ajustes sin abrir la consola de Amazon, salvo para dar un permiso y poner un registro. La pantalla dice exactamente cuál falta.
2. **El dueño de un negocio** conecta `ventas@sunegocio.com` en dos minutos sin dar ninguna clave, y sabe que funciona porque se manda un correo y lo ve llegar.
3. **El dueño que usa Microsoft 365** sabe, antes de intentarlo, que su administrador tiene que permitir el reenvío, y tiene el texto para pedírselo.
4. **Cualquiera del equipo** encuentra en «Otros correos» el que esperaba, dice «Este sí es un chat» y no vuelve a pasar con esa dirección.
5. **El dueño** se entera si dejaron de llegar correos donde siempre llegaban.

## Recibir por Amazon (la plataforma)
- **Un subdominio para recibir** (`inbound.domain` en `PlatformSettingsRegistry`, junto a los de `ses.*`; llena `igr-messaging.inbound_mail.domain`). Se propone solo: `entra.` más el dominio de la plataforma. No puede ser el dominio del panel ni uno que ya reciba correo (mira su MX antes: cambiarlo dejaría a alguien sin correo; se dice y no se sigue).
- **«Preparar ahora»** (mira `SesEventSetup` y su tarjeta: el mismo patrón, idempotente, con `lastResult`): comprueba que la región recibe (`correo-hechos.md` tiene la lista), crea el sitio donde Amazon deja los correos con borrado a los 7 días, su política, el tema de avisos y la suscripción a `POST /webhooks/ses/inbound`, y agrega **su** regla al conjunto que esté activo. **Si ya hay un conjunto activo con reglas de otra cosa, se le agrega la nuestra y no se toca nada más; nunca se activa otro ni se cambia el orden de lo ajeno.** Cada paso dice listo, lo hizo ahora o qué falta: el permiso con su nombre exacto y la política de IAM lista para copiar (como `SetupGuideValues`), el registro MX con su valor y si ya se ve en el DNS.
- **El aviso llega con la firma de SNS** (`SnsMessageVerifier`, tema permitido, hora): baja el correo entero, se lo da a `ReceiveEmail::accept` con los veredictos de spam y virus, y lo borra de Amazon apenas quedó guardado. Si algo falla, responde 5xx para que se reintente; un aviso repetido es un solo correo. Uno mayor que nuestro tope no se baja: queda en «Otros» diciendo que pesaba mucho, con quién lo mandó.
- **Revisión:** `InstallationDoctor` y Plataforma → Instalación dicen si la recepción está lista, a medias o sin preparar (**información, no alarma**, si nunca se quiso). Si había negocios recibiendo y la regla o el MX desaparecieron, eso sí es un error.

## La otra puerta (sin Amazon)
- `POST /webhooks/mail/{clave}`: el correo entero en el cuerpo, con la dirección a la que llegó y la firma con el secreto que muestra Plataforma → Ajustes (`hash_hmac`, hora incluida, cinco minutos, sin repetir). La clave y el secreto se ven una vez y se pueden cambiar.
- `docs/despliegue.md`: la guía para Cloudflare (Email Routing con una regla literal y subdirecciones, y el código del Worker, que **nunca** vuelve a mandar el correo si nuestra respuesta fue buena y lanza un error si no lo fue, para que el que manda reintente). Lo que Cloudflare ya comprobó (`Authentication-Results`, solo el primero y solo si lo puso `mx.cloudflare.net`) no reemplaza a `DkimCheck`.
- La dirección que llega por aquí puede traer `+…`: `Mailboxes::find` ya lo entiende.

## Conectar (el negocio)
- **Conexiones → Correo → «Recibir correos aquí»**, en la misma tarjeta donde hoy se conecta el correo para enviar, sin confundir las dos cosas: «Enviar» y «Recibir». Hasta 10 direcciones por negocio, cada una con su nombre («Ventas»), la dirección del negocio de la que viene y a quién le llega (un equipo o una persona, con el reparto que ya existe).
- **Primero cuál es su correo:** escribe `ventas@sunegocio.com` y la app dice dónde está (por su MX: Google, Microsoft u otro) y muestra solo los pasos de ese, con los nombres del menú tal como están en `correo-hechos.md`. Si es de Microsoft 365, el aviso del reenvío bloqueado va **antes** de los pasos, con el texto para quien lo administra listo para copiar o mandar. En Google Workspace, que el administrador puede tenerlo apagado.
- **El código de Gmail:** es un `MailTaker` (llega antes de que sea un chat; solo si lo firma Google). La pantalla, abierta, espera en vivo y dice «Gmail pide confirmar» con el botón que abre su enlace y el código para quien lo pegue. Vale 7 días y se borra con usarlo. Nadie que no sea del negocio lo ve, y no queda en los registros.
- **«Mándate un correo»:** mientras la pantalla está abierta espera; cuando llega, «Funciona» y lo muestra. Si a los dos minutos no llegó, dice las tres causas de siempre según el proveedor.
- **Todo el buzón o solo una parte:** el filtro ya escrito para copiar (Gmail) y los pasos (Outlook).
- **Quitar una dirección** pasa por la misma puerta de quitar un canal: los chats se quedan, la dirección no se la vuelve a dar a nadie y lo que siga llegando se descarta sin guardar el texto. Volver a conectar la misma recupera su dirección de siempre.
- **«Cómo va»** de cada dirección: cuándo llegó el último, cuántos esta semana y cuántos fueron un chat.
- **Quién puede:** lo mismo que conectar los demás canales; quien no puede ve a quién pedírselo (`AskWho`). Auditoría con sus textos.

## Si dejan de llegar
- Una dirección que recibía casi todos los días y lleva sin nada un tiempo que para ella es raro (de sus propias últimas semanas, no un número fijo; mínimo dos días hábiles) avisa una vez, en la app y por correo, y a la agencia si el negocio es suyo (`ChannelHealth`, que ya entiende un canal con problema). Con la causa más probable y el botón de probar. Cuando vuelve, se quita solo. No avisa si la que está caída es la plataforma.

## Qué es un chat y qué no
- **«Otros correos»** dentro de Conversaciones: una lista sencilla (quién, asunto, cuándo, por qué no fue un chat: «Automático», «Boletín», «Rebote», «Spam»). Se abre para leer el texto, sin nada de afuera ni archivos (los del spam, ni el texto: solo quién y el asunto). No cuenta como pendiente ni hace sonar nada. Dice que se borran a los 30 días.
- **«Este sí es un chat»** lo convierte (`HandleInboundEmail::asChat`) y, si la persona lo deja marcado, recuerda esa dirección (`9601xx`: tabla o columna, con su borrado de datos). Al revés, en el chat: «No es un chat: que no vuelva a entrar». Se puede ver y quitar lo recordado en Ajustes. Un spam que se vuelve chat avisa antes.
- **Reenviado a mano:** si alguien del equipo reenvía un correo de un cliente (`MailText::forwarded`), queda en «Otros» con «Lo escribió Luisa Gómez, luisa@…: ¿lo pongo en su chat?». Solo una persona lo confirma: un reenviado nunca es prueba de nada.
- **Tope por hora por remitente** (`too_many`, un motivo nuevo en `InboundEmail::REASONS`): pasado, los demás van a «Otros» y queda dicho en el chat; el tope cuenta también lo que contesta una máquina.
- El correo que entra respeta el cierre del negocio y su plan como los demás canales.

## Lo que se cruza con las otras partes
- La B pinta el chat y responde; la C se queda con los avisos del banco con su propio `MailTaker` (a cada dirección se le puede decir «Aquí llegan los avisos del banco»: tu pantalla de la dirección deja ese lugar). Si dos partes necesitan el mismo dato de `inbound_mailboxes`, ya está o se agrega en columnas tuyas.
- El asistente de la app debe poder explicar cómo reenviar desde cada proveedor: déjalo en tus notas.

## Documentos
`docs/guias-conexiones.md` (la guía de Plataforma → Ajustes y la del negocio por proveedor), `docs/despliegue.md` (§8 y el Worker), `docs/modulos.md`, `docs/modelo-de-datos.md`, `docs/cumplimiento.md` (qué se guarda, cuánto y quién lo ve; la política de privacidad si cambia).

## Lo que voy a revisar al recibirla
Una cuenta de Amazon con otro conjunto de reglas activo; sin cada uno de los permisos, uno por uno; una región que no recibe; el aviso repetido, con otra firma, viejo, de otro tema; un correo de 24 MB; el MX apuntando a otra parte; el código de Gmail falso (que no firma Google) y el verdadero; dos negocios con el mismo nombre; quitar una dirección y volver a conectarla; un boletín que se marca como chat y el siguiente de la misma dirección; un spam con el nombre de un cliente; un reenviado que miente; dos máquinas contestándose; una dirección que se queda callada un domingo, un festivo y de verdad; y la pantalla de conectar completa en computador, oscuro y celular.
