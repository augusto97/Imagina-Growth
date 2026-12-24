# Se conecta con lo que ya usas (0.90.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.90.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.90.0 |
|---|---|---|
| **Mis ventas y clientes en una hoja** | Se baja un archivo cada vez que se necesita | Los clientes interesados, las ventas y las citas caen solos en una hoja de Google, y la fila se corrige cuando algo cambia |
| **El agente no conoce mi lista de precios** | Hay que copiarla en la ficha, y se queda vieja | Busca en tu hoja en el momento y solo dice las columnas que marcaste |
| **Conectar otro programa** | Hay que escribir una llamada con su dirección, sus cabeceras y su cuerpo | Se elige de una lista (Zapier, Make, Airtable, HubSpot…), se pega la clave y se prueba |
| **Conectar una app que no está en la lista** | No se puede | Se pega su enlace (MCP) y se eligen las herramientas que el agente puede usar |
| **«Que la IA haga esto sola, pero esto me lo pregunte»** | Una acción se prende o se apaga | Cada cosa que el agente puede hacer dice si la usa sola, si le pide confirmación al cliente, si le pregunta a tu equipo o si está apagada |
| **Ver mis pedidos desde el chat de la web** | Pide el número del pedido y el correo con que se hizo | Llega un código al correo o al WhatsApp y, con él, el agente ya sabe quién es |
| **Pedirle a Claude o a ChatGPT que trabaje con mis clientes interesados** | Nuestro conector no tiene nada de leads ni de tareas | Los lista, los crea, los mueve de etapa, les deja una nota y anota la tarea |

**Reglas de todas:** nada de esto se prende solo al actualizar. Una clave se guarda cifrada y no se vuelve a mostrar. A otra app solo le llega lo que la persona marcó. Lo que contesta otra app es un dato, nunca una orden
(`UntrustedText`, 0.87.0). Las conexiones abiertas son tres, con este límite escrito: Google Sheets, las plantillas y el enlace MCP; lo que no quepa ahí entra por Zapier, no con un conector propio.

## 2. Google Sheets

### 2.1 Conectar

- **Conexiones → «Google Sheets» → Conectar.** Es la misma pantalla de Google de siempre, con un solo permiso: el que abre **las hojas que cree la app o que la persona elija**, y ninguna otra (`drive.file`, que Google clasifica
  como no sensible). La tarjeta lo dice así: «Solo vemos las hojas que tú elijas». Una cuenta de Google por negocio; se puede cambiar.
- **Una hoja nueva** la crea la app con un toque, ya con sus títulos, y queda el botón «Abrir la hoja». *Cambio: el plan era abrirla sola en otra pestaña; el navegador bloquea una ventana que se abre después de esperar a
  Google, y la persona se quedaría sin ver qué pasó.* **Una que ya existe** se elige en la ventana de Google (Picker). Esa ventana necesita una clave y el número del proyecto, que pone una vez quien administra la plataforma en
  **Plataforma → Ajustes → Google** (el número casi siempre sale solo del ID de cliente); mientras no estén, solo se ofrece crear la hoja, y a la plataforma le dice qué falta y dónde se saca. En el dominio propio de una agencia
  tampoco se ofrece: la clave solo sirve en la dirección de la plataforma.
- El permiso pedido va **sin sumar los otros** de esa cuenta (como el de las copias): la ficha temporal que recibe la ventana de Google solo abre esas hojas.
- **Cambiar de cuenta o desconectar** dice antes qué deja de llenarse. Al volver a conectar la misma cuenta, todo sigue solo con lo que pasó mientras tanto. Con otra, cada hoja dice de qué cuenta era y ofrece seguir en una
  nueva: la app ya no puede abrir las de antes.

### 2.2 «Guardar en una hoja»

- **Qué se puede guardar:** clientes interesados, ventas, citas, cobros por enlace, clientes nuevos y respuestas de un formulario, cada uno con el nombre que usa el negocio (su embudo, su formulario). Solo se ofrece lo que usa.
  **Siempre en una pestaña que hace la app:** en un archivo que ya existe agrega la suya y no escribe en las de la persona.
- **Se encuentra donde hace falta:** en Conexiones → Google Sheets y junto a «Descargar» en Leads, Clientes, Cobros, Agenda, el tablero de Ventas, los formularios del sitio, los resultados de una página de captura o de una ventana y
  los leads de anuncios, con lo de esa lista ya elegido. Solo lo ve quien administra el negocio: la hoja lleva a todos los clientes.
- **Tres pasos cortos:** qué guardar, en qué hoja (este sale solo si hay otra que elegir) y cómo queda. Se ve cómo queda antes de conectar Google, y al volver de Google sigue donde iba.
- **Se elige qué columnas** van y en qué orden, con las últimas cinco filas de verdad a la vista antes de guardar. «Traer también lo anterior»: nada, 30 días, 90 días o un año; se trae por detrás y la tarjeta dice cuánto lleva.
  Después, una columna nueva queda al final y la que se quita se queda allá como está; el orden lo cambia la persona en su hoja. **Si a un formulario le agregan una pregunta, su columna aparece sola** con la primera respuesta (hasta 30);
  la que se dejó por fuera no vuelve sola.
- **Una fila por cada uno, y se corrige sola:** si la cita se mueve o el cliente interesado pasa a «Ganado», cambia la misma fila. La primera columna es el código de cada uno; por él se encuentra la fila aunque la persona ordene, filtre o agregue
  filas y columnas suyas. **Lo que la persona escribe en sus columnas nunca se toca.** Una fila que borró no vuelve.
- **Las cifras son las de la app.** Si hay ventas en otra moneda, el valor va en la del negocio («Valor en COP») y al lado lo que se cobró en la suya. Una venta devuelta queda en cero, con lo devuelto en su columna; una
  que se borra en la tienda, también, y su estado lo dice.
