# Revisión de módulos — diciembre de 2026

Revisión de todos los módulos después de la 0.26.0 (el chat con tu agente rediseñado), buscando lo mismo que se
corrigió en el chat: lo que se ve básico, lo que quedó incompleto y lo que falta para vender más. Este documento es la
lista de trabajo: cada punto tiene prioridad, dónde está y su estado, y se actualiza en el mismo commit que lo resuelve.

**Cómo se hizo:** 62 capturas del panel con la demo colombiana (44 pantallas en escritorio a 1440 px, 4 detalles y 14
en celular a 390 px), capturas de los widgets en una tienda de prueba con el paquete real del sitio, el código de cada
módulo, su especificación (`docs/modulos.md`, `docs/inteligencia.md`, `docs/cumplimiento.md`) y la comparación con la
competencia (`docs/competencia.md`, `docs/competencia-experiencia.md`). Se revisó en seis grupos, siguiendo el menú.

**Prioridades:** P0 = el cliente cree que algo funciona y no funciona, o pierde información; corregir ya. P1 = hueco
que frena la orientación (atender y vender por el chat, y ver el dinero). P2 = mejora clara. P3 = pulido.
**Tamaño:** S = horas, M = 1 a 2 días, L = más. **Estado:** ✅ hecho (versión) · 🔧 en curso · ⏳ pendiente.
**Comprobado** (✔): el hallazgo se confirmó en el código al cerrar la revisión; los demás vienen del revisor de cada
grupo, con su archivo y línea, y se confirman al tomarlos.

---

## 1. Lo que se repite en todo el producto

Siete patrones explican la mayoría de los hallazgos. Resolverlos por patrón rinde más que módulo por módulo.

1. **El puente al chat está roto.** El perfil, el lead, la cita, «Hoy» y los grupos no abren ni escriben en la
   conversación de la plataforma: el perfil manda a `wa.me` (WhatsApp personal), no existe «Nuevo chat» y no se puede
   crear una persona a mano. Lo que se habla por fuera no queda en la bandeja ni se atribuye. → C1, K1 a K4.
2. **WhatsApp es el canal más difícil en los mensajes automáticos.** El correo tiene biblioteca, editor, vista previa y
   prueba; WhatsApp obliga a escribir las plantillas a mano en otra pantalla, las automatizaciones prediseñadas no traen
   sus textos y una campaña solo usa plantillas que ya existen. → M1 a M5.
3. **Las ventas desde conversaciones solo viven en el Inicio.** Resultados, los informes semanal y mensual,
   «Pregúntale a tus datos», las recomendaciones, el plan y la agencia no las muestran, y hay tres cifras distintas de
   lo que vendió la IA. Es la métrica que guía (`estrategia.md` §5). → R1 a R5, A2, A5, E10.
4. **Lo que ve el visitante en el sitio quedó por debajo del chat 0.26.0.** Los widgets parten de un CSS genérico (botón
   azul `#1d4ed8`), ignoran la marca, y la vista previa del panel es una aproximación que a veces no se parece a lo que
   se publica. → W1, W2, E6, E7.
5. **Claves y textos técnicos a la vista:** `wa_abandoned_cart_1`, `INCORRECT_CATEGORY`, «kind», «Periodo 2026-12»,
   «falta la clave de Anthropic», «Con click ID», «Tiempo mediano hasta la segunda compra». → M4, A8, A13, R13.
6. **El primer día se ve vacío o «calculando»:** grupos en «Calculando…» hasta la madrugada, predicciones sin
   calcular, uso del plan en cero y ceros grandes sin contexto en el Inicio. → K8, R12, R13, A13.
7. **El plan de entrada no trae al agente.** «Diagnóstico» (el gratuito), «Tienda · Inicio» y «Servicios · Inicio» no
   incluyen la bandeja ni el agente, así que la promesa central («el agente atendiendo en 10 minutos») no se puede vivir
   en los planes de entrada. → A1 (decisión de negocio).

## 2. Errores para corregir ya

