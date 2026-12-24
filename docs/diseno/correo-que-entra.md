# El correo que entra (0.96.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.96.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.96.0 |
|---|---|---|
| **Los correos de los clientes** | En otro buzón que solo ve una persona | En Conversaciones, junto a WhatsApp, con responsable, etiquetas y la historia del cliente |
| **Responderlos** | Desde el correo de cada quien | Desde el chat, y salen con la dirección del negocio |
| **Conectarlo** | — | Una dirección para reenviar y dos minutos. Sin dar la clave ni permiso para leer el buzón |
| **El agente** | No ve los correos | Deja la respuesta lista para que una persona la mande, o contesta solo si se le enciende |
| **«Ya te transferí»** | Se revisa la app del banco y se pide la captura | Llega el aviso del banco, la app encuentra de quién es y una persona lo confirma con un toque |

**Reglas de todas:** la app **nunca** entra al buzón: recibe solo lo que el negocio le reenvía. Un correo no es una orden: lo que dice se trata como texto de otra persona. Nada se prende solo.

## 2. Conectar el correo

- **Conexiones → Correo → «Recibir correos aquí».** La app da una dirección del negocio (`tu-negocio-7k2m@…`) y los pasos para reenviar, según dónde esté el buzón: Gmail, Google Workspace, Outlook, Microsoft 365 u otro.
- **El código de Gmail llega aquí.** Gmail manda un mensaje de verificación a la dirección nueva, que nadie podría abrir. La app lo reconoce y lo muestra enseguida: «Gmail pide confirmar: toca aquí». Es donde más gente se queda en otras plataformas.
- **Lo que suele fallar, antes de que falle:** en Microsoft 365 el reenvío hacia afuera viene bloqueado. La pantalla lo dice y trae el texto para pedírselo a quien lo administra.
- **«Mándate un correo»** comprueba todo: cuando llega, dice «Funciona» y lo muestra.
- **Todo el buzón o solo una parte:** se puede reenviar solo lo que llega a `ventas@` con un filtro. Se conectan varias direcciones, cada una con su nombre y a quién le llega.
- **Si dejan de llegar correos** donde siempre llegaban, avisa: casi siempre es que alguien apagó el reenvío.

## 3. Qué se vuelve un chat y qué no

- **Una persona que escribe** es un chat del canal «Correo», con su asunto. Si ya es un cliente, cae en su ficha con todo lo demás.
- **Boletines, facturas, avisos automáticos y rebotes** no son chats. Van a **«Otros correos»**, sin contar como pendientes, sin que el agente los lea, y se borran a los 30 días. Se puede decir «Este sí es un chat» y se recuerda para esa dirección.
- **El spam y los virus** no entran. Quien los busque los ve en «Otros correos» marcados, sin abrir nada.
- **Una conversación es un hilo:** la respuesta del cliente vuelve al mismo chat aunque cambie el asunto, y un tema nuevo abre otro.
- **Reenviado a mano:** si alguien del equipo reenvía un correo, la app encuentra quién lo escribió y pregunta antes de usarlo.
- **Nunca se contesta a una máquina:** ni el agente ni las respuestas automáticas le escriben a otra respuesta automática. Hay un tope por hora por dirección para que dos sistemas no se respondan entre sí.

## 4. Leer y responder

- **Se lee como un chat:** solo lo nuevo, con «Ver lo anterior» para lo citado, sin la firma larga de siempre. **«Ver el correo original»** lo muestra tal cual, encerrado, sin que nada de adentro se ejecute. Las imágenes de afuera no se cargan hasta pedirlo: así nadie sabe que lo abriste.
- **Se responde ahí mismo,** con texto con formato, archivos, copia a otras personas y la firma de quien responde. Con «/», «@» y las respuestas rápidas de siempre.
- **Sale con la dirección del negocio** si su dominio está verificado, como las campañas. Si no, lo dice antes de mandar y ofrece verificarlo.
- **No tiene ventana de 24 horas** ni costo de Meta. Se puede escribir a quien ya escribió; para uno nuevo valen las reglas de consentimiento de siempre.
- **El agente** viene apagado para el correo. **«Que deje el borrador»** (lo recomendado) o **«Que conteste»**. Escribe como un correo: saludo, párrafos y despedida, con sus propios ejemplos, igual que en los comentarios (0.86.0). Todo lo demás es el agente de siempre: pregunta al equipo, pasa el chat y no inventa.
- **Los archivos que llegan** se ven en el chat con los mismos topes de hoy. Los que pueden hacer daño (programas, macros) no se abren.

## 5. Los avisos del banco

