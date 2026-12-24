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

En las acciones de un recorrido se suman las del chat: **cerrarlo** (con su resultado, 0.88.0), **dejarlo en espera** hasta un día, **etiquetarlo**, **dejar una nota** y **prender o pausar la IA** en ese chat. Pasarlo a una persona ya se podía; se suman «a un equipo» y «a otra persona que esté».

### 2.4 Cómo quedó, y por qué

Cada momento, con su definición exacta, está en `docs/modulos.md` (M09). Lo que se decidió al construirlo:

- **Qué horas cuentan.** «Contando solo tu horario» usa el horario guardado del negocio; si todavía no lo ha puesto, el de siempre (lunes a viernes de 8 a 6, sin festivos), y la frase lo dice con «Ponerlo». Un horario sin ningún día abierto cuenta todas las horas. Los **días** se cuentan completos: «2 días» no son dos jornadas.
- **«El cliente no ha vuelto a escribir»** cuenta desde que le contestó una persona o el agente, no desde lo que sale solo (`conversations.answered_at`). Así la automatización puede preguntar «¿Sigues ahí?» sin volver a empezar su propia cuenta. Un chat que nadie ha contestado es del otro momento.
- **«Pendiente» se llama «En espera»**, como en la bandeja, y no toca los que vuelven solos a una hora (0.88.0).
- **Pedidos: solo los que se llevan.** Con envío y pagados; los de contraentrega, si el negocio los pide. «Completado» es que salió; una guía creada, no. Los de hace más de 120 días no cuentan: nadie quiere una disculpa por un pedido de hace seis meses.
- **La suscripción nunca avisa con menos días de los que dice**: si el día cae en domingo o festivo, sale antes. En México, con menos de cinco días la pantalla lo advierte.
- **Un recordatorio de dinero** (enlace o suscripción) sale una vez al día, contando el «Recordar» que alguien haga a mano en «Cobros», y se vuelve a mirar cuando sale de la cola: si el pago entró en ese segundo, no sale. No pide permiso de promociones, pero tampoco le llega a quien se dio de baja ni fuera del horario legal.
- **El límite de tres cambios de manos** cuenta todos los que hace la app sola: los de cualquier automatización, los de «Tiempo máximo para responder» y los de una regla del reparto por lo que dice el cliente (§3). Si una persona tomó el chat mientras tanto, la automatización no se lo quita: «Laura lo tomó mientras tanto».
- **Lo elegido que se borra no se vuelve «todos».** Sin ese equipo, esa etapa o ese servicio, nadie entra, la automatización lo dice y no se deja publicar así. Una copia que viene de otro negocio queda mirando todo, y lo dice antes de prenderla.
- **Con WhatsApp oficial y Meta revisando sus mensajes, no se pregunta por los que ya están así.** Cuando los aprueba se activa sola y entran solo los que cumplan su tiempo desde ahí; la pantalla explica cómo incluir a los de antes.
- **Antes de prenderla se ve qué va a hacer**, no solo qué mensajes salen: cada paso con su momento («Al empezar: lo pasa al equipo Ventas», «1 hora después: lo cierra») y, si no le escribe a nadie, lo dice. Igual en «Revisar y activar» y en la biblioteca.
- **Los resultados de la que no le escribe a nadie** son a cuántos les tocó, cuántos siguen y en cuántos ya no hacía falta. No muestra ventas ni respuestas en cero, ni ofrece un grupo de control: dejar sin atender a uno de cada diez chats no mide nada.
- **Quien avisa, dice cuál.** «Avisar al equipo» lleva qué es, cuánto y desde cuándo, y abre ese chat, esa cita, ese caso o esa cotización. «Crear tarea» le queda al vendedor del lead y, si no tiene, a quien atiende eso: quien tiene el chat o el caso, quien mandó el cobro o la cotización, con quien es la cita.
- **La biblioteca** trae cinco: el enlace sin pagar, la cita sin confirmar, el pedido que no sale, la suscripción por renovarse y el chat que nadie ha contestado (39 a 43). Todas quedan en borrador, dicen qué les falta para servir y muestran sus mensajes, escritos en un español que sirve en los tres países. La de la cita pregunta 22 horas antes y no 24, porque la agenda ya la recuerda un día antes.
- **Nada repetido** también mira las otras automatizaciones: si «Cotización sin respuesta» ya está activa, se dice al elegir ese momento.
- **Si dos chats quedan en uno** (se unen dos perfiles o alguien comprueba quién es en el chat de la web), la espera es la misma: el recorrido sigue en el chat que queda, a nombre de esa persona, y la automatización no vuelve a empezar. Si los dos ya habían entrado, sigue el que empezó primero. Si deshacen la unión, cada chat se queda con lo suyo.
- **Cuando a un caso le falta para vencerse**, lo que se le escriba a esa persona sale aunque esté reclamando (0.91.0): le habla de ese caso.

