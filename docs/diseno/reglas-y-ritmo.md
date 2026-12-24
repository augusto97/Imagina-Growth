# Reglas que esperan y campañas al ritmo del equipo (0.93.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.93.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.93.0 |
|---|---|---|
| **Lo que no pasó** | Una automatización arranca cuando algo pasa | También cuando **no** pasa: nadie respondió en 30 minutos, el enlace sigue sin pagarse, la suscripción se renueva en 5 días |
| **«Si el cliente dice…»** | Hay que adivinar las palabras: «devolver», «reembolso», «mi plata» | Se escribe la idea en una frase: «pide que le devuelvan el dinero» |
| **Algo se dañó** | Se descubre cuando ya reclamaron treinta | Un aviso en minutos: «12 personas escriben porque el cupón no funciona», y lo que se le dice a todos |
| **Una campaña que ahoga al equipo** | Salen 1.200 mensajes y llegan 200 respuestas juntas | Sale por tandas y espera si hay muchos chats sin responder |
| **El cupón** | Lo recibe también quien iba a comprar igual | Solo quien lo necesita; a los demás, el mensaje sin descuento |
| **Lo que cobra Meta** | Se ve cuánto va | También qué hacer para que sea menos, con las cifras propias |

**Reglas de todas:** todo es del constructor de automatizaciones que ya existe, sin otro lugar que aprender. Nada se prende solo al actualizar. Lo que cuesta (una frase que lee la IA) dice cuánto antes de prenderlo.

## 2. Momentos que esperan

### 2.1 Cuáles

En «Cuándo empieza», un grupo nuevo, **«Cuando algo no pasa»**. Cada uno con su tiempo y, si aplica, «contar solo en tu horario»:

| Momento | Para qué |
|---|---|
| Nadie de tu equipo le ha respondido en… | Pasarlo a otro equipo, avisarle a quien coordina |
| El cliente no ha vuelto a escribir en… | Un último mensaje, etiquetar, cerrar |
| Un chat lleva pendiente… | Recordarlo o cerrarlo |
| Un lead lleva en una etapa… | Una tarea, un mensaje, otra etapa |
| Un enlace de pago lleva sin pagarse… | Recordarlo, ofrecer otro medio |
| Una cita sigue sin confirmar y falta… | Pedir la confirmación, llamar |
| Un pedido pagado lleva sin salir… | Avisarle al equipo antes de que el cliente pregunte |
| Una cotización lleva sin respuesta… (0.92.0) | Preguntar si tiene dudas |
| A un caso le falta para vencerse… (0.91.0) | Avisar a otra persona |
| Una suscripción se renueva en… | Avisarle al cliente antes de cobrarle. En México la ley pide decirlo por lo menos cinco días antes (`docs/cumplimiento.md`): viene lista en la biblioteca |

### 2.2 Cómo se portan

- **Vuelven a mirar antes de actuar.** Si mientras tanto alguien respondió, pagó o confirmó, la automatización termina ahí y lo dice: «Ya no hacía falta». Se revisa al entrar, antes de cada paso que venga después de una espera, antes de armar cada mensaje y otra vez cuando sale de la cola. Lo que hace la propia automatización (pasar el chat, contestarlo, cerrarlo) no la corta.
- **Una vez por cada vez que pasa.** Si el cliente vuelve a escribir y otra vez nadie le responde, cuenta de nuevo; la misma espera, no.
- **Lo viejo no se toca.** Al prenderla entra lo que **cumpla su tiempo** desde ese momento: un chat que ya llevaba 20 minutos entra en 10, y uno que llevaba dos días no entra. Antes de prenderla dice «43 ya están así» y deja elegir si también a esos, viéndolos. Una que espera a Meta y se activa sola después nunca los mete.
- **Dos reglas no se pelean:** un chat cambia de manos por reglas como mucho tres veces al día. A la tercera se queda donde está y le avisa a quien administra.
- **Nada repetido con lo que ya hay:** si está prendido «Cerrar los chats quietos», el tiempo máximo de respuesta o el seguimiento del agente, la pantalla lo muestra al elegir ese momento, con su enlace.

### 2.3 Lo que faltaba poder hacer

En las acciones de un recorrido se suman las del chat: **cerrarlo** (con su resultado, 0.88.0), **dejarlo pendiente** hasta un día, **etiquetarlo**, **dejar una nota** y **prender o pausar la IA** en ese chat. Pasarlo a una persona o a un equipo ya se puede.

## 3. «Si el cliente dice…»

