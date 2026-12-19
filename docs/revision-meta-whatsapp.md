# Revisión de Meta: los videos de WhatsApp

Para pedir **acceso avanzado** a `whatsapp_business_management` y `whatsapp_business_messaging`
(`docs/guia-apps-oauth.md` §1.3). Sin ese acceso, Meta no deja conectar números de la app de WhatsApp Business
(error 3441107) ni números de negocios que no tienen un rol en la app.

Lo que pide Meta ([App Review de WhatsApp](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/app-review)):
**un video distinto por permiso** (no uno con los dos) y, para cada uno, **el texto que explica el uso**: sin
cualquiera de los dos, rechaza. Tienen que ser grabaciones de pantalla de la app real con un número real; no sirven
capturas. En el de mensajes se tiene que ver el mensaje **llegando a WhatsApp** (en el celular o en WhatsApp Web).

## Antes de grabar

1. **Número:** usa uno ya conectado y activo (Binapps, +57 321 7635248).
2. **Quien recibe:** otro WhatsApp distinto al del negocio (el tuyo personal), abierto en **WhatsApp Web** en una
   segunda ventana del navegador. Meta acepta WhatsApp Web, así todo sale en una sola grabación.
3. **Cuenta para el revisor:** Plataforma → Clientes → tu cliente de prueba → «Cuenta para revisor» → 30 días →
   «Dejar entrar sin 2FA» (`guia-apps-oauth.md` §1.6). Ese correo y su contraseña van en las instrucciones.
4. **Plataforma → Ajustes → Meta:** apaga «Ofrecer WhatsApp no oficial» mientras grabas (§1.3, paso 14).
5. **Navegador:** ventana limpia, zoom al 110 %, sin otras pestañas ni notificaciones.

## Cómo grabar

- **Mac:** QuickTime → Archivo → Nueva grabación de pantalla → toda la pantalla. Para el video 2, Imagina Growth a
  la izquierda y WhatsApp Web (tu número personal) a la derecha.
- **Si prefieres el celular:** grábalo con «Grabar pantalla» y une los dos videos en iMovie o CapCut.
- **Subtítulos en inglés:** la app está en español. Pon los textos de «Subtítulo» de cada toma (iMovie →
  Títulos, o CapCut → Texto). Sin audio está bien.
- **Duración:** 1 a 3 minutos cada uno. Exporta en MP4, 1080p.

## Video 1 — `whatsapp_business_management`

Muestra que la app lee y administra la cuenta de WhatsApp del cliente: conectarla y crear una plantilla.

| # | Qué haces | Subtítulo (inglés) |
|---|---|---|
| 1 | Entras a growth.imagina.cloud con tu correo y contraseña. | Imagina Growth: a business logs in to its workspace. |
| 2 | Configuración → Conexiones → tarjeta **WhatsApp** → «Conectar WhatsApp con un clic». | The business connects its WhatsApp Business Account with Embedded Signup. |
| 3 | En la ventana de Meta: inicias sesión, eliges el portafolio **Binapps** y el número, y terminas. | The business logs in to Meta, chooses its portfolio and phone number, and grants access to Imagina Growth. |
| 4 | De vuelta en Conexiones: la cuenta conectada con su número y «Agregar otro número» abierto con la lista. | The app reads the WhatsApp Business Account and its phone numbers (whatsapp_business_management). |
| 5 | Estrategias → Plantillas → «Nueva plantilla» → WhatsApp. Nombre `order_update_demo`, categoría Utilidad y un texto con una variable (el nombre del cliente) y su ejemplo. | The business creates a WhatsApp message template in Imagina Growth. |
| 6 | «Enviar a Meta». Se ve el estado «En revisión de Meta». | The template is submitted to Meta for approval through the API (whatsapp_business_management). |
| 7 | Vuelves a la lista de plantillas y abres una ya **aprobada**. | Approved templates are synced back from Meta and are ready to use. |

## Video 2 — `whatsapp_business_messaging`

Muestra que la app recibe y envía mensajes, y que el mensaje llega al celular.