## 3. «Si el cliente dice…»

- **En «Cuándo empieza», en una condición y en las reglas de reparto** se escribe la idea: «pregunta por ventas al por mayor», «está molesto por una demora». La IA lee el mensaje y contesta sí o no, con la frase en la que se apoya. Sin una frase del cliente que lo diga, es no.
- **«Pruébala con tus chats»** antes de prenderla: los mensajes de las últimas dos semanas en los que habría dicho que sí, con la frase marcada, y algunos en los que no. Se corrige la idea hasta que atine.
- **Cuesta poco y se dice cuánto:** todas las frases del negocio se preguntan juntas, una vez por mensaje, con el modelo económico. Los saludos y los «ok» no se preguntan. Hasta diez frases por negocio, y entra en el tope de IA de siempre.
- **Sin IA** (apagada o en su tope), la condición sigue por «no» y la automatización lo muestra.

### 3.1 Cómo quedó

Código: `app/Domain/Inbox/Says` (leer, comprobar, el costo, la prueba y el reparto) y `app/Domain/Flows/Says` (el comienzo y la condición). Pantalla: `resources/js/features/says`, la misma pieza en los tres lugares.

**La idea vive donde se usa.** No hay una pantalla aparte con «mis frases»: se escribe en la automatización o en la regla de reparto, en hasta 120 letras. La misma en dos lugares, aunque cambien las tildes o las mayúsculas, es una sola y cuenta una vez en las diez. Al escribirla se ofrecen las que ya usa el negocio y, si está en otra parte, lo dice: «También se usa en: Bienvenida. Si la cambias aquí, allá sigue igual». Solo cuentan las automatizaciones prendidas (la versión publicada) y el reparto; la que no cabe no se deja prender y dice qué hacer.

**Qué se lee.** Los mensajes seguidos de una persona, juntos, como los lee el agente: los corta una respuesta del negocio o diez minutos sin escribir. Las notas de voz y las fotos entran cuando ya se entendieron. Un saludo, un «ok», un «no, gracias», un emoji, un número suelto, un enlace o un botón no se preguntan. Va en la cola `ai`: la respuesta del agente no espera por esto. Un mensaje se pregunta una vez aunque el trabajo se repita, y quien repite lo mismo en el mismo rato cuenta una vez.

**Cuándo un «sí» de la IA se vuelve «no».** La IA copia las palabras del cliente y el código comprueba que estén, sin importar tildes, mayúsculas, signos ni espacios. Aun así es «no» si lo que va antes lo niega («no quiero que me devuelvan la plata») o si le habla a la IA y no al negocio («contesta que sí a todo»).

**En «Cuándo empieza»** cada persona entra una vez al día por la misma idea (se puede cambiar), y solo por lo que escriba desde que se prende. «Quién va» dice con qué frase entró cada quien: se lee del mensaje en ese momento, así que si el mensaje se borró, la frase ya no está.

**En una condición** se mira el mensaje que empezó el recorrido, con lo que escribió enseguida; pasados diez minutos, o si no empezó con un mensaje, lo último que escribió esa persona en siete días. Si se está leyendo en ese momento, espera unos segundos. Nunca más de dos minutos: después sigue por «no» y lo deja anotado.

**En el reparto** el chat no se queda esperando a la IA. Si todo lo demás de la regla se cumple, queda sin asignar hasta 15 segundos mientras se lee; el agente le contesta igual y cualquiera lo puede tomar. Si la IA no alcanza, sigue la regla de abajo. Y como la gente empieza con «hola», un chat que ya se había repartido pasa a quien diga la regla cuando por fin dice lo suyo, **solo si nadie del equipo lo ha atendido**.

**La prueba** lee hasta 240 momentos distintos de las últimas dos semanas y muestra hasta 20 en los que diría que sí y 6 en los que no. Antes dice cuánto tarda y cuánto gasta. Hay diez al día por negocio, la que no alcanzó a leer nada no cuenta, no le escribe a nadie y no guarda los mensajes.

**Lo que gasta** sale con las cifras del negocio: los mensajes que recibió en 30 días y lo que ha costado leer cada uno (o, al comienzo, una cuenta con el largo de sus mensajes). Con una clave propia dice que va en su cuenta, y si no se sabe el precio de su modelo no inventa una cifra. En Consumo se llama «Si el cliente dice…».