- **Tarda un minuto.** Lo que cambió se junta y se escribe una vez por minuto en cada hoja (Google deja 300 escrituras por minuto en toda la plataforma).
- **Es una copia:** cambiar la hoja no cambia nada en la app, y la pantalla lo dice.
- **Si algo falla** (la hoja se borró, se quitó el permiso, falta una columna), se detiene solo esa hoja, no se pierde lo pendiente, y el aviso dice qué pasó y el botón que lo arregla: «Volver a conectar», «Crear otra hoja», «Elegir otra
  hoja», «Volver a poner la columna» o «Seguir sin ella». Si lo arreglan en la propia hoja, sigue sola. **Cambiarle el título a una columna no la detiene:** la app la reconoce por lo que tiene escrito y sigue con el título nuevo; solo
  pregunta si no puede estar segura.
- **Los avisos** le llegan a quien administra el negocio, uno por problema (cinco hojas sin permiso son un aviso, no cinco). Lo que falla del lado de la plataforma se le dice a la plataforma, no al negocio.
- **Hasta 20 hojas por negocio y 50.000 filas en cada una.** Al llenarse, «Seguir en una hoja nueva»: la llena sigue corrigiendo lo suyo y lo nuevo va a la otra, sin repetir a nadie.
- **Datos personales:** antes de prenderla dice «La hoja tendrá datos de tus clientes: cuida con quién la compartes». Si alguien pide que borren sus datos, su fila también se vacía, aunque la hoja esté en pausa; un pedido y un cobro
  se quedan con sus cifras y sin la persona, como en la app. Lo que el negocio escribió en sus propias columnas lo borra él.

### 2.3 El agente busca en tu hoja

- **Agente → Acciones → Nueva → «Buscar en una hoja».** Se elige la hoja y la pestaña, **por qué columna busca** («Producto», «Referencia»; hasta tres) y **qué columnas puede decir**. Las demás no las ve: «Costo» o «Proveedor» salen
  tachadas en las primeras filas, y la pantalla lo dice. Vienen marcadas **solo las que se sabe que son para el cliente** (nombre, precio, existencias, medida); una que la app no reconoce queda por fuera hasta que la persona la marque.
- **Una lista de precios de verdad.** Los títulos pueden estar debajo de un encabezado: la app encuentra la fila y se puede cambiar. Un nombre escrito una sola vez para varias filas (la celda combinada) vale para todas. Un precio se dice como
  está escrito, también si es texto. Dos columnas con el mismo título se distinguen por su letra.
- **La búsqueda la hace el código**, no la IA: sin acentos ni mayúsculas, primero lo igual, después lo que contiene todas las palabras. Devuelve hasta cinco filas; si hay más, dice cuántas y el agente pide un dato más. Si no hay ninguna,
  dice que no la encontró: nunca la más parecida como si fuera esa. Los nombres parecidos van aparte y **sin su precio**, para preguntar «¿te refieres a…?».
  Se dicen por su nombre aunque la referencia vaya primero en la hoja: «¿es V-101?» no le dice nada a un cliente.
- Un precio que sale de la hoja cuenta como un dato del negocio para el revisor de respuestas, igual que el de la tienda. Un texto de la hoja que le da órdenes a la IA se quita antes de que lo lea, y la prueba lo dice.
- La hoja se recuerda cinco minutos («Un cambio se ve en cinco minutos») y hay «Leer ahora». Cien chats a la vez son una sola lectura. Hasta 5.000 filas y 30 columnas; una más grande avisa.
- **Con Google caído se contesta con la copia de hace menos de una hora**, y el agente lo dice: «según la hoja de hace 12 minutos». *Se decidió así porque un cliente sin respuesta es peor que un precio con su hora.* Si quitaron el permiso o
  borraron la hoja, no: ahí la copia se borra.
- **Si la hoja cambia:** mover columnas, agregar otras o insertar filas arriba no rompe nada. Si una columna elegida ya no está (o ahora hay dos que se llaman igual), la acción se pausa **a la primera**, llega un aviso con qué pasó y el botón
  «Revisar las columnas» lleva al paso donde se elige la de ahora. Al volver a conectar la cuenta, las que se pausaron por el permiso vuelven solas.
- **Se prueba ahí mismo:** se escribe «cemento gris» y se ve un pedacito de chat con lo que encontró. Ese texto lo arma el código con los datos de la hoja, sin gastar en IA, y la pantalla explica qué hace el agente con eso. La prueba vale
  aunque no encuentre nada, si pudo leer la hoja.
- Buscar tiene su propio tope (60 por chat y hora), aparte del de las demás acciones: quien compara precios pregunta mucho.

### 2.4 El agente anota en tu hoja

- «Anotar en una hoja»: un pedido, un reclamo, una reserva. Se dice **qué va en cada columna**: algo que pregunta el agente, o lo que pone la app (la fecha, el nombre, el teléfono, el correo, el enlace del chat y un código). Lo que llena el
  negocio («Estado», «Total») queda en «Nada», y así viene propuesto. En una pestaña vacía se empieza con unas columnas ya pensadas, y la app escribe también los títulos.
- **Se anota una vez aunque el cliente repita:** lo mismo de la misma persona en 24 horas no se escribe otra vez, y el agente le dice que ya estaba, con su código. Si de verdad quiere otro igual, lo dice y se anota.
- **El agente lo dice solo cuando ya quedó escrito.** Cada fila lleva un código («AB12-CD34»); si no va en una columna de la persona, la app agrega «Código de registro» al final. Si Google se corta justo al escribir, se busca ese código en la
  hoja antes de contestar: está, no está y se intenta otra vez, o no se pudo mirar y así se dice.
- **Probarla son dos cosas, y elige la persona:** «Escribir una fila de prueba» (marcada «PRUEBA-…», con los botones «Abrir la hoja» y «Quitar la fila») o «Verla sin escribir». *Solo la primera deja activar la acción: es la única que comprueba
  que Google deja escribir ahí.* Desde la app solo se quita una fila de prueba.
- Un valor que empieza por «=» o «+57…» se escribe como texto, nunca como fórmula.
- **Si alguien pide que borren sus datos**, lo que el agente anotó de esa persona se vacía en la hoja (por su código, aunque la hayan ordenado). Si Google no deja, se repite; y si no se arregla solo, le llega a quien administra el negocio qué
  filas borrar a mano.

## 3. Acciones listas para elegir

«Nueva acción» deja de ser un formulario en blanco: abre una lista con buscador. Cada una trae **los pasos para sacar la clave** (numerados, con el nombre exacto de cada botón de esa app), la llamada ya armada, lo que el agente
pide, un ejemplo de respuesta y **qué revisar si falla**, según lo que contestó.

