# Casos, PQR y centro de ayuda (0.91.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.91.0). Los nombres de los archivos son de `hub/`, salvo los del plugin (`connector/`).*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.91.0 |
|---|---|---|
| **Un reclamo que hay que averiguar** | Queda en el chat, en una nota y en la memoria de quien atendió | Se abre un caso con número, responsable y fecha límite; el chat se cierra y el caso sigue |
| **«¿En qué va mi reclamo?»** | Alguien busca el chat y pregunta | El agente contesta con el estado de verdad, y la persona lo ve en un enlace, sin crear cuenta |
| **Contestar a tiempo** | Se lleva en una hoja aparte, o no se lleva | La app avisa antes de que se venza y guarda lo que se respondió, con fecha y hora |
| **Un formulario de PQR en la web** | Hay que hacerlo con otro plugin y leerlo en el correo | Una página lista para enlazar y un bloque para la tienda; cada una llega como un caso |
| **Promociones a quien está reclamando** | Le llegan igual | Se detienen hasta que el caso se resuelva |
| **Las mismas preguntas de siempre** | Se contestan una por una | Una página de ayuda con buscador, hecha con lo que el agente ya sabe |

**Reglas de todas:** a quien resuelve todo en el chat no le cambia nada: «Casos» aparece con el primer caso. Nada se publica sin que una persona lo marque. La app **ayuda a cumplir** la ley (número, fecha y hora, seguimiento, plazo), pero
ningún texto promete que «cumple la ley»: eso lo revisa un abogado (lo que dice cada ley, en `docs/cumplimiento.md`).

## 2. El caso

### 2.1 Qué tiene

- **Un número** seguido por negocio, que empieza en 1001 y se dice fácil por teléfono: «caso 1042». Nunca se repite ni se borra.
- **De qué es:** solicitud, queja, reclamo, devolución, garantía o sugerencia. El negocio esconde los que no usa (uno de servicios no necesita «devolución»). Cambiarlo después no cambia el número ni la fecha en que entró.
- **Qué pasó**, el pedido, la cita o el servicio del que habla, las fotos y archivos, y por dónde entró (chat, formulario, agente, o una persona del equipo cuando llamaron o fueron al local).
- **Un responsable** (una persona o un equipo) y **una fecha límite**.
- **Cuatro estados:** recibido, en revisión, esperando y resuelto. «Esperando» dice a quién (al cliente o a otra empresa) y puede llevar un día para volver a mirarlo. Si se abrió por error se **anula** con un motivo: queda en el registro y no cuenta.
- **Su historia:** quién hizo qué y cuándo, las notas del equipo (el cliente no las ve) y todo lo que se le escribió al cliente. No se edita.

### 2.2 El plazo

- Se cuenta en **días hábiles del país** del negocio (`BusinessDays`), desde el día hábil siguiente. Viene en **15 para Colombia**, que es lo que da la Ley 1480 (art. 58, num. 5) para responder un reclamo, y en 10 para México y Venezuela, donde lo decide el negocio.
  Se cambia por tipo. En Colombia, poner más de 15 avisa lo que dice la ley.
- **Avisos** a quien lo tiene (o a su equipo): tres días hábiles antes, el día antes y al vencerse. Vencido sale en rojo y de primero en la lista, y en «Para hoy» (0.89.0).
- **«Esperando» no detiene el plazo**: la ley tampoco. La pantalla lo dice.
- **Más tiempo** solo se da contándoselo al cliente: se escribe el motivo y la fecha nueva, y le llega. Queda en la historia.

### 2.3 Abrirlo desde el chat

- **Acciones → «Abrir un caso»** (el menú de la 0.79.0). «De qué es» y «Qué pasó» vienen **escritos por la IA** con lo que se habló, y las fotos del cliente ya marcadas; se corrige y se abre. Sin IA, el campo trae el último mensaje del cliente. Menos de 20 segundos.
- **Al cliente le llega en el mismo chat:** «Abrimos tu caso 1042 el 24 de diciembre a las 3:15 p. m. Te respondemos a más tardar el 19 de enero. Aquí ves en qué va: (enlace)». Antes de abrirlo se ve el mensaje tal como sale, y se puede no mandar.
- **El chat sigue su camino:** se puede cerrar. Mientras el caso esté abierto, el chat y el perfil llevan una franja: «Caso 1042 · En revisión · hasta el 19 de enero».
- También se abre desde el perfil y desde «Casos», para quien llamó o fue al local.

### 2.4 Atenderlo

- **Se abre a un lado, sobre el chat o sobre la lista**, sin perder dónde estaba la persona. Arriba, el estado, el plazo y el responsable; en el medio, qué pasó, los archivos, los pasos y la historia; abajo, dónde escribir.
- **Se escribe para el equipo o para el cliente**, y se distingue de lejos (la nota es ámbar, como en el chat). Lo del cliente sale por donde se le pueda escribir hoy: el chat si está abierto; si no, la plantilla «Novedad de tu caso»; si no, el correo. La pantalla dice
  por dónde va a salir **antes** de mandarlo, y si no hay por dónde, qué hacer. Siempre queda en la página del caso.
- **Resolver pide una respuesta**: qué se decidió y por qué. Es lo que lee el cliente. La IA propone el texto con la historia del caso, sin prometer nada que no esté escrito ahí.
- **Una lista de pasos** para las devoluciones y las garantías: recibir el producto, revisarlo, devolver el dinero o cambiarlo. Viene una propuesta, se cambia en los ajustes y cada paso se marca con un toque. El cliente ve en qué paso va.
- **Al lado, la política del negocio** sobre cambios y devoluciones (lo que ya está en la ficha del agente), para que todos respondan lo mismo.
- **Volver a abrirlo:** durante siete días, el cliente puede decir «No quedó resuelto» en su página, y si escribe al chat por lo mismo, la franja y el agente ofrecen reabrirlo. Conserva el número. Después de siete días se abre uno nuevo que dice de cuál viene.
- **La evidencia:** «Descargar el caso» en PDF y «Descargar el registro» en una hoja (número, fecha y hora de entrada, tipo, plazo, fecha de la respuesta). Es lo que se necesita si alguien pregunta.

### 2.5 La lista

