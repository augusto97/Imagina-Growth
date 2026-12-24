# Anticipos: pagar una parte para reservar (0.82.0)

Continúa `docs/diseno/acciones-chat-citas-pago.md` (0.79.0) §18.1. Todo lo de ese documento sigue igual; aquí va solo lo que
cambia. Sirve a cualquier negocio con agenda: un salón, una clínica, un restaurante, un taller, una academia, una agencia.

## 1. Qué es

Hoy un servicio con «Se paga antes de confirmar» cobra el precio completo. Con un anticipo, la persona paga **una parte** para
apartar su hora y el resto queda para el día de la cita. El negocio pierde menos citas y no obliga a pagar todo por adelantado.

- **Se dicen siempre las dos cifras:** cuánto paga hoy y cuánto queda. En la página, en el chat, con el agente, en los correos y
  en la cita.
- **Lo que falta no se olvida:** la cita lo muestra, la agenda tiene un filtro y el equipo lo cobra con un enlace o marca «Ya lo
  pagó aquí».
- **El total cuenta una vez:** el anticipo, cuando entra; el resto, cuando se paga.
- **Nada se enciende solo.** Los servicios de pago que ya existen siguen cobrando todo.

## 2. Lo que configura el dueño

Agenda → Servicios → editar → «Para quién es y si se paga» → «Se paga antes de confirmar» suma, antes de «Tiempo para pagar»:

**«Cuánto paga para reservar»**
- «Todo» (de fábrica).
- «Un porcentaje»: 10 a 90 %. De ejemplo en gris, 30.
- «Un valor fijo»: mayor que cero y menor que el precio.

Debajo, la cuenta con el precio de ese servicio: «Paga $24.000 al reservar y quedan $56.000 para el día de la cita.»

El resumen de la sección la incluye: «… Paga $24.000 (30 %) para reservar y tiene 30 minutos para hacerlo. Los $56.000 que faltan
se pagan después. Si cancela con 24 horas o más, se le devuelve lo que pagó.»

Al guardar, el servidor no deja:
- un valor fijo igual o mayor que el precio: «El anticipo tiene que ser menor que el precio. Si quieres cobrar todo, elige «Todo».»;
- un porcentaje que no sea entero o esté fuera de 10 a 90.

El mínimo de la pasarela no se revisa al guardar: el hub no tiene uno conocido de Mercado Pago ni de Wompi. Si la pasarela rechaza el
valor, al crear el enlace sale el mismo aviso de hoy.

Si después cambia el precio, el porcentaje se recalcula para las citas nuevas; un valor fijo que quede igual o por encima del precio
cobra el precio completo y la tarjeta del servicio lo avisa (`deposit.above_price`). Las horas ya apartadas y las citas ya hechas conservan sus valores.

La lista de servicios muestra «Anticipo de $24.000» donde hoy dice «Se paga antes».

## 3. Lo que ve el cliente

| Dónde | Hoy | Con anticipo |
|---|---|---|
| Tarjeta del servicio en la página | «$80.000 · se paga al agendar» | «$80.000 · reservas con $24.000» |
| Junto a «Continuar al pago» | «Te apartamos la hora 30 minutos mientras pagas.» | Igual, y «Hoy pagas $24.000. Quedan $56.000 para el día de la cita.» |
| Mensaje del chat con el enlace | «Para confirmarla, paga $80.000 aquí» | «Para confirmarla, paga $24.000 aquí. Los $56.000 que faltan los pagas después.» |
| Confirmación (chat, correo y página) | «Pagaste $80.000.» | «Pagaste $24.000. Quedan $56.000 por pagar.» |
| Su cita (`/cita/{token}`) | «Pagaste $80.000» | «Pagaste $24.000 de $80.000» y el botón **«Pagar lo que falta»** |
| Al cancelar | «Te devolvemos $80.000…» | Lo que haya pagado hasta ese momento, o «Te devolvemos $60.000 de $80.000…» si el equipo acordó una parte (0.85.0, §5.4) |
| Cuando el equipo anota la devolución | «Te devolvimos $80.000» | Igual, o «Te devolvimos $60.000 de $80.000» si el negocio se quedó con una parte (0.85.0, §5.4) |

El concepto del enlace del anticipo es «Anticipo · Nombre del servicio» y el del resto, «Saldo · Nombre del servicio».

**«Pagar lo que falta»** crea un enlace por el saldo (uno vigente por cita; tocarlo otra vez lleva al mismo) y vuelve a la página de
la cita. Se puede usar hasta 30 días después de la cita, mientras no esté cancelada ni como «No asistió». El enlace dura 72 horas.

