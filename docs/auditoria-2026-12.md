# Auditoría de módulos e integraciones — diciembre de 2026

Revisión de cada módulo, función e integración sobre la 0.74.1, buscando errores de interfaz y de funcionamiento, cosas
que se podían haber hecho mejor, herramientas a medias e integraciones que no aprovechan lo que ya pueden hacer. Es la
lista de trabajo: cada punto se actualiza en el mismo commit que lo resuelve. No repite lo que ya cerró
`docs/revision-modulos-2026-12.md` ni lo que quedó en espera por decisión del dueño.

**Cómo se hizo:** lectura del código de las dos puntas (panel, hub, plugin y script del navegador) en diez grupos;
documentación vigente de cada proveedor para saber qué permite; y un recorrido por todas las pantallas con las tres demos
(tienda, servicios y agencia) en computador y celular, además de pulsar los botones de cada una. **No se probó** contra
cuentas reales de Meta, Google, pasarelas ni una tienda WooCommerce en vivo.

**Prioridades:** P0 = pierde mensajes, dinero o datos, o hace creer algo que no pasa. P1 = estorba el uso diario. P2 =
mejora clara. P3 = pulido (§5). **T** (tamaño): S = horas, M = 1 a 2 días, L = más. **✔** = comprobado una segunda vez al
cerrar la auditoría, en el código o reproduciéndolo; los demás los comprobó quien revisó el grupo y se confirman al
tomarlos. **Estado:** ✅ hecho (versión) · 🔧 en curso · ⏳ pendiente · ✖ descartado.

**Resultado:** 22 P0, 85 P1 y 102 P2, más el pulido. La base es buena (§8): casi nada de lo grave está en el camino
normal del primer día; está en el segundo día, cuando algo se cae, se reconecta, se une, se devuelve o se corrige.

---

## 1. Lo que se repite

1. **Cuando algo falla, la app dice que está bien.** El canal que no envía sigue «Conectado», la campaña sin enviar dice
   «Enviada», la factura sin correo dice «enviada», «Comprobar conexión» borra el aviso y nadie se entera si la IA se
   quedó sin saldo o si no hay copias. → M3, M9, F2, F8, F11, W8, W13, G4, G5, A3, A4, I7.
2. **Reconectar es peor que conectar.** Se parte el historial, se borran ajustes, no se puede cambiar un token vencido y
   lo que llega mientras tanto se bota. → B3, W1, W5 a W9, I8.
3. **La misma cifra da distinto según la pantalla.** Fecha del pedido o fecha de pago, mes contra mes, dólares contra
   pesos, con o sin cobros por enlace. → R1 a R11, R16, R18.
4. **«20.000» puede guardarse como 20.** Hay un lector de montos bueno y la mitad de los formularios no lo usa. → C2.
5. **WooCommerce no se porta como suponemos.** Estados de envío propios, pagos PSE y Efecty pendientes, pedidos editados
   o borrados, envío en el enlace de pago, respuestas de los formularios. → S1, I1 a I3, I5, I6.
6. **Se pierde el hilo de la persona.** Dos perfiles que se unen, dos mensajes a la vez, el lead que no muestra lo que
   escribió. → C1, B1, I3 y C4.
7. **Ya tenemos el permiso y no lo usamos.** Ventas de anuncios de clic a WhatsApp, pedidos del catálogo, leads
   calificados a Google, 90 días de gasto, estado del número. → §4.

## 2. Para corregir ya (P0)

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| B1 | P0 | S | Dos mensajes casi a la vez de un cliente nuevo: uno se pierde o el chat se parte en dos. | `Messaging/Inbound/InboundHandler.php:158`, `database/migrations/2026_11_20_000100_create_phase2_tables.php:205`, `database/migrations/2026_11_18_000300_create_contacts_tables.php:53` | Un candado corto por cuenta y número, `createOrFirst` para el chat, y guardar mensaje y chat en una sola transacción. Una tarea que recupere los mensajes entrantes que hoy estén sin chat. | ✔ | ✅ 0.75.0 |
| B2 | P0 | S | Una nota interna a medias puede salirle al cliente. | `features/inbox/lib.ts:111-119`, `features/inbox/Composer.tsx:103-107`, `InboxPage.tsx:199` | Guardar el modo (cliente, nota, para la IA) junto con el texto y restaurar los dos. | ✔ | ✅ 0.75.0 |
| B3 | P0 | S | Pausar un número bota los mensajes de los clientes, sin avisar. | `features/channels/AccountCard.tsx:157-166`, `Messaging/Http/Api/ChannelController.php:400-407`, `Messaging/Sending/WebhookProcessor.php:91-95` | En pausa, seguir guardando lo que llega y solo frenar los envíos y la IA. Como mínimo, confirmar con «No recibirás los mensajes de tus clientes mientras esté en pausa» y mostrar el aviso en la bandeja. | ✔ | ✅ 0.75.0 |
| G1 | P0 | S | La IA puede decirle al cliente un precio redondo que no existe, o aceptar un regateo. | `Ai/Support/NumberValidator.php:103-107`, `Ai/Agent/Support/ReplyGuard.php:74-78`, `Ai/Agent/SalesAgent.php` | En todo lo que lee un cliente, los montos deben ser exactos (o ≤ 1 %); el redondeo queda solo para informes y análisis. Los porcentajes se comparan solo con datos que sean porcentajes, y «2x1» y montos en letras cuentan como promesa. | ✔ | ✅ 0.75.0 |
| M1 | P0 | S | Quien se da de baja sigue recibiendo la promoción que ya estaba en la fila. | `Messaging/Jobs/SendMessageJob.php:114-145`, `Messaging/Sending/UnsubscribeService.php:29-49`, `Messaging/Console/RequeueDeferredCommand.php:25-30` | Antes de llamar al proveedor, volver a revisar permiso, bajas y registro de excluidos (sin gastar otra vez el cupo de frecuencia) y cerrar el mensaje como «se dio de baja». Para carritos, revisar también si ya compró. | ✔ | ✅ 0.75.0 |
| M2 | P0 | S | «No más, gracias», «cancelar» o «talla baja» dan de baja al cliente y la IA no le contesta. También «para» y «cancelar» como respuesta a la propia IA o a un recordatorio de cita. | `config/igr-messaging.php:155-160`, `Messaging/Inbound/InboundHandler.php:194-207`, `Inbox/Listeners/OnInboundMessage.php:157` | Dejar como baja inmediata solo lo inequívoco («baja» sola, «darme de baja», «stop», «no me escriban»…). Las ambiguas valen solo si lo último que se le envió fue una promoción. | ✔ | ✅ 0.75.0 |
| M3 | P0 | M | Con un dominio de correo nuevo la campaña dice «Enviada» cuando casi nada ha salido, y ya no se puede detener. | `Campaigns/Actions/CampaignSender.php:181`, `Messaging/Jobs/SendMessageJob.php:138-145`, `config/igr-messaging.php:143` | No cerrar la campaña mientras tenga mensajes en la fila o aplazados; que pausar y cancelar también los detenga; avisar en la revisión «Tu dominio es nuevo: esto tomará unos 7 días»; y dejar pasar primero los correos de servicio. | ✔ | ✅ 0.75.0 |
| C1 | P0 | M | Al unir dos perfiles, el chat queda mudo y se pierden de vista el lead y las citas. | `Contacts/Actions/MergeContacts.php:46-92`, `Identity/IdentityResolver.php:133`, `Consent/Policy/SendPolicy.php:263-277` | Mover en la misma operación todo lo que tenga `contact_id`. Si los dos tienen chat en el mismo número, juntar los mensajes en uno y conservar asesor, etiquetas y ventana de 24 horas. | ✔ | ✅ 0.75.0 |
| C2 | P0 | S | Un lead de $850.000 se guarda como $850. También los cupones y descuentos del chat y los montos de las automatizaciones («20.000» → $20). | `features/leads/MoveDialog.tsx:36`, `LeadDrawer.tsx:375`, `NewLeadDialog.tsx:34`, `features/inbox/SellDialogs.tsx:388`, `features/flows/builder/NodePanel.tsx:340` | Usar `parseAmount` (`resources/js/features/payments/payments.ts:18`), que ya entiende todos esos formatos y se usa al cobrar. Mostrar debajo el valor ya formateado antes de guardar. | ✔ | ✅ 0.75.0 |
| S1 | P0 | M | Un pedido pagado que pasa a «Enviado» o «Entregado» deja de contar como venta. | `connector/Collectors/OrderCollector.php:113-130`, `Commerce/Projectors/OrderProjector.php:284-292`, `config/igr.php:91-93` | No quitarle lo pagado a un pedido que ya lo estaba, salvo que se cancele, falle o se reembolse; contar como pagados los estados de envío conocidos; y una pantalla en el detalle del sitio para elegir estados pagados y métodos de contraentrega. | ✔ | ✅ 0.75.0 |
| S2 | P0 | S | La devolución total de un pedido le quita el cashback dos veces al cliente. | `connector/Collectors/OrderCollector.php:113`, `Loyalty/Listeners/LoyaltyEventListener.php:19,40`, `Loyalty/Jobs/ProcessLoyaltyEvent.php:69-71` | Restar lo ya descontado del cashback de ese pedido, como se hace con los puntos. | ✔ | ✅ 0.75.0 |
| S3 | P0 | S | El saldo se puede gastar dos veces si el primer pago falla. | `Loyalty/Actions/OrderLifecycle.php:144-148`, `Loyalty/Actions/ReleaseWalletHolds.php:77` | Con un pago fallido no liberar todavía (que lo haga la limpieza de 24 horas); al cancelar, apagar el cupón; y si llega pagado un pedido con un cupón ya liberado, volver a descontarlo. | ✔ | ✅ 0.75.0 |
| S4 | P0 | S | «Usar saldo» descuenta más de lo que el cliente ahorra. | `connector/Onsite/Wallet.php:169`, `Loyalty/Actions/RedeemWallet.php:71-88`, `Loyalty/Actions/OrderLifecycle.php:189-192` | Mandar el total de productos sin envío y, al pagarse, confirmar solo lo que el cupón rebajó de verdad. | ✔ | ✅ 0.75.0 |
| R1 | P0 | S | El retorno de los anuncios mezcla dólares con pesos. | `Measurement/AdSpend/ImportAdSpend.php:52`, `MetaSpendImporter.php:64`, `Analytics/Dashboards/ChannelsDashboard.php:51-53` | Usar en los dos tableros la misma conversión por día de «Chats y ventas», con la nota de la tasa. Si falta la tasa, decirlo en lugar de sumar. | ✔ | ✅ 0.75.0 |
| R2 | P0 | S | Al conectar los anuncios solo se traen 3 días de gasto y el retorno sale unas 10 veces más alto. | `Measurement/ModuleServiceProvider.php:38`, `Measurement/Console/ImportAdSpendCommand.php:19`, `ChannelsDashboard.php:77` | Al conectar la cuenta, traer 90 días en segundo plano y, si hubo días fallidos, pedir desde el último día guardado. Mientras el periodo no esté cubierto, mostrar «gasto desde el 12 de diciembre» y no calcular el retorno. | ✔ | ✅ 0.75.0 |
| F1 | P0 | S | Los avisos del navegador a compradores nunca salen, y la app dice que sí. | `Messaging/Jobs/SendMessageJob.php:83`, `Messaging/Sending/DefaultMessageDispatcher.php:319`, `config/horizon.php:224` | Agregar `messages:push` a los dos perfiles y una prueba que recorra todos los canales. Antes de activarlo, descartar los avisos viejos acumulados: si no, saldrán de golpe avisos de hace días. | ✔ | ✅ 0.75.0 |
| W1 | P0 | S | El cliente cambia de celular y su WhatsApp queda desconectado aquí para siempre, aunque Meta lo reconecte solo. | `Messaging/Channels/Drivers/MetaCloudDriver.php:47`, `Messaging/Actions/DisconnectWhatsAppFromMeta.php:30-40`, `Messaging/Sending/WebhookProcessor.php:93` | Con `ACCOUNT_OFFBOARDED`, un estado «Reconectando con Meta» que frena los envíos pero sigue recibiendo; con `ACCOUNT_RECONNECTED`, volver a activo y a principal y suscribir otra vez la cuenta. Avisar al dueño solo si pasan varias horas. | ✔ | ✅ 0.75.0 |
| W2 | P0 | M | Las ventas que se cierran en los chats de anuncios nunca se le avisan a Meta. | `Measurement/Conversions/TargetRegistry.php:29-38`, `Measurement/Listeners/ConversionRouter.php:81`, `Services/Leads/Jobs/SendQualifiedLead.php:62` | Al pagarse un pedido o ganarse un lead, si el contacto llegó por un anuncio con `ctwa_clid` en el plazo, mandar `Purchase` por mensajería con valor y moneda, una vez por pedido y sin repetir el que sale por la web. | ✔ | ✅ 0.75.0 |
| I1 | P0 | M | El «enlace de pago» que se manda por el chat no cobra el envío ni pide la dirección. | `features/inbox/SellDialogs.tsx:242`, `Inbox/Actions/SendInboxMessage.php:623-645`, `connector/Commands/Handlers/OrderCreatePaymentLink.php:39-86` | Ya: «Enviar carrito listo» como única opción para productos físicos, y el enlace de pago solo para servicios y virtuales. Después, pedir ciudad y dirección, traer las tarifas de la tienda y sumar el envío. | ✔ | ✅ 0.80.0 |
| I2 | P0 | M | La automatización «Pago pendiente» no funciona con PSE, Efecty, Nequi ni ninguna pasarela en línea. | `config/igr.php:94`, `connector/Connection/RemoteConfig.php:26`, `connector/Collectors/OrderCollector.php:133` | Avisar «pago pendiente» con cualquier pasarela a los 20 minutos; primer recordatorio a los 30 o 45 (WooCommerce cancela a los 60); con transferencia, mandar los datos de la cuenta en vez de un enlace; y elegir en el panel qué métodos son manuales. | ✔ | ✅ 0.75.0 |
| I3 | P0 | M | Lo que la persona responde en el formulario del sitio se bota antes de salir de WordPress. Y lo que sí llega de los anuncios tampoco se ve en el lead. | `connector/Collectors/Forms/FieldMapper.php:24` y `:61`, `Capture/LeadAds/ImportAdLead.php` | Mandar todas las respuestas con su pregunta (menos contraseñas, tarjetas y cédulas), elegir por formulario qué no sale y mostrarlas en el lead y en el perfil. De paso arranca «Inscripción a evento», que hoy no sale con formularios del sitio. | ✔ | ✅ 0.75.0 |
| I4 | P0 | S | Imagina Whats: lo que un cliente escribe a otro de tus números entra al chat del número equivocado. | `Messaging/Channels/Drivers/ImaginaWhatsDriver.php:96-108`, `tests/Feature/Messaging/ImaginaWhatsTest.php:467-473`, `Messaging/Inbound/InboundHandler.php:79` | Descartar el entrante cuyo destinatario no sea el número de la conexión (si no viene, dejarlo pasar y anotarlo). Son pocas líneas y una prueba. Revisar también las bajas (`:132-136`), que se aplican igual en cada negocio. | ✔ | ✅ 0.75.0 |

