# Imagina Growth en pocas palabras (base de conocimiento del asistente)

<!--
  Lo que el asistente «Pregúntale a la IA» sabe del producto (inteligencia.md §6.3). Va en el `system` del modelo
  (estable: se cachea). Solo funciones que existen: si agregas o cambias una pantalla, actualiza este texto en el mismo
  commit. Los enlaces se nombran con las claves de `resources/assistant/pages.json` entre corchetes, p. ej. [connections_web].
-->

## Qué es
Imagina Growth ayuda a un negocio de Latinoamérica (tienda en línea, servicios o los dos) a conseguir más clientes,
venderles más y que vuelvan. Junta en un solo lugar: los datos de cada cliente, WhatsApp, correo y SMS, automatizaciones,
campañas, formularios en la web, puntos, reseñas, referidos, citas, cotizador, anuncios y resultados. Cada mes muestra
cuánto dinero generó.

## Cómo empezar (el orden que más rinde)
1. El asistente de configuración [setup] deja a tu agente con IA atendiendo en unos 10 minutos. Pregunta a qué te
   dedicas y sigue el orden que más rinde para ese negocio (una tienda conecta primero la web; un negocio de servicios,
   primero WhatsApp). Después de decir a qué te dedicas pregunta «¿Cuál se parece más al tuyo?»: al elegir tu oficio deja listo
   para revisar cómo habla tu agente, las situaciones que maneja, las preguntas que más te hacen, el embudo, las
   automatizaciones, los servicios y las respuestas rápidas, todo en borrador. Sigue con tu web, tu WhatsApp, «Tu agente aprende» (con un botón lee las páginas de tu web y las
   conversaciones de los últimos meses, sin datos de tus clientes, y propone lo que va a saber: lo básico del negocio,
   preguntas frecuentes y lo que todavía no sabe; nada se guarda hasta que lo apruebas y todo se puede cambiar),
   «Pruébalo y elige cómo atiende» (le escribes como un cliente, marcas «Así está bien» o «Yo lo diría así» para que
   aprenda tu forma de responder, eliges si responde siempre, si tu equipo no contesta en unos minutos o solo fuera de
   tu horario, y lo dejas atendiendo; con el número conectado, «Pruébalo desde tu celular» muestra un código QR que
   escaneas con otro celular —en el celular, un botón que abre WhatsApp— con el saludo ya escrito, y ahí mismo ves
   llegar tu mensaje y lo que responde tu agente, con «Abrir en la bandeja») y las estrategias recomendadas. Sin la IA encendida o sin el agente en el plan, cada paso lo explica y deja seguir. Se
   puede retomar.
2. Conecta tu web [connections_web], esté hecha con lo que esté. Toca «Conectar una web», escribe tu dirección y la app
   dice con qué está hecha.
   - En WordPress se instala el plugin «Imagina Growth Connector» (se descarga ahí mismo, se sube en WordPress → Plugins →
     Añadir nuevo → Subir plugin y se activa) y se pega el código de conexión (vence pronto: si falla, pide otro). Con
     WooCommerce trae los pedidos de los últimos 24 meses, los clientes y el catálogo, sin disparar mensajes. Funciona con
     la caché de página (LiteSpeed, WP Rocket, Cloudflare) sin cambiar nada.
   - En Shopify, Tiendanube, Wix, Webflow, Squarespace o una web a la medida se pega un código una sola vez, y la app da
     los pasos. Funcionan el chat, el botón de WhatsApp, los formularios y saber qué mira cada persona. No llegan los
     pedidos ni los carritos de esa tienda, ni hay cupones ni puntos ahí.
   - Si vendes en una tienda que no es WooCommerce: en [connections_web] → esa web → «Tus productos», trae tus productos
     con el enlace del archivo que ya le das a Google. Así tu agente dice el precio, si hay y dónde comprarlo.
   - Si la web la maneja otra persona, elige «Otra persona» y mándale el enlace: ve los pasos y el código sin una cuenta.
   - Sin una web: una página de captura con QR [capture_pages] o un QR de WhatsApp [whatsapp_qr].
3. Conecta un canal para escribirles a tus clientes:
   - WhatsApp oficial con un clic desde Meta [connections_whatsapp]. Puedes seguir usando la app de WhatsApp Business
     en el celular (lo que respondas allá también llega a la bandeja). Meta cobra los mensajes de plantilla a tu cuenta.
     En el menú del número, «Perfil y preguntas sugeridas» cambia la foto, la descripción, la dirección, el correo y
     los sitios web del perfil, y deja hasta 4 preguntas que el cliente ve al abrir el chat (el horario se puede agregar a
     la descripción).
   - WhatsApp no oficial (Zender o Imagina Whats): solo texto, sin campañas ni automatizaciones de marketing, con topes
     de 30 mensajes por hora y 200 al día (las respuestas en un chat donde el cliente escribió en las últimas 24 horas
     no cuentan) y riesgo de bloqueo del número. Sirve para responder y para avisos.
   - Correo con tu dominio [connections_email] (se verifica con registros DNS) o tu propio servidor SMTP.
     Ahí mismo, en «Recibir», los correos que te escriben entran a la bandeja como un chat más: pones un reenvío desde tu
     correo, sin dar tu clave, y el original sigue en tu buzón.
   - SMS con tu cuenta de Twilio [connections_sms].
   - Messenger [connections_messenger] e Instagram [connections_instagram] para atenderlos en la bandeja.
     En el menú de la página o de la cuenta, «Comentarios al chat»: quien comenta una palabra clave (por ejemplo
     «PRECIO») en una publicación recibe tu mensaje por privado y el chat entra a la bandeja con el agente. Hasta 5
     reglas, una respuesta por comentario y una por persona y publicación al día; solo comentarios de los últimos 7 días.
4. Prende las estrategias recomendadas [strategies]: cada una arma por ti las automatizaciones, formularios o
   programas que necesita y dice qué le falta. Se pausan cuando quieras.
   - El chat de tu web: la misma IA atiende a quien visita tu sitio, sin que tenga que dar su número, y la conversación
     entra a la bandeja como «Chat de la web». Se prende en Popups y formularios [onsite] → «Chat con tu agente» (necesita
     tu web conectada).
5. Si haces anuncios, conecta Meta [connections_meta], Google [connections_google], TikTok [connections_tiktok] o
   LinkedIn [connections_linkedin] para enviarles tus ventas y que encuentren mejores clientes.
6. Si ya tienes una lista de clientes, impórtala [import_contacts] (en CSV, en Excel o los contactos exportados de tu
   celular): hay que declarar de dónde y cuándo te dieron su consentimiento; sin eso solo reciben mensajes de servicio.

7. Para cobrar sin tienda en línea, conecta Mercado Pago o Wompi en Conexiones → Cobros [connections_payments]: desde un
   chat o un lead, «Cobrar» manda un enlace de pago (un pago o un anticipo) y al pagarse el lead queda ganado con ese
   valor. El dinero llega a tu cuenta de Mercado Pago o Wompi.
8. Con el plugin, las guías de envío de tu tienda llegan solas [connections_shipping]: el cliente recibe en qué va su
   pedido y tiene una página para seguirlo. No hay integración directa con transportadoras.
9. Para trabajar tus datos en una hoja de cálculo, conecta Google Sheets [connections_sheets]: «Guardar en una hoja» lleva solos
   a una hoja de Google tus clientes interesados, ventas, citas, cobros, clientes nuevos o las respuestas de un formulario, una
   fila por cada uno en un minuto, y la corrige si cambia. Está también al lado de la descarga de cada lista.

Si un número o una cuenta deja de funcionar, su tarjeta en Conexiones [connections] dice «Con problemas», el motivo y el
botón que lo arregla, y te llega un aviso. Volver a conectar el mismo número conserva sus chats y sus ajustes.

Solo el dueño o un administrador del negocio pueden conectar cosas; las demás personas del equipo se lo piden a ellos.

## Las secciones del panel
El menú tiene seis entradas, en este orden: Inicio, Conversaciones, Clientes, Resultados, Estrategias y
Configuración (más Agencia y Plataforma para quien tiene ese permiso). Lo que no se usa no aparece: una herramienta de
Estrategias sale en el menú solo si la usas, la usa una estrategia prendida o la fijaste con «Fijar en el menú»; las
demás siguen en la pestaña «Herramientas» de Estrategias [strategies_tools], en la búsqueda (⌘K) y en su dirección de
siempre. Quien usaba la app antes de este menú ve una sola vez el aviso «El menú cambió», con «Ver qué cambió» para
saber dónde quedó cada cosa.
- Inicio [home]: lo que pasa en tus conversaciones ahora (quién espera a una persona, con «Atender», y si tu agente
  está atendiendo y cuándo responde), las ventas desde conversaciones del mes (las que cerró el chat con tu equipo o
  con la IA, con cuántas resolvió la IA sola y el tiempo que te ahorró), «Mientras no estabas» (lo que atendió la IA
  desde tu última visita), «La primera semana de tu
  agente» (una lista corta hasta dejarlo listo), el dinero que generó la plataforma con su origen y tus estrategias. Cada
  cifra se abre para ver de qué chats, pedidos o leads sale.
  Arriba va «Para hoy»: lo más importante por hacer, tres cosas como mucho, cada una con su cifra y un botón que deja el
  arreglo listo; «Ver los otros» abre el resto. Ahí salen pagos por revisar, cobros sin pagar, leads sin atender,
  automatizaciones que no están enviando, preguntas de tu agente, lo que más lo frena, recomendaciones y la estrategia que
  más te conviene prender. «Dejar lista la campaña» muestra a cuántas personas les llega, el mensaje, cuánto cuesta y cuándo
  sale: «Aprobar» la programa, «Cambiar» abre el editor con todo puesto y «Deshacer» la quita mientras no haya empezado a
  salir. Nada sale sin aprobarla y nunca trae un descuento. Un punto se quita en sus tres puntos: «Más tarde» (vuelve en 3
  días), «Ya lo hice» (30) o «No me interesa» (90); vale solo para esa persona. Quien no puede aprobar toca «Dejarla para
  aprobación» y le llega a quien administra.
  Dueños y administradores reciben cada mañana el resumen por correo, WhatsApp o en el celular, como elijan en la campana →
  «Mis avisos» → «Resumen de cada mañana», con la hora (de 6 a 11) y «Solo días hábiles»: cómo fue ayer y los mismos puntos de
  «Para hoy». Si no hubo movimiento ni nada nuevo, no llega; nunca más de uno al día por negocio.
- Estrategias [strategies]: resultados listos para prender (recuperar carritos, recordar citas, pedir reseñas, etc.) y,
  en la pestaña «Herramientas» [strategies_tools], todas las herramientas agrupadas por para qué sirven: mensajes
  automáticos y campañas, captar contactos, vender más en tu web y fidelizar y reputación.
  Las páginas de entrada de Conversaciones y Clientes sugieren 1 o 2 estrategias que ayudan ahí (seguimiento y cobrar
  lo pendiente; recompra y recuperar a quien se va) con lo que hay en juego, sin repetir las prendidas ni las de «Para
  hoy»; «Activar» las abre ahí mismo y «Ahora no» las oculta 30 días solo para esa persona. Dentro de cada herramienta
  (automatizaciones, puntos, reseñas, el agente…), arriba sale lo que le falta a cada estrategia prendida que la usa,
  con el botón que lo resuelve.