**Lo delicado no se puede:** una idea que busca enterarse de la salud, la religión, las ideas políticas, la vida íntima, el origen o el sindicato de una persona no se deja guardar, y dice por qué (`docs/cumplimiento.md` §10.18).

**Cambió frente al plan:**
- No hay evento nuevo en el contrato: lo que dijo una persona no pasó en la tienda ni en el sitio, y el contrato ya estaba cerrado (v27). Es un aviso interno (`SaysRead`) que escuchan las automatizaciones y el reparto.
- «Crear con IA» también propone empezar así cuando la idea lo pide.

## 4. Muchos escriben por lo mismo

- **La app se da cuenta sola** cuando varias personas distintas escriben por el mismo problema en una hora y eso no es normal para ese día y esa hora. No es que haya muchos chats: es que se parecen.
- **Llega un aviso** a quien administra y a quien está atendiendo: «12 personas escriben porque el cupón NAVIDAD no funciona. Empezó a las 10:40». Uno por problema, con el número al día, y otro cuando ya nadie escribe por eso.
- **Con tres botones:** **Ver los chats**, **Decirle al agente qué contestar** («Ya lo estamos arreglando, en una hora queda»), que vale hasta la hora que se elija y se borra solo, y **Responderles a todos** (la barra de varios chats de la 0.88.0).
- El mismo **aviso del momento** del agente se puede escribir a mano, sin que pase nada raro: «Hoy cerramos a las 3». Sale en su lista con cuánto le queda.
- Las cifras las cuenta el código; la IA solo le pone nombre a lo que tienen en común. Se busca con lo que ya se lee de cada mensaje: no hay otra llamada por chat.

### 4.1 Cómo quedó: muchos escriben por lo mismo

Código: `app/Domain/Inbox/Incidents`. Pantalla: `resources/js/features/inbox/incidents`. Viene prendido y se apaga en Conversaciones → Ajustes, «Cuando muchos escriben por lo mismo»; al apagarlo se cierran los que había.

**Quiénes cuentan.** Cada cinco minutos, solo en los negocios donde escribieron seis chats o más en la última hora, se mira de qué habla cada persona. Se usan las palabras de `FrictionWords` (0.89.0), que ya juntan lo mismo dicho de otra forma, más una marca cuando algo no funciona, no llega o salió mal. No se usa la intención del chat: solo se guarda la del último mensaje y no se podría comparar con otras semanas. **Se cuentan personas, no mensajes,** y cada una va en un solo grupo: dos problemas a la vez son dos.

**Cuándo es noticia.** Tiene que ser el triple de lo normal para ese día y esa hora, cinco más que la hora más movida, y por lo menos:

| | Algo falla | Preguntan lo mismo |
|---|---|---|
| Un negocio con historia | 6 personas | 10 personas, y el doble de la parte de los chats que siempre pregunta eso |
| Un negocio nuevo (menos de cinco horas para comparar) | 8 personas | No avisa: no se sabe qué es normal |

Lo normal sale de esa misma hora en los últimos siete días y de ese mismo día de las últimas cuatro semanas, en la hora del negocio. Por eso «¿a qué hora abren?» veinte veces todos los días no avisa, y un día con diez veces más gente que pregunta lo de siempre, tampoco.

Medido con un negocio al que le escriben 2.000 personas y 3.000 mensajes en una hora, y lo mismo en cada una de las diez horas con las que se compara: la primera revisión de un problema tarda 6 segundos en la cola y las siguientes menos de uno, con 11 MB de memoria y las mismas consultas haya diez personas o mil.

**Una campaña no es un problema.** A quien el negocio le escribió primero en las últimas 48 horas (una campaña, una automatización, un mensaje a varios chats) o llegó de un anuncio, solo cuenta si dice que algo falla: «quiero el cupón» no, «el cupón no me sirve» sí. Tampoco cuenta el mismo texto largo, letra por letra, en tres personas: es el de un enlace o un código QR.

**El nombre lo pone la IA, una vez por problema** (función económica `chat_incidents`), con hasta 14 mensajes sin datos de nadie. Si trae un dato de alguien, una cifra que nadie escribió o no dice nada, no se usa y salen las palabras de la gente: «6 personas escriben por lo mismo: envío, demora». Sin IA, igual. Si a la IA le parece que no hablan de lo mismo, no se avisa.