| # | P | Error | Dónde | ✔ | Estado |
|---|---|---|---|---|---|
| E1 | P0 | La bandeja muestra solo 30 chats: la lista nunca pide la página siguiente. Con más de 30 abiertos, los más viejos no aparecen. | `Inbox/Queries/InboxQuery.php:66` (`$limit = 30`), `features/inbox/api.ts` (no usa `next_before`) | ✔ | ✅ 0.26.1 |
| E2 | P0 | Un chat muestra solo los últimos 50 mensajes y 50 notas, sin «Ver anteriores» (clientes frecuentes e historial importado de WhatsApp Business). | `InboxQuery.php:187` y `:257` | | ✅ 0.26.1 |
| E3 | P0 | Una campaña de WhatsApp se aprueba con una plantilla que Meta no aprobó y después no le llega a nadie (`template_error` por persona). | `Campaigns/Http/CampaignController.php` (`assertReady`), `Campaigns/Actions/ReviewCampaign.php` | ✔ | ✅ 0.26.1 |
| E4 | P0 | Una automatización se activa con una plantilla pendiente o rechazada: cada envío se va por «Si no se envía». La revisión de «Reactivar con IA» dice «aprobada» sin comprobarlo. | `Flows/Graph/GraphValidator.php:417-424` y `:293-296`, `TemplateRef.php:24-29` | | ✅ 0.26.1 |
| E5 | P1 | El disparador «Al hacer clic en un elemento» no hace nada (el panel pide el selector y el sitio lo ignora); «Quiz de productos» lo trae de fábrica y nunca aparece. | `tracker/widgets/runtime.ts:270` | ✔ | ✅ 0.26.1 |
| E6 | P1 | La barra de envío gratis no se lee: fuerza texto blanco sobre el acento (amarillo en la plantilla), tapa el encabezado del sitio y en el celular ocupa una cuarta parte de la pantalla. | `tracker/widgets/capture.ts:12` | ✔ | ✅ 0.26.1 |
| E7 | P1 | El teaser, la ruleta y el banner de estilo «marca» ignoran el color de la marca; la ruleta tiene texto blanco sobre ámbar (2:1), repite colores vecinos y pone de cabeza las etiquetas de la izquierda. | `capture.ts:50`, `wheel.ts:20-22`, `commerce.ts:119` (no acepta `brand`) | | ✅ 0.26.1 |
| E8 | P1 | El mes se compara con el mes anterior completo: el 10 de diciembre sale «−30 % vs. noviembre» en rojo. «Tu negocio» dice «vs. mes anterior» y compara con los 10 días previos. | `Home/Queries/HomeConversations.php:79-80`, `HomeOverview.php:126-127, 147, 347`, `Strategies/Queries/StrategyCatalog.php:257-259` | ✔ | ✅ 0.26.1 |
| E9 | P1 | El agente aparece «Responde» o «atiende al instante» cuando la IA no está disponible, debajo de «El agente no puede responder todavía»; ese aviso dice «falta la clave de Anthropic», sin acción. | `features/inbox/InboxPage.tsx:240`, `features/agent/AgentPage.tsx:283, 328`, `HomeConversations.php:96`, `locales/es-CO/agent.json:12` | | ✅ 0.26.1 |
| E10 | P1 | Tres cifras distintas de lo que vendió la IA: Inicio («La cerró la IA»), estudio del agente («Ventas del agente», solo carritos del agente) y Métricas de la bandeja. | `Agency/Queries/MoneyGenerated::fromConversations`, `Intelligence/Ai/Agent/Queries/AgentPerformance.php:97` | | ✅ 0.26.1 |
| E11 | P1 | «Necesitan a una persona» y «Para hoy» cuentan los que esperan con otra regla que la lista (incluyen los chats en espera). | `InboxQuery.php:155` frente a `:83`, `HomeOverview.php:215` frente a `HomeConversations::waitingQuery` | | ✅ 0.26.1 |
| E12 | P1 | «Solo fuera de tu horario» promete atender los festivos y no los cuenta: un lunes festivo a las 10:00 no responde nadie. | `Agent/Support/AgentAttention.php:160-167` | | ✅ 0.26.1 |
| E13 | P1 | Conectar un sitio elige por defecto el primer negocio de la lista: una agencia que no se fija mezcla los datos de dos clientes. | `features/connect/ConnectPage.tsx:46` | | ✅ 0.26.1 |
| E14 | P1 | Plantilla de WhatsApp con imagen, video o documento en el encabezado: se manda la URL del ejemplo donde Meta pide el identificador de su carga de archivos (el código lo marca «[verificar]»). | `Messaging/Support/WaTemplateBuilder.php:37-38` | | ✅ 0.26.1 |
| E15 | P2 | Fechas: «Última compra: Hoy» para una compra de ayer (bloques de 24 h sin la zona del negocio) y «hace 0 días» o «hace 1 días» en el resumen sin IA. | `ContactHighlights.php:45`, `features/contacts/highlights.ts:73`, `ProfileSummary.php:95` | | ✅ 0.26.1 |
| E16 | P2 | Textos de potencial equivocados en Estrategias: «Pregunta si su pedido llegó bien» dice «108 ventas… pueden enseñarle a tus anuncios» (y dos más). | `Strategies/StrategyRegistry.php:78, 89, 104`, `lang/es/strategies.php:561, 565` | | ✅ 0.26.1 |
| E17 | P2 | El filtro «Con WhatsApp» de Personas filtra quién aceptó promociones, no quién tiene WhatsApp (da 0 en la demo con 133 teléfonos). | `features/contacts/filters.ts:76` | | ✅ 0.26.1 |
| E18 | P2 | Informes: el semanal de un negocio de servicios trae «Ventas $0, Pedidos 0, Ticket $0» (también al analista con IA); el PDF mensual muestra «Valor futuro… $0» sin servicio de predicciones. | `Reports/WeeklyReport.php:23`, `SendWeeklyReport.php:49-51`, `Agency/Reports/MonthlyReportFacts.php:168` | | ✅ 0.26.1 |
| E19 | P2 | Recomendaciones: «Revisa la configuración de Wompi en WooCommerce» lleva al tablero Embudo (vacío sin seguimiento); «Sobre todo por WhatsApp» toma el canal que más vendió en total. | `Insights/Detectors/PaymentMethodDetector.php:89`, `features/analytics/summary/narrative.ts:46-51` | | ✅ 0.26.1 |
| E20 | P2 | El límite de personas del plan no se revisa al invitar, y la comparación de planes muestra «0» donde no hay tope. | `InviteMember`, `features/billing/BillingPage.tsx:289, 370` | | ✅ 0.26.1 |
| E21 | P3 | Formatos y textos: «US$ 0.00»; «$ 954.273» junto a «$578.347»; «−30%» junto a «68 %»; «Escribir por messenger»; la miga del cotizador en una tienda; «con el botón de arriba» con el botón abajo; «La usan: … y 27 más»; «Revocar» cargando en todas las filas; campos internos («kind», «from») en el registro de actividad; textos de canales sin el chat de la web. | `Studio.tsx:320`, `Insights/Support/Impact.php:66-73`, `ConversationSales.tsx:24, 104`, `ProfilePage.tsx:142`, `nav.ts:408`, `ReportsPage.tsx:61`, `ToolsCatalog.tsx:15-23`, `TeamPage.tsx:288`, `features/audit/logic.ts:28`, `agent.json:254`, `inbox.json:468` | | ✅ 0.26.1 |
| E22 | P3 | Documentación y demo: `modulos.md` dice en §M07 que el WhatsApp oficial no manda archivos sueltos y en §M11 que sí; «Plantillas de WhatsApp» solo reconoce números oficiales y la demo de validación usa uno de demostración; la guía del MCP pide «Authorization: Bearer», que el conector de Claude podría no aceptar [confirmar]. | `docs/modulos.md:283` y `:704`, `features/channels/WaTemplatesPage.tsx:30`, `DemoValidationSeeder.php:161`, `locales/es-CO/integrations.json:147` | | ✅ 0.26.1 |

