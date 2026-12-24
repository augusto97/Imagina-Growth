# Para la agencia (0.94.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.94.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.94.0 |
|---|---|---|
| **Una mejora para todos** | El agente o una automatización se copian; después cada copia va por su lado | Se mejora una vez y se lleva a todos, viendo qué cambia en cada cliente |
| **Lo que el cliente ajustó** | No se sabe quién cambió qué | Nunca se pisa: se muestra y se pregunta |
| **«¿Me la apruebas?»** | Una captura por WhatsApp y un «dale» que se pierde | Un enlace: la ve como va a salir, la aprueba o pide un cambio, y queda guardado |
| **¿Sirvió el anuncio?** | Cuánto se gastó y cuántos escribieron | Cuánto costó cada cita y cada persona que **sí llegó**, por anuncio |
| **¿Cuánto gano?** | En una hoja aparte | El precio de cada cliente, lo que cuesta y lo que queda, en el panel |

**Reglas de todas:** un cliente nunca ve a otro ni ve lo que gana la agencia. Todo lo que la agencia hace en un cliente queda en su registro de actividad. Las aprobaciones y el costo por cita sirven igual a un negocio sin agencia.

## 2. Mejorar una vez y llevarlo a todos

- **Agencia → Plantillas → «Llevar a mis clientes».** Se elige qué (el agente, una automatización, un grupo, una plantilla de mensaje, un popup o un kit) y a quién. Antes de tocar nada, una tabla con cada cliente:
  - **Se actualiza:** está como la agencia la dejó la última vez.
  - **El cliente la cambió:** muestra qué cambió él y qué trae la mejora. Se elige: dejar lo suyo y sumar lo nuevo, dejarla como está, o poner la nueva (la de antes se guarda).
  - **No la tiene:** se ofrece agregarla.
- **Qué cambia, en palabras:** «Se agrega 1 pregunta frecuente · Cambia el saludo · Se quita el cupón del segundo mensaje». Es la misma explicación para todos y en cada cliente se ve el antes y el después.
- **Lo que es de cada negocio no viaja nunca:** la ficha, los precios, los horarios, los teléfonos, los enlaces, su equipo, sus archivos y lo que el agente aprendió ahí (la regla de `PortableAgent`).
- **Llega como borrador.** Con «Publicarla en los que están igual» sale de una vez donde nadie cambió nada. Una automatización prendida sigue prendida con su versión de antes hasta que se publique la nueva; una plantilla de WhatsApp nueva espera a Meta.
- **Deshacer** en un cliente o en todos, durante siete días.
- **En el panel:** «3 clientes tienen una versión anterior de Recordatorio de cita», con el botón para ponerlos al día. A los que la cambiaron a propósito se les puede decir **«Que siga por su lado»** y no vuelve a preguntar.
- Se hace en segundo plano, cliente por cliente: si uno falla, los demás siguen y se dice cuál y por qué.

## 3. Que el cliente la apruebe con un enlace

- **En la revisión de una campaña, «Pedir aprobación».** Se elige a quién: alguien del equipo del cliente, o un nombre con su WhatsApp o su correo. También **varias a la vez**: «Las 4 campañas de enero», en un solo enlace.
- **Lo que ve, sin cuenta:** el mensaje tal como va a llegar, a cuántas personas, qué día y a qué hora, y cuánto cuesta. Con la marca de la agencia. Dos botones: **Aprobar** y **Pedir un cambio**, con un comentario.
- **Aprobar es aprobar eso.** Si después cambian el mensaje, las personas, la fecha o el cupón, la aprobación deja de valer y se pide otra vez, mostrando qué cambió.
- **Al aprobarla** sale sola en su fecha, o le avisa a la agencia para que la programe: se elige al pedirla.
- **Sin respuesta,** un recordatorio el día antes. Si llega la hora y nadie aprobó, **no sale** y se avisa. Nunca sale por silencio.
- Queda quién la aprobó, cuándo y qué vio exactamente. El enlace vence con la fecha de la campaña y se puede anular.
- No se ve a ninguna persona de la lista: solo cuántas son.
- Se puede exigir siempre: «En este cliente toda campaña necesita aprobación».

### 3.1 Cómo quedó y por qué

- **Quién puede responder.** Sin la regla de «siempre», solo la persona a la que se le pidió: si se eligió a Laura, el sí es de Laura. Con la regla, además los dueños del negocio y quien se elija. **El dueño que entra por la agencia no aprueba por el cliente:** si pudiera, la prueba no probaría nada. Si no
  queda nadie que pueda darla, se le puede pedir a cualquiera, para que el negocio no se quede sin poder enviar.