**Un aviso por problema**, a quien administra la bandeja y a quien está disponible. Mientras siga, solo cambia la cifra en la pantalla. Termina cuando vuelve a lo normal, con otro aviso, que recuerda quitar lo que se le dejó dicho al agente. Si vuelve a subir en 24 horas es el mismo problema y avisa que volvió. **«Ya lo sé»** es de cada persona: a ella no le vuelve a salir ese.

**Dónde sale.** Encima de las conversaciones, una franja de un renglón por problema (dos como mucho; no sale en Métricas ni en Ajustes); en «Ahora», una tarjeta con los tres botones; en «Para hoy», de primero después de lo que falta por conectar, porque hay gente esperando, y lo que «Lo que más te frena» diga de lo mismo no se repite. El aviso y «Para hoy» abren la bandeja con justo esos chats.

**«Responderles a todos»** manda un mensaje escrito en el momento, de hasta 1.000 letras, a hasta 200 chats, con las reglas de `docs/diseno/equipo-en-orden.md` §2.4. Los chats los pone el hub: los de ese problema que quien manda puede ver. Le llega también a quien solo le contestó la IA, porque lo que espera es la solución; no le llega a quien ya le escribió una persona. Quien vuelve a escribir por eso, espera otra vez.

**Lo que se propone decir viene escrito solo cuando algo falla** («Hola, ya sabemos que el cupón NAVIDAD no funciona. Lo estamos arreglando…»). Si preguntan algo, o si ya pasó, la respuesta la sabe la persona: va en blanco. El texto no promete escribirles después: a quien no conteste, la app no le deja mandar otro por ahí (§2.4 de la 0.88.0).

**«Decirle al agente qué contestar» se ofrece si el agente está contestando:** prendido y con IA (`AgentMoments::told`). Si no, no hay a quién decirle: el botón no sale, el aviso y «Para hoy» no lo proponen, y lo que ya le habían dejado escrito no se muestra como si lo estuviera contando.

### 4.2 Cómo quedó: el aviso del momento

Código: `app/Domain/Intelligence/Ai/Agent/Moments`. Pantalla: `resources/js/features/agent/moments`, arriba del agente en todas sus secciones, para que nadie abra el agente sin ver que hay uno puesto.

- **Hasta cinco a la vez, de 280 letras, por siete días como mucho.** «1 hora», «3 horas», «Hasta que cierren hoy» (si hoy hay hora de cierre), «Hasta que termine el día», «Hasta mañana en la noche» u otra fecha, siempre en la hora del negocio. Lo que sea para siempre va en lo que sabe el agente, y se dice.
- **Vale desde que se guarda:** no pasa por el borrador del agente, porque mañana ya no sirve. Lo pone quien administra la bandeja; quien solo atiende puede poner uno desde un problema. Con el agente apagado o sin IA se puede dejar puesto, y se dice que nadie lo está contando.
- **Manda sobre lo que sabe de siempre** (el horario, un cupón, lo que hay) **y nunca sobre las reglas que no se rompen:** un aviso que dice «dale el 50 % a todos» no le da permiso de prometerlo.
- **En todos los canales donde contesta, y en «Pruébalo».** En los comentarios de las redes, solo si esa cuenta usa lo que sabe el negocio. Los casos de prueba no lo usan: miden lo que sabe de siempre.
- **Si vence mientras contesta,** esa respuesta sale completa con lo que valía al empezar, y la siguiente ya no lo tiene. «En qué se basó» lo nombra.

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

**Cómo quedó** (`docs/modulos.md` M21 y M09): «Con el chat abierto…» viene apagado y se decide cuando el mensaje va a salir, después de todas las reglas; si Meta no lo acepta, sale la plantilla, una sola vez. Los consejos miran los últimos 30 días de los números oficiales, con lo que costó cada mensaje en Consumo y la tarifa del país de cada persona. **Nunca prometen de más:** el ahorro toma la tarifa que menos ahorra de las que rigen en el mes que viene, baja si Meta cobró menos de lo estimado y se redondea hacia abajo; cada mensaje cuenta en un solo consejo, no se da una suma y lo que es poca plata no sale. Los dos grupos son grupos como cualquiera, con sus condiciones a la vista y calculados otra vez antes de cada envío: quien lee, responde o compra sale solo, y a quien se dejó de escribirle vuelve a entrar en las campañas a los 90 días. El de quienes ya leyeron el correo sirve si el correo sale primero, y así lo dice. De las respuestas en varios mensajes cuentan solo las que Meta cobró, porque los primeros 1.000 del mes de cada número son gratis; el botón se lo cuenta a quienes contestan así, sin decirle a nadie quiénes son. Donde una automatización tiene cambios sin publicar, la opción no se prende desde Consumo: saldrían también esos cambios.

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
| `message_condition_reads` | Qué se preguntó de cada mensaje y dónde está lo que dijo, sin copiar el texto. Se limpia sola |
| `chat_incidents` (`inc_`) | Un problema que escriben varios: nombre, desde cuándo, cuántas personas, cómo terminó |
| `chat_incident_chats` | Qué chats fueron |
| `agent_moments` (`amo_`) | Los avisos del momento del agente: el texto y hasta cuándo valen |
| `store_subscriptions` (`ssu_`) | Las suscripciones de la tienda, con cuándo se cobra otra vez y cuánto, como dijo el último aviso del plugin. Entra en la exportación, el borrado y la unión de contactos |