## 3. Nota de cada módulo

Qué tan completo y cuidado está cada uno hoy, de 1 a 5.

| Módulo | Nota | En una línea |
|---|---|---|
| Inicio (M23) | 4 | Sigue el enfoque; falla en la comparación del mes, el estado del agente y el celular. |
| Bandeja y agente con IA (M11) | 3,5 | La IA está muy completa; faltan básicos de mensajería (historial completo, empezar un chat, citas, formato). |
| Canales (M07) | 3 | Conexión y coexistencia bien resueltas; plantillas confusas e Instagram, Messenger y la web sin archivos. |
| Personas y perfil 360 (M03) | 3 | Lista y perfil completos; el perfil repite cifras y su botón principal saca de la plataforma. |
| Grupos de clientes (M04) | 3,5 | Constructor completo; nada sobre los chats y «Calculando…» el primer día. |
| Servicios y leads (M18) | 3,5 | El más amplio; falla el puente al chat y el uso diario (agenda, embudo, «Hoy»). |
| Resultados (M05) | 3 | Once tableros con conclusión; pensados para la tienda web, casi nada de conversaciones. |
| Anuncios y conversiones (M06) | 3 | Técnicamente completo; no dice cuánto dinero trajo ningún anuncio. |
| Inteligencia (M17) | 3 | Recomendaciones con «por qué»; ninguna mira los chats y las predicciones tardan. |
| Plantillas (M08) | 2,5 | Correo y SMS muy completos; WhatsApp repartido en dos pantallas y técnico. |
| Automatizaciones (M09) | 3,5 | Motor y constructor sólidos; no se ve el mensaje de cada paso. |
| Campañas (M10) y copiloto | 3 / 3,5 | Asistente, costo y ventana legal bien; faltan WhatsApp, el dinero en la lista y un calendario real. |
| Cumplimiento (M20) | 3 | Motor serio; al dueño casi no se le muestra. |
| Captación en el sitio (M12) | panel 3 · sitio 2 | Editor completo; en la tienda se ve genérico y sin la marca. |
| Puntos, VIP y saldo (M13) | panel 3,5 · sitio 2 | El hub está bien; en la tienda casi no se ve. |
| Referidos y afiliados (M14) | panel 3,5 · sitio 2 | Atribución y antifraude bien; el enlace solo se ve con sesión. |
| Reseñas y NPS (M15) | panel 3,5 · sitio 3 | Lista, carrusel y galería; falta lo que hace vender a Judge.me o Yotpo. |
| Comercio en el sitio (M16) | panel 3 · sitio 2,5 | Funciona; las tarjetas no venden solas y no muestran lo que generan. |
| Cuenta, equipo y «Tu negocio» (M01) | 3 | Cuidado; el registro de actividad se ve a medio hacer y faltan cosas prometidas. |
| Conexiones (M02) | 4 | Todo en un lugar y en palabras; el plugin se actualiza a mano. |
| API, webhooks y MCP (M19) | 3 | Completo para un programador, técnico para el dueño. |
| Plan y facturación (M21) | 3 | Se ve bien; no responde «¿vale lo que pago?». |
| Agencia (M22) y Plataforma | 3 | Tiene lo básico; no refleja las conversaciones ni ayuda a configurar muchos clientes. |
| Estrategias y asistente (M23) | 4 | Catálogo claro y asistente maduro; las prendidas no muestran bien su dinero. |

## 4. Mejoras por sección

### 4.1 Conversaciones (C)