- **Quien la pide solo la ve.** Tiene el enlace en la mano, lo abre para ver cómo quedó y con un toque aprobaría a nombre del cliente. Si en ese navegador está abierto el panel con la cuenta de alguien del negocio o de su agencia que no puede responder ese pedido, la página se ve completa y sin botones, y dice quién responde; mandar
  el formulario por otro lado tampoco sirve. A quien se le pidió responde igual con su panel abierto y queda con su cuenta, también si se la mandaron como a alguien sin cuenta: se le reconoce por su correo o su nombre. **No es un candado:** en una ventana privada se puede, y en el dominio propio del negocio
  no se ve la sesión del panel. Por eso siempre queda desde dónde se respondió, y a quien necesite más que eso le conviene pedírsela a alguien con cuenta, que responde en la app.
- **Aprobar de verdad.** Abrir el enlace no cambia nada; hay que tocar «Aprobar», y vale solo para lo que esa persona tenía en la pantalla (su huella viaja con el botón). A los programas que visitan los enlaces (la vista previa de WhatsApp, el antivirus del correo) se les da una portada sin el contenido.
- **Qué se aprueba.** El mensaje ya armado, el asunto, las versiones, por dónde sale, a quién, cuándo —con hasta cuándo, los límites por día y el ritmo por tandas (0.93.0)—, el cupón y el mensaje para quien se quede sin cupón. No cuentan el nombre interno, cuántas personas son hoy ni con cuántos chats esperando
  se detiene: eso solo la hace salir más despacio.
- **Una campaña por tandas** dice también cuándo termina, con la misma cuenta que ve el equipo. Cambiarle el ritmo a una aprobada que todavía no sale pide otra aprobación, y la ventana lo dice antes de guardar. Cuando ya va saliendo, el ritmo lo lleva el equipo: es quien contesta los chats, y no cambia
  lo que dice el mensaje ni a quién le llega.
- **Un grupo que creció.** Vuelve a preguntar si al salir hay más de una cuarta parte y más de 50 personas por encima de las que se aprobaron, o si cuesta esa parte más. Con menos no vale la pena detenerla; con menos personas, tampoco. Se dice con las dos cifras: «Laura aprobó unas 1.200 personas y ahora son
  unas 2.600».
- **La hora.** Se puede responder hasta dos minutos antes. Un solo recordatorio, el día antes y de 8:00 a 20:00 del negocio, y solo si se pidió con más de dos horas de anticipación a esa hora; si no alcanza a haberlo, se dice al pedirla. Sin fecha, el enlace dura 30 días. Las que vencen casi juntas van en el
  mismo recordatorio.
- **Por WhatsApp no sale nada del negocio.** El mensaje listo lo manda quien la pide, desde su propio WhatsApp: es quien conoce al cliente, no gasta un mensaje pagado ni necesita que Meta apruebe una plantilla. Por correo sí escribe la plataforma, y si el cliente contesta ese correo le llega a quien la pidió.
- **Meta y el cliente a la vez.** Una campaña de WhatsApp espera las dos cosas y sale cuando están. Si Meta contesta después de la fecha que se aprobó, no sale en otra: se pide de nuevo.
- **Varias en un enlace** (hasta 20): cada una se revisa igual que si fuera sola; las que no se pueden pedir quedan por fuera, con su motivo. Aprobar dos y pedir un cambio en otra es normal: cada una sigue su camino.
- **Si la app frena una ya aprobada** (se apagó el canal, se acabó el cupo), lo sabe quien la pidió, no quien aprobó: ya hizo lo suyo. Se arregla y se programa sin volver a pedirla, mientras no cambie.
- **Quien aprobó no puede echarse atrás desde el enlace:** la campaña pudo haber empezado. Se lo dice a quien se la pidió, que la puede pausar o cancelar.
- **Lo que ya estaba listo antes de prender la regla** sale como estaba. Prenderla no detiene nada, y lo dice.
- **La regla vive en Privacidad y consentimiento → Reglas de envío,** con las demás reglas de lo que puede salir, y no en los ajustes de la agencia: es del negocio, la ve su dueño y sirve también a quien no tiene agencia.
- **«Dejarla para aprobación», de «Para hoy» (0.89.0), pasó a llamarse «Dejársela a quien administra».** Era pasarle un arreglo a un compañero. Con dos cosas distintas llamadas igual, nadie sabría qué le pidieron.

## 4. Cuánto costó cada cita, y cada persona que llegó