**Conversaciones → Casos.** Primero lo vencido, después lo que se vence antes. Filtros: míos, sin responsable, por vencerse, vencidos, esperando, resueltos; buscador por número, nombre, teléfono o pedido. Arriba, cuatro cifras del periodo: abiertos, resueltos, respondidos a
tiempo y días que tardan. En el celular, tarjetas. Quién ve qué es igual que en los chats.

### 2.6 Sin promociones mientras reclama

Quien tiene abierta una queja, un reclamo, una devolución o una garantía **no recibe campañas ni automatizaciones de venta** hasta que se resuelva; los avisos de su pedido y de su cita siguen. Viene prendido y se apaga en los ajustes. La revisión de
una campaña dice cuántas personas quedan por fuera por esto.

**Cómo quedó.** La regla vive en un solo lugar, `SendPolicy` (paso 4c, motivo `open_case`: «Tiene un reclamo abierto: no recibe promociones hasta que se resuelva»), y por eso vale igual para una campaña, una automatización, «Escribirles uno a uno», los avisos del navegador
de promoción, una llamada para vender y el seguimiento de venta del agente. El motivo se lee en la revisión y en el informe de la campaña, en el mensaje, en el chat, en las reseñas y en la ficha de la persona, junto a los canales por los que se le puede escribir.

- **Se niega, no se aplaza.** Una promoción que esperara a que se resuelva el caso saldría semanas después, fuera de contexto. Lo que ya estaba en la fila por el horario o por el cupo se mira otra vez justo antes de salir: si el caso sigue abierto, se cierra con ese motivo y
  devuelve el cupo; si ya se resolvió, sale normal. Una automatización que ya estaba esperando no manda ese mensaje, sigue su recorrido y el siguiente se decide solo.
- **Sigue saliendo:** lo de su pedido y su cita, la novedad del caso, lo que se le contesta en el chat y el recordatorio de un cobro, que no es una promoción. También la automatización que empieza porque **se abrió o cambió un caso**, o porque a su caso **le falta poco para vencerse** (0.93.0): le habla de ese caso, y con la regla nunca
  saldría. La que empieza porque se resolvió uno (pedir una reseña, por ejemplo) sí espera si todavía reclama por otro.
- **Una reseña no se pide mientras reclama**, tampoco si el negocio la marcó como un aviso del pedido. El cupón de cumpleaños es una promoción: no sale.
- **No cuesta una consulta por persona.** La ficha lleva anotado si tiene un caso abierto (`contacts.case_open`: 0 no, 1 una solicitud o una sugerencia, 2 un reclamo). Solo lo escribe `CaseMark`, contando otra vez sus casos en una sola sentencia cuando uno se abre, cambia de
  estado o de tipo o pasa a otra persona, al unir o separar fichas y al borrar sus datos; cada noche `igr:cases:marks` corrige lo que haya quedado mal. Una campaña de 50.000 personas no pregunta por los casos, y un negocio sin casos no gasta nada.
- **Una automatización que no le escribió a quien reclama no está fallando:** su salud no lo cuenta (`FlowDelivery`).

### 2.7 Como quedó hecho en el panel (0.91.0)

**Dónde está**
- «Casos» entra al menú con el primero, o antes si se prende en sus ajustes, si el formulario está abierto o si el agente los abre (0.93.0). Mientras tanto, «Casos» y «Ajustes de los casos» se encuentran con el buscador (⌘K, también escribiendo «reclamo», «queja» o «garantía») y hay una tarjeta en Bandeja → Ajustes.
- «Abrir un caso» es la última de «Acciones» del chat (y `/caso`, que ninguna respuesta rápida puede usar), y está en el «…» de la ficha de la persona y en la lista. En el buscador sale solo si el negocio ya los usa.
- En el chat y en la ficha, el apartado «Casos» solo sale si esa persona tiene alguno. Si ya se le respondió y volvió a escribir, la franja pregunta si es por lo mismo.
- El caso abierto va en la dirección (`casos?caso=…` o `bandeja/{chat}?caso=…`): se le puede mandar a alguien del equipo, y «Atrás» lo cierra.

**Abrirlo**
- Lo que se llena va a un lado y **el mensaje que le va a llegar, al otro, siempre a la vista** con su fecha y por dónde le llega (en el celular, al final). Si la fecha depende de qué es, lo dice hasta que se elija.
- **«Qué pasó» es para el equipo:** no sale en la página del cliente, salvo que lo haya escrito la persona o se lo haya confirmado al agente (§4). Los archivos sí los ve. La ventana dice las dos cosas.
- **Sin IA** no trae solo el último mensaje: trae los seguidos, sin el saludo, y el pedido que nombró ya viene elegido.
- Si ya tiene uno abierto, o uno que se respondió hace poco, lo dice arriba antes de abrir otro.
- Se puede escribir cuándo lo dijo de verdad (llamó ayer): el plazo cuenta desde ahí.

**Atenderlo**
- **Dos puertas para escribir,** «Escribirle a Ana» y «Nota para el equipo», y nunca las dos abiertas: cada una con su color, su borrador, su botón («Enviarle a Ana», «Guardar la nota») y lo que le va a pasar a lo escrito.
- **Si el cliente agrega algo mientras se escribe, no se manda:** se muestra lo nuevo y lo escrito queda. Lo mismo al resolver, dar más tiempo o pasarlo.
- **Resolver no deja mandar la sola frase de arranque.** Los pasos sin marcar se dicen, y se puede responder de todas formas.
- **Uno sin nadie a cargo se toma de un toque.** Si quien lo tenía ya no atiende, se dice al lado de su nombre y en la lista.
- **Volver a abrirlo** empieza un plazo nuevo con los mismos días. Lo que escribe el equipo ahí le llega al cliente.
- **La hoja y la lista se ponen al día solas** (`case.updated`) cuando otra persona, el cliente o el agente lo mueven.

**La lista y las cifras**
- El título sale de lo que se escribió o, si no, de «Qué pasó» sin el saludo («Hola, buenos días»). «Nuevo» es el que llegó solo (por la página, por el agente o desde otro sistema) y nadie ha abierto; «Agregó algo», el que tiene algo sin leer, lo haya escrito en su página o se lo haya dicho al agente: al abrir el caso sale de primero.
- Un número que escribió la persona y no se encontró se llama «ref.», no «pedido».
- Los días que tardan son hábiles y se guardan al resolver (`took`): si después cambia el país o un festivo, la cifra no se mueve. Si todos se resolvieron el día en que llegaron, dice «El mismo día».