**Al corregir F1:** antes de atender la cola `messages:push`, descartar los avisos acumulados desde la 0.57.0; si no, a los
compradores les llegan de golpe avisos de hace semanas.

## 3. Por módulo (P1 y P2)

### Bandeja, comentarios y tableros

Repetidos: B4 va en C2.

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| B5 | P1 | S | Con la app cerrada, los avisos se tapan entre sí y solo suena el primero. | `Inbox/Push/WebPushNotifier.php:99-104` | Una etiqueta por chat, pedido o cita, y `renotify: true`. | ✔ | ✅ 0.77.0 |
| B6 | P1 | S | Quien atiende dos negocios en el mismo navegador solo recibe avisos de uno, y la pantalla dice «Activo». | `features/inbox/usePush.ts:23-29`, `Inbox/Push/WebPushNotifier.php:31`, `InboxSettingsController.php:252` | Preguntarle al hub si este navegador está registrado en este negocio, permitir un registro por negocio, agregar «Desactivar» y quitar el registro al cerrar sesión. | ✔ | ✅ 0.78.0 |
| B7 | P1 | S | Un fallo pasajero de red o del servidor borra el chat y la lista de la pantalla. | `features/inbox/ChatPane.tsx:123`, `ConversationListPane.tsx:493`, `ContactPanel.tsx:64` | Mostrar el error solo si no hay nada que mostrar. Con datos, una línea pequeña: «Sin conexión, reintentando». | ✔ | ✅ 0.78.0 |
| B8 | P1 | M | Buscar a un cliente no encuentra sus chats cerrados ni entiende el apellido. | `ConversationListPane.tsx:46`, `Inbox/Queries/InboxQuery.php:127-129` | Al buscar, mirar todos los estados y marcar los cerrados en la fila. Cruzar todas las palabras y aceptar los últimos 4 dígitos del teléfono. Decir cuándo hay más resultados de los que se muestran. | ✔ | ✅ 0.78.0 |
| B9 | P1 | M | Nadie se entera de que llegó un comentario, ni siquiera una queja. | `Messaging/Comments/AnswerComment.php:132`, `Messaging/Comments/MetaCommentWebhook.php:85-90`, `features/comments/api.ts` | Un aviso en la campana y en el celular para las quejas y lo que quede «Para revisar», el número en el menú y que la página se actualice cada minuto. | ✔ | ✅ 0.78.0 |
| B10 | P1 | M | Los tiempos de Métricas hacen quedar mal a asesores que respondieron bien. | `Inbox/Actions/SendInboxMessage.php:294-303`, `UpdateConversation.php:63-71`, `Inbox/Queries/InboxMetrics.php:55-59` | Medir a la persona desde que el chat empezó a esperarla (el traspaso), mostrar aparte la respuesta de la IA, empezar un ciclo nuevo al escribir en un chat cerrado y usar lo mismo en «Ventas sin cerrar». |  | ✅ 0.76.0 |
| B11 | P2 | S | Reenviar por mala señal puede mandar el mensaje dos veces. | `features/inbox/Composer.tsx:257`, `SendInboxMessage.php:100-102` | Conservar el identificador mientras el texto no cambie. |  | ✅ 0.78.0 |
| B12 | P2 | S | «Disponible» se apaga solo al salir de la Bandeja, y nadie lo dice. | `features/inbox/InboxPage.tsx:374-391`, `Inbox/Actions/InboxPresence.php:23` | Avisar desde cualquier pantalla de la app. Mientras tanto, decir junto al interruptor «Solo con la bandeja abierta». |  | ✅ 0.78.0 |
| B13 | P2 | S | Al volver la conexión, la bandeja no se pone al día. | `lib/realtime.ts:89-90` | Al reconectar, pedir de nuevo la lista, el chat abierto y los números. |  | ✅ 0.78.0 |
| B14 | P2 | S | Con la app abierta y los avisos activados, cada mensaje avisa dos veces. | `features/inbox/InboxAlertsHost.tsx:84-105` | No mostrar el del sistema si hay una ventana de la app a la vista. |  | ✅ 0.77.0 |
| B15 | P2 | S | En Android, un aviso con la pestaña en segundo plano puede tumbar la bandeja. | `features/inbox/calls/CallsHost.tsx:189`, `InboxAlertsHost.tsx:94` | Mostrar el aviso con el trabajador de la app (`showNotification`) y proteger la llamada. |  | ✅ 0.78.0 |
| B16 | P2 | S | Los asesores de un equipo no reciben el aviso en pantalla de los chats en su cola. | `features/inbox/lib.ts:716-719` | Mandar el equipo en la señal y avisar a sus miembros. |  | ✅ 0.78.0 |
| B17 | P2 | S | Dos asesores en el mismo tablero no ven lo que mueve el otro. | `features/boards/api.ts`, `Boards/Http/BoardController.php:89-121`, `Boards/Actions/PlaceCard.php:50` | Una señal por tablero, o actualizar cada 15 a 30 s mientras está abierto. |  | ✅ 0.78.0 |
| B18 | P2 | M | «Leído» es de todo el equipo, y se marca aunque nadie esté mirando. | `features/inbox/ChatPane.tsx:119-121`, `Inbox/Actions/UpdateConversation.php:246-249` | Marcar leído solo con la pestaña a la vista y si quien abre es el dueño del chat (o si no tiene dueño), y agregar «Marcar como no leído». |  | ✅ 0.78.0 |
| B19 | P2 | S | El cierre por inactividad no respeta lo que el asesor dejó programado. | `Inbox/Actions/CloseIdleChats.php:67-83` | Saltar los chats con algo programado o con un recordatorio pendiente, y decidir qué pasa con «En espera». |  | ✅ 0.78.0 |
| B20 | P2 | S | El cupón y el enlace de pago se crean antes de saber si el mensaje puede salir. | `Inbox/Actions/SendInboxMessage.php:104-113` | Revisar primero si se puede enviar y, si falla después, devolver el código o el enlace creado. |  | ✅ 0.78.0 |
| B21 | P2 | M | Los archivos se mandan de a uno. | `features/inbox/Composer.tsx:616` | Una fila de archivos pendientes, uno por mensaje; de entrada, avisar que solo se tomó el primero. |  | ✅ 0.78.0 |
| B22 | P2 | S | El menú de respuestas rápidas se calla las que no caben. | `features/inbox/Composer.tsx:643`, `lib.ts:81` | Un buscador en el menú y la lista completa con desplazamiento. |  | ✅ 0.78.0 |
| B23 | P2 | S | No se le puede cambiar el nombre a un número conectado. | `ChannelController.php:398`, `features/channels/api.ts:324`, `AccountCard.tsx` | «Cambiar nombre» en el menú del número. |  | ✅ 0.78.0 |
| B24 | P2 | S | Lo programado no se puede corregir. | `features/inbox/Later.tsx:55-103`, `routes/api/inbox-tools.php:23-25` | «Editar» que devuelva el texto y la hora al editor. |  | ✅ 0.78.0 |

### Agente con IA, copiloto y predicciones

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| G2 | P1 | S | Si la llamada a Claude se cuelga, el cliente se queda sin respuesta y los reintentos no sirven. | `Ai/AnthropicAiGateway.php:315-331`, `vendor/anthropic-ai/sdk/src/RequestOptions.php:53-56`, `Ai/Agent/SalesAgent.php:374-378` | Pasarle a Claude un cliente HTTP con tiempo máximo real; que un turno que murió a mitad se pueda reintentar, y si se agotan los intentos, pasar el chat a una persona con su mensaje. El aviso debe contar desde la hora en que le toca a la IA. | ✔ | ✅ 0.77.0 |
| G3 | P1 | S | En México la IA está obligada a escribir los precios a la colombiana. | `Ai/Agent/Support/PromptBuilder.php:231`, `Ai/Support/NumberValidator.php:71-94`, `Ai/Features/Analyst/WeeklyAnalyst.php:87` | Dar el ejemplo de precio según el país y la moneda del negocio, y que el validador lea miles y decimales según el país. | ✔ | ✅ 0.78.0 |
| G4 | P1 | S | Si la clave de IA propia se queda sin saldo o la revocan, nadie se entera. | `Ai/Keys/Support/AiKeyStatus.php:20-28`, `Ai/Support/AiAvailability.php:59-61`, `Ai/Keys/Http/AiSettingsController.php` | Avisar al dueño en el panel y por correo cuando la clave pasa a error, y contarla como motivo de «la IA no está respondiendo», con el botón a Ajustes → IA. | ✔ | ✅ 0.77.0 |
| G5 | P1 | S | Nadie avisa que el cupo de IA del mes se está acabando ni que se acabó. | `Billing/Usage/UsageAlerts.php:39`, `Billing/Usage/UsageSummary.php:75` | Sumar la IA a los mismos avisos de 80 % y 100 %, y decir en el del 100 % qué pasa con el agente y cómo ampliar. | ✔ | ✅ 0.77.0 |
| G6 | P1 | M | Una caída corta de la IA la deja apagada en esos chats aunque vuelva enseguida. | `Ai/Agent/SalesAgent.php:569-576`, `Ai/Agent/Support/AgentAttention.php:60-75` | Tratarlo como falla propia: avisar al equipo sin apagar la IA y, cuando vuelva, responder los chats que nadie tomó. También, «Devolver a la IA» para varios chats a la vez. |  | ✅ 0.77.0 |
| G7 | P1 | S | Si la tienda no contesta, la IA le dice al cliente que su pedido no existe. | `Ai/Agent/Tools/AgentToolbox.php:399-400`, `Sites/Actions/SendSiteCommand.php:55-68`, `connector/Commands/Handlers/OrderStatus.php` | Decir «no encontré» solo con `not_found`; en lo demás, «no pude revisar tu pedido en este momento» y pasar el chat a una persona. | ✔ | ✅ 0.78.0 |
| G8 | P1 | S | Con «Solo fuera de tu horario», quien escribe antes del cierre no recibe respuesta de nadie. | `Ai/Agent/Support/AgentAttention.php:99`, `Inbox/Listeners/OnInboundMessage.php:157-159`, `Inbox/Actions/UpdateConversation.php:125` | Programar la respuesta para la hora de cierre (como ya se hace con «si tu equipo no contesta en N minutos»), y que no salga si alguien respondió antes. | ✔ | ✅ 0.78.0 |
| G9 | P1 | S | Las páginas de tu web que «sabe» el agente se leen una sola vez. | `Knowledge/Actions/SaveKnowledgeSource.php:132`, `js/agent/KnowledgeTab.tsx:305-324` | Releer solas las páginas web cada semana (ya se compara la huella y ya se conserva lo anterior si falla) y avisar en «Por revisar» cuando cambie un precio o una política. | ✔ | ✅ 0.78.0 |
| G10 | P1 | S | Las consultas fijadas se quedan congeladas en las fechas del día en que las fijaste. | `Ai/Features/AskData/AskYourData.php:121-127`, `QuickQuestions.php:80-81`, `MetricQueryTool.php:127-128` | Guardar el periodo como «este mes» o «últimos 30 días» y calcularlo al abrir; mostrar siempre las fechas junto a la pregunta. | ✔ | ✅ 0.78.0 |
| G11 | P2 | S | Con más de 25 casos de prueba, los más nuevos nunca corren y el botón dice que sí. | `Ai/Agent/Actions/StartAgentTestRun.php:51-52`, `js/agent/TestCases.tsx:47-52,70`, `js/agent/Publish.tsx:60-62` | Correr todos en tandas, o decir «corren 25 de 40» y dejar elegir cuáles. |  | ✅ 0.78.0 |
| G12 | P2 | S | El asistente del panel no conoce nada de lo hecho desde la 0.35.0. | `resources/assistant/knowledge.md`, `pages.json` | Ponerlo al día y sumar una prueba que falle cuando una pantalla del menú no esté en `pages.json`. |  | ✅ 0.78.0 |
| G13 | P2 | S | Cuando la IA falla, «Pregúntale a tus datos» le echa la culpa a tu pregunta. | `Ai/Features/AskData/AskYourData.php:85-91`, `Ai/Features/Http/AiController.php:320-322`, `js/intelligence/api.ts:70-80` | Decir «La IA no respondió, no es tu pregunta» con «Reintentar». |  | ✅ 0.78.0 |
| G14 | P2 | S | La IA puede enviar una respuesta cortada o un «déjame revisar…» como respuesta final. | `Ai/AnthropicAiGateway.php:143-161`, `Ai/Agent/SalesAgent.php:455-560`, `Ai/ChatCompletionsGateway.php:100-125` | Si se cortó, pedir una última respuesta sin herramientas; si tampoco sale, tratarlo como falla propia y pedir ayuda al equipo. |  | ✅ 0.78.0 |
| G15 | P2 | S | La clave propia no tiene tope de gasto. | `Ai/Support/AiMeter.php:79-95`, `Ai/Support/AiAvailability.php:58-61` | Un tope mensual opcional con aviso al 80 % y al 100 %. |  | ✅ 0.78.0 |
| G16 | P2 | S | El enlace de pago no aparece si la tienda usa números de pedido propios. | `Ai/Agent/Tools/AgentToolbox.php:516` | Buscar por el número visible o el interno, igual que en cambios de pedido. |  | ✅ 0.78.0 |
| G17 | P2 | S | Predicciones crea un grupo vacío si aún no hay valor futuro, y uno repetido en cada clic. | `Intelligence/Predictions/Http/PredictionController.php:46-79`, `js/predictions/PredictionsPage.tsx:173,436-477` | Apagar el botón con el motivo mientras no haya predicción y, si el grupo ya existe, abrirlo. |  | ✅ 0.78.0 |