- **En «Cuándo empieza», en una condición y en las reglas de reparto** se escribe la idea: «pregunta por ventas al por mayor», «está molesto por una demora». La IA lee el mensaje y contesta sí o no, con la frase en la que se apoya. Sin una frase del cliente que lo diga, es no.
- **«Pruébala con tus chats»** antes de prenderla: los mensajes de las últimas dos semanas en los que habría dicho que sí, con la frase marcada, y algunos en los que no. Se corrige la idea hasta que atine.
- **Cuesta poco y se dice cuánto:** todas las frases del negocio se preguntan juntas, una vez por mensaje, con el modelo económico. Los saludos y los «ok» no se preguntan. Hasta diez frases por negocio, y entra en el tope de IA de siempre.
- **Sin IA** (apagada o en su tope), la condición sigue por «no» y la automatización lo muestra.

## 4. Muchos escriben por lo mismo

- **La app se da cuenta sola** cuando varias personas distintas escriben por el mismo problema en una hora y eso no es normal para ese día y esa hora. No es que haya muchos chats: es que se parecen.
- **Llega un aviso** a quien administra y a quien está atendiendo: «12 personas escriben porque el cupón NAVIDAD no funciona. Empezó a las 10:40». Uno por problema, con el número al día, y otro cuando ya nadie escribe por eso.
- **Con tres botones:** **Ver los chats**, **Decirle al agente qué contestar** («Ya lo estamos arreglando, en una hora queda»), que vale hasta la hora que se elija y se borra solo, y **Responderles a todos** (la barra de varios chats de la 0.88.0).
- El mismo **aviso del momento** del agente se puede escribir a mano, sin que pase nada raro: «Hoy cerramos a las 3». Sale en su lista con cuánto le queda.
- Las cifras las cuenta el código; la IA solo le pone nombre a lo que tienen en común. Se busca con lo que ya se lee de cada mensaje: no hay otra llamada por chat.

## 5. Campañas al ritmo de tu equipo

- En **¿Cuándo sale?**, una opción más: **«Al ritmo de tu equipo»**. Propone el ritmo con cifras propias: cuántas personas suelen responder y cuántos chats atiende el equipo en una hora. «50 cada 10 minutos, de 8 a 6: terminas mañana a las 11». Se cambia con un control.
- **Se pausa sola** si hay más chats sin responder de los que se eligió y sigue cuando bajan. La página de la campaña lo dice siempre: «En pausa: 34 chats esperan respuesta. Sigue sola cuando queden 20». Se puede seguir de una vez.
- **La primera tanda es una prueba:** si muchos no llegan, se dan de baja o la reportan, se detiene, avisa y pregunta antes de seguir.
- El horario legal, el consentimiento, el límite de frecuencia y la prueba A/B siguen igual. Si se acaba el tiempo (la oferta vence), no sale el resto y se dice cuántos faltaron.
- También **por tandas fijas**, sin mirar los chats, para un correo o un aviso.

**Cómo quedó** (`docs/modulos.md` M10): esperar a que el equipo alcance no pone la campaña en pausa, solo deja de tomar gente; así se ve junto a cualquier otra pausa y resolver una no salta la otra. La hora de terminar es una sola cuenta del servidor, que también usa la revisión para no prometer a quienes no alcanzan. No hay página pública de una campaña: la cuenta va en «¿Cuándo?», la revisión, la página de la campaña y la lista. Las campañas salen por WhatsApp, correo o SMS; el aviso web solo existe en las automatizaciones, así que por ahora no lleva tandas.

## 6. El cupón, solo para quien lo necesita

- En una campaña con descuento, la revisión lo dice con cifras: **«640 de estas 1.200 personas compran sin descuento. Con el cupón solo para las otras 560 dejas de regalar hasta $4.800.000»**, y un botón: **Mandarles el mensaje sin cupón**.
- **Quién lo necesita** sale de sus compras: quien casi siempre usó cupón, quien nunca ha comprado y quien se está yendo. La regla está escrita en la pantalla y se puede cambiar.
- El mensaje sin cupón es una versión más, con su texto (o su plantilla) propuesto y para revisar. Si es una plantilla de WhatsApp nueva, espera a que Meta la apruebe, como cualquiera.
- **Se mide de verdad:** el informe compara lo que compró cada grupo, con el grupo de control. Si los que no recibieron cupón compraron menos, lo dice.
- Vale también para el paso «Dar un cupón» de una automatización.

**Cómo quedó** (`docs/modulos.md` M10 y M09): quien todavía no se sabe lleva el cupón, y «se está yendo» sale de lo que los clientes de ese negocio tardan en volver. La cifra es el descuento de esa campaña sobre lo que esas personas suelen pagar; con pocos datos no se dice, y si casi nadie compra sin descuento la tarjeta no sale. Los del mensaje sin cupón no entran en la prueba A/B, para que un grupo no le quite gente al otro. Si Meta demora o rechaza la plantilla sin cupón, los del cupón salen y a los demás se les espera 3 días con el motivo a la vista. En una automatización se decide cuando la persona llega al paso; los textos de Meta no se recortan, así que ahí se pide conectar otro mensaje antes de publicar. El cupón de una campaña lo crea la tienda conectada: un negocio de servicios sin tienda todavía no tiene cupones de campaña, y por eso ahí no aparece.