| App | Lo que hace |
|---|---|
| Google Sheets | Buscar en una hoja; anotar en una hoja (§2) |
| Zapier | Mandar los datos del chat a un Zap (nunca devuelve datos: la pantalla lo dice y ofrece «Otra app», que sí) |
| Make, n8n | Mandar los datos a un flujo; o consultarle algo, si el flujo contesta |
| Slack | Avisar en un canal |
| Airtable | Buscar un registro; crear un registro |
| HubSpot | Crear o actualizar un contacto; abrir un caso |
| Notion | Agregar una fila a una base |
| Trello | Crear una tarjeta |
| Otra app | Pegar un enlace MCP (§4) |
| Tu propio sistema | La acción en blanco de siempre |

- Son archivos (`resources/actions/<clave>.json`) con su prueba automática: dirección https, cada marca tiene su campo, los pasos no están vacíos, el ejemplo se lee con las rutas que declara. `LEEME.md` dice cómo agregar otra.
- **Se escriben leyendo la documentación oficial de cada app**, con el enlace en el archivo. Lo que la documentación no dice, no se pone.
- **Los tres pasos de todas:** conectar (los pasos y la clave), los datos (qué pregunta el agente, y a dónde va) y probar. Lo que se puede elegir se trae de esa app con su nombre (la tabla, el tablero, la lista, la etapa); si la clave no deja
  verlo, se escribe a mano.
- **Qué revisar si falla** sale de lo que contestó esa app, con el botón que lleva a donde se cambia: si Notion dice que no ve la base, la pantalla dice «Ábrela, toca «•••» arriba a la derecha, «Connections» y «+ Add connection»». Nunca un código.
- **La dirección de Zapier, Make, n8n o Slack es una clave:** se guarda cifrada y después solo se ve su dominio y cómo termina. Una clave guardada no sigue a una dirección de otro lugar: hay que pegarla otra vez.
- **El permiso con el que nacen:** las que consultan, «La usa sola»; las que cambian algo, «Pregunta al cliente». Una acción que solo manda algo dice «quedó enviado», no más de lo que se sabe.
- Una acción hecha desde una plantilla se puede cambiar toda, como cualquiera («Cambiarla a mano»): sigue diciendo qué revisar si falla mientras siga llamando a esa app.
- **Si se deja a medias:** la de una hoja se recuerda en esa pestaña del navegador, y por eso se puede ir a conectar Google y volver a donde iba. La de una app no, porque llevaría su clave.

## 4. Pegar un enlace MCP

*Un enlace MCP es la puerta que una app le abre a los asistentes de IA. Zapier, Make, n8n, Notion y muchas otras dan uno.*

- **Agente → Acciones → «Conectar otra app»** (o «Otra app (enlace MCP)» en la lista de acciones listas). Primero se elige cuál: Zapier, Make, n8n, Notion u «Otra app», y cada una dice de dónde se saca su enlace o su clave con los
  nombres de sus botones. Si la app pide una clave, sale el campo; si pide entrar con la cuenta, se abre su pantalla y vuelve a la nuestra. Con eso aparece **lo que sabe hacer, todo apagado**, con nombres en español. Hasta 10 apps por negocio.
- **Se prende cada una por separado**, diciendo con palabras propias «Cuándo la usa» (viene una propuesta), si solo consulta o cambia algo, y el permiso (§5). Hasta **15 prendidas** entre todas las apps: con más, el agente se confunde y cada
  respuesta cuesta más; la pantalla lo explica. Cuentan también para el tope de 20 acciones; las apagadas no.
- **Lo que dice la app de sí misma no se cree:** si una dice que solo consulta, la app propone «La usa sola»; si no lo dice, propone «Le pregunta a tu equipo». Decide la persona, y a la IA solo le llega lo que la persona escribió, nunca la
  descripción de la app.
- **Quién pone cada dato** se ve antes de prenderla: el agente, con lo que se hable en el chat; **la ficha del cliente** (su teléfono, su correo o su nombre: el agente ni lo escribe ni lo cambia, y así nadie consulta con el correo de otro); o
  siempre lo mismo (la lista de Trello, el tablero). Viene propuesto por cómo se llama el dato. Si la ficha no lo tiene, el agente se lo pide a la persona.
- **Si la app cambia una** (lo que hace, lo que pide o su nombre), queda en pausa y llega un aviso: «“Crear factura” cambió en Zapier: revísala para volver a usarla», con el antes y el después (§4.1). Se revisa cada día y cuando algo falla.
- **Lo que contesta** entra como un dato: limpio, hasta 8 KB, y sin imágenes ni archivos. Si no contesta en 15 segundos, el agente hace lo mismo que con cualquier acción que falla (0.87.0).
- **En «Pruébalo»**, las que consultan lo hacen de verdad; de las que cambian algo se ve qué se habría mandado, y en la app no pasa nada.
- **Desconectar** una app quita lo que hacía el agente con ella y borra su enlace y sus claves; si se entró con la cuenta, además se le dice a esa app que ese permiso ya no se usa. En la app no se borra nada.
- Se usa el cliente que ya trae `laravel/mcp` (habla la versión vigente del protocolo y las anteriores), **siempre por `SafeHttp`**: solo https, sin direcciones internas y sin seguir redirecciones.

### 4.1 Si cambió o se cayó

Lo anota un solo lugar, `AgentApps\Support\AppState`. Se compara siempre con **lo que aprobó la persona**, no con la última lista: así, muchos cambios chicos no pasan de a uno. `ToolChange` tiene la regla completa.

| Queda en pausa, con aviso | Sigue igual |
|---|---|
| Ya no está, o le cambiaron el nombre (si es la única nueva que dice y pide lo mismo, se reconoce y se ofrece seguir con ella) | Comas, tildes, mayúsculas, espacios y orden |
| Pide un dato obligatorio nuevo, o uno opcional pasó a obligatorio | Un dato opcional nuevo, u obligatorio que pasó a opcional |
| Ya no recibe un dato que se usaba, o ese dato cambió de tipo o perdió una opción | Una opción nueva |
| Decía que solo consulta y ya no lo dice, o ahora dice que cambia algo una que la persona tiene como que solo consulta | Su título |
| Dice otra cosa de sí misma o de un dato: en una que **cambia algo**, cualquier palabra distinta; en una que **consulta**, cuando quedan menos de la mitad de las palabras | Reescribir la ayuda de una consulta |