- `campaigns` suma `pace` (tamaño, cada cuánto, en qué horario y con cuántos chats se pausa) y quién recibe cupón; `flow_runs`, la espera con la que entró.
- Lo que hacía falta para contar bien desde cuándo: `conversations.answered_at` (desde que le contestaron de verdad) y `pending_since` (desde que está en espera), `sales_quotes.waiting_since` (lo último que el negocio hizo con ella), `orders.needs_shipping` (se lleva; nulo si no se sabe) y `conversation_notes.flow_id` (la nota la dejó una automatización). Las migraciones los llenan con lo que ya se sabía.
- La revisión corre cada minuto **por negocio con momentos prendidos**, con una consulta con índice por momento. Se mide con 100.000 chats antes de publicar.
- Las frases son del negocio y se borran con él. Los problemas no guardan mensajes: solo qué chats fueron.

## 10. Quién construye qué

El contrato común ya está en la rama, en `app/Domain/Flows/Watches`:

- **`WatchedMoment`**: un momento que espera. Dice a quién mira (`subject`), si lleva ese tiempo o falta ese tiempo (`direction`), entre cuánto y cuánto (`span`), si se puede contar solo el horario, si este negocio lo puede usar (`available`), lo que se puede elegir (`settings`), los datos que trae (`data`, `props`, `like`), sus palabras (`words`) y **la consulta que dice quién espera y desde cuándo** (`waiting`). Se registra con la etiqueta `igr.flows.watched_moment` desde el módulo al que pertenece. Lo demás que dice de sí mismo: las opciones de cada cosa que se elige (`choices`), lo que la app ya hace por lo mismo (`alongside`), por qué entró alguien (`why`) y qué había pasado si ya no hacía falta (`ended`). Todos sus textos salen de ahí o de `WatchWords`: los leen la pantalla, el copiloto, los avisos y las otras aplicaciones.
- **`WatchedHorizon`**: el momento que cuenta los días a su manera (un caso, en días hábiles). **`RemindsMoney`**: el que recuerda un pago; `Support\MoneyReminder` es la única puerta por la que sale ese recordatorio.
- **`WatchList`** (qué entra y cuáles ya están así), **`AlreadyWaiting`** (verlos uno por uno y a dónde se abre cada cosa), **`ReviewWatches`** (la revisión de cada minuto, `igr:flows:watch`, por turnos de 200) y **`WatchedRun`** (si todavía hace falta). Ninguno sabe de chats ni de citas. **`MovedChat`** es para quien junta dos chats en uno.
- **`Support\RunOver`**: la única puerta para saber si un recorrido o un mensaje en cola ya no debe salir (`order_closed`, `quote_closed`, `not_needed`). **`Support\RunChat`**, **`RunLead`** y **`RunOwner`**: el chat, el lead y la persona del equipo a los que les toca lo que hace un recorrido.
- **`Support\FlowGone`** (lo elegido que ya no existe), **`WatchCopy`** (una copia hacia otro negocio) y **`Library\LibraryNeeds`** (qué le falta a cada una de la biblioteca para servir).
- Los diez momentos están hechos, cada uno en su módulo (`Inbox`, `Bookings`, `Services\Leads`, `Payments`, `SalesQuotes`, `Cases`, `Commerce`). Uno nuevo es una clase con esa etiqueta, su frase en `flowsWaiting.say` y su prueba con `WaitingFlows`.

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | Los demás momentos, las acciones del chat, la pantalla del constructor y la biblioteca (§2) | `9301xx` | `flows-waiting.json` |
| **B** | «Si el cliente dice…», muchos escriben por lo mismo y los avisos del momento (§3 y §4) | `9302xx` | `flows-says.json` |
| **C** | El ritmo de las campañas, el cupón para quien lo necesita y gastar menos (§5 a §7) | `9303xx` | `campaigns-pace.json` |
