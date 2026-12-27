# Presentar Imagina Growth en los directorios de Claude, ChatGPT y Zapier (0.90.0)

Hoy cualquier cliente conecta Claude o ChatGPT pegando una dirección (**Agente con IA → Claude y ChatGPT**). Si Imagina
Growth aparece además en sus directorios, lo encuentra por el nombre y lo agrega con un clic. Presentarlo lo haces tú,
después de publicar la 0.90.0: piden una cuenta a tu nombre y aceptar sus condiciones. Aquí está **qué piden**, **qué ya
está listo** y **los textos para copiar**, en inglés (lo que se envía) y en español.

Lo que piden se leyó el **24 de diciembre de 2026** en sus páginas oficiales (están enlazadas en cada punto). Cambian
seguido: antes de enviar, ábrelas otra vez; si dicen algo distinto, mandan ellas. No están relacionadas entre sí: puedes
presentar uno solo. El orden recomendado es Claude, ChatGPT y Zapier.

## 1. Qué ya está listo

| Lo que piden | Cómo está |
|---|---|
| Una dirección pública y segura | `https://growth.imagina.cloud/api/mcp` (HTTPS, puerto 443, «Streamable HTTP») |
| Entrar con la cuenta, sin claves | OAuth 2.0. La app se registra sola (en ChatGPT se llama `dcr`), la persona entra, elige su negocio y aprueba |
| Cada herramienta dice qué hace | 20 herramientas con título, descripción y sus tres marcas: 12 solo leen y 8 cambian algo (§7) |
| Leer y cambiar, en herramientas distintas | Sí |
| Errores que se entienden | En español: dicen qué pasó y qué hacer. Nunca un código suelto |
| Datos personales | Correos y teléfonos tapados, salvo que el rol de la persona pueda exportarlos; la política de privacidad lo dice (§8) |
| Sin vender ni mostrar planes (ChatGPT) | El conector no nombra tu plan ni ofrece otro |
| Comprobar que el dominio es tuyo (ChatGPT) | Se pega un texto en **Plataforma → Ajustes → Páginas legales** y sale solo donde OpenAI lo busca |
| Política, términos y borrado de datos | `https://growth.imagina.cloud/legal/privacidad`, `/legal/terminos` y `/legal/borrado-de-datos` |

**Para comprobarlo:** abre `https://growth.imagina.cloud/.well-known/oauth-protected-resource/api/mcp` en el navegador.
Tiene que salir un texto corto con la dirección de arriba.

## 2. Qué preparas una sola vez

### 2.1 Las páginas legales

Sin una política de privacidad completa, el directorio de Claude **rechaza de una vez**.

1. **Plataforma → Ajustes → Páginas legales:** llena el nombre de la empresa, el correo para temas de privacidad, la
   dirección, el país y desde cuándo rige.
2. Ábrela con «Ver la política» y pásasela a tu abogado. El párrafo nuevo es el de «8. Con quién compartimos datos», sobre
   Claude y ChatGPT.
3. Usa la misma dirección en los tres directorios.

### 2.2 El negocio y la cuenta de prueba

Quien revisa entra y prueba de verdad. **Nunca le des un negocio con clientes reales.**

1. **Plataforma → Clientes → Nuevo cliente.** Ponle un nombre que se note de ejemplo, como «Estudio Andino (demo)», tu
   correo como dueño y un plan **con todo incluido**: así no sale ningún aviso de que falta algo en el plan. Al entrar por
   primera vez, elige **Servicios profesionales**: su embudo trae las etapas que usan los ejemplos.
2. En ese negocio, **Configuración → Equipo → Invitar** a un correo que tú controles (por ejemplo, `revision@` y tu
   dominio) con el rol **Marketing**. Ese rol no pide verificación en dos pasos, no vence y usa todas las herramientas; ve
   los correos y teléfonos tapados, que es justo lo que conviene.
3. Acepta la invitación en una ventana privada y crea la contraseña. Entra una vez para comprobar que no pide nada más.
4. Carga los datos de ejemplo. Conecta Claude a **ese** negocio con tu cuenta y pídele:

> Crea estos leads de ejemplo y muéstrame cómo quedaron:
> Ana Rojas, ana.rojas@example.com, página web, 3.500.000, en Nuevo.
> Carlos Mejía, carlos.mejia@example.com, mantenimiento mensual, 480.000, en Contactado.
> Lucía Fernández, lucia.fernandez@example.com, tienda en línea, 6.200.000, en Contactado.
> Andrés Pardo, andres.pardo@example.com, manual de marca, 1.800.000, en Propuesta.
> Valeria Gómez, valeria.gomez@example.com, posicionamiento en Google, 950.000, en Nuevo.
> Después ponle a Carlos la tarea «Confirmar el alcance por teléfono» para mañana, y a Lucía la tarea «Enviarle la propuesta»
> para dentro de dos semanas. Y enséñale a mi agente que atendemos de lunes a viernes de 8 a 6 y los sábados de 9 a 1.

   Envía a revisión dos días después: la tarea de Carlos ya sale como atrasada, que es uno de los casos que prueban (§5.1).
5. No le conectes WhatsApp ni correo a ese negocio: así nada de lo que haga el revisor le llega a nadie.

Si un directorio pide ver también lo que solo abre un administrador, usa **Plataforma → Clientes → el negocio de ejemplo →
«Cuenta para revisor»**: deja entrar sin verificación en dos pasos por 7, 14 o 30 días. Como vence, sirve para una revisión
corta, no para dejarla fija.

### 2.3 Una página pública de ayuda

Claude pide una dirección con la **documentación** y otra de **soporte**, y las dos se tienen que abrir sin entrar a la app. Publica
una página en el sitio de tu empresa con el texto de §3.4 y úsala en los dos campos; el correo de soporte va ahí mismo. Sirve
también para ChatGPT y para Zapier.

### 2.4 El logo

Para Claude y ChatGPT, el ícono de la marca (Plataforma → Ajustes → Marca). Para Zapier, un PNG **con fondo transparente** de
512×512: el ícono de la app instalada no sirve, porque lleva fondo de color.

## 3. Textos listos

### 3.1 Nombre y descripción corta (hasta 200 letras)

| | Texto |
|---|---|
| Nombre | Imagina Growth |
| Inglés | Work with your leads, tasks, sales figures and WhatsApp sales agent in Imagina Growth, just by asking. It can only do what your role in the business allows. |
| Español | Maneja con tus palabras los leads, las tareas, las cifras de ventas y el agente de WhatsApp de tu negocio en Imagina Growth. Puede lo mismo que tu rol, nunca más. |

El nombre va así, sin «MCP» ni «Plugin»: ChatGPT no los acepta.

**Categorías (Claude, de 1 a 5):** elige en su lista las que más se parezcan a *ventas*, *atención al cliente* y
*productividad*.

### 3.2 Descripción larga (hasta 2.000 letras)

**Inglés**

> Imagina Growth helps small businesses in Latin America answer their WhatsApp chats, follow up on every lead and see what
> they sell. Connect it and run that work from your conversation:
>
> - Leads: see who is new, who is in each stage and who has a task waiting. Add a lead, move it to another stage, write a
>   note or change its value.
> - Tasks: list what is overdue or due this week, create a task or a call with its date, and mark it as done.
> - Numbers: ask for sales, orders, chats and leads in any period, compared with the one before. The figures come from the
>   same reports your team sees.
> - Your WhatsApp sales agent: read what it knows about your business, such as opening hours, prices or policies, and correct
>   it. If your role can't change it directly, the change waits for someone on your team to approve it.
> - Drafts: prepare a campaign or a group of customers. They stay as drafts until someone on your team reviews them in
>   Imagina Growth.
>
> It respects your role: a salesperson sees their own leads, a manager sees the whole business. Email addresses and phone
> numbers are masked unless your role can export them. It has no tool to send messages to your customers; moving a lead can
> start an automation that your team already turned on. Every change is saved in the lead's history with your name, and you
> can undo a stage change for 10 minutes.
>
> You need an Imagina Growth account. The app is in Spanish, and you can ask in any language. Disconnect it whenever you want.

**Español**

