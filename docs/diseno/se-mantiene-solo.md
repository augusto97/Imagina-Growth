# Se entiende y se mantiene solo (0.89.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.89.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.89.0 |
|---|---|---|
| **«¿Qué hago hoy?»** | Hay cinco tarjetas que piden algo y un correo que cuenta lo de ayer sin decir qué hacer | Hasta tres puntos, cada uno con su cifra y un botón que deja el arreglo listo para aprobar |
| **«¿Mis automatizaciones están sirviendo?»** | Dicen «Activa» aunque hace dos semanas no entre nadie | Un estado en palabras: funcionando, por revisar, no está enviando o esperando, con la causa y cómo se arregla |
| **«¿Cómo las mejoro?»** | Hay cifras, y cada quien saca su conclusión | Una mejora por semana, con el cambio ya hecho en el borrador y lo que pasó después |
| **Empezar de cero** | Se elige «Salud» y hay que escribir casi todo | Se elige «Clínica dental» y queda en borrador el agente, las preguntas, el embudo, las automatizaciones y las pruebas |
| **«¿Por qué la IA pasa tantos chats?»** | Un porcentaje y preguntas sueltas | «32 chats se pasaron porque no sabe tus tiempos de entrega», y se contesta ahí mismo |

**Reglas de las cinco:** nada se envía, se prende ni se publica sin que una persona lo apruebe. Cada cifra sale de los datos; la IA solo pone nombres y redacta.
Lo que no tiene nada que decir, no aparece.

## 2. «Para hoy»: el asistente escribe primero

### 2.1 Qué se ve

- **En el Inicio,** «Para hoy» muestra **tres puntos como mucho**. Cada uno: qué pasa, con su cifra («49 clientes valiosos llevan más de lo normal sin comprar»); por qué
  importa («Compraron $95.981.800 el último año»); un botón y un menú con «Más tarde», «Ya lo hice» y «No me interesa». «Ver los otros 4» abre el resto.
- **El botón dice lo que hace:** «Dejar lista la campaña», «Contestar aquí», «Prender», «Ver qué pasó». Al tocarlo se abre una hoja con el arreglo: a cuántas personas
  llega, el mensaje como lo verá el cliente, cuánto cuesta, cuándo sale; y dos botones, **Aprobar** y **Cambiar**. «Cambiar» abre el editor con todo puesto.
- **Va arriba, a todo el ancho,** en el escritorio (antes quedaba debajo de los chats y del dinero, y en un portátil no se veía sin bajar); en el celular, después de quién
  espera. El primer punto lleva el único botón lleno de la tarjeta: por ahí se empieza.
- **Sin nada pendiente** dice «Hoy no hay nada por arreglar» y una línea de cómo fue ayer.
- **No repite lo que ya dice una tarjeta de arriba:** mientras la configuración no termine, conectar la web o un canal lo dice su tarjeta (y en el aviso de la mañana llega con ese
  paso). Un negocio nuevo, sin nada más por hacer ni un ayer que contar, no ve una lista vacía: ve qué sigue de su configuración.
- **El botón de una recomendación** lleva a la pantalla donde se arregla; si se arregla fuera de la app o con un clic que está en ella, dice «Ver la recomendación».
- **En el correo, en WhatsApp y en el celular** llegan los mismos puntos en el resumen de cada mañana, después de lo de ayer. Al tocar uno se abre el Inicio en ese punto; en el correo, que trae el botón de cada uno, lo que se
  arregla en su propia pantalla va directo.
- **«Pregúntale a la IA»** abre con esos puntos y sus botones, encima de las preguntas de siempre, si esa persona no los ha visto hoy (en el Inicio o ahí mismo); a quien llega con una pregunta escrita le responde
  sin ponerle nada delante. «Ver los otros 2» lleva al Inicio con la lista abierta. «¿Qué hago hoy?» es la primera pregunta sugerida del Inicio y responde lo mismo, nunca otra lista: cada punto con su porqué y su
  botón, sin pasar por la IA.
- «Tu agente necesita» y «Te conviene prender» dejan de ser tarjetas del Inicio: entran como puntos. La tarjeta de estrategias queda con las que están prendidas.

### 2.2 Cuándo calla

- Un punto se **avisa una vez**. Vuelve a salir en el aviso si empeoró de verdad (la mitad más) o a los 7 días; a quien lleva un mes sin entrar al panel no se le repite cada semana. En el Inicio sigue hasta que se arregle o se
  descarte. Lo que se arregló y vuelve a pasar es nuevo.
- «No me interesa» lo quita 90 días; «Más tarde», 3 días; «Ya lo hice», 30. Vale para esa persona, como hoy. Lo que está fallando no se quita: se arregla.
- **Sale si ayer hubo movimiento o si hay algo nuevo.** Si no, ese día no llega nada. Un día con movimiento y sin puntos nuevos cuenta cómo fue ayer y cuántos pendientes siguen en el Inicio, sin repetirlos.
- **Lo que grita en rojo arriba del Inicio** (canal caído, IA sin saldo) va primero en el aviso, y **los chats que esperan a una persona**, después de lo de ayer: en el Inicio tienen su sitio y no son puntos. Se dicen cada vez que hay aviso, pero
  por sí solos no hacen uno diario: el rojo, una vez; los chats, si alguien más empezó a esperar. Si otra fuente cuenta ese mismo rojo a su manera («2 automatizaciones no están enviando: falta WhatsApp»), basta con el rojo.