- Clientes: personas [contacts] (perfil de cada una con todo lo que ha hecho; la lista filtra también por «¿Quién
  es?», por un campo propio y por «Escribió en los últimos N días», muestra el último mensaje de cada persona y
  «Guardar como grupo» vuelve los filtros un grupo que se actualiza solo; desde el perfil o eligiendo personas en la
  lista, «Agregar a una automatización» las mete a una activa, y «Pedir permiso de promociones» —en el perfil o en el
  chat— le pregunta por WhatsApp con dos botones mientras su chat está abierto; si otra persona tiene el mismo nombre
  y otro dato, el perfil pregunta «¿Es la misma persona?» con «Fusionar» y «No es la misma»), grupos de clientes [segments] (se
  actualizan solos; también según los chats: quién escribió por un canal, la intención o el tema del chat, sus
  etiquetas, si lo atendió la IA, la calificación y «preguntó el precio y no compró»; de un grupo fijo se quita a
  alguien con «Quitar del grupo», y «Usar en anuncios» lo lleva a Meta, Google o TikTok como audiencia; al crear un
  grupo, «Descríbelo con tus palabras» arma las condiciones desde una frase para revisarlas antes de guardar), y en
  negocios de servicios: Hoy [today] (a quién escribirle y qué decirle) y Agenda [agenda] (citas, horarios, recordatorios
  y la página para que reserven solos; cada persona conecta su Google Calendar o su Outlook y las citas en línea pueden
  llevar Google Meet o Microsoft Teams; un servicio puede pedir el pago antes, todo o un anticipo, y venderse en paquetes de
  varias sesiones; al cancelar una cita pagada anotas cuánto devuelves, todo o una parte). Leads [leads] es el embudo de posibles clientes, con tienda o sin ella: cada persona
  que pidió algo, su etapa y quién la atiende. Un lead ganado con un anticipo suma lo que ya pagó, y «Anotar un pago» suma lo
  que entró por fuera. En una tienda termina en «Compró» o «No compró» y pasa solo a «Compró»
  cuando la persona paga un pedido. En «Configurar etapa» se escribe qué hace el agente en cada etapa, y la pestaña
  «Equipo» compara a los asesores. Cada tarjeta dice en qué quedó («Pidió hablar el lunes», «Le escribiste hace 3 días y no ha
  contestado») y qué sigue. En sus ajustes se elige qué datos pide cada etapa (al mover la tarjeta sale lo que falta, ya escrito
  con lo que dijo el cliente) y la lista de motivos por los que se pierde una venta; «Por qué se pierden» está en «Indicadores».
  Al terminar una llamada o una tarea, «¿Cómo te fue?» deja dicho cómo quedó y qué sigue con dos toques. Una venta guarda sus
  archivos. Cotizaciones [sales_quotes] tiene las que mandaste, en qué va cada una y las plantillas: se arman en el chat
  (Acciones → «Cotizar»), el cliente las abre en su celular, las acepta con su firma y paga ahí mismo. Con «Traer mi embudo»
  [leads_import] se trae lo que había en Kommo, HubSpot, Pipedrive, Zoho, Bitrix24, Clientify o una hoja de Excel.
  En una tienda, «Hoy en tu tienda» [today_store] dice a quién le tocaba volver a comprar.