Quien vuelve de la pasarela ve su pago aunque el aviso no haya llegado: la página le pregunta a la pasarela, sin insistir. Pasados los 30
días la página sigue diciendo cuánto falta y que le escriba al negocio.

Al pagar el saldo: «¡Recibimos tu pago de $56.000! Ya no debes nada de tu cita de Soporte por horas.», o «Quedan $X por pagar» si fue
una parte (`Balance\BalanceNotifier`). Va por el chat donde reservó y, si no hay o ya se cerraron las 24 horas, por correo. Lo que se
registra en el negocio no le escribe a nadie, y un pago que sobra, tampoco: el equipo recibe el aviso de devolverlo.

Los recordatorios (WhatsApp no oficial y correo) dicen «Quedan $56.000 por pagar» con el enlace de la cita. En una plantilla oficial va
con la variable `cita.saldo`: el texto lo aprobó Meta y el negocio elige si la usa. El `.ics` no lleva precios.

El agente responde «¿cuánto me falta?» con la cifra de la cita y le da ese enlace (`pay_appointment_balance`). No la calcula: viene en los
hechos (`my_appointments`). El enlace del saldo sigue la regla del de una reserva, no la de «la IA puede mandar cobros» (0.80.0): lo
prendió el negocio al pedir el anticipo, y solo sale cuando la persona quiere pagar su propia cita. En una sugerencia, un seguimiento o la
prueba no se crea: da la página de la cita. En el chat de la web, donde no sabemos quién escribe, solo dice cifras de lo que se reservó en
ese mismo chat.

## 4. Lo que ve el equipo

- **La ficha de la cita:** «Pagó $24.000 de $80.000 · Faltan $56.000», con dos botones:
  - **«Cobrar lo que falta»:** crea el enlace del saldo, lo copia o lo manda por el chat (mismas reglas de siempre).
  - **«Ya lo pagó aquí»:** valor (escrito el saldo, se puede bajar), medio (efectivo, transferencia, datáfono, otro) y una nota.
    Queda quién lo marcó. «Deshacer» durante 24 horas, o siempre para dueño y administradores.
  - En el menú, **«No cobrar lo que falta»** (dueño y administradores), con motivo.
- **La agenda:** un filtro nuevo, «Falta por cobrar», solo si hay algo: citas activas o cumplidas con saldo, primero las más viejas.
- **Al marcar «Cumplida»** una cita con saldo, pregunta: «Faltan $56.000. ¿Ya los pagó?», con «Sí, los pagó aquí», «Mandarle el
  enlace» y «Después».
- **Cobros** (0.81.0): el anticipo, el saldo y lo pagado en el negocio salen en la misma lista, con «Anticipo» o «Saldo». Lo pagado en
  el negocio dice quién lo registró y con qué, y no ofrece nada de la pasarela. Si pagó de más, dice cuánto hay que devolverle.
- **El perfil de la persona y su lead:** «Falta por cobrar $56.000» en cada cita que debe, con el enlace para cobrarla en la agenda.
- **Resultados de la agenda:** «Cobrado por citas» suma las dos partes; «Por cobrar» es la suma de los saldos de citas cumplidas.

## 5. Reglas de fondo

### 5.1 Quién decide cuánto se paga

`BookingRules` sigue siendo la única. `BookingDecision` suma:

- `amount` (ya existe): lo que se paga **ahora**.
- `total`: el precio del servicio; con «Todo», igual a `amount`.
- `balance()`: `total − amount`, «0.00» si paga todo.

`Bookings\Rules\DepositAmount::for(BookingService, Workspace)` hace la cuenta: `percent` se redondea hacia arriba a la unidad de la
moneda (COP sin decimales; MXN y USD, dos decimales), nunca más que el precio.

Un «No lo pagan» sigue sin pagar nada, tampoco el saldo.

### 5.2 El anticipo es el pago de hoy, con otro valor

`booking_holds.price` sigue siendo **lo que cobra el enlace**, y `appointments.price`, **lo que pagó para reservar**. Así no cambia
nada de lo que ya funciona (apartar, vencer, pago tardío, dos pagos, devolver). Lo nuevo va en columnas nuevas:

- `booking_holds.total` (null: el enlace cobra todo).
- `appointments.total` (null: no hubo anticipo), `appointments.balance_due` (lo que falta, 0 de fábrica) y
  `appointments.balance_paid` (lo que ya se pagó del saldo, 0 de fábrica).