- **Nunca más de un aviso al día** por persona y negocio, aunque corra dos veces, cambie la hora o cambie la zona del negocio (`home_brief_notices`: el día se aparta antes de armarlo). Se decide una vez, a su hora: lo que pase después espera a
  mañana. Si no pudo salir, se intenta a la hora siguiente hasta el mediodía.
- La hora se elige en «Mis avisos» (de 6 a 11 de la mañana; 7 de fábrica) y también «Solo días hábiles»: calla los fines de semana y los festivos del país, y el primer día hábil cuenta todo ese tramo («Desde el viernes la IA atendió…»).
- **Al celular** (nuevo) solo se prende al actualizar a quien ya recibía el resumen y tenía activos los avisos del celular en ese negocio. A los demás les queda apagado, y quien tenía apagado el resumen sigue igual.

### 2.3 De dónde salen

`Home\Brief\MorningBrief` junta lo de cada **fuente** (`BriefSource`: `points(Workspace, BriefContext): list<BriefPoint>`), quita lo repetido y ordena. Cada `BriefPoint` lleva: clave estable, grupo, título,
motivo, cifra (`magnitude`, para saber si empeoró), dinero si lo hay, el arreglo (`fix`) y a quién le sirve (permiso que hace falta).

| Fuente | Qué trae |
|---|---|
| Configuración | Lo que falta para que algo funcione (sin sitio, historial que falló, sin canal) |
| Muchos escriben por lo mismo (0.93.0) | El problema por el que varias personas están escribiendo en este momento, con el enlace a esos chats (`reglas-y-ritmo.md` §4). No le sale a quien dijo «Ya lo sé» |
| Dinero que se pierde ya | Chats que esperan (solo en el aviso: en el Inicio ya se ven arriba), pagos por revisar, cobros sin pagar, leads sin atender |
| Casos (0.91.0) | Los que se vencieron sin resolver y los que se vencen hoy, en un solo punto (`docs/diseno/casos-pqr-ayuda.md` §2.8) |
| Automatizaciones | La que no está enviando o dejó de correr (§3) y la mejora de la semana (§4) |
| Agente | Lo que más frena (§6), preguntas del agente sin contestar, algo aprendido por aprobar |
| Recomendaciones | Los hallazgos abiertos, como hoy (`OpenInsights`) |
| Estrategia por prender | La que más podría generar, solo si falta dinero generado |

**Orden:** primero lo que está perdiendo dinero ahora, después lo que puede traer más, después lo que mejora; y en cada uno, antes lo que falta conectar. Lo que se está perdiendo va por grupo (desde la 0.93.0, primero el problema por el que muchos escriben, porque hay gente esperando; un pago por revisar, un caso vencido o una automatización detenida, antes
que una recomendación); lo que puede traer más, por el dinero en juego. **Un punto por grupo** entre los tres primeros: nunca tres cosas de lo mismo. Lo que ya grita arriba en rojo (canal caído, IA sin saldo) no se repite: la fuente dice a cuál se
debe (`fix.payload.cause`, la clave del aviso rojo). **Lo que se arregla con una sola cosa sale una vez:** con el correo desconectado no salen «Conecta tu correo», «2 automatizaciones no están enviando» y «2 estrategias necesitan tu atención», sino el primero (la causa que
comparten, `channel:email`, va en `payload.cause` o al final de la clave). Una automatización o una estrategia sale una sola vez aunque la digan dos fuentes. Y un aviso o un enlace siempre abre su punto, aunque la persona ya lo haya quitado o hoy no esté
entre los primeros de su fuente (`FindsBriefPoint`).

**A cada quien, lo que puede arreglar:** una estrategia con un problema le sale a quien la puede arreglar; quien solo mira la ve en «Tus estrategias», con lo que pasa. Y la recomendación que esa persona quitó, o que su rol no puede atender, le deja su
lugar a la que sigue: quitar tres no la deja sin ninguna.

### 2.4 El arreglo listo

`fix.kind`: `campaign` (deja lista la campaña con el grupo, el texto y la hora), `answer` (campo para contestar ahí mismo), `flow` (prende una estrategia o una automatización de la biblioteca, mostrando sus mensajes y el descuento), `flow_change` (§4),
`link` (lleva al lugar). `POST home/brief/{key}/prepare` devuelve la hoja y `POST home/brief/{key}/apply` la aprueba, con el permiso de cada cosa; `POST home/brief/{key}/undo` la deshace donde se puede.

**Cada módulo registra quién deja listo lo suyo** (`Home\Brief\Fixes\FixHandler`, etiqueta `igr.brief.fix`: `handles`, `sheet`, `act`, `undo`). La hoja (`FixSheet`) es la misma para todos: título, cifras, cómo se ve, pasos, antes y después, campo para contestar, descuento,
opciones, notas, lo que la bloquea con su salida y los botones que esa persona puede tocar. Si nadie registró quien arregle un tipo, su botón lleva al lugar.

- **Preparar no cambia nada** y se puede abrir desde cualquier aviso, también si el punto ya no está entre los tres o la persona lo había quitado. Al aprobar, la hoja se arma otra vez: si a cuántas personas llega, el texto, el costo o la hora ya no son los que se vieron, se muestra
  de nuevo y se dice («Cambió desde que la abriste»). Dos toques, dos pestañas o dos personas a la vez dejan una sola cosa hecha (`home_brief_fixes`, una fila por punto, con candado).