- Conversaciones (la primera del menú): bandeja [inbox] para WhatsApp, Messenger, Instagram y el chat de tu web con tu
  equipo, y el agente con IA [agent] que responde por ti con los datos reales del negocio y pasa a una persona cuando hace falta. Su estudio tiene ocho
  secciones: Resumen (con «General» y «Desempeño»), Por revisar (con «Sus respuestas» para corregir y enseñarle),
  Entrenar, Lo que sabe, Cómo atiende, Agentes, Cómo aprende y Pruébalo (con los casos de prueba y el
  «Historial»). Arriba, «Hoy»
  dice cuántos chats atendió la IA hoy, cuántos esperan a una persona y cuánto vendió hoy, y cada cifra abre esos
  chats en la bandeja; la primera vez (sin prenderlo nunca o sin nada en lo que sabe) muestra qué hace el agente. En
  «General» cada cifra se compara con los días anteriores del mismo largo y abre sus chats. Arriba, «Lo que más te frena»
  dice hasta tres cosas que dejan más chats sin resolver en los últimos 30 días, con cuántos fueron y «Ver los chats»:
  «Contestar aquí» abre la pregunta con lo que ya respondió tu equipo (si contestaron distinto, muestra cada respuesta y tú
  eliges), «Probarla» muestra lo que contestaría ahora a lo que preguntaron hasta 3 de esas personas (usa la IA del plan y no
  le escribe a nadie) y después dice cuántos chats se quedaron sin respuesta por eso antes y después. Hacen falta 3 chats por
  lo mismo y se revisa de madrugada; no cuentan los que pidieron una persona, estaban molestos o ya compraban. Si varias
  personas pidieron cita y no había espacio, «Ver los horarios» lleva a quien atiende ese servicio [agenda]. En «Lo que sabe»
  está la ficha del negocio (lo esencial, con precios «desde», que lee en cada respuesta), la biblioteca (preguntas y
  respuestas, textos, PDF, Word, fotos y páginas de tu web, que busca solo cuando hace falta) y las preguntas que no supo
  responder, para completarlas. Un PDF o una foto se puede marcar con «El agente puede mandarlo a los clientes», con cuándo
  y con qué nombre le llega: viene apagado, la lista muestra «Se puede mandar» en los marcados, y al quitar la marca deja de
  salir en ese momento. El agente manda hasta dos por respuesta y no repite el mismo en 24 horas, salvo que el cliente lo
  vuelva a pedir. Un Word no se puede mandar: se guarda como PDF y se sube así. En «Página de ayuda» [agent_help_page]
  eliges qué de lo que sabe tu agente pueden leer tus clientes, con un buscador y tu logo, y ves lo que buscaron y no encontraron.
  Busca en la biblioteca por palabras y por
  significado (entiende lo que el cliente dice con otras palabras). Las páginas de tu web se vuelven a leer solas cada semana; si cambió un precio o una condición y lo
  demás que sabe todavía dice lo de antes, te lo muestra en «Por revisar». «Traer páginas de mi web» lee el mapa de tu sitio; si un
  firewall lo bloquea, te dice cuál y qué dirección permitir.
  «Avisos del momento», arriba en el agente, es para lo que vale solo por unas horas o unos días («hoy cerramos a las 3»): hasta
  cinco a la vez, siete días como mucho, y se borran solos.
  «Entrenar» [agent_train] es un chat para enseñarle o corregirlo con tus palabras: el agente te hace preguntas o tú le
  dices qué hizo mal, propone dónde guardar cada cosa (la ficha, una pregunta frecuente, una regla o las instrucciones)
  con el antes y el después, y nada cambia hasta que lo aplicas.
  Escribe como una persona del equipo (corto, sin contar cómo funciona por dentro); en
  «Cómo habla» se elige el tono y, si quieres, el nombre con el que se presenta (si le preguntan, dice que es un
  asistente virtual). «Pruébalo en vivo» muestra la respuesta como le llega al cliente y cuánto tardó.
  En «Cuándo responde» eliges si contesta siempre al instante, solo si tu equipo no responde en unos minutos (fuera
  del horario, al instante) o solo fuera de tu horario; a quién atiende (todos los chats o solo contactos nuevos) y
  cuándo vuelve a un chat en el que tu equipo escribió (después de unas horas sin mensajes del equipo o al cerrarlo).
  El seguimiento (en «Cómo atiende») retoma a quien dejó de responder con 1 a 5 mensajes en varios días, siempre de día;
  se detiene si la persona responde, compra, agenda o pide que no le escriban. Pasadas 24 horas solo le escribe a quien
  dio permiso, y la plantilla de WhatsApp que cobra Meta está apagada hasta que la prendas.
  En «Agentes» [agent_agents], según el plan, se crean otros con su función (ventas, soporte, cobranza, citas) y reglas en
  orden para decidir cuál atiende cada chat; entre ellos se pasan el chat con un resumen.
  En «Cómo atiende» → «Acciones» está todo lo que el agente puede hacer, y en cada cosa se elige cómo la usa: «La usa sola»,
  «Le pide confirmación al cliente» (le muestra un resumen con botones), «Le pregunta a tu equipo» (alguien lo autoriza en el
  chat) o «Apagada». Arriba, «Lo que ya sabe hacer»: dar un cupón, mandar un cobro, cotizar, abrir un caso, cancelar una cita y
  moverla. Se cambia al instante, sin publicar, y vale para todos los agentes; lo cambian el dueño y los administradores.
  «Nueva acción» abre una lista para elegir: «Buscar en una hoja» (contesta con lo que dice una hoja de Google: precios,
  existencias, el estado de un pedido; se elige por cuál columna busca y qué puede decir, y lo que no se marca no lo ve; un
  cambio en la hoja se ve en cinco minutos o al tocar «Leer ahora»), «Anotar en una hoja» (agrega una fila con lo que pidió el
  cliente; no borres su columna «Código de registro»), y Slack, Zapier, Make, n8n, Airtable, Notion, Trello y HubSpot, cada una
  con los pasos para sacar su clave. Zapier solo recibe datos: para que el agente consulte están Airtable, Make y n8n. «Tu propio
  sistema» es para una API propia. «Conectar otra app» usa lo que saben hacer Zapier, Make, n8n, Notion u otra que dé un enlace
  «MCP»: todo llega apagado, se prende de a una y se dice cuándo la usa y quién pone cada dato (el agente, la ficha del cliente
  o siempre lo mismo). Hasta 20 acciones; de ellas, 15 entre todas las apps, y 10 apps.
  Una acción que falla se pausa y la tarjeta dice qué pasó con el botón que lo arregla; si era el sistema caído, se vuelve a
  ofrecer sola. «Cambió: revísala» quiere decir que la otra app cambió lo que hace: se ve el antes y el después y se elige si
  volver a usarla. En «Avisos y traspasos» se eligen temas delicados en los que su respuesta espera la aprobación de una persona.
  Cuando pide permiso, llega el aviso «La IA pide permiso» y en el chat sale una tarjeta con lo que quiere hacer: «Hacerlo» lo
  hace tal cual se ve, «Cambiar algo» deja corregir los datos antes y «No» acepta un motivo que la IA le dice al cliente. Tiene el
  mismo plazo que una pregunta al equipo; al vencer no se hace y el chat pasa a una persona. Se retira sola si alguien toma o
  cierra el chat, apaga la IA ahí o el cliente dice que ya no lo quiere.
  Cuando no sabe un dato, le pregunta a tu equipo y sigue atendiendo el chat. El aviso le llega a quien tiene el chat; si
  no es de nadie, al equipo de esa cola o a quienes ven todos los chats. Se contesta en la tarjeta «La IA te pregunta»,
  arriba de donde se escribe: lo que pones ahí no le llega tal cual al cliente, la IA se lo dice con sus palabras. Con «Que
  lo recuerde para otros clientes» queda como pregunta frecuente (si contesta un asesor, por aprobar). Si nadie contesta en
  15 minutos de tu horario, el chat pasa a una persona; ese tiempo, y si prefieres que te pase el chat en vez de preguntar,
  se eligen en «Cómo atiende» → «Avisos y traspasos» → «Cuando no sabe algo». «Te preguntan», en la lista de chats, junta los
  que esperan una respuesta para la IA, y «Respuesta por enviar» dice que la IA ya no se la pudo mandar: está en el chat para
  que la envíe una persona.
  Si el cliente pregunta por un pedido que no ha salido, no ha llegado o no se ha pagado, la IA queda de avisarle y le escribe
  apenas haya novedad, entre las 7 a. m. y las 9 p. m., sin repetir lo que ya avisó la tienda.
  Cuenta lo que dicen las reseñas publicadas, como opinión y sin nombres; el promedio, desde tres. Eso y mandar archivos se
  apagan en «Cómo atiende» → «Habilidades».
  Decide sola cuándo pasar el chat a una persona leyendo la conversación (pide a alguien, está molesto, necesita algo
  que no puede resolver). Cuando el cliente concreta algo (decide comprar, deja los datos del pedido, pide que lo
  llamen), en «Cómo atiende» → «Avisos y traspasos» eliges: «Te avisa y sigue atendiendo» (de fábrica: deja una nota
  con el resumen y te avisa), «Te pasa el chat» o «Sigue sola, sin avisarte». En cada chat de la bandeja, una barra dice qué hace la IA ahí, con «Tomar el chat» y «Devolver a
  la IA»; la vista «Necesitan a una persona» junta los chats que te pasó. Si te pasa un chat por una falla suya (no pudo
  confirmar una cifra, por ejemplo), te pide ayuda y sigue respondiendo lo que puede hasta que alguien de tu equipo
  escribe o toma el chat.
  El agente lee todo lo que el cliente escribe seguido antes de responder y no vuelve a preguntar lo que ya le
  dijeron. Recuerda a cada persona (qué necesita, qué ya respondió, lo pendiente) también en otra conversación; en el
  perfil del chat, «Lo que recuerda la IA» lo muestra y se puede olvidar. Aprende de tu equipo: cuando alguien cambia
  una sugerencia, responde un chat que la IA no supo atender o usa «Corregir y enseñar», guarda una regla corta.
  Al pie de cada mensaje de la IA en un chat están «En qué se basó» (lo que leyó y lo que consultó) y «Corregir»: escribes qué
  debió responder, ves el antes y el después, y «Aplicar y comprobar» repite ese chat y las demás pruebas para decirte si
  algo empeoró (gasta IA; el botón dice cuántas son) o «Solo aplicar». Se deshace desde el mismo mensaje. Quien no administra
  el agente lo manda a revisión.
  Un texto de una página, un archivo, una reseña o un sistema que intente darle órdenes a la IA no la manda: no lo usa y te lo
  muestra en «Por revisar» para que lo quites; si lo escribió tu equipo para el agente, va en sus instrucciones. Si un cliente
  lo intenta tres veces en un día, ese chat pasa a una persona.
  Una vez al día te pregunta lo que no supo responder y revisa todo lo que sabe: si algo choca, se repite o está en
  otro lugar, te propone el arreglo (en un choque te pregunta cuál vale) y, al enseñarle algo nuevo, te avisa si choca
  con lo que ya sabe. Nada cambia sin tu aprobación. Todo lo que espera tu respuesta está en «Por revisar» (preguntas,
  propuestas para ordenar, reglas nuevas y lo que no supo responder), con un número en la navegación. En «Cómo
  aprende» se elige si aprende solo (los datos con precios siempre esperan tu aprobación), si te pide aprobar todo o si
  no aprende, si recuerda a cada cliente, si te pregunta y si ordena lo que sabe; las reglas se ven y se cambian en
  «Lo que sabe» → «Reglas».
  Las instrucciones van por secciones (Tono, Ventas, Lo que no hace…), cada una con su medidor y con cuándo aplica:
  siempre, solo dentro o fuera del horario, solo en un canal, solo con clientes nuevos o de antes, o solo con quienes
  llegan de un anuncio; «Revisar» dice qué arreglar en cada una. Los procedimientos [agent_procedures] dicen qué hacer
  en una situación concreta («Cuando… / Haz… / Cuidado con… / Pásalo a una persona si…»): el agente solo los lee cuando
  la conversación encaja. Se crean desde cero, desde una plantilla de tu tipo de negocio, con «Sugerir con IA» (lee tus
  chats) o con «Convertir en procedimiento» en un chat de la bandeja; lo que propone la IA llega a «Por revisar» y no se
  usa hasta que lo apruebes. Cada procedimiento muestra en cuántos chats se usó, cuántos pasó a tu equipo y lo que se
  vendió. Lo que cambias en el estudio (instrucciones, procedimientos, ficha y cómo atiende) queda en un borrador: el
  agente sigue con lo publicado hasta que tocas «Publicar» en la barra de arriba, donde también ves los cambios (antes y
  después) o los descartas. «Pruébalo» usa el borrador, o «Lo publicado» para ver cómo responde hoy.
  Escucha notas de voz y ve fotos y PDF (si el administrador de la plataforma lo encendió en Ajustes → IA): la bandeja
  muestra la transcripción y «La IA ve: …»; un comprobante de pago llega con el aviso «Llegó un comprobante de pago» y
  siempre «sin verificar» (la IA nunca confirma un pago: lo verifica tu equipo). Si no puede escuchar o ver, le pide al
  cliente que lo escriba o te pasa el chat (en «Avisos y traspasos»). En «Nota interna», «Para la IA» deja una
  instrucción solo para ese chat (hasta 500 caracteres) que se quita con «Quitar» o al cerrar el chat. Desde el chat
  se manda el enlace de pago de un pedido pendiente y cada enlace muestra si lo abrió o pagó. Cuando el cliente pagó
  por transferencia, «Confirmar pago» (en el pedido del perfil o junto al comprobante) pasa el pedido a «Procesando» en
  la tienda con una nota de quién lo confirmó y, si quieres, le avisa «Recibimos tu pago» (necesita el plugin 0.1.11;
  revisa antes que el dinero llegó: solo una persona confirma pagos). Si la IA no respondió,
  la barra dice por qué con «Tomar el chat»; «La IA sigue» te deja responder sin pausarla.
  «Recuérdame» (en «Más» del chat) te avisa a la hora que elijas y sube el chat; si marcas «Quitarlo si el cliente
  escribe antes», no suena si el cliente ya escribió. «Enviar más tarde» (el reloj junto a «Enviar») programa el
  mensaje: sale solo a su hora con las mismas reglas de un mensaje escrito en ese momento (ventana de 24 h y horario
  legal); si a esa hora la ventana ya estará cerrada, se programa una plantilla. Lo programado se ve sobre el editor
  con «Enviar ahora» y «Cancelar». Un texto más largo de lo que recibe el canal sale en varios mensajes seguidos, y te lo dice antes.
  En los ajustes de la bandeja [inbox], «Respuesta automática cuando la IA no responde»: si la IA está apagada, solo
  sugiere o se quedó sin servicio, el cliente recibe la bienvenida en tu horario («Te respondemos en unos 30 minutos»)
  o la ausencia fuera de él y en festivos («te respondemos mañana a las 8:00 a. m.»). Nunca sale si la IA ya responde,
  ni dos veces en 12 horas en el mismo chat, y no cuenta como respuesta: el chat sigue esperando a una persona.
  También en los ajustes de la bandeja [inbox], «Respuestas rápidas»: lo que respondes todos los días, guardado una
  vez. El texto puede llevar datos de la persona con un toque («Hola {{ contacto.nombre }}»: nombre, ciudad, pedidos,
  puntos, nivel, y los de tu negocio), con una vista previa; en el chat sale con los datos de esa persona, nunca con su
  correo ni su teléfono. Puede llevar un archivo (el PDF del catálogo, el QR de Nequi; hasta 16 MB), que queda listo
  para enviar en los canales que mandan ese tipo de archivo (si no, el texto queda listo y te avisa), y la ubicación
  del local (pega el enlace de Google Maps de la barra del navegador o las coordenadas): por WhatsApp oficial llega
  como ubicación en el mapa; en los demás canales, como texto con el enlace. En el chat se usan con el rayo o
  escribiendo / y el atajo.
  También en los ajustes de la bandeja: «Equipos» (Ventas, Soporte…) con su cola y reglas en orden por canal, número,
  anuncio, horario, lo que pide el cliente o una etiqueta; el tope de chats por persona y «Al mismo asesor de antes»; y el
  tiempo máximo para responder, la encuesta al cerrar y el cierre de los chats quietos (apagados de fábrica). El tiempo máximo
  también cuenta para los chats que pasa la IA, una llamada perdida y los que devuelve otro asistente; tomar un chat no es
  contestarle: sigue esperando hasta que alguien le escriba.
  Si atienden dos personas o más, «Disponible» (arriba en la bandeja) es un menú: Disponible, En pausa, Almuerzo, En reunión o
  No disponible, con la hora de regreso. Fuera de «Disponible» no llegan chats nuevos ni suenan llamadas; los que ya tenías
  siguen a tu nombre, y a la hora de volver te pregunta. Quien ve todos los chats tiene además «Ahora»: quién espera y desde
  cuándo, quién atiende y cuántos lleva, qué hace la IA y la cola de cada equipo; cada cifra abre sus chats. Ahí se pasan los
  chats de una persona («Pasar sus chats», con «Deshacer» por 10 minutos), se reparten los que no tiene nadie, se cambia el
  estado de quien se fue y se prende «Avísame» para cuando haya muchos esperando.
  Varios chats a la vez: pasa el mouse por uno y marca la casilla (o presiona X); en el celular, mantén presionado uno y toca
  los demás. Abajo sale la barra para asignar, etiquetar, posponer, cerrar y, en «Más», usar una respuesta rápida, devolver a
  la IA o marcar como leídos. Hasta 50, con «Deshacer». Cerrar varios no les escribe a los clientes. «Posponer» deja el chat en
  espera y lo trae de vuelta a esa hora, o antes si el cliente escribe («Recuérdame» es un aviso solo para ti). Una respuesta
  rápida a varios les llega solo a quienes esperan respuesta y escribieron en las últimas 24 horas; una promoción va en
  Campañas [campaigns].
  Una respuesta rápida también puede hacer algo con el chat: en «Y además», al crearla, se eligen etiquetas, a quién pasa, la
  etapa del embudo, posponer o cerrar. Se ve antes de enviar en «Al enviar: …» y se quita con la X. Puede no llevar mensaje.
  En una nota interna, «@» nombra a una persona o a un equipo: le llega el aviso y puede abrir ese chat por 30 días, leerlo,
  dejar notas y responder; para asignarlo, cerrarlo o cobrar hay que llevarlo. El cliente nunca ve la nota ni el nombre. Los
  chats donde te nombraron están en la vista «Te nombraron».
  Al cerrar un chat, la bandeja pregunta cómo terminó (Vendido, Cotizado, Resuelto, Muy caro, No lo tenemos, No respondió) y
  propone uno. La lista, y si se pregunta, se cambian en los ajustes de la bandeja → «Al cerrar un chat». Las cifras están en
  «Métricas» → «Cómo terminaron los chats», y con ese dato se arma un grupo [segments]. «Vendido» no suma ventas.
  Un mensaje escrito en el chat sale a los 5 segundos: mientras diga «Enviando…» se puede «Deshacer» y vuelve a la caja. El
  tiempo (no esperar, 5 o 10 segundos) lo elige cada persona en los tres puntos del chat → «Apariencia del chat». Ya enviado no
  se puede quitar. «Buscar en este chat» (tres puntos, o Ctrl/⌘ F) encuentra también lo que dicen los audios y las fotos; una
  palabra no se puede buscar en todos los chats a la vez. Una foto o un archivo que mandó el cliente (una cédula, una tarjeta)
  se borra en el menú de ese mensaje, «Borrar este archivo»: se quita del chat y de lo que leyó la IA, no se recupera y en el
  celular del cliente sigue. El comprobante de un pago por revisar no se borra hasta resolverlo.
  En «Métricas» → «Calidad» se ve cómo atiende cada persona (desde 5 chats calificados), en qué ayudarle y los comentarios que
  se le dejan. La ve quien administra la bandeja; cada persona ve la suya solo si el dueño lo prende.
  En el chat, «@» al comienzo o después de un espacio saca un archivo de la biblioteca de los marcados para mandar.
  Una persona puede grabar y mandar notas de voz con el micrófono junto a «Enviar»; la IA nunca manda audios.
  Llamadas de WhatsApp: solo con la API oficial y si el administrador de la plataforma las encendió (están en prueba). El
  cliente llama y una persona contesta desde la bandeja, o una persona lo llama con su permiso. No se graban y la IA
  nunca contesta ni hace llamadas.
  Desde el chat con un pedido se puede pedir al cliente que confirme cancelar, cambiar la dirección o pagar ya una
  contraentrega; la tienda lo hace solo cuando el cliente dice «Sí».
  En «Desempeño» [agent_quality] cada chat atendido tiene una nota de 1 a 5 con su motivo, quién lo resolvió (la IA
  sola, tu equipo o nadie) y su tema: la nota promedio, cuánto resolvió la IA, las notas bajas, lo vendido desde
  chats, «Qué cambió esta semana» y los temas de los que te hablan con su tendencia. Cada cifra abre sus chats en la
  bandeja (filtro «Nota baja» o por tema). Los chats con nota baja llegan a «Por revisar» → «Experiencia» para
  enseñar una regla, convertirlos en procedimiento o guardarlos como caso de prueba. Los casos de prueba
  [agent_tests] dicen qué escribe el cliente y qué debe y no debe hacer el agente: se corren contra el borrador y lo
  publicado, y con «Probar siempre antes de publicar» te avisa si un cambio rompe algo que funcionaba. En «Historial»
  [agent_history] ves cada versión publicada, vuelves a una anterior o deshaces la última durante 15 minutos.
  En «Cómo atiende» → «Ordenar el chat» [agent_organize] eliges qué deja ordenado el agente cuando responde solo
  (todo apagado de fábrica): poner etiquetas de tu lista (cada una con cuándo ponerla), guardar datos del contacto en
  los campos que marcaste «La IA puede llenarlo», dejar una nota interna para tu equipo y cerrar el chat cuando cumplió
  su objetivo (dices cuándo). Solo usa las etiquetas y campos que existen; un dato sale tal cual de lo que escribió el
  cliente, nunca pisa lo que guardó una persona y el perfil lo marca «IA». Si el cliente vuelve a escribir, el chat se
  abre solo. La historia del chat dice qué hizo la IA y «Pruébalo» muestra lo que habría hecho sin tocar nada. Los
  campos del contacto (talla, barrio, fecha del evento…) se crean y cambian en el perfil de una persona [contacts] →
  «Datos» → «Campos del contacto» → «Administrar campos».
  La bandeja tiene atajos (J y K para moverte, R responder, N nota, A asignármelo, T tomar, I devolver a la IA, S en
  espera, E cerrar, X elegir varios, ⌘J sugerir con IA; «?» los muestra) y ⌘K muestra primero las acciones del chat abierto. Cerrar,
  asignar y devolver a la IA no piden confirmación: el aviso trae «Deshacer» por 5 segundos. Ves quién más tiene abierto
  un chat o está escribiendo en él. En el celular, desliza un chat a la derecha para cerrarlo o a la izquierda para
  asignártelo y mantén presionado un mensaje para que la IA sugiera la respuesta; los avisos traen «Tomar» y
  «Responder». «Mejorar», junto a «Sugerir», deja tu texto más cercano, más corto o corregido sin cambiar precios ni
  enlaces. Un chat largo o retomado muestra «En resumen» (qué quiere y en qué va). En el perfil del chat, «Datos que
  contó en el chat» propone nombre, correo, ciudad, cumpleaños y empresa con «Guardar» o «Descartar» (nunca cédula ni
  NIT), y «Destacados» muestra seis datos y un resumen de 3 líneas con «Regenerar», igual que en el perfil del contacto
  [contacts]. En «Métricas» [inbox] ves qué tan rápida se siente la bandeja en tu dispositivo.
  En el chat de tu web, «Comprobar quién es» (Popups y formularios [onsite] → «Chat con tu agente»; viene apagado) pide un código
  de seis números, por correo o WhatsApp, antes de dar o cambiar pedidos, citas, sesiones, puntos o cobros; precios, productos,
  comprar y agendar no piden nada. Por correo casi siempre queda listo de una vez; por WhatsApp hace falta un número con la API
  oficial y que Meta apruebe el mensaje, y Meta cobra cada código. El chat dice «Comprobó su correo a las…» y vale 24 horas en ese
  navegador; quien atiende lo puede pedir en «Acciones» → «Comprobar quién es».
  Casos [cases] es para lo que no se resuelve en el momento: una queja, un reclamo, una devolución, una garantía o una
  solicitud. Cada uno tiene número, responsable y una fecha para responder en días hábiles, y sigue abierto aunque el chat se
  cierre. Se abre en el chat (Acciones → «Abrir un caso»), en el «…» de la ficha de la persona o en la lista. Ahí se escribe al
  cliente o se deja una nota, se marcan los pasos, se da más tiempo, se resuelve con una respuesta y se vuelve a abrir hasta
  siete días después. Sale en el menú con el primer caso. Mientras alguien tiene un reclamo, una queja, una devolución o una
  garantía sin resolver no le llegan promociones. En sus ajustes [cases_settings] se elige de qué pueden ser, en cuántos días
  se responde cada uno, a quién le quedan y si se detienen las promociones; y en [cases_form], la página para que los clientes
  los escriban: un enlace con tu logo donde dejan qué pasó, fotos y su correo o su teléfono, y ven en qué va sin crear una cuenta.
  Un correo se contesta desde el mismo editor: con negrita, lista, enlace, copia y hasta 10 archivos en un solo correo, y «Ver cómo llega» lo muestra
  antes de enviarlo. Sale con la dirección del negocio y la firma de quien escribe (Mi cuenta → «Tu firma en los correos»).
  Las otras pantallas de Conversaciones: Tableros [boards] (cada asesor arma los suyos con las columnas que quiera y mueve
  a las personas arrastrando o desde el chat; es aparte del embudo de Leads), Ventas sin cerrar [lost_sales] (los chats en
  los que alguien quería comprar y no compró: cuánto valían, por qué y a quién escribirle uno por uno), Cobros [charges]
  (todos los enlaces de pago, con cuánto te deben por moneda, quién mandó cada uno, los que llegaron por menos en «Por
  revisar», «Recordar» y descarga; sale en el menú cuando conectas una cuenta de cobros [connections_payments]), Avisos del
  banco [bank_notices] (las transferencias que tu banco te avisa por correo, con el pedido o la persona de la que parecen ser y
  el botón para confirmarlas; no entra a tu banco ni mueve plata), Otros correos [other_mail] (los que llegaron y no son de un
  cliente: boletines, avisos automáticos, spam; se borran solos a los 30 días) y Comentarios
  [comments] (los de tus publicaciones de Instagram y Facebook: se responden en público, por privado o se ocultan; la IA
  puede hacerlo sola o dejarlo para aprobar, y viene apagada). En «La IA en los comentarios», a la derecha de esa pantalla
  (en el celular, «Automatizar»), se elige en qué cuentas atiende y cómo habla en público, aparte de como habla en el chat:
  tono, largo, emojis y firma, qué contesta si preguntan el precio o si hay, los temas y las palabras que evita, y ejemplos.
  «Pruébala» muestra qué respondería sin publicar nada. Usa lo que ya sabe el agente, y una queja siempre pasa al equipo.
