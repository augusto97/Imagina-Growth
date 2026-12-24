# El equipo en orden (0.88.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.88.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.88.0 |
|---|---|---|
| **Veinte chats piden lo mismo** | Se abren uno por uno | Se eligen y se asignan, etiquetan, cierran o posponen de una vez, con «Deshacer» |
| **Siempre se hacen los mismos pasos** | Responder, etiquetar y pasar el chat: tres clics cada vez | Una respuesta rápida también etiqueta, pasa el chat, lo pospone o lo cierra |
| **Hace falta un compañero** | Se le escribe por fuera | «@Laura» en una nota: le llega el aviso y puede abrir ese chat |
| **¿Por qué no compraron?** | El chat se cierra y no queda nada | Se cierra con un resultado que la app propone: Vendido, Cotizado, Muy caro… |
| **¿Quién está atendiendo ya mismo?** | Hay que preguntar | «Ahora»: quién espera, quién atiende y quién está lleno |
| **Alguien sale a almorzar** | Se marca «No disponible» y nadie sabe por qué | En pausa, almuerzo o en reunión, con la hora de regreso |
| **¿Cómo atiende cada persona?** | Hay una nota por chat, sin decir de quién | La nota de cada asesor, con la frase que la explica y un comentario para ayudarle |
| **Se fue un mensaje equivocado, o llegó la foto de una cédula** | No hay vuelta atrás | Unos segundos para deshacer el envío, y la foto se borra dejando constancia |

**Quién ve qué no cambia:** quien solo ve sus chats sigue viendo solo los suyos, más los chats donde lo nombraron. Una persona sola en su
negocio no ve nada de equipo que no le sirva (ni «Ahora», ni calidad por asesor, ni pausas).

## 2. Varios chats a la vez

### 2.1 Qué se ve

- **Elegir:** en el computador, la casilla aparece al pasar por el chat (en el sitio de la foto); en el celular, manteniendo presionado. Con Mayús se
  elige un tramo, la `X` elige el chat señalado y `Esc` sale. «Elegir todos los de esta vista» llega a 50.
- **La barra** reemplaza a «Devolver varios a la IA»: **Asignar · Etiquetar · Posponer · Cerrar** y «Más» (Usar una respuesta rápida, Devolver a la IA, Marcar
  como leídos). En el celular va abajo, al alcance del pulgar.
- **Al terminar** dice qué pasó y qué no: «Listo: 18 chats. 2 siguen igual: ya estaban cerrados», con «Deshacer» durante 10 segundos.

### 2.2 Reglas

1. Es **lo mismo que hacerlo en cada chat** (las mismas clases, los mismos eventos y permisos). Solo entran los chats que la persona ve; asignar a otra persona es de quien ve
   todos los chats.
2. **Un solo aviso:** a quien le asignan 20 chats le llega «Te asignaron 20 chats», no veinte.
3. **Cerrar varios no manda la encuesta** «¿Cómo te atendimos?» y lo dice antes: quien limpia la bandeja no quiere escribirle a 50 clientes.
4. **Se queda como está**, con su motivo, el chat cerrado, el que espera que aprueben una respuesta de la IA y el que tomó otra persona mientras se elegía.
5. **«Deshacer»** devuelve cada chat a como estaba, menos los que alguien ya cambió; dice cuántos no se pudieron.
6. Posponer usa «Recuérdame»: en 1 hora, esta tarde, mañana, el lunes. El chat vuelve solo a esa hora o si el cliente escribe antes, a nombre de quien lo tiene.

### 2.3 Respuestas rápidas con pasos

- En «Respuestas rápidas», bajo el texto, **«Y además»**: poner o quitar etiquetas, pasar el chat a una persona o a un equipo, posponerlo, cerrarlo y cambiar la etapa. El texto
  puede ir vacío: entonces es solo una acción.
- **Con «/» en un chat:** con texto, el texto va al editor (como hoy, para revisarlo) y arriba dice lo que pasará al enviar: «Al enviar: etiqueta Demorado · pasa a Logística», con una ✕
  para que esta vez no. Los pasos corren **después** de que el mensaje sale y en la misma petición: si no salió, no se hace nada más y se dice. Sin texto, corren de
  una vez, con «Deshacer».
