# Imagina Growth — CLAUDE.md principal

> **Nombre provisional.** Para cambiarlo, busca y reemplaza `Imagina Growth`, `imagina-growth`, el prefijo `igr` y el dominio `growth.imagina.cloud`.
> Este archivo es el punto de entrada para Claude Code. Antes de tocar un módulo, lee el documento que le corresponde en `/docs` y el `CLAUDE.md` de la carpeta donde vas a trabajar.

---

## 1. Qué es

Imagina Growth es una plataforma SaaS para que **tiendas WooCommerce y sitios de servicios o corporativos en LATAM** (Colombia, México y Venezuela primero) consigan más clientes, les vendan más y los retengan.

Reúne en un solo producto lo que hoy exige 6 a 8 herramientas sueltas:

1. **Datos del cliente (CDP):** perfil 360 de cada comprador o lead, con todo lo que pasa en el sitio, la tienda y los mensajes.
2. **Inteligencia:** segmentos RFM, predicciones (próxima compra, riesgo de abandono, valor futuro), hallazgos automáticos y un analista con IA que dice qué hacer.
3. **Medición y anuncios:** conversiones enviadas desde el servidor a Meta, Google y TikTok, atribución y audiencias sincronizadas.
4. **Mensajería y automatizaciones:** WhatsApp oficial, correo y (opcional) SMS, con flujos y campañas que respetan consentimiento, horarios legales y límites de frecuencia.
5. **Captación en el sitio:** formularios, popups, quiz, widget de WhatsApp con atribución.
6. **Fidelización:** puntos, niveles VIP, saldo a favor, referidos, afiliados e influencers.
7. **Prueba social:** reseñas con foto, NPS y reseñas de Google.
8. **Conversaciones:** bandeja de WhatsApp multiagente con agente de ventas con IA.
9. **Capa de agencia:** Imagina La Web administra todos sus clientes desde un panel y les entrega un reporte mensual del dinero generado.

**Promesa al cliente final:** «Sabe quién te compra, por qué vuelve y qué hacer mañana para vender más. Y mira cada mes cuánto dinero generó la plataforma».

**Orientación (diciembre de 2026, `docs/estrategia.md`):** la plataforma para atender y vender por WhatsApp con IA, conociendo a cada cliente y viendo cada mes cuánto vendió. Las conversaciones (bandeja y agente con IA) son el centro; los clientes, la base; los resultados, la prueba; todo lo demás se activa como estrategias. Esa decisión manda sobre la prioridad de las versiones y la navegación (`docs/diseno/enfoque-v3.md`).

**Modelo de negocio:** suscripción mensual por espacio de trabajo, según pedidos o contactos al mes y los módulos activos. Cada cliente paga a Meta sus mensajes de WhatsApp desde su propia cuenta (ver `docs/cumplimiento.md` §5).

---

## 2. Piezas del sistema (monorepo)

