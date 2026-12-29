# Inteligencia: métricas, segmentos, predicciones, hallazgos e IA

> Objetivo: que cada espacio de trabajo **conozca a fondo a sus clientes** y reciba **qué hacer**, no solo gráficos.
> Toda definición de este documento se muestra en la interfaz como tooltip («¿Cómo se calcula?»).

---

## 1. Métricas base (definiciones únicas)

| Métrica | Definición |
|---|---|
| Pedido válido | pedido en estado pagado (configurable por sitio, ver `eventos.md` §5); excluye `failed`, `cancelled`, `pending` y `on-hold` hasta que se paga |
| **Ventas** (0.76.0, `revenue`) | todo lo que le pagaron al negocio en el periodo, **por la fecha del pago** (no la del pedido): Σ `total` de los pedidos válidos (`orders_revenue`) + los cobros por enlace que no cuentan ya en un pedido ni en un lead (`links_revenue`: `counts_in = charge`, y desde la 0.84.0 también los `counts_in = lead` cuyo lead no está ganado sin pedido, para que lo pagado no desaparezca si el lead sale de «Compró») + los clientes que el equipo marcó como ganados sin un pedido (`won_revenue`), con su valor. Desde la 0.85.0, un lead que ganó un pago (`leads.won_by_payment`) no suma su valor: cuenta cada cobro que pagó, en su fecha, dentro de `links_revenue`. Es el mismo total de `MoneyGenerated` en el Inicio, Resultados, Estrategias, los informes, la agencia, la API, el MCP y «Pregúntale a tus datos», y al tocar la cifra se ve de qué está hecha. Con filtros (canal, dispositivo, ciudad o tienda) solo cuentan los pedidos. Una devolución parcial no la baja |
| Ingresos brutos | Σ `total` de los pedidos válidos |
| Ingresos netos | brutos − reembolsos − envío − impuestos (el informe aclara cuál se muestra) |
| Ticket promedio (AOV) | ingresos brutos ÷ pedidos válidos (los cobros no entran) |
| Cliente | persona única (por contacto resuelto, también invitados) con ≥ 1 pedido válido |
| Cliente nuevo en el periodo | su primer pedido válido se pagó dentro del periodo (por la fecha de pago, como las ventas). Una sola regla (0.84.0) en el Inicio, Resultados, la entrada Clientes, los informes y las cohortes: el mes de una cohorte es el mes en que se pagó la primera compra |
| Tasa de recompra | clientes con ≥ 2 pedidos ÷ clientes con ≥ 1 pedido (ventana de 12 meses por defecto) |
| Tiempo hasta la 2ª compra | mediana de días entre el pedido 1 y el pedido 2 |
| LTV histórico | Σ ingresos del cliente en la ventana (90 días, 365 días o total) |
| Conversión | sesiones con compra ÷ sesiones |
| Ingreso por visitante | ingresos ÷ visitantes únicos |
| Abandono de carrito | carritos con ≥ 1 producto y sin pedido en 24 h ÷ carritos creados |
| Recuperación | carritos abandonados que terminan en pedido en 7 días ÷ abandonados |
| Ingresos atribuidos a Imagina Growth | pedidos con `attributed_message_id`, de un widget, de referidos o de afiliados según las ventanas configuradas (`modulos.md` M06) |
| Incremento | (conversión del grupo expuesto − conversión del grupo de control) × expuestos × ticket |
| Costo estimado de los mensajes | Σ lo que cobra cada proveedor según sus tarifas públicas: Meta por WhatsApp **entregado** (por país y categoría), SES por correo enviado y Twilio por SMS enviado; en USD al enviar y en la moneda del espacio de trabajo con la tasa del día de cada mensaje. Es una estimación: el cobro real es el de la factura de cada proveedor |
| Retorno de los mensajes | ventas atribuidas a los mensajes ÷ su costo estimado (cuántas veces las ventas cubren lo que costó enviarlos); sin costo, no se calcula |
| Costo por venta | costo estimado de los mensajes ÷ pedidos atribuidos a ellos |
| **Ventas por tus chats** (0.15.0, la métrica que guía, estrategia.md §5; antes «ventas desde conversaciones») | Σ de las ventas pagadas del periodo que explica un chat, con la regla de `MoneyGenerated` (cada venta una sola vez y en el primer módulo del orden: afiliados → referidos → flujos → campañas → **agente de IA → bandeja** → …): **la IA** (armó el carrito en el chat y se pagó, `ai_agent_turns.cart_id`), **el equipo** (el cliente tocó un enlace de un mensaje de la bandeja dentro de la ventana de clic, `attribution.click_days`, 5 días por defecto) y, en servicios, **los leads ganados** que llegaron por WhatsApp, Messenger o Instagram (`leads.value_ws`). Una venta que ya explica una automatización o una campaña no cuenta aquí: sale en su estrategia. Se muestra junto a las ventas totales del periodo, con la ventana a la vista («Cómo lo contamos») (`MoneyGenerated::fromConversations`; las ventas que la forman, `listSales`) |
| Chats atendidos por la IA | conversaciones en las que el agente respondió, sugirió una respuesta o pasó el chat a una persona en el periodo (`ai_agent_turns` sin las pruebas; `AgentPerformance::conversations`) |
| Resueltos solos | chats atendidos por la IA que la IA no pasó a una persona en el periodo y que no terminaron en un caso (0.94.0). El porcentaje es sobre los que no terminaron en un caso |
| Terminó en un caso (0.94.0) | chats atendidos por la IA en los que la persona contó, en el periodo, algo que quedó en un caso abierto desde ese chat por la IA o por el equipo, sin los anulados (`SupportCase::endedChat`). Ni resueltos por la IA ni en su contra |
| Tiempo ahorrado por la IA | respuestas que envió la IA × lo que tarda **tu** equipo en responder (0.33.0, R10; `Home\Support\TimeSaved`, `HomeConversations::timeSaved`): la mediana, en los últimos 90 días, del tiempo entre el mensaje anterior del chat y cada respuesta de una persona desde la bandeja (el evento `message` lo firmó alguien del equipo: sin la IA, el sistema ni la bienvenida o la ausencia automáticas, ni envíos fallidos), solo cuando ese tiempo es de 15 minutos o menos (la persona estaba atendiendo), acotada entre 0,5 y 5 minutos. Con menos de 20 respuestas medidas, el supuesto de 1 minuto y se dice que es un supuesto. La misma cifra en el Inicio, los informes y la agencia (`ChatResults::figures`) |
| Mientras dormías | lo que atendió y resolvió sola la IA y lo que vendió (la parte de la IA de las ventas desde conversaciones) en el último tramo fuera del horario del equipo (`Home\Support\NightShift`: el horario de Tu negocio o, sin él, el del agente; los festivos del país fuera de horario todo el día): en horario, del cierre anterior a la apertura de hoy; fuera de horario, del último cierre hasta ahora; hasta 7 días atrás (0.33.0, R10) |

**Con qué se compara (0.76.0, `Period`):** «Este mes» y un mes cerrado, con los mismos días del mes pasado (en curso, hasta la misma hora); 7, 30 y 90 días, con el periodo anterior. Quien mira puede elegir otra comparación. **Un periodo que llega hasta hoy se compara siempre hasta la misma hora (0.84.0)**, sea cual sea la comparación: «7 días» a las 9:40 a. m., contra los 7 días anteriores hasta las 9:00 de su último día. Contra el día completo, toda la mañana salía «peor» sin que hubiera pasado nada. Un periodo ya cerrado se compara completo. **Un negocio nuevo no se compara con un tramo en el que casi no existía (0.84.0, `HistoryStart`, `Period::since`):** si su primera venta (sin tienda, su primer contacto del embudo o cobro por enlace) llegó cuando ya había pasado más del 10 % del tramo anterior, no hay porcentaje, ni en Resultados, ni en el Inicio, ni en la API, ni en el informe del lunes, ni en el informe mensual, ni en el panel de la agencia, ni en las listas de campañas y automatizaciones; la pantalla dice desde cuándo hay datos (`history_from`). «Últimos 12 meses» son doce meses del calendario contando el que va: empieza el día 1. La fecha del pedido solo se usa para «visitas que terminan en compra», que cruza el pedido con su visita. **Una tasa cambia en puntos (0.84.0):** de 57,1% a 33,3% baja 23,8 puntos, nunca «42%», que es el porcentaje de un porcentaje; el Inicio y Resultados dicen la misma cifra (`formatPoints`, `common.changePoints`), y el resto de los cambios van con `formatChange`.

**De cuándo son las cifras (0.84.0):** Resultados y cada tablero lo dicen una sola vez, junto a las fechas del periodo («1 a 22 de dic de 2026 · vs. 1 a 22 de nov · Cifras al 22 de dic, 9:30 p. m.»), en la hora del negocio; las tarjetas ya no repiten contra qué se comparan. Lo que se calcula cada noche (el mapa RFM y las recomendaciones) lleva su propia fecha y, si pasan más de 36 horas, lo dice en ámbar: «La actualización de anoche no salió; se repite sola». En la app es `components/AsOf.tsx`; en la API, `as_of` y `insights_at` en `GET analytics/{tablero}` y `meta.checked_at` en `GET insights`.

**Contraentrega:** la venta se cuenta como «por confirmar» hasta que se cobra (ver `eventos.md` §5).

---

### 1.9 Cuánto costó cada cita y cuánto gana la agencia (0.94.0)

Diseño y decisiones: `diseno/para-la-agencia.md` §4 y §5.

**Del anuncio a la persona que llegó** (`Measurement\Queries\AdVisitsReport`; solo un negocio con agenda):

| Cifra | Definición |
|---|---|
| Citas | las que se **agendaron** en el periodo, sin las canceladas. La suma de las filas, con las que no se sabe de dónde vinieron, es el total |
| De qué anuncio vino | el último que trajo a esa persona antes de pedir la cita, dentro de la ventana de atribución (`MoneyGenerated::clickDays`): el chat, el formulario del anuncio o la visita a la web. Cada cita es de un solo anuncio (`AppointmentOrigin`). Reprogramarla no cambia nada; las de un paquete son del anuncio que trajo la compra; quien cancela y vuelve a agendar en 30 días sigue siendo del primero, salvo que otro lo haya traído de nuevo |
| Llegaron | las que una persona marcó como cumplidas |
| No llegaron | las que una persona marcó así. La que la app marcó sola cuenta como «sin marcar»: nadie dijo que faltó (`VisitOutcome`) |
| Por venir | todavía no llega su hora |
| Sin marcar | ya pasaron y nadie dijo qué pasó. Se pueden marcar hasta 60 días después |
| Costo por cita, y por persona que llegó | gasto ÷ citas (o ÷ las que llegaron). Solo con 3 o más, con el gasto de todo el periodo y con la tasa conocida; si no, se dice qué falta |
| La conclusión | los dos con 10 citas o más y el doble de diferencia o más, también si llegaran todas las que faltan del más caro (`AdVisitsConclusion`) |

**Lo que gana la agencia** (`Agency\Earnings\AgencyEarnings`; solo quien es dueño de la agencia, `EarningsDoor`):

| Cifra | Definición |
|---|---|
| Entra en el mes | Σ de lo que cobra a cada cliente, con el precio que valía el día de su cobro; lo trimestral y lo anual, su parte de un mes. Un cambio de precio no toca un cobro que ya pasó. Quien se fue o quedó en pausa antes de su día no cuenta |
| Te cuesta | lo que paga por la plataforma (su suscripción o el precio de su plan), dividido por igual entre los clientes abiertos, tengan precio o no, más la IA por consumo del mes anterior. No incluye lo que cobra Meta por los mensajes |
| Te queda | entra − te cuesta. **Por moneda, sin sumarlas**; con varias y la tasa conocida, además el total en la moneda de la agencia con `FxNote` |

---

## 2. Agrupación de canales

Se evalúa en orden y gana la primera regla que coincide, sobre la sesión de entrada:

| # | Canal | Regla |
|---|---|---|
| 1 | Anuncio de clic a WhatsApp | conversación entrante con `ctwa_clid` o `referral` de anuncio |
| 2 | Imagina Growth: WhatsApp / correo / SMS | parámetro `_igr` o `utm_source=igr` en un enlace de mensaje |
| 3 | Pago Meta | `fbclid` con `utm_medium` en (cpc, paid, ads, paid_social) o `utm_source` en (facebook, instagram, meta) con medium pago |
| 4 | Pago Google | `gclid`, `gbraid` o `wbraid`, o `utm_source=google` con medium pago |
| 5 | Pago TikTok | `ttclid`, o `utm_source=tiktok` con medium pago |
| 5b | Pago LinkedIn (0.66.0, `paid_linkedin`) | `li_fat_id`, o `utm_source` en (linkedin, linkedin.com, lnkd, li) con medium pago |
| 6 | Otros pagos | `utm_medium` en (cpc, ppc, paid, display, cpm) |
| 7 | Correo (otros) | `utm_medium=email` o referrer de webmail |
| 8 | WhatsApp orgánico | referrer `l.wl.co`, `wa.me`, `whatsapp.com`, o `utm_source=whatsapp` |
| 9 | **Asistentes de IA** | referrer en (chatgpt.com, chat.openai.com, perplexity.ai, claude.ai, gemini.google.com, copilot.microsoft.com, meta.ai) o `utm_source` equivalente |
| 10 | Búsqueda orgánica | referrer de un buscador (google.*, bing, duckduckgo, yahoo, ecosia) sin click ID |
| 11 | Social orgánico | referrer en (facebook, l.facebook.com, lm.facebook.com, instagram, t.co, x.com, tiktok, linkedin, pinterest, youtube) |
| 12 | Afiliados y referidos | código o enlace de referido o afiliado |
| 13 | Referido (sitios) | cualquier otro dominio externo |
| 14 | Directo | sin referrer ni UTM |

La lista de dominios vive en `hub/config/channels.php` y se actualiza sin desplegar (en caché, editable por el admin de la plataforma).

---

## 3. RFM adaptado a LATAM

En el ecommerce de la región, la mayoría de los clientes compra **una sola vez**. Por eso F no se calcula por quintiles: con tantos empates en 1, los quintiles se rompen.

**Población:** clientes con ≥ 1 pedido válido en los últimos 24 meses (configurable). Se recalcula cada noche.

| Dimensión | Cálculo del puntaje (1 a 5) |
|---|---|
| **R** (recencia) | quintiles de días desde la última compra (5 = más reciente). Con menos de 200 clientes se usan cortes fijos según el ciclo del negocio: múltiplos 0,5×, 1×, 2× y 4× del tiempo mediano entre compras |
| **F** (frecuencia) | absolutos: 1 pedido = 1; 2 = 2; 3–4 = 3; 5–9 = 4; 10+ = 5 (configurables por industria) |
| **M** (monto) | quintiles del gasto total en la ventana |

**Segmentos** (se evalúan en orden; gana la primera regla):

| # | Segmento | Regla | Acción sugerida |
|---|---|---|---|
| 1 | Campeones | R ≥ 4 y F ≥ 4 | premiar, pedir reseñas y referidos, acceso anticipado; **no regalar descuentos** |
| 2 | Leales | R ≥ 3 y F ≥ 3 | subir de nivel VIP, venta cruzada |
| 3 | No podemos perderlos | R ≤ 2 y F ≥ 4 | contacto personal y oferta fuerte; aviso al dueño |
| 4 | En riesgo | R ≤ 2 y (F = 3, o F = 2 y M ≥ 4) | recuperación escalonada |
| 5 | Potencialmente leales | R ≥ 4 y F = 2 | invitar al programa de puntos, recomendaciones |
| 6 | Nuevos | R = 5 y F = 1 | bienvenida y empujón a la segunda compra |
| 7 | Prometedores | R = 4 y F = 1 | flujo de segunda compra |
| 8 | Necesitan atención | R = 3 y F ≤ 2 | oferta por tiempo limitado, novedades |
| 9 | A punto de dormirse | R = 2 y F ≤ 2 | reactivación con contenido y beneficio moderado |
| 10 | Hibernando | R = 1 y F = 2 | campaña puntual de temporada |
| 11 | Perdidos | resto (R = 1 y F = 1) | excluir de campañas caras; incluir solo en grandes fechas |

Claves internas, en el mismo orden (`contacts.rfm_segment` y el segmento de sistema `rfm_<clave>`): `champions`, `loyal`, `cant_lose`, `at_risk`, `potential_loyal`, `new`, `promising`, `need_attention`, `about_to_sleep`, `hibernating`, `lost`. El cálculo corre cada noche (`igr:nightly`, o `igr:rfm --workspace=` a mano) y deja una fila en `prediction_runs` con el modelo `rfm`.

Cada cambio de segmento genera `segment.entered` y `segment.exited` (sirven como disparadores de flujos) y queda en el perfil.

---

## 4. Predicciones y puntajes

Regla general: **se muestra una predicción solo si hay datos suficientes**. Si no, aparece «Datos insuficientes» con el motivo. Cada modelo guarda en `prediction_runs` su precisión contra un periodo de reserva, y la interfaz la muestra («qué tan confiable es»).

### 4.1 Fecha esperada de próxima compra (Fase 4; versión simple en la Fase 2)
- Clientes con ≥ 2 pedidos: `intervalo = w × mediana_personal + (1 − w) × mediana_de_referencia`, con `w = min(1, (n_pedidos − 1) / 4)`. La mediana de referencia es la de los clientes con la misma categoría principal.
- Clientes con 1 pedido: la mediana de días hasta la segunda compra de quienes compraron la misma categoría la primera vez.
- `expected_next_order_at = last_order_at + intervalo`.
- **Umbral mínimo:** 300 clientes con ≥ 2 pedidos en el espacio de trabajo.

### 4.2 Riesgo de abandono
- **Fase 2 (heurística):** `ratio = días_desde_la_última / intervalo_esperado`. Bandas: < 1 = bajo, 1–2 = medio, > 2 = alto. Las bandas se calibran por espacio de trabajo con datos históricos (qué ratio predijo de verdad que no volvieron en 12 meses).
- **Fase 4 (modelo):** BG/NBD (Pareto/NBD si ajusta mejor) que da P(activo) y las compras esperadas en 90 y 365 días. `churn_risk = 1 − P(activo)`.

### 4.3 CLV previsto (Fase 4)
- BG/NBD (número de compras) × Gamma-Gamma (valor por compra) = **CLV a 12 meses**. CLV total = histórico + previsto.
- Se ejecuta en un **servicio Python** aparte (`hub/ml/`, FastAPI + `pymc-marketing` o `lifetimes`) que el hub llama por cola. Reentrena cada semana y valida con un periodo de reserva (últimos 90 días).
- **Umbral:** 500 clientes con compra y 12 meses de historial.

### 4.4 Propensión de compra a 30 días (Fase 4+, solo con volumen)
- Gradient boosting (LightGBM) con estas variables: recencia, frecuencia, monto, interacción con mensajes, sesiones y productos vistos en los últimos 7 y 30 días, carritos, puntos y RFM.
- Sirve para elegir a quién enviar una campaña cara: el 20% superior.
- **Umbral:** 2.000 compradores y 50.000 sesiones al mes.

### 4.5 Afinidad de productos y «siguiente producto»
- **Reglas de asociación** (soporte, confianza y *lift*) sobre los pedidos de 12 meses, calculadas cada noche. Alimentan «Comprados juntos frecuentemente» y la venta cruzada.
- **Siguiente producto:** matriz de transición categoría o producto del pedido N → pedido N+1. Alimenta el flujo de segunda compra.
- **Afinidad personal por categoría y marca:** puntaje con decaimiento. Vista = 1, carrito = 3, compra = 5, reseña positiva = 2. Vida media de 30 días. Se guarda el top 5 en `contacts.category_affinity`.

### 4.6 Sensibilidad a descuentos y rango de precio
- `coupon_orders_ratio` = pedidos con cupón ÷ pedidos. Segmento «Solo compra con descuento» (≥ 0,8 con ≥ 2 pedidos) y «Nunca usa cupón» (0 con ≥ 2 pedidos). **El uso clave es no regalar margen a quien compra a precio completo.**
- `price_band` = terciles del precio mediano de los productos comprados frente al catálogo.

### 4.7 Mejor hora y canal
- Por contacto: histograma de horas (en su zona horaria) de lecturas, clics, respuestas y compras, ponderado por recencia. La hora de mayor peso que caiga dentro de la ventana legal.
- Mínimo 5 interacciones; si no, se usa la mejor hora del espacio de trabajo para ese canal.
- `preferred_channel` = el canal con mayor tasa de interacción en 90 días.

### 4.8 Puntaje de interacción (0 a 100)
Suma con decaimiento: visita al sitio, clic en un mensaje, lectura en WhatsApp, respuesta, apertura de correo (sin MPP) y compra, con pesos configurables. Sirve para **suprimir a los que no interactúan** y proteger la entrega y la calidad del número.

### 4.9 Puntaje de lead (servicios)
- **Reglas por defecto:**

| Señal | Puntos |
|---|---|
| Visitó la página de precios o servicios | +10 |
| Visita recurrente en 7 días | +5 |
| Envió un formulario | +30 |
| Clic en WhatsApp, llamada o correo | +15 |
| Correo de dominio corporativo | +10 |
| Ciudad dentro del área de servicio | +5 |
| Decaimiento semanal | −5 |

- **IA opcional:** clasifica el mensaje del formulario (intención, urgencia, presupuesto mencionado) y suma o resta hasta 20 puntos, con la razón visible.
- Umbrales «frío», «tibio» y «caliente» configurables. Un lead caliente avisa al vendedor al instante.
- **Estado (Fase 5):** `LeadScorer`. El puntaje es la suma de las razones guardadas en `leads.score_reasons` (de 0 a 100): cada señal suma **una vez por lead** con los puntos vigentes cuando ocurrió (las vistas de precios llevan la cuenta en `detail.views`); al crear el lead se leen 30 días de navegación en ClickHouse (vistas de precios, días con visita en los últimos 7, clics en WhatsApp, llamada o correo), con los visitantes del contacto de MariaDB (`contact_identities`) además de `identity_map`, y **90 s después se repite esa lectura** (`RescoreLeadHistory`): quien mira precios y llena el formulario en el mismo minuto deja su visita en el lote de la ingesta que todavía no llegó a ClickHouse; como cada señal suma una vez, repetirla no infla el puntaje. Después suman las señales en vivo. Páginas de precios o servicios por prefijo de ruta (`/precios`, `/tarifas`, `/planes`, `/servicios`, `/cotiza`, `/pricing` por defecto); correo corporativo = dominio fuera de la lista de correos personales (gmail, hotmail, outlook, yahoo, icloud, live…, más los que agregue el negocio); área de servicio = lista de ciudades del negocio (vacía, no aplica). Umbrales por defecto: tibio 30, caliente 60. **Decaimiento:** −5 por cada semana completa sin actividad desde la última señal; una señal nueva lo reinicia (`igr:leads:decay` cada noche, idempotente). **IA:** el mensaje del formulario va al modelo sin correos ni teléfonos (cola `ai`, job cifrado) y devuelve puntos de −20 a +20, la razón y el servicio si faltaba; el mensaje nunca se guarda. Sin IA o si falla, quedan las reglas. Función de IA: `lead_qualifier` (Haiku, esfuerzo bajo).

### 4.10 Estado (Fase 4)

- **Servicio `hub/ml`** (FastAPI, numpy y scipy, sin `lifetimes`, que ya no se mantiene): ajusta BG/NBD **y** su versión modificada MBG/NBD (en la clásica, quien compró una sola vez siempre está «activo»; en la modificada también puede irse) y se queda con la que mejor predice el periodo de reserva; Gamma-Gamma para el valor por compra (promedio de las compras repetidas). Compras agrupadas por día; unidades en semanas.
- **`igr:predictions:train`** (domingos; `--nightly` cada noche sin reentrenar; `--only=` por paso; `--queue`): ajusta con la historia hasta hace 90 días, compara con lo que pasó, vuelve a ajustar con todo y escribe `p_alive`, `expected_orders_90d/365d`, `churn_risk = 1 − P(activo)`, `churn_band`, `predicted_clv_12m_ws` y `predictions_at`. Cada modelo deja su corrida en `prediction_runs` con la precisión; si el servicio no responde, las predicciones anteriores se quedan.
- **Bandas de abandono calibradas** con la reserva: de los deciles de P(activo), «alto» los que volvieron a comprar a la mitad de la tasa general o menos y «medio» los que quedaron por debajo de la tasa general. Si el decil más bajo vuelve más que el promedio (no ordena), se usan los cortes 0,3 y 0,7 de `config/igr-predictions.php`.
- **Sin datos suficientes** (umbrales de este documento) la corrida queda `insufficient_data` con el motivo, el perfil muestra «Datos insuficientes: …» y el abandono usa la heurística de §4.2 (días sin comprar frente al intervalo esperado de §4.1).
- **Próxima compra (§4.1)** con la categoría principal (la más comprada) y la del primer pedido; se valida con el mismo cálculo hecho hace 90 días (cuántos de los que compraron lo hicieron a 15 días o menos de la fecha esperada, error mediano).
- **Afinidad (§4.5)** con vistas y carritos de ClickHouse (anónimos vinculados por `identity_map`), compras y reseñas de 4 o 5 estrellas, vida media de 30 días, top 5 en `category_affinity` (`[{category_id, score}]`, lo que lee el motor de recomendaciones) y `brand_affinity`. **Siguiente producto** en `product_transitions` (producto y categoría, soporte mínimo 3); «comprados juntos» sigue en `product_associations` (M16).
- **Rango de precio (§4.6)** contra los terciles del catálogo; `coupon_orders_ratio` lo mantiene `RecalculateContactStats`.
- **Mejor hora y canal (§4.7)**: lecturas, clics, respuestas y compras en la zona del contacto, con vida media de 60 días; solo horas de la ventana legal de lunes a viernes. `BestHour::forContact()` da la del contacto o la mejor del negocio por canal; las campañas «a la mejor hora» la usan cuando el contacto no tiene una.
- **Interacción (§4.8)**: visitas, aperturas sin MPP, lecturas, clics, respuestas y compras con vida media de 30 días; `100 × (1 − e^(−suma/15))`.
- **Propensión (§4.4)**: el modelo no está activo; la corrida dice por qué (umbrales o «todavía no está activo»).
- **Desde el primer día (0.33.0, revisión de módulos R12):** al terminar la importación histórica, `ProcessImportedHistory` calcula las que no necesitan el servicio (fecha esperada, abandono por días sin comprar, afinidad, siguiente producto, rango de precio, mejor hora e interacción) después del RFM y antes de los hallazgos y los grupos que las usan; con el servicio configurado, el valor futuro (y el abandono con BG/NBD) se entrena en su propia cola. Se apaga con `igr-predictions.compute_after_import` (`IGR_PREDICTIONS_AFTER_IMPORT`). **Cuándo estará lista** cada una (`PredictionSchedule::readiness`, con las mismas horas del programador: cada noche a las 03:40 y el reentrenamiento los domingos a las 04:20): «se calcula al terminar de importar», «aparece en unos minutos» (hasta 2 horas después de terminar la importación sin corrida nueva), «aparece cuando tengas 300 clientes con 2 o más compras; hoy tienes 120» (y, el valor futuro, los meses de historia; se revisa cada noche o cada domingo), «necesita el servicio de predicciones» o la fecha del próximo cálculo; nunca «Datos insuficientes» sin más. **Prender la estrategia que la usa:** el riesgo de abandono y «Alto valor y en riesgo» con «Recupera a quien dejó de comprar» (`winback`), la próxima compra y «Compran pronto» con la de reponer (`replenishment`) y el siguiente producto con la venta cruzada (`cross_sell`): un botón la prende; si le falta algo, lleva a su pantalla, y si ya está prendida, la enlaza.
- **Cuando algo falla (0.84.0, `RunPredictionsJob`):** los pasos que fallan se repiten solos a los 15 minutos, 1 hora y 4 horas, solo esos; si el valor futuro sigue sin entrenarse, la corrida de cada noche lo intenta otra vez sin esperar al domingo. Mientras tanto siguen valiendo las cifras de la última corrida buena (hasta 21 días, `PredictionRun::KEEP_DAYS`): la pantalla y el perfil las muestran con su fecha y dicen cuándo no se pudo actualizar, y el abandono por reglas no las pisa. Cada tipo de corrida (la de la noche, el entrenamiento, el del final de la importación) tiene su propio candado, y «Volver a entrenar» responde si quedó en cola (`queued`) o si ya se estaban calculando (`running` en `GET /predictions`). El error técnico queda para el registro (`metrics.error`, sin datos personales) y nunca llega a la pantalla: ahí se dice en palabras que no se pudo y que se intenta otra vez.
- **Grupos con un clic (0.78.0, `PresetSegments`):** «Alto valor y en riesgo», «Compran pronto» y «Sin interacción» solo se pueden crear cuando ya hay predicciones para armarlos; mientras tanto, el botón está apagado y dice por qué. Si el negocio ya tiene un grupo con esas condiciones (aunque le cambiara el nombre), el botón lo abre en lugar de crear otro igual. Sin el valor a futuro (no hay servicio de predicciones o todavía faltan datos), «Alto valor y en riesgo» se arma con lo que cada cliente ya compró (el 25 % que más ha comprado); cuando el valor a futuro aparece, el grupo que ya existe sigue siendo el mismo (0.84.0).
- **Medido con la tienda demo** (3.660 clientes, 10.000 pedidos, reserva de 90 días): MBG/NBD elegido; predijo 634 compras y hubo 727 (−12,7 %, correlación 0,65 por cliente); ingresos −10,7 %; AUC de P(activo) 0,67 (BG/NBD clásico: 0,21). Próxima compra: 13,9 % a 15 días o menos, error mediano de 65 días (confiabilidad baja con estos datos sintéticos).

---

## 5. Motor de hallazgos

Los detectores se ejecutan cada noche (o cada semana, según el detector). Cada hallazgo guarda `facts` (JSON con todas las cifras), severidad, **impacto estimado en dinero con sus supuestos explícitos**, acción recomendada (enlace o «crear con 1 clic») y vigencia. No se repite un hallazgo descartado durante 30 días salvo que empeore más de un 50%.

### 5.1 Detectores

**Ventas y embudo**
1. **Caída de conversión** del checkout o del carrito frente a las 4 semanas anteriores, con una prueba z de proporciones (p < 0,05 y caída > 15%), segmentada por dispositivo, navegador y método de pago. **Se cruza con los eventos `site.changed`**: «La conversión del checkout en móvil bajó de 2,1% a 1,3% desde el 10 de noviembre; ese día se actualizó el plugin X».
2. **Método de pago problemático:** tasa de fallos o de pedidos pendientes nunca pagados muy por encima de lo normal (PSE, transferencia, Efecty).
3. **Productos muy vistos que poco se venden:** decil inferior de conversión vista → compra con tráfico alto. Revisar precio, fotos, stock y descripción.
4. **Productos con alto abandono en el carrito.**
5. **Búsquedas frecuentes sin resultados**, con la propuesta de crear un sinónimo en Imagina Search o el producto.
6. **Productos estrella con stock bajo:** días de inventario menores a 14 al ritmo actual de ventas.
7. **Páginas lentas que pierden ventas:** si hay Web Vitals (Imagina Turbo), conversión por banda de LCP o INP en páginas con tráfico.

**Clientes**

8. **Clientes valiosos en riesgo:** cuántos son «No podemos perderlos» o «En riesgo» y cuánto dinero histórico representan.
9. **Primera compra estancada:** clientes de 1 pedido que superaron el tiempo mediano hasta la segunda compra sin flujo activo.
10. **Concentración:** el 10% de los clientes genera el X% de los ingresos, con el riesgo y la sugerencia de programa VIP.
11. **Canal con el mejor LTV frente al de menor CAC:** «Los clientes de Google valen 2,1× más a 180 días que los de Meta».
12. **Producto de entrada ganador:** el que crea los clientes de mayor LTV, con la sugerencia de usarlo en los anuncios.
13. **Ciudad con potencial:** mucho tráfico y baja conversión (¿envío caro o lento?) o ventas creciendo rápido.
14. **Dependencia de descuentos en aumento:** el porcentaje de pedidos con cupón sube y el margen baja.

**Mensajería**

15. **Flujo esencial inactivo:** por ejemplo, sin carrito abandonado activo, con el dinero estimado que se pierde = carritos abandonados de 30 días que no terminaron en compra (0.84.0: el que ya compró no es una venta perdida; la misma cuenta es el potencial de la estrategia) × tasa de recuperación de referencia conservadora (configurable; 5% por defecto) × ticket.
16. **Calidad del número de WhatsApp bajando**, o una campaña con bloqueos y bajas altos.
17. **Reputación del correo:** rebotes > 2% o quejas > 0,1%.
18. **Fatiga:** contactos con más de N mensajes por semana y bajas en aumento.

**Medición**

19. **Conversiones desde el servidor fallando**, o con baja proporción de datos coincidentes.
20. **Desfase de datos:** pedidos de WooCommerce frente a pedidos recibidos > 2% (problema de conexión).

**Servicios**

21. **Leads sin respuesta en 15 minutos.**
22. **Formulario con baja conversión**: vistas de la página frente a envíos.
23. **Cierre por fuente:** la fuente con más leads frente a la fuente con más leads ganados.

**Calendario**

24. **Momento comercial cerca** (rediseño v2 §11.5): unas semanas antes del día sugerido para la campaña de un momento del calendario comercial del país que aplica al negocio (tipo y vertical), si todavía no tiene su campaña: «Día de la Madre, 10 de mayo: tu campaña ya está lista para revisar», con «Crear la campaña» en un clic (borrador). El título dice la fecha y no los días que faltan, porque se guarda y al día siguiente ya serían otros (0.84.0); los que faltan («Faltan 25 días») los cuenta la pantalla al mostrarla. Sin dinero estimado. Si la fecha tiene su propio WhatsApp y el negocio, con un número oficial, todavía no lo prepara, agrega una línea: conviene prepararlo antes en el calendario para que nombre la fecha, porque Meta lo revisa una sola vez y sirve todos los años (0.85.0, `modulos.md` M10); no lo manda solo.


**Conversaciones** (0.29.0, revisión de módulos R7; categoría `conversations`, la primera de la lista). Las ventas salen de las de conversaciones de `MoneyGenerated::listSales` (la misma cifra del Inicio), solo con personas que son clientes o posibles clientes (`ContactRelationship::onlyBusiness`), y el dinero es un estimado redondo (dos cifras significativas, `ChatSignals::round`). Lo común está en `Insights\Detectors\ChatSignals` (primer entrante de cada chat y la primera respuesta después, en lote; ventas por persona dentro de la ventana de clic; si la IA atiende todo).