### Mensajes, campañas y automatizaciones

Repetidos: M11 va en C2.

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| M4 | P1 | S | El centro de preferencias pregunta «Sobre qué» y dice que quedó aplicado, pero nadie lo usa. | `resources/views/messaging/preferences.blade.php:7,19`, `Messaging/Http/Public/PreferenceCenterController.php:42-68`, `Consent/Policy/SendPolicy.php:440` | Quitar los temas ya (horas) o darles uso: que cada campaña y automatización diga su tema y el envío lo respete. Al unir fichas, conservar la preferencia más estricta. | ✔ | ✅ 0.78.0 |
| M5 | P1 | M | Las automatizaciones dicen «0 compraron» aunque sí compraron, y el grupo de control compara cero con cero. | `Flows/Engine/FlowEngine.php:93-97`, `Flows/Triggers/FlowSignals.php:35`, `features/flows/FlowsPage.tsx:504-511` | Al terminar, seguir midiendo unos días (los mismos de la atribución, 5) y marcar la meta si llega, igual para el grupo de control. | ✔ | ✅ 0.76.0 |
| M6 | P1 | M | Si el proveedor se demora en contestar, el mismo mensaje puede llegar varias veces. | `Messaging/Jobs/SendMessageJob.php:61-64,232-235`, `MetaCloudDriver.php:169-170,182`, `MetaSocialDriver.php:178-180` | Separar «no pude conectar» (se reintenta) de «se envió y no contestó» (marketing: no se reintenta; servicio: una sola vez), como ya hace esa otra regla. | ✔ | ✅ 0.78.0 |
| M7 | P1 | S | La prueba A/B elige ganadora antes de enviar el primer mensaje. | `Campaigns/Support/SendSchedule.php:27,36`, `Campaigns/Actions/CampaignSender.php:116`, `features/campaigns/CampaignWizardPage.tsx:45` | Contar la espera desde el último envío de la muestra, exigir un mínimo de envíos y decir «empate» cuando lo sea. | ✔ | ✅ 0.78.0 |
| M8 | P1 | S | Se puede aprobar una campaña de correo sin asunto o en blanco, o un SMS sin cómo darse de baja. | `Templates/Support/TemplateChecks.php:71,133`, `Campaigns/Actions/ApproveCampaign.php:47-55,70-90`, `ReviewCampaign.php:127-131` | Usar las mismas revisiones de la plantilla al revisar y aprobar, con el motivo y el botón «Arreglarlo», y al publicar una automatización. | ✔ | ✅ 0.78.0 |
| M9 | P1 | M | Si el canal se cae a mitad de una campaña, el resto se pierde y la campaña queda «Enviada». | `Campaigns/Actions/CampaignSender.php:180-184`, `Messaging/Sending/DefaultMessageDispatcher.php:112,150`, `Consent/Policy/SendPolicy.php:241-245` | Reutilizar esa misma pausa cuando el motivo es del canal o de la plantilla y no de la persona: pausar, avisar y dejar a los que faltan como pendientes. | ✔ | ✅ 0.77.0 |
| M10 | P1 | S | Cambiar una plantilla de WhatsApp aprobada detiene los mensajes de tus automatizaciones, sin avisar antes. | `Templates/Actions/SubmitWhatsAppTemplate.php:132`, `Templates/Rendering/LiquidTemplateRenderer.php:91-93`, `Flows/Engine/Handlers/SendHandler.php:75` | Si está en uso, enviar el cambio como una plantilla nueva y hacer el relevo cuando Meta la apruebe (la app ya crea una nueva cuando la comparten dos mensajes). | ✔ | ✅ 0.78.0 |
| M12 | P1 | S | En el constructor no se pueden escribir dos etiquetas, una con espacio ni dos destinatarios. | `features/flows/builder/NodePanel.tsx:42`, `SettingsPanel.tsx:159`, `locales/flows.json:745,751` | Un campo de etiquetas con fichas y sugerencias de las que ya existen, o limpiar solo al salir. | ✔ | ✅ 0.78.0 |
| M13 | P1 | S | Salir del constructor con cambios sin guardar los pierde sin preguntar. | `features/flows/builder/FlowBuilderPage.tsx:384-392`, `locales/flows.json:307` | Poner el mismo aviso con «Guardar y salir», «Salir sin guardar» y «Seguir editando». | ✔ | ✅ 0.78.0 |
| M14 | P1 | M | «Borrador guardado», pero en una automatización activa parte de los cambios ya está funcionando. | `Flows/Actions/SaveFlow.php:51-59`, `features/flows/builder/FlowBuilderPage.tsx:314-338`, `flows.json:272` | Guardar disparador, meta y exclusiones dentro del borrador y aplicarlos al publicar. Mientras tanto, avisar en una activa: «Este cambio vale desde ya». | ✔ | ✅ 0.78.0 |
| M15 | P2 | S | Al reactivar una automatización pausada salen de golpe los mensajes viejos. | `Flows/Actions/ChangeFlowStatus.php:49-51`, `Flows/Console/TickFlowsCommand.php:32-35`, `Flows/Triggers/TriggerIndex.php:53` | Al reactivar, preguntar «Hay 84 personas esperando desde hace 30 días: ¿seguir con ellas o terminar?» y escuchar las compras también en pausa. |  | ✅ 0.78.0 |
| M16 | P2 | S | Una promoción de «solo hoy» puede llegar el lunes. | `Campaigns/Actions/CampaignSender.php:182`, `Campaigns/Models/Campaign.php:73-76` | Una casilla «No enviar después de…» en «Cuándo»; a quien no alcance, se le omite con ese motivo. |  | ✅ 0.78.0 |
| M17 | P2 | S | La revisión no avisa cuando la audiencia pasa del límite diario de Meta. | `Campaigns/Actions/ReviewCampaign.php:49-118`, `features/channels/AccountCard.tsx:181`, `Messaging/Calls/Support/CallingRequirements.php:33` | Avisar en la revisión y ofrecer repartirla en varios días. |  | ✅ 0.78.0 |
| M18 | P2 | S | Si la tienda no crea el cupón a la primera, la automatización sigue sin él. | `Flows/Engine/Handlers/CouponHandler.php:55-56`, `Flows/Library/FlowLibrary.php:149-160`, `Templates/Rendering/WhatsAppComponents.php:136` | Reintentar el paso unas veces (5, 15 y 60 minutos) antes de seguir y mostrar la falla en la automatización. |  | ✅ 0.78.0 |
| M19 | P2 | S | Desconectar un canal no dice qué automatizaciones y campañas se quedan sin enviar. | `Messaging/Http/Api/ChannelController.php:426-444`, `Flows/Actions/ChangeFlowStatus.php:38-43`, `locales/channels.json` | Mostrar la lista antes de confirmar y marcar luego esas automatizaciones con «Le falta WhatsApp». |  | ✅ 0.78.0 |
| M20 | P2 | S | Una automatización por umbral mete de golpe a todos los que ya cumplen, sin decir cuántos. | `Flows/Console/DateTriggersCommand.php:71-84`, `features/flows/builder/SettingsPanel.tsx:150-165` | Al activar, decir «Entrarían 3.200 personas hoy (≈ US$ 40)» con la opción «Solo quienes lo cumplan desde ahora». |  | ✅ 0.78.0 |
| M21 | P2 | S | Mensajes que se quedan en la fila o fallan sin segundo intento. | `Messaging/Actions/ResolveStuckMessages.php`, `Messaging/Jobs/SendMessageJob.php`, `Campaigns/Actions/CampaignSender.php:173-177` | Que el rescate también vuelva a encolar los que llevan más de 30 minutos en la fila, y reintentar dos veces al destinatario. |  | ✅ 0.78.0 |

### Clientes, embudo, agenda y privacidad

Repetidos: C3 va en I3.

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| C4 | P1 | M | No se puede corregir ni agregar el teléfono o el correo de una persona. | `features/contacts/profile/DataTab.tsx:154`, `Contacts/Http/ProfileController.php:107-122`, `Inbox/Actions/StartConversation.php:97` | Permitir editarlos con validación. Si el dato ya es de otra persona, ofrecer unirlas. Dejar constancia y no heredar el consentimiento del número anterior. | ✔ | ✅ 0.78.0 |
| C5 | P1 | S | Importar con la columna País daña los teléfonos de México y Chile. | `Contacts/Jobs/ImportContacts.php:134` | Reconocer nombres y códigos («México», «MEX», «MX»). Si no se reconoce, usar el país del negocio y avisar en el resultado. | ✔ | ✅ 0.78.0 |
| C6 | P1 | S | Importar cumpleaños con fecha de aquí los guarda mal o los pierde. | `Contacts/Jobs/ImportContacts.php:185-189` | Leer primero día/mes/año, mostrar en el paso de columnas cómo se entendió la primera fecha y avisar de las filas que no se entienden. | ✔ | ✅ 0.78.0 |
| C7 | P1 | S | El asesor no puede abrir a la persona de un lead que es suyo. | `Contacts/Http/ContactAccess.php:21-37`, `Services/Http/ContactServicesController.php:37`, `Bookings/Http/BookingController.php:356` | Sumar a esa regla las personas con un lead asignado al asesor, y que la ventana de agendar avise si no pudo cargar a la persona. | ✔ | ✅ 0.78.0 |
| C8 | P1 | S | El próximo paso de un lead se corre un día. | `LeadDrawer.tsx:375`, `LeadController.php:193`, `LeadCard.tsx:75` | Guardar el próximo paso a las 9 a. m. en la zona del negocio y calcular «vencido» y «mañana» con esa misma zona. | ✔ | ✅ 0.78.0 |
| C9 | P1 | S | Los recordatorios de cita no respetan las horas que se eligen. | `features/agenda/PageTab.tsx:294-313`, `Bookings/Console/BookingTickCommand.php:33`, `Bookings/Actions/AppointmentNotifier.php:182-183` | Guardar el envío por hora elegida y no por tipo, ampliar la búsqueda al mayor de los recordatorios y armar el texto con la fecha real («mañana», «hoy a las 4 p. m.», «el jueves»). | ✔ | ✅ 0.78.0 |
| C10 | P1 | S | Cerrar el negocio un día no cierra la agenda de quien tiene horario propio. | `Bookings/Support/SlotFinder.php:62-63`, `features/agenda/StaffTab.tsx:165-169`, `agenda.json:371` | Que los cierres del negocio valgan para todo el equipo, salvo que la persona tenga su propia excepción ese día. Decirlo en la pantalla. | ✔ | ✅ 0.78.0 |
| C11 | P1 | S | Sin un WordPress conectado, la página de reservas se ve pero no deja agendar. | `Bookings/Http/Public/BookingPageController.php:383`, `resources/views/bookings/page.blade.php:109-112` | Quitar el requisito y ajustar esa prueba. Mientras tanto, avisarlo en Agenda → Página de reservas. | ✔ | ✅ 0.78.0 |
| C12 | P1 | M | «Nuevo pipeline» crea un embudo al que no puede entrar ningún lead. | `Services/Leads/Http/LeadSettingsController.php:206`, `Services/Leads/Actions/CaptureLead.php:101-105`, `LeadController.php:116` | Agregar «Embudo» al crear y en la ficha del lead (con la etapa de llegada), y una regla sencilla por servicio u origen. Si no se va a hacer pronto, esconder el botón. | ✔ | ✅ 0.78.0 |
| C13 | P1 | S | Borrar un grupo usado para excluir hace que la campaña le llegue a quien no debía. | `Segments/Http/SegmentController.php:87-101`, `Campaigns/Audience/AudienceQuery.php:94-97`, `locales/segments.json:70` | No dejar borrar un grupo en uso y mostrar en qué campañas, automatizaciones y audiencias está. Como seguro, detener el envío si falta un grupo excluido. | ✔ | ✅ 0.78.0 |
| C14 | P1 | S | Si se borran los datos de alguien y vuelve a escribir, nadie puede contestarle. | `Privacy/Actions/DeleteContactData.php:81`, `Consent/Policy/SendPolicy.php:57`, `privacy.json:55` | Usar un motivo que solo frene el marketing. Lo que la persona inicia y los avisos de su pedido deben poder salir. | ✔ | ✅ 0.78.0 |
| C15 | P2 | S | Editar etiquetas o datos no mueve los grupos hasta la madrugada. | `Contacts/Http/ProfileController.php:133-136`, `Contacts/Jobs/ImportContacts.php`, `ImaginaBase/Support/GrowthWriter.php` | Avisar a los grupos en cada cambio de datos o etiquetas, y recalcular los de una campaña justo antes de enviarla. |  | ✅ 0.78.0 |
| C16 | P2 | S | Los campos propios no salen al importar y se guardan sin revisar. | `features/contacts/import/ImportPage.tsx:435-471`, `ImportContacts.php:196-203`, `Segments/Compiler/SegmentCompiler.php:196` | Mostrar los campos propios en el desplegable y pasar los valores por la misma revisión que el perfil. |  | ✅ 0.78.0 |
| C17 | P2 | S | El resultado de la importación confunde y se corta. | `ImportContacts.php:106`, `contacts.json:658` | Separar «No entraron» de «Entraron incompletas», decir el total y dar un archivo con las filas para corregir. |  | ✅ 0.78.0 |
| C18 | P2 | M | Exportar es corto en personas y no existe en leads. | `Contacts/Http/ContactBulkController.php:34`, `routes/api/leads.php:20-59`, `features/contacts/ContactsPage.tsx:367-441` | Completar las columnas, agregar «Exportar» en Leads y las acciones en lote de etiqueta, dueño y etapa. |  | ✅ 0.78.0 |
| C19 | P2 | S | Desde el panel no se puede meter una cita de urgencia. | `Bookings/Support/SlotFinder.php:52-53`, `Bookings/Http/BookingController.php:325-332`, `BookAppointment.php:51` | Para el equipo, saltar la anticipación y el tope con un aviso, y permitir «otra hora» cuidando que no choque con otra cita. |  | ✅ 0.78.0 |
| C20 | P2 | S | No se puede cambiar quién atiende una cita. | `Bookings/Actions/ChangeAppointment.php:44`, `SlotFinder.php:108`, `BookingController.php:240-251` | Agregar «Quién atiende» al editar la cita, y al quitar a alguien pedir a quién se le pasan sus citas. |  | ✅ 0.78.0 |
| C21 | P2 | S | El cotizador promete enviar la cotización y no la envía. | `Quotes/Http/Public/QuotePageController.php:154`, `PublicQuoteController.php:64`, `Quotes/Actions/RequestQuote.php:44` | Enviar el resumen con su enlace como mensaje de servicio. Mientras tanto, cambiar la pregunta por «Déjanos tus datos para ver tu cotización». |  | ✅ 0.78.0 |
| C22 | P2 | M | Un negocio de servicios no puede medir la satisfacción después de una cita. | `Surveys/Http/NpsController.php:49`, `Surveys/Actions/ScheduleSurveyRequests.php:16` | Agregar «Después de una cita cumplida» y «Después de ganar un lead». |  | ✅ 0.78.0 |
| C23 | P2 | M | La copia de datos que se le entrega a una persona es un archivo técnico. | `Privacy/Actions/ExportContactData.php:83-84`, `docs/cumplimiento.md` | Incluir el texto de los mensajes y entregar además una versión legible (PDF o Excel) en español. |  | ✅ 0.78.0 |
| C24 | P2 | S | Una solicitud de datos sin perfil no dice quién la hizo. | `Privacy/Models/DataRequest.php:33`, `Privacy/Http/DataRequestController.php:107` | Mostrar quién pidió, avisar al dueño al llegar y tres días antes de vencer, y agregar el formulario público. |  | ✅ 0.78.0 |
| C25 | P2 | S | Borrar a una persona deja su cita ocupando el calendario. | `Privacy/Actions/DeleteContactData.php:244-250` | Cancelar primero las citas futuras en el calendario y luego borrar. |  | ✅ 0.78.0 |
| C26 | P2 | M | Deshacer una unión no devuelve todo. | `Contacts/Actions/RevertContactMerge.php:37-43`, `MergeContacts.php:55-96`, `contacts.json:474` | Guardar qué se movió de cada tabla y devolverlo. Conviene hacerlo junto con el primer hallazgo. |  | ✅ 0.78.0 |

