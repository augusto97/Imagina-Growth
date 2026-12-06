# Enfoque v3: la conversación que vende al centro (propuesta para la 0.15.0)

> Aplica la orientación de [`../estrategia.md`](../estrategia.md) a la interfaz. Reemplaza la arquitectura de
> información de [`rediseno-v2.md`](rediseno-v2.md) §3 (ocho secciones) y la primera vez de §4; el sistema visual, el
> diseño adaptable y el resto de ese documento siguen vigentes. Se valida con clientes en paralelo
> ([`../validacion-clientes.md`](../validacion-clientes.md)) y se ajusta con lo que salga antes de cerrar la 0.15.0.

---

## 1. Qué cambia y qué no

**Cambia:**
1. El menú pasa de ocho entradas a **seis**: Inicio, **Conversaciones**, Clientes, Resultados, **Estrategias** y
   Configuración. Conversaciones queda arriba, debajo del Inicio.
2. **Mensajes** y **En tu web** dejan de ser secciones: sus herramientas pasan a Estrategias, agrupadas por para qué
   sirven.
3. **Lo que no se usa no aparece en el menú:** una herramienta sale en la subnavegación de Estrategias solo si se está
   usando (§3). Todas siguen a un clic desde el catálogo de Estrategias y desde ⌘K.
4. **El Inicio empieza por las conversaciones** y el dinero que salió de ellas (§4).
5. **La primera vez termina con el agente atendiendo** en unos 10 minutos de trabajo del dueño (§5).

**No cambia:**
- Ninguna URL. Las secciones agrupan rutas que ya existen (`locate()` en `components/layout/nav.ts`); los enlaces, los
  avisos y los atajos «g x» de antes siguen sirviendo.
- Los permisos (`ability`), el plan (`module`), lo que necesita cada pantalla (`requires`) y el tipo de negocio
  (`audience`): los bloqueos que enseñan de rediseno-v2.md §3 siguen igual.
- El sistema visual, el diseño adaptable y las pantallas por dentro.

---

## 2. El menú nuevo

| # | Sección | Para qué (texto bajo el título) | Contiene |
|---|---|---|---|
| 1 | **Inicio** | Lo que vendiste por tus conversaciones y qué hacer hoy | `/` |
| 2 | **Conversaciones** | Atiende y vende por WhatsApp, Messenger e Instagram con tu equipo y tu agente con IA | Bandeja `bandeja` · Agente con IA `bandeja/agente` |
| 3 | **Clientes** (o la palabra de la vertical) | Quién te compra, quién está por volver y en qué va cada uno | Personas `contactos` · Grupos `segmentos` · servicios: Hoy `hoy`, Leads `leads`, Agenda `agenda` |
| 4 | **Resultados** | Cuánto vendiste, desde dónde y qué hacer para vender más | Resumen `analitica` · Informes `reportes` · Recomendaciones `hallazgos` · Analista con IA `inteligencia` · Predicciones `inteligencia/predicciones` · Anuncios y conversiones `medicion` · ¿Cómo nos conociste? `encuesta` |
| 5 | **Estrategias** | Prende lo que vende en automático y ajusta sus herramientas | Catálogo `estrategias` + las herramientas en uso (§3) |
| 6 | **Configuración** | Conexiones, equipo y tu negocio | Igual que hoy |
| — | Agencia, Plataforma | Con su permiso | Igual que hoy |

### 2.1 Estrategias por dentro

La página de entrada sigue siendo el catálogo (objetivos, activas, recomendadas). Debajo, la subnavegación agrupa las
herramientas por para qué sirven:

| Grupo | Herramientas (ruta de hoy) |
|---|---|
| **Mensajes automáticos y campañas** | Automatizaciones `flujos` · Campañas `campanas` · Calendario comercial `campanas/calendario` · Plantillas `plantillas` · Copiloto con IA `copiloto` |
| **Captar contactos** | Popups y formularios `en-el-sitio` · Páginas de captura `paginas-de-captura` · WhatsApp con QR `whatsapp-qr` · Leads de anuncios `leads-de-anuncios` · Cotizador `en-el-sitio/cotizador` |
| **Vender más en tu web** | Productos recomendados `en-el-sitio/recomendaciones` · Avisos de stock y precio `en-el-sitio/avisos` · Banners personalizados `en-el-sitio/banners` |
| **Fidelizar y reputación** | Puntos y recompensas `fidelizacion` · Referidos y afiliados `referidos` · Reseñas `resenas` |

En el catálogo se agrega una pestaña **«Herramientas»** con todas, en uso o no, con su para qué sirve y la estrategia
que la usa. Así nada queda escondido para quien lo busca.

---

## 3. Lo que no se usa no aparece

Una herramienta sale en la subnavegación de Estrategias (y en la barra lateral expandida) si cumple **una** de estas:

1. **Tiene algo:** al menos una automatización, campaña, plantilla propia, popup, página de captura, QR, fuente de
   leads de anuncios, regla de recomendación o banner; o el programa de puntos, de referidos, de reseñas, de avisos o
   el cotizador está activo.
2. **La usa una estrategia activa o en pausa** (`workspace_strategies.refs`).
3. **Alguien la fijó** con «Fijar en el menú» (por persona).

Si no cumple ninguna, no aparece en el menú, pero sigue en el catálogo («Herramientas»), en ⌘K y en su URL. Al activar
una estrategia, sus herramientas aparecen solas y el menú lo muestra con un punto de «nuevo» la primera vez.

**Datos:** `GET /api/me` suma `workspace.in_use` (las claves de `NavItem` con algo, en lote para todos los espacios de
trabajo, en `Workspaces\Queries\WorkspaceFeatures`, sin una consulta por fila: `QueryBudgetTest`) y la persona,
`nav_pins`. La regla vive en un solo lugar en la SPA (`itemInUse()` en `nav.ts`, junto a `itemVisible` e `itemLock`).

Conversaciones, Clientes, Resultados y Configuración no se esconden: son el centro y la base. Lo que no aplica al tipo
de negocio ya se oculta hoy (`audience`).

---

## 4. El Inicio

En este orden:

1. **Tus conversaciones hoy:** chats que esperan a una persona (con «Atender»), chats que la IA atendió hoy y cuántos
   resolvió sola, y **ventas desde conversaciones este mes** (la métrica que guía, estrategia.md §5). Para servicios:
   leads nuevos y citas de hoy.
2. **Tu agente necesita:** lo que espera en «Por revisar» (preguntas, propuestas para ordenar, reglas nuevas), con el
   número y un botón. No aparece si no hay nada.
3. **Lo que generó la plataforma este mes**, con el desglose por estrategia (como hoy).
4. **Para hoy** (como hoy).
5. **Tus estrategias:** activas, en pausa y una o dos recomendadas.

Sin un canal de conversación conectado, el primer bloque es «Conecta tu WhatsApp para que tu agente empiece a
atender», con el botón al asistente.

---

## 5. La primera vez: agente atendiendo en 10 minutos

El asistente (`/w/:ws/configurar`) cambia de orden y suma un paso «Tu agente». Hoy: tu negocio → tu web → tu
historial → tus canales → estrategias → listo. Propuesta:

| Paso | Tienda | Servicios |
|---|---|---|
| 1 | Tu negocio | Tu negocio |
| 2 | Conecta tu web (el plugin; el historial se importa en segundo plano y su avance se ve en el Inicio) | Conecta tu WhatsApp |
| 3 | Conecta tu WhatsApp | Conecta tu web (opcional: «No tengo web» sigue sin ella) |
| 4 | **Tu agente aprende** | **Tu agente aprende** |
| 5 | **Pruébalo y elige cómo atiende** | **Pruébalo y elige cómo atiende** |
| 6 | Tus primeras estrategias (2 recomendadas) | Tus primeras estrategias (2 recomendadas) |
| 7 | Listo | Listo |

