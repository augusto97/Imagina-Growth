# Orientación del producto (diciembre 2026)

> Decisión de producto tomada después de la 0.14.0. Manda sobre la prioridad de las próximas versiones y sobre la
> navegación. El diseño de la interfaz que la aplica está en [`diseno/enfoque-v3.md`](diseno/enfoque-v3.md) y la
> forma de comprobarla con clientes reales, en [`validacion-clientes.md`](validacion-clientes.md). Si la validación
> dice otra cosa, se cambia este documento con el motivo (§10).

---

## 0. La decisión en una línea

**Imagina Growth es la plataforma para atender y vender por WhatsApp con IA, conociendo a cada cliente y viendo cada
mes cuánto vendió.** El agente con IA y la bandeja son el centro de la experiencia; los clientes (el CRM simple) son la
base que la hace fácil de entender; todo lo demás (automatizaciones, campañas, captación, fidelización, reseñas,
medición) es el motor que se activa como estrategias.

---

## 1. Por qué decidir ahora

1. **El producto es amplio y se siente confuso.** Más de 35 pantallas en ocho secciones, todas al mismo nivel. Cuesta
   explicarlo en una frase y cuesta venderlo. Los dueños lo dijeron con sus palabras: «no tiene usabilidad», «la
   interfaz sigue siendo un poco confusa».
2. **El agente con IA ya es lo más vivo del producto.** Las últimas versiones (0.6.0 a 0.14.0) lo llevaron a
   conversar como una persona, recordar, aprender del equipo, preguntar y ordenar lo que sabe. Es lo que el cliente
   usa a diario y siente.
3. **El mercado cambió en junio de 2026.** Meta lanzó su Business Agent dentro de WhatsApp, Instagram y Messenger:
   responde, recomienda del catálogo, agenda, califica y vende, y por ahora es gratis (competencia.md §2). Un agente
   que «solo responde bien» deja de ser diferencial.
4. **El equipo es pequeño.** No se puede sostener todo al mismo nivel; hay que elegir dónde ir profundo.

---

## 2. Opciones que se consideraron

| Opción | Qué sería | Por qué no |
|---|---|---|
| **Plataforma de agentes con muchos conectores** | El agente como producto principal, conectado a cualquier sistema | Es la carrera de Meta (gratis), Intercom, Sierra y Decagon (cientos de ingenieros) y, en LATAM, Kommo, Leadsales y respond.io. Los conectores no terminan nunca y cada uno se mantiene para siempre |
| **CRM genérico más fácil** | Contactos, embudos y tareas como centro; lo demás, adicional | Ese mercado lo tienen HubSpot (gratis), Kommo y Pipedrive. La pyme de LATAM no llena embudos: vive en WhatsApp. Un CRM solo no muestra dinero, y mostrar el dinero es la promesa |
| **Dejarlo como está** | Todos los módulos al mismo nivel | Es la causa de la confusión: no hay una pantalla principal ni una promesa que se entienda en una frase |
| **Elegida: la conversación que vende** | Agente y bandeja al frente, CRM simple como base, el resto como estrategias | Usa lo que ya está construido, pone al frente lo que el cliente usa a diario y apoya el agente en lo que Meta no tiene: los datos de la tienda y el dinero atribuido |

---

## 3. La orientación

### 3.1 La promesa

- **Tiendas:** «Atiende y vende por WhatsApp con IA. Tu agente conoce a cada cliente (qué compró, qué dejó en el
  carrito, sus puntos), recupera ventas solo y cada mes te muestra cuánto vendió.»
- **Servicios:** «Responde al instante, califica y agenda por WhatsApp con IA, haz seguimiento sin olvidar a nadie y
  mira cuántos clientes nuevos te trajo.»

Reemplaza como promesa principal la de [`diseno/rediseno-v2.md`](diseno/rediseno-v2.md) §2; los tres pilares siguen,
en este orden: **atiende y vende** (conversaciones y agente), **conoce a tus clientes** (CRM y datos), **mira lo que
ganaste** (resultados). Lo que hace el motor (estrategias) se cuenta como lo que logra, no como módulos.