Mover la hora apartada conserva `total`; si mientras tanto cambió el precio o el anticipo, la hora nueva se aparta aparte, con lo que se
le acaba de decir. Si el pago se muda a otra hora (`ConfirmPaidHold`, paso 3), la cita nace con el `total` de
esa hora; si lo que pagó pasa del anticipo de esa hora (la otra se cobraba completa), `appointments.price` sube a lo pagado, sin pasar del
total: no se le vuelve a pedir algo que ya pagó.

### 5.3 El saldo es un cobro aparte

- Un enlace del saldo **no** lleva `booking_id` (ese campo es «el pago que confirma la cita», y un segundo pago se trata como
  repetido). Lleva `payment_links.balance_for` = la cita, y `kind = balance`.
- «Ya lo pagó aquí» crea **la misma fila**, ya pagada, con `provider = manual`, sin URL ni cuenta de cobro, `payment_method` =
  el medio elegido. Así el dinero se cuenta, se lista, se exporta y se deshace con las reglas de siempre, sin una segunda contabilidad.
- `payment_account_id` pasa a aceptar null (solo `manual`). Nada que consulte la pasarela toca un `manual`.
- El valor de «Ya lo pagó aquí» no pasa de lo que falta. La pantalla manda un `client_id`: dos toques son un solo pago. No escribe en el
  chat ni avisa al equipo (lo registró una persona del equipo); queda en la auditoría.
- `ApplyBalancePayment` es el trabajo que corre cuando entra o se devuelve un pago del saldo, con `AgendaLock::hold`. La cuenta la hace
  `Bookings\Balance\BalanceBook`, lo **único** que escribe `balance_due`, `balance_paid` y `balance_waived`: recalcula desde los enlaces
  del saldo que están pagados (no suma a ciegas, repetirlo no hace nada) con la fila de la cita bloqueada, cierra el enlace que ya no cobra
  lo que falta y avisa de lo que sobra. Cancelar, marcar, registrar, deshacer y perdonar la llaman ahí mismo, sin esperar la cola.
- **El enlace que se cierra** se desactiva en la pasarela y aquí queda vencido, no anulado: la revisión periódica todavía encuentra un
  pago que venía en camino. Uno que la pasarela ya está procesando no se toca, y mientras tanto no se crea otro ni se perdona el saldo.
- **Pagó el saldo dos veces** (el enlace y en el negocio): lo que pasa de `balance_due` es un pago repetido y se avisa como hoy
  (`ReportDuplicatePayment`), para devolverlo. Primero cuenta lo que se pagó en el negocio: lo de la pasarela es lo que se puede devolver.
  Si sobra todo, el pago no cuenta (`counts_in` null); si sobra una parte, `paid_amount` es lo que contó y `received_amount`, lo que
  llegó. Queda «por revisar» en «Cobros». Lo mismo si llega el pago de una cita que ya se canceló.
- **«No cobrar lo que falta»** suma lo perdonado en `appointments.balance_waived`: sin guardarlo, la siguiente cuenta lo volvería a cobrar.
- **Anulan o devuelven el saldo en la pasarela:** vuelve a `balance_due` si la cita sigue activa o cumplida; la cita **no** se cancela
  (eso solo pasa si devuelven el anticipo, como hoy).

### 5.4 Cancelar y devolver

`RefundPolicy` no cambia de regla: devuelve o no según la anticipación del servicio. Cambia **cuánto**: `price` + `balance_paid`.

- Al cancelar, `balance_due` queda en 0 y se cierra el enlace del saldo.
- **Cuando cancela el equipo, «¿Le devuelves el pago?» tiene tres respuestas** (0.85.0): «Sí, todo» (ya elegida), «Sí, una parte» y «No».
  - **Por qué:** es el caso más común de una penalidad (la persona llama tarde y el equipo cancela desde el panel). Antes solo se podía
    decir sí o no, y a la persona se le prometía todo.
  - Con una parte se escribe cuánto y el diálogo dice con cuánto se queda el negocio. No se acepta 0 ni más de lo que queda; escribir todo
    es lo mismo que «Sí, todo».
  - Lo acordado se guarda en la cita: `appointments.refund_agreed`, lo que se le devuelve **en total**, contando lo que ya se le hubiera
    devuelto. Null es todo. Solo lo decide el equipo: ni la página del cliente ni el agente con IA lo ofrecen, ni el servidor lo acepta de ellos.
  - **Desde ahí todos dicen lo mismo** (`RefundPolicy::pending`: lo acordado menos lo que ya salió): el mensaje y el correo de la
    cancelación, su página y el agente («Te devolvemos $60.000 de $80.000»), el aviso al equipo, «Por devolver» y «Cobros». Con varios
    pagos, la ficha y «Cobros» dicen cuánto sale de cada uno; un pago del que no sale nada no aparece en «Por devolver».
  - La pantalla manda lo que veía (`expected`). Si entró otro pago mientras tanto, la cita no se cancela y dice cuánto pagó ahora.
  - **Se cierra sola** cuando la pasarela avisa que salió lo acordado, por el pago que sea; lo que se queda el negocio sigue en sus ventas.
    Si avisa más de lo acordado, vale lo que diga la pasarela. Lo pagado en el negocio no lo avisa nadie: se anota con «Ya la devolví».
