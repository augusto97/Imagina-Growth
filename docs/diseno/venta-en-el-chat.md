# La venta se cierra en el chat (0.92.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.92.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.92.0 |
|---|---|---|
| **Cotizar** | El cotizador de la web da un rango; el precio en firme se escribe a mano en el chat o en otro programa | Una cotización con renglones, hecha en un minuto desde el chat, con los precios del catálogo |
| **Aceptar y pagar** | «Listo, hágale», y después se pide el anticipo por aparte | En la misma página la acepta, la firma y paga el anticipo |
| **Saber en qué va** | Se escribe para preguntar si la vio | La app avisa cuando la abre, cuando la acepta y cuando se va a vencer |
| **Los datos del embudo** | Cada quien llena lo que se acuerda | Cada etapa pide lo que necesita, ya escrito con lo que el cliente dijo en el chat |
| **Por qué se pierden** | Texto libre: no se puede sumar | Una lista corta, con el motivo que la IA leyó ya marcado, y cuánto cuesta cada uno |
| **Después de una llamada** | Se marca hecha y se olvida | «¿Cómo te fue?» y el siguiente paso, con un toque |
| **Venir de otro CRM** | Se traen personas, no ventas en curso | Se trae el embudo completo, con una muestra antes y con deshacer |

**Reglas de todas:** la IA propone y una persona confirma. **Ningún precio lo escribe la IA**: sale del catálogo, de la agenda o de una persona. Nada de esto obliga a cambiar cómo trabaja hoy quien ya tiene su embudo: los datos por etapa y la lista
de motivos se prenden.

## 2. La cotización

### 2.1 Hacerla

- **Acciones → «Cotizar»** en el chat, y el mismo botón en el lead y en el perfil. En una tienda y en un negocio de servicios.
- **Los renglones vienen propuestos** con lo que la persona pidió: la IA lee el chat y busca en el catálogo y en los servicios de la agenda. Cada uno trae **el precio de hoy**. Lo que no está en el catálogo queda con el precio en blanco, señalado, y no se puede mandar así.
- **Cada renglón:** nombre, detalle, cantidad (también 2,5), unidad si hace falta (m², hora), precio y descuento. Se agregan buscando, se ordenan arrastrando y se escriben a mano. Puede ser **opcional**: el cliente lo marca en la página y el total cambia.
- **Arriba, tres cosas:** hasta cuándo vale (15 días si no se cambia), el anticipo (ninguno, un porcentaje o un valor) y las condiciones. Se recuerdan de la anterior.
- **Impuestos:** «los precios ya los incluyen», «se suman aparte» con su porcentaje, o ninguno. Se elige una vez en los ajustes; un renglón puede llevar otro porcentaje o no llevar («Más» en el renglón), porque un mismo negocio vende cosas con IVA y sin IVA. El documento se llama **cotización** y dice que no es una factura.
- **Guardar como plantilla** y **duplicar**, para lo que se cotiza siempre igual.
- El total lo calcula el hub con aritmética exacta, y es el mismo en el panel, en la página y en el PDF.

### 2.2 Mandarla

- **Primero se ve tal como la verá el cliente**, en el celular. Sale por el chat con un botón «Ver la cotización»; si el chat está cerrado, con la plantilla «Tu cotización está lista»; si no, por correo. O se copia el enlace.
- Lleva **un número** seguido por negocio, para hablar de ella.
- **Cambiarla después de mandarla** hace otra versión: el enlace es el mismo y muestra la última. Una que ya se aceptó no se cambia: se hace otra. Si el cliente tenía abierta la anterior y la acepta, la página le muestra lo que cambió antes de seguir.

**Cómo quedaron hacerla y mandarla, y por qué:**

- **El editor abre de una vez** y lo que pidió llega después. Mientras nadie escriba, los renglones entran solos; si ya se escribió algo, se ofrecen aparte con un botón. Sin IA, o si tarda, queda un renglón en blanco y nadie espera. Si había una a medias de esa persona, primero se pregunta si se sigue con ella.
- **La IA solo dice qué buscar y cuánto.** El precio lo pone el hub con el catálogo o la agenda. Lo que no está, lo que tiene varias opciones y lo que solo se parece queda señalado en su renglón, con el arreglo al lado.
- **En el computador se llena como una hoja de cálculo:** Tab y Enter pasan de campo y de renglón, las flechas van por la columna, Alt y las flechas lo mueven, y se pueden pegar varias filas («$ 1.250.000», «2,5», «1/2») y deshacerlas de una vez. Lo que empieza como lo escrito llega resaltado y Enter lo elige.
- **En el celular no es una tabla:** cada renglón es una tarjeta que se abre abajo, con los botones siempre a la vista sobre el teclado. Al querer mandarla se completan los precios que faltan uno tras otro, con «Siguiente».
- **«Vale 15 días · sin anticipo» va plegado en una línea.** Se recuerda de la última; las condiciones que el negocio escribió en sus ajustes mandan sobre las de la última.
- **Hay dos formas de guardar.** Un borrador se guarda solo. Una que el cliente ya tiene, nunca: pide «Guardar cambios», muestra **qué va a ver distinto** y ofrece avisarle. Si se recarga la página, vence la sesión o se cae la red, lo escrito sigue en esa pestaña.
- **Si otra persona la cambió mientras tanto**, se ve qué cambiaría y se elige con cuál quedarse. Nadie pisa a nadie sin saberlo.
- **La moneda es la del negocio.** No hay un campo para elegirla: casi nadie cotiza en dos y equivocarse sale caro. Si el negocio cambia de moneda, las que ya hizo conservan la suya; en otra moneda no hay enlace para pagar y se anota lo que pagó.
- **Las plantillas guardan el precio de ese día.** Al usarlas, el renglón que cambió dice «Hoy cuesta…» con un botón para ponerlo, y el producto que ya no está también lo dice. No se cambian solos: a veces el precio se pactó.
- **Sale por el camino que se eligió o no sale.** Si el chat se cerró mientras se escribía, lo dice y muestra los que quedan; nunca cambia de camino por su cuenta. Tocar «Enviar» dos veces manda una. Sin chat, sin teléfono y sin correo, dice qué falta y deja copiar el enlace; copiarlo la primera vez la da por enviada.
- **Al mandarla, la persona entra al embudo** si no estaba, o se une al lead que tenía. No le cambia la etapa ni el valor: eso lo hace que la acepte.
- **El PDF** es el mismo documento en carta: el encabezado de la tabla se repite en cada página, se lee en blanco y negro, y lleva un código para abrirla en el celular mientras se pueda aceptar. Un borrador lo dice y lo que falta por definir también.

