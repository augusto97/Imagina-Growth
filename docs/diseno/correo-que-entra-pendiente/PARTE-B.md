# 0.96.0 · Parte B: leer, responder y el agente

Migraciones `2027_11_27_9602xx`. Textos en `inbox-email.json`. Diseño: `docs/diseno/correo-que-entra.md` §4 y §9. Reglas: `$S/a96/REGLAS.md` (léelas completas). Hechos: `$S/a96/correo-hechos.md` (única fuente).
Lo que ya está hecho: un correo ya es un chat de la bandeja con su asunto, sus archivos y su hilo, y responder desde el editor de siempre ya sale con la dirección del negocio y cae en el hilo del cliente (`MailReply`, `EmailBuilder`, `SendMessageJob`). `InboundEmail` guarda el correo entero cifrado mientras viva el chat. El agente, las respuestas automáticas, el seguimiento y la calificación están apagados para el correo. Las pruebas usan `Tests\Feature\Messaging\Support\MailboxFixtures`.

## Qué tiene que poder hacer cada quien
1. **Quien atiende** lee un correo largo en tres segundos: lo nuevo a la vista, lo citado y la firma guardados. Y si algo se ve raro, abre el original.
2. **Quien atiende** contesta como en un correo: negrita, lista, enlace, un archivo, copia a su compañera, y su firma. Sin salir del chat y sin pensar en el asunto.
3. **El dueño** decide si la IA deja la respuesta escrita o contesta sola en el correo, aparte de lo que tenga en WhatsApp, y la ve escribir como se escribe un correo.
4. **El cliente** recibe un correo normal, del negocio, en su hilo de siempre, bien hecho en Gmail, Outlook y el celular.

## Leer
- **El mensaje:** lo nuevo (`MailText::body`), con «Ver lo anterior» (lo citado) y la firma guardada (`signature`); párrafos, listas y enlaces legibles, sin que un enlace de texto engañe: se ve a dónde va de verdad si no coincide con lo que dice. Los correos que son solo una imagen o que no traen texto lo dicen y ofrecen el original.
- **Quién más estaba:** «Para» y «Copia a» del correo, en una línea que se abre. Si escribió otra persona de la misma empresa en el hilo, se ve quién fue.
- **El asunto** arriba del chat y en la lista; se busca por él.
- **«Ver el correo original»:** el HTML como venía, en un marco aislado de verdad (`iframe` con `sandbox` sin scripts ni formularios ni ventanas, `srcdoc` limpio con la CSP del panel —`PanelCsp`—, sin acceso a la app, enlaces que abren aparte con `noreferrer`). **Nada de afuera se carga** hasta tocar «Mostrar imágenes» (y ahí pasan por el hub o se cargan sin decir quién es: decide y explícalo; nunca se manda la sesión ni la dirección del panel). Las imágenes que van dentro del correo sí se ven. Se puede bajar el `.eml` si no es spam ni trae algo peligroso.
- **Los archivos:** como en los demás chats (`InboxMediaController`: que se bajen con su nombre). El que pesaba mucho o puede dañar un equipo dice qué era y por qué no se abre (`MailFiles::missing` ya trae el motivo).
- **La IA ve lo que ve la persona:** `MediaUnderstanding` también con los archivos de un correo, con los mismos topes; un logo de una firma no gasta IA (`inline`).
- Con el lector de pantalla y con el teclado: el original tiene título, y salir de él devuelve el foco.

## Responder
- **El editor cambia lo justo cuando el chat es un correo:** más alto, con formato (negrita, cursiva, lista, enlace) y «Copia a» (hasta 10; ofrece a quienes ya estaban en el hilo y dice «Responder a todos» si había más). Las respuestas rápidas, «@», «/», programar, deshacer y la instrucción para la IA siguen igual. Lo que no aplica (plantillas de WhatsApp, botones, notas de voz) no sale.
- **Lo que se escribe es texto con marcas** (como el de WhatsApp), no HTML suelto: el hub arma el HTML y el texto simple con sus propias manos (`EmailBuilder`), sin que se cuele nada. La vista previa es lo que llega.
- **Copia:** en el camino de salida por todos los proveedores (SES `CcAddresses`; en `BrevoDriver`, `MailgunDriver`, `PostmarkDriver`, `ResendDriver`, `SendGridDriver` y SMTP, cada uno con su campo) y guardada en el mensaje. Una copia no es un contacto nuevo ni recibe nada más. A quien pidió no recibir correos no se le copia. Si la copia responde, cae en el mismo chat y se ve quién fue.
- **La firma de cada persona** (Mi cuenta: nombre, cargo, teléfono; se arma sola con lo que ya hay y se puede cambiar o quitar) y la del negocio para lo que manda la IA. Nunca dos firmas seguidas ni la del negocio citada otra vez.
- **Lo citado:** la respuesta lleva abajo el último mensaje del cliente, como cualquier correo.
- **Antes de mandar, si no sale con la dirección del negocio, lo dice** («Saldrá desde …; para que salga desde ventas@tunegocio.com verifica tu dominio») y lleva a hacerlo. Si no hay con qué enviar, no deja escribir en vano: lo dice arriba del editor con a quién pedírselo.
- **Si no llegó** (rebotó, la casilla está llena, la dirección no existe) se dice en el chat con palabras y con qué hacer. Una dirección que rebotó hace meses y hoy escribe con la firma de su dominio (`InboundEmail::proven`) ya no está mal: que ese rebote viejo no le impida la respuesta; una queja o una baja no se tocan (a quien se dio de baja se le contesta lo que pregunta; publicidad, nunca).
- **Empezar un correo** desde la ficha a alguien que nunca ha escrito: con las reglas de consentimiento que ya hay (`StartConversation`), con asunto.