| # | P | Mejora | Dónde está hoy | Tamaño | Estado |
|---|---|---|---|---|---|
| C1 | P1 | **Empezar un chat desde la plataforma:** «Nuevo chat» en la bandeja, y «Escribir» en el perfil, el lead, la cita, «Hoy» y los grupos abre o crea la conversación (texto libre dentro de 24 h, plantilla aprobada fuera). Lo que hoy se habla por `wa.me` no se registra ni se atribuye. | `routes/api/inbox.php` no crea conversaciones; `ProfilePage.tsx:145-151` ✔ | M | ✅ 0.27.0 |
| C2 | P1 | **El chat como lo ve el cliente:** formato de WhatsApp (`chatPieces`), enlaces que se tocan, tarjetas de producto y carrito (las de `WebChatRich`), el mensaje citado arriba de la burbuja, «Responder a este mensaje» y la cita para la IA cuando el cliente dice «ese». | `ChatMessages.tsx:199`; la cita se guarda en `InboundHandler.php:103` (`context_id`) y nadie la usa | M | ✅ 0.27.0 |
| C3 | P1 | **Productos con foto** desde la bandeja y el agente (foto con el texto de pie, hasta 3 a la vez). | `SendInboxMessage.php:252` manda solo texto | M | ✅ 0.27.0 |
| C4 | P1 | **Confirmar el pago de una transferencia en el chat:** del comprobante al pedido pendiente, que pasa a «procesando» en WooCommerce con una nota (comando nuevo del plugin), y «Recibimos tu pago» al cliente. | `RecordPaymentReceipt.php` deja el comprobante «sin verificar»; `api-connector.md` §6 sin comando de estado | L | ✅ 0.32.0 |
| C5 | P2 | **Estudio del agente:** arriba lo de hoy (atendiendo, esperando, vendido) y el texto de venta solo la primera vez; siete secciones en lugar de diez (hoy «Resumen» y «Desempeño», «Por revisar» y «Revisión y entrenamiento» se parecen); cifras que abren sus chats y se comparan con el periodo anterior. | `features/agent/Studio.tsx:208`; capturas del estudio en escritorio y celular | M | ✅ 0.32.0 |
| C6 | P2 | **Respuestas rápidas completas:** datos del contacto en el texto, archivos (catálogo en PDF, QR de Nequi, datos de la cuenta) y la ubicación del local. | `Models/QuickReply.php` solo texto; `Composer.tsx:513` | M | ✅ 0.32.0 |
| C7 | P2 | **«Recuérdame» y «Enviar más tarde»**, con la ventana de 24 h y el horario legal. | Solo existe «En espera» sin hora | M | ✅ 0.32.0 |
| C8 | P2 | **Menos ruido:** sin chat elegido, «3 esperan · Atender el siguiente» en lugar de una columna vacía; filtro por etiqueta (la API ya lo permite) y orden por quién lleva más esperando; «Convertir en procedimiento» y «Guardar como caso de prueba» dentro de «Más»; encabezado de una línea en el celular. | `features/inbox/api.ts:104`; captura de la bandeja en celular | S | ✅ 0.27.0 |
| C9 | P2 | **Fotos y PDF por Instagram, Messenger y el chat de la web** (la API de Meta los acepta por URL). | `MetaSocialDriver.php:339`, `WebChatDriver.php:74` | M | ✅ 0.32.0 |
| C10 | P2 | **Bienvenida y ausencia sin IA:** respuesta automática según el horario, con el tiempo de respuesta esperado, cuando la IA está apagada o sin servicio. | Hoy el cliente no recibe nada; solo se avisa al equipo | S | ✅ 0.32.0 |
| C11 | P2 | **Perfil de WhatsApp Business** (foto, descripción, dirección, horario, web) y hasta 4 preguntas sugeridas al abrir el chat, desde la plataforma. | No se editan | S | ✅ 0.32.0 |
| C12 | P3 | **Comentarios de Instagram y Facebook al chat:** quien comenta una palabra («PRECIO») recibe un mensaje privado y la conversación entra a la bandeja con el agente. | No se reciben comentarios | L | ✅ 0.32.0 |

### 4.2 Clientes y servicios (K)

| # | P | Mejora | Dónde está hoy | Tamaño | Estado |
|---|---|---|---|---|---|
| K1 | P1 | **Agregar una persona a mano** (nombre, WhatsApp, correo y de dónde viene el permiso) en Personas, en «Nueva cita» y en un lead nuevo. Hoy solo entra importando un CSV: una clínica no puede registrar a quien llama. | `routes/api/contacts.php`; `LeadController.php:91` y `BookingController.php:279` exigen un contacto existente | S–M | ✅ 0.27.0 |
| K2 | P1 | **Del lead y la cita al chat:** «Abrir chat» y los últimos mensajes en el panel del lead, su tarjeta y la cita. | `features/leads/types.ts:117`, `LeadDrawer.tsx:134-170` | S | ✅ 0.27.0 |
| K3 | P1 | **«Hoy» con lo que escribió el cliente,** «Abrir chat», «Llamar», «citas de hoy sin confirmar» y «no asistió ayer». | `features/today/types.ts:10-30` | S | ✅ 0.27.0 |
| K4 | P1 | **«Escribirles uno por uno» desde un grupo:** una lista tipo «Hoy» con el mensaje que sugiere la IA (función `reactivation`) y el envío con las reglas; y un «Hoy» para tiendas (próxima compra vencida, VIP en riesgo). | Hoy la única salida de un grupo es «Enviar campaña» | M | ✅ 0.27.0 |
| K5 | P1 | **Grupos según los chats:** escribió por un canal en N días, intención, tema (0.18.0), lo atendió la IA, calificación, etiqueta del chat (0.24.0) y casos como «preguntó el precio y no compró en 7 días». | `Segments/Definition/Fields.php`, `SegmentCompiler.php` solo miran lo que el negocio envía | M | ✅ 0.32.0 |
| K6 | P1 | **El agente cotiza con tu cotizador:** usa `QuoteEngine`, responde el rango y registra la cotización y el lead (el precio sale calculado, no inventado). | `ProcedureTemplates.php:34`: el procedimiento «cotizar» solo pregunta y pasa a una persona | M | ✅ 0.33.0 |
| K7 | P2 | **Un perfil sin repeticiones:** las cifras solo en Destacados (hoy «$582.800» aparece 5 veces) y textos en palabras («La estimamos desde su segunda compra»). | `ProfileQuery.php:74`, `ProfileHeader.tsx:182` | S | ✅ 0.27.0 |
| K8 | P2 | **Grupos calculados al instalar y al terminar la importación,** no «Calculando…» hasta las 02:40. | `SegmentLibrary.php:240-244` | S | ✅ 0.32.0 |
| K9 | P2 | **Ganado y Perdido al arrastrar** (zonas abajo, como Pipedrive): con seis etapas hoy quedan fuera de la pantalla. | `features/leads/Board.tsx:193` | M | ✅ 0.33.0 |
| K10 | P2 | **Una agenda que parezca agenda:** rejilla por horas, clic en un hueco crea la cita; cifras compactas en el celular. | `CalendarTab.tsx:205` (siete tarjetas «Sin citas») | M | ✅ 0.33.0 |
| K11 | P2 | **«Agregar a una automatización»** en el perfil y en las acciones en lote (el servidor ya lo permite). | `FlowController.php:249` sin pantalla | S | ✅ 0.32.0 |
| K12 | P2 | **«Pedir permiso» de promociones con dos botones** desde el perfil y la bandeja mientras la ventana está abierta, con la misma prueba de consentimiento. | Solo en los chats que llegan por QR (`WhatsAppLinkInbound`) | M | ✅ 0.32.0 |
| K13 | P2 | **Personas:** filtros por «¿Quién es?», campos propios y «escribió en los últimos N días»; columna «Último mensaje»; «Guardar como grupo». | `Contacts/Queries/ContactList.php` | M | ✅ 0.32.0 |
| K14 | P2 | **Leads:** buscar por nombre o teléfono, «Nuevo lead», filtros en una hoja en el celular (hoy se cortan). | `LeadsPage.tsx:133` | S | ✅ 0.33.0 |
| K15 | P3 | Posibles duplicados con «Fusionar»; importar Excel y contactos del celular (.vcf); describir un grupo con tus palabras; quitar miembros de un grupo fijo y «Usar en anuncios»; QR listo para imprimir; el texto de los leads de anuncios para el dueño (hoy lo manda a «Plataforma → Ajustes → Meta»). | `MergeDialog.tsx`, `ImportController.php:139`, `QrShare.tsx`, `LeadAdsController.php:295` | S–M | ✅ 0.33.0 |