```
imagina-growth/
├── CLAUDE.md                 ← este archivo
├── docs/                     ← especificación funcional (fuente de verdad)
│   ├── eventos.md            ← contrato de eventos y datos que se recogen
│   ├── api-connector.md      ← contrato en el cable entre el plugin y el hub (firma, handshake, ingesta, comandos)
│   ├── modelo-de-datos.md    ← tablas MariaDB y ClickHouse
│   ├── modulos.md            ← especificación por módulo, con fase y criterios
│   ├── inteligencia.md       ← métricas, RFM, predicciones, hallazgos, IA
│   ├── cumplimiento.md       ← Ley 1581, Ley 2300, México, políticas de WhatsApp
│   ├── competencia.md        ← análisis de competencia y decisiones de producto
│   ├── competencia-experiencia.md ← la experiencia de la competencia (interfaz, bandeja, primera vez) con recomendaciones por versión
│   ├── estrategia.md         ← orientación del producto, empaque y hoja de ruta después de la Fase 5
│   ├── validacion-clientes.md ← guion de entrevistas y pruebas de uso con clientes reales
│   ├── revision-modulos-2026-12.md ← revisión de todos los módulos: errores y mejoras priorizadas (lista de trabajo)
│   ├── competencia-funciones-2026-12.md ← funciones de la competencia que faltan (ManyChat, Omnisend, Kommo, Leadsales…) con el orden propuesto de la 0.45.0 a la 0.57.0
│   ├── competencia-plataformas-2026-12.md ← segunda comparación, sobre la 0.85.0: centros de contacto, chatbots con conectores, bandejas, CRM, agencias y la región, con el orden de la 0.87.0 a la 0.96.0 y las decisiones que aprobó el dueño (cerrada en la 0.96.0)
│   ├── auditoria-2026-12.md ← auditoría de cada módulo e integración sobre la 0.74.1: errores, funciones a medias y permisos sin aprovechar, con el orden de la 0.75.0 a la 0.81.0 (cerrada en la 0.81.0)
│   ├── auditoria-2026-12b.md ← segunda auditoría, sobre la 0.83.0: fallas, estabilidad, accesibilidad, facilidad de uso y acabado de todas las pantallas, con el estado de cada punto (se cierra en la 0.84.0; lo que decidió el dueño, en la 0.85.0)
│   └── CHANGELOG.md          ← historial de la especificación y cierre de fases
├── hub/                      ← app central: Laravel 13 + React (growth.imagina.cloud)
│   └── CLAUDE.md
├── connector/                ← plugin de WordPress «Imagina Growth Connector»
│   └── CLAUDE.md
├── tracker/                  ← script del navegador (TypeScript, se compila al plugin)
│   └── CLAUDE.md
└── infra/                    ← instalador, systemd, actualizador, copias de seguridad (docs/despliegue.md)
```

### Flujo de datos

```
 Navegador del visitante                    Sitio WordPress / WooCommerce
 ┌─────────────────────┐                   ┌──────────────────────────────┐
 │ tracker.js (≤6 KB)  │                   │ Imagina Growth Connector     │
 │ vistas, clics, UTM, │                   │ pedidos, carritos, clientes, │
 │ búsquedas, CTA      │                   │ formularios, catálogo,       │
 └─────────┬───────────┘                   │ reseñas, cambios del sitio   │
           │ beacon (público,              │ → outbox local → lote firmado│
           │ clave pública)                └──────────────┬───────────────┘
           ▼                                              │ HMAC, gzip, cada minuto
 ┌──────────────────────────────────────────────────────────────────────────┐
 │ HUB  growth.imagina.cloud                                                │
 │ ingest → cola → enriquecer → identidad → ClickHouse (eventos)            │
 │                                       → MariaDB (perfiles, pedidos…)     │
 │ segmentos · predicciones · hallazgos · flujos · campañas · bandeja · IA  │
 └───────┬─────────────────────┬──────────────────────┬─────────────────────┘
         │                     │                      │
   WhatsApp (Cloud API,   Correo (SES)         Meta CAPI · Google Data Manager
   Marketing Messages,    SMS opcional         · TikTok Events · audiencias
   Zender limitado)
         │
         └── comandos firmados al sitio: crear cupón, publicar reseña,
             restaurar carrito, consultar stock, etc.
```

---

## 3. Principios no negociables

1. **El sitio del cliente nunca se pone lento por nosotros.** El tracker pesa como máximo 6 KB gzip. No hay llamadas HTTP bloqueantes durante una petición de WordPress. Todo lo que va al hub sale por la cola (Action Scheduler) en lotes. El checkout gana como máximo 10 ms.
2. **Compatible con la caché de página.** El HTML del servidor nunca cambia según el visitante. Lo personalizado se carga con JS después de la página.
3. **Nada se pierde.** El plugin guarda los eventos en un outbox local con reintentos. El hub es idempotente por `event_id`.
4. **Aislamiento por espacio de trabajo.** Toda consulta (MariaDB, ClickHouse, Redis, archivos) va filtrada por `workspace_id`, con pruebas automáticas que lo verifican.
5. **Consentimiento primero.** Ningún mensaje de marketing sale sin consentimiento registrado para ese canal, fuera del horario legal del país del contacto o por encima del límite de frecuencia. Los mensajes que caen fuera del horario se aplazan, no se descartan.
6. **La IA no inventa números.** Recibe hechos ya calculados y solo redacta. Toda cifra de un texto de IA debe existir en los hechos que se le pasaron; si no, el texto se regenera o se descarta.
7. **Todo módulo muestra el dinero que generó.** La atribución es lo que hace que el cliente siga pagando.
8. **Hecho para LATAM.** Español neutro en la interfaz (`es_CO` por defecto, `es_MX`, `es_VE`), monedas COP, MXN y USD, pagos pendientes (PSE, Efecty, transferencia, contraentrega), departamentos y ciudades, festivos por país.
9. **Privacidad por diseño.** Los identificadores directos (correo, teléfono, nombre) se cifran en reposo con índice ciego para buscarlos. Nunca se guarda una IP completa. No se piden números de cédula ni NIT.