### 3.2 Para quién (cliente ideal, a validar)

- Pymes de Colombia, México y Venezuela que **venden o atienden por WhatsApp** y tienen web, hecha con cualquier herramienta (desde la
  0.95.0 el chat, el botón y los formularios se ponen con un código). La tienda WooCommerce sigue siendo donde más valor hay.
- **Tiendas WooCommerce** con pedidos todos los meses y un equipo de 1 a 10 personas que responde chats.
- **Negocios de servicios con web** (salud, belleza, educación, inmobiliaria, servicios profesionales) que reciben
  consultas por WhatsApp y agendan o cotizan.
- **Agencias** (empezando por Imagina La Web) que administran a varios de esos negocios y necesitan mostrar resultados.

### 3.3 La jerarquía del producto

| Nivel | Qué es | Pantallas |
|---|---|---|
| **El centro** (uso diario) | Conversaciones: la bandeja con el equipo y el agente con IA | `bandeja`, `bandeja/agente` |
| **La base** (lo que lo hace entendible) | Clientes: personas, grupos, leads, agenda y lo que compró cada uno | `contactos`, `segmentos`, `hoy`, `leads`, `agenda` |
| **La prueba** (por qué siguen pagando) | Resultados: cuánto vendió, desde qué conversación y por qué | `analitica`, `reportes`, `hallazgos`, `inteligencia`, `medicion`, `encuesta` |
| **El motor** (lo que vende en automático) | Estrategias: automatizaciones, campañas, captación, fidelización, reseñas y medición, activadas por objetivo | `estrategias` y las pantallas de cada herramienta |
| **El canal** | La agencia: todos los clientes en un panel y el reporte mensual | `agencia` |

Los casos (peticiones, quejas y reclamos) y el centro de ayuda viven dentro de Conversaciones y del agente: no se crean secciones nuevas
en el menú (decisión del 24 de diciembre de 2026).

La navegación que aplica esta jerarquía está en [`diseno/enfoque-v3.md`](diseno/enfoque-v3.md).

---

## 4. Por qué podemos ganar

Lo que Meta, Kommo o Leadsales no tienen juntos:

1. **El agente conoce al cliente, no solo el catálogo:** compras, carritos abandonados, puntos, riesgo de abandono,
   citas y leads (perfil 360, RFM y predicciones). Con eso responde mejor que un agente que solo ve el catálogo.
2. **El dinero se mide:** cada venta que sale de una conversación queda atribuida y aparece en el reporte mensual.
3. **Actúa después del chat:** recupera el carrito, pide la reseña, da puntos, reactiva a quien dejó de comprar,
   respetando el consentimiento y los horarios de ley.
4. **Hecho para LATAM:** WhatsApp oficial, contraentrega, PSE, festivos, Ley 2300, español y pesos.
5. **Canal propio:** la agencia ya tiene clientes y el panel de agencia para atenderlos a todos.

**La ventaja no es «el agente con más conectores», sino «el agente que conoce a cada cliente porque tiene los datos
de la tienda».**

---

## 5. La métrica que guía

**Ventas cerradas desde conversaciones en el mes** (dinero de los pedidos, citas y leads ganados que salen de un chat
atendido por el agente o por el equipo, con la atribución que ya existe en `MoneyGenerated`). Desde la 0.15.0 la
calcula `MoneyGenerated::fromConversations` (definición en [`inteligencia.md`](inteligencia.md) §1) y la muestra el
Inicio junto a las ventas totales, partida en IA y equipo, con «Cómo lo contamos».

Métricas de apoyo:

