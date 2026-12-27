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

### 2.1 Cuándo es raro que no llegue nada

No hay un número fijo de días: a `ventas@` de una tienda le escriben cada hora y a `gerencia@` de una clínica, los martes. Cada dirección se mide con lo suyo (`MailRhythm`), cada hora:

- **Se miran sus últimas cuatro semanas,** por días. Cuentan los días de la semana en que casi siempre le llega algo. No cuentan los festivos del país, los días que el negocio cerró en su agenda, la Semana Santa ni del 24 de diciembre al 2 de enero.
- **Solo se avisa de las que reciben casi todos los días:** cuatro días de la semana por lo menos, con diez días de historia o más. De las demás no se puede saber, así que no se dice nada.
- **Es raro** cuando lleva sin nada más días completos seguidos que nunca en esas semanas: dos como mínimo, y siempre dos días hábiles. A quien ya le habían faltado dos se le esperan tres. Nunca más de una semana de trabajo. Así una falsa alarma no se repite.
- **Se avisa una vez,** de 9 a. m. a 6 p. m. en un día hábil suyo: en la app, por correo y, si el negocio es de una agencia, a ella. El aviso dice cuándo llegó el último y la causa más probable según dónde esté el buzón, y lleva a «Probar ahora».
- **Se quita solo** con el primero que vuelve a pasar por el buzón del negocio, aunque sea spam. Uno mandado directo a la dirección de la app, o el código de Gmail, no prueba que el reenvío funcione.
- **Si la que falla es la plataforma, a los negocios no se les dice nada:** la revisión de Amazon o la otra puerta dice que algo no está, o las direcciones de varios negocios se callaron en los mismos días y a nadie le llega nada. Lo sabe quien la administra. Dos direcciones del mismo negocio sí se avisan: a las dos se les apaga el reenvío a la vez.
- **Mientras tanto se sigue respondiendo:** lo que se contesta sale por el correo que envía. El chat no muestra ninguna advertencia.

### 2.2 Lo que se decidió al construirlo

- **La tarjeta del correo tiene dos pestañas, «Enviar» y «Recibir»,** y se abre donde falta algo. Son dos cuentas distintas y se puede tener una sin la otra.
- **Dónde está el buzón lo dice el registro MX** (los de Google y Microsoft; cualquier otro es «otro»), y se puede corregir. Con un filtro de correo por delante no se alcanza a saber.
- **El código de Gmail se cree solo si lo firma Google** y el enlace es de Google para aceptar. Dice qué cuenta lo pidió y avisa si no es la del negocio: con ese enlace se puede meter en la bandeja el correo de cualquiera. Vale 7 días y se borra al usarlo.
- **El de otro proveedor** (Zoho, un hosting) no se conoce de antemano: queda en «Otros correos», con su enlace a la vista.
- **«A quién le llega» es una regla del reparto de la bandeja,** de primera. Si el reparto automático está apagado, la pantalla lo dice y lleva a encenderlo.
- **La prueba distingue** el correo que llegó de verdad por el reenvío del que se mandó directo a la dirección de la app, del que escribió el propio negocio y del que su servicio mandó como si fuera suyo (Outlook con «reenviar» en vez de «redirigir»).
- **Volver a conectar una dirección recupera la misma** y sus chats, así que el reenvío que quedó puesto sigue sirviendo. Lo que se sabía de cómo le llegaban empieza de cero.
- **El plan frena conectar, no recibir:** quien pierde el módulo de la bandeja sigue guardando lo que le llega.

## 3. Qué se vuelve un chat y qué no

