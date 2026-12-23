# Paquetes de sesiones: comprar varias y agendarlas después (0.83.0)

Continúa `docs/diseno/acciones-chat-citas-pago.md` §18.1 y `anticipos-citas.md` (0.82.0). Para cualquier negocio que venda varias
sesiones juntas: 10 clases, 4 masajes, 6 horas de asesoría, 5 lavados, 8 terapias.

## 1. Qué es

La persona compra un paquete una vez y agenda cada sesión cuando quiera. Cada cita descuenta una; si cancela a tiempo, vuelve. Ve
cuántas le quedan en su enlace personal y el agente se lo dice cuando pregunta.

**Nada se enciende solo.** Sin paquetes creados, no cambia ninguna pantalla.

## 2. Lo que configura el dueño

Agenda → **Paquetes** (pestaña nueva junto a Servicios):

| Campo | Regla |
|---|---|
| Nombre | «10 clases de yoga» |
| Servicios | Uno o varios. Cada cita de cualquiera de ellos descuenta una sesión |
| Sesiones | 2 a 200 |
| Precio | Mayor que cero. Debajo: «$45.000 por sesión (ahorra $5.000 frente a agendarla suelta)», si el servicio tiene precio |
| Vence | «No vence», 30, 60, 90, 180 o 365 días desde la compra. Vence al final de ese día, en la hora del negocio |
| Citas después de que vence | «No» (de fábrica) o «Sí»: si la hora de la cita puede ser después del vencimiento, agendada antes |
| Si cancela | «Recupera la sesión si cancela con al menos [N] horas» (24 de fábrica) o «No la recupera» |
| Dónde se ofrece | «Página de reservas», «Chat (el agente y tus asesores)» |
| Cuándo ofrecerlo | Hasta 300 caracteres, lo lee el agente |

Se puede pausar (deja de venderse; lo comprado sigue sirviendo). No se borra si alguien lo compró, o tiene un enlace para comprarlo: se
archiva. Al sacarlo del archivo vuelve **en pausa**: que se venda otra vez lo decide una persona. Hasta 50 sin archivar. **Cambiar un paquete
no cambia lo ya vendido:** cada compra guarda su copia de sesiones, servicios, vencimiento y regla de cancelación.

## 3. Cómo se compra

1. **Con un enlace de pago.** El equipo lo manda desde el chat (Acciones → «Vender un paquete») o desde la ficha; el agente lo ofrece y,
   si el negocio dejó encendido que cobre solo (0.80.0), manda el enlace; si no, se lo pasa a una persona. En la página, la persona lo
   compra ahí. Al pagar, el paquete queda activo y recibe: «Listo, ya tienes 10 clases de yoga. Vencen el 21 de marzo. Agenda la
   primera aquí: …» (su enlace personal).
2. **Registrado a mano.** «Registrar una compra»: persona, paquete, cuánto pagó, medio y fecha. Sirve también para cargar lo que ya
   vendieron antes de usar la plataforma: con «Ya había usado [3]» y la casilla «No contar esta venta» (de fábrica marcada si la fecha
   es anterior a hoy).

La compra es una fila de `payment_links` con `package_purchase_id`; en el negocio, con `provider = manual` (0.82.0). Así el dinero, los
Cobros y las devoluciones usan lo que ya existe. **La que no cuenta como venta («No contar esta venta», o por $0) no crea ningún cobro:**
queda solo la compra, con `counts = false`. Una fila de cobro que no cuenta aparecería en Cobros y en las exportaciones como dinero.

**El enlace (`SellPackage::link`):**
- Pedirlo otra vez para la misma persona da el mismo enlace mientras siga vigente y el paquete no haya cambiado. Si cambió, el viejo se
  cierra y se hace otro.
- **Si paga tarde**, igual recibe lo que compró, con el precio, las sesiones y las reglas del día en que se hizo el enlace: el dinero ya
  entró. Los días de vigencia cuentan desde el pago.
- **Si paga dos enlaces**, los dos paquetes quedan activos y el equipo recibe un aviso para devolver uno. Dos pagos del **mismo** enlace
  son un solo paquete, y el segundo queda en «Por revisar» como cualquier pago repetido.
- No se vende con enlace si está en pausa, sin servicios activos, o la cuenta de cobros falta o es de otra moneda.

**En la página de reservas (`PackagePageController`, `PackagePurchasePage`):**
- Los paquetes salen debajo de los servicios y en la página de cada servicio que incluyen: sesiones, precio, valor por sesión, ahorro si lo
  hay y hasta cuándo sirven. «Comprar» pide los mismos datos de una reserva; con el enlace personal, ninguno. Tiene las mismas defensas
  (sello de tiempo, campo trampa, topes por red y por persona) y uno que no se vende se ve igual que uno que no existe.