---

## 4. Stack

| Capa | Tecnología |
|---|---|
| Hub, backend | PHP 8.4, **Laravel 13**, MariaDB 11 (transaccional), **ClickHouse** (eventos y analítica), Redis 7 (colas, caché, límites), Laravel Horizon, Laravel Reverb (tiempo real), Laravel Sanctum, SDK oficial de Anthropic para PHP (`anthropic-ai/sdk`), Laravel MCP |
| Hub, frontend | React 18+ con TypeScript, Vite, shadcn/ui + Tailwind (prefijo propio), TanStack Query/Table, Zustand, React Hook Form + Zod, Recharts, React Flow (`@xyflow/react`) para los flujos, GrapesJS + MJML para el editor de correo, fuente Inter, estética tipo Linear/Vercel |
| Connector | PHP 8.1+ con tipos estrictos, PSR-4 y Composer con dependencias prefijadas (Strauss), WordPress 6.4+, WooCommerce 8.5+ (opcional), compatible con HPOS y el checkout de bloques, Action Scheduler; admin en React + TS + Vite (`@kucrut/vite-for-wp`) |
| Tracker | TypeScript sin dependencias, compilado a IIFE con esbuild |
| Infraestructura | VPS Hetzner **dedicado al hub** (no el de ServerAvatar de los clientes) con Ubuntu 24.04 o 26.04 LTS y **servicios nativos de systemd** (sin Docker): FrankenPHP con PHP 8.4, MariaDB 11.4 (11.8 en 26.04), ClickHouse 25.8 y dos Redis 7.4 (8 en 26.04) para colas y caché de sus repositorios oficiales, el ML con `uv`. Cada versión es un zip en GitHub Releases (sha256; firma ed25519 opcional), en `/opt/growth/releases/<versión>` con el symlink `current`, y se actualiza con un clic desde el panel de la plataforma (`docs/despliegue.md`). Caddy (TLS automático, también para los dominios de seguimiento de cada cliente), Cloudflare delante del panel, copias en Hetzner Storage Box, monitoreo con Better Stack |

¿Por qué Laravel y no un plugin de WordPress para el hub? Por el volumen de eventos, las colas de larga duración, el tiempo real de la bandeja y el aislamiento entre clientes. Un WordPress multi-cliente no aguanta eso. El conocimiento de PHP se reutiliza.

---

## 5. Hoja de ruta por fases

Cada fase se puede vender sola. No se empieza una fase sin cerrar los criterios de «Listo cuando» de la anterior.

### Fase 0 — Cimientos
Monorepo, entorno local, autenticación con 2FA, cuentas, espacios de trabajo y roles. Conexión del sitio (handshake), endpoint de ingesta, ClickHouse, outbox del plugin, sincronización de catálogo e importación histórica (backfill).
**Listo cuando:** un WooCommerce de prueba con 10.000 pedidos generados se conecta en menos de 2 minutos, el backfill completo termina sin errores, y los conteos de pedidos y la venta total coinciden al 100% con WooCommerce.

### Fase 1 — Conocer al cliente (datos y medición)
Tracker, resolución de identidad, perfil 360, constructor de segmentos, RFM, tableros de analítica, conversiones desde el servidor (Meta, Google, TikTok), agrupación de canales y atribución, encuesta «¿cómo nos conociste?».
**Listo cuando:** el tablero responde en menos de 1,5 s con un año de datos, Meta muestra la deduplicación correcta entre píxel y servidor, y el informe semanal por correo llega al dueño.