- **Campaña:** a cuántas les llega de verdad (no las del grupo: «De 5 del grupo, 2 no aceptaron recibir promociones por correo»), el mensaje como lo verá el cliente, el costo y cuándo sale, con la misma revisión de siempre (`ReviewCampaign`). Sale unos minutos después de aprobarla o a la
  próxima hora permitida, y dice cuál. **Nunca propone un descuento:** eso lo decide el negocio en «Cambiar».
  - **Correo:** la hoja abre al instante con el texto de la galería y, si la persona puede usar la IA, enseguida la IA escribe el suyo (una vez para todo el equipo; se guarda). No recibe montos ni cuántas personas son, y lo que prometa algo que nadie ofreció (un descuento, un regalo, un
    envío gratis) se corrige una vez y, si insiste, queda el de la galería. Aprobar nunca llama a la IA: sale lo que se vio.
  - **WhatsApp:** solo con una plantilla que Meta ya aprobó. Si falta, la hoja muestra las cifras y el mensaje y ofrece «Enviárselo a Meta»; cuando la aprueba, se aprueba ahí mismo. Con los dos canales se elige por dónde.
  - «Cambiar» deja el borrador y abre el editor en el mensaje. «Deshacer» la quita mientras no haya empezado a salir.
- **Contestar:** guarda lo que sabe el agente donde esa pregunta va (preguntas frecuentes, reglas o ficha) y ofrece la siguiente. «Que lo atienda mi equipo» lo deja como regla.
- **Prender:** hace lo mismo que la pantalla de Estrategias (`ActivateStrategy`), con el cupón a la vista. Lo que podría traer va redondeado y dice de dónde sale («Unos $6.300.000», «Contamos con que compre el 18 %»), igual en el punto y en la hoja. Antes de prender dice si le
  va a mandar mensajes a Meta. «Deshacer» la deja en pausa.
- **Quien no puede aprobar** ve «Dejársela a quien administra»: le llega en la campana, con el enlace que la abre; y quien aprueba ve quién se la dejó. (Hasta la 0.93.0 el botón decía «Dejarla para aprobación». Desde la 0.94.0 «pedir la aprobación» es que el cliente apruebe una campaña con un enlace, `para-la-agencia.md` §3, y dos cosas distintas no se llaman igual.)
- **Si en ese negocio toda campaña necesita aprobación** (0.94.0) y a quien abre la hoja no le toca darla, en vez de «Aprobar» sale «Prepararla y pedir la aprobación»: deja el borrador hecho y abre a quién pedírsela. Quien sí la da, la aprueba ahí mismo y queda registrado igual.
- **Lo que no se entera:** si el punto viene de una fuente que no sabe que ya quedó hecho, no vuelve a salir en 30 días (salvo que cambie lo que propone).

**No pesa más que antes:** la lista completa son entre 40 y 56 consultas (30 a 60 ms), sin una por fila, y el Inicio, con la caché llena, hace entre 2 y 19 menos que en la 0.88.0 (medido con los negocios de ejemplo). La IA solo escribe cuando alguien abre el arreglo.

Guarda: `home_brief_states` (por persona y punto: cuándo se vio, cuándo y con qué cifra se avisó), `home_brief_notices` (por persona: qué día se le avisó, para que nunca sean dos) y `home_brief_fixes` (`hbf_`: por punto, lo que se preparó, quién se la dejó a quien administra, quién la aprobó
y qué quedó). Los descartes siguen en `home_dismissals`.

## 3. El estado de cada automatización

### 3.1 Cuatro estados, en palabras

| Estado | Cuándo | Qué se ve |
|---|---|---|
| **Funcionando** | Entra gente a su ritmo y los mensajes salen | «12 personas en los últimos 7 días» |
| **Por revisar** | Sale a medias: la mitad o más de quienes entran no recibe nada, 1 de cada 5 mensajes falla (con 20 o más en 30 días), o falla el canal o la plantilla de **algunos** de sus mensajes | El motivo principal: «18 de 30 personas no recibieron nada en los últimos 30 días: no dieron permiso para WhatsApp ni correo» |
| **No está enviando** | Falla el canal, la plantilla o el otro sistema y **nada** sale, o **dejó de correr** | La causa, qué revisar y el botón que lleva al lugar exacto |
| **Esperando** | Nadie ha cumplido todavía lo que la inicia, y es normal | «El próximo cumpleaños es el 3 de enero», «Espera el primer carrito abandonado» |

Color y dibujo distintos para cada uno, y siempre con la palabra. Arriba de la lista, cuántas hay de cada uno, y se filtra tocándolo (`?estado=`): primero lo que necesita atención, también en el orden de la lista. Pausadas y borradores van en gris: las dejó así
alguien. Dentro de la automatización sale la misma franja, con la causa y su botón; con todo bien basta la palabra en la barra, para no quitarle espacio al recorrido. Si lo que no se cumple es una condición, se dice cuál («No se cumple: total del carrito desde
$500.000»).

- Las cifras son de días corridos (7 o 30), no de «esta semana»: un lunes, «esta semana» diría casi siempre cero.
- «Por revisar» no avisa: se ve en la lista. A quien ya había comprado o cuyo pedido se cerró no había que escribirle, así que no cuenta como que no recibió.
- La que nunca ha tenido a nadie sigue en «Esperando», pero si ya llegó lo que la inicia y nadie pasa, dice por qué («Llegaron 5 carritos abandonados desde el viernes y ninguno cumple tus condiciones»).

### 3.2 «Dejó de correr»

- **Solo las que tienen un ritmo.** Las que empiezan por una fecha (un cumpleaños), por un dato del cliente o a mano nunca alarman: que nadie entre en semanas es normal. Tampoco la que lleva menos de 14 días encendida (cuenta desde la última
  vez que se encendió, `flows.resumed_at`), ni la que en los 60 días antes de la última entrada no tuvo 8 personas en 5 días distintos: una vez al mes no es un ritmo.