### 2.3 Lo que ve el cliente

- **Una página sin cuenta**, con el logo y el color del negocio: los renglones, el total, el anticipo, hasta cuándo vale y las condiciones. Se lee bien en un celular viejo, funciona sin JavaScript para leerla y se descarga en PDF.
- **«Aceptar»** pide el nombre y la firma con el dedo (o escrita). Queda guardado **qué aceptó exactamente**, con su huella, la fecha, la hora y a quién se le mandó; la persona recibe su copia. No es una firma digital certificada y no se dice que lo sea.
  Se puede pedir además un código al WhatsApp o al correo de la persona, el mismo de la 0.90.0, para comprobar que es ella.
- **Y paga ahí mismo** el anticipo, o todo, con la pasarela del negocio. Sin pasarela, ve cómo pagar con lo que el negocio escribió. Lo que falta queda a la vista de los dos y se cobra con un toque.
- **«Tengo una pregunta»** abre el chat con el número de la cotización ya escrito. **«No por ahora»** pregunta por qué con la lista de motivos (§4), y nada más.
- **Vencida**, no se puede aceptar: «Pedir que la actualicen» le avisa a quien la hizo, que la renueva con un toque.

**Cómo quedó, y por qué:**

- **Arriba, tres datos:** cuánto es, con cuánto empieza y hasta cuándo vale. «Aceptar» siempre está a la mano: abajo en el celular, a un lado en el computador.
- **Todo se puede hacer sin JavaScript**, no solo leerla: marcar opcionales, aceptar, pagar, preguntar y decir que no. Con él, el total cambia al marcar y se firma con el dedo; sin él, el nombre escrito es la firma.
- **Queda aceptado lo que estaba en la pantalla.** La versión y lo que marcó van con la aceptación. Si el negocio la cambió mientras tanto, la página dice qué cambió, conserva lo que la persona escribió y le pide aceptar otra vez.
- **Aceptar y pagar son dos pasos.** Primero queda aceptada, con su copia; después se paga. Volver de la pasarela no es haber pagado: dice que espera la confirmación y se actualiza sola. Si la pasarela no abre, se lo dice y el equipo se entera.
- **Quien dijo «No por ahora» puede aceptarla después**, mientras valga. Los motivos están dichos por el cliente («Es más de lo que quiero gastar») y guardan la clave de la lista del embudo (§4), así que al perder el lead ya viene marcado. No salen los que el negocio quitó de su lista ni los que escribió para sí.
- **Su copia** le llega por el chat; si se cerró, por un número no oficial o por correo. Si no hay por dónde, la página le dice que su copia es ese enlace, que sigue abriendo. Lo que anota el equipo («me dijo que sí por teléfono») no le escribe a nadie.
- **No dice de más:** ni su teléfono, ni su correo, ni un nombre que en realidad es un número. En los registros del servidor el enlace va tapado, y la página no la guardan los buscadores.
- **El código** (apagado de fábrica; se prende en los ajustes o en una cotización):
  - llega al WhatsApp o al correo que el negocio **ya tiene** de esa persona, y la página lo dice tapado («••• 4567»). Quien abra el enlace no puede escribir otro;
  - primero por donde ya habla con el negocio: el mismo chat si sigue abierto; si se cerró, un número no oficial o la plantilla de códigos del oficial, que Meta cobra. «Mandarlo a mi correo» está al lado y no hay que esperar para cambiar de lado;
  - **firma primero y escribe el código después.** Lo que firmó espera cifrado una hora: puede salir a buscar el código, volver y encontrar la página donde iba, también si el celular la recargó. Si corrige su nombre, sirve el que ya le llegó. Con dos personas en el mismo enlace, queda lo que firmó quien tiene el código;
  - dura 10 minutos, cinco intentos y tres envíos por hora, los topes del chat de la web (0.90.0) y sus mismas piezas;
  - **sin a dónde mandarlo no se le pide la firma:** la página le dice que le escriba al negocio, con el mensaje listo. Si no salió, el equipo se entera para aceptarla por él.
  - A lo que anota el equipo y a un pago no se les pide.

### 2.4 Saber en qué va

- **«Ana abrió tu cotización»**, la primera vez y, después, como mucho una al día. También cuando la acepta, cuando dice que no y el día antes de vencerse si no ha contestado. Le llega a quien la mandó, por donde recibe sus avisos.
- **Abrirla es abrirla:** no cuentan la vista previa que arma WhatsApp, los robots de los correos ni alguien del propio equipo. Sin esto el aviso miente.
- **En el chat y en el lead, una franja:** «Cotización 1042 · $3.400.000 · La abrió hace 10 minutos», con **Ver**, **Recordársela** (el mensaje ya escrito) y **Cobrar el anticipo**.
- **Embudo → Cotizaciones:** todas, por estado (borrador, enviada, abierta, aceptada, vencida, no aceptada), con cuánto hay esperando respuesta y cuánto se aceptó en el mes.
- **Al aceptarla:** el lead toma su valor. Si pagó, el pago lo gana, con la regla de siempre (`LeadMoney`: suma lo que ya pagó). Si no, le avisa a quien la hizo y él lo marca como ganado con un toque, o se elige en los ajustes que pase solo.
- **La automatización «Cotización sin respuesta»** (la 22) arranca también con estas, una sola vez por cotización, y se detiene al aceptarla, al rechazarla o si la persona escribe.