### Fase 2 — Mensajería y automatizaciones
Canales (correo SES, WhatsApp Cloud API + Marketing Messages API, Zender limitado), plantillas, constructor de flujos, los 20 flujos prediseñados, campañas, motor de consentimiento, horarios y frecuencia, enlaces rastreados, atribución de ingresos por mensaje y grupos de control.
**Listo cuando:** el flujo de carrito abandonado recupera pedidos en la tienda de prueba de punta a punta, ningún mensaje de marketing sale un domingo, un festivo o fuera de horario en Colombia (con prueba automática), y cada pedido recuperado aparece atribuido.

### Fase 3 — Captación y fidelización
Formularios y popups, quiz, widget de WhatsApp con atribución, puntos, VIP, saldo, referidos, afiliados, reseñas, avisos de stock y de precio, recomendaciones, audiencias hacia Meta y Google.
**Listo cuando:** un visitante anónimo deja su WhatsApp en un popup, recibe el cupón, compra, gana puntos, deja una reseña con foto y refiere a un amigo. Todo queda en su perfil y atribuido.

### Fase 4 — Inteligencia avanzada e IA
Predicciones (CLV, riesgo de abandono, próxima compra), afinidad de productos, motor de hallazgos, analista semanal con IA, «Pregúntale a tus datos», copiloto de campañas, bandeja de WhatsApp con agente de ventas con IA.
**Listo cuando:** las predicciones se validan contra un periodo de reserva y la app muestra su precisión, ninguna cifra de un texto de IA falta en los hechos (prueba automática), y el agente resuelve preguntas de catálogo sin inventar precios ni stock.

### Fase 5 — Servicios, agencia y escala
Puntuación de leads, agenda de citas, conversiones offline de leads ganados, cotizador, panel de agencia, reportes mensuales en PDF con marca, marca blanca, planes y facturación, API pública y servidor MCP, Instagram y Messenger en la bandeja.
**Listo cuando:** un sitio corporativo sin WooCommerce usa el producto completo para leads y la agencia ve a todos sus clientes en un tablero.