### 4.3 Inicio y resultados (R)

| # | P | Mejora | Dónde está hoy | Tamaño | Estado |
|---|---|---|---|---|---|
| R1 | P1 | **Ventas desde conversaciones en Resultados,** según el periodo: total, IA y equipo, embudo, nota promedio y enlace a Desempeño. Responde la tarea 3 de la prueba con clientes. | `Analytics/Dashboards/SummaryDashboard.php` no usa `fromConversations` | M | ✅ 0.29.0 |
| R2 | P1 | **Una sola cifra de dinero del mes:** «Tu dinero del mes» con lo generado y, dentro, chats (IA y equipo) y automatizaciones; Resultados empieza en «Este mes». | Inicio muestra dos cifras del mes y Resultados una de 30 días | M | ✅ 0.29.0 |
| R3 | P1 | **Informes semanal y mensual con la métrica que guía:** lo vendido por chats (IA y equipo), chats resueltos y tiempo ahorrado; en servicios, contactos, citas y ganados. | `Reports/WeeklyReport.php:23` (cinco cifras fijas de tienda); el PDF mensual sin conversaciones | M | ✅ 0.29.0 |
| R4 | P1 | **Del anuncio al chat y a la venta:** por campaña y anuncio, el gasto, los chats, las ventas de esos chats y el retorno. Los datos ya se guardan. | `InboundHandler.php:364-366` guarda el anuncio de cada chat; el gasto por campaña ya está | L | ✅ 0.29.0 |
| R5 | P1 | **Inicio en el celular:** en la primera pantalla, «$2,19 M vendidos por chats este mes · 3 esperan · Atender». | Hoy, saludo y dos botones que repiten la barra | M | ✅ 0.29.0 |
| R6 | P2 | **Abrir cada cifra de Resultados** con la misma hoja del Inicio (que acepte fechas). | `home/detail` solo acepta mes, hoy o «mientras no estabas» | M | ✅ 0.33.0 |
| R7 | P2 | **Recomendaciones sobre los chats:** los que esperaron horas y compraron menos, temas que la IA siempre pasa a una persona («enséñale esto»), enlaces de pago sin pagar y chats de anuncios sin respuesta, cada una con su botón. | Ninguno de los 24 detectores mira los chats (`Insights/DetectorCatalog.php:43-66`) | M–L | ✅ 0.29.0 |
| R8 | P2 | **«Pregúntale a tus datos» con chats, leads y citas** («¿cuánto vendieron mis chats?»). | `Analytics/Semantic/Catalog.php:18-52` solo pedidos y visitas | M | ✅ 0.29.0 |
| R9 | P2 | **Gráficas que explican el cambio:** el periodo anterior punteado, marcas de «estrategia prendida» y «campaña enviada», barras para series diarias y la mayor caída junto a la cifra. | Una línea curva que dibuja montañas entre días sin ventas | M | ✅ 0.33.0 |
| R10 | P2 | **«Mientras dormías»** (lo que atendió y vendió el agente fuera del horario) y **tiempo ahorrado creíble** con lo que tarda de verdad el equipo. | `HomeConversations.php:47` cuenta 1 minuto por respuesta | S–M | ✅ 0.33.0 |
| R11 | P2 | **Recomendaciones que resuelven:** acciones de verdad en lugar de «Revisa X en Analítica» (10 de 24), y lo que vendió cada una atendida. | `Insights/Detectors/*` | M | ✅ 0.33.0 |
| R12 | P2 | **Predicciones desde el primer día:** calcular las básicas al importar, decir cuándo estarán listas y botones que prendan la estrategia. | `Intelligence/Jobs/ProcessImportedHistory.php:83-85` | M | ✅ 0.33.0 |
| R13 | P3 | Cifras sin dato como «—» con «falta el seguimiento»; estimados redondos («unos $2,3 M»); sin «3 esperan» tres veces ni ceros sueltos en el Inicio; anuncios sin jerga y sin pestañas vacías; encuesta con el aviso de salud de la web; dos nombres para la IA en lugar de tres; exportaciones programadas (pendientes en M05). | Capturas de Resultados, Anuncios, Recomendaciones y Encuesta | S | ✅ 0.33.0 |

