# Guía para crear las apps de Meta, Google, TikTok, Microsoft y LinkedIn

Esta guía es para quien administra la plataforma (el dueño de Imagina Growth). Con estas apps, los clientes
conectan WhatsApp, sus anuncios, Messenger, Instagram, Google Ads, Analytics, la agenda y las hojas de Google y TikTok **con un
clic**, sin copiar ni pegar claves. Sin ellas, cada tarjeta de **Conexiones** dice qué falta y los campos manuales
siguen funcionando. La app de Microsoft (§7) es solo para la agenda: el calendario de Outlook y las reuniones de
Microsoft Teams. La de LinkedIn (§8) trae los leads de sus formularios, envía las conversiones a LinkedIn Ads y lleva los
comentarios de la página a «Comentarios».

**Todo se pega en el panel:** **Plataforma → Ajustes**, secciones **Meta**, **Google**, **TikTok**, **Microsoft** y **LinkedIn** (solo quien
administra la plataforma, con la verificación en dos pasos). Lo que guardes se usa enseguida, sin tocar el servidor
ni reiniciar nada. Cada sección muestra también las direcciones que hay que registrar en la app, listas para copiar.

Cada sección trae además su **«Guía paso a paso»** con este mismo recorrido resumido, los enlaces a cada consola y lo
que hay que copiar ya calculado (las URI, los alcances, los campos de los webhooks y los permisos):
[`guias-conexiones.md`](guias-conexiones.md).

Revisado contra la documentación oficial el 20 de noviembre de 2026 (enlaces al final de cada sección). Las
pantallas de Meta, Google y TikTok cambian seguido: si un nombre no coincide, busca la opción más parecida.

---

## 0. Antes de empezar

Ten a mano:

1. El dominio del panel con HTTPS: **`https://growth.imagina.cloud`**.
2. Páginas públicas en ese dominio o en el sitio de la empresa: **política de privacidad**, **términos del
   servicio** y **cómo pedir que se borren los datos** (Meta lo pide). Deben explicar qué datos de Meta, Google y
   TikTok usa la plataforma y para qué.
3. Un logo cuadrado (1024 × 1024 px), un correo de soporte y los datos legales de la empresa (nombre, dirección,
   teléfono y NIT o equivalente) para las verificaciones.
4. Tu usuario de administrador de la plataforma, con la verificación en dos pasos activa, para entrar a
   **Plataforma → Ajustes** (§5). No hace falta entrar al servidor.

**URL exactas que vas a registrar** (cópialas tal cual, sin barra al final):

| Dónde | Valor |
|---|---|
| Meta: «URI de redireccionamiento de OAuth válidos» | `https://growth.imagina.cloud/oauth/meta/callback` |
| Meta: «Dominios permitidos» del SDK de JavaScript | `growth.imagina.cloud` |
| Meta: URL de devolución de llamada del webhook | `https://growth.imagina.cloud/webhooks/meta` |
| Google: «URI de redireccionamiento autorizados» | `https://growth.imagina.cloud/oauth/google/callback` |
| TikTok: «Advertiser redirect URL» | `https://growth.imagina.cloud/oauth/tiktok/callback` |
| Microsoft: «URI de redirección» (Web) | `https://growth.imagina.cloud/oauth/microsoft/callback` |
| LinkedIn: «Authorized redirect URLs for your app» | `https://growth.imagina.cloud/oauth/linkedin/callback` |
| LinkedIn: webhook de los leads | `https://growth.imagina.cloud/webhooks/linkedin/leads` |

> Si ya tenías Google Calendar conectado con `IGR_GOOGLE_CALENDAR_CLIENT_ID`, deja también
> `https://growth.imagina.cloud/p/_google/calendar/callback` en ese cliente: las personas que ya lo conectaron
> siguen funcionando. Las conexiones nuevas usan la app de Google de esta guía.

---

## 1. Meta (WhatsApp, anuncios, Messenger e Instagram)

Una sola app de Meta sirve para todo. Imagina Growth se registra como **proveedor de tecnología** (Tech Provider):
cada cliente conecta **su propio** número y paga sus mensajes de WhatsApp a Meta desde su cuenta
(`docs/cumplimiento.md` §5).

### 1.1 Portafolio comercial y verificación del negocio

