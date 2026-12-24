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

- **Agente → Acciones → Nueva → «Buscar en una hoja».** Se elige la hoja y la pestaña, **por qué columna busca** («Producto», «Referencia») y **qué columnas puede decir**. Las demás no las ve: «Costo» o «Proveedor» quedan fuera y la
  pantalla lo dice.
- **La búsqueda la hace el código**, no la IA: sin acentos ni mayúsculas, primero lo igual, después lo que contiene todas las palabras. Devuelve hasta cinco filas; si hay más, dice cuántas y el agente pide un dato más. Si no hay ninguna,
  dice que no la encontró: nunca la más parecida como si fuera esa.
- Un precio que sale de la hoja cuenta como un dato del negocio para el revisor de respuestas, igual que el de la tienda.
- La hoja se recuerda cinco minutos («Un cambio se ve en cinco minutos») y hay «Leer ahora». Hasta 5.000 filas y 30 columnas; una más grande avisa.
- **Se prueba ahí mismo:** se escribe «cemento gris» y se ve qué encontró y qué diría.

### 2.4 El agente anota en tu hoja

«Anotar en una hoja»: un pedido, un reclamo, una reserva. Se dice qué datos pide y a qué columna va cada uno; la fecha, el nombre, el teléfono y el enlace del chat los pone la app. Se anota una vez aunque el cliente repita, y el
agente lo dice solo cuando ya quedó escrito.

## 3. Acciones listas para elegir

«Nueva acción» deja de ser un formulario en blanco: abre una lista con buscador. Cada una trae **los pasos para sacar la clave** (numerados, con el nombre exacto de cada botón de esa app), la llamada ya armada, lo que el agente
pide, un ejemplo de respuesta y **qué revisar si falla**, según lo que contestó.

| App | Lo que hace |
|---|---|
| Google Sheets | Buscar en una hoja; anotar en una hoja (§2) |
| Zapier, Make, n8n | Mandar los datos del chat a un flujo de esa app |
| Slack | Avisar en un canal |
| Airtable | Buscar un registro; crear un registro |
| HubSpot | Crear o actualizar un contacto; abrir un caso |
| Notion | Agregar una fila a una base |
| Trello | Crear una tarjeta |
| Otra app | Pegar un enlace MCP (§4) |
| Tu propio sistema | La acción en blanco de siempre |

- Son archivos (`resources/actions/<clave>.json`) con su prueba automática: dirección https, cada marca tiene su campo, los pasos no están vacíos, el ejemplo se lee con las rutas que declara. `LEEME.md` dice cómo agregar otra.
- **Se escriben leyendo la documentación oficial de cada app**, con el enlace en el archivo. Lo que la documentación no dice, no se pone.
- Una acción hecha desde una plantilla se puede cambiar toda, como cualquiera.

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
| `sheet_links` (`shl_`) | Una hoja en uso: para qué (`export`, `lookup`, `append`) y de qué, el archivo y la pestaña (por su número, no por su nombre), columnas con su título, filtros, estado (`on`, `off`, `broken`) y qué le pasó, última vez que se usó. En las de guardar, además: dónde está cada columna, desde cuándo entra algo y cuándo se intenta otra vez |
| `sheet_rows` | Una fila por registro guardado: a quién pertenece, si está pendiente, cuándo se escribió, si la persona la borró y la huella de lo último que se escribió (nunca el dato). Es la cola: lo pendiente se sabe aunque el proceso se caiga |
| `agent_apps` (`apg_`) | Una app conectada por enlace: nombre, dirección, cómo entra (nada, clave u OAuth), secretos cifrados, versión del protocolo, estado y última revisión |
| `ai_agent_actions` (cambia) | `type` (`http`, `sheet_lookup`, `sheet_append`, `mcp`) y `permission` (`alone`, `customer`, `team`). «Apagada» no se guarda ahí: es la acción en pausa (`status`), que así recuerda qué permiso tenía. La hoja o la app de cada una vive en su tabla, con la acción apuntando a ella |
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

| Parte | Qué | Migraciones | Textos |
|---|---|---|---|
| **A** (hecha) | §2.1 y §2.2: conectar Google Sheets, elegir o crear la hoja, «Guardar en una hoja» y sus avisos | `2027_11_21_9001xx` | `sheets.json` (ya existe: agrega lo tuyo) |
| **B** | §2.3, §2.4 y §3: el agente con hojas, la lista de acciones y sus plantillas | `2027_11_21_9002xx` | `action-gallery.json` |
| **C** | §4: el enlace MCP | `2027_11_21_9003xx` | `agent-apps.json` |
| **D** | §5 y §7: el permiso por cosa, la aprobación del equipo y nuestro conector | `2027_11_21_9004xx` | `action-permission.json` |
| **E** | §6: el código en el chat de la web | `2027_11_21_9005xx` | `chat-verify.json` |
