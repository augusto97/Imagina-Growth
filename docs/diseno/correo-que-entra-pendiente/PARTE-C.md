# 0.96.0 · Parte C: los avisos del banco

Migraciones `2027_11_27_9603xx`. Textos en `bank-notices.json`. Diseño: `docs/diseno/correo-que-entra.md` §5, §7 y §9. Reglas: `$S/a96/REGLAS.md` (léelas completas). Hechos: `$S/a96/correo-hechos.md` (única fuente).
Lo que ya está hecho: `MailTaker` (contestas en `take()` si un correo es para ti, antes de que sea un chat), `InboundEmail` con `signed_by` (el dominio que firmó, comprobado por nosotros en el DNS: `DkimCheck`), el lector con su texto limpio y `MailVault` (el correo entero, cifrado). Las pruebas usan `Tests\Feature\Messaging\Support\MailboxFixtures` (los correos se firman con `MailKeys`).

## Qué tiene que poder hacer cada quien
1. **El dueño** deja de abrir la app del banco para ver si «ya le transfirieron»: le llega «Llegaron $120.000 de A. Gómez a las 3:42. Parece ser el pedido 1024 de Ana Gómez» y confirma con un toque.
2. **Quien atiende** ve en el chat que el pago ya llegó, sin pedir la captura, y le avisa al cliente.
3. **Quien lleva las cuentas** encuentra en Cobros los pagos que nadie sabe de quién son y los asigna.
4. **Nadie** puede hacer pasar un correo inventado por un pago.

## Conectarlo
- **Cobros → «Avisos del banco»** (y el lugar que deja la parte A en cada dirección): qué hace, qué **no** hace (no entra al banco, no mueve plata) y tres pasos: la dirección, el filtro para reenviar **solo** esos avisos (Gmail y Outlook, listo para copiar) y esperar el primero. Puede ser una dirección aparte o la misma del negocio.
- **El primero que llega se le enseña:** la app muestra el correo tal cual, en texto, y la persona toca **el valor** y, si está, **quién pagó** (también la hora y la referencia si quiere). La app dice lo que entendió: «Valor $120.000 · De A. GÓMEZ». «¿Está bien?». Se le puede enseñar más de un tipo de aviso del mismo banco (transferencia recibida, pago por QR, consignación) y decirle cuáles **no** son plata que entra (una compra con la tarjeta, un retiro, publicidad): esos se ignoran y no se guarda nada de ellos.
- **Cómo lo recuerda** (`bank_notice_patterns`): el dominio que firma, el tipo de aviso y dónde está cada dato **por lo que lo rodea**, no por su posición ni con una expresión escrita a mano. Un aviso siguiente se reconoce si lo que lo rodea es lo mismo aunque cambien el nombre, el valor, la fecha y el largo. Con números de Colombia, México y Venezuela (`1.250.000,00`, `1,250,000.00`, `$ 1.250.000`, `COP 1250000`, `Bs. 1.250,50`), con la moneda del negocio y nunca adivinando si puede leerse de dos maneras (`1.250`): ahí pregunta.
- **Sin IA para leer el valor.** El valor sale del correo por la regla; la IA no participa ni propone cifras.
- **Si el banco cambia el correo** y deja de reconocerse, lo dice una vez, guarda ese aviso como «sin leer» y pide enseñárselo otra vez.
- **No promete bancos por su nombre.** Un ejemplo de aviso de la documentación y de las pruebas es de un banco inventado.

## Solo si es del banco
- El correo tiene que venir firmado por el dominio que se enseñó (`signed_by`), comprobado por nosotros. **Sin eso no propone nada**, y lo dice: «Llegó un correo que dice ser de tu banco, pero no se puede comprobar. No lo usamos». El reenvío de Gmail y de Outlook conserva la firma si no cambia el correo; si un buzón la rompe, se explica qué hacer (la otra forma de reenviar).
- Al enseñarlo, el primero también tiene que estar firmado. Un dominio gratuito (`gmail.com`, `outlook.com`) no puede ser un banco. Dos dominios que firman el mismo banco son dos patrones.
- El mismo aviso dos veces (el banco lo mandó a dos direcciones, alguien lo reenvió a mano) es un solo pago: por su identificador y por valor, hora y referencia. **Ante la duda entre repetido y dos pagos iguales, se muestran los dos y se pregunta.**
- Un aviso de hace semanas que se reenvía hoy no se confirma como de hoy: manda la fecha que dice el banco.