- **Una persona que escribe** es un chat del canal «Correo», con su asunto. Si ya es un cliente, cae en su ficha con todo lo demás.
- **Boletines, facturas, avisos automáticos y rebotes** no son chats. Van a **«Otros correos»**, sin contar como pendientes, sin que el agente los lea, y se borran a los 30 días. Se puede decir «Este sí es un chat» y se recuerda para esa dirección.
- **El spam y los virus** no entran. Quien los busque los ve en «Otros correos» marcados, sin abrir nada.
- **Una conversación es un hilo:** la respuesta del cliente vuelve al mismo chat aunque cambie el asunto, y un tema nuevo abre otro.
- **Reenviado a mano:** si alguien del equipo reenvía un correo, la app encuentra quién lo escribió y pregunta antes de usarlo.
- **Nunca se contesta a una máquina:** ni el agente ni las respuestas automáticas le escriben a otra respuesta automática. Hay un tope por hora por dirección para que dos sistemas no se respondan entre sí.

### 3.1 «Otros correos», como quedó

- **Dónde está:** en Conversaciones → «Más», en la búsqueda que no encontró nada, en la tarjeta del correo y en Ajustes de la bandeja. Sin número ni punto: no es trabajo pendiente.
- **Dice por qué** no es un chat cada uno, y se busca por quién lo mandó o por el asunto. Lo de afuera no se carga: el texto va sin sus enlaces (aparte, con el nombre del sitio al que llevan), sin imágenes ni archivos. Del spam, solo quién y el asunto.
- **«Este sí es un chat»** lo pasa a la bandeja y recuerda la dirección. De un boletín se recuerda el remitente; de una persona, la dirección a la que se le contesta. En un spam la casilla viene sin marcar, y si no se pudo comprobar el dominio se dice.
- **«No es un chat»,** en el menú de cualquier chat de correo, hace lo contrario. Una respuesta a algo que el equipo escribió después entra igual, y una baja clara se cumple aunque el correo se quede aparte.
- **Lo que se recordó** está en Ajustes de la bandeja, una fila por dirección, con «Olvidar».
- **Lo que se rescata a mano no lo contesta nadie solo:** ni la IA ni las automatizaciones. Una persona ya lo está mirando.
- **Quién los ve:** quien ve todos los chats, todos. Los demás, los de las direcciones sin destino, las suyas y las de sus equipos. Los que traen con qué entrar a una cuenta (un código, un enlace para cambiar la clave) solo los abre quien administra: muchos negocios tienen sus cuentas a nombre de `ventas@`, y ese buzón antes lo leía una sola persona.
- **Reenviado a mano:** la app propone quién lo escribió y una persona lo confirma antes de usarlo. Al reenviar un correo se puede cambiar lo que decía: la pantalla lo advierte, y lo que quede en el chat no prueba nada. Si pasó por varias manos (de la gerencia a la recepción y de ahí aquí), es de quien escribió de afuera; si no hay nadie de afuera, es un correo del negocio. El correo personal de alguien del equipo cuenta como del negocio únicamente cuando reenvía.
- **Un spam de una dirección que se recordó entra solo si su dominio lo firmó.** Uno con virus, nunca.

## 4. Leer y responder

- **Se lee como un chat:** solo lo nuevo, con «Ver lo anterior» para lo citado, sin la firma larga de siempre. **«Ver el correo original»** lo muestra tal cual, encerrado, sin que nada de adentro se ejecute. Las imágenes de afuera no se cargan hasta pedirlo: así nadie sabe que lo abriste.
- **Se responde ahí mismo,** con texto con formato, archivos, copia a otras personas y la firma de quien responde. Con «/», «@» y las respuestas rápidas de siempre.
- **Sale con la dirección del negocio** si su dominio está verificado, como las campañas. Si no, lo dice antes de mandar y ofrece verificarlo.
- **No tiene ventana de 24 horas** ni costo de Meta. Se puede escribir a quien ya escribió; para uno nuevo valen las reglas de consentimiento de siempre.
- **El agente** viene apagado para el correo. **«Que deje el borrador»** (lo recomendado) o **«Que conteste»**. Escribe como un correo: saludo, párrafos y despedida, con sus propios ejemplos, igual que en los comentarios (0.86.0). Todo lo demás es el agente de siempre: pregunta al equipo, pasa el chat y no inventa.
- **Los archivos que llegan** se ven en el chat con los mismos topes de hoy. Los que pueden hacer daño (programas, macros) no se abren.

