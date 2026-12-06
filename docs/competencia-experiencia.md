# Competencia: interfaz, experiencia y lo que se siente premium (diciembre de 2026)

> Complementa [`competencia.md`](competencia.md) (que ya cubre límites y procedimientos de los agentes) y aplica la
> orientación de [`estrategia.md`](estrategia.md). Cada recomendación de §3 lleva la versión donde se construye.
> Aquí solo va la
> **experiencia**: qué se ve primero, cómo se actúa, cómo se explica el valor y cómo se gana la confianza.
> Fuentes: centros de ayuda, notas de versión y blogs oficiales, leídos el 6 de diciembre de 2026. Cuando algo solo
> aparece en una fuente de terceros o no se pudo abrir, se dice. **No se describen pantallas que no estén documentadas.**
> Esfuerzo: **S** = días; **M** = una o dos semanas; **L** = más de dos semanas, para un equipo pequeño.

---

## 1. Resumen

1. Lo premium no es el adorno: es que **cada número se puede abrir** y muestra los chats o pedidos que lo forman (Gorgias, Fin, Rep AI).
2. La IA nunca cambia nada sola: **propone, muestra el antes y el después, y espera un clic** (Fin Operator, Wati, Kommo, Shopify, Leadsales).
3. El agente se trata como un empleado: **se entrena con práctica** (elegir la mejor respuesta), se revisa con un checklist de primera semana y avisa cuando lo necesita (Shopify, Gorgias, Meta).
4. El Inicio de los mejores dice **qué pasó mientras no estabas y qué necesita atención** antes que cualquier gráfica (Meta «morning briefing», Klaviyo alertas arriba, Gorgias Gaia Hub).
5. El dinero se muestra **con su regla a la vista**: total frente a atribuido, ventana de días y comparación con un grupo base (Klaviyo, Gorgias, Rep AI).
6. La bandeja premium es **de teclado y de pulgar**: J/K, ⌘K con acciones del chat, deslizar en el celular, acciones desde el aviso (Intercom, Chatwoot, Shopify Inbox, Front).
7. Lo que ya tenemos está a la altura en el estudio del agente («Te pregunta», «Para ordenar» con Antes/Después, la barra de la IA en el chat, «Según: …»).
8. **Lo que más nos falta:** abrir cada cifra hasta los chats, un resumen diario para el dueño, atajos y presencia en la bandeja, y probar al agente **antes** de que Meta termine de conectar WhatsApp.
9. **Riesgo directo en LATAM:** Leadsales ya tiene borrador y publicación con lista de cambios, prueba con el borrador e instrucción de 500 caracteres dentro del chat. Conviene adelantar «borrador y publicar» de la 0.18.0 a la 0.17.0.
10. Casi todo lo recomendado es S o M y reutiliza datos que ya existen (`ai_agent_turns`, ventas atribuidas, «Lo que recuerda la IA»).

**Lo que ya tenemos y no hace falta copiar** (según `docs/modulos.md` M11 y `docs/diseno/rediseno-v2.md` §7): barra de
la IA con «Tomar el chat» y «Devolver a la IA»; «Necesitan a una persona» con el tiempo de espera en naranja; envío
optimista («Enviando…»); ⌘K con contactos y «Preguntar a la IA»; ⌘J; modo oscuro; PWA con push; fuentes «Según: …» en
las pruebas; «Te pregunta», «Para ordenar» y «Antes de guardar, revisa que no choque». Son equivalentes a lo mejor que
documentan Intercom, Kommo y Gorgias.

---

## 2. Patrones por área

### 2.1 Inicio / panel principal

**Patrones que vale la pena copiar**