## 7. Gastar menos en mensajes

En **Consumo**, «Cómo pagar menos», con lo que pasó en el propio negocio, lo que se ahorraría al mes y un botón que lo hace. Solo aparece lo que de verdad aplica:

- **Con el chat abierto, el mismo texto sale como mensaje del chat** y no como plantilla: cuesta menos y llega igual. Una opción en el paso de WhatsApp de una automatización, con las mismas reglas de consentimiento y de horario.
- **Respuestas en varios mensajes:** cada uno cuenta. Si el equipo o el agente contestan en tres lo que cabe en uno, muestra cuánto suma.
- **Quien lee el correo y recibe lo mismo por WhatsApp:** cuántas personas son y cuánto cuestan.
- **Gente que nunca lee las campañas:** cuántas son y cuánto cuestan, con el grupo listo para dejarla por fuera de la próxima. No borra a nadie ni cambia nada por su cuenta.
- Las tarifas son las de Meta (`wa_rates`) y cada consejo muestra de dónde sale su cifra.

## 8. Lo que no entra

- **Un motor de reglas aparte** o reglas con código. Todo es una automatización que se lee de arriba abajo.
- **Reglas que borran** personas, chats o consentimientos.
- **Volver a mandarle a quien no abrió** y **limpiar solos los contactos inactivos**: el dueño no los ha pedido.
- **Ajustar el ritmo con IA.** Es una cuenta y se puede explicar.

## 9. Datos

| Tabla | Para qué |
|---|---|
| `flow_watches` | Qué momento espera cada automatización prendida, desde cuándo cuenta y cuándo se vuelve a mirar |
| `flow_watch_hits` | Qué chat, lead, pago o cita ya entró por esa espera, para que no entre dos veces. Se limpia sola |
| `message_conditions` | Las frases de «Si el cliente dice…» con sus aciertos |
| `chat_incidents` (`inc_`) | Un problema que escriben varios: nombre, desde cuándo, cuántas personas, cómo terminó |
| `agent_moments` (`amo_`) | Los avisos del momento del agente: el texto y hasta cuándo valen |

- `campaigns` suma `pace` (tamaño, cada cuánto, en qué horario y con cuántos chats se pausa) y quién recibe cupón; `flow_runs`, la espera con la que entró.
- La revisión corre cada minuto **por negocio con momentos prendidos**, con una consulta con índice por momento. Se mide con 100.000 chats antes de publicar.
- Las frases son del negocio y se borran con él. Los problemas no guardan mensajes: solo qué chats fueron.

## 10. Quién construye qué

El contrato común ya está en la rama, en `app/Domain/Flows/Watches`:

- **`WatchedMoment`**: un momento que espera. Dice a quién mira (`subject`), si lleva ese tiempo o falta ese tiempo (`direction`), entre cuánto y cuánto (`span`), si se puede contar solo el horario, si este negocio lo puede usar (`available`), lo que se puede elegir (`settings`), los datos que trae (`data`, `props`, `like`), sus palabras (`words`) y **la consulta que dice quién espera y desde cuándo** (`waiting`). Se registra con la etiqueta `igr.flows.watched_moment` desde el módulo al que pertenece.
- **`WatchList`** (qué entra), **`ReviewWatches`** (la revisión de cada minuto, `igr:flows:watch`) y **`WatchedRun`** (si todavía hace falta). Ninguno sabe de chats ni de citas.
- **`Support\RunOver`**: la única puerta para saber si un recorrido o un mensaje en cola ya no debe salir (`order_closed`, `not_needed`). **`Support\RunChat`**: el chat en el que actúa un recorrido.
- Hechos los dos primeros, uno de cada sentido: `Inbox\Watches\ChatUnanswered` y `Bookings\Watches\AppointmentUnconfirmed`, con sus pruebas y la pantalla mínima para elegirlos (`builder/WatchFields.tsx`, textos `flows.watch.*`).

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | Los demás momentos, las acciones del chat, la pantalla del constructor y la biblioteca (§2) | `9301xx` | `flows-waiting.json` |
| **B** | «Si el cliente dice…», muchos escriben por lo mismo y los avisos del momento (§3 y §4) | `9302xx` | `flows-says.json` |
| **C** | El ritmo de las campañas, el cupón para quien lo necesita y gastar menos (§5 a §7) | `9303xx` | `campaigns-pace.json` |
