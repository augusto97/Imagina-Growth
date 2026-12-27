# Guías paso a paso de las conexiones (lote 0.3.0)

Quien configura la plataforma ya no tiene que salir del panel para saber qué hacer en la consola de cada proveedor. Cada
sección de **Plataforma → Ajustes** que pide credenciales de un tercero trae una **«Guía paso a paso»**, y cada tarjeta
de **Configuración → Conexiones** trae **«Antes de conectar»** para el cliente final. La guía completa para crear las apps
de Meta, Google, TikTok, Microsoft y LinkedIn sigue en [`guia-apps-oauth.md`](guia-apps-oauth.md): las guías del panel la resumen en pasos y
ponen a mano lo que hay que copiar.

## 1. Plataforma → Ajustes

Secciones con guía (las que tienen un secreto que no genera la plataforma; una prueba del hub lo exige):
**Correo de la plataforma, Amazon SES, Meta, Google, TikTok, Microsoft, LinkedIn, Inteligencia artificial, Cobros en línea
(0.74.0) y Monitoreo**. Registro y seguridad
(el token de `/health`) y Avisos en el celular (las llaves VAPID) no la necesitan: la plataforma genera esos valores. **Correo que entra**
(0.96.0) tampoco: la sección misma dice qué falta y trae lo que se copia (§1.3).

Cada guía muestra, en un panel arriba de los campos:

- **Para qué sirve** la sección y **cuánto toma** (sin contar las revisiones del proveedor).
- **Antes de empezar:** lo que hay que tener a mano (portafolio de Meta, dominio verificado, páginas legales, cuenta de AWS…).
- **Los pasos numerados**, en lenguaje simple, con los botones a la consola exacta (se abren en otra pestaña) y los
  **valores para copiar ya calculados por el hub**, cada uno con «Copiar» (las listas con «Copiar todo», una por línea).
- **El avance:** un paso queda «Listo» cuando los campos que llena están guardados (y su señal propia, si la tiene:
  Meta con al menos un número o cuenta conectados, SES con «Preparar ahora» en «Listo», la IA encendida con clave).
  Los pasos que solo se hacen en la consola del proveedor no tienen estado. La guía se abre sola mientras la sección no
  está lista y empieza plegada cuando ya funciona.
- **Si algo falla:** lo que se ve y cómo se arregla (por ejemplo, «wrong version number» → el cifrado no va con el puerto).
- **Cómo saber que funcionó:** la prueba que ya existe en el panel (enviar un correo de prueba, «Preparar ahora», la
  tarjeta de Conexiones que deja de decir «No disponible», una pregunta en «Pregúntale a tus datos»).

**Valores que calcula el hub** (`App\Domain\Platform\Settings\SetupGuideValues`, en `GET /api/platform/settings` →
`sections[].info.guide`; nunca un secreto):

| Sección | Valores |
|---|---|
| Meta | URL del sitio, dominio, URI de redireccionamiento (`ConnectionProvider::Meta->callbackUrl()`), URL del webhook, campos del webhook de WhatsApp, del objeto Page (Messenger y `leadgen`) y del objeto Instagram, y los permisos de las dos configuraciones de Login for Business |
| Google | URL del sitio, URI de redireccionamiento, dominio autorizado (el dominio principal del panel: Google no acepta subdominios ahí), los alcances que pide el hub (`igr-connections.google.scopes`) si existe, la URI del cliente anterior de la agenda, `google_project` (0.81.0): el número del proyecto, sacado del ID de cliente (no se muestra; sirve para abrir la consola en ese proyecto, `guideHref`), y `picker_sites` (0.90.0): las dos direcciones que lleva la clave para elegir una hoja, la del panel y `https://docs.google.com/*`, donde Google abre su ventana |
| TikTok | «Advertiser redirect URL» |
| LinkedIn (0.66.0) | «Authorized redirect URLs» (`/oauth/linkedin/callback`), los cuatro productos que se piden (`LinkedInProvider::PRODUCTS`), los permisos y la URL del webhook de los leads (`/webhooks/linkedin/leads`) |
| Cobros en línea (0.74.0) | URL de los avisos de Mercado Pago y de PayPal (`/webhooks/cobros/{pasarela}`) y los eventos que se marcan en Mercado Pago («Pagos», «Planes y suscripciones» y, desde la 0.74.1, «Contracargos»). El webhook de PayPal lo crea el botón «Activar los avisos» |
| Correo que entra (0.96.0) | URL a la que avisa Amazon (`/webhooks/ses/inbound`), la **política de IAM** para recibir (en S3 y en SNS, únicamente lo que empieza por `igr-mail-`) y el **código del Worker** de Cloudflare (`hub/resources/mail/cloudflare-worker.js`) |
| Amazon SES | URL del webhook de SNS, configuration set, la **política de IAM** del usuario y la **declaración de la política del tema de SNS**, con la región guardada y la cuenta sacada del ARN del tema (`policies_complete = false` y `<región>`, `<cuenta>` mientras falten) |