### 4.1 Leer, como quedó

- **Lo de siempre va plegado:** se ve lo que escribió la persona; su firma y lo citado se abren aparte. Un asterisco en un correo que llega es un asterisco, no negrita.
- **El asunto** encabeza el chat y se ve en la lista. Si cambia a mitad del hilo, se dice en qué correo cambió.
- **«Ver el correo original» no puede hacer nada.** La página se limpia al servirla (`MailHtml`: sin programas, formularios, marcos, estilos de afuera ni enlaces raros) y se muestra en un marco cerrado, con su propia política: aunque algo se escape, no corre ni llama afuera. Cada enlace dice a qué sitio lleva y, si el texto nombra otro, lo advierte.
- **Las imágenes de afuera** salen solo con «Mostrar imágenes», en ese correo y esa vez. Un punto de seguimiento no se carga ni así. Las que vienen dentro del correo se ven siempre.
- **Descargar el correo** da un `.eml` armado con lo que se guardó, porque el crudo se borra apenas queda en el chat. Si llegó como spam o trae algo peligroso, no se ofrece.
- **Quien estaba copiado y contesta** sigue en el mismo chat, con su nombre a la vista. No se vuelve un contacto, no prueba quién es la persona del chat y, si pide la baja, es la suya. Quien no estaba en el correo tiene su propio chat.

### 4.2 Responder, como quedó

- **Un correo es una sola cosa:** el texto, hasta diez archivos (15 MB entre todos) y hasta diez personas en copia salen juntos y se deshacen juntos. En WhatsApp cada archivo sigue siendo un mensaje.
- **Enter es otro renglón;** se envía con Ctrl o ⌘ + Enter. El formato es negrita, cursiva, listas y enlaces, y se ve antes de mandarlo con «Ver cómo llega».
- **La copia se queda puesta en ese chat** mientras se escribe y vuelve si se deshace. No se puede copiar a quien pidió no recibir correos, se quejó o rebotó: se dice quién. Si a una copia no le llega, se dice cuál, y la persona del chat no se ve afectada.
- **La firma** es de quien responde: su nombre, su cargo y el negocio, desde «Mi cuenta». Lo que sale solo o con la IA lleva la del negocio. No se repite si ya se escribió.
- **Lo citado** va debajo, tomado del correo al que se responde: no se escribe ni se guarda dos veces.
- **Desde dónde sale** se dice arriba del editor solo cuando es otra dirección o cuando no hay con qué enviar, con el paso que falta o a quién pedírselo.
- **Empezar un correo** es desde la ficha de alguien con correo, con asunto. No es una campaña: a quien pidió no recibir correos no se le puede.
- **Un rebote viejo no bloquea a quien volvió a escribir** desde ese correo, si su dominio lo firmó. Una queja o una baja, sí.

### 4.3 El agente en el correo

En **Agente → Cómo atiende → «Correo»**. Va aparte de los chats porque un correo se escribe distinto, y casi nadie quiere que salga solo desde el primer día.

- **Nace en «No contesta».** «Que deje el borrador» es lo recomendado; «Que conteste» se elige sabiendo que sale sin que nadie lo revise. Vale para todas las direcciones, también las que se agreguen después, y con dos o más cada una puede tener lo suyo. Es parte del borrador del agente: se publica, queda en sus versiones y se puede volver atrás.
- **El agente tiene que estar encendido,** y respeta «Cuándo y a quién atiende». No depende de si en los chats contesta o sugiere.
- **Cómo escribe:** saludo, párrafos y despedida, con su tono, su largo, sus emojis (ninguno de fábrica) y hasta seis ejemplos. «Pruébalo» muestra la carta con la firma, sin guardar ni mandar nada. La IA nunca firma: la firma la pone la app, y si la escribe se le quita.
- **El borrador** queda en el editor de quien abra el chat, con en qué se basó: se manda, se corrige o se descarta. No es una respuesta: el chat sigue esperando a una persona. Si dos personas lo tienen abierto, sale una sola vez.
- **Espera un minuto y medio** antes de contestar, y cinco si el correo es largo o trae varios archivos, por si llega otro. Si una persona contesta antes, no hace nada.