**Cómo quedaron la franja y la lista, y por qué:**

- **La franja es de la persona, no del chat:** sale en cualquiera de sus conversaciones, muestra la que más importa y «y 2 más» abre las demás. Viaja con el detalle del chat, sin otra petición, y no sale si nunca le han cotizado.
- **Un solo botón, lo que sigue** (`quickActions`, el mismo en la franja, el lead, el perfil y la lista): seguir el borrador, recordársela, cobrar, renovar la fecha. «Recordársela» se propone desde una hora después de lo último que pasó con ella; antes, sigue en la cotización abierta.
- **La cotización abierta** dice en qué va, qué sigue, cada pago con qué y cuándo (el que se anotó por error se deshace ahí), quién la aceptó y si confirmó un código, y todo lo que ha pasado. Verla desde aquí no cuenta como abrirla.
- **La lista cuadra con sus cifras:** tocar una cifra deja esas mismas filas. Las cifras van por moneda y nunca se suman dos. El filtro de fecha no esconde lo que está por hacer.
- **Se ve según a quién puede ver cada persona**, también las cifras. Cotizar lo puede hacer quien atiende el embudo; los ajustes y pedir la plantilla de WhatsApp, quien administra los servicios. Sin el embudo en el plan no se crean nuevas, y las que hay se siguen viendo, mandando y cobrando.
- **Si alguien del equipo manda el borrador que dejó el agente** desde el editor, por correo o copiando el enlace, la petición del chat queda atendida: a nadie más se le pide aprobarla.

**Cómo quedaron los avisos y lo que sigue, y por qué:**

- **Pedir la página nunca cuenta como abrirla.** Cuenta lo que avisa la página ya abierta, cuando lleva un momento a la vista y alguien la toca, mueve el ratón o usa el teclado; en un celular basta con tenerla unos segundos en la pantalla. No cuenta un navegador manejado por un programa ni alguien del equipo, aunque ya no tenga la sesión abierta. Sin JavaScript cuenta lo que la persona haga.
- **A quién:** a quien la mandó y a quien hoy atiende ese chat, si es otra persona y con otras palabras. El toque lleva al chat, si lo puede abrir, o a la cotización.
- **Un hecho, un aviso.** Aceptar pagando no manda dos: lo dice el del pago. «Tengo una pregunta» queda en la historia y no avisa aparte, porque el mensaje de la persona ya llega al chat.
- **También avisa lo que se atora:** quiso pagar y la pasarela no abrió, quiso aceptar y el código no salió, pidió que la actualicen, o pagó una que ya habían cambiado y no quedó aceptada.
- **El lead** toma el valor de la cotización al aceptarla y lo vendido es lo que de verdad pagó. Pasar solo a ganado al aceptarla se elige en los ajustes.
- **La 22** cuenta una vez por cotización aunque diga «una vez cada 30 días», respeta «una sola vez por persona» y ocupa el lugar del seguimiento que venía por la etapa o el cotizador: la persona recibe uno solo, el de lo último que le mandaron.
- **Los botones de sus recordatorios contestan solos** (`Chat\QuoteButtonReply`). El mensaje de WhatsApp es la plantilla que Meta ya aprobó y no lleva el enlace: quien toca «Quiero seguir» o «Mantenerla» lo recibe enseguida en ese chat, y «Por ahora no» queda como dicho en la página. «Tengo una pregunta» la atiende el agente o el equipo.

### 2.5 El agente la prepara

- **Habilidad «Cotizar»**, apagada al actualizar. Cuando alguien pide precio de varias cosas, el agente la arma con el catálogo y **la deja lista para aprobar**: a tu equipo le llega «Ana pide 3 cosas, $2.400.000» con **Mandarla**, **Cambiar algo** o **No**. Es lo mismo de «El agente le pregunta a tu equipo» (0.87.0).
- Se puede elegir que **la mande sola** cuando todos los renglones tienen precio en el catálogo y el total no pasa del valor que se ponga. Nunca pone un descuento.
- Contesta «¿ya vieron mi cotización?», «¿hasta cuándo vale?» y «¿cómo pago?» con los datos de verdad.

**Cómo quedó, y por qué:**

- **Es un permiso más de «Lo que ya sabe hacer»** (Agente con IA → Cómo atiende → Acciones, 0.90.0), y nace apagado: la usa sola, le pide confirmación al cliente, le pregunta a tu equipo o está apagada. No depende de un módulo del plan.
- **«La usa sola» pide un valor máximo.** Con otra moneda en la cuenta, el valor deja de servir y vuelve a preguntarle al equipo.
- **La IA dice qué y cuánto; el precio lo pone el hub** con el catálogo y la agenda, con la oferta de hoy. No puede escribir un precio ni un descuento: si el cliente pide «hazme el 50 %», eso le llega al equipo como nota. Un producto con variaciones pregunta cuál.
- **Siempre la ve el equipo** si falta un precio, si algo está agotado, si pasa del valor o si la persona pidió algo especial, aunque el permiso sea «la usa sola».
- **La tarjeta del chat es la cotización por renglones**, con el precio que falta a la vista. «Cambiar algo» deja mover cantidades y precios y quitar renglones ahí mismo; «Ábrela completa» lleva al editor. Lo que se manda es lo que se vio.
- **Si el cliente cambia de opinión, se cambia la misma** y el enlace sirve igual. Una que hizo una persona del equipo, o un borrador que alguien ya tocó, el agente no los cambia.
- **El borrador queda hecho desde que se pide.** Si el equipo no contesta a tiempo y el chat pasa a una persona, ya lo tiene listo, y el resumen del chat lo dice.
- **En el chat de la web, solo si comprobó quién es** (0.90.0). Sin comprobarlo, el agente habla de las que se mandaron en ese mismo chat y de ninguna otra.