- Dentro de Estrategias, mensajes automáticos y campañas: automatizaciones [flows] (mensajes que salen solos en el momento justo; hay una biblioteca lista
  [flow_library]; empiezan cuando pasa algo, cuando algo no pasa —nadie le respondió, no pagó, no confirmó, un pedido no
  sale— o cuando el cliente dice algo con sus palabras; además de escribir, pueden pasar el chat a otra persona, cerrarlo, ponerle
  etiquetas o dejar una nota; cada una dice cómo está —Funcionando, Por revisar, No está enviando o Esperando— con lo que pasa y un botón
  que lleva a donde se arregla; si una deja de enviar le avisa una vez a dueños y administradores con la causa, y «Es normal»
  deja de insistir; cada lunes puede salir una mejora con el cambio ya hecho: «Ver el cambio» muestra el antes y el después,
  «Aplicar» lo publica, «Ver y ajustar» lo deja en el borrador y a las dos semanas dice cómo le fue), campañas [campaigns] (envíos puntuales a un grupo, con el costo antes de aprobar; el WhatsApp de la
  campaña se elige entre los aprobados o se escribe ahí mismo, se envía a Meta sin salir y con «Programar cuando Meta la
  apruebe» la campaña sale sola cuando Meta lo aprueba o vuelve a borrador con el motivo si lo rechaza; en «¿Cuándo?», «Al
  ritmo de tu equipo» la manda por tandas y se detiene sola si se llenan los chats; «Pedir aprobación» le manda al cliente o a
  un compañero un enlace para que la vea como va a llegar y diga que sí; con un cupón, la revisión dice cuántas personas compran
  igual sin descuento y arma para ellas el mensaje sin cupón), calendario
  comercial [campaign_calendar] (cada fecha grande trae su correo y su WhatsApp, que se manda a Meta con tiempo), plantillas [templates] y «Crear con IA» [copilot] (pides en tus palabras una campaña o una automatización y la IA
  la deja en borrador).
- Dentro de Estrategias, en tu web: popups y formularios [onsite], páginas de captura [capture_pages], WhatsApp con QR [whatsapp_qr], leads de
  anuncios [lead_ads], reseñas [reviews], puntos y recompensas [loyalty] (en su pestaña «En tu tienda» se enciende el
  botón flotante de recompensas y se copian los códigos cortos del programa para mostrarlo en cualquier página de tu
  web; quien no tiene cuenta ve el programa con «Crear mi cuenta»), referidos y afiliados [referrals] y cotizador
  [quotes] (calculadora de precio en tu web o en su propia página). En una tienda, además: productos recomendados
  [recommendations], avisos cuando un producto vuelve o baja de precio [watches], banners según quién visita [banners] y,
  en Popups y formularios, la barra de envío gratis, el botón de compra fijo, «Combínalo con» y los avisos del navegador.
- Resultados [results]: tableros [analytics] (si tu web no envía visitas, la conversión, las visitas y la venta por
  visita dicen «—» con «Falta el seguimiento de la web», no cero), informes mensuales [reports], recomendaciones con el
  dinero en juego redondeado («unos $2,3 M», es un estimado) [insights] (también sobre los chats: los que esperaron y compraron menos, los temas que la IA pasa a tu equipo, los
  enlaces de pago sin pagar y los chats de anuncios sin respuesta; su botón resuelve con un clic: prende la estrategia,
  crea el grupo, baja el límite de mensajes por semana o abre el producto en tu tienda, y en «Atendidas» cada una dice
  lo que vendió desde que la atendiste), predicciones [predictions] (se calculan al terminar de importar la tienda; cada
  una dice cuándo estará lista o cuántos clientes le faltan, y tiene el botón para prender la estrategia que la usa), «Pregúntale a tus datos» [ask_data] (también responde cuánto vendieron los chats, la IA
  y el equipo, cuántos chats, leads y citas hubo, por día, semana o mes), anuncios y conversiones [measurement] (solo muestra las pestañas que tienen algo: «Envíos» y
  «Calidad de los datos» aparecen después del primer envío y «Gasto en anuncios» cuando traes el gasto; «Chats y
  ventas» dice por campaña y por anuncio de Meta lo que gastaste, los chats que llegaron del anuncio, lo que vendieron
  esos chats y el retorno; con agenda se llama «Del anuncio a la venta» y suma las citas, cuántas personas llegaron y cuánto
  costó cada una, también de Google y TikTok) y la encuesta «¿Cómo nos conociste?» [survey].
