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
- **Una hoja nueva** la crea la app con un toque, ya con sus títulos, y la abre en otra pestaña. **Una que ya existe** se elige en la ventana de Google (Picker). Esa ventana necesita una clave y el número del proyecto, que pone una vez
  quien administra la plataforma en **Plataforma → Ajustes → Google**; mientras no estén, solo se ofrece crear la hoja, y a la plataforma le dice qué falta y dónde se saca.
- El permiso pedido va **sin sumar los otros** de esa cuenta (como el de las copias): la ficha temporal que recibe la ventana de Google solo abre esas hojas.

### 2.2 «Guardar en una hoja»

- **Qué se puede guardar:** clientes interesados, ventas, citas, cobros por enlace, clientes nuevos y respuestas de un formulario. Cada cosa va a su hoja o a su pestaña.
- **Se elige qué columnas** van y en qué orden, con las últimas cinco filas de verdad a la vista antes de guardar. «Traer también lo anterior»: nada, 30 días, 90 días o un año.
- **Una fila por cada uno, y se corrige sola:** si la cita se mueve o el cliente interesado pasa a «Ganado», cambia la misma fila. La primera columna es el código de cada uno; por él se encuentra la fila aunque la persona ordene, filtre o agregue
  filas y columnas suyas. **Lo que la persona escribe en sus columnas nunca se toca.** Una fila que borró no vuelve.
- **Tarda un minuto.** Lo que cambió se junta y se escribe una vez por minuto en cada hoja (Google deja 300 escrituras por minuto en toda la plataforma).
- **Es una copia:** cambiar la hoja no cambia nada en la app, y la pantalla lo dice.
- **Si algo falla** (la hoja se borró, se quitó el permiso, se cambió el título de una columna), se detiene solo esa hoja, no se pierde lo pendiente, y el aviso dice qué pasó y el botón que lo arregla: «Volver a conectar», «Elegir otra hoja»,
  «Volver a poner la columna».
- **Datos personales:** antes de prenderla dice «La hoja tendrá datos de tus clientes: cuida con quién la compartes». Si alguien pide que borren sus datos, su fila también se vacía.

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

- **Agente → Acciones → Nueva → «Otra app (enlace MCP)».** Se pega el enlace. Si la app pide iniciar sesión, se abre su pantalla; si pide una clave, hay un campo para pegarla. Con eso aparecen **sus herramientas, todas apagadas**.
- **Se prende cada una por separado**, diciendo qué hace con palabras propias («Cuándo la usa»). Hasta **15 prendidas** entre todas las apps: con más, el agente se confunde y cada respuesta cuesta más; la pantalla lo explica.
- **Lo que dice la app de sí misma no se cree:** si una herramienta dice «solo lee», la app propone «La usa sola»; si no lo dice, propone «Le pregunta a tu equipo». Decide la persona.
- **Si la app cambia una herramienta** (su nombre, su descripción o lo que pide), queda en pausa y llega un aviso: «“Crear factura” cambió en Zapier: revísala para volver a usarla», con el antes y el después. Se revisa cada día y al usarla.
- **Lo que contesta** entra como un dato: limpio, hasta 8 KB, y sin imágenes ni archivos. Si no contesta en 15 segundos, el agente hace lo mismo que con cualquier acción que falla (0.87.0).
- Se usa el cliente que ya trae `laravel/mcp` (habla la versión vigente del protocolo y las anteriores), **siempre por `SafeHttp`**: solo https, sin direcciones internas y sin seguir redirecciones.

## 5. Un permiso por cada cosa que hace

En **Agente → Acciones** cada fila tiene el mismo selector, y vale igual para una acción propia, una hoja o una herramienta de otra app:

| Permiso | Qué pasa |
|---|---|
| **La usa sola** | Como hoy las que solo consultan |
| **Le pide confirmación al cliente** | Como hoy las que cambian algo: resumen y botones «Sí, confirmar» y «No» |
| **Le pregunta a tu equipo** | Le llega a tu equipo lo que quiere hacer, con sus datos: **Hacerlo**, **Cambiar algo** o **No**. El cliente lee que lo está confirmando |
| **Apagada** | No la tiene |

- **«Hacerlo» ejecuta exactamente lo que se vio**: los datos quedan guardados y la IA no los vuelve a escribir. Después el agente le cuenta al cliente cómo quedó (`SalesAgent::comeBack`, 0.87.0). «No» pide un motivo corto y el agente lo dice con sus
  palabras. Sin respuesta a tiempo, el chat pasa a una persona, como en la 0.87.0.
- **También para lo que ya hacía y compromete al negocio:** dar un cupón, mandar un cobro, cancelar o mover una cita. Al actualizar quedan **como estaban**; la pantalla dice qué hace cada una hoy.
- Una acción que cambia algo nunca queda en «La usa sola» sin que la persona lo elija, con un aviso de lo que significa.

## 6. Comprobar quién es en el chat de la web

En WhatsApp el número dice quién es. En la web, no.

- **Se prende en Chat de la web → «Comprobar quién es».** Con eso, para ver sus pedidos, sus citas, sus paquetes o cambiar algo, el agente pide un código. Lo que no es de nadie en particular (precios, horarios, agendar) sigue igual, sin pedir nada.
- **El código no pasa por la IA.** El chat muestra una tarjeta: la persona escribe su correo o su WhatsApp, le llega un código de seis números, lo escribe en la tarjeta y el agente recibe solo «ya comprobó que es ella».
- **Siempre dice lo mismo, exista o no ese correo:** «Si tenemos ese correo, te llegó un código». Vence en 10 minutos, cinco intentos, tres envíos por hora.
- **Vale 24 horas en ese navegador** y se ve en el chat del equipo: «Comprobó su correo a las 10:42». El chat pasa al perfil de esa persona.
- Por correo funciona con el canal de correo del negocio. Por WhatsApp hace falta una plantilla de autenticación aprobada por Meta; la pantalla la pide y dice cuánto cuesta cada código.
- Con esto prendido, el número del pedido y el correo ya no bastan para ver un pedido; apagado, sigue como hoy.

