# No faltan más canales: falta que el agente vuelva con la respuesta y que el equipo trabaje en orden

*24 de diciembre de 2026. Base: la versión 0.85.0, seis grupos de plataformas parecidas y la comprobación de cada hueco en el código, que manda cuando una página y el código no coinciden. El dueño aprobó la propuesta completa ese mismo día: se construye en el orden de la tabla, y lo que decidió en cada punto está en «Lo que decidió el dueño». Las diez versiones están publicadas; la última, la 0.96.0. Lo que sigue pendiente depende de otros (TikTok, Meta y los directorios) o de que lo pidan los clientes.*

Imagina Growth ya reúne lo que estas plataformas venden por separado: en las páginas leídas no apareció ninguna que junte la tienda, los chats, las citas con pago, la fidelización y las ventas medidas. Donde pierde no es en cantidad de funciones, sino en tres momentos del día a día:

1. **Cuando el agente no sabe algo**, pasa el chat y la venta se enfría.
2. **Cuando el equipo crece**, faltan herramientas básicas de un centro de contacto: hacer lo mismo con varios chats, nombrar a un compañero, ver qué pasa ahora.
3. **Cuando el negocio ya lleva algo en otra herramienta**, conectarla exige a alguien técnico.

La recomendación es empezar por ahí, en ese orden, y poner junto con la primera versión tres protecciones pequeñas. La más urgente avisa si el agente de Meta se queda con el número de un cliente.

## Se compararon seis grupos, no solo herramientas de WhatsApp

| Grupo | Leídas a fondo | Lo que enseñan |
|---|---|---|
| Centros de contacto y mesas de ayuda | Zendesk, HubSpot Service Hub, Help Scout, Adereso, Beex, Wolkvox | El caso con número y plazo, el resultado al cerrar, la pantalla de quien supervisa |
| Chatbots con conectores | Intercom Fin, Chatbase, Tidio, Crisp, Gorgias, HubSpot, Botpress | El agente que le pregunta al equipo, y conexiones de un clic |
| Bandejas multicanal | respond.io, SleekFlow, Trengo, Chatwoot, Wati, Callbell, Missive | Acciones sobre varios chats, reglas que esperan, correo y TikTok |
| CRM de ventas | Pipedrive, Attio, folk, HubSpot, Kommo, RD Station, Clientify, Bigin | La cotización que se acepta, se firma y se paga en el celular |
| Marketing y agencias | GoHighLevel, Vendasta, ActiveCampaign, Brevo, Klaviyo, Customer.io | Negocios listos por industria y mejoras que llegan a todos los clientes |
| América Latina | Ciarem, Vambe, Darwin AI, Clientify, Leadsales, Mercately, Alegra | El asistente que escribe primero, y corregir la IA tocando el mensaje |