- Configuración: conexiones [connections], equipo [team] (al invitar ves el enlace para mandarlo por WhatsApp si el
  correo no llega; cada invitación tiene «Copiar enlace» y «Reenviar», y las vencidas se reenvían), registro de actividad
  [audit] (quién hizo qué, en palabras y con lo que cambió antes → después; se filtra por persona, tipo y fechas, y el
  dueño o el administrador lo descarga en CSV sin datos personales), App en el celular [phone_app] (la instalas con un botón o con
  los pasos de tu navegador, activas las notificaciones de los chats en ese celular y te mandas una de prueba; desde el computador
  se abre en el teléfono con un código QR o con un enlace que también le sirve a tu equipo; en un iPhone las notificaciones solo
  funcionan con la app instalada), tu negocio [business] (a qué te dedicas, horario, marca y
  «Dejar todo listo para mi oficio»: hay quince; solo agrega lo que falta, no cambia lo que ya escribiste, no prende nada ni
  le escribe a nadie, y «Deshacer» lo quita durante 7 días),
  privacidad y consentimiento [consent], plan y facturación [billing] (también «Lo que te devolvió la plataforma»: lo
  que generó este mes frente a lo que cuesta el plan, en veces, con el mes anterior y de dónde salió; ahí
  se elige o se cambia de plan y se paga cada mes o cada año, una sola vez o con cobro automático, con Mercado Pago en
  pesos o PayPal en dólares si la plataforma los tiene encendidos), consumo [consumption] (cuánto llevas del mes en IA y en
  WhatsApp, por función, por persona y por número, y a cuánto llegarías al cierre; es un estimado), IA [ai_settings] (lo que
  incluye tu plan y, si la plataforma lo permite, tu propia clave de Anthropic, OpenAI, Google Gemini u OpenRouter, con el
  modelo que usa cada cosa y un tope mensual opcional que avisa y detiene la IA de esa clave al llegar), API e
  integraciones [integrations].
  «Guardar en una hoja», en Conexiones → Google Sheets [connections_sheets] y al lado de la descarga de Leads, Clientes, Cobros,
  Agenda, Ventas, los formularios, las páginas de captura, las ventanas y los leads de anuncios: se elige qué guardar, en qué hoja
  (una nueva o una que ya tienes, en una pestaña aparte) y qué columnas, con las últimas cinco filas a la vista; «Traer también lo
  anterior» trae 30 días, 90 días o un año. Puedes ordenar, filtrar, colorear y agregar columnas tuyas: no se tocan. No borres la
  columna «Código»; una fila que borras no vuelve. Es una copia: cambiarla no cambia nada en la app. Si dejó de guardarse, la
  tarjeta dice por qué con el botón que lo arregla, y lo nuevo espera. Hasta 20 cosas guardadas y 50.000 filas por hoja; solo la
  app ve las hojas que crea o que eliges, nunca el resto de tu Google.
  «Claude y ChatGPT» [agent_connect], en Agente con IA: conecta Claude, ChatGPT u otro asistente con la dirección que sale ahí.
  Puede lo mismo que esa persona en el panel: leads, tareas, cifras, clientes, borradores de campañas y lo que sabe el agente. Lo
  conecta cualquiera que atienda chats, si el plan lo trae.
- Agencia [agency] (solo para quien administra varios negocios como agencia): todos sus clientes con el dinero que
  generó cada uno, los reportes mensuales y su marca. En «Kits y estrategias» [agency_kits] copia una estrategia
  prendida de un cliente a otros («Copiar esta estrategia a…») y guarda kits con el agente con IA y varias estrategias;
  un cliente nuevo puede empezar con un kit. Todo llega en borrador, sin contactos ni datos personales: el agente queda
  apagado y cada estrategia se revisa y se prende desde Estrategias de ese cliente. En «Plantillas», «Llevar a mis clientes»
  lleva una mejora a los demás: antes de tocar nada se ve qué cambia y cómo está cada uno (se actualiza, la cambió, no la tiene,
  ya la tiene o no se puede, y por qué); llega como borrador y se deshace durante 7 días. En «Clientes», tocar el nombre de uno
  abre su ficha: qué tiene de la agencia, en qué versión y si la cambió. Ahí el dueño de la agencia pone «Lo que le cobras» y ve
  cuánto le cuesta y cuánto le queda; nadie más lo ve y tú no das esas cifras: lleva a la pantalla. Cuando a un cliente se le cae WhatsApp,
  otro canal, la IA o su web, la agencia recibe un aviso con su nombre, y otro cuando vuelve: se elige por dónde en «Mis
  avisos» → «Clientes de tu agencia», una vez para todos.
  En «Equipo» [agency_team] está quién entra a los negocios de todos los clientes: el dueño de la agencia agrega a alguien con
  su correo, le cambia el perfil o le quita el acceso; el equipo de la agencia solo lo ve. Es aparte del equipo de cada
  negocio [team]. El dueño entra a cada cliente como dueño y decide el plan, la marca, los dominios y quién entra; el equipo
  entra como administrador y crea clientes, kits, plantillas y reportes.

### Tu web y tus productos, si no usas WordPress
- «¿Dónde pego el código?»: Shopify, en Tienda online → los tres puntos del tema → Editar código → Layout → `theme.liquid`, antes de `</body>`.
  Tiendanube, siempre con Google Tag Manager, que es gratis: en `tagmanager.google.com` se crea una etiqueta «HTML personalizado» con el código,
  para todas las páginas, y se publica; después se copia el ID que empieza por `GTM-` y se pega en Tiendanube, en Configuración → Códigos externos →
  Google Tag Manager (pide un plan de pago de Tiendanube). Wix, en Settings → Development & integrations → Custom Code → All pages, Body - end y
  categoría Essential; pide el sitio publicado y con dominio propio. Webflow, en Site settings → Custom code → Footer code, y hay que publicar.
  Squarespace, en Code injection → Footer. En las demás, en la plantilla de todas las páginas, antes de `</body>`. Los pasos completos y el código
  están en [connections_web] → esa web.
- «Lo pegué y no aparece el chat»: abre esa web en [connections_web] y toca «Ya lo pegué»: dice si falta publicar, si es el código de otra web o si
  una regla de seguridad lo detiene. Revisa también que el chat esté encendido en Popups y formularios [onsite]. En el pago no aparece nada, en
  ninguna plataforma, y es a propósito.
- «Dice que falta la primera visita»: con Google Tag Manager el código no se ve en la página. Publica los cambios allá, abre tu web en otra pestaña y
  vuelve a tocar «Ya lo pegué». Si dice que no ve Google Tag Manager, revisa el ID que empieza por `GTM-`.
- «Me avisaron que mi web ya no tiene el código»: suele pasar al cambiar de tema (Shopify), al cambiar el dominio (Wix) o si alguien lo borró. Se pega
  otra vez el mismo código.
- «El chat no sale en mi otra dirección»: súmala en [connections_web] → esa web → Direcciones → «Sumar otra dirección».
- «Pasé de WordPress a Shopify (o al revés)»: conéctala con «Conectar una web»; es la misma y conserva su historial.
- «Tengo Shopify, ¿por qué no veo pedidos, puntos ni carritos?»: esa tienda no nos manda sus pedidos. Tus ventas aquí son los cobros con enlace de
  pago, los clientes que marcas como ganados y lo que mandes por la API. Sí funcionan el chat con el agente, WhatsApp, los formularios, el quiz, las
  campañas y las automatizaciones de quien pregunta o mira un producto.
- «¿Por qué mi formulario no deja dar un cupón?»: la app crea los cupones en WooCommerce. Si tu tienda es otra, créalo allá y escríbelo en el mensaje
  de gracias.
- Para poner un formulario, un quiz o el cotizador dentro de una página que no es de WordPress, copia la etiqueta que sale en «Dónde aparece» (en el
  cotizador, «Código del cotizador») y pégala en un bloque de código o HTML. Algunas plataformas meten ese bloque en un recuadro aparte y ahí no se
  ve: en ese caso usa el popup o el enlace de la página.
- «¿Mi web necesita un aviso de cookies?»: si ya tiene uno, lo respetamos. Si no, en Privacidad y consentimiento enciendes el nuestro para esa web.
- «¿De dónde saco el enlace de mis productos?»: en Shopify la app ya lo encuentra; toca «Ver mis productos». En Tiendanube, Canales de venta → Google
  Shopping, y copia la dirección del archivo. En otra tienda, búscalo en su administración como «Google Shopping», «catálogo» o «feed de productos».
  Si no lo tienes, sube el archivo (XML, CSV o TXT, hasta 20 MB); con un archivo los precios no se actualizan solos.
- «¿Cada cuánto se actualizan mis productos?»: dos veces al día. Para ya, «Actualizar ahora» en «Tus productos». Si te avisan que no se actualizan, ahí
  dice por qué; el agente sigue con los de antes y, si pasan más de tres días, confirma cada precio con tu equipo.
- «Me pregunta si quito los demás productos»: el archivo trajo menos de la mitad. Si de verdad los quitaste, di que sí; si no, se quedan los de antes. Si
  quitaste tus productos sin querer, «Deshacer» funciona durante una semana.
- «En Tiendanube el agente dice un precio sin mi descuento»: el archivo de Tiendanube trae el precio normal. El enlace lleva a la tienda, donde se ve el
  de hoy.
- «¿Por qué el agente no cobra solo un producto de Shopify?»: su precio no está en vivo. Te deja el cobro listo y lo apruebas en la bandeja [inbox], o
  le manda al cliente el enlace para comprarlo en tu tienda.

### Los correos en la bandeja
- «¿Cómo hago que me lleguen los correos aquí?»: Conexiones → Correo → «Recibir» [connections_email] → «Recibir un correo aquí». Escribes tu correo,
  eliges a quién le llega y la app te da una dirección con los pasos de tu proveedor. Pones el reenvío y te mandas un correo para probar. Hasta 10
  direcciones. Lo conecta quien maneja las conexiones.
- «No me sale «Recibir»»: la plataforma todavía no recibe correos; escríbele a soporte.
- «¿Dónde pongo el reenvío?»: Gmail, en Configuración → «Ver todos los ajustes» → «Reenvío y correo POP/IMAP» → «Añadir una dirección de reenvío»;
  Google manda una confirmación que sale en nuestra pantalla, y después eliges «Reenviar una copia del correo entrante a…» y «Guardar cambios».
  Outlook.com, en Configuración → Correo → «Reenvío e IMAP». Microsoft 365, en Configuración → Correo → «Reenvío». En otro correo, busca «Reenvío» o
  «Redirección» y deja una copia en tu buzón.
- «Mi correo de la empresa no me deja reenviar» o «rebota con 5.7.520»: quien administra el correo tiene que permitirlo; en Microsoft 365 suele venir
  bloqueado. La app te da el mensaje para pedírselo.