Los campos de los webhooks de Messenger e Instagram de la guía son las mismas constantes que muestra el canal
(`SetupGuideValues::META_PAGE_FIELDS` sin `leadgen` y `META_INSTAGRAM_FIELDS` en `ChannelAccountPresenter`).

### 1.1 Copias de seguridad (0.81.0)

**Plataforma → Copias de seguridad** tiene sus propios pasos en `features/platform/BackupHelp.tsx`: `DriveGuide` (cinco pasos,
marcados con lo que ya se ve hecho), `S3Guide` (uno por servicio, con la política de IAM lista para Amazon) y `FixHelp`, «Cómo se
arregla» al lado de cada error (`docs/despliegue.md` §6.1).

**Regla para cualquier integración:** un error dice **qué** falta con su nombre exacto, **dónde** se cambia (con el enlace) y **qué
hacer después**. Se queda en la pantalla hasta que se resuelve: un aviso que se va en unos segundos no basta. Si el dueño del negocio
no lo puede arreglar, dice quién sí.

### 1.2 Cuando una prueba de Ajustes falla (0.81.0)

La prueba que falla (correo, «Preparar ahora» de SES, la IA y las pasarelas de cobro) trae **«Ver cómo se arregla»**: abre la guía de la
sección, aunque ya esté lista, en el problema que corresponde y lo resalta.

### 1.3 Correo que entra (0.96.0)

Lo que hay que hacer afuera son dos cosas: darle un permiso a la llave de Amazon y poner un registro en el DNS. Todo lo demás lo hace
**«Preparar ahora»**. La sección, en su orden:

1. **«Empieza por el subdominio»:** propone `entra.` más el dominio de la plataforma. Tiene que ser uno nuevo.
2. **Por dónde llegan:** Amazon SES u otro servicio (por ejemplo, Cloudflare).
3. **«Cómo va»,** un renglón por paso: la llave, la región, el subdominio, el dominio comprobado, dónde quedan al llegar, el aviso, a dónde
   avisa Amazon, la regla y el registro MX. Cada uno dice «Listo», «Falta», «No se pudo» o «En espera», y qué hacer:

| Lo que falta | Lo que dice |
|---|---|
| Un permiso | Cuál, con el nombre que le da Amazon (`s3:CreateBucket`), y abre la política completa para copiar. Se dicen todos los que falten de una vez |
| La región no recibe | Que ahí Amazon solo envía. En «Región donde se recibe» están las que sí, y puede ser distinta de la de envío |
| El dominio ya recibe correo | A dónde apunta hoy, y que se use un subdominio nuevo. No sigue: dejaría a alguien sin sus correos |
| El dominio sin comprobar | Los registros CNAME para copiar |
| El registro MX | Tipo, nombre y valor, cada uno con «Copiar» |

4. **Por otro servicio:** «Crear la dirección y el secreto» (se ven una sola vez), los pasos de Cloudflare con el código del Worker, cuándo
   llegó el último y, si llega uno con otra firma o con la hora mal, qué revisar.

Cuando está todo, dice «Los negocios ya pueden recibir correos aquí» y la función aparece en Conexiones. Si a nadie le llega nada, lo dice
ahí mismo en rojo, aunque los pasos estén bien. Los pasos largos y lo que se crea en Amazon están en `docs/despliegue.md` §8.1 y §8.2.

## 2. Configuración → Conexiones

Cada tarjeta (tu web, WhatsApp, Messenger, Instagram, correo, SMS, cobros, Meta, Google, TikTok, LinkedIn, Google Calendar y Google Sheets) tiene arriba
de su hoja un bloque **«Antes de conectar»**: lo que la persona necesita tener listo, el paso a paso corto, los botones al panel, lo
que conviene saber (WhatsApp no oficial) y **lo que suele fallar** con su arreglo: no ser administrador del Business
Manager o de la página, la cuenta publicitaria sin pago, el número todavía en la app normal de WhatsApp, el PIN de dos
pasos, la cuenta de Instagram que no es profesional o no permite el acceso a los mensajes, el dominio que no se verifica,
la cuenta de Google Ads bajo un administrador (MCC), los términos de Customer Match, etc.

**LinkedIn (0.66.0).** La guía de la app (seis pasos: crear la app y asociarla a la página, pedir los productos,
pegar la dirección de vuelta, registrar el webhook, pegar el Client ID y el secreto, y qué pasa mientras LinkedIn
aprueba) sale en Plataforma → Ajustes → LinkedIn y también en la hoja de la tarjeta de LinkedIn, solo para quien
administra la plataforma (`linkedinGuideSection` arma la sección con lo que da `GET connections`). El cliente ve
«Antes de conectar» (su rol en la cuenta publicitaria, ser administrador de la página para los comentarios, los
pasos y lo que suele fallar) y la lista de productos con «Activo» o «Falta». Pasos completos en
[`guia-apps-oauth.md`](guia-apps-oauth.md) §8.

### 2.1 Cómo se abre (0.81.0)