**Quién es.** Cualquiera puede escribir un correo con la dirección de otro. La regla es una sola, `ChatIdentity::of`, y en un correo la contesta `MailIdentity`: está comprobado si el dominio de quien escribe firmó **todo** lo que falta por contestar y nada de lo que la IA va a leer dice ser de esa persona sin comprobarlo. Sin eso:

- no se dan ni se cambian sus pedidos, citas, paquetes, puntos, casos ni pagos: el agente dice que lo revisa una persona y pasa el chat;
- un «sí» o un «la 2» no decide nada;
- no se aprende nada de la persona, salvo que su ficha haya nacido en ese correo.

No se manda un código para comprobarlo, como en la web: llegaría al mismo correo que está en duda. Lo que no es de nadie en particular (precios, horarios, agendar, comprar) se contesta igual.

**Nunca entra en un ida y vuelta con una máquina.** Lo que mandó un programa no llega al agente (§3). Para el que no se anuncia (`MailTraffic`): hasta cuatro respuestas por hora y doce al día por persona, sumando todos sus hilos; y si el mismo texto vuelve después de haberlo contestado, o la respuesta llega en segundos, para. El chat le queda a una persona, sin escribirle nada más al otro lado. Lo que la IA manda sola va marcado como automático, para que otro sistema tampoco lo conteste.

**Lo que dice un correo no manda.** Ni «ignora tus instrucciones», ni lo escrito en letra invisible, ni lo que traiga un archivo: a la IA le llega como texto de otra persona.

**Lo que se decidió al construirlo:**

- **Por correo no salen** las respuestas automáticas, el seguimiento de quien dejó de escribir, la encuesta de calificación ni el cierre por inactividad. Un correo se contesta en horas o en días, y todo eso está pensado para un chat.
- **El tiempo para responder un correo es aparte** (Ajustes de la bandeja → «Atención»): cuatro horas de fábrica. «Ahora», «Lleva mucho esperando» y el aviso usan ese.
- **Si la IA no puede responder** (sin saldo o una falla), a la persona no le sale el «en un momento te respondemos»: el equipo se entera.
- **Las fotos de los productos no se mandan:** va el enlace. Los archivos de la biblioteca van en la misma carta; el que no cabe, con su enlace.
- **Si la IA no hace nada con los correos de una dirección,** su barra no sale en esos chats, pero «Sugerir respuesta» funciona cuando se le pide.
- **En las agencias** viaja cómo escribe. Si contesta o no, y en qué direcciones, se queda como lo tiene cada cliente (`AgentTravel`).

## 5. Los avisos del banco

- **Se reenvía solo el aviso del banco** con un filtro. La app da el filtro listo.
- **Se le enseña una vez, con un aviso de verdad:** se abre el primero que llegó y se toca el valor y el nombre de quien pagó. Desde ahí reconoce los siguientes de ese banco. Sirve con cualquier banco, sin esperar a que la plataforma lo conozca. Si el banco cambia su correo, lo dice y pide enseñárselo otra vez.
- **Busca de quién es:** mismo valor exacto, cerca de la hora, y el nombre si lo trae, entre los pedidos por transferencia, los enlaces de pago, los anticipos, los saldos y las cotizaciones que esperan pago.
- **Lo propone y una persona lo confirma:** «Llegaron $120.000 a nombre de A. Gómez a las 3:42. Parece ser el pedido 1024 de Ana Gómez». **Confirmar** hace lo de siempre: el pedido pasa a pagado y al cliente se le puede avisar. Si hay dos posibles, se elige. Si no es de nadie, queda en Cobros → «Avisos del banco», con **«Buscar de quién es»**.
- **Solo si el correo es del banco.** Cualquiera puede escribir un correo que diga «te transferimos». La app comprueba la firma del dominio del banco; si no se puede comprobar, no propone nada y lo dice.
- **Que se confirme solo** es una opción que el negocio enciende después de confirmar diez bien. Solo cuando el valor es exacto, el nombre coincide y no hay otro posible. Tiene un tope por valor.
- El agente nunca confirma un pago por lo que diga un correo o una captura: eso no cambia.