- **Volver a usarla:** de un toque cuando no hay nada que elegir. Si ahora pide un dato nuevo, dejó de decir que solo consulta o un dato fijo ya no sirve, hay que abrirla: alguien elige quién pone ese dato y con qué permiso queda. Si la app la
  deja como estaba, vuelve sola y se avisa; con el tope lleno, espera.
- **La que apagó una persona no se toca ni avisa.** Si la prende de nuevo, la ve como es ese día. Mientras un cliente confirma, si la app cambió la herramienta, no se hace con lo de antes: el chat pasa a una persona.
- **Una falla suelta no apaga la app.** La app se revisa en la cola; solo si tampoco contesta ahí, sus acciones descansan y llega **un** aviso por toda la app, no uno por acción. Se vuelve a intentar sola cada vez más espaciado (de 10 minutos a
  una hora si no contesta; hasta una vez al día si no nos deja entrar) y, cuando contesta, vuelve y se avisa. Sin nada prendido, no se molesta a nadie.
- **Un «no» de la app por los datos** no cuenta como falla: el agente le pide el dato al cliente. Si por eso mismo parece que la herramienta cambió, se mira su lista en el momento.
- **Una app lenta no frena los chats de los demás:** cada app usa la mitad de los procesos que contestan, y entre todas las que vienen lentas siempre queda uno libre. Quien no alcanza turno no llama a la app, y no cuenta como falla.

### 4.2 El enlace, la clave y la cuenta

- **El enlace también es una clave** (muchos la traen adentro): va cifrado con lo demás y lo único que se ve es de qué sitio es. Ninguno vuelve en una respuesta, en la auditoría, en un registro ni en un trabajo de la cola, y si la app repite
  su propio enlace o su clave al contestar, se quita antes de guardarlo o de dárselo a la IA. Para cambiar la clave no hay que volver a conectar: lo prendido sigue.
- **Lo que se pega se entiende:** el enlace, el enlace con la clave adentro, o solo la clave en Zapier (su enlace es siempre el mismo). El de prueba de n8n y los de antes (`/sse`) dicen cuál es el que sirve, y la misma app no se conecta dos veces.
- **Entrar con la cuenta** (OAuth 2.1 con PKCE): dónde se entra lo dice la app y se comprueba que hable de sí misma; lo que hace falta para terminar va cifrado en un `state` de un solo uso, ligado a la persona y al negocio, y vence. A medias no queda
  nada guardado. El permiso se renueva solo, una vez aunque lo pidan varios chats juntos, y nunca pisa uno más nuevo: si alguien vuelve a entrar mientras tanto,
  manda lo último, y lo que se leyó o falló con las claves de antes ya no cuenta. Volver a entrar es la misma app, con lo que tenía prendido.

### 4.3 Lo que se decidió al construirlo (0.90.0)

1. **«La ficha del cliente» y «siempre lo mismo»** no estaban en el diseño. Sin eso, el agente le preguntaba al cliente en qué lista de Trello guardarlo, y cualquiera podía consultar con el correo de otro.
2. **Una que solo consulta no ofrece «Le pide confirmación al cliente»** en una app: al confirmar se le mandaría tal cual todo lo que contestó la app, sin que el agente lo lea.
3. **La descripción de los datos sí le llega a la IA**, limpia, corta (140 letras) y como dicha por la app: sin ella no sabe qué escribir. La de la herramienta, no.
4. **No se exige probarla antes de prenderla**, como en una llamada propia: conectar ya comprueba que la app contesta, y probar una que cambia algo la haría de verdad.
5. **La app que está abierta va en la dirección** (`?app=…`): el aviso, el enlace a una acción y la vuelta de entrar con la cuenta abren la misma hoja.
6. **Si el proveedor de IA no entiende lo que pide una**, el agente contesta igual, sin lo de las apps (`LooseTools`), y «Apps conectadas» lo dice y pide revisar la última que se prendió. Un esquema raro no puede dejar a nadie sin respuesta.
7. **La que la app dice que «puede borrar»** se propone como que cambia algo, aunque no diga nada más, y la hoja lo avisa.

## 5. Un permiso por cada cosa que hace

En **Agente → Acciones** cada fila tiene el mismo selector, y vale igual para una acción propia, una hoja o una herramienta de otra app:

| Permiso | Qué pasa |
|---|---|
| **La usa sola** | Como hoy las que solo consultan |
| **Le pide confirmación al cliente** | Como hoy las que cambian algo: resumen y botones «Sí, confirmar» y «No» |
| **Le pregunta a tu equipo** | Le llega a tu equipo lo que quiere hacer, con sus datos: **Hacerlo**, **Cambiar algo** o **No**. El cliente lee que lo está confirmando |
| **Apagada** | No la tiene |

- **«Hacerlo» ejecuta exactamente lo que se vio**: los datos quedan guardados y la IA no los vuelve a escribir. Después el agente le cuenta al cliente cómo quedó (`SalesAgent::comeBack`, 0.87.0). «No» acepta un motivo corto y el agente lo dice con sus
  palabras. Sin respuesta a tiempo, el chat pasa a una persona, como en la 0.87.0.
- **También para lo que ya hacía y compromete al negocio:** dar un cupón, mandar un cobro, cancelar o mover una cita. Al actualizar quedan **como estaban**; la pantalla dice qué hace cada una hoy.
  Desde la 0.92.0 está ahí también **«Cotizar»**, que nace apagada: «La usa sola» pide además hasta cuánto (`docs/diseno/venta-en-el-chat.md` §2.5).
- **Dónde está (así quedó):** en Agente con IA → Cómo atiende → Acciones, arriba «Lo que ya sabe hacer» (esas cuatro) y abajo las acciones del negocio. El permiso se cambia en el momento, sin publicar, y es **el mismo para todos los agentes**. Prender o apagar el
  cupón y los cobros usa el interruptor que ya existía, en lo publicado y en el borrador, y queda en el historial de versiones. En Descuentos y en Cobros se ve el mismo permiso, con el enlace para cambiarlo.