- **Regla, con su propio ritmo** (`FlowRhythm`): lleva **más del doble del hueco más largo** que haya tenido, y mínimo 3 días. Con huecos parejos basta con eso: una que corre a diario se dice al cuarto día; una de cada lunes, a las dos semanas.
  Con huecos disparejos el doble se cumple por azar cada tanto (en una simulación, hasta 0,8 alarmas falsas por automatización y año), así que además ese silencio tiene que ser casi imposible (1 de 50.000) con los días de la semana en que suele
  entrar gente. Con las dos reglas quedó en 0,02 o menos; a cambio, una de lunes a viernes se dice a los 8 días y una de dos por semana sin días fijos, a las tres o cuatro semanas.
- **Lo que no es una falla no se dice:**
  - No cuentan los festivos ni los días que el negocio cerró en su agenda.
  - Si depende de lo que hace el equipo (marcar una cita, despachar, mover un lead) o de otro sistema, se espera al menos una semana y tampoco cuentan fin de año (24 de diciembre al 2 de enero) ni Semana Santa.
  - Si **todo el negocio** está quieto (ni pedidos, ni formularios, ni mensajes, ni citas) y su web sí responde, también una semana: casi siempre es que cerró unos días.
  - Si hace un año paró por las mismas fechas, es de temporada.
  - **«Es normal»**: un botón al lado de la causa. Se quita el aviso y no se insiste hasta que vuelva a entrar alguien. Vale para todas las que dependen de lo mismo. No sale si hay algo que arreglar (la web, un grupo borrado o lo que no sabemos explicar).
- **La causa, comprobada** (`FlowSilence`). Cuando un evento no empieza nada no queda registro, y anotarlo haría más lento el camino de cada evento. Por eso la revisión vuelve a evaluar los últimos 300 que llegaron con las mismas reglas de la entrada, y dice
  el primer punto en el que no quedó nadie:
  1. El grupo con el que empieza ya no existe.
  2. La web no manda datos → «Tu web tienda.co no manda datos desde el martes» y «Revisar tu web» (o «Reconectar», si está desconectada). Solo si hoy no llegó nada de lo que la inicia y sus entradas venían de esa web: una página de aterrizaje o la API no
     dependen de ella. Si la web lleva un día callada, la lista lo dice de una vez; el aviso espera a que se rompa el ritmo.
  3. No ha entrado nada a todo el negocio.
  4. Llegan datos, pero no lo que la inicia → «No ha llegado ningún carrito abandonado desde el 12 de diciembre» y qué revisar. Si hay carritos de quienes no dejaron cómo escribirles, lo dice.
  5. Llega, pero sin saber de quién, o con más de tres días de atraso.
  6. Llega, pero nadie cumple las condiciones → «Llegaron 34 carritos abandonados desde el viernes y ninguno cumple tus condiciones: total desde $ 500.000» y «Ver las condiciones». Si una condición usa una respuesta que no queda guardada, dice que no lo sabe.
  7. Cumplen, pero ya habían pasado, o iban por otra que no la deja entrar → «Llegaron 34 carritos abandonados de 20 personas que ya la recibieron, y entra una sola vez por persona» y «Cambiar cada cuánto entra».
  8. No se sabe → «No encontramos la causa» con «Hacer una prueba». Queda en el registro de la plataforma: es nuestro.
- **Lo que pasó a todo el negocio, un solo aviso.** Las que paran por lo mismo (la web, el negocio quieto, la tienda sin pedidos) comparten la causa: el aviso dice cuántas esperan por eso, y las que se suman después no avisan otra vez. Si en una revisión hay varias
  causas, también es un solo aviso.
- Lo revisa `igr:flows:health` una vez al día por negocio (y al abrir la lista, si lo guardado tiene más de 10 minutos, en la cola). Avisa **una vez** a dueños y administradores, en la campana, y sale en «Para hoy». En cuanto entra alguien se vuelve a revisar y
  el aviso se quita solo. Si no se pudieron leer los eventos, no dice nada y queda lo que ya se sabía.
- Pausada, en borrador o esperando a Meta no entra en esto.
- **En «Para hoy»** sale un punto por causa, no por automatización, con el mismo botón. Si puede ser normal lleva a ver qué pasó, que es donde está «Es normal». Lo que el Inicio ya dice arriba en rojo (la web, el número de WhatsApp, una plantilla rechazada) solo va en
  el aviso de la mañana.
- Si un paso usa un número de WhatsApp que ya no está conectado, lo dice así y lleva a ese paso; si los demás mensajes sí salen, queda «Por revisar».

Guarda: `flow_health` (una fila por automatización activa: estado, causa, cifras, desde cuándo, revisada, avisada, «Es normal»). `FlowHealth::of()` reemplaza a `FlowAttention::of()` en la lista y lo usa por dentro.

## 4. Una mejora por semana

### 4.1 Qué se ve

- **Una sola por negocio y por semana** (el lunes, en la zona del negocio), la que le llega a más gente, con datos suficientes. Sale arriba de la lista de automatizaciones, en «Para hoy» y dentro de la automatización.
- La tarjeta dice de cuál es, qué pasa hoy y qué cambiaría: «Hoy el primer mensaje sale 6 horas después de que el carrito queda abandonado. Con el cambio sale una hora después…». **Ver el cambio** abre el antes y después.
- **Antes y después:** el recorrido con lo que cambia resaltado y una palabra que lo dice (Nuevo, Cambia, Cambia de lugar, Se quita), y «Hoy» para ver el de ahora. El mensaje nuevo se ve completo, como le llega a la persona. Si agrega un WhatsApp, cuánto cuesta
  cada uno y cuántos habrían salido como mucho en los últimos 30 días.