| La tarjeta | El bloque |
|---|---|
| Sin conectar o a medias (falta elegir cuentas, verificar el dominio…) | Abierto en los pasos |
| Con problemas, o con un intento de conexión que falló | Abierto como «Cómo arreglarlo», con lo que suele fallar primero |
| Conectada | Plegado |
| Google Sheets (0.90.0) | Plegado siempre, salvo que falle un intento de conexión: se conecta con un botón, y lo que le pasa a cada hoja lo dice esa hoja con el botón que lo arregla |

**El intento que falla se queda en pantalla.** Al volver de Meta, Google, TikTok, LinkedIn o Microsoft con un error, la hoja muestra un
aviso (`ConnectFailure`) que no se va solo, con el permiso o el dato que faltó, **quién lo arregla** y el botón que sigue:

| Quién | Ejemplo | Botón |
|---|---|---|
| La persona | Dejó una casilla sin marcar, el código venció | «Volver a conectar» |
| Quien administra las cuentas de su empresa | Google Workspace no deja conectar la app | «Copiar el mensaje», y el enlace a la Consola de administración |
| Quien administra la plataforma | La dirección de vuelta no está en la app | El cliente copia el mensaje; el administrador ve «Abrir los ajustes de…» y el enlace a la consola |
| El dueño del espacio de trabajo | Su rol no puede conectar cuentas | Lo dice en el aviso |

La agenda usa el mismo aviso para los calendarios. Un enlace vencido o abierto con otra sesión (`?conexion=invalida`) se explica en Conexiones.

**«Ver cómo se arregla»** sale al lado de cada error y abre la guía en ese problema: el canal con problemas (primero el problema del
proveedor, como `brevo_auth`, y después el común), la conexión vencida, el destino que no recibe, «Conectar WhatsApp con un clic», las
llaves de cobro que no sirven. En Medición, Audiencias y Leads de anuncios es un enlace a la tarjeta (`?tarjeta=google&ayuda=audiences`).

### 2.2 Fuera de Conexiones (0.81.0)

Usan el mismo formato y los mismos botones: **los webhooks** (`webhooks`: la prueba que falla deja en su tarjeta el código que respondió el
otro sistema), **el conector de Claude y ChatGPT** (`mcp`; desde la 0.90.0 se conecta en Agente con IA → Claude y ChatGPT) y **las acciones del agente** (`actions`, en el paso «Probar»).

**La clave de IA propia** (Ajustes → IA; `aiKey`) no lleva la guía de los cuatro proveedores a la vista (0.84.0): cada proveedor es una fila y,
al conectarlo, el formulario trae solo lo suyo (dónde se crea la clave, que la suscripción de Claude o ChatGPT no sirve y sus dos enlaces). «Lo
que suele fallar» sale cerrado y solo cuando la clave falló; un problema que es de un proveedor lleva `only` en `guides.json`.

### 2.3 El correo: recibir (0.96.0)

La tarjeta del correo tiene dos pestañas. **«Enviar»** es la de siempre, con su «Antes de conectar». **«Recibir»** no lleva ese bloque: la guía es el
asistente, que muestra solo los pasos del sitio donde está el buzón (`features/mailboxes`, textos en `email-in.json`).

| Dónde está | Todo el buzón | Solo una parte | Lo que se dice antes |
|---|---|---|---|
| **Gmail** | Configuración → «Ver todos los ajustes» → «Reenvío y correo POP/IMAP» → «Añadir una dirección de reenvío», confirmar con el botón que sale en la app y elegir «Reenviar una copia del correo entrante a…» | Un filtro con «Reenviarlo a»; la app da el texto del filtro | Gmail no reenvía lo que manda a spam |
| **Google Workspace** | Igual que Gmail | Igual | Quien administra puede tener apagado el reenvío: trae el mensaje para pedírselo |
| **Outlook.com o Hotmail** | Configuración → Correo → «Reenvío e IMAP» → «Habilitar reenvío» → «Guardar» | Una regla. Si deja elegir, «redirigir» y no «reenviar»: así se ve quién escribió | — |
| **Microsoft 365** | Configuración → Correo → «Reenvío» → «Habilitar reenvío» → «Guardar» | Igual que Outlook.com | Suele venir bloqueado: trae el mensaje para quien administra, con el enlace de Microsoft y el nombre exacto de la opción |
| **Otro** (hosting, Zoho…) | Donde se administra el correo, «Reenvío» o «Redirección», dejando una copia | — | Si manda un código para confirmar, está en «Otros correos» |

- **El código de Gmail** llega a la dirección nueva y sale en la pantalla con «Confirmar en Google». Si lo pidió una cuenta que no es la del
  negocio, lo dice en vez de invitar a confirmarlo.
- **La prueba** («Mándate un correo») dice qué pasó: funciona; se mandó directo a la dirección de la app y así no se probó nada; llegó a nombre
  del negocio y no de quien escribió (hay que usar «redirigir»); quedó en «Otros correos», o cayó en spam.
- **Si en dos minutos no llega nada,** salen las tres causas más comunes de ese sitio, de la más probable a la menos. En Microsoft 365, la primera es
  el bloqueo, con el rebote que la persona pudo recibir (`5.7.520 Access denied`).
- **Si dejan de llegar** donde llegaban casi todos los días, la tarjeta, el Inicio y un correo lo dicen, con lo que hay que revisar en ese sitio y
  «Probar ahora» (`docs/diseno/correo-que-entra.md` §2.1).