- **La tarjeta del chat.** Muestra cada dato con su nombre y, si la acción lleva dinero, su moneda. «Cambiar algo» abre los mismos campos y los revisa como si los hubiera escrito la IA. El motivo del «No» es opcional: con él, la IA se lo dice al cliente; sin él, la
  tarjeta ofrece escribirle.
- **Se hace una sola vez y con lo último que se sabe.** Si dos personas tocan «Hacerlo», gana la primera y la otra ve quién lo hizo. Si el cliente escribió algo después de la petición, primero se muestra y hay que tocar otra vez. Al autorizar un cupón se vuelven a mirar el
  precio, las existencias y las reglas de descuento.
- **Lo que cambió mientras esperaba se dice, no se intenta:** la acción se borró, se apagó o ahora hace otra cosa; el cupón venció; la cita se movió; se desconectó la cuenta de cobro. La tarjeta lo dice aun sin tocarla y la petición sigue ahí, para arreglarlo o decir que no.
- **Si el chat se cierra, alguien lo toma o se apaga la IA ahí,** la petición se retira: no se hace nada, y quien llega tarde lee por qué.
- **Si la IA no puede contarle al cliente cómo quedó** (cerraron las 24 horas de WhatsApp, no hay cupo), la tarjeta deja la respuesta lista para que la mande una persona.
- **Si falla y nada cambió,** la petición sigue ahí con el motivo y se puede intentar otra vez. **Si no se sabe si alcanzó a hacerse,** no se repite: el chat pasa a quien lo autorizó, para que lo revise.
- **No insiste.** Lo mismo que alguien negó no se vuelve a pedir en 24 horas; con otros datos, la petición nueva reemplaza a la anterior; y si el cliente se arrepiente, se retira sola.
- **Cancelar o mover una cita:** lo que el cliente recupera se fija cuando lo pide, no cuando alguien contesta, y al mover valen las reglas del equipo. Un toque en los horarios que ofrece la IA también pide permiso. Los enlaces que el cliente tiene en su correo o en su
  recordatorio **siguen siendo suyos**: con ellos cancela o mueve sin preguntarle a nadie, con las reglas de la agenda.
- **No piden permiso:** comprar sin descuento, repetir un enlace de pago que el cliente ya tenía y pagar lo que falta de su propia cita.
- Una acción que cambia algo nunca queda en «La usa sola» sin que la persona lo elija, con un aviso de lo que significa.
- En una app, la que solo consulta tiene dos: «La usa sola» o «Le pregunta a tu equipo» (§4.3).

## 6. Comprobar quién es en el chat de la web

En WhatsApp el número dice quién es. En la web, no.

- **Se prende en Chat de la web → «Comprobar quién es».** Con eso, para ver sus pedidos, sus citas, sus paquetes o cambiar algo, el agente pide un código. Lo que no es de nadie en particular (precios, horarios, agendar) sigue igual, sin pedir nada.
- **El código no pasa por la IA.** El chat muestra una tarjeta: la persona escribe su correo o su WhatsApp, le llega un código de seis números, lo escribe en la tarjeta y el agente recibe solo «ya comprobó que es ella».
- **Siempre dice lo mismo, exista o no ese correo:** «Si tenemos ese correo, te llegó un código». Vence en 10 minutos, cinco intentos, tres envíos por hora.
- **Vale 24 horas en ese navegador** y se ve en el chat del equipo: «Comprobó su correo a las 10:42». El chat pasa al perfil de esa persona.
- Por correo funciona con el canal de correo del negocio. Por WhatsApp hace falta una plantilla de autenticación aprobada por Meta; la pantalla la pide y dice cuánto cuesta cada código.
- Con esto prendido, el número del pedido y el correo ya no bastan para ver un pedido; apagado, sigue como hoy.

**Lo que se decidió al construirlo** (el detalle técnico, en `docs/diseno/chat-web.md` §10):

- **Qué espera el código:** ver o cambiar pedidos, citas, paquetes, puntos y lo que falta por pagar; lo que la IA recuerda de esa persona, y las acciones propias que consultan con el correo o el teléfono de su ficha. El dueño puede marcar otras, como
  «Cancelar mi plan». Una función nueva del agente que nadie haya clasificado también espera: el descuido deja de más, no de menos.
- **Qué no:** precios, productos, horarios, comprar, cotizar y agendar. Tampoco lo que nació en ese mismo chat (la cita que acaba de agendar, el paquete que acaba de comprar): ahí ya recibió su enlace.
- **Entrar con la cuenta de la tienda no basta, ni llegar por un enlace de un correo.** Cualquiera puede abrir una cuenta con el correo de otra persona, y un correo se reenvía. El equipo sí ve con qué cuenta entró.
- **A un correo que no es de nadie no se le manda nada.** Así el chat no sirve para llenarle el correo a otra persona. Al visitante se le contesta lo mismo y en el mismo tiempo, porque buscar de quién es pasa después, en la cola. El equipo lo ve («Escribió
  j•••@correo.co y ningún contacto tiene ese dato») para ayudarle.
- **Un correo que está en varias fichas** abre la de la persona a la que le llegan sus pedidos, y el equipo ve que conviene confirmar con quién habla. No se une a nadie solo.
- **El chat pasa a su perfil y los perfiles no se unen.** En un mismo computador escribe más de una persona, así que solo pasa esta visita: lo que se escribió sin una pausa de más de 30 minutos. Lo de otro día se queda con el visitante. Si ya tenía un
  chat en esa web, se juntan en uno.
- **Desde ese momento el chat es suyo.** Solo lo abre el navegador donde lo comprobó. A las 24 horas deja de verse hasta que lo compruebe otra vez, y «Salir de este chat» lo cierra antes, para un computador prestado.
- **El equipo también lo pide** desde «Acciones» → «Comprobar quién es», con la IA apagada o en pausa: le llega un mensaje suyo con la tarjeta y se le avisa cuando termina. El perfil de al lado cambia solo al de esa persona.
- **Sin correo ni WhatsApp por donde mandarlo,** el agente dice que por ahí no puede dar esos datos y pasa el chat. La pantalla lo advierte al prenderlo, con el botón para conectar lo que falta.
- **Sin correo propio, el código sale por el de la plataforma con el nombre del negocio,** como las citas (`docs/avisos.md` §1): así casi cualquier negocio lo puede prender el mismo día.
- **La plantilla de WhatsApp se crea con un clic del dueño, nunca sola,** porque cada código cuesta. El texto lo escribe Meta. El formato es el de su documentación de plantillas de autenticación **[verificar con Meta]** con un número de verdad.
- **Con un plugin anterior al 0.1.31** no hay tarjeta: la persona escribe su correo y el código en el mensaje. Funciona igual y el código se tapa antes de guardarlo.
- **Actualizar no lo prende.**