### Sitio, tienda, fidelización y reseñas

Repetidos: S12 va en I1; S11 va en I5.

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| S5 | P1 | S | «Usar saldo» falla si ya hay otro cupón, y el saldo queda retenido 24 horas. | `Commerce/Data/CouponSpec.php:29`, `Commerce/Actions/SiteCouponIssuer.php:49,63`, `connector/Commands/Handlers/CouponCreate.php:56,102` | Permitir en el plugin que los cupones `SALDO-` convivan con uno no combinable y, si no se pudo aplicar, devolver el saldo en el momento. | ✔ | ✅ 0.78.0 |
| S6 | P1 | S | Encender o apagar puntos, saldo o recomendaciones tarda hasta un día en llegar a la tienda. | `connector/Scheduler.php:35`, `connector/Plugin.php:100`, `Http/Controllers/Connector/SiteApiController.php:92-108` | Un comando firmado «vuelve a leer tus ajustes» al guardar, o que la respuesta de cada envío de datos diga si cambiaron. | ✔ | ✅ 0.78.0 |
| S7 | P1 | S | La estrategia de captar con popup regala dos cupones del 10 % a la misma persona. | `Strategies/StrategyRegistry.php:98`, `Strategies/Blocks/WidgetBlock.php:135`, `Onsite/Support/WidgetSchema.php:326` | Que el flujo reutilice el cupón del widget si existe y solo cree uno cuando no lo haya. | ✔ | ✅ 0.78.0 |
| S8 | P1 | S | «Revisa tu correo o tu WhatsApp», pero el cupón del popup nunca se envió. | `Onsite/Actions/SubmitWidget.php:180-182`, `Onsite/Support/WidgetSchema.php:331`, `tracker/widgets/lib/forms.ts` | Mandar el cupón por el canal que dejó o, como mínimo, volver a mostrar el mismo código en lugar del aviso. | ✔ | ✅ 0.78.0 |
| S9 | P1 | S | Después de 500 usos de saldo, el saldo apartado y no usado deja de volver. | `Loyalty/Actions/ReleaseWalletHolds.php:33-38` | Excluir en la consulta los que ya tienen su registro de cierre. | ✔ | ✅ 0.78.0 |
| S10 | P1 | M | «Envío gratis» y «Acceso anticipado» de un nivel VIP son solo texto. | `Loyalty/Actions/SaveLoyaltyProgram.php:114-115`, `Loyalty/Support/ProgramExplainer.php:130-134`, `features/loyalty/program.ts:144-145` | Que el plugin dé el envío gratis a quien tenga el nivel. Mientras tanto, apagarlos de fábrica y decir «lo aplicas tú en tu tienda». | ✔ | ✅ 0.78.0 |
| S13 | P1 | S | «Avísame cuando vuelva», «Gana N puntos» y «Se compran juntos» no salen en fichas hechas con Elementor. | `connector/Onsite/Store.php:39-46`, `connector/Onsite/Shortcodes.php:19-27` | Un código corto y un widget de Elementor para el aviso y los puntos, y una nota en la pantalla que los enciende. |  | ✅ 0.78.0 |
| S14 | P2 | M | «Avísame cuando vuelva» no sirve para una talla o un color agotado. | `connector/Onsite/Store.php:65-73`, `connector/CLAUDE.md:251` | Mostrar el aviso al elegir una opción agotada y guardar esa opción; mientras tanto, decirlo en la pantalla. |  | ✅ 0.78.0 |
| S15 | P2 | S | El botón flotante de WhatsApp o del chat tapa «Agregar al carrito» del botón de compra fijo. | `tracker/widgets/store.ts:24,32-33`, `tracker/widgets/wa.ts:21-22`, `tracker/widgets/chat.ts:89` | Subir los botones flotantes el alto de la barra mientras esté visible. |  | ✅ 0.78.0 |
| S16 | P2 | S | El aviso de la barra de arriba vuelve en cada página aunque lo cierren, y tapa el menú. | `tracker/widgets/commerce.ts:257-263`, `tracker/widgets/capture.ts:27`, `tracker/widgets/store.ts:119` | Usar la misma pieza y recordar el cierre por aviso durante unos días. |  | ✅ 0.78.0 |
| S17 | P2 | S | «10% en tu primera compra» también se lo lleva quien ya compró. | `Onsite/Support/WidgetSchema.php:331,379`, `Onsite/Actions/SubmitWidget.php:172-189`, `FriendRewards.php:61` | Una casilla «solo para quien no ha comprado», encendida en esas plantillas. |  | ✅ 0.78.0 |
| S18 | P2 | S | Quien baja y queda sin nivel conserva sus precios VIP en la tienda. | `Loyalty/Actions/EvaluateTier.php:73-86`, `Loyalty/Actions/RecalculateAllTiers.php:36,39`, `loyalty.json:211` | Mandar también «sin nivel». El plugin ya sabe quitar el rol. |  | ✅ 0.78.0 |
| S19 | P2 | S | «Editar respuesta» de una reseña no cambia la que ya está en la tienda. | `features/reviews/ReviewCard.tsx:212`, `reviews.json:103`, `Reviews/Actions/ModerateReview.php:92` | Mandar el número de la respuesta anterior y que el plugin la actualice. |  | ✅ 0.78.0 |
| S20 | P2 | M | Una reseña retirada desde WordPress sigue publicada en los widgets. | `connector/Collectors/ReviewCollector.php:53-57`, `Reviews/Actions/ProjectStoreReview.php:51,72`, `PublicReviewsController.php:77` | Avisar también al pasar a pendiente, spam o papelera, y traer el texto. |  | ✅ 0.78.0 |
| S21 | P2 | S | Un producto que cambia y vuelve a como estaba queda mal en el hub hasta la noche. | `connector/Catalog/CatalogCollector.php:197`, `connector/Outbox/Outbox.php:213`, `connector/Scheduler.php:36` | Incluir la fecha de modificación del producto en el identificador. |  | ✅ 0.78.0 |
| S22 | P2 | S | Al quitar una talla del carrito, el hub borra todas las tallas de ese producto. | `connector/Collectors/CartCollector.php:83-90`, `Commerce/Projectors/CartProjector.php:114-118`, `CartCollector.php:121-123` | Comparar también la opción, y mandar la foto completa siempre que se quite algo. |  | ✅ 0.78.0 |
| S23 | P2 | S | El botón «Canjear» aparece activo aunque no alcance el mínimo de puntos. | `Loyalty/Http/Public/MeController.php:237`, `Loyalty/Actions/RedeemReward.php:45` | Usar el mismo mínimo en las dos partes y mostrar «te faltan N puntos». |  | ✅ 0.78.0 |
| S24 | P2 | S | «Cómo ganar» anuncia campañas de puntos dobles que ya terminaron. | `Loyalty/Support/ProgramExplainer.php:115-116` | Mostrar solo las vigentes o próximas, con la fecha escrita («20 de noviembre»). |  | ✅ 0.78.0 |
| S25 | P2 | S | La recompensa «Producto gratis» pide escribir el número interno del producto. | `features/loyalty/RewardsTab.tsx:247-248`, `features/recommendations/ProductPicker.tsx` | Usar ese buscador con foto y nombre. |  | ✅ 0.78.0 |
| S26 | P2 | S | Los referidos y las comisiones se quedan pendientes si la tienda no marca «Completado». | `Referrals/Support/ProgramSettings.php:43`, `Referrals/Support/OrderState.php:37-40`, `Loyalty/Actions/OrderLifecycle.php:38` | El mismo respaldo de 30 días y un aviso si la tienda casi nunca completa pedidos. |  | ✅ 0.78.0 |

