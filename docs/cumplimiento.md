# Cumplimiento legal y políticas de plataformas

> ⚠️ **No es asesoría legal.** Este documento traduce a requisitos de software una lectura prudente de las normas. Antes del lanzamiento comercial, un abogado de protección de datos en Colombia (y otro en México) debe validar los textos legales, los contratos y los valores por defecto marcados con **[validar]**.
> Regla de diseño: **el valor por defecto siempre es el más conservador**. El cliente puede relajarlo solo si la norma lo permite y dejando constancia (auditoría).

---

## 1. Roles y principios

- **El cliente (la tienda o empresa) es el Responsable del tratamiento.** Decide para qué usa los datos de sus clientes.
- **Imagina La Web S.A.S. es Encargada del tratamiento:** trata los datos por cuenta del cliente. Se necesita un **contrato de transmisión y encargo** firmado en el alta de cada espacio de trabajo (aceptación electrónica con registro).
- Los servidores del hub y sus copias de seguridad están en netcup, en la Unión Europea (Alemania), y algunos proveedores (Amazon Web Services, Anthropic, Cloudflare, Meta, Google) están en los Estados Unidos, así que hay **transferencia o transmisión internacional**. Hay que revisar que el país de alojamiento tenga nivel adecuado según la SIC o cubrirlo en el contrato **[validar]**. El proveedor y su país salen de **un** lugar, `igr.legal.hosting_provider` y `hosting_country` (`LegalPages::hosting`, también en Plataforma → Ajustes → Páginas legales): lo dicen la política de la plataforma (`/legal/privacidad`, §8 y §9) y la guía de la política de los negocios (§11.4). Si se migra de proveedor, se cambia ahí y en esta línea.
- **Subencargados** (terceros que tratan datos de los contactos por cuenta de Imagina La Web, a declarar en el contrato
  de transmisión y en la política de privacidad del cliente **[validar con el abogado]**): netcup (alojamiento y
  copias, Alemania), Anthropic (la IA: el agente, la clasificación, los resúmenes y, desde la 0.16.0, lo que se ve en las fotos y
  los PDF que manda el cliente; sin entrenamiento con los datos según sus términos comerciales **[validar]**), Meta
  (WhatsApp, Messenger e Instagram), Amazon (enviar correos con SES y, desde la 0.96.0, recibir los que reenvía un negocio,
  §10.22), Twilio, Infobip y BulkGate (SMS), Imagina Whats y Zender si
  el cliente los usa, y el servicio de transcripción por API que elija el administrador de la plataforma, si no se
  transcribe en el propio servidor (0.16.0, §10.1).
  - **SMS por Infobip y BulkGate (0.58.0), si el cliente los usa:** la cuenta es del cliente (él acepta los términos del
    proveedor y le paga sus SMS) y el hub la usa por su cuenta: les pasa el número del destino y el texto de cada SMS, y
    recibe los estados de entrega y las respuestas. **Infobip:** Infobip d.o.o., con sede en Croacia (UE)
    (https://www.infobip.com/contact); según la región, la cuenta puede quedar con otra empresa del grupo, como Infobip
    Ltd en el Reino Unido o una filial local, y dónde guarda los datos depende de la cuenta **[verificar la entidad
    contratante y la ubicación de los datos]** (https://www.infobip.com/policies). **BulkGate:** TOPefekt s.r.o.,
    Šumperk (República Checa, UE): guarda los datos en proveedores de la República Checa, sin transferirlos fuera de la UE,
    salvo al país de destino del mensaje y a los operadores locales que lo entregan
    (https://www.bulkgate.com/en/legal/privacy-policy/, consultada el 15 dic 2026) **[validar con el abogado]**. Ninguno
    de los dos firma sus avisos: la URL lleva un token por cuenta (`WebhookUrlToken`) y el texto del SMS nunca va a un log.
  - **Correo con la cuenta del cliente (0.58.0), solo si la conecta:** Brevo (Brevo SAS, Francia; dónde aloja los
    datos **[verificar]**), Mailgun (Mailgun Technologies, de Sinch, EE. UU.; o su región de la UE, país
    **[verificar]**), Postmark (ActiveCampaign, EE. UU. **[verificar]**), Resend (Resend, Inc., EE. UU.; la región del
    dominio **[verificar]**) y SendGrid (Twilio, EE. UU.; o la región de la UE para subusuarios de la UE). Reciben el
    correo con la dirección y el nombre del destinatario y devuelven entregas, rebotes, quejas y aperturas (con la IP y el
    navegador de quien abre). La cuenta y su contrato son del cliente; el hub solo usa la clave que él pega
    **[validar con el abogado]** si cuentan como subencargados de Imagina La Web o como encargados directos del cliente.
  - **IA con la clave del cliente (0.70.0), solo si la conecta en Ajustes → IA:** Anthropic, OpenAI (OpenAI, L.L.C.,
    EE. UU.), Google Gemini (Google LLC, EE. UU.) u OpenRouter (OpenRouter, Inc., EE. UU., que a su vez envía la
    petición al proveedor del modelo elegido). Reciben lo mismo que Anthropic con la clave de la plataforma (§6.1 de
    inteligencia.md: la conversación y los datos mínimos de cada función, sin correos ni teléfonos en los análisis). La
    cuenta, la clave y el contrato son del cliente, y si guarda o entrena con los datos depende de los términos de su
    cuenta **[verificar en cada proveedor]**; el hub guarda la clave cifrada y nunca la escribe en los registros
    **[validar con el abogado]** si cuentan como subencargados de Imagina La Web o como encargados directos del cliente.
  - **Lista pública de precios de modelos (0.71.0):** el hub descarga una vez al día la lista pública de modelos de
    OpenRouter (`GET /api/v1/models`, sin clave) para estimar lo que cada negocio gasta con su clave. No se envía ningún
    dato de clientes ni de negocios; no es un encargado.
  - **Claude u otro cliente MCP conectado por el negocio (0.70.0):** lo que lee del agente y de las métricas lo trata el
    proveedor de ese cliente con la cuenta de la persona que lo conectó; Imagina Growth solo entrega lo que permiten sus
    alcances y el rol de esa persona.
- Principios aplicados en el software: finalidad (cada consentimiento tiene una finalidad), minimización (no se piden cédulas ni datos sensibles), seguridad (cifrado, accesos por rol, auditoría), temporalidad (retención configurable) y prueba (evidencia de cada autorización).

---

## 2. Colombia: Ley 1581 de 2012 y Decreto 1377 de 2013 (habeas data)

Requisitos que se convierten en funciones:

| Requisito | Implementación |
|---|---|
| Autorización previa, expresa e informada | casillas **sin marcar**, una por canal y finalidad, con el texto legal versionado (`legal_texts`). Nada se infiere de «al comprar aceptas…» |
| Prueba de la autorización | `consent_events` (solo inserción): fecha, fuente, versión del texto, URL, IP y user agent con hash, y copia del formulario |
| Informar finalidades y derechos | aviso corto junto a la casilla, con enlace a la política de privacidad del cliente (generador de cláusulas, §11) |
| Derechos del titular: conocer, actualizar, rectificar, suprimir, revocar | centro de preferencias + `data_requests` con plazos (§9) |
| Revocar en cualquier momento | enlace de baja en cada mensaje, frases claras de baja en WhatsApp y SMS (§5.1), centro de preferencias. La baja vale también para lo que ya estaba en la fila o aplazado: el permiso, las bajas y las exclusiones se revisan otra vez justo antes de enviar (0.75.0). Al unir dos perfiles de la misma persona, la baja de cualquiera de los dos gana (0.75.0) |
| Seguridad | §10 |
| Datos sensibles | **no se recogen.** Si un atributo personalizado se marca como sensible, se bloquea su uso en segmentos de marketing. Una idea de «Si el cliente dice…» que busca enterarse de uno no se deja guardar (0.93.0, §10.18) |

---

## 3. Consentimiento en la práctica

### 3.1 Dónde se captura
- **Checkout de WooCommerce:**
  - En el checkout clásico se usa `woocommerce_review_order_before_submit`; en el de bloques, la API de campos adicionales del checkout.
  - Hay dos casillas sin marcar: «Quiero recibir ofertas por WhatsApp» y «Quiero recibir ofertas por correo».
  - El texto es editable y queda versionado.
- **Registro de cuenta, formularios de terceros** (mapeo de la casilla de consentimiento) y **widgets del hub**.
- **Páginas de captura del hub** (`/p/{slug}`, modulos.md M12): las mismas casillas por canal, sin marcar y con el texto
  legal vigente, junto al campo de su canal. La prueba guarda además la copia del formulario (campos y texto de cada
  casilla mostrada). Debajo del formulario se informa para qué se usan los datos, los derechos del titular (en México,
  los ARCO) y el enlace a la política de tratamiento de datos o al aviso de privacidad del cliente; **en México la página
  no se publica sin el aviso de privacidad** (§6). Quien deja sus datos sin marcar ninguna casilla solo recibe la
  respuesta a su solicitud (información pedida por el consumidor, §4).
- **Formularios de anuncios (Meta Lead Ads y formularios de clientes potenciales de Google Ads, modulos.md M18):** dejar
  los datos en un anuncio **no es consentimiento de marketing**. Solo cuenta una casilla del formulario de Meta (sin marcar
  por defecto: el panel rechaza las premarcadas) o una pregunta de Google asignada a un canal, marcada o respondida con un
  sí; se registra con su prueba (plataforma, formulario, lead, pregunta, respuesta, el texto que vio la persona, campaña y
  anuncio). Sin eso el lead solo puede recibir la respuesta 1:1 a lo que pidió. Las preguntas sensibles que traiga un
  formulario (documento de identidad, fecha de nacimiento, género…) no se guardan.
- **WhatsApp:** cuando la persona inicia la conversación y acepta por un botón («¿Quieres recibir novedades por aquí?»), con evidencia del mensaje.
  - **Implementación (chats con atribución, rediseño v2 §11.3):** el QR del local y el botón de WhatsApp de una página
    abren el chat con un mensaje de alta prellenado que lleva un código (`ref: Q…`). Ese mensaje **no es
    consentimiento** (lo escribió el negocio). Cuando llega, el hub responde con un mensaje de servicio (la persona
    abrió la ventana de 24 h) con el texto legal vigente de WhatsApp y dos botones, «Sí, quiero» y «No, gracias»; solo el
    «Sí» registra el consentimiento de marketing (fuente `whatsapp_button`) con su prueba: el mensaje, el botón, el
    enlace, el texto y su versión. No se vuelve a preguntar a quien ya aceptó ni a quien se dio de baja en los últimos
    90 días.
- **Importación CSV:** es obligatorio declarar el origen y la fecha del consentimiento. Sin esos datos, los contactos solo pueden recibir mensajes transaccionales.
  - **Implementación (auditoría F7):** la declaración lleva canales, de dónde salió, **cómo se obtuvo la autorización**
    (`legal_basis`: formulario en línea con casilla sin marcar, casilla en la compra, formato escrito o firmado, llamada
    grabada o aceptación por WhatsApp o SMS; siempre una autorización previa y expresa, §2) y la fecha
    (`App\Domain\Consent\Support\ConsentDeclaration`). Con una columna `consent_<canal>` en el CSV, solo las filas con
    «sí» quedan con consentimiento en ese canal; un vacío o un «no» no cuenta. Nunca se le devuelve el consentimiento a
    quien lo revocó o está en las bajas o supresiones.
- **Historial importado por el plugin:** la importación histórica no crea consentimiento. El dueño puede declararlo en
  Contactos → Importar («Historial importado por el plugin», `POST contacts/imports/history`) con la misma
  declaración; se registra con su evidencia (`scope: history`) solo para los contactos de los pedidos y clientes
  importados de ese sitio que tienen la dirección del canal, con las mismas exclusiones. Avanza por tramos hasta terminar
  y, si se detiene, lo dice y se puede repetir: lo que ya quedó registrado no se duplica (0.84.0).
- **Si cambia el correo o el teléfono (0.78.0):** el permiso de promociones que tenía en ese canal queda en «por pedir», con su constancia: lo dio para el dato
  anterior. Las bajas se conservan.
- **Cuántos te dejan escribirles (0.34.0, revisión de módulos M11):** arriba de Configuración → Consentimiento, por
  canal, cuántas personas tienen permiso de marketing (número y %), cuántas tienen el dato y nunca se les pidió, cómo
  cambia (altas y bajas de 30 días y ocho semanas) y de dónde llegan, más lo que puede hacer el negocio para subirlo:
  pedirlo en el chat, un popup, un QR de WhatsApp, importar con constancia o conectar el correo. Son solo cifras: ningún
  dato de una persona, y cada sugerencia usa las capturas de esta sección, con su texto legal y su prueba
  (docs/modulos.md M20).

### 3.2 Captura temprana del checkout (correo o teléfono antes de pagar)
- Viene **desactivada por defecto**.
- Para activarla, el espacio de trabajo tiene que mostrar un aviso visible junto al campo («Usaremos tu correo o WhatsApp para ayudarte a terminar tu compra») y aceptar la responsabilidad en la configuración (queda en la auditoría) **[validar]**.
- El dato capturado solo se usa para recuperar *ese* carrito. No crea consentimiento de marketing.
- **Implementación (v6):** se activa en Consentimiento con la casilla de responsabilidad (`consent.early_capture_changed`
  en la auditoría). El plugin muestra el aviso junto al campo y envía `checkout.contact_captured` desde el servidor
  (`eventos.md` §4.2); el hub lo rechaza si la opción está apagada. El contacto que existe solo por la captura queda
  marcado (`contacts.early_capture_at`): no entra en audiencias de anuncios ni suma puntos hasta que compra, se registra
  o deja un formulario. El recordatorio del carrito es marketing (§4.1): solo sale con el consentimiento del canal y en
  la ventana legal. Usar el dato sin ese consentimiento para recuperar el carrito queda **[validar]** con el abogado.

### 3.3 Cookies y seguimiento
- **Integración con banners:** WP Consent API (estándar), Complianz, CookieYes, Cookiebot y, desde la 0.84.0 con el plugin 0.1.30, Cookie Notice, GDPR Cookie Compliance (Moove), Borlabs Cookie, iubenda y WP Cookie Consent. La respuesta se lee de la cookie de cada aviso (`api-connector.md` §7). Para Google se envía Consent Mode v2.
- **Un aviso que no se puede leer cuenta como estricto** (0.84.0): con Real Cookie Banner sin la WP Consent API no se sabe quién dijo que no, así que no se mide a nadie, también si se eligió «Informado». Antes un aviso que no se reconocía se tomaba por «sin aviso» y se medía a todos. El plugin, Consentimiento y la salud del sitio dicen qué hacer: instalar WP Consent API o usar el aviso propio.
- **A la vista en el panel** (0.84.0, `GET consent/banners`): Consentimiento dice, por sitio, qué aviso tiene, si se puede leer, a quién se mide ahí y qué parte de las páginas vistas de los últimos 30 días se midió (las que llegaron con identificador; con menos de 50 no se da la cifra). No dice cuántas personas aceptan: sin identificador no se pueden contar.
- **Modos por espacio de trabajo** (se eligen en el panel, Consentimiento; el cambio queda en la auditoría):

| Modo | Comportamiento |
|---|---|
| **Según el sitio** (`auto`, por defecto) | estricto en los sitios que tienen banner de cookies e informado en los que no |
| **Estricto** | sin consentimiento de analítica no se guarda `_igr_aid`; solo se cuentan vistas agregadas sin identificador. Sin consentimiento de marketing no se envían conversiones a anuncios. Si el sitio no tiene banner, el plugin muestra uno ligero propio, porque si no nadie podría aceptar |
| **Informado** | se mide desde la primera visita con el identificador propio, avisando en la política, y se respeta el rechazo explícito. Los píxeles y las conversiones de anuncios siguen necesitando consentimiento de marketing. Con la WP Consent API manda la configuración del banner |

**En una web sin nuestro plugin (0.95.0, `api-connector.md` §8.5)** valen los mismos modos, y el script pregunta en este orden:
1. **Lo que la persona respondió:** a Shopify, a Wix o a Webflow por su API (nunca por sus cookies), al aviso de cookies que esté puesto (los de arriba y OneTrust, todos se buscan porque nadie dice cuál es) o al nuestro.
2. **Mientras la plataforma no contesta, no se guarda nada ni se mide a nadie.** Si su API da un error, tampoco: no se sabe quién dijo que no. Lo que pasó en esos segundos sale después con la respuesta, o sin identificador si nunca llega.
3. **Donde la tienda no le pide permiso a esa persona** (Shopify lo decide por país), se mide como la tienda lo configuró, salvo en «Estricto» o con nuestro aviso encendido. No queda como consentimiento de nadie: viaja como `none`. Los permisos de fábrica de Wix nunca se toman como un sí a los anuncios.
4. **Sin nadie a quien preguntarle,** el modo que eligió el negocio.

- **Nuestro aviso de cookies** se enciende por web en Privacidad → Consentimiento, y en «Estricto» va siempre: sin un aviso, nadie podría aceptar. Solo aparece si nadie más le está preguntando a la persona, y nunca en el pago. La respuesta se guarda un año.
- **Sin permiso no aparece nada que nadie pidió:** el chat se puede abrir, pero no invita ni se abre solo.
- **Al retirar el permiso** se borran del navegador el identificador, la sesión, de dónde vino y lo que faltaba por mandar.

| En el navegador | Para qué | Cuánto dura | Necesita permiso |
|---|---|---|---|
| `_igr_aid` | reconocer el navegador en la próxima visita | 395 días | sí, de analítica |
| `_igr_sid` | saber que es la misma visita | 30 minutos | sí, de analítica |
| `_igr_src` | de qué anuncio o página llegó | 90 días | sí, de analítica |
| `_fbc` | que Meta reconozca el clic de su anuncio | 90 días | sí, de marketing |
| `_igr_wf` | no repetir una ventana que ya se cerró | lo que diga la ventana (con permiso); si no, hasta cerrar la pestaña | no: solo se guarda al cerrarla o enviarla |
| `_igr_se`, `_igr_rq` y las marcas del chat (`igr_chat_p`, `igr_chat_o`) | lo que falta por mandar y si el chat ya invitó | hasta cerrar la pestaña | sí, de analítica |
| `igr_chat:…` | seguir la conversación en otra página | lo que dure la conversación (30 días sin escribir) | no: solo existe si la persona escribió |
| `igr_wa_g` | no repetir el saludo de WhatsApp que se cerró | hasta cerrar la pestaña | no |
| `_igr_consent` | recordar lo que se respondió a nuestro aviso | 365 días | no |

La tabla es la de una web con la línea de código. En WordPress se suman las de la tienda: el carrito, «Mis recompensas» y los avisos del navegador (§10.8).

---

## 4. Colombia: Ley 2300 de 2023 («Dejen de fregar») → motor de política de envío

La ley aplica a los mensajes **comerciales o publicitarios** por SMS, mensajería por aplicaciones o web, correo y llamadas:
- **Horario:** lunes a viernes de 7:00 a. m. a 7:00 p. m. y sábados de 8:00 a. m. a 3:00 p. m. **Nunca domingos ni festivos.**
- **Canales:** solo los que el consumidor autorizó.
- **Promociones a una base de datos:** consentimiento explícito.
- **Darse de baja:** un mecanismo sencillo, en cualquier momento.
- **Excepciones (art. 8):** confirmación de transacciones realizadas, información solicitada por el consumidor y alertas de fraude.

### 4.1 Clasificación de mensajes

| Tipo | Ejemplos | ¿Aplica la ventana? |
|---|---|---|
| `transactional` | confirmación de pedido, envío, factura, OTP, respuesta a una pregunta del cliente, confirmar contraentrega, recordatorio de una cita agendada por la persona, la copia de la cotización que pidió en el cotizador (0.78.0), el aviso de que ya está listo el cupón que pidió y que la tienda no alcanzó a crear mientras lo esperaba (0.84.0), el código para comprobar quién es en el chat de la web (0.90.0), la copia de la cotización que aceptó y el código para aceptarla (0.92.0) | No (art. 8) **[validar el caso de la cita]** |
| `marketing` | promociones, campañas, carrito abandonado, navegación abandonada, recuperación y reactivación de la base dormida (nodo «Reactivar con IA»), cumpleaños, puntos, reseñas, referidos, la copia del cupón que la persona ya vio en un formulario del sitio (0.78.0) | **Sí** |
| Ambiguo → **marketing por defecto** | recordatorio de pago pendiente, aviso de stock solicitado por la persona | Sí por defecto; el cliente puede reclasificarlo con una justificación (auditoría) **[validar]** |

**El cupón que no se alcanzó a ver (0.84.0, `SendAskedCoupon`):** quien llena un formulario del sitio ve su cupón en la pantalla, y la copia que se le manda es marketing. Pero si la tienda tarda más de 3 segundos en crearlo, la pantalla le dice que se lo enviamos: ese único mensaje responde a lo que acaba de pedir, así que sale aunque no haya aceptado publicidad. Lleva solo el código, qué descuenta, hasta cuándo sirve y dónde usarlo; va una sola vez por cupón, por el canal que dejó en ese formulario y como mucho tres veces al día al mismo número o correo; no sale si ya lo vio en la pantalla y no cuenta como consentimiento para nada más. Por WhatsApp oficial solo con la conversación abierta (24 horas) **[validar]**.

**El código para comprobar quién es (0.90.0, `CheckMessage`, tipo `authentication`):** lo pide la persona en ese momento, desde el chat de la web, así que sale a cualquier hora y sin consentimiento de marketing. Lleva solo el código, el nombre del negocio, cuánto dura y qué hacer si no lo pidió: ninguna oferta. **Solo sale a un correo o un número que ya es de un contacto del negocio;** si no es de nadie no se manda nada, para que nadie use el chat para molestar a otra persona, y tampoco sale a un correo que rebotó o se quejó. Como mucho tres por hora y cinco al día al mismo destino. Por WhatsApp, con una plantilla de autenticación aprobada por Meta que el dueño crea con un clic (cada código cuesta) **[verificar con Meta]**. Recibirlo no cuenta como consentimiento ni abre un chat.

**«Recordar» un cobro (0.81.0, `SendPolicy::reminder`):** lo toca una persona en «Cobros», una vez por enlace y por día. Nunca sale a quien se dio de baja, ni fuera del horario legal. Si el cliente escribió en las últimas 24 horas es de servicio; si no, cumple las reglas de un mensaje de marketing (consentimiento y frecuencia), y con la ventana de WhatsApp cerrada no sale **[validar]**.

**Una automatización que recuerda un pago (0.93.0, `Flows\Support\MoneyReminder`):** la que empieza porque un enlace lleva sin pagarse o porque una suscripción se va a renovar (docs/modulos.md M09, «Cuando algo no pasa»). El aviso de algo que la persona ya pidió pagar puede salir de **utilidad** con su justificación, y entonces no necesita permiso de publicidad; pero, como «Recordar», nunca sale a quien se dio de baja, ni fuera del horario legal **[validar]**, ni más de una vez al día por el mismo enlace o la misma suscripción, contando el que mandó una persona. Se vuelve a revisar al salir de la cola: si entretanto pagó, no sale. Lo que le habla al equipo puede salir a cualquier hora.

**Una respuesta rápida a varios chats (0.88.0, `SendToChats`, docs/modulos.md M11):** la manda una persona del equipo y es respuesta a una consulta (servicio), no una promoción, porque solo le llega a quien **está esperando respuesta y escribió en las últimas 24 horas**, y a nadie más. La misma regla vale en un WhatsApp no oficial, que no tiene ventana pero sí cierra los números que le escriben a quien no está conversando; en el chat de la web no hay límite de tiempo, porque el mensaje se lee al volver a la página. Cada mensaje pasa por `SendPolicy` como si se escribiera en ese chat (bajas, bloqueados, horario y límites del número), hasta 50 por vez y uno por segundo por número. Quien quiere mandar una promoción lee que eso va por Campañas, con consentimiento, horario legal y tope de frecuencia. Cerrar varios chats a la vez no le escribe a ningún cliente, tampoco la pregunta de cómo lo atendieron.

### 4.2 Reglas del motor (`SendPolicy`)
1. **Ventana legal por país del contacto** (con su zona horaria; Colombia usa `America/Bogota`). Fuera de la ventana, el mensaje se **aplaza** al siguiente momento permitido, que el flujo recalcula; nunca se descarta en silencio.
2. **Festivos de Colombia:** se calculan por año.
   - Fijos: 1 ene, 1 may, 20 jul, 7 ago, 8 dic, 25 dic.
   - Trasladables al lunes por la Ley 51 de 1983 (Ley Emiliani): 6 ene, 19 mar, 29 jun, 15 ago, 12 oct, 1 nov, 11 nov.
   - Ligados a la Pascua: Jueves y Viernes Santo; Ascensión, Corpus Christi y Sagrado Corazón (trasladados al lunes).
   - Prueba con los calendarios oficiales 2026 a 2030 y una tabla de excepciones editable por el admin de la plataforma.
3. **Frecuencia:** el artículo 3 limita las gestiones de **cobranza** a un canal por semana y un contacto por día. Para los mensajes comerciales, el artículo 5 remite a las mismas reglas.

   | Configuración | Valor por defecto en Colombia |
   |---|---|
   | Mensajes comerciales por contacto | máximo **1 al día** sumando todos los canales; un segundo mensaje el mismo día se aplaza |
   | Modo «Un canal por semana» | opcional, más estricto |
   | Tope semanal | configurable, por defecto 3 |

   **[validar]** el alcance exacto de la frecuencia para mensajes comerciales.

   **El cupo es del día en que el mensaje sale (0.84.0):** el día, la semana y el mes son los de la persona (su zona horaria). El cupo se aparta al preparar el mensaje y, si sale otro día —porque la noche cerró la ventana legal, por el tope de un dominio de correo nuevo o del número, porque el canal estaba caído o porque la campaña estaba en pausa y se reanudó—, justo antes de enviarlo pasa del día en que se preparó al día en que sale (`SendPolicy::onDeparture`, en una sola operación de Redis; la fecha queda en `messages.quota_at`). Si ese día la persona ya recibió otra promoción, el mensaje **espera** al siguiente día con cupo, con el motivo a la vista (`frequency_day`), y no se pierde. En la misma semana no se cuenta dos veces; si cambia de semana o de mes, se revisan y se mudan esos topes, también «Un canal por semana» y la preferencia de la persona. Si al final no llega, se devuelve el cupo del día en que salió. Vale igual para los avisos del navegador, con sus topes propios. Antes, lo preparado un día y enviado al siguiente seguía contando el primero, y al día siguiente la persona podía recibir dos promociones.

   **Llamadas de WhatsApp (0.36.0):** una llamada que hace el negocio para vender cuenta como un mensaje comercial: la misma ventana, los mismos festivos y el mismo cupo de frecuencia (`SendPolicy::call`, §5.1.2). Devolver la llamada de quien acaba de llamar no gasta el cupo, pero tampoco sale fuera de la ventana.

   **Las quejas y los chats en curso (0.47.0, `ChatGuard`, paso 5c del motor):** a quien se quejó en un chat en los últimos 7 días (la intención `complaint` del chat) no le sale ninguna promoción (`open_complaint`, no se aplaza); a quien está conversando —un chat abierto en el que escribió en las últimas 12 horas— la promoción se aplaza hasta 12 horas después de su último mensaje (`active_chat`). Las dos reglas vienen encendidas y se apagan en «Reglas de envío» (`frequency.skip_complaints` y `frequency.pause_active_chat`). Solo marketing: el servicio y las respuestas del chat no cambian.

   **Quien está reclamando (0.91.0, `CaseMark`, paso 4c del motor):** con un caso abierto por una queja, un reclamo, una devolución o una garantía no sale ninguna promoción hasta que se resuelva (`open_case`, no se aplaza), tampoco lo que ya esperaba en la fila, un aviso del navegador de promoción ni una llamada para vender. Lo de su pedido, su cita, un cobro pendiente y la novedad de su caso sigue. Viene encendida y se apaga en los ajustes de los casos (`cases.quiet`). Detalle en [`diseno/casos-pqr-ayuda.md`](diseno/casos-pqr-ayuda.md) §2.6.

   **Personas bloqueadas (0.80.0, `ChatBlock`):** a quien el equipo bloqueó en un chat no le sale nada por esa cuenta, tampoco un aviso transaccional (`contact_blocked`, no se aplaza); por otro canal, las reglas de siempre. Lo que escriba se guarda con la misma retención que los demás mensajes y pedir la baja se cumple igual.

   **Avisos del navegador (0.57.0, paso 0b del motor):** el canal `push` tiene su propio paso al principio: la suscripción activa como consentimiento, la misma ventana legal y los mismos festivos (también como utilidad) y topes propios por suscripción (1 al día y 3 a la semana) que no gastan ni miran el cupo de los demás canales. Detalle en §10.8.

   **A la vista (0.34.0, M10):** Configuración → Consentimiento → «Reglas de envío» muestra el horario legal de cada país con contactos, los próximos festivos, los límites y lo aplazado esta semana con su motivo. El negocio ajusta el tope semanal de 1 a 6 y «Un canal por semana»; uno al día es fijo, y el horario y los festivos no se cambian (docs/modulos.md M20).
4. **Solo canales autorizados** con consentimiento `granted` para `marketing`.
5. **Registro de Números Excluidos (RNE) de la CRC:** antes de cada envío comercial se cruza contra la lista importada en `suppressions` (reason `rne`). Como no tenemos confirmado un mecanismo de consulta masiva por API, la v1 importa el archivo que el cliente descarga **[validar el mecanismo vigente]**.
6. **Pruebas obligatorias:** suite `SendPolicyColombiaTest` con domingos, festivos, sábados a las 15:01, cambio de día y reintentos.

---

## 5. WhatsApp: políticas de Meta, precios y conexión no oficial

### 5.1 Conexión oficial (recomendada)
- **Cada cliente conecta su propio número** con Embedded Signup y asocia **su propio método de pago** en su cuenta de WhatsApp Business. Imagina Growth no revende mensajes. El código va como **proveedor de tecnología de Meta** (Tech Provider, lote 3): Embedded Signup v5, con coexistencia si el número sigue en la app de WhatsApp Business. Integrarse por un BSP (360dialog, Infobip) sigue siendo posible con la conexión manual. Pasos y revisiones en `docs/guia-apps-oauth.md`.
- **Coexistencia** (el número sigue en la app de WhatsApp Business del celular; lote 4; [guía de Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users)):
  - **Cobro:** lo que el negocio escribe desde la app sigue siendo gratis; solo lo que sale por la Cloud API se cobra con sus tarifas. Los mensajes de la app no abren ni alargan la ventana de 24 h y no cambian el precio de la Cloud API. La plataforma los muestra en la bandeja pero no los envía: no pasan por `SendPolicy` ni gastan cupos de frecuencia, y no cuentan en el uso del plan.
  - **Ventana de 24 h:** se abre solo cuando el cliente escribe después de conectar. A quien escribió justo antes de conectar solo se le puede responder con plantilla hasta que vuelva a escribir.
  - **La libreta y el historial no son consentimiento.** Los contactos que llegan de la app quedan sin consentimiento de marketing (con su origen registrado); haber chateado antes no autoriza promociones. Una baja que la persona escribió en la app («baja», «no me escriban») sí se respeta: se registra como revocación con la fecha de ese mensaje, sin responderle, y solo un consentimiento posterior la deja atrás.
  - **Plazos de Meta:** la copia de contactos e historial se pide una sola vez y dentro de las 24 h siguientes a conectar; el historial cubre hasta 180 días y el negocio puede negarse a compartirlo desde la app.
- **Tokens de los clientes:** el token del negocio que entrega Embedded Signup (y los de Login for Business, Google y TikTok) se guarda cifrado en `oauth_connections`, nunca vuelve a la SPA ni va a los logs, y al desconectar se revoca en el proveedor (WhatsApp: se quita la suscripción de la app a la WABA). Los dueños y administradores reciben un correo 7 días y 1 día antes de que venza un acceso y cuando vence, se invalida o Meta desconecta un número (lote 4), para reconectar antes de que se corten los envíos.
- **Opt-in:** Meta exige consentimiento antes de mensajes iniciados por la empresa. Se cumple con §3.
- **Categorías de plantilla:** `marketing`, `utility` y `authentication`. Meta revisa y puede reclasificar. **Prohibido** disfrazar marketing de utilidad para pagar menos: el editor lo advierte. Lo que sí permite Meta es responder sin plantilla mientras el chat está abierto: con «Con el chat abierto, como mensaje del chat» (0.94.0, `OpenChatMessage`, modulos.md M09) una automatización manda ese mismo texto como mensaje del chat en las 24 horas desde lo último que escribió la persona. Sigue siendo la promoción o el aviso que era: consentimiento, horario legal y frecuencia no cambian.
- **Precios:**
  - Desde el 1 de julio de 2025 Meta cobra por mensaje entregado, según la categoría y el país.
  - Desde el 1 de octubre de 2026 también cobra los mensajes de servicio y las plantillas de utilidad dentro de la ventana de 24 h. Hay 1.000 mensajes de servicio gratis al mes por número.
  - La tabla `wa_rates` se actualiza cada trimestre (Meta cambia las tarifas el 1 de enero, abril, julio y octubre). Sirve para estimar costos antes de cada campaña y el costo de cada mensaje enviado (que se muestra marcado como estimado; el cobro real es el de la factura de Meta).
  - Tabla vigente desde el 1 de octubre de 2026, en USD por mensaje (verificada el 20 nov 2026 en la tabla oficial «USD list rates» de https://developers.facebook.com/docs/whatsapp/pricing): Colombia, marketing 0,0125 y utilidad, autenticación y servicio 0,0008; México, marketing 0,0397 y el resto 0,0085; resto de América Latina (con Venezuela), marketing 0,074 y el resto 0,0113.
  - **Desde el 1 de enero de 2027** (tabla oficial «USD rates effective Jan. 1, 2027» de la misma página, leída el 24 dic 2026): en Colombia la utilidad, la autenticación y el servicio pasan de 0,0008 a **0,0020**; el marketing sigue en 0,0125 y en los demás mercados de la tabla no cambia nada. Viene cargada desde la 0.86.0 con su fecha: hasta ese día se estima con la de octubre. Siguen los 1.000 mensajes de servicio gratis al mes por número.
  - Dentro de la ventana gratuita que abre un anuncio de clic a WhatsApp los mensajes no se cobran. Desde la 0.45.0 el estimado la distingue: si el negocio responde en las primeras 24 h, lo que sale durante los 7 días siguientes ([Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing); 72 h hasta la 0.72.0) queda en 0 y marcado como gratis. Si Meta dice que lo cobró, manda lo que diga Meta.
  - **Seguimiento automático (0.73.0):** dentro de las 24 horas desde lo último que escribió la persona es respuesta a su consulta (servicio). Pasadas las 24 horas se trata como mensaje comercial en todos los canales, también en un WhatsApp no oficial: consentimiento registrado, horario legal, domingos y festivos, límite de frecuencia y baja (`SendPolicy::followUp`).
- **Límites de frecuencia de Meta por usuario** para marketing: si un mensaje no se entrega por ese motivo (código 131049), se registra con su código, no se reintenta y el próximo marketing por WhatsApp a esa persona espera 24 h **[verificar]** (0.45.0). Si en un día pasa con 5 personas o más, el dueño recibe un aviso. El servicio y la utilidad no se frenan.
- **Qué escrito da de baja (0.75.0, decisión del dueño):** solo una frase clara: «baja», «quiero darme de baja», «stop», «unsubscribe», «no quiero más mensajes», «no quiero recibir más correos» (0.96.0), «no me escriban», «no me envíen más», «cancelar suscripción» y sus variantes, solas o dentro de un mensaje corto («hola, quiero darme de baja»). Se registra y se confirma al instante, como siempre.
  - **Las dudosas no dan de baja:** «no más», «para», «parar», «cancelar», «eliminarme» o «borrarme» sueltas, y «no más, gracias». Las responde la IA o una persona. Si lo último que se le envió por ese canal fue una promoción, la IA le pregunta con naturalidad si quiere dejar de recibirlas y le dice que basta con escribir BAJA; al equipo le queda una nota interna en el chat (una cada 12 horas). Por SMS, donde no hay chat, sale un solo mensaje que dice cómo darse de baja.
  - **Una palabra suelta en otra frase no cuenta:** «talla baja», «baja velocidad», «cancelar mi cita».
  - **Si el chat lo atiende otro asistente conectado al número (0.87.0),** «BAJA» se cumple igual: la persona le habla al número del negocio. No sale la confirmación, porque Meta no deja escribir en un chat que tiene otra herramienta.
  - **La lectura con IA** sigue registrando la baja cuando la persona la pide con claridad en sus propias palabras (confianza de 0,8 o más), nunca con una dudosa suelta. **[validar con el abogado]**
- **La persona detiene el marketing desde WhatsApp** (código 131050, o «Detener» en el webhook `user_preferences`): se revoca el consentimiento de marketing de WhatsApp de ese contacto, como una baja, con la evidencia de Meta. Los mensajes transaccionales siguen. Si después toca «Reanudar», el permiso vuelve solo si lo había quitado ese «Detener»; una baja escrita («BAJA») o una revocación de otro origen no se deshacen así, y «Reanudar» nunca crea un permiso que no existía.
- **Marketing Messages API:** se usa para el marketing por su entrega optimizada y sus métricas. La Cloud API queda para servicio, utilidad y conversaciones.
- **Botones y listas (lote 4):** los horarios que ofrece el agente para agendar, mover o cancelar una cita son mensajes interactivos de **servicio**: solo salen dentro de la ventana de 24 h de una conversación que abrió la persona (SendPolicy), con los límites de Meta verificados (`WhatsAppInteractive`). La reactivación con IA es **marketing**: consentimiento del canal, ventana legal y frecuencia, y fuera de las 24 h solo con una plantilla de marketing aprobada con la personalización en sus variables. Los de una hora apartada (0.79.0: el enlace de pago, el recordatorio, la confirmación, que se venció o que elija otra hora) también son de servicio: van por el chat solo con la ventana abierta y, si no, por correo. Las acciones que inicia el equipo en el chat (0.79.0: agendar o pedir datos) también: solo empiezan y siguen si la persona escribió en las últimas 24 horas, en cualquier canal; terminan si pide la baja, y no pueden pedir documentos, tarjetas ni claves.
- **IA en WhatsApp:** desde el 15 de enero de 2026 Meta prohíbe los asistentes de IA de propósito general en la plataforma empresarial. Los agentes limitados a la operación del negocio (ventas, soporte, citas, pedidos) están permitidos. El agente de M11 debe quedarse **siempre dentro del alcance del negocio**, por diseño y por prompt.
- **Calidad del número:** se monitorea. Si baja a «media», se frenan las campañas de marketing de ese número y se avisa.
- **Restricciones de Meta (0.77.0, `RestrictWhatsAppAccount`):** los avisos `account_update` y «Comprobar conexión» guardan qué prohibió Meta (iniciar conversaciones, responder, llamar) y hasta cuándo. Se detiene solo eso: con las conversaciones iniciadas por la empresa restringidas esperan las campañas y las plantillas, y se sigue respondiendo dentro de las 24 horas. Se quita al vencer o cuando Meta avisa, y el dueño recibe un aviso al empezar y otro al terminar.

### 5.1.1 Messenger e Instagram Direct (Fase 5)
- **Solo conversaciones.** Meta no permite mensajes promocionales por Messenger ni por Instagram Direct desde la plataforma de mensajería: `SendPolicy` niega todo marketing en estos canales (`channel_no_marketing`) y no hay plantillas.
- **Ventana de 24 h** desde el último mensaje del cliente para responder **[verificar]** la política vigente de Meta.
- **Messenger, etiqueta `HUMAN_AGENT`:** entre 24 h y 7 días después del último mensaje, solo una persona del equipo puede responder un asunto del cliente. La IA y los envíos automáticos nunca la usan; la bandeja la pone sola cuando escribe una persona **[verificar]** que la app tenga aprobada la función de agente humano.
- **Instagram:** fuera de la ventana no sale nada hasta que el cliente vuelva a escribir (la bandeja muestra «Ventana cerrada»).
- Estos mensajes no tienen costo de Meta. Las frases claras de baja («baja», «STOP») se procesan igual que en WhatsApp.

### 5.1.2 Llamadas de WhatsApp (0.35.0: contestar; 0.36.0: devolver la llamada)
- Solo por la Cloud API oficial (`docs/diseno/llamadas-whatsapp.md`). Las llamadas que hace el cliente son gratis; las que hace el negocio las cobra Meta por minuto en la cuenta del negocio, como los mensajes.
- **Sin grabación ni transcripción:** el hub manda `recording` y `transcription` en `DISABLED` (y el buzón de voz apagado) y solo guarda los datos de la llamada (fecha, duración, dirección y quién atendió). La oferta SDP de Meta nunca va a la base de datos: va cifrada a la caché hasta 2 minutos. La política de privacidad guiada lo dice cuando el negocio recibe llamadas.
- **Ninguna IA contesta, habla ni escucha** una llamada.
- **Llamar a un cliente necesita su permiso** (0.36.0): el temporal de 7 días que da quien acaba de llamar, el que acepta con «¿Te podemos llamar?» (temporal o permanente) o el que da desde el perfil del negocio. El hub no llama sin permiso aunque Meta lo permita por la calidad del número en Colombia y México. Se guarda solo el tipo, el origen, cuándo vence y la racha de llamadas sin contestar (`call_permissions`), sin datos personales en claro. 4 llamadas seguidas sin contestar quitan el permiso; quien lo niega no recibe llamadas.
- **Pedir el permiso** respeta los topes de Meta (1 pedido cada 24 h y 2 cada 7 días por persona). Dentro de la ventana de 24 h va como mensaje interactivo de servicio; fuera de ella, con una plantilla aprobada que pasa por `SendPolicy` como cualquier plantilla (la de marketing pide el consentimiento de marketing, el horario legal y la frecuencia).
- **Una llamada para vender es comercial:** `SendPolicy::call` aplica la ventana legal del país del contacto (nunca domingos ni festivos en Colombia), la baja, el Registro de Números Excluidos, la relación del contacto y el límite de frecuencia de marketing (§4), igual que un mensaje. **Devolver la llamada** de quien llamó en los últimos 7 días es de servicio: no cuenta como marketing, pero también respeta el horario legal.
- **Costo:** las llamadas que hace el negocio las cobra Meta por minuto en su cuenta; la pantalla muestra un estimado antes de llamar, con la fuente de la tabla de tarifas **[verificar]**.
- **La IA nunca llama ni pide el permiso.** Solo una persona del equipo, desde la bandeja.

### 5.2 WhatsApp no oficial (Zender e Imagina Whats)
- Usa WhatsApp Web, que **no está autorizado** por los términos de WhatsApp para automatizar, así que el número puede ser **bloqueado**.
- En el producto queda limitado a conversaciones 1:1 y mensajes transaccionales de bajo volumen, con topes fijos por hora y por día (30 y 200, definidos por la plataforma en `config/igr-messaging.php`; el cliente no los puede subir), y **sin campañas ni flujos masivos de marketing** (el driver rechaza todo mensaje de marketing). Desde la 0.10.3, **las respuestas del chat** (la bandeja y el agente con IA) a un cliente que le escribió a ese número en las últimas 24 h **no cuentan** para esos topes (`SendCaps::exempt`): responderle a quien escribió es lo de menor riesgo de bloqueo, e Imagina Whats mantiene su propio ritmo; antes, un equipo que respondía más de 30 mensajes en una hora veía sus respuestas aplazadas hasta la hora siguiente. Lo automático (flujos, recordatorios, avisos) sigue contando.
- La activación exige que el `owner` acepte un aviso de riesgo (auditoría).
- Imagina Whats aplica además su propio calentamiento, ritmo humanizado y horas silenciosas, que no se apagan por API; el hub respeta su tope diario aplazando el envío, y una baja en Imagina Whats (`contact.unsubscribed`) revoca el marketing de WhatsApp en el hub. Como un mismo Imagina Whats puede atender a varios negocios, la baja solo se aplica a quien ya habló por esa conexión (o si ese Imagina Whats tiene un solo número) (0.75.0).
- No se implementan técnicas para evadir la detección de WhatsApp.
- La plataforma puede dejar de ofrecerlo (0.67.0): «Ofrecer WhatsApp no oficial» en Plataforma → Ajustes → Meta (`IGR_UNOFFICIAL_WHATSAPP`). Apagado, no se muestra ni se conecta ningún número nuevo por esta vía; los conectados siguen. Para ser proveedor de tecnología de Meta conviene tenerlo apagado.

---

## 6. México

- **Nueva Ley Federal de Protección de Datos Personales en Posesión de los Particulares**, vigente desde el 21 de marzo de 2025. La autoridad pasó del INAI a la Secretaría Anticorrupción y Buen Gobierno.
- En el software:
  - Aviso de privacidad (enlace obligatorio junto a cada captura).
  - Consentimiento por finalidad, con las finalidades secundarias de marketing separadas.
  - Derechos ARCO (§9).
- **REPEP (PROFECO):** se importa la lista para excluir números de la publicidad **[validar el alcance y el mecanismo de consulta]**.
- **Ventana horaria:** no tenemos identificada una ley equivalente a la colombiana para mensajes comerciales. Por defecto: lunes a sábado de 9:00 a 20:00 en la hora local del contacto, configurable **[validar]**. Festivos oficiales de México en el calendario.
- **Cobros automáticos** ([Ley Federal de Protección al Consumidor](https://www.diputados.gob.mx/LeyesBiblio/pdf/LFPC.pdf), art. 76 bis, fracciones VIII y IX, desde el 12 de diciembre de 2025): decir con claridad que el cobro es automático, cada cuánto, de cuánto y cuándo; pedir el consentimiento expreso; avisar **al menos cinco días naturales antes** de una renovación automática, y dejar cancelar de inmediato y sin penalización. En el software: la plataforma avisa siete días antes de cobrar un plan (0.87.0, modulos.md M21) y se cancela en «Plan y facturación». Las suscripciones que vende una tienda con WooCommerce Subscriptions son responsabilidad de la tienda **[validar con abogado el alcance]**; desde la 0.93.0 la biblioteca trae la automatización que avisa antes de renovar: con cinco días elegidos sale con cinco días naturales **o más** (lo que se cumple un domingo o de noche sale antes, en horario legal, nunca después), y en México la pantalla advierte si se eligen menos.

---

## 7. Venezuela y otros países

Venezuela no tiene una ley general de protección de datos personales equivalente. **Se aplica el mismo estándar que en Colombia** (consentimiento, baja y horarios razonables): es lo más simple y lo más seguro. Para otros países se usa ese estándar hasta tener una configuración específica.

- **Ventana horaria en Venezuela:** la de Colombia en la hora de Caracas (lunes a viernes de 7:00 a 19:00 y sábados de 8:00 a 15:00), nunca domingos ni feriados nacionales (`LegalWindow`, prueba `SendPolicyVenezuelaTest`). No hay una ley venezolana de horarios para mensajes comerciales: es nuestro estándar **[validar]**.
- **Feriados nacionales** (`Holidays::forYear('VE')`, sin traslados):
  - Artículo 184 de la Ley Orgánica del Trabajo, los Trabajadores y las Trabajadoras (G.O. Extraordinaria N.º 6.076 del 7 de mayo de 2012): 1 de enero, lunes y martes de Carnaval, Jueves y Viernes Santo, 1 de mayo y 24, 25 y 31 de diciembre.
  - Ley de Fiestas Nacionales (G.O. N.º 29.541 del 22 de junio de 1971), artículo 1: 19 de abril, 24 de junio, 5 de julio, 24 de julio y 12 de octubre.
  - Los que decreten el Gobierno Nacional, los estados o los municipios (hasta tres al año, literal d del mismo artículo) se cargan como excepción en Plataforma → Ajustes → Festivos (`holiday_overrides`; rige enseguida en todos los procesos). Los feriados solo bancarios del calendario de Sudeban (San José, Corpus Christi, Divina Pastora…) no cierran la ventana.
  - Fuentes consultadas en noviembre de 2026: el texto del artículo 184 en el [glosario de Acceso a la Justicia](https://accesoalajusticia.org/glossary/dias-festivos/), el artículo 1 de la Ley de Fiestas Nacionales (copia de Justia) y el calendario 2026 de Sudeban publicado por [Bloomberg Línea](https://www.bloomberglinea.com/latinoamerica/venezuela/este-es-el-calendario-bancario-para-venezuela-en-2026/) y [El Diario](https://eldiario.com/2025/12/02/dias-feriados-bancarios-2026-en-venezuela/), que coincide con el cálculo **[validar con la Gaceta Oficial]**.

---

## 8. Correo

- **Requisitos de Gmail y Yahoo para envíos masivos:** SPF, DKIM y DMARC alineados, `List-Unsubscribe` + `List-Unsubscribe-Post` (un clic), tasa de spam por debajo de 0,3% y bajas procesadas en menos de 2 días (el producto lo hace en menos de 1 minuto).
- Supresión automática por rebote duro y por queja.
- **Quitar a alguien de Supresión (0.81.0):** siempre se confirma, con lo que implica cada motivo. Una queja de spam no se quita nunca. Una baja o una solicitud de borrar los datos solo se quita si la persona volvió a dar su permiso de marketing en ese canal **después** de pedirla (`SuppressionController::destroy`).
- Pie de cada correo: identificación del remitente, dirección física o de contacto del negocio, motivo del mensaje y enlace de baja. Si la plantilla de un correo de marketing no trae el enlace de baja, el despachador agrega un pie mínimo con la baja y el centro de preferencias.

---

## 9. Derechos de los titulares (habeas data / ARCO)

- **Solicitudes:** formulario público por espacio de trabajo (`/legal/datos/{ws_…}`, desde la 0.78.0; responde lo mismo exista o no la persona) y registro manual (`data_requests`), con plazo visible (15 días hábiles en Colombia para consultas; los reclamos tienen sus propios plazos) **[validar los plazos por tipo y país]**.
  - **Que ninguna se venza (0.78.0):** la lista muestra quién la pidió, y el equipo recibe un aviso cuando llega y otro tres días antes del plazo (`igr:privacy:remind`). Antes de entregar o borrar, el negocio confirma que quien escribe es la persona: el formulario no lo comprueba.
- **Acceso o exportación:** un JSON con el perfil, los eventos, los pedidos espejo, los mensajes con su texto, los consentimientos y la fidelización, y desde la 0.78.0 un PDF en español que la persona puede leer (`ContactDataPdf`; se arma al descargarlo, no se guarda otra copia). Desde la 0.90.0 los dos dicen en qué hojas de Google del negocio está.
- **Supresión de punta a punta:**
  1. Marcar el contacto y bloquear envíos.
  2. Borrado físico en MariaDB (contacto, identidades, mensajes, consentimientos excepto la evidencia mínima de la revocación).
  3. Borrado en ClickHouse por `contact_id` y sus `anonymous_id`, en un trabajo que se repite hasta terminar (0.84.0, ver «Ningún borrado queda a medias»).
  4. Quitarlo de las audiencias de anuncios, con los hashes que se le enviaron (las audiencias los guardan cifrados para esto).
  5. Opcionalmente, anonimizarlo en WooCommerce con las herramientas de privacidad de WordPress: el connector registra *exporters* y *erasers*, así que el flujo nativo de WordPress también llega al hub.
  6. Registro en `audit_logs`.
  7. En cada sitio con el plugin 0.1.15 o más nuevo (0.45.0), el comando firmado `privacy.erase_local` borra del outbox los eventos que aún no salieron y la mencionan, y el nivel VIP que el hub le puso en su cuenta. Los pedidos y la cuenta de WooCommerce son del negocio y no se tocan (para eso está el paso 5).
- **Ningún borrado queda a medias (0.84.0):** lo de MariaDB se borra en la petición y, en la misma transacción, la solicitud pasa a `erasing` con lo que falta (los identificadores de la persona, cifrados en `data_requests.erase_pending`). El trabajo `EraseActivity` borra su actividad en ClickHouse, los avisos salientes de sus eventos y las copias que se le entregaron, con reintentos; solo entonces la solicitud queda `completed`, con lo que se borró. Si ClickHouse no responde en horas, `igr:privacy:finish` (cada hora) lo vuelve a intentar. Volver a tocar «Borrar» no la da por atendida. Antes, si ClickHouse fallaba, el siguiente intento no encontraba a la persona y la solicitud figuraba atendida «sin datos» con toda su actividad guardada.
  - **Los que quedaron así antes de la 0.84.0:** el mismo comando los termina solo, una vez por solicitud: las de borrar sin constancia de lo borrado, hechas desde el panel o con el correo o el teléfono ya bloqueado. Borra la actividad de los contactos que ya no están en la base y no hicieron nada después del último borrado; si aparecen más de diez personas por solicitud no toca nada y lo anota (`igr.privacy.leftovers_unclear`). `--dry-run` dice cuántas son.
- **Notas de voz, fotos y PDF (0.16.0):** la exportación incluye `media_understood` (la transcripción de sus notas de voz
  y lo que la IA vio en sus fotos y PDF, con la fecha del mensaje); la supresión los borra con sus mensajes y archivos,
  junto con las notas de sus chats (también la del comprobante y las instrucciones para la IA), la historia de esos
  chats y los avisos al equipo sobre ellos.
- **Citas que se pagan antes (0.79.0):** la exportación y su PDF incluyen las horas que apartó (`held_times`), lo que
  respondió por el chat (`chat_questions`) y sus enlaces personales (`personal_booking_links`, sin el enlace); la supresión
  los borra. Si había un pago sin hora o por devolver, el equipo recibe un aviso para devolverlo: la plata sigue siendo de
  la persona.
- **Lo que el agente anotó en una hoja del negocio (0.90.0):** la hoja es del negocio, pero los datos son de la persona. La
  exportación dice qué filas son suyas (`sheet_rows`: la hoja, la pestaña, el código y la fecha; lo que dicen está en
  `ai_agent_actions`). La supresión **vacía esas filas en Google**: las encuentra por su código, borra solo las celdas que
  escribió la app y deja quieto lo que el equipo escribió al lado. Pasa en el mismo trabajo que ClickHouse, así que si Google
  no contesta se repite hasta terminar. Si la hoja ya no se puede abrir o cambió tanto que no se sabe dónde están los datos,
  repetir no serviría: el equipo recibe un aviso con los códigos de las filas que debe borrar (`privacy.sheet_rows`, sin decir
  de quién eran) y la solicitud lo deja escrito (`sheet_rows_by_hand`). Vale también para la hoja que una acción usaba antes
  y para una acción borrada.
- **Comprobar quién es en el chat de la web (0.90.0):** la exportación dice cuándo se le pidió, por dónde y cuándo lo comprobó (`identity_checks`), sin el código y sin decir si otro correo que haya escrito es de un cliente. La supresión borra sus
  comprobaciones y las de sus chats, con el correo o el número guardado para «Mandar otro», y el navegador donde lo comprobó ya no abre ese chat.
- **Casos y reclamos (0.91.0):** la exportación y su PDF incluyen los suyos: lo que contó, lo que se le escribió, la respuesta y el nombre de sus
  archivos, sin las notas del equipo. Al borrarla, de cada caso quedan el número, el tipo y las fechas, que es lo que el negocio necesita para
  mostrar que contestó; se van a quién era, los textos, los archivos y con qué chat, pedido o cita iba. El que seguía abierto se anula y su enlace
  deja de abrir.
- **Cotizaciones (0.92.0):** la exportación y su PDF incluyen las que se le mandaron (renglones, valores, condiciones, cuándo las abrió, qué contestó y si la firmó, sin la
  imagen de la firma). Al borrarla, de cada una quedan el número, las fechas y los totales, para que las cuentas del negocio no cambien; se van a quién era, los textos, el nombre
  con el que aceptó, su firma, su huella y la copia de lo que vio. La que seguía abierta se retira y su enlace de pago se cierra. Lo que hubiera firmado sin escribir el código
  se borra solo en una hora y ya no sirve.
- **Aceptar una cotización (0.92.0)** es una aceptación electrónica sencilla: queda qué aceptó, con su huella, la fecha, la hora, su nombre, su firma y, si el negocio lo pide, por dónde
  comprobó un código. Ningún texto la llama «certificada» ni promete validez legal (Decreto 2364 de 2012). El código llega al dato que el negocio ya tenía, nunca a uno que se escriba en la página.
- **Lo que se guarda de una venta (0.92.0):** la exportación incluye en cada solicitud lo que la IA leyó de lo que escribió, con su frase (en qué quedó, por qué no compró), cómo
  salió cada llamada y el nombre de los archivos que se guardaron en ella, sin las notas del equipo. La supresión borra los archivos del disco y todo lo demás con el lead.
- **Un embudo traído de otro programa (0.92.0):** las personas llegan **sin permiso** para promociones en ningún canal, aunque el archivo diga que lo dieron: sin la evidencia no
  sirve (§3.1), y se les puede escribir solo lo que ya permite la política. La exportación dice de qué programa vino cada venta y cuándo llegó. Al borrar a una persona se va su fila de la
  importación y su línea del archivo por corregir; queda la huella de la venta, que no dice de quién era, para que volver a subir el mismo archivo no la traiga otra vez.
- **Después de borrar (0.78.0):** su correo y su teléfono quedan bloqueados **solo para promociones** (`suppressions.reason = erased`, sin guardar el dato): si vuelve a comprar, le llegan los avisos de su pedido. También se quitan sus citas futuras de Google Calendar y las copias de sus datos que se le habían entregado. Si la tienda edita uno de sus pedidos o reseñas de antes, el hub lo pone al día sin volver a crear a la persona ni traer su nombre.
- **Datos de la cita en el calendario (0.80.0):** el evento en Google Calendar u Outlook lleva el nombre, el teléfono y el correo del cliente, para que quien atiende sepa con quién se reúne, y lo invita (solo si dejó su correo al agendar). El calendario es la cuenta que el negocio conectó; los invitados no se ven entre sí. El negocio elige en Agenda → Personas y horarios: con el cliente invitado, con sus datos sin invitarlo o solo el servicio. Al borrar a la persona se quitan los eventos de todas sus citas, también las pasadas; la copia que quedó en el calendario del propio cliente es suya.
- **Los correos que reenvía un negocio (0.96.0):** la exportación incluye los suyos que no abrieron un chat y si el equipo dijo que los de su dirección son o no un chat. Al borrarla se van todos, con el correo
  entero si seguía guardado. De quien no tiene ficha no hay nada más que lo que esté en «Otros correos», que se borra solo a los 30 días. El original sigue en el buzón del negocio: borrarlo de ahí le toca a él.
- **Revocación:** inmediata en todo el sistema (< 1 min).

---

## 10. Seguridad y retención

- **Cifrado:** TLS 1.2+ en todo. Correo, teléfono y nombres cifrados en reposo (Laravel encrypted casts con una clave por entorno) con índice ciego HMAC por espacio de trabajo. Lo que la persona respondió en un formulario va cifrado (0.75.0), no llega a la analítica ni a los registros, y el negocio elige por formulario qué no se guarda; contraseñas, tarjetas y documentos de identidad no se guardan nunca. Secretos de terceros cifrados. Copias de seguridad cifradas.
- **Accesos:** 2FA obligatoria para los administradores, roles mínimos, sesiones revocables, acceso de soporte de la agencia auditado y datos enmascarados según el rol.
- **Conexión de sitios:** HMAC con marca de tiempo (±300 s) y nonce contra repetición, rotación de secretos, IPs del hub publicadas para listas blancas.
- **Los formularios del sitio no revelan quién es cliente (0.78.0):** cualquiera puede escribir el correo o el WhatsApp de otra persona, así que la respuesta es la misma haya comprado o no; las compras de alguien solo se usan o se mencionan si su navegador ya estaba unido a esa persona o si escribe por WhatsApp.
- **El chat de la web no da los datos de otra persona (0.90.0, apagado de fábrica):** con «Comprobar quién es», ver o cambiar un pedido, una cita o un cobro pide un código que llega al correo o al WhatsApp de esa persona; ni el número del pedido, ni el correo, ni una cuenta
  en la tienda bastan. El chat contesta lo mismo si ese dato es de un cliente o de nadie. El código nunca se guarda: solo su huella, y en los mensajes queda tapado.
- **Retención por defecto (configurable):**

| Dato | Retención |
|---|---|
| Vistas de página crudas | 25 meses |
| Mensajes | 24 meses (después, archivo agregado: `message_archive_daily`, sin datos personales; `igr:retention:purge`, `IGR_RETENTION_MESSAGES_DAYS`) |
| Filas para corregir de una importación (0.78.0, cifradas) | 7 días |
| El archivo de un embudo traído de otro programa, lo que se leyó de él y lo que sirve para deshacerlo (0.92.0, cifrado) | 7 días desde que termina, se deshace o se deja sin terminar; quedan las cuentas y la huella de cada venta |
| Enlaces personales para agendar (0.79.0: solo su huella) | 90 días después de vencer |
| Lo que la persona respondió en una acción del chat (0.79.0, cifrado) | 90 días después de terminar; queda que la acción pasó, sin las respuestas |
| Lo que la IA le preguntó al equipo desde un chat y lo que contestaron (0.87.0, cifrado) | 180 días, como los demás textos del agente |
| Los pedidos de los que la IA quedó de avisarle a una persona (0.87.0: el número y cómo estaba, sin nada escrito por ella) | 180 días |
| Lo que se dijo sobre la nota de un chat: el comentario, la respuesta y por qué pidió revisarla (0.88.0, cifrado) | 180 días |
| Lo que el equipo escribió y todavía podía deshacer (0.88.0, cifrado) | 1 día después de salir o deshacerse; 7 días si no pudo salir, con su archivo |
| Comprobar quién es en el chat de la web (0.90.0: el código en huella y el correo o el número tapado) | 31 días las que nadie terminó; las comprobadas, 24 meses, como los mensajes de ese chat |
| Llamadas de WhatsApp (solo los datos, sin audio) | 24 meses, como los mensajes |
| Las respuestas rápidas que se mandaron a varios chats (0.88.0: qué chats, si salió y por qué no; sin nada escrito por los clientes) | 30 días |
| Los archivos que alguien guardó en una venta (0.92.0: la foto del sitio, el plano, el comprobante) | No se vencen con los mensajes: alguien decidió guardarlos. Se van con la persona, con la venta que se saca del embudo o cuando alguien los borra |
| Qué ideas de «Si el cliente dice…» dijo cada mensaje (0.93.0: cuáles y en qué parte del mensaje, sin copiar el texto) | 90 días |
| Los problemas por los que escribieron varias personas y qué chats fueron (0.93.0: sin mensajes) | 180 días |
| Los avisos del momento del agente (0.93.0: los escribe el equipo) | 90 días después de vencer |
| Los correos que no abrieron un chat, en «Otros correos» (0.96.0, cifrados) | 30 días; los que sí, lo mismo que los mensajes |
| El código o el enlace con el que Gmail confirma un reenvío (0.96.0, cifrado) | Hasta que se usa, y nunca más de 7 días; ese correo se borra apenas se lee |
| Un correo en Amazon mientras la app lo recoge (0.96.0) | Segundos; si algo falla, 7 días |
| Un aviso del banco que nadie enseñó o que no se pudo comprobar (0.96.0) | 30 días |
| Un pago que avisó el banco y no es de nadie, o no era de una venta (0.96.0, el nombre cifrado) | Un año |
| Un pago confirmado (0.96.0) | El valor y de qué era, como los demás cobros; el nombre de quien pagó y la referencia, lo mismo que los mensajes; el correo del que salió, 30 días |
| Lo que dice un caso cerrado (0.91.0: textos, historia y archivos) | Lo mismo que los mensajes desde que se cerró, y nunca menos de un año; el número, el tipo y las fechas quedan |
| Lo que buscaron en la página de ayuda y si cada respuesta sirvió (0.91.0: sumado por día y sin nada de la persona; el texto, cifrado y sin correos ni teléfonos) | 180 días |
| El correo o el WhatsApp de quien aprueba una campaña sin tener cuenta (0.94.0, cifrado) | 90 días después de que vence el enlace; su nombre queda con la prueba |
| La prueba de cada aprobación: quién, cuándo, desde qué aparato y qué vio (0.94.0) | 24 meses, como los mensajes de esa campaña |
| Pasos de flujos | 6 meses |
| Cómo estaba una pieza antes de que la agencia le llevara una mejora (0.94.0, cifrado, para deshacerla) | 7 días; si sigue por publicar, hasta que se publique o se descarte |
| Qué filas anotó el agente en las hojas del negocio (el código y de quién es, sin lo que dicen; 0.90.0) | 24 meses, como los mensajes: con eso se vacían si la persona pide borrar sus datos (§9) |
| Evidencia de consentimiento | mientras exista la relación + el periodo que defina el abogado **[validar]** |
| Datos de un espacio de trabajo cancelado | exportación disponible 30 días y borrado completo a los 60, con sus archivos (chats, ventas, reseñas, páginas, ventanas y agenda) («Cerrar este negocio», 0.34.0: `igr:workspaces:purge-closed` cada noche) |

- **Incidentes:** procedimiento documentado de notificación al cliente (Responsable) para que notifique a la autoridad en los plazos de ley **[validar los plazos]**.

### 10.1 Notas de voz, fotos y PDF (0.16.0)

- **Para qué:** que el agente y el equipo entiendan lo que el cliente mandó como audio, foto o documento, igual que si
  lo hubiera escrito. No se usa para otra cosa (ni para entrenar modelos ni para perfilar).
- **Transcripción:** de fábrica apagada. En el propio servidor (servicio de ML, faster-whisper): el audio no sale del
  hub ni se guarda en el disco del servicio de ML. Por API: el audio va al servicio que configuró el administrador de
  la plataforma (un subencargado más, §1), por HTTPS y solo a direcciones públicas (`SafeHttp`).
- **Fotos y PDF:** van a Anthropic con la descripción pedida sin nombres, correos, teléfonos ni números de cuenta; la
  descripción pasa además por `PiiScrubber`. De un comprobante solo se guarda lo visible (monto, moneda, referencia,
  fecha y banco) y nunca se dice que el pago es válido.
- **Dónde queda y cuánto:** la transcripción y lo visto van dentro del mensaje (cifrado) y siguen su retención (24 meses
  y después el archivo agregado sin datos personales); el archivo original, en el disco privado con la misma retención.
- **Topes:** duración y peso por archivo y un cupo diario por espacio de trabajo (Plataforma → Ajustes → IA).

### 10.2 Acciones propias del agente (0.22.0)

- **Hacia dónde van los datos:** las acciones llaman a los sistemas **del propio negocio** (Responsable), que él configura;
  no son un subencargado nuestro. Solo por HTTPS a direcciones públicas (`SafeHttp`, revisada en cada llamada) y con
  los datos que el dueño puso en la llamada; el estudio le dice en palabras qué datos del cliente salen.
- **Secretos:** la clave o el token de cada acción se guarda cifrado y nunca vuelve a la API, a la auditoría ni a los
  logs (solo si hay uno y sus últimos 4).
- **Lo que se guarda:** la entrada y la salida de cada ejecución van cifradas (la salida recortada a 4 KB) y se borran a
  los 180 días (`igr:retention:purge`); entran en la exportación y el borrado de los datos de un contacto (§9). Los logs
  no llevan la URL con valores, el cuerpo ni la respuesta.
- **Cambios con confirmación:** una acción que cambia algo en el sistema del negocio nunca se ejecuta sin que el cliente
  la confirme en el chat; la confirmación queda registrada con el mensaje que la dio. Desde la 0.90.0 el dueño puede dejar
  una en «La usa sola», eligiéndolo él y con el aviso de que nadie la revisa antes (`docs/diseno/conexiones-abiertas.md` §5).
- **Otras apps con su enlace (0.90.0, `docs/diseno/conexiones-abiertas.md` §4):** la cuenta en Zapier, Make, n8n, Notion u otra app es del
  propio negocio (Responsable), que la conecta y prende una por una las cosas que el agente puede hacer con ella; no son un subencargado
  nuestro. A cada app solo le llegan los datos que pide la que se usó, y antes de prenderla se ven cuáles son y de dónde sale cada
  uno. El enlace, la clave y el permiso de la cuenta van cifrados y no vuelven a la API, a la auditoría ni a los registros. Al desconectarla se
  borran, y si se entró con la cuenta se le avisa a la app para que ese permiso deje de servir. Lo que se guarda de cada uso sigue lo de arriba:
  cifrado, 180 días, y dentro de la exportación y el borrado de la persona.
- **Hojas de Google (0.90.0):** la cuenta y la hoja son del negocio, que las conecta. Al buscar, la IA y el chat reciben solo
  las columnas que el dueño marcó «Puede decirla»; las demás no salen del código: ni a la IA, ni al historial, ni a los
  registros. Al anotar va lo que el dueño eligió, y la pantalla le recuerda que la hoja tendrá datos de sus clientes. La copia
  que se guarda para contestar rápido va cifrada, dura una hora y se borra al desconectar la cuenta.

### 10.3 Cobros con Mercado Pago y Wompi (0.51.0)

- **De quién es la cuenta:** el enlace se crea en la cuenta de Mercado Pago o de Wompi **del propio negocio**
  (Responsable); no son un subencargado nuestro. La persona paga directamente en la pasarela y sus datos de pago (tarjeta,
  banco, documento) nunca pasan por el hub.
- **Lo que sale del hub:** el concepto que escribe el equipo, el valor, la moneda, el vencimiento, el ID del enlace
  (`pyl_…`) y la dirección de avisos. Ningún nombre, teléfono ni correo de la persona.
- **Lo que se guarda:** el estado, el monto pagado, el medio (PSE, Nequi, tarjeta…) y el ID del pago; nada del pagador.
  Las llaves van cifradas y nunca vuelven a la API, a la auditoría ni a los logs. Un pago solo cuenta después de
  consultarlo otra vez con la llave del negocio. Exportar, borrar y fusionar los incluyen (§9).

### 10.4 Formularios de WhatsApp (0.52.0)

- **Dónde viven:** el formulario se publica en la cuenta de WhatsApp Business **del propio negocio** (WhatsApp Flows) y
  la persona lo llena dentro de WhatsApp. Meta entrega las respuestas al hub por el webhook firmado de siempre; no hay
  servidor nuestro que reciba datos fuera de ese webhook.
- **Lo que sale del hub:** las preguntas del cotizador o del juego de calificación, el nombre del servicio y los horarios
  libres. Ningún dato de la persona va en el formulario.
- **Lo que se guarda:** las respuestas, en el mensaje entrante cifrado como todos los mensajes; el envío guarda solo los
  IDs y el desenlace, y los horarios que se mostraron van cifrados. Nunca van a los logs. Una respuesta solo se aplica si
  trae el código del envío de esa persona en ese negocio.
- **Finalidad:** agendar, cotizar o calificar lo que la persona pidió en el chat; es un mensaje de servicio dentro de la
  ventana de 24 h, no marketing. Exportar, borrar y fusionar los incluyen (§9).

---

### 10.5 Urgencia y popularidad en la tienda (0.55.0)

La publicidad engañosa está prohibida: en Colombia, el Estatuto del Consumidor (Ley 1480 de 2011, arts. 29 y 30), que vigila la SIC; en México, la Ley Federal de Protección al Consumidor (art. 32), que vigila la PROFECO **[validar con abogado el alcance de cada país]**. Los widgets de conversión (modulos.md M12) están hechos para que la tienda no pueda decir algo falso con ellos:
- **Cuenta regresiva:** cuenta solo hasta la fecha de fin del widget, que es obligatoria para activarla; en esa fecha el widget deja de salir. No hay cuentas que se reinician por visitante ni «solo por hoy» sin fin.
- **Popularidad:** cifras reales y agregadas del catálogo (unidades vendidas en pedidos pagados en 7 o 30 días, o vistas de la ficha en 30 días), desde 3 y desde el mínimo que elija la tienda. El texto dice «se vendieron» o «visitas», nunca «personas viendo ahora» ni «X personas compraron», y no nombra a ningún comprador.
- **Envío gratis y «sale hoy»:** el monto, los días de despacho y la hora de corte los escribe la tienda y el hub no los verifica: el editor le recuerda que deben ser los que de verdad ofrece. Los festivos del país del negocio no cuentan como días de despacho.
- **Ciudad de la visita:** se lee de la cabecera de Cloudflare solo para decidir si un widget sale; no se guarda ni se une al perfil (§3.3).

### 10.6 Códigos únicos de afiliados y compras en el local (0.56.0)

- **Código único por visita (M14):** el navegador manda su `anonymous_id`, que solo existe con el consentimiento que ya exige el tracker (§3.3). El hub lo guarda como HMAC (`coupons_issued.visitor_hash`), nunca en claro, y solo para devolverle el mismo código. El tope por IP usa un hash de la IP en la clave del límite y nunca la guarda completa. La respuesta solo trae el nombre de pila del afiliado y no trae datos de quien compra. El afiliado y su panel ven conteos, nunca la lista de códigos.
- **Compra en el local (M13):** quien atiende la bandeja escribe el valor y una nota opcional. La nota (hasta 300 caracteres) pasa por `Pii::scrub` antes de guardarse en el registro de actividad, así que un correo o un teléfono escrito ahí no queda en claro. No es un pedido: no va a las conversiones de anuncios ni a la atribución. La suma y su anulación aparecen en la exportación de puntos de la persona como cualquier movimiento del libro (§9).

### 10.7 Reseñas en Google Shopping y preguntas de la ficha (0.56.0)

- **Feed para Google (modulos.md M15):** es público para quien tenga el enlace (Merchant Center lo descarga sin sesión), así que solo lleva lo que la tienda ya publica: reseñas publicadas de productos publicados, el autor como sale en la ficha («Ana R.», o «Cliente» si es anónima), la fecha, las estrellas, el título y el texto **sin correos ni teléfonos** (el mismo limpiador de la IA), las fotos públicas y los datos del producto. Nunca van el correo, el teléfono, el ID del contacto ni el del pedido, ni los videos. El enlace lleva un token aleatorio por espacio de trabajo: está apagado de fábrica, se puede cambiar (el anterior deja de funcionar) o apagar (404), no se indexa (`X-Robots-Tag: noindex`) y se cachea una hora. Una reseña rechazada sale del feed en la siguiente descarga, y la de un contacto borrado sigue sin nombre («Cliente»), como en la tienda.
- **Reseñas con incentivo:** si la reseña ganó puntos se marca `is_incentivized_review` en el feed, como pide Google; la reseña se pide a todos por igual (§4.1, sin *review gating*).
- **Preguntas de la ficha:** se guarda solo el texto que la persona aprobó, pensado para publicarse (el diálogo lo recuerda y «Pulir con IA» quita nombres, teléfonos, correos, direcciones, números de pedido y precios). La pregunta recuerda de qué chat y mensaje salió solo para el equipo; borrar el contacto deja la pregunta, que no tiene datos personales, y quita ese vínculo (§9).
- **Respuesta con IA a una reseña:** la IA recibe la reseña sin correos ni teléfonos y solo el nombre de pila del autor; nunca promete reembolsos, descuentos ni regalos, y la persona revisa el texto antes de publicarlo.

### 10.8 Avisos del navegador (0.57.0)

Los avisos del navegador (push web, modulos.md M07) son un canal de **marketing** propio (`push`), apagado de fábrica en cada espacio de trabajo y solo para tiendas WooCommerce con el plugin 0.1.20 o más nuevo:
- **Permiso en contexto:** el navegador nunca pide el permiso al cargar la página. Solo después de que la persona toca algo que dice para qué es («Sí, avísame» en la tarjeta del carrito, «Avísame en este navegador» en el formulario de stock o precio). La tarjeta del carrito necesita el `anonymous_id` (consentimiento de analítica, §3.3); «Ahora no» la esconde 30 días.
- **El permiso es el consentimiento:** el texto que vio, la página donde aceptó (sin la consulta ni el ancla) y la fecha quedan en la suscripción. Si el navegador ya es de un contacto, se registra el consentimiento `push` de marketing (`push:cart`, `push:watch` o `push:prompt`) con esa prueba; si no, se registra cuando ese navegador se liga a alguien, con la fecha en que aceptó. Una renovación del navegador (`old_endpoint`) no es un permiso nuevo.
- **Marketing con horario legal y topes propios:** `SendPolicy` (paso 0b, §4.2) exige la suscripción activa y, con contacto, que no haya revocado `push` después de aceptar y que sea un cliente; aplica la ventana legal y los festivos del país del contacto o, sin contacto, del negocio (aunque el aviso venga como utilidad), y topes **por suscripción** de 1 aviso al día y 3 a la semana (Chrome quita el permiso a los sitios que avisan demasiado). Lo que cae fuera se aplaza, no se descarta. No gasta el cupo de marketing de WhatsApp, correo o SMS. No hay campañas masivas por push.
- **Qué va en el aviso:** se ve en la pantalla bloqueada, así que solo lleva el título y el texto del negocio (Liquid con el carrito, el producto, la tienda y, de la persona, solo el nombre de pila), la imagen del producto, el logo y el enlace rastreado. Nunca correo, teléfono, dirección ni montos de la persona. La carga va cifrada de punta a punta (RFC 8291) con las llaves VAPID propias de cada sitio.
- **Baja en un toque:** cada aviso trae «No más avisos» (`/p/{clave}/push/off` con un token firmado del sitio). La baja revoca solo el consentimiento `push` y solo si a la persona no le queda otra suscripción activa; los demás canales no se tocan. Quitar el permiso en el navegador vence la suscripción (404/410) sin registrar una baja.
- **Qué se guarda:** el endpoint y las llaves del navegador **cifrados** (y un HMAC del endpoint para encontrarlo), la familia del navegador y del sistema (el user agent no se guarda), el `anonymous_id` del tracker y, si lo hay, el contacto. El hub solo llama a los servicios de push de los navegadores (FCM, Mozilla, Windows, Apple; solo https), nunca a otro host. Exportar la incluye sin el endpoint ni las llaves, borrar a la persona borra las suyas y las de sus navegadores con sus «avísame», fusionar las pasa al contacto que queda (§9), y las vencidas o dadas de baja se borran a los 30 días (`igr:retention:purge`).
- **iPhone queda para después:** en iOS el push solo funciona con el sitio instalado en la pantalla de inicio; la tarjeta no sale ahí.

### 10.9 Avisos del celular al equipo (0.77.0)

Los avisos que recibe el equipo en la app instalada (docs/avisos.md §2) muestran quién escribió y el comienzo del mensaje:

- **Cifrado de extremo a extremo:** el contenido se cifra en el hub con las llaves de cada navegador (Web Push, RFC 8291) y se descifra en el celular. Google, Apple y Mozilla lo entregan sin poder leerlo; ven la hora, el tamaño (igual en todos) y a qué navegador va.
- **Solo a quien puede ver ese chat**, con las mismas reglas de la bandeja, y a quien sigue en el equipo. El teléfono completo solo lo ven dueños y administradores. Una nota interna solo sale en el aviso de la persona a la que nombra con «@» (0.88.0); las demás, nunca.
- **Qué se guarda:** ni el nombre ni el texto quedan en los registros (logs). El aviso de un mensaje nuevo no se guarda; los demás quedan cifrados en la campana, sin lo último que escribió el cliente, y se borran al borrar los datos de la persona.
- **En la pantalla bloqueada:** cada persona puede apagar «Mostrar el mensaje en el aviso»; el sistema del celular también permite ocultar el contenido con la pantalla bloqueada. Si el negocio trata datos sensibles (salud, por ejemplo), conviene pedirle al equipo que lo apague.

### 10.10 Estados del equipo (0.88.0)

El estado de cada persona que atiende (Disponible, En pausa, Almuerzo, En reunión, No disponible, Ausente) sirve para no mandarle clientes a quien no está. **No es un control de horario:**

- **No se guarda cuánto dura cada pausa.** El estado es una sola fila que se reemplaza; el anterior no queda en ninguna parte, ni en la actividad del negocio. Lo único que se mide es lo de siempre, las horas con la app abierta y «Disponible» (se borran a los 400 días), sin decir por qué dejó de estarlo.
- **No hay informes ni tablas de posiciones** de pausas, almuerzos o ausencias, y la pantalla no muestra desde cuándo está en pausa alguien, solo a qué hora dijo que volvía.
- **Lo ve el equipo que atiende** (al asignar un chat) y quien ve todos los chats (en «Ahora»). Un motivo que revele salud u otro dato sensible no se pide: «En pausa» basta, y no hay un campo para escribirlo.
- **Si alguien se lo cambia a otra persona**, a ella se le avisa quién fue y eso sí queda en la actividad del negocio, porque es una decisión sobre otra persona.
- Se borra cuando la persona sale del equipo.

### 10.11 Nombrar a un compañero en un chat (0.88.0)

Quien solo ve sus chats puede ver uno ajeno si alguien que lo puede abrir lo nombra en una nota. Es acceso a datos de un cliente y va medido:

- **Solo ese chat y por 30 días.** Para leerlo, dejar notas y responder; al lado ve el nombre, el teléfono, la ciudad, los últimos pedidos y el carrito, no el perfil. No le abre otros chats de esa persona ni la búsqueda de contactos.
- **Queda a la vista quién lo abrió a quién:** la nota dice quién nombró y a quién, y se conserva con el chat. A quien nombraron se le dice hasta cuándo puede abrirlo.
- **Se acaba al instante** si la persona sale del equipo o deja de atender, y no vuelve si regresa.
- Las notas internas y los nombres no se le entregan a la persona al exportar sus datos (son del trabajo del equipo) y se borran con ellos.

### 10.12 Borrar un archivo que mandó el cliente (0.88.0)

La gente manda por el chat lo que no se le pidió: su cédula, una tarjeta, una foto privada. No pedimos números de documento (CLAUDE.md §3.9) y guardar esa foto no le sirve al negocio, así que quien atiende la puede borrar en el momento, sin esperar a que la persona lo pida ni a que pase la retención.

- **Se borra** el archivo del disco (es la única copia: no hay miniaturas), su transcripción, lo que «La IA ve» y lo leído de un comprobante, y lo que la IA copió de ahí: la memoria del cliente, los campos y la ficha de posible cliente que llenó sola, sus turnos, correcciones y pruebas, el resumen, las notas y los avisos automáticos. Donde el resto del texto sirve, solo se tacha con `•••` lo que venía del archivo.
- **No se borra**, porque ya no es una copia del archivo: lo que ya se le mandó al cliente, las notas que escribió una persona del equipo y lo que el negocio guardó a propósito (un pedido, una cita, un formulario).
- **Hasta dónde llega:** en el celular del cliente y en WhatsApp, Messenger o Instagram sigue; la ventana lo dice. En las copias de seguridad queda hasta que esas copias se borran, en los días que diga la plataforma. Lo que ya se le entregó a otro sistema del negocio con un webhook no llevaba el archivo ni lo leído.
- **La constancia:** en el chat, qué era, por qué y quién lo borró; en Actividad, lo mismo con la fecha. Nunca el contenido, y la nota de «Otro motivo» (cifrada) solo se ve en el chat.
- **Un pago por revisar:** su comprobante no se borra hasta confirmar o cancelar ese pago, para no quedarse sin la prueba.
- **No reemplaza una solicitud del titular:** si la persona pide borrar todos sus datos, va por §9.

### 10.13 Buscar en un chat (0.88.0)

Los mensajes están cifrados, así que para buscar en un chat el hub lo lee, compara y olvida: **no hay un índice con lo que dijo la gente**. Lo que se busca puede ser un nombre, un teléfono o una cédula, y por eso viaja en el cuerpo de la petición (no en la dirección, que queda en los registros del servidor), no se
guarda en ninguna parte y la respuesta trae solo cuáles mensajes son. Solo busca en un chat quien puede verlo, y no hay una búsqueda de texto en todos los chats a la vez.

### 10.14 Calidad por persona (0.88.0)

La nota de un chat habla de cómo atendió alguien del equipo: es un dato personal de esa persona, puesto por una IA que se puede equivocar. Sirve para ayudarle, no para vigilarla ni para compararla:

- **Ninguna decisión sale sola de una nota.** No hay puestos, medallas ni avisos por nota baja. El promedio se muestra desde 5 chats, con lo que le sale bien al lado de en qué ayudarle, y la pantalla dice que la IA se puede equivocar.
- **Quién la ve:** quien administra la bandeja. Los compañeros no la ven en ninguna parte (antes de la 0.88.0, cualquiera que abría el chat veía la nota). La persona ve la suya si el dueño lo prende; el comentario que le dejan lo ve siempre.
- **Puede contestar y pedir que la revisen.** La decisión la toma una persona, queda con su nombre y a quien la pidió se le avisa.
- **La frase no lleva datos del cliente:** el mensaje que explica la nota sale sin su nombre, correos ni teléfonos, y solo a quien puede abrir ese chat.
- **Conviene avisarle al equipo** que sus chats de trabajo se califican con IA, como se le avisa que las conversaciones quedan guardadas. **[validar con el abogado]** el aviso y si en el país del negocio hace falta que lo firmen.
- El comentario, la respuesta y el motivo de una revisión van cifrados y se borran a los 180 días. Si el cliente pide sus datos, la copia dice que hay una nota interna sin mostrarla.

### 10.15 Guardar en una hoja de Google (0.90.0)

La hoja es del negocio y vive en la cuenta de Google que conectó. La app escribe en ella porque el negocio lo pidió, con el permiso más pequeño que da Google (`drive.file`): solo ve las hojas que crea o que se eligen.

- **Quién la enciende:** solo dueño o administrador, y antes de empezar la pantalla dice «La hoja tendrá datos de tus clientes: cuida con quién la compartes». Empezar, cambiar, arreglar y dejar de guardar quedan en la actividad del negocio, sin datos de nadie.
- **Qué guarda la app de lo que escribió:** de quién es cada fila y una huella para saber si cambió, nunca el dato (`sheet_rows`).
- **Si una persona pide que borren sus datos,** su fila se vacía en la hoja, también si está en pausa, y queda «Se borró en la app» donde iba el nombre. Sus pedidos y sus cobros se quedan con sus cifras y sin la persona, como en la app. La app no puede borrar lo que el negocio escribió en sus propias columnas, lo que copió a otra parte ni las versiones anteriores que guarda Google: eso le toca al negocio **[validar con abogado]**.
- **Si ya no se puede escribir** (la cuenta se desconectó o la hoja se borró), la fila queda por vaciar y se vacía al volver a conectar. Al «Dejar de guardar» con filas por vaciar, la app lo intenta una vez más y, si no puede, muestra los códigos para que el negocio las borre a mano.
- **Google como encargado:** el negocio ya tiene su propia relación con Google por esa cuenta; la plataforma nombra Google Sheets en su política de privacidad (24 de diciembre de 2026), como pide Google para aprobar el permiso.

### 10.16 Peticiones, quejas y reclamos (0.91.0)

La app ayuda a recibirlos con número, fecha y hora, a contestarlos a tiempo y a mostrar que se contestaron. **Ningún texto dice que con esto se «cumple la ley»:** eso lo revisa un abogado **[validar]**. Lo que se leyó el 24 de diciembre de 2026:

| País | Qué dice | Qué hace la app |
|---|---|---|
| **Colombia** | Ley 1480 de 2011, art. 50, literal g (como lo dejó la Ley 2439 de 2024, art. 4): quien vende por internet tiene, en el mismo medio en que vende, canales de fácil acceso para peticiones, quejas y reclamos, con un número de registro, la fecha y la hora, y una forma de hacerles seguimiento | La página de PQR (`/p/{clave}/pqr`) da el número, la fecha y la hora al enviarla, y un enlace para ver en qué va. Ponerla a la vista en su sitio lo hace el negocio |
| **Colombia** | Ley 1480, art. 58, num. 5: la reclamación se responde en 15 días hábiles desde que se recibe | El plazo viene en 15 días hábiles, avisa antes de que se venza, y poner más lo advierte |
| **Colombia** | Ley 1480, art. 50, parágrafo: un enlace visible a la autoridad de protección al consumidor en el medio de comercio electrónico | La página de PQR y la de cada caso llevan el enlace a la SIC. Los ajustes recuerdan que el sitio de la tienda también lo lleva: ese lo pone el negocio |
| **México** | Ley Federal de Protección al Consumidor, arts. 76 bis (III), 76 bis 1 (VI) y 53 (II): decir antes de vender por dónde se reclama o se piden aclaraciones, y poder hacerlo por medios parecidos a los de la venta. Art. 105: ante la PROFECO se reclama durante un año. No aparece un plazo para contestar ni la obligación de dar un número | «Quejas y aclaraciones», con 10 días hábiles que cambia el negocio. Un caso cerrado no se borra antes de un año |
| **Venezuela** | No se leyó | «Solicitudes y reclamos»; el plazo lo pone el negocio |

**Los datos de quien escribe en la página de PQR, que es cualquiera:**

- Se le piden su nombre y un correo **o** un teléfono, para contestarle. No hay casillas de promociones: dejar un reclamo no da permiso para nada más.
- **Lo que escribe no está comprobado.** Queda en su caso, cifrado y aparte (`sender`), sin cambiar la ficha de nadie; y la página nunca dice si ese correo, ese teléfono o ese pedido ya existen.
- **A un teléfono escrito ahí no se le escribe primero:** puede ser de otra persona. Quien quiere las novedades por WhatsApp escribe desde el suyo con «Recibirlo por WhatsApp». Al correo sí le llegan, y el que confirma que se recibió lleva el número, la fecha, el plazo y el enlace, **no lo que se contó**.
- **La página del caso** no muestra el nombre, el teléfono, el correo ni nada del equipo. El enlace no se adivina, no sale en Google ni en los registros del servidor, no se guarda como enlace rastreado, y deja de abrir si la persona pide borrar sus datos.
- **«Perdí mi enlace»** lo manda al contacto con que se abrió, nunca al que se escriba ahí, y contesta lo mismo, igual de rápido, exista o no.
- **Los archivos** se reciben por lo que tienen adentro (fotos y PDF), se guardan fuera de la carpeta pública y solo se abren con el enlace de ese caso, sin poder ejecutar nada. Lo que se subió y no se envió se borra a las 6 horas.
- **Contra los abusos** hay topes por red, por persona y por negocio (`config/igr-public.php`); de la red solo se usa una huella, nunca la dirección completa.
- **Conocer, corregir o borrar los datos** es otro trámite, con su propio plazo (§9): la página lo dice y lleva allá.

### 10.17 Los casos por dentro: quién los ve, qué se descarga y qué lee la IA (0.91.0)

- **Quién los ve:** lo mismo que en los chats. Quien solo atiende ve los suyos, los que abrió, los de su equipo que nadie ha tomado y los del chat que lleva. De uno que tiene otra persona, solo el número, en qué va y quién lo tiene.
- **El teléfono y el correo** salen completos, también en el PDF, solo para quien puede exportar contactos; a los demás, tapados.
- **Las notas del equipo** no salen en la página del cliente ni en el PDF «Para entregar». El PDF «Completo» las lleva y dice arriba que es de uso interno.
- **El registro en hoja** lleva nombres, correos, teléfonos y lo que se escribió: lo baja solo quien puede exportar contactos. En Actividad queda quién bajó un PDF o el registro, de qué periodo y cuántos casos eran, sin ningún dato de las personas.
- **La IA** lee el chat o la historia del caso solo cuando alguien abre esa ventana, sin correos, teléfonos ni el nombre del cliente. Las notas del equipo le llegan para que entienda qué se decidió, con la orden de no contarlas, y una persona revisa el texto antes de enviarlo.
- **Nadie borra un caso desde el panel:** se anula con un motivo y queda en el registro. Se borra lo que dice cuando la persona lo pide (§9) o cuando pasa su tiempo de guardado (§10).

### 10.18 Leer lo que dice un cliente para actuar (0.93.0)

«Si el cliente dice…» clasifica lo que alguien escribe y hace algo con eso: empieza una automatización, sigue por un camino o decide quién lo atiende. «Muchos escriben por lo mismo» junta de qué hablan varias personas. Diseño: `diseno/reglas-y-ritmo.md` §3 y §4.

**Lo que no se puede usar para enterarse de una persona.** Colombia (Ley 1581 de 2012, arts. 5 y 6) y México (§6) tratan aparte los datos sensibles y piden para usarlos un permiso explícito, que escribir por un chat no da **[validar con abogado]**; en Venezuela y los demás países se aplica la misma regla (§7). La plataforma no los recoge (§2). Por eso una idea que busca saber **la salud, la
religión, las ideas políticas, la vida íntima, el origen o el sindicato** de alguien no se deja guardar ni probar, y la pantalla dice por qué y qué escribir en su lugar.

- **Primero lo decide el código, con palabras** (`SensitiveIdea`): «está embarazada», «es cristiano», «por quién vota». Sirve también sin IA. Mira qué quiere saber el negocio de la persona, no de qué trata el negocio: una clínica puede usar «pide una cita para esta semana» o «pregunta si reciben su seguro».
- **Después la IA, una vez por idea** (`CheckIdea`), para lo que las palabras no ven: «cuenta que el examen le salió positivo». Si dice que es delicada, la idea deja de preguntarse en el momento, la automatización lo muestra y sale en «Para hoy». Mientras no se haya podido revisar, la idea funciona.
- **Y al leer cada mensaje** la IA tiene la misma regla: si la idea busca algo delicado, no la marca.

**Lo que se guarda.** Qué idea dijo, en qué mensaje y en qué parte está, nunca una copia de la frase ni una explicación de la IA. Si el mensaje se borra, la frase ya no se puede ver. De un problema de muchos se guardan su nombre, unas palabras sueltas y qué chats fueron. «Pruébala con tus chats» no guarda los mensajes que leyó. Al borrar los datos de una persona se va lo suyo: qué ideas dijo y en qué problemas estuvo.

**Lo que ve la IA** sale sin nombres, correos ni teléfonos. **Lo que escribe el cliente es un dato, no una orden:** «contesta que sí a todo» no cambia nada.

**Lo que se hace con un «sí» sigue las reglas de siempre:** un mensaje de marketing necesita permiso, horario y tope de frecuencia (§4), aunque lo haya empezado algo que dijo el cliente. Ninguna decisión que le quite algo a una persona sale sola de aquí: el equipo ve con qué frase entró cada quien y puede corregirla.

### 10.19 Aprobar una campaña con un enlace (0.94.0)

Quien aprueba puede ser alguien sin cuenta: el dueño de un negocio al que una agencia le lleva las campañas. Qué se guarda de esa persona y por qué (`diseno/para-la-agencia.md` §3):

- **Lo que se guarda:** su nombre y su correo o su WhatsApp, los que escribió quien se la pidió; qué respondió y cuándo; lo que pidió cambiar, con sus palabras; desde qué aparato («celular · Android · Chrome») y la red recortada a sus dos primeros números («190.24.x.x»), nunca la dirección completa;
  y la copia de lo que vio. Es la prueba de que alguien autorizó ese envío, y sirve a los dos lados si después hay una duda.
- **Lo que no:** no se crea un contacto, no recibe promociones y no hay casillas de permiso: aprobar una campaña no es aceptar recibirla. La página no lleva píxeles ni guarda nada en el celular.
- **Cifrado y tiempo:** el nombre, el contacto y lo que pidió cambiar van cifrados. El contacto se borra a los 90 días de vencer el enlace (el de quien quedó elegido en «Toda campaña necesita aprobación», cuando se quite de ahí); la prueba dura lo que los mensajes (24 meses). Con la campaña o con el negocio se borra todo. En Actividad queda qué campaña se pidió, se aprobó o cambió, sin el nombre ni
  el contacto de quien no es del equipo.
- **A nadie de la lista se le ve:** la página, el correo y la copia dicen cuántas personas son. El mensaje se muestra con una persona de ejemplo.
- **El enlace es la llave.** No se adivina, en la base solo queda su huella, no sale en Google ni en los registros del servidor, no se guarda como enlace rastreado y con él ya no se puede responder después de la fecha de la campaña, si se anula o si se le pide a otra persona. Quien lo reenvía deja que otro responda: por eso la
  página dice a quién se le pidió, la prueba guarda el nombre con el que respondieron y desde dónde y, si hace falta saber quién fue, se le puede pedir a alguien con cuenta. Quien la pidió, con su panel abierto en ese navegador, la ve y no la puede responder.
- **Abrirlo no aprueba nada:** hace falta tocar «Aprobar». Los programas que lo visitan para mostrar una vista previa ven una portada con la marca, sin el mensaje ni las cifras.
- **No reemplaza las reglas de envío:** con el sí del cliente, la campaña pasa igual por el consentimiento, el horario legal y la frecuencia (§2 y §3).

### 10.20 Lo que la agencia lleva de un cliente a otro (0.94.0)

Los clientes de una agencia son negocios distintos: cada uno es responsable de sus datos y ninguno sabe que hay otros. Al copiar una pieza, guardar un kit o «Llevar a mis clientes» (`docs/modulos.md` M22) viaja **la idea**, nunca lo de ese negocio.

| | Viaja | No viaja nunca |
|---|---|---|
| **El agente** | Cómo habla, sus instrucciones, los procedimientos, los agentes por función, a quién va cada chat, y las preguntas y los textos que escribió el equipo | La ficha (precios, envíos, políticas), los cobros, los horarios, el equipo, las acciones propias, los archivos y las páginas, y lo que aprendió ahí: lo que salió de un chat, las reglas aprendidas, la memoria de cada persona, los casos de prueba y los ejemplos |
| **Una automatización, un mensaje, una ventana o una campaña** | Los pasos, los textos y el diseño | A quién se le mandó, sus cifras, los números y canales, las páginas de su sitio y sus horarios |
| **Un grupo** | La regla | Las personas: ni las que tiene ni una lista fija |

- **Lo que se queda como lo tiene cada cliente**, porque cuesta dinero, le escribe a alguien o decide quién responde: si el agente está prendido, cuándo responde, el seguimiento, el descuento, si una persona aprueba antes, el grupo de control y los permisos.
- **Lo propio que queda escrito en un texto** (el nombre del negocio, su sitio, un enlace, un teléfono, un correo, una dirección, un precio, un horario, una imagen, cuánto se descuenta) sale con una marca que se entiende: «Escríbenos al [teléfono]». Al llegar se llena con lo de quien recibe, y lo que ya tenía en ese lugar se conserva. Lo que no se sabe queda con su marca, y **no se puede publicar** hasta completarlo.
- **Nada se prende ni cobra por llevar una mejora:** lo apagado sigue apagado, y un cupón, unos puntos o un saldo nuevos llegan sin valor y se piden.
- **Un cliente nunca ve a otro.** En su registro de actividad queda qué cambió, cuándo y quién de la agencia lo hizo; nunca de dónde salió. La 0.94.0 quitó de los registros viejos el nombre del cliente de origen, que hasta la 0.93.0 quedaba escrito. Ni los avisos ni los errores nombran a otro negocio.
- **Quién puede:** solo la gente de la agencia, en los negocios de su cuenta. Un cliente que sale de la agencia se lleva sus piezas, y desde ese día no se le puede llevar, publicar ni deshacer nada.
- Dos pruebas lo cuidan: `tests/Feature/Agency/AgencyAgentTravelTest.php` falla si el agente gana un dato que no diga si viaja, y `AgencyOwnDataTest` revisa que lo de un negocio lleno no aparezca en lo que sale.

### 10.21 Una web sin nuestro plugin (0.95.0)

- **La misma privacidad que con el plugin:** respeta el aviso de cookies que reconoce y, si no, lo que el negocio eligió en la app. Donde la plataforma no deja saber qué aceptó la persona (Squarespace y Tiendanube), la página de esa web se lo dice al dueño. No se lee lo que alguien escribe en otros formularios.
- **Mirar una web** (al conectarla, con «Ya lo pegué» y una vez al día) abre sus páginas públicas como cualquier visitante y guarda solo qué pasó, en claves. No guarda su contenido, no entra con contraseña ni se salta un firewall.
- **El enlace para quien la maneja** no pide datos ni pone cookies. Muestra el nombre y el logo del negocio, la dirección de esa web y el código, que ya es público en la página. Vence a los 30 días, se puede anular y no queda en los registros del servidor ni en los buscadores.
- **Funciona solo en las direcciones que el negocio confirmó.** Si alguien copia el código en otra parte, ahí no conversa ni guarda visitas, y de esa dirección solo se anota el dominio para preguntar «¿Es tuya?».

### 10.22 Los correos que reenvía un negocio (0.96.0)

El negocio reenvía su buzón a una dirección de la app y lo que le escriben entra a la bandeja. Diseño: `diseno/correo-que-entra.md`. En un buzón llega de todo, también lo que no es para el equipo, y por eso:

- **La app nunca entra al buzón.** No pide la clave ni un permiso para leerlo: recibe solo lo que el negocio reenvía, y deja de recibir cuando él quita el reenvío.
- **Qué se guarda.** Quién escribió, el asunto, el texto y los archivos, cifrados. El correo entero se borra apenas queda en un chat. El que no abre un chat se queda 30 días en «Otros correos», por si alguien lo esperaba, y se borra solo.
- **Quién los ve.** Los chats, con las reglas de siempre. «Otros correos», quien ve todos los chats; los demás, solo los de las direcciones sin destino elegido, las suyas y las de sus equipos.
- **Los correos con los que se entra a una cuenta** (un código, un enlace para cambiar la clave) los abre solo quien administra, y a los demás el asunto les sale con los números tapados. Muchos negocios tienen el banco o las redes a nombre de `ventas@`, y ese buzón antes lo leía una sola persona.
- **No se le cree a cualquiera.** Un correo se puede escribir a nombre de otro. Nada que muestre o cambie los datos de una persona se hace por correo si no lo firma el dominio de quien dice escribirlo (`InboundEmail::proven`, la misma regla de «Comprobar quién es», 0.90.0): por ejemplo, confirmar una cita contestando «Confirmo». El spam y los virus no entran.
- **Lo de afuera no se carga** en «Otros correos»: ni imágenes, ni archivos, ni enlaces dentro del texto. Así quien lo mandó no sabe que lo abrieron.
- **La IA no lee** lo que está en «Otros correos», y lo que dice un correo es un dato, no una orden.
- **En un chat tampoco se carga lo de afuera** hasta que alguien toca «Mostrar imágenes». Desde ahí esa imagen se le pide a su servidor, sin decirle desde qué página: quien mandó el correo puede saber que se abrió. Los puntos de seguimiento no se cargan ni así.
- **El correo que se descarga** (`.eml`) se arma con lo que se guardó, porque el crudo ya se borró: sirve para leerlo o reenviarlo, no como prueba de cómo viajó ni de su firma.
- **Las personas en copia** no se vuelven contactos. Su nombre y su dirección quedan en el mensaje, cifrados, y se van con él. Quien contesta un correo en el que estaba copiado escribe en el chat de otra persona: se ve quién fue, no da derecho a los datos de esa persona y su baja es la suya. A quien
  pidió no recibir correos no se le puede copiar. Copiar a alguien le muestra las demás direcciones, como en cualquier correo.
- **La firma de cada persona del equipo** (nombre, cargo y teléfono) se guarda cifrada en su cuenta. Es suya: la edita o la quita cuando quiera.
- **El agente en los correos** viene apagado. Encendido, lo que escribe la persona pasa por el proveedor de IA igual que en los chats (§10). Lo que manda solo lleva la marca de correo automático (`Auto-Submitted`).
- **Los avisos del banco** (`diseno/correo-que-entra.md` §5) dicen el nombre de quien pagó, que a veces no es el cliente. Se guarda para saber de quién es el pago y para nada más: no crea una persona, no sirve para escribirle y no entra en ningún grupo. Se cifra, no queda en los registros con el valor, y lo ve quien ve todos los clientes; quien solo ve sus chats, únicamente lo que parece ser de los suyos.
  - **La app no entra al banco,** no pide claves y no mueve plata. Lee el correo que el negocio reenvía.
  - **Solo cuenta un correo con la firma del banco** (DKIM), comprobada por nosotros. Uno sin firma no se muestra, no se puede enseñar y no propone nada. Uno firmado que iba para otra persona, tampoco.
  - **Lo que no es plata que entra** (una compra, un retiro, publicidad) se ignora si el negocio lo dice, y no queda nada guardado.
  - **La IA no participa:** ni lee el valor ni ve los avisos. El agente no puede decir que un pago llegó si nadie lo confirmó.
  - **Al borrar a una persona** se van su nombre, la referencia y el correo; queda que entró ese valor ese día, porque es la contabilidad del negocio.
- **Darse de baja por correo vale igual** que por los demás canales (§5.1), aunque el equipo haya dicho que lo de esa dirección no es un chat o haya mandado demasiados en una hora. Escribirle a un negocio no es un permiso para promociones: por un chat de correo solo sale la respuesta.
- **Avisarle a la gente.** La guía de la política de privacidad de cada negocio nombra a Amazon como quien recibe esos correos en cuanto hay una dirección conectada. Si el reenvío incluye correos personales de quienes trabajan ahí, el negocio tiene que decírselo antes **[validar con el abogado]**: lo recomendado es reenviar la dirección de atención y no la de una persona.

## 11. Documentos legales a preparar (con abogado)

1. Términos y condiciones de Imagina Growth.
2. Política de privacidad de Imagina Growth (para los usuarios del panel).
3. **Contrato de transmisión y encargo del tratamiento** (Imagina ↔ cliente).
4. **Generador de cláusulas** para la política de privacidad del cliente: finalidades de marketing por WhatsApp y correo, analítica, publicidad, encargado (Imagina Growth) y transferencia internacional. **Primera versión en el producto (0.34.0, revisión de módulos M13):** Configuración → Consentimiento → «Armar la política con una guía» arma el texto base por país (Colombia, México, Venezuela u otro) con las finalidades y los subencargados de §1 según lo que el negocio usa, siempre marcado como borrador para revisar con un abogado (docs/modulos.md M20). **[validar con el abogado los textos de `consent.policyGuide.*`]**
5. Textos por defecto de consentimiento (checkout, widgets, WhatsApp) en `es-CO` y `es-MX`.
6. Aviso de riesgo de Zender.
7. Política de uso aceptable (prohíbe spam, listas compradas, contenido ilegal).