- **Aplicar** publica el cambio. **Ver y ajustar** lo deja en el borrador y abre el mensaje nuevo (en el computador). **No, gracias** no lo vuelve a proponer. Mirar no crea nada ni manda nada a Meta.
- Mientras alguien tiene cambios sin guardar en el lienzo no se ofrece nada que los pise.

### 4.2 Cuándo se propone cada una (`Flows\Suggestions\Rules\*`)

| Regla | Cuándo | Qué cambia |
|---|---|---|
| Escribe también por WhatsApp | Solo manda correos, entraron 20 personas o más en 30 días y por lo menos 4 de cada 10 aceptaron WhatsApp | El primer mensaje sale por WhatsApp; a quien no lo acepta le llega el correo de siempre. Nadie recibe más mensajes que hoy |
| Insiste una vez más | Carrito, pago pendiente o cotización con un solo mensaje, y 20 personas o más que lo recibieron no lograron la meta ni compraron | Otro mensaje un día después, sin descuento, para quien no compró ni respondió. Por correo si ya manda correos (no cuesta); si no, por WhatsApp |
| Escribe antes | El primer mensaje de un carrito sale 4 horas después o más | Sale una hora después |
| Entérate cuando respondan | 5 personas o más respondieron su WhatsApp y pasó un día sin que nadie les contestara | Avisa al dueño por correo (o, si no hay correo, le deja el chat a alguien del equipo), y esa persona deja de recibir lo que sigue |
| Deja el descuento para el final | El cupón va en el primer mensaje de un carrito, un pago pendiente o un producto visto | El primero recuerda sin descuento y el cupón sale en el último |
| Prueba otro asunto | Un correo con 100 envíos o más que abre menos del 15 % | La mitad recibe otro asunto (A/B), escrito por la IA con lo que ya dice ese correo |
| Quita el último mensaje | El último salió 100 veces o más y después nadie logró la meta, compró, hizo clic ni respondió | Termina un mensaje antes |

- **El cambio se prueba antes de proponerlo:** si el recorrido como quedaría no se puede publicar tal cual, no se propone. Conserva mensajes, textos, condiciones, grupo de control y ajustes. Con una pregunta, una hora fija u otro paso pensado por el negocio en el
  medio, la regla se abstiene.
- **Un pedido contraentrega o por pagar es una compra,** aunque la meta «pedido pagado» no lo cuente hasta que lo entreguen: quien lo hizo no sale en «no compraron», y un mensaje con un pedido en la semana siguiente no sobra. Si la meta es otra (que respondan, por
  ejemplo), la tarjeta no dice que no compraron.
- **Se abstiene** si la automatización tiene un borrador sin publicar, lleva menos de 14 días con esa versión, no está enviando, o tiene otra mejora puesta que todavía se está midiendo.
- **No insiste:** la descartada y la que se devolvió no vuelven nunca. La que nadie contestó sigue a la vista hasta que salga otra o pasen cuatro semanas, y no vuelve antes de ese tiempo; la aplicada, antes de 90 días.
- El descuento que se guarda, el asunto y el mensaje que sobra pesan menos que lo que puede traer ventas: entre dos con la misma gente, gana la que vende.

### 4.3 Al aplicarla

- **Ningún canal nuevo sin verlo:** agregar un WhatsApp siempre pasa por el antes y después con su costo.
- **Si Meta tiene que aprobar el mensaje,** se manda a revisión al aplicar y la mejora queda esperando: se publica sola cuando lo apruebe. Si lo rechaza, dice por qué; si mientras tanto alguien cambió la automatización, no se publica y lo dice.
- **Quien ya va por la mitad** termina con la versión que tenía.
- **Descartar la que está en el borrador** borra ese borrador (lo pregunta antes) y archiva el correo que se creó para ella, salvo que ya esté en otra automatización o en una campaña; la automatización sigue como estaba.

### 4.4 Cómo le fue

- **A los 14 días,** quienes entraron después contra quienes entraron en los 14 de antes, cada tramo visto al terminar y con el mismo criterio de los resultados de la automatización (`FlowAnalytics`): «Desde el cambio compran 12 de cada 100; antes, 8». Con menos de 30
  personas en algún lado espera a los 28 días y, si tampoco alcanzan, lo dice.
- «Funcionó» y «te conviene volver» solo con el 95 % de confianza que ya usa `FlowAnalytics`; si no, «la diferencia es pequeña y puede ser casualidad». El otro asunto se compara con el de siempre, que salió en los mismos días. El aviso de respuestas cuenta cuántas se
  contestaron en un día, sin decir si es mejor. El del descuento dice además cuántos cupones se entregaron antes y después.
- **Volver a como estaba** se ofrece si empeoró, siguió igual o hubo pocos datos; si mejoró, no. La prueba de asunto termina con «Dejar el asunto nuevo» o «Dejar el de siempre».
- Si alguien publicó otra versión en el medio, no se puede saber qué hizo cada cambio: no se compara.
- La que empeoró sale en «Para hoy» entre lo que hace perder ventas.

Lo hace `igr:flows:suggest`, una vez al día por negocio y en la cola: publica las que Meta aprobó, mide, retira las que ya no vienen al caso y, los lunes, busca la siguiente (si ese día algo falla, el martes). Son reglas y cifras; la IA solo escribe el asunto, y solo si esa
es la mejora de la semana.