### Resultados, informes y agencia

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| R3 | P1 | S | Al copiar una automatización a otro cliente viajan los correos, teléfonos y direcciones del cliente original. | `Agency/Portable/PortableExporter.php:114`, `PortableImporter.php:139`, `Flows/Engine/Handlers/NotifyTeamHandler.php:90` | Al exportar, vaciar los destinatarios (dejando «a los dueños») y la dirección del webhook, con su advertencia en la lista de pendientes. La validación ya impide publicar un webhook sin dirección. | ✔ | ✅ 0.75.0 |
| R4 | P1 | M | En la misma pantalla, el porcentaje no sale de las ventas que se muestran. | `Analytics/Semantic/MetricQueryRunner.php:210`, `Analytics/Dashboards/Dashboard.php:28-31`, `Agency/Queries/MoneyGenerated.php:519` | Pasar «Ventas», «Pedidos» y «Ticket» a la fecha de pago (la que usa WooCommerce en sus informes) y dejar la fecha del pedido solo para la conversión de visitas en compras. | ✔ | ✅ 0.76.0 |
| R5 | P1 | S | La misma cifra sube en el Inicio y baja en Resultados. | `Home/Queries/HomeOverview.php:408`, `Analytics/Semantic/Period.php:40`, `features/analytics/params.ts:15` | Con «Este mes», comparar de entrada con los mismos días del mes pasado y agregarlo como opción («vs. mismos días del mes pasado»). Dejar «periodo anterior» para 7, 30 y 90 días. | ✔ | ✅ 0.76.0 |
| R6 | P1 | M | «Ventas» no incluye lo cobrado por enlace, pero «Dinero generado» sí. | `Analytics/Semantic/MetricQueryRunner.php:193`, `Home/Queries/HomeOverview.php:453-`, `Reports/WeeklyReport.php:127-134` | Que «Ventas» sume pedidos y cobros por enlace, con el detalle al tocarla, y que los informes usen una sola cifra. | ✔ | ✅ 0.76.0 |
| R7 | P1 | M | Los pedidos en otra moneda cuentan como $0. | `Commerce/Projectors/FxConverter.php:27-29`, `Support/Money/ExchangeRates.php:30`, `OrderProjector.php:161` | Que pedidos y carritos usen `ExchangeRates::convert`, y una tarea nocturna que complete los pedidos sin valor. Si queda alguno, avisarlo en Resultados («3 pedidos sin tasa de cambio»). | ✔ | ✅ 0.75.0 |
| R8 | P1 | S | En negocios de servicios, el dinero generado no coincide entre Resultados, el Inicio y el informe. | `Services/Queries/ServicesResults.php:41`, `Agency/Queries/MoneyGenerated.php:73-74`, `lang/es/home.php:42-52` | Que Resultados de servicios tome el total de la misma consulta del Inicio y deje su tabla solo como desglose. Agregar los cuatro orígenes a las dos listas de nombres. | ✔ | ✅ 0.76.0 |
| R9 | P1 | S | El panel de agencia compara unos días del mes con el mes anterior completo. | `Agency/Queries/AgencyOverview.php:80-85`, `features/agency/ClientsTab.tsx:175` | Usar `MoneyGenerated::sameStretchLastMonth` y decir «frente a los mismos días del mes pasado». | ✔ | ✅ 0.76.0 |
| R10 | P1 | S | El informe mensual del cliente puede salir con el mes a medias. | `features/agency/ReportsTab.tsx:58`, `Agency/Http/MonthlyReportController.php:180`, `Agency/Jobs/SendMonthlyReportJob.php:47-48` | El informe de un mes sin terminar queda como borrador: se puede ver, lleva «datos hasta el 20» y el envío automático siempre lo vuelve a armar si se generó antes de que terminara el mes. | ✔ | ✅ 0.76.0 |
| R11 | P1 | S | La misma venta se cuenta dos veces si el asesor gana el lead antes de que se pague el pedido. | `Services/Leads/Actions/ChangeLeadStage.php:66`, `Services/Leads/Jobs/WinLeadFromOrder.php:63`, `Agency/Queries/MoneyGenerated.php:569-571` | Al pagarse el pedido, si no hay lead abierto, enlazarlo al lead ganado a mano por esa persona hace poco (por ejemplo, 30 días, creado antes del pago y sin otro pedido), sin volver a ganarlo. | ✔ | ✅ 0.76.0 |
| R12 | P2 | S | El informe mensual solo sale si todo funciona el día 1 entre las 8 y las 9. | `Agency/Console/MonthlyReportsCommand.php:28`, `Agency/ModuleServiceProvider.php:35` | La misma regla: desde las 8 del día 1 y hasta el día 3, si todavía no se ha enviado. |  | ✅ 0.76.0 |
| R13 | P2 | S | El filtro de dispositivo cambia las visitas pero no las ventas. | `features/analytics/components/FilterBar.tsx:206-218`, `Analytics/Semantic/MetricQueryRunner.php:211-219`, `Analytics/Dashboards/Dashboard.php:32-40` | Con ese filtro, mostrar «—» en las cifras de pedidos con el motivo, o tomar el dispositivo de la sesión que compró. |  | ✅ 0.76.0 |
| R14 | P2 | S | El filtro de ciudad compara dos ciudades distintas y hay que escribirla exacta. | `features/analytics/components/FilterBar.tsx:220-231`, `MetricQueryRunner.php:218`, `Analytics/Semantic/Filters.php:66-69` | Una lista con las ciudades que ya tienen pedidos, sin distinguir tildes ni mayúsculas, y una nota de que las visitas por ciudad son aproximadas. |  | ✅ 0.76.0 |
| R15 | P2 | S | Google Analytics recibe dos veces cada vista de producto. | `tracker/src/pixels.ts:96`, `config/igr-measurement.php:19`, `Measurement/Conversions/Platforms/Ga4Target.php:38-44` | En modo completo, no mandar desde el servidor a GA4 los eventos que ya manda el navegador (`view_item` y `page_view`). |  | ✅ 0.76.0 |
| R16 | P2 | S | Los clientes que llegan por el chat de la web no cuentan como venta desde conversaciones. | `Inbox/Http/ChatLeadController.php:55-58`, `Services/Leads/Listeners/ChatLeadListener.php:79-96`, `Agency/Queries/MoneyGenerated.php:73-81` | Un origen propio «Chat de la web» en leads, contado como los demás chats, y con la misma creación automática. |  | ✅ 0.76.0 |
| R17 | P2 | S | Productos, cupones y rentabilidad suman en la moneda original del pedido. | `Analytics/Dashboards/ProductsDashboard.php:40`, `CouponsDashboard.php:24`, `ProfitabilityDashboard.php:26` | Multiplicar por la relación `total_ws ÷ total` de cada pedido, que es la tasa que ya se usó. |  | ✅ 0.76.0 |
| R18 | P2 | M | Cambiar la moneda del negocio deja todo lo anterior mal. | `features/settings/WorkspaceSettingsPage.tsx:246`, `Http/Controllers/Spa/WorkspaceController.php:54`, `Workspaces/Actions/UpdateWorkspaceSettings.php:20-42` | Avisar qué implica y recalcular en segundo plano pedidos, carritos y totales de cada cliente. Como mínimo, impedir el cambio cuando ya hay ventas y pedir que lo haga soporte. |  | ✅ 0.76.0 |
| R19 | P2 | S | Un negocio de servicios con WooCommerce instalado recibe el informe mensual de tienda. | `Agency/Reports/MonthlyReportFacts.php:166-171` | Usar la misma regla del semanal. |  | ✅ 0.76.0 |
| R20 | P2 | S | «¿Cómo nos conociste?» suma pedidos que no se pagaron. | `Analytics/Dashboards/HdyhauDashboard.php:27` | Sumar solo pedidos pagados y calcular la tasa sobre todos los pedidos en los que se mostró la encuesta. |  | ✅ 0.76.0 |
| R21 | P2 | S | Con dos tiendas en el mismo negocio se mezclan los productos. | `Analytics/Dashboards/ProductsDashboard.php:39-40`, `ProfitabilityDashboard.php:38` | Agrupar por sitio y producto, y mostrar de qué tienda es cuando hay más de una. |  | ✅ 0.76.0 |

### Plataforma, equipo, facturación y API

Repetidos: F20 va en R18.

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| F2 | P1 | M | Si un canal deja de enviar, la tarjeta sigue diciendo «Conectado» y casi nadie recibe aviso. | `features/connections/hub.ts:110-116`, `Messaging/Jobs/SendMessageJob.php:250`, `Connections/Support/ConnectionAlerts.php:100-157` | Tras varias fallas seguidas de la cuenta (clave, sesión o permiso, no del destinatario), ponerla en «Con problemas», avisar en la app y por correo con el botón para reconectar, y volver a «Conectado» con el primer envío bueno. | ✔ | ✅ 0.77.0 |
| F3 | P1 | S | A quien sacas del equipo le siguen llegando los datos de tus clientes. | `Workspaces/Actions/ChangeMemberRole.php:39`, `Services/Leads/Actions/AlertSeller.php:56`, `Services/Leads/Assistant/MorningDigest.php:51-65` | Al quitar a la persona, desactivarla como vendedora y ofrecer en el mismo diálogo a quién pasan sus leads y chats. Además, que los avisos comprueben la membresía antes de salir. | ✔ | ✅ 0.75.0 |
| F4 | P1 | S | «Suspender» o «reactivar» una cuenta a mano se deshace sola en menos de una hora. | `Billing/Http/PlatformController.php:138-151`, `Billing/Usage/EvaluateBillingStatus.php:36-46`, `Billing/ModuleServiceProvider.php:70` | Guardar que fue manual, con motivo y fecha opcional «hasta», y que la revisión no lo toque mientras dure. Mostrarlo en la ficha del cliente. | ✔ | ✅ 0.81.0 |
| F5 | P1 | M | Los clientes que creas desde la plataforma quedan sin dueño, y hay correos que no le llegan a nadie. | `features/platform/accessProfiles.ts:10`, `Reports/SendWeeklyReport.php:46`, `Agency/Reports/MonthlyReports.php:103` | Una sola regla de destinatarios: los dueños y, si no hay, los administradores. Aparte, decidir si el administrador de un negocio sin dueño puede pagar, y agregar «Cerrar cliente» en la plataforma. | ✔ | ✅ 0.81.0 |
| F6 | P1 | M | Nadie puede cambiar su contraseña, su nombre ni su correo desde la app. | `config/fortify.php:182`, `Actions/Fortify/UpdateUserPassword.php`, `UpdateUserProfileInformation.php` | Una página «Mi cuenta» con nombre, correo y contraseña (pidiendo la actual), junto a Seguridad. | ✔ | ✅ 0.81.0 |
| F7 | P1 | S | Quien pierde el celular y sus códigos de recuperación queda afuera para siempre. | `Actions/Fortify/ResetUserPassword.php:38`, `Billing/Http/PlatformClientsController.php`, `docs/despliegue.md` | «Restablecer segundo factor» en la ficha del cliente, con motivo, contraseña de quien lo hace, correo a la persona, cierre de sus sesiones y registro; y un comando para el caso de quien administra la plataforma. | ✔ | ✅ 0.81.0 |
| F8 | P1 | S | Si no hay copias de seguridad, fallan, o las colas se detienen, nadie te avisa. | `Billing/Platform/InstallationDoctor.php`, `Billing/Platform/PlatformHealth.php`, `features/platform/BackupsTab.tsx:66-76` | Punto rojo en «Instalación» si no hay copias o la última buena tiene más de 48 horas, y un correo (una vez por problema, y otro al resolverse) a quienes administran la plataforma por copias, colas y Horizon. | ✔ | ✅ 0.77.0 |
| F9 | P1 | S | En «Facturas» solo aparecen las últimas 50, sin buscar y sin decirlo. | `Billing/Http/PlatformController.php:53`, `features/platform/PlatformPage.tsx:783-870`, `features/platform/ClientsAdmin.tsx` | Lista propia con buscador, filtro por estado (las vencidas primero) y «ver más», y las facturas dentro de la ficha del cliente. | ✔ | ✅ 0.81.0 |
| F10 | P1 | S | El asistente dice «Tu avance se guarda solo», pero pierde lo que escribiste del negocio. | `features/onboarding/steps/AgentStep.tsx:146`, `locales/onboarding.json`, `features/onboarding/SetupWizardPage.tsx` | Guardar un borrador al dejar de escribir (o al menos al salir y al volver atrás) y recuperarlo al entrar. | ✔ | ✅ 0.81.0 |
| F18 | P1 | M | Un corte breve del sistema que recibe tus webhooks los apaga, y lo de ese rato se pierde. | `Webhooks/Actions/SendWebhook.php:26`, `Webhooks/Listeners/FanOutWebhooks.php:96`, `features/integrations/WebhooksTab.tsx` | Pausar solo si lleva horas fallando, probar solo cada tanto, y «Reenviar todos los fallidos desde…». | ✔ | ✅ 0.80.0 |
| F11 | P2 | S | Al enviar una factura dice «enviada» aunque ningún correo haya salido. | `Billing/Invoices/InvoiceLifecycle.php:32-54`, `Billing/Http/PlatformController.php:221`, `features/platform/PlatformPage.tsx:543` | Devolver a cuántos correos salió; con cero, decir «No se pudo enviar» y dejarla lista para reenviar. |  | ✅ 0.81.0 |
| F12 | P2 | S | «Marcar pagada» y «Anular» van con un clic y no se pueden deshacer. | `features/platform/PlatformPage.tsx:840-849`, `Billing/Invoices/InvoiceLifecycle.php:56-90` | Confirmar con número, cliente y valor (y fecha y medio de pago al marcarla pagada), y «Deshacer» si no entró dinero en línea. |  | ✅ 0.81.0 |
| F13 | P2 | S | «En prueba» nunca termina. | `Billing/Http/PlatformController.php:143-150`, `Billing/Invoices/IssueMonthInvoices.php:81-82`, `features/billing/model.ts:57` | Pedir la fecha al ponerla en prueba, avisar tres días antes y al vencer pasarla a gracia o facturarla. |  | ✅ 0.81.0 |
| F14 | P2 | S | El administrador no ve el plan ni el consumo, aunque la app se lo permite. | `components/layout/nav.ts:564-567`, `Billing/Http/BillingController.php:44-54` | Mostrar la entrada a los administradores, sin las facturas ni el cambio de plan. |  | ✅ 0.81.0 |
| F15 | P2 | M | En una agencia, el cliente que se pasa del plan frena las campañas de todos. | `Billing/Usage/EvaluateBillingStatus.php:57-75`, `Billing/Plans/PlanEntitlements.php:21-28` | El exceso de volumen frena solo al negocio que se pasó; la factura vencida, a la cuenta entera. |  | ✅ 0.81.0 |
| F16 | P2 | M | No hay dónde ver todos los enlaces de pago. | `routes/api/payments.php`, `features/payments/PaymentsSheet.tsx` | «Cobros» con pendientes, pagados y vencidos, quién lo mandó, ir al chat y «Recordar»; y los eventos de pago en los webhooks. |  | ✅ 0.81.0 |
| F17 | P2 | S | Si alguien paga menos de lo que debía, el equipo no se entera. | `Payments/Actions/ApplyGatewayPayment.php:75` | Avisar a quien creó el enlace y mostrar «Llegó un pago por menos: $X de $Y» en el chat. |  | ✅ 0.81.0 |
| F19 | P2 | S | «Cambiar el secreto» de un webhook corta la integración con un clic. | `features/integrations/WebhooksTab.tsx:140-151` | Confirmar explicando el efecto y firmar con los dos secretos durante 24 horas. |  | ✅ 0.81.0 |
| F21 | P2 | S | «Cobros» ofrece pasarelas que no sirven en el país del negocio. | `features/payments/PaymentsSheet.tsx:21`, `Payments/Http/PaymentAccountController.php:71-76` | Mostrar solo las que sirven para esa moneda y, si no hay ninguna, decirlo desde el comienzo. |  | ✅ 0.81.0 |
| F22 | P2 | L | La API pública no permite lo principal del producto. | `routes/public/api-v1.php:37-66`, `docs/api-publica.md` | Empezar por leer conversaciones y responder dentro de la ventana de 24 horas, con las mismas reglas de envío, y después citas y enlaces de pago. Mientras tanto, decirlo en la documentación. |  | ✅ 0.80.0 |
| F23 | P2 | S | A quien nunca ha entrado, la invitación le pide primero «Iniciar sesión». | `features/team/InvitationPage.tsx:78-88` | Sin cuenta, dejar «Crear mi cuenta» como principal, y separar el error de red del de invitación vencida. |  | ✅ 0.81.0 |

