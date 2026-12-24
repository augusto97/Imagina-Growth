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
| Dinero que se pierde ya | Chats que esperan (solo en el aviso: en el Inicio ya se ven arriba), pagos por revisar, cobros sin pagar, leads sin atender |
| Automatizaciones | La que no está enviando o dejó de correr (§3) y la mejora de la semana (§4) |
| Agente | Lo que más frena (§6), preguntas del agente sin contestar, algo aprendido por aprobar |
| Recomendaciones | Los hallazgos abiertos, como hoy (`OpenInsights`) |
| Estrategia por prender | La que más podría generar, solo si falta dinero generado |

**Orden:** primero lo que está perdiendo dinero ahora, después lo que puede traer más, después lo que mejora; y en cada uno, antes lo que falta conectar. Lo que se está perdiendo va por grupo (un pago por revisar o una automatización detenida, antes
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
- **Quien no puede aprobar** ve «Dejarla para aprobación»: le llega a quien administra, en la campana, con el enlace que la abre; y quien aprueba ve quién se la dejó.
- **Lo que no se entera:** si el punto viene de una fuente que no sabe que ya quedó hecho, no vuelve a salir en 30 días (salvo que cambie lo que propone).

**No pesa más que antes:** la lista completa son entre 40 y 56 consultas (30 a 60 ms), sin una por fila, y el Inicio, con la caché llena, hace entre 2 y 19 menos que en la 0.88.0 (medido con los negocios de ejemplo). La IA solo escribe cuando alguien abre el arreglo.

Guarda: `home_brief_states` (por persona y punto: cuándo se vio, cuándo y con qué cifra se avisó), `home_brief_notices` (por persona: qué día se le avisó, para que nunca sean dos) y `home_brief_fixes` (`hbf_`: por punto, lo que se preparó, quién la dejó para aprobación, quién la aprobó
y qué quedó). Los descartes siguen en `home_dismissals`.

## 3. El estado de cada automatización

### 3.1 Cuatro estados, en palabras

| Estado | Cuándo | Qué se ve |
|---|---|---|
| **Funcionando** | Entra gente a su ritmo y los mensajes salen | «12 personas esta semana» |
| **Por revisar** | Sale a medias: la mitad o más de quienes entran no recibe nada, o 1 de cada 5 mensajes falla (con 20 personas o más en 30 días) | El motivo principal: «18 de 30 no dieron permiso para WhatsApp ni correo» |
| **No está enviando** | Falla el canal, la plantilla o el otro sistema (lo de hoy), o **dejó de correr** | La causa y el botón que la arregla |
| **Esperando** | Nadie ha cumplido todavía lo que la inicia, y es normal | «Todavía no hay cumpleaños esta semana» |

Color y dibujo distintos para cada uno, y siempre con la palabra. Arriba de la lista: «6 funcionando · 1 no está enviando», y se filtra por estado. La misma franja sale dentro de la automatización.

### 3.2 «Dejó de correr»

- **Regla, con su propio ritmo:** con 14 días o más activa y 8 personas o más en los 60 días anteriores, se mira el hueco más largo que haya tenido entre una entrada y otra. Si lleva **más del doble de ese hueco** sin que entre nadie (y
  mínimo 3 días), dejó de correr. Una de cumpleaños con huecos de diez días no alarma a los doce; una de carritos que corre a diario sí, al cuarto día.
- **La causa, en este orden** (`FlowSilence`):
  1. El sitio no manda datos → «Tu web no manda datos desde el martes» y «Reconectar».
  2. Llegan datos, pero no lo que la inicia → «No ha llegado ningún carrito abandonado desde el 12 de diciembre» y qué revisar.
  3. Llega, pero nadie cumple las condiciones → «Llegaron 34 carritos y ninguno pasa tus condiciones: total mayor a $500.000» y «Ver las condiciones».
  4. Cumplen, pero ya habían pasado → «Esas 34 personas ya la recibieron y entra una sola vez por persona» y «Cambiarlo».
  5. El grupo quedó vacío → «El grupo «Clientes VIP» no tiene a nadie nuevo desde…».
  6. No se sabe → «No encontramos la causa» con «Hacer una prueba».
- Lo revisa `igr:flows:health` una vez al día por negocio (y al abrir la lista, con 10 minutos de caché). Avisa **una vez** a quienes administran, en la campana y en «Para hoy»; cuando vuelve a correr, el punto se quita solo.
- Pausada, en borrador o esperando a Meta no entra en esto.

Guarda: `flow_health` (una fila por automatización: estado, motivo, causa, desde cuándo, revisada, avisada). `FlowHealth::of()` reemplaza a `FlowAttention::of()` en la lista y lo usa por dentro.

## 4. Una mejora por semana

- **Una sola por negocio y por semana** (los lunes a la mañana), la que más mueve, con datos suficientes. Sale arriba de la lista de automatizaciones, en «Para hoy» y dentro de la automatización.
- Se ve **antes y después**: «Hoy el primer mensaje sale a las 6 horas. Con 1 hora…», y el recorrido con el cambio marcado. **Aplicar** publica el cambio; **Ver y ajustar** abre el borrador; **No, gracias** no lo vuelve a proponer.
- Reglas (`Flows\Suggestions\*`, cada una con su mínimo de datos y sin prometer resultados):

| Regla | Cuándo | Qué cambia |
|---|---|---|
| Falta el canal que leen | Solo manda correo y 4 de cada 10 que entran tienen permiso de WhatsApp | Agrega antes el WhatsApp de esa automatización |
| Un solo intento | Carrito, pago pendiente o cotización con un solo mensaje | Agrega el segundo, un día después |
| Llega tarde | El primer mensaje de un carrito sale después de 4 horas | Lo pasa a 1 hora |
| Regala el descuento | El cupón va en el primer mensaje | Lo deja solo en el último |
| Nadie abre | Menos de 15 % abre un correo con 100 envíos o más | Prueba otro asunto con la mitad (A/B), escrito por la IA |
| Mensaje que sobra | El último no logró nada en 100 envíos | Lo quita |
| Responden y nadie se entera | 5 personas o más respondieron y no hay paso que avise | Agrega el aviso al equipo |

- **No toca lo que alguien está editando:** si la automatización tiene un borrador sin publicar, la mejora espera.
- **Después dice cómo le fue,** a los 14 o 28 días, comparando el mismo tramo: «Desde el cambio compran 12 de cada 100; antes, 8». Con pocos datos, lo dice y espera. Si empeoró, ofrece volver a como estaba.

Guarda: `flow_suggestions` (`fsg_`: regla, cifras, versión base, cambio, estado, quién la aplicó y el resultado).

## 5. Negocio listo por oficio

### 5.1 Qué se ve

- **Al empezar,** después del tipo de negocio: «¿Cuál se parece más al tuyo?», con los oficios de ese tipo y «Ninguno de estos».
- **«Esto queda listo para que lo revises»:** una lista con casillas y lo que trae cada cosa a un toque: cómo habla el agente y qué hace; las situaciones que sabe manejar; las preguntas que hacen tus clientes; las etapas del embudo; las automatizaciones; las
  plantillas; las etiquetas y los datos que guarda de cada persona; los servicios de la agenda; las respuestas rápidas y las pruebas.
- **«Completa estos 7 datos»:** solo lo que nadie más sabe (precio desde, dirección, horario, medios de pago, tiempo de entrega…). Se escribe una vez y llena los espacios de todos los textos. Lo que se deje vacío queda como pregunta pendiente del agente.
- **Todo queda en borrador o apagado.** El último botón es «Probar al agente», no «Prender todo».
- **Para quien ya usa la app:** Configuración → Tu negocio → «Dejar todo listo para mi oficio». Solo agrega lo que falta («Ya tienes 4 de estas 6 etiquetas; se agregan 2») y **nunca cambia lo que ya escribiste**. «Deshacer» quita lo que se
  agregó y no se ha tocado, durante 7 días.

### 5.2 Los oficios

Quince para empezar: **clínica dental, estética y spa, consultorio médico, gimnasio, veterinaria; ropa y calzado, belleza y cuidado, hogar y ferretería; restaurante, hotel u hospedaje; academia o cursos; inmobiliaria; taller; abogados y
contadores; servicios del hogar.** Cada uno es un archivo `resources/kits/<clave>.json` con el mismo molde:

`name`, `icon`, `vertical`, `match` (palabras para sugerirlo), `blanks` (los datos que se piden: clave, pregunta, ejemplo, a qué parte de la ficha va), `agent` (tono, instrucciones por secciones), `procedures`, `faqs` (pregunta y respuesta con espacios), `pipeline` (solo si mejora
el de su tipo), `labels`, `fields`, `flows` (claves de la biblioteca), `templates` (claves de la galería), `services` (nombre y duración, sin precio), `quick_replies` y `tests`.

**Cómo se escribe:** español neutro, frases cortas, como hablaría esa persona con su cliente. Sin precios, horarios, marcas ni ciudades: van como espacio por llenar. Sin prometer resultados de salud, legales ni de dinero. Urgencias, quejas y casos delicados pasan a una
persona. Lo que cambia por país va en `mx` y `ve`.

### 5.3 Cómo se aplica

`Onboarding\Kits\{KitCatalog, KitPreview, ApplyKit, UndoKit}`. Cada parte usa la acción que ya existe (`SaveAgentProcedure`, `SaveQuickReply`, `SaveContactField`, `CreateFlowFromLibrary` sin activar, `ApplyVerticalDefaults` para el embudo…), en una transacción por parte: si una falla, las
demás quedan y se dice cuál faltó. Respeta los topes del plan y lo avisa antes («Tu plan permite 5 automatizaciones; quedan 3 en borrador»). Lo que ya existe se reconoce por su nombre, sin tildes ni mayúsculas.

Guarda: `business_kits` (`bkt_`: oficio, qué creó cada parte, los datos que se escribieron —cifrados—, quién, cuándo y si se deshizo).

**Prueba automática de cada archivo:** el molde completo, los largos que acepta cada cosa, que las claves de automatizaciones, plantillas y herramientas existan, que todo `[espacio]` esté declarado, y que no haya cifras de precio, horas ni marcas.

## 6. «Lo que más te frena»

- **Arriba en «Cómo va» del agente,** y como punto en «Para hoy»: hasta tres renglones. «**32 chats** se pasaron a tu equipo porque no sabe **tus tiempos de entrega**», con **Contestar aquí** y «Ver los chats».
- **Contestar aquí** abre un campo con lo que respondió tu equipo en esos chats, si dijo lo mismo, para corregirlo y guardar. Queda como pregunta frecuente (o en la ficha, si es de ahí).
- **Después ofrece comprobarlo:** «¿La probamos con 3 de esos chats?». Muestra lo que contestaría ahora a esas mismas preguntas, sin escribirle a nadie.
- **Y dice si sirvió:** «Desde que lo contestaste, 1 chat se pasó por esto; antes, 32 en 30 días».
- **Qué cuenta:** chats distintos de los últimos 30 días que la IA pasó por no saber o por no poder confirmar una cifra, los que le preguntó al equipo (0.87.0) y las preguntas que buscó y no encontró. No cuentan los que pidieron una persona, estaban molestos o ya compraban.
- **Cómo se agrupa:** cada noche, la IA (función `agent_frictions`, económica) junta los que son del mismo asunto y le pone un nombre corto; **la cuenta la hace el código**. Sin IA, agrupa por las mismas palabras. Mínimo 3 chats para mostrarlo.
- **Es la misma lista de preguntas del agente, ordenada por lo que cuesta:** no se crea otra. `ai_agent_questions` gana `theme`, `chats` y `refs.conversations`; lo nuevo del mismo asunto se suma a la pregunta que ya existe.
- También entran, con su propio arreglo, dos frenos que no son de saber: una acción del agente que falla (0.87.0) y «9 personas pidieron cita y no había espacio», con el enlace a los horarios.

## 7. Lo que no entra

Que la app cambie o envíe algo sin aprobación; más de un aviso al día; comparar negocios entre sí; y un oficio escrito por la IA al momento (los quince se escriben y se revisan a mano).

## 8. Quién construye qué

Antes de empezar, en la rama base quedan `Home\Brief\{BriefSource, BriefPoint, BriefContext}` y el registro de fuentes, para que B y D sumen la suya en su propio archivo.

| Parte | Qué | Migraciones | Textos |
|---|---|---|---|
| **A** | §2: el resumen, la hoja del arreglo, los avisos y el asistente | `2027_11_20_8901xx` | `home-brief.json` |
| **B** | §3 y §4: estados, «dejó de correr» y la mejora de la semana | `2027_11_20_8902xx` | `flows-health.json` |
| **C** | §5: el motor, las pantallas y cinco oficios (dental, ropa, restaurante, inmobiliaria, academia) | `2027_11_20_8903xx` | `kits.json` |
| **D** | §6, y los otros diez oficios con el mismo molde | `2027_11_20_8904xx` | `agent-frictions.json` |