Guarda: `flow_suggestions` (`fsg_`: regla, cifras, versión base, cambio, estado, quién la aplicó y el resultado). `GET flows/suggestion` y `flows/suggestions/{fsg}`; `POST flows/suggestions/{fsg}/{apply|draft|dismiss|revert|keep|close}`.

## 5. Negocio listo por oficio

### 5.1 Qué se ve

- **Al empezar,** debajo del tipo de negocio y **en el mismo paso** (no suma uno a la primera vez): «¿Cuál se parece más al tuyo?», con los oficios de ese tipo y «Ninguno de estos», que sigue como siempre. Cada uno dice para quién es («Peluquerías, barberías, uñas y masajes») y, al tocarlo, qué hará su agente. El que más se parece por
  el nombre, la web o la ficha va marcado «Sugerido»; si dos se parecen igual, escoge la persona.
- **Un buscador encuentra el suyo entre los quince** por el oficio, por quien lo hace o por lo que vende («odontólogo», «barbería», «zapatos»), sin importar tildes. Si es de otro tipo de negocio, también lo cambia arriba y lo dice. Si no hay uno, lo dice y la lista sigue ahí.
- **«Esto queda listo para que lo revises»:** arriba, un chat de ejemplo de ese oficio con la respuesta de verdad; debajo, una lista con casillas y lo que trae cada cosa a un toque: cómo habla el agente y qué hace; las situaciones que sabe manejar; las preguntas que
  hacen tus clientes; las etapas del embudo; las automatizaciones; las plantillas; las etiquetas y los datos que guarda de cada persona; los servicios de la agenda; las respuestas rápidas y las pruebas. Los pasos se leen sin nombres de herramientas.
- **«Completa estos 7 datos»:** solo lo que nadie más sabe (precio desde, dirección, horario, medios de pago, tiempo de entrega…). Se escribe una vez y llena los espacios de todos los textos; donde alcanza con tocar, trae respuestas de un toque (`chips`: «efectivo», «transferencia»), y debajo se ve cómo
  queda la respuesta del agente. Lo que se deje vacío queda como pregunta pendiente del agente. Lo que ya se sabe (la ficha, «Por revisar», el horario y la dirección de Tu negocio) viene puesto, y si no falta ninguno esta pantalla no sale.
- **Todo queda en borrador o apagado.** La última pantalla es un chat para «Probar al agente» con las preguntas de ese oficio, no «Prender todo». Debajo, lo que quedó, con el enlace a cada cosa. Sin un canal conectado, lo del agente dice que se abre al conectar uno (nunca lleva a una pantalla cerrada) y el botón es «Conectar un canal».
- **Para quien ya usa la app:** Configuración → Tu negocio → «Dejar todo listo para mi oficio», con el buscador, los de su tipo de negocio y, debajo, los demás. Solo agrega lo que falta («Ya tienes 4 de 6; se agregan 2») y **nunca cambia lo que ya escribiste**. «Deshacer» quita lo que se
  agregó y no se ha tocado, durante 7 días.

### 5.2 Los oficios

Quince para empezar: **clínica dental, estética y spa, consultorio médico, gimnasio, veterinaria; ropa y calzado, belleza y cuidado, hogar y ferretería; restaurante, hotel u hospedaje; academia o cursos; inmobiliaria; taller; abogados y
contadores; servicios del hogar.** Cada uno es un archivo `resources/kits/<clave>.json` con el mismo molde (la guía para escribirlo, con los largos y las trampas, es `resources/kits/LEEME.md`):

`name`, `icon`, `vertical`, `position` (su lugar en la lista), `match` (palabras para sugerirlo y encontrarlo), `search` (las que solo lo encuentran: «doctor», «bar»), `examples` (para quién es), `summary` (qué hará su agente), `blanks` (los datos que se piden: clave, cómo se llama, pregunta, ejemplo, a qué parte de la ficha va y, si sirve, `chips`), `agent` (tono, temas e instrucciones por secciones), `procedures`,
`faqs` (pregunta y respuesta con espacios; hasta dos sin respuesta, que solo puede dar el dueño), `pipeline` (solo si mejora el de su tipo), `labels`, `fields`, `flows` (claves de la biblioteca), `templates` (claves de la galería), `services` (nombre y duración, sin precio), `quick_replies` y `tests`.

**Cómo se escribe:** español neutro, frases cortas, como hablaría esa persona con su cliente. Sin precios, horarios, marcas ni ciudades: van como espacio por llenar. Sin prometer resultados de salud, legales ni de dinero. Urgencias, quejas y casos delicados pasan a una
persona. Lo que cambia por país va en `co`, `mx` y `ve`; el texto común lo leen los demás países y no nombra lo que existe en uno solo («EPS», «IMSS», «SENIAT»). Los espacios van en las preguntas, las respuestas rápidas y las pruebas; en las instrucciones y las situaciones se dice «la ficha», así siguen valiendo aunque el dato falte o cambie.

### 5.3 Cómo se aplica

`Onboarding\Kits\{KitCatalog, KitPreview, ApplyKit, UndoKit}` y una clase por parte (`Kits\Parts\*`). Cada parte usa la acción que ya existe (`SaveAgentProcedure`, `SaveQuickReply`, `SaveContactField`, `CreateFlowFromLibrary::draft` sin activar, `ApplyVerticalDefaults::setPipeline` para el embudo…), en una transacción por parte: si una falla, las
demás quedan, se dice cuál faltó y «Reintentar» manda esa sola. **La vista previa y aplicar salen de la misma lista** (`KitPart::items`), así que no pueden decir cosas distintas. Lo que ya existe se reconoce por su nombre, sin tildes ni mayúsculas; y una situación, también si el negocio tiene prendida la
plantilla del estudio que sirve para lo mismo (`same_as`: «Ya tienes «Agendar una cita» para lo mismo y se queda la tuya»), porque dos para una misma situación harían dudar al agente.