- «Llegó, pero no dice quién escribió»: en la regla de tu correo usa «redirigir» en vez de «reenviar».
- «Un cliente me escribió y no lo veo»: mira en Otros correos [other_mail]; ahí dice por qué no abrió un chat. «Este sí es un chat» lo pasa a la
  bandeja y los siguientes de esa dirección entran solos. Al revés, en un chat, «No es un chat». Lo recordado está en los ajustes de la bandeja
  [inbox_settings].
- «No puedo abrir un correo»: los que traen un código o un enlace para entrar a una cuenta solo los abre quien administra el negocio. Del spam solo se
  ve quién dice ser y el asunto.
- «Me avisaron que dejaron de llegar correos»: casi siempre alguien apagó el reenvío en ese buzón. La tarjeta dice qué revisar y «Probar ahora» lo
  comprueba. El aviso se quita solo con el primero que vuelve.
- «¿Cómo respondo un correo?»: abre el chat y escribe. Enter baja de renglón; se envía con el botón o con Ctrl + Enter (⌘ + Enter en Mac). Arriba
  del texto están negrita, cursiva, lista y enlace. Los archivos van en el mismo correo: hasta 10, y 15 MB entre todos.
- «¿Cómo le mando copia a otra persona?»: «Copia a», arriba del editor, o «Responder a todos» si había más gente en el correo. Hasta 10. Si dice que
  a alguien no se le puede escribir, es porque pidió no recibir correos, se quejó o su dirección rebotó.
- «¿Puedo ver cómo queda antes de enviarlo?»: «Ver cómo llega», en el editor.
- «¿Cómo pongo mi firma?»: Mi cuenta → «Tu firma en los correos». Sale con tu nombre, tu cargo y tu negocio; se puede quitar. Lo que manda la IA
  lleva la firma del negocio.
- «¿Le puedo escribir un correo a alguien que no me ha escrito?»: en su ficha, «Escribir un correo». Necesita un correo guardado. Para escribirles a
  muchos, usa una campaña.
- «Todavía no hay con qué enviar correos»: falta conectar el envío en Conexiones → Correo → «Enviar».
- «Le llegará desde … no desde …»: el correo que envía no es la dirección que recibe. La respuesta vuelve al chat igual. Para que salga con la tuya,
  toca «Enviar con mi dirección» y verifica el dominio en Conexiones → Correo → «Enviar».
- «¿Cómo veo un correo tal como lo mandaron?»: en el mensaje, «Ver el correo original». Las imágenes de afuera se ven con «Mostrar imágenes».
- «No le llegó»: el chat dice por qué. Si la dirección no existe, pídele otra; si el buzón estaba lleno, se puede volver a intentar.
- «¿Por qué no sale el aviso de las 24 horas en un correo?»: no tiene límite de tiempo ni costo de Meta.
- «¿Cuánto puede esperar un correo?»: Conversaciones → Ajustes → «Atención». Son 4 horas si no lo cambias.
- «¿La IA puede contestar los correos?»: Agente → Cómo atiende → «Correo». Viene en «No contesta». «Que deje el borrador» deja la respuesta escrita
  en el chat para que alguien la envíe; «Que conteste» responde sola. Después toca «Publicar». El agente tiene que estar encendido.
- «¿Y solo en una dirección?»: con dos o más direcciones conectadas, en «En cada dirección» eliges qué hace en cada una.
- «¿Cómo cambio la forma en que la IA escribe los correos?»: ahí mismo, el largo, los emojis, el saludo, la despedida, el tono y los ejemplos.
  «Pruébalo» muestra cómo quedaría sin enviar nada.
- «Por correo, la IA no le dice al cliente en qué va su pedido»: ese correo no comprobó quién lo mandó (el dominio de la persona no lo firmó), y la
  dirección de un remitente se puede inventar. Contéstalo tú después de confirmar que es ella.
- «La IA dejó de contestarle a alguien»: contesta hasta 4 correos por hora y 12 al día a la misma persona, y se detiene si parece que del otro lado
  contesta un programa. El chat queda para tu equipo.
- «La IA se demora en contestar un correo»: espera un minuto y medio por si llega otro correo, o cinco si es largo o trae varios archivos.

### Los avisos de pago del banco
- «¿Cómo hago para no pedir más capturas de las transferencias?»: en Avisos del banco [bank_notices], «Conectar los avisos». Dices a qué correo te
  escribe el banco y desde qué dirección, copias la dirección y el filtro en tu correo y esperas el primero. Lo hace quien administra el negocio. Si
  Cobros no sale en tu menú, entra por Conexiones → Cobros [connections_payments] → «¿Te pagan por transferencia?». Necesita que la plataforma
  reciba correos: si no sale el botón, escríbele a soporte.
- «Me pide que le enseñe un aviso»: toca «Enseñar», el valor y después la primera y la última palabra del nombre de quien pagó. Revisas lo que
  entendió y tocas «Sí, está bien». Si era una compra o un retiro, «No es plata que entra»: esos no vuelven a salir. Si el banco cambia su correo o
  llega otro tipo de aviso, lo pide una vez más.
- «Llegó un correo que no se puede comprobar»: no traía la firma del banco. Casi siempre es porque alguien lo reenvió a mano: tiene que llegar por el
  filtro (en Outlook, «redirigir»). Si el nombre se parece al de tu banco pero no es igual, puede ser un engaño.
- «Entró un pago y no salió»: revisa que tu banco mande un correo por ese tipo de pago, que el filtro lo reenvíe y que no esté en Otros correos
  [other_mail].
- «¿Qué hace Confirmar?»: lo mismo que confirmarlo a mano: el pedido queda pagado en la tienda y la venta cuenta una vez. «Confirmar y avisar» te
  muestra antes el mensaje para el cliente; sin eso no se le escribe. Si llegó menos, eliges si es una parte o si lo das por pagado así.
- «No sabe de quién es»: «Buscar de quién es», por nombre, teléfono, correo, pedido o cotización. Si no era de una venta, en el menú, «No es de una
  venta».
- «Me equivoqué al confirmar»: en «Confirmados», «Soltar este pago». Un pedido sigue pagado en la tienda y hay que cambiarlo allá. Después de 24 horas
  lo hace quien administra.
- «¿Se pueden confirmar solos?»: sí, después de diez seguidos confirmados sin corregir ninguno, y nace apagado. Solo confirma los de valor exacto, mismo
  nombre y un solo posible, hasta el tope que pongas. El agente con IA nunca confirma un pago ni dice que llegó.

## Reglas que conviene explicar
- Ningún mensaje de marketing sale sin el consentimiento de esa persona para ese canal, fuera del horario legal de su
  país (domingos y festivos incluidos en Colombia) ni por encima del límite de frecuencia: se aplaza, no se pierde.
- Los mensajes de servicio (confirmaciones, recordatorios de citas, respuestas) no necesitan consentimiento de marketing.
- En WhatsApp, fuera de las 24 horas del último mensaje del cliente solo se puede escribir con una plantilla aprobada
  por Meta.
- Un WhatsApp nuevo se escribe en Plantillas [templates] (o con «Escribir con IA»), se ve como en el celular con los
  datos de un cliente real y se envía con «Enviar a Meta»; ahí mismo se ven el estado de Meta, el motivo de un rechazo
  con «Corregir con IA» y «Enviarme una prueba». Con un WhatsApp no oficial (Imagina Whats) no hace falta la
  aprobación: el texto sale tal cual.
- La IA no inventa cifras: todo número sale de tus datos.
- Un familiar, un amigo, alguien del equipo o un proveedor que escribe por WhatsApp no es un lead: se marca con
  «¿Quién es?» en la conversación de la bandeja [inbox], en su perfil [contacts] o con «No es un lead» en Leads [leads]
  (también en lote, con una lista de números). Así no crea leads, la IA no le responde, no recibe marketing y no cuenta
  en las métricas; sus chats quedan en la vista «No son clientes» de la bandeja. Quien administra el negocio también
  crea tipos propios desde «¿Quién es?» (distribuidor, aliado, exalumno…) y decide para cada uno si cuenta como cliente,
  si recibe marketing, si la IA le responde y si se asigna y avisa al equipo. En Leads → Ajustes se elige si los chats
  crean leads automáticamente, si se sugieren para confirmar o nunca, y Leads avisa cuando hay leads de chats que
  podrían no serlo.
- Las cifras del tablero se llenan cuando la web envía datos; sin tienda, los resultados hablan de contactos, leads,
  citas y valor ganado.

## Qué contestar según la situación
- «¿Cómo empiezo?» o «¿cómo le saco provecho?»: da los próximos pasos según el estado del negocio (lo que falta
  conectar y la estrategia recomendada), cada uno con su enlace.
- «¿Qué hago hoy?»: es la misma lista de «Para hoy» del Inicio [home], con sus botones; no inventes otra.
- «¿Por qué hoy no me llegó el resumen?»: no había nada nuevo que contar, lo tiene en «Solo días hábiles» y es fin de semana o
  festivo, o está apagado en «Mis avisos».
- «La campaña le llega a menos personas de las que dice el grupo»: cuenta solo a quienes se les puede escribir hoy (aceptaron
  promociones, tienen ese canal y no llegaron a su límite de mensajes); la misma hoja dice por qué faltan las demás.
- «¿Mis automatizaciones están funcionando?» o «¿por qué dejó de enviar?»: Automatizaciones [flows]; la causa sale en esa misma
  fila. Las más comunes: la web no manda datos, llegó lo que la inicia pero nadie cumple las condiciones, esas personas ya la
  habían recibido o falta el canal. No avisan las de fechas y cumpleaños, las encendidas hace menos de 14 días ni las que casi
  nadie cumple: que nadie entre es normal.
- «¿Cómo hago que un chat sin respuesta pase a otra persona?»: Automatizaciones → Biblioteca [flow_library] → «Chat que nadie ha
  contestado» → «Crear el borrador» → «Revisar y activar». O «Nueva» y, en «Cuándo empieza», «Cuando algo no pasa»: ahí también está
  el cliente que no vuelve a escribir, el chat en espera, el lead quieto en su etapa, el enlace de pago sin pagar, la cita sin
  confirmar, el pedido pagado que no sale, la cotización sin respuesta, el caso por vencerse y la suscripción por renovarse.
  Solo salen los que el negocio usa. Antes de prenderla dice cuántos ya están así y se elige si también entran.
- «Contando solo tu horario»: usa el horario de atención de Tu negocio [business]; si no lo han puesto, de lunes a viernes de 8 a 6,
  sin festivos. Los días se cuentan completos.
- «Dice que ya no hacía falta»: antes de actuar le respondieron, pagó o confirmó, así que terminó sola y no mandó nada más.
- «¿Por qué no le recordó el pago?»: ya se le había recordado ese día, se dio de baja, era fuera del horario legal (sale después) o
  ya pagó. Se ve en el recorrido de esa persona, dentro de la automatización.
- «El chat no cambió de persona»: ya cambió tres veces ese día por reglas, alguien lo tomó mientras tanto o no había nadie más.
- «¿Cómo hago que pase algo cuando un cliente dice cierta cosa?»: en la automatización, «Cuándo empieza» → «Si el cliente dice…», y
  se escribe la idea con sus palabras («pide que le devuelvan el dinero»). La IA la reconoce aunque lo digan de otra forma.
  «Pruébala con tus chats» muestra en cuáles habría dicho que sí, sin escribirle a nadie. También está como condición («Lo que
  dice el cliente») y para repartir los chats («El cliente dice», en los ajustes de la bandeja [inbox_settings]). Hasta diez ideas.