- «Ya la devolví» marca la cita y, una por una, las filas pagadas. Desde la 0.85.0 pregunta cuánto se devolvió:
  - **Por qué:** toda devolución se anotaba completa. Si el negocio se quedaba con una penalidad, esa parte desaparecía de sus ventas.
  - **Todo** viene elegido y no hay que escribir nada. Si al cancelarla se acordó una parte, viene elegido **lo acordado** (o lo que falta
    de eso) y se puede cambiar por todo, por otra parte o, si ya salió algo, por nada más. Con **una parte** se escribe cuánto, y el diálogo
    dice cuánto se queda el negocio y que eso sigue en sus ventas. No se acepta 0, más de lo que queda ni algo que no sea un valor.
  - **De dónde sale** (`Bookings\Holds\RefundAppointment`): primero de los pagos del saldo, del último al primero, y de último del que
    reservó la cita. El que se devuelve entero queda `refunded`; el que se devuelve a medias sigue `paid` por lo que se quedó el negocio
    (`ReversePaymentLink::part`, `refunded_amount`). Con varios pagos, el diálogo dice cuánto devolver por cada uno.
  - **Cómo queda la cita:** `payment_status = paid` con `refunded_amount` (lo devuelto a medias de los pagos que siguen recibidos), igual que
    con una devolución a medias que avisa la pasarela. Cuánto se devolvió en total, contando los pagos devueltos enteros, lo dice
    `RefundPolicy::returned`. No hay un estado nuevo: una cita cancelada, pagada y con algo devuelto se lee «Devuelto en parte». Sale de
    «Por devolver» en la agenda y en «Cobros». Queda `refunded` cuando no queda nada, o si el pago que la reservó ya se devolvió y lo que
    queda es del saldo. Una cita cumplida a la que se le devuelve parte del saldo no lo vuelve a deber (`balance_waived`).
  - **Devolver algo más después:** se anota otra vez, por lo que quede, hasta completar lo que pagó.
  - **Ya salió una parte** (la pasarela avisó antes, lo más común con Mercado Pago): el botón dice «Cerrar la devolución» y pregunta qué pasa
    con lo que queda, sin elegir por la persona: «Me quedo con ellos» (`keep`), «También se los devolví» o «Le devolví una parte».
  - **Nada se descuenta dos veces.** La pantalla manda lo que quedaba al abrirla (`expected`). Si ya bajó justo en lo que se anota (doble
    toque, otra persona, el aviso de la pasarela), solo se cierra; si cambió de otra forma, no se guarda nada y dice en qué va. Y el aviso
    que llega después con esa misma devolución no la resta otra vez (`ReversePaymentLink::partly`). Todo va con la agenda, la cita y cada
    cobro bloqueados.
  - Un pago del saldo que llegó con de más se resuelve primero en «Cobros»: lo que sobra no es de la cita.
  - Solo se anota. El dinero lo devuelve una persona por donde entró y el hub **nunca** se lo pide a la pasarela. Lo marcan el dueño y los
    administradores; queda en la auditoría cuánto se devolvió y cuánto se quedó el negocio.
  - Un pago que se quedó sin hora (`bookings/holds/{hold}/refunded`) se devuelve completo: no hubo cita ni penalidad.
- Si la pasarela avisa solo la devolución del anticipo y el saldo se pagó con otro enlace, la cita sigue en `refund_due` hasta que se
  devuelvan los dos; el aviso dice cuál falta.
- **Devuelven una parte (0.84.0):** la cita sigue y no vuelve a deber: ese pago cubre lo mismo y `appointments.refunded_amount` guarda lo
  devuelto, que se resta de lo que haya que devolverle si después se cancela. Si a ese pago le sobraba algo, lo devuelto sale primero de
  lo que sobraba.