| # | Qué haces | Subtítulo (inglés) |
|---|---|---|
| 1 | En WhatsApp Web (tu número personal), escribe «Hola, ¿tienen envío a Medellín?» al número del negocio. | A customer sends a WhatsApp message to the business phone number. |
| 2 | En el computador: Conversaciones → Bandeja. El chat aparece arriba con el mensaje. | The message arrives in the Imagina Growth inbox through the webhook. |
| 3 | Abres el chat, escribes «¡Hola! Sí, enviamos a Medellín en 2 días.» y «Enviar». | An agent replies from Imagina Growth (whatsapp_business_messaging). |
| 4 | En WhatsApp Web se ve la respuesta llegando. | The customer receives and sees the reply in WhatsApp. |
| 5 | (Opcional) En el chat, «Plantilla» → elige una aprobada → enviar. Se ve en WhatsApp Web. | Outside the 24-hour window, the business sends an approved template message. |

## Video 3 — `whatsapp_business_manage_events` (0.69.9)

Muestra que una venta de un chat que llegó por un anuncio de clic a WhatsApp se le avisa a Meta. Antes de grabar, en
Medición → Plataformas → Meta pon un **Código de prueba** (el de Administrador de eventos → «Probar eventos»).

| # | Qué haces | Subtítulo (inglés) |
|---|---|---|
| 1 | Medición → Chats y ventas: se ve un chat que llegó de un anuncio y su venta. | A customer started this chat from a Click-to-WhatsApp ad and then bought. |
| 2 | Medición → Envíos: la fila «Purchase» de ese chat, enviada a Meta. | Imagina Growth sends the purchase to the WhatsApp Business Account dataset (whatsapp_business_manage_events). |
| 3 | En otra pestaña, Administrador de eventos → «Probar eventos»: aparece el Purchase. | Meta receives the business messaging event, so the business can measure its ads. |

## Textos para pegar en la revisión (inglés)

**whatsapp_business_management — How will your app use this permission?**

> Imagina Growth is a customer engagement platform for small businesses in Latin America. Businesses connect their
> own WhatsApp Business Account through Embedded Signup. We use whatsapp_business_management to read the connected
> WhatsApp Business Account and its phone numbers (so the business chooses which number to use), to subscribe our
> app to the account's webhooks, and to create, submit and sync the message templates the business writes in our
> template editor. The business only manages its own account; we never access accounts it did not share with us.

**whatsapp_business_messaging — How will your app use this permission?**

> Imagina Growth lets businesses answer their customers' WhatsApp messages from a shared inbox. We use
> whatsapp_business_messaging to register the business phone number on Cloud API, to receive incoming messages
> through webhooks, and to send the business's replies and approved template messages (order updates, appointment
> reminders and marketing messages only to customers who opted in). Every message is sent from the business's own
> number and on its behalf.

**whatsapp_business_manage_events — How will your app use this permission?**

> Businesses run Click-to-WhatsApp ads and close sales in the chat. We use whatsapp_business_manage_events to create
> or read the dataset of the business's own WhatsApp Business Account and to send Conversions API events
> (action_source = business_messaging, with the ctwa_clid of the ad) when a chat that started from an ad becomes a
> lead or a purchase. This lets the business measure and optimize its own ads. We only send events for the
> business's own chats and numbers.

**Instrucciones para el revisor (Notes for the reviewer)**

> 1. Go to https://growth.imagina.cloud and log in with: Email: [correo de la cuenta para revisor] /
>    Password: [contraseña]. Two-factor authentication is disabled for this test account.
> 2. Messaging: open Conversaciones → Bandeja (Conversations → Inbox), open any chat and send a reply. The message
>    is sent with the Cloud API from the connected business number.
> 3. Templates: open Estrategias → Plantillas (Strategies → Templates) → Nueva plantilla → WhatsApp, write a
>    template and press «Enviar a Meta» (Submit to Meta).
> 4. Onboarding: Configuración → Conexiones → WhatsApp → «Conectar WhatsApp con un clic» opens Embedded Signup.
> The interface is in Spanish; the screencasts have English captions.

## Después de enviar

- Envía la solicitud: Meta no revisa las que quedan en borrador.
- Meta indica unas **24 horas** en promedio. Cuando apruebe, vuelve a intentar el número de la app de WhatsApp
  Business con «Ingresar un nuevo número».
- Al terminar, en Plataforma → Clientes vuelve a pedir la 2FA a la cuenta del revisor y enciende otra vez
  «Ofrecer WhatsApp no oficial» si lo usabas.