- **Con varios chats:** antes de enviar se ve a quién le llega y a quién no, con el motivo («3 no: pasaron las 24 horas de WhatsApp») y cómo le queda al primero, con su nombre.
  Solo a chats donde el cliente escribió de último y la ventana está abierta. Hasta 50, a un mensaje por segundo por número, con el avance a la vista y «Parar». Dice que para
  promociones está Campañas.
- **Si un paso ya no se puede** (la persona salió del equipo, se borró la etiqueta), se hace lo demás y se dice; en la lista de respuestas sale «Revisa esta respuesta: Laura ya no está».
- Las crea quien administra la bandeja; las usa todo el equipo, aunque la respuesta pase el chat a otra persona (para eso la hizo quien administra).

### 2.4 Datos y código

- `quick_replies.steps` (json, `Support\QuickReplySteps` lo valida y lo dice en palabras) y `body` que puede ir vacío si hay pasos. `Actions\RunQuickReplySteps` los corre con
  `UpdateConversation`, `AssignConversation`, `ChatReminders` y `ChangeLeadStage`.
- `POST inbox/bulk {conversations[≤50], action, …}` → `{done, skipped: [{reason, count}], undo}` y `POST inbox/bulk/undo {token}` (`Actions\BulkChats`; lo anterior de cada chat queda 2 minutos
  en caché, por persona). `give-back` pasa por ahí y conserva su ruta.
- Para el envío a varios: tabla **`inbox_bulk_sends`** (`ibs_`: quién, qué respuesta, los chats, cuántos salieron, cuántos no y por qué, `status`), un trabajo por chat en su cola con
  la clave `inbox:{chat}:bulk-{id}` (nunca dos veces) y `POST inbox/bulk-sends/{id}/stop`.
- `TeamNotice` de varios: `conversation.assigned_many` («Te asignaron 20 chats» → «Mis chats»).

## 3. Nombrar a un compañero

- En una **nota interna**, «@» abre la lista de quienes atienden y de los equipos. Queda como «@Laura Gómez», resaltado. En el mensaje para el cliente «@» sigue siendo para los
  archivos (0.87.0), y **un nombre nunca sale al cliente**: solo existe en las notas.
- **Le llega el aviso** (campana y celular): «Ana te nombró en el chat de Carlos: “¿le damos el 10%?”», y abre el chat en esa nota. Si nombran a un equipo, a cada miembro.
- **Puede abrir ese chat durante 30 días**, aunque solo vea los suyos: leerlo, dejar notas y responder. El chat no cambia de dueño. Si lo vuelven a nombrar, cuentan otros 30.
- Vista **«Te nombraron»** en la lista, con su número, hasta que abre el chat. Una nota vieja que se edita no vuelve a avisar.
- Tabla **`conversation_mentions`** (`cmt_`: chat, nota, a quién, quién, `seen_at`). `InboxQuery::visible`, `InboxAlerts::canSee`, `CallRinging` y la búsqueda usan **la misma** regla
  (`Support\ChatAccess`), sin consulta por fila. Quien sale del equipo pierde el acceso.

## 4. Cerrar con un resultado

- **Al cerrar** se pregunta «¿Cómo terminó?», con los resultados a un toque y uno marcado: el que la app propone. Con el teclado, `E` y `Enter`. «Cerrar sin resultado» siempre está,
  salvo que el dueño lo vuelva obligatorio. Quien administra tiene ahí mismo «No preguntar más».
- **De fábrica:** Vendido, Cotizado, Resuelto, Muy caro, No lo tenemos y No respondió. Hasta ocho, con su nombre, su orden y su color de la paleta, en Conversaciones → Ajustes → «Al cerrar un
  chat»: *Preguntar cómo terminó* (de fábrica), *Cerrar sin preguntar* u *Obligatorio*. Uno que ya se usó se archiva, no se borra: sus cifras quedan.
- **La propuesta sale primero de los datos:** pagó un pedido o un enlace desde este chat → Vendido; se le mandó una cotización, un carrito o un enlace sin pagar → Cotizado; lo último es
  nuestro y lleva un día sin responder → No respondió. Si nada de eso aplica y la IA está disponible, la IA lee el chat y propone uno de la lista (función `close_outcome`, económica; se pide al
  abrir el menú y no hace esperar: la lista ya se puede usar). Nunca inventa uno que no esté en la lista.