### 4.4 Mensajes automáticos y campañas (M)

| # | P | Mejora | Dónde está hoy | Tamaño | Estado |
|---|---|---|---|---|---|
| M1 | P1 | **Textos de WhatsApp de la biblioteca para las automatizaciones prediseñadas** (carrito, pago pendiente, contraentrega, segunda compra…), enviados a Meta al prender la estrategia. Hoy un negocio que solo tiene WhatsApp no puede prender «Recupera carritos». | `Flows/Library/FlowLibrary.php:22-31`, `CreateFlowFromLibrary.php:59-64` (solo correo y SMS); los textos solo están en `DemoValidationSeeder.php:77-95` | M | ✅ 0.28.0 |
| M2 | P1 | **WhatsApp en una sola pantalla:** escribir o pedirle el texto a la IA, verlo como en el celular, «Enviar a Meta» y ver el estado; lista con nombre legible, primera línea y «se usa en 2 automatizaciones»; el rechazo de Meta en palabras con «Corregir con IA». | Dos pantallas que se contradicen; `TemplatesPage.tsx:261`, `WaTemplatesPage.tsx:113`, `copilot/Suggest.tsx:173-183` | L | ✅ 0.28.0 |
| M3 | P1 | **Ver el mensaje en cada paso de la automatización** (dos líneas en el paso, burbuja o miniatura en el panel, «Editar» o «Crear» ahí mismo). | `flows/builder/NodePanel.tsx:273-281` | M | ✅ 0.28.0 |
| M4 | P1 | **Cero claves técnicas** en automatizaciones y estrategias: «recordatorio de carrito» en lugar de `wa_abandoned_cart_1`; «cuando lleva 45 días sin volver (lo normal en tu tienda)». Las traducciones `flows.templateKeys` ya existen y nadie las usa. | `locales/es-CO/flows.json:600, 796`, `flows/catalog.ts:172`, `Strategies/Blocks/FlowBlock.php:62` | S | ✅ 0.28.0 |
| M5 | P1 | **Campaña de WhatsApp sin salir del asistente:** escribir el mensaje o pedírselo a la IA, enviarlo a Meta y «programar cuando Meta la apruebe»; el copiloto también propone WhatsApp nuevo. | `CampaignWizardPage.tsx:483-497` solo plantillas existentes | L | ✅ 0.28.0 |
| M6 | P1 | **Dinero y respuestas en campañas y automatizaciones:** ventas, pedidos y respuestas por campaña, el total del mes y «respondieron 84 → 12 ventas en el chat». | `CampaignsPage.tsx:143-156`, `Campaigns/Queries/CampaignReport.php` | M | ✅ 0.28.0 |
| M7 | P2 | **El calendario comercial propone WhatsApp** cuando hay número oficial (hoy todas las sugeridas son de correo, aun sin correo). | `Campaigns/Support/CommercialCalendar.php:392` | S | ✅ 0.28.0 |
| M8 | P2 | **Automatizaciones:** tres sugeridas debajo de la lista con lo que está en juego y «Activar»; columnas «entraron → recibieron → compraron» y «Medir con grupo de control» en un clic. | `SaveFlow.php:48`; la lista queda vacía debajo | S | ✅ 0.34.0 |
| M9 | P2 | **Editor de WhatsApp:** la burbuja al lado con datos de un cliente, variables como fichas legibles, un solo estado (el de Meta) y «Enviarme una prueba» por WhatsApp. | `TemplateEditorPage.tsx:248, 278, 561, 593`, `TemplateController.php:195` | M | ✅ 0.28.0 |
| M10 | P2 | **Reglas de envío a la vista y ajustables:** horario legal del país, próximos festivos, topes de frecuencia y lo aplazado esta semana y por qué. | Topes fijos al crear (`CreateWorkspace.php:119`), sin pantalla | S–M | ✅ 0.34.0 |
| M11 | P2 | **«Cuántos te dejan escribirles»** en Consentimiento: por canal, en número y %, cómo cambia, de dónde llegan y cómo subirlo. | La pantalla no muestra cifras | M | ✅ 0.34.0 |
| M12 | P2 | **Pausar y ver resultados de una automatización en el celular.** | `builder/MobileFlowView.tsx` solo la lista de pasos | S | ✅ 0.34.0 |
| M13 | P3 | Calendario por mes; cupón único por persona en campañas (pendiente en M10); carrusel de productos (prometido en M08); ideas del copiloto con tus números; política de privacidad guiada [validar con abogado]; quitar la entrada «Copiloto» del menú. | Especificación M08, M10, M20 | M–L | ✅ 0.34.0 |

### 4.5 Tu web y fidelización (W)