## 7. Nuestro conector para Claude y ChatGPT

Se suman ocho herramientas: `list_leads`, `get_lead`, `create_lead`, `update_lead` (etapa, valor, responsable, ganado o perdido con motivo), `add_lead_note`, `list_tasks`, `create_task` y `complete_task`.

- Con los permisos `leads:read` y `leads:write`, y el rol de quien conectó: un asesor ve los suyos (`viewAllContacts`). Mover una etapa pasa por `ChangeLeadStage`: deja historia, dispara lo mismo que en el panel y se puede deshacer.
- Teléfonos y correos salen tapados salvo que la persona haya dado el permiso de verlos, como en las otras herramientas. Cada una dice si lee o si cambia algo.
- **Agente → Conectar con Claude o ChatGPT** explica cómo se agrega, con ejemplos de qué pedirle. Presentarlo en los directorios de Claude, ChatGPT y Zapier lo hace el dueño después de publicar: `docs/guia-directorios.md` dice qué piden, con los
  textos listos.

## 8. Lo que no entra

- **Que un cambio en la hoja cambie la app.** La hoja es una copia; escribir en los dos lados termina en datos cruzados.
- **Excel de Microsoft.** Se decide si lo piden: casi todo se resuelve por Zapier o Make.
- **Un conector propio por cada programa** (contabilidad, inventario). Solo si varios clientes piden el mismo.
- **Un paso de hoja en las automatizaciones.** «Guardar en una hoja» cubre lo que más piden; las automatizaciones ya pueden llamar a otra app.
- **Archivos, imágenes y textos de ayuda de las apps MCP.** Solo herramientas.

## 9. Datos

| Tabla | Para qué |
|---|---|
| `sheet_links` (`shl_`) | Una hoja en uso: para qué (`export`, `lookup`, `append`) y de qué, el archivo y la pestaña (por su número, no por su nombre), columnas con su título, filtros, estado (`on`, `off`, `broken`) y qué le pasó, última vez que se usó |
| `sheet_rows` | Una fila por registro guardado: a quién pertenece, si está pendiente, cuándo se escribió, si la persona la borró. Es la cola: lo pendiente se sabe aunque el proceso se caiga |
| `agent_apps` (`apg_`) | Una app conectada por enlace: nombre, dirección, cómo entra (nada, clave u OAuth), secretos cifrados, versión del protocolo, estado y última revisión |
| `ai_agent_actions` (cambia) | `type` (`http`, `sheet_lookup`, `sheet_append`, `mcp`) y `permission` (`alone`, `customer`, `team`). «Apagada» no se guarda ahí: es la acción en pausa (`status`), que así recuerda qué permiso tenía. La hoja o la app de cada una vive en su tabla, con la acción apuntando a ella. De una de la lista: `template` (cuál), `template_setup` (lo que eligió la persona, sin claves), `hidden_url` (la dirección que es una clave, cifrada) y `fail_hint` (qué contestó la app, para decir qué revisar) |
| `ai_agent_sheet_rows` (0.90.0) | Lo que el agente anotó en una hoja: de quién, en cuál, su código y la huella de lo que se escribió (nunca el dato). Con eso no se anota dos veces y se encuentra la fila si esa persona pide que la borren |
| `web_chat_checks` (`wcc_`) | Un código enviado: chat, contacto (o nadie), canal, el código en huella, intentos, vencimiento y cuándo se comprobó |

Todas entran en la exportación, la unión y el borrado de una persona donde corresponda (`ContactTables`, `MoveContactData`, `DeleteContactData`), y sus claves nunca salen en una respuesta ni en un registro.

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
- `Tools\ActionTools` decide por el **permiso**, no por si cambia algo: `customer` pregunta con los botones de siempre (también una que consulta: al confirmar contesta con el dato), `team` pasa por `Support\TeamApproval` (por ahora dice que no se ha hecho;
  lo construye la parte D) y `alone` la hace. **Una que cambia algo y se hace sola** deja la ejecución `confirmed` antes de empezar, avisa una sola vez en el chat y no se repite con los mismos datos en 24 horas; si se corta, la limpieza de siempre pasa el chat
  a una persona. En «Pruébalo» nada cambia de verdad.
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

| Parte | Qué | Migraciones | Textos |
|---|---|---|---|
| **A** | §2.1 y §2.2: conectar Google Sheets, elegir o crear la hoja, «Guardar en una hoja» y sus avisos | `2027_11_21_9001xx` | `sheets.json` (ya existe: agrega lo tuyo) |
| **B** (hecha) | §2.3, §2.4 y §3: el agente con hojas, la lista de acciones y sus plantillas | `2027_11_21_9002xx` | `action-gallery.json` |
| **C** | §4: el enlace MCP | `2027_11_21_9003xx` | `agent-apps.json` |
| **D** | §5 y §7: el permiso por cosa, la aprobación del equipo y nuestro conector | `2027_11_21_9004xx` | `action-permission.json` |
| **E** | §6: el código en el chat de la web | `2027_11_21_9005xx` | `chat-verify.json` |