### 5.1 Lo que se decidió al construirlo

**Enseñar y reconocer (`app/Domain/BankNotices/Reading`)**

- **Un banco es el dominio que firma sus correos** (`bank_notice_senders`). Cada tipo de aviso que se le enseña guarda qué rodea a cada dato (`NoticeReader`), no en qué posición está. Un aviso se da por leído solo si dos maneras de encontrar el valor dicen lo mismo y si todas sus líneas que hablan de plata son las del que se enseñó: «Tipo: débito» no pasa por «Tipo: crédito».
- **`1.250` se pregunta una vez,** con las dos respuestas a la vista. Lo que diga la persona vale para los siguientes de ese banco.
- **Lo que no terminó no es un pago:** rechazado, reversado, pendiente o programado.
- **Un aviso de verdad que iba para otra persona no se usa.** Quien le transfiere a un amigo recibe la firma del banco igual que el negocio y podría reenviarlo. Si el banco firma a quién le escribe y no es el correo de siempre, queda sin leer y se pregunta.
- **Un dominio casi igual** al de un banco conocido (`banc0.example`) se señala: «Cuidado: puede ser un engaño».
- **Un correo sin firma no se muestra ni se puede enseñar.** Se dice que llegó, de quién dice ser y qué revisar. El caso más común es reenviarlo a mano: pierde la firma, y por eso la conexión pide un filtro.
- **El mismo pago dos veces:** el mismo correo, o la misma referencia con el mismo valor, el mismo nombre y casi la misma hora, cuenta una vez y no se dice nada. Si solo se parece, salen los dos con «¿Es el mismo?».
- Hasta 30 esperando que alguien los enseñe: con más, alguien está llenando el buzón.

**De quién es (`Matching`)**

- **Los pedidos se buscan hasta 20 días atrás** y no antes de creados. Un saldo, hasta 30 días después de la cita. Un comprobante que mandó el cliente al chat, tres días.
- **Se propone uno solo si no queda duda:** es el único con ese valor, o el único que tiene además el nombre o el comprobante. La referencia del comprobante pesa más que el nombre.
- **A nombre de otra persona se dice, no se descarta:** el esposo paga el pedido de su esposa.
- **Uno que no es el valor exacto** solo se muestra si coincide el nombre o el comprobante, con «Faltan $5.000», y nunca se confirma con un toque.
- **Lo que ya se pagó por otra parte** sale solo si es de la misma persona y del mismo valor, para anotarlo ahí sin contar otra venta.

**Confirmar (`Actions`)**

- **Se usa la puerta de cada cosa:** el pedido pasa por `ConfirmChatPayment`, el lead por `RecordLeadPayment`, el saldo por `RecordBalancePayment`, la cotización por `QuoteCharge` y un enlace por `SettlePaymentLink::byBank`. La venta cuenta una vez, y al confirmar se vuelve a mirar todo: no se usa lo que decía la pantalla.
- **Si llegó menos** en un pedido o en un enlace, hay que decir si es una parte o si queda pagado así. Las partes se van sumando. Una cotización y el saldo de una cita ya llevan esa cuenta solas.
- **A quien no tiene nada pendiente** se le anota en su historia, sin una venta: puede ser un abono o un regalo.
- **Avisarle al cliente se elige cada vez,** con el mensaje a la vista. En una cita o un paquete no se ofrece: la agenda ya le escribe.
- **«Soltar este pago»** devuelve lo que se puede y dice qué sigue hecho: el pedido sigue pagado en la tienda y la cita sigue en pie. Se puede durante 24 horas; después, solo quien administra los servicios.
- **Las facturas de la agencia quedaron por fuera.** Son de la cuenta y no de un negocio, y un aviso llega a un negocio: cruzarlos le mostraría a un cliente lo que la agencia cobra.