### 2.4 Los mensajes que guarda el servidor

El texto que queda en el canal, la conexión o la entrega (`ChannelFault::message`, `ErrorTranslator`, `AiKeyMessages`, las pasarelas)
sigue la misma regla: nombra el permiso como lo llama la empresa (`whatsapp_business_messaging`, «Mail Send», `sms:message:send`…),
dice dónde se cambia y qué sigue. Prueba: `tests/Feature/Connections/ErrorsSayHowToFixTest.php`.

### 2.4 Dónde se pega el código en cada plataforma (0.95.0)

Conexiones → Tu web → «Conectar una web» mira la dirección, dice con qué está hecha y da los pasos (`docs/diseno/en-cualquier-web.md` §2). Los textos
viven en `lang/es/web_guides.php` y son los mismos en la app, en la página para quien maneja la web y en el aviso de que el código desapareció. Los nombres
del menú van como los muestra cada plataforma.

| Plataforma | Antes de empezar | Dónde se pega | Para que se vea | Qué conviene saber |
|---|---|---|---|---|
| **Shopify** | Duplicar el tema, para poder volver atrás | Tienda online → tres puntos del tema → Editar código → Layout → `theme.liquid`, antes de `</body>` | Guardar | Al cambiar o actualizar el tema puede quedarse en el anterior. En el pago no aparece nada |
| **Tiendanube** (siempre con Google Tag Manager) | Un plan de pago de Tiendanube y una cuenta gratis en `tagmanager.google.com` | La etiqueta «HTML personalizado» en Google Tag Manager y, en Tiendanube, el ID `GTM-…`: Configuración → Códigos externos → Google Tag Manager → «Google GTM ID» | **Publicar** en Google Tag Manager y guardar en Tiendanube | Tiendanube quitó en 2024 el campo para pegar un código. No se ve escrito en la página: lo confirma la primera visita |
| **Wix** | Sitio publicado y con dominio propio | Settings → Development & integrations → Custom Code → All pages, Body - end, categoría **Essential** | Apply | Con otra categoría, el chat espera a que acepten las cookies. Si cambia el dominio, Wix borra el código |
| **Webflow** | Un plan de sitio activo o un Workspace de pago | Site settings → Custom code → Footer code | Guardar y **publicar** el sitio | — |
| **Squarespace** | Planes Core, Plus, Advanced y algunos anteriores | Code injection → Footer | Guardar | En las páginas de pago no se puede. Si el plan baja, el código puede dejar de salir |
| **WordPress** | Si se pueden instalar plugins, es mejor el nuestro | `footer.php` del tema, antes de `</body>` | Guardar y vaciar la caché | Al cambiar de tema se queda en el anterior |
| **A la medida** | Entrar a la plantilla de la web | La plantilla de todas las páginas, antes de `</body>` | Publicar y vaciar la caché | Pedirlo otra vez si rehacen la web |
| **Google Tag Manager** (en cualquiera) | Que la web ya lo use | Etiquetas → Nueva → Configuración de la etiqueta → «HTML personalizado», activador All Pages | Publicar el contenedor | No se ve escrito en la página: lo confirma la primera visita. Quien bloquee Tag Manager no ve el chat |

- **Una dirección prestada** (`minegocio.wixsite.com`) no deja pegar código: se dice en el primer paso, no después de buscarlo.
- **El aviso de cookies.** Se lee solo en Shopify, Wix, Webflow y con los avisos más usados. En Squarespace y Tiendanube no: la página de la web lo dice, y ahí
  se sigue lo que el negocio eligió en la app.
- **Cuando algo no funciona** se empieza por «Ya lo pegué» (Conexiones → Tu web → esa web), que dice en palabras si falta publicar, si es el código de otra
  web o qué regla de seguridad lo detiene, con lo que hay que copiar.

### 2.5 Dónde está el archivo de productos en cada plataforma (0.95.0)

La página de la web → «Tus productos» (`docs/diseno/en-cualquier-web.md` §4). Los textos viven en `resources/js/locales/es-CO/product-feed.json`; lo que se dice cuando un archivo no sirve, en `Commerce\Feed\Support\FeedProblemText`.

| Plataforma | Dónde está | Qué conviene saber |
|---|---|---|
| **Shopify** | No tiene un archivo de Google propio. Se propone la lista de la tienda (`https://tutienda.com/collections/all.atom`) y se prueba con un toque | Si la tienda no la deja leer, se usa el enlace que da una app de las que crean el archivo para Google |
| **Tiendanube** | **Canales de venta** → **Google Shopping**: ahí está la dirección del archivo, y también se puede descargar | Trae solo el precio normal, sin descuentos: se dice antes de usarlo |
| **Las demás** | En la administración de la tienda, como «Google Shopping», «catálogo» o «feed de productos» | No afirmamos dónde: no lo hemos podido comprobar en cada una |