**Los avisos** (`docs/avisos.md`): a quien lo tiene; si no, a su equipo; si no, a quien administra. Cada persona elige en «Mis avisos → Casos» por dónde y si quiere los de todo el negocio o solo los suyos. El grupo sale cuando el negocio usa casos.

**Los ajustes** son dos pestañas con su propia dirección y su propio «Guardar»: «Cómo los atiendes» (`casos/ajustes`) y «Tu página para recibirlos» (`casos/formulario`, §5).
- Los casos nuevos le quedan **a una persona o a un equipo**, no a los dos; sin elegir, a quien abre cada uno, y los que llegan solos esperan a que alguien los tome. «Devolución» viene apagada si no hay una tienda conectada.
- Un paso vacío no se guarda. Los casos que ya están abiertos conservan sus pasos y su fecha.
- En Colombia, más de 15 días avisa lo que dice la ley y deja guardar: la última palabra es del negocio.
- Si no hay por dónde avisarle a un cliente que no escribió hace poco, lo dice y lleva a arreglarlo.

**La evidencia**
- El PDF sale de dos formas: **«Para entregar»**, sin las notas ni los nombres del equipo, y **«Completo»**, que dice arriba que es de uso interno. Los dos dicen si «Qué pasó» lo escribió el cliente, el agente con IA o el equipo.
- El registro en hoja lleva todos los que entraron en el periodo, también los anulados, y ningún texto se lee como fórmula. Bajar cualquiera de los dos queda en el registro de actividad.
- El teléfono y el correo salen completos solo para quien puede exportar contactos, igual que en el resto de la app.

### 2.8 En «Para hoy» (0.91.0)

- **Un solo punto por los casos** (`Cases\Brief\CaseBriefSource`), entre lo que hace perder un cliente: después de los pagos por revisar y antes de una automatización detenida. «3 casos se vencieron sin resolver», con la fecha del más viejo. Si además hay de hoy, lo dice ahí mismo
  («Hoy se vencen 2 más»); si no hay ninguno vencido, el punto es el de hoy («2 casos se vencen hoy»).
- **La cifra es la de la lista que abre** (`casos?estado=late` o `soon`), con los que ve cada quien. Si es uno solo, lo abre de una vez.
- No se puede quitar de la lista: se va al responder o al dar más tiempo. Sale también en el resumen de la mañana, con las reglas de siempre (una vez, y otra si empeora o si pasa una semana). Los avisos de cada caso a quien lo tiene (`docs/avisos.md`) no cambian.

## 3. El agente y los casos

**Se publica en la 0.93.0** (la 0.91.0 y la 0.92.0, que ya sirven completas sin esto, no lo esperan).

- **«Abrir casos» es una habilidad más**, apagada al actualizar. Al prenderla se escribe cuándo («Cuando reclama por algo que no se puede resolver en el chat: algo dañado, un cobro equivocado, un servicio mal hecho») y a quién le llega.
- **Primero intenta ayudar.** Si toca abrirlo, pregunta lo que falte (qué pasó, qué pedido, una foto), dice el resumen y pide un sí. **Nunca dice que lo abrió si no quedó abierto**, y no promete reembolsos, cambios ni compensaciones: dice que el equipo lo revisa y para cuándo.
- **«¿En qué va mi caso?»** lo contesta con el estado, el paso y la fecha de verdad, nunca con las notas del equipo. En WhatsApp el número dice quién es; en el chat de la web, solo después del código de la 0.90.0. Sin código, manda el enlace al contacto con que se abrió.
- **Agrega** lo que la persona mande (una foto, un número de guía) al caso abierto, y **lo reabre** si dice que no quedó resuelto dentro de los siete días.
- **Automatizaciones:** «Se abrió un caso» y «Se resolvió un caso», con su tipo, para arrancar un flujo. Y para los grupos de clientes: «tiene un caso abierto», «abrió un caso en los últimos N días».
- **Webhooks y API:** abierto, cambió y resuelto; leer y crear casos. El contrato de eventos sube a la versión 25.

### 3.1 Como quedó el agente (0.93.0)

Los disparadores de las automatizaciones y los eventos salieron en la 0.91.0. En la 0.93.0 sale lo del agente. Los grupos de clientes, los casos en la API y la cifra «terminó en un caso» del informe del agente salieron en la 0.94.0 (§3.2).

**Prenderlo**
- Está en **Agente → Cómo atiende → Acciones**, en «Lo que ya sabe hacer», como **«Abrir un caso»**, con el permiso de la 0.90.0: lo abre solo, le pide el sí al cliente, le pregunta al equipo o está apagado. **Viene apagado**, y el dueño elige
  cuál de los otros tres. En Habilidades hay una línea que dice cómo está y lleva ahí: no es otro interruptor.
- Al prenderlo, una sola ventana pregunta **cuándo** (con las palabras del negocio; vacío, las de siempre) y **a quién le llegan**. Lo segundo es el mismo ajuste de Casos → Ajustes, así que vale también para los que llegan por la página. Si las quejas pasan hoy derecho a una
  persona, lo dice ahí: en esos chats el agente no alcanza a abrir nada.
- Con el agente abriendo casos, «Casos» sale en el menú antes del primero. Al copiar un agente a otro negocio, no viaja prendido: promete una respuesta con fecha que ese negocio no ha ofrecido.

**Lo que hace en el chat**
- **Lo que se confirma es lo que se registra.** Con «Le pide confirmación al cliente», debajo de la respuesta va siempre el resumen (de qué es, qué pasó, el pedido o la cita, cuántas fotos y para cuándo) con «Sí» y «No», aunque la IA no lo escriba. Se abre eso, y no lo que la
  IA redacte después. Tocarlo dos veces es un solo caso; si cambia de idea, no se abre nada.
- **«Qué pasó» va en primera persona**, porque la persona lo lee antes de decir que sí y queda en su página («Nos contaste»). Si lo autorizó el equipo o se abrió solo, la persona no lo leyó: su página dice «Abrimos tu caso» y no muestra ese texto. El caso en el panel y el
  PDF dicen si lo confirmó (`reads`). Si el equipo corrige el texto, la página muestra el corregido y el caso deja de decir que lo confirmó.