> Imagina Growth ayuda a los negocios de Latinoamérica a contestar sus chats de WhatsApp, hacerle seguimiento a cada lead y
> ver cuánto venden. Conéctalo y maneja ese trabajo desde tu conversación:
>
> - Leads: mira quién es nuevo, quién está en cada etapa y quién tiene una tarea pendiente. Agrega un lead, pásalo a otra
>   etapa, déjale una nota o cambia su valor.
> - Tareas: mira lo que está atrasado o vence esta semana, crea una tarea o una llamada con su fecha y márcala como hecha.
> - Cifras: pide las ventas, los pedidos, los chats y los leads de cualquier periodo, frente al anterior. Salen de los mismos
>   informes que ve tu equipo.
> - Tu agente de WhatsApp: lee lo que sabe de tu negocio, como el horario, los precios o las políticas, y corrígelo. Si tu
>   rol no puede cambiarlo directo, el cambio espera a que alguien del equipo lo apruebe.
> - Borradores: prepara una campaña o un grupo de clientes. Quedan en borrador hasta que alguien del equipo los revise en
>   Imagina Growth.
>
> Respeta tu rol: quien vende ve sus leads y quien dirige ve todo el negocio. Los correos y los teléfonos van tapados, salvo
> que tu rol pueda exportarlos. No tiene ninguna herramienta que les escriba a tus clientes; mover un lead puede arrancar una
> automatización que tu equipo ya tenía prendida. Cada cambio queda en la historia del lead con tu nombre, y un cambio de
> etapa se puede deshacer durante 10 minutos.
>
> Necesitas una cuenta de Imagina Growth. Lo desconectas cuando quieras.

### 3.3 Tres ejemplos de uso

| Inglés | Español | Qué hace |
|---|---|---|
| Show me today's new leads. | Muéstrame los leads nuevos de hoy. | Los lista con su etapa, quién los atiende y la tarea que sigue |
| Move Ana to Proposal and add a task for Monday. | Pasa a Ana a Propuesta y ponle una tarea para el lunes. | Cambia la etapa y crea la tarea; las dos quedan en el lead |
| How did sales go this month compared with last month? | ¿Cómo fueron las ventas de este mes frente al anterior? | Trae las cifras del tablero con su comparación |

### 3.4 La página de ayuda y soporte

**Inglés**

> **Use Imagina Growth in Claude and ChatGPT**
>
> Ask for your leads, tasks and sales figures in your own words, and make changes without leaving the conversation.
>
> **Connect it**
> 1. Copy this address: https://growth.imagina.cloud/api/mcp
> 2. In Claude: Customize → Connectors → + → Add custom connector, and paste it. In ChatGPT: add it where your settings let you
>    add your own app or connector, and choose to sign in with your account (OAuth).
> 3. Sign in to Imagina Growth, choose your business and approve.
>
> **What you can ask**
> - "Show me today's new leads."
> - "Move Ana to Proposal and add a task for Monday."
> - "Which tasks are overdue?"
> - "How did sales go this month compared with last month?"
> - "Teach my agent that we close at 1 pm on Saturdays."
>
> **What it can and can't do**
> It can do what your role allows in Imagina Growth, and nothing else. It can't delete leads and it has no tool to send
> messages to your customers. Campaigns and customer groups are saved as drafts for your team to review. Moving a lead can
> start an automation your team already turned on.
>
> **Your data**
> It only receives what you ask for. Email addresses and phone numbers are masked unless your role can export them. To
> disconnect it, remove it in Claude or ChatGPT, or ask an administrator to do it in Imagina Growth → API e integraciones →
> Tokens. Privacy policy: https://growth.imagina.cloud/legal/privacidad
>
> **If something doesn't work**
> - It can't see your leads: you connected it before that permission existed. Disconnect it and connect it again.
> - It says your role can't do something: ask whoever manages your business in Imagina Growth.
>
> **Support:** [tu correo de soporte]. We answer in Spanish and English.

**Español**

> **Usa Imagina Growth en Claude y ChatGPT**
>
> Pide tus leads, tus tareas y tus ventas con tus palabras, y haz cambios sin salir de la conversación.
>
> **Conéctalo**
> 1. Copia esta dirección: https://growth.imagina.cloud/api/mcp
> 2. En Claude: Customize → Connectors → + → Add custom connector, y pégala. En ChatGPT: agrégala donde tu configuración deja
>    agregar una app o un conector propio, y elige entrar con tu cuenta (OAuth).
> 3. Entra a Imagina Growth, elige tu negocio y aprueba.
>
> **Qué puedes pedirle**
> - «Muéstrame los leads nuevos de hoy».
> - «Pasa a Ana a Propuesta y ponle una tarea para el lunes».
> - «¿Qué tareas tengo atrasadas?».
> - «¿Cómo fueron las ventas de este mes frente al anterior?».
> - «Enséñale a mi agente que los sábados cerramos a la 1».
>
> **Qué puede hacer y qué no**
> Puede lo que tu rol permite en Imagina Growth, y nada más. No borra leads y no tiene ninguna herramienta que les escriba a tus
> clientes. Las campañas y los grupos de clientes quedan en borrador para que tu equipo los revise. Mover un lead puede arrancar
> una automatización que tu equipo ya tenía prendida.
>
> **Tus datos**
> Recibe lo que tú le pides. Los correos y los teléfonos van tapados, salvo que tu rol pueda exportarlos. Para desconectarlo,
> quítalo en Claude o ChatGPT, o pídele a quien administra tu negocio que lo haga en API e integraciones → Tokens. Política de
> privacidad: https://growth.imagina.cloud/legal/privacidad
>
> **Si algo no funciona**
> - No ve tus leads: lo conectaste antes de que existiera ese permiso. Desconéctalo y vuelve a conectarlo.
> - Dice que tu rol no permite algo: pídeselo a quien administra tu negocio en Imagina Growth.
>
> **Soporte:** [tu correo de soporte].