- **Se reenvía solo el aviso del banco** con un filtro. La app da el filtro listo.
- **Se le enseña una vez, con un aviso de verdad:** se abre el primero que llegó y se toca el valor y el nombre de quien pagó. Desde ahí reconoce los siguientes de ese banco. Sirve con cualquier banco, sin esperar a que la plataforma lo conozca. Si el banco cambia su correo, lo dice y pide enseñárselo otra vez.
- **Busca de quién es:** mismo valor exacto, cerca de la hora, y el nombre si lo trae, entre los pedidos por transferencia, los enlaces de pago, los anticipos, los saldos y las facturas que esperan pago.
- **Lo propone y una persona lo confirma:** «Llegaron $120.000 a nombre de A. Gómez a las 3:42. Parece ser el pedido 1024 de Ana Gómez». **Confirmar** hace lo de siempre: el pedido pasa a pagado y al cliente se le puede avisar. Si hay dos posibles, se elige. Si no es de nadie, queda en Cobros, en **«Pagos sin dueño»**.
- **Solo si el correo es del banco.** Cualquiera puede escribir un correo que diga «te transferimos». La app comprueba la firma del dominio del banco; si no se puede comprobar, no propone nada y lo dice.
- **Que se confirme solo** es una opción que el negocio enciende después de confirmar diez bien. Solo cuando el valor es exacto, el nombre coincide y no hay otro posible. Tiene un tope por valor.
- El agente nunca confirma un pago por lo que diga un correo o una captura: eso no cambia.

## 6. Lo que necesita la plataforma

- **Un subdominio para recibir** (por ejemplo `entra.` más el dominio de la plataforma), con un registro MX. Se prepara en **Plataforma → Ajustes → Correo que entra**, con «Preparar ahora» como el envío: crea lo que falta en Amazon y dice, uno por uno, qué permiso o qué registro falta.
- **Otra puerta** para quien no usa Amazon: una dirección del hub que recibe el correo entero firmado, con la guía para un Worker de Cloudflare en `docs/despliegue.md`.
- El correo entero se borra de Amazon apenas se guarda; si algo falla, a los 7 días.
- Mientras no esté preparado, los negocios no ven la función y quien administra la ve en Plataforma → Instalación como pendiente, sin alarmar.

## 7. Lo que no entra

- **Leer el buzón** con permiso de Google o de Microsoft: pide una revisión de seguridad cada año.
- **Ser el correo del negocio.** El original sigue en su buzón.
- **Campañas por aquí:** ya existen.
- **Prometer bancos por su nombre** hasta ver avisos reales. El dueño puede mandar ejemplos sin datos de personas y se prueban.

## 8. Datos

| Tabla | Para qué |
|---|---|
| `inbound_mailboxes` (`imb_`) | Cada dirección que recibe: su nombre, para quién, si deja avisos del banco, y cuándo llegó el último |
| `inbound_emails` (`iem_`) | Cada correo recibido: de quién es, qué se hizo con él y por qué. El texto, cifrado; «Otros» se borra a los 30 días |
| `bank_notice_patterns` | Lo que se le enseñó de cada banco |
| `bank_payments` (`bpa_`) | Cada pago avisado: valor, hora, quién pagó (cifrado), con qué se cruzó y quién lo confirmó |

- El correo entra por el mismo camino que los demás mensajes (`InboundHandler`): perfiles unidos, bloqueados, bajas, reparto, avisos y borrado de datos funcionan igual.
- El contrato de eventos sube: `email.inbound`, sin el texto.
- Leer un correo entero (varias partes, idiomas, adjuntos) se hace con código propio y con una colección de correos reales de prueba, sin datos de nadie.

## 9. Quién construye qué

El contrato común ya está en la rama: el lector de correos con su colección de pruebas, el correo como canal de conversación y todo el camino de un correo, desde que llega crudo hasta que queda en un chat y desde que alguien contesta hasta que sale. Las tres partes ponen lo que falta alrededor.

**El lector** (`app/Domain/Messaging/Email/Inbound`; pruebas `tests/Unit/Messaging/{InboundMailTest,DkimCheckTest}.php`, colección `tests/fixtures/mail`):