## 7. Nuestro conector para Claude y ChatGPT

Se suman ocho herramientas: `list_leads`, `get_lead`, `create_lead`, `update_lead` (etapa, valor, responsable, ganado o perdido con motivo), `add_lead_note`, `list_tasks`, `create_task` y `complete_task`.

- Con los permisos `leads:read` y `leads:write`, y el rol de quien conectó: un asesor ve los suyos (`viewAllContacts`). Mover una etapa pasa por `ChangeLeadStage`: deja historia, dispara lo mismo que en el panel y se puede deshacer (10 minutos, quien lo movió).
- Teléfonos y correos salen tapados salvo que la persona haya dado el permiso de verlos, como en las otras herramientas. Cada una dice si lee o si cambia algo.
- **Agente con IA → Claude y ChatGPT** explica cómo se agrega, con ejemplos de qué pedirle según lo que esa persona puede hacer. Es la misma tarjeta de API e integraciones. *Aquí decía «Conectar con Claude o ChatGPT», que no cabe en el menú del estudio.* Presentarlo en los directorios de Claude, ChatGPT y Zapier lo hace el dueño después de publicar: `docs/guia-directorios.md` dice qué piden, con los
  textos listos.

**Lo que se decidió al construirlo** (el detalle, en `docs/api-publica.md` §11):

- **Un asesor también lo conecta.** Antes hacía falta ver los tableros. Ahora entra con lo suyo: sus leads, sus tareas y el agente. Las cifras y la configuración del negocio no se le abren, y un lead de otra persona o de otro negocio no existe para él.
- **Un permiso nuevo no se da solo.** Quien ya tenía Claude conectado sigue igual y, para tener los leads, lo desconecta y lo vuelve a conectar: la pantalla sale con su negocio elegido y lo nuevo marcado.
- **Lo que falta se pregunta después de hacerlo.** Ganar un lead sin valor o perderlo sin motivo se hace, como en el panel, y la herramienta devuelve la pregunta para la persona.
- **Lo que piden los directorios ya va puesto:** cada herramienta con su título y sus tres marcas, descripciones que dicen lo que hace sin darle órdenes al asistente (cómo trabajar va en las instrucciones del servidor), sin nombrar el plan del negocio, y un párrafo en la
  política de privacidad sobre lo que reciben Claude y ChatGPT.

## 8. Lo que no entra

- **Que un cambio en la hoja cambie la app.** La hoja es una copia; escribir en los dos lados termina en datos cruzados.
- **Excel de Microsoft.** Se decide si lo piden: casi todo se resuelve por Zapier o Make.
- **Un conector propio por cada programa** (contabilidad, inventario). Solo si varios clientes piden el mismo.
- **Un paso de hoja en las automatizaciones.** «Guardar en una hoja» cubre lo que más piden; las automatizaciones ya pueden llamar a otra app.
- **Archivos, imágenes y textos de ayuda de las apps MCP**, ni lo que una app pregunta a mitad de camino. Solo herramientas. La que pide un archivo o más de lo que cabe en un chat se ve, pero no se puede prender, y dice por qué.

## 9. Datos

| Tabla | Para qué |
|---|---|
| `sheet_links` (`shl_`) | Una hoja en uso: para qué (`export`, `lookup`, `append`) y de qué, el archivo y la pestaña (por su número, no por su nombre), columnas con su título, filtros, estado (`on`, `off`, `broken`) y qué le pasó, última vez que se usó. En las de guardar, además: dónde está cada columna, desde cuándo entra algo y cuándo se intenta otra vez |
| `sheet_rows` | Una fila por registro guardado: a quién pertenece, si está pendiente, cuándo se escribió, si la persona la borró y la huella de lo último que se escribió (nunca el dato). Es la cola: lo pendiente se sabe aunque el proceso se caiga |
| `agent_apps` (`apg_`) | Una app conectada por enlace: nombre, de qué sitio es, cómo entra (nada, clave o cuenta), el enlace y las claves cifrados, versión del protocolo, la lista de lo que sabe hacer, estado (`on`, `login`, `down`), qué le pasa y cuándo se revisó. Solo lo que se prende tiene fila en `ai_agent_actions`, que apunta aquí con `agent_app_id` |
| `ai_agent_actions` (cambia) | `type` (`http`, `sheet_lookup`, `sheet_append`, `mcp`) y `permission` (`alone`, `customer`, `team`). «Apagada» no se guarda ahí: es la acción en pausa (`status`), que así recuerda qué permiso tenía. La hoja o la app de cada una vive en su tabla, con la acción apuntando a ella. De una de la lista: `template` (cuál), `template_setup` (lo que eligió la persona, sin claves), `hidden_url` (la dirección que es una clave, cifrada) y `fail_hint` (qué contestó la app, para decir qué revisar) |
| `ai_agent_sheet_rows` (0.90.0) | Lo que el agente anotó en una hoja: de quién, en cuál, su código y la huella de lo que se escribió (nunca el dato). Con eso no se anota dos veces y se encuentra la fila si esa persona pide que la borren |
| `web_chat_checks` (`wcc_`) | Cada vez que se pide comprobar quién es y cada código: chat, contacto (o nadie), canal, el código en huella, intentos, vencimiento, cuándo se comprobó, hasta cuándo vale y desde qué mensaje ve el chat ese navegador |

Todas entran en la exportación, la unión y el borrado de una persona donde corresponda (`ContactTables`, `MoveContactData`, `DeleteContactData`), y sus claves nunca salen en una respuesta ni en un registro.