### Después de la Fase 5 — Enfoque
La orientación de `docs/estrategia.md` (§8) ordena lo que sigue, validada con clientes reales en paralelo (`docs/validacion-clientes.md`):
- **0.15.0 Enfoque:** menú de seis entradas con Conversaciones primero, lo que no se usa no aparece, Inicio centrado en conversaciones y dinero, y una primera vez de 10 minutos que deja al agente atendiendo (`docs/diseno/enfoque-v3.md`).
- **0.16.0 Escucha, ve y cobra:** notas de voz, imágenes, instrucción para la IA dentro del chat y enlace de pago.
- **0.17.0 Procedimientos:** instrucciones por secciones, procedimientos por situación y borrador y publicar la configuración del agente.
- **0.18.0 Calidad medible:** casos de prueba y simulaciones, historial de versiones, calificación de cada conversación y temas.
- **0.19.0 Bandeja y perfil premium:** atajos, presencia, gestos en el celular, ayuda para redactar y perfil con destacados.
- **0.20.0 Lo pendiente del enfoque:** QR y chat en vivo en la bienvenida, aviso del menú nuevo y estrategias dentro de las pantallas.
- **0.21.0 Chat en la web:** el mismo agente atiende en el sitio y la conversación entra a la bandeja como el canal «Web» (`docs/diseno/chat-web.md`).
- **0.22.0 Acciones y revisor:** acciones propias hacia los sistemas del cliente con confirmación, y aprobación de una persona en temas delicados (`docs/diseno/acciones-revisor.md`).
- **0.23.0 Varios agentes por función:** ventas, soporte y cobranza con reglas de a quién va cada chat (`docs/diseno/varios-agentes.md`).
- **0.24.0 El agente ordena el chat:** etiquetas de una lista, campos propios del contacto, nota interna y cierre cuando cumplió su objetivo (`docs/inteligencia.md` §6.19).
- **0.35.0 Llamadas de WhatsApp:** solo con la API oficial, una persona contesta desde la bandeja, sin grabación y sin IA por voz (`docs/diseno/llamadas-whatsapp.md`).
- **0.36.0 Devolver la llamada:** una persona llama desde el chat solo con el permiso del cliente, con el costo a la vista y las reglas de `SendPolicy`, y «Llamar por WhatsApp» en las plantillas, el botón flotante y el chat de la web (`docs/diseno/llamadas-whatsapp.md` §3.2).
- **0.38.0 Entrenar:** un chat donde el agente pregunta, la persona responde o lo corrige y cada cosa queda en su lugar (ficha, preguntas frecuentes, reglas o instrucciones) con el antes y el después para aplicar o mandar a revisión (`docs/inteligencia.md` §6.20).
- **0.39.0 Equipos y reparto:** equipos (Ventas, Soporte…) con su cola, reglas en orden por canal, número, anuncio, horario, intención o etiqueta hacia una persona o un equipo, tope de chats por persona y «al mismo asesor de antes»; y la barra de abajo de la app instalada sigue el modo del celular (`docs/modulos.md` M11).
- **0.40.0 Consumo:** cuánto va del mes en IA (tokens, costo por función y por persona, frente al tope y al ritmo que va) y en WhatsApp (lo que cobra Meta por tipo y por número, y las llamadas), para que el cliente sepa cuánto pagará (`docs/modulos.md` M21).
- **0.41.0 Embudo para todos:** una tienda también lleva a sus posibles compradores en el embudo («Posibles compradores» con «Compró» y «No compró»), «Agregar al embudo» y la etapa desde el chat, y el lead pasa solo a «Compró» cuando paga un pedido sin contar la venta dos veces (`docs/modulos.md` M18).
- **0.43.0 Tableros:** cada asesor arma sus tableros con las columnas que quiera, en su orden, y mueve a las personas arrastrando o desde el chat con un desplegable (`docs/modulos.md` M11).
- **0.72.0 Crecer sin cortes:** la IA del chat en su propia cola, reparto justo entre clientes, chat de la web con conexión abierta, prueba de carga y planes para cualquier negocio con precio de agencia y pago anual (`docs/rendimiento.md` §9, `docs/modulos.md` M21).
- **0.73.0 Seguimiento completo:** el agente retoma a quien deja de responder con varios mensajes en varios días, también si respondió un asesor, a la mejor hora y por el canal que se pueda, y se detiene si responde o compra (`docs/modulos.md` M11).
- **0.74.0 Cobros en línea:** los planes de la plataforma se pagan solos cada mes o año, y las facturas en línea, con Mercado Pago (pesos) y PayPal (dólares), sin cobrar dos veces y con los pagos por revisar a la vista (`docs/modulos.md` M21).
- **0.75.0 Nada se pierde:** los fallos graves de la auditoría de diciembre: mensajes, bajas, precios de la IA, perfiles unidos, respuestas de los formularios, pedidos enviados, pagos pendientes y ventas de los anuncios de WhatsApp (`docs/auditoria-2026-12.md`).
- **0.76.0 Las cifras cuadran:** ventas por fecha de pago con los cobros por enlace y los clientes ganados, una sola regla para comparar en todas las pantallas, informes que no salen a medias, filtros de dispositivo y ciudad, y cambio de moneda que recalcula (`docs/auditoria-2026-12.md`).
- **0.77.0 Conexiones firmes:** reconectar un número o una página sin perder sus chats ni sus ajustes, avisar cuando un canal, la IA o las copias fallan, campañas y mensajes automáticos que esperan a que el canal vuelva, y campañas que salen por el número de cada chat (`docs/auditoria-2026-12.md`).
- **0.78.0 La tienda y los clientes al día:** pedidos editados o borrados que se corrigen solos, teléfono y correo que se pueden cambiar, importación que dice qué falló, enlace público para pedir o borrar los datos, bandeja sin tropiezos, agenda y embudos para el equipo, y campañas y automatizaciones que no repiten ni pierden mensajes (`docs/auditoria-2026-12.md`).
- **0.79.0 Citas con pago y acciones en el chat:** quién puede agendar cada servicio y quién paga antes, con la hora apartada mientras paga; un enlace personal para agendar con lo que cada cliente tiene; y «Acciones» en el editor del chat para que el bot agende o pida datos por el asesor (`docs/diseno/acciones-chat-citas-pago.md`).
- **0.80.0 Aprovechar lo conectado:** el pedido del catálogo y el anuncio a la vista en el chat, «Visto» y bloquear, Messenger e Instagram con botones, envío en el enlace de pago, cobros que el agente manda solo si el negocio lo enciende, «Entregada» confirmada por Google, citas que se mueven desde el calendario y dicen con quién son, etapa y tableros arriba en el chat, todos los emojis, webhooks que no se pierden, chats, citas y cobros en la API, y copias de seguridad en S3 o Google Drive (`docs/auditoria-2026-12.md`).
- **0.81.0 Cuenta, equipo y pulido:** cada persona cambia su nombre, correo y contraseña o sale de un negocio, la plataforma restablece la verificación en dos pasos, pantalla «Cobros» con recordatorios y pagos por menos, facturas y pruebas claras para la plataforma, formularios de WhatsApp en plantillas y automatizaciones, y el pulido de cada módulo. Cierra la auditoría de diciembre (`docs/auditoria-2026-12.md`).
- **0.82.0 Anticipos:** reservar pagando una parte (un porcentaje o un valor fijo), con lo que falta a la vista del cliente y del equipo, y cobrarlo con un enlace, por el chat o anotando lo que pagó en el negocio (`docs/diseno/anticipos-citas.md`).
- **0.83.0 Paquetes de sesiones:** vender varias sesiones juntas (en la página, por enlace, en el chat o registrando lo que se pagó en el negocio), que cada cita gaste una y vuelva si se cancela a tiempo, con lo que queda a la vista del cliente, del equipo y del agente (`docs/diseno/paquetes-sesiones.md`).
- **0.84.0 Más clara, más firme y con otro acabado:** segunda auditoría de toda la app con lo encontrado corregido: mensajes que no se repiten ni se pierden, datos que se borran de verdad, copias de seguridad que se pueden abrir, cifras que dicen lo mismo en todas las pantallas y tiendas que cambian de dirección sin perder ventas; un sistema visual nuevo en todas las pantallas, un solo nombre para cada cosa y todo se puede usar con el teclado y con el dedo (`docs/auditoria-2026-12b.md`, `docs/diseno/rediseno-v5.md`).
- **0.85.0 Las decisiones que faltaban:** lo que la segunda auditoría dejó para el dueño. Las ventas de los leads suman lo que ya pagaron, con «Anotar un pago» para lo que entra por fuera; se devuelve solo una parte de una cita cancelada; el chat de quien no está sigue a su nombre; un texto largo sale en varios mensajes, diciéndolo antes; cada fecha comercial tiene su WhatsApp; y «Traer páginas de mi web» encuentra el mapa del sitio o dice qué firewall la bloqueó y cómo permitirla. Y «App en el celular», un enlace directo (`/celular`) para instalar la app y activar las notificaciones (`docs/auditoria-2026-12b.md` §5).
- **0.86.0 La IA habla distinto en tus redes:** la IA en los comentarios tiene su propia configuración, aparte de la del chat porque ahí todos leen: tono, largo, emojis y firma, qué contesta en público según lo que pregunten, temas y palabras que evita, ejemplos y una prueba antes de guardar; y las tarifas de WhatsApp que Meta cobra desde el 1 de enero de 2027 (`docs/diseno/comentarios-ia.md`).
- **0.87.0 El agente le pregunta a tu equipo:** cuando la IA no sabe un dato, lo pregunta, una persona lo contesta en una línea y ella se lo dice al cliente; cumple el «te aviso apenas salga» de un pedido, manda los archivos marcados de la biblioteca, cuenta lo que dicen las reseñas publicadas, y dice en qué se basó cada respuesta para corregirla sin salir del chat. Además, ningún texto ajeno le da órdenes, se avisa si otro asistente se queda con un número, si una acción falla y si a un cliente de la agencia se le cae algo, y Agencia → Equipo dice quién entra a todos los clientes (`docs/diseno/agente-pregunta-equipo.md`).
- **0.88.0 Tu equipo, en orden:** «Ahora» dice quién espera, quién atiende y qué hace la IA, y cada persona tiene su estado con hora de regreso; se hace algo con varios chats a la vez y las respuestas rápidas además etiquetan, pasan o cierran el chat; «@» en una nota nombra a un compañero, que puede abrir ese chat; al cerrar se dice cómo terminó; un mensaje se deshace antes de que le llegue al cliente, un archivo que mandó se puede borrar de verdad y se busca dentro del chat; y la calidad de cada persona sirve para ayudarle. Además, el aviso de «lleva mucho esperando» ya llega para los chats que pasa la IA (`docs/diseno/equipo-en-orden.md`).
- **0.89.0 Se entiende y se mantiene sola:** «Para hoy» es una sola lista de tres cosas con el arreglo ya listo para aprobar, y llega también en el resumen de cada mañana; cada automatización dice cómo está, avisa con la causa si deja de enviar y cada lunes propone una mejora con el cambio ya hecho; «Lo que más te frena» muestra por qué el agente pasa chats, con la respuesta que ya dio el equipo; y al elegir el oficio (hay quince) el negocio queda armado en borrador (`docs/diseno/se-mantiene-solo.md`).
- **0.90.0 Se conecta con lo que ya usas:** lo que pasa en el negocio se guarda solo en una hoja de Google, el agente contesta con lo que dicen las hojas y las otras apps (Slack, Zapier, Make, n8n, Airtable, Notion, Trello, HubSpot o cualquiera con un enlace «MCP»), y cada cosa que hace lleva un permiso: la usa sola, le pide confirmación al cliente, le pregunta al equipo o está apagada; el chat de la web comprueba quién es alguien antes de darle sus datos, y los leads y las tareas se manejan desde Claude o ChatGPT (`docs/diseno/conexiones-abiertas.md`).
- **0.91.0 Casos, reclamos y página de ayuda:** lo que no se resuelve en el momento queda con número, responsable y fecha límite en días hábiles, aunque el chat se cierre; se abre desde el chat con lo que la IA ya leyó, y se responde, se amplía el plazo, se anula o se baja en PDF desde «Casos»; los clientes dejan sus peticiones, quejas y reclamos en una página con la marca del negocio, ven en qué van sin crear una cuenta y califican; y lo que ya sabe el agente se vuelve una página de ayuda con buscador, que el dueño elige respuesta por respuesta y también se pone dentro de la tienda (`docs/diseno/casos-pqr-ayuda.md`).
- **0.92.0 La venta se cierra en el chat:** la cotización se arma en el chat con los precios del catálogo, el cliente la abre en su celular, elige, la acepta con su firma y paga ahí mismo, y el equipo ve cuándo la abrió; el agente también las prepara, sin poner precios; el embudo se llena solo (en qué quedó cada venta, lo que falta ya escrito al mover la tarjeta, por qué se pierden y «¿Cómo te fue?»); y se trae el embudo de Kommo, HubSpot, Pipedrive y otros en silencio (`docs/diseno/venta-en-el-chat.md`).
- **0.93.0 Cuando algo no pasa, la app actúa:** una automatización también empieza cuando nadie respondió, no pagó, no confirmó o un pedido no salió, y vuelve a mirar antes de actuar; «Si el cliente dice…» reconoce lo que alguien pide con sus palabras; si muchos escriben por lo mismo, el equipo se entera y les responde a todos; los avisos del momento para el agente se borran solos; las campañas salen por tandas al ritmo que el equipo puede atender; y el agente deja un reclamo en un caso, con número y fecha (`docs/diseno/reglas-y-ritmo.md`, `docs/diseno/casos-pqr-ayuda.md` §3.1).
- **0.94.0 Para la agencia, y gastar mejor:** una mejora se lleva a todos los clientes viendo antes qué cambia en cada uno, sin tocar lo que ellos ajustaron y con vuelta atrás; el cliente aprueba la campaña con un enlace, sin cuenta, y ve justo lo que va a salir; el dueño de la agencia ve cuánto le queda con cada cliente; cada anuncio dice cuánto costó cada persona que llegó a su cita; el cupón sale solo para quien lo necesita, midiendo si convino; Consumo dice cómo pagar menos en mensajes, con un botón; y los casos se usan en los grupos, la API y el resumen del agente (`docs/diseno/para-la-agencia.md`, `docs/diseno/reglas-y-ritmo.md` §6 y §7).
- **0.95.0 En cualquier web:** el chat, el agente, el botón de WhatsApp y los formularios funcionan en Shopify, Tiendanube, Wix, Webflow, Squarespace o una web a la medida pegando un código una sola vez, que la app reconoce, explica paso a paso, comprueba y vigila; el agente vende ahí con los productos del archivo que la tienda ya le da a Google, diciendo de cuándo es cada precio y sin cobrar solo; y la app deja de suponer que hay WooCommerce: lo que una web no puede hacer no aparece, y quien vende conversando ve sus ventas (`docs/diseno/en-cualquier-web.md`).
- **0.96.0 El correo que entra:** lo que los clientes escriben a `ventas@tunegocio.com` entra a la misma bandeja que WhatsApp, reenviado y sin dar la clave; solo abre un chat lo que escribió una persona, se contesta desde ahí con copia, archivos y firma, y la IA deja el borrador o contesta solo si el negocio lo enciende y sabiendo si quien escribe es quien dice ser; y los avisos de pago del banco dicen de quién parece ser cada transferencia, para confirmarla con un toque. Cierra la segunda comparación con otras plataformas (`docs/diseno/correo-que-entra.md`).
- **0.97.0 Volver a una copia:** el panel muestra las copias de seguridad por fecha y, al elegir una, da el comando que la restaura en el servidor: la comprueba antes de tocar nada, guarda lo de antes para poder deshacerlo y no le repite a nadie los mensajes que ya salieron (`docs/despliegue.md` §6.2).
- **0.98.0 Precios con IVA y nada gratis:** el dueño de la plataforma marca qué planes llevan IVA y cada negocio marca sus productos, servicios, paquetes y calculadoras; el precio se lee con «+ IVA» en la web, el chat, los correos y lo que escribe el agente, y se cobra siempre el valor asignado, sin sumarle nada. Y el plan de $0 deja de existir como oferta: quien no tiene plan lee «Sin plan» y conserva su acceso (`docs/modulos.md` M01 y M21).
**Métrica que guía:** ventas cerradas desde conversaciones en el mes.