**Topes:** se respetan los que hay (situaciones, fuentes de lo que sabe el agente, etiquetas, datos por persona, pruebas, largo de las instrucciones y los módulos del plan) y se avisa antes, en cada cosa («No cabe: tu plan permite 200 fuentes en lo que sabe el agente», «Tu plan no incluye…»). La app **no tiene** tope de número de
automatizaciones, así que el ejemplo de la propuesta («Tu plan permite 5 automatizaciones») no aplica: todas quedan en borrador.

Guarda: `business_kits` (`bkt_`: oficio, qué creó cada parte con su huella, los datos que se escribieron —cifrados—, quién, cuándo y si se deshizo).

**Prueba automática de cada archivo** (`tests/Feature/Kits/KitFilesTest.php`): el molde completo, los largos que acepta cada cosa, que las claves de automatizaciones, plantillas y herramientas existan y sirvan en ese tipo de negocio, que todo `[espacio]` esté declarado y en su lugar, y que no haya cifras de precio, horas, marcas ni entidades de otro país, en los tres países.
Otra (`KitRoundTripTest.php`) aplica cada oficio completo en un negocio nuevo, revisa que nada quede prendido ni con corchetes, y lo deshace. Y `KitMatchTest.php` pone nombres de negocio inventados: se sugiere el que es, y ninguno si el nombre no alcanza.

### 5.4 Lo que se decidió al construirlo (0.89.0)

- **Ni un corchete a un cliente.** Hasta ahora el agente podía repetir «Atendemos en [dirección]» si alguien dejaba un espacio sin llenar. Ahora sabe que ese dato falta y no lo inventa (`UnfilledBlanks`), y una respuesta con corchetes no sale: se corrige y, si insiste, el chat pasa a una persona (`ReplyGuard`; en los comentarios queda para el equipo). Las preguntas y las respuestas rápidas del oficio que esperan un dato ni siquiera se crean (inteligencia.md §6.7).
- **Con el agente ya atendiendo,** las preguntas y respuestas no entran directo, porque lo que sabe no tiene borrador: esperan en «Por revisar» con la respuesta lista, y el final lo dice («10 en «Por revisar»») y lleva ahí. Lo demás espera en el borrador del estudio.
- **Un embudo con personas no viene elegido.** Es la única parte que se nota de una vez. Se cambia solo si la persona marca la casilla, que dice que cambian los nombres de las etapas y cada persona sigue en la suya. Uno con etapas propias no se cambia nunca.
- **Un dato vacío** queda como pregunta, salvo que esa parte de la ficha ya diga algo del negocio. Borrar un dato que venía de la ficha no la borra, y lo que la persona reescribe solo reemplaza lo que vio completo en la pantalla (`shown`).
- **Lo que alguien quitó no vuelve:** si se vuelve a aplicar, lo borrado a mano se dice («Se quitó antes») y no se agrega otra vez.
- **Deshacer algo que ya se publicó** lo quita del borrador del agente: los chats siguen igual hasta que alguien publique. Si antes de publicar se vuelve a aplicar, regresa lo mismo, sin repetirse.
- **Al empezar, «Dejarlo atendiendo» publica** lo del oficio, diciéndolo ahí mismo: si no, el agente quedaría respondiendo sin lo que la persona acaba de revisar.
- **La mesa, la habitación, el pedido y el cambio de talla los confirma una persona:** la agenda atiende una reserva a la vez por persona del equipo (no tiene cupos) y la app no hace cambios de producto.
- **Lo que cada oficio deja siempre a una persona.** Salud y estética: no opina de síntomas, resultados ni medicamentos, y una señal de urgencia va a urgencias antes que nada. Gimnasio: lesiones y corazón, y congelar o cancelar el plan. Veterinaria: nunca una dosis; una urgencia pasa de una vez. Tiendas: alergias, medidas, y lo que lleva gas,
  electricidad o estructura. Hotel: la reserva, y nunca pide la tarjeta por el chat ni dice si alguien está hospedado. Taller: no adivina la falla; con frenos o humo, que no lo mueva. Abogados y contadores: ni consejo ni pronóstico; una captura o un plazo que se vence pasa ya, y no confirma quién es cliente. Servicios del hogar: con gas o un corto, primero
  ponerse a salvo; el precio, después de ver.
- **Con empate no se sugiere ninguno,** salvo un servicio que además vende: una veterinaria con tienda es veterinaria.
- **«Estética y spa» también es de peluquerías, barberías y uñas:** se agenda y se cuida igual, y no hay un oficio aparte que los reciba. Por eso caben ocho servicios en la agenda.

## 6. «Lo que más te frena»