- **No asistió:** el anticipo se queda, el saldo pasa a 0.
- **Devuelven el anticipo de una cita que ya se atendió:** queda devuelta y lo que pagó del saldo se queda (el servicio se prestó); si
  también se quiere devolver, lo decide una persona. Una cita futura se cancela, como hoy, y espera lo del saldo.
- **El cliente puede pagar lo que falta** hasta 30 días después de la cita (`BalanceBook::payable`); el equipo, sin plazo
  (`BalanceBook::chargeable`).

### 5.5 El dinero

- El anticipo cuenta como hoy (`counts_in = lead` si el lead nació de la cita; si no, `charge`).
- El saldo sigue al anticipo: si el anticipo contó en un lead, el saldo suma en ese lead; si no, cuenta aparte.
- El lead sigue naciendo con lo que cobra el enlace del anticipo, no con el total. `SettlePaymentLink::win` deja el mayor entre el
  valor del lead y lo pagado: con el total puesto desde el comienzo, los $80.000 contarían como vendidos al entrar $24.000. Al pagarse
  el saldo, el valor del lead sube solo a lo pagado (la suma de sus enlaces). Su ficha muestra «Falta por cobrar $56.000».
- **Cada pago suma el día en que entra (0.85.0, decisión del dueño).** Si el saldo se paga el mes siguiente, cuenta en ese mes y el
  mes en que se ganó no cambia. Vale para cualquier lead que gane un pago, no solo los de la agenda (`leads.won_by_payment`,
  modulos.md M18 «Cuánto vende un lead ganado»). Antes subía en el mes en que se había ganado.
- «Dinero generado»: módulo `bookings`, igual que el anticipo, y de quien consiguió la reserva (el agente o el equipo): quién cobró
  después el saldo no lo cambia. Si contaron aparte (sin lead), son dos cobros en la cantidad y una sola vez en el dinero.
- Un cobro de otra cosa que se haga después en el chat ya no se pega al lead de una cita que solo pagó su anticipo.
- Conversiones a Meta, Google y TikTok: el anticipo se reporta como hoy, con lo pagado. El saldo **no** manda otra compra
  (`reportCharge` se salta `kind = balance`): sería la misma persona comprando dos veces.
- Revisar uno por uno los lectores de `payment_links` por `booking_id` (Resultados de la agenda, `MoneyGenerated::listSales`,
  borrado y exportación de datos, `igr:bookings:holds`): el saldo se encuentra por `balance_for`.

### 5.6 Permisos

Cobrar el saldo y «Ya lo pagó aquí»: quien puede ver esa cita y responder chats. «No cobrar lo que falta» y deshacer pasadas 24 horas:
`manageServices`.

## 6. Datos

Migraciones nuevas (rango `2027_10_26_82NNNN`), todas agregan columnas con valor de fábrica y tienen `down`:

| Tabla | Columnas |
|---|---|
| `booking_services` | `deposit_type` (`full` \| `percent` \| `fixed`, `full`), `deposit_value` decimal(18,2) null |
| `booking_holds` | `total` decimal(18,2) null |
| `appointments` | `total` decimal(18,2) null, `balance_due` decimal(18,2) 0, `balance_paid` decimal(18,2) 0, `balance_waived` decimal(18,2) 0; índice (`workspace_id`, `balance_due`) |
| `payment_links` | `balance_for` char(26) null, índice (`balance_for`, `status`), `payment_account_id` acepta null, `note` text null, cifrada (texto libre del equipo, 255 caracteres como máximo) |

`payment_links.kind` suma `balance`; `provider` suma `manual`.

## 7. API