| Clase | Para qué |
|---|---|
| `MimeReader::read($crudo)` → `InboundMail` | El correo entero ya leído: de quién, para quién, asunto, fecha, hilo (`messageId`, `references`), texto, HTML como venía y archivos. Nunca lanza un error ni se demora: tiene topes de partes, de tamaño y de profundidad |
| `InboundMail::writer($propios)` | **Con quién es la conversación.** Manda «responder a» sobre el remitente: el formulario de la web sale de `wordpress@negocio.co` y se le contesta al cliente, y quien se haga pasar por otro queda con su propia dirección, sin nada de lo que se sabe de la otra persona. `$propios` son los dominios del negocio y sus direcciones; de un correo gratuito va la dirección, **nunca** el dominio |
| `InboundMail::topic()` | El asunto sin «Re:», «RV:», «Fwd:» |
| `MailText::body($texto)` → `MailBody` | Lo nuevo (`text`), la firma o el aviso legal (`signature`) y lo citado (`previous`). Si contestó entre lo citado, la pregunta se queda con su respuesta |
| `MailText::forwarded($correo)` → `ForwardedMail` | De quién era un correo reenviado a mano. Sirve para preguntar «¿es de Ana?», nunca para darlo por cierto |
| `MailKind::of($correo, $propios)` | `person`, `automatic`, `bulk` o `bounce`. Solo `person` es un chat y **solo a `person` se le contesta**. `ventas@` puede ser un grupo de Google del negocio: con `$propios`, lo que llega por ahí es de una persona |
| `DkimCheck::senderDomain($crudo)` | El dominio que firmó, si es el de quien dice que lo escribió; null si no se puede confiar. Es lo que exige §5: sin esto, el aviso de un banco no propone nada. Mira el DNS, así que va en la cola |
| `MailAttachment` | Un archivo sin copiar el correo: `content()`, `size()`, `inline` (sale dentro del texto) y `risky()` (programas, macros, páginas: no se ofrece para abrir) |

- Lo escondido en un correo (letra de tamaño cero, `display:none`) no se lee: ni la persona ni la IA lo ven. El texto pasa igual por `UntrustedText` antes de llegar a la IA.
- El HTML se guarda como venía y solo se muestra encerrado (§4).
- Un formato que falte se agrega con su correo en `tests/fixtures/mail` (personas, negocios y dominios inventados, `.example`).

**El camino de un correo que entra** (`app/Domain/Messaging/Email/Mailbox`), en este orden:

| Clase | Para qué |
|---|---|
| `ReceiveEmail::accept($crudo, $destinatarios, $spam, $virus)` | La única puerta: la usan Amazon y la otra puerta. Busca el buzón, guarda el correo entero cifrado (`MailVault`), deja su fila y lo pone en la cola. El mismo correo dos veces es uno solo. Nunca lanza un error por lo que traiga el correo |
| `ReadInboundEmail` → `HandleInboundEmail::handle` | Lo lee en la cola y decide: un chat, «otros», o de otra parte. `asChat($correo, $quien)` es «Este sí es un chat», también para uno reenviado a mano |
| `MailTaker` (etiqueta `igr.mail.taker`) | Quien quiera un correo antes de que sea un chat (los avisos del banco, §5) contesta en `take($negocio, $buzon, $correo, $leido)` con el nombre con que se lo queda, o null si no es para él. Se le pregunta antes que nada, y también con un correo automático. Para creerle a un remitente mira `$correo->signed_by` |
| `Mailboxes` | Los buzones: `ready()` (la plataforma ya puede recibir), `create`, `find($destinatario)`, `of`, `account` y `own($negocio)`: los dominios y las direcciones propias |
| `MailThread` | A qué chat va: `answered` (contesta algo que mandó el negocio), `key` y `chat`. Un tema nuevo abre otro |
| `MailFiles` | Los archivos con los topes de siempre. `missing()` dice por qué no está uno (`too_large` o `unsafe`): el chat lo muestra con su nombre |
| `MailReply::for(…)` | La respuesta: con qué dirección sale, a quién, el asunto y los encabezados para que caiga en el mismo hilo del cliente. Null si no hay con qué enviar (`email_no_sender`) |
| `InboundEmail::proven()` y `provenFor($mensaje)` | Si de verdad lo escribió quien dice (la firma de su dominio). Sin eso, no se dan sus datos ni se confirma nada: es la regla de «Comprobar quién es» (0.90.0), con otra prueba |

- Un buzón es una cuenta de la bandeja que **recibe y no envía** (`ChannelAccount::MAILBOX`). Para buscar por dónde mandar: `ChannelAccount::defaultFor` o el alcance `sends()`; para lo que conversa, `holdsChats()`. Nunca `channel = email` a secas.
- `Channel::Email` conversa y no tiene ventana (`isConversational()`, `hasNoWindow()`). Lo que se manda por correo en un chat es de servicio: publicidad por ahí, nunca (`EMAIL_CHAT_SERVICE_ONLY`).
- El agente, las respuestas automáticas, el seguimiento y la calificación vienen **apagados** para el correo: los enciende la parte B con su propio permiso.
- El evento es `email.inbound` (v29) y el origen de un lead, `email`.

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | Recibir: Amazon, la otra puerta, las direcciones, conectar, qué es un chat y qué no (§2, §3 y §6) | `9601xx` | `email-in.json` |
| **B** | Leer, responder y el agente (§4) | `9602xx` | `inbox-email.json` |
| **C** | Los avisos del banco (§5) | `9603xx` | `bank-notices.json` |