- **Cuando cierra la IA o el cierre por inactividad**, también queda: la IA elige de la lista y la inactividad pone «No respondió».
- **«Vendido» no suma ventas.** Las ventas salen de los pedidos y los cobros; el resultado es lo que dice la persona, y la pantalla lo aclara.
- **Para qué sirve:** en Métricas, «Cómo terminaron los chats» (cuántos y qué parte, por persona, canal y periodo, y en la descarga); el filtro en la lista; la condición de grupos «Cómo
  terminó su último chat» (los de «Muy caro» para una oferta); y la historia del chat: «Laura lo cerró: Cotizado».
- `conversations.outcome`, `outcome_at`, `outcome_by`; el evento `status` lleva `outcome`. `UpdateConversation::status` sigue siendo la única puerta. «Deshacer» devuelve los dos.

## 5. «Ahora»

- Pestaña nueva en Conversaciones para quien ve todos los chats, si atienden dos personas o más.
- **Arriba, solo lo que alguien tiene que hacer**, con el botón que lo hace: como mucho cuatro líneas y un solo botón principal, con lo del cliente primero. Que haya clientes esperando es lo normal y no
  enciende nada. Piden actuar: los que llevan mucho («5 clientes llevan más de 15 minutos esperando. El primero lleva 42 min», «Verlos»); los que nadie tiene, si alguno lleva mucho o no hay nadie
  disponible («Repartir ahora» o «Ponerme disponible»); la IA prendida que no puede responder, con el porqué y dónde se arregla; y los chats de alguien que no está, si sus clientes llevan mucho y hay a
  quién pasárselos, o de quien ya no atiende. Si no hay nada, lo dice en verde: «Todo en orden».
- **«Llevan mucho» es el tiempo máximo de respuesta del negocio** si lo tiene prendido, o 15 minutos: dos números distintos para lo mismo confunden.
- **Cada cifra se toca y abre esos mismos chats**, con lo que los recorta a la vista encima de la lista y una X para quitarlo, también en el celular: «Chats de Laura», «Esperan hace más de 15 minutos»,
  «En la cola de Ventas». No están en «Filtros»: vienen de aquí. Elegir otra vista o estado los quita, y «Atrás» vuelve a «Ahora».
- **Quién espera:** cuántos, desde cuándo el que más, y los diez que más llevan, con quién los tiene. **La regla es `WaitingChats`**: la cifra nunca difiere de la lista. Desde cuándo espera cada uno
  también es una sola regla (`WaitingChats::sinceSql`): los que la IA pasó a una persona y siguió contestando no tenían reloj y quedaban al final de «Quién lleva más esperando»; ahora van en su lugar, y la fila de cada chat dice el mismo tiempo que «Ahora».
- **Quién atiende:** cada persona con su estado, sus chats abiertos y el tope («7 de 10», «Lleno»), cuántos le esperan y desde cuándo. Al tocarla: «Ver sus chats», «Pasar sus chats a otra persona»
  y «Cambiar su estado» (quien administra la bandeja, para quien dejó la app en «Disponible» y se fue). Quien ya no atiende sale mientras le queden chats: nadie más los está mirando. Van por estado y
  por nombre, no por cuántos chats tienen: se actualiza sola, y una fila que salta bajo el dedo hace tocar a quien no es. Con más de ocho, quienes no están y no tienen chats quedan detrás de «Ver 6
  personas más».
- **La IA:** cuántos chats atiende sola ahora, y si está apagada, solo sugiere, no puede responder (sin saldo, sin conexión) o a esta hora le toca al equipo, se dice con su enlace. **Los equipos:**
  cuántos esperan en la cola de cada uno, con «Repartir ahora» (con las reglas de siempre, y también si el reparto automático está apagado: lo pidió una persona).
- **Pasar los chats de alguien:** los abiertos o solo los que esperan, a una persona (aunque pase de su tope: se dice con cuántos queda) o entre quienes están disponibles y tienen cupo. Los que dejó en
  espera siguen a su nombre. La primera tanda (50) sale en la misma petición, así lo de todos los días se ve al instante; las demás, en la cola. Cada tanda se hace completa o no se hace. A quien los
  recibe y a quien los tenía les llega un solo aviso. **Deshacer** dura 10 minutos y lo ven todos los que ven «Ahora»: vuelven los que nadie ha tocado, y se dice cuántos fueron. El resultado también
  sale como aviso con «Deshacer», por si quien lo hizo ya cambió de pantalla. «Repartir» viene elegido si alguien tiene cupo; si no, hay que elegir a quién: nunca se pasan sin querer.