- En **Anuncios y conversiones → Del anuncio a la venta**, por campaña y por anuncio: lo que se gastó, cuántos escribieron o dejaron sus datos, cuántas **citas** salieron de ahí, cuántas personas **llegaron**, lo que vendieron, y **cuánto costó cada una**.
- **De qué anuncio vino cada cita:** el último anuncio que trajo a esa persona antes de agendar, dentro de la ventana de atribución de siempre: el chat que abrió desde un anuncio, el formulario del anuncio o la visita a la web. Cada cita cuenta una vez, en un solo anuncio.
- **«Llegó» lo dice una persona** cuando marca la cita como cumplida. Las que nadie marcó no cuentan como si hubieran llegado, y arriba sale «12 citas sin marcar», con una lista para marcarlas en un minuto.
- **Dice la verdad con pocos datos:** con menos de tres citas muestra las citas y no el costo de cada una. Lo que no se sabe de dónde vino queda en su fila, con qué hacer para saberlo.
- **La conclusión arriba, en una frase:** «“Valoración gratis” trae cada persona que llega por $18.000; “Promo enero”, por $61.000». Si con eso conviene mover el dinero, es una recomendación más.
- Entra en el reporte mensual y en el panel de la agencia, por cliente.
- Vale para los anuncios de Meta, Google, TikTok y LinkedIn cuyo gasto ya se trae.

**Cómo quedó:** «Citas» son las agendadas en el periodo, sin las canceladas. Una «no asistió» que puso la app sola cuenta como sin marcar: cobrarle al anuncio a alguien que sí fue sería mentir. Al marcar varias, lo que se le escribe al cliente espera 5 minutos
y a las de hace más de 7 días no se les escribe, salvo que lo pidan. Las definiciones, en `inteligencia.md` §1.9.

## 5. Cuánto gana la agencia

- **En la ficha de cada cliente, «Lo que le cobras»:** el valor, la moneda, cada cuánto y qué día. La app pone al lado **lo que te cuesta** ese cliente en el plan de agencia y **lo que te queda**.
- **Arriba del panel:** lo que entra en el mes, lo que cuesta y lo que queda, por moneda, y cuántos clientes no tienen precio puesto.
- **«Hoy te toca cobrarle a…»:** un aviso el día que se eligió, con el valor, para no olvidarlo.
- **Solo lo ve quien es dueño de la agencia.** Ni el cliente, ni su equipo, ni los demás de la agencia, ni el soporte de la plataforma cuando entra a un negocio.
- La app no le cobra a nadie por esto. Es la cuenta de la agencia, para decidir.

**Cómo quedó:**

- **Lo de arriba es una frase** dentro de la tarjeta de las cifras del mes, y no otra franja: «Te quedan $1.200.000 este mes», y de qué sale.
- **No existe un cliente «pausado» en la app:** es «Dejar de cobrarle», y cuenta hasta ese día. Un valor de 0 es «No le cobras».
- **El costo se reparte entre todos los clientes abiertos,** tengan precio o no, y suma la IA por consumo del mes anterior, que es la que entra en la factura.
- **Al cambiar un precio cuyo cobro de este mes ya pasó,** la app pregunta si vale también para este mes; si no, el mes queda como estaba.
- **El asistente no contesta lo que gana la agencia,** tampoco al dueño: lo lleva a la pantalla. Así ninguna conversación guardada lo tiene.

## 6. Lo que no entra

- **Cobrarles a los clientes de la agencia desde aquí** y repartir el dinero. Este es el primer paso; el siguiente, si las agencias lo usan.
- **Una tienda de plantillas** entre agencias.
- **Aprobar automatizaciones y respuestas del agente** con el enlace: el agente ya tiene su revisión (0.22.0).
- **Repartir una cita entre varios anuncios.**

## 7. Datos

| Tabla | Para qué |
|---|---|
| `agency_template_versions` | Cada versión de una plantilla de la agencia, con lo que cambió en palabras |
| `agency_installs` (`agi_`) | Qué versión tiene cada cliente, de qué pieza es y la huella de como quedó, para saber si la cambiaron |
| `agency_rollouts` (`aro_`) | Una mejora que se llevó: a quién, qué pasó en cada uno y lo de antes, para deshacer |
| `approval_requests` (`apq_`) | A quién se le pidió, por dónde, hasta cuándo sirve su enlace y qué pasa al aprobar |
| `approval_items` (`aqi_`) | Cada campaña de ese pedido: la copia de lo que esa persona vio y su huella, su respuesta, su comentario y qué pasó después. Va aparte porque en un mismo enlace una se aprueba, otra vuelve con un cambio y otra vence |
| `agency_client_prices` | Lo que la agencia le cobra a cada cliente |

- Las copias que ya existen no se enlazan solas: la primera vez, la app compara y dice cuáles son iguales a la plantilla.
- El nombre y el contacto de quien aprueba van cifrados y se borran con la campaña. El contacto, además, a los 90 días de vencer el enlace; la prueba dura lo que los mensajes (`cumplimiento.md` §10.19).
- La atribución de una cita no guarda nada nuevo: se calcula con lo que ya hay, en la caché de los tableros.