- **Su respuesta es el aviso del caso:** lleva el número, la fecha y el enlace aunque la IA no los escriba. Si esa respuesta no sale (la persona escribió otra vez, se cortó la red), lo cuenta en la siguiente y, si no hay siguiente, lo manda el reloj de los casos.
- **Lo mismo no se abre dos veces.** Si los dos dicen de qué pedido, cita o factura son, es el mismo caso cuando ese dato es el mismo, sea del tipo que sea: abrió un reclamo y ahora pide la devolución. Si a uno le falta ese dato, cuando es del mismo tipo en ese chat o en el
  mismo día. Si la persona dice que es otra cosa, se abre. Hasta tres al día por persona; después sigue alguien del equipo.
- **Un pedido solo se enlaza si es de esa persona.** El de otra queda escrito como lo dijo, sin comprobar, y la IA no le dice de quién es ni si existe.
- **Una cifra que nadie dijo no entra al caso:** ni un valor ni un número de pedido. La IA la quita o la pregunta.
- **Sumar una foto, un dato o reabrirlo no pide permiso:** el caso ya existe y es de esa persona. Reabrir sirve los mismos siete días de su página.
- **«¿En qué va?»** dice lo que la persona ve en su página: el estado, los pasos hechos, lo que el equipo le escribió y la fecha. Las notas del equipo, quién lo lleva y para cuándo lo van a mirar no llegan a la IA, así que no hay forma de sacárselas. Uno que alguien abrió en la
  página pública con ese teléfono, sin comprobarlo, solo dice en qué va.
- **En el chat de la web**, sin comprobar quién es, ve solo los que nacieron en ese chat. Para otro pide el número y el correo o el WhatsApp con que se abrió, contesta lo mismo exista o no, y el enlace llega allá. Al comprobar quién es, el caso que abrió ahí pasa a su nombre.
- **«Pruébalo» y los casos de prueba** muestran el resumen y lo que haría, sin crear nada.

**Lo que nunca dice** (`Chat\CaseClaims`, cada frase con su prueba)
- Que abrió, registró o radicó un caso que no quedó abierto, o un número que no es de un caso suyo.
- Que le van a devolver la plata, cambiar el producto, repetir el servicio o darle algo por las molestias, si nadie del equipo lo dijo. Contar la política del negocio cuando preguntan por ella sí se puede.
- Otra fecha que la del caso o la que dio el equipo en ese chat («mañana te contestan») o que tiene derecho a una devolución o a un cambio. Quién tiene la razón y qué dice la ley tampoco los dice: eso va en sus instrucciones.
- Si lo escribe, se le pide que lo corrija una vez; si insiste, sale en su lugar algo cierto («Tu caso 1042 sigue abierto y el equipo lo está viendo») y el chat sigue con el agente.

**Con el permiso prendido, un reclamo ya no pasa solo a una persona:** «está molesta» y «un cobro doble» eran motivos para pasar el chat y ahora quedan en un caso, salvo que la persona ya no quiera seguir con el agente o lo pida. Con el permiso apagado, las instrucciones, las
herramientas y las respuestas son las mismas de antes, y un negocio sin casos no hace ni una consulta más por mensaje.

### 3.2 Como quedó el resto (0.94.0)

- **Grupos de clientes:** «tiene un caso abierto» y «abrió un caso en los últimos N días» (`modulos.md` M04). Uno anulado se abrió por error y no cuenta. Se ofrecen a quien usa los casos. Quien reclama sigue sin recibir promociones aunque la campaña sea para ese grupo.
- **La API** lee casos y los abre, con los permisos `cases:read` y `cases:write` (`api-publica.md`). Repetir la llamada, o contar lo mismo de la misma persona en 24 horas, es un solo caso. A la persona no se le escribe si quien llama no lo pide. Las notas del equipo y quién lo lleva
  no salen nunca.
- **Los avisos a otras apps** (`case.opened`, `case.updated`, `case.resolved`) no llevan lo que alguien escribió: solo el número, el tipo, en qué va y las fechas.
- **Las automatizaciones** no tienen pasos para abrir o resolver un caso: este diseño no los pide. Una que empieza con «Se abrió un caso» no se repite sola, y hay prueba de eso.
- **«Terminó en un caso» en el informe del agente:** son los chats que atendió la IA y en los que la persona contó, en ese periodo, algo que quedó en un caso, lo abriera el agente o alguien del equipo desde el chat (`SupportCase::endedChat`). No los resolvió la IA y tampoco cuentan en su
  contra: el porcentaje de resueltos es sobre los demás. Uno anulado vuelve a contar como antes, y el que se abrió en la página y después se unió al chat no nació ahí.
  - Sale como un dato del resumen, con su explicación, y abre esos chats. La lista trae los de todo el equipo, así que la abre quien ve los tableros; un asesor ve la cifra.
  - La misma regla vale en las cifras por agente, el Inicio, los correos y los resultados del chat de la web. En la nota de cada chat, uno con un caso queda en manos del equipo, como cuando se lo pasan.

## 4. Lo que ve el cliente

- **Una página sin cuenta** con el logo y el color del negocio: número, fecha y hora, para cuándo tendrá respuesta, en qué va (cuatro pasos), lo que se le ha escrito y la respuesta. Puede **agregar información** y hasta cinco fotos o PDF, decir «No quedó resuelto» y,
  al final, calificar de 1 a 5. Se imprime bien. No muestra su teléfono, su correo ni nada del equipo; el enlace no se puede adivinar y no sale en Google.
- **¿Perdió el enlace?** En la misma página de PQR escribe el número del caso y su correo o su WhatsApp, y se le manda **al contacto con que se abrió**. La página siempre dice lo mismo, exista o no.

**Como quedó hecho (0.91.0):**