| Métrica | Qué dice |
|---|---|
| Chats resueltos sin el equipo (%) | Qué tan bien se defiende el agente |
| Tiempo a la primera respuesta | Si el cliente final está siendo atendido |
| Activación: agente atendiendo en las primeras 24 h | Si la primera experiencia funciona (meta: 10 minutos de trabajo del dueño) |
| Cuentas activas en el mes 2 y el mes 3 | Si el producto se queda |
| Estrategias activas por cuenta | Si el motor se usa además del centro |

Cada versión debería mover la métrica principal o una de apoyo; si no, se cuestiona antes de construirla.

---

## 6. Empaque y precios

Los planes viven en la base y se editan en Plataforma → Planes (`hub/CLAUDE.md` §16): cambiar el empaque no requiere
código.

| Plan | Incluye | Compite con |
|---|---|---|
| **Inicio** (entrada, 149.000) | Bandeja con el equipo, agente con IA y clientes, para empezar | Leadsales, Wati |
| **Conversaciones** (239.000) | Lo anterior + leads y agenda, más personas, contactos e IA | Leadsales, Treble, Kommo |
| **Crecimiento** (499.000) | Lo anterior + estrategias de venta (carritos, recompra, reactivación), correo, campañas, captación en la web, fidelización, referidos y reseñas | Omnisend, Klaviyo + una herramienta de WhatsApp |
| **Pro** (990.000) | Lo anterior con volumen grande, más agentes, más IA y el servidor MCP | El stack completo (competencia.md §5) |
| **Agencia** (390.000 con 3 clientes) | Todo para cada cliente en un panel, reporte mensual con marca y alta de clientes; cada cliente más, 99.000 | Nada equivalente en la región |

Precios en COP al mes, desde la 0.72.0; con pago anual, 20 % menos. Son una propuesta para validar con 5 a 8 negocios
reales antes de publicarlos ([`validacion-clientes.md`](validacion-clientes.md)). El precio va en moneda local, por
pedidos al mes (tiendas) o contactos activos (negocios sin tienda), como en competencia.md §5; Inicio y Conversaciones
se miden siempre por contactos activos, porque lo que crece en un negocio que vende conversando son las personas con las
que habla, no los pedidos. Los mensajes de WhatsApp los sigue pagando cada cliente a Meta.

**Ya existen en `hub/config/igr-plans.php`** (modulos.md M21): Conversaciones desde la 0.26.1 y los demás desde la 0.72.0,
que reemplazan a los planes de tienda y de servicios. Las cuentas que ya los tenían los conservan.

**Cobro (0.74.0):** el cliente paga en línea o deja el cobro automático con Mercado Pago (pesos) o PayPal (dólares), sin que
nadie tenga que perseguir la factura (modulos.md M21).

---

## 7. Lo que no hacemos

- Competir en cantidad de conectores o integraciones genéricas. Solo los que el cliente necesita para vender:
  WooCommerce, agenda, pagos locales y los anuncios. Desde la 0.90.0 se abren además tres conexiones que cubren casi todo lo demás:
  Google Sheets, unas pocas plantillas de acción y un enlace MCP. Nunca un conector por cada app (decisión del 24 de diciembre de 2026,
  [`competencia-plataformas-2026-12.md`](competencia-plataformas-2026-12.md)).
- Funciones de CRM de empresa grande: pronósticos, territorios, cuotas, cotizaciones complejas por aprobación.
- Módulos nuevos antes de simplificar lo que hay.
- Un agente genérico de propósito general: el agente es de atención y ventas para estos negocios.
- Cobrar por mensaje de WhatsApp o revender mensajes.

---

## 8. Hoja de ruta después de la 0.14.0

La validación con clientes ([`validacion-clientes.md`](validacion-clientes.md)) corre en paralelo con la 0.15.0;
lo que salga ajusta las versiones siguientes.