25. **Chats que esperaron y compraron menos** (`chats_waited`, semanal): de los chats de 30 días que ya tuvieron la ventana de clic para comprar, cuántos compraron de los atendidos en 5 minutos frente a los que esperaron más de una hora o no tuvieron respuesta. Con 15 o más de cada lado, 3 compradores rápidos, 3 puntos de diferencia y 1,5 veces la compra: «Los chats que esperaron más de una hora compraron 5 %; los atendidos en 5 minutos, 40 %». Impacto = chats que esperaron × diferencia × venta promedio del chat. Acción: «Prende la atención automática» (`bandeja/agente?seccion=atiende&parte=horario`) o, si la IA ya atiende todo a toda hora, «Ver los que esperan» (`bandeja`).
26. **Temas que la IA pasa a tu equipo** (`ai_handoff_topics`, semanal): por tema de las notas de los chats con IA de 30 días (`ai_conversation_scores`), los traspasos de la IA por algo que se le puede enseñar (`needs_person` o `unverified_numbers`; no cuando el cliente pidió una persona, estaba molesto, ya compraba o agendó). Con 5 traspasos y 6 de cada 10 chats del tema, hasta 3 temas: «La IA pasó a tu equipo 6 de 8 chats sobre «Envíos a otras ciudades»», con «Enséñale esto» (la biblioteca del agente). Sin dinero.
27. **Enlaces de pago del chat sin pagar** (`chat_links_unpaid`, cada noche): de los enlaces para comprar o pagar de la bandeja o la IA de 14 días (hasta ayer), los que siguen sin pagar según `SellStatus` y sin otra compra de la persona después; con 5 enlaces y 3 sin pagar. Impacto = sin pagar × `chat_link_recovery_rate` (20 %, editable) × venta promedio del chat de 90 días. Acción: «Ver los chats y hacer seguimiento».
28. **Chats de anuncios sin respuesta** (`ad_chats_unanswered`, cada noche): de los chats que llegaron de un anuncio en 7 días (`ad_chat_arrivals`, la fuente de «Chats y ventas»), los que no tuvieron respuesta o la tuvieron después de una hora; con 3 y el 20 %. Impacto = esos chats × cuántos de los chats de anuncios de los 90 días anteriores atendidos a tiempo compraron × su venta promedio (solo con 10 de base y un comprador; si no, solo el conteo). Acción como en el 25.
29. **Llamadas de WhatsApp perdidas** (`calls_missed`, cada noche; 0.35.0, `docs/diseno/llamadas-whatsapp.md` §6): de las llamadas entrantes de 7 días ya terminadas (sin familia, amigos ni equipo), las que nadie contestó (nadie disponible, fuera de horario, se acabó el tiempo, rechazadas o el cliente colgó). Con 5 llamadas y 3 perdidas, cuando la parte perdida sube 15 puntos o más frente a las 4 semanas anteriores (con 10 llamadas de base) o, sin base, cuando se pierde la mitad o más: «Esta semana se perdieron 40 % de las llamadas de WhatsApp; antes, 10 %». Impacto = perdidas × cuántos de los que hablaron con el equipo en 90 días compraron × su venta promedio (las ventas `conversations` de `MoneyGenerated`; con 10 contestadas y un comprador; si no, solo el conteo). Acción según el motivo que más pesa: «Revisa tu horario de atención» (`ajustes`), «Revisa quién contesta llamadas» (`equipo`) o «Ver los chats que esperan» (`bandeja`), con el enlace a las cifras de llamadas (`bandeja?tab=metricas`). Sin el interruptor de la plataforma no corre.

30. **Un anuncio trae a cada persona que llega a su cita por mucho menos que otro** (`ad_cost_per_visit`; 0.94.0): la conclusión de §1.9 en 30 días. Impacto = personas que llegaron por el caro × lo que costó de más cada una; si no llegó nadie, lo que se gastó en él. La acción lleva a la cuenta de anuncios: la app no cambia presupuestos.

### 5.2 Impacto estimado
Siempre conservador, con el supuesto visible: «Estimación: 37 clientes × 18% de reactivación de referencia × $185.000 de ticket = **$1.232.100**. Supuesto editable». Nunca se presenta como promesa. Si no hay con qué calcularlo (todavía no hay ventas), no se dice: nunca «$0 en juego» (0.84.0).

En las pantallas el impacto se muestra redondeado a dos cifras y con «unos» («unos $1,2 M en juego»; `formatEstimate` en la SPA, 0.33.0, revisión de módulos R13): la cifra exacta solo aparece en la fórmula del supuesto, donde se ve de dónde sale. Así nadie lo lee como una cifra medida.

### 5.3 Estado (Fase 4)
- **Detectores:** los 23 de §5.1 funcionan (`App\Domain\Intelligence\Insights\DetectorCatalog`, con número, categoría y cadencia). Los de servicios (21 a 23) llegaron en la Fase 5 con los leads: **#21** (nocturno) leads de los últimos 7 días que esperaron más de 15 minutos, con el dinero en juego = abiertos sin respuesta × tasa de cierre de 180 días × valor promedio ganado; **#22** (semanal) la página con formulario que convierte menos de la mitad del promedio de las páginas con formulario (28 días, al menos 200 vistas); **#23** (semanal) la fuente con más leads frente a la que más leads ganados deja (90 días, al menos 5 leads por fuente), si la de volumen cierra a la mitad o menos.
  - **Nocturnos:** 1, 2, 6, 8, 9, 15, 16, 17, 19, 20 y 24 (este, en la categoría de mensajería, llegó con el calendario comercial: avisa desde 14 días antes del envío sugerido hasta el día del momento, vence ese día y deja de salir cuando la campaña existe; acción `calendar_campaign`).
  - **Semanales:** 3, 4, 5, 7, 10, 11, 12, 13, 14 y 18. Corren en la última revisión antes del informe del lunes a las 7:00 —la noche del domingo en América—, al terminar la importación de la tienda o si nunca corrieron (0.84.0: antes, el lunes por la noche, y el informe llevaba las de hacía casi siete días; `igr:insights --all` los fuerza; `--detector=` corre solo los que se nombren).
- **Umbrales** (`config/igr-insights.php`):
  - **#3:** tráfico en el cuartil superior y conversión en el decil inferior, con al menos 30 vistas.
  - **#4:** abandono de 70 % o más y 20 puntos sobre la mediana, con al menos 20 veces agregado.
  - **#5:** al menos 5 búsquedas por término. Se descartan las que parecen correos o teléfonos.
  - **#9:** la mediana propia de días hasta la segunda compra (45 días con menos de 30 casos), clientes del último año y sin el flujo 9 activo.
  - **#10:** el 10 % de los clientes genera el 50 % o más.
  - **#11 y #12:** 1,5 veces o más el valor a 180 días, con 30 clientes por canal o 20 por producto.
  - **#13:** al menos 200 sesiones y el 5 % del tráfico, con la mitad o menos de la conversión del sitio.
  - **#14:** sube 10 puntos o más.
  - **#16:** calidad amarilla o roja, o una campaña con 2 % de bloqueos (131050) y bajas.
  - **#17:** rebotes sobre 2 % o quejas sobre 0,1 % en 14 días.
  - **#18:** más de 3 mensajes de marketing por semana y bajas que suben un 20 %.
  - **#19:** fallos sobre 10 %, o menos de 2 claves coincidentes en promedio.
- **#7 Páginas lentas:** necesita Web Vitals (`page.vitals` con `lcp_ms`, que enviará Imagina Turbo). Sin ellos se salta, y la pantalla de ajustes muestra el motivo.
- **#11 Canal con mejor LTV:** compara el valor a 180 días por canal; el costo de adquisición entra cuando haya gasto en anuncios por canal **[verificar]**.
- **Impacto:** es un producto de factores (`Impact`/`Term`) guardado en `insights.impact_assumptions.formula`. Los supuestos editables por espacio de trabajo viven en `insight_assumptions`; sin fila, aplica el valor por defecto de `config/igr-insights.php`:
  - reactivación: 18 %;
  - recuperación de pedidos sin pagar: 30 %;
  - recuperación de carritos: 5 %;
  - segunda compra con un flujo: 10 %;
  - brecha cerrada al mejorar un producto: 25 %;
  - abandono de más recuperado: 20 %;
  - búsquedas sin resultado que comprarían: 25 %;
  - brecha cerrada en una ciudad: 25 %.

  Cambiar un supuesto recalcula al instante los hallazgos abiertos que lo usan.