1. Entra a [business.facebook.com](https://business.facebook.com) y crea (o usa) el portafolio comercial de
   Imagina La Web.
2. En **Configuración del negocio → Centro de seguridad**, inicia la **verificación del negocio** con el nombre
   legal, la dirección, el teléfono, el sitio web y, si Meta no encuentra la empresa, los documentos que pida.
   Es obligatoria antes de la revisión de la app. Meta no publica un tiempo fijo; hay reportes de días a semanas.

### 1.2 Crear la app

1. En [developers.facebook.com](https://developers.facebook.com) → **Mis apps → Crear app**.
2. Conéctala al portafolio de 1.1.
3. Elige los casos de uso: **WhatsApp** (conectar con clientes por WhatsApp), **Marketing API / anuncios**
   (conversiones y audiencias), **Messenger** e **Instagram** (mensajes). La app debe ser de tipo **Business**
   (o creada con un caso de uso que permita *Facebook Login for Business*).
4. En **Configuración de la app → Básica**: icono, categoría, correo de contacto, URL de la política de
   privacidad, de los términos y de la eliminación de datos, y el dominio `growth.imagina.cloud`.
5. Copia el **identificador de la app** y la **clave secreta de la app** a Plataforma → Ajustes → Meta
   («Identificador de la app» y «Clave secreta de la app»). La clave secreta se guarda cifrada y el panel nunca la
   vuelve a mostrar; nunca va al repositorio ni a un correo.

### 1.3 Proveedor de tecnología y revisión de los permisos de WhatsApp

1. En el panel de la app: **Casos de uso → Personalizar** (WhatsApp) → **Tech Provider onboarding**.
2. Paso 1: verificación del negocio (1.1).
3. Paso 2: **revisión de la app**. Pide **acceso avanzado** a:
   - `whatsapp_business_management` (leer y administrar las cuentas de WhatsApp de los clientes, sus números y
     plantillas);
   - `whatsapp_business_messaging` (enviar mensajes y registrar números);
   - `whatsapp_business_manage_events` (0.69.9: avisarle a Meta las ventas y los leads de los chats que llegan por
     anuncios de clic a WhatsApp, por el conjunto de datos de la cuenta de WhatsApp del cliente; sin él, Medición →
     Destinos muestra el error del permiso y no se pierde nada más).
   Para cada permiso: una explicación escrita y **un video por permiso** (no capturas); el guion de cada video y
   los textos en inglés están en `docs/revision-meta-whatsapp.md`. Para el de mensajes, el
   video muestra un mensaje enviado desde Imagina Growth que llega al WhatsApp de un celular; para el de
   administración, cómo se crea una plantilla. Meta indica que la revisión de estos permisos tarda **en promedio
   unas 24 horas**.
4. Mientras tanto, la app ya puede probarse con números de tu propio negocio: las apps de tipo Business reciben
   acceso estándar a todos los permisos para quien tiene un rol en la app.

Fuentes: [Become a Tech Provider](https://developers.facebook.com/docs/whatsapp/solution-providers/get-started-for-tech-providers),
[App Review de WhatsApp](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/app-review.md).

### 1.4 Facebook Login for Business: dominio y retorno

En **Facebook Login for Business → Configuración → Configuración de OAuth del cliente**:

1. Activa (**Sí**): *Inicio de sesión de OAuth del cliente*, *Inicio de sesión de OAuth web*, *Forzar HTTPS*,
   *Inicio de sesión de OAuth en el navegador integrado*, *Usar modo estricto para los URI de redireccionamiento*
   e *Iniciar sesión con el SDK de JavaScript*.
2. **Dominios permitidos para el SDK de JavaScript:** `growth.imagina.cloud`.
3. **URI de redireccionamiento de OAuth válidos:** `https://growth.imagina.cloud/oauth/meta/callback`.

La ventana de WhatsApp solo devuelve los datos si el dominio del panel está en **los dos** campos.

Fuente: [Embedded Signup — Implementation](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation.md).

### 1.5 Las dos configuraciones (`config_id`)

En **Facebook Login for Business → Configuraciones** crea dos:

**a) WhatsApp con un clic (Embedded Signup)** → «Configuración de WhatsApp con un clic» en Ajustes → Meta

1. **Crear configuración** → nombre «Imagina Growth — WhatsApp» → variación **WhatsApp Embedded Signup**.
2. Tipo de token: **token de acceso de usuario del sistema**. Si el panel deja elegir el vencimiento, elige
   **Nunca**: la plantilla «WhatsApp Embedded Signup Configuration With 60 Expiration Token» entrega tokens de 60
   días y el cliente tendría que volver a conectar cada dos meses (la plataforma avisa por correo a dueños y
   administradores 7 días y 1 día antes, y en el Inicio con «Reconectar»). **[verificar en el panel]**
3. Productos: **WhatsApp Cloud API** (y, si se va a usar, Marketing Messages). Elige solo lo necesario: pedir
   activos que no se usan (por ejemplo catálogos) hace que la gente abandone.
4. Permisos: `whatsapp_business_management`, `whatsapp_business_messaging` y `whatsapp_business_manage_events`
   (0.69.9; los clientes que conectaron antes vuelven a conectar su número para darlo).
5. Guarda y copia el **ID de la configuración**.

La plataforma usa **Embedded Signup v5** (la recomendada desde el 20 de octubre de 2026; v2 y v3 se retiraron el
15 de octubre de 2026). En la v5 la **coexistencia** viene encendida: el cliente puede conectar un número que ya
usa en la app de WhatsApp Business y lo sigue usando ahí (queda con 20 mensajes por segundo y sin grupos ni
listas de difusión). Fuentes: [versiones](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/versions/),
[coexistencia](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users).

**b) Anuncios, píxel, Messenger e Instagram** → «Configuración de anuncios y mensajes» en Ajustes → Meta

1. **Crear configuración** → nombre «Imagina Growth — Anuncios y mensajes» → variación **General**.
2. Tipo de token: **token de acceso de usuario del sistema**, vencimiento **Nunca** (para trabajar desde el
   servidor sin que el cliente tenga que volver).
3. Activos: **cuentas publicitarias**, **píxeles / conjuntos de datos**, **páginas** y **cuentas de Instagram**.
4. Permisos: `ads_management`, `ads_read`, `business_management`, `pages_show_list`, `pages_manage_metadata`,
   `pages_messaging`, `instagram_basic`, `instagram_manage_messages`, `instagram_manage_comments` (sin este, «Comentarios
   al chat» no responde en Instagram: Meta no manda el campo `comments`) y `pages_manage_engagement` (0.53.0: contestar y
   ocultar comentarios de Facebook desde «Comentarios»; sin él, la pantalla muestra el error de Meta), y para los clientes potenciales de los anuncios
   (Meta Lead Ads) `leads_retrieval`, `pages_read_engagement` y `pages_manage_ads`. Sin estos tres, el panel del cliente
   dice qué le falta a su conexión y le pide volver a conectar; si la configuración no los pide, volver
   a conectar no basta: agrégalos aquí. **[verificar en el panel]**
5. Guarda y copia el **ID de la configuración**.

Fuente: [Facebook Login for Business](https://developers.facebook.com/docs/facebook-login/facebook-login-for-business).

### 1.6 Revisión de los permisos de anuncios y mensajes

Pide **acceso avanzado** a los permisos de 1.5 b) y a `public_profile` (Meta lo exige antes de publicar una app
con Login for Business). Cada permiso necesita su explicación, su video y **al menos una llamada exitosa** a la
API con ese permiso en los 30 días anteriores (conecta tu propio negocio desde **Conexiones** antes de pedirlo).
Meta no publica un tiempo fijo para estos permisos; los reportes de 2026 van de unos días a casi tres semanas.
Para `ads_management` y `business_management` Meta puede pedir además la **verificación de acceso** de proveedor
de tecnología; hay reportes de octubre de 2026 de que dejó de pedirse **[verificar en el panel]**.
Para `leads_retrieval`, `pages_read_engagement` y `pages_manage_ads` (Meta Lead Ads) el video muestra elegir la
página en el panel y un lead de prueba de la [herramienta de prueba de anuncios para clientes potenciales](https://developers.facebook.com/tools/lead-ads-testing)
llegando como lead con su campaña; la llamada exitosa es leer ese lead.
Pide también la función **Human Agent** (Messenger e Instagram): deja que una persona del equipo responda hasta 7 días
después del último mensaje del cliente. Desde la 0.69.9 Instagram la usa igual que Messenger; sin ella aprobada, en
Instagram solo se puede responder dentro de las 24 horas.

**Usuario y contraseña para el revisor (0.44.1).** Meta (y Google, §2) piden en la revisión un usuario para entrar
a la app y probar lo que muestran los videos. El revisor no puede recibir el código de la verificación en dos pasos,
y la plataforma se la pide a los dueños y administradores de cada negocio. Para eso:

1. Crea un cliente de prueba (Plataforma → Clientes → «Nuevo cliente») con un correo solo para la revisión
   (por ejemplo `revision-meta@tudominio.com`), acepta la invitación y ponle una contraseña larga.
2. En el detalle del cliente, junto a esa persona, toca **«Cuenta para revisor»**, elige los días (7, 14 o 30) y
   **«Dejar entrar sin 2FA»**. Pide tu propia verificación en dos pasos y queda en el registro de actividad.
3. Pega el correo y la contraseña en las instrucciones para el revisor de la app.
4. Cuando Meta apruebe, toca **«Volver a pedir la 2FA»** (o deja que venza sola).

La cuenta para revisor solo quita la verificación en dos pasos al entrar a **su** negocio y a sus conexiones; no
abre otros negocios ni la plataforma, nunca vale para quien administra la plataforma y vence a los días elegidos
(como mucho 30; `TwoFactorRequirement` en el hub).

### 1.7 Webhooks

1. En **WhatsApp → Configuración → Webhook**: URL `https://growth.imagina.cloud/webhooks/meta` y como token de
   verificación el de Plataforma → Ajustes → Meta → «Token de verificación del webhook»: usa **Generar**, **Copiar**,
   pégalo en Meta y **Guardar** en el panel (después de guardar no se vuelve a mostrar; si lo pierdes, genera otro y
   cámbialo también en Meta).
2. Suscribe los campos: `messages`, `message_template_status_update`, `template_category_update` y
   `message_template_quality_update` (Meta cambió la categoría o la calidad de una plantilla; desde la 0.69.9),
   `phone_number_quality_update`,
   `account_update`, `user_preferences` (la persona detuvo o reanudó las promociones desde WhatsApp; desde la
   0.45.0), `history`, `smb_app_state_sync` y `smb_message_echoes` (los tres últimos son de la coexistencia), y `standby` y
   `messaging_handovers` (los chats que atiende otro asistente conectado al número; desde la 0.87.0, ver abajo). **Este paso es de la app y se hace una sola vez en el panel de Meta** (App Dashboard → WhatsApp →
   Configuración): Meta no deja suscribir esos campos al conectar cada cliente; al conectar, la plataforma solo
   suscribe la app a la cuenta de WhatsApp del cliente (`POST /{waba}/subscribed_apps`) y pide la copia de contactos
   e historial (`POST /{número}/smb_app_data`, una vez y dentro de 24 h). Sin estos campos, lo que el negocio escribe
   desde el celular no aparece en la bandeja, no se copia el historial ni la libreta, y un número que Meta desconecta
   no se marca ni se avisa. Qué hace la plataforma con cada campo: `hub/CLAUDE.md` §8 («Coexistencia de WhatsApp»).
   Fuentes: [coexistencia](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users),
   [`smb_message_echoes`](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/smb_message_echoes),
   [`account_update`](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/account_update).

   **`standby` y `messaging_handovers` (0.87.0).** Un negocio puede conectar varias herramientas al mismo número y Meta reparte
   los chats entre ellas (*Conversation Routing*); al encender el agente de IA de Meta en Meta Business Suite, el agente puede quedar
   con todos. Con estos dos campos, lo que escriben los clientes de esos chats y lo que les contestó el otro asistente se ve en la
   bandeja, sin que respondan nuestra IA ni las automatizaciones, y Conexiones dice qué pasa y cómo recuperarlos. **Marcarlos en la app no
   basta:** en el enrutamiento de conversaciones de su cuenta de WhatsApp, cada negocio decide si las herramientas en espera ven esos
   chats (viene apagado). **Sin los campos no se rompe nada:** nos enteramos cuando Meta rechaza un mensaje porque otra app tiene el chat
   (error 131070). El reparto se cambia solo en Meta Business Suite; Meta no tiene una API para hacerlo ni para preguntar quién tiene un
   chat. Fuentes (leídas el 24 de diciembre de 2026):
   [reparto de conversaciones](https://developers.facebook.com/documentation/business-messaging/whatsapp/conversation-routing/overview),
   [`standby`](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/standby).
3. En **Messenger** (objeto `page`) e **Instagram** (objeto `instagram`), la misma URL y el mismo token, con los
   campos `messages`, `messaging_postbacks`, `message_deliveries`, `message_reads`, `messaging_referrals` y
   `message_reactions` (las reacciones del cliente a tus mensajes, 0.10.2; en Instagram, `messaging_seen` y
   `messaging_referral` en lugar de `message_deliveries`/`message_reads`/`messaging_referrals`). Desde la 0.77.0, en `page`
   también **`message_echoes`**: lo que el equipo responde desde Messenger o Meta Business Suite (en Instagram ya llega con
   `messages`; [Meta](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks/webhook-events/message-echoes)). En el objeto
   `page` suscribe además el campo **`leadgen`** (Meta Lead Ads): al elegir la página en el panel, la plataforma la
   suscribe a ese campo (`POST /{página}/subscribed_apps`, conservando los de Messenger), pero los avisos solo llegan si
   la app también lo tiene suscrito aquí. Desde la 0.69.9 suscribe además, en `page`, **`standby`** y
   **`messaging_handovers`**, y en `instagram`, **`comments`**, **`standby`** y **`messaging_handover`** (en singular).
   Con `standby`, los mensajes que llegan mientras otra app de la página tiene el control del chat (por ejemplo la
   bandeja de Meta Business Suite) se guardan sin que responda la IA.
4. La firma de cada aviso se comprueba con la clave secreta de la app (Ajustes → Meta): sin ella el hub responde 403.

### 1.8 Publicar

Pasa la app a modo **Activo / En vivo**. Mientras esté en desarrollo, solo quienes tengan un rol en la app pueden
conectarse.

---

## 2. Google (Google Ads, Data Manager, Analytics, Calendar y Sheets)

Un solo cliente OAuth de la plataforma. El cliente autoriza una vez y elige después su cuenta de Google Ads, sus
acciones de conversión y su propiedad de Analytics. Google Sheets se conecta aparte, con la cuenta que el negocio
quiera y un solo permiso (0.90.0).

### 2.1 Proyecto y APIs

1. En [console.cloud.google.com](https://console.cloud.google.com) crea el proyecto «Imagina Growth».
2. **APIs y servicios → Biblioteca**, habilita: **Google Ads API**, **Data Manager API**, **Google Analytics
   Admin API**, **Google Calendar API** y **Google Sheets API** (0.90.0: los negocios guardan en sus hojas), y
   **Google Drive API** si las copias de seguridad van a Google Drive (0.80.0) o si los negocios podrán elegir una hoja
   que ya tienen (2.6). Si falta una, el destino o la audiencia dice «La API … no está activada» y se reintenta sola cuando
   la habilitas; la de Sheets se avisa en Plataforma → Instalación. El panel tiene un botón para cada una, que la abre ya en
   este proyecto (0.81.0).

La Data Manager API admite 300 peticiones por minuto y 100.000 al día **por proyecto** (todos los clientes juntos);
pasado el tope, los envíos se reintentan solos. La Google Sheets API, 300 lecturas y 300 escrituras por minuto en todo el
proyecto y 60 por cuenta ([límites](https://developers.google.com/workspace/sheets/api/limits)): la plataforma se queda un
poco por debajo, junta lo de cada minuto en una sola escritura por hoja y reparte por turnos entre los negocios.

### 2.2 Pantalla de consentimiento (Google Auth Platform)

1. **Marca (Branding):** nombre «Imagina Growth», correo de soporte, logo, página principal, política de
   privacidad y términos, y el **dominio autorizado** `imagina.cloud`. Verifica el dominio en
   [Search Console](https://search.google.com/search-console) con una cuenta que sea propietaria o editora del proyecto.
2. **Público (Audience):** tipo **Externo**. Pásalo a **En producción**: mientras esté en «Prueba», solo entran
   los usuarios de prueba y **Google entrega refresh tokens que vencen a los 7 días** (las conexiones se caerían
   cada semana).
3. **Acceso a los datos (Data access):** agrega los alcances:

| Alcance | Para qué |
|---|---|
| `openid`, `email` | mostrar con qué cuenta se conectó |
| `https://www.googleapis.com/auth/adwords` | listar cuentas de Google Ads y acciones de conversión, gasto y listas de Customer Match |
| `https://www.googleapis.com/auth/datamanager` | enviar ventas, leads ganados y audiencias (Data Manager API) |
| `https://www.googleapis.com/auth/analytics.edit` | listar propiedades de Analytics y crear el secreto del Measurement Protocol |
| `https://www.googleapis.com/auth/calendar.events` y `.../calendar.freebusy` | la agenda de citas (las dos son obligatorias: sin `freebusy` la agenda no ve las horas ocupadas) |
| `https://www.googleapis.com/auth/drive.file` | las hojas que un negocio crea o elige en Google Sheets (0.90.0) y las copias de seguridad de la plataforma en Google Drive (0.80.0): solo esos archivos, nunca el resto de su Google. No es un alcance sensible ([Google](https://developers.google.com/workspace/drive/api/guides/api-specific-auth)). Se pide solo, sin sumarlo a los demás permisos de esa cuenta. *Cambio (0.90.0): antes solo lo pedía Plataforma → Copias de seguridad* |

### 2.3 Cliente OAuth

**Clientes → Crear cliente → Aplicación web**, con el URI de redireccionamiento autorizado
`https://growth.imagina.cloud/oauth/google/callback`. Copia el **ID de cliente** y el **secreto** a Plataforma →
Ajustes → Google. Google muestra el secreto **una sola vez**, al crearlo: si se pierde, en el cliente usa «Agregar
secreto», pégalo en Ajustes y después deshabilita el viejo. Google borra los clientes que pasan meses sin usarse
(`deleted_client`); se restauran en **Clientes** dentro de 30 días.

### 2.4 Verificación de Google

Los alcances de Ads, Analytics y Calendar son **sensibles** (el panel de *Data access* los marca): hace falta la
**verificación de la marca** (en **Marca → «Verificar la marca»**) y la **de alcances sensibles** (en el **Centro de
verificación**) antes de abrir la app a todos (sin verificar, la pantalla muestra una advertencia y hay un tope de
usuarios). Necesitas:

- página principal y política de privacidad en el dominio verificado, con el mismo enlace en la pantalla de
  consentimiento;
- un **video** (en inglés) del flujo completo: el botón «Conectar con un clic», la pantalla de consentimiento con
  los alcances exactos y lo que hace la plataforma con cada uno;
- la justificación de cada alcance (por qué no sirve uno más limitado).

Tiempos que publica Google: la verificación de marca, **2 a 3 días hábiles**; la de alcances sensibles, **3 a 5
días hábiles** según la guía para desarrolladores y **10 días hábiles** según la ayuda de Google Cloud. Planea con
el más largo. Los alcances **restringidos** (no se usan aquí) piden además una auditoría de seguridad anual.

Fuentes: [OAuth 2.0 para apps web](https://developers.google.com/identity/protocols/oauth2/web-server),
[vencimiento de refresh tokens](https://developers.google.com/identity/protocols/oauth2),
[verificación de alcances sensibles](https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification),
[requisitos](https://support.google.com/cloud/answer/13464321).

### 2.5 Acceso a la Google Ads API

**El developer token ya no hace falta:** Google lo retiró el 9 de septiembre de 2026 y el nivel de acceso queda en
el proyecto de Google Cloud. En **Google Ads API → Descripción general** (dentro de la consola de Cloud) pide el
nivel **Explorer** (aprobación automática, hasta 2.880 operaciones al día en cuentas reales) o **Basic** (requiere
la verificación de la marca; se revisa en minutos). Con el nivel **Test** solo funcionan cuentas de prueba.
La plataforma usa la **Google Ads API v26** (la vigente; la v21 ya no existe).

Fuentes: [developer token](https://developers.google.com/google-ads/api/docs/api-policy/developer-token),
[versiones y fechas de cierre](https://developers.google.com/google-ads/api/docs/sunset-dates),
[Data Manager API: acceso](https://developers.google.com/data-manager/api/get-started/set-up-access).

### 2.6 Google Sheets: elegir una hoja que ya existe (opcional, 0.90.0)

Con la **Google Sheets API** habilitada y el alcance `drive.file` de 2.2, los negocios ya guardan en hojas nuevas que crea la
app. Para que además elijan una que ya tienen en su Google, la plataforma necesita una clave de API, una sola vez:

1. **APIs y servicios → Biblioteca:** habilita **Google Picker API** y **Google Drive API**.
2. **APIs y servicios → Credenciales → Crear credenciales → Clave de API.** Cópiala.
3. Abre esa clave y limítala. En **Restricciones de aplicaciones** elige **Sitios web** y agrega `https://growth.imagina.cloud/*` y
   `https://docs.google.com/*` (desde ahí muestra Google su ventana: sin esa dirección no abre). En **Restricciones de API**
   elige **Restringir clave** y marca **Google Picker API**.
4. Pégala en Plataforma → Ajustes → Google, en «Clave de API para elegir una hoja». El **número del proyecto** sale solo del ID
   de cliente; si no aparece, está en **IAM y administración → Configuración**.

La clave viaja al navegador de quien elige una hoja (así funciona la ventana de Google): por eso se limita a esas direcciones.
No abre los archivos de nadie; eso lo hace el permiso que da cada persona. Mientras falte, a los negocios se les ofrece la hoja
nueva y no se les dice que falta algo. En el dominio propio de una agencia tampoco se ofrece: la clave solo sirve en la
dirección de la plataforma.

Fuentes: [Google Picker en la web](https://developers.google.com/workspace/drive/picker/guides/web-picker),
[alcances de Google Sheets](https://developers.google.com/workspace/sheets/api/scopes). Los nombres en español de los pasos 2 y 3
**[verificar en la consola]**.

> Cada cliente, en su Google Ads (no la plataforma): acepta los términos de Customer Match y los de las
> conversiones mejoradas, y crea las acciones de conversión del tipo correcto: **Sitio web** para compras,
> formularios y clics; **Importar → Clics** para el lead ganado. El selector de Conexiones solo ofrece las del tipo
> que sirve. Las audiencias se vuelven a subir solas cada 180 días, porque Google borra a quien no se renueva en 540.

---

## 3. TikTok for Business

**Antes:** TikTok solo acepta empresas. El perfil de desarrollador pide un **correo del dominio de la empresa** (no
Gmail ni temporales) y un **sitio web público de la empresa en ese mismo dominio**, con el producto y la empresa
visibles sin iniciar sesión. No aprueba personas ni desarrolladores individuales.

1. Entra a [business-api.tiktok.com/portal](https://business-api.tiktok.com/portal) y haz clic en **Become a
   Developer**. Correo de la empresa → **Send Code** → pega el código. Tipo: **Technology Company**. Nombre de la
   empresa, sitio web (el del correo), ubicación del equipo de desarrollo y, en «cómo usarás la API», una descripción
   concreta (por ejemplo: «Plataforma de marketing para tiendas en LATAM: envía conversiones del sitio con la Events
   API, sincroniza audiencias de clientes y lee el gasto de las campañas»). TikTok responde en **3 días hábiles**.
2. Con el perfil aprobado: **Create an App**. Nombre, descripción (usos y que la usan los clientes de la plataforma,
   cada uno con su cuenta), **Advertiser redirect URL** `https://growth.imagina.cloud/oauth/tiktok/callback` y en
   **Scope of permission** marca:
   - **Ad Account Management → Ad Account Information** (leer los anunciantes autorizados).
   - **Pixel Management → Pixel Management** (leer los píxeles).
   - **Measurement → Report Conversion Event** (Events API).
   - **Audience Management → Create and Update Custom Audiences** (audiencias).
   - **Reporting → Consolidated Report** (gasto).
3. **Confirm** envía la app a revisión: **2 a 3 días hábiles** según TikTok. Ve el estado en **My Apps → Verification
   Status**; si la rechazan, se edita y se envía otra vez.
4. Copia el **App ID** y el **Secret** a Plataforma → Ajustes → TikTok.

**Pruebas:** desde el **1 de diciembre de 2026** TikTok ya no tiene cuentas sandbox. Se prueba con una cuenta de
anuncios real de prueba y el **código de prueba** del Administrador de eventos (Probar eventos), que se pega en el
destino de Medición.

**Lo que hace el cliente:** **Conectar con un clic** → elige sus cuentas de anuncios → **Confirm** → **Send Code**
(TikTok manda un código al correo de la cuenta de anuncios) → lo pega. Debe ser **administrador u operador** del
anunciante; con otro rol TikTok responde «sin permiso» (40001). Después elige el anunciante y el píxel.

**Cómo funciona por dentro (API v1.3, revisado en diciembre de 2026):**
- El canje es en `/oauth2/access_token/` con el `auth_code`, que dura **1 hora y sirve una vez**. El token no vence
  hasta que se revoca (`/oauth2/revoke_token/`). La revisión diaria solo pide volver a conectar con los códigos de
  token vencido o inválido (40102, 40104, 40105, 40106); un límite de peticiones (40100, 40016, 40133) se reintenta.
- **Eventos:** Events API (`/event/track/`) con el mismo nombre de evento que el píxel, para que TikTok deduplique
  (`event_source_id` + `event` + `event_id`). Se siguen mandando `CompletePayment` y `SubmitForm`: TikTok los renombró
  a `Purchase` y `Lead`, pero acepta los nombres de antes sin fecha de fin.
- **Audiencias:** con la API de archivos de clientes (`dmp/custom_audience/file/upload/`, `create/` y `update/` con
  `APPEND` o `REMOVE`), que es la que TikTok indica para anunciantes directos. La Streaming API (`segment/*`) es solo
  para socios aprobados. TikTok necesita **al menos 1.000 personas reconocidas**, permite **24 cambios por audiencia
  en 24 horas**, de a uno, y tarda **hasta 48 horas** en procesar.
- **Gasto:** `/report/integrated/get/` por anuncio y día, de a **30 días** por consulta (el máximo por día) y con los
  anuncios borrados (`ad_status` = `STATUS_ALL`).
- Un destino pegado a mano necesita el token de la **API de marketing** para audiencias y gasto; el token del
  Administrador de eventos solo sirve para los eventos.

Fuentes: [registrarse como desarrollador](https://business-api.tiktok.com/portal/docs?id=1738855176671234),
[crear la app](https://business-api.tiktok.com/portal/docs?id=1738855242728450),
[autorización](https://business-api.tiktok.com/portal/docs?id=1738373141733378),
[token](https://business-api.tiktok.com/portal/docs?id=1738373164380162),
[permisos](https://business-api.tiktok.com/portal/docs?id=1753986142651394),
[códigos de retorno](https://business-api.tiktok.com/portal/docs?id=1737172488964097),
[archivos de clientes frente a Streaming](https://business-api.tiktok.com/portal/docs?id=1739566528222210),
[informe sincrónico](https://business-api.tiktok.com/portal/docs?id=1740302848100353),
[eventos estándar](https://business-api.tiktok.com/portal/docs?id=1771101186666498),
[deduplicación](https://business-api.tiktok.com/portal/docs?id=1771100965992450),
[cambios que rompen](https://business-api.tiktok.com/portal/docs?id=1883396880376834) y
[eventos renombrados](https://ads.tiktok.com/help/article/how-to-adopt-tiktoks-updated-standard-events).

---

## 4. Lo que ve el cliente

- **Configuración → Conexiones** (`/w/<espacio>/conexiones`): una tarjeta por proveedor con su estado, la cuenta
  conectada, para qué sirve y qué la usa, y los botones **Conectar con un clic**, **Elegir cuentas**,
  **Comprobar** y **Desconectar**.
- **Canales → WhatsApp → Conectar WhatsApp con un clic:** abre la ventana de Meta; si el número ya está en la app
  de WhatsApp Business, el cliente lo elige ahí y la sigue usando.
- **Medición** y **Canales → Messenger / Instagram** llevan a Conexiones; los campos para pegar los datos a mano
  siguen ahí.
- **Agenda → Personas → Conectar Google** usa la misma app de Google; **Conectar Microsoft**, la de §7. Cada persona
  conecta uno. En el servicio en línea se elige **Google Meet** (necesita Google) o **Microsoft Teams** (necesita
  Microsoft).

---

## 5. Dónde se pega cada dato

Todo va en **Plataforma → Ajustes** (en el menú, en el grupo de la agencia y la plataforma; solo para quien administra la plataforma
y con la verificación en dos pasos). Se guarda con **Guardar** en cada sección y se usa enseguida, sin reiniciar nada.

| Lo que copiaste | Sección | Campo |
|---|---|---|
| Identificador de la app de Meta (1.2) | Meta | Identificador de la app |
| Clave secreta de la app de Meta (1.2) | Meta | Clave secreta de la app |
| Token del webhook (1.7) | Meta | Token de verificación del webhook («Generar» y «Copiar») |
| ID de la configuración de WhatsApp (1.5 a) | Meta | Configuración de WhatsApp con un clic |
| ID de la configuración de anuncios y mensajes (1.5 b) | Meta | Configuración de anuncios y mensajes |
| ID de cliente de Google (2.3) | Google | ID de cliente |
| Secreto del cliente de Google (2.3) | Google | Secreto del cliente |
| Clave de API de Google (2.6, opcional) | Google | Clave de API para elegir una hoja |
| Número del proyecto de Google (2.6), solo si no sale del ID de cliente | Google | Número del proyecto |
| App ID de TikTok (3) | TikTok | App ID |
| Secret de TikTok (3) | TikTok | Secret |
| Id. de aplicación (cliente) de Microsoft (7) | Microsoft | ID de la aplicación (cliente) |
| Valor del secreto de cliente de Microsoft (7) | Microsoft | Secreto de cliente |
| Client ID de LinkedIn (8) | LinkedIn | Client ID |
| Primary Client Secret de LinkedIn (8) | LinkedIn | Client Secret |

Los secretos se guardan cifrados y no se vuelven a mostrar: el panel solo dice si están y sus últimos 4 caracteres.
Si una instalación anterior los tenía en el `.env` del servidor (`IGR_META_*`, `IGR_GOOGLE_*`, `IGR_TIKTOK_*`), siguen
sirviendo de respaldo y el panel dice «Valor del servidor»; lo que guardes en el panel manda. Las versiones de las API
(Graph v27.0, Embedded Signup v5, Google Ads v26) vienen fijadas en cada versión de la plataforma y se actualizan con
el botón de Actualizaciones. El developer token de Google Ads ya no se exige (2.5); si Google te lo pide, va en Ajustes
→ Google.

Abre **Conexiones** en el panel: cada tarjeta debe decir «Sin conectar» (lista para usar) en lugar de «No
disponible». Prueba primero con tus propias cuentas.

---

## 6. Si algo falla

| Lo que ves | Qué revisar |
|---|---|
| «No disponible» y «Falta: …» | Falta ese dato en Plataforma → Ajustes (el enlace «Configurarla en Plataforma → Ajustes» de la tarjeta lleva a la sección). |
| Meta dice «URL bloqueada» o «redirect_uri no coincide» | El URI de 1.4 debe ser exacto (https, sin barra final) y el modo estricto exige que coincida letra por letra. |
| La ventana de WhatsApp se cierra sin conectar | El dominio no está en «Dominios permitidos» y «URI de redireccionamiento válidos», o el navegador bloquea ventanas emergentes. |
| Google dice «Esta app no está verificada» | La verificación de 2.4 sigue en curso; mientras tanto solo entran usuarios de prueba (y sus tokens vencen a los 7 días). |
| Las conexiones de Google se caen cada semana | La app de Google sigue en «Prueba»: pásala a «En producción» (2.2). |
| WhatsApp conectado pero no llegan los mensajes a la bandeja | Webhook de 1.7 sin suscribir o la clave secreta de Ajustes → Meta distinta a la de la app. |
| En coexistencia no aparece lo que el negocio escribe desde el celular ni el historial | Faltan `smb_message_echoes`, `history` o `smb_app_state_sync` en 1.7. La copia del historial y de los contactos se pide una sola vez: si pasaron más de 24 h, el cliente tiene que desconectar y volver a conectar. Si Conexiones dice que no se compartió el historial, el cliente lo apagó en la app. |
| En un número contesta otro asistente (por ejemplo, el agente de IA de Meta) y esos chats no se ven en la bandeja | Faltan `standby` o `messaging_handovers` en 1.7, o el negocio no dejó que las herramientas en espera vean esos chats (Meta Business Suite → Configuración → Cuentas de WhatsApp → Más → Enrutamiento de conversaciones). |
| Lo que el equipo responde desde Messenger o Meta Business Suite no aparece en el chat y la IA sigue contestando | Falta `message_echoes` en el objeto `page` del webhook de la app (1.7). Las páginas ya conectadas se suscriben solas cada hora (`igr:messenger:echoes`), pero Meta solo avisa si la app también tiene el campo. En Instagram basta `messages`. |
| Llegan correos de «vence el…» o «Vuelve a conectar» | El acceso tiene fecha de vencimiento (por ejemplo, la configuración de 1.5 con token de 60 días) o el proveedor lo invalidó: el cliente usa «Reconectar» en el Inicio o en Conexiones. |
| «Meta no terminó la conexión» al volver de la ventana de WhatsApp | Hasta la 0.69.1 pasaba siempre con la ventana v5 (la cuenta llega en `messaging_account_ids`, no en `waba_id`): actualiza a la 0.69.2 o más nueva. Si se repite, el Registro de actividad del negocio muestra `connection.whatsapp_failed` con el motivo. |
| La ventana de WhatsApp muestra un error con código | 2655111: la app no tiene **acceso avanzado** a `whatsapp_business_management` y `whatsapp_business_messaging` (1.3). 2655093 o «ya se comparte con un socio»: la cuenta de WhatsApp está con otro proveedor; el cliente lo desconecta y vuelve a intentar. 3441107 o 3441126 («La app de este socio aún no se configuró para conectar números de la app de WhatsApp Business»): la app no tiene todavía el **acceso avanzado** de 1.3; sin él se conectan números normales de quien tiene un rol en la app, pero no los de la app de WhatsApp Business. 3441091: la cuenta la factura otro socio (línea de crédito). 3441067 / 3441090: el número está en otra cuenta o en otro portafolio. Lista completa: [errores de Embedded Signup](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/errors). |
| Un número no aparece en la ventana de WhatsApp | La ventana solo muestra los números del **«Portafolio comercial»** elegido arriba: elegir el de ese número. El portafolio **dueño de la app de Meta** sale en gris («Esta cuenta comercial de Meta posee la app»): Meta no lo deja conectar con un clic, así que sus números se conectan a mano en Ajustes → Canales → WhatsApp → «Conectar con los datos de mi cuenta», con el token de un usuario del sistema de ese portafolio. «Use a display name with a virtual number» crea un número nuevo; no sirve para uno que ya existe. Un número que está en la **app de WhatsApp Business** del celular no sale en la lista: se elige «Ingresar un nuevo número», se escribe y se confirma en la app (versión 2.24.17 o más nueva); en la v5 esa opción viene activada. |
| No se pueden conectar más clientes por WhatsApp esta semana | Meta deja conectar hasta 10 cuentas nuevas cada 7 días; sube a 200 con la verificación del negocio, la revisión de la app y la verificación de acceso (1.1 y 1.3). Como proveedor de tecnología, cada cliente agrega su medio de pago en su cuenta de WhatsApp. |
| «Meta no activó el número… PIN» | El número tiene verificación en dos pasos con otro PIN: el cliente la quita en el Administrador de WhatsApp y usa «Reintentar». |
| Messenger: «No autorizaste ninguna página» o «Meta no entregó tus páginas» | Quien conecta no marcó la página en la ventana de Meta o no es administrador de la página: «Volver a conectar Meta» y marcarla. Si dice que faltan permisos, agrega `pages_show_list`, `pages_manage_metadata` y `pages_messaging` a la configuración b) de 1.5. Sin acceso avanzado (1.6), solo conectan las personas con un rol en la app. |
| Instagram: «faltan los permisos de Instagram» | `instagram_basic` e `instagram_manage_messages` en la configuración b) de 1.5, y la cuenta profesional de Instagram vinculada a la página en Meta Business Suite. Messenger funciona igual. |
| Meta: «Anuncios: falta el permiso» (antes, «(#200) Missing Permissions») | Agrega `ads_management`, `ads_read` y `business_management` a la configuración b) de 1.5; el cliente vuelve a conectar y marca su cuenta publicitaria. Sin acceso avanzado a esos permisos (1.6), solo funciona con personas con un rol en la app. Messenger e Instagram no lo necesitan. **[verificar en el panel]** |
| Agenda: «No ve su disponibilidad» junto a una persona | Al conectar su calendario desmarcó la casilla de ver la disponibilidad (Google deja desmarcar cada permiso). Vuelve a conectar y deja todas marcadas; mientras tanto la agenda puede ofrecer horas encima de sus reuniones. |
| Google: «La API … no está activada en el proyecto» | Habilítala en 2.1. Se reintenta sola. |
| Plataforma → Instalación dice que falta activar «Google Sheets API» (0.90.0) | Habilítala en 2.1. Al negocio no se le pide nada; lo pendiente se guarda y sale solo en unos minutos. |
| La ventana para elegir una hoja no abre o dice que la clave no es válida (0.90.0) | La clave de 2.6 está limitada a otras direcciones o a otra API: revisa las dos direcciones y que tenga «Google Picker API». El cambio tarda unos minutos. |
| Google: «no aceptó los términos de Customer Match o de las conversiones mejoradas» | Los acepta el cliente en su Google Ads: Herramientas → Administrador de públicos (Customer Match) y Objetivos → Configuración → Conversiones mejoradas. |
| Google: «Esa acción de conversión no es del tipo que Google acepta» | Compras, formularios y clics van a una acción de **Sitio web**; el lead ganado, a una de **Importar → Clics**. El cliente la crea en Google Ads → Objetivos → Conversiones y la elige otra vez. |
| Google: «La acción de conversión es muy nueva» | Google tarda unas horas en aceptar una acción recién creada. Se reintenta sola. |
| Google: «Google pide una confirmación» al guardar Analytics | La propiedad no tiene confirmado el aviso de recolección de datos: el cliente marca la casilla y guarda. Si dice que falta el rol Editor, lo pide en esa propiedad o lo confirma en Analytics → Administrar → Recopilación de datos. |
| Google muestra «Error 403: access_denied» y no vuelve al panel | La app está en «Prueba» y esa cuenta no es usuario de prueba: pásala a «En producción» (2.2) o agrega la cuenta en Público → Usuarios de prueba. |
| Google muestra «Error 400: redirect_uri_mismatch» y no vuelve al panel | Falta `https://growth.imagina.cloud/oauth/google/callback` en el cliente OAuth (2.3), exacto. |
| La agenda o Conexiones dicen el código `invalid_client` o `deleted_client`, o «La app de Google de la plataforma no es válida» | El secreto de Plataforma → Ajustes → Google no es el del cliente de 2.3, o Google borró el cliente: cópialo otra vez o restáuralo (2.3). Las conexiones de los clientes **no** se vencen por esto: se reintentan solas cuando quede bien. |
| … `invalid_scope` | Un alcance pedido no está en 2.2 (Acceso a los datos). Una API sin habilitar no da este error: da «La API … no está activada». |
| … `admin_policy_enforced` | El Google Workspace del cliente bloquea apps externas: su administrador la permite en Consola de administración → Seguridad → Controles de API. |
| … `no_refresh_token` | Google ya había dado acceso antes: el cliente quita Imagina Growth en myaccount.google.com/permissions y vuelve a conectar. |
| Una conexión vieja de Google se cae sola al conectar otra con la misma cuenta | Google guarda hasta 100 accesos por cuenta para la misma app y borra el más viejo sin avisar. Pasa con la cuenta de una agencia conectada a muchos negocios: usa otra cuenta de Google en algunos. |
| GA4: «La prueba no revisa el secreto de la API» | Google no valida el secreto en la prueba. Confírmalo en GA4 → Informes → Tiempo real después de una visita. |
| GA4: «no recibe eventos de hace más de 72 horas» | Un evento que esperó más de 3 días (sitio sin conexión, cola detenida) ya no entra a GA4. Los demás destinos sí lo reciben. |
| TikTok: «El código de TikTok venció o ya se usó» (40110) | El código dura 1 hora y sirve una vez: el cliente vuelve a conectar sin demorarse en la ventana de TikTok. |
| TikTok: «El App ID o el Secret de TikTok no coinciden» (40101 o 40113) | Cópialos otra vez de My Apps → la app → Basic Information a Plataforma → Ajustes → TikTok. |
| TikTok: «todavía no aprueba el perfil de desarrollador» (40124) | El perfil de 3, paso 1 sigue en revisión (3 días hábiles). |
| TikTok: «sin permiso» (40001) | Quien conectó no es administrador u operador del anunciante, o falta ese permiso en «Scope of permission» (3, paso 2). |
| TikTok: «no aceptó el token de acceso» (40102, 40105…) | El acceso se revocó: el cliente vuelve a conectar. Si el destino se pegó a mano, genera otro token. |
| TikTok: la audiencia dice «necesita al menos 1.000 personas» | TikTok no crea audiencias más pequeñas. Se reintenta sola en cada sincronización, cuando el grupo crezca. |
| Microsoft: «AADSTS50011» o «la dirección de respuesta no coincide» | Falta `https://growth.imagina.cloud/oauth/microsoft/callback` como URI de redirección **Web** en la app (7, paso 2), exacto. |
| Microsoft: «AADSTS50194» o «no está configurada como multiinquilino» | La app quedó para un solo inquilino: en Tipos de cuenta compatibles elige «Cualquier inquilino de Entra ID + cuentas personales» (7, paso 1) o pon `AzureADandPersonalMicrosoftAccount` en el Manifiesto. |
| Microsoft: «Se necesita la aprobación del administrador» (AADSTS90094 o 65001) | La empresa de esa persona no deja aprobar apps de editores sin verificar. La agenda muestra el enlace para su administrador (7, «La aprobación del administrador»), o verificas la app (7, paso 6). |
| Microsoft: `invalid_client`, «AADSTS7000215» o «AADSTS7000222» | El secreto de Plataforma → Ajustes → Microsoft no es el **Valor** (no el Id.) o ya venció: crea otro (7, paso 4). Las conexiones siguen; la agenda vuelve a copiar citas sola. |
| Microsoft: «no tiene un buzón de Outlook en la nube» | La cuenta no tiene Exchange Online (sin licencia o con el buzón en un servidor propio). Conecta otra cuenta (7, «Lo que necesita la persona»). |
| LinkedIn: «The redirect_uri does not match the registered value» | Falta `https://growth.imagina.cloud/oauth/linkedin/callback` en «Authorized redirect URLs» (8, paso 3), exacto. |
| LinkedIn: «Scope "…" is not authorized for your application» | Ese producto todavía no está aprobado en la app (8, paso 2; Community Management API se aprueba primero en otra app). La conexión se repite sola sin ese permiso y la tarjeta del cliente dice qué falta; sin Advertising API no conecta. |
| LinkedIn: la tarjeta del cliente dice «Falta» en un producto | LinkedIn lo aprobó después de que el cliente conectó, o la plataforma pide permisos nuevos: el cliente pulsa «Volver a conectar» en la tarjeta de LinkedIn. |
| LinkedIn: los leads no llegan al momento | El Client Secret de Plataforma → Ajustes → LinkedIn no es el de la app, o Cloudflare bloquea el GET con el que LinkedIn comprueba la dirección cada 2 horas (8, paso 5). Sin webhook los leads llegan igual, cada 10 minutos. |
| LinkedIn: «Tu usuario de LinkedIn no tiene acceso a esto» | A quien conectó le falta el rol en la página vinculada a la cuenta publicitaria (8, «Lo que necesita el cliente»). Volver a conectar no lo arregla. |
| LinkedIn: «LinkedIn no deja más consultas hoy» en Comentarios | La app tiene el nivel Development de Community Management API (500 consultas al día). Pide el Standard (8, paso 2); mientras tanto sube `IGR_LINKEDIN_COMMENTS_MINUTES`. |
| LinkedIn: «ya no acepta la versión … de su API» | Sube `IGR_LINKEDIN_VERSION` en el `.env` del servidor a la versión vigente (AAAAMM). |
| La persona dice «Sin Teams» en la agenda | Su cuenta de Microsoft no crea reuniones de Teams (cuenta personal o sin licencia de Teams). La cita va a su calendario igual, sin enlace. |

---

## 7. Microsoft (calendario de Outlook y Microsoft Teams para la agenda)

Revisado en diciembre de 2026 contra la documentación de Microsoft (0.69.7). Entra cambió de nombre varios menús: si
no ves uno, busca el nombre en inglés que va entre paréntesis.

1. Entra a [entra.microsoft.com](https://entra.microsoft.com) con una **cuenta de trabajo** de tu empresa (no una
   personal: con una personal no se puede verificar la app después) → **Entra ID → Registros de aplicaciones
   (App registrations) → Nuevo registro.** Nombre: «Imagina Growth». En **Tipos de cuenta compatibles** elige
   «Cualquier inquilino de Entra ID + cuentas personales de Microsoft» (*Any Entra ID Tenant + Personal Microsoft
   accounts*). Pulsa **Registrar**.
2. **Autenticación (Authentication) → Agregar URI de redirección → Web** y pega
   `https://growth.imagina.cloud/oauth/microsoft/callback`, exacto. Sirve para conectar y para la aprobación del
   administrador. Revisa en **Manifiesto** que `signInAudience` diga `AzureADandPersonalMicrosoftAccount`.
3. En **Información general** copia el **Id. de aplicación (cliente)** a Plataforma → Ajustes → Microsoft.
4. **Certificados y secretos → Nuevo secreto de cliente.** Microsoft recomienda menos de 12 meses y no deja más de
   24. Copia el **Valor** (no el Id. del secreto) a Plataforma → Ajustes → Microsoft → Secreto de cliente y anota
   cuándo vence. Una app que acepta cuentas personales tiene **como máximo dos secretos**: para cambiarlo, borra el
   viejo después de pegar el nuevo. Si vence, la agenda deja de copiar citas y el registro dice
   `igr.connections.microsoft_app_invalid`; las conexiones no se pierden.
5. **Permisos de API → Agregar un permiso → Microsoft Graph → Permisos delegados:** `openid`, `email`,
   `offline_access`, `User.Read` y `Calendars.ReadWrite`. Ninguno pide la aprobación de un administrador, pero
   muchas empresas solo dejan que sus empleados aprueben apps de **editores verificados** (paso 6) y las demás
   exigen la aprobación de su administrador (abajo).
6. **Personalización de marca y propiedades (Branding & properties):** logo, URL de la página de inicio, de
   privacidad y de términos, y el **dominio del editor** (el de tu empresa, verificado por DNS en Entra ID →
   Nombres de dominio personalizados; no sirve `*.onmicrosoft.com`). Luego **verificación del editor**: pide el
   **Partner One ID** de la cuenta global (PGA) de tu empresa en el Microsoft AI Cloud Partner Program, ya
   verificada; quien la hace necesita el rol Administrador de aplicaciones (o de aplicaciones en la nube) en Entra
   y Administrador de CPP (o de la cuenta) en el Partner Center, e iniciar sesión con MFA. Con eso la ventana de
   Microsoft muestra el sello azul.

**La aprobación del administrador.** Si una empresa no deja aprobar la app a sus empleados, la persona ve «Se
necesita la aprobación del administrador» y, al volver, la agenda le muestra el enlace para su administrador. Su
administrador (global, de aplicaciones en la nube o de aplicaciones) lo abre con su cuenta de trabajo y pulsa **Aceptar**; o lo aprueba en Entra ID → Aplicaciones
empresariales → Imagina Growth → Permisos → **Conceder consentimiento de administrador**. El enlace es
`https://login.microsoftonline.com/organizations/v2.0/adminconsent?client_id=…&scope=https://graph.microsoft.com/User.Read https://graph.microsoft.com/Calendars.ReadWrite&redirect_uri=…/oauth/microsoft/callback&state=igr_admin_consent`
y vuelve a una página de la plataforma que dice si quedó aprobada.

**Lo que necesita la persona de la agenda.** Un buzón de Outlook en la nube: Microsoft 365 de trabajo o escuela con
licencia de Exchange Online, o una cuenta de Outlook.com. Un buzón en un servidor propio de la empresa no sirve
(Graph dejó de atenderlos en julio de 2023): la agenda lo dice al conectar. Teams solo sale de cuentas de trabajo
con Teams; si la empresa tiene la sala de espera, el cliente entra después de que la persona lo admita.

La plataforma usa OAuth 2.0 con PKCE en `login.microsoftonline.com/common` y Microsoft Graph v1.0: crea, mueve y
borra el evento de cada cita (`/me/events`, con `isOnlineMeeting` y `teamsForBusiness` cuando el servicio pide
Teams), lee lo ocupado (`/me/calendarView`) y al conectar revisa el calendario (`/me/calendar`). Microsoft cambia el
refresh token en cada renovación y lo vence a los 90 días sin usarse (AADSTS700082): la revisión diaria lo renueva y
guarda el nuevo. Al cambiar de calendario (de Google a Outlook o a otra cuenta), las citas futuras se copian al nuevo.
Fuentes: [registrar una app](https://learn.microsoft.com/entra/identity-platform/quickstart-register-app),
[URI de redirección](https://learn.microsoft.com/entra/identity-platform/how-to-add-redirect-uri),
[secretos](https://learn.microsoft.com/entra/identity-platform/how-to-add-credentials),
[aprobación del administrador](https://learn.microsoft.com/entra/identity-platform/v2-admin-consent),
[conceder la aprobación](https://learn.microsoft.com/entra/identity/enterprise-apps/grant-admin-consent),
[verificación del editor](https://learn.microsoft.com/entra/identity-platform/publisher-verification-overview),
[códigos AADSTS](https://learn.microsoft.com/entra/identity-platform/reference-error-codes),
[crear un evento](https://learn.microsoft.com/graph/api/user-post-events).

**[verificar con la app real]** El comportamiento de Teams con cuentas personales y la sala de espera se confirman con
una cuenta real.

---

## 8. LinkedIn (leads de formularios, conversiones y comentarios de la página)

Necesitas una **página de empresa** de LinkedIn de tu agencia y ser administrador de ella.

1. **Crear la app.** Entra a [linkedin.com/developers/apps](https://www.linkedin.com/developers/apps) → **Create app**.
   - **App name:** «Imagina Growth» (lo ve el cliente al conectar).
   - **LinkedIn Page:** tu página de empresa.
   - Logo, privacidad y **Create app**.
   - En **Settings → Verify**, manda el enlace a un administrador de la página para que la verifique.
2. **Pedir los productos.** Pestaña **Products** → **Request access**:

   | Producto | Para qué | Permisos que da |
   |---|---|---|
   | **Advertising API** | Listar las cuentas publicitarias y las páginas (sin este no conecta) | `r_ads`, `r_organization_admin`, `rw_organization_admin`, `r_organization_social` |
   | **Lead Sync API** | Leads de los formularios | `r_marketing_leadgen_automation`, `r_ads` |
   | **Conversions API** | Conversiones a LinkedIn Ads | `rw_conversions`, `r_ads` |
   | **Community Management API** | Leer y contestar los comentarios de la página desde «Comentarios» | `r_organization_social_feed`, `w_organization_social_feed`, `rw_organization_admin`, `r_organization_social` |

   No hay casillas de permisos que marcar: cada producto aprobado concede los suyos y la plataforma los pide al
   conectar. **Community Management API no se pide en esta app al principio**
   ([FAQ de LinkedIn](https://learn.microsoft.com/linkedin/marketing/community-management/community-management-overview)):
   - LinkedIn solo da el nivel Development a una **app nueva sin otros productos**. Crea una segunda app con la misma
     página y pídela ahí (500 consultas al día para toda la app).
   - Cuando la aprueben, en esa segunda app pide el nivel **Standard** con un video de la integración.
   - Con el Standard aprobado, pide Community Management API en la app del paso 1 y escribe el Client ID de la
     segunda en el formulario. En Plataforma → Ajustes solo va la app del paso 1.
3. **Dirección de vuelta.** Pestaña **Auth** → **OAuth 2.0 settings** → **Authorized redirect URLs for your app** →
   lápiz → **Add redirect URL** → pega `https://growth.imagina.cloud/oauth/linkedin/callback` → **Update**.
4. **Client ID y secreto.** Pestaña **Auth** → **Application credentials**: copia **Client ID** y **Primary Client
   Secret** a **Plataforma → Ajustes → LinkedIn** → **Guardar**.
5. **Webhook de los leads: no se crea en el portal.** Lead Sync no usa la pestaña «Webhooks».
   - Cuando el cliente pulsa «Recibir sus leads», la plataforma suscribe su cuenta publicitaria a
     `https://growth.imagina.cloud/webhooks/linkedin/leads` por la API (`leadNotifications`).
   - LinkedIn la comprueba con un GET firmado con el Client Secret del paso 4 y la vuelve a comprobar cada 2 horas:
     no la bloquees en Cloudflare ni en el firewall. Desde el 16 de marzo de 2026 solo avisa a direcciones comprobadas.
   - Sin webhook los leads llegan igual: se revisan cada 10 minutos.
6. **Comentarios de la página** (cuando la app del paso 1 tenga Community Management API). La plataforma revisa la
   página que eligió el cliente cada 5 minutos, sin webhook (`IGR_LINKEDIN_COMMENTS_MINUTES` en el `.env` para
   cambiarlo). Si LinkedIn agota el cupo del día, la revisión se pausa sola hasta la medianoche UTC.

**Lo que necesita el cliente en LinkedIn:**
- **Leads:** un rol en la cuenta publicitaria (cualquiera) y en la página vinculada a ella: Administrador, Gestor de
  formularios de leads, Curador, Administrador de contenido o Analista. Sin el rol de la página, LinkedIn responde 401
  y la plataforma lo dice así (no pide volver a conectar).
- **Conversiones:** administrador de facturación, gestor de la cuenta, de campañas o de creatividades (Visor no
  alcanza). Y en Campaign Manager, el **seguimiento mejorado de conversiones** encendido: sin él los clics no traen
  `li_fat_id` y LinkedIn cruza menos ventas **[verificar el menú]**.
- **Comentarios:** administrador de la página de empresa.

**Mientras LinkedIn aprueba:**
- Con solo **Advertising API** el cliente ya conecta y elige su cuenta y su página.
- Cada producto sin aprobar sale como «Falta» en la tarjeta de LinkedIn del cliente; lo demás funciona.
- Cuando LinkedIn lo apruebe, el cliente pulsa **Volver a conectar**. Las conexiones hechas antes de la 0.69.7 también
  necesitan volver a conectar para los comentarios (faltaban `rw_organization_admin` y `r_organization_social`).
- LinkedIn no publica un plazo de aprobación **[verificar]**.

La plataforma usa OAuth 2.0 de tres pasos (`/oauth/v2/authorization` y `/oauth/v2/accessToken`). El acceso dura 60
días y se renueva solo con el refresh token, que dura un año: una vez al año el cliente vuelve a conectar (se le
avisa antes). La versión de la API (`LinkedIn-Version`) es `IGR_LINKEDIN_VERSION` (202611 por defecto). LinkedIn
apaga cada versión al año y responde 426: entonces se sube esa variable en el `.env` del servidor, sin esperar una
versión de la plataforma.
Fuentes: [OAuth de tres pasos](https://learn.microsoft.com/linkedin/shared/authentication/authorization-code-flow),
[pedir acceso a los productos](https://learn.microsoft.com/linkedin/marketing/increasing-access),
[Lead Sync](https://learn.microsoft.com/linkedin/marketing/lead-sync/leadsync),
[Conversions API](https://learn.microsoft.com/linkedin/marketing/integrations/ads-reporting/conversions-api),
[validación del webhook](https://learn.microsoft.com/linkedin/shared/api-guide/webhook-validation).