- **Si se pasó la fecha, la página lo dice** («Te íbamos a responder a más tardar el 26 de enero y todavía estamos en eso»), no la esconde. «Qué pasó» solo se muestra si lo escribió la persona o se lo confirmó al agente: lo que anotó el equipo es del equipo.
- **Pasados los siete días** para «No quedó resuelto», el botón es «Abrir otro caso», que dice de cuál viene. En la página nueva, el anterior va solo con su número, sin enlace.
- **Funciona con el formulario apagado** y aunque el sitio de esa clave ya no esté conectado: a quien ya tiene un caso no se le quita.
- **El correo de copia no lleva lo que se escribió**, solo el número, la fecha, el plazo y el enlace: cualquiera puede escribir el correo de otro.
- **«Perdí mi enlace»** es `/p/{clave}/pqr/mi-caso` y sale por donde ya se le avisa a esa persona, nunca a lo que se escriba ahí. Con un WhatsApp conectado también se puede pedir escribiendo desde el número con que se abrió.
- **El enlace no se guarda.** En los mensajes sale corto (`/c/{la clave del caso}`) y se resuelve con la firma, sin una fila en los enlaces rastreados: es la llave del caso y no cuenta clics.
- **La plantilla «Novedad de tu caso»** (`wa_case_update`) no dice una fecha: así es cierta en cualquier paso. La manda a aprobar una persona, desde los ajustes o desde Plantillas.

## 5. El formulario de PQR

- **`/p/{clave}/pqr`**, con el nombre que se usa en cada país: «Peticiones, quejas y reclamos» en Colombia, «Quejas y aclaraciones» en México, «Solicitudes y reclamos» en Venezuela. Pide de qué es, qué pasó, el número de pedido si lo tiene, nombre, y correo **o** WhatsApp.
  Hasta cinco fotos o PDF. En un celular se llena sin acercar la pantalla.
- **Al enviarlo se ve de una vez** el número, la fecha y la hora, para cuándo tendrá respuesta y el enlace, y le llega una copia al correo. Con WhatsApp hay un botón «Recibirlo por WhatsApp»: la persona nos escribe con su número de caso, así se comprueba que es ella, el
  chat queda unido al caso y se le contesta sin plantilla (cuenta como respuesta de servicio: 1.000 gratis al mes por número, `cumplimiento.md` §5.1; 0.91.0, corrige «no cuesta un mensaje»). **Nunca se le escribe a un número que alguien escribió en un formulario** sin que esa persona escriba primero.
- **Contra los robots**, lo mismo que protege la solicitud de datos personales (`FormStamp`, `BotSignals`, tope por dirección y por día). Aquí **no se finge que quedó recibido** (0.91.0, cambia lo que decía este punto): si el navegador llenó el campo trampa, si se
  envió demasiado rápido o si se pasó un tope, vuelve el formulario con lo escrito y dice que no se guardó; si fue por un tope, también por dónde más escribir. Un reclamo que alguien cree haber puesto y nadie recibió es peor que un robot que se entera de que lo pararon.
- **Dónde se pone:** en el chat de la web (un enlace al pie: «Peticiones, quejas y reclamos»), en la tienda con un bloque, un shortcode o un widget de Elementor, y con un botón **«Tengo un problema con este pedido»** en «Mi cuenta → Pedidos» de WooCommerce, que ya trae el
  número. Todo eso va en la versión nueva del plugin, apagado hasta que se elija.
  - **Lo de la tienda (plugin 0.1.32, `docs/api-connector.md` §7.3) es un enlace a esa página:** el bloque «Peticiones, quejas y reclamos», `[igr_pqr]` o el widget pintan un botón. Es HTML igual para todos, sin JavaScript ni nada que cargar, así que
    sirve con la caché y en cualquier tema. Si el formulario está cerrado, no se pinta nada: nunca un botón que no abre.
  - **«Tengo un problema con este pedido»** sale en los pedidos de la cuenta que tiene la sesión abierta: en la lista («Tengo un problema», que el completo no cabe) y dentro de cada pedido. En uno de invitado no sale, porque ahí la tienda no sabe quién es: esa
    persona escribe el número en el formulario.
  - **El número va con una firma de un día** que solo pueden hacer la tienda y el hub. El hub comprueba que ese pedido es de esa cuenta (`Cases\Support\OrderProof`): cambiar el número en la dirección no abre un caso con el pedido de otra persona. Con la firma, el caso
    queda unido al pedido y a su cliente. Sin ella, vencida o alterada, el formulario se abre igual y el número queda como un dato escrito a mano. La página nunca muestra el nombre, el correo ni el teléfono de la cuenta.
- **Los datos personales van por su camino de siempre:** quien pide conocer o borrar sus datos usa `CreateDataRequest` (su plazo es otro). El formulario lo dice y lleva allá.
- En Colombia la página lleva el enlace a la Superintendencia de Industria y Comercio, y los ajustes recuerdan que la tienda también debe tenerlo.

**Como quedó hecho (0.91.0):**

- **Nace apagado** y lo prenden el dueño o un administrador en una sola pantalla: el enlace con su QR, el título y la bienvenida, cómo se entera el cliente y qué falta, el enlace al pie del chat de la web (plugin 0.1.32) y si sale en Google. La vista previa muestra lo que
  está sin guardar, y un caso de ejemplo. Los tipos y los días son los de los ajustes de los casos.
- **Dos toques, «Atrás» o una red que se cae son el mismo caso.** Y lo mismo que ya está abierto, enviado otra vez en 24 horas, también: si trae fotos nuevas, se suman.
- **Con mala señal no se pierde nada:** lo escrito queda en el navegador, cada foto sube sola y se reintenta al volver la red. Sin JavaScript se envía todo junto, hasta 20 MB entre todos los archivos, y si falta un dato los que ya subieron no se vuelven a escoger.
- **Las fotos del iPhone (HEIC)** las convierte el navegador cuando puede; si no, la página dice cómo mandarla. Un PDF con clave se recibe con un aviso.
- **«Recibirlo por WhatsApp»** abre el chat del negocio con un texto que lleva una clave de un solo caso. Al mandarlo, ese chat queda unido y se le contesta con el plazo y el enlace. Si el chat lo lleva otro asistente se une, pero no se le escribe. Sin un WhatsApp conectado,
  el botón no sale.
- **`?tipo=` y `?pedido=`** traen el formulario lleno hasta ahí. El pedido se une al caso solo si es de esa persona; la página se ve igual si no lo es.

## 6. La página de ayuda