### Meta: WhatsApp, Messenger, Instagram, anuncios

Repetidos: W3 va en B3; W4 va en M2.

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| W5 | P1 | M | Desconectar y volver a conectar el mismo número parte el historial y deja reglas apuntando a la nada. | `Messaging/Actions/ConnectWhatsAppNumber.php:32-37`, `ConnectSocialAccount.php:37`, `Messaging/Inbound/InboundHandler.php:184` | Si el mismo número o página ya existió en ese negocio, reactivar esa cuenta (mismo ID) en vez de crear otra, y una migración que una las que ya se partieron. | ✔ | ✅ 0.77.0 |
| W6 | P1 | S | Volver a conectar borra ajustes: las llamadas se apagan y se pierden las respuestas a comentarios. | `Messaging/Actions/ConnectSocialAccount.php:50`, `Connections/Actions/AttachWhatsAppNumber.php:69-71`, `ConnectWhatsAppNumber.php:38` | Al reconectar, partir de la configuración anterior y cambiar solo identificadores y token. | ✔ | ✅ 0.77.0 |
| W7 | P1 | S | «Vuelve a conectar Meta» no arregla Messenger ni Instagram, aunque el aviso desaparece. | `Connections/Actions/CompleteAuthorization.php:95-111`, `Messaging/Models/ChannelAccount.php:100-108`, `ConnectSocialAccount.php:50` | Al completar la autorización, pedir el token nuevo de cada página ya conectada (canales y formularios de leads), suscribirla otra vez y marcar con error las que ya no estén autorizadas. | ✔ | ✅ 0.77.0 |
| W8 | P1 | S | «Comprobar conexión» dice que todo está bien y borra el aviso de que no llegan mensajes. | `Messaging/Http/Api/ChannelController.php:470-473`, `SocialChannelController.php:64-74`, `AttachWhatsAppNumber.php:86-88` | Que ese botón vuelva a suscribir y borre el aviso solo si quedó suscrito. | ✔ | ✅ 0.77.0 |
| W9 | P1 | S | Con conexión manual no se puede reemplazar un token vencido. | `Messaging/Actions/ConnectWhatsAppNumber.php:33-35`, `ConnectSocialAccount.php:38-40` | Si el número es del mismo negocio, tratarlo como reconexión, y una acción «Cambiar token» en la tarjeta. | ✔ | ✅ 0.77.0 |
| W10 | P1 | M | Con varios números, campañas y automatizaciones salen siempre del principal y pueden usar una plantilla de otra cuenta. | `Messaging/Sending/DefaultMessageDispatcher.php:103-105`, `Messaging/Models/ChannelAccount.php:140`, `Campaigns/Actions/ReviewCampaign.php:73` | Elegir el número en campañas y en el paso de WhatsApp de las automatizaciones (por defecto, el del último chat con esa persona) y exigir en la revisión que la plantilla esté aprobada en esa cuenta. | ✔ | ✅ 0.77.0 |
| W11 | P1 | S | Lo que el equipo contesta desde la app de Instagram o Messenger no se ve, y la IA contesta encima. | `Messaging/Channels/Drivers/MetaSocialDriver.php:263`, `Messaging/Support/MetaPageSubscription.php:25`, `tests/Feature/Messaging/SocialChannelsTest.php:118` | Pedir `message_echoes`, guardar los ecos que no son de nuestra app como respuesta de una persona y pausar la IA en ese chat, igual que en WhatsApp. | ✔ | ✅ 0.77.0 |
| W12 | P1 | M | Sin píxel no se puede conectar la cuenta publicitaria. | `features/connections/Pickers.tsx:341`, `Connections/Actions/UseConnectionForMeasurement.php:88-90`, `Measurement/Http/Controllers/DestinationController.php:230` | Pedir al menos una de las dos cosas y decir qué se activa con cada una («Cuenta publicitaria: gasto y audiencias», «Píxel: ventas de tu web»). | ✔ | ✅ 0.77.0 |
| W13 | P1 | S | Meta sanciona o suspende la cuenta de WhatsApp y nadie se entera. | `Messaging/Channels/Drivers/MetaCloudDriver.php:210-216`, `WhatsappQualityDetector.php:33-50` | Guardar la restricción y su vencimiento en el número, avisar a los dueños con el motivo en palabras, frenar las campañas mientras dure y quitarlo cuando Meta la levante. | ✔ | ✅ 0.77.0 |
| W14 | P1 | S | Si el cliente manda un pedido desde el catálogo de WhatsApp, aquí no se ve qué pidió. | `Messaging/Channels/Drivers/MetaCloudDriver.php:399`, `Messaging/Inbound/InboundHandler.php:170-181`, `Intelligence/Ai/Agent/SalesAgent.php:678-682` | Guardarlo y pintarlo como un pedido (productos, cantidades y total), y pasarlo a la IA como texto para que siga la venta. | ✔ | ✅ 0.80.0 |
| W15 | P2 | S | El chat dice «llegó de un anuncio», pero no de cuál. | `Messaging/Channels/Data/InboundMessage.php:25-26`, `MetaCloudDriver.php:404-406`, `InboundHandler.php:175-177` | Guardar título, texto, enlace e imagen, mostrarlos arriba del chat y dárselos a la IA como contexto. |  | ✅ 0.80.0 |
| W16 | P2 | S | Eliminar una plantilla puede dejarla viva en Meta o borrar de más. | `MetaCloudDriver.php:819-823`, `Messaging/Http/Api/WaTemplateController.php:99-110`, `locales/es-CO/channels.json:460` | Mandar `hsm_id`, no borrar aquí si Meta falló y mostrar el motivo. | ✔ | ✅ 0.80.0 |
| W17 | P2 | S | Si Meta pausa o rechaza una plantilla, solo se entera uno de los números. | `WebhookProcessor.php:178-180`, `MetaCloudDriver.php`, `ConnectWhatsAppNumber.php:58` | Actualizar todas las filas con ese ID de Meta y sincronizar una vez al día. |  | ✅ 0.80.0 |
| W18 | P2 | M | Los clientes potenciales que no llegaron no se pueden recuperar. | `Capture/LeadAds/MetaLeadAds.php`, `Capture/Http/LeadAdsController.php:97` | «Traer los que faltan» por formulario y una pasada diaria. `ReceiveAdLead` ya evita repetidos. Los viejos deben entrar sin disparar bienvenida. |  | ✅ 0.80.0 |
| W19 | P2 | S | Messenger e Instagram: ni «visto», ni «escribiendo…», ni botones. | `Messaging/Channels/ChannelCapabilities.php:75` | Convertir las opciones en respuestas rápidas (conservando el texto numerado, porque no se ven en computador) y mandar visto y escribiendo cuando responde la IA. |  | ✅ 0.80.0 |
| W20 | P2 | S | En WhatsApp, abrir el chat no marca el mensaje como leído. | `Inbox/Actions/UpdateConversation.php:246-254`, `MetaCloudDriver.php:89-98`, `SalesAgent.php:1263` | Marcar leído al abrir, con un ajuste para quien prefiera no mostrarlo. En coexistencia limpia también el celular. |  | ✅ 0.80.0 |
| W21 | P2 | S | No se puede bloquear a quien molesta. | no existe `block_users` en el código | «Bloquear» en el menú del chat, con lista de bloqueados y desbloquear. |  | ✅ 0.80.0 |
| W22 | P2 | S | Las lecturas y los borrados de Messenger e Instagram quedan mal en dos casos. | `MetaSocialDriver.php:394` | Usar la misma regla de cuenta y aplicar el borrado como en WhatsApp. |  | ✅ 0.80.0 |
| W23 | P2 | M | El consumo de WhatsApp es un estimado y Meta da la cifra real. | `Billing/Consumption/ConsumptionReport.php:16-18` | Traerla cada noche y mostrar «Según Meta» junto al estimado; de paso, lecturas y clics por plantilla. |  | ✅ 0.80.0, menos lecturas y clics por plantilla: Meta pide aceptar antes sus condiciones y lo decide el dueño |

### Google, Microsoft, TikTok y LinkedIn

Repetidos: A1 va en R1; A2 va en R2.

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| A3 | P1 | S | Un error de Google Ads se borra solo y la tarjeta vuelve a decir «Enviando». | `Measurement/Jobs/DeliverConversion.php:87`, `Console/ImportAdSpendCommand.php:41`, `features/measurement/logic.ts:14-28` | Guardar el último error y la última entrega por cada envío (Analytics, Google Ads, gasto) y mostrar «Google Ads con error» aunque Analytics funcione. | ✔ | ✅ 0.77.0 |
| A4 | P1 | S | Si el calendario de una persona se desconecta, la agenda lo sigue mostrando conectado. | `Bookings/Models/BookingStaff.php:43-46`, `Http/BookingController.php:544,550`, `Google/BusyTimes.php:54-61` | Enviar el estado real de la conexión, poner «Volver a conectar» en la persona, agregar el motivo «hay que volver a conectar el calendario» en la cita y, al reconectar, volver a copiar todas las citas futuras y borrar las canceladas. | ✔ | ✅ 0.77.0 |
| A5 | P1 | S | Al cambiar de calendario, las citas ya agendadas no pasan al nuevo. | `Bookings/Google/GoogleCalendar.php:119`, `Microsoft/OutlookCalendar.php:61`, `Connections/Actions/CompleteAuthorization.php:149` | Al desconectar, soltar el evento de las citas futuras (y borrarlo del calendario viejo si se puede), y ofrecer «Cambiar de calendario» en el menú. |  | ✅ 0.77.0 |
| A6 | P1 | S | Quien tiene Google Analytics pero no Google Ads no puede conectar Analytics. | `Connections/Assets/GoogleAssets.php:52`, `features/connections/Pickers.tsx:106` | Si falla Google Ads, devolver la lista vacía con el motivo y dejar elegir Analytics; y lo mismo al revés. | ✔ | ✅ 0.77.0 |
| A12 | P1 | M | Si mueves o borras la cita en tu Google Calendar u Outlook, la agenda no se entera. | `Calendars/CalendarDriver.php`, `Console/BookingTickCommand.php` | Leer cada pocos minutos los cambios de las citas futuras. Si la persona movió o borró una, preguntarle en la agenda «¿Aviso al cliente y la muevo?», sin cambiarla sola. | ✔ | ✅ 0.80.0 |
| A7 | P2 | S | No se puede quitar una cuenta elegida, y al cambiar de cuenta quedan datos de la anterior. | `UseConnectionForMeasurement.php:67`, `DestinationController.php:208-221`, `DataManagerTarget.php:86-87` | Al elegir otra cuenta de Google Ads, reemplazar juntos cuenta, administrador y acciones; ofrecer «No usar»; abrir con lo elegido y reutilizar la clave si el flujo no cambió. |  | ✅ 0.80.0 |
| A8 | P2 | S | «Lo que enviamos» muestra eventos que nunca se envían. | `DestinationController.php:149-150,162`, `Models/AdDestination.php:79-91`, `DestinationsTab.tsx:119-122,227` | Mostrar solo lo que ese destino admite y decir «Falta elegir la acción» donde corresponda. |  | ✅ 0.80.0 |
| A9 | P2 | S | Al borrar una audiencia, la gente queda en Google o TikTok y ya no se puede sacar. | `Measurement/Audiences/Http/AudienceController.php:143-154`, `Platforms/MetaAudiences.php:30`, `RemoveContactFromAudiences.php:28-32` | Borrar también la lista en Google y TikTok, igual que en Meta, con el mismo aviso previo. |  | ✅ 0.80.0 |
| A10 | P2 | S | Si la lista se borró en Google, o el cliente cambió de cuenta, esa audiencia falla siempre. | `MetaAudiences.php:137`, `SyncAudience.php:125,161,219-220`, `AudiencePlatform.php:23` | Reconocer ese error en Google y TikTok, y soltar la lista al cambiar de cuenta. |  | ✅ 0.80.0 |
| A13 | P2 | S | El evento del calendario no dice con quién es la cita ni cómo abrirla. | `Bookings/Google/GoogleCalendar.php:156`, `Microsoft/OutlookCalendar.php:101` | Agregar el enlace a la cita en el panel, la dirección del servicio presencial y la marca del negocio, con el cliente, quien atiende y la invitación a los dos (pedido del dueño; el negocio elige cuánto se ve). |  | ✅ 0.80.0 |
| A14 | P2 | M | «Entregado» en Google Ads quiere decir «recibido», no «contado». | `Measurement/Conversions/Platforms/DataManagerTarget.php:134-141`, `Audiences/Platforms/GoogleAudiences.php:138` | Guardar el número de solicitud, consultarlo después y pasar a «Rechazado por Google» con el motivo. |  | ✅ 0.80.0 |
| A15 | P2 | S | La audiencia no dice cuántas personas reconoció Google. | `SyncAudience.php:220`, `AudienceController.php:178`, `features/measurement/audiences/api.ts:22` | Leerlo una vez al día y mostrar «Enviadas 1.200 · Google reconoció 25 %». |  | ✅ 0.80.0 |
| A16 | P2 | S | Nadie se entera de que un formulario de anuncios dejó de traer leads. | `Capture/LeadAds/LinkedInLeads.php:421-432`, `ProcessAdLead.php`, `Connections/Support/ConnectionAlerts.php` | Un aviso al equipo al pasar a error, con el mismo mecanismo de las conexiones. |  | ✅ 0.80.0 |
| A17 | P2 | M | Los leads de los formularios de TikTok no llegan. | `Capture/Models/LeadAdSource.php`, `docs/guia-apps-oauth.md` §3 |  |  | ⏳ decisión del dueño: pide un permiso nuevo de TikTok |

### Productos Imagina, WooCommerce, cobros, correo y SMS