**Paso «Tu agente aprende»** (nuevo):
- Lee la web conectada (las páginas del sitemap, como «Importar de mi web») y, si hay historial de WhatsApp
  (coexistencia o Imagina Whats), las conversaciones de los últimos meses.
- Propone **la ficha** (de qué se trata, qué ofrece, horario, pagos, envíos o cómo se agenda) y **las preguntas
  frecuentes** con las respuestas que ya dio el equipo. Nada se guarda sin que el dueño lo apruebe; cada parte se
  puede editar.
- Usa las mismas reglas que «Te pregunta» y «Ordena lo que sabe»: sin datos de clientes, las cifras solo si están en
  lo que leyó, y lo que no sabe queda como pregunta para después.

**Paso «Pruébalo y elige cómo atiende»:**
- Tres preguntas típicas del negocio para tocar y ver la respuesta, y un campo para escribir la propia.
- Cómo atiende en una elección: siempre / si tu equipo no responde en unos minutos / solo fuera de tu horario.
- Al terminar, el agente queda prendido en el modo elegido.

**Meta:** el 70 % de quienes conectan WhatsApp termina con el agente atendiendo el mismo día; el trabajo del dueño
(sin contar las esperas de Meta o de la importación) es de unos 10 minutos.

---

## 6. Textos

- Las secciones se llaman igual que hoy salvo que **Mensajes** y **En tu web** desaparecen como secciones (sus nombres
  quedan como grupos en Estrategias).
- `sections.conversations.purpose`, `sections.strategies.purpose` y el texto del Inicio cambian según §2 y §4.
- La bienvenida (`/w/:ws/bienvenida`) cambia la promesa a la de estrategia.md §3.1, con los pilares en el orden
  nuevo: atiende y vende, conoce a tus clientes, mira lo que ganaste.

---

## 7. Cómo se implementa (0.15.0)

1. `components/layout/nav.ts`: `SECTIONS` con el orden y los grupos nuevos (un campo `group` en `NavItem` para la
   subnavegación de Estrategias), `itemInUse()` y sus pruebas; `locate()` sigue igual porque las rutas no cambian.
2. Backend: `workspace.in_use` en `WorkspaceFeatures` (lote, con su prueba en `QueryBudgetTest`), `nav_pins` por
   persona y la pestaña «Herramientas» del catálogo (`StrategyCatalog`).
3. Inicio (`HomeOverview`): el bloque de conversaciones y el de «Tu agente necesita»; la métrica «ventas desde
   conversaciones» con su prueba.
4. Asistente: el orden por tipo de negocio, los pasos «Tu agente aprende» (acción nueva que propone ficha y preguntas
   frecuentes desde la web y el historial, con las validaciones de §5) y «Pruébalo y elige cómo atiende».
5. Textos en `locales/es-CO` (y lo regional que cambie), `routeTexts` regenerado, la base del asistente
   (`resources/assistant/knowledge.md` y `pages.json`) y `hub/CLAUDE.md` §14.
6. Recorrido con Playwright en escritorio y celular, con una cuenta nueva (tienda y servicios) y con la demo.

---

## 8. Preguntas abiertas (se resuelven con la validación)

- ¿El dueño busca las herramientas por su nombre («Automatizaciones») o por lo que logran («Recupera carritos»)? Si
  es lo primero, los grupos de §2.1 pueden subir al menú principal como accesos.
- ¿Resultados se usa sin ayuda o solo a través del Inicio y el reporte mensual? Si es lo segundo, puede ir después de
  Estrategias.
- ¿Las agencias necesitan ver todas las herramientas siempre? Si es así, «Fijar en el menú» puede venir activado para
  quien entra por la agencia.