## 3. Los datos que pide cada etapa

- **Embudo → Ajustes → Etapas:** en cada una, «Para llegar aquí hace falta…» y se marcan los datos: valor, servicio, próximo paso, lo que necesita, ciudad, para cuándo, presupuesto y los campos propios. Cada uno, **obligatorio** o **por si lo sabes**.
- **Al mover la tarjeta** (arrastrando, desde el chat o en el celular) sale solo lo que falta, **ya escrito con lo que el cliente dijo**, con su frase debajo. Se confirma con un toque. Si no falta nada, no sale nada.
- **Solo frena a las personas.** Un pago, un pedido, una automatización, el agente o la API mueven el lead igual, y lo que falte queda señalado en la tarjeta.
- Al mover varios a la vez pasan los completos y la pantalla dice cuáles quedaron y qué les falta.
- La app propone un juego por etapa según el oficio, sin prenderlo.

**Cómo quedó, y por qué:**

- **Las reglas nacen apagadas** y, al prenderlas, a los leads que ya estaban en la etapa no se les señala nada: prenderlo no llena el tablero de pendientes. Hasta 8 datos por etapa; «perdido» no pide datos (para eso están los motivos).
- **Cuándo se pregunta:** al avanzar, al volver de perdido y al llegar de otro embudo. No al devolverla, al sacarla de ganado, al perderla ni al deshacer.
- **«Moverla sin esto» lo puede usar cualquiera que pueda mover la tarjeta.** Queda en la historia quién la movió y sin qué, y la tarjeta lo sigue diciendo. Pedir un permiso aparte habría dejado a alguien trabado con el cliente al frente.
- **Lo obligatorio que leyó la IA sale escrito para confirmarlo**; lo que es «por si lo sabes» y ya se leyó no se pregunta. Al mover varios a la vez, lo leído cuenta como completo: nadie confirma cincuenta uno por uno.
- **Un rango nunca se vuelve un valor.** «Entre 2 y 3 palos», otra moneda o un número suelto muestran la frase y lo escribe la persona.
- **Una propuesta no pisa lo que alguien escribió**: solo se guarda lo que la persona cambió o confirmó, y «Deshacer» devuelve también los datos que se llenaron al moverla. Con la misma hoja abierta en dos equipos, confirmar lo que salió escrito no cambia lo que otra persona ya puso; escribir otra cosa, sí.
- Los datos van con la etapa aunque cambie el orden, y un campo propio que se borra deja de pedirse.
- **Sin mouse:** la tarjeta cambia de columna y se pinta de nuevo, así que el foco se va con ella; al cerrar la hoja vuelve a su tarjeta, no al comienzo de la página.

## 4. Por qué se pierden

- **Una lista corta por negocio**, que se cambia: es caro, compró en otro lado, no volvió a contestar, no era el momento, no tenemos lo que busca, estamos lejos, otro. Debajo, un detalle si se quiere.
- **La IA marca el que leyó en el chat**, con la frase. Sin nada claro, no marca ninguno.
- **Lo que ya estaba escrito a mano no se pierde:** la app agrupa los textos parecidos («muy caro», «precio alto») y propone a qué motivo van; una persona dice que sí.
- **«Por qué se pierden»**, en los indicadores del embudo: cuántos y **cuánto dinero** por cada motivo, en qué etapa y con qué cambió frente al periodo anterior. Con una sugerencia cuando hay con qué: si pesa «no volvió a contestar», el seguimiento automático.
- El motivo va también en los filtros, en la exportación, en la API y en los grupos de clientes («perdidos por precio»), para volver a escribirles cuando cambie.

**Cómo quedó, y por qué:**

- **La lista nace apagada** y elegir un motivo nunca es obligatorio, tampoco con la lista prendida: quien tiene prisa no elige uno falso.
- **Cada motivo tiene una clave que no cambia.** Cambiarle el nombre cambia también los informes de antes; quitarlo deja de ofrecerlo y lo que ya se perdió por él se sigue llamando igual. «Otro» siempre está.
- **Agrupar lo escrito a mano lo propone un diccionario, no la IA:** no gasta, siempre da lo mismo y se puede explicar. Si un texto habla de dos motivos, no propone ninguno. Cada texto se puede mandar a otro motivo o dejarlo como está, y cada tanda se deshace sin tocar lo que alguien cambió después.
- **El informe ordena por dinero** y dice cuántos no tenían valor, porque ahí puede haber más. «Sin clasificar» va al final y en gris. Al tocar un motivo se abre la lista con los mismos leads que se contaron: por eso la lista de cerrados cuenta los días igual que los indicadores y suma «Últimos 7 días».
- La sugerencia sale solo si el motivo pesa (3 o más, y un cuarto de los que tienen motivo) y lo que propone todavía no está prendido.

## 5. «¿Cómo te fue?» y lo que sigue

- **Al marcar hecha una llamada o una tarea** salen dos preguntas de un toque: **cómo te fue** (contestó, no contestó, quedó de avisar, otro) y **qué sigue**: volver a llamar (mañana a la misma hora), escribirle (con el mensaje propuesto), agendar o nada. Se puede cerrar sin contestar.
- Con «no contestó» varias veces, propone escribirle en vez de llamar otra vez.
- Queda en la historia del lead, y el próximo paso ya no se pierde: **un lead abierto sin nada pendiente** se ve en el tablero.