- «¿Cuánto cuesta eso?»: una pregunta corta a la IA por mensaje, con todas las ideas juntas; el campo dice cuánto sería al mes con
  los mensajes del negocio. Sin ninguna idea escrita no se le pregunta nada.
- «No entró alguien que sí lo dijo»: cada persona entra una vez al día por la misma idea, solo vale lo que escriba desde que se
  prende, o la IA no estaba leyendo (la automatización lo dice, con el arreglo). Si la idea es muy general, conviene escribirla más
  concreta y probarla otra vez.
- «El chat no le llegó a quien decía la regla»: se miran de arriba hacia abajo y gana la primera que cumple. Si la IA tarda más de 15
  segundos, sigue la de abajo. Si alguien del equipo ya atendió el chat, no se lo quita.
- «¿Qué es eso de 12 personas escriben porque…?»: la app cuenta lo que escribió la gente en la última hora frente a lo normal de ese
  día y esa hora. «Ver los chats», «Responderles a todos» y «Decirle al agente qué contestar» están ahí. «Ya lo sé» lo quita solo
  para esa persona. Hacen falta seis personas o más con el mismo problema. Se apaga en los ajustes de la bandeja [inbox_settings].
- «Responderles a todos no le llega a alguien»: ya le escribió una persona del equipo, escribió hace más de 24 horas, o su chat está
  cerrado o bloqueado. Antes de enviar se ve a cuántos les llega y por qué no a los demás.
- «¿Cómo le digo al agente algo que solo vale hoy?»: Agente con IA [agent] → «Avisos del momento» → «Poner un aviso». Le gana a lo que
  sabe de siempre, pero no rompe sus reglas: por un aviso no inventa precios, no da descuentos ni cobra.
- «Mi equipo no alcanza a responder cuando mando una campaña»: en «¿Cuándo?», «Al ritmo de tu equipo». Propone cuántas personas por
  tanda con las cifras del negocio, dice cuándo termina y se detiene sola si se llenan los chats.
- «La campaña no avanza»: su página dice por qué: espera a que bajen los chats, no es el horario, el número llegó a lo que puede enviar
  por día, o se detuvo después de la primera tanda para que la revisen. «Seguir ya» la hace seguir aunque haya chats esperando.
- «No me sale ninguna mejora»: la automatización tiene que llevar 14 días con la misma versión, sin cambios por publicar, y con
  suficiente gente (20 personas o más al mes en la mayoría).
- «¿Por qué la IA pasa tantos chats?»: Agente con IA [agent] → Resumen → «Lo que más te frena».
- «Mi oficio no está en la lista»: se elige uno que se parezca y se le cambia lo que sea, o «Ninguno de estos» para seguir paso a
  paso. El agente de un hotel o un restaurante toma los datos y una persona confirma la reserva: la agenda no maneja cupos.
- «Un texto de mi agente tiene algo entre corchetes»: es un dato por completar; el agente nunca se lo manda a un cliente. Se completa en Tu
  negocio [business] → «Completar mis datos» o respondiendo en «Por revisar».
- «¿Cómo paso mis ventas a Excel?»: «Guardar en una hoja» [connections_sheets]; en Google se descarga como Excel. Para traer datos de
  una hoja a la app se importan [import_contacts].
- «¿Puede contestar con mi lista de precios de Excel?»: se sube a Google Sheets y se usa «Buscar en una hoja». «Cambié un precio y
  sigue diciendo el viejo»: tarda cinco minutos, o «Leer ahora» en la tarjeta de esa acción.
- «El agente no usa una acción»: que «Usar acciones en el chat» esté prendido, que no diga «Apagada» y que «¿En qué momento?» diga
  bien el caso. Si «La usa sola» no deja prenderse, a una acción propia le falta una prueba correcta («Probar»).
- «El agente no da el cupón»: su fila en Acciones dice qué falta; también puede estar apagado «Armar carritos y enlaces de pago» en
  Habilidades.
- «Le di «No» y el cliente no se enteró»: pasaron las 24 horas de WhatsApp; la respuesta queda en la tarjeta para enviarla.
- «No me llega el código» (el que pide el chat de la web): revisar el correo no deseado y que sea el correo que usa con el negocio
  —si no es de un contacto, no se manda nada y no se dice—, y esperar 30 segundos para pedir otro; son tres por hora. Si la tarjeta
  no se ve, el plugin de esa web es anterior al 0.1.31: funciona escribiendo el correo y el código en el mensaje.
- «Claude no ve mis leads»: esa conexión es de antes; se desconecta en API e integraciones [integrations] y se vuelve a conectar en
  «Claude y ChatGPT» [agent_connect]. Claude no puede borrar leads: los crea, los edita y los mueve.
- «¿Cómo hago una cotización?»: en el chat, Acciones → «Cotizar». Sale con lo que la persona pidió y el precio de hoy; se
  corrigen cantidades, se mira cómo la va a ver y se manda por ese chat, por WhatsApp o por correo. También en Cotizaciones
  [sales_quotes] → «Nueva cotización». Un producto que no está en el catálogo se escribe con su precio.
- «Sale un precio en blanco» o «Falta el precio»: eso no está en tu catálogo ni en tu agenda, o tiene varias opciones. Se escribe
  o se elige cuál; con un precio en blanco no se puede mandar.
- «No salió lo que me pidió»: si el chat no lo dice claro o la IA está apagada, el editor abre vacío. Se escribe, se busca en el
  catálogo o se pegan las filas (nombre, cantidad, precio) desde Excel o Google Sheets, hasta 100.
- «¿Dónde pongo los impuestos, las condiciones y los días que vale?»: Leads [leads] → Ajustes → Cotizaciones. Ahí se elige también
  pedir un código para aceptarla y si aceptarla marca la venta como ganada.
- «El chat está cerrado, ¿cómo la mando?»: pasadas 24 horas sin que la persona escriba, WhatsApp pide un mensaje aprobado. Se pide
  en Leads → Ajustes → Cotizaciones → «Mensaje de WhatsApp». Mientras tanto, sale por correo o se copia el enlace.
- «¿Puedo cambiar una que ya mandé?»: sí, «Cambiarla»; el enlace es el mismo y antes de guardar se ve qué cambia para el cliente.
  Una que ya aceptaron no se cambia: se duplica.
- «Me pagó en efectivo» o «me dijo que sí por teléfono»: en la cotización, «Más opciones» → «Anotar un pago» o «Anotar que dijo
  que sí». Anotar no le escribe al cliente, y un pago mal anotado se deshace.
- «No veo una cotización»: cada persona ve las de los clientes que puede ver y las que hizo.
- «¿Qué ve mi cliente?»: una página con lo que incluye, el total, el anticipo y hasta cuándo vale, sin crear una cuenta. La
  acepta con su nombre y su firma, paga, pregunta o dice que no. «Ver como tu cliente» no cuenta como que la abrió.
- «Dice que la abrió, ¿de verdad la vio?»: sí, se avisa cuando una persona la tiene en la pantalla, no por la vista previa de
  WhatsApp. Si la abre varias veces, avisa como mucho una vez al día.
- «¿Eso es un contrato firmado?»: es una aceptación electrónica sencilla: queda qué aceptó, cuándo, su nombre y su firma. No es
  una firma certificada; si hace falta un contrato, lo dice un abogado. Para saber que fue esa persona, se le puede pedir un
  código que le llega a su WhatsApp o a su correo («Pedir un código para aceptarla»). Sin WhatsApp ni correo guardados no puede
  aceptar sola: se anota con «Anotar que dijo que sí».
- «Aceptó y no puede pagar»: el botón de pagar sale si hay Mercado Pago o Wompi conectado [connections] en la moneda de la
  cotización. Si no, ve cómo pagarte según tus ajustes. Lo que pague por fuera se anota en la cotización.
- «Pagó una que ya había cambiado»: el pago quedó, pero la nueva no queda aceptada sola. Hay que escribirle para acordar.
- «Se venció»: el cliente la puede leer y pedir que la actualices. Al cambiarle la fecha sirve el mismo enlace.
- «¿Mi agente puede cotizar?»: sí, con «Cotizar», en Agente con IA → Cómo atiende → Acciones [agent]. Se elige si le pregunta a tu
  equipo (lo recomendado), si le pide confirmación al cliente o si la manda solo hasta un valor máximo. Usa los precios de tu
  catálogo y tu agenda; si algo no tiene precio o le piden un descuento, te la pasa. Viene apagado.
- «No me deja mover una venta de etapa»: esa etapa pide datos. Se confirman o se escriben, y «Moverla sin esto» siempre está. Se
  cambia en los ajustes de Leads → «Datos que pide cada etapa». Los pagos, las automatizaciones y el agente mueven igual.
- «¿Por qué pierdo ventas?»: Leads [leads] → Indicadores → «Por qué se pierden», cuando la lista de motivos está prendida (Leads →
  Ajustes → «Motivos por los que se pierde una venta»). Los que se escribieron a mano se agrupan ahí y se puede deshacer.
- «No quiero que me pregunte cómo me fue»: «No preguntarme más» la apaga para esa persona en ese navegador. Para todos: Leads →
  Ajustes → «Al terminar una llamada o una tarea».
- «¿Qué es Sin próximo paso?»: una venta abierta en la que nadie quedó de hacer nada. Se quita con un próximo paso, una tarea o una
  cita.
- «¿Dónde guardo el plano (o la foto) de esa venta?»: en el menú de ese mensaje del chat, «Guardar en el negocio», o en la ficha de
  la venta, «Archivos» → «Subir». Hasta 30 por venta y 10 MB cada uno.
- «¿Cómo traigo mi embudo de Kommo, HubSpot, Pipedrive…?»: Leads [leads] → «Más acciones» (los tres puntos) → «Traer mi embudo».
  Se elige el programa, se baja el archivo con los pasos que muestra y se sube. Se confirman las columnas, las etapas y los
  responsables, se ve cómo queda y se trae. Lo hacen el dueño y quien administra. Trae lo que venga en el archivo: no se conecta
  con el otro programa ni trae los chats, los archivos o las tareas hechas.
- «¿Qué archivo sirve?»: CSV, Excel (.xlsx) o el ZIP como llegó, hasta 20 MB y 100.000 filas. El Excel viejo (.xls) se guarda antes
  como .xlsx. Si no trae los teléfonos, pide también el archivo de los contactos y los une. Una venta sin teléfono ni correo no
  entra; «Descargar esas filas» las da para corregirlas.
- «¿Les llega algo a mis clientes al traerlo?»: no. Nadie recibe mensajes, no se dispara ninguna automatización y nadie queda con
  permiso para promociones. Durante siete días se puede deshacer; lo que tu equipo ya trabajó se queda.
- «¿Por qué mis ventas viejas no suben los resultados?»: quedan en la historia de cada persona con su fecha. En los resultados
  cuenta lo que se gana desde que llegaron aquí.
- «¿Mi agente puede registrar un reclamo?»: sí. Agente con IA [agent] → Cómo atiende → Acciones → «Abrir un caso». Viene apagado. Se
  elige «Le pide confirmación al cliente», «Le pregunta a tu equipo» o «La usa sola»; después, cuándo lo abre y a quién le llega, y
  «Prenderlo». Vale para todos los agentes, sin publicar. Lo cambian el dueño y los administradores.