- **Arriba en «Cómo va» del agente,** y como punto en «Para hoy»: hasta tres renglones. «**32 chats** pasaron a tu equipo porque la IA no sabe **tus tiempos de entrega**», con **Contestar aquí** y «Ver los chats».
- **Contestar aquí** abre un campo con lo que respondió tu equipo en esos chats, si dijo lo mismo, para corregirlo y guardar. Queda como pregunta frecuente (o en la ficha, si es de ahí). Si dijo cosas distintas, muestra cada una con las veces que la dijo y no elige por ti.
- **Después ofrece comprobarlo:** «¿La probamos con 3 de esos chats?». Muestra lo que contestaría ahora a esas mismas preguntas, sin escribirle a nadie.
- **Y dice si sirvió:** «Desde que lo contestaste, 1 chat se pasó por esto; antes, 32 en 30 días».
- **Qué cuenta:** chats distintos de los últimos 30 días que la IA pasó por no saber o por no poder confirmar una cifra, los que le preguntó al equipo (0.87.0) y las preguntas que buscó y no encontró. No cuentan los que pidieron una persona, estaban molestos o ya compraban.
- **Cómo se agrupa:** cada noche, la IA (función `agent_frictions`, económica) junta los que son del mismo asunto y le pone un nombre corto; **la cuenta la hace el código**. Sin IA, agrupa por las mismas palabras. Mínimo 3 chats para mostrarlo.
- **Es la misma lista de preguntas del agente, ordenada por lo que cuesta:** no se crea otra. `ai_agent_questions` gana `theme`; lo nuevo del mismo asunto se suma a la pregunta que ya existe. Los chats no se copian en la pregunta: cada respuesta de la IA dice de qué asunto fue (`ai_agent_turns.friction_id`, ver 6.1).
- También entran, con su propio arreglo, dos frenos que no son de saber: una acción del agente que falla (0.87.0) y «9 personas pidieron cita y no había espacio», con el enlace a los horarios.

### 6.1 Lo que se decidió al construirlo (0.89.0)

El detalle de cómo se junta, se cuenta y se comprueba está en `inteligencia.md` §6.26.

- **El vínculo va en la respuesta de la IA, no en la pregunta.** El diseño pedía `chats` y `refs.conversations`. Con una copia, la cifra se desactualiza cuando se borra una persona, se unen dos contactos o se purga lo viejo. Con `friction_id` en el turno se cuenta en el momento, en una consulta: el renglón, «Para hoy», la pregunta y «Ver los chats» dicen lo mismo siempre.
- **Dice lo que pasó.** «32 chats pasaron a tu equipo» solo si todos pasaron. Si en alguno la IA preguntó o dijo que no sabía, dice «En 32 chats la IA se quedó sin respuesta».
- **La respuesta sugerida es lo que escribió tu equipo, tal cual.** La IA no la redacta ni la resume: así ninguna cifra es de ella. Solo cuenta lo que tu equipo dijo en los últimos 30 días.
- **«¿La probamos?» usa el agente que atiende hoy** y las pruebas de siempre (`inteligencia.md` §6.15), con lo que esas personas escribieron, sin sus nombres. Antes de empezar dice que tarda cerca de un minuto y que usa la IA del plan. No queda entre las pruebas del negocio.
- **Si sirvió, con periodos iguales:** doce días después de contestar se comparan con los doce de antes, nunca con treinta. Antes de una semana dice que es pronto. Si a pesar de contestarlo siguen quedando chats sin respuesta, vuelve a salir arriba y lleva a corregir lo que se le enseñó.
- **Corregirla es ahí mismo,** con lo que contestó mal a la vista, y cambia donde quedó: esa pregunta frecuente o esa regla. La hoja, la prueba y «si sirvió» miran lo que la
  IA sabe hoy, también si la corrigieron en «Lo que sabe». Si después de contestarla siguieron quedando chats sin respuesta, se mide otra vez desde la corrección y el renglón
  deja de pedir que la revises. Si la borraron, la hoja lo dice y la trae para enseñársela otra vez.
- **Sin espacio en la agenda cuenta personas, no chats,** y deja de contar a quien después encontró una hora o agendó. El dinero que se dice es un hecho («Cada cita vale $50.000»), no una estimación.
- **La acción que falla va de primera en «Cómo va»** y ya no sale además en «Para que responda mejor». En «Para hoy» conserva su punto de siempre, en rojo: no sale dos veces.
- **Lo que descartaste o dejaste para tu equipo no vuelve,** aunque lo sigan preguntando.
- **Con «Que me pregunte lo que no sabe» apagado,** se ve en «Cómo va» y no se pone en «Para hoy».
- **Contestar, ver los chats y probar son una sola hoja al lado** (`?freno=…`), encima de lo que se está viendo: se abre igual desde «Cómo va», «Te pregunta» y «Para hoy», y al volver de un chat sigue ahí. Quien no administra la bandeja abre los chats.
- **«Ver los horarios» llega a quien atiende ese servicio** y dice las dos salidas: más horas en su semana o sumar a otra persona.
- **El hallazgo «Tu agente pasa muchos chats por…» le deja el lugar en «Para hoy»:** hablaba de lo mismo con menos que hacer.

## 7. Lo que no entra

Que la app cambie o envíe algo sin aprobación; más de un aviso al día; comparar negocios entre sí; y un oficio escrito por la IA al momento (los quince se escriben y se revisan a mano).

## 8. Quién construye qué

Antes de empezar, en la rama base quedan `Home\Brief\{BriefSource, BriefPoint, BriefContext}` y el registro de fuentes, para que B y D sumen la suya en su propio archivo.

| Parte | Qué | Migraciones | Textos |
|---|---|---|---|
| **A** | §2: el resumen, la hoja del arreglo, los avisos y el asistente | `2027_11_20_8901xx` | `home-brief.json` |
| **B** | §3 y §4: estados, «dejó de correr» y la mejora de la semana | `2027_11_20_8902xx` | `flows-health.json` |
| **C** | §5: el motor, las pantallas y los quince oficios | `2027_11_20_8903xx` | `kits.json` |
| **D** | §6 | `2027_11_20_8904xx` | `agent-frictions.json` |