**Cómo quedó, y por qué:**

- **Es una ventana pequeña en la esquina, no un diálogo:** no quita el foco y, si se marcan diez tareas seguidas, cambia a la última. En «Hoy», en el computador, sale sobre la lista y no sobre «Hecho»; en el celular, arriba de la barra de abajo. En la ficha de una venta sale ahí mismo, debajo de las tareas.
- **Primero una sola pregunta.** «¿Qué sigue?» sale al contestar cómo te fue: la ventana ocupa poco y a quien no quiere contestar no le tapa nada.
- **Sin mouse** se llega con F8, y al marcar «Hecho» el foco pasa a la siguiente persona de la lista.
- **La primera respuesta se guarda al tocarla y la segunda cierra la ventana.** Tocar dos veces no crea dos tareas. La llamada que se deja para después trae «Deshacer».
- **Sale también al terminar una llamada de WhatsApp** hecha o contestada desde la app, si esa persona tiene una venta abierta. Como la llamada ya dice si contestaron, solo pregunta qué sigue.
- «Mañana a la misma hora» se salta los domingos y los festivos; a quien quedó de avisar se le propone a los 3 días. La hora se cambia ahí mismo.
- **Cada persona la puede apagar** («No preguntarme más») y quien administra el embudo, para todo el negocio. A quien la deja pasar tres veces seguidas se le ofrece dejar de preguntarle. Se vuelve a prender en las tareas de cualquier venta.
- **«Sin próximo paso» sale solo en los negocios que trabajan con tareas o próximos pasos:** en los demás lo tendrían todas las tarjetas y no diría nada.

## 6. En qué va, en una línea

- **Cada tarjeta dice en qué quedó**, sin abrirla: «Espera los colores que le ibas a mandar», «Pidió hablar el lunes». Sale de la misma lectura que ya llena la ficha del lead, sin gastar otra vez, y se renueva cuando hay mensajes nuevos.
- **Si no hay IA o no hay nada claro, la escribe el código:** «Abrió la cotización hace 2 días», «Le escribiste hace 3 días y no ha contestado», «Cita mañana a las 3 p. m.».
- Nunca trae una cifra ni una fecha que no esté en los datos (la misma regla de siempre).

**Cómo quedó, y por qué:**

- **Se guarda el dato y no la frase** (qué, qué día y dónde se dijo): la línea se escribe al mostrarla. Así «mañana», dicho ayer, hoy dice «hoy», y no envejece mal.
- **La IA copia las palabras del cliente y el día lo saca el código**, no ella.
- Lo más reciente manda: una cita por venir, lo que se prometió con su día, la cotización, el silencio o lo que falta contestar. Con esa línea, la tarjeta ya no repite el último mensaje.
- **Debajo va lo que sigue:** el próximo paso o la próxima tarea o llamada, lo que toque antes; lo de hoy, con su hora. Así la llamada que queda en «¿Cómo te fue?» se ve en el tablero sin abrir la ficha. «Sin próximo paso» no sale si la tarjeta ya dice algo más urgente.
- **Límite que se aceptó:** lo que el negocio promete después de la última lectura no se lee hasta que el cliente vuelva a escribir. Leer también cada mensaje del equipo habría sido gastar otra vez.

## 7. Los archivos de la venta

- En un archivo que llegó al chat, **«Guardar en el negocio»**: la foto del sitio, el plano, el comprobante. Aparece en **Archivos** del lead con quién lo guardó y de qué chat viene. También se suben ahí.
- Se guarda aparte: no se borra cuando se vencen los archivos del chat. Se borra con los datos de la persona.

**Cómo quedó, y por qué:**

- **Del chat se guarda una copia**, no un enlace al archivo del chat. El mismo archivo no se guarda dos veces en una venta, venga de donde venga: dice que ya estaba.
- Hasta 30 por venta, 10 a la vez y de 10 MB. Una foto se ve en la página; lo demás se baja.
- Los ve, los sube y los borra quien puede abrir la venta. Del chat, cada quien guarda lo que puede ver.
- **Si la persona no tiene una venta abierta**, no se guarda en el aire: dice que la agregue al embudo primero.

## 8. Traer el embudo de otro CRM

Lo usa quien administra los leads (`manageServices`). Pantalla: `/w/:ws/leads/importar`.

- **Embudo → Más acciones → «Traer mi embudo»** (también en el tablero vacío): se elige de dónde viene —Kommo, HubSpot, Pipedrive, Zoho, Bitrix24, Clientify, una hoja propia u otro—, la pantalla dice cómo bajarlo tal como está en su documentación, y se sube. CSV, Excel (.xlsx) o el ZIP como llegó, hasta 20 MB y 100.000 filas: los topes de la importación de personas.
- **Uno o dos archivos.** Varios programas bajan los negocios sin el teléfono de la persona: se puede subir también el archivo de contactos, y se unen por lo que traigan en común (el identificador del contacto, el correo o el nombre). Si dos personas se llaman igual y no hay otra seña, no se adivina: queda en la lista de revisar. HubSpot manda los grandes en un ZIP con varios archivos: también se abre.
- **Las columnas se reconocen** por su título en español, inglés y portugués y por lo que traen, y se confirman. Los programas las cambian según el idioma y lo que cada quien eligió, así que nada se da por hecho: lo que no se reconoce va a la nota de cada venta, no se pierde.
- **Las etapas se emparejan una por una:** cada etapa del archivo con una de aquí, o «crear esta etapa». Igual con los embudos, los responsables y los motivos de pérdida. Casi todo viene propuesto.
- **Antes de traer nada**, cómo queda: el embudo con sus etapas, cuántas y cuánto valen; una muestra de ventas ya armadas; y fila por fila lo que queda distinto o por fuera, con el motivo y para descargarlo. Esas filas se corrigen y se suben: lo que ya entró no se repite.
- **Entra en silencio:** sin avisos, sin bienvenidas, sin automatizaciones, sin webhooks y sin mandarles conversiones a los anuncios. Las ventas ganadas antes quedan en la historia de cada persona con su fecha, y **no se suman** a lo que generó la app.
- **Nadie queda con permiso** para recibir promociones por venir en el archivo.
- **Deshacer** durante 7 días: quita lo que trajo y nadie tocó.