| # | P | Mejora | Dónde está hoy | Tamaño | Estado |
|---|---|---|---|---|---|
| W1 | P1 | **Vista previa fiel:** el editor pinta el widget con el mismo paquete del sitio en un iframe (como `PagePreviewFrame`). Hoy la barra sale oscura en el panel y amarilla en el sitio, y el botón de WhatsApp es burbuja en uno y píldora en el otro. | `features/onsite/Preview.tsx` («una aproximación») | M | ✅ 0.30.0 |
| W2 | P1 | **Todos los widgets y slots con la marca:** aplicar los seis valores del diseño (también `accent_text` e `image_layout`; con `image_left`, que es el de fábrica, la imagen empuja el botón fuera de la pantalla) y el color de la tienda en «avísame», recomendaciones y banners. | `tracker/widgets/lib/dom.ts:31`, `lib/forms.ts`, `capture.ts`; `PublicWidgetConfig.php:147-184` | M | ✅ 0.30.0 |
| W3 | P1 | **«Recíbelo por WhatsApp» en el popup y la ruleta:** un botón abre WhatsApp con la referencia del widget y el agente entrega el cupón; el contacto llega con el chat abierto y el consentimiento registrado. | Ya existen `whatsapp_links`, `WhatsAppLinkInbound` y los botones `igr_optin:` | M | ✅ 0.30.0 |
| W4 | P1 | **Popup al nivel de Privy u OptinMonster:** botón ancho, «No, gracias», hoja inferior en el celular, vencimiento del cupón y «Aplicar a mi carrito». | Botón pequeño a la izquierda; el cupón solo trae «Copiar» | M | ✅ 0.30.0 |
| W5 | P1 | **Medir vistas, clics y ventas de recomendaciones y banners** (principio 7). | `tracker/widgets/commerce.ts` no registra nada | M | ✅ 0.30.0 |
| W6 | P1 | **El programa de puntos visible en la tienda:** lanzador flotante de recompensas (prometido en M13), `[igr_program]` con el `GET /p/{key}/program` que ya existe, y «Mis recompensas» con historial, formas de ganar, el color de la marca y, para el invitado, el programa con un botón de registro. | `connector/src/Onsite/Slots.php`, `routes/public/loyalty.php:20`, `widgets/loyalty.ts:39` | L | ✅ 0.30.0 |
| W7 | P2 | **Invitar a referir en la página de gracias** del pedido (slot `thankyou`) y de la reseña, con «Comparte por WhatsApp» y el regalo del amigo; el texto para compartir como burbuja de WhatsApp en el panel. | `reviews/thanks.blade.php`, `ProgramTab.tsx:283` | M | ✅ 0.34.0 |
| W8 | P2 | **Tarjetas que venden:** «Agregar al carrito», «Llévalos juntos» con el total y recomendaciones automáticas en la ficha y el carrito con un interruptor. | `productCard` en `lib/dom.ts` sin botón; solo por shortcode | M | ✅ 0.34.0 |
| W9 | P2 | **Botón de WhatsApp con contexto:** color elegible, saludo con horario y el texto prellenado con el producto de la ficha. | `widgets/lib/wa.ts:10` (color fijo) | S | ✅ 0.30.0 |
| W10 | P2 | **Reseñas que venden:** resumen con IA en la ficha (prometido en M15), filtros («Con fotos», estrellas), «Escribir reseña» y el formulario público con la marca. | `PublicReviewsController`, `widgets/reviews.ts`, `reviews/layout.blade.php` (`#2563eb`) | M | ✅ 0.34.0 |
| W11 | P2 | **Galería y editor:** miniatura real de cada plantilla, tres o cuatro estilos de diseño y subir la imagen (hoy solo por URL). | `OnsitePage.tsx`, `ContentEditor.tsx:160-215` | M | ✅ 0.34.0 |
| W12 | P3 | Quiz con barra de progreso, opciones con imagen y resultados en rejilla; lista de widgets como tarjetas en el celular; en cada pantalla, dónde aparece en la tienda (shortcodes y bloques con «Copiar»). | `widgets/quiz.ts`; capturas del panel en celular | S–M | ✅ 0.34.0 |

### 4.6 Configuración, cuenta y agencia (A)