- Al pagar vuelve a `/p/{clave}/cita/paquete/{clave de la compra}`, que se actualiza sola y le pregunta a la pasarela si el aviso no ha
  llegado. Dice si falta pagar, está en proceso, quedó pagado, venció o se devolvió.
- **Escribir unos datos no prueba quién es.** Quien compra así no se entera de si esa persona ya es cliente, qué tiene ni por dónde le
  escribimos (solo nombra los datos que puso), y su página no muestra el enlace personal: dice que se lo mandamos y ofrece «Escríbenos por
  WhatsApp» y «Pide tu enlace». El enlace de pago que nació así es solo de quien lo empezó: al equipo, al agente y a quien entra con su
  enlace personal se les hace otro (`PackagePurchase::typed()`), o quien escribió el número vería cuándo lo paga.
- Con el enlace personal, al pagar lleva a «Agendar la primera», solo en el navegador donde compró (una galleta cifrada de 7 días): la
  dirección de la compra pasa por la pasarela y no puede abrir nada suyo.
- **El correo es obligatorio si el negocio no puede escribir primero por WhatsApp.** Con el número oficial solo se responde a quien escribió
  hace menos de 24 horas, y quien compra en la página puede no haber escrito nunca. El aviso de «ya tienes tu paquete» sale, en orden, por el
  chat donde se cobró, el WhatsApp que puede escribir primero, un chat abierto o el correo (`PackageNotifier`).

**A mano (`SellPackage::register`):**
- Se puede registrar la compra de un paquete en pausa o archivado: ya pasó.
- Con una fecha anterior, si se decide que cuente, suma en **ese** día, no gana el lead de hoy y (con más de 48 horas) no dispara
  automatizaciones ni conversiones de anuncios.
- **Sin cobro son sesiones regaladas:** registrar una compra por $0 o que no cuenta es de quien administra la agenda, igual que ajustar
  sesiones. Quien solo vende registra lo que cobró.
- Es una venta del negocio, pero **no** dinero que generó la plataforma (`MoneyGenerated`: sin módulo). La que se pagó con un enlace cuenta
  en Agenda.

## 4. Cómo se usa

- `BookingRules` suma la decisión `payment = package`: la persona tiene un paquete vigente con saldo para ese servicio, **cobre como cobre
  el servicio** (también si no se paga antes). Va antes que «se paga antes» y después de «No lo pagan»: a quien no paga no se le gasta una
  sesión. Solo si sabemos quién es (`chat`, `link`, `team`); con `typed` la página ofrece «¿Tienes un paquete? Pide tu enlace».
- **Ya la pagó, así que no la frenan** la restricción del servicio, que no salga en la página (con su enlace), una cuenta de cobros
  desconectada ni un máximo «una sola vez»; y las sesiones de un paquete tampoco gastan ese máximo. Un máximo **por días** sí la frena: es
  el ritmo que puso el negocio. En el chat se respeta «no se ofrece en el chat», y un servicio apagado no se agenda.
- **Al agendar se descuenta una**, en la misma transacción que crea la cita: si la cita no se puede crear, no se gasta nada. Con dos
  paquetes, primero el que vence antes. Si mientras tanto alguien usó la última, se usa el siguiente y, si no hay, la cita no queda.
- **Una cita de paquete no crea un lead:** la venta ya se hizo, y un lead abierto por cada sesión la contaría otra vez.
- «Agendar sin cobrar» y «No usar el paquete» (el equipo) agendan como si no lo tuviera: no gastan una sesión.
- La hora de la cita puede ser después del vencimiento solo si el dueño lo permite; de fábrica, no: «Tu paquete vence el 21 de marzo.
  Elige una fecha antes.» Tampoco la puede **mover** más allá. El equipo sí la mueve, y para agendarla después usa «Agendar de
  todas formas» (`manageServices`).
- **Cancelar a tiempo la devuelve.** Tarde, no, y se dice **antes** de cancelar. Si cancela el negocio, siempre vuelve (y si el paquete
  ya había vencido, esa sesión se puede usar 30 días más).
- Si el negocio cancela una cita de un paquete que **ya venció**, solo vuelve esa sesión, no las que se perdieron.
- **Mover** la cita no descuenta otra. **No asistió:** se gasta; el equipo la puede devolver, una vez y con un motivo. También la de quien
  canceló tarde. Si después se corrige a «Cumplida», se quita con «Ajustar sesiones»: el libro no se reescribe.
- Un paquete devuelto no recibe sesiones de vuelta.
- Quien no tiene paquete paga como siempre.