| Versión | Qué | Mueve |
|---|---|---|
| **0.15.0 — Enfoque** (hecha) | Navegación en seis entradas con Conversaciones primero, lo que no se usa no aparece, Inicio centrado en conversaciones y dinero, primera experiencia de 10 minutos con «aprende de tus chats y de tu web» ([`diseno/enfoque-v3.md`](diseno/enfoque-v3.md)) | Activación, claridad |
| **0.16.0 — Escucha, ve y cobra** (hecho) | Notas de voz transcritas en todos los canales, imágenes (foto de producto y comprobante de pago: avisa al equipo, nunca confirma un pago solo), «instrucción para la IA» dentro de un chat y enlace de pago del pedido en el chat | Chats resueltos, ventas desde conversaciones |
| **0.17.0 — Procedimientos** (hecho) | Instrucciones por secciones de hasta 8.000 caracteres, procedimientos por situación («Cuando… / Haz… / Cuidado con…») que el agente abre solo cuando aplican, guías con condiciones (horario, canal, cliente nuevo o recurrente y quien llega de un anuncio), plantillas por tipo de negocio, procedimientos redactados por la IA desde chats reales, lo que logra cada uno, y **borrador y publicar** con «Antes / Después» y versiones guardadas (adelantado de la 0.18.0: Leadsales ya lo tiene) | Chats resueltos |
| **0.18.0 — Calidad medible** (hecho) | Casos de prueba y simulaciones antes de publicar, historial de versiones con «volver a esta versión», calificación automática de cada conversación con su motivo y temas agrupados con su tendencia | Confianza, chats resueltos |
| **0.19.0 — Bandeja y perfil premium** (hecho) | Atajos de teclado y ⌘K con las acciones del chat, quién está viendo o escribiendo, gestos y acciones rápidas en el celular, «Mejorar» en el editor y resumen al abrir chats largos, perfil con destacados y resumen, datos propuestos desde el chat, deshacer en lugar de confirmar y el chat siguiente precargado | Velocidad del equipo, chats resueltos |
| **0.20.0 — Lo pendiente del enfoque** (hecho) | El último paso de la bienvenida con un código QR para escribirle al agente desde el celular y ver su respuesta en vivo, aviso del menú nuevo para quien usaba la app antes, estrategias sugeridas en cada sección, el paso pendiente de una estrategia dentro de su herramienta, barras del celular del color de la app y arreglos (notas de voz con el modelo local, «Deshacer» de un cierre, cifras en el celular) | Activación, chats resueltos |
| **0.21.0 — Chat en la web** (hecho) | El mismo agente atiende en una burbuja de chat dentro del sitio, con lo que el visitante está mirando; la conversación entra a la bandeja como el canal «Web»; seguir por WhatsApp, dejar WhatsApp o correo, apertura cuando el comprador duda y la estrategia «Atiende en tu web con tu agente». Funciona igual en sitios sin tienda ([`diseno/chat-web.md`](diseno/chat-web.md)) | Chats resueltos, leads de sitios de servicios, ventas desde conversaciones |
| **0.22.0 — Acciones y revisor** (`docs/diseno/acciones-revisor.md`) | Acciones propias hacia los sistemas del cliente: el dueño define una llamada (consultar o crear algo en su sistema: un envío, una reserva, un saldo), con sus campos, cuándo usarla y una prueba; las que cambian algo piden la confirmación del cliente en el chat y quedan registradas. Revisor en temas delicados: reclamos, devoluciones y reembolsos, amenazas legales, salud y los temas que marque el negocio dejan la respuesta del agente como borrador para que una persona la apruebe, con un tiempo máximo y aviso | Chats resueltos, confianza |
| **0.23.0 — Varios agentes por función** | Agentes con nombre, instrucciones, procedimientos y habilidades propias (ventas, soporte, cobranza); reglas de a quién va cada chat (canal, número, anuncio, tema detectado), paso de un agente a otro con el contexto y los resultados de cada uno ([`diseno/varios-agentes.md`](diseno/varios-agentes.md)) | Chats resueltos, ventas desde conversaciones |
| **0.24.0 — El agente ordena el chat** (hecho) | Cuando responde solo, pone etiquetas de una lista, guarda datos del contacto en los campos que el dueño creó (talla, barrio…), deja una nota interna y cierra el chat cuando cumplió su objetivo; nunca crea etiquetas ni campos ni pisa lo que puso una persona (inteligencia.md §6.19). Idea tomada de Callbell (competencia.md §2); pasar el chat a un equipo espera a los equipos de personas | Velocidad del equipo, chats resueltos |
| **0.35.0 — Llamadas de WhatsApp** (`docs/diseno/llamadas-whatsapp.md`) | El cliente toca «Llamar» en el chat de WhatsApp y una persona del equipo contesta desde la bandeja, en el navegador; la llamada queda en la historia del chat y cuenta en las ventas desde conversaciones. Solo con la API oficial (Cloud API Calling de Meta; las llamadas que hace el cliente son gratis), sin grabación ni transcripción y sin IA por voz. Pide el límite de 2.000 destinatarios al día. Devolver la llamada con permiso del cliente va después | Ventas desde conversaciones, chats resueltos |
| **0.36.0 — Devolver la llamada** (`docs/diseno/llamadas-whatsapp.md` §3.2) | Una persona del equipo llama desde el chat a quien le dio permiso (el temporal de quien acaba de llamar o «¿Te podemos llamar?»), con el costo por minuto a la vista antes de llamar; una llamada para vender respeta el horario legal, los domingos, los festivos y la frecuencia, como un mensaje de marketing. «Llamar por WhatsApp» en las plantillas, el botón flotante y el chat de la web. Sin grabación y sin IA por voz: la IA nunca llama | Ventas desde conversaciones |
| **0.87.0 a 0.96.0** ([`competencia-plataformas-2026-12.md`](competencia-plataformas-2026-12.md)) | El agente le pregunta a tu equipo y vuelve con la respuesta · el equipo en orden · se entiende y se mantiene solo · se conecta con lo que ya usas · casos, PQR y centro de ayuda · la venta se cierra en el chat · reglas que esperan · para la agencia · en cualquier web · el correo que entra | Ventas desde conversaciones, chats resueltos, activación |
| **Después** | Lo que salga de la validación con clientes y de lo que mida «ventas desde conversaciones» | — |