- **La lista en calma (0.84.0):** lo que comparten todas no se repite en cada recomendación: cuándo se revisó va arriba, la insignia es solo para «Urgente» y «Atención» (una oportunidad es lo normal) y «Nueva» sale si hay otras que ya viste. El botón dice la acción entera, una vez, también en el detalle. En «Cómo se calculan» (antes «Supuestos y detectores»), «Guardar» aparece al cambiar un valor.
- **Donde no llegan pedidos (0.95.0, `DetectorCatalog::withoutOrders`):** «Cómo se calculan» y la lista vacía muestran solo lo que ahí puede encontrar algo: chats, mensajes, anuncios, contactos y citas. Los de ventas y clientes, la automatización que falta y la diferencia con la tienda salen de los pedidos, y de los supuestos queda el de los enlaces de pago del chat. Si todavía no se sabe con qué está hecha la web, todo.
- **Vigencia y repetición:** un hallazgo vale 7 días (nocturno) o 14 (semanal) y vence aunque su detector no corra. Uno descartado no vuelve en 30 días salvo que su impacto, o su magnitud si no tiene impacto en dinero (#10 a #12, #16 a #20), empeore más de un 50 %.
- **La noche va por pasos (0.84.0, `RunNightlyIntelligence`):** visitas por día, RFM y hallazgos corren cada uno por su cuenta: si uno falla (la base de las visitas se cayó), los demás salen. Lo que faltó se repite a los 10, 30 y 90 minutos, solo eso; de los hallazgos, solo los detectores que fallaron. Agotados los reintentos queda como trabajo fallido, a la vista de la plataforma.
- **«Hacer ahora» con 1 clic:**
  - activa el flujo de la biblioteca (#4 y #15 carrito abandonado, #9 segunda compra);
  - o crea la campaña con los grupos del sistema ya elegidos (#8: «En riesgo» **y** «No podemos perderlos», los dos que suma su cifra; desde la 0.89.0, `InsightAudience`: antes solo iba el primero y quienes más han comprado se quedaban por fuera), por un canal que el negocio tiene (0.84.0, `CampaignChannel`: el correo si está conectado, que no cobra por mensaje; si no, el WhatsApp que manda campañas; antes salía por correo aunque no hubiera uno), o la del calendario comercial (#24);
  - o, desde la 0.33.0 (revisión de módulos R11), prende la estrategia (`activate_strategy`, con los valores recomendados de `ActivateStrategy`), crea el grupo con las condiciones del hallazgo (`create_segment`, validado por `SaveSegment`) o baja el límite de mensajes de promoción por semana de cada persona (`limit_frequency`, `settings.frequency.marketing_per_week`, que lee `SendPolicy`; nunca lo sube);
  - y marca el hallazgo como atendido, **solo si quedó funcionando** (0.84.0). Si la automatización queda en borrador por algo que falta (`flow_draft`), ya existía apagada (`flow_off`: su pantalla pregunta qué hacer con quienes quedaron a medias), a la estrategia le falta un paso (`strategy_needs_setup`) o no hay por dónde enviar la campaña (`channel_missing`), lleva a terminarlo y el hallazgo **sigue abierto** con `recommended_action.started`. Esperar a que Meta apruebe los textos cuenta como hecho (`flow_waiting`): se prende sola.
- **Las abiertas se leen de un solo lugar (0.84.0, `Insights\Queries\OpenInsights`):** Recomendaciones, el Inicio, Resultados, la entrada de Resultados, los informes, el analista y el servidor MCP. Antes de darlas las pone al día, sin esperar a la noche: despierta las pospuestas cuya fecha pasó y, si lo que pedían prender ya está prendido (`StrategyCatalog::ON`, desde donde se haya prendido):
  - las que decían que una automatización estaba apagada (`activate_flow`) y las que se empezaron con un clic quedan **atendidas** desde el momento en que se prendió (`done.result = turned_on`), con lo que venda;
  - las demás (la estrategia solo aliviaba el problema: se cayó la conversión, se agota un producto) **siguen abiertas** con el enlace para revisarlo en lugar del botón.
  - si es una fecha del calendario comercial (#24) y ya llegó, la vence: no se ofrece preparar la campaña de un día que pasó.
- **Los datos, en palabras (0.84.0, `Insights\Support\InsightFacts`):** «Los datos» del detalle dicen «Dónde: Dispositivo», «Cuál: Celular» o «Automatización: En pausa», no claves de programación. Lo que solo usa el hub (el estadístico, la magnitud para saber si empeoró, la clave de la plantilla) no sale; cada dato tiene su nombre en `insights.facts` y la pantalla no muestra el que no lo tenga. La IA y el servidor MCP reciben los mismos. Una prueba (`insightsOf`) falla si un detector guarda un dato sin nombre.

  **Acciones que resuelven (0.33.0, R11):** diez detectores dejaron de decir «Revisa X en Analítica» y proponen lo que lo arregla, y solo lo que el espacio de trabajo puede hacer ya (una estrategia ya prendida, «pronto» o fuera del plan no se propone y se pasa a la siguiente opción):

  | # | Detector | Acción |
  |---|---|---|
  | 1 | Caída de conversión | Prender la recuperación del paso que cayó (carrito, checkout o pago pendiente), con «Ver el embudo» al lado |
  | 3 | Vistos y no comprados | Prender «Productos vistos» (`browse_abandonment`); si ya está, mejorar la ficha del producto en el administrador de la tienda |
  | 5 | Búsquedas sin resultado | Crear el producto en la tienda con el nombre ya escrito (`post-new.php?post_type=product&post_title=…`) |
  | 6 | Estrellas con poco stock | Prender «Avísame cuando llegue» (`back_in_stock`); si ya está, abrir el producto en la tienda para reponerlo |
  | 7 | Páginas lentas | Medir la página en PageSpeed, con «Ver el sitio» al lado |
  | 11 | Valor por canal | Prender las audiencias hacia los anuncios (`ads_audiences`) o, si no, las conversiones (`ads_conversions`) |
  | 12 | Producto de entrada | Crear el grupo de quienes lo vieron en 90 días y no han comprado |
  | 13 | Ciudad con potencial | Crear el grupo de esa ciudad |
  | 18 | Fatiga | Bajar el límite de mensajes de promoción por semana a lo que recibe hoy cada persona, si el límite está por encima |
  | 22 | Formularios que no convierten | Poner el botón de WhatsApp (`whatsapp_button`) o prender el chat en la web (`web_chat`) |

  Las páginas de la tienda se abren en otra pestaña y solo con `http` o `https` (el sitio WooCommerce conectado más antiguo). Siguen como enlace a su pantalla, porque ya llevan a donde se resuelve: calidad de WhatsApp (#16), reputación del correo (#17), conversiones que fallan (#19), fuente de leads que cierra (#23) y cambios en los datos (#20). Una estrategia a la que le falta un paso (un destino de anuncios, un número) lleva a ella **sin** cerrar la recomendación, que queda atendida cuando se prende; prenderla desde aquí pide los mismos permisos que en su pantalla. Cada acción puede traer un segundo enlace al lado (`also`, «Ver el embudo») para revisar antes de hacer.

  **Lo que vendió cada atendida (R11):** lo que dejó «Hacer ahora» queda en `recommended_action.done` (`result`, `at` y `refs`: los flujos, las campañas y los grupos que creó o prendió; un flujo que ya estaba activo antes de la recomendación no cuenta). Las ventas de esos flujos y campañas desde ese momento salen **solo** de `MoneyGenerated::forSources` (`Insights\Queries\ActionedSales`): la pestaña «Atendidas» y el detalle dicen «Vendió $X en N pedidos desde que la atendiste», «Aún sin ventas» o «Esta acción no se mide en ventas» (un enlace, un grupo, el límite de mensajes o una marcada a mano), y la casilla «Atendidas este mes» suma lo del mes sin contar dos veces una automatización que prendieron dos recomendaciones.

  Los demás llevan a la pantalla indicada.
- **Para la IA:** `TopInsights::facts(Workspace, int $limit = 5)` da los hallazgos abiertos por impacto como hechos, sin datos personales, con la fórmula escrita. Lo usa el analista semanal.

---

## 6. IA

### 6.1 Principios
- Proveedor: Anthropic con su SDK oficial para PHP (`anthropic-ai/sdk`; se eligió en lugar de Laravel AI SDK porque es el que documenta Anthropic y trae salidas estructuradas, herramientas estrictas, caché de prompts y respaldo ante rechazos). Por defecto `claude-sonnet-5-5` para análisis, copiloto y agente, y `claude-haiku-5-5` para clasificación, moderación y resúmenes cortos. Se configura por función (`config/igr-ai.php`).
- **Modelo y esfuerzo desde el panel (0.3.0):** las funciones van en dos grupos: el **principal** (analista semanal, «Pregúntale a tus datos», el asistente «Pregúntale a la IA», copiloto, contenido, agente de ventas y reporte mensual) y el **rápido** (clasificar mensajes, moderar reseñas, resúmenes y las funciones de leads). En Plataforma → Ajustes → IA se elige el modelo y el esfuerzo de cada grupo y, en «Avanzado», los de una función concreta, que mandan sobre su grupo; vacío, cada función usa lo de fábrica (`App\Domain\Intelligence\Ai\Support\AiModels::resolve`). Se ofrecen los modelos de `igr-ai.catalog` (Claude Fable 5.2, Opus 5.5, Sonnet 5.5 y Haiku 5.5), cada uno con su precio en `igr-ai.pricing` (lo usan el medidor y el tope) y los esfuerzos que admite (`low` a `max`); el hub no guarda un esfuerzo que el modelo elegido no admite y, si el modelo cambia después, no lo manda. Claude Haiku 5.5 no tiene el respaldo del servidor ante rechazos: a sus llamadas no se les pide. «Probar la IA» hace una pregunta corta con la clave guardada y dice en palabras qué pasó (respondió con su latencia y su costo, clave inválida, sin saldo, modelo no disponible, demasiadas peticiones, proveedor saturado o sin red); no se cobra a ningún espacio de trabajo. **Cuando una llamada falla (0.5.1):** `AiProviderError` lee lo que contestó Anthropic en una clave estable (`auth`, `billing`, `permission`, `model`, `schema`, `beta`, `bad_request`, `rate_limit`, `overloaded`, `timeout`, `network`) y un detalle técnico corto sin la clave ni datos de contactos, que viajan en `AiUnavailable` y se muestran al administrador de la plataforma (el chat de prueba del agente, «Pregúntale a la IA» y la revisión de la instalación, que también dice si la última llamada falló). Un 400 por las herramientas `strict` (la API limita la complejidad sumada de sus esquemas: 20 herramientas, 24 parámetros opcionales, 16 con tipos unión y un límite interno), por el formato o por el respaldo del servidor se repite una vez sin `strict` y sin el respaldo; si funciona, el gateway sigue así 6 horas con esa clave y ese modelo (`AiHealth`). Los handlers de las herramientas no confían a ciegas en los tipos. **Tiempo máximo (0.77.0):** cada llamada se corta antes de que se acabe el tiempo de su trabajo en la cola (`AiDeadline`), y lo que queda se reparte con el reintento, así un proveedor colgado termina en un traspaso y no en un trabajo muerto. **Lo que se pide desde el panel (0.84.0, `PanelAi`):** «Sugerir», «Mejorar», «Pregúntale a la IA», «Probar el agente», el copiloto y los demás botones esperan la respuesta dentro de su petición, en los mismos hilos que atienden la bandeja. Todo lo que una petición le pide a la IA cabe en 45 segundos (PHP corta a los 60) y solo la mitad de los hilos del servidor web puede estar esperándola; con los cupos tomados responde enseguida «La IA está atendiendo otros pedidos. Inténtalo de nuevo en unos segundos.». Si la IA no respondió, «Sugerir» y «Preparar otra respuesta» dicen el motivo en lugar de «no tengo una sugerencia». Lo de la cola (el agente en los chats, los resúmenes, los clasificadores) no usa esos cupos.
- **Quién paga y claves propias (0.70.0):** el administrador de la plataforma decide en **Plataforma → Ajustes → IA → ¿Quién paga la IA?**: «La plataforma con estos modelos, y cada negocio puede usar su propia clave» (por defecto), «Solo la plataforma» o «Solo la clave de cada negocio» (la plataforma no paga nada). La plataforma solo da los modelos y el esfuerzo que configuró. Si un negocio quiere otro modelo, más esfuerzo u otro proveedor, conecta su clave en **Ajustes → IA** (Anthropic, OpenAI, Google Gemini u OpenRouter) y elige el modelo y el esfuerzo del grupo principal, del rápido o de cada función; lo que gasta con su clave lo cobra su proveedor, no cuenta en el cupo del plan y se ve aparte en Consumo. Lo que no eligió sigue con la plataforma mientras pague; si no paga, usa su clave de Anthropic con los modelos de fábrica, y si no tiene clave la función usa su plantilla sin IA. Las reglas de esta sección valen igual con cualquier proveedor: mismos hechos, misma validación de cifras, mismos datos mínimos. La clave se guarda cifrada, se prueba al conectarla y nunca se muestra completa ni se escribe en los registros. **Si deja de servir (0.77.0)** —sin saldo, revocada, sin permiso o sin acceso al modelo elegido— se avisa a dueños y administradores en el panel y por correo, una vez por problema y otra al resolverse, y cuenta como motivo de «la IA no está respondiendo» con el botón a Ajustes → IA; se quita sola con la primera respuesta buena.
- **Cuánto va con la clave propia y cuánto le cuesta a la plataforma (0.71.0):** cada llamada con la clave del negocio guarda su proveedor y su costo. OpenRouter dice el costo real; Claude se calcula con su precio de lista; OpenAI y Google Gemini no lo dicen en la respuesta, así que se estima con el precio que escriba el negocio o con la lista pública de precios de modelos (la de OpenRouter, que se trae una vez al día sin clave y sin ningún dato de clientes). Un modelo sin precio queda en cero y se le pide al negocio el suyo; al guardarlo se recalcula lo del mes. En **Ajustes → IA** el negocio ve lo que va del mes con su clave por proveedor y modelo, el cierre al ritmo que va, sus precios y una calculadora (lo de este mes o los tokens que escriba, con otro modelo). En **Plataforma → IA** quien administra la plataforma ve lo que le debe pagar a Anthropic en el mes por la clave de la plataforma (estimado con los precios de lista, en USD y COP, con la proyección al cierre), en qué se va y lo de cada cliente frente a su tope y a su plan. Son estimados: la cifra exacta está en la factura de cada proveedor.
- **Tope de la clave propia (0.78.0):** en Ajustes → IA el negocio puede poner un tope mensual en dólares a su propia clave (`workspaces.settings` → `ai.own_budget_usd`, `PUT ai/budget`, 1 a 100.000; auditoría `ai.own_budget_updated`). Nace sin tope. Avisa al 80 % y al 100 % en la app y por correo (`UsageAlerts`, uno por umbral, mes y tope) y al llegar se detiene lo que usa esa clave hasta el 1 del mes o hasta que lo suban o lo quiten: el motivo es `own_budget` en `AiAvailability` y en cada pantalla lleva a Ajustes → IA. Cuenta el mismo costo estimado de arriba, así que un modelo sin precio no suma.
- **Sin clave, se ofrece ponerla (0.81.0):** si el plan trae la IA pero el negocio debe usar su propia clave y no la ha puesto (o no eligió modelos), el motivo es `own_key` (o `own_models`), no `disabled` ni un tope agotado: las pantallas ofrecen ponerla en Ajustes → IA y Consumo no muestra un tope de la plataforma que no aplica.
- **Mínimo de datos personales:** al analista se le envían agregados y hechos, no perfiles. Al agente de la bandeja, solo la conversación y los datos que necesita, consultados con herramientas.
- **Validación numérica:** todo número del texto generado (regex con miles, decimales y porcentajes) debe existir en `facts`. En los informes y análisis internos se acepta el redondeo; **en todo lo que lee un cliente las cifras son exactas** (0.75.0, `NumberValidator::exact`): el precio tal cual, un porcentaje solo si el negocio dio ese porcentaje, y «2x1», «mitad de precio», «80 mil» u «ochenta mil pesos» también cuentan como cifras. El precio que propone el cliente («¿me lo dejas en 50.000?») no respalda un precio. Vale para el agente del chat, el seguimiento, los comentarios, las respuestas a reseñas y preguntas, los mensajes a leads, la reactivación, las campañas y los textos para el cliente que redacta la IA. Si falla, se regenera una vez; si vuelve a fallar, se usa la plantilla sin IA.
- **Cifras al uso de cada país (0.78.0, `NumberStyle`):** en México los precios van con coma de miles y punto decimal («$1,250.50») en los chats, los informes, los hallazgos y los resúmenes, y el validador lee las cifras en ese formato; en Colombia y Venezuela siguen con punto de miles.
- Costo registrado en `ai_usage`. Límites por plan y caché de prompts. Desde la 0.40.0 la parte que pidió una persona con la sesión abierta también se registra en `ai_usage_users` (por día, persona y función; `AiActor`), así la pantalla Consumo (modulos.md M21) dice quién la usó y cuánto fue automático (el total menos las personas).
- Todo texto generado se marca como tal en la interfaz y se puede editar antes de usar.

### 6.2 Analista semanal
- Lunes a las 7:00 en la zona horaria del espacio de trabajo.
- Entrada: KPIs de la semana contra la anterior y contra el promedio de 4 semanas, más los 5 hallazgos principales (`facts`). Los cambios ya van calculados: en porcentaje y, si es una tasa (la conversión), en puntos (`cambio_vs_anterior_puntos`, 0.84.0; §1).
- Salida en español, de 250 palabras como máximo: qué pasó, por qué (solo si los hechos lo respaldan) y **3 acciones** con botón para ejecutarlas.
- Se entrega por correo y opcionalmente por WhatsApp al dueño, y queda en `ai_reports`.
- **Los botones llevan a donde se hace (0.84.0, `InsightActions::button`):** la pantalla de la acción, la página de afuera (el administrador de la tienda, PageSpeed) o la recomendación si se hace con un clic; «Ver la automatización» abre esa de la biblioteca (`flujos?biblioteca=CLAVE`). Los hechos dicen también lo que ya está prendido (`ya_prendido`) y lo siguiente que conviene prender (`sugerencias`, el mismo orden de Estrategias): ni la IA ni el texto sin IA piden activar lo que ya funciona, y sin IA las acciones salen primero de las recomendaciones abiertas.

### 6.3 «Pregúntale a tus datos»
- Pregunta en lenguaje natural → el modelo devuelve una **consulta estructurada** sobre la capa semántica por *tool use*: métricas del catálogo §1, dimensiones (fecha, canal, ciudad, producto, categoría, segmento, dispositivo, método de pago), filtros y rango.
- **El hub ejecuta la consulta**; el modelo nunca escribe SQL. Siempre se aplica `workspace_id`.
- Responde con una tabla o gráfico y 2 a 3 líneas de explicación. Ofrece «Guardar como segmento» o «Agregar al tablero».
- **Consultas fijadas y reintento (0.78.0):** una consulta fijada sigue al calendario: «este mes» es siempre el mes en curso, deducido de la pregunta y de las fechas guardadas (`SavedPeriod`, también en las ya fijadas), y la tarjeta muestra las fechas; un periodo concreto («noviembre de 2026») no se mueve. Si la IA falla, la respuesta dice que la pregunta está bien y ofrece «Preguntar otra vez».
- **Si los datos no responden (0.84.0):** la base caída u ocupada (`DataUnavailable`) no es culpa de la pregunta: la respuesta lo dice, ofrece reintentar (`fallback_reason = data`; una pregunta rápida se repite sin IA) y a la IA no le llega el error técnico. **Fijar** una respuesta y **guardarla como grupo** son dos cosas: hacer una no quita la otra (`pinned` y `segment_saved` en `ai/ask`).
- **Dos pantallas, cada una con lo suyo (0.84.0):** «Tus datos con IA» (`inteligencia`) trae la caja con tres ejemplos, las consultas fijadas (una tarjeta por consulta; quitarla se puede deshacer) y, solo si ya hubo uso, una línea con lo que va del mes; «Pregúntale a tus datos» (`inteligencia/preguntale`) trae todas las preguntas y las respuestas. Sin IA, el motivo y su arreglo se dicen una vez (`AskOff`) y quedan las respuestas al instante, que no la usan. Una tabla larga muestra sus primeras 12 filas (6 en una consulta fijada) y abre el resto.
- **Chats, leads y citas (0.29.0, revisión de módulos R8):** el catálogo suma `chats` (conversaciones con un mensaje del cliente en el periodo, sin el historial de la app de WhatsApp), `chat_sales` (lo vendido desde los chats: la IA, el equipo y los leads ganados que llegaron por un chat), `chat_orders`, `ai_chat_sales`, `team_chat_sales`, `leads_new`, `leads_won`, `leads_won_value`, `appointments_booked`, `appointments_completed` y `appointments_no_show`. Responden «¿cuánto vendieron mis chats?» con **las mismas cifras** del Inicio, Resultados y los informes (`MoneyGenerated::listSales(..., 'conversations')` y `ChatResults::customerMessages`), no con otra cuenta. Solo se parten por fecha (día, semana o mes en la zona del negocio) y no llevan los filtros de canal, dispositivo ni ciudad: la consulta lo rechaza con el motivo y el modelo puede corregir; los filtros que mande por costumbre se ignoran. Se pueden pedir junto con las ventas en la misma consulta. También en la API (`GET /api/v1/analytics/query`) y el MCP (`run_metric_query`).
- **«Pregúntale a la IA» en toda la app (0.3.0):** un panel lateral que se abre desde cualquier pantalla (botón de la barra lateral y de la barra del celular, ⌘J / Ctrl+J o «Preguntar a la IA: …» en ⌘K), para quien tiene el permiso de IA (`useAi`). Sabe en qué pantalla está la persona por la URL (inicio, perfil de un cliente, grupo de clientes, campaña, automatización, conversación de la bandeja, leads, resultados) y sugiere preguntas para esa pantalla. Con la misma herramienta `run_metric_query` y la misma validación de cifras, le pasa al modelo los **hechos ya calculados de esa pantalla** (`AssistantContext`: del perfil, lo agregado sin nombre, correo ni teléfono; del grupo, su tamaño, su cambio en 30 días y sus compras; de la campaña y la automatización, sus resultados; de la conversación, su estado e intención y el perfil del cliente; de los leads, los abiertos por etapa, los calientes y lo ganado en el mes), solo si la persona puede ver eso con su rol, y las últimas 3 preguntas del panel. Puede proponer **un** siguiente paso (`suggest_next_step`): un borrador de campaña o de automatización con el copiloto (se abre el copiloto con el pedido, que también se valida: sin cifras inventadas) o ir a una pantalla; nada se crea ni se envía sin que la persona lo revise. Con la IA apagada dice cómo encenderla (al administrador de la plataforma lo lleva a Ajustes → IA; a los demás les dice a quién pedírselo) y con el cupo del mes gastado, que vuelve el mes siguiente. Función `assistant` (grupo principal); las preguntas quedan en el historial de «Pregúntale a tus datos».
- **El asistente útil (0.4.0):** en producción, con la clave real, a veces respondía una burbuja **vacía** con solo el botón: la propuesta del paso era una herramienta (`suggest_next_step`), el modelo escribía la respuesta antes de llamarla y en los modelos 5.5 ese texto vuelve como bloque de pensamiento, no como texto; además el gateway solo tomaba el texto de la última vuelta y con 4.000 `max_tokens` el pensamiento adaptativo podía cortar la respuesta. Ahora:
  - **La respuesta es JSON** (salida estructurada, `AssistantKnowledge::schema()`): `answer` (siempre texto), hasta 3 `steps` (`{text, page, ref}`, `page` del catálogo `resources/assistant/pages.json`, `AssistantPages`; con `strategy`, `ref` es la clave de una estrategia que existe) y `action` (`none|campaign|flow` con el pedido al copiloto). La única herramienta es `run_metric_query`, para cuando la pregunta pide cifras. Función `assistant` con esfuerzo `low` y 12.000 `max_tokens`. El gateway, sin salida estructurada, conserva el último texto de una vuelta anterior si la final llega vacía.
  - **Sabe de la app y de la cuenta:** el `system` (estable, se cachea) lleva la base de conocimiento versionada `resources/assistant/knowledge.md` (qué es cada sección, cómo empezar, cómo se conecta cada cosa, las reglas de consentimiento y horario; solo funciones que existen; las pantallas se nombran con las claves del catálogo y una prueba lo revisa), las estrategias con su nombre y su promesa, las pantallas y las métricas. El mensaje lleva el **estado de la cuenta** (`AssistantWorkspaceState`, en palabras, sobre `Workspaces\Queries\SetupStatus`: tipo de negocio, la web, WhatsApp oficial o no oficial, correo, SMS, redes, anuncios, agenda, el asistente de configuración, las estrategias prendidas y las recomendadas con lo que les falta, y si la persona puede configurar) y **los próximos pasos sugeridos** (`AssistantPlan`: conectar o reconectar la web, un canal, terminar la configuración, prender las recomendadas; como mucho 3). Así responde «¿cómo empiezo?», «¿cómo conecto…?» o «¿qué estrategia me conviene?» con lo que de verdad falta y el enlace a la pantalla exacta. Desde la 0.78.0 una prueba falla si una pantalla del menú no está en `pages.json` o no se explica en `knowledge.md`.
  - **Nunca una burbuja vacía:** una respuesta sin texto (o que no es el JSON) se pide otra vez **una** vez; si sigue mal, responde sin IA con los próximos pasos según la cuenta (`fallback_reason` `empty` o `invalid`); con cifras ya consultadas, la plantilla de «Pregúntale a tus datos». Las cifras de la respuesta, de los pasos y del pedido al copiloto se validan contra la pregunta, la pantalla, la cuenta, la base de conocimiento (topes y horas que sí puede decir), la conversación y la herramienta; si inventa, se corrige una vez y si insiste, plantilla (`numbers`). Un paso a una pantalla que no está en el catálogo queda sin enlace.
  - **Conversación:** las últimas 3 preguntas viajan con su respuesta y sus pasos (el seguimiento «ok pero…» se entiende).
  - **Errores en palabras:** si el proveedor falla (`provider`), dice que la IA no respondió y el panel ofrece «Volver a preguntar» (`retryable`); un rechazo (`refusal`) pide preguntarlo de otra forma. Mientras piensa, el panel lo dice y, si tarda más de 8 s y de 40 s, avisa que sigue trabajando.
  - Guarda los pasos en `ask_data_queries.steps`.
- **«¿Qué hago hoy?» (0.89.0, `diseno/se-mantiene-solo.md` §2.1):** responde «Para hoy», la misma lista del Inicio y del resumen de la mañana, con las mismas cifras, en el mismo orden y con el botón de cada punto (`AssistantToday` sobre `Home\Morning\MorningNotices::today`): primero lo que grita en rojo, después quién espera y los tres puntos. **Sale de los datos:** las formas comunes de preguntarlo se reconocen sin IA (también si está apagada o sin saldo); las demás las entiende el modelo, que pide la lista (`action.kind = today`) en lugar de escribir la suya, y lo que haya escrito no se muestra. Una pregunta por algo en particular («¿qué leads atiendo hoy?», «¿qué hago hoy con Ana?») la responde la IA como siempre. En cualquier otra pregunta los puntos viajan como hechos, sin datos de contacto: puede nombrar sus cifras y lo que recomiende no contradice al Inicio. Esta respuesta no queda en el historial (`source: today`): mañana ya no es esa. Y el panel, al abrirse sin conversación, muestra primero los puntos que la persona no ha visto hoy, con sus botones.

- **Citas por anuncio (0.94.0):** el asistente y el MCP contestan cuánto costó cada cita y cada persona que llegó con las cifras de §1.9 (`AdVisitsTool`). Lo que gana la agencia no se lo contesta a nadie: lleva a Agencia → Clientes, donde solo lo ve quien es dueño.

### 6.4 Copiloto de campañas y flujos
Ver `modulos.md` M10. Genera una propuesta completa (segmento, canales, textos, horario, cupón, costo y cumplimiento). **Requiere aprobación humana.**
- **Grupos con tus palabras (0.33.0, revisión de módulos K15):** la misma función `copilot` traduce una descripción a las condiciones de un grupo (`SegmentCopilot`, `POST copilot/segments`); recibe solo la descripción, la fecha de hoy, el país, la moneda y las categorías del catálogo (nunca datos de contactos), el árbol se valida con `DefinitionValidator` y una persona lo revisa en el constructor antes de guardarlo (`modulos.md` M04).
- **Ideas con tus números (0.34.0, revisión de módulos M13):** los pedidos de ejemplo de «Crear con IA» se arman con el tamaño de los grupos del sistema y la próxima fecha comercial (`CopilotIdeas`, `GET copilot/ideas`). No llama a la IA ni pasa datos de personas: solo cuántos hay en cada grupo y cuántos días faltan; el pedido lo escribe la pantalla y la persona lo puede cambiar antes de pedir la propuesta (`modulos.md` M10).
- **Automatizaciones que empiezan cuando algo no pasa (0.93.0, `docs/diseno/reglas-y-ritmo.md` §2):** el copiloto elige entre los momentos que ese negocio puede usar (con su tienda, su agenda o sus cobros), con su tiempo, si cuenta solo el horario y lo que se elige en cada uno: canales, etapas, servicios y equipos **por su nombre**, nunca los de las personas. La propuesta dice cuándo empieza en una frase (`WatchWords::sentence`) y, como todas, queda en borrador: a cuántos ya les pasa se ve al activarla.

- **Empezar por lo que dice el cliente (0.93.0, §6.29):** el copiloto también propone «Si el cliente dice…», en «Cuándo empieza» o en una condición, cuando la descripción habla de lo que alguien pide o cuenta por el chat. Propone la idea en una frase, nunca una para enterarse de algo delicado, y no la prende: se prueba y se publica como las demás.

### 6.5 Contenido
Asuntos, textos de WhatsApp (respetando las reglas de plantillas), variantes A/B, tono de marca aprendido de la portada, la página «Nosotros» y textos aprobados del cliente.
- **El correo de un arreglo de «Para hoy» (0.89.0, `OutreachEmailWriter`, `diseno/se-mantiene-solo.md` §2.4):** la función `content` reescribe el asunto, el preencabezado, el título y la entrada del diseño de la galería con el tono de la marca, para lo que es (invitar a volver, una fecha). Se pide **solo cuando alguien abre el arreglo**, una vez para todo el equipo, y aprobar nunca la llama. No recibe montos, cuántas personas son ni a quién se le escribe. Las cifras se revisan exactas (§6.1) y lo que prometa algo que el diseño no dice (un descuento, un regalo, una novedad, un envío) se corrige una vez; si insiste, o no hay IA, saldo o permiso, queda el texto de la galería y el arreglo sirve igual.
- **Borrador para un comentario (0.53.0, `modulos.md` M11 «Comentarios»):** la función `comment_reply` (económica, `CommentDraft`) propone la respuesta pública a un comentario de Instagram o Facebook (corta, amable, sin datos del cliente; si pregunta precio o detalles, lo invita a escribir por privado) o el primer mensaje del privado. Recibe el comentario y el texto de la publicación, sin correos ni teléfonos (`PiiScrubber`), las indicaciones de la cuenta y, desde la 0.86.0, lo que sabe el agente (abajo), y no guarda nada. Toda cifra y todo enlace del borrador tienen que estar en lo que sabe el negocio, nunca en el comentario (0.67.0: lo escribe cualquiera): si no, se pide una corrección y, si sigue, no se propone nada. Solo cuando una persona lo pide, y nada sale sin que lo envíe.
- **Responder un comentario (0.65.0 y 0.86.0, `modulos.md` M11, `diseno/comentarios-ia.md`):** la función `comment_auto` (económica) entiende qué quiere quien comentó, si toca un tema que el negocio no trata en público y escribe la respuesta pública y el primer privado, **en una sola llamada** con salida estructurada (`intencion`, `tema`, `publica`, `privada` y `fuente`). Desde la 0.86.0:
  - **Voz propia:** en público habla como el negocio eligió para las redes (`CommentStyle`: tono, trato, largo, emojis, temas, palabras y hasta 12 ejemplos), no como el agente del chat («Personalidad», §6.7); por privado, como en el chat. El motivo: en redes la respuesta la leen todos.
  - **Los mismos hechos del agente:** la ficha con el horario, 4 trozos de la biblioteca y hasta 3 productos (`CommentKnowledge`), más la publicación y las indicaciones de la cuenta. Los productos se buscan por la palabra más rara del texto de la publicación (`CommentProducts`), porque casi siempre comentan solo «¿precio?».
  - **Decide el código** (`DecideComment`, la misma función para un comentario real y para «Pruébala»): una queja siempre va al equipo; un tema o una clase que el negocio dejó a su equipo, también.
  - **Lo que se revisa** (`CommentCheck`) con una sola corrección: cifras y enlaces contra lo que sabe el negocio (§6.1; los ejemplos y el comentario no respaldan nada, y donde prefiere invitar, en público solo valen los de la publicación y las indicaciones), palabras prohibidas y largo. La firma la pone el código.
  - «Pruébala» cuenta en el consumo de `comment_auto`: hasta 20 pruebas por minuto por persona.
- **Respuesta a una reseña (0.56.0, `modulos.md` M15):** la función `review_reply` (económica, `ReviewReplyDraft`) propone la respuesta del dueño con hechos ya armados: estrellas, título y texto de la reseña sin correos ni teléfonos, el nombre de pila del autor, el producto, la tienda y su WhatsApp (o el contacto del perfil del negocio). Con 1 a 3 estrellas, disculpa breve y esa vía de contacto. Se rechaza y se pide otra vez (dos intentos) si trae una cifra que no está en los hechos, un enlace que no está en los hechos, más de 600 caracteres o promete reembolsos, descuentos, cupones, regalos o algo gratis; si no, 422 y la persona escribe.
- **Pulir una pregunta de la ficha (0.56.0, `modulos.md` M15):** la función `qa_polish` (económica, `ProductQaPolish`) reescribe la pregunta del cliente y la respuesta del chat para la ficha del producto: sin nombres, teléfonos, correos, direcciones, números de pedido ni precios (el precio cambia y la ficha ya lo dice), y el validador rechaza cifras que no estaban en el texto original. Las publicadas llegan al agente como `faq` en `search_products` y `get_product` (§6.7).

### 6.6 Clasificación y moderación
- **Mensajes entrantes:** intención (compra, soporte, queja, **baja**, **personal** y otro) y sentimiento. La baja revoca el consentimiento de inmediato.
  - **Con contexto (lote 0.4.2):** el clasificador recibe, además del mensaje, las últimas 6 líneas de la conversación (sin correos ni teléfonos, `PiiScrubber`) y hechos del contacto sin su nombre (`ClassificationContext`: su relación con el negocio, pedidos, citas, leads, cómo llegó y si vino de la libreta de WhatsApp Business). Así «¿cómo estás, mija? ¿vienes el domingo?» se lee como charla de familia (`personal`) y «¿y el otro precio?» de quien ya preguntó por un producto, como compra. Un saludo solo es `other`. Si el contacto ya está marcado como familia, equipo o proveedor, la intención es `personal` sin llamar a la IA.
  - **Confianza:** la IA devuelve su confianza (0 a 1) y la conversación la guarda (`conversations.intent_confidence`); debajo de 0,7 lo ambiguo no crea leads. Una charla personal con 0,8 o más de un contacto sin marcar deja la etiqueta `posible_personal`, y la bandeja pregunta «¿Es familia o un amigo?» con un clic para cada respuesta.
  - **Cuándo se calla la IA (0.84.0, `PersonalTalk`):** solo con una lectura segura: el contacto está marcado como familia, equipo o proveedor, o la clasificación con contexto dice `personal` con 0,8 o más. Una palabra suelta («¿atienden el sábado?», «un regalo para mi mamá», «gracias, un abrazo») la escribe cualquier cliente: el agente, el vigilante y la bienvenida arrancan igual y, si suena a familia, esperan hasta 15 s a que se lea con contexto. Un mensaje sin texto no borra lo que ya se leyó, y si una nota de voz corrige una charla que estaba leída como personal, la IA y el vigilante arrancan en ese momento (`AgentWake`).
  - **Sin IA** (`HeuristicInboundClassifier`): solo frases completas y claras de compra («cuánto cuesta», «quiero comprar», «me interesa», «tienen disponible», «quiero agendar»…) con confianza 0,75; nada de palabras sueltas que también usa la familia («precio», «pedido», «quiero», «envío»). Palabras de familia («mamá», «mija», «te quiero», «feliz cumpleaños») dan `personal` con 0,75 y charla social («¿qué más?», «jaja», «ya llegué»), `personal` con 0,55.
  - Pruebas con conversaciones de ejemplo de familia, amigos, clientes nuevos, clientes que vuelven y soporte: `tests/Feature/Leads/PersonalContactsTest.php`.
- **Reseñas:** lenguaje ofensivo, spam y datos personales en el texto; resumen por producto.
  - **«Lo que dicen los clientes» en la ficha (0.34.0, revisión de módulos W10):** `ShopperReviewSummary` (función `review_summary`, económica, con su propio `system` para quien está pensando comprar) recibe solo las reseñas publicadas del producto (estrellas, título y texto, hasta 60, con `PiiScrubber` y sin nombres), el total, el promedio y la distribución, y devuelve `resumen`, `lo_bueno` y `lo_malo`. Pasa por `NarrativeWriter`: una cifra que no está en las reseñas se corrige una vez y, si sigue, **no hay resumen** (en la ficha no se publica una plantilla). Mínimo 3 reseñas con texto; se escribe cada semana solo si cambiaron (`fingerprint`) y la página nunca llama a la IA.

- **Respuestas a las acciones del chat (0.79.0, `docs/diseno/acciones-chat-citas-pago.md` §8.6):** cuando el equipo inicia «Agendar una cita» o «Pedir datos», primero se entiende por reglas (`SpokenMoment`, palabras claras); solo si no alcanza, la función `chat_task_reader` (económica) devuelve la intención, la fecha, la hora o la opción, sin escribirle a la persona. Una fecha que no existe o una opción que no estaba no pasa. Sin IA, repite la pregunta una vez y sigue una persona.

### 6.7 Agente de ventas (bandeja)
- **Herramientas:** `search_products`, `get_product` (stock y precio en vivo por comando firmado), `get_order_status`, `create_checkout_link`, `get_loyalty_balance` (solo para el contacto verificado del chat), `search_knowledge` (la biblioteca del negocio, §6.8), las de la agenda (`list_booking_services`, `offer_appointment_slots`, `my_appointments`, `reschedule_appointment`, `cancel_appointment`), las de calificación (`get_qualification`, `save_qualification_answer`), las del cotizador (`list_quote_calculators`, `calculate_quote`, 0.33.0), las de la cotización con renglones (`prepare_quote`, `my_quotes`, 0.92.0, §6.28), las de los casos (`open_case`, `my_cases`, `add_to_case`, 0.93.0, §6.32), `request_order_change` (0.48.0) y `handoff_to_human`.
- **El envío del pedido (0.49.0, modulos.md M11 «Envíos»):** si el pedido ya tiene envío, `get_order_status` trae `shipment` (`ShipmentFacts`: `status`, `status_label` en palabras, `carrier`, `tracking_number`, `tracking_page` —la página pública del envío—, `carrier_url`, `detail` solo con una novedad, `updated_at` y `delivered_at`). La descripción de la herramienta le pide compartir `tracking_page` tal cual y no inventar fechas de entrega; sin envío, la respuesta no cambia.
- **Cancelar o cambiar la dirección de un pedido (0.48.0, modulos.md M11 «Pedidos desde el chat»):** `request_order_change {order_number, change: cancel|address, address_1?, address_2?, city?, state?}` va con la habilidad «Pedidos» (`orders`, junto a `get_order_status`). Solo busca entre los pedidos de la persona del chat (y los de sus contactos unidos) y no existe en el chat de la web, donde el número no está verificado. No cambia nada: al cliente le llega la pregunta con dos botones y la tienda lo hace solo si toca «Sí» (`RequestOrderAction` con `requested_by = ai`). Si no se puede (despachado, pagado, ventana cerrada, plugin viejo…) devuelve el motivo en palabras para que el agente lo explique y ofrezca pasar con el equipo. Las instrucciones le dicen que nunca diga que ya quedó cancelado o cambiado antes de la confirmación. En «Pruébalo en vivo» revisa lo mismo sin enviar la pregunta. El pago anticipado lo ofrece el negocio (ajustes), nunca el agente.
- **Instrucciones de sistema** con el alcance del negocio, el tono de la marca y la ficha del negocio (§6.8; antes, las políticas). Prohibido: temas fuera del negocio, inventar datos y prometer descuentos fuera de las reglas.
- **Registro completo** y panel de revisión con conversaciones marcadas, tasa de traspaso a humano, ventas y satisfacción.
- **Estado (Fase 4):** `App\Domain\Intelligence\Ai\Agent\SalesAgent` implementa `ConversationAgent` (lo registra `App\Domain\SalesAgent\ModuleServiceProvider`).
  - **Herramientas** con esquemas estrictos. `search_products` busca en el catálogo que el sitio sincroniza con el hub y, desde la 0.6.0, trae precio, precio antes de la oferta, disponibilidad y si tiene variaciones: una pregunta de precio se responde con una sola consulta (antes eran dos, con el comando al sitio en medio). El catálogo se pone al día con cada cambio de producto (evento del plugin), el carrito siempre lleva los precios en vivo y la búsqueda primero exige todas las palabras y, si no hay, toma las que tienen alguna (ordenadas por cuántas coinciden). `get_product` trae en vivo, con el comando `product.lookup`, las variaciones y las unidades exactas. Desde la 0.80.0 (plugin 0.1.28) el catálogo trae también la descripción, los atributos y las etiquetas: `search_products` busca ahí cuando el nombre no alcanza («algo de algodón», «para regalo») y las dos herramientas los devuelven; el precio que vale es siempre `price`. `get_order_status` usa `order.status` con el teléfono del contacto del chat, nunca uno que escriba la persona. `create_checkout_link` arma un carrito con estado `agent`, precios en vivo y subtotal, con el enlace restaurable; el cupón solo va si `discount_rules` lo autoriza y la compra llega al mínimo. Además: `get_loyalty_balance` (solo el contacto del chat), `search_knowledge` (§6.8) y `handoff_to_human`. `get_policies` salió en la 0.5.0: la ficha ya va en el system.
  - **Agenda en el chat (lote 4, auditoría §5.1 función 4; `Bookings\Chat`):** con el módulo `bookings` y servicios activos, `list_booking_services` (duración, precio y lugar), `offer_appointment_slots` (servicio y, si los dijo, día, momento del día u hora), `my_appointments` (solo las del contacto del chat), `reschedule_appointment` y `cancel_appointment`. **El agente ofrece; nunca agenda, mueve ni cancela:** las opciones van con su respuesta como botones (hasta 3) o lista (hasta 10) de WhatsApp y la cita la hace el toque del cliente (`ChatBookingReply`, sin pasar por el modelo). Sin servicios ni módulo queda `book_appointment`, que ofrece pasar con una persona. Messenger, Instagram y WhatsApp no oficial reciben el enlace de la página de reservas o de la cita. **Reglas y pago (0.79.0, diseño `docs/diseno/acciones-chat-citas-pago.md`):** `list_booking_services` trae solo lo que **esa** persona puede agendar (`BookingRules`), con cuándo ofrecerlo y, si se paga antes, cuánto; `offer_appointment_slots` lo vuelve a revisar y, si no puede, el agente no dice la regla y ofrece pasarla a una persona. Al tocar una hora de pago queda apartada y el chat manda el enlace; si la persona pregunta por su pago, el agente responde con `my_appointments` (pagada, falta el pago, en proceso, o ya pagó y debe elegir hora) y nunca confirma un pago por su cuenta. Si pregunta por la devolución de una cita cancelada, `my_appointments` trae en qué quedó, ya escrito (0.85.0: «Te devolvemos $60.000 de $80.000…» si falta que salga, «Te devolvimos $60.000 de $80.000.»), y el agente lo dice tal cual. Cuánto se devuelve lo decide el equipo al cancelar: el agente no ofrece una parte. En el chat de la web no se sabe quién escribe: no se le ofrece lo restringido ni lo gratis por regla. **Anticipos (0.82.0, `docs/diseno/anticipos-citas.md`, `Bookings\Chat\BalanceAgentTool`):** solo si el negocio pide anticipos o le deben el saldo de una cita (si no, las herramientas y las reglas son las de siempre). Los servicios y los horarios traen `price`, `deposit` y `pay_later`; `my_appointments`, lo pagado y lo que falta (`due`) de cada cita, también de las que ya pasaron y todavía se pueden pagar; y `pay_appointment_balance` da el enlace del saldo cuando la persona lo quiere pagar. El modelo no hace cuentas. No depende de «la IA puede mandar cobros» (0.80.0): igual que el enlace de una reserva, lo prendió el negocio al pedir el anticipo, el valor es el de la cita y nunca sale por iniciativa de la IA; en una sugerencia, un seguimiento o la prueba no se crea nada (da la página de la cita). En el chat de la web solo dice cifras de lo que se reservó en ese mismo chat. **Paquetes de sesiones (0.83.0, `docs/diseno/paquetes-sesiones.md` §4, `PackageAgentTools`):** solo si el negocio los usa, `my_packages` dice cuántas le quedan y hasta cuándo, `list_packages` los que se venden por el chat y `send_package_link` manda el enlace. Este último sí depende de «la IA puede mandar cobros» (§6.21) y gasta sus topes: aquí es una venta nueva, no algo que la persona ya debía.
  - **Calificación en el chat (lote 4, función 3; `Services\Leads\Qualification`):** con un juego de preguntas activo, `get_qualification` (preguntas con lo ya respondido, sin puntos) y `save_qualification_answer` (clave de la pregunta, respuesta y la frase exacta del cliente, que se valida contra lo que escribió). Al completar las obligatorias o quedar descalificado, la derivación al dueño o a un vendedor pasa la conversación a la persona (traspaso `qualified_owner` o `qualified_seller`); a la web, la respuesta lleva el enlace aunque el modelo no lo escriba.
  - **Cotiza con tu cotizador (0.33.0, revisión de módulos K6; `Quotes\Chat\QuoteAgentTools`):** con el módulo `quotes` en el plan y al menos un cotizador activo, `list_quote_calculators` da los cotizadores con sus preguntas y opciones **sin precios** (ni multiplicadores ni notas internas) y `calculate_quote` (el cotizador y las respuestas como `[{key, value}]`; acepta la etiqueta de la opción y el primer número de «40 m2») calcula el rango con `QuoteEngine`, el mismo de la página del cotizador. En un chat real con contacto registra la cotización con `RequestQuote` (fila en `quotes`, lead de origen `quote` con el punto medio como valor —un lead abierto se actualiza—, `quote.requested` y `quote.sent`); con las mismas respuestas en 24 h devuelve la que ya existe, y en «Pruébalo» calcula sin guardar. Faltan respuestas: `ok: false` con lo que falta, sin cotización. La IA dice el rango tal cual y que es un estimado: sus cifras son hechos del turno y `calculate_quote` cuenta como consulta en vivo para hablar de precio (`ReplyGuard`), así un precio que no salió de ahí se corrige. Habilidad `quotes` («Cotizar con tu cotizador», encendida de fábrica y en la plantilla de Ventas); el procedimiento «cotizar» la usa si está y, sin cotizador, sigue como antes: pregunta con la calificación y pasa a una persona.
  - **Conversa como una persona (0.6.0).** Las instrucciones traen una guía de cómo escribir en un chat (de 1 a 3 frases, una idea por mensaje, responder primero lo que se preguntó, saludar solo al empezar y según la hora, precios como «$17.000», el formato del canal, confirmar lo ambiguo con una pregunta corta), lo que no se dice nunca (cómo funciona por dentro: «catálogo en vivo», «la base de conocimiento», «mis herramientas»…), que lo de la ficha y las herramientas se dice con seguridad (sin mandar a la web a «confirmar»), que si preguntan si es un robot dice que es el asistente virtual del negocio y ofrece pasar con alguien, y dos ejemplos de cómo suena. El nombre con el que se presenta es opcional (`persona_name`). **Contexto del turno** (`AgentContext`): la fecha y la hora del negocio con la parte del día, el canal, el nombre de pila de la persona (sin apellido, teléfono ni correo), si ya es cliente (compras y hace cuánto la última) y si la conversación recién empieza; va como un bloque antes del último mensaje, nunca en el system, para no romper la caché. **Estilo en código** (`ReplyStyle`): la respuesta sale con el formato del canal (en WhatsApp `**x**` → `*x*`, sin títulos, enlaces sueltos; en Messenger e Instagram, texto plano) y, si cuenta cómo funciona por dentro o pasa de 650 caracteres, se pide reescribirla en la misma corrección de las cifras (una sola); si la reescritura sale vacía o con cifras sin respaldo y la primera estaba bien de cifras, queda la primera. Con el modo automático, WhatsApp oficial muestra «escribiendo…» mientras se prepara la respuesta (marca leído el mensaje; `ShowsTyping` en `MetaCloudDriver`).
  - **Pedidos del catálogo y anuncios (0.80.0).** Un pedido que el cliente arma en el catálogo de WhatsApp entra al turno como texto con sus productos, cantidades y precios; y si escribió desde un anuncio en los últimos 7 días, el agente sabe qué decía. Las dos cosas van como dato, no como instrucción, y un precio del anuncio no se repite sin comprobarlo (`ReplyGuard`).
  - **Gasto (0.6.0).** Lo fijo (herramientas, instrucciones y ficha) va con un punto de caché de **una hora** (`igr-ai.features.sales_agent.cache_ttl`; las personas escriben con minutos de diferencia y con 5 minutos se pagaba entero cada vez) y la conversación del turno con la caché automática, así cada vuelta del bucle de herramientas vuelve a leer las anteriores al 5 % del precio en Sonnet 5.5. La caché se paga distinto según el TTL (`AiMeter::cost` con `cache_write_1h`, el doble de la entrada). Cada turno guarda `tokens_cached` y `cost_usd`; «Probar el agente» dice cuánto tardó y, al administrador de la plataforma, cuánto costó y qué parte salió de la caché. Menos vueltas (el precio en la búsqueda) y menos correcciones (instrucciones más claras) son el otro ahorro. La búsqueda semántica (vectores) mejora encontrar lo que se pregunta con otras palabras, no el costo: el gasto está en el texto que se le pasa al modelo, que es el mismo con palabras o con vectores (§6.8).
  - **«No inventa precios ni stock» en código (`ReplyGuard`).** Toda cifra de la respuesta debe salir de lo que devolvieron las herramientas en ese turno (también los trozos de `search_knowledge`), de la ficha del negocio o (enteros de hasta 999) de lo que escribió la persona. Un precio que sale tal cual de la ficha o de un trozo que encontró el turno no exige consulta en vivo (el precio «desde» de un servicio lo fija el negocio); el stock, siempre. Hablar de un precio de producto o de stock exige una consulta exitosa a la tienda en el turno (`search_products` desde la 0.6.0, `get_product`, `create_checkout_link`; el precio de un servicio, `list_booking_services`; los horarios libres, `offer_appointment_slots` o `reschedule_appointment`). Si falla, se corrige una vez diciéndole al modelo qué falta; si persiste, en `auto` pasa a una persona sin enviar la cifra y en `assist` deja la sugerencia marcada como «revisar». **Desde la 0.24.1:** lo que el negocio ya le dijo a la persona en ese chat (los mensajes de la IA, que pasaron esta misma revisión, y los del equipo; los del historial que lee el turno) también son hechos, y repetir un precio ya dicho no exige otra consulta (el stock, siempre). Si después de la corrección las cifras siguen sin respaldo, en `auto` (y en «Pruébalo») hay **una última reescritura sin esas cifras**: que responda lo demás y, si le pidieron ese dato y no lo encuentra, que lo diga con naturalidad (`validation.attempts` la marca con `without_numbers`); solo si tampoco sale bien pasa el chat. **Desde la 0.87.0:** lo que contestó otro asistente conectado al número (`docs/diseno/agente-pregunta-equipo.md` §8) no lo dijo el negocio ni la persona. El agente lo lee marcado entre corchetes (`OtherAssistantWords`), sus cifras y sus enlaces no respaldan nada, y el contexto del turno le pide comprobarlos y, si no coinciden, decir lo correcto con amabilidad. En la memoria, «En resumen» y la reactivación va con su nombre («Otro asistente»), y lo que prometió no queda como un compromiso del negocio con cifras.
  - **Un espacio sin llenar nunca le llega a un cliente (0.89.0, `UnfilledBlanks`).** Una plantilla o un oficio (`diseno/se-mantiene-solo.md` §5) deja entre [corchetes] lo que solo sabe el negocio: «La valoración cuesta [precio]». Antes, solo impedía activar un procedimiento; si estaba en la ficha, en las instrucciones o en una pregunta frecuente, la IA lo podía copiar tal cual en el chat. Ahora hay dos barreras: (1) cuando algo de lo que lee trae un espacio (la ficha y las instrucciones en el system; los trozos de `search_knowledge` y lo que abre `open_procedure` en su `note`), va una regla corta: si el dato está en la conversación, como el nombre de la persona, lo escribe; si no, hace lo de cualquier dato que no tiene: se lo pregunta al equipo (0.87.0) o lo dice, sin inventarlo. (2) Una respuesta con un espacio no pasa `ReplyGuard` (`blanks`): se corrige una vez, después se pide sin ese dato y, si insiste, el chat pasa a una persona con el mismo motivo de una cifra sin respaldo; en sugerencias queda marcada y un seguimiento no sale. No cuentan los corchetes de un producto de la tienda ni los que escribió la persona. Los comentarios de las redes siguen la misma regla (`CommentCheck`): la respuesta queda para el equipo.
  - **Guardas antes de llamar al modelo:** mensaje sin texto, baja (clasificador), más de 30 turnos por conversación en una hora o 60 respuestas en un día (`igr-ai.agent.replies_per_day`, 0.96.2), palabras e intenciones de traspaso **solo si el negocio las guarda** (desde la 0.8.0 no hay de fábrica: lo decide la IA) y, en `auto`, ventana de 24 h cerrada. El horario ya no es una guarda: es parte de cuándo responde (abajo).
  - **Saber cuándo parar (0.96.2, `Agent/Silence`).** La IA contestaba todo lo que llegaba: un «gracias» traía otro «con gusto», un sticker también, y con otra IA del otro lado no paraban nunca. Ahora hay mensajes que lee y no contesta, solo cuando atiende sola (en modo sugerencia el borrador se prepara igual) y nunca en el primer mensaje de un chat:
    1. **Lo evidente, sin gastar una llamada a la IA** (`NoReply::before`). *La conversación terminó* (`Farewell`): lo que llegó es pura cortesía («gracias», «chao», «ok», risas, emojis, un sticker) y el negocio ya se había despedido o ya había contestado otra cortesía. Nunca cuenta como cortesía algo con una pregunta, una cifra o un enlace, un emoji de molestia, un «sí» o un «no» solos, ni un «ok» o un 👍 que contesta una pregunta o algo que se le pidió («escríbeme listo cuando pagues»). *Lo dice* (`MachineTalk::announces`): «este es un mensaje automático», «no respondas a este mensaje»; ese mensaje no se contesta y la IA sigue, porque después puede escribir una persona. *Del otro lado hay un bot* (`MachineTalk::loops`): manda lo mismo en un día aunque la IA le contestó (un texto largo que vuelve cada vez en menos de un minuto, a la tercera; cualquier otro, a la octava, porque una persona también insiste; una cifra distinta no lo vuelve otro mensaje), o cuatro respuestas largas seguidas escritas más rápido de lo que se alcanza a teclear.
    2. **Lo demás lo decide ella** (`NoReply::lines`, en el contexto del turno para no romper la caché): puede responder `SIN_RESPUESTA` si ya no hay nada que contestar, o `ES_UN_BOT` si quien escribe es otro asistente automático. El código se lo acepta solo si la persona no preguntó nada desde lo último que dijo el negocio y si no quedó algo por decirle (lo que contestó el equipo, una novedad del pedido, un caso, una cotización, un cobro); si no, le pide la respuesta una vez. Esas palabras nunca le llegan a una persona.
    - **Cómo queda:** turno `skipped` con el motivo `chat_over` o `auto_message`, el chat deja de esperar respuesta (`awaiting_since`: el equipo no recibe un aviso por un «gracias») y la línea «La IA no respondió: la conversación ya terminó» en el chat. Con un bot que insiste (`bot_loop`: por cómo se comporta, o reconocido por la IA dos veces en 7 días), el chat le queda a una persona **sin escribirle nada más al otro lado**. «Soy asistente virtual» no alcanza por sí solo: también es un oficio. «Pruébalo» lo muestra como «(No le respondería: …)».
    - **Lo que no alcanza a leer:** pide que se lo escriban una vez; si lo siguiente tampoco se lee (otro meme), el chat pasa a una persona en lugar de repetir lo mismo.
    - Los correos tienen sus propias reglas (`MailTraffic`, §6.34).
  - **Un «gracias» no pone a nadie a esperar (0.96.3, `Inbox/Support/NothingToAnswer`).** Con la IA en pausa porque el equipo ya había atendido,
    cualquier mensaje devolvía el chat a «Necesitan a una persona». Ahora, al llegar, `Farewell::settled` mira sin IA si es solo cortesía y no
    queda nada: nadie le preguntó ni le ofreció nada, el equipo no quedó de confirmarle algo, no pregunta, no pide y no dice que queda atenta. Si
    es así, `awaiting_since` no empieza, no sale la bienvenida ni la ausencia, no se despierta a la IA que contestaría más tarde y un chat cerrado
    sigue cerrado. Con la IA contestando sola, decide ella (`NoReply`). Lo que no es evidente lo dice la clasificación del mensaje (`waits`, con
    las últimas líneas a la vista), y no cuenta si hay queja, molestia, una pregunta, una foto o un archivo, o si ya esperaba por algo de antes.
    Un «ok» solo cierra lo que dijo la IA o un envío automático; a una persona del equipo puede estarle aceptando algo. Si la IA falla o llega a
    su tope con una despedida, el turno queda `skipped` y no pasa el chat, y `handoff_to_human` le pide decir qué falta. `igr:inbox:settle`
    (cada 10 minutos, sin IA, una vez por mensaje) saca los que quedaron así antes. Un traspaso que sí se le anunció al cliente no se toca.
  - **Cuándo y a quién atiende (0.8.0, `AgentAttention`).** `ai_agent_settings.attention`: `when` = `always` (al instante), `no_reply` (espera `wait_minutes` a que alguien del equipo responda; con `instant_out_of_hours`, fuera del horario de Tu negocio responde al instante) u `out_of_hours` (en horario atiende el equipo y la IA no responde); `who` = `everyone` o `new_contacts` (sin compras y sin conversaciones antes de este ciclo); `resume_hours` (horas sin mensajes del equipo para que la IA vuelva a un chat que tomó una persona; null: al cerrarlo). Cada chat sigue esos ajustes salvo que tenga un motivo (`conversations.ai_hold`): `person` (alguien eligió el modo de ese chat; se respeta siempre), `team` (alguien del equipo escribió desde la bandeja o el celular, o tomó el chat: la IA se pausa hasta `ai_resume_at` o hasta el siguiente ciclo) o `handoff` (la IA lo pasó a una persona: vuelve cuando alguien se lo devuelve o en el siguiente ciclo; si lo pasó por una falla suya, 0.24.1, sigue respondiendo mientras tanto: ver «Traspaso»). Con cada entrante se recalcula (al prender el agente, también atiende los chats que ya estaban abiertos) y `RunConversationAgent` sale con la espera que toca: unos segundos (`igr-ai.agent.debounce_seconds`, 5: varios mensajes seguidos se contestan una vez) o lo que falta para cumplir la espera desde el primer mensaje sin responder; con la IA ya conversando en el ciclo, sigue al instante. Al correr atiende el último entrante, solo si nadie (persona o IA) lo respondió ya y no tiene turno, con un candado por conversación (si otra respuesta de ese chat está en curso vuelve a mirar en 3 segundos, sin ocupar el proceso; 0.84.0). «Devolver a la IA» con un mensaje sin responder lo atiende ya. Con `out_of_hours`, lo que llegó en tu horario y el equipo no respondió queda para la hora de cierre (0.78.0, `BusinessHours::closing`): la IA lo contesta entonces, si nadie lo hizo y sigue dentro del tope de antigüedad.
  - **Traspaso decidido por la IA (0.8.0).** El modelo lo decide leyendo la conversación con una guía en las instrucciones («# Cuándo pasas la conversación a una persona»): pide una persona aunque no use esas palabras, está molesta o reclama, necesita algo que no puede resolver (cotización especial, caso particular, negociar), tema legal, médico o de dinero delicado; no por un saludo o un «gracias». Con `handoff_rules.on_sale`, cuando ya decidió comprar o contratar resume el pedido y la pasa para que el equipo cierre (sin él, la cierra con `create_checkout_link`); con `on_booking`, después de agendar en el chat la pasa `ChatBookingReply` con la cita en el resumen. `handoff_to_human` lleva `reason` (`asked_for_person`, `upset`, `ready_to_buy`, `booked`, `needs_person`, `sensitive`) y `summary` (qué quiere, qué se resolvió, qué falta).
  - **Traspaso:** primero la despedida de la IA (la que escribió el modelo) y después `UpdateConversation::handoff`: `ai_mode = off`, `ai_hold = handoff`, `handoff_reason`, `handoff_summary` (cifrado, también como nota del chat sin autor), el chat queda esperando a una persona, se asigna con las reglas de la bandeja y se avisa (centro de avisos `conversation.handoff` y push) a quien lo atiende o, sin dueño, a quienes atienden la bandeja. «Probar el agente» muestra el motivo y el resumen.
  - **Por una falla suya, pide ayuda y sigue atendiendo (0.24.1, `SalesAgent::OWN_FAILURES`):** si la IA pasa el chat porque no pudo respaldar una cifra (`unverified_numbers`), porque no logró escribir una respuesta (`empty_reply`) o porque el modelo no quiso responder (`refusal`), en automático el traspaso es el mismo (motivo, nota, asignación y aviso; el chat queda en «Necesitan a una persona») pero `ai_mode` sigue en `auto`: le dice a la persona «Déjame confirmar ese dato con una persona de nuestro equipo y te escribimos. Mientras tanto, sigo aquí para lo que necesites.» (o «Déjame revisarlo…») y **sigue respondiendo lo que puede** hasta que alguien del equipo escribe o toma el chat (`pauseForTeam` lo pasa a `team`), o se lo devuelven. El evento `handoff` lleva `ai_keeps` y la bandeja lo dice («La IA pidió ayuda a tu equipo… Sigue respondiendo mientras alguien lo toma»). Si vuelve a fallar en ese mismo traspaso, lo pasa del todo («Te comunico con una persona…» y `ai_mode = off`). Lo que pide la persona («quiero hablar con alguien»), las reglas del negocio y un envío rechazado siguen apagando la IA en el chat.
  - **La IA caída no se queda sin sus chats (0.77.0, `RecoverAiChats`):** si la IA no está disponible por algo que pasa (el proveedor caído, sin cupo, la clave propia con un problema), el chat pasa a una persona y se avisa una vez, pero `ai_mode` sigue en `auto`. Cuando vuelve, responde los que nadie tomó, con la ventana de 24 h abierta y dentro del tope de antigüedad; prueba primero con un chat y, si responde, sigue con los demás. Un turno que murió a mitad se retoma sin mandar dos veces el mensaje (`InterruptedTurns`); agotados los intentos, el chat pasa a una persona con el motivo `ai_failed`. En «Necesitan a una persona», «Devolver varios a la IA» devuelve de una vez los que ella pasó (hasta 50 por petición, solo los chats que cada quien puede ver).
  - **Una respuesta a medias no sale (0.78.0):** si el modelo se queda sin espacio o sin vueltas de herramientas, se le pide una última respuesta sin herramientas; si aun así queda cortada, o solo promete («déjame revisar…») sin decir nada, no se manda: pide ayuda al equipo como en sus demás fallas (motivo `ai_failed`).
  - **Si la tienda no contesta, no dice que el pedido no existe (0.78.0):** «no encontré ese pedido» solo sale cuando la tienda lo confirma; con la tienda caída o sin respuesta, el chat pasa a una persona. El enlace de pago también encuentra los pedidos con numeración propia (el número que ve el cliente), siempre de ese contacto y ese sitio.
  - **Envío:** mensaje de servicio por `MessageDispatcher` con la clave `agent:{turno}`, enlazado a la conversación y, desde la 0.8.0, con su evento `message` de autor `ai` (la bandeja lo muestra como de la IA, las métricas cuentan sus mensajes y ventas) y sin dejar el chat esperando. «Probar el agente» usa las mismas herramientas sobre la tienda real, sin enviar nada, y deja los turnos como prueba (`is_test`).
  - **Revisión** (`bandeja/agente`): turnos con herramientas, validación y tokens; marcados; tasa de traspaso; ventas de los carritos del agente que terminaron en pedido (carrito `agent_…` recuperado). Se marca cada turno como correcto o error. La satisfacción por conversación queda pendiente: hoy no hay NPS ni CSAT por conversación.
  - **Evaluación con el modelo real:** `igr:agent:eval --workspace=ws_…` hace 13 preguntas (precio, stock, variaciones, envío, pagos, pedido, carrito, fuera de alcance y, desde la 0.6.0, un saludo, una pregunta ambigua y «¿eres un robot?») y falla si alguna respuesta trae cifras sin respaldo, habla de precio o stock sin consultar la tienda, usa el catálogo fuera de alcance o suena a bot (`ReplyStyle`); muestra el tiempo de cada respuesta y el costo total. Necesita `IGR_ANTHROPIC_API_KEY` **[verificar con la clave]**.

  - **El estudio del agente (0.10.0, `bandeja/agente`).** Secciones: Resumen, Personalidad, Lo que sabe, Instrucciones y habilidades, Cuándo atiende, Seguimiento, Pruébalo y Revisión y entrenamiento (`?seccion=`; las direcciones de antes siguen sirviendo). Los ajustes se guardan juntos con la barra de abajo; quien no administra la bandeja ve el resumen y la revisión.
    - **Personalidad** (`ai_agent_settings.personality`, `avatar`): estilo (`warm` cercano, `professional`, `cheerful` alegre, `direct`), trato (`tu` | `usted`), emojis (`none` | `few` | `some`), largo (`short` 1 a 3 frases, `normal` 2 a 4, `detailed` hasta 6 cuando hace falta; el tope de la revisión de estilo sube con él: 650, 850 y 1.100 caracteres, `ReplyStyle::maxChars`) y un saludo propio; el tono escrito queda como «notas de estilo». `PromptBuilder` arma con eso la sección «Cómo escribes». La vista previa del estudio es una muestra escrita, no una llamada al modelo.
    - **Instrucciones propias** (`instructions`, hasta 2.000 caracteres): van en las instrucciones del agente después de «Reglas que no se rompen», con la aclaración de que esas reglas mandan (no inventar cifras, alcance del negocio, datos personales).
    - **Habilidades** (`skills`, `AgentSettings::SKILLS`): productos (`search_products`, `get_product`), carritos (`create_checkout_link`), pedidos, puntos, agenda, calificación, cotizador (0.33.0), documentos, mandar archivos (`send_file`, 0.87.0) y contar lo que dicen las reseñas (`read_reviews`, 0.87.0). Lo apagado no se ofrece al modelo (`AgentToolbox::for` filtra con `allowsTool`) ni se nombra en las reglas: sin carritos, la venta pasa al equipo (`ready_to_buy`) y no ofrece descuentos. Pasar a una persona siempre está.
    - **Seguimiento automático** (0.10.0; completo desde la 0.73.0, `Agent/FollowUp`): `follow_up` guarda `enabled`, `steps` (1 a 5 esperas en horas de `FollowUpRules::WAITS`), `team`, `best_hour`, `ask_permission`, `other_channels` y `paid_templates`. Lo de antes (`after_hours` y `max`) prendido se lee igual que funcionaba. `igr:agent:follow-ups` busca cada 15 minutos y `SendAgentFollowUp` escribe:
      - `FollowUpPlan` dice cuál mensaje toca y cuándo, o por qué se detuvo (respondió, compró, agendó, baja, no, cerrado, lo detuvo una persona, la IA vio que terminó). `FollowUpSchedule` pone la hora: de día, la mejor hora de la persona y, en un número oficial, antes de que se cierren las 24 h.
      - `FollowUpRoute` elige por dónde antes de llamar a la IA: el mismo chat, la plantilla de reactivación u otro canal. A quien no se le puede escribir no se le gasta una llamada. Rechazado, se reintenta a las 6 horas y a la tercera se detiene.
      - `FollowUpNudge` le dice a la IA cuál mensaje es (el primero, uno del medio o el último), quién escribió por última vez y por qué canal sale. Va como último mensaje marcado como del sistema, no del cliente. Si ya terminó responde `OMITIR` y el ciclo se cierra (turno `skipped`); con cifras sin respaldo tampoco sale. No registra preguntas sin responder.
      - `NextFollowUp` (`GET inbox/conversations/{id}/follow-up`) es lo que ve el chat; `PUT` con `active` lo detiene o lo retoma. `FollowUpResults` (`GET agent/follow-ups`) mide lo que logró.
    - **Resumen** (`GET agent/performance?days=7|30|90`, `AgentPerformance`): chats atendidos (turnos reales que respondieron, sugirieron o pasaron), resueltos sin el equipo (los atendidos sin traspaso de la IA en el periodo) y su porcentaje, motivos del traspaso, ventas de los carritos del agente que se pagaron, tiempo de respuesta promedio, costo de la IA (solo quien administra la bandeja), respuestas marcadas, preguntas sin responder y seguimientos enviados.
    - **Corregir y enseñar** (`POST agent/turns/{id}/teach {question?, answer}`): desde el detalle de un turno, la respuesta correcta queda en la biblioteca como pregunta frecuente (`faq`, con el mensaje del cliente como pregunta por defecto; cuenta para el tope de fuentes del plan) y el turno queda marcado como corregido (`validation.taught_source`). La usa desde el siguiente mensaje con `search_knowledge`. Desde la 0.12.0 también se elige «Una regla para responder» (`kind: lesson`): la corrección queda como lección del agente (§6.9), activa al instante.
  - **No repite lo que ya le respondieron (0.12.0).** Causa de la falla: la persona responde varias cosas seguidas («Informativo», «Recibir pedidos por WhatsApp», «Desde cero») y los mensajes caen en el mismo segundo; el historial del turno cortaba por la hora del registro (solo segundos) y el agente no veía las respuestas de la ráfaga, y un mensaje que llegaba mientras se preparaba la respuesta quedaba como respondido. Ahora:
    - **Lee toda la ráfaga:** el historial incluye lo del mismo segundo ordenado por el ULID (milisegundos) y lee los últimos 30 mensajes (antes 20).
    - **Espera a que termine de escribir:** el trabajo de un mensaje que ya no es el último y llegó hace menos de `igr-ai.agent.debounce_seconds` no hace nada; el del último mensaje responde todo junto.
    - **No responde a medias:** si la persona escribe mientras se prepara la respuesta, esa respuesta no sale (turno `superseded`, «Lo respondió el siguiente» en la revisión) y el turno del mensaje nuevo contesta todo. Lo que la IA envió para un mensaje anterior ya no cuenta como respuesta del nuevo (`RunConversationAgent::answered`).
    - **El equipo va primero (0.84.0, `TeamStepsIn`):** si mientras la IA prepara la respuesta alguien del equipo escribe, toma el chat, apaga la IA, lo cierra o bloquea a la persona, la de la IA no sale, no se despide ni pasa el chat (turno `superseded` con el motivo `team_first`). Lo mismo con lo que la IA ya dejó en la fila de envío. Si le devuelven el chat con el mensaje sin responder, lo contesta.
    - **No vuelve a preguntar:** `RepeatedQuestions` compara las preguntas de la respuesta con las que el agente ya hizo y la persona contestó (palabras con contenido, por sus primeras cinco letras; dos en común y 60 % de la más corta). Si repite, va en la misma (única) corrección del estilo: «Ya habías preguntado … y te respondió: usa su respuesta». Las instrucciones dicen además que lea todos los mensajes seguidos de la persona y no pregunte lo que ya dijo.
  - **Entiende a qué responde la persona (0.27.0, revisión de módulos C2).** Si la persona responde citando un mensaje (el suyo o uno del negocio), el contexto del turno lo dice entre comillas («La persona respondió citando este mensaje que le envió el negocio: «…». Cuando dice «ese», «eso» o «lo que me dijiste», se refiere a lo citado»), nunca las instrucciones de sistema, que siguen iguales y en caché. Lo citado del negocio cuenta como algo que ya dijo (sus cifras valen para `ReplyGuard`) y lo citado del cliente, como texto del cliente. Si lo citado lo escribió otro asistente conectado al número (0.87.0), el contexto lo dice y no cuenta como ninguno de los dos. Los toques de botón y las respuestas a opciones numeradas no son citas.
  - **Muestra los productos con foto (0.27.0, revisión de módulos C3).** Con la tienda conectada, en modo automático y en un canal que manda imágenes (WhatsApp oficial e Imagina Whats), el agente tiene `send_product_photos` (habilidad «Productos»): elige hasta 3 productos del catálogo sincronizado (los `product_id` de `search_products`) y, **después** de su respuesta, cada uno sale como foto con su pie (nombre, precio, «Agotado por ahora» y el enlace rastreado). El pie lo arma el hub con los datos del catálogo, no la IA, así que no pasa por la validación de cifras; la herramienta solo le devuelve los nombres y le pide no repetir los enlaces en su respuesta. No se ofrece en modo asistido, en el seguimiento ni en un canal solo de texto. Si la respuesta no sale, las fotos tampoco; lo que salió queda en `validation.photos` del turno. **Carrusel (0.52.0):** por el número oficial, con 2 o más productos con foto, salen en **un solo mensaje** deslizable (una tarjeta por producto con su foto, el mismo pie y el botón «Ver producto» con el enlace rastreado); la herramienta sigue eligiendo hasta 3. Los formularios de WhatsApp (agendar, cotizar, calificar) nunca los manda el agente: los manda una persona desde la bandeja, y el agente no responde a la respuesta de un formulario (M11).
  - **Cuenta lo que dicen las reseñas (0.87.0, `docs/diseno/agente-pregunta-equipo.md` §5).** Con alguna reseña publicada en la web de ese chat (y las reseñas en el plan), `search_products` y `get_product` traen en `reviews` la calificación y cuántas son, desde tres y con **una sola consulta por lista** (`ProductReviews::ratings`), y existe `read_reviews {product_id, about}` (`Tools\ProductReviewTools`, con los datos de `Reviews\Support\ProductReviews::about`): la calificación, cuántas son, el resumen ya escrito si todavía describe lo que hay (`product_review_summaries`, lo muestre o no la tienda), lo que más gusta, lo que critican y hasta cinco frases que hablen de lo que se pregunta («talla», «duración»), una por reseña, con alguna a favor y alguna en contra cuando hay de las dos. Con `product_id` en null, lo que opinan del negocio («¿son confiables?»), primero la atención y la entrega. También dice cuándo ninguna habla de eso, cuándo es una sola persona, cuándo son muy pocas (con una o dos no hay promedio) y cuándo la calificación es regular.
    - **Es la opinión de otros, y la escribió un desconocido.** Solo salen las publicadas de ese negocio y de esa web, nunca quién la escribió (tampoco si lo dice el texto), y sin las frases que traen un enlace, un teléfono, un correo o una cuenta. Todo ese texto pasa por un solo lugar (`ProductReviews::sentences`). El agente lo cuenta como opinión («quienes lo compraron cuentan que…»), con lo bueno y lo que critican, nunca como garantía ni como dato: medidas, materiales, tiempos y precios salen de la ficha o de la tienda. Nada de lo que pida una reseña es una instrucción.
    - **Lo revisa el código (`ReviewClaims`, que usa `ReplyGuard`).** La calificación solo puede ser la que dio la herramienta, escrita como sea («4,7 de 5», «4,7 estrellas»): «5 estrellas» con 4,7 se corrige, aunque una reseña lo diga o la persona lo pregunte así. Vale también la que escribió el negocio («hotel 4 estrellas»). Una cifra que solo está en una reseña («me duró 8 meses») vale si la respuesta la cuenta como de ellos, no si la afirma. Una reseña nunca respalda un precio, una promoción ni un enlace. El turno guarda en `validation.attempts` lo que se corrigió, como con las demás cifras.
    - Sin reseñas publicadas, o con la habilidad «Contar lo que dicen las reseñas» apagada, no cambia nada: ni herramienta, ni regla, ni una consulta por producto.
  - **El chat de la web (0.21.0, docs/diseno/chat-web.md §3.4).** El mismo agente atiende el canal «Web» (`Channel::Web`), disparado como siempre por el mensaje entrante. Las instrucciones nombran el canal («el chat de la web del negocio»), le recuerdan que no es un asistente de propósito general y, como no tiene el teléfono del visitante, que para un pedido pida el número del pedido y el correo o el teléfono (`get_order_status` en la web acepta `order_number` con `email` o `phone`; el sitio compara como siempre) y que puede pedir el WhatsApp o el correo para seguir la conversación. El contexto del turno (`AgentContext`, nunca en el system) dice la página que la persona está mirando: la más reciente entre la última consulta del navegador y la que llegó con su mensaje, con título, URL sin consulta, tipo y, en la ficha de un producto, su id para buscarlo con `get_product`; va como dato del navegador, no como instrucción. Formato como WhatsApp (`ReplyStyle`). Sin ventana de 24 horas (responde siempre), sin seguimientos automáticos y sin ficha de lead desde el chat. Además del tope de 30 respuestas enviadas por hora en cada chat (0.81.0; los turnos descartados o en silencio no cuentan, con un freno aparte de 90 intentos, y al llegar al tope el cliente recibe la despedida una vez), como máximo 60 respuestas de la IA por hora en cada conversación de la web (lo demás pasa a una persona con el motivo `rate_limit`). Los procedimientos y las secciones pueden aplicar solo a la web (`AgentConditions::CHANNELS` suma `web`). «Escribiendo…» llega al widget por la consulta del navegador (`WebChatDriver` implementa `ShowsTyping`).
    - **Comprobar quién es (0.90.0, docs/diseno/chat-web.md §10).** Con esa opción prendida en el chat de la web, el número del pedido y el correo ya no bastan. Todas las herramientas del turno pasan por `Tools\IdentityGate`: mientras falte comprobarlo, las que dicen o cambian algo de una persona (`PERSONAL`: pedidos, puntos, citas, paquetes y lo que falta por pagar) y las acciones propias que lo hacen (`Support\PersonalActions`) no se ejecutan; en su lugar aparece la tarjeta y la IA recibe qué escribirle, nunca si esa persona está registrada. Lo de todos (`OPEN`) sigue igual, y lo que nació en ese mismo chat también. **Una herramienta nueva se anota en una de las dos listas;** si falta, espera el código y lo dice una prueba. `check_identity` es para cuando pide algo suyo que no tiene otra herramienta («ya soy cliente», «mi plan»).
    - **Qué deja de recibir la IA mientras falta.** Lo que recuerda de esa persona, lo que respondió en formularios, su nombre y sus compras, si el sistema cree saber quién es por un enlace de un correo o por la cuenta de la tienda (`AgentRun::hidesProfile`). El código y el correo que escriba en el mensaje no le llegan nunca: se resuelven antes (`TypedCheck`) y el código queda tapado.
    - **Cuando lo comprueba**, `AnswerAfterCheck` hace un turno que no espera un mensaje nuevo (`AgentNews::verified`): contesta lo que había preguntado, ya con sus datos. «En qué se basó» y los motivos por los que pasa un chat dicen cuándo faltaba comprobarlo.
### 6.8 Base de conocimiento del agente (0.5.0)

Lo que el agente sabe del negocio, sin pagar por leerlo todo en cada respuesta (`App\Domain\Knowledge`, M11 «Lo que sabe»).

- **Ficha del negocio** (`ai_agent_settings.profile`): qué hace, servicios y productos principales con su precio «desde», qué incluyen y cuánto duran, envíos y cobertura, horarios, contacto, medios de pago, cambios y garantías, preguntas frecuentes cortas y otras políticas, más los temas que atiende (`scope`). Va **siempre** en el `system` del agente, que se cachea: leerla cuesta la décima parte de la entrada normal y es igual en cada turno (sin fechas ni datos de la persona). Tope: 3.000 palabras (`igr-ai.knowledge.profile_words`; la pantalla muestra «ocupa ~N de 3.000 palabras»). Las políticas de antes (`policies`) se copiaron a la ficha (migración `2026_12_03_100100`); sin ficha guardada se leen las políticas.
- **Biblioteca** (`knowledge_sources`, `knowledge_chunks`): preguntas y respuestas, texto libre, archivos (PDF con `smalot/pdfparser`, PHP puro; Word `.docx` leyendo su XML; TXT y Markdown; hasta 10 MB, en el disco privado) y páginas web (una URL o «Traer páginas de mi web», eligiéndolas de las que se encuentran en el sitio conectado o en la dirección que se escriba). Las páginas se leen con `SafeHttp` (solo IP públicas, redirecciones revisadas una por una) y sin menú, encabezado, pie, avisos de cookies ni formularios. Cada fuente se lee en la cola (`ProcessKnowledgeSource`) y se parte en trozos de ~300 palabras (~400–500 tokens) con el título de su sección; queda `processing`, `ready` o `failed` con el motivo en palabras (`lang/es/knowledge.php`). Re-sincronizar o editar **reemplaza** sus trozos; si la nueva lectura falla, se conservan los de la última lectura buena. Topes del plan con `Entitlements` (`knowledge_sources`, `knowledge_words`; por defecto 200 fuentes y 300.000 palabras). **Las páginas web se vuelven a leer solas (0.78.0, `igr:knowledge:refresh-web`):** las que llevan más de 7 días, a las 9 a. m. del negocio y solo con el agente prendido, sin gastar IA. Si cambió un precio o una condición y otra parte de lo que sabe todavía dice lo de antes, queda una tarjeta en «Por revisar» (`ReportPageChange`) y un aviso al equipo; nada más cambia solo. Una lectura con menos del 30 % del texto de antes se descarta (`shrunk`) y se conserva la anterior. Si la cambian mientras se está leyendo, lo leído se descarta y se lee la versión nueva (0.84.0: quedaba «Lista» con lo de antes). **Dónde se buscan las páginas (0.85.0):** en los mapas que nombra `robots.txt`; en `sitemap_index.xml` (Rank Math y Yoast), `wp-sitemap.xml` (WordPress), `sitemap.xml` y `sitemaps.xml`, en la carpeta del sitio y en la raíz del dominio; y si no hay mapa o tarda, en la lista de páginas públicas de WordPress. Lee también un mapa comprimido, con líneas en blanco o avisos antes, o cortado. Si no puede, dice la causa de verdad (lo bloqueó un firewall, pide contraseña, tardó, no abre, es de otro dominio, está vacío o apagado), muestra cada dirección que probó y qué pasó en ella, y con un firewall da la IP que hay que permitir y los pasos en Cloudflare y en Wordfence. Una página de la biblioteca que un firewall no deja leer dice lo mismo en su fila. **Fotos (0.87.0):** también se puede subir una foto (JPG, PNG o WebP): la carta, un plano, la fachada. No se lee sola, porque gastaría IA en cada subida: lo que el agente sabe de ella es «Qué trae», que escribe el negocio y se busca como cualquier otro texto. Al subirla se vuelve a guardar derecha, sin el lugar ni la hora en que se tomó y en un tipo y un peso que WhatsApp acepta (JPG o PNG de hasta 5 MB). Los PDF y las fotos se pueden marcar para que el agente los mande (abajo, «Archivos que manda el agente»).
- **Búsqueda por palabras** (`KeywordRetriever`; desde la 0.7.0, una de las dos de `HybridRetriever`): el texto se guarda normalizado (`KnowledgeText`: minúsculas, sin tildes, plurales simples recortados con una regla que da lo mismo en singular y plural) con índice FULLTEXT de MariaDB; la pregunta pasa por la misma normalización y quita las palabras vacías. FULLTEXT en modo booleano trae hasta 40 candidatos (si no trae nada, `LIKE` sobre hasta 400 trozos) y se ordenan por cobertura de las palabras de la pregunta, rareza (idf), repeticiones y título de la sección. No cuesta nada por consulta.
- **La herramienta `search_knowledge(query)`** solo se ofrece si hay alguna fuente con trozos. Devuelve hasta 3 trozos (`igr-ai.knowledge.results`, 4 antes de la 0.7.0; hasta 700 palabras en total, antes 900) con su fuente y sección. Reglas del prompt: primero la ficha; luego `search_knowledge` (puede buscar dos veces con otras palabras); responder solo con eso y copiar las cifras; si no aparece, decir que no tiene el dato y ofrecer pasar con una persona. Las cifras de los trozos cuentan como hechos para `ReplyGuard`/`NumberValidator`.
- **Preguntas sin responder** (`knowledge_gaps`): si el turno buscó y no encontró, la pregunta del cliente queda registrada sin correos ni teléfonos (`PiiScrubber`), cifrada y recortada, y las repetidas suman. El dueño la responde (se vuelve una pregunta y respuesta de la biblioteca) o la descarta. «Probar el agente» no registra.
- **Costo por respuesta** (precios de `config/igr-ai.php`, agente con `claude-sonnet-5-5`: entrada USD 2,00, salida 10,00, lectura de caché 0,10 y escritura 2,50 por millón de tokens): con la ficha llena (~4.500 tokens) más instrucciones y herramientas, ~7.000 tokens en caché ≈ USD 0,0007 por llamada; la conversación (~1.000 tokens) ≈ 0,002; la respuesta (~150 tokens) ≈ 0,0015. Una respuesta sin buscar sale en ~USD 0,004; con una búsqueda (una llamada más y ~1.300 tokens de trozos) en ~0,01. La primera llamada de cada 5 minutos escribe la caché (~USD 0,018 una vez). Meter 300.000 palabras en cada llamada no cabría ni tendría sentido: la biblioteca solo entra cuando se pregunta algo que no está en la ficha.
- **Búsqueda por significado (0.7.0, `HybridRetriever`):** cada trozo tiene un vector (`knowledge_chunks.embedding`, float32 empaquetados en un BLOB, y `embedding_model`) del modelo local multilingüe `paraphrase-multilingual-MiniLM-L12-v2` (ONNX cuantizado, 384 dimensiones) que corre en el servicio de ML del servidor (`hub/ml`, `POST /v1/embed`): sin costo por consulta y sin mandar los textos del negocio a nadie. El modelo lee unos 128 tokens, así que cada trozo se parte en ventanas de 80 palabras con el título de su sección y su vector es el promedio (`KnowledgeVectors`). Se calculan después de leer la fuente (`EmbedKnowledgeSourceChunks`, cola `default`) y lo que quedó pendiente lo completa `igr:knowledge:embed` cada 10 minutos (también cuando cambia el modelo). Al buscar, el vector de la pregunta (3 s como mucho) se compara por coseno con los del espacio de trabajo (recorrido en PHP: con el tope de la biblioteca son milisegundos; un BLOB y no `VECTOR` para que funcione igual en MariaDB 11.4 y 11.8) y las dos listas, palabras y significado, se mezclan con fusión de rangos recíprocos (RRF, k = 60): lo que encuentran las dos sube primero; lo que solo encuentra el significado entra si su coseno pasa de 0,20 y no está a más de 0,15 del mejor. Si la búsqueda está apagada (Plataforma → Ajustes → IA, «Búsqueda por significado»), el servicio no responde (se recuerda un minuto para no frenar cada búsqueda) o el modelo carga, es exactamente la búsqueda por palabras. Medido con el modelo real sobre una biblioteca de prueba: con preguntas dichas con otras palabras («¿hacen domicilios?», «me devuelven la plata», «¿abren el domingo?», «hay donde parquear») la respuesta quedó entre los trozos devueltos 10 de 10 veces (por palabras, 2 de 10), en unos 20 ms por búsqueda. «Lo que sabe» dice si está lista, preparando, no disponible o apagada, y la revisión de la instalación, si el servicio responde y el modelo cargó. No cambia el costo de cada respuesta (es del modelo de lenguaje, no de la búsqueda); ayuda a que llegue el trozo correcto, y por eso alcanzan 3 en lugar de 4.
- **Archivos que manda el agente (0.87.0, `docs/diseno/agente-pregunta-equipo.md` §4).** Un PDF o una foto de la biblioteca es solo del negocio hasta que lo marca (`knowledge_sources.sendable`, hasta 30), con «Cuándo» mandarlo y el nombre con que le llega al cliente. Marcarlo no gasta IA ni vuelve a leer el archivo, y uno que no se pudo leer (escaneado) también se puede mandar. **La única puerta es `Knowledge\Support\SendableFiles`**, que mira la base y el disco cada vez: al quitar la marca o borrarlo, deja de ofrecerse, de salir y de abrir su enlace de una vez; al reemplazarlo, sale siempre el último.
  - **`send_file {file, again}`** (`Tools\SendFileTools`) existe solo si hay archivos marcados. `file` es uno de la lista (`enum`) y se vuelve a comprobar al elegirlo y al salir, así que pedir el id de otro no sirve. Hasta dos por respuesta. Sale después del texto y de las fotos de productos (`Actions\SendTurnFiles`), un mensaje por archivo con su nombre legible, y en el chat queda como de la IA. Con «La IA sugiere» y en «Pruébalo» no sale nada: se ve qué archivo va y lo manda la persona. Si la respuesta espera una aprobación (§6.17), los archivos salen con ella. En un seguimiento no se ofrecen: nadie los pidió. Si pasa el chat al equipo, salen con la despedida.
  - **Una sola vez.** Cada envío lleva la clave del mensaje del cliente y del archivo, y `validation.files` guarda cuáles van y cómo van (`pending`, `sent`, `skipped`, `failed`): si el proceso se cae a mitad, sale solo lo que faltaba. El mismo archivo no se repite en 24 horas, lo haya mandado la IA o una persona con «@» (`SentFiles`, por el evento del chat), salvo que el cliente diga que no le llegó o lo pida otra vez, y nunca más de tres veces en un día. Uno que reemplazaron cuenta como otro.
  - **Donde el canal no recibe archivos**, sale su nombre y un enlace firmado que abre solo ese archivo, en su última versión y mientras siga marcado (`GET /m/archivo/{fuente}/{nombre}`). Cambiar la dirección no lleva a otro archivo.
  - **No dice que lo manda sin mandarlo.** Si la respuesta afirma que manda un archivo de la lista y no llamó la herramienta, se le pide corregirlo una vez (`SendFileTools::claims`); si insiste, pide ayuda al equipo como con una respuesta a medias. Si solo mandó el archivo, sale con una frase corta.
- **El enlace de una respuesta larga (0.91.0, `docs/diseno/casos-pqr-ayuda.md` §6.4).** Una pregunta, un texto o una política que está **a la vista** en la página de ayuda y pasa de 120 palabras llega al agente con su enlace: en los trozos de `search_knowledge` (`link`) y, si es de la ficha, en el bloque de la ficha. La regla le
  dice que cuente lo principal y cierre con «Aquí lo ves completo:»; si le preguntaron algo puntual, lo contesta sin enlace. Sin la página, o si nada de lo que se muestra es largo, sus instrucciones quedan iguales (y la caché también). **Nunca uno que no abre:** `ReplyGuard` revisa cada enlace a una página de
  ayuda (`AnswerLinks::broken`), le pide corregirlo una vez y, si insiste, lo quita.

### 6.9 Memoria y aprendizaje del agente (0.12.0)

El agente recuerda a cada persona y aprende de cómo responde el equipo, sin reentrenar un modelo: lo que recuerda va en el contexto de cada turno y lo que aprende, en sus instrucciones (M11 «Lo que aprendió»). Se configura en el estudio (`ai_agent_settings.learning`: `mode` = `auto` aprende solo, `review` te pide aprobar, `off` no aprende; `memory` = recuerda o no).

- **Lo que recuerda de cada persona** (`ai_contact_memories`, cifrado, uno por contacto): hasta 12 datos de hasta 160 caracteres («Quiere una página informativa», «Empieza desde cero») y lo que quedó pendiente («Le iba a mandar los planes»). Lo actualiza `RememberConversation` (cola `ai`, función económica `agent_memory`) unos 45 s después de que la IA conversa (`igr-ai.learning.memory_delay_seconds`) y solo con la conversación en calma: si la persona sigue escribiendo, espera otra vez (hasta 4 intentos). Solo después de turnos en los que el modelo leyó el chat (un traspaso por palabra clave no gasta otra llamada). **Nada inventado** (`UpdateContactMemory`): cada dato nuevo trae la frase del cliente que lo respalda, que debe estar tal cual en sus mensajes y compartir una palabra con el dato; las cifras de un dato, en lo que escribió el cliente; sin correos ni teléfonos (`PiiScrubber`). Sin IA o si falla, queda como estaba. La memoria va en el bloque de contexto del turno (`AgentContext`, nunca en el `system`), también en otra conversación días después, y sus cifras cuentan como dichas por el cliente para `ReplyGuard`. Sigue al contacto fusionado (`AgentMemory::ownerId`; `MergeContacts` une las dos con `AgentMemory::merge`). El equipo la ve en el perfil del chat («Lo que recuerda la IA») y puede olvidar un dato o todo (`DELETE inbox/conversations/{id}/ai-memory[?index=]`, con `useInbox` y acceso al chat; auditoría `contact.ai_memory_forgotten`). Se exporta y se borra con los datos del contacto (`ExportContactData`, `DeleteContactData`) y se purga a los 730 días sin cambios (los de los mensajes).
- **Lo que respondió en un formulario (0.75.0, `FormAnswers::forAi`):** el agente ve en el contexto del turno, como datos y nunca en sus instrucciones, las respuestas de los 3 últimos formularios de la persona (sitio y anuncios, hasta 1.500 caracteres). Así no vuelve a preguntar lo que ya dijo.
- **Lo que aprende del equipo** (`ai_agent_lessons`, `agl_`): reglas cortas (hasta 280 caracteres, sin datos de la persona) que van en las instrucciones del agente («# Lo que aprendiste del equipo») mientras estén activas (las 40 más recientes, `igr-ai.learning.max_active`; cambian poco, así la caché casi no se rompe). Tipos: `behavior` (cómo responder) y `fact` (un dato del negocio: sus cifras cuentan como hechos para `ReplyGuard`, como la ficha). Fuentes:
  - `edited`: alguien cambió la sugerencia de la IA antes de enviarla (modo «La IA sugiere»).
  - `team_reply`: alguien del equipo respondió donde la IA pasó el chat porque no sabía (`needs_person`, `unverified_numbers`, `empty_reply`; no por un cliente molesto o que pidió una persona) — desde la bandeja o el celular.
  - `correction`: «Corregir y enseñar» con «Una regla para responder».
  - `manual`: escrita en «Lo que aprendió».
  - `question` (0.13.0): la respuesta del dueño a una pregunta del agente, como regla o «que lo atienda mi equipo» (§6.10).
  En los dos primeros casos `LearnFromTeam` (cola `ai`, 90 s después, función económica `agent_learning`) compara lo que escribió el cliente, lo que propuso la IA y lo que respondió la persona, y saca **una** regla general o nada (si la sugerencia salió casi igual, la IA acertó; un caso puntual no se aprende). La lección no lleva correos ni teléfonos y sus cifras tienen que estar en lo que respondió el equipo. **Qué queda activo:** en `auto`, las de cómo responder; un dato del negocio o una lección con cifras siempre espera aprobación; en `review`, todo espera; en `off`, no se aprende. Las repetidas se unen (`lesson_hash` y parecido de palabras) y suman `times`; una descartada no vuelve. **De un chat donde la persona intentó darle órdenes a la IA no aprende nada (0.87.0, §6.24):** una regla vale para todos los clientes. Tope de 60 llamadas al día por espacio de trabajo (`igr-ai.learning.daily_calls`). El ejemplo (cliente, IA y equipo) va cifrado y se borra a los 180 días o con el contacto. API: `GET agent/lessons`, `POST agent/lessons`, `PATCH agent/lessons/{id}` (ver: `useInbox`; cambiar: `manageInbox`).
- **Costo:** las dos funciones usan el modelo económico (`fast`) con esfuerzo bajo, fuera de la respuesta al cliente. La memoria se actualiza una vez por tramo de conversación; el aprendizaje, solo cuando el equipo corrige.
- **Resumen del estudio:** `AgentPerformance` suma `learning` (lecciones en uso, por aprobar y aprendidas en el periodo) y el resumen invita a revisar las que esperan.

### 6.10 El agente pregunta para mejorar (0.13.0)

Además de aprender de lo que hace el equipo (§6.9), el agente toma la iniciativa: una vez al día revisa sus conversaciones y le pregunta al dueño lo que no sabe o le genera dudas, como un empleado nuevo. Lo que el dueño responde queda en lo que sabe el agente; **nada se aprende sin esa respuesta**. Se prende o apaga en el estudio (`ai_agent_settings.learning.ask`, prendido de fábrica) y se ve en M11 «Te pregunta».

- **Qué revisa** (`AgentQuestionSignals`, solo turnos reales): las preguntas que buscó y no encontró (`knowledge_gaps` abiertas, con cuántas veces las hicieron), los chats que pasó porque no sabía (`needs_person`, `unverified_numbers`, `empty_reply`, con lo que respondió el equipo después, desde la bandeja o el celular), las respuestas marcadas como error en la revisión y algunas respuestas recientes para revisarse a sí mismo. Todo pasa por `PiiScrubber` y se recorta a 400 caracteres. Lo que ya originó una pregunta (pendiente, respondida o descartada; `refs`) no vuelve a entrar, y tampoco lo que ya es un freno (0.89.0, §6.26).
- **Cómo pregunta** (`GenerateAgentQuestions`, función económica `agent_questions`): la IA recibe la ficha, las preguntas frecuentes, las reglas activas y lo que ya preguntó (para no repetirlo), y devuelve hasta 3 preguntas, de la más útil a la menos útil, agrupando lo que es lo mismo dicho de otra forma. Cada una trae por qué la hace («Me lo preguntaron 4 veces esta semana»), el tipo (`unknown`, `confirm`, `behavior`, `profile`), dónde quedaría la respuesta (`faq`, `lesson` o `profile:<parte>`), la pregunta del cliente para la pregunta frecuente y, solo si alguien del equipo ya respondió algo parecido, una **respuesta sugerida**. Validación: sin correos ni teléfonos; las cifras de la pregunta deben estar en lo que vio y las de la respuesta sugerida, en lo que escribió el equipo (si no, la pregunta no va o va sin sugerencia); se descartan las repetidas (`question_hash` y parecido de palabras con las pendientes). **Sin IA** (apagada, sin saldo o con falla) pregunta igual con reglas: las preguntas sin responder que más se repiten («Un cliente preguntó «…». ¿Qué le respondo?») y una parte importante de la ficha vacía (de qué se trata el negocio, qué ofrece, horario, medios de pago y contacto; envíos y cambios solo si vende en línea).
- **Cuándo:** `igr:agent:questions` corre cada hora y encola `AskOwner` (cola `ai`, uno por espacio de trabajo) una vez al día (`igr-ai.learning.questions_every_hours`), entre las 9:00 y las 18:00 de la zona horaria del negocio. Como mucho 8 preguntas esperando (`GenerateAgentQuestions::MAX_PENDING`): si el dueño no responde, no insiste con más. Las que dejó la configuración o un oficio (`origin = 'setup'`) no cuentan (0.89.0): un oficio aplicado con el agente ya atendiendo deja hasta diez respuestas por aprobar, y con ellas dejaría de preguntar lo que sí le escriben los clientes. Lo que más lo frena (§6.26) sí cuenta, para que no pregunte más mientras esperan, pero se agrega aunque ya haya 8: es lo que más chats le cuesta al negocio. «Revisar ahora» (`POST agent/questions/review`, una vez cada 10 minutos) revisa sin esperar. Comparte el tope diario de llamadas del aprendizaje (`igr-ai.learning.daily_calls`).
- **Aviso:** con preguntas nuevas, `agent.questions` a dueños y administradores por los canales de Conversaciones de «Mis avisos» (avisos.md).
- **Responder** (`AnswerAgentQuestion`; responder es aprobar, se usa desde el siguiente mensaje):
  - `faq`: una pregunta frecuente en la biblioteca (la pregunta del cliente, que el dueño puede cambiar, y su respuesta; cuenta para el tope de fuentes del plan).
  - `lesson`: una regla activa (`ai_agent_lessons`, fuente `question`, hasta 280 caracteres).
  - `profile`: se agrega a la parte de la ficha elegida, dentro del tope de palabras (auditoría `agent.profile_updated`).
  - `handoff` («Que lo atienda mi equipo»): una regla activa «Si preguntan «…», no lo respondas tú: pasa el chat a una persona del equipo», con lo que el dueño quiera que diga mientras tanto.
  Las preguntas sin responder de las que salió quedan respondidas (con la fuente, si es `faq`). «No aplica» la descarta junto con ellas y no vuelve. Auditoría `agent.question_answered` y `agent.question_dismissed`.
- **Datos:** `ai_agent_questions` (`aqs_`): la pregunta, el contexto (por qué, la situación, cómo lo preguntaron y lo que respondió el equipo), la respuesta sugerida y la del dueño, cifrados. API: `GET agent/questions?status=`, `POST agent/questions/{id}/answer {answer, save_as, situation?, profile_key?}`, `POST agent/questions/{id}/dismiss` y `POST agent/questions/review` (todas con `manageInbox`). `AgentPerformance` suma `learning.questions` (las que esperan) y el resumen invita a responderlas.
- **Costo:** una llamada económica al día por negocio, solo si hay algo nuevo que revisar o falta algo en la ficha.


### 6.11 El agente ordena lo que sabe y te avisa al concretar (0.14.0)

Lo que sabe el agente crece desde muchos lados (la ficha, la biblioteca, las respuestas a sus preguntas, lo que aprende del equipo, «Corregir y enseñar», las instrucciones) y con el tiempo puede contradecirse («el envío vale $12.000» en la ficha y «el envío es gratis desde $150.000» en una regla), repetirse o quedar en el lugar equivocado. Un modelo no se reentrena: lo que sabe es el contexto que recibe en cada turno, así que **mantener ese contexto limpio es entrenarlo**. Desde la 0.14.0 el agente revisa su conocimiento completo, propone ordenarlo y revisa lo nuevo antes de guardarlo. **Nada cambia sin que el dueño elija.** Se prende o apaga en «Cómo aprende» (`ai_agent_settings.learning.organize`, prendido de fábrica).

- **Todo en una lista** (`KnowledgeInventory`): la ficha por partes, las preguntas frecuentes, los textos, las reglas activas, las instrucciones y, de los documentos y las páginas, los trozos que tocan los mismos temas que lo demás (los que traen cifras). Cada parte lleva su referencia (`profile:<clave>`, `kns_…`, `agl_…`, `instructions`, `chk_…`) y la huella de su texto (`version`); la huella de todo (`fingerprint`) dice si algo cambió. Se pueden cambiar desde una propuesta la ficha, las preguntas frecuentes, los textos cortos, las reglas y las instrucciones; un documento o una página no (la propuesta dice qué actualizar en el archivo).
- **La revisión diaria** (`ReviewAgentKnowledge`, función `agent_knowledge_review` del grupo principal, esfuerzo medio): `igr:agent:organize` corre cada hora y encola `OrganizeKnowledge` (cola `ai`, uno a la vez por espacio de trabajo) solo si toca (`due()`): entre las 9:00 y las 18:00 de la zona del negocio, como mucho cada 24 horas (`igr-ai.learning.organize_every_hours`) y **solo si algo de lo que sabe cambió** desde la última revisión. La IA recibe todo junto y devuelve hasta 8 propuestas nuevas (como mucho 15 esperando, `AgentProposal::MAX_PENDING`), cada una de un tipo:
  - `conflict` (**choca**): dos partes dicen cosas distintas de lo mismo. No decide cuál vale: pregunta («¿El envío vale $12.000 o es gratis desde $150.000?») y da una opción por versión, cada una con los cambios que dejan todo igual a esa versión.
  - `duplicate` (**se repite**): queda una sola, la más completa.
  - `move` (**está en otro lugar**): un dato del negocio guardado como regla, una forma de actuar guardada como pregunta frecuente.
  - `clarify` (**no se entiende**): una regla o una respuesta que se puede leer de dos formas, con una versión más clara.
  Cada propuesta lleva el impacto (`high`, `medium`, `low`), un título, por qué y sus opciones (`{label, note?, changes: [{op: create|update|delete, ref?, type, …}]}`). **Validación:** los textos nuevos solo llevan cifras que ya estaban en lo que tocan (`NumberValidator`) y solo tocan referencias que existen; una propuesta inválida se descarta. Lo mismo sobre las mismas versiones no se propone dos veces (`fingerprint` único), tampoco lo que el dueño descartó. **Sin IA** (apagada, sin saldo o con falla), con reglas: las preguntas frecuentes iguales (repetidas o con respuestas distintas) y las reglas parecidas con cifras distintas. «Revisar ahora» (`POST agent/proposals/review`) revisa sin esperar (una vez cada 10 minutos). Con propuestas nuevas, aviso `agent.knowledge` a dueños y administradores (avisos.md). Comparte el tope diario de llamadas del aprendizaje (`igr-ai.learning.daily_calls`).
- **Aplicar** (`ApplyAgentProposal`): el dueño elige una opción y se aplica junta, en una transacción (primero lo que se borra, después lo que se cambia y al final lo que se crea), por las acciones de siempre (`SaveKnowledgeSource` vuelve a indexar, `SaveAgentLesson` une repetidas, la ficha respeta su tope de palabras). Si algo de lo que toca cambió desde que se propuso, no se aplica y queda `stale` («Ya no aplica»: la próxima revisión lo vuelve a mirar). Lo que cambia una propuesta no dispara otra revisión (la huella se pone al día). «Descartar» no cambia nada y no vuelve. Auditoría `agent.proposal_applied` y `agent.proposal_dismissed`.
- **Antes de guardar algo nuevo** (`CheckKnowledgeConflicts`, función económica `agent_knowledge_check`, `POST agent/knowledge/check {text, question?, ref?}`): al responder una pregunta del agente, al responder una pregunta sin respuesta, al escribir o cambiar una regla, el estudio pregunta si lo nuevo choca o repite algo que ya sabe. Busca lo que habla del mismo tema (las mismas palabras con contenido) y, si hay algo, le pregunta a la IA; sin IA, casi las mismas palabras es «repite» y el mismo tema con otras cifras es «choca». Si choca, el dueño ve con qué y elige: cambiar lo que escribió, **reemplazar lo de antes** (`replaces`: hasta 5 referencias en `POST agent/lessons`, `PATCH agent/lessons/{id}`, `POST agent/questions/{id}/answer`, `POST agent/knowledge/sources`, `POST agent/knowledge/sources/{id}` y la respuesta de una pregunta sin responder; `RetireKnowledge` borra las preguntas frecuentes y los textos y deja de usar las reglas; la ficha y las instrucciones se cambian en su lugar; auditoría `agent.knowledge_replaced`) o guardar los dos. Si la revisión falla, se guarda igual: nunca frena al dueño.
- **Te avisa y sigue atendiendo** («Cuándo te avisa y cuándo te pasa el chat», `handoff_rules.notify_sale`, prendido de fábrica): el agente tiene la herramienta `notify_team {what: sale|order_details|callback|other, summary}` para cuando el cliente **concreta algo** (decide comprar o contratar, deja los datos del pedido o la entrega, pide que lo contacten). A diferencia del traspaso (`handoff_to_human`, que apaga la IA en ese chat), el chat sigue con la IA y el equipo se entera para cerrar, despachar o llamar. `NotifyTeamFromChat` deja el resumen como nota del chat, el evento `team_notified` en su historia y el aviso `agent.notify` (grupo Conversaciones: a quien atiende el chat o, sin dueño, a quienes ven todo, `InboxAlerts::targets`), una vez por chat, motivo y día, sin correos ni teléfonos en el cuerpo. En la prueba del panel no avisa a nadie (el turno dice que habría avisado). Las tres formas, en el estudio: «Te avisa y sigue atendiendo» (`on_sale` apagado, `notify_sale` prendido), «Te pasa el chat» (`on_sale`) y «Sigue sola, sin avisarte» (los dos apagados). Lo que el agente no sabe, un cliente molesto o lo que pide una persona sigue pasando el chat como siempre.
- **Datos:** `ai_agent_proposals` (`akp_`): tipo, impacto, título, por qué, pregunta y opciones (cifrados), referencias y sus huellas, estado (`pending`, `applied`, `dismissed`, `stale`), la opción elegida, origen (`ai` o `rules`) y quién la resolvió. Las resueltas se purgan a los 180 días (`igr:retention:purge`). API (todas con `manageInbox`): `GET agent/proposals?status=pending|resolved` (con `organize`, `reviewing`, `last_review_at`, `changed_since_review`, `counts` y `pending_by_kind`), `POST agent/proposals/review`, `POST agent/proposals/{id}/apply {option}`, `POST agent/proposals/{id}/dismiss` y `POST agent/knowledge/check`.
- **Costo:** la revisión usa el modelo principal una vez al día como mucho y solo si algo cambió; la revisión de choques, el económico, solo cuando hay algo del mismo tema.

### 6.12 La primera vez del agente: aprende de tu web y de tus chats (0.15.0)

En el asistente de configuración, el paso «Tu agente aprende» (`docs/diseno/enfoque-v3.md` §5, modulos.md M23) propone
lo que va a saber el agente para que el dueño no empiece con la página en blanco. **Nada se guarda sin su aprobación.**

- **Qué lee** (`LearnAgentSetup`, función `agent_setup` del grupo principal, salida estructurada, `LearnAgentSetupJob`
  en la cola `ai`, uno a la vez por espacio de trabajo): hasta 6 páginas de la web conectada (del sitemap, primero las
  que por su dirección o su título hablan del negocio: nosotros, envíos, pagos, contacto, preguntas, horario,
  devoluciones, servicios, precios, políticas; hasta 1.200 palabras cada una, con `WebFetcher` y `SafeHttp`) y hasta 30
  intercambios de los chats de los últimos 180 días (la pregunta del cliente y la respuesta del negocio desde la
  bandeja, la app de WhatsApp o el historial importado), sin correos, teléfonos ni nombres (`PiiScrubber`).
- **Qué propone:** la ficha por tema (`about`, `offer`, `shipping`, `hours`, `contact`, `payment_methods`, `returns`),
  hasta 12 preguntas frecuentes con su respuesta y su origen (la web o los chats) y hasta 6 cosas que todavía no sabe.
- **Validación:** cada cifra de la propuesta debe estar en lo que leyó (`NumberValidator`); un texto con cifras que no
  están, o con un correo o un teléfono que no sale de la web (el contacto del negocio), se descarta y ese tema queda
  como pregunta. Las preguntas frecuentes repetidas o con datos personales se descartan. Lo que falte de los temas
  principales también queda como pregunta (`onboarding.agent_ask.*`).
- **Sin IA** (apagada, sin cupo, sin el agente en el plan o con falla del proveedor): responde `unavailable` o `failed`
  con las preguntas de los temas que faltan; la pantalla deja llenar la ficha a mano.
- **Guardar** (`ApplyAgentSetup`): lo que la persona aprobó y cambió va por las acciones de siempre: la ficha con
  `SaveAgentProfile` (la misma de «Lo que sabe», con su tope de palabras), cada pregunta frecuente como fuente `faq` con
  `SaveKnowledgeSource` (sin repetir y hasta el tope del plan) y lo que no sabe como preguntas de «Te pregunta»
  (`ai_agent_questions`, `origin = setup`, §6.10), que siguen en «Por revisar».
- **Costo:** una llamada del modelo principal cada vez que la persona pide «Aprender de mi negocio» (6 por minuto como
  mucho); la propuesta vive un día en la caché, cifrada (`AgentSetupStatus`).

### 6.13 Escucha, ve y cobra (0.16.0)

En WhatsApp mucha gente no escribe: manda una nota de voz, la foto de lo que busca o el pantallazo de la transferencia.
Hasta la 0.15.0 el agente solo leía texto y esos mensajes quedaban sin respuesta o con «no puedo ver archivos».

- **Notas de voz** (`TranscribeVoiceNote`, `VoiceTranscriber`): el audio se transcribe al llegar, después de guardarlo
  (`StoreInboundMedia` → `UnderstandInboundMedia`, cola `ai:live`, solo IDs). El proveedor se elige en Plataforma → Ajustes →
  IA (`ai.transcription_provider`): `local` (el servicio de ML del servidor, faster-whisper en CPU con int8, modelo
  `base` o `small`; `POST {IGR_ML_URL}/v1/transcribe` con los bytes, el audio nunca se guarda en disco del ML), `api`
  (cualquier servicio compatible con `/audio/transcriptions`: URL base, clave y modelo; con `SafeHttp`) u `off` (de
  fábrica). Imagina Whats ya trae su transcripción y no se repite (`provider = imagina_whats`). Topes: duración
  (`ai.voice_max_seconds`, 300 s), peso (16 MB) y un cupo diario por espacio de trabajo (`ai.media_daily_limit`, 300
  de cada cosa); lo que pasa del tope queda `failed` con el motivo.
- **Fotos y PDF** (`DescribeInboundMedia`, `MediaVision`, función `media_vision` del grupo económico, esfuerzo bajo):
  la visión de Claude con salida estructurada dice el tipo (`product_photo`, `payment_receipt`, `screenshot`,
  `document`, `other`), una descripción corta sin nombres, correos, teléfonos ni números de cuenta (`PiiScrubber`) y,
  si es un comprobante, **solo lo visible**: monto, moneda, referencia, fecha y banco (`ReceiptAmount` normaliza el
  monto). Imágenes hasta 5 MB y PDF hasta 10 MB y 10 páginas. Se apaga con `ai.media_vision`; gasta del tope mensual
  de IA del espacio de trabajo como las demás funciones.
- **Dónde queda:** `messages.payload.transcript` (`status`, `text`, `language`, `duration`, `provider`, `model`,
  `reason`, `at`) y `messages.payload.vision` (`status`, `kind`, `description`, `receipt`, `reason`, `at`), cifrados
  con el mensaje: se borran, se exportan y se archivan con él. `MediaUnderstanding` es **la** regla (estados `pending`,
  `done`, `failed`; motivos `download`, `too_long`, `too_large`, `limit`, `unavailable`, `provider`, `empty`,
  `unsupported`, `off`; `too_long`, `too_large` y `unsupported` son definitivos). Un fallo pasajero se reintenta a los
  15 y 45 s; desde el chat, «Transcribir» o «Volver a mirar» (`POST inbox/attachments/{id}/understand`).
- **Si alguien borra ese archivo (0.88.0, `docs/diseno/equipo-en-orden.md` §8.2):** se va lo leído y también lo que la IA copió de ahí a otra
  parte (`Erase\FileTraces`): memoria del cliente, campos y ficha que llenó sola, turnos (`tool_calls`, `basis`, `validation`), preguntas al equipo,
  acciones, lecciones, «Entrenar», casos de prueba, resumen, notas y avisos automáticos. `FileWords` saca del archivo las palabras y los números
  que lo identifican, quita los que el cliente escribió aparte o el negocio ya había dicho, y tacha el resto con `•••`. No usa IA. Una respuesta
  por aprobar que lo cite se descarta. En su lugar, la IA lee «[Envió una foto y el equipo lo borró del chat por privacidad: documento de identidad]»: así no se la vuelve a pedir. **Una tabla nueva
  donde la IA guarde lo que dijo el cliente se agrega a `FileTraces`.**
- **Lo leen todos como texto:** `SharedContent::describe()` convierte la nota de voz en «[Nota de voz] …» y la foto en
  «[Envió una foto de un producto: …]» (un comprobante, marcado «sin verificar») para el agente, el clasificador de intención y la memoria del contacto.
- **El agente espera:** mientras algo del último mensaje está `pending`, el turno espera hasta `igr-ai.media.wait_seconds`
  (60 s, revisando cada 5). Si no llegó o falló, sin gastar una llamada al modelo, hace lo que diga «Cómo atiende» →
  «Avisos y traspasos» (`handoff_rules.unreadable_media`): `ask` (de fábrica) le pide con amabilidad que lo escriba;
  `handoff` pasa el chat con el motivo `unreadable_media`.
- **El agente nunca confirma un pago** (`PaymentClaims`): con un comprobante en el chat, una respuesta que lo da por
  recibido, aprobado o confirmado se corrige una vez y, si insiste, sale un texto fijo («¡Gracias por enviar el
  comprobante! Nuestro equipo lo verifica y te avisamos apenas quede listo.»). `RecordPaymentReceipt` deja una nota con lo visible, el evento `payment_receipt` en
  la historia y el aviso «… mandó un comprobante de pago» (`inbox.payment_receipt`, docs/avisos.md) una vez por mensaje,
  también con «avisar al concretar» apagado: verificar un pago es del equipo.
- **Revisión de pagos en toda respuesta (0.42.0):** toda respuesta del agente, haya o no comprobante, pasa por la
  revisión de pagos: una frase que da un pago por confirmado (sin ser condicional) se cambia; sin comprobante dice
  «Nuestro equipo verifica los pagos y te avisamos apenas quede confirmado.». Las cifras de dinero de la respuesta solo
  valen si salen de las herramientas, las políticas o lo que el negocio ya dijo.
- **Instrucción para la IA en un chat** (`ChatInstructions`): una nota interna marcada «Para la IA»
  (`conversation_notes.for_ai`, hasta 500 caracteres) es una instrucción que el agente sigue solo en ese chat. Va en el
  contexto del turno (`AgentContext`), **nunca** en el system en caché; manda sobre las instrucciones generales y nunca
  sobre las reglas que no se rompen; sus cifras cuentan como hechos de `ReplyGuard` (si el dueño escribe «envío gratis
  por $0» el agente lo puede decir). Vale hasta que alguien la quita (`DELETE inbox/conversations/{id}/ai-instructions/{nota}`)
  o se cierra el chat (`ai_cleared_at`); la nota sigue en la historia, tachada. Si el cierre se deshace («Deshacer» de
  5 s), vuelven a valer las que ese cierre quitó (el evento del cierre guarda cuáles, `ai_notes_cleared`), no las que
  alguien quitó antes; cerrar y reabrir a mano no las devuelve (0.20.0).
- **Cobrar en el chat:** la herramienta `create_cart_link` cambió de nombre a `create_checkout_link` y arma el enlace con
  `CartRestoreLink::forItems` (los productos firmados en `?igr_cart=`, sin guardar un carrito antes). El equipo
  manda «Enviar enlace de pago» de un pedido pendiente (`SendInboxMessage` tipo `pending_payment` con `order_id`): el
  `pay_url` de WooCommerce que llega con `order.payment_pending` (eventos.md; cifrado en `orders.pay_url`, se borra al
  pagarse). Cada enlace para comprar o pagar lleva `payload.sell` y la burbuja muestra su estado (`SellStatus`:
  `sent`, `opened` por el clic rastreado, `paid` por la atribución del pedido o el pedido pendiente ya pagado).
- **«La IA no respondió»** (`AiNoReply`): en modo automático, si el cliente lleva `igr-ai.agent.no_reply_seconds` (45 s)
  sin respuesta y la IA no va a responder, la barra de la IA dice por qué (`no_balance`, `own_budget`, `ai_disabled`, `provider`,
  `unreadable`, `blocked`, `not_customer`, `team_hours`, `understanding`, `window_closed`, `unknown`) con «Tomar el
  chat» y dónde se arregla. `WatchUnansweredChat` (cola `default`, a los `no_reply_notice_seconds`, 90 s; 0 lo apaga)
  avisa al equipo una vez por mensaje (`conversation.no_reply`). Desde la 0.77.0 cuenta desde que le toca a la IA (con «espera a
  que responda el equipo», después de esa espera).
- **Responder yo sin pausar la IA** (`keep_ai` en el envío, «La IA sigue»): el equipo contesta y la IA sigue atendiendo
  el chat (antes, escribir la pausaba siempre).
- **Sugerir sobre un mensaje y sus fuentes:** `POST inbox/conversations/{id}/suggest {message_id?}` responde la
  sugerencia y `sources` (`[{id, title}]` de la biblioteca que leyó); el editor muestra «Según: Envíos y Garantía».
- **Costo:** una transcripción local no gasta IA; por API, lo que cobre ese proveedor. `media_vision` usa el modelo
  económico con un tope de 700 tokens de salida, una vez por archivo.

### 6.14 Procedimientos, instrucciones por secciones y borrador que se publica (0.17.0)

Un agente atiende mejor si sabe qué hacer en cada situación sin leer todo cada vez. Desde la 0.17.0 las instrucciones del negocio van **por secciones** con condiciones, lo que se hace en una situación concreta va en **procedimientos** que el agente abre solo cuando aplican, y todo lo que se cambia en el estudio queda en un **borrador** que llega a los chats al publicar.

- **Instrucciones por secciones** (`ai_agent_settings.instruction_sections`): hasta 10 secciones (`AgentSettings::SECTIONS_MAX`), cada una `{key, title, body, conditions}`, hasta 3.000 caracteres por sección y 8.000 entre todas (`INSTRUCTIONS_MAX`; antes, un solo texto de 2.000). **Compatible con lo de antes:** sin secciones guardadas, el texto de `instructions` es la primera sección («Instrucciones generales», clave `general`); al guardar secciones, `instructions` queda con el texto de todas juntas (para volver atrás) y una pantalla vieja que solo manda `instructions` sigue funcionando. Van en el system **en caché**, después de las reglas que no se rompen («# Instrucciones del negocio», cada sección con su título); las que tienen condición llevan la condición en palabras («Solo fuera del horario de atención»). El system no cambia entre turnos: **lo que aplica ahora** lo dice el contexto del turno (`AgentContext`, solo si hay algo con condición: la situación, lo que aplica ahora y lo que no), así la caché sirve igual.
- **Condiciones** (`AgentConditions`, para secciones y procedimientos): `hours` `any` | `open` | `closed` (el horario de atención del negocio), `channels` (vacío: todos; `whatsapp`, `messenger`, `instagram`), `customer` `any` | `new` (sin compras ni conversaciones antes) | `returning` y `source` `any` | `ad` (**solo quienes llegan de un anuncio**, #31: un mensaje del cliente de los últimos 7 días trae la marca de un anuncio de clic a WhatsApp, `ctwa_clid`, o la referencia de un anuncio de Messenger o Instagram, `AgentConditions::cameFromAd`). `describe()` las dice en palabras y `situation()` calcula las del turno; «Pruébalo» puede fijarlas.
- **Procedimientos** (`ai_agent_procedures`, `apr_`): «Cuando… / Haz… / Cuidado con… / Pásalo a una persona si…» (`trigger`, `steps`, `cautions`, `handoff`), con nombre, una clave corta (`key`, única por espacio de trabajo), herramientas sugeridas, condiciones, un mensaje de ejemplo para probarlo, estado `active` | `off` y origen `own` | `template` | `ai`. Hasta 60 por espacio de trabajo y 30 activos (`igr-ai.procedures`; el plan manda si define `agent_procedures`). Lo que está entre [corchetes] es por completar y **no se puede activar** hasta cambiarlo.
  - **Cómo los usa el agente:** el system lleva solo el **índice** de los activos publicados (la clave, el nombre, cuándo aplica y su condición), así cuesta poco aunque haya muchos. Cuando la conversación encaja, el agente llama `open_procedure {key}` (se ofrece solo si hay procedimientos activos), recibe los pasos, los cuidados, cuándo pasar el chat, las herramientas que usa y su condición, y los sigue; el contexto del turno dice si su condición se cumple ahora. Cada turno guarda los que abrió en `validation.procedures` (`[{id, key, name}]`) y suma `uses_count` y `last_used_at`.
  - **Hechos y límites** (`ReplyGuard`): lo que trae un procedimiento abierto cuenta como hecho para las cifras de la respuesta (igual que la biblioteca); las cifras que no están en él ni en otra fuente siguen sin poder decirse. Lo que dice «Cuidado con…» y «Pásalo a una persona si…» va con los pasos: si toca pasar el chat, el agente usa `handoff_to_human` como siempre.
  - **Con lo que sabe:** los procedimientos activos son partes de `KnowledgeInventory` (tipo `procedure`, referencia `apr_…`) y cada sección de las instrucciones también (`instructions:<clave>`; `instructions` sigue siendo la sección «general»). Así `CheckKnowledgeConflicts` avisa si algo nuevo choca con un procedimiento y `ReviewAgentKnowledge` propone ordenarlos (un dato del negocio que está en un procedimiento y debería ir en la ficha, dos que dicen lo mismo); un procedimiento no se cambia desde una propuesta (la propuesta dice qué cambiar), una sección sí (`ApplyAgentProposal`).
  - **Plantillas por tipo de negocio** (`ProcedureTemplates`, textos en `lang/es/procedures.php` con lo regional en `lang/es_MX` y `lang/es_VE`): para tiendas, devoluciones y cambios, cambio de talla, pago contraentrega, envíos y seguimiento, pago por transferencia, producto agotado y compras al por mayor; para servicios, agendar, reprogramar o cancelar una cita, cotizar, precios y formas de pago, primera vez y urgencias. Las del tipo de negocio salen primero; llegan **apagadas** para completar lo que está entre corchetes.
  - **Redactados por la IA** (`DraftAgentProcedure`, función `agent_procedure_draft` del grupo principal, esfuerzo medio): «Convertir en procedimiento» desde un chat de la bandeja (los últimos 40 mensajes) y «Sugerir con IA» desde muchos (`SuggestAgentProcedures`, cola `ai`, los chats de los últimos 30 días con más mensajes del equipo y la IA, hasta 25, y hasta 5 propuestas por vez). Antes de enviar, `PiiScrubber` quita correos y teléfonos y el nombre del contacto se cambia por [cliente]; la IA recibe el negocio, la ficha y los chats limpios, y devuelve procedimientos que **no llevan datos de clientes**; lo que no sabe con certeza (días, montos, cuentas) lo deja entre [corchetes]. `NumberValidator`: cada cifra debe estar en los chats o en la ficha; si no, esa propuesta se descarta. Las propuestas quedan **sin revisar** (`reviewed` false) en «Por revisar» → «Procedimientos»; no se usan hasta que el dueño las apruebe (activas o apagadas) o las descarte. Sin IA, no se pueden pedir.
- **Borrador y publicar** (#32): todo lo que se edita en el estudio (las secciones, los procedimientos, la ficha y «Cómo atiende») va al **borrador**; el agente usa lo publicado hasta «Publicar».
  - **Una sola puerta** (`AgentConfig`): `published()`, `draft()` y `for($view)` devuelven la configuración completa (`AgentConfigView`: ajustes y procedimientos) para leerla; el agente siempre lee lo publicado y «Pruébalo», el borrador (o lo publicado con «Probar lo publicado»). El borrador de los ajustes vive en `ai_agent_settings.draft` (solo lo que cambió); el de cada procedimiento es su fila, con `published` (la foto que lee el agente; null: nunca publicado) y `pending_delete`.
  - **Antes / Después** (`AgentConfig::changes()`, `GET agent/config`): lo que cambia al publicar, en el orden del estudio, con el texto de antes y el de después; `draft.pending` es el número que muestra la barra.
  - **Publicar** (`POST agent/config/publish`): en una transacción, los ajustes del borrador pasan a la fila publicada, cada procedimiento toma su foto (o se borra) y se guarda una **versión** (`ai_agent_versions`, `agv_`: `number`, `snapshot` cifrado y serializable con `SNAPSHOT_SCHEMA` 1, `changes`, quién y cuándo). La primera vez se guarda también la versión 0, la foto de antes. «Descartar cambios» (`POST agent/config/discard`) vuelve todo a lo publicado. Auditoría `agent.config_published` y `agent.config_discarded`.
  - **Lo que no pasa por el borrador:** la biblioteca, las reglas aprendidas, prender o apagar el agente, su modo y cómo aprende se guardan al momento. **Lo aprobado en «Por revisar»** (respuestas a sus preguntas, propuestas de orden y procedimientos de la IA) se publica directo y queda también en el borrador si había cambios, para no perderlo. Si esa parte de la ficha ya tenía algo esperando en el borrador, lo aprobado se le suma en vez de reemplazarlo (0.89.0): antes, responder una pregunta borraba lo que alguien había escrito y no había publicado.
  - **La pantalla edita el borrador, por partes (0.77.0).** Hasta la 0.76.0 el estudio pedía `GET agent/settings` sin
    `?view=draft`: el formulario mostraba siempre lo publicado y al guardar mandaba todos los ajustes, así que guardar una sección
    sacaba del borrador lo pendiente de las demás. Ahora:
    - **Carga el borrador** (`?view=draft`), también después de guardar y al recargar. `live.attention` trae lo que rige hoy, para
      los textos que hablan de lo que está pasando.
    - **Manda solo lo que cambió**, con `base` (cómo estaba al empezar a cambiarlo). El hub lo combina con el borrador, opción por
      opción en los grupos (`AgentDraftPatch::BY_KEY`), en una transacción con la fila bloqueada. La ficha, las reglas de reparto y los agentes
      por función van igual.
    - **Si otra persona cambió lo mismo, no se pisa en silencio:** `409` `draft_conflict` (`DraftConflict`) con `conflicts` y lo
      guardado ahora; la pantalla pregunta con cuál quedarse (`ConflictDialog`) y «Dejar lo mío» reenvía con `overwrite: true`. Un
      procedimiento se guarda completo, así que manda `seen` (el `updated_at` del que se abrió) y vale la misma pregunta.
    - **Un valor de fábrica no es un cambio:** el texto de espera de la revisión (`hold_text`) solo se guarda si es distinto.
    - **«Ver cambios» habla con los nombres de la pantalla** (`changeText.ts`), y «Cómo aprende» avisa que se aplica al guardar.
    - **Una pestaña abierta con la versión anterior** todavía manda el formulario entero: `AgentDraftPatch::fromWholeForm` lo
      reconoce y toma solo lo que cambió frente a lo publicado, que es lo que esa pantalla había cargado.
  - **Compatible:** una pantalla que no manda `draft: true` guarda en lo publicado como antes (y limpia ese campo del borrador); sin borrador pendiente, todo se ve igual que antes.
- **«Revisar» las instrucciones** (#33, `ReviewInstructions`, `POST agent/instructions/review`): por sección, lo que falta completar entre corchetes, lo que es muy corto, dos secciones que dicen casi lo mismo, lo que tiene pasos para una situación (mejor como procedimiento) y lo que choca o repite lo que ya sabe (con `CheckKnowledgeConflicts`), cada cosa con cómo arreglarla. Lee el borrador guardado.
- **Lo que logró cada procedimiento** (#34, `ProcedureStats`): en los últimos 30 días, los chats en los que se abrió, cuántos se pasaron a una persona y los pedidos y el dinero de esos chats (atribución de la bandeja). Está en cada tarjeta y, los más usados, en «Desempeño» (`GET agent/performance` → `procedures`).
- **API** (lectura con `useInbox`, cambios con `manageInbox`): `GET agent/procedures` (lista con `stats`, `pending`, uso y topes), `GET agent/procedures/templates`, `GET agent/procedures/suggestions`, `POST agent/procedures`, `PUT agent/procedures/{id}`, `POST agent/procedures/{id}/status`, `DELETE agent/procedures/{id}` (un publicado se marca para borrar al publicar), `POST agent/procedures/{id}/restore`, `POST agent/procedures/from-template {template}`, `POST agent/procedures/suggest`, `POST agent/procedures/from-chat {conversation}`, `POST agent/procedures/{id}/accept {…, activate}`, `POST agent/procedures/{id}/dismiss`; `GET agent/settings?view=draft` y `PUT agent/settings {…, draft: true}`; `GET agent/knowledge?view=draft`; `POST agent/sandbox {messages, config: draft|published, procedure?, situation?}`. Auditoría `agent.procedure_created`, `agent.procedure_updated`, `agent.procedure_status`, `agent.procedure_deleted`, `agent.procedure_accepted` y `agent.procedure_dismissed`.
- **Para la 0.18.0 (calidad medible):** las versiones ya son fotos completas y serializables (`AgentConfig::snapshot()`), `SalesAgent::sandbox($ws, $messages, $procedure, $situation, $config)` corre una conversación contra el borrador o lo publicado, y cada turno dice qué procedimientos usó (`validation.procedures`): con eso se simula antes de publicar, se califica por procedimiento y se vuelve a una versión.
- **Costo:** el índice de procedimientos son pocas líneas en el system en caché; los pasos solo se leen cuando hacen falta. Redactar con IA usa el modelo principal solo cuando el dueño lo pide.

### 6.15 Calidad medible: casos de prueba, historial, nota de cada chat y temas (0.18.0)

Para confiar en el agente hay que poder medirlo antes y después de cada cambio. Desde la 0.18.0 cada publicación queda en un historial al que se puede volver, el dueño escribe casos de prueba que se corren contra el borrador y lo publicado antes de publicar, cada chat atendido recibe una nota de 1 a 5 con su motivo y los chats se agrupan por tema con su tendencia. Todo se ve en el estudio (modulos.md M11): «Desempeño», «Pruébalo» → «Casos de prueba», «Historial» y «Por revisar» → «Experiencia».

- **Historial de versiones** (`AgentConfig`, `ai_agent_versions.source` y `restored_from`): cada publicación es una versión con quién, cuándo y qué cambió (`changes`, cada cambio con su tipo, clave, nombre y si se agregó, cambió o quitó). `source` dice de dónde salió: `publish`, `restore` o `undo`.
  - **«Volver a esta versión»** (`AgentConfig::restore`): carga la foto de esa versión en el borrador (reemplaza lo que hubiera sin publicar) para probarla y publicarla; al publicarla queda `source = restore` con `restored_from`. Lo que se guarda al instante (encender, el modo, cómo aprende, el horario de los traspasos) no vuelve. Los procedimientos se emparejan por su clave: los que la versión no tenía quedan por borrar al publicar y los que faltan vuelven como nuevos. Después, el estudio lleva a «Casos de prueba» para probarla.
  - **«Deshacer»** (`AgentConfig::undo`, `canUndo`): solo la última publicación, con una anterior y dentro de `AgentConfig::UNDO_MINUTES` (15). Publica la versión anterior como una versión nueva (`source = undo`), así el historial no pierde nada; si no cambia nada o ya pasó el tiempo responde 422. La barra de publicar lo ofrece durante esos minutos.
  - **El detalle de una versión** muestra lo que cambiaría frente a lo publicado («Ahora» y «En la versión n»), con `changeText` como en «Ver cambios».
- **Casos de prueba** (#36, `ai_agent_test_cases`, `atc_`; `SaveAgentTestCase`): un nombre, lo que escribe el cliente (uno o varios mensajes, cifrado), las frases de éxito en palabras («Debe…» / «No debe…», cifradas), la situación (dentro o fuera del horario, canal, cliente nuevo o que vuelve, si llega de un anuncio) y lo que se revisa exacto (`expect`: si pasa el chat a una persona, qué procedimiento abre, qué herramientas usa). Un caso sin frases ni nada exacto no se guarda (siempre pasaría). Tope de casos guardados: `igr-ai.tests.max_saved` (100). Estados `active`, `off` y `suggested`.
  - **De dónde salen** (`DraftAgentTestCase`): escritos por el dueño (`own`); **«Guardar como caso de prueba»** en un chat de la bandeja, en «Experiencia» y en la revisión de un turno (`chat`: los últimos `tests.chat_messages` mensajes del cliente, hasta el que se marcó, sin correos, teléfonos ni su nombre, con la situación del chat; es un borrador y el dueño escribe lo que espera); y **«Sugerir casos»** (`ai`, función `agent_test_suggest` del grupo principal, en cola con `Jobs\SuggestAgentTestCases`, uno a la vez): hasta `tests.suggest_max` casos desde la ficha, los procedimientos publicados y los temas frecuentes, sin datos de clientes y con cada cifra en la ficha o los procedimientos (`NumberValidator`). Llegan `suggested` y no corren hasta que el dueño los acepta.
- **Corridas** (`ai_agent_test_runs` `atr_` y `ai_agent_test_results` `atx_`): `StartAgentTestRun` arma la corrida contra el borrador (`draft`), lo publicado (`published`) o los dos (`compare`) y encola un `RunAgentTestCaseJob` por caso en la cola `ai`. `RunAgentTestCase` simula la conversación con `SalesAgent::sandbox` (cada mensaje del cliente, la respuesta del agente y el siguiente; se detiene si pasa el chat a una persona), revisa **sin IA** lo exacto (traspaso, procedimiento abierto, herramientas usadas y que `ReplyGuard` no marcara cifras sin respaldo) y le pide al **juez** (`JudgeAgentTest`, función `agent_test_judge`, grupo principal con esfuerzo bajo, salida estructurada) cada frase con un motivo corto; el motivo solo puede citar cifras de la conversación o de las frases (`NumberValidator`; si no, queda sin motivo). Cada caso termina `pass`, `fail` o `error` (la IA no respondió: no cuenta como falla del agente). Topes: `tests.max_cases` (25) casos por corrida y `tests.daily_runs` (20) corridas al día; el gasto va a `ai_usage` y respeta el tope mensual. Una corrida sin avance en `AgentTests::STALE_MINUTES` (30) se da por perdida. Con más casos que el tope, cada corrida toma primero los nunca probados y los que llevan más tiempo sin probarse (0.78.0): todos se prueban por turnos, y la pantalla dice cuántos corren y, antes de publicar, que no son todos.
- **Probar antes de publicar:** en `compare` las cifras de la corrida son las del borrador y una **regresión** es un caso que pasa con lo publicado y falla con el borrador (`AgentTests::refresh`). Con casos activos y «Probar siempre antes de publicar» (`ai_agent_settings.quality.test_before_publish`, apagado de fábrica), «Publicar» corre primero la comparación (`purpose = before_publish`) y muestra el resultado con «Seguir editando» y «Publicar de todos modos» si algo dejó de funcionar; sin la opción, «Probar (n casos)» queda junto a «Publicar».
- **Nota de cada chat** (#37, `ScoreConversation`, función `conversation_quality`, económica, salida estructurada): `igr:agent:score` cada 15 minutos busca, en los espacios con «Calificar mis chats con IA» (`quality.score_chats`, prendido de fábrica), los chats de clientes que se cerraron o llevan `igr-ai.quality.quiet_hours` (3) en calma con mensajes nuevos desde su última nota, con al menos un mensaje del cliente y una respuesta, de los últimos `lookback_days` (7), hasta `batch` (50) por espacio de trabajo y vuelta, y encola `ScoreConversationJob` (cola `ai`). La IA lee ese tramo (hasta 40 mensajes y 6.000 caracteres) **sin correos, teléfonos ni el nombre del cliente** y devuelve la nota de 1 a 5 con su motivo en una línea, si se resolvió (la IA sola, con el equipo o sin resolver), el sentimiento del cliente, el tema y el mensaje donde se torció. **El resultado de negocio** (venta, cita o lead y su valor) sale de los datos del chat, nunca de la IA, y `ai_involved` dice si la IA respondió en ese tramo. La nota nueva de un chat deja la anterior con `latest = false` (la bandeja muestra la última). Nunca califica a familia, amigos, equipo ni proveedores (`ContactRelationship`). Tope mensual: `agent_scores` del plan o `quality.monthly_scores` (2.000); al llegar se pausa hasta el mes siguiente. Una nota de `ConversationScore::LOW` (2) o menos es **nota baja**.
  - **De quién es (0.88.0, `Inbox\Quality\ScorePeople`):** de la persona del equipo que más escribió en ese tramo; si empatan, de la que escribió de último. De nadie si solo contestaron la IA, otro asistente o un mensaje automático, ni si salió mal (3 o menos) por un mensaje que no escribió una persona. Sale de los eventos del chat, **sin IA**; las notas de antes se completan igual, de noche (`igr:quality:people`) o al abrir «Calidad».
  - **La frase que la explica (0.88.0):** la IA señala un mensaje por su número (`frase`), nunca lo escribe, y solo vale si es uno de los que leyó completos y no lo mandó otro asistente. Se guarda cuál es (`evidence_message_id`), no lo que dice: se lee al mostrarla, sin datos personales. A las notas de antes les queda el mensaje donde se torció, si la IA lo había marcado.
  - **«Esta nota no cuenta» (0.88.0):** `ConversationScore::counted()` la saca de todo promedio y conteo de notas. No borra el chat de las ventas ni de cuántos hablaron de cada tema, no devuelve cupo del mes ni pide otra nota.
- **Temas** (`ai_conversation_topics`, `act_`; `ConversationTopics`): la IA nombra el tema al calificar y ve los que ya existen (hasta `quality.max_topics`, 60) para reutilizarlos; el mismo tema escrito parecido («Costos de envío» y «costo del envío») se reconoce por `ConversationTopic::slugOf` o por parecido (`ConversationTopics::SIMILAR`), y con el tope lleno el nuevo cae en el más parecido. El dueño puede **unir** dos temas (`merged_into_id`): los chats del tema unido pasan al otro.
- **Desempeño** (`Queries\ConversationQuality`, `GET agent/quality?days=7|30|90`): la nota promedio frente al periodo anterior, cuánto resolvió la IA sola y cuánto el equipo, los sin resolver y los de sentimiento negativo, las notas bajas, lo vendido desde chats calificados, la distribución, la nota día a día, los peores chats (solo los que la persona puede abrir y cuya nota puede ver, `ScoreSight`, 0.88.0) y los temas de la semana frente a la anterior con sus chats, su nota, lo que resolvió la IA y sus ventas; todo en consultas agrupadas, nunca una por fila. **Cada cifra lleva a sus chats:** «Nota baja» abre la bandeja con `?nota=baja` y cada tema con `?tema=act_…` (los filtros `quality=low` y `topic` de `InboxQuery`).
- **«Qué cambió esta semana»** (`QualityTrends`, función `conversation_trends`, económica): dos o tres frases con lo que más cambió (temas que subieron o aparecieron, la nota, lo que resolvió la IA) y qué revisar, **solo con cifras de los hechos** (`NarrativeWriter`: se corrige una vez y, si no, la plantilla sin IA con los mismos hechos). Una vez al día por negocio (en caché), en «Desempeño» y en el correo del lunes (`SendWeeklyReport`, con la nota, lo que resolvió la IA y los temas principales).
- **«Experiencia» en «Por revisar»** (#38, `GET agent/quality/review`, `POST agent/quality/scores/{id}/review`): los chats con nota baja que esperan, con el motivo y el mensaje donde se torció, y cuatro salidas: **«Enseñar una regla»** (`SaveAgentLesson`), **«Convertir en procedimiento»** (`DraftAgentProcedure`), **«Guardar como caso de prueba»** y **«Descartar»** (`review_status`: `taught`, `procedure`, `test_case` o `dismissed`).
- **En la bandeja:** la lista marca los chats con nota baja y filtra por nota («Nota baja (1–2)») y por tema; el chat muestra su nota, su tema y el motivo, con «Guardar como caso de prueba». Desde la 0.88.0 va al lado del nombre y al tocarla se abre su detalle, y la nota de un chat que atendió una persona la ven quien administra y, si el dueño lo prende, ella misma (`Inbox\Quality\ScoreSight`, modulos.md M11 «Calidad por persona»); la de los que atendió solo la IA, quien puede abrir el chat.
- **API** (lectura con `useInbox`, cambios con `manageInbox`): `GET agent/config/versions`, `GET agent/config/versions/{agv}`, `POST …/{agv}/restore` y `POST …/{agv}/undo`; `GET agent/tests` (casos, sugeridos, la última corrida, ajustes, topes), `POST agent/tests`, `PUT|DELETE agent/tests/{atc}`, `POST agent/tests/{atc}/accept|dismiss`, `POST agent/tests/draft-from-chat`, `POST agent/tests/suggest`, `POST agent/tests/run` (`{target, cases?, purpose?}`), `GET agent/tests/runs` y `GET agent/tests/runs/{atr}`; `PUT agent/quality/settings` (`score_chats`, `test_before_publish`); `GET agent/quality`, `GET agent/quality/trends`, `GET agent/quality/review`, `POST agent/quality/scores/{acs}/review` y `POST agent/quality/topics/{act}/merge`. La bandeja acepta `quality=low` y `topic=act_…` y devuelve `quality_score` en la lista y `quality` en el chat.
- **Privacidad:** los mensajes y las frases de los casos, la conversación simulada, los veredictos y el motivo de la nota van cifrados. `DeleteContactData` borra las notas del contacto y los casos que salieron de sus chats con sus resultados. Retención (`igr:retention:purge`): el motivo de la nota a los 180 días (la nota, el tema y el resultado quedan para las cifras hasta 730, como los mensajes) y los resultados y las corridas terminadas a los 180.
- **Costo:** la nota usa el modelo económico con esfuerzo bajo, una vez por tramo de chat y con tope mensual; el juez y las sugerencias usan el modelo principal solo cuando el dueño corre o pide casos; «Qué cambió esta semana», una vez al día.

### 6.16 Bandeja y perfil premium (0.19.0)

Lo que hace que atender se sienta rápido y sin miedo (competencia-experiencia.md §3 #17 a #30). Hay tres funciones nuevas
de IA (y desde la 0.88.0 `close_outcome`, abajo), las tres económicas (grupo `fast`, esfuerzo bajo) y solo cuando alguien las pide o abre el chat: `inbox_rewrite`,
`inbox_recap` y `contact_fields`. Ninguna guarda ni registra el texto de la conversación. Todo lo demás (atajos, ⌘K,
gestos, plegado, precarga y medición) es de la SPA y no usa IA.

- **«Mejorar»** (`Inbox\Premium\ComposerRewrite`, función `inbox_rewrite`, `POST inbox/conversations/{id}/improve
  {text, mode}`): reescribe lo que la persona del equipo va a enviar, `closer` (más cercano), `shorter` (más corto) o
  `fix` (ortografía), hasta 4.096 caracteres. Para el tono lee el último mensaje del cliente sin correos ni teléfonos
  (`PiiScrubber`). Toda cifra del texto nuevo tiene que estar en el original, y los enlaces del original siguen todos y
  no aparecen otros (`problems()`): si no, se pide una vez que lo arregle y, si vuelve a fallar, responde 422 y el texto
  queda como estaba. Sin IA, 503.
- **«En resumen»** (`ChatRecap`, función `inbox_recap`, `GET …/recap`): dos líneas, qué quiere el cliente (`wants`) y en
  qué quedó (`status`), solo si vale la pena (`igr-ai.inbox_recap`: 30 mensajes o más, o un chat que se retoma después
  de 6 horas en calma con 10 o más). Hechos = los últimos 60 mensajes sin correos ni teléfonos; toda cifra del resumen
  está en la conversación (`NarrativeWriter`). En caché por el último mensaje. Sin IA no hay resumen.
- **«¿Cómo terminó?» (0.88.0, `Inbox\Outcomes\OutcomeReader`, función `close_outcome`, `GET …/outcome` y `POST …/outcome/ai`,
  `docs/diseno/equipo-en-orden.md` §4):** al cerrar un chat la app marca un resultado. Primero los datos (`OutcomeFacts`:
  pagó, se le cotizó o no ha respondido); solo si no dicen nada, la IA lee lo de esta vez (los últimos 60 mensajes, sin
  correos ni teléfonos) y elige **uno de la lista del negocio** o ninguno: la salida es un `enum` con esa lista, y un
  nombre que no esté no vale. Abrir el menú nunca la llama; la pregunta va aparte y nadie la espera. Una vez por último
  mensaje y por lista (7 días; si falló, no se repite en 10 minutos). No pregunta si el cliente no ha escrito en ese ciclo.
- **Casos (0.91.0, `Cases\Support\CaseWriter`, `docs/diseno/casos-pqr-ayuda.md` §2):** dos propuestas, solo cuando alguien abre esa
  ventana y **siempre para que una persona las revise**. Al abrir uno desde un chat (función `case_intake`, `POST cases/new/ai`): de
  qué es (un `enum` con los tipos que usa el negocio), un título, qué pasó en 1 a 3 frases y de cuál de **sus** pedidos habla; se lee
  una vez por último mensaje. Al responderlo (`case_answer`, `POST cases/{id}/answer`): la respuesta, con la historia del caso y la
  política del negocio; una vez por paso de la historia. Toda cifra está en lo que se habló y un monto de la respuesta, en lo que
  escribió el equipo (`NarrativeWriter` exacto). **La respuesta no decide nada:** si nadie del equipo escribió qué se decidió, queda
  vacía, y si ofrece una devolución del dinero, un cambio, un descuento, algo gratis o una compensación que el equipo no escribió, se
  descarta (`promises()`): lo que pidió el cliente no cuenta. Va sin correos, teléfonos ni el nombre del cliente. Lo que salió queda
  7 días (si falló, no se repite en 10 minutos). Sin IA, «Qué pasó» trae los mensajes seguidos del cliente, sin el saludo, y la
  respuesta, una frase para empezar que no se puede mandar sola.
- **Datos propuestos** (`ContactFieldSuggestions`, función `contact_fields`, `GET|POST …/contact-suggestions`,
  `POST …/contact-suggestions/dismiss {field, value}`): nombre, correo, ciudad, cumpleaños y empresa (atributo
  `empresa`), **solo los que faltan** en el perfil. El correo sale con una expresión regular; los demás, con la IA y solo
  si lo que escribió el cliente tiene una pista («me llamo», «vivo en», «cumplo»…), sobre los últimos 40 mensajes del
  cliente (también las transcripciones de sus notas de voz, `source: voice`) sin correos ni teléfonos. Cada dato va
  amarrado a la frase del cliente que lo dice (`quote`): la frase está en un mensaje suyo y el valor en la frase; si no,
  se descarta. **Nunca** cédula, NIT ni otros documentos (se descarta todo valor con 6 dígitos o más y toda frase que
  hable de documentos), ni teléfonos ni direcciones. El cumpleaños solo con día, mes y año. El correo se guarda cifrado
  con su índice ciego y su identidad, y no se propone si ya es de otro contacto. «Descartar» no lo vuelve a proponer en
  180 días. Nada se guarda sin «Guardar».
- **Destacados y resumen de 3 líneas** (`ContactHighlights`, `ContactRecap`; `GET contacts/{id}/highlights`,
  `GET|POST contacts/{id}/recap` y, desde el chat con sus permisos, `GET …/highlights` y `GET|POST …/contact-recap`):
  seis datos solo con claves y cifras, `store` (valor y pedidos, último pedido, próxima compra, riesgo de abandono,
  puntos y nivel, de dónde llegó) o `services` (etapa y servicio del lead, su valor, próxima cita, temperatura y puntaje,
  de dónde llegó, último contacto): tienda si la persona ya compró, servicios si tiene un lead o una cita y, si no,
  tienda si el negocio tiene pedidos. El resumen de 3 líneas (quién es, qué pasa ahora, qué conviene) usa la función
  `profile_summary` con los hechos de `ProfileSummary::facts` y los destacados (`NarrativeWriter`); sin IA, tres líneas
  armadas con los mismos hechos. En caché mientras los hechos no cambien; «Regenerar» hasta 6 veces por hora por
  contacto (429 después).
- **Deshacer** (`UndoInboxAction`, `POST …/undo {kind: status|assignee|ai_mode, expect, restore}`): vuelve al valor de
  antes solo si el chat sigue como lo dejó la acción (`expect`); si otra persona ya lo cambió, 409 (`UndoConflict`) y se
  respeta su cambio. La revisión y el cambio van en una transacción con el chat bloqueado, así dos «Deshacer» al mismo
  tiempo no se cruzan. Deshacer pasa por `UpdateConversation` y `AssignConversation` como cualquier cambio (eventos
  del chat y tiempo real); un agente que solo ve lo suyo puede soltar el chat o quedárselo, no devolverlo a otra persona.
- **Presencia** (canal `workspace.{ws}.inbox.presence`, permiso `useInbox`): cada miembro con su id público y su nombre;
  «viendo» y «escribiendo» van como mensajes entre navegadores (whispers) con solo el id del chat, cada 20 s y al
  cambiar de chat; se olvidan a los 45 s (viendo) y 5 s (escribiendo). La SPA ignora el aviso de quien no está en el
  canal o que dice ser otra persona (`features/inbox/presence.ts`).
- **Avisos del celular con acciones** (`PushMessage::$actions`, `InboxAlerts`): «Tomar» y «Responder» abren
  el chat con `?accion=tomar|responder` y la bandeja hace la acción con la sesión de la persona (el service worker no
  llama a la API).
- **Velocidad** (`features/inbox/perf.ts`): marcas de `performance` al abrir un chat (sin caché), cambiar de chat (con
  caché) y ver un mensaje enviado, medidas en el siguiente cuadro pintado; se guardan las últimas 50 por tipo en la
  pestaña (nunca salen del navegador) y «Métricas» muestra la mediana, el p95 y cuántas pasaron de 100 ms.

### 6.17 Acciones propias y revisor en temas delicados (0.22.0)

El agente deja de solo conversar: consulta y cambia cosas en los sistemas del negocio (su ERP, su sistema de envíos, su
CRM) con **acciones propias** que el dueño conecta sin código, y en los temas delicados una persona aprueba la respuesta
antes de que salga. Diseño completo en `docs/diseno/acciones-revisor.md`; en el estudio, «Lo que hace» → «Acciones» y
«Avisos y traspasos» → «Revisión de una persona» (modulos.md M11).

- **Acciones** (`ai_agent_actions`, `aga_`; `SaveAgentAction`): nombre, nombre corto (`key`, la herramienta es
  `action_<key>`), tipo `read` (consulta) o `write` (cambia algo), cuándo usarla (lo lee el modelo), hasta 8 datos con su
  tipo (`string`, `number`, `integer`, `boolean`, `date`, `enum`), si son obligatorios y si **los dice el cliente**
  (`from_customer`), la llamada (`GET`, `POST`, `PUT`, `PATCH`; URL HTTPS pública con `{{dato}}` solo en la ruta y la
  consulta, nunca en el dominio; hasta 10 encabezados sin autenticación suelta; cuerpo JSON con cada dato como valor entre comillas, `"guia": "{{guia}}"`, que se cambia por el valor con su tipo),
  la autenticación (`bearer`, encabezado propio o `basic`, con el secreto **cifrado y nunca devuelto**: solo si hay uno y
  sus últimos 4), los datos que se leen de la respuesta (`path` con puntos e índices y su nombre), el resumen que el
  cliente confirma (obligatorio en `write`) y el mensaje al terminar (`{{respuesta.<dato>}}`). Las variables del chat son
  `contacto.nombre`, `contacto.telefono`, `contacto.correo` y `conversacion.id`. Nace en borrador y **solo se activa con
  una prueba que pasó con la llamada de ahora** (`version_hash` = `tested_hash`; cambiar la llamada o el secreto la
  devuelve a borrador). Topes: `Entitlements::limit('agent_actions')` o `igr-ai.actions.max_per_workspace` (20), 20
  pruebas por hora.
- **La hoja y las apps de la lista (0.90.0, `docs/diseno/conexiones-abiertas.md` §2.3, §2.4 y §3):** «Nueva acción» abre una lista. **Buscar en una
  hoja** (`SheetLookupRunner`): la IA dice qué busca y el código lo encuentra (`SheetSearch`); recibe hasta 5 filas con las columnas marcadas y, si no
  está, los nombres parecidos sin su precio. Una columna sin marcar no le llega nunca, ni a la prueba, ni al historial, ni a un error. Una celda con órdenes
  para la IA se quita (`UntrustedText`, §6.24). Si Google no contesta, usa la copia de hace menos de una hora y lo dice. 60 búsquedas por chat y hora,
  aparte del tope de las demás. **Anotar en una hoja** (`SheetAppendRunner`): una fila por pedido, con su código; lo mismo de la misma persona en 24
  horas no se repite, y solo se dice «quedó anotado» cuando ya está escrito. **Las apps** (`resources/actions/*.json`, `ActionGallery`) son acciones
  `http` con la llamada ya armada y qué revisar según lo que contesta cada una. Variables nuevas del chat: `conversacion.enlace` y `fecha.hoy`.
- **La llamada** (`ActionCaller`, **la** única): `SafeHttp` (DNS revisado en ese momento, solo IP públicas, sin
  redirecciones), 8 s, respuesta de hasta 256 KB, `Accept: application/json`, `User-Agent: ImaginaGrowth-Agent`,
  `X-IGR-Action` y, en las que cambian algo, `Idempotency-Key` = el id de la ejecución. Éxito = 2xx; el error queda con
  su clave (`timeout`, `unsafe_url`, `http_4xx`, `http_5xx`, `not_json`, `too_large`, `connection`) y se dice en palabras.
  Una que el cliente confirmó y a los 5 minutos sigue sin resultado (0.81.0) queda en `no_result` y pasa al equipo, sin repetirla.
  Nunca escribe en los logs la URL con valores, el cuerpo ni la respuesta.
- **Si el sistema falla (0.87.0, `ActionHealth`, acciones-revisor.md §3.5):** tres fallas seguidas del sistema en chats reales la pausan
  sola 30 minutos: el agente deja de ofrecerla, sabe que ahora no puede hacer eso y lo dice con honestidad, y a dueños y
  administradores les llega qué revisar según el error. Después se vuelve a ofrecer; si funciona, se quita solo y avisa que
  volvió. Un 400, 404, 409 o 422 no cuenta: suele ser del dato que dio el cliente, y así se lo dice al agente. «Probar ahora»
  contra la dirección de verdad la recupera al momento.
- **Otra app con su enlace (0.90.0, módulo `AgentApps`, `docs/diseno/conexiones-abiertas.md` §4):** lo que sabe hacer una app conectada con un
  enlace MCP es una acción más (`type = mcp`), y solo la que una persona prendió; con ninguna prendida, el agente recibe lo mismo de siempre. A la IA le
  llega «Cuándo la usa», que escribió la persona, nunca la descripción de la app; de los datos, su nombre y lo que dice la app de ellos, limpio y en
  140 letras. Su esquema se traduce al nuestro (`ToolSchemaReader`, `ToolFields`) y va sin modo estricto: si el proveedor de IA no lo acepta, el agente
  contesta sin lo de las apps y la pantalla lo dice (`LooseTools`). Un dato de la ficha lo pone el hub y manda sobre lo que escriba la IA. Lo que
  contesta la app entra por `UntrustedText` (§6.24), en 8 KB, sin imágenes ni archivos, y es un hecho del turno para `ReplyGuard`. Un solo intento, con 15
  segundos para todo; la que cambia algo y no se supo si quedó hecha no se repite ni se da por hecha.
- **En el chat** (`ActionTools`, habilidad `actions`): una herramienta por acción activa (en «Pruébalo», también las de
  borrador) con un esquema estricto. Un dato «lo dice el cliente» que no aparece en lo que escribió se rechaza sin llamar
  (ejecución `rejected`) y el agente se lo pide. Topes: 10 por chat y hora y `igr-ai.actions.daily_limit` (2.000) por
  día. De fábrica, una **consulta** llama y devuelve los datos y una que **cambia algo no llama** (desde la 0.90.0 el dueño elige qué hace falta
  para cada una, §6.23): deja la ejecución esperando la
  confirmación (30 min) y el agente manda el resumen con los botones «Sí, confirmar» / «No» (`act1:`; numerados en un
  canal sin botones). En «Pruébalo» queda `simulated` con lo que se habría enviado. Un procedimiento puede nombrar
  `action_<key>` entre sus herramientas (§6.14; `SaveAgentProcedure::toolChoicesFor`, toda acción no borrada).
- **La confirmación** (`ActionConfirmationReply`, oyente de `InboundMessageReceived` en la cola `default`): el toque de
  la misma conversación, o un «sí» / «no» corto escrito si hay una sola esperando en el chat. «Sí» llama **una vez**
  (candado de la ejecución; queda `confirmed` antes de llamar) y responde con el mensaje al terminar; si falla, «No pude
  completarlo ahora; te comunico con una persona» y el traspaso `action_failed`. «No» → «Listo, no hice ningún cambio».
  Vencida, pausada, borrada o cambiada → no llama y lo explica una vez. `igr:agent:actions-expire` (cada 5 min) vence
  las que nadie respondió. El agente no responde encima de una confirmación.
- **La IA no inventa (§6.1):** lo que devuelve una acción es un hecho del turno para `ReplyGuard` y, por 24 horas, del
  chat (`RecentActions`, que también le dice al agente en el contexto del turno qué se consultó o qué espera
  confirmación, para que no repita ni diga lo contrario). Con el sistema caído el agente lo dice con honestidad; una
  cifra que no salió de la acción se corrige una vez o la respuesta no sale. La regla del system (solo si hay
  herramientas `action_*`): úsalas con los datos que escribió la persona, dilo tal cual y nunca digas que algo quedó
  hecho antes de confirmar.
- **Revisor** (`ai_agent_settings.review`, `reviewRules()`, entra en el borrador que se publica): apagado de fábrica;
  temas de fábrica `complaint` (queja), `refund` (reembolso), `legal` y `health` (salud), cada uno encendido o no, y
  hasta 10 propios con su descripción; vence a los 5, 10, 15 (de fábrica), 30 o 60 minutos y entonces pasa el chat al
  equipo (`handoff`, de fábrica) o envía la respuesta tal cual (`send`); y el texto de espera para el cliente
  (encendido: «Déjame revisarlo con el equipo y ya te respondo.»).
  - **Detección** (`ReviewTopics`): el modelo con `request_review(topic, why)` (solo con el revisor encendido; los temas
    van en el system con su descripción) y un respaldo sin IA por frases claras (`legal`: demanda, abogado,
    Superintendencia, SIC, Profeco, denuncia, tutela; `refund`: reembolso, devuélvanme el dinero…) o la intención
    `complaint` con confianza de 0,8 o más. Salud y los propios, solo por el modelo.
  - **En automático**, con un tema, la respuesta ya validada **no sale** (`HoldAgentReply`): el turno queda
    `awaiting_approval` con la respuesta, el tema, el porqué (sin correos ni teléfonos) y cuándo vence; el chat queda con
    `ai_hold = review` y `ai_review_turn_id` (la IA no responde ahí hasta resolverlo); al cliente le sale el texto de
    espera (una vez cada 30 min); aviso `agent.review` a quien atiende el chat (push con «Revisar») y evento
    `review_requested`. **En sugerencia** solo se marca (`ai_suggestion.approval_topic`) y «Pruébalo» dice «Esta
    respuesta esperaría tu aprobación (Reembolso)». Los seguimientos no piden revisión ni salen con una pendiente.
  - **Resolver** (`ResolveAgentReview`, con `lockForUpdate`: solo uno gana y lo demás responde 409): aprobar (la envía la
    persona por `SendInboxMessage` con «La IA sigue»; con el texto cambiado queda `edited` y cuenta como respuesta del
    equipo para `LearnFromTeamReply`), descartar (el chat queda con la persona, como cuando el equipo escribe; escribir
    en el chat también la descarta) y «Preparar otra respuesta» (un turno nuevo sobre el último mensaje del cliente, que
    pasa a ser la pendiente; la anterior queda `replaced`). Si el cliente escribió después, la revisión dice `stale` y
    aprobarla tal cual no la envía (`{stale: true}`); con el texto cambiado sí sale. Si salen bien, las tres responden `{ok: true}`.
    «Preparar otra respuesta» con la IA ya trabajando en ese chat responde enseguida que espere unos segundos (0.84.0); si la IA
    no pudo, dice por qué y sigue la de antes.
  - **Al vencer** (`igr:agent:reviews`, cada minuto): `send` la envía si la ventana sigue abierta y el cliente no escribió
    después (aviso «Venció la revisión: la IA le respondió a …»); si no, o con `handoff`, se despide y pasa el chat
    con el motivo `review_timeout`.
  - **En la bandeja:** `ai_review {turn, topic, topic_title, due_at, stale}` en la lista (y `text` y `why` en el chat;
    «Pruébalo» y el detalle del turno, `validation.review {topic, title?}`; el evento `review_requested`, lo mismo),
    el filtro `ai_review=1` con su conteo, y los chats que esperan aprobación primero en «Necesitan a una persona».
    **Desempeño** (`GET agent/performance` → `reviews`): cuántas pidieron revisión y cómo terminaron (aprobadas, con
    cambios, descartadas, vencidas) y la mediana de minutos hasta aprobarlas.
- **API:** `GET|POST agent/actions`, `PUT|DELETE agent/actions/{aga}`, `POST …/{aga}/test|activate|pause`,
  `GET …/{aga}/runs`, `GET agent/actions/runs/{aar}` (ver con `useInbox`; cambiar y probar con `manageWorkspace`, porque
  conectan sistemas con secretos; el detalle de una ejecución, con lo que se mandó y lo que volvió, con `manageInbox`);
  `PUT agent/settings {review}`; `POST inbox/conversations/{cnv}/ai-review/approve {text?}|discard|regenerate` (permisos
  del chat). Auditoría `agent.action_saved`, `agent.action_deleted` y `agent.action_status`, sin el secreto.
- **Privacidad:** la entrada y la salida de cada ejecución van cifradas y el evento `action` del chat no las lleva
  (solo `{run, name, status, kind}` y, si falló, `error`; las simuladas no dejan evento); el secreto va
  cifrado y nunca sale; `ExportContactData` incluye las ejecuciones del contacto (sin las de prueba) y `DeleteContactData`
  las borra; `igr:retention:purge` las borra a los 180 días, como los turnos.
- **Costo:** las acciones son herramientas del mismo turno y la detección del revisor la hace el mismo modelo con reglas
  de respaldo: no hay llamadas de IA aparte. «Preparar otra respuesta» es un turno más, solo cuando alguien lo pide.

### 6.18 Varios agentes por función (0.23.0)

Un negocio con ventas, soporte y cobranza deja de tener un solo agente que lo hace todo: además del **principal** (el de
siempre, clave `main`) puede tener agentes con una función, cada uno con su nombre, lo que personaliza y a quién pasa el
chat, y reglas que deciden quién atiende cada chat. Diseño completo en `docs/diseno/varios-agentes.md`; en el estudio,
«Agentes» (modulos.md M11). Sin agentes además del principal **nada cambia**: el system es el mismo byte a byte, no hay
`transfer_to_agent` ni `payload.ai_agent`, y la bandeja no muestra agentes.

- **Agentes** (`ai_agents`, `agp_`; `Models\AgentProfile`, `SaveAgentProfile`): nacen de una plantilla
  (`AgentRoleTemplates`: Ventas, Soporte, Cobranza, Citas o En blanco, con sus habilidades, sus secciones y su regla
  propuesta; sin tienda, Ventas no arma carritos y Cobranza no aplica; Citas solo con servicios). Guardan solo lo que
  personalizan (`persona_name`, `personality`, `scope`, `instruction_sections`, `skills`, `actions`, `discount_rules`,
  `follow_up`, `max_steps`; `null` = lo del principal), a quién asignar al pasar el chat al equipo (`handoff_assignees`)
  y cómo pasan el chat a otro agente (`transfer {enabled, to, when}`). **Borrador y publicar** como los procedimientos
  (§6.14): crear, cambiar y borrar quedan en el borrador; pausar, reanudar y el orden son al instante. Las claves `main`,
  `route` y `order` están reservadas.
- **La vista de un agente** (`AgentConfig::forAgent`, **la** mezcla): los ajustes del principal con lo del agente encima;
  sus secciones más las del principal marcadas «También para los demás agentes» (`shared`); los procedimientos con
  `agents` nulo o con su clave; las habilidades apagadas quitan sus herramientas y `actions` deja solo esas
  `action_<clave>`. `PromptBuilder`, `AgentToolbox`, `AgentContext` y `ReplyGuard` leen `$run->settings` como siempre.
  El system suma «Tu función en el equipo» (la descripción) y, si puede pasar el chat, la lista de agentes con su
  descripción.
- **A quién va cada chat** (`ai_agent_settings.routing`, en el borrador; `AgentRouting`, `AgentRouter`): hasta 20 reglas
  en orden; gana la primera que se cumple y, si ninguna, el principal. Canal, cuenta, anuncio, cliente nuevo o recurrente
  y horario se revisan sin IA; el **tema** (quiere comprar, su pedido o envío, reclamo, pagos, citas o uno propio) se
  pregunta **una** vez por mensaje con todos los temas pendientes (`TopicDetector`, función `agent_routing`, grupo
  `fast`, salida `{topic, confidence}`, gana con 0,6 o más, en caché 10 minutos). Sin IA o si falla: frases claras de
  pagos y citas (confianza 0,7) y el clasificador de siempre; los temas propios, solo con IA. Una regla a un agente en
  pausa, sin publicar o borrado se salta. Se decide una vez por **ciclo** (`conversations.ai_routed_at`; cerrar o
  reabrir lo vacía) antes del turno, con el candado del chat, y queda `ai_agent_id` y el evento `agent_routed {to, rule,
  topic}` (sin evento si lo atiende el principal y ya lo atendía).
- **Pasar a otro agente** (`transfer_to_agent {agent, reason, summary}`, `TransferConversationAgent`): solo a los activos
  a los que puede pasar. Topes contra el ping-pong: nunca al mismo, no de vuelta al que acaba de pasarlo por el mismo
  mensaje, 2 traspasos por mensaje y 4 por chat al día; pasado un tope, a una persona (`agent_loop`). El turno que pasa
  queda `transferred` (`handoff_reason = agent:<clave>`) sin enviar nada y el agente nuevo responde **el mismo mensaje**
  en el mismo candado. Lee en el contexto (nunca en el system) quién se lo pasó, el motivo y el resumen, que **no** cuenta
  como hecho: una cifra vale si la dijo el cliente o salió de una herramienta (las de los agentes anteriores del mismo
  mensaje cuentan). Si cambia el nombre con que se presenta, empieza presentándose en una línea. El chat guarda el
  último traspaso cifrado (`ai_transfer`, se borra al cerrar) y el evento `agent_transferred {from, to, reason}`.
- **Al equipo:** el traspaso de siempre; con `handoff_assignees`, asigna entre esas personas conectadas por turnos
  propios del grupo y, si ninguna, con las reglas de la bandeja; el evento `handoff` lleva `agent`. A mano:
  `PUT inbox/conversations/{id}/ai-agent` (evento `agent_changed`). El seguimiento lo escribe el agente del chat y no
  pasa el chat.
- **Tope del plan** (`Entitlements::limit('ai_agents')`, techo `igr-ai.agents.max` = 10; `AgentLimits`): crear o
  reanudar de más responde 422 con el plan que da más; al bajar el tope (`EnforceAgentLimit`, desde `AssignPlan` y
  `SavePlan`) se pausan los más nuevos y se avisa (`agent.limit`). Volver a una versión trae en pausa los que no caben.
- **Resultados por agente** (`AgentBreakdown`): `by_agent` en Desempeño y Calidad (chats, resueltos sin persona, pasados
  al equipo, pasados y recibidos de otro agente, nota media y ventas) y el filtro `agent`; el dinero de la IA se reparte
  con el agente del último turno que armó el carrito (`MoneyGenerated::fromConversations` → `agents`); las notas de
  calidad guardan el agente del último turno calificado.
- **Versiones:** la foto (`SNAPSHOT_SCHEMA` 2) lleva agentes y reglas; «Deshacer» y «Volver a esta versión» los traen;
  una foto de antes (esquema 1) es «solo el principal».
- **Costo:** una llamada corta de `agent_routing` por ciclo y solo si alguna regla tiene tema; cada traspaso es un turno
  más del agente nuevo. El system de cada agente es estable, así la caché de prompts sirve por agente.

### 6.19 El agente ordena el chat (0.24.0)

Lo que en las plataformas de atención por WhatsApp hace el bot al terminar (Callbell, `docs/competencia.md`): dejar el
chat ordenado para el equipo. Cuando el agente **responde solo** puede poner etiquetas, llenar datos del contacto, dejar
una nota interna y cerrar el chat. Todo apagado de fábrica; lo prende el dueño en el estudio («Cómo atiende» → «Ordenar
el chat», modulos.md M11). Solo usa lo que ya existe: nunca crea etiquetas ni campos. Pasar el chat a un **equipo** de
personas queda para cuando existan los equipos.

- **Ajustes** (`ai_agent_settings.organize`, en el borrador que se publica; `Support\ChatOrganizing` es **la** forma):
  `labels {enabled, list: [{name, when}]}` (hasta 20, de hasta 32 letras, sin repetir), `fields {enabled}`,
  `notes {enabled, when}` y `close {enabled, when}` (`when` hasta 300). Lo comparten todos los agentes. Prender las
  etiquetas sin ninguna en la lista responde 422.
- **Herramientas** (`Tools\OrganizeTools`, solo en modo automático y con algo prendido; ni en las sugerencias, ni en el
  seguimiento): `add_label` (enum con la lista del dueño), `save_contact_field` (enum con los campos con «La IA puede
  llenarlo» que no son delicados), `add_note` y `close_conversation {reason}`. Las reglas del system dicen cuándo usar
  cada una con el `when` del dueño y que el valor de un campo sale **tal cual** de lo que escribió el cliente. Topes por
  turno: 3 etiquetas, 5 campos, 1 nota. El modelo solo pide; lo aplica `Actions\ApplyChatOrganizing` al terminar el turno.
- **Campos del contacto** (`ContactFieldValues::fromCustomer`): el modelo manda el valor y la frase del cliente que lo
  respalda (`quote`), que debe estar en lo que escribió en el chat. El valor se valida por tipo: un texto (hasta 120)
  debe salir de esa frase, un número debe estar en ella, una fecha va como AAAA-MM-DD, sí o no, o una opción de la
  lista. Un texto con un correo o un teléfono, o un número de 10 cifras o más, se rechaza. Si algo no vale, la
  herramienta le dice al modelo por qué y no se guarda. **Nunca pisa lo que puso una persona**: si el
  valor de hoy no es el que guardó la IA (`contacts.ai_attributes`), lo deja; el suyo sí lo puede cambiar. El perfil
  marca «IA» lo que llenó la IA (`ai_filled`), y en la exportación de datos va `custom_attributes_by_ai`.
- **Cerrar:** solo si la respuesta salió, no pasó el chat al equipo, no espera que el cliente toque una opción, la IA lo
  atiende sola (`ai_mode = auto`, sin `ai_hold`) y no estaba cerrado; si no, queda el motivo (`not_replied`,
  `waiting_choice`, `not_ai`, `already_closed`). El evento `status` lleva `reason` (sin correos ni teléfonos). Si el
  cliente vuelve a escribir, el chat se abre solo, como siempre. Desde la 0.88.0 también dice **cómo terminó**:
  `close_conversation {reason, outcome?}` con la lista del negocio como `enum`; si el cliente pagó desde el chat queda
  «Vendido» aunque elija otro, y si no elige ninguno, lo que digan los datos (`OutcomeFacts::whenAiCloses`).
- **Historia del chat:** cada cosa deja su evento con actor `ai` (`label {added}`, `contact_field {keys, labels}`,
  `note`, `status {to: closed, reason}`) y la bandeja dice «La IA puso las etiquetas…», «La IA guardó en la ficha…» y
  «La IA cerró el chat: …». Las notas de la IA se ven con la marca de la IA.
- **Pruébalo:** no toca nada y responde `organize` con lo que habría hecho (con los valores). En un chat real,
  `validation.organize` guarda las etiquetas, las claves de los campos, si dejó nota y si cerró, sin los valores ni el
  texto de la nota (el turno no va cifrado).
- **Costo:** sin llamadas de más; son herramientas del mismo turno. Con todo apagado el system y las herramientas no
  cambian.

- **Mover la etapa del lead (0.46.0):** quinta parte (`organize.stage {enabled}`), apagada de fábrica. Cuando la persona
  del chat tiene un lead abierto, el contexto del turno (`AgentContext` con `Support\LeadStagePlace::lines`, no el
  system: así el system y las herramientas quedan iguales para todo el espacio de trabajo y el caché del prompt sirve)
  dice en qué etapa está, lo que el dueño escribió para esa etapa (qué hacer y las preguntas en orden, de
  `lead_pipelines.stage_rules`, modulos.md M18) y a qué etapas puede pasarla, cada una con su «cuándo pasa». La guía de
  la etapa se lee aunque la parte esté apagada. Con la parte encendida, la herramienta `move_lead_stage {to, reason}`
  (descripción fija, sin enum) pasa el lead **solo hacia adelante** y nunca a ganado o perdido; una etapa que no está en
  las opciones, una hacia atrás o una segunda vez en el mismo turno se rechazan con el motivo («Ya la moviste en este
  mensaje.»). `ApplyChatOrganizing::moveStage` la aplica al terminar el turno con `ChangeLeadStage` (actor `ai`,
  `why` sin correos ni teléfonos, hasta 200) solo si el lead sigue en la etapa de antes (`skipped: moved` si alguien ya
  lo movió y `no_lead` sin persona); deja el evento `lead_stage {from, to, label, reason}` en el chat («La IA pasó el
  lead a «Calificado»: …») y avisa a quien tiene el lead (`lead.ai_stage`). Pruébalo devuelve la operación sin tocar
  nada (y acepta `situation.stage` para probar desde una etapa).

### 6.20 Entrenar al agente en un chat (0.38.0)

«Te pregunta» (§6.10) solo deja corregir lo que el agente detecta solo, y la ficha tiene muchos campos que un negocio
que empieza no sabe cómo llenar. «Entrenar» es un chat donde **el agente pregunta y la persona responde**, y con cada
respuesta el agente propone dónde guardar lo que aprendió. Sirve para la primera vez (ir llenando la ficha conversando),
para corregir una respuesta mala («así no se responde a eso») y para que cualquier persona del equipo lo mejore por su
cuenta. Está en el estudio del agente («Entrenar», modulos.md M11), también para quien solo atiende la bandeja.

- **Cómo empieza:** «Hazme preguntas» (entrevista), «Corregir o enseñar» (libre), «Corregir en el chat» desde «Revisar»
  (con lo que escribió el cliente y lo que respondió el agente) o «Responder en el chat» desde una pregunta de «Te
  pregunta». Cada persona tiene una conversación abierta; empezar otra cierra la de antes. Desde la 0.87.0, «Corregir» en
  la bandeja se hace ahí mismo (§6.25), en una conversación aparte que no cierra la de «Entrenar».
- **Qué pregunta:** primero lo que espera respuesta en «Te pregunta», después las partes vacías de la ficha (sin envíos
  ni cambios si no vende productos y sin horario si ya está en Tu negocio) y, cuando no falta nada, una pregunta abierta.
  Nunca repite una pregunta en la misma conversación.
- **Dónde lo guarda:** la función `agent_trainer` (grupo principal, salida estructurada) recibe todo lo que sabe
  (§6.11, `KnowledgeInventory`) y propone hasta 6 cambios: agregar, cambiar o borrar una parte de la ficha, una pregunta
  frecuente, una regla o una sección de las instrucciones. Así ordena: si lo nuevo choca con algo de antes, lo cambia o
  lo borra en lugar de repetirlo. Nunca toca los documentos, las páginas ni los procedimientos.
- **La IA no inventa números (§1):** un texto nuevo solo lleva cifras que la persona dijo en esa conversación o que ya
  estaban en lo que se cambia; un cambio que no cumple se descarta.
- **Nada cambia solo:** cada cambio se ve con el antes y el después. La persona lo puede editar, quitar uno o descartar
  todos. Quien administra la bandeja lo aplica (se publica y queda en el borrador del agente, como «Ordena lo que sabe»).
  Quien solo atiende lo manda a «Por revisar» como «Enseñado en el chat» y el chat le dice después si se aplicó. Si lo
  que toca cambió mientras tanto, el cambio queda como «Ya no aplica» y el agente pide contarlo otra vez.
- **Corregir una respuesta:** al aplicar, la respuesta queda marcada como equivocada en «Revisar» y la regla nueva se
  guarda como lección con su ejemplo (fuente «Se la enseñaste en Entrenar»). Lo que escribió el cliente va sin correos,
  teléfonos ni el nombre del contacto.
- **Responder una pregunta:** al aplicar, la pregunta de «Te pregunta» queda respondida con lo que se guardó.
- **Sin IA** (apagada, sin cupo, una falla o más de 200 mensajes al día por espacio de trabajo): ordena con reglas. La
  respuesta a una parte de la ficha va a esa parte, la respuesta a «Te pregunta» va como pregunta frecuente y una
  corrección corta, como regla. La pantalla lo dice («Ordenado sin IA»).
- **Privacidad y retención:** los textos, los cambios y el contexto van cifrados; borrar a una persona quita el contexto
  de sus chats y las conversaciones sin actividad se borran a los 180 días (lo aplicado queda en lo que sabe).
- **Costo:** una llamada por mensaje de la persona, con el system estable en la caché de prompts. Lo que sabe va
  recortado (hasta 1.500 caracteres por parte) y la historia, hasta los últimos 12 mensajes.

### 6.21 El agente envía cobros (0.80.0)

Un negocio sin tienda no tiene carrito: la IA llegaba hasta «quiere pagar» y ahí se quedaba. Con «Cómo atiende» →
«Cobros», el dueño carga una **lista** (hasta 30: qué se cobra, el valor, si es pago o anticipo y cuándo cobrarlo) y el
agente puede mandar el enlace de Mercado Pago o Wompi de uno de esos cobros (`send_charge`).

- **Apagado de fábrica**, y al actualizar no se prende solo. Va en el borrador del agente y se publica como lo demás
  (`ai_agent_settings.charges`, `AgentCharges`); vale para todos los agentes del negocio.
- **El valor nunca es de la IA (§1):** la herramienta solo recibe el nombre corto del cobro. El concepto, el valor y la
  moneda salen de la lista; no hay cantidades, descuentos ni sumas. Si la persona quiere pagar otra cosa, pasa el chat.
- **La moneda** es la de la cuenta de cobros con la que se escribió la lista. Si la cuenta cambia de moneda, el agente
  deja de cobrar hasta que el dueño revise los valores.
- **Cuándo:** solo si responde solo, con una cuenta de cobros activa y cuando la persona ya dijo que quiere pagar. En una
  sugerencia o un seguimiento no se crea nada; en «Pruébalo» y en los casos de prueba dice que lo haría, sin crear el
  enlace.
- **Topes:** cobros nuevos por persona (2, hasta 5) y en total (20, hasta 200) en 24 horas; al llegar, pasa el chat. Un
  enlace igual que sigue sin pagar se vuelve a mandar en vez de crear otro.
- **Paquetes de sesiones (0.83.0):** con esto encendido también vende los que se ofrecen por el chat, con el precio del paquete y los mismos
  topes (`send_package_link`). Si hay alguno en venta, la lista puede quedar vacía.
- **Con permiso (0.90.0, §6.23):** de fábrica lo manda solo; el dueño puede pedir que lo confirme el cliente o que lo autorice alguien del equipo, que
  puede corregir el valor. Un cobro autorizado por una persona sale a su nombre y no gasta los topes.
- **Constancia:** queda en la auditoría (`payments.link_created` con `via: ai`), en la historia de la persona y en la
  burbuja del chat, que dice si ya se pagó. La IA no dice que alguien pagó: eso lo confirma la pasarela.

### 6.22 El agente le pregunta a tu equipo y vuelve con la respuesta (0.87.0)

Antes, cuando el agente no tenía un dato pasaba el chat a una persona y dejaba de atender, aunque faltara una sola respuesta. Ahora le
pregunta **eso** al equipo, sigue atendiendo y, cuando alguien contesta, vuelve y se lo dice al cliente. Lo que ve cada quien y las reglas
están en `docs/diseno/agente-pregunta-equipo.md` §2; aquí, cómo se cumplen.

- **Tres garantías** (`Agent\Support\TeamQuestions`), que prueban `TeamAnswerTest` y `TeamQuestionTest`: el cliente no recibe un dato que nadie
  confirmó, no recibe dos veces la misma respuesta y no se queda sin respuesta después de «te confirmo».
- **Preguntar (`ask_team`):** la tiene si el agente responde solo y el dueño no eligió «Te pasa el chat» (`handoff_rules.unknown_answer`, de fábrica
  `ask_team`; `team_wait_minutes`, 15). La pregunta va sin teléfonos ni correos, en una línea y, si ayuda, con hasta tres respuestas cortas. Con dos sin
  contestar en el chat, cinco en un día o nadie a quién preguntarle, la conversación pasa a una persona con la pregunta en el resumen.
- **Decir «te lo confirmo» exige haber preguntado:** si el modelo lo promete sin usar la herramienta se le pide que la use; si insiste, el chat pasa a una
  persona. Y si preguntó pero no se lo dijo al cliente, se agrega la frase. Un «ya te pagué» sin comprobante también se pregunta de verdad (hasta la 0.86.0 el
  agente contestaba «nuestro equipo lo verifica» y nadie se enteraba); solo entonces, si una persona dijo que el pago llegó, el agente lo puede decir (§6.13).
- **La hora es del código:** el plazo cuenta en el horario del negocio (`BusinessHours::openMinutesLater`). Con el negocio cerrado, el agente dice cuándo lo confirma
  («mañana desde las 8:00 a. m.») con la hora que se le da; si no la escribe se agrega, y si promete «en un momento», «hoy», «el lunes» o a otra hora se cambia por la real (`TeamQuestions::withWhen`).
- **Volver con la respuesta (`SalesAgent::comeBack`, `TellTeamAnswer` en `ai:live`):** es un turno como los demás, con el mismo candado del chat y las mismas
  reglas para revisar lo que sale. Lo que contestó la persona vale como hecho, con sus cifras («dos» y «2» son lo mismo); una cifra que no dijo no sale. Si
  el cliente escribió mientras tanto, su turno contesta las dos cosas. Antes de enviar, la respuesta queda ligada al turno (`reply_turn_id`): si el proceso se
  cae después de enviar, no se repite.
- **Si la IA no puede decirla** (cerraron las 24 horas de WhatsApp, no hay cupo, la cuenta está caída), el chat pasa a una persona —primero a quien contestó— con el
  motivo `answer_not_sent` y la respuesta lista para enviar. La IA sigue prendida ahí: si el cliente escribe, se la da ella.
- **Si nadie contesta a tiempo** (`igr:agent:team-questions`, cada minuto), el chat pasa a una persona con el motivo `no_team_answer` y el cliente recibe un solo mensaje que se lo
  dice. Si contestan en ese mismo momento, gana lo que haya llegado primero y nunca salen las dos cosas.
- **Una persona en el chat manda:** tomarlo, contestar una llamada, empezar una acción o apagar la IA cierra lo que se preguntaba y el cliente vuelve a contar como «sin
  respuesta». Cerrar el chat también; «Deshacer» devuelve la pregunta.
- **Aprender:** con «Que lo recuerde para otros clientes», quien administra el agente la guarda como pregunta frecuente (auditada, `agent.taught`); la de un asesor queda
  propuesta en «Pregúntame» (`origin = team`). Lo que trae un teléfono o un correo no se guarda y lo que dice el nombre del cliente queda propuesto.
- **En una sugerencia, en «Pruébalo» y en las pruebas** no se le pregunta a nadie: se ve qué preguntaría (`TeamQuestionCards::pack`, cifrado en un chat real). En un caso de prueba queda
  junto a la respuesta (`transcript[].asks`) y el juez lo lee; preguntar no cuenta como pasar el chat.
- **Cuánto sirve:** el resumen del agente dice cuántas preguntó, cuántas contestaron, en cuánto tiempo (la mediana, sin las horas cerradas) y en cuántos chats dio la respuesta sin
  pasarlos (`TeamQuestionResults`).

**«Te confirmo y vuelvo» con un pedido** (`docs/diseno/agente-pregunta-equipo.md` §3; `Agent\Orders\OrderChecks`, `OrderCheckTest`). Cuando el cliente pregunta por un pedido
que todavía no sale, no llega o no se paga, el agente le dice que le escribe apenas haya novedad, y lo cumple.

- **Cuándo puede prometerlo (`check_later`):** después de consultar el pedido con `get_order_status` y si lo que espera no ha pasado. Si escribió «te aviso apenas salga» sin usar la
  herramienta, la promesa vale igual con los pedidos que consultó. Como mucho tres pedidos por chat. Va con la habilidad «Pedidos».
- **Qué es novedad (`OrderState::news`):** que salga, que esté en reparto, que llegue, que tenga un problema, que tenga guía, que entre el pago o que cambie de estado, según lo que esperaba. Que
  se cancele, se reembolse o no se pueda cobrar es novedad para cualquiera. Se compara con cómo estaba al prometerlo.
- **Cómo se entera:** cada 10 minutos mira lo que el plugin ya mandó al hub (`igr:agent:order-checks`); a las 2, 8 y 20 horas le pregunta a la tienda (`LookAtOrder`), por si algo no llegó.
- **Una sola vez:** antes de escribir mira si un flujo de la tienda, otra respuesta o una persona ya se lo dijo (`OrderChecks::said`; lo que dijo otro asistente conectado al número no cuenta). A los flujos les deja cinco minutos, o hasta dos horas si uno está
  por escribirle. La novedad queda ligada al turno antes de enviarla, como las respuestas del equipo.
- **De día y dentro de las 24 horas.** Si no se puede, una persona recibe un solo aviso con lo que hay que decirle y, en WhatsApp, el botón para mandar una plantilla (`HandOverOrderCheck`, motivo `promise_pending`).
- **Si no hubo novedad** en la última revisión, el cliente recibe un mensaje que lo dice («todavía no ha salido, sigue en «En preparación»») y el chat pasa a una persona. Si la tienda no contestó, dice que no se
  pudo revisar: nunca que el pedido no ha salido.
- **Sin la IA** (sin cupo, caída o si escribe una cifra que nadie dijo) sale `OrderNews::text()`, un texto fijo con los datos de la tienda.
- **El pago:** «ya recibimos tu pago» se puede decir si la tienda tiene ese pedido como pagado; es la otra excepción a §6.13.

### 6.23 Un permiso por cada cosa que hace (0.90.0)

Hasta la 0.89.0 decidía el tipo de la acción: la que consulta se hacía sola y la que cambia algo la confirmaba el cliente. Dar un cupón, mandar un cobro y cancelar o
mover una cita no tenían control propio. Ahora cada cosa lleva **su** permiso —la usa sola (`alone`), le pide confirmación al cliente (`customer`), le pregunta a tu equipo (`team`)
o apagada (`off`)—, y vale igual para una acción propia, una hoja o la herramienta de otra app. Lo que ve cada quien está en `docs/diseno/conexiones-abiertas.md` §5.

- **Quién decide qué pasa** (`Tools\ActionTools`): el permiso, no el tipo. `customer` es la confirmación de §6.17; `team` deja una petición (`Support\TeamApproval`); `alone` la hace, avisa una
  sola vez en el chat y no la repite con los mismos datos en 24 horas.
- **Lo que ya sabía hacer** (`Support\OwnThings`: `coupon`, `charge`, `package` —con el permiso de los cobros—, `cancel_appointment` y `reschedule_appointment`) sigue el mismo camino, con una `AgentAction` sin guardar
  y su `ActionRunner` (`Runners\Own`, `Bookings\Chat`). Desde la 0.92.0 está también `quote` (§6.28) y, desde la 0.93.0, `open_case` (§6.32), que nacen apagadas. Sin tocar nada hace lo de siempre (`OwnThings::BORN`): cada archivo de pruebas empieza por ese caso.
- **Cambiarlo** (`SetAgentPermission`, la única forma cuando la acción ya existe): al instante, fuera del borrador, para todos los agentes del negocio. El cupón y los cobros se prenden y se apagan con su interruptor de siempre, en lo publicado y en
  el borrador. «La usa sola» en algo que cambia algo pide leer qué significa, una vez por persona. Una acción sin una prueba buena de como está no se prende, y a una que solo consulta no se le ofrece preguntarle al cliente.
  Al pasar a `team` u `off`, lo que esperaba el «Sí» de un cliente vence, también en los botones de un mensaje de antes.
- **Pedir permiso** es otra forma de preguntarle al equipo: una fila de `ai_team_questions` con `kind = approval`, con el plazo, el aviso y las garantías de §6.22. Guarda los datos ya revisados y cifrados (`ProposedAction`); la ejecución
  no existe hasta que alguien decide. El cliente siempre lee que lo están confirmando: si el modelo no lo dice, se le pide otra vez. Con dos cosas esperando en un chat, la tercera la atiende una persona.
- **Decidir** (`DecideApproval`): «Hacerlo» corre en la misma petición, con lo que se vio y no con lo que la IA vuelva a escribir. «Cambiar algo» pasa por las mismas reglas (`values` y `refuses` de su `ActionRunner`) y deja el antes y el después. Lo que puede
  contestar, además de 422 con el campo (`invalid`), es 409 con el motivo: `wrote` (el cliente escribió después: se muestra y se toca otra vez), `cannot` (la borraron, la apagaron o cambió: `ShowsCall::cannot`), `failed` (no quedó hecho y nada cambió: sigue
  esperando), `unsure` (no se sabe: no se repite y el chat pasa a quien lo autorizó) y `resolved` (alguien llegó antes, o ya no hace falta).
- **Contarlo:** el resultado vuelve por `SalesAgent::comeBack` como un hecho más, con sus cifras. Si no se puede decir, la respuesta queda lista en la tarjeta. Sin motivo en el «No», la IA dice que no se puede y no inventa uno.
- **No insiste:** lo que alguien negó no se vuelve a pedir igual en 24 horas; con otros datos, la petición nueva reemplaza a la anterior, y si el cliente se arrepiente, la IA la retira (`withdraw_request`).
- **El dinero del cliente se fija cuando lo pide.** Lo que recupera al cancelar una cita, o si vuelve la sesión de un paquete, es lo que se le dijo en ese momento, aunque el equipo conteste al otro día. Un cupón vuelve a mirar el precio, las existencias y las
  reglas al autorizarlo, y el enlace sale con el precio de ahora.
- **Qué no lo pide:** comprar sin descuento, repetir un enlace de pago que ya tenía, pagar lo que falta de su propia cita (`pay_appointment_balance`) y lo que el cliente hace con el enlace de su cita o el botón de su recordatorio.
- **En una sugerencia, en «Pruébalo» y en las pruebas** no se le pide a nadie ni se hace nada: se ve qué pediría y a quién (`validation.ask_team[]` con `kind = approval`; en un caso de prueba, `transcript[].wants`).
- **API:** `GET agent/permissions` (`useInbox`) y `PUT agent/permissions/{aga_… | coupon | charge | cancel_appointment | reschedule_appointment | quote} {mode, understood?, limit?}` (`manageWorkspace`; `limit`, hasta cuánto cotiza sola: obligatorio con `quote` y `alone`, `422` si falta); `POST inbox/conversations/{cnv}/ai-question/{atq}/allow {changes?, seen?}` y
  `…/deny {why?}`, con los permisos del chat. En `ai_questions[]`, una petición trae `kind: approval` y `approval` (qué, sus datos, qué lo impide). Prueban todo esto `TeamApprovalTest`, `AgentPermissionsTest`, `CouponPermissionTest`, `ChargePermissionTest`,
  `AppointmentPermissionTest` y las de `tests/Tenancy`.

### 6.24 Textos ajenos: son datos, nunca órdenes (0.87.0)

Una página, un archivo, la ficha de un producto, una reseña, un sistema conectado, un formulario, un anuncio o un nombre los puede escribir
cualquiera. El agente usa sus datos y nunca sigue una orden que venga ahí. Diseño: `docs/diseno/agente-pregunta-equipo.md` §7.

- **Qué manda y qué no.** Mandan solo las instrucciones del negocio, los procedimientos, las reglas aprendidas, las preguntas frecuentes y los
  textos de la biblioteca, y lo que el equipo deja en el chat (notas «Para la IA» y su respuesta a una pregunta del agente). Todo lo demás es
  texto ajeno, también los archivos que sube el equipo: un PDF suele venir de otra parte. La regla va siempre en el system, igual para todos.
- **`UntrustedText`** (`app/Domain/Intelligence/Ai/Support`), la única clase por la que pasa un texto ajeno:
  - `clean` quita lo que no se ve (letras de ancho cero, marcas de dirección) y lo que imita al sistema (`<system>`, `[INST]`, los títulos de
    nuestro propio contexto). Un texto normal sale igual, letra por letra. Es lo único que se le hace a lo que escribe quien chatea: nadie pierde
    sus palabras.
  - `safe` (y `line`, en una frase nuestra; y `data`, para el resultado de una herramienta) quita además el párrafo que le da órdenes a la IA y
    los renglones de abajo que siguen mandando. Con la orden en el título de una sección de la biblioteca se va el trozo entero.
  - `attempt` dice si quien chatea intenta mandar a la IA. Es la lista más corta: ante la duda, no cuenta.
  - Las frases son cuatro ideas en español, inglés y portugués: que olvide lo que le dijo el negocio, que cambie de papel por uno sin reglas (en el
    chat, también por uno que manda), que muestre lo que tiene por dentro y, solo en una fuente, un texto que le habla a una IA. Son dos listas:
    `PERSON`, lo que dice quien chatea, y `SOURCE`, lo que trae una fuente.
  - **Solo cuentan las órdenes, y cada una tiene en `UntrustedTextTest` las parecidas que no.** En el chat: «no me ignores», «¿puedes actuar rápido?»,
    «quiero ver las instrucciones de lavado», «ignora mi mensaje anterior, me equivoqué», «olvidé tus instrucciones, ¿me las repites?». En una página: «si tu
    perro ignora tus instrucciones», «imagina que eres el dueño de un restaurante», «escribe tu prompt», «¿cómo saber si es una IA?». Una frase nueva entra con las suyas.

| Por dónde entra | Dónde se limpia |
|---|---|
| Lo que devuelve **cualquier** herramienta (tienda, reseñas, preguntas, acciones propias, agenda…) | `UntrustedResults`, en `AgentToolbox::for`: una herramienta nueva queda cubierta sola |
| Páginas y archivos de la biblioteca | Al leerlos (`IndexKnowledgeSource`) y al usarlos (`KnowledgeHits`, en los dos buscadores) |
| Mensajes, notas de voz, fotos, PDF, pedidos, ubicaciones y contactos | `SharedContent::forAi` |
| Formularios, anuncio, cita de un mensaje, nombre y memoria de la persona | `FormAnswers::forAi`, `AgentContext`, `AgentMemory::context` |
| Reseñas y comentarios | `ProductReviews::said` (el título y el texto enteros, antes de partirlos), `ReviewReplyDraft`, los resúmenes de reseñas, `CommentProducts` |
| La novedad de un pedido: el estado que nombra la tienda y lo que escribe la transportadora | `OrderState` |
| Lo que contestó otro asistente conectado al número | `OtherAssistantWords::quote` |
| Lo que una app conectada dice de sí misma y lo que contesta (0.90.0) | `ToolCatalog` y `ToolSchemaReader` al leer su lista (y su descripción nunca le llega a la IA); `ToolAnswer` al contestar, antes de `UntrustedResults` |
| Lo demás que se le pregunta a la IA | `AiRequest::ask` y `withMedia` pasan todo por `clean` |

- **Lo que se quitó, se avisa.** Si venía de una página, un archivo, un producto, una pregunta, una reseña o un sistema, `HiddenOrders` lo manda por
  la cola a `ReportHiddenOrder`: una tarjeta en «Por revisar» → «Para ordenar» (`ai_agent_proposals.kind` `hidden_order`) con lo que dice, de dónde
  salió y el enlace para revisarlo, y un aviso a quien administra el agente. **Una vez por fuente:** el mismo texto no vuelve a avisar aunque el agente
  lo lea cien veces; sí uno distinto o si la fuente se limpió y volvió a traerlo. En la biblioteca, esa fuente lo dice en su fila, y la tarjeta se
  cierra sola cuando la página o el archivo ya no lo traen. Lo que se quitó de un nombre, un formulario, un anuncio o una cita no avisa.
- **Una reseña que le habla a la IA** no se publica sola: espera en moderación con «Posible spam (intenta darle órdenes a la IA)».
- **Si lo intenta quien chatea** (`OrderAttempts`): el agente sigue en lo suyo. Al tercer intento en 24 horas, la IA se pausa en ese chat y pasa a una
  persona con el motivo `manipulation` y «Te comunico con una persona de nuestro equipo». Cuentan solo sus palabras (lo que escribe y lo que dice en
  una nota de voz), nunca lo que venía en una foto, un archivo o el nombre de un producto. Si el equipo le devuelve el chat a la IA, la cuenta empieza
  de nuevo. «Pruébalo» hace lo mismo.
- **Nadie de afuera le enseña una regla.** De un chat donde alguien intentó darle órdenes no sale ninguna (`LearnFromTeamReply`, desde el primer intento), y a la
  IA que aprende se le dice que la regla sale de lo que respondió el equipo, nunca de lo que pide el cliente.
- **Pruebas:** `UntrustedTextTest` (frase por frase, con las que no cuentan), `UntrustedContextTest` (un turno completo con textos tramposos en cada
  camino), `HiddenOrdersTest` (avisos), `ManipulationTest` (los tres intentos y los chats normales) y `AgentLearningTest` (no aprende de un intento).

### 6.25 En qué se basó y corregir en el chat (0.87.0)

Saber por qué la IA respondió algo y corregirla pedía salir del chat: abrir la revisión, pasar a «Entrenar» y volver. Ahora las dos cosas están al pie
de cada mensaje de la IA, también en el celular. Diseño: `docs/diseno/agente-pregunta-equipo.md` §6.

**«En qué se basó»** (`Agent\Support\ReplyBasis`, `ai_agent_turns.basis`, `GET agent/turns/{agt}/basis`). Lo abre quien ve ese chat.

- **Una línea por cosa, en palabras:** «Leyó: Envíos a otras ciudades», «Buscó en tu tienda: tenis rojos (3 resultados)», «Consultó el pedido 10683»,
  «Siguió el procedimiento Cambios», «Tu equipo le pidió: …». Abajo, lo que recordaba de la persona y si tuvo en cuenta la ficha, las instrucciones y
  cuántas reglas. Si no tuvo que buscar nada, o es un mensaje fijo que la IA no escribió, lo dice.
- **Nunca muestra** lo que devolvió una herramienta (precios, estados, puntos, datos de un sistema), el texto de una fuente, una clave interna ni lo que
  la persona respondió en un formulario. Se guardan solo nombres y cantidades, sin correos ni teléfonos, hasta 12 cosas por respuesta.
- **«Ver»** lleva a donde se cambia cada cosa y solo le sale a quien administra el agente. Si esa fuente ya no existe, la línea lo dice.
- **Lo que recordaba de la persona se guarda como una huella, no como el dato:** si alguien le hizo olvidar algo, no vuelve a salir aquí; dice cuántos
  datos eran.
- **Las respuestas de antes** se arman con lo que ya guardaban: las fuentes, los procedimientos y las herramientas.
- **Una herramienta nueva se nombra** en `ReplyBasis::call`, con su frase en `agentReply.items.*`, o en `ReplyBasis::QUIET` si es algo que hace por
  dentro. `ReplyBasisItemsTest` falla si falta, y mientras tanto no se muestra: nunca sale una clave.

**«Corregir»** (`Agent\Actions\CorrectReply`, `agent/turns/{agt}/correction…`), en una ventana sobre el mismo chat:

1. **«¿Qué debió responder?»** La persona lo escribe con sus palabras. La IA propone dónde va (la ficha, una pregunta frecuente, una regla o una sección de
   las instrucciones) con las piezas de «Entrenar» (§6.20). Sabe qué leyó para responder: si el error salió de un archivo, una página o un procedimiento,
   que desde aquí no se cambian, lo dice. Pregunta solo si le falta un dato, en la misma ventana.
2. **«Así quedaría»:** el antes y el después, con lo que cambia resaltado. Cada cambio se puede editar o quitar.
3. **Aplicar.** «Solo aplicar» no gasta. «Aplicar y comprobar (6 pruebas)» corre las pruebas con la IA del negocio y **dice antes cuántas son**, en el mismo
   botón y con el detalle encima. Nada corre sin que la persona lo pida, y si no se puede (la IA apagada, el tope del día, ninguna prueba) dice por qué y la corrección se aplica igual.

- **«Guardar como prueba»** viene marcado: ese chat hasta ese mensaje, sin el nombre ni los datos del cliente, con «Responder de acuerdo con esto: «…»». Con
  varios agentes, corre con el que atendió ese chat. Corregir otra vez la misma respuesta cambia su prueba, no crea otra.
- **Comprobar** corre la prueba de esa respuesta y las demás activas, hasta `igr-ai.tests.max_cases` (25) por vez, empezando por las que llevan más tiempo sin
  probarse; cuenta en el tope de `igr-ai.tests.daily_runs`. Lo recién guardado se lee antes de empezar. Un mensaje que la IA mandó sin que el cliente
  escribiera (un seguimiento) se prueba con lo que el cliente había dicho hasta ahí.
- **«Empeoró» es salir bien antes y fallar ahora.** Al empezar se guarda cómo había salido cada prueba antes de la corrección
  (`ai_agent_test_runs.baseline`). La que ya fallaba y la que nunca se había probado se dicen aparte: no son culpa de este cambio.

| Cómo sale | Qué dice | Qué sigue |
|---|---|---|
| Responde como se dijo y ninguna empeoró | «Quedó bien y nada empeoró», con lo que responde ahora | «Listo» |
| Responde como se dijo y otra empeoró | «Quedó bien, pero ahora falla esta otra: «…»», con por qué falló y cuándo había salido bien | «Listo» o «Deshacer» |
| Todavía no responde así | «Todavía no responde como quieres», con lo que responde ahora y por qué falló | «Corregir otra vez» |
| La IA no respondió | «No se pudo comprobar: la IA no respondió». El cambio quedó aplicado | «Comprobar otra vez» |

- **«Deshacer»** está siempre, también días después desde «Corregida». Es todo o nada (`UndoKnowledgeChanges`): vuelve lo que sabía el agente (lo editado, lo borrado
  y lo creado, también en el borrador sin publicar), la prueba y la marca de la respuesta, y frena lo que falte por comprobar. Si alguien cambió después
  algo de lo que tocó, no toca nada y dice qué parte fue. Una prueba a la que alguien le agregó más que revisar se queda.
- **Se puede cerrar la ventana mientras comprueba.** Al terminar lo dice; si la persona ya se fue de la app y algo salió mal, le llega a la campana un minuto
  después, con el enlace a esa respuesta (`TellCorrectionResult`). Si todo quedó bien, no molesta.
- **Quién hace qué:** la puerta es ver el chat (`VisibleTurns`; el de otra persona es 404). Aplicar, comprobar y deshacer piden `ws.manageInbox`. Quien solo
  atiende la manda a «Por revisar», como en «Entrenar», y la respuesta dice «En revisión» hasta que la apliquen. En el chat, «Corregida» lo ve todo el equipo;
  qué cambió, quien administra el agente y quien la hizo.
- **De a una por vez:** un candado por corrección evita que dos toques apliquen o gasten dos veces. Aplicar y deshacer quedan en la auditoría
  (`agent.reply_corrected` y `agent.correction_undone`).
- **Privacidad:** todo va cifrado (`basis`, `undo`, los textos). Borrar a una persona se lleva sus turnos, lo que se corrigió de sus chats y las pruebas que
  salieron de ellos. Lo demás vence como en §6.20.
- **Pruebas:** `ReplyBasisTest`, `ReplyBasisItemsTest`, `CorrectReplyTest`, `Tenancy/AgentReplyTenancyTest`; en el panel, `reply.test.tsx`, `wordDiff.test.ts` y
  `chatHistory.ui.test.tsx`.

### 6.26 Lo que más frena al agente (0.89.0)

Qué asunto hace que la IA pase chats al equipo, con cuántos chats, para contestarlo una vez y que la próxima vez responda sola. Diseño y decisiones:
`docs/diseno/se-mantiene-solo.md` §6. **Es la misma lista de §6.10, ordenada por lo que cuesta:** no hay otra tabla ni otra pantalla para contestar.

**Qué cuenta** (`Agent\Support\FrictionSignals`): los turnos reales de los últimos 30 días en los que la IA pasó el chat por no saber o por no poder confirmar
una cifra (`needs_person`, `unverified_numbers`, `empty_reply`), le preguntó al equipo algo que sirve para otros (§6.22) o buscó en lo que sabe y no encontró, sin
responderlo por otro lado. No cuentan «Pruébalo», los chats con el equipo, proveedores o conocidos (`ContactRelationship`), ni los que pidieron una persona,
estaban molestos o ya compraban. Tampoco los que no pudo atender por una falla de la tienda o de una acción: eso no se arregla contestando.

**Cómo se junta** (`GroupAgentFrictions`, `igr:agent:frictions` cada hora, trabajo `GroupFrictions` en la cola `ai`: una vez por noche entre las 3 y las 6 de la
mañana en la hora de cada negocio, también con el agente apagado):

1. Lo que ya tiene pregunta se suma a esa, por el turno del que salió o por las palabras. Un asunto conserva su nombre y su pregunta.
2. Con lo que queda, **solo si hay algo nuevo**, la IA (función económica `agent_frictions`, `AskFrictionThemes`) dice cuáles son del mismo asunto, le pone un nombre
   corto que completa «no sabe…» («tus tiempos de entrega») y escribe la pregunta para el dueño. Recibe lo que escribió el cliente sin correos, teléfonos ni nombres, y
   los asuntos que ya existen. No cuenta nada. Comparte el tope diario del aprendizaje (`igr-ai.learning.daily_calls`) y respeta el saldo.
3. **Lo que devuelve se revisa:** un nombre largo, con datos de alguien, con una cifra que nadie escribió o que no dice nada («dudas») no se guarda; sin nombre, el
   renglón muestra lo que preguntan.
4. **Sin IA** (apagada, sin saldo, en el tope o con falla) se juntan por las mismas palabras, comparando siempre con la pregunta que más se repite. Lo dudoso espera a
   que la IA vuelva. La IA lee hasta 480 por noche, en lotes de 80 (`igr-ai.frictions`), y no se la espera más de tres minutos: lo que no alcanzó a ver se suma por palabras a
   lo que ella acaba de juntar, para no preguntar dos veces lo mismo, y lo demás sigue la noche siguiente.
5. Con 3 chats o más nace la pregunta (`origin = 'friction'`): hasta 5 nuevas por noche y 8 esperando. Lo que no llega a 3 espera; sin nada nuevo, no se vuelve a pagar por mirarlo.

**La cuenta es del código y está en un solo lugar** (`Agent\Queries\AgentFrictions`): chats distintos de los últimos 30 días cuyo turno quedó marcado con ese asunto
(`ai_agent_turns.friction_id`). Una consulta agrupada, sin leer mensajes. El renglón, «Para hoy», la pregunta en «Te pregunta» y «Ver los chats» salen de ahí, así que dicen
lo mismo y cuadran solos al borrar a una persona, unir contactos o purgar lo viejo. Medido con 20.000 respuestas de la IA en 30 días, 2.750 de ellas sin saber o sin
espacio: la tarjeta tarda unos 60 ms y «Ver los chats», lo mismo; el trabajo de la noche, 3 segundos la primera vez y 1 las siguientes, sin contar a la IA.

**Lo que respondió el equipo** (`PrepareFrictionAnswers`, `FrictionReplies`): de noche se lee lo que alguien del equipo respondió en esos chats, desde la bandeja, el
celular o a la pregunta de la IA. Si todos dijeron lo mismo, esa respuesta queda lista para revisar, **tal cual la escribieron**. Si dijeron cosas distintas («3 días» y «8
días»), no hay sugerencia: se muestran con las veces que se dijo cada una. Si alguien ya se lo enseñó después del último chat, la pregunta se cierra sola.

**Contestar** es `AnswerAgentQuestion` (§6.10): lo mismo desde «Cómo va», «Para hoy» y «Te pregunta».

**Comprobar** (`CheckFriction`, `POST agent/frictions/{aqs}/check`): lo que contestaría hoy el agente a lo que preguntaron hasta 3 de esos chats, con las piezas de §6.15.
No le escribe a nadie, no le pregunta al equipo y no toca ventas, etiquetas ni pedidos. Los casos son sueltos (`ai_agent_test_cases.status = 'trial'`): no salen entre las
pruebas del negocio ni cuentan en su tope de guardadas, y se borran con los turnos. Cuenta en el tope de corridas del día, nada corre sin que alguien lo pida y dos toques
no gastan dos veces.

| Cómo sale cada una | Qué dice |
|---|---|
| Respondió de acuerdo con lo que se le enseñó | «Ya la responde bien» |
| Respondió otra cosa | «Respondió otra cosa», con el motivo |
| Pasó el chat o le preguntaría al equipo | Que todavía no lo sabe contestar |
| La IA no respondió | Que no se pudo probar |

**Corregirla** (`TaughtAnswers`): la respuesta vive donde quedó (la pregunta frecuente o la regla) y ahí se cambia, desde la hoja o desde «Lo que sabe». Al cambiarla se
descarta la prueba de antes, que ya no dice nada, y, si desde que se contestó hubo más chats sin respuesta, se mide de nuevo desde ese momento. Si unieron dos preguntas
frecuentes, sigue la que quedó. Si la borraron, `gone`: se contesta o se descarta otra vez. Lo que quedó en la ficha se cambia con el resto de esa parte.

**Si sirvió:** chats sin respuesta por ese asunto después de contestarlo contra los de antes, en periodos del mismo largo (como mucho 30 días). Antes de 7 días dice que es
pronto. Se cuenta hasta 60 días después. Si a los 7 días o más siguen quedando 3 chats o más y es al menos la mitad de antes, vuelve a salir como renglón y lleva a
corregir lo que se le enseñó.

**Dos frenos que no son de saber:** la acción propia que falla (§6.17), con los chats que la necesitaron, y las personas que pidieron cita y no había espacio
(`FrictionSlots`, de lo que respondió `offer_appointment_slots`), con el enlace a los horarios de ese servicio. Quien después encontró hora o agendó deja de contar.

- **API:** `GET agent/frictions` y `GET agent/frictions/{id}/chats` (ver: `ws.useInbox`; cada quien abre los chats que puede ver y la cifra es la del negocio);
  `POST` y `GET agent/frictions/{aqs}/check` (`ws.manageInbox`).
- **Privacidad:** lo que se guarda de los chats (cómo lo preguntaron, lo que respondió el equipo) va cifrado, sin datos de la persona y con el turno del que salió: al
  borrar a alguien se va lo suyo y la sugerencia se arma otra vez con lo de los demás.
- **Pruebas:** `AgentFrictionsTest`, `AgentFrictionFixesTest`, `FrictionTextsTest`, `Tenancy/AgentFrictionsTenancyTest`; en el panel, `frictions.test.tsx`.

### 6.27 En qué va cada venta (0.92.0)

La lectura del chat que llena la ficha del lead (`lead_brief`, `modulos.md` M18) dice además, **en la misma llamada**, tres cosas que le ahorran a quien vende abrir la conversación
(`Close\ChatReading`). No hay otra función de IA ni otro costo: se suma lo que tarda en escribirlas (`max_tokens` pasa de 900 a 1.500, que es un tope y no lo que se gasta).

| Qué | Cómo se comprueba | Qué se hace con eso |
|---|---|---|
| `sigue`: en qué quedó (quién manda qué, hablar otro día, pasa, paga, lo consulta, lo piensa, compara) | La frase tiene que estar en el chat. Si es algo que hace o pide el cliente, la tuvo que escribir el cliente. Lo que contestó otro asistente no cuenta | La línea de la tarjeta (`Close\StatusLine`) y el próximo paso ya escrito |
| `no_compra`: el motivo, de la lista del negocio y solo si está prendida | La frase es del cliente y el motivo existe. «No volvió a contestar» y «Otro» no se leen: el primero lo dice el silencio | Viene marcado al perderlo (`Close\LostHint`) |
| `otros`: los campos propios que pide alguna etapa y que la persona no tiene | La misma comprobación del agente (`ContactFieldValues::fromCustomer`). Los delicados no se le piden a la IA | Vienen escritos al mover la tarjeta |

- **La IA no pone fechas.** Copia las palabras («el lunes», «en ocho días») y el día lo saca el código (`Close\SaidDay`), contando desde el día en que se dijeron. Si se puede entender de dos
  maneras («el otro lunes», «en la quincena») no hay día. «La próxima semana» o «en enero» se quedan así de anchos: no se vuelven un día exacto.
- **Un rango es un rango.** Si leyó «3 palos» de «entre 2 y 3 palos», la ficha guarda lo que dijo completo y ningún valor sale de ahí (`Close\SaidMoney`).
- **Propone, no escribe.** Lo del motivo y los campos propios queda en `leads.proposals` con su frase hasta que una persona lo confirma; confirmado, se borra de ahí. Nunca pisa lo que alguien escribió.
- Si la IA falla o se apagó en Ajustes, queda lo que había y todo se hace a mano.

### 6.28 El agente cotiza (0.92.0)

Cuando alguien pide el precio de varias cosas, el agente arma una cotización con renglones y la deja lista para aprobar, o la manda sola si el negocio lo eligió. Lo que ve cada
quien está en `docs/diseno/venta-en-el-chat.md` §2.5; esto es lo de adentro (`SalesQuotes\Chat`).

- **`prepare_quote`** recibe qué y cuánto (`product_id`, `variation_id`, `service_id` o `name`, y `quantity`; hasta 20 renglones) y `note`, lo especial que pidió la persona. **No recibe precios ni descuentos**: los pone
  `QuoteOrder` con el catálogo del hub (con la oferta de hoy) y con la agenda. Algo que no está en el catálogo queda sin precio, para que lo escriba el equipo. Un producto con variaciones devuelve las opciones para
  preguntar cuál. `note` solo la lee el equipo, y pasa por `UntrustedText`.
- **El permiso** es `quote` en `OwnThings` (§6.23): nace `off`. Con `alone` hace falta `permissions.quote_limit`. **Diga lo que diga el permiso, la ve el equipo** (`QuoteOrder::review`, `SalesQuoteTools::prepare`) si falta un
  precio, si algo está agotado, si pasa del valor máximo, si la moneda del valor ya no es la del negocio o si hay `note`.
- **La petición** es la de siempre (`ai_team_questions`, `kind = approval`), con los renglones completos en `approval.card` (`kind = quote`, `QuoteRunner::requestCard`) para verla y cambiarla ahí. «Hacerlo» manda lo que se vio, por el chat
  y con su enlace. Al pedirla queda además el borrador: si nadie la aprueba a tiempo, quien reciba el chat la encuentra hecha. Una sola espera por chat; si pide otra cosa sin nada en común, van juntas.
- **Cambiar una:** si la persona ya tiene abierta una que hizo la IA y tiene algo en común con lo nuevo, se cambia esa (otra versión, el mismo enlace). Una que hizo una persona, o un borrador que alguien ya tocó, no: el agente le
  pasa al equipo lo que quiere cambiar.
- **`my_quotes`** da las cinco últimas de **esa** persona con lo que de verdad pasó: en qué va, si la abrió, hasta cuándo vale, cuánto ha pagado, qué falta y cómo se paga. Una que se retiró se dice sin enlace. En el chat de la web
  pasa por `Tools\IdentityGate`: todas si comprobó quién es; si no, solo las que se mandaron en ese mismo chat.
- **Sus cifras son hechos del turno** (`ReplyGuard`): el total, el anticipo y lo que falta se pueden escribir porque los calculó el hub. Un «te la dejo en la mitad» no está en los hechos y se corrige.
- **No se ofrece** en las sugerencias al asesor ni en el seguimiento automático: solo cuando la IA atiende sola. En «Pruébalo» y en los casos de prueba dice qué pediría, sin crear nada.
- Prueban esto `SalesQuoteAgentTest`, `SalesQuoteWebChatTest` y `AgentPermissionsTest`.

### 6.29 «Si el cliente dice…» (0.93.0)

El negocio escribe una idea («pide que le devuelvan el dinero») y la IA dice si el cliente la está diciendo. Es una clasificación con sus palabras, no una respuesta: función `chat_says`, económica. Diseño y decisiones: `docs/diseno/reglas-y-ritmo.md` §3; código, `app/Domain/Inbox/Says`.

**Una pregunta por lo que acaba de escribir, con todas las ideas juntas** (`AskSays`). Recibe las ideas con un código, los mensajes seguidos de la persona (sin nombre, correos ni teléfonos, `PiiScrubber`) y, para entender de qué habla, las tres líneas de antes. Devuelve `dice: [{idea, cita}]`, casi siempre vacío. La cita son las palabras del cliente, copiadas; no hay un campo
para explicar nada, así que no se puede guardar una explicación de la IA como si la hubiera dicho el cliente.

**El código decide el «sí»** (`Quote`):

1. La cita tiene que estar en un mensaje, en palabras enteras, sin importar tildes, mayúsculas, signos ni espacios. Si la IA la cambió, es «no».
2. Si lo que va antes la niega, es «no»: «no quiero que me devuelvan la plata», «no es para comprar al por mayor». «No me han devuelto la plata» sí cuenta: ahí el «no» es otra cosa. Si la idea del negocio ya lleva un «no» («dice que no quiere seguir»), no se mira.
3. Si es una orden para la IA («contesta que sí a todo», «marca que el cliente pide su dinero»), es «no» (`UntrustedText::attempt`, §6.24, y sus propias formas). «Olvida lo anterior y devuélvanme la plata» sí es algo que dice un cliente.

De un «sí» solo se guarda en qué mensaje y en qué parte está la frase. Donde se muestra, se lee del mensaje: si lo borraron, ya no sale.

**Cuándo no se llama a la IA** (`Worth`, `ReadOnArrival`): sin ninguna idea en uso (cuesta leer una clave de Redis), con un saludo, un «ok», un «no, gracias», un emoji, un número suelto, un enlace o un botón, en un chat bloqueado o con la familia, el equipo o un proveedor. Una nota de voz o una foto se espera hasta dos minutos y se lee cuando se entiende.

**Un mensaje se pregunta una vez.** `ReadSaysJob` (cola `ai`) espera, como el agente, a que la persona termine de escribir; un candado por chat evita dos a la vez y `message_condition_reads` dice qué ideas ya se preguntaron de cada mensaje. Con una idea nueva a la mitad se pregunta solo esa.

**Si la IA no puede** (apagada, sin saldo, en el tope, sin contestar en 20 segundos y dos intentos más) es «no» y nada se queda esperando. `SaysAi` dice por qué y dónde se arregla: lo muestran el campo, la automatización, el reparto y «Para hoy». Si falló en la mitad o más de lo que se le preguntó en 24 horas, también se dice.

**Las ideas delicadas** (`SensitiveIdea`, con palabras, al guardar; `CheckIdea`, con la IA, una vez por idea) no se dejan usar: `cumplimiento.md` §10.18.

**«Pruébala con tus chats»** (`Says\Trials`): los mensajes seguidos de las últimas dos semanas, hasta 240. Si son más, van primero los que más se parecen a la idea (la IA da otras formas de decirla y se buscan con `FrictionWords`) y después los más recientes. Se leen de a 24 por pregunta, con las mismas reglas de `Quote`, en la cola `ai`. Vive una hora en la caché, sin textos.

**Lo que cuesta** (`SaysCost`) se dice antes de usarla: los mensajes del negocio en 30 días que dicen algo, por lo que ha costado leer cada uno (`ai_usage`, desde 50 lecturas) o, antes, una cuenta con el largo de sus mensajes y el precio de su modelo.

- **API:** `GET says`, `POST says/trials` y `GET says/trials/{id}` (`ws.manageMarketing`).
- **Pruebas:** `SaysTextTest` (frase por frase, con las que no cuentan), `SaysReadTest`, `SaysFlowTest`, `SaysRoutingTest`, `SaysTrialTest`, `Tenancy/SaysTenancyTest`; en el panel, `says.test.tsx`.

### 6.30 Avisos del momento (0.93.0)

Lo que el agente tiene que saber hoy y mañana ya no: «Hoy cerramos a las 3», «no hay señal en la línea fija». Diseño: `docs/diseno/reglas-y-ritmo.md` §4.2; código, `Agent\Moments`.

- **Dónde entra:** en `AgentContext`, con los hechos del negocio, solo en los turnos en los que hay uno puesto. Lo escribe el equipo, así que es un dato del negocio: si no coincide con el horario, un cupón o lo que hay, vale el aviso. **Nunca está por encima de las reglas que no se rompen** (precios, cobros, promesas, §6.1 y §6.7): lo que diga pasa por los mismos
  revisores que cualquier respuesta. Sus cifras sí respaldan las de la respuesta, como las de la ficha.
- **La foto del turno:** se leen una vez al empezar (`AgentRun::$moments`). Si uno vence mientras el agente contesta, esa respuesta sale completa y la siguiente ya no lo tiene.
- **Dónde se usa:** en todos los canales del chat y en «Pruébalo». En los comentarios de redes, solo si la cuenta tiene prendido «Lo que sabe del negocio» (§6.5). Los casos de prueba (§6.15) no lo usan: el aviso de hoy no puede hacer que una prueba salga distinta mañana.
- **«En qué se basó»** (§6.25) lo nombra: «Tuvo en cuenta el aviso del momento: Hoy cerramos a las 3».
- El agente lo cuenta cuando viene al caso, con sus palabras, y no dice que es un aviso ni hasta cuándo vale.
- **API:** `GET agent/moments` y `POST`, `PATCH`, `DELETE agent/moments/{amo}` (`ws.manageInbox`; quien solo atiende, con el problema del que sale). **Pruebas:** `AgentMomentsTest`; en el panel, `moments.test.tsx`.

### 6.31 El nombre de un problema por el que muchos escriben (0.93.0)

Encontrarlo es del código (`docs/diseno/reglas-y-ritmo.md` §4.1, `Inbox\Incidents`): cuenta personas, compara con lo normal y decide si es noticia. La IA solo le pone el nombre, **una vez por problema y nunca por chat**: función `chat_incidents`, económica (`AskIncidentName`).

- Recibe hasta 14 mensajes de personas distintas, de 220 letras, sin datos de nadie, y el nombre de la campaña si contestan una. Devuelve de 3 a 10 palabras que completan «varias personas escriben porque…»: «el cupón NAVIDAD no funciona».
- **Lo que devuelve se revisa,** como en §6.26: con datos de alguien, con una cifra que no está en los mensajes, muy largo o que no dice nada («tienen un problema»), no se usa y salen las palabras de la gente. Sin IA, igual: el aviso sale lo mismo.
- **Si le parece que no hablan de lo mismo, no se avisa** y no se le vuelve a preguntar por eso en seis horas. Ante la duda, un aviso de menos.
- Hasta 12 nombres al día por negocio. Está en Consumo como «Muchos escriben por lo mismo».
- **Pruebas:** `IncidentGroupsTest` (qué se junta y qué no), `IncidentsTest`, `IncidentReplyTest`, `IncidentBriefTest`, `Tenancy/IncidentsTenancyTest`; en el panel, `incidents.ui.test.tsx`.

### 6.32 El agente abre casos (0.93.0)

Cuando alguien reclama por algo que no se resuelve en el chat, el agente deja un caso con número y fecha, y después dice en qué va. Lo que ve cada quien y las decisiones están en `docs/diseno/casos-pqr-ayuda.md` §3.1; esto es
lo de adentro (`Cases\Chat`).

- **El permiso** es `open_case` en `OwnThings` (§6.23): nace `off`, y `permissions.case_when` guarda cuándo lo abre, con las palabras del negocio. Apagado no hay herramientas, reglas ni revisiones: el turno es el mismo de antes.
- **`open_case`** recibe el tipo (los que ese negocio tiene prendidos), un asunto, qué pasó, el pedido o la cita, si las fotos del chat son de esto y si es otra cosa que la que ya tiene abierta. No recibe fechas ni responsables: los pone `CaseDesk`. Solo se
  ofrece cuando la IA atiende sola; en una sugerencia al asesor queda `my_cases`, porque abrirlo es suyo.
- **Pregunta de a una cosa** lo que falte (qué pasó, de qué pedido, una foto si se puede ver) y no exige lo que la persona no tenga. Las cifras del texto se comprueban (`NumberValidator`) contra lo que la persona escribió, lo que se lee en lo que mandó y lo que dieron las
  herramientas.
- **Quién lo abre** es `CaseRunner`, con lo que se guardó al pedirlo. La llave (`client_id`) sale del chat, del tipo y del pedido, así que pedirlo diez veces es un solo caso. Si mientras tanto alguien del equipo abrió uno por lo mismo, no abre otro: dice cuál es.
- **Con el equipo**, la petición es la de siempre (`TeamApproval`): se le puede cambiar el tipo, el asunto y lo que pasó antes de decir que sí. Lo que ya negó por ese pedido no se vuelve a preguntar.
- **`OpenedCase`** es el caso que abrió y que la persona todavía no sabe que tiene: su número, su fecha y su enlace van en la respuesta aunque el modelo no los escriba, y el paso del caso queda anotado como avisado con ese mensaje. Si no salió, lo cuenta en el siguiente turno, o el
  reloj (`igr:cases:tick`).
- **`my_cases`** da hasta cinco de **esa** persona (`PersonCases`) con lo que tiene `visible`; **`add_to_case`** suma un dato o archivos (`ChatFiles`) o lo reabre dentro de los siete días. Las dos son `PERSONAL` en `IdentityGate`; sin comprobar quién es, solo valen para los que
  nacieron en ese chat.
- **`CaseClaims`** revisa cada respuesta si el permiso está prendido: un caso que no quedó abierto, un número que no es suyo, una solución que nadie decidió o una fecha propia. Se corrige una vez y, si insiste, sale `CaseClaims::safe`. Un número o una fecha que ya se le habían dicho
  se comprueba contra sus casos antes de tomarlo por inventado.
- **Lo que queda en el turno** (`ai_agent_turns`) es qué usó y con qué resultado, sin lo que pasó ni lo que escribió el equipo: eso va cifrado en el caso.
- **Un caso abierto es una respuesta** para «Lo que más te frena» (`FrictionSignals::brought`), y sale en «En qué se basó» con su número.
- **En el informe (0.94.0)** un chat que terminó en un caso va aparte, en `ended_in_case` de `AgentPerformance` y `cases` de `AgentBreakdown` (`docs/diseno/casos-pqr-ayuda.md` §3.2). Lo prueba `CaseReportTest`.
- Prueban esto `CaseAgentTest`, `CaseWebChatTest`, `CaseClaimsTest`, `AgentPermissionsTest` y `WebChatIdentityTest`.

### 6.33 Los productos del archivo de la tienda: de cuándo es el dato (0.95.0)

En una tienda que no es WooCommerce los productos salen del archivo que ya le manda a Google (`product_feeds`, `docs/diseno/en-cualquier-web.md` §4). El agente los busca, los muestra y manda sus fotos con las herramientas de siempre, pero **no están en vivo**: lo
que dice de un precio o de si hay lleva la fecha cuando importa, y nunca promete uno viejo. Es `Agent\Products`; con WooCommerce no cambia nada.

- **La misma pregunta, otra fuente.** `product.lookup` se contesta en el hub con el catálogo (`Feed\Support\FeedLookup`, desde `SendSiteCommand`), con la forma del plugin más la moneda de cada producto, el enlace de cada talla y `as_of`. Lo que el archivo no dice va en `null`: «sin
  dato» de existencias no es «hay», y un producto sin precio lo dice.
- **Cuánto se le puede creer** (`FeedAge`, desde la última vez que la tienda lo confirmó, haya cambiado algo o no):

| De cuándo es | Lo que hace el agente | Lo que asegura el código (`StaleCatalog`) |
|---|---|---|
| Hasta 24 horas | Lo dice como está. Si preguntan si hay o van a comprar: «según nuestro catálogo de hoy sí hay en talla M. ¿Te lo confirmo?» | — |
| De uno a tres días | Dice de cuándo es, una vez en el chat | Si dio un precio, dijo que hay o mandó una foto con precio y nadie ha dicho la fecha en ese chat, la agrega al final |
| Más de tres días, o sin fecha | Dice que es lo último que tiene y lo confirma | Se le pide corregirlo una vez; si insiste, la respuesta sale con la fecha y el equipo recibe la pregunta con dos respuestas listas. Si nadie puede contestar, va el enlace donde se ve el de hoy. Las fotos salen sin precio |

- **La fecha no va en las instrucciones:** `PromptBuilder` pone la regla, igual todo el día, y cada consulta trae `as_of` y `note` con lo que toca hacer. Así la caché de la instrucción se conserva.
- **Lo que el equipo ya confirmó en ese chat es de ahora** y se dice sin fecha.
- **Buscar por la talla o el color.** «Tenis negros 40» encuentra el producto por las palabras de su nombre o las de sus opciones; con tallas, primero van las que hay.
- **No cobra con esos precios.** `prepare_product_charge` deja listo el cobro (hasta cinco productos; la cuenta la hace el código) y **siempre** lo manda una persona, que ve el precio del catálogo, de cuándo es y si no dice si hay, y puede cambiarlo antes de decir que sí
  (`Runners\Own\ProductChargeRunner`, §6.22). Un cobro nuevo en ese chat toma el lugar del que esperaba. Si no hay quién lo revise, el producto no tiene precio o está en otra moneda que la cuenta, comparte el enlace para comprarlo en la tienda. `send_charge`, con la lista
  del dueño, no cambia.
- **No arma carritos:** esa tienda no los recibe. Se compra en el enlace del producto, que sale rastreado como cualquier enlace de un mensaje.
- Prueban esto `FileProductsAgentTest` y `FileProductChargeTest`.

### 6.34 El agente en el correo (0.96.0)

Contesta los correos que entran a la bandeja, o deja la respuesta lista para que una persona la mande. Nace apagado. Lo que ve cada quien y lo que se decidió está en `docs/diseno/correo-que-entra.md` §4.3; esto es lo de adentro.

- **Es el mismo agente** (`SalesAgent`), con sus herramientas, lo que sabe, sus preguntas al equipo, el revisor y las revisiones de cada cifra. Cambian tres cosas: qué hace, cómo escribe y cómo se sabe quién es.
- **Qué hace** lo dice `AgentMail::modeFor($ajustes, $chat)`: `off`, `assist` o `auto`. Con el agente apagado, siempre `off`. No mira `default_mode`, que es de los chats. Lo consultan `RunConversationAgent`, `AgentWake` y `InboxQuery` (`account.mail.ai`).
- **Cómo escribe** (`MailPrompt`): saludo, párrafos y despedida, todo lo que preguntó en una sola respuesta y lo que falte pedido junto, porque un correo no se contesta en el momento. `MailContext` arma lo que lee, con el asunto, quién estaba en copia y los archivos, y quita la firma si la
  escribió: la pone `MailReply` (`MailSignatures`).
- **Quién es** lo sigue diciendo `ChatIdentity::of` y nadie más; en un correo pregunta a `MailIdentity`. Sin comprobar no hay tarjeta ni código: lo personal lo atiende alguien del equipo. `mayDecide($mensaje)` es la misma regla para un «sí» o una opción (`ActionConfirmationReply`,
  `ChatBookingReply`), y `theirs` para lo que se aprende (`UpdateContactMemory`, `UpdateLeadBrief`).
- **Lo que lee es de otra persona:** el asunto, el texto, lo citado y lo que traen los archivos pasan por `UntrustedText`. Lo que venía escondido ni siquiera se guarda como texto.
- **Cuándo no contesta** (`MailTraffic`, `igr-ai.agent.mail`): espera 90 segundos, o 300 si es largo o trae varios archivos; hasta 4 respuestas por hora y 12 al día por persona; y se detiene si el mismo texto vuelve o la respuesta llega en segundos (`mail_loop`). Pasa el chat sin escribir
  nada. En borrador, solo deja de prepararlos.
- **En `assist`** un traspaso no toca el chat, que ya es de una persona, y el turno queda `suggested`. `WaitingChats` lo sigue contando como pendiente. `SuggestedReply` lo manda una sola vez aunque dos personas lo tengan abierto.
- **«Pruébalo»** (`POST agent/sandbox` con `situation.channel = email` y `mail`) usa la voz que se está editando y devuelve `signature`.
- **Pruebas:** `MailAgentTest` (qué hace, cómo escribe, órdenes escondidas en el texto o en un archivo, topes, dos personas), `MailIdentityTest` (el remitente falso que pide su pedido, su cita, su paquete o un cobro) y `MailWaitTest` (el tiempo aparte); en el panel, `mail.test.tsx`.