- Se actualiza sola (los avisos en vivo de la bandeja, y cada 30 segundos con la pestaña a la vista; oculta no pide nada). Como el hub recuerda los números 5 segundos, cada aviso en vivo los pide
  enseguida y otra vez al pasar ese rato. Los tiempos se cuentan con el reloj del hub, no con el del aparato.
- **«Avísame»:** cada quien puede pedir un aviso cuando haya *tantos* clientes esperando más de *tantos* minutos (5 y 15), en el horario de atención y como mucho uno por hora. Apagado
  de fábrica.
- `GET inbox/now` (`Queries\InboxNow`: consultas agrupadas, sin una por persona; el resultado se recuerda 5 segundos), `POST inbox/now/people/{usr}/hand-over {to?, only?: waiting}`,
  `POST inbox/now/share {team?}`, `POST inbox/now/transfers/{itr}/undo` (`Actions\TransferChats`, tabla `inbox_transfers`), `PUT inbox/now/watch {on, chats, minutes}` (tabla `inbox_queue_watches`), y los
  filtros `assignee`, `waited` y `ai_alone` en la lista de chats. `igr:inbox:queue-watch` cada 5 minutos solo mira los negocios donde alguien pidió el aviso.

## 6. Estados con motivo y hora de regreso

- El interruptor «Disponible» pasa a un menú: **Disponible · En pausa · Almuerzo · En reunión · No disponible**. Los tres del medio piden hasta cuándo: 15 o 30 minutos, 1 hora o una hora
  propia; con un toque basta (el almuerzo propone una hora). En México el almuerzo es la «Comida». Si atiende una sola persona, sigue el interruptor de siempre.
- **Fuera de «Disponible»** no le llegan chats nuevos ni le suenan llamadas. Los suyos siguen a su nombre. El equipo ve por qué y hasta cuándo al asignarle uno: «Laura · Almuerzo, vuelve a las 2:00».
  Nada automático le pasa uno, tampoco una regla, una automatización o la calificación de leads que la nombran: decide la regla que sigue o el reparto, porque el cliente espera ahora (el lead sí queda a
  su nombre). Una persona del equipo sí puede asignárselo.
- **A la hora de volver** la app pregunta: «¿Ya volviste?» (Sí, disponible · 15 minutos más), en una franja arriba de cualquier pantalla que no tapa nada, y le llega al celular con los mismos dos
  botones. No se pone disponible sola: llegarían chats a quien sigue en la reunión. La hora se mide con el reloj del hub: un celular con la hora corrida no pregunta antes de tiempo.
- **Vale para todos sus aparatos.** El estado se guarda en el hub: una pausa en el computador también apaga el celular que quedó abierto. El latido de un aparato nunca lo cambia, y un botón viejo no pisa
  un cambio más nuevo (cada estado tiene su versión). Quien administra puede cambiar el de otra persona; se le avisa, y si ella lo cambió primero gana ella. Sin conexión el cambio no se queda
  esperando para salir solo más tarde: se dice que no se pudo y se vuelve a ver lo que tiene el hub.
- **Ausente si deja de responder** (apagado de fábrica, junto al tiempo máximo de respuesta): si 3 chats seguidos de una persona pasan el tiempo máximo sin que escriba en ninguno, queda «Ausente» y
  deja de recibir. Se le avisa a ella y a quienes administran. Vuelve con un toque. Además tiene que llevar ese mismo tiempo sin hacer nada en la bandeja: quien atiende bien a un cliente mientras se le
  acumulan otros tres está trabajando. No cuentan los chats que le pasaron ya tarde ni el tiempo antes de volver a «Disponible».
- **No se guarda cuánto dura cada pausa** ni hay un informe de eso: el estado se reemplaza. Lo único que se mide es lo de siempre, las horas conectadas.
- Tabla **`inbox_statuses`** (una fila por persona y negocio: `status`, `back_at`, `set_by`, `since`). `InboxPresence` la mira antes de dar a alguien por disponible; el latido la devuelve y cada
  aparato se pone al día.