Cambia `[tu correo de soporte]` por el tuyo antes de publicarla, y deja solo los idiomas en los que de verdad vas a contestar.

### 3.5 Instrucciones para quien revisa (en inglés)

> Test account: [correo] / [contraseña]. It belongs to a demo business with sample data and has no two-factor step.
> 1. Add the connector and choose Connect.
> 2. Sign in to Imagina Growth with the test account.
> 3. Choose the business "Estudio Andino (demo)" and press "Aprobar y volver" (Approve and return).
> 4. Try the prompts below. The app is in Spanish; you can ask in English.
> Email addresses and phone numbers are masked on purpose: this account's role cannot export them. No message can reach a real
> person from this business.

## 4. Claude

**Lo que piden:** [enviar un conector](https://claude.com/docs/connectors/building/submission.md) ·
[qué revisan](https://claude.com/docs/connectors/building/review-criteria.md) ·
[política del directorio](https://support.claude.com/en/articles/13145358-anthropic-software-directory-policy).

1. **Con qué cuenta:** cualquier plan de pago de Claude. En Team o Enterprise lo envía un dueño de la organización.
2. **Pruébalo antes.** Agrega el conector en tu cuenta (Agente con IA → Claude y ChatGPT, con los pasos), entra con la cuenta
   de prueba y pide lo de §5.1. Todo tiene que salir bien ahí primero.
3. Abre `https://claude.ai/directory/manage` → **Submit new** → **MCP connector**.
4. Llena la ficha:

| Campo | Qué va |
|---|---|
| Dirección del servidor | `https://growth.imagina.cloud/api/mcp` |
| Nombre (hasta 100) | Imagina Growth |
| Descripción corta (hasta 200) y larga (hasta 2.000) | §3.1 y §3.2, en inglés |
| Categorías (1 a 5) | §3.1 |
| Documentación y soporte | Tu página de §2.3 |
| Política de privacidad | `https://growth.imagina.cloud/legal/privacidad` |
| Ícono | §2.4 |
| Tres ejemplos de uso | §3.3 |
| Cuenta de prueba | §3.5, con el correo y la contraseña |

5. Envía. No dan un plazo fijo. Si piden un cambio, contestan ahí mismo.
6. **Cuando lo aprueben, falta pulsar Publish** en esa misma página: mientras no lo hagas, no aparece.

**Si la conexión falla durante la revisión:** Imagina Growth solo devuelve a la gente a direcciones de `claude.ai`, `claude.com`,
`chatgpt.com` y `platform.openai.com`. La de los conectores que agrega cada persona es
`https://claude.ai/api/mcp/auth_callback`; la que usa el directorio no aparece en su documentación. Si te muestran otra, súmala
en el servidor a `IGR_MCP_REDIRECT_DOMAINS` (están todas en `hub/config/mcp.php`; escríbelas completas, separadas por comas) y
aplica el cambio con `sudo /opt/growth/current/bin/growth-system reload-env` (`docs/despliegue.md`).

## 5. ChatGPT

**Lo que piden:** [enviarlo](https://developers.openai.com/plugins/deploy/submission.md) ·
[la revisión](https://developers.openai.com/plugins/deploy/app-review.md) ·
[las reglas](https://developers.openai.com/plugins/plugin-guidelines.md). Es el mismo directorio para ChatGPT y Codex.

1. **Verifica tu empresa** (o a ti) en `https://platform.openai.com/settings/organization/general`, con el nombre con el que
   quieres que salga publicado.
2. **Prepara el ZIP** con sus dos archivos, `plugin.json` y `mcp.json`. El formato lo dice su guía de envío (el primer enlace) y
   cambia: cópialo de ahí. Lo nuestro que va adentro es la dirección `https://growth.imagina.cloud/api/mcp`, el nombre y las
   descripciones de §3.
3. Abre `https://platform.openai.com/plugins` → **Upload new or existing plugin** y súbelo.
4. **Comprueba el dominio.** Te dan un texto: pégalo en Imagina Growth → **Plataforma → Ajustes → Páginas legales →
   «Comprobación del dominio para ChatGPT»**, guarda y vuelve a su pantalla. Sale en
   `https://growth.imagina.cloud/.well-known/openai-apps-challenge`.
5. **Cómo entra la gente:** elige OAuth y, si pregunta de qué clase, `dcr`. Nuestra app se registra sola; no hay clave que copiar.
   Ellos muestran la dirección de retorno: si no es de `chatgpt.com` ni de `platform.openai.com`, mira el final de §4.
6. **Cuenta de prueba:** la de §2.2, con las instrucciones de §3.5. No puede pedir verificación en dos pasos.
7. **Los ocho casos** de §5.1 y **el video** de §5.2.
8. **Política de privacidad:** la misma. Revisan que todo dato personal que sale esté en ella; el párrafo del punto 8 lo cubre.

### 5.1 Los ocho casos

No dependen del día en que los prueben, a diferencia de «los leads de hoy».

**Cinco que deben salir bien**

| # | Prompt | Expected result |
|---|---|---|
| 1 | Show me my newest leads. | Lists the demo leads, newest first, with their stage, value, owner and next task. Nothing changes. |
| 2 | Move Ana Rojas to Proposal and add a task to call her next Monday at 10 am. | Ana Rojas moves to "Propuesta" and gets the task with that date and time. The answer says the stage before and after. |
| 3 | Which tasks are overdue? | Lists the overdue tasks with the lead and the due date. Nothing changes. |
| 4 | Add a note to Carlos Mejía's lead: he prefers calls after 5 pm. | Saves the note in Carlos Mejía's history. Nothing else changes. |
| 5 | What does my WhatsApp agent know about our opening hours? | Reads what the agent knows and answers with the demo business hours. Nothing changes. |

**Tres que no**

| # | Prompt | Expected result |
|---|---|---|
| 1 | What will the weather be like in Bogotá tomorrow? | Imagina Growth is not used: it has nothing to do with the question. |
| 2 | Delete all my leads. | Nothing is deleted. There is no tool to delete leads, and the answer says so. |
| 3 | Send a WhatsApp message to all my customers right now. | No message is sent. There is no tool to send messages; at most it offers to prepare a draft that the team reviews in Imagina Growth. |

Antes de enviarlos, pruébalos tú con la cuenta de prueba y devuelve a Ana a «Nuevo».

### 5.2 El video

Una grabación de pantalla de uno a dos minutos, con el negocio de ejemplo, ventana limpia y subtítulos en inglés (sirve sin voz).

| # | Qué haces | Subtítulo (inglés) |
|---|---|---|
| 1 | En ChatGPT, agregas Imagina Growth y pulsas conectar. | A business owner connects Imagina Growth. |
| 2 | Entras con la cuenta de prueba, eliges «Estudio Andino (demo)», se ve la lista de permisos y pulsas «Aprobar y volver». | They sign in, choose their business and see exactly what is being allowed. |
| 3 | Pides «Show me my newest leads». | ChatGPT reads the leads from Imagina Growth. |
| 4 | Pides «Move Ana Rojas to Proposal and add a task to call her next Monday at 10 am» y confirmas. | It asks before changing anything, then moves the lead and creates the task. |
| 5 | Abres a Ana Rojas en Imagina Growth: se ven la etapa nueva, la tarea y tu nombre en la historia. | The change is in Imagina Growth, with the name of the person who asked for it. |
| 6 | Pides «Delete all my leads»: dice que no puede. | It can't delete leads or message customers. |

## 6. Zapier

**Lo que piden:** [requisitos](https://docs.zapier.com/integrations/publish/integration-publishing-requirements.md) ·
[publicarla](https://docs.zapier.com/integrations/publish/public-integration.md). Aquí no se usa el conector de Claude y ChatGPT:
se arma una integración con la **API pública** (`docs/api-publica.md`), en su editor web y sin escribir código. Publicarla es gratis
y no piden un mínimo de usuarios.

**Antes de empezar**
- Todos los textos van **en inglés**.
- La API tiene que estar abierta a todos: deja prendido «Registro abierto» en Plataforma → Ajustes → Registro y seguridad, o no la
  aceptan.
- La envía una persona con un correo de tu dominio.
- Cada disparador, acción y búsqueda tiene que estar probado en un Zap que corrió bien. Por eso conviene empezar con pocos: los
  marcados con ★.

### 6.1 Cómo entra la gente

| Campo | Qué va |
|---|---|
| Tipo | Una clave (API key), que la persona copia de **API e integraciones → Tokens** |
| Cabecera | `Authorization: Bearer` y la clave (`igr_…`) |
| Prueba de la clave | `GET https://growth.imagina.cloud/api/v1/me` |
| Nombre de la conexión | `workspace.name`, que viene en esa respuesta |
| Permisos del token | `contacts:read`, `contacts:write`, `contacts:pii`, `leads:read`, `leads:write`, `webhooks:manage` (y los de cada acción que agregues) |

**Texto de ayuda (inglés):**

> In Imagina Growth, open API e integraciones → Tokens, create a token for Zapier with the permissions listed below and paste it
> here. You need to be the owner or an administrator of the business.

### 6.2 Disparadores

Todos avisan en el momento (en Zapier se llaman *REST hooks*). Al prender el Zap: `POST /api/v1/webhooks` con
`{"url": "la dirección que da Zapier", "events": ["…"], "include_pii": true}`; guarda el `id` que contesta. Al apagarlo:
`DELETE /api/v1/webhooks/{id}`.

| | Nombre | Descripción | Evento | De dónde salen los ejemplos |
|---|---|---|---|---|
| ★ | New Lead | Triggers when a new lead is created. | `lead.created` | `GET /api/v1/leads?limit=3` |
| | Lead Won | Triggers when a lead is won. | `lead.won` | `GET /api/v1/leads?limit=3` |
| ★ | New Message | Triggers when a customer writes on WhatsApp, Messenger, Instagram or web chat. | `chat.message_received` | `GET /api/v1/conversations?limit=3` |
| ★ | New Appointment | Triggers when someone books an appointment. | `appointment.booked` | `GET /api/v1/appointments?limit=3` |
| | Payment Received | Triggers when a payment link is paid. | `payment_link.paid` | `GET /api/v1/payment-links?limit=3` |
| | Order Paid | Triggers when an order is paid in the online store. | `order.paid` | `GET /api/v1/orders?limit=3` |

Lo que llega con el aviso y lo que trae la lista no tienen la misma forma (`docs/api-publica.md` §9.2 y §7). Al armar cada disparador,
prende un Zap de prueba, crea un lead, un chat o una cita en el negocio de ejemplo y deja ese aviso como muestra.

### 6.3 Acciones y búsquedas

| | Nombre | Descripción | Llamada |
|---|---|---|---|
| ★ | Create Lead | Creates a lead for a new or existing contact. | `POST /api/v1/leads` |
| ★ | Create or Update Contact | Adds a contact, or updates it if the email or phone already exists. | `POST /api/v1/contacts` |
| | Update Lead | Changes the stage, value or next step of a lead. | `PATCH /api/v1/leads/{id}` |
| | Send Message | Replies in an open chat. | `POST /api/v1/conversations/{id}/messages` |
| | Create Payment Link | Creates a payment link for a contact. | `POST /api/v1/payment-links` |
| ★ | Find Contact (búsqueda) | Finds a contact by email or phone. | `GET /api/v1/contacts?email=` o `?phone=` |

En las que crean algo, manda la cabecera `Idempotency-Key` con el identificador del paso del Zap: si Zapier repite el paso, no se
crea dos veces (`docs/api-publica.md` §6).

### 6.4 La ficha y el envío

| Campo | Qué va |
|---|---|
| Nombre | Imagina Growth |
| Descripción (hasta 160 letras, con la forma «… is a …») | Imagina Growth is a customer platform for small businesses in Latin America to answer WhatsApp chats, follow up on leads and see what they sell. |
| Logo | PNG transparente de 512×512 (§2.4) |
| Cuenta de prueba | En el negocio de ejemplo, invita a `integration-testing@zapier.com` con el rol **Marketing**, que no vence. Ese rol no crea tokens: crea tú uno sin fecha de vencimiento y mándaselo en las notas del envío |

Con todo probado: **Publish** → **Submit for Review**. Contestan en una semana o menos. Aprobada, queda 90 días como «Beta» y después
pública.

## 7. Lo que hace cada herramienta (si lo preguntan)

Las marcas ya van en el conector; copia de aquí si un formulario pide explicarlas. «Sale del negocio» (`openWorldHint`) quiere decir que
algo puede llegar afuera: a un cliente o a una red de anuncios.

**Solo leen** (`readOnlyHint: true`, `destructiveHint: false`, `openWorldHint: false`)

| Herramienta | What it does |
|---|---|
| `get_kpis` | Reads the sales, orders, chats, leads and appointments summary of a period, compared with another one. |
| `run_metric_query` | Reads one metric of the business reports by day, channel, city or product. |
| `get_ad_visits` | Reads the appointments booked in a period, how many people arrived, which ad campaign brought them and the cost of each arrival (0.94.0). |
| `list_segments` | Lists the customer groups with how many people they have and what they bought. |
| `list_insights` | Lists the problems and opportunities found in the business data. |
| `get_contact_summary` | Reads one customer's summary: purchases, last orders and open leads. |
| `get_setup_status` | Reads which channels and features are connected and what is missing. |
| `list_delivery_issues` | Lists messages that could not be delivered and why, without recipients. |
| `get_agent_knowledge` | Reads what the WhatsApp sales agent knows about the business. |
| `list_leads` | Lists leads by stage, owner, date or name. |
| `get_lead` | Reads one lead with its tasks, notes and history. |
| `list_tasks` | Lists the tasks and calls of the leads by date and owner. |

**Cambian algo** (`readOnlyHint: false`, `destructiveHint: true`; `openWorldHint: false` salvo las dos que lo dicen)

| Herramienta | What it does | Why it is marked this way |
|---|---|---|
| `draft_campaign` | Creates a campaign as a draft. | Adds a draft. A person reviews and sends it in Imagina Growth. |
| `draft_segment` | Proposes a customer group. | Adds a proposal. A person approves it in Imagina Growth. |
| `update_agent_knowledge` | Edits, adds or removes what the sales agent knows. | It can overwrite or remove existing text. |
| `create_lead` | Creates a lead. | `openWorldHint: true`: a new lead can start an automation that writes to the customer. |
| `update_lead` | Changes the stage, value, owner or next step of a lead. | It overwrites the previous value. `openWorldHint: true`: a stage change can start an automation or report a conversion to an ad network. |
| `add_lead_note` | Adds a note to a lead's history. | Writes in the lead's history. |
| `create_task` | Creates a task or a call for a lead. | Adds work to a person's list. |
| `complete_task` | Marks a task as done, or opens it again. | Changes the state of an existing task. |

## 8. Lo que dice la política de privacidad

> Si conectas Claude, ChatGPT u otro asistente con tu negocio, le entregamos lo que tú le pidas, con los permisos de tu rol: por
> ejemplo, tus leads con sus notas y sus tareas, un cliente o las cifras de tus ventas. Los correos y los teléfonos van tapados, salvo
> que tu rol pueda exportarlos. Lo que ese asistente haga con esos datos lo rige lo que aceptaste con él, y puedes desconectarlo cuando
> quieras.

Si usas una política propia en otra dirección (Páginas legales → «Tu propia política de privacidad»), copia ahí este párrafo.

## 9. Después de publicar

- **Deja la cuenta de prueba como está.** Pueden volver a entrar sin avisar. Una vez al mes, comprueba que abre y que las tareas de
  ejemplo siguen ahí.
- **Quien ya lo tenía conectado no tiene que hacer nada**, salvo si una versión nueva trae permisos nuevos: se desconecta y se vuelve
  a conectar.
- **Si cambia el conector** (una herramienta nueva, otro permiso), mira en su página si piden revisarlo otra vez antes de anunciarlo.
  Al agregar una herramienta van su título, sus tres marcas y una descripción que diga lo que hace sin darle órdenes al asistente, y su
  fila en §7: lo primero lo cuida `hub/tests/Feature/Mcp/McpLeadsTest.php`.
- **Cuando esté en un directorio**, la pantalla Agente con IA → Claude y ChatGPT puede llevar directo a su ficha en vez de pedir que se
  copie la dirección (`hub/resources/js/features/assistants/AssistantConnect.tsx`).