- **Sirven** los campos que pide Google (`id`, `title`, `link`, `image_link`, `price`, `sale_price`, `availability`, `item_group_id`, `color`, `size`…), en XML o en texto separado por tabuladores o comas, y el Atom de las colecciones de Shopify. También comprimidos (`.gz` o `.zip`).
- **Lo que más pasa** se dice con sus palabras y con lo que sigue: el enlace abre una página y no el archivo, pide usuario y contraseña, es un Excel, llegó cortado o lo frenó la seguridad de la web (con el nombre del firewall y la IP que hay que permitir, si se sabe).

## 3. Dónde vive

- **Una web sin el plugin (0.95.0):** los textos en `lang/es/web_guides.php`, los enlaces a la ayuda de cada plataforma en `App\Domain\Sites\Web\WebGuide`, la pantalla en
  `resources/js/features/any-web/` y la página para quien maneja la web en `Sites\Http\InstallPageController` y `resources/views/sites/install.blade.php`. Si una
  plataforma cambia su menú, se corrige en un solo archivo. Pruebas: `tests/Feature/Sites/{ConnectWeb,InstallPage}Test.php`.
- **Hub:** `app/Domain/Platform/Settings/SetupGuideValues.php` (y `PlatformSettingsPresenter`, que lo agrega a `info.guide`).
  Pruebas: `tests/Feature/Platform/PlatformSettingsGuideTest.php`.
- **SPA:** `resources/js/features/guides/` — `model.ts` (las guías, los enlaces, el avance y los valores, lógica pura),
  `SettingsGuide.tsx` (Ajustes, enganchado en `SettingsSectionCard`), `ConnectionGuide.tsx` (Conexiones, enganchado en
  `ConnectionsPage`), `GuideParts.tsx`, `help.ts` (`useGuideHelp`, el contexto), `GuideHelpButton.tsx` y `GuideHelpLink.tsx` («Ver
  cómo se arregla»), `guides.test.tsx` y `help.test.tsx`. El aviso del intento que falló es `features/connections/ConnectFailure.tsx`
  (`failureHelp` en `returnReason.ts`, `failureFor` y `guideMode` en `hub.ts`). Textos en `locales/es-CO/guides.json`
  (`guides.platform.<sección>`, `guides.connections.<tarjeta>`, `guides.links`, `guides.values`); es-MX y es-VE no lo
  sobrescriben.
- **Un problema** de una guía es `{problem, fix, id?, links?}`: `id` es el código del error que lo abre (el de `ChannelFault`, el
  `detalle` de la vuelta de OAuth, el motivo de la IA…) y `links` son claves de `GUIDE_LINKS`, que salen como botones.
- **Agregar una tarjeta de Conexiones:** su clave en `CONNECTION_GUIDES`, los enlaces de los pasos en `CONNECTION_LINKS`, sus textos en
  `guides.json` y `<GuideHelpButton problem="…" />` al lado de cada error, dentro de `GuideHelpContext`.
- **Google Sheets (0.90.0):** la tarjeta es `features/sheets/SheetsPanel.tsx`; el paso de la clave en la guía de Google, `sheets_picker`; qué
  falta, en `sections[google].info` (`App\Domain\Sheets\Support\SheetsPicker`).
- **Correo que entra (0.96.0):** la sección de Ajustes es `features/platform/ReceptionSettings.tsx`, con sus textos en `platform-settings.json`
  (`platformSettings.inbound`), y lo que dice cada paso lo escribe el hub (`Email\Reception\ReceivingSetup`). La pestaña «Recibir» es
  `features/mailboxes`: los pasos y las causas de cada sitio, en `model.ts` y `email-in.json`; en qué sitio está, `Email\Mailbox\MailHost`.
- **Agregar una guía:** la sección en `GUIDE_SECTIONS` y `PLATFORM_GUIDES` (pasos con `links`, `values`, `fields` y
  `check`), sus textos en `guides.json` y, si necesita valores calculados, su caso en `SetupGuideValues::for()`. La prueba
  del hub falla si una sección con un secreto nuevo no tiene guía.

## 4. Revisado y por verificar

Revisado el 26 de noviembre de 2026 contra la documentación oficial (además de lo de `guia-apps-oauth.md`, revisado el
20 de noviembre):