## 7. Calidad por asesor

- La IA ya califica los chats del equipo (0.18.0). Ahora cada nota queda a nombre de **quien más escribió** en ese tramo (`ai_conversation_scores.user_id`); si lo atendió solo la IA, a nombre de nadie.
- **Conversaciones → Métricas → Calidad:** una tarjeta por persona, **en orden alfabético y sin puestos**: su promedio (desde 5 chats calificados), qué le sale bien y en qué ayudarle (los temas
  con notas bajas), y sus chats con **la frase que explica la nota** y «Ver en el chat».
- **Comentario para esa persona** en cada chat: le llega un aviso, lo lee en el chat y puede contestar en una línea. Lo ven quien lo escribió, esa persona y quienes administran.
- **La IA se puede equivocar:** «Esta nota no cuenta» la saca de los promedios (con quién la quitó), y la persona puede pedir que la revisen. La pantalla lo dice: «Sirve para ayudar, no para comparar».
- **Cada quien ve lo suyo** solo si el dueño lo prende («Que cada persona vea su calidad», apagado). Un comentario siempre le llega.
- La frase es un mensaje real del chat que la IA señala por su número (nunca la escribe), sin datos personales. `evidence_message_id`, `comment` (cifrado), `commented_by`, `reply` (cifrado), `excluded_by`.
  Las notas viejas se completan por tandas (`igr:quality:people`, cada noche hasta terminar).

### 7.1 Calidad: cómo quedó

- **De quién es la nota:** de la persona que más escribió en ese tramo del chat y, si empatan, de la que escribió de último. **No es de nadie** si solo contestaron la IA o un mensaje automático, y tampoco si el chat salió mal (3 o menos) por un mensaje que no escribió una persona: sería injusto
  cargarle la nota a quien llegó a arreglar lo que contestó mal la IA.
- **Las notas de antes se completan sin gastar IA:** de quién son sale de quién escribió cada mensaje, y la frase es el mensaje donde el chat se torció, si la IA ya lo había señalado. Las demás quedan sin frase. Corre de noche y también al abrir «Calidad», para no esperar un día.
- **Desde 5 chats distintos** en el periodo se dice el promedio, qué le sale bien y en qué ayudarle. Con menos, la tarjeta dice cuántos lleva y deja ver sus chats. «Le sale bien» son temas con dos chats o más, sin notas bajas y con 4 o más; «En qué ayudarle», los que tienen alguna nota baja o
  un promedio menor a 3,5. Hasta tres de cada lado.
- **Quién ve la nota cambió, a propósito:** antes, cualquiera que abría un chat veía cómo lo había atendido otra persona. Ahora la ve quien administra la bandeja y, si el dueño lo prende, la persona de la que habla. En el chat, los demás ven de qué fue (el tema), sin la nota. La de lo que atendió solo la IA la sigue
  viendo quien puede abrir el chat.
- **El ajuste lo cambia quien es dueño.** Quien administra lo ve y sabe quién lo cambia; si el negocio no tiene dueño, lo decide quien administra.
- **Un comentario por chat.** Lo corrige quien lo escribió mientras no se lo contesten, y lo puede quitar cualquiera que administre. No se le puede dejar a alguien que ya salió del equipo ni a uno mismo. Queda en la campana de la persona aunque tenga apagados los avisos de Conversaciones: se lo
  escribieron a ella.