| # | P | Mejora | Dónde está hoy | Tamaño | Estado |
|---|---|---|---|---|---|
| A1 | P1 | **El agente en el plan de entrada,** o una prueba del agente de 14 días. Decisión de negocio: ver §5. Resuelto con el plan de entrada «Conversaciones» (bandeja, agente con IA, servicios y agenda; USD 59 / COP 239.000, aprobado por el dueño el 10 de diciembre de 2026). | `config/igr-plans.php:44-46, 57-59, 75-77` ✔ | S o M | ✅ 0.26.1 |
| A2 | P1 | **«Lo que te devolvió la plataforma» en Plan y facturación:** «Este mes generó $3.899.400; pagas $1.399.000: 2,8 veces», con el mes anterior y el detalle. | La página no muestra el dinero generado | M | ✅ 0.29.0 |
| A3 | P1 | **Agencia: copiar el agente y las estrategias entre clientes** (`AgentConfig::snapshot()` ya existe), «Copiar esta estrategia a…» y «Cliente nuevo con un kit» por tipo de negocio. | `Agency/Portable/PortableExporter.php:36` no copia el agente | L | ✅ 0.31.0 |
| A4 | P1 | **Agencia: salud por conversaciones:** WhatsApp caído, agente apagado, chats esperando, asistente sin terminar y ventas desde conversaciones. | `Agency/Queries/AgencyOverview.php:86` solo mira la web | M | ✅ 0.31.0 |
| A5 | P1 | **Reporte mensual** con chats atendidos, resueltos por la IA, tiempo ahorrado y retorno frente al precio; «Revisar antes de enviar», una nota de la agencia y «Enviar a todos». | `Agency/Reports/MonthlyReportFacts.php:94-104` | M | ✅ 0.29.0 |
| A6 | P1 | **El plugin se actualiza desde WordPress** (o solo) y la agencia ve los sitios con el plugin viejo. Con 30 clientes no es viable subir el zip a mano en cada versión. | `connector/src/Admin/UpdateNotice.php` solo avisa | M | Fuera: lo cubre Imagina Updater |
| A7 | P2 | **«Tus estrategias» arriba con su dinero,** su cambio frente al mes anterior y «Ver los pedidos»; en el celular, las cifras en una fila y una sola barra de pestañas. | `StrategiesPage.tsx:131` | M | ✅ 0.34.0 |
| A8 | P2 | **Registro de actividad legible:** un texto por acción (hoy 144 de 216 salen como «Otro cambio en…»), «antes → después», filtros (equipo, exportaciones y borrados, soporte de la agencia) y exportar. | `AuditLogController.php:18` (200 filas, sin filtros) | M | ✅ 0.31.0 |
| A9 | P2 | **Invitar con enlace y reenviar** desde Equipo (la agencia y Plataforma ya muestran el enlace). | `MemberController.php:58` | S | ✅ 0.31.0 |
| A10 | P2 | **Kit de marca:** subir el logo, tomar logo y colores de la web al conectarla (prometido en M01) y usarlos por defecto en el chat, los widgets y los correos. | `brand_kit` sin uso; `WidgetSchema.php:176` (`#4F46E5`) | M | ✅ 0.30.0 |
| A11 | P2 | **Un solo horario por día** con «cerrado en festivos», para el negocio y el agente; el asistente lo pide e invita al equipo. | `WorkspaceController.php:62-65` (una franja); la ficha del agente tiene otro horario en texto libre | M | ✅ 0.34.0 |
| A12 | P2 | **Conexiones con el siguiente paso:** «Siguiente: conecta tu correo» con su botón y esenciales según el tipo de negocio, WhatsApp primero (hoy un negocio sin WordPress nunca llega a 4 de 4). | `ConnectionsPage.tsx:39` | S | ✅ 0.34.0 |
| A13 | P2 | **Plan en palabras:** «diciembre de 2026» en lugar de «Periodo 2026-12», «Aún no calculamos tu uso · Actualizar», sin conteos internos ni cajas con borde dentro de la tarjeta. | `BillingPage.tsx:104` | S | ✅ 0.34.0 |
| A14 | P3 | Sesiones activas y «Cerrar este negocio» (prometidos en M01); Ecosistema primero y conectar productos Imagina sin copiar tokens; MCP con OAuth; franja «Estás como soporte en X · Volver» y demo de agencia (`igr:seed-demo --agencia`); consola de Plataforma con resumen del negocio y facturar el mes en lote. | `routes/ai.php:12`, especificación M01, M19 y M22 | M | ✅ 0.34.0 |

## 5. Orden propuesto

Por patrón (§1) y por lo que más pesa en la métrica que guía. Cada versión se puede publicar sola.

1. **0.26.1 — Arreglos.** E1 a E14 y lo pequeño de E15 a E22. Días, no semanas: casi todos son de horas.
2. **0.27.0 — Todo pasa por el chat.** C1, C2, C3, C8, K1, K2, K3, K4 y K7. El puente al chat y la bandeja completa:
   es la pantalla que se usa todo el día y donde más se nota lo «básico».
3. **0.28.0 — WhatsApp de punta a punta en los mensajes.** M1 a M7 y M9. Que prender «Recupera carritos» con solo
   WhatsApp funcione en un paso, y que una campaña de WhatsApp no obligue a salir del asistente.
4. **0.29.0 — Las ventas del chat en todas partes.** R1 a R5, R7, R8, A2 y A5, más R4 (del anuncio a la venta). La
   métrica que guía en Resultados, los informes, el plan y el reporte de la agencia, con una sola cifra.
5. **0.30.0 — Tu web al nivel del chat.** W1 a W6, W9 y A10. Los widgets con la marca, una vista previa fiel, captar
   hacia WhatsApp y la fidelización visible en la tienda.
6. **0.31.0 — Agencia sin esfuerzo.** A3, A4, A8 y A9. A6 queda fuera por decisión del dueño: el plugin se actualiza
   con Imagina Updater.
7. **0.32.0 — El chat completo.** C4 (confirmar pagos, con el comando nuevo del plugin 0.1.11), C5, C6, C7, C9 a C12, y de Clientes K5, K8, K11, K12 y K13 (grupos según los chats, Personas con filtros y pedir permiso), que quedaron listos a tiempo.
8. **0.33.0 — Clientes y resultados.** K6, K9, K10, K14, K15, R6 y R9 a R13.
9. **0.34.0 — Mensajes, web y cuenta.** M8, M10 a M13, W7, W8, W10 a W12, A7 y A11 a A14.

**Decisión del dueño (A1):** los planes de entrada no traen al agente. Opciones: un plan «Conversaciones» de entrada
(`estrategia.md` §6) o una prueba del agente de 14 días en todos los planes. Es una decisión de precio, no técnica: el
cambio de configuración es de horas y la prueba de 14 días, de uno a dos días.