### 8.1 Qué pasa con cada venta

- **Quién es:** se busca por el teléfono, por el identificador del otro programa y por el correo, en ese orden. El mismo teléfono con y sin indicativo es la misma persona; la línea de una oficina o un `info@` que comparten dos nombres distintos, no. Una fila sin teléfono ni correo no entra: se dice cuál es.
- **Quien ya estaba aquí se completa, no se pisa.** Solo se llena lo vacío; el nombre que alguien se puso en WhatsApp sí se cambia por el de verdad. Su permiso no cambia.
- **Una sola venta abierta por persona**, como en toda la app. Si el archivo trae varias, sigue la más reciente y las demás quedan escritas en ella. Si la persona ya tenía una aquí, se elige una vez para todas: completarla (de entrada) o no tocarla. Las ganadas y las perdidas entran todas.
- **El estado manda sobre la etapa.** Una ganada o perdida sin fecha de cierre queda con la última que se sepa de ella, y se avisa. Una fecha posterior a la llegada queda en la llegada.
- **El valor** se pasa a la moneda del negocio con la tasa de la fecha de la venta (la de hoy, si sigue abierta). Manda la moneda escrita junto al valor («US$ 300», «Bs. 38.453»), después la de su columna y, si nada la dice, la que se elige en la pantalla. Sin tasa para ese día, el valor queda escrito en la nota y la venta entra sin valor: no se inventa.
- **El próximo paso** solo se pone si es de hoy en adelante. Los vencidos quedan en la nota.
- **El responsable** es alguien del equipo o «Sin responsable», con su nombre en la nota. No se invita a nadie por venir en un archivo.
- **El nombre que la venta tenía allá** («Remodelación cocina») se ve donde va lo que la persona necesita, en el tablero, la lista y su perfil. La historia cuenta cuándo se creó, se ganó o se perdió allá, solo con las fechas que el archivo dice.

### 8.2 Las etapas que se crean

- Solo se proponen las que tienen ventas abiertas: una ganada va a Ganado y una perdida a Perdido, sin llenar el tablero de columnas viejas. Las de fábrica de cada programa quedan en el orden en que se venden.
- Con varios embudos, el que se llama como uno de aquí entra en él y los demás se crean.
- Hasta 12 etapas por embudo. Si no caben, lo dice y se juntan. Si la columna trae más de 60 valores distintos, no parece la etapa y también se dice.
- Una etapa que nadie emparejó entra en la primera, y queda escrito.

### 8.3 Entra en silencio y no suma

- **La regla de las cifras está en un solo lugar** (`Services\Leads\Support\BroughtLeads`): lo que pasó antes de que la venta llegara (`leads.imported_at`) no cuenta; lo que pase aquí después, sí. Una venta traída abierta que se gana aquí es una venta como cualquiera. Vale para el Inicio, Resultados, los indicadores del embudo, el equipo, los informes, la agencia, la API y lo que lee la IA.
- **Los grupos de clientes** se calculan con quienes llegaron sin disparar «entró al grupo». Desde ahí cuentan como cualquiera.
- **«Hoy» no se llena:** entran sin puntaje y sin tareas vencidas, y no salen como «quietos» ni como «Sin próximo paso» hasta que alguien las atienda aquí (`BroughtLeads::attendedHere`).
- **Los contactos del mes del plan** no suben: se cuentan cuando la persona aparece, no por venir en un archivo.
- **La excepción:** si el negocio conectó Imagina Base o guarda a sus clientes interesados en una hoja de Google, sus personas y leads se copian allá como siempre, cada uno con la fecha en que llegó. Es el espejo de sus datos, no un aviso; al deshacer, lo que ya se copió a Imagina Base se queda. La hoja de ventas nunca suma lo que se vendió antes de llegar.

### 8.4 Se corta, se repite y se deshace

- Entra por tandas en la cola y guarda por dónde va en la misma operación que las filas: si se cae, sigue sin repetir ni saltar ninguna. Una a la vez por negocio; si el trabajo se perdió con el servidor, a los 45 minutos se suelta y se puede seguir (`Stalled`).
- El mismo archivo avisa que ya se trajo, y la misma venta (por su identificador en el otro programa o por sus datos) no entra dos veces, aunque haya cambiado de etapa.
- **Deshacer** quita las ventas y las personas que nadie tocó, y devuelve a quien ya estaba lo que tenía. Se queda la venta que alguien movió, escribió, agendó, cotizó o cobró, a la que le guardaron un archivo o le cambiaron el motivo, y la persona que ya escribió, compró o agendó. La pantalla dice cuál se quedó, de quién es y por qué. Las etapas y los embudos creados se van si quedaron vacíos.
- El archivo se guarda cifrado y se borra a los 7 días, con lo que servía para deshacer. Quedan las cuentas y qué ventas ya entraron, sin nombres.

### 8.5 Lo que cambió al construirlo