| Ruta | Qué hace |
|---|---|
| `POST bookings/services` y `PATCH bookings/services/{id}` | aceptan `deposit_type` y `deposit_value`; la respuesta trae `deposit: {type, value, amount, balance, above_price}` |
| `GET bookings/appointments` | cada cita trae `balance` (`{total, reserved, paid, due, waived, currency}`, null sin anticipo); `payment=balance` y `counts.balance` son «Falta por cobrar» |
| `GET bookings/appointments/{id}` | `balance` con el enlace vigente, cada pago y lo que puede hacer quien mira; `refund` con lo que hay que devolver y de qué pagos sale, con cuánto de cada uno; `returnable` (0.85.0) con la cuenta para decidir cuánto devolver, al cancelar o al anotarlo: `{total, returned, left, due, currency, payments}`, los pagos en el orden en que sale el dinero, null si no pagó, no queda nada o ya se atendió. `due` es lo que se le debe: «0.00» si sigue en pie |
| `POST …/appointments/{id}/cancel` | `reason`, `refund` (si se le devuelve; sin él, sí) y, desde la 0.85.0, `refund_amount` (solo una parte; sin él, todo) con `expected` (`returnable.left`). Si pagó otra cosa mientras tanto, 422 en `status` y no se cancela |
| `POST …/appointments/{id}/refunded` | «Ya la devolví»: `amount` (0.85.0, cuánto se devolvió; sin él, lo acordado al cancelar o todo lo que queda), `expected` (lo que quedaba al abrirla, `returnable.left`) y `keep` (no se devuelve más) |
| `GET bookings/metrics` | `payments.collected` suma las dos partes; `payments.due` es «Por cobrar» |
| `POST …/appointments/{id}/balance-link` | crea o devuelve el enlace vigente del saldo; `send: true` (con `client_id`) lo manda por el chat |
| `POST …/appointments/{id}/balance-paid` | «Ya lo pagó aquí»: `amount`, `method` (`cash`, `transfer`, `card_reader`, `other`), `note`, `client_id` |
| `DELETE …/appointments/{id}/balance-paid/{link}` | deshacer |
| `POST …/appointments/{id}/waive-balance` | «No cobrar lo que falta»: `reason` |
| `POST /cita/{token}/saldo` | el cliente paga lo que falta (con tope por IP y por cita) |

La API pública (`appointments`) suma `total`, `paid`, `balance_due` y `currency` (`paid` y `balance_due`, null si la cita no se cobró por
la agenda). Los webhooks `appointment.*` suman lo mismo, pero lo pagado va en `paid_amount`: `paid` ya existía en `appointment.booked` y
dice sí o no. `GET payments/links` suma `extra_amount`, lo que llegó de más por el saldo.

## 8. Contrato de eventos (v23)

`appointment.booked` suma `total` y `balance_due` (opcionales; sin anticipo no van). `payment_link.paid` y `.expired` aceptan
`kind = balance` y `provider = manual`. Sin cambios en el plugin.

## 9. Pruebas que no pueden faltar

- Porcentaje y valor fijo con COP y USD, redondeo, precio que baja después, servicio sin precio.
- Los servicios de la 0.79.0 (`payment_mode = before`) cobran todo después de migrar.
- Las dos cifras en la página, el chat de WhatsApp, el agente (sin inventar ninguna), los correos y la cita.
- Pago tardío, cambio de hora y pago que se muda, con anticipo.
- Saldo con enlace, en el negocio, en dos partes, dos veces, deshecho; dos personas a la vez.
- Cancelar con todo pagado, con solo el anticipo, con el saldo en proceso; devoluciones por separado.
- Devolver una parte (0.85.0): con el precio completo, con anticipo y con el saldo en dos pagos; repetida, dos personas a la vez, y el aviso
  de la pasarela antes y después. Las ventas, el lead, «Cobros», la cita y lo que lee el cliente dicen lo mismo.
- Acordar una parte al cancelar (0.85.0): todo lo que se dice después, el cierre solo con el aviso de la pasarela (justo, de más y por
  partes), lo que ya se había devuelto antes, un pago que entra mientras se decide y que nadie más que el equipo pueda hacerlo.
- Las ventas del mes: anticipo + saldo = total, una sola vez y cada uno en su fecha, en el lead, en «Cobros», en el Inicio y en el
  informe.
- Borrar a la persona: las filas del saldo y las manuales quedan sin sus datos.
- Un negocio no ve ni toca el saldo de otro (`tests/Tenancy`).

## 10. Grupos de trabajo

1. **Base** (primero, solo): migraciones, `DepositAmount`, `BookingDecision`, `BookingService`, `HoldSlot`, `PaidAppointment`,
   `ApplyBalancePayment`, `RefundPolicy`, contrato v23.
2. **Cliente:** página, `/cita`, correos, mensajes del chat y herramientas del agente.
3. **Equipo:** formulario del servicio, ficha, agenda, Cobros, resultados, API pública y webhooks.

## 11. Fuera de esta versión

- Cobrar el saldo solo, con la tarjeta guardada.
- Saldo en cuotas o con fechas propias.
- Poner lo que falta en el evento del calendario (Outlook le avisaría al cliente cada vez que cambie).
- Un recordatorio aparte para el saldo: el dueño puede hacerlo con una automatización por «Se venció un cobro sin pagar».