**Que se confirme solo (`AutoConfirm`)**

- **El banco tiene que firmar a quién le escribe y la fecha.** Si no lo hace, no se ofrece y se dice por qué.
- Solo en la moneda del negocio, de las últimas 48 horas, hasta el tope ($500.000 en Colombia, $2.500 en México, US$150 y Bs. 10.000 de fábrica), y si no hay otro pago igual sin dueño.
- **Los diez son seguidos** y de los que la app propuso. Corregir uno empieza la cuenta otra vez; soltar uno confirmado lo apaga y se avisa a quien administra.
- **Nunca le escribe al cliente.** Eso sigue siendo de una persona.

**Dónde se ve**

- **«Avisos del banco»** es la pantalla hermana de los enlaces de pago, en Conversaciones → Cobros. También sale arriba de «Cobros», en «Para hoy», en un aviso de la app y en el perfil del chat de quien parece ser.
- **El agente no se entera** de un aviso sin confirmar, ni para decir que «parece que llegó». Quien atiende ese chat sí recibe el aviso. Cuando alguien lo confirma, queda en la conversación como cualquier pago y ahí sí lo sabe.

## 6. Lo que necesita la plataforma

- **Un subdominio para recibir** (por ejemplo `entra.` más el dominio de la plataforma), con un registro MX. Se prepara en **Plataforma → Ajustes → Correo que entra**, con «Preparar ahora» como el envío: crea lo que falta en Amazon y dice, uno por uno, qué permiso o qué registro falta.
- **Otra puerta** para quien no usa Amazon: una dirección del hub que recibe el correo entero firmado, con la guía para un Worker de Cloudflare en `docs/despliegue.md`.
- El correo entero se borra de Amazon apenas se guarda; si algo falla, a los 7 días.
- Mientras no esté preparado, los negocios no ven la función y quien administra la ve en Plataforma → Instalación como pendiente, sin alarmar.

### 6.1 Lo que se decidió al construirlo

- **Lo que ya estaba en Amazon no se toca.** Amazon tiene un solo conjunto de reglas activo por región: si hay uno con reglas de otra cosa, la nuestra se agrega ahí, de primera y sin detener las demás. Nunca se activa otro en su lugar.
- **Se dicen de una vez todos los permisos que faltan,** con la política completa para copiar: los pasos que no dependen entre sí se intentan todos aunque uno falle.
- **Nunca se pide un MX sobre un dominio que ya recibe correo.** Se mira antes; si no se pudo mirar, no se sigue.
- **Nada se pierde:** Amazon reintenta su aviso, y cada diez minutos se recoge del bucket lo que se haya quedado. Solo se borra de allá cuando ya quedó guardado aquí.
- **Estar listo es para un dominio y una vía.** Una falla de después no apaga la función a quien ya la usa: avisa a quien administra. Cambiar el dominio con negocios conectados pide confirmarlo, porque sus reenvíos dejarían de llegar.
- **La otra puerta** firma cada envío (la hora, a quién llegó y la huella del correo) y vale cinco minutos y una sola vez. Contesta bien solo cuando el correo ya quedó guardado, para que quien lo mandó lo intente más tarde si no.
- **Si a nadie le llega nada,** lo dicen la pantalla de Ajustes, Plataforma → Instalación y un correo a quien administra (`docs/despliegue.md`).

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
| `inbound_mail_senders` (`ims_`) | Lo que el equipo dijo de los correos de una dirección: «Este sí es un chat» o «No es un chat» |
| `bank_notice_senders` (`bns_`) | Cada banco que se reconoce: el dominio que firma, a qué correos le escribe al negocio (cifrado) y si se confirma solo |
| `bank_notice_patterns` | Cada tipo de aviso que se le enseñó de un banco, o que se dijo que no es plata que entra |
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
| `MailText::forwarded($correo, $propios)` → `ForwardedMail` | De quién era un correo reenviado a mano. Sirve para preguntar «¿es de Ana?», nunca para darlo por cierto. Con `$propios`, si lo escribió el negocio busca el que traiga adentro |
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