| # | P | T | Qué pasa | Dónde | Arreglo | ✔ | Estado |
|---|---|---|---|---|---|---|---|
| I5 | P1 | M | A un pedido cancelado o borrado le siguen llegando recordatorios de pago. El borrado, además, sigue contando como venta. | `Flows/Library/FlowLibrary.php:228-244`, `Flows/Triggers/FlowSignals.php:51`, `Engine/Handlers/SendHandler.php:30-80` | Salir de la automatización si el pedido se cancela, falla o se borra, y revisarlo justo antes de enviar. Escuchar esos tres avisos y sacar el pedido de las cifras. | ✔ | ✅ 0.78.0 |
| I6 | P1 | M | Si editas un pedido en WooCommerce, Growth se queda con el valor viejo. | `connector/Collectors/OrderCollector.php:33-42`, `connector/Collectors/ShipmentCollector.php:53` | Al guardar, comparar total, productos, teléfono y dirección con lo último enviado y mandar la foto solo si cambió; y una revisión nocturna de los pedidos de los últimos 30 días, que además recupera cualquier aviso perdido. | ✔ | ✅ 0.78.0 |
| I7 | P1 | M | Imagina Whats: si el número se desconecta, nadie se entera. | `Messaging/Http/Api/ChannelController.php:575-596`, `Messaging/Console/RefreshWhatsAppNumbersCommand.php:25`, `Messaging/Actions/DisconnectWhatsAppFromMeta.php:40` | Consultar cada 5 a 10 minutos, avisar al equipo y en la bandeja, y pausar campañas. Con un permiso más (`wa.accounts.manage`), mostrar el QR dentro de Growth para volver a conectar sin salir. | ✔ | ✅ 0.77.0 |
| I8 | P1 | M | Imagina Whats: los mensajes que se pierden durante una caída no vuelven. | `Messaging/Jobs/SyncImaginaWhatsReplies.php:86` | En la misma tarea, traer los entrantes desde la última revisión (la búsqueda de repetidos ya existe) y volver a encender el aviso si está apagado. Lo viejo entra sin despertar a la IA. | ✔ | ✅ 0.77.0 |
| I10 | P1 | S | La API pierde pedidos cuando otro sistema pide «lo nuevo desde…». | `Api/Http/V1/OrdersController.php:51-52`, `Commerce/Projectors/OrderProjector.php:101` | Filtrar por la hora de llegada (`projected_at`) y devolverla para usarla en la consulta siguiente. | ✔ | ✅ 0.80.0 |
| I11 | P1 | S | Un negocio sin sitio web no puede crear contactos ni leads por la API. | `Api/Http/V1/ContactsController.php:117`, `LeadsController.php:111`, `VitalsController.php:52` | Exigir sitio solo si hay más de uno y no se dice cuál. | ✔ | ✅ 0.80.0 |
| I12 | P1 | S | Ecosistema manda a buscar un botón que los productos no muestran. | `features/integrations/EcosystemTab.tsx:85-86`, `locales/integrations.json:186-188`, `config/igr.php:161-168` | Mostrar en cada tarjeta el camino que sí funciona hoy: Base, «Sincronizar con una lista»; Reports, los pasos del hallazgo de abajo; Proposals, «todavía no». Ocultar lo demás hasta que exista. |  | ✅ 0.80.0 |
| I13 | P1 | S | La pantalla de Wompi aleja a las tiendas que ya usan Wompi, y ya no hace falta. | `locales/payments.json:111`, `Payments/Gateways/WompiGateway.php:176-208`, `Payments/Console/CheckPaymentLinksCommand.php:28-70` | «Si tu tienda ya usa Wompi, no cambies nada: igual vemos el pago, en 10 minutos o menos» (después de 2 horas, en una hora o menos). | ✔ | ✅ 0.80.0 |
| I14 | P2 | M | La IA no sabe de qué está hecho ni para qué sirve un producto. | `connector/Commands/Handlers/ProductLookup.php:101-114`, `connector/Catalog/ProductPayload.php`, `Intelligence/Ai/Agent/Tools/AgentToolbox.php` | Sumar descripción corta, un resumen de la larga, atributos y etiquetas al catálogo; buscar también ahí. Es lo que más mejoraría al agente con lo que ya hay instalado. |  | ✅ 0.80.0 |
| I15 | P2 | S | Un cobro pagado por enlace no mueve nada más. | `Payments/Actions/SettlePaymentLink.php:80-96` | Eventos «Cobro pagado» y «Cobro vencido» para automatizaciones y webhooks, y contarlo en la persona. |  | ✅ 0.80.0 |
| I16 | P2 | M | La IA no puede cobrar en negocios sin tienda. | `Intelligence/Ai/Agent/Tools/AgentToolbox.php:509-518` | Una herramienta «enviar cobro», apagada de fábrica, solo con valores de una lista que cargue el negocio (nunca escritos por la IA) y con tope. |  | ✅ 0.80.0 |
| I17 | P2 | S | El saldo de SMS se queda en el del día que conectaste, y Twilio se conecta sin probar. | `Messaging/Http/Api/ChannelController.php:460-462`, `features/channels/AccountCard.tsx:115`, `ChannelController.php:363-392` | El botón también para SMS; leer el saldo cada día y avisar cuando quede poco; probar Twilio al conectar. Twilio expone el saldo de la cuenta. |  | ✅ 0.80.0 |
| I18 | P2 | S | Suscripciones: no se ve a quien pausó o ya pidió cancelar. | `connector/Collectors/SubscriptionCollector.php:58-62` | Escuchar el cambio de estado general (`woocommerce_subscription_status_updated`), sumar «pidió cancelar» y una automatización lista para retenerlo. |  | ✅ 0.80.0 |
| I19 | P2 | S | El mejor uso de Reports ya funciona y nadie lo dice. | `Api/Http/V1/AnalyticsController.php:103-110`, `integrations.json:183` | Agregar esas cifras y una serie por día, y en la tarjeta los pasos con la dirección y el mapeo listos para copiar. Reports admite una sola fuente «Endpoint» por sitio: hay que decirlo. |  | ✅ 0.80.0 |
| I20 | P2 | M | Proposals: el lead no se entera de que firmaron o pagaron la propuesta. | `Api/Support/EcosystemAuthorization.php:89-106`, `config/igr.php:148` | Recibir esos avisos firmados y mover el lead («Vio la propuesta», «Firmó», «Pagó»), buscando por correo. Mientras tanto, quitar la promesa. |  | ✅ 0.80.0 |
| I21 | P2 | S | Imagina Base sale «Sin conectar» aunque esté sincronizando. | `Api/Http/Spa/IntegrationsController.php:43` | Contar la sincronización como conexión y mostrar su último paso. |  | ✅ 0.80.0 |
| I22 | P2 | S | Correos que el proveedor ya bloqueó se intentan en cada campaña. | `Messaging/Channels/Drivers/ResendDriver.php:226`, `SendGridDriver.php:227`, `BrevoDriver.php:221` | Tratar los bloqueos definitivos como rebote permanente y mostrar el motivo en la persona. |  | ✅ 0.80.0 |
| I23 | P2 | M | A los webhooks les faltan los eventos que más se piden. | `Webhooks/Support/WebhookEvents.php:16-21`, `Messaging/Inbound/InboundHandler.php:57` | Sumar esos eventos. Para el texto, incluirlo solo en webhooks con datos personales activados, tomándolo al enviar y sin guardarlo. |  | ✅ 0.80.0 |

## 4. Integraciones: qué está incompleto y qué se desaprovecha

**Regla de la tabla:** «Ya se puede» = con los permisos y claves que el cliente ya nos dio, sin pedirle nada nuevo.

| Integración | Nota | Qué está incompleto | Ya se puede y no lo usamos (por valor) |
|---|---|---|---|
| WhatsApp (API oficial) | 4 | Cambio de celular (W1), pausa (B3), varios números (W10), sanciones de Meta sin aviso (W13) | Leer el pedido que el cliente manda desde el catálogo (W14, S) · mostrar qué anuncio vio la persona (W15, S) · visto al abrir el chat (W20, S) · bloquear a quien molesta (W21, S) · pedir ubicación con un botón (S) · clics y costo real por plantilla (W23, M) |
| Conversiones de Meta desde los chats | 2 | La compra nunca se avisa (W2) | `Purchase` y `LeadSubmitted` de anuncios de clic a WhatsApp (W2, M) |
| Messenger e Instagram | 3 | No se ve lo que el equipo contesta desde el celular y la IA contesta encima (W11) | Botones de respuesta rápida, visto y «escribiendo…» (W19, S) · tarjetas de producto con foto (M) · enlace y QR a Instagram con origen (S) |
| Formularios de anuncios de Meta | 4 | Lo que no llegó no se recupera (W18) | Traer los leads anteriores y los perdidos (W18, M) |
| Cuenta publicitaria de Meta | 3 | Exige un píxel que muchos no tienen (W12) | 90 días de gasto (R2, S) · foto del anuncio en el informe y en el chat (S) |
| Google Ads y Analytics | 3 | Analytics exige Google Ads (A6); el error de Ads se borra solo (A3) | **Lead calificado a Google Ads** (S, mucho valor en servicios) · leads de formularios sin pegar un webhook, con los de los últimos 60 días (M) · devoluciones a Analytics (S) · cuántas personas reconoció la audiencia (A15, S) · sesión de Analytics en la compra (M) |
| Google Calendar y Outlook | 3 | Solo un sentido (A12), cambio de calendario (A5), vencida en verde (A4) | Enterarse de lo que se mueve o borra allá (A12, M) · enlace a la cita en el evento (A13, S) |
| Reseñas de Google | — | Solo un enlace para pedirlas | Leerlas y contestarlas pide un permiso nuevo y aprobación de Google (L) |
| TikTok | 4 | No hay leads de sus formularios (A17) | Borrar la audiencia allá (A9, S) · leads: pide otro permiso (M) |
| LinkedIn | 4 | Es la única red de anuncios sin gasto ni retorno | Lead calificado (S) · gasto por campaña, con el permiso `r_ads_reporting` que ya viene con el producto (M) |
| WooCommerce y formularios de WordPress | 3 | Pagos pendientes (I2), pedidos editados y borrados (I5, I6), estados propios (S1), respuestas (I3) | Descripción y atributos del producto para la IA (I14, M) · tarifas de envío al vender por chat (I1, M) · datos bancarios en la transferencia (S) · suscripción pausada o por cancelar (I18, S) · «Volver a traer el catálogo» y «Diagnóstico»: existen en el plugin y no tienen botón (S) |
| Mercado Pago y Wompi del negocio | 4 | Un cobro pagado no dispara nada (I15) | Mostrar «generó el recibo, falta que pague» (S) · que la IA mande el cobro con valores fijos (I16, M) |
| Imagina Whats | 3 | Mezcla los números de una cuenta (I4); no avisa si se cae (I7) | Estado del número cada pocos minutos (I7) · recuperar lo que llegó durante una caída (I8, M) · reacciones, editar y borrar (M) · créditos restantes (S) |
| Imagina Base | 4 | Sale «Sin conectar» aunque sincroniza (I21) | Citas y cobros (M) |
| Reports, Proposals, CRM, Search y Turbo | 2 | Las tarjetas mandan a un botón que las guías no mencionan (I12) | Las ventas del chat en el informe mensual de Reports ya se pueden mostrar y nadie lo explica (I19, S) · propuesta firmada o pagada en el lead (I20, M) |
| Correo y SMS | 4 | El saldo queda congelado y Twilio se conecta sin probar (I17) | Saldo al día y aviso al bajar (S) · no insistir con los correos que el proveedor ya bloqueó (I22, S) |
| API, webhooks y servidor para Claude | 3 | Sin conversaciones (F22), consulta que pierde pedidos (I10), cortes que pierden eventos (F18) | Enviar una plantilla de WhatsApp y leer un chat, que es lo primero que piden n8n y Make (M) · eventos de cobro, chat y cita (I23, M) |

No se encontraron permisos pedidos y sin uso en Meta, Google, Microsoft ni LinkedIn.

## 5. Pulido (P3)

**Estado:** ✅ hecho en la 0.81.0, salvo el gasto de LinkedIn, que pide el permiso `r_ads_reporting`: la tarjeta de Conexiones dice que
no se trae.

**Bandeja, comentarios y tableros**

- «Tú:» en mensajes que no escribiste. La lista lo pone también cuando escribió otro asesor, una campaña o una automatización. `ConversationListPane.tsx:661`, `InboxQuery.php:1022-1023`. Arreglo: el nombre de quien escribió, o «Automático».
- Un chat que se reasigna por demora no dice por qué. El hub anota `late` y la lista de motivos no lo incluye. `AssignConversation.php:204` y `InboxQuery.php:759`.
- «Recuérdame» en un chat cerrado o en espera lo sube, pero la lista por defecto solo muestra abiertos: queda el aviso y el chat no aparece. `app/Domain/Inbox/Actions/ChatReminders.php` (`fire`).
- Si las plantillas no cargan, dice que no hay y ofrece crear una. `Composer.tsx` (modo plantilla). El buscador de productos tampoco dice si está cargando o si falló: queda en blanco (`SellDialogs.tsx`, `ProductDialog`). En «Nuevo chat», si la búsqueda falla se queda en «Buscando…» (`NewChat.tsx`, `ContactResults`).
- Botones apagados que no explican por qué en el celular: «Cancelar», «Cambiar dirección» y «Pagar ya» solo lo dicen al pasar el mouse. `OrderActions.tsx`, `OrderActionsRow`.
- «Tomar el chat» no revisa si otra persona lo acaba de tomar: gana la última. `UpdateConversation.php:200-207`.
- Las etiquetas se escriben separadas por comas, sin sugerir las existentes; si dos personas las editan, gana la última y se pierden las de la otra.
- El orden de las tarjetas de un tablero no coincide para un asesor que ve solo algunas: se cuenta sobre las visibles y el hub sobre todas. `app/Domain/Boards/Actions/PlaceCard.php`.
- Métricas sin exportar ni fechas propias (solo 7, 30 y 90 días), y quien ya no trabaja en el negocio desaparece del periodo en que sí atendió. `app/Domain/Inbox/Queries/InboxMetrics.php`.