**Lo que dice cada lugar:**
- Chat, al confirmar: «Lista tu clase del jueves a las 6:00 p. m. Te quedan 6 de 10.» Al elegir, en el chat y en el formulario de WhatsApp, el
  servicio dice «Con tu paquete». Ni ahí ni en la página salen horas después de su vencimiento; si por eso no queda ninguna, dice hasta
  cuándo sirve.
- Enlace personal: tarjeta «10 clases de yoga · te quedan 6 · vence el 21 de marzo» con «Agendar».
- Página, sin identificarse: «¿Tienes un paquete? Pide tu enlace», solo si alguien tiene uno por usar.
- Correo, confirmación y recordatorio de la cita: la línea «Es la 4 de 10 de tu paquete». En plantillas y mensajes de texto, `cita.paquete`.

**El agente (`PackageAgentTools`), solo si el negocio usa paquetes** (si no, sus herramientas y sus instrucciones quedan idénticas):
- `my_packages`: nombre, total, usadas, disponibles, vencimiento y servicios. No suma ni resta. En el chat de la web, solo los que se
  compraron en ese mismo chat; de los demás no dice nada y ofrece pedir el enlace personal.
- `list_packages`: los que se venden por el chat, con su precio, el valor por sesión, la regla al cancelar y «cuándo ofrecerlo».
- `send_package_link`: el enlace para pagar uno, solo si «El agente puede enviar cobros» está encendido y atiende solo. Usa los topes de
  esos cobros y repite el enlace que ya había. Si está apagado, pasa el chat al equipo con el nombre del paquete. Con paquetes en venta, los
  cobros del agente se pueden encender sin escribir una lista.

**«Acciones» del chat → «Vender un paquete»** (`/paquete`): solo sale si hay alguno en venta por el chat, y manda el enlace por ese chat.

## 5. Lo que ve el equipo

- Ficha de la persona y panel del chat: sus paquetes, con las sesiones usadas y sus fechas.
- «Ajustar sesiones» (+ o −, con motivo; dueño y administradores) y «Cambiar vencimiento». La pantalla manda cuántas veía: si cambiaron
  mientras tanto, no se ajusta a ciegas. Cambiarle la fecha a uno vencido le devuelve lo que se había perdido.
- Agenda → Paquetes → **Vendidos**: quién, cuándo, cuánto queda, vence. Filtros: vigentes, por vencer en 15 días, sin usar, terminados, sin
  pagar y devueltos. CSV solo para quien puede descargar contactos.
- «Vender un paquete» solo ofrece los que están en venta; «Registrar una compra» también los pausados y archivados (lo que ya se había
  vendido). A uno vencido primero se le cambia el vencimiento: por eso no ofrece «Ajustar».
- «Vendido en paquetes» en el resumen de la agenda es una cifra aparte de «Cobrado por citas», y solo sale si hubo ventas.
- Filtros nuevos en Grupos y disparadores en Automatizaciones: «Compró un paquete», «Le queda 1 sesión», «Su paquete vence en N días»,
  «Se terminó su paquete». «Le quedan N» suma todos sus paquetes por usar, y «ya terminó» no cuenta a quien tiene otro vigente. Con eso el
  dueño arma la recompra; no se crea ninguna automatización sola.

## 6. Reglas de fondo

### 6.1 Las sesiones son un libro, no un contador

`package_movements` guarda cada cambio (`purchase`, `use`, `return`, `adjust`, `expire`, `refund`) con cantidad, cita y quién. Lo
disponible se calcula sumando, y `package_purchases.remaining` es una copia para consultar rápido, que solo escribe `PackageLedger`
dentro de un candado por compra.

- **Nunca negativo:** `use` revisa la suma con la fila bloqueada. Dos toques a la vez por la última sesión: uno agenda, el otro recibe
  «Ya usaste todas tus sesiones».
- **Una por cita:** índice único (`appointment_id`, `kind`). Un reintento no descuenta ni devuelve dos veces.
- Vence con `igr:bookings:packages` (cada hora): un movimiento `expire` por lo que quedaba. Un paquete que ya pasó su fecha no sirve aunque
  la tarea no haya corrido. La misma tarea avisa «por vencer» (`package.expiring`) a los 30, 15, 7, 3 y 1 días, una vez por aviso y nunca
  el día de la compra, y retoma un pago o una devolución que la compra no vio.
- **Las cifras salen solo de `PackageFigures`** (`total`, `used`, `available`, `lost`; siempre `total = used + available + lost`) y los textos
  de `PackageTexts`; `PackagePresenter` es la única forma de un paquete y de una compra.
- El orden de los candados: la agenda, la cita, la compra y el cobro.

### 6.2 El dinero