- **«Esta nota no cuenta» se puede devolver.** No borra la nota ni pide otra, y las ventas y los temas del chat siguen contando: son hechos, no opiniones. Queda en Actividad.
- **Pedir que la revisen** se puede una vez por nota, con una línea opcional de por qué. A quienes administran les llega un aviso y les queda arriba en «Calidad»; a quien la pidió se le dice en qué quedó.
- **Si ya no puede abrir el chat** (se lo pasaron a alguien), el aviso la lleva a «Calidad»: lee el comentario y lo contesta ahí, sin la frase del cliente.
- **Gente de la agencia:** quien entra a un cliente desde el panel de la agencia y no está en el equipo de ese negocio ve «Calidad» si administra, pero no tiene tarjeta propia.
- **En la pantalla:** Métricas tiene dos vistas con el mismo periodo: «Resumen» (lo de siempre) y «Calidad». La vista, la persona, el filtro y el periodo van en la dirección: «Atrás» funciona y, al volver de un chat, se sigue en la misma fila.
- **El promedio va sin color y sin destacarse:** no es un semáforo ni un puesto. El color queda para la nota de cada chat.
- **Cada chat** trae la frase, el motivo, el comentario y lo que se puede hacer. «Ver en el chat» lleva a ese mensaje y lo marca un momento. «Esta nota no cuenta» está a la vista y se puede deshacer.
- **En el chat,** la nota va al lado del nombre (en el celular, con la relación y las etiquetas) y al tocarla se abre lo mismo. El comentario sin contestar espera arriba de los mensajes, con «Contestar» y «Entendido».
- **Quien no administra** ve «Calidad» si el dueño lo prendió o si le dejaron un comentario, y ahí ve primero lo que falta por contestar.
- **Datos y código:** columnas nuevas en `ai_conversation_scores`; `Inbox\Quality` (`ScorePeople`: de quién es; `ScoreSight`: quién la ve; `ScoreCards`: cómo se muestra; `TeamQuality`: las tarjetas; `ScoreFeedback`: comentarios, no cuenta y revisiones; `QualityRules`: el ajuste). `GET inbox/quality` y lo que
  cuelga de ahí. En el panel, `features/inbox/quality/`: `MetricsViews` (las dos vistas), `QualityTab`, `PersonCard`, `ScoreItem` (una nota, igual en la lista y sobre el chat) y `QualityInChat`.

## 8. Tres detalles del chat

- **Buscar en este chat** (lupa en «Más» y Ctrl/⌘ F con el chat a la vista; la segunda vez abre la del navegador): mensajes, notas, nombres de archivos y lo que se entendió de audios y fotos, sin importar tildes ni mayúsculas. Salta al mensaje y resalta la
  palabra, con «3 de 12» y las flechas. El hub lee ese chat (está cifrado) por tandas, hasta 5.000 mensajes; más atrás, lo dice. Cómo quedó, en §8.3.
- **Deshacer un envío:** durante 5 segundos el mensaje dice «Enviando… Deshacer»; al deshacer, el texto y el archivo vuelven al editor. **Lo guarda el hub**, no el navegador: la pantalla lo suelta a los 5
  segundos y, si se cerró la pestaña o se fue la señal, lo suelta el hub unos segundos después. Nunca se pierde ni sale dos veces. Los mensajes conservan su orden, la IA no contesta en ese rato y el tiempo de respuesta cuenta desde el clic. En «Preferencias»: no esperar, 5 o 10 segundos. No aplica a plantillas, cobros, cupones ni
  llamadas. `Ctrl/⌘ Z` lo deshace con el editor vacío. Cómo quedó, en §8.1.
- **Borrar una foto o un archivo del cliente** (cédula, tarjeta): «Borrar este archivo» pide el motivo, lo quita del disco y de donde la IA lo leyó, y deja en el chat «Laura borró una foto: documento de identidad» y en Actividad
  quién y cuándo. No se recupera, y dice que en el celular del cliente y en WhatsApp sigue. Un comprobante de un pago por revisar no se borra hasta resolver el pago. Puede hacerlo quien ve
  el chat; si no administra, a quienes administran les llega un aviso. Cómo quedó, en §8.2.

### 8.1 Deshacer un envío: cómo quedó

- **La regla:** el chat queda como si el mensaje hubiera salido al hacer clic. Lo único distinto es la hora en que lo recibe el proveedor. Su lugar en el chat, el tiempo de respuesta, quién lo atendió y lo que el cliente alcanzó a escribir después
  (sigue sin leer y esperando) se cuentan desde el clic.
- **Todo lo que hay en la caja sale y se deshace junto:** el texto, los archivos, la nota de voz, la ubicación de una respuesta rápida y también la sugerencia de la IA cuando se envía. Primero quedan listos los archivos; si uno no sube, no sale nada y todo sigue
  en la caja.
- **Al deshacer, vuelve antes de lo que ya se esté escribiendo**, sin pisarlo, y los archivos no se suben otra vez. Solo vuelve cuando el hub confirma que no salió («Deshaciendo…» mientras tanto). Si había una nota interna a medias, no se mezcla: el mensaje queda en el
  chat como «No salió: lo deshiciste», con «Reintentar», «Editar» y «Quitar».