## De quién es
- **Con qué se cruza:** los pedidos que esperan transferencia (`ChatPayments::confirmable`, de todos los sitios), los enlaces de pago vivos (`PaymentLink`), los anticipos y los saldos de las citas, los paquetes, las cotizaciones aceptadas y las facturas de la agencia si aplica. Mira qué hay en `Payments`, `Bookings`, `SalesQuotes` y `Billing` y usa la puerta de cada uno: **confirmar es exactamente lo mismo que hoy hace una persona** (`ConfirmChatPayment`, el «Anotar un pago» de cada módulo), con su historia, su mensaje al cliente si lo quiere y la venta contada una sola vez.
- **Cuándo se parece:** el valor exacto (y la moneda); cerca de la hora (después de creado; cuántos días atrás, con su constante y su porqué); y el nombre, si lo trae, comparado sin tildes, en cualquier orden y con iniciales («GOMEZ RUIZ ANA M»). Un comprobante que el cliente mandó al chat con la misma referencia o el mismo valor vale más que el nombre. Se dice **por qué** se propone.
- **Un solo candidato claro, varios o ninguno** son tres cosas distintas en la pantalla. Si hay dos posibles, se elige; nunca se marca uno por adelantado. Un pago menor o mayor por poco no se cruza solo: se muestra «Faltan $5.000».
- **Una persona confirma con un toque** desde el aviso de la app, «Para hoy» (`BriefSource`), Cobros o el chat. Dos personas a la vez confirman una vez. Se puede deshacer lo que se pueda deshacer (soltar el pago del pedido equivocado), diciendo qué no vuelve atrás (el pedido ya pagado en la tienda).
- **«Pagos sin dueño»** en Cobros: asignarlo buscando a la persona o el pedido, o «No es de una venta». Un pago asignado a una persona sin pedido se anota en su venta (`RecordLeadPayment`) si tiene una.
- **En el chat:** la tarjeta del pago con «Confirmar» para quien puede. **El agente no confirma ni dice que llegó** lo que nadie ha confirmado (`PaymentClaims`, `ReplyGuard`): si el cliente pregunta, dice que el equipo lo está revisando, y le puede avisar al equipo que hay un aviso que parece ser de esa persona.
- **Quién ve:** quien ve Cobros. Quien solo ve sus chats, solo lo que se cruzó con los suyos. El nombre de quien pagó no se muestra a quien no puede ver la lista.

## Que se confirme solo
- Apagado. Solo se ofrece después de **diez** confirmados bien por una persona con ese banco (y sin ninguno equivocado entre ellos). Solo confirma si el valor es exacto, el nombre coincide, hay **un** candidato y no hay otro parecido, y no pasa del tope que puso el negocio (con uno de fábrica). Si alguien corrige uno, se apaga solo y lo dice. Queda en la historia que lo hizo la app y con qué. Prenderlo: `manageWorkspace`, con lo que puede salir mal escrito antes.

## Datos
- `bank_payments` (`bpa_`): el valor, la hora, quién pagó (cifrado), con qué se cruzó, quién lo confirmó, y de qué correo salió. En `ContactTables`, la exportación, el borrado y la limpieza: al borrar a la persona queda el pago sin su nombre. Un aviso sin dueño se borra al año; el correo del que salió, a los 30 días de resuelto. Un aviso que no era plata no se guarda.
- Los registros nunca llevan el valor con el nombre.

## Lo que se cruza con las otras partes
- La A tiene las direcciones; la B, el chat. Tu `MailTaker` va en tu propio archivo y contesta rápido (corre con cada correo).
- El asistente de la app debe poder decir cómo conectarlo y por qué un aviso no se usó: déjalo en tus notas.

## Documentos
`docs/modulos.md` (Cobros), `docs/modelo-de-datos.md`, `docs/cumplimiento.md` (qué se guarda de quien pagó y por qué; la firma), `docs/eventos.md` si sale un evento (sin el nombre; si es así, la versión del contrato es la v29 y todavía se puede ajustar), `docs/api-publica.md` si aplica.

## Lo que voy a revisar al recibirla
Un correo falso con el mismo texto y sin firma, con la firma de otro dominio y con un remitente parecido; el mismo aviso tres veces; dos personas que transfieren lo mismo en el mismo minuto; el esposo que paga el pedido de su esposa; un pedido que ya se pagó por otra parte; uno que se canceló; un pago partido en dos; el valor escrito de diez formas; el banco que cambia el correo; un aviso de compra con la tarjeta del dueño; confirmar desde dos celulares; deshacer; quien solo ve sus chats; un negocio sin tienda (citas y cotizaciones); borrar a la persona; y las pantallas en computador, oscuro y celular.