- **`/p/{clave}/ayuda`**: un buscador, los temas y las respuestas, con el logo y el color del negocio. Funciona sin JavaScript y se lee bien en el celular.
- **Sale de lo que el agente ya sabe:** las preguntas frecuentes, los textos y las políticas de la ficha (envíos, cambios, pagos, horarios). Cada cosa tiene un interruptor **«Mostrar en la página de ayuda»**. Se corrige una vez y cambia para el agente, para el público y para el equipo.
- **Nada se publica solo.** Para empezar rápido, «Elegir qué mostrar» pone la lista con lo que se puede marcar y **aparta lo que parece interno** (costos, claves, correos o teléfonos del equipo, «no decir al cliente»), diciendo por qué.
- **El buscador no gasta IA.** Busca por palabras, sin acentos, en lo publicado.
- **«¿Te sirvió?»** Un «No» queda en «Lo que le falta saber» del agente, con lo que la persona buscaba; una búsqueda sin resultados, también. Debajo, siempre, el botón de WhatsApp, el chat o el formulario de PQR.
- **El agente manda el enlace** de una respuesta publicada cuando es larga: dice lo principal y «aquí lo ves completo».
- Puede aparecer en Google (se elige), con los datos que Google pide para preguntas frecuentes. En la tienda: bloque, shortcode y widget de Elementor.

### 6.1 Qué se muestra (`App\Domain\HelpPage`)

- **Qué se puede mostrar:** las preguntas y respuestas, los textos y cuatro políticas de la ficha, que salen como preguntas: «¿Cómo son los envíos?», «¿Cómo son los cambios y las devoluciones?», «¿Cómo puedo pagar?» y «¿En qué horario atienden?». En un negocio de
  servicios, las dos primeras son «¿Dónde atienden?» y «¿Cómo son las cancelaciones y los cambios?», que es lo que ahí se escribe. **Ni los archivos ni las páginas web:** los archivos van enteros o no van, y las páginas ya son públicas.
- **Está a la vista si alguien la eligió y no trae nada que leer** (`HelpItem::visible`). Se calcula cada vez y no se guarda, así que una respuesta publicada que después dice «nuestro costo es…» **deja de verse sola** hasta que alguien la lea, y el panel lo avisa arriba. Lo
  demás que se corrija sigue publicado con el cambio.
- **Lo que parece interno** (`InternalContent`) se busca con frases, sin IA: «nuestro costo» se aparta y «el costo del envío» no. Son: claves y usuarios, costos y márgenes, «no se lo digas al cliente», «solo para el equipo», proveedores, correos y teléfonos que no son los de
  contacto del negocio, cuentas para pagar, instrucciones para el agente y datos por llenar. No decide nada: dice por qué, con la frase, y una persona la corrige o la muestra así. **Se acepta lo que se leyó, no la respuesta:** si mañana aparece otra cosa, se vuelve a preguntar.
- **Lo que se aprendió de un chat** puede llevar un dato de esa persona (`knowledge_sources.from_chat`): no se muestra sin leerlo, tampoco cuando corrige a una que ya se mostraba.
- **Reemplazar una respuesta publicada es corregirla:** la nueva toma su lugar, su tema y su dirección (`HelpHeir`).
- **Los temas:** seis de fábrica en una tienda y cuatro en un negocio de servicios, que se cambian, se ordenan y se agregan (hasta 20). Al mostrar una respuesta sin decir el tema se le pone el que parece por lo que dice (`HelpTopics::guess`). Uno que se quita no quita
  sus respuestas: pasan a «Otras preguntas», al final. Un tema sin respuestas no sale.

### 6.2 La página

- **La dirección de una respuesta no cambia:** se pone la primera vez que se muestra, sale del título de ese momento y se conserva si le cambian el título, si la quitan y la vuelven a poner, o si otra la reemplaza. La de una política cambia si el negocio pasa de tienda a
  servicios, y la de antes lleva a la nueva.
- **Sirve con la clave del sitio o la del negocio**, y el enlace sigue abriendo aunque el sitio se desconecte. Apagada, sin el agente en el plan (nadie podría corregirla) o con el negocio cerrado no dice nada (404); publicada y sin respuestas dice que se está preparando y cómo escribir; una respuesta que ya no se muestra, lo
  mismo con el buscador. **El panel, el agente y la tienda nunca dan un enlace que no abre.**
- **El buscador** (`HelpSearch`) ignora tildes, mayúsculas y plurales, y si una palabra no está en ninguna respuesta prueba con otra terminación («cambiar» y «cambio»), con otra forma de decirlo («domicilio» y «envío») y con un error al escribir.
- **El texto pasa por el Markdown seguro de la app** (`HelpMarkdown`), hecho para quien no sabe qué es Markdown: cada renglón es un renglón, las viñetas pegadas de otro programa son una lista y `*algo*` es negrilla, como en WhatsApp. El HTML se ve como texto, un enlace solo va a la
  web, a un correo o a un teléfono, y una imagen de otro lado es un enlace, para no cargar nada de afuera. Una tabla ancha se desplaza ella sola en un celular.
- **El color del negocio, siempre legible** (`HelpTheme`): el del botón queda como es y su texto cambia; el de los enlaces se oscurece o se aclara hasta que se lea, de día y de noche.
- **Se guarda en caché y se renueva al publicar, corregir o cambiar algo** (`HelpCache`). Con mil respuestas, la página sale en cerca de una décima de segundo.
- **En Google, solo si se elige.** Si no, `noindex` en la página y en la cabecera. Las preguntas frecuentes van en datos estructurados solo entonces. Una búsqueda y la vista previa nunca salen.
- **La vista previa del panel es la página de verdad**, con lo que se está cambiando y un permiso de media hora (`HelpPagePreview`): se puede tocar y buscar, y nada de lo que se haga ahí se cuenta.

### 6.3 Lo que se aprende de ella

- **Se suma por día y sin nada de la persona** (`help_feedback`): ni quién fue ni desde dónde, y el texto sin correos ni teléfonos. Los robots y las vistas previas de un enlace no cuentan, y recargar no suma.
- **«Lo que buscaron y no encontraron»** dice cuántas veces y si el agente ya lo sabe: entonces basta con mostrarlo. Si no, se responde ahí mismo, y esa respuesta es para el agente y, si se quiere, para la página. Sale de la lista cuando ya encuentra algo o cuando alguien la descarta.
- **Llega a «Lo que le falta saber» sin llenarla de ruido:** ni lo que el agente ya sabe, ni una palabra suelta que buscó una sola persona, y hasta veinte al día.
- **Cada respuesta dice a cuántas personas les sirvió** y qué les faltó a las que dijeron que no.