El competidor nuevo más parecido es **Ciarem**, que Treble presenta como su producto para pymes: bandeja, agentes con IA, citas, campañas y llamadas desde USD 25 al mes, en español ([Ciarem](https://www.ciarem.ai/), [Treble](https://treble.ai/)). No se vio que mida ventas de la tienda, puntos, reseñas ni citas con pago; ahí está la diferencia.

## Donde ya vamos a la par o adelante no hay que gastar

- **El agente:** enseñarle conversando, casos de prueba, versiones, revisión de contradicciones, nota de cada chat y WooCommerce en vivo. La plantilla de Fin para WooCommerce solo consulta ([Intercom](https://www.intercom.com/help/en/articles/9909996-use-data-connector-templates)).
- **El seguimiento a quien deja de responder:** varios mensajes en varios días (0.73.0). El de Ciarem son como máximo tres y dentro de las 24 horas ([Ciarem](https://www.ciarem.ai/es/funciones/agente-de-ia/seguimientos)).
- **No mandar promociones a quien reclama:** Adereso lo sumó en marzo ([Adereso](https://adereso.ai/whats-new/excluir-destinatarios-con-tickets-abiertos-en-campanas-%F0%9F%9A%80)); aquí está desde la 0.47.0.
- **La agenda** con pagos, anticipos y paquetes, y las **llamadas de WhatsApp** dentro del chat.
- **La factura previsible.** Lo que más se repite en las quejas contra las otras es el cobro: sube con cada resultado, persona o conversación. Aquí cada plan trae un cupo, avisa antes de llegar y no cobra por respuesta. Conviene decirlo en la venta.

## Primero, tres protecciones pequeñas

| Protección | Qué pasa hoy | Qué se haría |
|---|---|---|
| **Avisar si otro asistente se queda con el número** | Si el negocio prende el agente de IA de Meta, la plataforma que atendía queda «en espera» y puede dejar de recibir los mensajes sin que nadie toque nada aquí ([Meta, reparto](https://developers.facebook.com/documentation/business-messaging/whatsapp/conversation-routing/prepare-for-conversation-routing), [Meta, en espera](https://developers.facebook.com/documentation/business-messaging/whatsapp/conversation-routing/standby-partners)). Messenger e Instagram ya lo detectan desde la 0.69.9; WhatsApp no | Decirlo en Canales y en la bandeja, con los pasos para recuperarlo, y que nuestra IA no conteste chats que no le tocan |
| **No obedecer órdenes escondidas** | El agente toma como cierto lo que le devuelven sus herramientas: una página, una reseña o el sistema de otro. La regla de no seguir instrucciones ajenas ya está en los comentarios y en los formularios; ahí falta | La misma regla para lo que consulta el agente, pruebas con textos tramposos y una pausa después de varios intentos, como Chatbase ([Chatbase](https://www.chatbase.com/docs/user-guides/chatbot/guardrails.md)). Va antes de abrir más conexiones |
| **Avisar cuando algo se dañó** | Si una acción propia falla, el agente le dice al cliente que el sistema no respondió, una y otra vez, y el dueño no se entera. Y si a un cliente de la agencia se le cae WhatsApp, el panel lo muestra pero no avisa | Pausar la acción después de varias fallas y decir qué revisar ([Chatbase](https://www.chatbase.com/docs/user-guides/chatbot/actions/mcp-servers.md)); y un aviso a la agencia, que es la segunda petición más votada en las automatizaciones de GoHighLevel ([GoHighLevel](https://ideas.gohighlevel.com/automations?sort=top)) |

## Diez versiones, de la 0.87.0 a la 0.96.0

El orden va de lo que evita perder ventas hoy, a lo que ahorra tiempo al equipo, a lo que abre mercado nuevo. **Tamaño:** S = junta piezas que ya existen; M = una función completa con su pantalla, sus datos y sus pruebas; L = varias de esas, o depende del permiso de otro.

| Versión | Qué trae | Por qué en este lugar | Tamaño |
|---|---|---|---|
| **0.87.0** El agente le pregunta a tu equipo | Pregunta al equipo y vuelve con la respuesta; «te confirmo y vuelvo»; manda la lista de precios en PDF; se corrige tocando el mensaje; usa las reseñas. Con las tres protecciones | Mueve la métrica que guía el producto (ventas desde conversaciones) y casi todas las piezas existen | M |
| **0.88.0** El equipo en orden | Acciones sobre varios chats y acciones guardadas; nombrar a un compañero; resultado al cerrar; pantalla «Ahora»; estados con motivo; calidad por asesor | Es lo que separa una bandeja de un centro de contacto, y los datos ya están | M |
| **0.89.0** Se entiende y se mantiene solo | Asistente que escribe primero con el arreglo listo; semáforo de las automatizaciones; negocio listo por oficio; «lo que más te frena» | Es lo que hace fácil una plataforma grande, para el que llega y para el que ya está | M–L |
| **0.90.0** Se conecta con lo que ya usas | Google Sheets con un clic; plantillas de acción; pegar un enlace MCP; permiso por herramienta; código para comprobar quién es | Es el hueco más visible frente a los chatbots con conectores. Pide cambiar un punto de la estrategia | M–L |
| **0.91.0** Casos, PQR y centro de ayuda | Caso con número y plazo que sigue abierto aunque el chat se cierre; enlace para seguirlo; formulario de PQR; página pública de ayuda | La ley colombiana ya se lo pide a quien vende en línea, y es la base de un centro de contacto | M |
| **0.92.0** La venta se cierra en el chat | Cotización con renglones que se acepta, se firma y se paga; datos por etapa; motivos de pérdida; siguiente tarea; archivos; traer el embudo de otro CRM | Para servicios es el paso que falta entre «me interesa» y «pagado» | M–L |
| **0.93.0** Reglas que esperan y campañas al ritmo del equipo | «Si nadie respondió en 30 minutos…»; condición escrita en una frase; aviso cuando muchos escriben por lo mismo; campañas por tandas; cupón solo para quien lo necesita | Menos chats perdidos y menos descuento regalado | M |
| **0.94.0** Para la agencia | Mejorar una vez y llevarlo a todos los clientes; aprobar una campaña con un enlace; costo por cita y por persona que llegó | La agencia es el canal de venta; se apoya en los kits de la 0.89.0 | M |
| **0.95.0** En cualquier web | Chat, botón y formularios con un código; catálogo desde el archivo de Google Merchant | Abre los negocios que no usan WordPress. También cambia la estrategia | M–L |
| **0.96.0** El correo que entra | Los correos de clientes como un chat más; confirmar transferencias con los avisos del banco | Pesa en servicios y ventas a empresas; las dos cosas usan la misma pieza | M |

**Si solo se hicieran tres:** la 0.87.0, la 0.88.0 y la 0.89.0. No dependen de permisos de nadie ni de cambiar la estrategia, y las siente todo el mundo, no solo un tipo de negocio.

### 0.87.0 · El agente le pregunta a tu equipo y vuelve con la respuesta

*Diseño: [`diseno/agente-pregunta-equipo.md`](diseno/agente-pregunta-equipo.md). Una persona puede tomar el chat en cualquier momento, y si el cliente la pide, se le pasa de una vez: eso no cambia.*

Hoy, si el agente no sabe algo, dice que lo confirma con el equipo y **pasa el chat**. Cuatro plataformas lanzaron otra salida en once semanas: Fin el 7 de octubre ([Intercom](https://www.intercom.com/help/en/articles/16198358-ask-a-teammate-for-help-with-fin-s-replies-human-in-the-loop)), Botpress el 11 de diciembre ([Botpress](https://docs.botpress.com/changelog.md)), Chatbase el 18 ([Chatbase](https://www.chatbase.com/changelog/human-in-the-loop)) y Darwin AI el 23 ([Darwin](https://feedback.getdarwin.ai/es/changelog)).

- **Pregunta al equipo y vuelve.** Al celular de la persona llega una pregunta concreta («¿Hay talla 38 en la sede norte?»), contesta en una línea y el agente se lo dice al cliente con sus palabras. Queda aprendido. Si nadie contesta en el tiempo elegido, pasa el chat; nunca manda un borrador del que no estaba seguro, que es una opción de Fin que no conviene copiar.
- **«Te confirmo y vuelvo».** Si la guía aún no sale o el pago sigue pendiente, el agente revisa solo más tarde y escribe la novedad, como Gorgias desde el 11 de diciembre ([Gorgias](https://updates.gorgias.com/publications/ai-agent-can-now-follow-up-on-order-info-instead-of-handing-over)). Siempre dentro de las 24 horas o con una plantilla de utilidad.
- **Manda la lista de precios, el menú o la ficha en PDF.** El dueño marca en la biblioteca qué archivos puede enviar y cuándo ([Callbell](https://feedback.callbell.eu/changelog)); el asesor los saca escribiendo «@» ([Darwin](https://feedback.getdarwin.ai/es/changelog)).
- **Se corrige tocando el mensaje.** «Corregir» ya está en cada respuesta de la IA. Falta «En qué se basó», que la corrección deje una prueba guardada y que, al aplicarla, las pruebas digan si algo empeoró ([Ciarem](https://www.ciarem.ai/es/funciones/agente-de-ia/pruebas-y-evaluaciones), [Vambe](https://academy.vambe.ai/pandai/como-corregir-a-la-ia-cuando-se-equivoca-en-una-conversacion), [Chatbase](https://www.chatbase.com/docs/user-guides/chatbot/backstage/approvals-and-auto-mode.md)).
- **Responde con lo que dicen las reseñas** de la propia tienda ([Gorgias](https://updates.gorgias.com/publications/shopping-assistant-now-uses-product-reviews-to-answer-shoppers)). El resumen por producto ya existe y el agente no lo usa.

### 0.88.0 · El equipo en orden

- **Elegir varios chats y hacer lo mismo con todos:** asignar, etiquetar, cerrar o posponer. Y **acciones guardadas** con varios pasos: «Pedido demorado» responde, etiqueta y pasa el chat a un equipo ([Chatwoot](https://www.chatwoot.com/changelog)). Hoy lo único que se hace con varios a la vez es devolverlos a la IA.
- **Nombrar a un compañero en una nota** («@Laura»): le llega el aviso y puede abrir ese chat ([Zendesk](https://support.zendesk.com/hc/en-us/articles/6150674106266-Collaborating-on-messaging-conversations-using-mentions)). Hoy hay notas, pero nadie se entera.
- **Cerrar con un resultado que la IA propone y la persona confirma con un toque:** Vendido, Cotizado, Resuelto, Muy caro, No lo tenemos, No respondió. Hasta ocho, editables, y sin volverlo obligatorio de fábrica ([Adereso](https://help.adereso.ai/administrador/8eb5QjUUPugzFCKxNAwGQB/metadatos-/sE8mwx1msUBfRRdkF18xGo), [HubSpot](https://community.hubspot.com/t/166292)).
- **Pantalla «Ahora»:** quién espera, quién atiende y quién está lleno, con un aviso del tipo «5 clientes llevan más de 15 minutos» ([Adereso](https://help.adereso.ai/anal%C3%ADtica/89RzusWYBEWNTBJg2WFu5G/monitoreo-/sJM6bdGzUmTa5dnPh7FKTn)).
- **Estados con motivo y hora de regreso:** en pausa, almuerzo, en reunión ([Help Scout](https://docs.helpscout.com/article/1756-manage-your-status-availability)); y pasar a ausente a quien deja varios chats seguidos sin responder ([Zendesk](https://support.zendesk.com/hc/en-us/articles/11435679397658-What-s-new-in-Zendesk-November-2026)). Tres o cuatro bastan: medir minutos de baño cae mal.
- **Calidad por asesor,** con la frase del chat que explica la nota y un comentario para esa persona ([Vambe](https://academy.vambe.ai/vambe-service/rubricas-de-tickets-evalua-cada-conversacion-sin-leerla-una-por-una)). La IA ya califica también los chats del equipo; falta mostrarlo, como ayuda y sin tabla de posiciones.
- **Detalles:** buscar dentro del chat abierto, deshacer un mensaje recién enviado ([HubSpot](https://community.hubspot.com/t/september-2026-product-updates/160603)) y borrar la foto de una cédula o una tarjeta dejando constancia de quién lo hizo ([Gorgias](https://updates.gorgias.com/)). Buscar en todos los mensajes a la vez queda por fuera: se guardan cifrados y necesita un diseño propio.

### 0.89.0 · Se entiende y se mantiene solo

- **Un asistente que escribe primero.** Cada mañana, hasta tres puntos con su cifra y un botón que deja el arreglo listo para aprobar; si no hay nada nuevo, calla. Lo tienen Ciarem ([Ciara](https://www.ciarem.ai/es/funciones/agente-de-ia/ciara)), Clientify ([Clientify](https://clientify.com/)) y, desde el 16 de diciembre, Klaviyo con sus rutinas ([Klaviyo](https://www.klaviyo.com/whats-new)). Hoy los hallazgos, las tareas, las fallas y el resumen de la mañana van cada uno por su lado.
- **Semáforo de las automatizaciones,** con «dejó de ejecutarse» ([Vambe](https://www.vambe.ai/tech-updates)) y una sola mejora sugerida por semana ([ActiveCampaign](https://www.activecampaign.com/release-notes)). La lista ya marca «Revisar» cuando falla el canal, la plantilla o el otro sistema; no cuando simplemente dejó de correr.
- **Negocio listo por oficio.** Se elige «clínica dental», «restaurante», «tienda de ropa», «inmobiliaria» o «academia», y quedan en borrador el agente, las preguntas, el embudo, las automatizaciones, las plantillas y las pruebas ([Ciarem](https://www.ciarem.ai/), [ActiveCampaign](https://www.activecampaign.com/release-notes), [GoHighLevel](https://ideas.gohighlevel.com/announcements/introducing-new-templates-118)). Lo que más pesa es escribir buen contenido, no el código.
- **«Lo que más te frena».** «32 chats se pasaron porque el agente no sabe tus tiempos de entrega», con el botón para contestarlo ahí mismo ([Crisp](https://crisp.chat/en/blog/june-2026-product-update/)).

### 0.90.0 · Se conecta con lo que ya usas

- **Google Sheets con un clic.** El agente lee una fila (precio, cupo, garantía) y agrega otra (lead, pedido, reclamo); y los leads, las ventas y las citas caen solos en una hoja. Es la primera de la lista de Zapier en Manychat, Tidio y Landbot ([Manychat](https://zapier.com/apps/manychat/integrations), [Tidio](https://zapier.com/apps/tidio/integrations), [Landbot](https://zapier.com/apps/landbot/integrations)). Alcanza con el permiso que solo abre los archivos que la persona elige, que Google clasifica como no sensible: no exige la revisión de seguridad que sí piden otros ([Google](https://developers.google.com/workspace/drive/api/guides/api-specific-auth)).
- **Plantillas de acción** en lugar de escribir la llamada a mano, y una lista para Zapier o Make ([Intercom](https://www.intercom.com/help/en/articles/9909996-use-data-connector-templates)).
- **Pegar el enlace de un servidor MCP y elegir herramientas** ([Chatbase](https://www.chatbase.com/docs/user-guides/chatbot/actions/mcp-servers.md), [Intercom](https://www.intercom.com/help/en/articles/11461635-add-mcp-connectors-for-popular-apps-or-custom-mcps)). Con el de Zapier detrás se llega a miles de apps sin mantener un conector por cada una ([Intercom](https://fin.ai/updates)).
- **Por cada herramienta: la usa sola, le pregunta al equipo o nunca** ([HubSpot](https://knowledge.hubspot.com/integrations/customize-breeze-agents-with-hubspot-mcp-client)); y un **código de un solo uso** en el chat de la web antes de mostrar o cambiar datos de alguien ([Crisp](https://docs.crisp.chat/guides/hugo/mcp-api/quickstart/)). En WhatsApp el número ya dice quién es; en la web, no.
- **Nuestro conector para Claude y ChatGPT con leads, embudo y tareas.** Hoy tiene once herramientas y ninguna es de leads; Pipedrive, Attio, folk, Close, Clientify y monday ya lo ofrecen ([Attio](https://attio.com/changelog), [folk](https://www.folk.app/changelog), [Close](https://close.com/blog/2026-close-product-roundup)).

### 0.91.0 · Casos, PQR y centro de ayuda

La Ley 2439 de 2024 (art. 4, literal g) pide a quien vende por medios electrónicos tener, en el mismo medio donde vende, canales que dejen «un número de registro o radicado, junto con la fecha y hora» de cada petición, queja o reclamo, y una forma de seguirlo ([Función Pública](https://www1.funcionpublica.gov.co/eva/gestornormativo/norma_pdf.php?i=257116)). El reclamo se responde en 15 días hábiles ([Ley 1480, art. 58](https://normograma.dian.gov.co/dian/compilacion/docs/ley_1480_2011.htm)). Hay que validarlo con un abogado antes de prometerlo.

- **«Abrir un caso» desde el chat:** qué pasó (lo escribe la IA), tipo, pedido, responsable y plazo. Cuatro estados: recibido, en revisión, esperando y resuelto. Al cliente le llegan por el mismo chat el número, la fecha y para cuándo tendrá respuesta. El chat se cierra y el caso sigue.
- **No es un módulo nuevo:** es una vista de Conversaciones que aparece con el primer caso. A quien resuelve todo en el chat no le cambia nada.
- **Seguirlo con un enlace, sin crear cuenta** ([Help Scout](https://docs.helpscout.com/article/1777-set-up-and-manage-customer-portal)), y que el agente conteste «¿en qué va mi reclamo?» con el estado real.
- **Formulario de PQR** en la tienda y en el chat de la web: por el texto de la ley, con WhatsApp no alcanza.
- **Volver a abrirlo** si la persona escribe por lo mismo en siete días ([HubSpot](https://community.hubspot.com/t/september-2026-product-updates/160603)) y una lista de pasos para una devolución ([Zendesk](https://support.zendesk.com/hc/en-us/articles/11560419101466-What-s-new-in-Zendesk-December-2026)).
- **Página pública de ayuda** con lo que el agente ya sabe: una sola fuente para el agente, el público y el equipo. Help Scout la da hasta en el plan gratis ([Help Scout](https://www.helpscout.com/pricing/)).

### 0.92.0 · La venta se cierra en el chat

- **Cotización con renglones** creada desde el chat o el lead: el cliente la acepta, la firma y paga el anticipo en la misma página, y al vendedor le avisan cuando la abren ([Clientify](https://clientify.com/presupuestos-y-propuestas), [Pipedrive](https://support.pipedrive.com/en/article/sales-documents-esignatures-beta.md)). Hoy el cotizador da un rango de precio, y el documento con firma solo existe si el negocio usa Imagina Proposals.
- **Los datos que pide cada etapa** cuando una persona mueve la tarjeta, ya llenos con lo que la IA leyó en el chat ([Pipedrive](https://support.pipedrive.com/en/article/required-fields.md), [Kommo](https://support.kommo.com/docs/customize-fields-in-lead-profiles.md)).
- **Motivos de pérdida de una lista,** con el que propone la IA ya marcado ([Pipedrive](https://support.pipedrive.com/en/article/lost-reasons.md)). Hoy es texto libre y no se puede sumar.
- **«¿Cómo te fue?» y la siguiente tarea** al terminar una ([Pipedrive](https://www.pipedrive.com/en/product-updates)); **en qué va, en una línea,** sin abrir la tarjeta ([Attio](https://attio.com/changelog/2026/record-summaries)); y **guardar en el negocio** un archivo que llegó al chat ([Attio](https://attio.com/changelog)).
- **Traer el embudo de otro CRM o de Excel,** con una muestra antes y con deshacer ([Attio](https://attio.com/help/reference/imports-exports/migrate-data-from-another-crm.md)). Hoy se importan personas, no leads con su etapa y su valor.

### 0.93.0 · Reglas que esperan y campañas al ritmo del equipo

- **Reglas que se dan cuenta de lo que no pasó:** «si nadie respondió en 30 minutos, pásalo a otro equipo»; «si lleva tres días pendiente, ciérralo». Antes de actuar vuelve a revisar ([Chatwoot](https://www.chatwoot.com/changelog), [Missive](https://missiveapp.com/changelog)). Se suman esos momentos al constructor de automatizaciones: no hace falta otro motor.
- **La condición en una frase,** sin listas de palabras («el cliente pide que le devuelvan el dinero»), con tope de gasto ([Wati](https://feedback.wati.io/date/2026/10)).
- **Aviso en minutos cuando muchos escriben por lo mismo:** el cupón que no funciona, la pasarela caída ([Intercom](https://www.intercom.com/help/en/articles/14655248-real-time-incident-detection)).
- **Campañas por tandas,** «50 cada 10 minutos en horario de atención», que se pausan si hay muchos chats sin responder ([Klaviyo](https://www.klaviyo.com/whats-new), [Customer.io](https://docs.customer.io/release-notes/)).
- **Cupón solo para quien lo necesita** ([Klaviyo](https://www.klaviyo.com/whats-new)). El grupo «Solo compran con descuento» ya existe; falta que las campañas lo usen sin que nadie se acuerde.
- **Consejos para gastar menos en mensajes** con las cifras del propio negocio ([Wati](https://feedback.wati.io/date/2026/11)), ahora que Meta cobra cada respuesta después de las primeras 1.000 del mes por número ([Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing)).

### 0.94.0 · Para la agencia

- **Mejorar una vez y llevarlo a todos los clientes,** con un resumen de qué se agrega, qué cambia y qué se quita ([GoHighLevel](https://help.gohighlevel.com/support/solutions/articles/155000005146)). Lo que el cliente cambió a mano no se pisa: se muestra y se pregunta. Hoy el agente se copia, pero después cada copia va por su lado.
- **Que el cliente apruebe la campaña con un enlace,** sin crear cuenta ([Klaviyo](https://www.klaviyo.com/whats-new), [Customer.io](https://docs.customer.io/release-notes/)).
- **Cuánto costó cada cita y cada persona que llegó, por anuncio.** Es la tercera petición más votada en los informes de anuncios de GoHighLevel y sigue «en revisión» ([GoHighLevel](https://ideas.gohighlevel.com/ad-reporting-and-attribution?sort=top)). Aquí están las dos mitades sin unir. Sirve a cualquier negocio con citas.
- **Primer paso de la reventa:** un precio por cliente y «cuánto gano» en el panel ([GoHighLevel](https://help.gohighlevel.com/support/solutions/articles/155000008356)).

### 0.95.0 · En cualquier web

- **Chat, botón de WhatsApp y formularios con una línea de código** para Wix, Shopify, Webflow o una web a la medida ([Chatbase](https://www.chatbase.co/docs/user-guides/integrations/integrations-overview.md)). Hoy los carga el plugin de WordPress.
- **Catálogo desde el archivo de Google Merchant,** que se actualiza dos veces al día y avisa si falla ([Tidio](https://help.tidio.com/hc/en-us/articles/28066248464540-Product-Recommendations-Product-Feed-upload)). No reemplaza el inventario en vivo: el agente debe decir de cuándo es el dato.

### 0.96.0 · El correo que entra

- **Una dirección por negocio y una regla de reenvío;** se responde desde su dominio, que ya se verifica para las campañas. SleekFlow también da una dirección propia ([SleekFlow](https://help.sleekflow.io/email/email-channel-overview)). Así se evita la revisión de seguridad anual que Google exige para leer Gmail ([Google](https://developers.google.com/identity/protocols/oauth2/production-readiness/restricted-scope-verification)).
- **Confirmar transferencias sin pedir la captura.** Con esa misma dirección, el negocio reenvía los avisos de su banco y la plataforma los cruza por valor, hora y nombre. Alegra lo hace leyendo el Gmail del negocio ([Alegra](https://www.alegra.com/colombia/pos/)). Hay que ver avisos reales de cada banco antes de prometerlo.

**Después, cuando un cliente lo pida:** dos negocios abiertos de la misma persona y la ficha de la empresa ([Kommo](https://support.kommo.com/docs/lead-profiles.md)); «se te está acabando», que calcula cada cuánto se recompra cada producto ([Vambe](https://www.vambe.ai/tech-updates)); lista de espera en la agenda; «Mi cuenta» para el comprador, donde Klaviyo no cubre puntos ni reseñas en WooCommerce ([Klaviyo](https://help.klaviyo.com/hc/en-us/articles/47792369863451)); y la tarjeta de puntos en el celular ([Brevo](https://www.brevo.com/releases/)).

## Lo que decidió el dueño

El 24 de diciembre de 2026 aceptó la recomendación de cada fila. Lo que depende de otros (TikTok, Meta, los directorios) lo pide él; Alegra y el buzón de voz no se construyen por ahora.

| Decisión | A favor | En contra | Recomendación |
|---|---|---|---|
| **Abrir conexiones y otras webs** (0.90.0 y 0.95.0) | Quita la objeción «no se conecta con lo que uso» y abre los negocios sin WordPress | `docs/estrategia.md` §7 dice que no se compite en conectores | Sí, con un límite escrito: Google Sheets, unas pocas plantillas y un enlace MCP; nunca un conector por app |
| **TikTok en la bandeja** | Lo tienen Kommo, Wati, respond.io, Leadsales y Callbell. En México lo usa el 79 % de los internautas cada mes ([DataReportal](https://datareportal.com/reports/digital-2027-mexico)) | Pide la aprobación de TikTok; el negocio solo puede responder durante 48 horas y hasta 10 mensajes ([respond.io](https://respond.io/help/tiktok/tiktok-overview.md)); en Colombia no deja mandar imágenes ([Kommo](https://support.kommo.com/docs/connect-tiktok-to-kommo)). `docs/competencia.md` lo había descartado | Pedir el acceso y decidir el desarrollo cuando llegue |
| **Conectar WhatsApp sin cuenta de Facebook** | Sirve a quien perdió la clave de Facebook del negocio o la tiene en manos de otra persona. Wati lo ofrece desde el 23 de diciembre ([Wati](https://feedback.wati.io/date/2026/12)) | Es una beta: Meta tiene que autorizar a la plataforma ([Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/whatsapp-business-app-login)) | Pedirlo ya: el trabajo es pequeño si Meta autoriza |
| **Factura electrónica con Alegra** | Las plataformas globales la dejan en manos de Zapier. Alegra deja crear y enviar la factura por su API ([Alegra](https://developer.alegra.com/reference/post_invoices)) | Facturar exige cédula o NIT, y la regla del producto es no pedirlos | Solo si varios clientes de servicios la piden, con una página de paso que mande el dato a Alegra sin guardarlo |
| **Buzón de voz de WhatsApp** | Quien llama y no lo atienden deja un recado, y la IA sigue por escrito ([Vambe](https://www.vambe.ai/tech-updates)) | Hoy está apagado a propósito, porque guarda audio | Dejarlo apagado, salvo que se pida |
| **Aparecer en los directorios de Zapier, Claude y ChatGPT** | Quien arma automatizaciones busca el nombre ahí; Ciarem ya está en los de Claude y ChatGPT ([Ciarem](https://www.ciarem.ai/es/funciones/integraciones/chatgpt-y-claude)) | Cada uno hace su revisión | Después de la 0.90.0 |

**Venezuela, por comprobar ya.** Una página de Meta incluye a Venezuela entre las regiones donde no se pueden enviar mensajes por ninguna de sus API ([Meta, marketing](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/get-started)); la página general de restricciones no la incluye ([Meta, restricciones](https://developers.facebook.com/documentation/business-messaging/whatsapp/support#country-restrictions)). Se contradicen. Conviene mirar si están llegando los mensajes a números +58 y preguntarle a Meta antes de vender allá campañas por WhatsApp.

## Lo que no conviene construir

- **Cobrar por resultado o por respuesta de la IA.** Fin cuenta como resultado que el cliente deje de escribir ([Fin](https://fin.ai/_md/pricing.md)).
- **Una tienda con miles de conectores.** El dueño de una pyme no sabe cuál elegir ni en cuál confiar.
- **Voz con IA, grabar llamadas y telefonía normal.** Ya está decidido, y nada de lo leído lo cambia.
- **Grupos de WhatsApp:** máximo ocho personas y solo cuentas con la insignia azul ([Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/groups)).
- **App de tienda.** La gente no castiga que no sea nativa, sino que falle: Kommo, Wati, Leadsales y Callbell reciben quejas por avisos que no llegan y audios que se dañan ([Kommo](https://play.google.com/store/apps/details?id=com.kommo.mobile), [Wati](https://play.google.com/store/apps/details?id=com.clareai.wati)). Mejor cuidar eso en la app instalable.
- **Planificador de redes, cursos, comunidades y constructor de sitios.** La queja más repetida contra GoHighLevel es que abruma.
- **IA que publica o envía sin que nadie mire.** «Nada cambia sin tu sí» da más confianza.
- **X, YouTube, Viber, LINE y el chat de Google.** El de Google cerró en 2024.

## Cuánto cobran, y dónde queda Imagina Growth

| Plataforma | USD al mes | Cómo crece la cuenta |
|---|---|---|
| Ciarem | 25 / 79 / 199 | 1, 3 y 8 personas; persona extra, 15 ([Ciarem](https://www.ciarem.ai/)) |
| Clientify | 39 pagando el año | Persona extra, 15; la IA va aparte desde 30 ([Clientify](https://clientify.com/precios)) |
| Kommo | 20 a 45 por persona | Mínimo seis meses ([Kommo](https://www.kommo.com/es/)) |
| Wati | 59 / 119 | De 39 a 89 por persona extra ([Wati](https://www.wati.io/pricing/)) |
| respond.io | 79 / 159 | Por persona, por contactos activos y por créditos de IA ([respond.io](https://respond.io/pricing)) |
| Leadsales | 97 / 133 / 247 | El agente con IA va aparte ([Leadsales](https://leadsales.io/precios/)) |
| Mercately | 299 / 599 / 999 | Por chats atendidos con IA ([Mercately](https://www.mercately.com/precios)) |
| Intercom Fin | desde 49 | 0,99 por resultado ([Fin](https://fin.ai/_md/pricing.md)) |
| Agente de Meta | por uso | Unos 4 a 5 centavos por mensaje ([Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/non-template-messages)) |
| **Imagina Growth** | **43 / 59 / 145 / 287** | Cupo de contactos activos o de pedidos; 3, 5, 10 y 25 personas; la IA va incluida hasta el tope del plan |

Los precios propios son los de lista en dólares (149.000, 239.000, 499.000 y 990.000 pesos). Ciarem entra más barato con una sola persona; con tres cuesta USD 79, y el plan Inicio trae tres por 43. Los cupos no son iguales: Ciarem cuenta mensajes y aquí se cuentan contactos activos. Frente al agente de Meta el argumento también es el costo: 10.000 respuestas al mes en un número cuestan USD 18 con la tarifa de Colombia que empieza el 1 de enero, y entre 400 y 500 si las da su agente.

## Qué cambió en la orientación del producto

Con la aprobación cambiaron tres frases de `docs/estrategia.md`:

- **§7:** se mantiene «no competir en cantidad de conectores», y se agrega que sí se abren tres conexiones que cubren casi todo: Google Sheets, plantillas de acción y un enlace MCP.
- **§3.2:** la web del cliente puede estar hecha con cualquier herramienta; la tienda WooCommerce sigue siendo donde más valor hay.
- **§3.3:** los casos y el centro de ayuda viven dentro de Conversaciones y del agente. No se crean secciones nuevas en el menú.

## Lo que no se pudo confirmar

- Si el agente de Meta ya funciona en Colombia, México y Venezuela, y qué pasa con los números que también usan la app de WhatsApp Business.
- Las reglas de PQR en México y en Venezuela. Lo de Colombia sale de los textos oficiales, pero no reemplaza a un abogado.
- Qué cambia en la política de datos con la Circular 001 de 2026 de la SIC, que toca las transferencias de datos a otros países ([SIC](https://sedeelectronica.sic.gov.co/sites/default/files/normativa/CIRCULAR%20EXTERNA%20No.%20001%20DE%202026.pdf)). `docs/cumplimiento.md` no la menciona: conviene llevarla a la misma consulta.
- Varias funciones citadas están en beta o recién salidas, y sus resultados los cuenta quien las vende.
- G2, Capterra y Reddit casi no se dejan leer; las quejas salen sobre todo de Trustpilot, Google Play y los tableros de peticiones, con muestras pequeñas.