**Agente con IA, copiloto y predicciones**

- Una acción que el cliente ya confirmó puede quedar «en proceso» para siempre. Que la limpieza también pase al equipo las confirmadas con más de unos minutos sin resultado. `Ai/Agent/Listeners/ActionConfirmationReply.php:151`, `Ai/Agent/Console/AgentActionsExpireCommand.php:25-28`
- Un comentario puede quedarse «trabajando» para siempre. Soltar los que llevan más de 10 minutos así y mostrar el motivo. `Messaging/Comments/AnswerComment.php:40,57-68`
- Al llegar al límite de respuestas por hora, el chat pasa al equipo sin decirle nada al cliente. Contar solo respuestas enviadas y mandar el mensaje de despedida una vez. `Ai/Agent/SalesAgent.php:691-694`
- Detalles del copiloto y del servidor MCP. Paginar, permitir abrir el contenido y aceptar el texto del mensaje en el borrador. `Ai/Copilot/Http/CopilotController.php:96`, `js/copilot/CopilotPage.tsx:111-115`

**Mensajes, campañas y automatizaciones**

- Probar una automatización pide escribir el «ID del contacto» (`ct_…`): debería ser un buscador por nombre (`hub/resources/js/features/flows/builder/TestDialog.tsx`).
- Quitar una supresión (una baja, un rebote o un número del registro de excluidos) es un toque, sin confirmar (`hub/resources/js/features/channels/SuppressionsTab.tsx`).
- El costo de una campaña de correo siempre dice «tarifa de Amazon SES», aunque uses Brevo o Mailgun (`ReviewCampaign.php`, nota de `cost`).
- Calendario en el celular: la agenda del mes no muestra los festivos sin envío, que en el computador sí se ven (`hub/resources/js/features/calendar/MonthView.tsx`).
- No se puede duplicar una automatización ni recuperar una archivada.
- Los filtros del disparador piden nombres técnicos como `order.payment_method.id`; debería ser una lista en palabras.

**Clientes, embudo, agenda y privacidad**

- Las columnas «Ganado» y «Perdido» crecen sin fin. Mostrar por defecto los cerrados en los últimos 30 días, con un selector de periodo. `Services/Leads/Http/LeadController.php:63-73`

**Sitio, tienda, fidelización y reseñas**

- Archivar no tiene vuelta: una recompensa o un afiliado archivado no se ve ni se restaura (`RewardsTab.tsx:141` solo dice cuántas hay; `AffiliateController.php:43` los esconde).
- El cupón de un creador se agota a los 1.000 usos y la pantalla no lo dice (`AffiliateController.php:153`).
- Los totales del portal del creador suman solo las últimas 1.000 ventas (`CreatorPortalData.php:33`).
- Un afiliado gana comisión por su propia compra con su cupón o enlace. Puede ser a propósito; debería ser una opción.
- «Llévalos juntos» puede duplicar: agrega uno por uno; si falla el segundo, reintentar vuelve a sumar el primero (`tracker/widgets/lib/cart.ts:23-31`).
- Ruleta: si el cupón no se pudo crear, la rueda se detiene en la primera casilla, que puede ser un premio, y el texto dice que falló (`tracker/widgets/wheel.ts:66`).
- Datos capturados de un widget: solo los 50 más recientes, sin ver más ni exportar. La pantalla sí lo dice.
- Quien no tiene nivel no ve cuánto le falta para el primero (`tracker/widgets/loyalty.ts`).

**Resultados, informes y agencia**

- La agencia ordena y dibuja «Generado» mezclando monedas: un cliente con $3.000.000 pesos sale por encima de uno con US$20.000 (`resources/js/features/agency/ClientsTab.tsx:54` y `:167`, `model.ts:151`).
- El error al importar el gasto se borra solo o se queda pegado: comparte casilla con las conversiones; la siguiente conversión entregada lo tapa, y cuando el gasto vuelve a entrar nadie lo limpia (`app/Domain/Measurement/Console/ImportAdSpendCommand.php:35-42`).
- El Resumen dice «que en el periodo anterior» aunque se compare con el año pasado (`resources/js/locales/es-CO/analytics.json:719-728`, `narrative.ts:35-37`).
- «Búsquedas» calcula el total y los porcentajes solo con los 200 términos más buscados (`app/Analytics/Dashboards/SearchesDashboard.php:35`).
- Una devolución parcial no baja ni «Ventas» ni el margen. Está documentado como venta bruta, pero la ayuda dice «igual que en WooCommerce» sin aclararlo (`ProfitabilityDashboard.php:26`).
- No se trae el gasto de LinkedIn, aunque sí se le mandan conversiones.

**Plataforma, equipo, facturación y API**

- Cuenta equivocada en una invitación: dice que cierres sesión, sin un botón para hacerlo (`InvitationPage.tsx:74-76`).
- Cambiar de negocio: el menú no tiene buscador; con 40 clientes es una lista larga (`resources/js/components/layout/Sidebar.tsx:82`). La búsqueda general sí los encuentra.
- Plataforma: 13 pestañas en una sola fila (`PlatformPage.tsx:81-101`); agruparlas (Clientes, Dinero, Servidor, Ajustes) ayudaría.
- Alta de clientes: la lista vacía dice que la invitación le llega «a su dueño», pero entra como administrador.
- Gracia a mano: la API acepta los días y la pantalla no los pide (`PlatformController.php:144`).
- Tokens de la API: no se les puede poner vencimiento ni cambiar los permisos; hay que crear otro.
- Salir de un negocio: nadie puede hacerlo por su cuenta; tiene que quitarlo otra persona.

**Meta: WhatsApp, Messenger, Instagram, anuncios**

- El motivo de un mensaje fallido es más corto que el que da Meta. Guardar también el detalle y mostrarlo al abrir el fallo. `MetaCloudDriver.php:332`
- Los formularios de WhatsApp solo salen a mano. Botón de formulario en plantillas y paso en automatizaciones. `Messaging/Forms/Actions/SendChatForm.php`

**Google, Microsoft, TikTok y LinkedIn**

- La fecha de la conexión cambia sola. «Conectada hace…» usa la última modificación, y la revisión de cada noche la mueve (`app/Domain/Connections/Http/ConnectionPresenter.php:37`; `Console/CheckConnectionsCommand.php:55`; `ProviderParts.tsx:183`).
- «Comprobar» no quita el error viejo en las conexiones que no se renuevan, como TikTok (`ConnectionController.php:212`; la revisión nocturna sí, `CheckConnectionsCommand.php:44`).
- El gasto por campaña corta en 50 sin decirlo, y una campaña renombrada sale en dos filas (`SpendSummaryQuery.php:25-27`; `SpendTab.tsx:75`).

## 6. Lo que se vio en el navegador

Todas las pantallas de las tres demos abrieron sin errores del servidor, sin excepciones, sin textos sin traducir y sin
desbordarse, en computador y en celular. Además se pulsaron unos 700 botones en más de 100 pantallas de la tienda, la
clínica y la agencia (sin confirmar nada que borre, envíe o cobre): el único enlace roto fue el de la página de reservas
(U7). Lo que sí hay que corregir:

| # | P | T | Qué pasa | Dónde | Estado |
|---|---|---|---|---|---|
| U1 | P1 | S | Una estrategia que no está encendida dice «Generó $11.870.000»: se le cuenta lo que hizo el módulo por su cuenta. | `Strategies/Support/StrategyResults.php:26-29` | ✅ 0.75.0 |
| U2 | P3 | S | En una tienda, la dirección `/hoy` abre la versión de servicios y dice «Todo al día» con tres chats esperando; debería llevar a «Hoy en tu tienda». | `components/layout/nav.ts:235-257`, `features/today` | ✅ 0.81.0 |
| U3 | P2 | S | Sin clave de IA, Inicio, el agente y «Pregúntale a tus datos» mandan a hablar con el administrador y no ofrecen poner la clave propia; Consumo muestra «US$0 de US$80». | `features/home`, `features/agent`, `features/insights` | ✅ 0.81.0 |
| U4 | P2 | S | Los avisos de stock y de precio salen «Trabajando» sin tener plantilla de WhatsApp elegida. | Estrategias, `Flows/Library` | ✅ 0.81.0 |
| U5 | P2 | S | En servicios, «Contactos por fuente» dice 0 ganados mientras el encabezado muestra los ganados del periodo. | `ServicesResults`, Resultados → Resumen | ✅ 0.76.0 |
| U6 | P2 | S | «Todas» en la bandeja esconde los cerrados, y un chat cerrado sigue diciendo «La IA atiende este chat». | `features/inbox/ConversationListPane.tsx`, `ChatPane.tsx` | ✅ 0.81.0 |
| U7 | P2 | S | Sin servicios creados, la pestaña «Página de reservas» enseña una vista previa y un enlace que no abren. | `features/agenda`, `Bookings/Http/Public/BookingPageController.php:75` | ✅ 0.81.0 |
| U8 | P2 | S | En el celular, el chat abierto deja poco espacio a los mensajes y hay dos menús (arriba y abajo) con lo mismo. | `features/inbox/ChatPane.tsx` | ✅ 0.81.0 |
| U9 | P3 | S | Cuatro botones de Plan y facturación no tienen nombre para lectores de pantalla, y Equipo repite «1 de 25». | Plan y facturación, `features/team` | ✅ 0.81.0 |
| U10 | P3 | S | La misma cosa con dos nombres: «segmentos» y «grupos de clientes»; y en una clínica, textos de tienda en Referidos. | varios textos | ✅ 0.81.0 |
| U11 | P3 | S | El perfil repite la ciudad, el canal y la última compra en dos bloques; el registro de actividad oculta el nombre del propio negocio. | `features/contacts`, `Support/Pii.php` | ✅ 0.81.0 |
| U12 | P3 | S | «Copiar» dice «Copiado» aunque el navegador no haya dejado copiar: quien pega una clave o una dirección pega lo anterior. | `components/ui/copy-field.tsx:52-59` | ✅ 0.81.0 |

## 7. Orden propuesto

Cada versión se instala y se prueba sola. Primero lo que pierde mensajes o dinero, luego las cifras, luego las conexiones
y por último lo que se desaprovecha: sin cifras correctas ni conexiones firmes, lo demás no luce.

1. **0.75.0 Nada se pierde:** los 22 P0, los avisos que le siguen llegando a quien sale del equipo (F3) y U1. La mayoría son de horas. Los de WooCommerce y los formularios piden también una
   versión del plugin.
2. **0.76.0 Las cifras cuadran:** una sola fecha y una sola regla para comparar (R4, R5, R9), cobros por enlace y otras
   monedas (R6, R7), servicios, informes y doble venta (R8, R10, R11), automatizaciones y métricas de la bandeja (M5, B10).
3. **0.77.0 Conexiones firmes:** reconectar sin perder nada (W5 a W9), avisar cuando algo se cae (F2, I7, I8, W13, A3, A4), IA que
   se cuelga, sin saldo o sin cupo (G2, G4, G5, G6), salud de la plataforma (F8).
4. **0.78.0 La tienda y los clientes al día:** pedidos editados y borrados (I5, I6), saldo, niveles y popups (S5 a S10), datos de la
   persona, importación y agenda (C4 a C14), constructor de automatizaciones (M12 a M14).
5. **0.80.0 Aprovechar lo conectado** (la 0.79.0 es de las citas con pago y las acciones del chat, `docs/diseno/acciones-chat-citas-pago.md`)**:** pedido del catálogo y anuncio visto en el chat (W14, W15), Instagram y Messenger completos
   (W11, W19), lead calificado a Google y LinkedIn, varios números (W10), leads perdidos de Meta (W18), descripción del
   producto para la IA (I14), conversaciones en la API (F22).
6. **0.81.0 Cuenta, equipo y pulido** (con ella se cierra la lista)**:** contraseña, nombre y correo (F6), recuperar la verificación en dos pasos (F7), dueño de los clientes
   creados desde la plataforma (F5), facturas (F9, F11, F12), el resto de P2 y todo el pulido (§5).

Después de la lista (aprobado por el dueño, `docs/diseno/acciones-chat-citas-pago.md` §18.1): **0.82.0 Anticipos** y **0.83.0 Paquetes
de sesiones**.

**Lo único que queda abierto** pide una decisión del dueño, porque son permisos nuevos con revisión de cada plataforma: las reseñas de
Google, los leads de los formularios de TikTok (A17) y los clics por plantilla de WhatsApp (W23).

## 8. Lo que está bien

Separación entre negocios en todo lo leído; firma, repetidos y reintentos de los avisos de Meta, pasarelas y correo; cobros
que nunca cuentan dos veces ni por el aviso solo; horario legal, festivos y frecuencia; la cola del plugin, que no pierde ni
duplica; el agente (un solo proceso por chat, no contesta si ya respondió una persona, no inventa pagos ni enlaces);
la agenda, que no reserva dos veces el mismo hueco; las audiencias, el consentimiento y las conversiones del sitio; las llamadas;
el chat de la web; el actualizador con vuelta atrás; y la interfaz, pareja entre pantallas y cómoda en el celular.

## 9. Lo que no se alcanzó a revisar

Nada contra cuentas reales: ni Meta, ni Google, ni pasarelas, ni una tienda con sus plugins de envío y pago. Tampoco lectores de
pantalla de punta a punta, fichas de producto hechas con Elementor (S13 queda como probable), el audio de las llamadas, los
cálculos de las pruebas A/B de widgets, ni si CRM, Search y Turbo muestran su botón de conexión.