### 6.4 El agente y la página

Con la página publicada y alguna respuesta larga a la vista (desde 120 palabras), el agente recibe su enlace junto con lo que busca, dice lo principal y lo cierra con «Aquí lo ves completo:». Antes de que salga, `ReplyGuard` comprueba que el enlace abra: uno inventado, de otro
negocio o de algo que ya no se muestra se corrige y, si insiste, se quita (`AnswerLinks`).

### 6.5 El panel

- **Agente con IA → Lo que sabe → Página de ayuda** (`features/help-page`). La primera vez es una sola acción, «Elegir qué mostrar», sin nada elegido. Después: publicarla y copiar el enlace, lo que se muestra por tema, lo que buscaron, cómo ponerla en la web y, al lado, cómo se ve.
- **Se corrige donde siempre:** «Corregir» abre la misma ventana de la biblioteca, o el campo de la ficha. La biblioteca y la ficha dicen qué está en la página. Una política corregida cambia en la página al publicar los cambios del agente, y el campo lo dice al escribir.
- **Un solo «Guardar»** para lo que sabe el agente y para la página. Si trae algo que parece interno no se guarda nada: se dice qué y se corrige o se acepta ahí mismo.
- **Quien no administra el agente** no ve esta parte.

### 6.6 En la tienda (plugin 0.1.32)

El bloque **«Ayuda del negocio»**, `[igr_ayuda]` o el widget de Elementor (no hace falta la versión Pro) ponen el buscador con los temas, un botón o un enlace. Es un formulario que lleva a la página: sin iframe, sin JavaScript y sin llamar al hub al pintar, así que sirve con caché, sin
WooCommerce y en temas clásicos y de bloques. Si la página está apagada o vacía no se pinta nada, y al publicarla o apagarla el plugin limpia la caché de las páginas donde está. «Abrir el chat» lleva a la tienda con el chat abierto (`#igr-chat`), solo si el plugin sabe hacerlo.

## 7. Lo que no entra

- **Estados propios, prioridades, varios plazos por caso, unir o dividir casos.** Es lo que vuelve pesados a los programas de tickets.
- **Abrir casos desde el correo que entra:** llega con la 0.96.0.
- **Calcular si a alguien le toca el derecho de retracto o la garantía legal.** Tiene excepciones y lo decide una persona; se muestra la política del negocio.
- **Un portal con usuario y contraseña** para ver todos los casos.
- **Traducir la página de ayuda** y varias páginas por negocio.

## 8. Datos

| Tabla | Para qué |
|---|---|
| `support_cases` (`case_`) | Un caso: número (único por negocio), tipo, estado, a quién espera, asunto y «qué pasó» cifrados, contacto, chat, pedido o cita, por dónde entró, quién lo abrió, responsable y equipo, plazo y si se amplió, fechas de cada estado, respuesta cifrada, calificación, de cuál viene y, cifrado, lo que escribió en el formulario quien lo abrió ahí (`sender`) |
| `support_case_events` (`cev_`) | La historia: qué pasó, quién (persona, cliente, agente o la app), si el cliente lo ve, texto cifrado, por dónde salió y si llegó. Solo se agrega |
| `support_case_files` (`cfi_`) | Un archivo del caso: privado, de quién es y si el cliente lo ve |
| `help_feedback` | «¿Te sirvió?» y las búsquedas sin resultado, sumadas por día y sin datos de la persona. Se borran a los 180 días |

- `knowledge_sources` suma `public_at`, `public_topic`, `public_slug`, `public_checked` (lo que parecía interno y alguien ya leyó) y `from_chat`; la ficha del agente, qué políticas se muestran (`ai_agent_settings.public_profile`). Los ajustes de casos van en
  `settings.cases` y los de la página en `settings.help_page` del espacio de trabajo.
- **Entran en la exportación, el borrado y la unión de contactos.** Borrar los datos de una persona deja el número, el tipo y las fechas, sin su nombre ni los textos. Un caso resuelto se guarda lo mismo que los chats, y nunca menos de un año.
- Los archivos se guardan aparte de los públicos y se bajan como descarga.

## 9. Quién construye qué

**El contrato común ya está hecho**, con sus pruebas (`app/Domain/Cases`, `tests/Feature/Cases`, `tests/Tenancy/CaseTenancyTest.php`): las tablas, los modelos, los eventos del contrato, las variables `caso.*` de los mensajes, los textos de
auditoría, la historia de la persona, la privacidad (exportar, borrar, unir y caducar) y las clases que mandan. Nadie más hace lo que hacen ellas:

**Los pasos** (`CaseDesk`): `open`, `edit`, `assign`, `review`, `wait`, `note`, `tell`, `add`, `step`, `extend`, `resolve`, `reopen`, `cancel`, `rate`, `seen`, `join` y `tick`. Cada uno con la fila bloqueada, su historia (`support_case_events`) y su aviso
(`CaseMoved`, después de guardar). Lo que no se puede, `CaseRefused`, con `reason` y el texto para el equipo; la página del cliente y el agente ponen el suyo según `reason`. Lo que no se ve a simple vista:

- **`clientId` en todo lo que escribe:** dos toques o una red que falla son el mismo caso y el mismo mensaje.
- **Una nota va siempre en su propio paso.** Nunca se junta con algo que el cliente ve: así no hay forma de que se le escape.
- **Lo que la persona escribió en un formulario es suyo:** el equipo no lo cambia (`theirs`); si falta algo, una nota. Lo que escribió el equipo o la IA sí se corrige.
- Lo que haga alguien del equipo en un caso recién recibido lo pasa a «En revisión». Si se le estaba esperando y el cliente agrega algo, también.
- **Un caso no se borra.** Se anula con un motivo, que el cliente lee. Uno que ya se contestó no se anula.
- El responsable: a quien se elija; si no, a quien digan los ajustes; si no, a quien lo abre o a quien tiene el chat. Uno que ya no atiende no cuenta (`owner`).