- **Otra cosa que haga una persona en ese chat lo hace salir antes**, para que quede en su orden: mandar una plantilla o un cobro, reintentar otro mensaje, cerrar el chat, marcarlo como no leído o cambiar quién lo atiende (la IA o una persona). Lo que hace la IA o el sistema espera.
- **Si no puede salir** (se cerró la ventana de 24 horas, bloquearon a la persona), queda en el chat con el motivo. Si ya nadie lo estaba viendo, le llega un aviso a quien lo escribió.
- **El equipo no ve lo que está por salir.** Solo lo ve quien lo escribió, también si abre el chat en otro aparato.
- **Dónde no aplica, y por qué:** las plantillas, los cobros, los cupones, los productos, las llamadas y «Aprobar» una respuesta de la IA tienen su propia ventana para revisar antes de enviar. Lo programado ya se puede cancelar. Lo que se manda desde «Hoy», una lista de
  personas o la ficha sale de una vez, como antes: no hay un chat a la vista donde deshacerlo.
- **Datos y código:** tabla `inbox_held_sends`, `Actions\HeldSends` (guardar, soltar, deshacer), `Jobs\ReleaseHeldSend` y `igr:inbox:held` cada minuto por si se perdió la cola. Soltar y deshacer toman la fila con un `UPDATE` condicionado: gana uno. En el panel, `held.ts`,
  `heldSends.ts` y `composerBack.ts`.

### 8.2 Borrar un archivo del cliente: cómo quedó

- **Dónde está:** «Borrar este archivo» en el menú del mensaje y «Borrar esta foto» en la foto ampliada. Sirve para fotos, notas de voz, videos, documentos, stickers y lo que se comparte por Instagram o Messenger; también para uno que nunca se pudo bajar. Solo lo que mandó
  el cliente: lo del negocio no se borra por aquí.
- **La ventana pregunta por qué** (documento de identidad, tarjeta o datos del banco, foto privada, llegó por error, otro motivo) y dice lo que no hace: no se recupera, y en el celular del cliente y en su WhatsApp sigue. Lo que escribió junto a la foto se queda, salvo que se marque
  «Borrar también lo que escribió»; viene marcado si ahí hay un número largo, que casi siempre es el mismo del documento.
- **Se va de todas partes o no cambia nada:** el archivo del disco (no hay miniaturas ni otra copia; si otro mensaje usa el mismo, ese se queda), la transcripción, lo que «La IA ve» y lo que la IA copió de ahí a la memoria del cliente, los campos y la ficha que llenó sola, sus turnos,
  las correcciones y pruebas hechas con ese chat, el resumen, las notas y los avisos automáticos. Si el disco falla, se deshace y lo dice.
- **Se tacha, no se arrasa:** donde el resto del texto sirve, solo se cambia por `•••` lo que venía del archivo. Lo que el cliente escribió aparte o el negocio había dicho antes no se toca. Lo que ya se le mandó al cliente y las notas de una persona se quedan: no son una copia del archivo.
- **Una respuesta de la IA por aprobar que lo cita se descarta** y el chat queda con quien borró el archivo, para que responda.
- **Un comprobante:** si coincide con un pago por revisar (un pedido, un enlace de pago, una cita o un paquete), no se borra hasta resolverlo, y la ventana dice cuál es. Si el monto no coincide con nada de lo que debe, pide marcar «Ya revisé este pago»: bloquearlo para siempre dejaría ahí un documento
  que alguien quiere quitar.
- **Nadie lo baja después:** el enlace responde que ya no existe, y las fotos del cliente ya no se guardan un día en el navegador (se pregunta cada vez, sin volver a bajarlas si no cambiaron). Quien tenía el chat abierto deja de verlo, también si el mensaje es viejo.
- **La constancia** queda en el mismo mensaje («Laura borró una foto: documento de identidad»), en la lista, al citarlo y en la API (`type: erased`). La nota de «Otro motivo» solo se ve en el chat: ni en Actividad ni en el aviso, por si alguien escribe ahí el dato.
- **Datos y código:** sin tabla nueva: `messages.payload.erased`. `Inbox\Erase\EraseClientFile` (la acción), `FileTraces` (dónde buscar), `FileWords` (qué tachar), `ReceiptInReview` (los pagos). En el panel, `EraseFile.tsx` y `erase.ts`.