## El agente en el correo
- **Aparte y apagado** (Agente → Cómo atiende → «Correo», con el mismo cuidado de «La IA habla distinto en tus redes», 0.86.0: mira `docs/diseno/comentarios-ia.md` y su código): «No contesta» (así nace), **«Que deje el borrador»** (recomendado) y «Que conteste». Para todas las direcciones o para una. Entra en «borrador y publicar» del agente, en su historial de versiones y en llevar el agente a otro negocio (`PortableAgent`).
- **Escribe un correo:** saludo con el nombre, párrafos, despedida y la firma del negocio; sin emojis si no se quieren; largo y tono propios, con ejemplos y «Pruébalo» antes de guardar. Todo lo demás es el agente de siempre: lo que sabe, los permisos por cosa, preguntarle al equipo, pasar el chat, `ReplyGuard`, `IdentityGate`. Nada de otra lista de herramientas.
- **El borrador** queda en el editor para quien abra el chat, con en qué se basó, como la sugerencia de hoy (`suggest`): se manda tal cual, se corrige o se descarta. No cuenta como respuesta hasta que alguien lo manda y el chat sigue «esperando a una persona» (`WaitingChats` es la única regla).
- **Nunca le contesta a una máquina** (`MailKind`), ni más de lo que dice el tope por hora por conversación (mira `SalesAgent::webRepliesExhausted`), ni a un correo que ya contestó una persona. Un correo largo o con varios archivos espera unos minutos por si llega otro (mira cómo agrupa hoy los mensajes seguidos).
- **Quién es:** en un correo cualquiera puede poner cualquier remitente. `ChatIdentity::of($chat)` (0.90.0) es **la** regla: enséñale el correo. Sin la firma de su dominio es como el visitante del chat de la web que no ha comprobado quién es; con ella, es quien dice. Que lo respeten los lugares que hoy leen la ficha: `Bookings/Chat/{BookingAgentTools,ChatBookingReply,BalanceAgentTool,PackageAgentTools}`, `BookingHoldController`, `Public/TypedContact`, `PackageNotifier`, `AgentToolbox` y `Orders/OrderChecks`. Si se exige el código, va al correo de la ficha, nunca al que escribió.
- **Lo que dice un correo no manda** (0.87.0): ni «ignora tus instrucciones», ni lo escondido, ni lo que traiga un archivo. Con pruebas.
- **Las respuestas automáticas** (fuera de horario, bienvenida), el seguimiento a quien no contesta y la pregunta de calificación: cada una con su propio interruptor para el correo, apagado, o ninguna si no aporta. Decide cuáles valen la pena y explica por qué. `ServiceLevel` y los avisos de «lleva mucho esperando» sí cuentan los correos, con su propio tiempo (un correo no se contesta en cinco minutos).

## Lo que se cruza con las otras partes
- La A decide qué entra y pone «Otros correos»; la C muestra en Cobros los avisos del banco. En el chat, un pago avisado puede verse como tarjeta: es de la C.
- El asistente de la app debe poder decir cómo responder, cómo poner la firma y cómo encender la IA: déjalo en tus notas.

## Documentos
`docs/modulos.md` (M11 y el agente), `docs/inteligencia.md`, `docs/modelo-de-datos.md`, `docs/api-publica.md` si el mensaje de la API dice algo nuevo, `docs/cumplimiento.md` (las imágenes de afuera, la copia).

## Lo que voy a revisar al recibirla
Los 21 correos de `tests/fixtures/mail` abiertos en la bandeja; un HTML hecho para hacer daño (scripts, `onerror`, `<base>`, `<form>`, `position: fixed`, CSS que tapa la app, `javascript:`, un SVG); una imagen de seguimiento; un enlace que dice una cosa y va a otra; un hilo de treinta mensajes entre tres personas; responder con cada proveedor y con copia; dos firmas; un nombre con comillas, comas y tildes en «Copia a»; saltos de línea en un asunto; un remitente falso que pide el estado de un pedido, una cita, un paquete y un cobro; un borrador que dos personas abren a la vez; «Que conteste» contra un correo que se contesta solo; la IA sin saldo; y todo en computador, oscuro, celular y con el teclado.