- **Cuenta al vender**, completo y una sola vez, como cualquier cobro. Las citas hechas con paquete llevan `payment_status = package` y
  no suman nada: ni en Resultados de la agenda, ni en el lead, ni en «Por cobrar».
- **Devolver un paquete** lo hace una persona. Propone el valor de lo no usado (precio ÷ sesiones × disponibles, hacia abajo y nunca más de
  lo que el negocio todavía tiene) y deja las disponibles en 0. Si devuelve una parte, la venta queda por lo que se quedó el negocio
  (`paid_amount` baja); si devuelve todo, el cobro queda `refunded` y deja de contar. Con $0 solo cierra el paquete. Si la pasarela avisa una
  devolución completa, hace lo mismo y avisa si quedaban citas agendadas: **no** las cancela solas. Una devolución **parcial** hecha en
  Mercado Pago baja la venta apenas la avisa (0.84.0) y el paquete sigue activo; al devolverlo, se propone solo lo que falta de lo no
  usado. En Wompi no llega como tal: la anota el equipo aquí.
- Una cita de paquete no tiene valor (`price` y `currency` en null) ni «Por cobrar», y no manda dinero en la API ni en los webhooks.
- Un anticipo (0.82.0) no aplica a un paquete: se paga completo.

### 6.3 Unir, borrar y aislar

- `ContactTables` suma las dos tablas para unir contactos: las compras pasan al perfil que queda.
- Borrar a una persona borra sus compras y su libro; el cobro queda sin sus datos, y si le quedaban sesiones pagadas se avisa al equipo
  cuánto hay que devolver, sin decir de quién. Exportarla las trae con cada movimiento.
- Todo por `workspace_id`, con pruebas en `tests/Tenancy`.

## 7. Datos

Migraciones `2027_11_02_83NNNN`:

- `booking_packages`: nombre, `service_ids` JSON, `sessions`, `price`, `valid_days` null, `return_hours` null, `book_after_expiry`, `on_page`,
  `on_chat`, `offer_when`, `active`, `archived_at`.
- `package_purchases`: `package_id`, `contact_id`, `payment_link_id` null, copia de nombre, servicios, sesiones, precio, moneda y reglas
  (`valid_days`, `return_hours`, `book_after_expiry`), `remaining`, `paid_at`, `expires_at`, `status` (`pending` \| `active` \| `used` \| `expired`
  \| `refunded`), `counts` (si suma como venta), `via` (de dónde salió), `method` y `note` (cifrada) de la que se registró a mano,
  `expiring_mark` (el último aviso de «por vencer»), `refunded_amount`, `refunded_at` y `client_id` (repetir el toque no vende otro).
- `package_movements`: `purchase_id`, `kind`, `amount`, `appointment_id` null, `user_id` null, `reason`.
- `appointments.package_purchase_id` y `payment_links.package_purchase_id`, null.

## 8. Contrato de eventos (v24)

`package.purchased`, `package.used`, `package.expiring`, `package.finished` y `package.expired`, sin datos personales.
`appointment.booked` suma `package_id` y `sessions_left`, opcionales. Sin cambios en el plugin. Cada uno sale una vez aunque el trabajo se
repita (`PackageEvents`); `package.finished`, una vez por compra, aunque después le devuelvan una sesión y la vuelva a usar.

## 9. Pruebas que no pueden faltar

- Descontar, devolver, mover, no asistir, cancelar tarde y a tiempo; dos toques por la última sesión.
- Dos paquetes, el que vence antes primero; servicio fuera del paquete; paquete vencido; cita después del vencimiento.
- Cambiar o archivar el paquete no toca lo vendido.
- La venta cuenta una vez y las citas del paquete, cero, en cada lector de ventas.
- `typed` nunca usa el paquete de otra persona.
- El agente dice las cifras de `my_packages` y ninguna otra; sin paquetes, sus instrucciones quedan idénticas.
- La página con los datos de otra persona se ve igual que con los de alguien nuevo; dos toques en «Comprar» son una compra.
- Pago tardío, pago repetido, devolución completa y parcial.
- Unir y borrar personas; aislamiento entre negocios.

## 10. Grupos de trabajo

1. **Base:** migraciones, modelos, `PackageLedger`, `SellPackage`, `BookingRules`, `ScheduleAppointment`, `ChangeAppointment`, eventos.
2. **Cliente y chat:** página, enlace personal, mensajes, correos, herramienta del agente, acción «Vender un paquete».
3. **Equipo:** Agenda → Paquetes, ficha, vendidos, CSV, grupos, automatizaciones, API y webhooks.

## 11. Fuera de esta versión

Compartir un paquete entre varias personas, renovarlo solo cada mes, congelarlo por vacaciones y venderlo como producto de la tienda.