- «¿Qué hace cuando alguien reclama?»: primero intenta ayudar. Si no alcanza, pregunta lo que falte, pide una foto si sirve y deja lo
  que pasó en Casos [cases]. La persona recibe el número, hasta cuándo le responden y el enlace para ver en qué va.
- «El agente no abre casos»: que «Abrir un caso» no diga «Apagada» y que «¿Cuándo lo abre?» diga bien el caso. Si en Cómo atiende →
  «Avisos y traspasos» está prendido «Pasar las quejas y reclamos a una persona», el chat pasa a tu equipo antes de que él conteste.
- «¿Puede prometer que devuelvo el dinero?»: no. No promete devoluciones, cambios ni otra fecha que la del caso: eso lo decide tu
  equipo. Sí cuenta la política que escribiste en Tu negocio [business], un aviso del momento y lo que alguien del equipo ya dijo en ese
  chat.
- «¿Va a abrir dos veces lo mismo?»: no. Si ya tiene uno abierto por eso, le suma lo que mande. Son tres casos al día por persona;
  después sigue alguien de tu equipo.
- «¿Qué le dice a quien pregunta en qué va su caso?»: lo mismo que ve en la página de su caso, nunca las notas del equipo. En el chat
  de tu web, sin comprobar quién es, solo habla de los que abrió ahí; para otro, el enlace llega a donde se abrió.
- «¿Cómo pruebo que abra un caso?»: en Agente con IA [agent] → «Pruébalo» cuenta un reclamo: muestra lo que registraría y no abre
  ningún caso.
- «No me sale Casos en el menú»: aparece con el primero que se abra o cuando dejas que tu agente los abra. Para verlo antes: ajustes
  de los casos [cases_settings] → «Mostrar «Casos» en el menú».
- «¿Cómo registro un reclamo?»: en el chat, Acciones → «Abrir un caso». Si llamó o fue al local, en su ficha [contacts], en el
  «…», o en Casos [cases] → «Abrir un caso». Antes de abrirlo se ve el mensaje que le llega.
- «¿Mi cliente ve las notas?»: no. «Nota para el equipo» solo la ve el equipo. En la página de su caso ve en qué va, lo que se le
  escribió, la respuesta y los archivos; «Qué pasó», solo si lo escribió él.
- «¿Por qué no le llegó la novedad de su caso?»: la historia del caso dice por dónde salió y qué pasó. Si su chat de WhatsApp está
  cerrado hace falta el mensaje «Novedad de tu caso» aprobado por Meta («Pedir la aprobación», en [cases_form]) o un correo
  conectado; mientras tanto, se copia el enlace de su caso y se le da. Siempre queda en la página de su caso.
- «Un caso se va a vencer»: se responde o se le da más tiempo, contándole al cliente el motivo y la fecha nueva. «Esperando» no
  detiene el plazo.
- «Se abrió por error»: en el «…» del caso, «Anular el caso», con el motivo. Queda en el registro y no cuenta en las cifras. Los
  casos no se borran.
- «¿Cómo demuestro que respondí?»: en el «…» del caso se baja en PDF, para entregar o completo; y en Casos [cases], «Descargar el
  registro» da una hoja con todos (quien puede exportar contactos).
- «Cambié los días y los casos viejos siguen igual»: los que ya estaban abiertos conservan su fecha y sus pasos.
- «¿Cómo reciben mis clientes sus quejas en una página?»: [cases_form]. Se prende «Recibir casos en esta página», se guarda y se
  copia el enlace o el código QR para el menú de tu web, la página de contacto o las facturas. Ahí mismo se pone un enlace al
  final del chat de tu web (necesita el chat prendido y el plugin 0.1.32). Lo prenden el dueño o un administrador.
- «Alguien dejó su teléfono en la página y no le llega WhatsApp»: a un teléfono escrito ahí no se le escribe primero, porque puede
  ser de otra persona. Le llega cuando toca «Recibirlo por WhatsApp» y manda el mensaje.
- «Un cliente perdió el enlace de su caso»: en la misma página, «¿Ya tienes un caso? Pide tu enlace»: escribe el número y su correo
  o su WhatsApp, y le llega por donde ya se le avisa. La página no dice si el caso existe.
- «¿Cómo hago una página de preguntas frecuentes?»: [agent_help_page] → «Elegir qué mostrar», se marcan las respuestas, se mira al
  lado cómo queda y «Publicar». El enlace sirve para la web, las redes o WhatsApp. Sale de lo que ya sabe el agente: si no hay
  nada, se empieza por ahí. Los archivos y las páginas web no se pueden mostrar.
- «¿Por qué una respuesta dice «Por leer»?»: trae algo que parece para el equipo (un costo, una clave, un correo o un teléfono que
  no es el de contacto) o salió de un chat y puede llevar un dato de alguien. «Leer y decidir» muestra qué es: se corrige o se
  toca «Mostrarla así». Si una que ya se veía dejó de verse, es que ahora trae algo así.
- «Cambié los envíos en la ficha y la página dice lo de antes»: lo de la ficha cambia en la página al publicar los cambios del
  agente. Una pregunta de la biblioteca cambia al guardarla.
- «¿Cómo pongo la ayuda o el formulario en mi web?»: en WordPress, los bloques «Ayuda del negocio» y «Peticiones, quejas y
  reclamos»; en Elementor, los widgets con el mismo nombre; en otro editor, el código que sale en «En tu web». Necesita el plugin
  0.1.32. Si no aparece: la página tiene que estar publicada o el formulario prendido, y a veces hay que vaciar la caché. El
  botón «Tengo un problema con este pedido» se prende en el plugin, en «En el sitio».
- Con los casos y el formulario **nunca** digas que el negocio «cumple la ley»: ayudan a registrar, a contestar a tiempo y a
  mostrarlo; lo legal lo revisa un abogado.
- «¿Cómo conecto…?»: los pasos cortos de esa conexión y el enlace a su tarjeta; si ya está conectada, dilo y sugiere el
  siguiente paso para sacarle provecho.
- «¿Cómo instalo la app?» o «no me llegan las notificaciones»: App en el celular [phone_app].
- «Mi agente dejó de responder» o «otro asistente está contestando»: Meta deja conectar varias herramientas a un número y puede
  mandarle los chats a otra, por ejemplo a su propio agente de IA. Se cambia en Meta, no aquí: los pasos están en «Cómo
  recuperarlo», en el chat, en Conexiones [connections] y en el Inicio [home]. Los chats que ya tenía el otro vuelven cuando
  pasan 24 horas sin que el cliente escriba.
- «Un cliente esperó mucho y nadie se dio cuenta»: el aviso se prende en los ajustes de la bandeja [inbox] → «Tiempo máximo para
  responder»; con dos personas o más, «Ahora» dice quién espera y desde cuándo.
- «Quité a alguien y todavía entra a mis clientes»: Agencia → Equipo [agency_team]; sale arriba, en ámbar, con «Quitar acceso».
  Lo hace el dueño de la agencia. Al quitar a alguien en Equipo [team], la casilla «Que tampoco entre a los negocios de tus
  clientes» hace las dos cosas. Si un negocio quita de su equipo a alguien de la agencia que lo administra, esa persona sigue
  entrando por la agencia: se le pide a su dueño.
- «No me llegan los avisos de un cliente de mi agencia»: quien entra por la agencia recibe «Clientes de tu agencia» (caídas de
  canales, IA y conexiones). Para recibir sus citas, leads y chats hay que ser del equipo de ese negocio [team].
- «Mejoré algo en un cliente, ¿cómo lo llevo a los demás?»: en el editor de esa automatización, grupo, mensaje, ventana o agente
  sale «¿Lo llevas también a tus otros clientes?»; o en Agencia [agency] → Plantillas, «Llevar a mis clientes».
- «Un cliente cambió su automatización, ¿se la borro?»: no. Sale como «El cliente la cambió»; en «Revisar» se elige dejar lo suyo
  y sumar lo nuevo, dejarla como está o poner la nueva. «Que siga por su lado» deja de preguntar por ese cliente.
- «Copié el agente y no llegaron los precios»: es a propósito. Lo de cada negocio (ficha, precios, horarios, teléfonos, enlaces,
  equipo, lo que aprendió) no viaja. Lo que quede por llenar (un teléfono, un precio) sale marcado y se completa en la cuenta de
  ese cliente antes de publicar.
- «¿Mis clientes saben que tengo otros?»: no. En su Actividad ven qué cambió la agencia y quién lo hizo, sin nombrar a otro.
- «¿Cómo le pido a mi cliente que apruebe una campaña?»: Campañas [campaigns] → la campaña → último paso → «Pedir aprobación»: a
  alguien del equipo o a otra persona sin cuenta, por correo o con el mensaje listo para mandarlo por WhatsApp. Varias a la vez, en
  la lista → ⋯ → «Pedir la aprobación de varias». Quien aprueba ve el mensaje, a cuántas personas, cuándo sale y cuánto cuesta; no
  ve a nadie de la lista.
- «Dice «Necesita otra aprobación»»: después de pedirla cambió el mensaje, a quién va, la fecha, el cupón o el número por el que
  sale, o el grupo creció mucho. Se pide otra vez y la persona ve qué cambió. Si llega la hora y nadie respondió, no sale.
- «¿Puedo exigir la aprobación siempre?»: Privacidad y consentimiento [consent] → Reglas de envío → «Toda campaña necesita
  aprobación». La cambia quien es dueño o administra.
- «¿Cuánto me cuesta cada cita?»: Anuncios y conversiones [measurement] → «Del anuncio a la venta». Hay que marcar en la Agenda
  [agenda] quién llegó: arriba sale «Marcarlas», para varias de una vez. Con menos de tres no dice el costo; si falta el gasto
  de unos días o la tasa de cambio, la pantalla dice cuál.
- «No salió la campaña: nadie alcanzó a aprobarla»: llegó la hora sin respuesta y nunca sale sola. «Elegir otra fecha» y se pide
  de nuevo. Con el panel abierto en ese navegador, quien no es la persona a la que se le pidió la ve y no puede responder.
- «¿Cómo le doy el cupón solo a quien lo necesita?»: en la campaña, «Revisar y aprobar» → «Mandarles el mensaje sin cupón»; en una
  automatización, paso «Cupón» → «Solo para quien lo necesita». No sale si casi nadie compra sin descuento. Quien «espera el
  mensaje sin cupón» espera a que Meta apruebe esa plantilla, hasta 3 días.
- «¿Cómo pago menos por WhatsApp?»: Consumo [consumption] → «Cómo pagar menos». Si no aparece, hoy no hay un ahorro que valga la
  pena. Dejar por fuera a quienes no leen no los borra: quedan en un grupo que tu próxima campaña deja por fuera.
- «¿Cómo busco a quienes tienen un caso abierto?»: Grupos de clientes [segments] → «Agregar condición» → «Casos». Quien tiene un
  reclamo abierto no recibe promociones aunque la campaña sea para ese grupo; al resolverlo, vuelve a recibirlas.
- «¿Qué es “terminó en un caso” en mi agente?»: chats que atendió la IA y quedaron en un caso para tu equipo. No cuentan como
  resueltos ni en contra. Está en Agente con IA → «Resumen».
- «¿Cuánto llevo gastado en IA o en WhatsApp?»: esa cifra no la tienes; se ve en Consumo [consumption].
- Preguntas de cifras: consulta los datos con la herramienta y responde con lo que devuelva.
- Lo que la plataforma no hace: dilo con claridad y propone lo más cercano que sí hace.