## 8. Quién construye qué

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | Mejorar una vez y llevarlo a todos (§2) | `9401xx` | `agency-rollout.json` |
| **B** | Aprobar con un enlace (§3) | `9402xx` | `approvals.json` |
| **C** | Cuánto costó cada cita (§4) y cuánto gana la agencia (§5) | `9403xx` | `ad-visits.json` |

### Parte A: lo que se construyó

- **La página** (`/w/…/agencia/plantillas/{plantilla}`, `features/agency-rollout`), de arriba a abajo: el envío en curso o con algo pendiente, la mejora por guardar, las copias de antes que son iguales, «Qué cambia», la tabla de clientes con «Llevar a N clientes» y lo que ya se llevó. Se llega desde cada plantilla y cada kit, desde el editor de la propia pieza, desde el aviso de Agencia → Clientes y desde la ficha de cada cliente.
- **El motor** (`app/Domain/Agency/Rollout`): cada pieza se parte en trozos con nombre (un paso, una pregunta, el saludo), se compara la versión que el cliente recibió, la que tiene hoy y la nueva, y se arma cómo quedaría. Los seis tipos de pieza y los kits pasan por lo mismo; `Pieces\*` sabe cómo se pone, se publica y se devuelve cada uno.
- **Lo propio de cada negocio** (`Portable\AgentTravel`, `OwnData` y `OwnAmounts`): qué viaja y qué no, con sus pruebas (`docs/cumplimiento.md` §10.20).

**Lo que se decidió al construir**

- **La ficha del agente deja de viajar**, también en los kits y al copiar: el diseño lo pide, y antes sí salía. Lo mismo las páginas de un popup y lo que cada negocio descuenta, regala o cobra.
- **Cuándo responde el agente, su seguimiento, el descuento, si una persona aprueba antes y los permisos** no los cambia una mejora: deciden quién le escribe a alguien o cuestan dinero. Los permisos solo viajan con una copia nueva, y nunca más sueltos de lo que ese cliente ya tenía.
- **Un grupo, un mensaje o una ventana no tienen borrador.** Si nadie los usa, cambian de una vez; si están en uso, la mejora queda «Por publicar» del lado de la agencia y en la cuenta del cliente no cambia nada hasta que alguien la publique. Si trae algo que ese negocio no tiene (un enlace, un precio), publicarla no la pone a medias: la suya sigue saliendo como estaba, se dice qué falta y el cambio se hace desde su cuenta.
- **A Meta no se manda nada incompleto:** un WhatsApp con «[enlace]» no pasa a revisión, porque Meta no deja corregirlo mientras lo revisa. Vale también al enviarlo a mano desde el editor.
- **Con cambios a medias de su equipo,** la mejora se suma a ese borrador y la agencia no lo publica: saldría algo que su equipo no ha terminado.
- **Un paso nuevo que cuesta dinero** (cupón, puntos o saldo) no se publica solo, ni en los que están igual: llega sin valor y alguien lo pone.
- **Las campañas se llevan mientras son borrador.** Con fecha o ya enviada, sale «No se puede» y por qué.
- **Una pieza que se parece nunca se une ni se duplica sola.** Si es igual a alguna versión de la plantilla, se propone; si solo se llama igual, se señala en ese cliente y ahí se decide. Al unirla, lo que tiene distinto cuenta como del cliente.
- **La que el cliente borró no se le vuelve a poner** al actualizar ni con un kit: solo si alguien lo marca. Y deshacer la deja otra vez como borrada.
- **Dos mejoras seguidas sin publicar se deshacen juntas:** en la cuenta del cliente hay un solo borrador.
- **Lo que ya llegó y espera a que lo publiquen no cuenta como versión anterior** en los avisos.
- **Se guarda una mejora desde cualquier cliente que tenga la última versión.** Desde uno atrasado se perdería lo que ya se había mejorado en los demás.
- **Copiar entre clientes** también deja la pieza en las plantillas: así se sabe de dónde salió y se le puede llevar lo que siga. «Aplicar a clientes» pasó a ser «Llevar a mis clientes».
- **El nombre de un cliente en Agencia → Clientes abre su ficha**, con lo que tiene de la agencia; la parte C agrega ahí «Lo que le cobras». «Entrar» sigue en cada fila y en el pie de la ficha.
- **El aviso del editor** («¿Lo llevas también a tus otros 12 clientes?») sale cuando la pieza tiene algo que su plantilla todavía no, o cuando se acaba de guardar una que no está en ninguna. Al cerrarlo no insiste con lo mismo. En el agente cuenta lo publicado, no el borrador.