- **Zoho y «otro programa» no tienen pasos exactos:** no está leída su documentación. La pantalla dice qué buscar y qué debe traer el archivo, sin inventar el nombre de un botón.
- **Bitrix24 solo en CSV:** su otro formato es un Excel de los de antes (.xls) y no hay cómo leerlo sin una librería nueva. La pantalla lo advierte.
- **Las personas del archivo de contactos que no tienen ninguna venta no entran:** esto trae un embudo, no una lista. Se dice cuántas son y se lleva a Clientes → Importar, donde se declara el permiso.
- **El motivo de la pérdida** se empareja con la lista del negocio (§4) si la tiene prendida: se proponen por lo que quieren decir («Muy caro» → «Es caro»), queda el de la lista y, de detalle, lo que decía allá («Es caro · Muy caro para el tamaño»). Sin la
  lista queda como texto, o cambiado por uno que ya se use aquí. «Por qué se pierden» cuenta solo lo que se perdió aquí; agrupar después los textos viejos sí los alcanza, y no impide deshacer.

**Cómo baja su embudo cada programa** (leído de sus páginas el 24 de diciembre de 2026; los nombres van como los da cada una):

| Programa | Dónde | Lo que hay que advertir |
|---|---|---|
| [Kommo](https://support.kommo.com/docs/data-export) | «Pipelines» → un embudo o «All leads» → los tres puntos → «Export» | Hace falta el permiso para exportar. No dice si trae el teléfono y el correo |
| [HubSpot](https://knowledge.hubspot.com/es/import-and-export/export-records) | «CRM» → «Negocios» → la configuración de la vista → «Compartir» → «Exportar» → «Personalizar» → «Todas las propiedades y asociaciones de los registros» | Llega un enlace por correo que vence a los 30 días. Se elige el idioma de los títulos; los valores no se traducen |
| [Pipedrive](https://support.pipedrive.com/es/article/exporting-data-from-pipedrive) | La lista de negocios → el filtro → el engranaje para elegir columnas (también las de la persona) → «...» → «Exportar resultados de filtro» | Solo quien tiene el permiso, y sale lo que esa persona puede ver. Queda 28 días en «Exportaciones generadas» |
| [Bitrix24](https://helpdesk.bitrix24.com/open/19804796/) | «Deals» en vista de lista → «Settings» → el formato → «Export all deal fields» y «Export all contact and company fields» → «Run» | Cada embudo se baja aparte. Su ayuda está en inglés |
| [Clientify](https://ayuda.clientify.com/es/articles/11138173-new-como-exportar-oportunidades) | «Ventas» → «Procesos de venta» → el proceso → la casilla de arriba (todas las páginas) → «Exportar» | Con más de 100 llega por correo |

Ninguno dice los nombres exactos de sus columnas ni cómo escribe las fechas y los valores: por eso se reconocen por parecido y por lo que traen, y si una fecha se puede leer de dos formas en toda la columna, se pregunta con un ejemplo («¿Qué día es «03/04/2026»?»).

## 9. Lo que no entra

- **Dos ventas abiertas de la misma persona** y la ficha de la empresa: después, cuando alguien lo pida.
- **Contratos, firma digital certificada y factura electrónica.** Quien use Imagina Proposals sigue recibiendo aquí sus avisos.
- **Aprobar descuentos por niveles** y paquetes de productos con reglas.
- **Traer el embudo conectándose al otro CRM.** Con el archivo se resuelve en diez minutos y sin otra integración que cuidar.

## 10. Datos

| Tabla | Para qué |
|---|---|
| `sales_quotes` (`sqt_`) | Una cotización: número, versión, contacto, lead, chat, quién la hizo, moneda, impuestos, anticipo, condiciones, hasta cuándo vale, estado, totales, y la aceptación (nombre y firma cifrados, huella de lo aceptado, fecha). El enlace no se guarda: va firmado (`QuoteLink`) |
| `sales_quote_items` | Sus renglones, con el producto o servicio del que salió, el precio de ese día, si es opcional y si el cliente lo eligió |
| `sales_quote_events` | Qué pasó y cuándo: enviada, cambiada, abierta, aceptada, no aceptada, vencida, renovada, retirada. Solo se agrega. Lleva la copia de cada versión que vio el cliente |
| `lead_files` (`lfi_`) | Archivos de la venta, privados |
| `lead_imports` (`lim_`) | Una importación: lo que se leyó, lo que se decidió, cómo queda, por dónde va y cómo terminó. Lo que traiga nombres va cifrado y se borra a los 7 días |
| `lead_import_rows` | Qué hizo cada fila (creó, completó o quedó anotada en otra), con la huella de esa venta en el otro programa, para no traerla dos veces y poder deshacerla |

- `leads` suma `lost_reason_key` (el texto que ya existe queda como detalle) y `status_line`, y `imported_at` con `import_id` en las que vinieron de otro programa; `lead_tasks`, `outcome`; `lead_pipelines.stage_rules`, los datos que pide cada etapa; `payment_links`, `sales_quote_id` y `sales_quote_version` (qué versión paga).
- Todo entra en la exportación, el borrado y la unión de contactos. Al borrar a una persona, la cotización queda con su número y su total, sin nombre, firma ni textos.
- Eventos nuevos del contrato: `quote.viewed`, `quote.accepted` y `quote.declined`; `quote.sent` suma `source: document`.

## 11. Quién construye qué

**El contrato común ya está hecho**, con sus pruebas (`app/Domain/SalesQuotes`, `tests/Feature/SalesQuotes`): las tablas, los modelos, los eventos del contrato, los textos de auditoría, la privacidad (exportar, borrar, unir personas) y tres clases que mandan. Nadie más hace lo que hacen ellas:

**Las cuentas** (`app/Domain/SalesQuotes/Totals`): `QuoteTotals::of($renglones, $condiciones)`. El panel hace la misma cuenta mientras se escribe (`features/sales-quotes/totals.ts`) y las dos pasan los mismos casos (`tests/fixtures/sales-quotes/totals.json`): una regla nueva empieza por un caso. La página del cliente le pregunta al hub. Lo que no se ve a simple vista:

- Cada renglón se redondea a la moneda y el subtotal es la suma de los renglones que se ven. El precio de cada uno **no** se redondea: mil volantes a $85,50 valen $85.500; si el precio lleva decimales, se muestran.
- El impuesto se calcula sobre la suma de los renglones con el mismo porcentaje. «Ya incluidos» sin porcentaje solo dice que lo están.
- El anticipo va hacia arriba, como en las citas, y nunca pasa del total.
- `price: null` es «falta el precio» (no se puede mandar) y `0` es «sin costo».
- En un opcional, `change` es lo que de verdad cambia el total al marcarlo, con su impuesto: es la cifra que ve el cliente junto a la casilla.

**Los pasos** (`QuoteDesk`): crear, duplicar, cambiar, mandar, abrir, aceptar, rechazar, renovar, retirar, borrar, recordar, preguntar, vencer y avisar. Cada uno con la fila bloqueada, su historia (`sales_quote_events`) y su aviso (`QuoteMoved`, después de guardar). Lo que no se puede, `QuoteRefused` con `reason` y el texto para la persona.

- **`sent` va en la misma transacción que encola el mensaje**, para que nunca salga un enlace que no abre ni quede «enviada» una que no salió. Antes, quien manda revisa que el canal pueda (ventana, plantilla, correo).
- **`change` pide la `revision`** que se abrió para editar: si otra persona la cambió mientras tanto, `conflict`.
- **`opened` lo llama solo la página**, y solo cuando abre una persona: ni la vista previa de WhatsApp, ni un robot, ni alguien del equipo.
- **`QuoteMoved`** dice qué pasó, en qué versión, quién lo hizo y si vale la pena contarlo (`tell`). De ahí salen los avisos, la franja del chat y el valor del lead. Trae dos que no están en la historia: `expiring` (mañana se vence) y `paid_anyway` (entró un pago de una que el negocio ya había cambiado o retirado: no quedó aceptada y hay que decirle al cliente qué sigue).
- **El reloj** (`igr:sales-quotes:tick`, cada 15 minutos) vence, avisa las que se vencen mañana y retoma un pago cuya cotización no se enteró.
- **El enlace del cliente** es `QuoteLink`: va firmado, no se guarda, y es el mismo en todas las versiones. Caddy ya lo tapa en los registros.

**El dinero** (`QuoteMoney` y `QuoteCharge`): `QuoteMoney::of` dice cuánto ha pagado, cuánto falta y qué toca cobrar (el anticipo, todo o el resto). `QuoteCharge` es la única que cobra:

- **`handle`** da el enlace para pagar lo que toca. Uno solo vigente: pedirlo otra vez devuelve el mismo, y si ya no es lo que toca (cambió la cotización, marcó un opcional, entró un pago), cierra el de antes aquí y en la pasarela. Va con su chat y su lead, para que la venta cuente donde nació.
- **`record`** anota lo que pagaron por fuera (efectivo, transferencia, datáfono). También es aceptarla. Se deshace como los pagos de un lead.
- **Pagar es aceptar la versión que cobraba ese enlace** (`payment_links.sales_quote_version`). Si el negocio la cambió mientras el pago venía en camino, el pago cuenta y la versión nueva **no** queda aceptada sola: nadie acepta lo que no vio.
- Un pago que llega cuando ya no debe nada no suma: queda «por devolver» en Cobros y al cliente no se le dan las gracias por pagar dos veces.

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | La cotización en el panel: hacerla, mandarla, la franja, la lista, las plantillas, los ajustes y el PDF (§2.1, §2.2, §2.4) | `9201xx` | `sales-quotes.json` |
| **B** | La página del cliente, la aceptación, el pago, los avisos, la automatización y el agente que la prepara (§2.3, §2.4, §2.5) | `9202xx` | `sales-quotes-public.json` |
| **C** | Los datos por etapa, los motivos, «¿Cómo te fue?», en qué va y los archivos (§3 a §7) | `9203xx` | `leads-close.json` |
| **D** | Traer el embudo (§8) | `9204xx` | `leads-import.json` |

**Lo que cada parte tiene que recordar:**

- **A:** cada quien ve las cotizaciones de las personas que puede ver. La vista previa del equipo no cuenta como abrirla. `Services/Queries/ServicesResults::quotes()` suma estas sin contar dos veces el lead que pasó por una etapa de cotización. En «Anotar un pago» del lead, si tiene una cotización aceptada que todavía debe, sale elegida y el pago va por `QuoteCharge::record`.
- **B:** las rutas de la página van en la lista de `tests/Unit/Config/EdgeRoutingTest.php`. La automatización 22 corre una vez por cotización, también sin lead, y se detiene al aceptarla, al decir que no o si la persona escribe. Las variables `cotizacion.*` de los mensajes sirven para estas (enlace, número, hasta cuándo vale). «Cobros» y su CSV dicen de qué cotización es cada pago. El aviso de una que no salió de un chat abre la cotización.
- **D:** una cifra nueva que lea leads por fecha pasa por `BroughtLeads` (`tests/Feature/Leads/Import/PastSalesInventoryTest.php` falla hasta que se anote qué hace con los traídos); algo nuevo que escuche a una persona o a un lead, o que corra por reloj, se anota en `SilenceInventoryTest.php`; y una tabla nueva con `lead_id` dice en `UndoLeads` si es parte de la venta (`WITH_LEAD`) o señal de que alguien la trabajó (`WORKED`).