- **Lo urgente primero, el dinero después.** Klaviyo abre el Inicio con una tarjeta de alertas (pagos fallidos, caídas
  de eventos, entregas) y luego el resumen de negocio con ingreso total y atribuido frente al periodo anterior, por
  canal y por fuente ([Klaviyo, ayuda, act. 29-10-2026](https://help.klaviyo.com/hc/en-us/articles/115005076707);
  [Klaviyo, novedades](https://www.klaviyo.com/product/whats-new/redesigned-homepage-dashboard)).
  - **Para nosotros (0.15.0):** el bloque «Tus conversaciones hoy» ya va primero. Que su primera línea sea lo que espera a
    una persona y, si hay un problema que frena ventas (WhatsApp desconectado, plantillas rechazadas, saldo de IA), una
    franja de alerta encima de todo.

- **El resumen de lo que pasó mientras no estabas.** Meta anunció que su Business Agent entrega un «morning briefing»
  de los chats de la noche y conclusiones sobre los hilos, primero en la app de WhatsApp Business, Instagram,
  Messenger y Meta Business Suite ([Meta, 3-6-2026](https://about.fb.com/news/2026/06/meta-business-agent/)).
  - **Para nosotros (0.15.0, M):** un bloque «Mientras no estabas» en el Inicio (chats que atendió la IA desde el último
    ingreso, cuántos resolvió sola, ventas y quién espera). El mismo texto, por WhatsApp o correo cada mañana, con los
    canales de «Mis avisos». Solo hechos calculados (principio 6).

- **Pocas sugerencias, descartables con motivo.** Shopify muestra en el Inicio como máximo 5 tarjetas de Sidekick; al
  tocar una se abre una conversación con un plan; se descartan con la X y, si se quiere, se dice por qué para
  personalizar las siguientes ([Shopify, ayuda](https://help.shopify.com/en/manual/ai-powered-tools/sidekick/pulse)).
  Las cifras del Inicio de Shopify se personalizan por persona ([Shopify, ayuda](https://help.shopify.com/en/manual/shopify-admin/shopify-home)).
  - **Para nosotros (0.15.0, S):** «Para hoy» ya tiene máximo 5. Sumar «No me sirve» con un motivo de un toque (ya lo
    hice, no aplica, ahora no) y no volver a mostrar lo descartado en 30 días.

- **Un «hub» que dice dónde estás y qué cambió.** Gorgias lanzó Gaia Hub como su nueva página de inicio: dónde está el
  soporte, qué cambió y qué necesita atención ([Gorgias, novedades](https://updates.gorgias.com/labels/improvement,new-feature);
  [Gorgias, Gaia](https://docs.gorgias.com/en-US/gaia-explained-6646561)). El detalle de la pantalla (tasa de
  automatización, costo ahorrado y CSAT arriba con una caja de pregunta) solo aparece en una reseña de terceros
  ([eesel](https://www.eesel.ai/blog/gorgias-gaia)); no se pudo confirmar en una fuente oficial.

- **El tablero en vivo del equipo.** El Dashboard de respond.io abre por defecto al ingresar y lista los contactos con
  conversación abierta ordenados de mayor a menor tiempo abierto, con su responsable; el equipo con su estado; y
  sugerencias de contactos duplicados para unir o descartar ([respond.io, ayuda](https://respond.io/help/dashboard-reporting/dashboard.md)).
  - **Para nosotros (0.15.0, S):** en «Tus conversaciones hoy», los 3 chats que más llevan esperando a una persona con
    su tiempo y «Atender». Para el dueño con equipo, quién está disponible.

- **Una prioridad diaria en el celular.** HubSpot presentó (Spotlight de otoño 2026) un nuevo inicio móvil para ventas
  con «una vista priorizada de lo que debe pasar cada día» y el siguiente paso a un toque, y un inicio rediseñado para
  manejar a todos sus agentes ([HubSpot Spotlight](https://www.hubspot.com/spotlight)).
  - **Para nosotros (0.15.0):** en el celular, el Inicio debe caber en una pantalla: la cifra del mes, cuántos esperan y
    el primer pendiente con su botón.

- **Menos cajas, más jerarquía.** El rediseño del admin de Shopify (septiembre de 2026) quitó contenedores
  innecesarios, hace que cada página «empiece por lo que más importa», deja Sidekick flotante abajo en todas las
  páginas (lo corto ahí, lo largo en un panel lateral) y fija cinco principios: foco, actuar sobre el objeto, menos
  capas, personalidad y espacio para la IA ([Shopify, blog](https://www.shopify.com/blog/admin-new-look);
  [Shopify, changelog](https://changelog.shopify.com/posts/see-the-shopify-admin-s-new-look)). Hay quejas de comerciantes
  porque las cifras quedaron en una franja pequeña arriba ([Comunidad Shopify](https://community.shopify.com/t/admin-splash-page-keeps-getting-worse/637390)).
  - **Para nosotros:** lección doble. Quitar marcos, pero **no esconder la cifra del dinero**: es la prueba del valor.

**No documentado:** Front no describe una página de inicio propia; Kommo documenta un tablero de widgets que guarda
estadísticas de hasta 65 días ([Kommo, ayuda](https://support.kommo.com/docs/manage-your-dashboard)), sin más detalle
de diseño.

---

### 2.2 Bandeja

**Lista y navegación**

- **Atajos de una letra y ⌘K con las acciones del chat.** En Intercom, ⌘K abre las acciones (responder, nota, macro,
  posponer, cerrar); J y K pasan al chat anterior y siguiente; L cambia entre tabla y chat; A asigna; las opciones
  dependen de los permisos ([Intercom, ⌘K](https://www.intercom.com/help/en/articles/6272267-how-to-use-command-k-in-the-inbox);
  [Intercom, la bandeja](https://www.intercom.com/help/en/articles/6258745-the-help-desk-explained)). Chatwoot abre su
  barra de comandos desde cualquier lugar, ajusta lo que sugiere a la pantalla y lista los atajos con ⌘/ (resolver,
  reabrir, posponer, J/K) ([Chatwoot, barra](https://www.chatwoot.com/hc/user-guide/articles/1677697180-working-with-command-bar);
  [Chatwoot, atajos](https://www.chatwoot.com/features/keyboard-shortcuts)).
  - **Hoy:** la bandeja no tiene atajos propios (solo Enter para enviar y los «g x» del menú).
  - **Para nosotros (0.16.0, S):** J/K, A (asignármelo), T (tomar el chat), I (devolver a la IA), E (cerrar), S (en
    espera), / (respuestas rápidas, ya existe), ⌘J (IA) y ? (lista). Con el chat abierto, ⌘K muestra primero las
    acciones de ese chat.

- **Presencia de compañeros en la lista.** Intercom muestra hasta tres avatares de quién está viendo cada fila, con
  «+N» ([Intercom](https://www.intercom.com/help/en/articles/6258745-the-help-desk-explained)). Front muestra en vivo
  cuando un compañero está respondiendo un mensaje para evitar respuestas dobles, y permite borradores compartidos para
  pedir opinión antes de enviar ([Front, colisiones](https://help.front.com/en/articles/2403);
  [Front, borradores](https://help.front.com/en/articles/2216)).
  - **Para nosotros (0.16.0, M):** «Ana está viendo» / «Ana está escribiendo» en la fila y en el chat, por Reverb (ya hay
    presencia en Redis para «Disponible»). En WhatsApp compartido, la respuesta doble es el error más visible.

- **Plazos de respuesta que se ven y ordenan.** Intercom pinta el reloj de cada conversación en gris (más de 5 min),
  naranja (menos de 5) y rojo (vencido), y desde abril de 2026 ordena por cada tipo de plazo
  ([Intercom, SLA](https://www.intercom.com/help/en/articles/6546152-set-slas-for-conversations-and-tickets);
  [Intercom, cambios](https://www.intercom.com/changes/en/135956-find-urgent-conversations-faster-with-sla-based-sorting)).
  - **Hoy:** ya mostramos cuánto lleva esperando a una persona (naranja desde 15 min). **Después:** meta propia por
    negocio y ordenar por «más urgente».

**El chat y la IA dentro del chat**

- **Tarjeta del agente en cada chat (LATAM).** En Leadsales, el ícono de destellos del editor abre la tarjeta «Lead
  Agent» con un interruptor por chat; «Responder yo» escribe sin apagar el agente y «Reanudar agente» vuelve al modo
  automático; «Guiar al agente» acepta una instrucción de hasta 500 caracteres que aplica en la siguiente respuesta y
  el cliente no ve. Si tarda 45 segundos aparece «Lead Agent no respondió» con «Tomar conversación»; si está apagado,
  dice el motivo con un botón para resolverlo ([Leadsales, ayuda](https://leadsales.io/docs/lead-agent-en-el-chat/)).
  - **Para nosotros (0.16.0, S):** la instrucción dentro del chat ya está en el plan. Sumar el estado «La IA no
    respondió» con «Tomar el chat» y, cuando la IA no atiende un chat, el motivo con su botón (sin saldo, canal
    desconectado, contacto personal…).

- **Copiloto para la persona, con fuentes y «agregar al editor».** El Copilot de Intercom responde con las fuentes
  debajo, marca en amarillo las internas y avisa antes de pasarlas al editor; «Add to composer» inserta la respuesta y
  permite ajustar tono o largo ([Intercom, Copilot](https://www.intercom.com/help/en/articles/8587194-how-to-use-copilot)).
  Front pone Copilot junto a la barra de comentarios, deja guardar indicaciones frecuentes como «skills» fijadas arriba
  y muestra qué fuentes usó ([Front, Copilot](https://help.front.com/en/articles/4848832)). Kommo pone la sugerencia
  arriba del editor con enlaces a sus fuentes y «Add as a draft»; también se pide sobre un mensaje concreto
  ([Kommo, sugerencias](https://support.kommo.com/docs/work-with-ai-suggestions)).
  - **Hoy:** «Sugerir con IA» con «Enviar / Editar / Descartar». **Para nosotros (0.16.0, S):** mostrar «Según: …»
    también en la sugerencia de la bandeja (como en las pruebas) y pedir sugerencia sobre un mensaje concreto.

- **Herramientas de redacción en el editor.** Intercom: ampliar notas cortas, cambiar tono, corregir y traducir, con
  aceptar, deshacer o reintentar; resumen del chat como nota con ⌘J ([Intercom, IA en la bandeja](https://www.intercom.com/help/en/articles/6955446-fin-ai-copilot-for-help-desk)).
  respond.io trae cuatro indicaciones por defecto y cuatro propias, con tonos profesional, amigable, empático y directo
  ([respond.io, ajustes](https://help.respond.io/workspace-settings/workspace-setting-respond-ai)). Kommo reescribe por
  tono o largo y resume como nota ([Kommo, reescritor](https://support.kommo.com/docs/ai-rewriter);
  [Kommo, resumen](https://support.kommo.com/docs/conversation-summary)). Leadsales resume un chat de días atrás para
  que otro vendedor lo retome y sugiere respuestas en tres tonos ([Leadsales, blog](https://leadsales.io/blog/leadsales-que-es/)).
  - **Para nosotros (0.16.0, S):** en el editor, «Mejorar»: más cercano, más corto, corregir. Al abrir un chat con más
    de N mensajes o que cambió de dueño, un resumen de dos líneas arriba (ya existe `handoff_summary` para traspasos).

- **Vender sin salir del chat.** Shopify Inbox: ícono de etiqueta para buscar y mandar productos (en gris si no están
  publicados, insignia amarilla de agotado), ícono de descuento para compartir un código que se aplica al tocarlo, y el
  subtotal y las unidades del carrito activo en la cabecera del chat ([Shopify Inbox, ayuda](https://help.shopify.com/en/manual/inbox/conversations)).
  Gorgias cancela y reembolsa pedidos desde la barra lateral, con cantidades, envío y motivo ([Gorgias, acciones](https://docs.gorgias.com/en-US/shopify-actions-461552)).
  - **Hoy:** producto, carrito, enlace de pago y cupón desde el chat. **Para nosotros (0.16.0, S):** el carrito activo
    en la cabecera y la insignia de agotado en el selector. El estado del enlace de pago (enviado, abierto, pagado) en
    la burbuja.

**Celular y avisos**

- Shopify Inbox: deslizar a la derecha para cerrar o asignar; en el celular se pueden mandar hasta tres productos
  ([Shopify Inbox](https://help.shopify.com/en/manual/inbox/conversations)). respond.io: mantener presionado un mensaje
  → «Responder con AI Assist» ([respond.io, changelog](https://roadmap.respond.io/changelog/elevate-your-messaging-game-ai-assist-and-direct-replies-is-now-on-mobile)).
  Front: desde el aviso se comenta, se marca como leído o se archiva; los avisos se configuran en el escritorio
  ([Front, app móvil](https://help.front.com/t/k929qt)).
  - **Para nosotros (0.16.0, M):** deslizar para cerrar o asignármelo; mantener presionado → «Sugerir con IA»; en el push
    (Android admite acciones), «Tomar» y «Ver».

**No documentado o débil:** atajos y app móvil de Missive (solo una crítica de un competidor:
[eesel](https://www.eesel.ai/blog/best-ai-for-missive)); en Trengo solo hay material de mercadeo
([Trengo](https://trengo.com/lp/home-lp)). Zendesk cambió en 2026 su «auto assist» para que no reemplace el editor y
las sugerencias aparezcan de a poco ([Zendesk, 27-5 a 24-7-2026](https://support.zendesk.com/hc/en-us/articles/10469718279450-Announcing-an-optimized-auto-assist-composer-experience-in-the-Agent-Workspace)):
señal de que **la sugerencia no debe tapar el editor** (nuestra tarjeta va arriba del editor; mantenerlo así).

---

### 2.3 Estudio del agente con IA

**Patrones que hacen sentir que es «un empleado» y que se puede confiar**

- **Un ciclo con nombre: entrenar, probar, publicar, analizar.** Intercom ordenó Fin en Train, Test, Deploy y Analyze
  desde marzo de 2025 ([Intercom, cambios](https://www.intercom.com/changes/en/86405-set-up-and-optimize-fin-easily-with-a-more-intuitive-fin-navigation));
  Gorgias enseña el mismo ciclo por tipo de conversación ([Gorgias](https://docs.gorgias.com/en-US/navigate-ai-agent-from-setup-to-going-live-1993179)).
  - **Hoy:** las siete secciones de la 0.14.0 ya cubren esto. No hace falta renombrar.

- **Entrenar con práctica, no con formularios.** Shopify Inbox genera escenarios desde el catálogo y la personalidad;
  por cada uno se elige «Prefer this response» o «Write response instead» y se termina con «Finish training». En los
  chats reales se califica con pulgar arriba o abajo o se sugiere otra respuesta. El entrenamiento propone una
  personalidad nueva que se compara lado a lado («Compare») y nunca se aplica sola
  ([Shopify, entrenar](https://help.shopify.com/en/manual/inbox/training-your-agent);
  [Shopify, personalidad](https://help.shopify.com/en/manual/inbox/agent-persona)).
  - **Para nosotros (0.15.0, M):** el paso «Pruébalo» de la primera vez y la sección «Pruébalo» del estudio: tres
    preguntas reales del negocio, la respuesta del agente y dos salidas: «Así está bien» o «Yo lo diría así» (queda
    como regla, con la revisión de choques que ya existe).

- **Borrador, publicar y ver qué cambió.** Leadsales guarda los cambios del Lead Agent en un borrador; el agente sigue
  con lo publicado; al publicar muestra cada cambio con el valor anterior y el nuevo; «Descartar cambios» vuelve atrás;
  la prueba usa el borrador y dice «No incluye tus cambios en:» lo que aún usa lo publicado
  ([Leadsales, configurar](https://leadsales.io/docs/configurar-lead-agent/)). En respond.io, al publicar ya no hay
  borrador al que volver ([respond.io](https://respond.io/help/ai-agents/getting-started-with-ai-agents)): es un hueco
  que Leadsales sí cubre.
  - **Para nosotros (0.17.0, M):** adelantar de la 0.18.0 el «borrador y publicar» para instrucciones, procedimientos y
    personalidad. Las versiones con historial pueden quedar en la 0.18.0.

- **Revisar la configuración antes de publicar.** El botón «Review» de respond.io marca referencias inválidas, acciones
  mal configuradas e instrucciones que chocan, y «Apply fixes» aplica las correcciones; el chat de prueba muestra las
  acciones que se dispararon ([respond.io](https://respond.io/help/ai-agents/getting-started-with-ai-agents)).
  - **Para nosotros (0.17.0, M):** «Revisar» sobre instrucciones por secciones y procedimientos (ya revisamos choques al
    guardar reglas).

- **Pruebas que se guardan y se juzgan solas.** Intercom distingue cuatro pruebas: Evals (conversaciones completas,
  pasa o falla con un juez de IA, se repiten como suite), Simulations (un procedimiento, criterio de éxito escrito en
  una frase, «Run all»), Batch tests (hasta 50 preguntas, se califican Good, Acceptable o Poor con la causa) y Previews
  (manuales). Desde el 5 de noviembre de 2026 las Evals reemplazan a las Batch tests en espacios nuevos
  ([Intercom, comparación](https://www.intercom.com/help/en/articles/14077180-evals-vs-simulations-vs-batch-tests-vs-previews);
  [Intercom, simulaciones](https://www.intercom.com/help/en/articles/12599517-run-simulations-for-fin-procedures)).
  El Copilot de respond.io escribe casos de prueba, los corre y dice cuáles pasaron
  ([respond.io, Copilot](https://respond.io/help/quick-start/using-copilot)).
  - **Para nosotros (0.18.0, M):** «Casos de prueba» guardados con una frase de éxito en palabras («pide la ciudad antes
    de dar el costo del envío»), «Correr todos» antes de publicar y casos sugeridos por la IA desde la ficha y los chats
    reales.

- **Ver por qué respondió así.** Intercom: «Improve answer» abre las fuentes usadas
  ([Intercom, depurar](https://www.intercom.com/help/en/articles/8403222-debug-fin-ai-agent-answers)) y Fin Operator
  responde «¿por qué respondió mal en este chat?» con trazas, fuentes y herramientas
  ([Intercom, Operator](https://www.intercom.com/help/en/articles/14707480-use-fin-operator-for-conversation-debugging)).
  Gorgias: panel «AI Feedback» en el ticket, con «Sources used» para calificar cada fuente y «Was something missing?»
  para agregar la que faltó ([Gorgias, feedback](https://docs.gorgias.com/en-US/coach-ai-agent-and-give-feedback-500892)).
  - **Hoy:** «Según: …» y «Corregir y enseñar». **Después (S):** calificar cada fuente usada y «Faltó esto».

- **Propone, tú apruebas, con diferencias.** Fin Operator nunca edita en vivo: crea una propuesta; lo nuevo se ve
  completo, los cambios como diferencia y los borrados piden confirmar; se aprueba, edita, rechaza o se guarda para
  después ([Intercom, Operator](https://www.intercom.com/help/en/articles/14707477-use-fin-operator-for-knowledge-base-management)).
  - **Hoy:** «Para ordenar» con Antes/Después ya es equivalente. Mantener.

- **Oportunidades de mejora con tipo.** HubSpot lista «coaching opportunities» de tipo Knowledge, Handoff, Action o
  Experience, con estado y fecha, y resalta en rojo el mensaje que el agente no supo responder
  ([HubSpot, ayuda](https://knowledge.hubspot.com/customer-agent/analyze-your-customer-agents-performance)).
  - **Para nosotros (0.18.0, S):** cuando llegue la calificación de cada chat, sumar «Experiencia» como tipo dentro de
    «Por revisar», con el mensaje marcado.

- **Números por habilidad.** Gorgias muestra por cada skill el volumen, la tasa de traspaso y el CSAT, y un panel de
  intenciones con volumen y traspaso ([Gorgias](https://docs.gorgias.com/en-US/navigate-ai-agent-from-setup-to-going-live-1993179)).
  - **Para nosotros (0.17.0, S):** cada procedimiento muestra cuántos chats lo usaron, cuántos pasó a una persona y las
    ventas que salieron.

- **Estructura simple de reglas.** Kommo define cada acción con CUANDO (hasta 5 condiciones), HAZ (responder más hasta 5
  pasos) y «Más» para los casos raros; personalidad de hasta 1.500 caracteres; tono casual, amigable o profesional;
  largo corto, medio o largo; espera de 600 s antes de responder para juntar mensajes
  ([Kommo, agente](https://support.kommo.com/docs/ai-agent-manual-setup)).
  - **Para nosotros (0.17.0):** los procedimientos por situación pueden presentarse como «Cuando… / Haz… / Cuidado con…»,
    que se lee como una instrucción a un empleado.

- **Un copiloto para configurar.** El Copilot de respond.io arma el agente desde una descripción y la web guardada,
  propone y se aplica con «Apply»; no publica por su cuenta ([respond.io, Copilot](https://respond.io/help/quick-start/using-copilot)).
  Shopify permite «Refine with Sidekick» sobre la personalidad ([Shopify](https://help.shopify.com/en/manual/inbox/agent-persona)).
  - **Después:** que «Pregúntale a la IA» (⌘J) proponga cambios al agente como propuestas de «Por revisar».

**No documentado:** el detalle del panel de Customer Agent de Klaviyo (dice que se ven las ventas generadas por la IA y
los vacíos de información, sin describir la pantalla: [Klaviyo, blog](https://www.klaviyo.com/uk/blog/introducing-klaviyo-ai-customer-agent));
la configuración de Manychat AI para Instagram (ayuda separada, no revisada a fondo:
[Manychat, ayuda](https://help.manychat.com/hc/en-us/articles/14281187288860)). No se confirmó que el Lead Agent de
Leadsales aprenda solo del historial de chats (`docs/competencia.md` lo afirma; la documentación revisada no lo dice).

---

### 2.4 Perfil del cliente / CRM simple

- **Destacados arriba, acciones junto al nombre.** Attio rediseñó su ficha el 28 de mayo de 2026: nombre, datos clave y
  acciones principales juntos arriba a la izquierda; los eventos de automatización plegados por defecto para que
  resalte lo importante ([Attio, changelog](https://attio.com/changelog/2026/record-page-redesign)). Su sección
  «Highlights» muestra hasta seis datos como widgets ([Attio, ayuda](https://attio.com/help/reference/attio-101/attios-data-model/understanding-records)).
  - **Para nosotros (0.16.0, M):** «Destacados» con seis datos fijos por tipo de negocio (tienda: valor total, última
    compra, próxima compra esperada, riesgo, puntos, de dónde llegó; servicios: etapa, valor, próxima cita, temperatura,
    origen, último contacto), **iguales** en el perfil y al lado del chat. Los eventos de sistema del chat y de la línea
    de tiempo, plegados.

- **Resumen generado con «regenerar».** HubSpot pone una tarjeta de resumen de Breeze en el centro o al lado; no se
  edita; se regenera con un ícono y se puede seguir preguntando ([HubSpot, resumen](https://knowledge.hubspot.com/records/summarize-records)).
  - **Para nosotros (0.16.0, S):** tres líneas arriba del perfil («Compra cada 40 días, la última hace 52; prefiere
    contraentrega; preguntó por tallas el martes»), con «Regenerar» y armadas solo con hechos.

- **Predicciones en la ficha.** Klaviyo muestra en «Metrics and insights» el CLV total (histórico más previsto a un
  año), la probabilidad de abandono y la fecha esperada del próximo pedido; aparece cuando hay suficientes clientes con
  pedidos ([Klaviyo, predicciones](https://help.klaviyo.com/hc/en-us/articles/360020919731)).
  - **Hoy:** ya mostramos riesgo y predicciones. **Para nosotros:** usar fechas en palabras («en unos 10 días»), no
    porcentajes sueltos.

- **Contexto de otras conversaciones.** La barra de Intercom muestra las 3 conversaciones recientes (hasta 20), las
  similares (mismos mensajes, últimos seis meses) y posibles duplicados por teléfono, WhatsApp o correo con «Merge»
  ([Intercom](https://www.intercom.com/help/en/articles/6258745-the-help-desk-explained)).
  - **Después (M):** «Chats parecidos» resueltos por el equipo, como ayuda al responder.

- **Completar datos desde el chat, con aprobación.** El Copilot de Kommo revisa chats, correos, notas y **audios** para
  proponer valores de campos vacíos (nombre, correo, teléfono); los cambios requieren aprobación y se agrupan en una
  confirmación ([Kommo, Copilot, act. 30-11-2026](https://support.kommo.com/docs/set-up-and-use-kommo-copilot)).
  - **Para nosotros (0.16.0, M):** con las notas de voz transcritas, proponer nombre, ciudad, correo o dirección al lado
    del chat con «Guardar» de un clic. Va junto a «Lo que recuerda la IA».

- **La barra se acomoda.** Gorgias permite ordenar los widgets de la barra arrastrando y crear widgets propios; las notas
  internas se ven en todos los canales ([Gorgias, barra](https://gorgias.com/product/customer-sidebar)).
  - **Después:** ordenar o plegar bloques del perfil al lado del chat por persona.

- **Historial completo en la ficha.** Kommo guarda en cada lead el historial de comunicaciones, tareas, notas y cambios
  ([Kommo, ayuda](https://support.kommo.com/docs/lead-profiles)). Sin más detalle de diseño documentado.

---

### 2.5 Resultados y reportes

- **Total frente a atribuido.** Klaviyo separa ingreso total (todo lo del periodo) e ingreso atribuido (solo lo ligado a
  sus mensajes), lo compara con el periodo anterior y lo abre por canal y fuente; la lista de mejores flujos muestra
  hasta 10 con su cambio en porcentaje ([Klaviyo, ayuda](https://help.klaviyo.com/hc/en-us/articles/115005076707)).
  - **Para nosotros (0.15.0, S):** «Ventas desde conversaciones» junto a «Ventas totales del mes» y el porcentaje.

- **La regla de atribución, a la vista y honesta.** Gorgias unificó en 3 días la ventana de atribución porque «la
  mayoría de las conversiones pasan en los primeros 3 días» ([Gorgias, novedades](https://updates.gorgias.com/publications/new-attribution-window-for-shopping-assistant-and-revenue-report)).
  Su propio estudio dice que la atribución es asociativa, no prueba de causa, y que cerca del 80 % del ingreso influido
  viene de la señal más débil ([Gorgias, investigación](https://www.gorgias.com/research/ai-shopping-assistants-are-now-officially-influencing-sales)).
  Rep AI compara la conversión de quienes chatean con el tráfico sin IA y cada tarjeta tiene «See conversations»
  ([Rep AI, ayuda](https://help.hellorep.ai/hc/en-us/articles/29213973372050-Understanding-Your-Sales-Analytics-Dashboard-Track-AI-Driven-Revenue-and-Conversions);
  la página no se pudo abrir directamente, el dato viene del índice del buscador).
  - **Para nosotros (0.15.0, S):** bajo cada cifra de dinero, «Cómo lo contamos» en una línea (qué pedidos cuentan y en
    cuántos días). Con grupos de control (ya existen en la Fase 2), mostrar «frente a quienes no recibieron».

- **Abrir cada número.** En Gorgias, un número que se vuelve morado al pasar el puntero abre los hasta 100 tickets que lo
  forman, con los filtros y fechas vigentes; Esc cierra ([Gorgias, ayuda](https://docs.gorgias.com/en-US/review-your-ai-agent-performance-931052)).
  En Fin, cada camino del embudo tiene «View conversations» ([Intercom, rendimiento](https://www.intercom.com/help/en/articles/11390083-check-on-how-fin-is-performing)).
  - **Para nosotros (0.15.0, M):** toda cifra de conversaciones o dinero del Inicio y de Resultados abre una hoja con los
    chats o pedidos que la forman.

- **Embudo de conversaciones.** El panel de Fin muestra un embudo: conversaciones por canal → Fin participó, limitado o
  inactivo → resolvió, pasó por procedimiento, escaló (pedido por el cliente o por reglas) → calificación; con una
  línea de tiempo que alterna cantidades y tasas ([Intercom, rendimiento](https://www.intercom.com/help/en/articles/11390083-check-on-how-fin-is-performing)).
  respond.io parte sus reportes de ciclo de vida por persona o agente de IA y por campaña de anuncios que abren chat
  ([respond.io, analítica](https://respond.io/conversation-analytics)).
  - **Para nosotros (0.15.0 versión corta, S–M; 0.18.0 completa):** «De 120 chats, la IA atendió 90, resolvió 61 sola y
    14 compraron: $2,3 M», con cada paso abrible. En la 0.18.0, el embudo completo con calificación.

- **IA frente a equipo, y por persona.** Gorgias separa «Support Agent» (interacciones automatizadas, tiempo y costo
  ahorrados, primera respuesta) de «Shopping Assistant» (conversión, ventas totales, ingreso por interacción, pedidos
  influidos, productos recomendados) ([Gorgias](https://docs.gorgias.com/en-US/review-your-ai-agent-performance-931052)).
  - **Para nosotros (0.15.0, S):** dos columnas: lo que vendió la IA y lo que vendió el equipo, y «tiempo que te ahorró
    la IA» calculado con chats resueltos sin el equipo por un tiempo medio de atención propio (dato, no estimación libre).

- **Calificar cada conversación sin encuestas, temas y tendencias.** CX Score califica cada chat con motivos en palabras
  y lo separa en solo Fin, Fin con persona y total ([Intercom, CX Score](https://www.intercom.com/help/en/articles/10495092-understand-customer-experience-at-scale-with-the-cx-score)).
  Topics agrupa los chats en temas y subtemas, cada uno con su CX Score; Trends compara cada lunes cada subtema con las
  12 semanas anteriores y explica en palabras las subidas y caídas ([Intercom, Trends](https://www.intercom.com/help/en/articles/11875255-how-to-use-trends-to-spot-shifts-in-your-support-data);
  [Intercom, Insights](https://www.intercom.com/help/en/articles/10576273-how-to-analyze-fin-and-get-insights-from-3-ai-powered-dashboards)).
  - **Para nosotros (0.18.0, L):** ya está en el plan. Sumar «qué cambió esta semana» (tema que sube o baja) al resumen
    semanal que ya existe.

- **Reportes que llegan solos.** Klaviyo manda un «performance digest» semanal o mensual de Customer Hub a los usuarios
  que se elijan, con ingreso atribuido, interacciones de servicio y cuentas activas, y empieza después de la primera
  semana con ingreso atribuido ([Klaviyo, ayuda](https://help.klaviyo.com/hc/en-us/articles/43506836897563)).
  Wati arma «un resumen de la actividad de hoy» a pedido, pero aún no programa reportes
  ([Wati, ayuda, 1-12-2026](https://support.wati.io/en/articles/16527975-how-to-use-ask-and-agents-in-wati-ai)).
  - **Hoy:** resumen semanal y reporte mensual con destinatarios. **Para nosotros (0.15.0, M):** el resumen diario
    corto («Mientras no estabas», §2.1) por WhatsApp, que es donde vive el dueño en LATAM.

**No documentado:** un correo mensual de ahorro o ROI de Fin. Intercom solo publica un método para calcular el ROI de
Copilot con horas ahorradas por encuesta ([Intercom, ROI](https://intercom.com/help/en/articles/9447924-fin-ai-copilot-roi-calculator)).

---

### 2.6 Estrategias, automatizaciones y plantillas

- **Por objetivo, con filtros simples.** La biblioteca de flujos de Klaviyo se arma por objetivo, integración y canal,
  con búsqueda y un filtro de canal; cada objetivo es una tarjeta que crea el flujo
  ([Klaviyo, flujos](https://help.klaviyo.com/hc/en-us/articles/115002774932)). Omnisend filtra por tipo, objetivo
  («Convert Subscribers», «Cross sell») y canal; cada plantilla trae disparador, esperas, mensajes y condiciones de
  salida ([Omnisend, ayuda](https://support.omnisend.com/en/articles/4334766-automations-library)).
  - **Hoy:** el catálogo por objetivo ya existe. Nada que cambiar en la estructura.

- **Lo que falta, marcado en rojo.** En respond.io, «Use Template» crea el flujo en borrador y pide «actualizar los
  pasos resaltados en rojo» ([respond.io, flujos](https://respond.io/help/workflows/workflows-overview)). Kommo trae
  plantillas de Salesbot con el disparador ya elegido ([Kommo, plantillas](https://support.kommo.com/docs/use-salesbot-templates)).
  - **Para nosotros (0.15.0, S):** al abrir la herramienta de una estrategia activada con algo pendiente, el paso que
    falta resaltado con su botón (ya mostramos requisitos en el detalle; llevarlos a la herramienta).

- **Sugerir según dónde estás.** En Wati, «+ New Agent» ofrece «contratar» agentes sugeridos y muestra primero los de la
  página actual (en la bandeja, los de la bandeja); corren con horario y proponen acciones que esperan aprobación, por
  ejemplo «Ready-to-Buy» cada hora propone guardar los contactos con intención de compra como segmento
  ([Wati, ayuda](https://support.wati.io/en/articles/16527975-how-to-use-ask-and-agents-in-wati-ai)). HubSpot permite
  reglas para que un playbook aparezca primero en los registros que cumplen ciertas propiedades
  ([HubSpot, playbooks](https://knowledge.hubspot.com/playbooks/use-playbooks)).
  - **Para nosotros (0.15.0, S):** en Conversaciones, una o dos estrategias que tocan chats (seguimiento de quien dejó
    de responder, recordatorio de pago pendiente); en Clientes, las de recompra. Encaja con «lo que no se usa no
    aparece». **Después (M):** estrategias que trabajan en segundo plano y proponen (como los agentes de Wati).

- **Ranking con su cambio.** Klaviyo ordena hasta 10 flujos por la métrica elegida con su cambio en porcentaje
  ([Klaviyo](https://help.klaviyo.com/hc/en-us/articles/115005076707)). Omnisend dice mostrar el ingreso de cada
  automatización ([Omnisend](https://omnisend.com/features/automation), material de mercadeo).
  - **Para nosotros (0.15.0, S):** en «Tus estrategias» del Inicio, ordenar por dinero del mes con la flecha frente al mes
    anterior.

- **Instalar desde un enlace.** Manychat comparte plantillas con un enlace de instalación que muestra nombre, autor,
  contenido y avisos antes de «Install» ([Manychat, blog](https://manychat.com/blog/new-manychat-templates-for-chatbots)).
  - **Después (M):** para la agencia, «Copiar esta estrategia a otro cliente».

**No documentado:** las «Quick Automations» de Manychat (la página del blog respondió 403); la presentación de playbooks
de HubSpot como «activar con un clic» (son guías para el vendedor, no automatizaciones).

---

### 2.7 Primera vez (onboarding)

- **Un checklist corto con tiempo prometido.** La configuración rápida de Lyro (Tidio) es un checklist: agregar
  conocimiento, recomendar productos, tono, probar y activar canales; promete «en solo 10 minutos»; el botón «Test
  Lyro» está arriba a la derecha en muchas pantallas; el interruptor queda gris si no hay conocimiento; se elige si
  responde siempre o solo cuando no hay personas ([Tidio, ayuda](https://help.tidio.com/hc/en-us/articles/15607494952604-Lyro-a-quick-setup)).
  - **Para nosotros (0.15.0, S):** «Probar el agente» visible en todo el estudio y en el asistente.

- **Crear el agente desde la web y probarlo antes de conectar el canal.** Kommo: «Create my AI agent» con la URL de la
  web o datos del negocio; genera el agente, se prueba en una vista previa que se reinicia, y recién después se conecta
  un canal y se eligen las etapas del embudo donde trabaja ([Kommo, agente](https://support.kommo.com/docs/ai-agent-manual-setup)).
  Shopify crea la personalidad por defecto «a partir del contenido de la tienda» ([Shopify](https://help.shopify.com/en/manual/inbox/agent-persona)).
  - **Para nosotros (0.15.0, M):** en tienda, «Tu agente aprende» y «Pruébalo» pueden correr **mientras** Meta termina de
    conectar WhatsApp (o antes). El dueño ve valor sin esperar. En servicios sin web, aprender de la ficha escrita.

- **Aprender de los chats pasados, con control de audiencia.** El agente de Meta en la app de WhatsApp Business se
  activa en tres pasos (Herramientas → Meta Business Agent; entrenar con chats pasados y, si se quiere, web o catálogo;
  probar y activar); aprende de la página de Facebook, los chats y la web; se reescribe una respuesta para enseñarle;
  se elige a quién responde: a todos, solo a clientes nuevos o solo a quienes llegan de anuncios; avisa cuando hace
  falta el dueño ([WhatsApp Business](https://whatsappbusiness.com/products/business-app-ai-agent/)).
  - **Hoy:** ya tenemos «a todos o solo a los nuevos». **Para nosotros (0.16.0, S):** sumar «solo a quienes llegan de un
    anuncio» (ya sabemos si un chat vino de un anuncio).

- **Plantillas de agente por rol.** respond.io ofrece Receptionist, Sales Agent y Support Agent; cada una trae
  instrucciones, fuentes sugeridas y acciones; el agente nace inactivo ([respond.io](https://respond.io/help/ai-agents/getting-started-with-ai-agents)).
  - **Para nosotros (0.15.0, S):** que el paso «Tu agente aprende» arranque con la plantilla de la vertical (vendedor de
    tienda, recepcionista de servicios) y diga qué conviene darle.

- **Comprobar con una acción real al final.** Fin para ecommerce importa productos, páginas y artículos de Shopify con un
  clic, deja procedimientos en borrador para revisar y «Set live», y termina pidiendo que se le pida a Fin agregar un
  producto al carrito para confirmar la conexión ([Intercom, Fin para ecommerce](https://www.intercom.com/help/en/articles/14420740-fin-for-ecommerce-new-customer-setup)).
  - **Para nosotros (0.15.0, S):** el último paso muestra un QR y un enlace a tu propio WhatsApp con un mensaje de prueba
    («Hola, ¿tienen envío a Medellín?») y la pantalla enseña en vivo el chat que entra y la respuesta del agente. Es el
    momento «ya funciona».

- **Saber cuándo ya estás listo.** Gorgias define «estás funcionando cuando»: el agente está en al menos un canal, el
  conocimiento cubre los temas principales y el equipo revisó 10 tickets y dejó comentarios; recomienda empezar por
  pocos temas de mucho volumen ([Gorgias, puesta en marcha](https://docs.gorgias.com/en-US/set-up-and-go-live-with-ai-agent-500219)).
  - **Para nosotros (0.15.0, S):** en el Inicio, «La primera semana de tu agente» con esos tres puntos (revisar 10 chats
    usa la «Revisión y entrenamiento» que ya existe) y una barra de avance.

- **Datos de ejemplo bien marcados.** Pipedrive carga registros de ejemplo con el prefijo [Sample] y se quitan desde la
  ayuda, la importación o Insights ([Pipedrive, ayuda](https://support.pipedrive.com/en/article/sample-data)). Attio
  llena contactos y empresas desde el correo conectado ([Attio, setup](https://attio.com/setup); detalle en
  [Outpace](https://buttondown.com/outpacegtm/archive/attio-in-5-minutes/), fuente de terceros).
  - **Después (M):** «Ver con datos de ejemplo» en Resultados vacío, con la marca [Ejemplo] en cada cifra.

---

### 2.8 Lo transversal premium

- **Velocidad como regla medible.** Superhuman fija que toda interacción tarde menos de 100 ms y busca menos de 50 ms;
  usa caché local, precarga y deja listos los hilos que probablemente se abran, y pocas animaciones
  ([Superhuman, blog](https://blog.superhuman.com/superhuman-is-built-for-speed/)).
  - **Para nosotros (0.16.0, M):** en la bandeja, precargar el chat siguiente y el que está bajo el puntero; medir el
    tiempo de abrir chat, cambiar de chat y enviar.

- **Teclado y descubrimiento de atajos.** Linear permite casi toda acción sin ratón, y sus menús contextuales muestran el
  atajo al lado para enseñarlo; su «zona segura» triangular evita que un submenú se cierre al mover el ratón en
  diagonal ([Linear, blog](https://linear.app/now/invisible-details)); su menú de comandos muestra primero lo del
  contexto ([Linear, changelog](https://linear.app/changelog/2019-12-18-new-command-menu)). Raycast: la primera acción
  corre con Enter, la segunda con ⌘Enter, ⌘K abre todas con su atajo a la derecha y las destructivas en rojo
  ([Raycast, manual](https://manual.raycast.com/action-panel);
  [Raycast, API](https://developers.raycast.com/api-reference/user-interface/action-panel)).
  - **Para nosotros (0.16.0, S):** el atajo al lado de cada acción en los menús del chat; Enter = acción principal de la
    sugerencia de IA, ⌘Enter = editar.

- **Calma visual.** Linear (12 de marzo de 2026): menos íconos y más pequeños, sin fondos de color decorativos, menos
  separadores, lo de navegación se retira para que resalte el trabajo; enviar comentarios con Enter o ⌘Enter a gusto
  ([Linear, changelog](https://linear.app/changelog/2026-03-12-ui-refresh)).
  - **Hoy:** usamos «mosaicos» de color en íconos (rediseño v2 §7). **Para nosotros (0.15.0, S):** reservar el mosaico de
    color para el menú y las estrategias; en listas y tablas, íconos neutros.

- **Reglas de interfaz concretas** (Vercel): mostrar el indicador de carga solo después de 150–300 ms y mantenerlo al
  menos 300–500 ms; esqueletos iguales al contenido final; actualizar al instante cuando el éxito es probable y, si
  falla, revertir u ofrecer deshacer; estado en la URL; cifras con `tabular-nums`; destructivo con confirmación o
  deshacer; objetivos táctiles de 44 px; campos de 16 px en iOS para evitar el zoom
  ([Vercel, guías](https://vercel.com/design/guidelines)).
  - **Hoy:** cumplimos casi todo. **Para nosotros (0.16.0, S):** «Deshacer» de 5 segundos en lugar de confirmar al
    cerrar, asignar o devolver a la IA; revisar el retraso de los esqueletos para que no parpadeen.

- **Personalidad donde suma.** Shopify pone «movimiento y pulido donde hacen el producto más disfrutable» como principio
  ([Shopify, blog](https://www.shopify.com/blog/admin-new-look)).
  - **Para nosotros (0.15.0, S):** un momento único y discreto la primera vez que el agente cierra una venta («Tu agente
    vendió su primer pedido: $85.000»), con el enlace al chat.

- **El asistente que actúa con permiso.** Wati: una barra de IA en toda la app; lo que cambia algo muestra una tarjeta
  de aprobación y «nada se aplica hasta que lo apruebes» ([Wati](https://support.wati.io/en/articles/16527975-how-to-use-ask-and-agents-in-wati-ai)).
  Kommo Copilot agrupa acciones parecidas en una sola confirmación ([Kommo](https://support.kommo.com/docs/set-up-and-use-kommo-copilot)).
  - **Hoy:** ⌘J propone pasos. **Después:** tarjetas de aprobación para acciones (crear un grupo, prender una estrategia).

---

## 3. Lista priorizada

Orden: lo que más mueve ventas desde conversaciones, la activación del agente en 24 h y la sensación de calidad, con
el menor esfuerzo.

**Estado (0.20.0):** las 38 recomendaciones están construidas entre la 0.15.0 y la 0.20.0. Tres pasaron de la 0.15.0 a
la 0.20.0 (#6, el QR y el chat de prueba en vivo; #13, estrategias sugeridas por sección; #15, el paso pendiente dentro
de la herramienta). Queda por decidir con clientes reales si se recomiendan 2 o 3 estrategias en la primera vez
([`validacion-clientes.md`](validacion-clientes.md)) y lo que está en «Para después», al final de esta lista.

| # | Recomendación | Área | Versión | Esfuerzo | Por qué importa | Referencia |
|---|---|---|---|---|---|---|
| 1 | Bloque «Mientras no estabas» en el Inicio (chats de la IA, resueltos solos, ventas, quién espera) y el mismo resumen por WhatsApp cada mañana | Inicio | 0.15.0 | M | El dueño ve el valor sin entrar; hábito diario | [Meta](https://about.fb.com/news/2026/06/meta-business-agent/) |
| 2 | Toda cifra de conversaciones o dinero abre los chats o pedidos que la forman | Resultados | 0.15.0 | M | Confianza en el número; principio 7 | [Gorgias](https://docs.gorgias.com/en-US/review-your-ai-agent-performance-931052), [Fin](https://www.intercom.com/help/en/articles/11390083-check-on-how-fin-is-performing) |
| 3 | Embudo corto: chats → los atendió la IA → resolvió sola → compraron → $ | Inicio | 0.15.0 | M | Cuenta en una línea la métrica que guía | [Fin](https://www.intercom.com/help/en/articles/11390083-check-on-how-fin-is-performing), [respond.io](https://respond.io/conversation-analytics) |
| 4 | Agente que aprende y se prueba mientras Meta conecta WhatsApp | Primera vez | 0.15.0 | M | Quita la espera muerta del camino a las 24 h | [Kommo](https://support.kommo.com/docs/ai-agent-manual-setup) |
| 5 | Práctica: 3 preguntas reales, «Así está bien» o «Yo lo diría así» (queda como regla) | Estudio / Primera vez | 0.15.0 | M | Entrenar se siente como enseñar a un empleado | [Shopify](https://help.shopify.com/en/manual/inbox/training-your-agent) |
| 6 | Último paso con QR a tu WhatsApp y el chat de prueba entrando en vivo | Primera vez | 0.15.0 → 0.20.0 | S | Momento «ya funciona» | [Fin ecommerce](https://www.intercom.com/help/en/articles/14420740-fin-for-ecommerce-new-customer-setup) |
| 7 | «La primera semana de tu agente»: en un canal, ficha que cubre los temas, 10 chats revisados | Inicio | 0.15.0 | S | Criterio claro de «listo» | [Gorgias](https://docs.gorgias.com/en-US/set-up-and-go-live-with-ai-agent-500219) |
| 8 | Ventas desde conversaciones junto a ventas totales, con «Cómo lo contamos» (días y qué cuenta) | Resultados | 0.15.0 | S | Honestidad que sostiene el pago mensual | [Klaviyo](https://help.klaviyo.com/hc/en-us/articles/115005076707), [Gorgias](https://updates.gorgias.com/publications/new-attribution-window-for-shopping-assistant-and-revenue-report) |
| 9 | Lo que vendió la IA frente a lo que vendió el equipo, y tiempo ahorrado calculado | Resultados | 0.15.0 | S | Prueba directa del agente | [Gorgias](https://docs.gorgias.com/en-US/review-your-ai-agent-performance-931052) |
| 10 | Plantilla del agente por vertical al empezar (vendedor, recepcionista) | Primera vez | 0.15.0 | S | Menos página en blanco | [respond.io](https://respond.io/help/ai-agents/getting-started-with-ai-agents) |
| 11 | «Probar el agente» visible en todo el estudio y el asistente | Estudio | 0.15.0 | S | Probar es lo que genera confianza | [Tidio](https://help.tidio.com/hc/en-us/articles/15607494952604-Lyro-a-quick-setup) |
| 12 | «Para hoy»: descartar con motivo de un toque y no repetir en 30 días | Inicio | 0.15.0 | S | Sugerencias que aprenden | [Shopify](https://help.shopify.com/en/manual/ai-powered-tools/sidekick/pulse) |
| 13 | Estrategias sugeridas según la sección (chats en Conversaciones, recompra en Clientes) | Estrategias | 0.15.0 → 0.20.0 | S | Activa lo que vende donde se decide | [Wati](https://support.wati.io/en/articles/16527975-how-to-use-ask-and-agents-in-wati-ai), [HubSpot](https://knowledge.hubspot.com/playbooks/use-playbooks) |
| 14 | «Tus estrategias» ordenadas por dinero con flecha frente al mes anterior | Estrategias | 0.15.0 | S | Muestra qué conviene más | [Klaviyo](https://help.klaviyo.com/hc/en-us/articles/115005076707) |
| 15 | Paso pendiente resaltado dentro de la herramienta de una estrategia activada | Estrategias | 0.15.0 → 0.20.0 | S | Evita estrategias prendidas que no corren | [respond.io](https://respond.io/help/workflows/workflows-overview) |
| 16 | Alerta arriba del Inicio si algo frena ventas (WhatsApp caído, plantillas, saldo de IA) | Inicio | 0.15.0 | S | Lo urgente primero | [Klaviyo](https://help.klaviyo.com/hc/en-us/articles/115005076707) |
| 17 | Atajos de la bandeja (J/K, A, T, I, E, S, ⌘J, ?) y el atajo visible en los menús | Bandeja | 0.19.0 | S | Velocidad del equipo; sensación premium | [Intercom](https://www.intercom.com/help/en/articles/6272267-how-to-use-command-k-in-the-inbox), [Linear](https://linear.app/now/invisible-details) |
| 18 | ⌘K dentro del chat con las acciones del chat primero | Bandeja | 0.19.0 | S | Todo a dos teclas | [Linear](https://linear.app/changelog/2019-12-18-new-command-menu), [Chatwoot](https://www.chatwoot.com/hc/user-guide/articles/1677697180-working-with-command-bar) |
| 19 | Estado «La IA no respondió» con «Tomar el chat», y el motivo cuando no atiende | Bandeja | 0.16.0 | S | Nunca un cliente sin respuesta | [Leadsales](https://leadsales.io/docs/lead-agent-en-el-chat/) |
| 20 | Instrucción para la IA dentro del chat (ya en plan) con «Responder yo» sin apagarla | Bandeja | 0.16.0 | S | Paridad con Leadsales | [Leadsales](https://leadsales.io/docs/lead-agent-en-el-chat/) |
| 21 | «Mejorar» en el editor (más cercano, más corto, corregir) y resumen al abrir chats largos | Bandeja | 0.19.0 | S | Respuestas mejores y retomar rápido | [Intercom](https://www.intercom.com/help/en/articles/6955446-fin-ai-copilot-for-help-desk), [Kommo](https://support.kommo.com/docs/ai-rewriter) |
| 22 | «Según: …» también en la sugerencia de la bandeja, y sugerir sobre un mensaje concreto | Bandeja | 0.16.0 | S | La persona confía en lo que envía | [Kommo](https://support.kommo.com/docs/work-with-ai-suggestions), [Intercom](https://www.intercom.com/help/en/articles/8587194-how-to-use-copilot) |
| 23 | Quién está viendo o escribiendo en cada chat | Bandeja | 0.19.0 | M | Evita respuestas dobles | [Front](https://help.front.com/en/articles/2403) |
| 24 | Celular: deslizar para cerrar o asignar, mantener presionado para «Sugerir con IA», acciones en el push | Bandeja | 0.19.0 | M | El dueño atiende desde el celular | [Shopify Inbox](https://help.shopify.com/en/manual/inbox/conversations), [respond.io](https://roadmap.respond.io/changelog/elevate-your-messaging-game-ai-assist-and-direct-replies-is-now-on-mobile) |
| 25 | Carrito activo en la cabecera del chat, agotado en el selector y estado del enlace de pago | Bandeja | 0.16.0 | S | Vender sin buscar | [Shopify Inbox](https://help.shopify.com/en/manual/inbox/conversations) |
| 26 | Proponer datos del contacto desde el chat y las notas de voz, con «Guardar» de un clic | Perfil | 0.19.0 | M | Perfil completo sin escribir | [Kommo](https://support.kommo.com/docs/set-up-and-use-kommo-copilot) |
| 27 | «Destacados» (6 datos) y resumen de 3 líneas con «Regenerar», iguales en perfil y chat | Perfil | 0.19.0 | M | Contexto en un vistazo | [Attio](https://attio.com/changelog/2026/record-page-redesign), [HubSpot](https://knowledge.hubspot.com/records/summarize-records) |
| 28 | Eventos de sistema plegados en el chat y la línea de tiempo | Perfil / Bandeja | 0.19.0 | S | Menos ruido | [Attio](https://attio.com/changelog/2026/record-page-redesign) |
| 29 | «Deshacer» de 5 s en lugar de confirmar en cerrar, asignar y devolver a la IA | Transversal | 0.19.0 | S | Rapidez sin miedo | [Vercel](https://vercel.com/design/guidelines) |
| 30 | Precargar el chat siguiente y medir abrir/cambiar/enviar contra 100 ms | Transversal | 0.19.0 | M | Velocidad percibida | [Superhuman](https://blog.superhuman.com/superhuman-is-built-for-speed/) |
| 31 | Audiencia «solo quienes llegan de un anuncio» | Estudio | 0.16.0 | S | Paridad con Meta; anuncios de clic a WhatsApp | [WhatsApp Business](https://whatsappbusiness.com/products/business-app-ai-agent/) |
| 32 | Borrador y publicar con lista Antes/Después y «Descartar cambios»; la prueba usa el borrador (adelantar de 0.18.0) | Estudio | 0.17.0 | M | Cambiar sin miedo; Leadsales ya lo tiene | [Leadsales](https://leadsales.io/docs/configurar-lead-agent/), [Shopify](https://help.shopify.com/en/manual/inbox/agent-persona) |
| 33 | «Revisar»: marca instrucciones que chocan o rotas y propone arreglos | Estudio | 0.17.0 | M | Instrucciones largas sin contradicciones | [respond.io](https://respond.io/help/ai-agents/getting-started-with-ai-agents) |
| 34 | Cada procedimiento con chats, traspasos y ventas | Estudio | 0.17.0 | S | Saber qué procedimiento rinde | [Gorgias](https://docs.gorgias.com/en-US/navigate-ai-agent-from-setup-to-going-live-1993179) |
| 35 | Procedimientos escritos como «Cuando… / Haz… / Cuidado con…» | Estudio | 0.17.0 | S | Se lee como instrucción a un empleado | [Kommo](https://support.kommo.com/docs/ai-agent-manual-setup) |
| 36 | Casos de prueba guardados con frase de éxito, «Correr todos» y casos sugeridos por la IA | Estudio | 0.18.0 | M | Calidad medible antes de publicar | [Intercom](https://www.intercom.com/help/en/articles/14077180-evals-vs-simulations-vs-batch-tests-vs-previews), [respond.io](https://respond.io/help/quick-start/using-copilot) |
| 37 | Calificación de cada chat con motivo, temas y «qué cambió esta semana» en el resumen | Resultados | 0.18.0 | L | Ver la experiencia sin encuestas | [Intercom](https://www.intercom.com/help/en/articles/10495092-understand-customer-experience-at-scale-with-the-cx-score), [Trends](https://www.intercom.com/help/en/articles/11875255-how-to-use-trends-to-spot-shifts-in-your-support-data) |
| 38 | Tipo «Experiencia» en «Por revisar» con el mensaje marcado | Estudio | 0.18.0 | S | Cierra el ciclo calificación → mejora | [HubSpot](https://knowledge.hubspot.com/customer-agent/analyze-your-customer-agents-performance) |

**Para después** (no entran en la lista por esfuerzo o por impacto menor): calificar cada fuente usada y «Faltó esto»
(Gorgias); chats parecidos al responder (Intercom); estrategias que trabajan en segundo plano y proponen (Wati); copiar
una estrategia a otro cliente de la agencia (Manychat); «Ver con datos de ejemplo» (Pipedrive); ordenar los bloques del
perfil (Gorgias); un momento discreto la primera vez que el agente vende (Shopify, principio de personalidad); íconos
neutros en listas (Linear).

---

## 4. Fuentes

**Intercom / Fin**
- https://www.intercom.com/changes/en/86405-set-up-and-optimize-fin-easily-with-a-more-intuitive-fin-navigation
- https://www.intercom.com/help/en/articles/14077180-evals-vs-simulations-vs-batch-tests-vs-previews
- https://www.intercom.com/help/en/articles/12599517-run-simulations-for-fin-procedures
- https://www.intercom.com/help/en/articles/11390083-check-on-how-fin-is-performing
- https://www.intercom.com/help/en/articles/10576273-how-to-analyze-fin-and-get-insights-from-3-ai-powered-dashboards
- https://www.intercom.com/help/en/articles/10495092-understand-customer-experience-at-scale-with-the-cx-score
- https://www.intercom.com/help/en/articles/11875255-how-to-use-trends-to-spot-shifts-in-your-support-data
- https://www.intercom.com/help/en/articles/11394959-use-ai-powered-suggestions-to-improve-fin
- https://www.intercom.com/help/en/articles/14707477-use-fin-operator-for-knowledge-base-management
- https://www.intercom.com/help/en/articles/14707480-use-fin-operator-for-conversation-debugging
- https://www.intercom.com/help/en/articles/8403222-debug-fin-ai-agent-answers
- https://www.intercom.com/help/en/articles/14420740-fin-for-ecommerce-new-customer-setup
- https://www.intercom.com/help/en/articles/8587194-how-to-use-copilot
- https://www.intercom.com/help/en/articles/6955446-fin-ai-copilot-for-help-desk
- https://www.intercom.com/help/en/articles/6272267-how-to-use-command-k-in-the-inbox
- https://www.intercom.com/help/en/articles/6258745-the-help-desk-explained
- https://www.intercom.com/help/en/articles/6546152-set-slas-for-conversations-and-tickets
- https://www.intercom.com/changes/en/135956-find-urgent-conversations-faster-with-sla-based-sorting
- https://intercom.com/help/en/articles/9447924-fin-ai-copilot-roi-calculator

**Gorgias**
- https://docs.gorgias.com/en-US/review-your-ai-agent-performance-931052
- https://docs.gorgias.com/en-US/set-up-and-go-live-with-ai-agent-500219
- https://docs.gorgias.com/en-US/navigate-ai-agent-from-setup-to-going-live-1993179
- https://docs.gorgias.com/en-US/coach-ai-agent-and-give-feedback-500892
- https://docs.gorgias.com/en-US/shopify-actions-461552
- https://docs.gorgias.com/en-US/gaia-explained-6646561
- https://updates.gorgias.com/publications/improved-ai-agent-settings-easier-to-manage-easier-to-grow
- https://updates.gorgias.com/publications/new-attribution-window-for-shopping-assistant-and-revenue-report
- https://updates.gorgias.com/labels/improvement,new-feature
- https://www.gorgias.com/research/ai-shopping-assistants-are-now-officially-influencing-sales
- https://gorgias.com/product/customer-sidebar
- https://www.eesel.ai/blog/gorgias-gaia (terceros)

**respond.io**
- https://respond.io/help/dashboard-reporting/dashboard.md
- https://respond.io/help/ai-agents/getting-started-with-ai-agents
- https://respond.io/help/ai-agents/how-to-test-ai-agents
- https://respond.io/help/quick-start/using-copilot
- https://respond.io/conversation-analytics
- https://respond.io/help/workflows/workflows-overview
- https://help.respond.io/workspace-settings/workspace-setting-respond-ai
- https://roadmap.respond.io/changelog/elevate-your-messaging-game-ai-assist-and-direct-replies-is-now-on-mobile

**Kommo**
- https://support.kommo.com/docs/ai-agent-manual-setup
- https://support.kommo.com/docs/ai-agent-assist
- https://support.kommo.com/docs/work-with-ai-suggestions
- https://support.kommo.com/docs/ai-rewriter
- https://support.kommo.com/docs/conversation-summary
- https://support.kommo.com/docs/set-up-and-use-kommo-copilot
- https://support.kommo.com/docs/manage-your-dashboard
- https://support.kommo.com/docs/use-salesbot-templates
- https://support.kommo.com/docs/lead-profiles

**Leadsales**
- https://leadsales.io/docs/lead-agent-en-el-chat/
- https://leadsales.io/docs/configurar-lead-agent/
- https://leadsales.io/novedades/
- https://leadsales.io/blog/leadsales-que-es/

**Shopify**
- https://www.shopify.com/blog/admin-new-look
- https://changelog.shopify.com/posts/see-the-shopify-admin-s-new-look
- https://help.shopify.com/en/manual/ai-powered-tools/sidekick/pulse
- https://help.shopify.com/en/manual/shopify-admin/shopify-home
- https://help.shopify.com/en/manual/inbox/conversations
- https://help.shopify.com/en/manual/inbox/training-your-agent
- https://help.shopify.com/en/manual/inbox/agent-persona
- https://help.shopify.com/en/manual/inbox/chat-settings-and-appearance/suggested-replies
- https://community.shopify.com/t/admin-splash-page-keeps-getting-worse/637390 (comunidad)

**Klaviyo**
- https://help.klaviyo.com/hc/en-us/articles/115005076707
- https://www.klaviyo.com/product/whats-new/redesigned-homepage-dashboard
- https://help.klaviyo.com/hc/en-us/articles/360020919731
- https://help.klaviyo.com/hc/en-us/articles/115002774932
- https://help.klaviyo.com/hc/en-us/articles/43506836897563
- https://www.klaviyo.com/uk/blog/introducing-klaviyo-ai-customer-agent

**Meta / WhatsApp**
- https://about.fb.com/news/2026/06/meta-business-agent/
- https://whatsappbusiness.com/products/business-app-ai-agent/

**HubSpot**
- https://www.hubspot.com/spotlight
- https://knowledge.hubspot.com/records/summarize-records
- https://knowledge.hubspot.com/customer-agent/analyze-your-customer-agents-performance
- https://knowledge.hubspot.com/playbooks/use-playbooks

**Front, Chatwoot, Zendesk, Wati, Tidio, Rep AI, Omnisend, Manychat, Trengo, Missive, Pipedrive**
- https://help.front.com/en/articles/4848832
- https://help.front.com/en/articles/2403
- https://help.front.com/en/articles/2216
- https://help.front.com/t/k929qt
- https://www.chatwoot.com/hc/user-guide/articles/1677697180-working-with-command-bar
- https://www.chatwoot.com/features/keyboard-shortcuts
- https://support.zendesk.com/hc/en-us/articles/10469718279450-Announcing-an-optimized-auto-assist-composer-experience-in-the-Agent-Workspace
- https://support.wati.io/en/articles/16527975-how-to-use-ask-and-agents-in-wati-ai
- https://help.tidio.com/hc/en-us/articles/15607494952604-Lyro-a-quick-setup
- https://help.hellorep.ai/hc/en-us/articles/29213973372050-Understanding-Your-Sales-Analytics-Dashboard-Track-AI-Driven-Revenue-and-Conversions (no se pudo abrir; dato del índice del buscador)
- https://support.omnisend.com/en/articles/4334766-automations-library
- https://omnisend.com/features/automation (mercadeo)
- https://manychat.com/blog/new-manychat-templates-for-chatbots
- https://help.manychat.com/hc/en-us/articles/14281187288860
- https://trengo.com/lp/home-lp (mercadeo)
- https://www.eesel.ai/blog/best-ai-for-missive (terceros, competidor)
- https://support.pipedrive.com/en/article/sample-data

**Pulido y diseño**
- https://blog.superhuman.com/superhuman-is-built-for-speed/
- https://linear.app/now/invisible-details
- https://linear.app/changelog/2019-12-18-new-command-menu
- https://linear.app/changelog/2026-03-12-ui-refresh
- https://attio.com/changelog/2026/record-page-redesign
- https://attio.com/help/reference/attio-101/attios-data-model/understanding-records
- https://attio.com/setup
- https://buttondown.com/outpacegtm/archive/attio-in-5-minutes/ (terceros)
- https://manual.raycast.com/action-panel
- https://developers.raycast.com/api-reference/user-interface/action-panel
- https://vercel.com/design/guidelines