El análisis del agente frente a la competencia que respalda las versiones 0.16.0 a 0.18.0 está en competencia.md §2
(«Agentes con IA para atención y ventas»), y el de la experiencia (interfaz, primera vez, bandeja y resultados), con
la versión de cada recomendación, en [`competencia-experiencia.md`](competencia-experiencia.md).

---

## 9. Riesgos

| Riesgo | Cómo lo vigilamos |
|---|---|
| El agente de Meta mejora rápido y es gratis | Diferenciarnos en lo que Meta no tiene (§4); integrarnos a lo que Meta abra en vez de competir con eso |
| La validación muestra que el valor está en otra parte (por ejemplo, la medición de anuncios) | Revisar esta decisión (§10) antes de la 0.16.0 |
| Esconder módulos hace que se usen menos | Medir estrategias activas por cuenta antes y después de la 0.15.0; todo sigue a un clic desde Estrategias y ⌘K |
| Los clientes actuales se pierden con el menú nuevo | Las URL no cambian, los enlaces de antes siguen sirviendo y el cambio se avisa en la app |
| Costo de la IA por cliente | Modelo económico donde alcanza, caché y topes por plan (ya existen) |

---

## 10. Cuándo revisar esta decisión

Después de la primera ronda de validación (8 a 10 negocios). Se mantiene si al menos 6 de cada 10 ponen «atender y
vender por WhatsApp» entre las tres cosas con las que se quedarían. Se cambia el centro si la mayoría elige otra
cosa; por ejemplo, si gana «saber qué anuncio vende», la entrada pasa a ser datos y medición, y las conversaciones
quedan como el segundo paso. Cada cambio se anota aquí y en `CHANGELOG.md` con el motivo.