### 8.3 Buscar en este chat: cómo quedó

- **Dónde está:** «Buscar en este chat» en «Más», en ⌘K y con Ctrl/⌘ F, también mientras se escribe. Abre una barra arriba de los mensajes; Esc la cierra y el cursor vuelve a donde estaba. **Con la barra abierta, Ctrl/⌘ F es la del navegador**, para quien busca en toda la página (la hoja de atajos
  lo dice). En Mac es solo ⌘F: Ctrl+F ahí mueve el cursor.
- **Qué encuentra:** lo que se escribió, las notas del equipo, el nombre de los archivos, la transcripción de los audios, lo que «La IA ve» en una foto o un PDF, el banco, la referencia y el monto de un comprobante, las ubicaciones, los contactos y los artículos de un pedido del catálogo. Con varias
  palabras tienen que estar todas, en cualquier orden. Los números se encuentran como se escriban: «45000» y «$ 45.000», «3001234567» y «300 123 4567». Una palabra de una o dos letras cuenta solo al comienzo de otra: «la» no sale en «hola».
- **Va del más nuevo al más viejo**, que casi siempre es lo que se busca. Enter o la flecha de arriba van hacia atrás; Mayús + Enter o la de abajo, hacia adelante. En la última, sigue buscando más atrás. Si lo encontrado está en algo que no se ve (una transcripción plegada, el nombre de una foto), se muestra.
- **Un mensaje de hace meses, de un salto:** se trae ese tramo y no los miles que hay en medio. Desde ahí se sigue con «Ver mensajes anteriores» o «Ver mensajes más nuevos» y, con el botón de siempre, se vuelve a lo último. Si alguien escribe mientras tanto, la pantalla no se mueve y el botón dice cuántos
  hay. Tocar una cita usa el mismo salto: antes cargaba páginas hasta encontrarla.
- **No se demora:** cada búsqueda lee hasta 5.000 mensajes o 3 segundos, lo que pase primero; en un chat de 6.400 tarda cerca de medio segundo. Si queda algo más viejo, dice hasta qué fecha buscó y ofrece «Buscar más atrás».
- **No deja rastro:** lo que se busca va en el cuerpo de la petición y no en la dirección, así que no queda en los registros del servidor; el hub responde solo cuáles mensajes son, y ni el hub ni el navegador lo guardan. Busca quien puede ver ese chat.
- **Datos y código:** sin tabla ni índice nuevos. `Inbox\Search\ChatSearch` (lee por tandas), `SearchTerm` (qué coincide; `search/fold.ts` resalta con la misma regla y los dos comparten los ejemplos de prueba) y `ChatStretch` (el tramo). `POST …/search` y `GET …/stretch` en `ChatSearchController`. En el
  panel, `search/` y `chatHistory.ts`.

## 9. Lo que no entra

Buscar en todos los chats a la vez (están cifrados: necesita su propio diseño), tablas de posiciones, medir las pausas y mover solo la etapa del embudo según el resultado.

## 10. Quién construye qué

| Parte | Qué | Migraciones | Textos | Lo que toca de los demás |
|---|---|---|---|---|
| **A** | §2 completo | `2027_11_19_8801xx` | `inbox-bulk.json` | `ConversationListPane` (elegir), `QuickReplies`, `Composer` (línea «Al enviar») |
| **B** | §3 y §4 | `2027_11_19_8802xx` | `inbox-team.json` | `InboxQuery::visible`, `UpdateConversation::status`, `Composer` (notas), `StatusMenu`, `MetricsTab` (un bloque) |
| **C** | §5 y §6 | `2027_11_19_8803xx` | `inbox-now.json` | `InboxPage` (pestaña y menú de estado), `InboxPresence`, `InboxQuery::list` (filtro `assignee`) |
| **D** | §7 y §8 | `2027_11_19_8804xx` | `inbox-quality.json` | `MetricsTab` (una pestaña), `ChatMessages`, `Bubble`, `sending.ts`, `SendInboxMessage` |

Cada parte pone sus endpoints en un controlador propio y sus rutas en un bloque aparte de `routes/api/inbox.php`. «Cerrar con un resultado» dentro de una respuesta rápida (A con B) y «Pasar sus chats» con la barra de A
(C con A) se terminan al unir las ramas.