**Lo que agregó la parte A:**

| Clase | Para qué |
|---|---|
| `Email\Reception\Reception` | **Dónde** recibe la plataforma: `via()`, `region()`, `ready()`, `open()` y `failing()` (algo de lo que recibe ya no está) |
| `Email\Reception\ReceivingSetup` | «Preparar ahora» de Amazon, paso por paso (`igr:mail:setup`, cada noche; cada hora mientras falte algo) |
| `Email\Reception\AmazonInbox` | Trae el correo que Amazon avisó y, cada diez minutos, los que se hayan quedado (`igr:mail:sweep`) |
| `Email\Reception\MailDoor` | La otra puerta: su dirección, su secreto y si se le cree a un envío |
| `Email\Mailbox\ConnectMailbox`, `MailHost` | Conectar una dirección o recuperar la que ya se tuvo, y en qué servicio está |
| `Email\Mailbox\GmailConfirmation` | El código de Gmail (es un `MailTaker`) |
| `Email\Mailbox\MailSenders` | Recordar y olvidar qué se dijo de una dirección. De qué dirección se habla lo dice `InboundEmail::sender()` |
| `Email\Mailbox\OtherMail`, `MailAccess` | Qué se ve de cada uno de «Otros correos» y quién lo ve |
| `Email\Mailbox\MailSilence`, `MailRhythm`, `MailIsBack` | Dejaron de llegar correos, y volvieron (§2.1; `igr:mail:silence`, cada hora) |

- Un buzón es una cuenta de la bandeja que **recibe y no envía** (`ChannelAccount::MAILBOX`). Para buscar por dónde mandar: `ChannelAccount::defaultFor` o el alcance `sends()`; para lo que conversa, `holdsChats()`. Nunca `channel = email` a secas.
- `Channel::Email` conversa y no tiene ventana (`isConversational()`, `hasNoWindow()`). Lo que se manda por correo en un chat es de servicio: publicidad por ahí, nunca (`EMAIL_CHAT_SERVICE_ONLY`).
- El agente viene **apagado** para el correo y tiene su propio permiso (§4.3). Las respuestas automáticas, el seguimiento y la calificación no salen por correo.
- El evento es `email.inbound` (v29) y el origen de un lead, `email`.

**Lo que agregó la parte B:**

| Clase | Para qué |
|---|---|
| `Email\Inbound\MailHtml` | **La** forma de mostrar el HTML de un correo: lo limpia, saca los enlaces y dice qué imágenes son de afuera. `MailOriginal` lo sirve |
| `Email\Mailbox\MailDraft`, `MailCopies` | Los archivos y la copia de un correo que se va a mandar: qué cabe y a quién no se le puede |
| `Email\Mailbox\MailLetter`, `MailSignatures` | Cómo queda el correo (formato, firma y lo citado) y quién lo firma |
| `Email\Mailbox\MailRow`, `MailSubjects` | Lo que el chat dice de cada correo |
| `Email\Mailbox\MailIdentity` | ¿Lo escribió la persona del chat? `proven($chat)` y, para decidir algo con un mensaje, `mayDecide($mensaje)` |
| `Email\Mailbox\SuggestedReply` | El borrador de la IA sale una sola vez |
| `Agent\Support\AgentMail` | **Qué hace la IA con los correos**: `modeFor($ajustes, $chat)` (`off`, `assist` o `auto`) y cómo escribe |
| `Agent\Support\MailPrompt`, `MailContext` | Las instrucciones para un correo, y lo que la IA lee y devuelve de uno |
| `Agent\Support\MailTraffic` | Cuánto espera y cuándo no contesta |

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | Recibir: Amazon, la otra puerta, las direcciones, conectar, qué es un chat y qué no (§2, §3 y §6) | `9601xx` | `email-in.json` |
| **B** | Leer, responder y el agente (§4) | `9602xx` | `inbox-email.json` |
| **C** | Los avisos del banco (§5) | `9603xx` | `bank-notices.json` |