- **Emailit:** `smtp.emailit.com`, 587 STARTTLS, 465 TLS implícito, 2525 o 2587 STARTTLS; usuario `emailit`, contraseña
  una clave de API que empieza por `secret_` ([docs](https://emailit.com/docs/guides/sending-using-smtp/)).
- **Brevo:** `smtp-relay.brevo.com`, 587; usuario = el «Login» de la página SMTP (o una dirección `…@smtp-brevo.com`),
  contraseña = una clave SMTP, no de API ([docs](https://developers.brevo.com/docs/smtp-integration),
  [535](https://help.brevo.com/hc/en-us/articles/115000188150)).
- **Gmail / Workspace:** `smtp.gmail.com`, 587 STARTTLS o 465 SSL, contraseña de aplicación con la verificación en dos
  pasos; en Workspace puede estar bloqueada por el administrador.
- **Amazon SES:** identidades con Easy DKIM, sandbox (solo destinatarios verificados y pocos correos al día), acceso a
  producción por región ([docs](https://docs.aws.amazon.com/ses/latest/dg/request-production-access.html)).
- **Claude (Anthropic):** la consola es `platform.claude.com`; las claves en Configuración → Claves de API (por espacio
  de trabajo) y los límites de gasto por espacio de trabajo
  ([ayuda](https://support.claude.com/en/articles/9796807-creating-and-managing-workspaces-in-the-claude-console)).
- **Google Ads API:** el developer token se retiró el 9 de septiembre de 2026 y el nivel de acceso es del proyecto de
  Cloud ([niveles](https://developers.google.com/google-ads/api/docs/access-levels)); hay reportes de
  `AUTHORIZATION_ERROR` en proyectos recién subidos de nivel.
- **Google Auth Platform:** en «Dominios autorizados» solo el dominio principal, verificado en Search Console.
- **Meta:** para el borrado de datos basta una página con instrucciones o una devolución de llamada
  ([docs](https://developers.facebook.com/docs/development/create-an-app/app-dashboard/data-deletion-callback)).
- **Better Stack:** heartbeats con frecuencia y margen; quedan «Pending» hasta el primer aviso.

Revisado el 22 de diciembre de 2026 para lo que suele fallar (0.81.0):

- **Google:** permisos que la persona puede dejar sin marcar
  ([docs](https://developers.google.com/identity/protocols/oauth2/resources/granular-permissions)), quitar una app
  ([ayuda](https://support.google.com/accounts/answer/13533235)), acceso a Google Ads
  ([ayuda](https://support.google.com/google-ads/answer/6372672)) y a Analytics
  ([ayuda](https://support.google.com/analytics/answer/9305587)), apps permitidas en Google Workspace
  ([ayuda](https://knowledge.workspace.google.com/admin/apps/control-which-apps-access-google-workspace-data)).
- **Meta:** acceso a cuentas y páginas del portafolio ([ayuda](https://www.facebook.com/business/help/2169003770027706)) y quitar una app
  de «Integraciones comerciales» ([ayuda](https://www.facebook.com/help/405094243235242)).
- **LinkedIn:** agregar personas a la cuenta publicitaria ([ayuda](https://www.linkedin.com/help/lms/answer/a417905)).
- **Mercado Pago:** «Credenciales» → «Producción» → «Activar ambiente de producción»
  ([docs](https://www.mercadopago.com.co/developers/es/docs/your-integrations/credentials)). **Wompi:** «Mi cuenta» → «Secretos para
  integración técnica» y los prefijos de cada llave ([docs](https://docs.wompi.co)).
- **Claves de IA:** permisos de una clave de OpenAI ([ayuda](https://help.openai.com/en/articles/8867743)) y de Gemini
  ([docs](https://ai.google.dev/gemini-api/docs/api-key)). **Conector de Claude:**
  [ayuda](https://support.claude.com/en/articles/11175166).
- **Correo y SMS:** IP autorizadas de Brevo ([ayuda](https://help.brevo.com/hc/en-us/articles/5740111683858)), claves y roles de Mailgun
  ([ayuda](https://help.mailgun.com/hc/en-us/articles/203380100)), permisos de una clave de SendGrid
  ([docs](https://docs.sendgrid.com/ui/account-and-settings/api-keys)), alcances de una clave de Infobip
  ([docs](https://www.infobip.com/docs)) y Auth Token de Twilio ([ayuda](https://help.twilio.com/articles/223136027)).

Revisado el 24 de diciembre de 2026 para Google Sheets (0.90.0):

- **El permiso `drive.file`** no es sensible: solo pide la verificación básica de la app
  ([Sheets](https://developers.google.com/workspace/sheets/api/scopes),
  [Drive](https://developers.google.com/workspace/drive/api/guides/api-specific-auth)).
- **La ventana para elegir una hoja** (Google Picker) pide una clave de API restringida por sitio, con `https://docs.google.com/*` entre los
  permitidos, y el número del proyecto ([guía](https://developers.google.com/workspace/drive/picker/guides/web-picker)).
- **Topes:** 300 lecturas y 300 escrituras por minuto en toda la plataforma, 60 por cuenta
  ([límites](https://developers.google.com/workspace/sheets/api/limits)).

Revisado el 24 de diciembre de 2026 para conectar una web sin el plugin (0.95.0):

- **Wix:** Custom Code, el sitio publicado con dominio, y que cambiar el dominio borra los códigos
  ([ayuda](https://support.wix.com/en/article/wix-editor-embedding-custom-code-on-your-site)).
- **Shopify:** Editar código, `theme.liquid`, duplicar el tema antes, y que una actualización puede quitar los cambios
  ([ayuda](https://help.shopify.com/en/manual/online-store/themes/theme-structure/extend/edit-theme-code)).
- **Squarespace:** los planes que dejan agregar código (Core, Plus, Advanced y algunos anteriores), y que en las páginas de pago no se puede
  ([ayuda](https://support.squarespace.com/hc/en-us/articles/205815928-Adding-custom-code-to-your-site)).
- **Tiendanube:** desde 2024 no hay un campo para pegar un código. Se pega el ID del contenedor en Configuración → Códigos externos → Google Tag Manager →
  «Google GTM ID», en los planes de pago
  ([ayuda](https://ayuda.tiendanube.com/es_ES/google-ads/como-instalar-google-tag-manager-en-mi-tiendanube)).
- **Webflow:** Site settings → Custom code → Footer code, y no se ve hasta publicar.
- **Google Tag Manager en español:** «Etiquetas» → «Nueva», «Configuración de la etiqueta» y «HTML personalizado».

**[verificar]** (no se pudo confirmar con una fuente oficial que cargara):

- (0.95.0) **Webflow:** el plan que pide para agregar código. **Squarespace:** la ruta exacta hasta Code injection. **Google Tag Manager en español:** cómo se
  llaman el activador «All Pages» y las pantallas para crear la cuenta. Los pasos lo dicen con sus palabras y llevan el enlace a la ayuda oficial.

Revisado el 24 de diciembre de 2026 para el correo que entra (0.96.0):

- **Gmail:** los pasos del reenvío, que confirma con un mensaje a la dirección nueva y que no incluye el spam
  ([ayuda](https://support.google.com/mail/answer/10957)). **Google Workspace:** quien administra puede apagarlo
  ([ayuda](https://support.google.com/a/answer/14724207), [cómo se enciende](https://support.google.com/a/answer/2491924)).
- **Outlook** ([ayuda](https://support.microsoft.com/en-us/office/turn-on-automatic-forwarding-in-outlook-7f2670a1-7fff-4475-8a3c-5822d63b0c8e)) y
  **Microsoft 365:** el reenvío hacia afuera viene bloqueado, el rebote `5.7.520` y la opción que lo permite
  ([docs](https://learn.microsoft.com/en-us/defender-office-365/outbound-spam-policies-external-email-forwarding)).
- **Amazon SES:** en qué regiones recibe ([docs](https://docs.aws.amazon.com/general/latest/gr/ses.html)), el registro MX
  ([docs](https://docs.aws.amazon.com/ses/latest/dg/receiving-email-mx-record.html)) y un solo conjunto de reglas activo por región.
- **Cloudflare:** en un subdominio no hay «todas las direcciones», y sí subdirecciones con «+»
  ([docs](https://developers.cloudflare.com/email-routing/setup/subdomains/)).

**[verificar]** (no se pudo confirmar con una fuente oficial que cargara):

- (0.96.0) **Con un correo de verdad,** porque no está en la documentación: cómo es por dentro el mensaje con el que Gmail pide confirmar (se
  reconoce por la firma de Google y por la forma del enlace, con el código de respaldo) y cómo anota Amazon la dirección a la que llegó y si es
  spam (`Received … for`, `X-SES-Spam-Verdict`, `X-SES-Virus-Verdict`), que solo se usa al recoger lo que se quedó.
- (0.96.0) Si a Amazon le basta el dominio principal comprobado para recibir en un subdominio. Si no, la pantalla da los registros del subdominio.
- (0.96.0) A qué servicio apunta el MX de Google y de Microsoft (`google.com`, `googlemail.com`, `mail.protection.outlook.com`, `mx.microsoft`): de ahí
  sale el sitio que se propone, y la persona lo puede cambiar.
- (0.96.0) Cómo se llaman hoy en español la opción «redirigir» de las reglas de Outlook y los menús de Cloudflare.
- (0.90.0) Los nombres en español de los pasos de la clave en Google Cloud («APIs y servicios» → «Credenciales» → «Crear credenciales» →
  «Clave de API», «Restricciones de aplicaciones» → «Sitios web», «Restricciones de API» → «Restringir clave», «IAM y administración» →
  «Configuración» → «Número del proyecto») y los enlaces directos a la Google Sheets API y a Credenciales. Y que la ventana de Google abra con
  una clave de verdad: se probó con una de mentira.
- (0.81.0) Las direcciones directas de los botones de facturación de OpenAI, saldo de OpenRouter, claves de Brevo, Mailgun, Postmark,
  SendGrid, Resend y Gemini, ayuda y Administrador de eventos de Meta, y permisos de las apps de Microsoft: son las de cada panel y piden
  entrar con una cuenta. Si una cambia, el paso escrito en la guía sigue sirviendo.
- (0.81.0) El nombre exacto en español de los pasos de «Personas» en la configuración del negocio de Meta, los pasos del panel de
  BulkGate y Resend, el acceso a un píxel de TikTok y si Google muestra las casillas ya marcadas.

- Las rutas exactas de Google Auth Platform que usan los botones: `console.cloud.google.com/auth/branding`,
  `/auth/audience`, `/auth/scopes` (Acceso a los datos) y `/auth/clients`.
- `app.brevo.com/settings/keys/smtp` (página de claves SMTP de Brevo) y `platform.claude.com/settings/workspaces` y
  `/settings/billing` en la consola de Claude.
- El texto exacto del menú de Instagram para permitir el acceso a los mensajes desde herramientas conectadas.
- Los tiempos de revisión de TikTok (2 a 7 días hábiles) y los nombres de sus permisos (ver `guia-apps-oauth.md` §3).
- LinkedIn (`guia-apps-oauth.md` §8): el nombre de la pestaña de webhooks, si Community Management API exige una app sin otros productos y el plazo de aprobación de cada producto.
- Lo que ya estaba marcado en `guia-apps-oauth.md` (vencimiento del token de la configuración de WhatsApp, permisos de
  Lead Ads en la configuración, verificación de acceso de Meta).

## 5. Páginas legales (0.42.0)

Meta y Google piden **política de privacidad**, **términos del servicio** y (Meta) **cómo pedir el borrado de los
datos**, en un dominio verificado. **La plataforma las trae** con su marca, sin sesión ni CSRF
(`routes/public/legal.php`, vistas `resources/views/legal/*`, `App\Domain\Platform\Legal`):

| Página | Dirección | Dónde se registra |
|---|---|---|
| Política de privacidad | `{APP_URL}/legal/privacidad` | Meta (Configuración → Básica) y Google (Marca) |
| Términos del servicio | `{APP_URL}/legal/terminos` | Meta y Google |
| Instrucciones de borrado | `{APP_URL}/legal/borrado-de-datos` (con `?codigo=` muestra el estado de un pedido) | Meta, si pide una página en lugar de la devolución de llamada |
| Devolución de llamada de borrado | `POST {APP_URL}/legal/meta/borrado` | Meta (Configuración → Básica → «URL de devolución de llamada para eliminar datos») |

- **Datos de la empresa:** Plataforma → Ajustes → **Páginas legales** (`legal.*` en `PlatformSettingsRegistry`, respaldo
  `IGR_LEGAL_*`): nombre (si falta, el de la marca), correo para temas de privacidad (si falta, el de facturación o el
  remitente de la plataforma; sin ninguno, la sección avisa), dirección, país (`CO`, `MX`, `VE` u otro: cambia la ley
  citada, los plazos y la autoridad, `LegalPages::law`), fecha de vigencia y, opcionales, la dirección de una política o
  unos términos propios (solo https); con ellas, las guías muestran esas en lugar de las de la plataforma
  (`LegalPages::urls`). Desde la 0.90.0 también guarda el texto con el que OpenAI comprueba el dominio (`legal.openai_challenge`), que
  sale en `/.well-known/openai-apps-challenge`. La sección muestra las cuatro direcciones para copiar y los enlaces para verlas.
- **Guías:** `SetupGuideValues` da `privacy_url`, `terms_url`, `deletion_url` y `deletion_callback_url` a la guía de Meta
  (pasos «Revisa las páginas legales» y «Crea la app») y `privacy_url` y `terms_url` a la de Google (paso «Marca»).
- **La política** cubre los dos papeles (la plataforma como responsable de los datos de sus usuarios y como encargada de
  los datos de los clientes de cada negocio, cumplimiento.md §1), los datos de Meta y los de Google con la frase de **Uso
  Limitado** de la Política de Datos del Usuario de los Servicios de API de Google, la IA (Anthropic), lo que recibe Claude o
  ChatGPT cuando una persona lo conecta con su negocio (0.90.0; sus directorios lo exigen, `docs/guia-directorios.md`), los encargados, la
  transferencia internacional, la retención (los mensajes, `igr.retention.messages`), la seguridad, los derechos según el
  país, menores, cookies y cambios. **Los términos** cubren el servicio, la cuenta, los datos de los clientes, el uso
  permitido, los terceros (cada negocio paga a Meta sus mensajes), la IA, los planes, la disponibilidad, el límite de
  responsabilidad (lo pagado en los últimos 3 meses), la terminación (exportar y luego borrar) y la ley aplicable.
  **Todos los textos son una base [validar con el abogado].**
- **Devolución de llamada de Meta** (`MetaDataDeletionController`): verifica el `signed_request` con el secreto de la
  app (`MetaSignedRequest`: HMAC-SHA256 del payload en base64url, `algorithm` `HMAC-SHA256`, `user_id` numérico; sin
  secreto o con otra firma, `400`), guarda el pedido en `platform_deletion_requests` (solo un HMAC del identificador de
  Facebook con la clave de la app, nunca el identificador; el mismo pedido en 24 horas devuelve el mismo código) y responde
  `{url, confirmation_code}` con la página de borrado y el código (`XXXX-XXXX-XXXX`). El borrado corre en la cola
  (`ProcessPlatformDeletionRequest`, cifrado, 5 intentos → `DeleteMetaUserData`): las conexiones de Meta
  (`oauth_connections` `meta` y `meta_whatsapp`) con ese `external_id` en **todos** los espacios de trabajo se desconectan
  con `DisconnectConnection` sin llamar a Meta y pierden el identificador, el nombre, los permisos, los activos y el token;
  queda la auditoría `connection.meta_data_deleted` en cada espacio de trabajo. Los mensajes de los clientes de cada
  negocio no se tocan: son del negocio (cumplimiento.md §1). Plazo publicado: `igr.legal.deletion_days` (30 días).
- Pruebas: `tests/Feature/Platform/LegalPagesTest.php` y `resources/js/features/platform/legalSettings.test.tsx`.