---

## 6. Cómo trabajar (instrucciones para Claude Code)

- **La especificación manda.** Si el código y `docs/` no coinciden, para y pregunta, o actualiza el documento en el mismo commit con el motivo.
- **Contrato de eventos:** cualquier cambio sube `schema_version`, actualiza `docs/eventos.md` y los JSON Schema compartidos (`hub/resources/schemas/events/`), y agrega pruebas de contrato en el hub y en el connector.
- **Pruebas:** Pest en el hub, PHPUnit con la suite de WordPress en el connector, Vitest en frontend y tracker, Playwright de punta a punta contra un WooCommerce de prueba (`wp-env`).
- **Calidad:** Larastan nivel 8, Laravel Pint, PHPCS (WordPress-Extra) en el connector, ESLint, TypeScript `strict`. CI en GitHub Actions; nada entra a `main` en rojo.
- **Migraciones:** nunca edites una migración ya aplicada; crea una nueva.
- **Datos personales:** nunca se escriben en logs en claro. Usa `Pii::mask()` en el hub y `Igr\Pii::mask()` en el plugin.
- **Datos de prueba:** `php artisan igr:seed-demo` y `wp igr demo-store` generan una tienda colombiana creíble (2.000 clientes, 10.000 pedidos en COP, ciudades reales, festivos, pagos PSE, Nequi y contraentrega) para probar analítica y flujos. Con `--validacion`, la demo queda lista para la prueba de uso con clientes (`docs/validacion-clientes.md` §10). Con `--agencia`, crea solo la demo de agencia (una agencia con tres clientes, para el panel de agencia y la franja de soporte).
- **Commits:** Conventional Commits, con la descripción en español.
- **Textos de interfaz:** todo pasa por i18n (`__()` en PHP, `t()` en React) desde el primer día.
- **Cada fase cierra** con un recorrido manual grabado y una nota en `docs/CHANGELOG.md`.

---

## 7. Glosario

| Término | Significado |
|---|---|
| Cuenta (`account`) | Quien paga: la agencia o un cliente directo |
| Espacio de trabajo (`workspace`) | Un negocio; puede tener varios sitios |
| Sitio (`site`) | Una instalación de WordPress conectada |
| Contacto (`contact`) | Una persona: visitante identificado, lead o cliente |
| Evento | Algo que pasó, con fecha y propiedades (ver `docs/eventos.md`) |
| Flujo | Automatización que reacciona a eventos o segmentos |
| Campaña | Envío puntual a un segmento |
| Hallazgo | Problema u oportunidad detectada automáticamente, con impacto estimado y acción sugerida |
| Ventana legal | Franja horaria en la que la ley permite mensajes comerciales en el país del contacto |