El permiso no trae tablas nuevas (migraciones `900401` y `900402`): una petición es una fila de `ai_team_questions` con `kind = approval` y lo que se quiere hacer cifrado en `proposal`; quién decidió queda en `ai_agent_action_runs.decided_by`, y el permiso del cupón, los
cobros y las citas, en `ai_agent_settings.permissions`.

## 10. Quién construye qué

El contrato común queda en la rama base antes de repartir, con sus pruebas (`tests/Feature/Agent/ActionRunnersTest.php`, `tests/Feature/Sheets`, `tests/Tenancy/SheetsTenancyTest.php`):

**Acciones** (`Intelligence\Ai\Agent`)
- `ai_agent_actions.type` y `.permission` (migración `900001`): las que existían quedan `http`, y con el permiso que ya tenían de hecho (la que consulta, `alone`; la que cambia algo, `customer`). `AgentAction::mode()` es el permiso, o `off`
  si está en pausa.
- **Un tipo = un `Runners\ActionRunner`** (etiqueta `igr.agent.action_runner`; el de siempre es `HttpRunner`): `type`, `schema` y `values` (qué pide y cómo se lee), `refuses` (un dato que no vale, antes de preguntarle a nadie), `summary` y `preview` (lo que se
  confirma y lo que se haría), `run` (**nunca lanza**: contesta `ActionOutcome`), `mustBeTested`, `system`, `check` (qué revisar si falla) y `present` (lo propio de su tipo para el panel; sin una consulta por fila). `FieldsRunner` trae
  hechos los campos de siempre. Un tipo sin quien lo haga no se ofrece ni se enciende.
- `Data\ActionCall` lleva los datos ya revisados, el chat, el contacto y el id de la ejecución (la clave para no repetir). `ActionOutcome` suma los motivos `auth`, `gone`, `changed`, `busy` y `refused` (este último es un «no con esos datos»: no
  cuenta como falla) y `note`: qué debe hacer la IA con ese resultado.
- `Tools\ActionTools` decide por el **permiso**, no por si cambia algo: `customer` pregunta con los botones de siempre (también una que consulta: al confirmar contesta con el dato), `team` pasa por `Support\TeamApproval`, que deja la
  petición y espera, y `alone` la hace. **Una que cambia algo y se hace sola** deja la ejecución `confirmed` antes de empezar, avisa una sola vez en el chat y no se repite con los mismos datos en 24 horas; si se corta, la limpieza de siempre pasa el chat
  a una persona. En «Pruébalo» nada cambia de verdad.
- **El permiso y quien lo da** (parte D). Una acción nueva se guarda con el suyo (`store`); después, `Actions\SetAgentPermission` es la única forma de cambiarlo, igual que el de lo que el agente ya sabía hacer (`Support\OwnThings`, con sus `Runners\Own` y los de `Bookings\Chat`): `GET agent/permissions` y
  `PUT agent/permissions/{aga_… | coupon | charge | cancel_appointment | reschedule_appointment | quote | open_case}` (cotizar, desde la 0.92.0; abrir un caso, desde la 0.93.0; las dos nacen apagadas). `TeamApproval::ask` deja la petición con lo que se va a hacer (`Support\ProposedAction`), `Actions\DecideApproval` la resuelve
  (`POST …/ai-question/{atq}/allow` y `…/deny`) y la IA lo cuenta por el camino de las preguntas al equipo.
- `Runners\ShowsCall` es para el tipo que sabe mostrar sus datos mejor que su esquema (un valor en pesos, la hora de una cita) o decir por qué ya no se puede hacer. Es opcional: sin él, la tarjeta muestra los datos de la acción y se cambian igual.
- En el panel, `features/agent/permissions`: `ActionPermission` (de una acción), `OwnThings` («Lo que ya sabe hacer») y `PermissionSelect`, el selector solo. La tarjeta es `features/inbox/ApprovalCard`.
- `Actions\SaveAgentAction::store(…)` guarda una de cualquier tipo (tope de 20, nombre corto único con `keyFor`, huella con `AgentAction::fingerprint`, vuelve a borrador si cambió lo que hace, vence las confirmaciones que esperaban, auditoría). `handle` y
  `PUT agent/actions/{id}` son solo para las llamadas (`http`).

**El agente con hojas y la lista de acciones** (parte B)
- `Sheets\Support\SheetCopy` es la copia de una pestaña (cinco minutos; una hora si Google no contesta; cifrada, hasta 512 KB), `SheetTable` la entiende (en qué fila están los títulos, celdas combinadas, columnas repetidas) y `SheetSearch` busca. Ninguna sabe
  de la IA: sirven para cualquier otra pantalla que lea una hoja.
- `Runners\SheetLookupRunner` y `SheetAppendRunner`. La hoja de una acción es su `SheetLink` (`subject = action`), y todo lo que sale pasa por `Sheets\SheetAnswer`: **una columna que no se marcó no llega a la IA, a la prueba, al historial ni a un error**. Una falla es
  `Sheets\SheetProblem`, con su texto y a qué paso lleva.
- La lista es `Gallery\ActionGallery` (lee y comprueba los archivos), `AppDraft` (de lo que se llenó a la llamada), `AppCall` (la manda) y `AppProblem` (de lo que contestó a qué revisar). En la base queda una acción `http` como las de siempre, con `template`.
- `Support\TriedActions` recuerda una hora la huella de lo que se acaba de probar: así se puede probar **antes** de guardar y activar de una vez.
- Lo que se sumó al contrato común, sin cambiar lo que ya usaba otra parte: `Runners\DoneOnce` (lo que ya quedó hecho contesta sin volver a preguntar), `Runners\AnswersFromCopy` (cuenta en el tope de búsquedas), `ActionOutcome::$found`, `$sure` (esperar no lo arregla:
  se pausa a la primera), `$hint` y `$link`; las variables `{{conversacion.enlace}}` y `{{fecha.hoy}}`; y `store(…, $alongside)`, que guarda la hoja junto con la acción.
- Todo con `ws.manageWorkspace`: `GET agent/action-gallery`; `GET agent/sheet-actions/table`, `POST agent/sheet-actions/search|note|unnote`, `POST agent/sheet-actions`, `PUT agent/sheet-actions/{aga}`, `POST agent/actions/{aga}/refresh` («Leer ahora»);
  `POST agent/app-actions/options|test`, `POST agent/app-actions` y `PUT agent/app-actions/{aga}`.