**El plazo** (`CaseDeadline`): `due` lo cuenta, `left` dice cuántos días hábiles faltan, `tone` cómo se pinta (`late`, `today`, `soon` u `ok`) y `stage` qué aviso toca. `LEGAL` dice cuándo advertir que un plazo pasa del de la ley. Se avisa en días hábiles
desde las nueve de la mañana en la hora del negocio, y uno que ya quedó atrás no sale tarde.

**Lo que se le escribe al cliente** (`CaseMessenger`): `route` dice por dónde va a salir, con las mismas reglas que el envío, y `missing` qué haría falta para algo mejor (`known`, `template`, `email_account`, `address` o `blocked`). `send` no se llama: lo hace
`CaseDesk` después de guardar, y si el proceso se cae ahí, lo manda el reloj. **Un paso sale una sola vez**, por el camino que sea. Los textos, el correo y las variables están en `CaseTexts`.

**Los archivos** (`CaseFiles`): hasta cinco por envío, de 10 MB cada uno; el tipo sale de lo que hay adentro. Uno del chat se copia, porque el del chat vence antes. `limits()` son los topes que dice la pantalla. Se bajan con `response()`, siempre como
descarga, y solo una foto se puede ver en la página.

**El formulario y la página del caso** (parte B): `CaseForm` lee sus ajustes (`settings.cases.form`), su nombre en cada país, su dirección y la autoridad; `OpenCaseFromForm` abre el caso; `CaseUploads` guarda lo que se sube antes de enviar, atado a una página, un
negocio y unas horas; `CaseLimits`, los topes (`config/igr-public.php`, `cases`); `CaseClaim`, las claves de «Recibirlo por WhatsApp» y de «perdí mi enlace», que `CaseClaimInbound` lee cuando llega el mensaje; `CaseNews` dice por dónde le llegan las novedades al cliente y
qué falta, y `PrepareCaseTemplate` manda la plantilla. Las páginas son `resources/views/cases/`, y las direcciones, `routes/public/cases.php`. Lo que la persona escribió ahí (`sender`) manda sobre el correo de su ficha: `CaseRoute::$to` lo trae y el panel lo muestra como sin
comprobar.

**El enlace del cliente** (`CaseLink`): va firmado y no se guarda. `find` devuelve null si no existe, si es de otro negocio o si la persona pidió borrar sus datos: la página dice lo mismo en los tres casos. Caddy ya manda `caso`, `pqr` y `ayuda` al panel y tapa
`/caso/` en los registros.

**Quién ve qué** (`CaseAccess`): lo suyo, lo que abrió, lo de su equipo que nadie ha tomado y lo del chat que atiende; quien ve a todos los clientes, todo. **Los ajustes** (`CaseSettings`): solo se guarda lo que el negocio cambió, y quien guarda comprueba antes que
el responsable y el equipo son suyos. **El reloj** (`igr:cases:tick`, cada 15 minutos): los avisos del plazo, los que esperaban hasta hoy y lo que se quedó sin mandar; y `igr:cases:sweep-uploads`, cada hora, lo que alguien subió y no envió.

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | El caso en el panel: abrirlo desde el chat, atenderlo, la lista, las cifras, los ajustes, los avisos del plazo, PDF y hoja (§2) | `9101xx` | `cases.json` |
| **B** | Lo que ve el cliente: la página del caso, el formulario de PQR, «perdí mi enlace», la plantilla y el correo, el enlace en el chat de la web (§4 y §5) | `9102xx` | `cases-form.json` |
| **C** | El agente con casos, sin promociones mientras reclama, automatizaciones, grupos, webhooks, API, eventos y «Para hoy» (§2.6 y §3) | `9103xx` | `cases-agent.json` |
| **D** | La página de ayuda y lo del plugin: bloques, shortcodes, Elementor y «Tengo un problema con este pedido» (§6 y lo del plugin de §5) | `9104xx` | `help-page.json` |

**Lo que cada parte tiene que recordar:**

- **A:** el aviso `tomorrow` puede salir el mismo día en que se vence (un caso de un día): dice «hoy» o «mañana» con `CaseDeadline::left`. Abrir un caso llama a `seen`, y la marca de «agregó algo» se quita para todos. La pantalla dice por dónde va a salir
  (`route`) antes de mandarlo. El registro en hoja no deja que un texto se lea como fórmula. «Qué pasó» y las fotos del chat salen propuestos, pero nada se abre sin un toque. Un plazo de más de 15 días en Colombia avisa y se puede guardar.
- **B:** lo que llega por el formulario va con `known: false`. «Recibirlo por WhatsApp» lleva una clave que solo muestra la página del caso: con ella, `join($case, $chat, true)`; sin ella, solo si el chat es del mismo contacto. Las rutas nuevas van en la lista
  de `tests/Unit/Config/EdgeRoutingTest.php`. En la plantilla de WhatsApp ningún dato puede ir vacío ni con saltos de línea (`CaseTexts::vars` ya lo cumple). «Perdí mi enlace» contesta lo mismo exista o no, y tarda lo mismo.
- **C:** quien reclama es `SupportCase::UPSET` con el caso abierto; una solicitud o una sugerencia no apagan las promociones. La IA dice el número solo si `open` lo devolvió, y lo que muestra de un caso es lo que tiene `visible`. Los disparadores, sus filtros y
  las variables ya salen en el editor de automatizaciones: falta lo del agente, los grupos, la API y «Para hoy». («Para hoy» y «sin promociones mientras reclama» salieron en la 0.91.0; el agente, en la 0.93.0, §3.1; los grupos, la API y el informe, en la 0.94.0, §3.2.)
- **D:** las tablas y columnas de la página de ayuda son suyas (`9104xx`). Nada de lo que hay hoy en el agente queda publicado al actualizar. El botón del plugin manda el número de pedido con la cuenta de la tienda ya abierta: el hub comprueba que el pedido es
  de ese cliente. **Cómo se une con B:** el formulario recibe `?tipo=claim&pedido={número}&firma={token}` y llama a `OrderProof::read($site, $firma)`; con respuesta, el pedido, su número y su contacto salen de ahí y el caso va con `known: true`; con null, `pedido` es un dato
  escrito a mano. `HelpLinks::caseForm` es el único sitio donde la página de ayuda y la tienda preguntan si el formulario está abierto y cómo se llama.