- En el panel, `features/agent/gallery`: `ActionStudio` es el cajón de «Nueva acción». `?nueva=1` abre la lista y `?nueva=<clave>`, una de ella; «Otra app» deja `?app=nueva`.

**Hojas** (módulo `Sheets`)
- `Contracts\SheetsApi` es **la única puerta** a Google Sheets: `connected`, `create`, `open`, `addTab`, `rows`, `columns` y `change`. Por dentro, `Google\GoogleSheetsApi`: cuenta los topes de Google antes de llamar (285 por minuto en toda la plataforma y 55 por
  cuenta; lo que corre solo usa hasta el 80 %), escribe textos como textos (nunca una fórmula) y una pestaña va por su número.
- Una falla es `Support\SheetsError` con su motivo, su texto y si hace falta que alguien haga algo (`needsSomeone`); `busy` trae cuántos segundos esperar.
- La cuenta es la conexión de Google con `subject = sheets` (`Support\SheetsConnection`), aparte de la de los anuncios y de los calendarios.
- `sheet_links` (migración `900002`, `Models\SheetLink`): `broke()` dice si es la primera vez (solo entonces se avisa) y `works()` la arregla sola, salvo que la haya apagado una persona.
- `GET sheets`, `GET sheets/files/{id}`, `GET sheets/files/{id}/tabs/{n}` y `POST sheets/files`, con `ws.manageWorkspace`; en el panel, `features/sheets/SheetChooser` (hoja y pestaña) y `useSheetPreview` (títulos y primeras filas).
- Las pruebas usan `Testing\FakeSheets::install()`: hojas en memoria que se comportan como las de verdad (la persona las ordena, les cambia el nombre, las borra) y fallas a pedido.
- **Lo que agregó la parte A al contrato** (sin cambiar lo que ya usaba otra parte): `glance` (los títulos y una columna entera en una sola lectura), `addColumns` (columnas al final de una pestaña que ya se usa),
  `SheetChanges::$looks` (cómo se ve cada columna de una fila agregada, también la que hoy va vacía) y `SheetsError::forPerson()` (el texto para quien está en la pantalla y puede tocar el botón otra vez). Una pestaña nace con diez
  columnas libres para la persona. En el panel, `SheetChooser` conserva sus propiedades y ahora trae «Elegir en tu Google» cuando la plataforma puso la clave.
- **«Guardar en una hoja»** es `Sheets\Exports`: los modelos avisan (`ExportEvents`), la cola es `sheet_rows` (`ExportQueue`), cada minuto `igr:sheets:write` pone una vuelta por hoja, por turnos entre negocios (`Jobs\WriteSheet`), y `SheetWriter` busca cada
  fila por su código, escribe hasta 500 de una vez y vuelve a mirar: si en ese segundo alguien ordenó la hoja o movió una columna, lo arregla ahí mismo. Una fila nueva se aparta en la base antes de mandarla, así un corte no la repite. Qué
  columnas hay y qué dice cada registro lo sabe su `Sources\…Source`; qué se hace cuando algo falla, `ExportProblems` (el texto y los botones) y `Actions\FixExport`. Cada noche `igr:sheets:write --sweep` corrige lo que cambió sin avisar.

**Otras apps** (módulo `AgentApps`, parte C)
- `Mcp\AppClient` habla con la app (`tools`, `call`) por `SafeHttp` y dentro de un solo `Deadline`; una falla es `AppError` con su motivo y si hace falta volver a entrar. `Support\AppConnection::use` lo usa con el permiso al día.
- Una acción `mcp` lleva en `request` lo que aprobó la persona: `{app: {name, service, auth}, tool, seen, labels, fill, change}`, y `fields` vacío. `Support\AppTool::of($action)` la lee; `McpRunner` la usa una vez; `Actions\SetAppTool` la prende y la apaga.
- `Support\AppLimits` cuida los topes desde donde se prenda (`AgentAction::saving`): también desde el selector de permisos o la lista de acciones.
- Lo que se sumó al contrato común: `Runners\LooseSchema` (sus herramientas van sin esquema estricto) y `Ai\Support\LooseTools`; `Runners\SaysWhyRefused` (decirle a la IA qué dato falta); el motivo `no_turn`; `ActionOutcome::UNSURE` (no se supo si
  quedó hecho); `ActionHealth::rest` y `wake` (descansan todas las de una app); y `summary` en la respuesta simulada de una que cambia algo.
- `GET agent/apps` (`ws.useInbox`); lo demás, `ws.manageWorkspace`: `GET agent/apps/{apg}`, `POST agent/apps`, `POST agent/apps/login`, `PUT|DELETE agent/apps/{apg}`, `POST agent/apps/{apg}/login|check` y `PUT agent/apps/{apg}/tools`. La vuelta de la cuenta es
  `/oauth/apps/callback`, y `/oauth/apps/client.json` dice quiénes somos.
- En el panel, `features/agent/apps`: `ConnectAppButton` y `useAppAddress().connect()` abren «Conectar otra app» desde cualquier parte (`?app=nueva`).
- Las pruebas usan `Testing\FakeMcpServer` (de las dos épocas del protocolo, por partes, lenta, que gotea o que cambia) y `Testing\FakeLogin`.

| Parte | Qué | Migraciones | Textos |
|---|---|---|---|
| **A** (hecha) | §2.1 y §2.2: conectar Google Sheets, elegir o crear la hoja, «Guardar en una hoja» y sus avisos | `2027_11_21_9001xx` | `sheets.json` (ya existe: agrega lo tuyo) |
| **B** (hecha) | §2.3, §2.4 y §3: el agente con hojas, la lista de acciones y sus plantillas | `2027_11_21_9002xx` | `action-gallery.json` |
| **C** | §4: el enlace MCP | `2027_11_21_9003xx` | `agent-apps.json` |
| **D** (hecha) | §5 y §7: el permiso por cosa, la aprobación del equipo y nuestro conector | `2027_11_21_9004xx` | `action-permission.json` |
| **E** | §6: el código en el chat de la web | `2027_11_21_9005xx` | `chat-verify.json` |
