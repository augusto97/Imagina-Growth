# Acciones en el chat y citas con reglas y pago

> Parte de la hoja de ruta de `docs/estrategia.md` §8. Lee antes `docs/modulos.md` M11 (bandeja), M18 (agenda) y M21,
> `docs/inteligencia.md` §6.7, `docs/cumplimiento.md` §3 a §5 y `hub/CLAUDE.md`. Métrica que mueve: ventas cerradas desde
> conversaciones.
>
> **Estado:** diseño listo para construir, sin código. Escrito sobre la 0.78.0. La versión la asigna quien coordina.
> Las migraciones usan el rango `2027_10_05_…`. Lo marcado **[verificar]** se confirma con una cuenta real antes de
> encenderlo. Las decisiones del dueño están en §19, cada una con la recomendación con la que se diseñó.
>
> Los precios de los textos (como «$80.000») son ejemplos. El precio real lo pone el negocio.

---

## 1. Qué es

Dos funciones que se apoyan una en la otra:

1. **Citas con reglas y pago.** Cada servicio de la agenda dice quién lo puede agendar, cuándo ofrecerlo, cuántas veces
   por persona y si se paga antes. Quien debe pagar elige la hora, el sistema se la **aparta** unos minutos, le da el
   enlace de pago y la confirma sola cuando entra el pago.
2. **Acciones en el chat.** El asesor toca «Acciones» o escribe `/agendar`, `/pedir-datos` o `/cobrar`, y el sistema
   hace la conversación por él: ofrece horarios, agenda, hace preguntas una por una y guarda las respuestas. Al
   terminar, le devuelve el chat con un resumen.

Decisiones de producto:

- **El servidor decide, no la IA.** Quién puede agendar, si paga y cuánto sale siempre de una sola clase
  (`BookingRules`). La usan la página, el chat, el agente, el panel y los formularios de WhatsApp.
- **Nunca se pierde un pago ni se cobra dos veces.** Un pago que llega tarde se convierte en cita o queda a la vista
  como «Pagó y le falta hora». Un pago repetido se avisa para devolverlo.
- **Las acciones funcionan sin IA.** Los pasos son botones, listas o números, con textos fijos. La IA solo ayuda a
  entender una respuesta escrita («mejor el viernes en la tarde») y nunca escribe lo que le llega al cliente.
- **El asesor manda.** Si escribe en el chat, la acción se detiene.

### 1.1 Lo que ya existe y se reutiliza

| Pieza | Dónde | Para qué sirve aquí |
|---|---|---|
| Horarios en el chat | `Bookings/Chat/{ChatSlots,ChatBookingIds,ChatBookingReply}` | Ofrecer y agendar sin IA, con botones o números |
| Agendar y mover | `Bookings/Actions/{BookAppointment,ChangeAppointment}` | Crear la cita, el lead, Meet o Teams y los avisos |
| Enlaces de pago | `Payments/Actions/{CreatePaymentLink,ApplyGatewayPayment,SettlePaymentLink,ReversePaymentLink}` | Mercado Pago y Wompi con la cuenta del negocio |
| Mensaje de servicio sin modelo | `Intelligence/Ai/Agent/Support/AiServiceMessage` | Lo que envía una acción |
| Quién atiende el chat | `ai_hold` y `AgentAttention` | Que la IA no se meta mientras corre la acción |
| Campos propios del contacto | `Contacts/Support/ContactFieldValues` | Guardar las respuestas |
| Grupos evaluados en vivo | `SegmentCompiler` + `CompileContext::forContact` | Saber si alguien es cliente con plan |

### 1.2 Lo que hoy falla y se corrige de paso

- La confirmación que sale por el chat no lleva el enlace de Meet o Teams (`ChatBookingReply::confirmation`).
- El canal de origen queda fijo en `whatsapp` aunque la persona escriba por Instagram, Messenger o la web
  (`ChatBookingReply::bookSlot`).
- El esquema de `appointment.booked` no acepta `location = whatsapp`, y un servicio sí puede tener ese lugar.
- Un pago se pega al lead abierto que sea (`CreatePaymentLink`, `SettlePaymentLink::leadFor`). Una hora de soporte
  pagada daría por ganado el lead de «Página web nueva». En las citas se evita (§8.4).
- Un segundo pago aprobado del mismo enlace se ignora sin avisar (`ApplyGatewayPayment`).

---

## 2. Cómo lo usa cada negocio

Nada de esto viene puesto: la app no trae etiquetas, servicios ni precios de fábrica, y un servicio nuevo es abierto y
gratis. Cada negocio arma lo suyo con las mismas piezas (quién, dónde, cuántas veces, si se paga y quién no lo paga):

| Negocio | Solo para algunas personas | Gratis, con máximo | Se paga antes |
|---|---|---|---|
| Consultorio o clínica | Control para pacientes en tratamiento | Primera valoración, 1 por persona | Consulta particular |
| Gimnasio o academia | Clase para quien tiene membresía | Clase de prueba, 1 por persona | Clase suelta (gratis con membresía) |
| Abogados o contadores | Reunión del cliente con contrato mensual | Primera llamada, 1 por persona | Consulta de una hora |
| Salón de belleza o barbería | Horarios de clientes VIP | — | Servicios largos (gratis para VIP, si quiere) |
| Tienda | Cita privada para VIP | Asesoría por videollamada, 1 cada 90 días | Instalación o clase del producto |
| Agencia o soporte técnico | Soporte del cliente con plan | Asesoría para un proyecto nuevo, 1 por persona | Hora de soporte (gratis con plan) |

La última fila, que es el caso con el que se pidió la función, se desarrolla completa como **ejemplo**. Los textos de la
app, los de la página pública y las preguntas de ejemplo no nombran ningún tipo de negocio.

En ese ejemplo, la agenda queda con **tres servicios**. Es más claro que uno solo con excepciones: cada uno tiene su nombre, su
duración y su regla, y el agente sabe cuál ofrecer.

| | Soporte de tu plan | Asesoría para tu página web | Soporte por horas |
|---|---|---|---|
| Duración | 30 o 60 min (la que use hoy) | 30 min | 60 min |
| Quién puede agendarlo | Solo con la etiqueta «Plan de soporte» | Cualquiera | Cualquiera |
| Dónde se ofrece | Chat y enlace personal. No sale en la página pública | Página y chat | Página y chat |
| Máximo por persona | Sin límite | 1 | Sin límite |
| Pago | No se paga | No se paga | Se paga antes · 30 min para pagar |
| Cuándo ofrecerlo | «Tiene plan de soporte mensual y necesita ayuda.» | «Quiere una página web nueva o rediseñar la que tiene.» | «Compró una licencia o un producto sin soporte, o pregunta por soporte por horas.» |
| Pregunta al agendar | ¿Qué necesitas? | ¿Qué quieres lograr con tu página? | ¿En qué sitio y qué necesitas resolver? |

**Cómo se marca quién tiene plan:** con la etiqueta «Plan de soporte» en el contacto. Se puede poner a mano, por
importación, con una automatización o desde Imagina Base (la sincronización ya escribe etiquetas). También sirve un
grupo de clientes.

### 2.1 Un cliente con plan

> **Carlos:** Hola, necesito ayuda con mi sitio, ¿podemos agendar?
>
> **Agente:** ¡Claro, Carlos! Con tu plan de soporte puedes agendar sin costo. Elige la hora que te sirva:
> `[Mar 5, 9:00 a. m.] [Mar 5, 3:00 p. m.] [Ver otros días]`
>
> *(Carlos toca «Mar 5, 3:00 p. m.»)*
>
> **Sistema:** ¡Listo! Tu cita quedó agendada: Soporte de tu plan, el martes 5 de enero a las 3:00 p. m., en línea por
> Google Meet. Entra por aquí: https://meet.google.com/… Si necesitas cambiarla o cancelarla: https://…/cita/…

### 2.2 Alguien que quiere una página web

> **Diana:** Buenas, quiero hacer la página de mi negocio.
>
> **Agente:** ¡Qué bueno! Tenemos una asesoría gratis de 30 minutos para ver qué necesitas. ¿Qué horario te sirve?
> `[lista de horarios]`

Si Diana ya tuvo su asesoría gratis, `list_booking_services` no la devuelve y el servidor no la deja agendar otra. El
agente sigue la conversación o la pasa a una persona.

### 2.3 Un cliente de una licencia

> **Mario:** Compré la licencia y no la puedo instalar. ¿Me ayudan con una llamada?
>
> **Agente:** Te ayudamos con gusto. Tu licencia no incluye soporte, pero puedes contratar una hora: cuesta $80.000 y se
> paga antes. Elige la hora y te mando el enlace: `[lista de horarios]`
>
> *(Mario toca «Jue 7, 3:00 p. m.»)*
>
> **Sistema:** Aparté tu hora: Soporte por horas, el jueves 7 de enero a las 3:00 p. m. Para confirmarla, paga $80.000
> aquí antes de las 10:45 a. m.: https://mpago.la/… Cuando entre el pago te confirmo por aquí.
>
> *(Mario paga)*
>
> **Sistema:** ¡Recibimos tu pago de $80.000! Tu cita quedó confirmada: Soporte por horas, el jueves 7 de enero a las
> 3:00 p. m., en línea por Google Meet. Entra por aquí: https://meet.google.com/… Para cambiarla: https://…/cita/…

El asesor puede hacer lo mismo sin el agente: escribe `/agendar`, elige «Soporte por horas» y toca «Iniciar».

---

## 3. Lo que configura el dueño

### 3.1 El servicio (Agenda → Servicios → editar)

Una sección nueva, **«Para quién es y si se paga»**, después de «Lo básico»:

1. **Quién puede agendarlo**
   - «Cualquiera» (de fábrica).
   - «Solo tu equipo»: no sale en la página ni en el chat; se guarda como «Cualquiera» con las dos casillas de «Dónde se
     ofrece» sin marcar.
   - «Solo algunas personas»: «Tienen alguna de estas etiquetas» y «o están en alguno de estos grupos». Hasta 10 de
     cada uno; basta con cumplir una. Ayuda: «A los demás no les sale en la página ni se lo ofrece el agente.»
2. **Dónde se ofrece:** casillas «Página de reservas» y «Chat (el agente y tus asesores)». Con «Solo algunas personas»,
   la primera se reemplaza por: «No sale en la página pública. Esas personas lo agendan por el chat o con su enlace
   personal.»
3. **Cuándo ofrecerlo** (hasta 300 caracteres). Ejemplo en gris: «Es su primera vez y quiere saber si le sirve.»
   Ayuda: «Lo lee el agente para saber cuál ofrecer. El cliente no lo ve.»
4. **Máximo por persona:** «Sin límite», 1, 2, 3 o 5; y «Cada cuánto»: «En total», 30, 90 o 365 días.
5. **Pago**
   - «No se paga aquí» (de fábrica). El precio, si lo hay, solo se muestra, como hoy.
   - «Se paga antes de confirmar», que abre:
     - «Tiempo para pagar»: 15, 30 (de fábrica), 60 minutos, 3 horas o 24 horas. Ayuda: «Mientras tanto la hora queda
       apartada y nadie más la puede tomar.»
     - «Cobrar con»: la cuenta de Mercado Pago o de Wompi (la preferida, de fábrica).
     - «No lo pagan»: etiquetas o grupos, igual que en el punto 1. Ayuda: «Vale cuando sabemos quién es: por el chat o con
       su enlace personal. En la página pública paga todo el mundo.»
     - «Si cancela»: «Se le devuelve si cancela con al menos [24] horas» o «No se devuelve».

Abajo, un **resumen que se escribe solo**: «Lo puede agendar cualquiera, por la página y el chat. Paga $80.000 antes de
confirmar y tiene 30 minutos para hacerlo. Si cancela con 24 horas o más, se le devuelve.»

Al guardar, el servidor no deja activar el pago si falta algo, y lo dice:

- «Pon un precio mayor que cero para cobrar esta cita.»
- «Conecta Mercado Pago o Wompi en Conexiones → Cobros para cobrar tus citas.»
- «Tu cuenta de Wompi cobra en COP y tus precios están en USD. Usa una cuenta en la misma moneda.»
- «Elige al menos una etiqueta o un grupo.»

Si la cuenta de cobros se desconecta después, el servicio **no** pasa a ser gratis: deja de ofrecer horarios y la
tarjeta dice «No se puede agendar: conecta o revisa tu cuenta de cobros».

### 3.2 La lista de servicios

Cada tarjeta muestra sus reglas en etiquetas: «Solo «Plan de soporte»» (o «Solo algunas personas» si son varias
condiciones), «Se paga antes», «1 por persona», «Solo por el chat», «Solo tu equipo». El botón de copiar el enlace solo sale
si el servicio está en la página pública.

Arriba, **«Probar con una persona»**: se busca un contacto y sale qué puede agendar y por qué. Ahí mismo se crea su enlace
personal (para copiarlo o mandarlo a su correo) y se anulan los que tiene vigentes. Ejemplo: «Carlos
Pérez: Soporte de tu plan (tiene la etiqueta «Plan de soporte») · Asesoría para tu página web (no: ya la usó el 12 de
diciembre) · Soporte por horas (paga $80.000)».

### 3.3 La agenda

- El calendario pinta las horas apartadas con borde punteado y un reloj: «Apartada · espera el pago hasta 10:45 a. m.».
- Tres filtros nuevos, que solo aparecen si hay algo: **«Esperando pago»**, **«Pagó y le falta hora»** y
  **«Por devolver»**.
- La ficha de una cita pagada suma una línea: «Pagó $80.000 con Mercado Pago (PSE) · 7 de enero, 10:32 a. m. · Pago
  123456789».
- En Resultados de la agenda: «Citas pagadas», «Cobrado por citas» y «Apartadas que no pagaron».

### 3.4 Las preguntas del equipo (Conversaciones → Ajustes → «Preguntas para pedir datos»)

Cada juego tiene: nombre («Datos para soporte»), comando (`/datos-soporte`), mensaje de entrada, hasta 8 preguntas y
mensaje de cierre. Cada pregunta tiene su texto (hasta 200 caracteres), tipo, si se puede saltar y dónde se guarda.

- **Tipos:** texto, número, fecha, una opción de una lista, sí o no, y correo.
- **Dónde se guarda:** «Solo en el resumen» o un campo del contacto del mismo tipo. No se ofrecen los campos marcados
  como sensibles.
- **Una opción de una lista:** de 2 a 10. Si se guarda en un campo de lista, llegan puestas las de ese campo y se pueden quitar.
- El atajo no puede ser el de una acción (`/agendar`, `/cobrar`…).
- Aviso del costo (uno por pregunta y el de cierre): «Usa hasta 7 mensajes por persona. Con la API oficial, Meta cobra los mensajes de servicio
  después de los primeros 1.000 del mes.»
- **Lo que no se puede pedir:** el servidor rechaza preguntas por documentos, tarjetas o claves. Texto: «Por seguridad no
  pedimos cédulas, NIT, tarjetas ni contraseñas por el chat. Cambia esa pregunta.»

De fábrica no hay ninguno. La pantalla vacía ofrece cuatro ejemplos para copiar, que sirven a cualquier negocio: «Datos para
cotizar» (qué necesita, para cuándo, ciudad, presupuesto), «Antes de la cita» (primera vez, qué quiere resolver, algo que
debamos saber), «Datos para la entrega» (ciudad, dirección, quién recibe, indicaciones) y «Datos para soporte» (con qué
necesita ayuda, qué pasa, desde cuándo).

---

## 4. Lo que ve el asesor en el chat

### 4.1 Abrir una acción

- Un botón **«Acciones»** (primero en las herramientas del editor, antes de los emojis).
- **`/` al principio del editor:** la lista muestra dos grupos, «Acciones» y «Respuestas rápidas». Si el texto escrito es
  exactamente el atajo de una respuesta rápida del negocio, esa queda resaltada: nada de lo que ya usan cambia. En medio
  de una frase, `/` sigue buscando solo respuestas rápidas.
- **⌘K** suma las mismas acciones del chat abierto.

| Acción | Comando | Qué dice |
|---|---|---|
| Agendar una cita | `/agendar` | «Le ofrece horarios y agenda por ti» |
| Pedir datos | `/pedir-datos` o el comando de cada juego | «Le hace tus preguntas, una por una» |
| Cobrar | `/cobrar` | «Le manda un enlace de pago» (abre el diálogo que ya existe) |
| Enviar su enlace para agendar | `/enlace-agenda` | «Un enlace solo para esta persona» |
| Formulario de WhatsApp | `/formulario` | Abre el diálogo que ya existe, si el número lo permite |

Si algo no se puede, sale en gris con el motivo:

- «Pasaron más de 24 horas desde su último mensaje. Envía una plantilla y, cuando responda, inicia la acción.»
- «En Messenger e Instagram, después de 24 horas solo puede escribir una persona.»
- «Tu plan no incluye la agenda.» · «Crea un servicio en la Agenda para usar esta acción.»
- «Conecta Mercado Pago o Wompi en Conexiones → Cobros.»
- «Este número no está enviando mensajes ahora.»
- «Ya hay una acción en curso en este chat. La inició Laura.»

### 4.2 «Agendar una cita»

1. **¿Qué va a agendar?** «Que elija Carlos» o un servicio. Cada servicio dice qué pasa con **esta** persona: «Gratis con
   su plan», «Paga $80.000 antes», «Ya usó su asesoría gratis» (no se puede elegir).
2. **¿Para cuándo?** «Lo más pronto», «Esta semana», «Otro día…»; y «Cualquier hora», «Mañana», «Tarde» o «Noche».
3. **Al terminar:** «Me lo devuelve a mí» (de fábrica) o «Sigue la IA» (solo si el agente está encendido).
4. **Así le va a llegar:** la vista previa del primer mensaje.

Botones: **«Iniciar»**, «Agendar yo» (abre el diálogo de siempre con la persona ya puesta) y «Enviar su enlace».

Al iniciar: «Listo: le estamos ofreciendo horarios a Carlos.»

### 4.3 «Pedir datos»

Elige el juego, ve las preguntas y puede apagar las que ya sabe. Las que ya tienen respuesta en el contacto salen
apagadas, con el valor al lado: «Sitio web: ya lo tenemos (mitienda.com)».

### 4.4 Mientras corre

- **La barra de la IA** (la delgada de arriba del chat) cambia: «Agendando con Carlos · le ofrecimos 9 horarios» o
  «Pidiendo datos a Carlos · pregunta 2 de 4», con el botón **«Detener»**. Al tocar el texto, en
  renglones: «La inició Laura a las 10:12 a. m.», «Si escribes en el chat, se detiene» y «Se cierra sola si no responde
  antes de las 12:12 p. m.» (la hora exacta: el tiempo vuelve a empezar con cada respuesta).
- **En el editor,** sobre el texto: «Si escribes, la acción se detiene.» Las notas internas no la detienen.
- **En la lista de chats,** la etiqueta «Agendando» o «Pidiendo datos».
- El asesor no recibe un aviso por cada respuesta: solo uno al final.

### 4.5 Cuando termina

La nota interna y el aviso (campana y celular) dicen **qué pasó**, no «tienes un aviso»:

| Cómo terminó | Aviso |
|---|---|
| Agendó | «Carlos agendó: Soporte de tu plan, martes 5 de enero, 3:00 p. m.» |
| Apartó y falta pagar | «Mario apartó Soporte por horas (jueves 7, 3:00 p. m.). Tiene hasta las 10:45 a. m. para pagar $80.000.» |
| Pagó | «Mario pagó $80.000. Su cita quedó confirmada: jueves 7 de enero, 3:00 p. m.» |
| Respondió todo | «Carlos respondió «Datos para soporte». Sitio: mitienda.com · Necesita: no carga el pago» |
| Pidió una persona | «Carlos pidió hablar con alguien. Detuvimos la agenda.» |
| Cambió de tema | «Carlos preguntó por otra cosa. Detuvimos la agenda para que le respondas.» |
| No entendimos | «No entendimos dos respuestas de Carlos. Sigue tú.» |
| No respondió | «Carlos no respondió en 2 horas. Cerramos la agenda.» |

Sale **un solo aviso** por hecho: si la acción agendó, va el de la cita nueva y no otro por la acción (los dos llevan la misma
clave). El de la acción le llega a quien la inició y, si sigue una persona, también a quien atiende el chat. Cuando la detuvo
alguien del equipo no sale aviso: ya lo sabe.

### 4.6 La hora apartada en el chat

Mientras espera el pago, debajo de la barra sale una tarjeta (también si la apartó el agente): «Hora apartada: jueves 7 de
enero, 3:00 p. m. · espera el pago de $80.000 hasta las 10:45 a. m.», con «Reenviar enlace» y «Soltar la hora». Si pagó y
la hora se ocupó: «Pagó $80.000 y le falta elegir hora», con «Ofrecerle horarios» y «Elegir yo» (muestra los horarios libres
ahí mismo, sin ir a la agenda).

### 4.7 Agendar desde el panel

El diálogo «Nueva cita» aplica las mismas reglas. Con un servicio que se paga antes:

- «Apartar la hora y enviarle el enlace de pago» (de fábrica).
- «Agendar sin cobrar», solo para dueño y administradores, con el motivo obligatorio. Queda en el registro de actividad.

Con un servicio restringido y alguien que no cumple: «Carlos no tiene la etiqueta «Plan de soporte».» El asesor no puede
seguir; dueño y administradores sí, con «Agendar de todas formas».

---

## 5. Lo que ve el cliente

### 5.1 En el chat

Los horarios salen como hoy: hasta 3 botones, una lista de hasta 10 en WhatsApp oficial, o números en los demás
canales. La última opción es siempre **«Ver otros días»**. En los canales sin botones, esa opción es el último número.
Al **mover** una cita no sale esa opción (`bk1:m` lleva un servicio, no la cita): si quiere otro día, lo escribe y el agente
le ofrece los de ese día, como hoy.

Textos fijos (todos por `__()`, con el nombre del servicio, la fecha y el valor reales):

| Momento | Texto |
|---|---|
| Elegir servicio | «¿Qué necesitas agendar? Elige una opción:» |
| Horarios, sin pago | «Estos son los horarios libres para :servicio (:duracion min). Elige el que te sirva:» |
| Horarios, con pago | «Estos son los horarios libres para :servicio (:duracion min, :valor). Se paga antes: al elegir te mando el enlace.» |
| Apartada | «Aparté tu hora: :servicio, el :cuando. Para confirmarla, paga :valor aquí antes de las :hora: :enlace. Cuando entre el pago te confirmo por aquí.» |
| Faltan 10 minutos | «Tu hora del :cuando se libera en 10 minutos. Si todavía la quieres, paga aquí: :enlace» |
| Pagó | «¡Recibimos tu pago de :valor! Tu cita quedó confirmada: :servicio, el :cuando (:lugar). :reunion Para cambiarla o cancelarla: :enlace_cita» |
| Se venció | «No alcanzó a entrar el pago y liberamos tu hora del :cuando. Si todavía la quieres, toca «Ver horarios».» |
| Pagó tarde y la hora se ocupó | «¡Recibimos tu pago de :valor! Tu hora del :cuando se ocupó mientras llegaba. No tienes que pagar otra vez: elige otra aquí.» |
| No se entendió | «No te entendí bien. Toca uno de los horarios o dime qué día te sirve.» |
| Pasa a una persona | «Te paso con :nombre para seguir.» |
| Dijo que ahora no | «Listo, sin problema. Cuando quieras seguir, escríbeme por aquí.» |
| Falla el enlace de pago | «No pudimos crear tu enlace de pago. Una persona del equipo te ayuda en breve.» |

En las preguntas, el mensaje de entrada va junto con la primera, y luego sale una por mensaje. Las que se pueden saltar
llevan el botón «Saltar». En los canales con números dicen, en su lugar, «Si no lo tienes, escribe «saltar»»: un «1» como respuesta
a «¿cuántos productos tienes?» no puede leerse como la opción 1.

Si un dato no sirve: «Necesito un número. ¿Me lo escribes otra vez?», «No reconocí la fecha. Escríbela como 15/01/2027.» o
«Elige una de las opciones.»

### 5.2 En la página de reservas

1. La lista pública solo muestra servicios abiertos y con la casilla «Página». Los que se pagan dicen «$80.000 · se paga
   al agendar».
2. En un servicio de pago, el botón del formulario dice **«Continuar al pago»** y, debajo: «Te apartamos la hora 30
   minutos mientras pagas.»
3. Al enviarlo, abre su página `/p/{clave}/cita/{token}`:
   - **Apartada:** «Tu hora está apartada» · «Jueves 7 de enero, 3:00 p. m. · 60 min» · «Paga $80.000 antes de las 10:45
     a. m. para confirmarla.» Botón «Pagar $80.000», una cuenta regresiva y «Ya no la quiero». Ayuda: «Se abre Mercado
     Pago. Cuando termines, vuelve aquí: esta página se actualiza sola.»
   - **Pago en proceso:** «Tu pago está en proceso. Te guardamos la hora hasta las 11:20 a. m.»
   - **Confirmada:** la página de la cita de siempre, con «¡Recibimos tu pago! Tu cita quedó confirmada.»
   - **Vencida:** «Se acabó el tiempo para pagar y liberamos la hora. Si ya pagaste, no te preocupes: apenas nos llegue el
     pago te confirmamos.» Botón «Elegir otra hora».
   - **Pagó y le falta hora:** «Recibimos tu pago, pero la hora se ocupó. Elige otra sin volver a pagar», con el calendario.
4. Si dejó un correo, le llega «Paga para confirmar tu cita» con el enlace a esa página. Es transaccional.

### 5.3 El enlace personal

Sirve para que un cliente con plan agende solo, sin escribir su teléfono y sin que nadie más pueda hacerse pasar por él.

- **Cómo lo recibe:** se lo manda el asesor o el agente por el chat, o lo pide en la página: «¿Ya eres cliente? Pide
  tu enlace para agendar con lo que tienes.» Escribe su correo y **siempre** ve lo mismo: «Si ese correo tiene acceso, en
  unos minutos te llega un enlace para agendar.» Así la página no dice quién es cliente.
- **Qué ve al abrirlo:** «Hola, Carlos. Agenda tu cita», los servicios que puede agendar y el formulario sin nombre ni
  contacto: «La cita queda a nombre de Carlos P. (••• 4567)».
- **Vence a los 30 días** (24 horas si lo pidió en la página). Vencido: «Este enlace ya no sirve. Pide otro o escríbenos.»

---

## 6. Reglas y decisiones de fondo

### 6.1 `BookingRules`: la única que decide

```php
namespace App\Domain\Bookings\Rules;

class BookingRules
{
    /**
     * @param 'chat'|'link'|'team'|'typed' $identity de dónde sabemos quién es
     * @param 'page'|'link'|'chat'|'panel'|null $place dónde lo agenda; null: no se mira el lugar
     */
    public function decide(Workspace $ws, BookingService $service, ?Contact $contact, string $identity, ?string $place = null): BookingDecision;

    /** @param 'page'|'link'|'chat'|'panel' $place @return list<array{service: BookingService, decision: BookingDecision}> */
    public function offered(Workspace $ws, ?Contact $contact, string $identity, string $place): array;
}

final readonly class BookingDecision
{
    public bool $allowed;
    /** inactive | plan | restricted | place | max_reached | payment_off | null */
    public ?string $reason;
    /** none (no se cobra) | before (paga antes) | free (se cobra, pero esta persona no paga) */
    public string $payment;
    public ?string $amount;
    public ?string $currency;
    public int $holdMinutes;
    /** la etiqueta o el grupo que le dio acceso o la gratuidad, para «Probar con una persona» */
    public ?string $because;
}
```

El orden: módulo del plan → servicio activo → lugar → restricción → máximo por persona → pago.

`decide` no lanza excepciones: el «no» va en `reason`. La clase no es `final` para que una prueba del cobro o del chat ponga
la decisión que necesita. El lugar entra también en `decide` para que `ScheduleAppointment` lo revise al agendar, no solo al
listar.

| Identidad | Quién | Servicios restringidos | «No lo pagan» |
|---|---|---|---|
| `chat` | Escribe desde su propio número o cuenta | Sí | Sí |
| `link` | Abrió su enlace personal | Sí | Sí |
| `team` | Lo agenda una persona en el panel | Sí, y un administrador puede saltarla | Sí |
| `typed` | Escribió su teléfono o su correo en la página | **No** | **No**: paga |

Lo que alguien escribe en un formulario público no prueba quién es: cualquiera podría poner el teléfono de un cliente.
**El chat de la web es `typed`:** el visitante pudo dejar el correo de otra persona. Si dice que tiene un plan, el agente le
ofrece «Pide tu enlace» o lo pasa a una persona. De las horas apartadas y los pagos sin hora solo ve y mueve los que nacieron
en ese mismo chat. Mientras corre una acción que inició un asesor, la identidad es `team`: el
asesor responde por quién es.

- **Etiquetas:** contra `contacts.tags`, sin importar mayúsculas ni tildes, en el perfil que quedó tras una unión.
- **Grupos dinámicos:** se evalúan en vivo para esa persona. Si ClickHouse no responde, vale la última pertenencia
  guardada. Si no hay, la respuesta es **no** (ni acceso ni gratis) y queda en el registro técnico.
- **Grupos hechos a mano:** `segment_memberships`.
- **Máximo por persona:** cuentan las citas activas, cumplidas y no asistidas, y las pagadas sin hora. No cuentan las
  canceladas ni las horas apartadas sin pagar: elegir otra hora reemplaza la que ya tenía (§8.1), así que no suma.
- **Pago apagado** (`payment_off`): sin cuenta de cobros activa, sin precio o con otra moneda, el servicio de pago no se
  puede agendar por quien lo paga; quien está en «No lo pagan» sí. Nunca pasa a ser gratis. Cubre también a quien cambia la moneda del negocio.
- Un grupo que usa un servicio no se puede borrar (la pantalla dice dónde se usa). Si aun así ya no existe, el servicio
  **no** queda abierto: nadie cumple esa parte de la regla, las demás etiquetas y grupos siguen valiendo y la tarjeta avisa
  «Este servicio usa un grupo que ya no existe».

### 6.2 Una sola puerta para agendar

```php
final class ScheduleAppointment
{
    /** @throws SlotTaken | BookingNotAllowed | BookingBusy | PaymentLinkFailed */
    public function handle(Workspace $ws, BookingService $service, CarbonImmutable $start, Contact $contact, BookingRequest $request): BookingOutcome;
}
// Bookings\Data\BookingRequest: identity, channel, staffId, notes, answers, source, siteId, conversation, userId, confirmedInChat,
//   teamSlots, otherTime, skipRule, waive, waiveReason · place(): 'page'|'link'|'chat'|'panel'
// Bookings\Data\BookingOutcome: kind booked|held, appointment, hold, link · booked(…), held(…), manageToken()
// Bookings\Exceptions\{BookingNotAllowed ($decision), BookingBusy, PaymentLinkFailed} · Bookings\Support\SlotTaken (ya existía)
```

- `teamSlots` y `otherTime` son los horarios del equipo y «Otra hora» de la 0.78.0. No salen de `identity`: en una acción del
  chat la identidad es `team`, pero la hora la elige el cliente y vale la anticipación mínima.
- `skipRule` es «Agendar de todas formas» y `waive`, «Agendar sin cobrar». El permiso (`manageServices`) lo revisa quien llama.
- `channel`: `page`, `agent`, `manual` (el panel) o `inbox` (una acción que inició un asesor). `agent` e `inbox` cuentan como
  el lugar «Chat».
- Quien llama decide qué dice con cada excepción y con un `held`. Desde el Paso 0 cada uno debe atender `BookingNotAllowed`,
  `BookingBusy`, `PaymentLinkFailed` y el apartado en su archivo: la página (Grupo 1), el panel (Grupo 2) y el chat (Grupo 3).

Los tres lugares que hoy llaman a `BookAppointment` (la página, el panel y el chat, por donde entra también el formulario de
WhatsApp) pasan a `ScheduleAppointment`. `BookAppointment` queda interno: una prueba de arquitectura falla si algo fuera de
`App\Domain\Bookings\Actions` y `App\Domain\Bookings\Holds` lo usa. Así ninguna entrada nueva se salta las reglas.

### 6.3 La hora apartada vive en su propia tabla

La idea de partida era un estado `held` en `appointments`. El código muestra algo mejor: **una tabla `booking_holds`**.

- Doce lecturas cuentan `appointments` **sin mirar el estado o quitando solo las canceladas**: `ActivityMetrics`,
  `ServicesKpis`, `ServicesResults`, `OnboardingState`, `ClassificationContext`, `SegmentCompiler` («alguna vez agendó»),
  `ContactServicesController`, `BookingController::metrics`, `FollowUpPlan`, `HomeConversations`, `SectionSummary` y
  `ScoreConversation`. Un apartado sin pagar inflaría informes y metería gente en grupos.
- Con la tabla aparte, solo cambian los lugares que buscan huecos: `SlotFinder::taken`, `SlotFinder::fullDays` y la
  revisión final de `BookAppointment`.
- **El apartado y la cita comparten el mismo ULID y el mismo token.** Al pagar se crea la cita con el `id` del apartado:
  el enlace `/cita/{token}` sirve de principio a fin, el lead se reconoce (`origin_ref`) y la clave primaria impide crear
  dos citas del mismo pago.

### 6.4 Con qué se paga

Primera versión: **Mercado Pago o Wompi**, con los enlaces que el hub ya crea. Un producto de la tienda queda para la
segunda parte (§18): el pedido de WooCommerce no vence solo, tiene envío e impuestos propios y su pago llega por otro
camino. La columna `payment_mode` ya deja el espacio (`none`, `before` y, después, `product`).

---

## 7. Estados y transiciones

### 7.1 La hora apartada (`booking_holds.status`)

```
          paga a tiempo                      elige hora
 held ───────────────────────► booked ◄──────────────────── unplaced
  │ │                            ▲                             ▲  │
  │ └─ la suelta ──► released ───┤ paga tarde y sigue libre    │  │ se le devuelve
  │                      │       │                             │  ▼
  └─ se acaba el tiempo ─► expired ── paga tarde y se ocupó ───┘ refunded
```

| De | A | Quién la dispara | Qué más pasa |
|---|---|---|---|
| — | `held` | `HoldSlot` (toque, página o panel) | Crea el lead y el enlace de pago |
| `held` | `booked` | `ConfirmPaidHold` al llegar el pago | Crea la cita, Meet o Teams, avisos |
| `held` | `expired` | `igr:bookings:holds`, cada minuto | Antes consulta la pasarela; anula el enlace |
| `held` | `released` | El cliente, el equipo, un cambio de servicio o un error al crear el enlace (`end_reason`) | Anula el enlace |
| `expired`, `released` | `booked` | Pago tardío con la hora libre | Igual que a tiempo |
| `expired`, `released` | `unplaced` | Pago tardío con la hora ocupada | Avisa al equipo y ofrece horarios |
| `unplaced` | `booked` | El cliente elige hora o el equipo la pone | Sin volver a cobrar |
| `unplaced` | `refunded` | La pasarela avisa la devolución o el equipo la marca | — |

`booked` y `refunded` son finales. Desde `booked`, manda la cita.

### 7.2 El pago de la cita (`appointments.payment_status`)

- `null`: no se cobraba. `waived`: se cobraba y alguien la agendó sin cobro, o la persona está en «No lo pagan».
- `paid` → `refund_due` (se canceló y corresponde devolver) → `refunded` (la pasarela avisó o el equipo lo marcó). Con `refund_agreed` se
  devuelve solo esa parte: la acordó el equipo al cancelar (0.85.0).
- `refund_due` → `paid` con `refunded_amount`, si se devolvió solo una parte y el negocio se queda con el resto (0.85.0,
  `docs/diseno/anticipos-citas.md` §5.4): lo anota el equipo o, si era lo acordado, lo avisa la pasarela. Es el mismo dato que deja una
  devolución a medias de la pasarela (0.84.0). Si después se devuelve lo que quedaba, pasa a `refunded`.
- `paid` → `refunded` directo, si devuelven el dinero sin cancelar antes. Si la cita es futura, se cancela sola
  (`by = system`), se libera la hora y se avisa al equipo.

Los estados de la cita no cambian (`booked`, `confirmed`, `rescheduled`, `cancelled`, `completed`, `no_show`). **Una cita
pagada nace `confirmed`** y sigue así si la mueven el cliente o el equipo: pagar es confirmar. Por eso no emite
`appointment.confirmed`, su recordatorio no pide «Confirmo» y no entra al flujo «Confirmación de cita».

### 7.3 La acción del chat (`chat_tasks.status`)

| Estado | Cuándo | Motivos (`end_reason`) |
|---|---|---|
| `running` | Salió el primer mensaje | — |
| `done` | Agendó, apartó o respondió todo | `booked`, `held`, `answered` |
| `stopped` | La detuvo alguien o la conversación | `team_stopped`, `team_wrote`, `taken`, `asked_person`, `upset`, `not_now`, `other_topic`, `not_understood`, `chat_closed`, `opt_out`, `merged`, `other_assistant` (otro asistente conectado al número se quedó con el chat, 0.87.0) |
| `expired` | Sin respuesta en 2 horas, o 24 horas en total | `no_answer`, `too_long` |
| `failed` | El mensaje no salió | `send_failed`, `channel_down` |

Al terminar, `ai_hold` vuelve a:

- «Me lo devuelve a mí»: `team`, con las mismas horas de pausa que si el asesor hubiera escrito.
- «Sigue la IA»: `null`, y el modo de los ajustes del agente. Solo si terminó `done`; en los demás casos, `team`.
- Si la IA estaba apagada en ese chat o alguien la había puesto a mano, queda como estaba: la acción no cambia esa decisión.

---

## 8. Cómo funciona por dentro

### 8.1 Apartar una hora

1. `ScheduleAppointment` llama a `BookingRules::decide`. Si `payment` es `none` o `free`, agenda como hoy.
2. Con `before`, `HoldSlot` toma el candado de la agenda (§9), revisa que la hora siga libre y crea la fila `held` con
   dos horas: `pay_until` (lo que ve el cliente y cuando vence el enlace) y `held_until` (5 minutos más, para un pago que
   venía en camino).
3. **Fuera del candado** crea el lead (`LeadIntake`, origen `booking`) y el enlace. Si la pasarela falla, el apartado pasa
   a `released` con motivo `link_failed`, el cliente ve el texto de error y el chat pasa a una persona, con una nota de qué
   quería reservar. A dueños y administradores les llega un aviso (uno al día por causa) con el motivo en palabras simples y
   qué revisar en Conexiones → Cobros, sin datos de la persona.
4. La hora elegida debe empezar después de `pay_until`. En un servicio de pago, el aviso mínimo es el mayor entre «Aviso
   mínimo» y «Tiempo para pagar».

**Un apartado vigente por persona.** Si toca otra hora del mismo servicio y le quedan 10 minutos o más, se mueve el mismo
apartado y sirve el mismo enlace: «Listo, cambié tu hora al :cuando. El enlace de pago es el mismo.» En cualquier otro
caso se suelta el anterior (`replaced`), se anula su enlace y se crea uno nuevo.

**Quién reemplaza qué.** Lo que alguien escribe en la página no prueba quién es: solo reemplaza lo que esa persona apartó
ahí mismo, nunca lo del chat o del panel; la misma hora pedida otra vez en menos de 10 minutos devuelve el mismo apartado
(dos toques). El chat de la web solo mueve lo que nació en ese chat.

### 8.2 Llega el pago

`SettlePaymentLink` ya lo registra una sola vez, aunque el enlace esté vencido o anulado. Suma dos cosas:

- Emite `PaymentLinkSettled` (y `ReversePaymentLink`, `PaymentLinkReversed`) después de guardar.
- Si el enlace es de una cita, no manda «¡Recibimos tu pago!» ni el aviso `payment.received`: la agenda manda un solo
  mensaje con el pago y la cita.

`ConfirmPaidHold` (cola `default`, 5 intentos) busca dónde poner ese pago, en este orden:

1. Su apartado sigue vigente (`held` y `held_until` en el futuro) → crea la cita. La revisión de choques ignora su propio
   apartado. Un `held` con la hora pasada cuenta como vencido, aunque la tarea programada no lo haya marcado.
2. Venció o se soltó, pero la hora sigue libre y es futura → crea la cita. El aviso mínimo se mide desde que la apartó, no
   desde que entró el pago. Si se soltó porque cambió de hora (`replaced`), se prueba primero el punto 3: quiere la nueva.
3. La persona tiene **otro** apartado vigente del mismo servicio y el pago alcanza → confirma ese y anula su enlace.
   El pago **se muda**: ese apartado toma el `payment_link_id`, el enlace toma su `booking_id` y el viejo se queda sin
   enlace. Así la reparación de §8.3 no lo vuelve a encontrar.
4. Si nada sirve → `unplaced`: ofrece horarios con «usar mi pago» y avisa al equipo.
5. Si el apartado ya no existe (se borraron los datos de la persona) → el pago queda registrado y se avisa al equipo para
   devolverlo.

Después de crear la cita salen, cada uno con su clave: el evento `appointment.booked`, el calendario con Meet o Teams, el
correo, el mensaje del chat y el traspaso «Cuando agenda una cita, pásala a tu equipo». `finished_at` se guarda al final;
si el proceso muere a la mitad, `igr:bookings:holds` lo retoma y nada se repite.

Los mensajes del chat pasan por un contrato, `Bookings\Contracts\BookingChatMessages` (`held`, `reminder`, `extended`,
`confirmed`, `expired`, `unplaced`). Decide si se puede escribir por el chat y devuelve `true` si el mensaje salió; con
`false`, quien llama manda el correo. No lanza excepciones y repetir la llamada no repite el mensaje. Lo llama quien cobra y
lo implementa quien hace el chat (`Bookings\Chat\HoldChatMessages`), así los dos grupos no tocan los mismos archivos.

`PaymentLinkSettled` y `PaymentLinkReversed` (`Domain/Payments/Events`) llevan `workspaceId`, `linkId` y `bookingId` (null si
el enlace no es de una cita), y salen después de confirmar la transacción.

**Pago confirmado aunque el plan ya no incluya la agenda:** la cita se crea igual. Nunca se pierde un pago.

### 8.3 Se acaba el tiempo

`igr:bookings:holds` corre cada minuto y, por cada negocio:

1. **Recuerda** una vez, 10 minutos antes de `pay_until`, si el plazo era de 30 minutos o más y el chat permite escribir.
2. **Revisa** en la pasarela los apartados a los que les falta un minuto o menos para `held_until`, o que ya llegaron
   (hasta 50 por vuelta): así la extensión llega antes de que la hora quede libre.
3. **Extiende una sola vez**, 30 minutos, si la pasarela dijo que hay un pago en proceso (`payment_links.processing_at`),
   como un PSE. Avisa: «Tu pago está en proceso. Te guardo la hora hasta las :hora.»
4. **Vence** los demás, anula el enlace en la pasarela y avisa al cliente.
5. **Repara:** apartados `held`, `expired` o `released` con el enlace pagado, y `booked` sin `finished_at` con más de 2
   minutos.

El enlace del hub no se marca `cancelled` al vencer ni al soltar la hora: sigue `pending` y `igr:payments:check` lo revisa una hora más, por si
se perdió el aviso. Si la pasarela no responde, el apartado vence igual: el paso 5 y el pago tardío lo resuelven.

### 8.4 El dinero y el lead

- El enlace guarda `lead_id` **solo** si el lead nació de esta cita (`origin = booking` y `origin_ref` = la cita) o de otra
  hora del mismo servicio que la persona apartó y no pagó. Al pagar, ese lead se gana (`counts_in = lead`).
- Si la persona ya tenía otro lead abierto, el enlace va sin lead y el cobro cuenta aparte (`counts_in = charge`). El
  lead de «Página web nueva» sigue abierto y la cita queda en su ficha, como hoy.
- Para eso, `CreatePaymentLink` y `SettlePaymentLink` no buscan lead cuando el enlace tiene `booking_id`.
- En «Dinero generado», `created_via = booking` va al módulo `bookings`. Cuenta como venta desde conversaciones si tiene
  chat: de la IA si lo apartó el agente (`created_by` vacío), del equipo si fue una acción del asesor.
- Una hora apartada que no se pagó deja el lead abierto con la actividad «Apartó una hora y no pagó». Es una buena persona
  para llamar.

### 8.5 Cancelar, mover y devolver

- **Mover** una cita pagada no cobra otra vez. Mientras se mueve, conserva su pago.
- **Cancela el cliente** con la anticipación configurada: `refund_due`. Texto: «Cancelamos tu cita de :servicio. Te
  devolvemos :valor; el equipo te confirma cuando salga.» Con menos tiempo: «Cancelamos tu cita de :servicio. Como faltaban
  menos de :horas horas, el pago no se devuelve.» El botón de cancelar lo advierte **antes**.
- **Cancela el negocio:** pregunta «¿Le devuelves el pago?»: «Sí, todo» (de fábrica), «Sí, una parte» o «No». La parte (0.85.0) es para cuando
  el negocio se queda con una penalidad: el cliente lee «Te devolvemos $60.000 de $80.000» y no la promesa de todo. Solo la decide el equipo:
  el cliente y el agente con IA siguen con la regla del servicio.
- **No asistió:** el pago se queda. Si el negocio quiere, le da otra hora con «Agendar sin cobrar».
- **La devolución la hace una persona** en Mercado Pago o Wompi. La cita muestra el número del pago para buscarlo. Cuando
  la pasarela avisa, el hub la marca sola; si no, está «Ya la devolví» (dueño y administradores).
- **«Ya la devolví» pregunta cuánto** (0.85.0): todo, ya elegido, o una parte. Si se acordó una al cancelar, viene elegida esa. Lo que se
  queda el negocio sigue en sus ventas; antes se descontaba todo y esa parte desaparecía. El cliente lee «Te devolvimos $60.000 de $80.000» en su cita y en el chat.
  Si vuelve a tocar «Sí, cancelar» en una cita ya cancelada, también se le dice en qué quedó su pago. El hub solo lo anota: nunca le
  pide el dinero a la pasarela. Las reglas completas, en `docs/diseno/anticipos-citas.md` §5.4.
- **Pago repetido:** si un enlace ya pagado recibe otro pago aprobado que supera el valor, queda en la auditoría
  (`payments.duplicate`) y avisa: «Mario pagó dos veces «Soporte por horas» ($80.000). Devuélvele uno en Mercado Pago: pago
  123456790.» Aplica a todos los enlaces, no solo a las citas. Además, al confirmar la cita se cierra el enlace. Si pagó dos
  enlaces de la misma cita, el segundo no cuenta como venta (`counts_in` vacío).
- **Si borran a la persona** con una devolución pendiente o un pago sin hora, el equipo recibe el aviso de ese pago: sin su
  ficha nadie lo vería en la agenda.
- **Contracargo:** igual que una devolución, con el motivo en el aviso.

### 8.6 El motor de las acciones

Carpeta `app/Domain/Inbox/Tasks`:

| Clase | Qué hace |
|---|---|
| `StartChatTask` | Revisa ventana, canal, plan y que no haya otra. Asigna el chat si no tiene dueño, guarda el estado de la IA, pone `ai_hold = task` y `ai_mode = off`, y manda el primer mensaje. Si no sale, deshace todo y dice por qué |
| `EndChatTask` | La única salida. Devuelve la IA a su estado, escribe la nota, el evento del chat y el aviso |
| `ChatTaskInbound` (oyente) | Con `ai_hold = task`, encola `AdvanceChatTask` con 3 segundos de espera, para juntar mensajes seguidos. No le toca lo que ya tiene dueño: el botón de otra cosa, la confirmación de un cambio de un pedido o «cancelar» cuando tiene una cita por venir |
| `AdvanceChatTask` (cola `default`, un trabajo a la vez por chat) | Lee lo que respondió y da el paso siguiente |
| `BookingTask`, `QuestionsTask` | Los pasos de cada acción |
| `TaskReplyReader` | Entiende una respuesta escrita |
| `ExpireChatTasksCommand` (`igr:inbox:tasks`, cada 5 minutos) | Vence las que nadie respondió. Si la persona sí respondió y no se leyó (se perdió el trabajo), la atiende en vez de cerrarla |

**Los toques de horarios los sigue atendiendo `ChatBookingReply`,** haya o no una acción. Si la hay, al terminar llama a
`EndChatTask` con `booked` o `held`. Por eso los botones y las listas que ya le llegaron al cliente siguen sirviendo aunque
la acción se haya detenido. En los canales con números, no: un número solo vale si las opciones fueron lo **último** que
salió (`InboundHandler::numberedChoice`). `ChatTaskInbound` ignora los toques `bk1:`.

Identificadores nuevos en `ChatBookingIds`:

| ID | Qué hace |
|---|---|
| `bk1:s:{servicio}` | Eligió un servicio: muestra sus horarios |
| `bk1:m:{servicio}:{hora}` | «Ver otros días»: los que siguen después de esa hora |
| `bk1:u:{apartado}:{hora}` | Usa un pago que se quedó sin hora |
| `ct1:{tarea}:{paso}:{opción}` | Respuesta a una pregunta con opciones o «Saltar» |

Cada uno revisa que el servicio, el apartado o la acción sean de **esa** persona.

Cuando la respuesta a un toque dice que sigue una persona del equipo (la regla no lo deja, no hay horarios, la pasarela
falló), el chat queda esperándola (`needs_person`) si lo atendía la IA o una acción; si ya lo atiende alguien, no se toca.

**Cómo entiende un texto** (`TaskReplyReader`), en orden:

1. Palabras claras: «ya no», «cancelar», «un asesor», «una persona». Terminan la acción. En una pregunta de texto o de sí o no,
   «no» y «por ahora no» son la respuesta, no el final.
2. Fechas y horas sin IA: hoy, mañana, pasado mañana, un día de la semana, «el 15», «en la tarde», «a las 3». Muestra
   horarios de ese momento.
3. La IA (función `chat_task_reader`, nivel `fast`), solo si el plan la incluye y queda presupuesto. Devuelve datos, no
   texto: `{intent: time|answer|unclear|not_now|person|upset|other, date, part, time, value}`. Cada fecha u opción se valida
   contra la agenda o la pregunta.
4. Si no se entendió, repite la pregunta una vez. A la segunda, se la pasa al asesor.

Una nota de voz espera su transcripción. Si no hay, responde: «¿Me lo escribes, por favor?». Una foto vale como respuesta
de una pregunta de texto («Mandó una foto») y queda en el chat.

**Guardar las respuestas:** al terminar cada una, no al final; si la acción se detiene, lo respondido no se pierde. Al
contacto entran con `ContactFieldValues`, que nunca pisa lo que escribió una persona. Un correo **no** cambia el
contacto solo: queda en el resumen y el asesor lo pone en su ficha. El número de una tarjeta que alguien escriba se guarda
tapado («•••• 1111»).

**Topes:** 12 mensajes al agendar, 20 al pedir datos, 2 horas sin respuesta y 24 horas en total. Se configuran en
`config/igr-inbox.php` (nuevo, `tasks`).

### 8.7 Quién más lee el chat mientras corre una acción

| Archivo | Cambio |
|---|---|
| `Inbox/Listeners/OnInboundMessage` | Con `task`: no sale la bienvenida ni la ausencia, no arranca `WatchResponseTime` y no manda el push de cada mensaje. La baja (`optedOutByKeyword`) termina la acción |
| `Inbox/Actions/UpdateConversation` | `pauseForTeam`, `take`, `aiMode`, `handoff` y cerrar el chat terminan antes la acción. Es el punto único: por ahí pasan los mensajes del panel, los de la app del celular y las llamadas |
| `Agent/Support/AgentAttention::refresh` | `task` no se borra al empezar un ciclo nuevo; si quedó sin acción viva, sí |
| `Agent/FollowUp/FollowUpPlan`, `Agent/Support/AgentFollowUp` | Con `task` no hay seguimiento. Con un apartado vigente, tampoco |
| `Inbox/Actions/CloseIdleChats` | Con `task` no pregunta «¿Sigues ahí?» ni cierra: la acción tiene su propio tiempo |
| `Flows/Engine/Handlers/ChatReplyHandler` | Con `task`, «Responder en el chat» sigue por «falló» (`chat_busy`): la persona no recibe dos respuestas |
| `Ai/Features/Classifiers/ClassifyInboundMessage` | La baja que entiende la IA también termina la acción (`opt_out`) |
| `Inbox/Actions/SendInboxMessage` | Escribir sin quitarle el chat a la IA también la detiene |
| `Agent/Actions/ApplyChatOrganizing` | Nada: ya exige `ai_hold` vacío |
| `Contacts/Actions/JoinChats` | Termina la acción del chat que desaparece (`merged`). `JoinSplitAccounts` pasa por aquí |
| `Inbox/Queries/InboxQuery` | Suma `task` y `hold` al detalle, el evento `chat_task` y la etiqueta en la lista |
| `RunConversationAgent`, `AiNoReply`, `WebChat`, `WaitingChats` | Nada: con `ai_mode = off` y `ai_hold = task` ya se quedan quietos. Se prueba |

Los mensajes de una acción quedan con el actor `ai`, igual que la agenda en el chat hoy.

### 8.8 El agente con IA

`list_booking_services` devuelve solo lo que **esa** persona puede agendar:

```json
{"services": [{"service_id": "bs_…", "name": "Soporte por horas", "duration_min": 60, "location": "en línea",
  "payment": "before", "price": "80000.00", "currency": "COP", "pay_within_min": 30,
  "offer_when": "Compró una licencia o un producto sin soporte, o pregunta por soporte por horas."}]}
```

`payment` puede ser `none`, `before` o `free`; con `free` no va el precio. En un servicio que no se cobra pero tiene
precio, `price` va igual que hoy.

- `offer_appointment_slots` vuelve a revisar la regla. Si no puede: `{"available": false, "reason": "max_reached"}`; en los
  demás casos, `"reason": "not_available"`, para que el agente no le cuente la regla al cliente.
- `my_appointments` suma las horas apartadas: servicio, hora, valor, hasta cuándo, enlace y estado (`waiting`,
  `processing` o `paid_choose_time`). Así responde «¿ya entró mi pago?» con un hecho. También trae las que canceló hace poco y había pagado
  (`cancelled`, 0.85.0: hasta 3, de los últimos 60 días), con la frase de en qué quedó ese pago (`refund`, la misma de la página): así
  «¿y mi devolución?» se responde con un hecho. En el chat de la web, solo las que se reservaron en ese chat.
- Un toque del cliente en un horario de pago lo resuelve `ChatBookingReply`: aparta y manda el enlace. El agente no crea
  enlaces ni apartados.
- Regla nueva en `PromptBuilder`: «Ofrece solo los servicios de list_booking_services: ya están filtrados para esta
  persona. Usa offer_when para escoger. Si payment es before, dilo antes de mostrar horarios: cuánto cuesta, que se paga
  antes y que el enlace le llega al elegir. Nunca digas que es gratis algo que no lo es, ni ofrezcas descuentos, ni digas
  que un pago entró; si pregunta por el pago de una cita, responde con lo que dice my_appointments. Si dice que tiene un plan y no ves un servicio sin costo, no prometas nada: pásala a una persona.»
- La prueba del panel no aparta horas ni crea enlaces: dice qué habría pasado.

Los formularios de WhatsApp (`SendChatForm`, `ChatForms`) ofrecen solo lo que da `BookingRules::offered`. En uno de pago,
el nombre dice «Soporte por horas · $80.000, se paga antes», y la respuesta sigue el mismo camino del toque.

### 8.9 La página pública

- `index`, `show` y `store` usan `offered(…, null, 'typed', 'page')`. Un servicio restringido o solo de chat responde
  **404 igual que uno que no existe**.
- `/p/{clave}/reservar/mi/{token}` y `/p/{clave}/reservar/mi/{token}/{slug}`: con el enlace personal (`identity = link`).
- `/p/{clave}/reservar/mi-enlace`: pedirlo. La respuesta sale antes de saber si existe; todo lo decide un trabajo en cola,
  así tampoco se nota por el tiempo. El correo va al que está guardado, no al que escribieron.
- `/p/{clave}/cita/{token}`: `ManageToken` busca primero en las citas y después en los apartados. `/estado` responde
  `{state, pay_until}` para que la página se actualice (cada 5 segundos, hasta 10 minutos).
- **Lo que alguien escribe no dice si ya es cliente:** si no puede agendar por el máximo por persona, por sus citas por venir
  o por horas sin pagar, la página responde lo mismo: «No pudimos agendar con esos datos. Si ya tienes una cita con nosotros,
  cámbiala desde su enlace; si no, escríbenos y te ayudamos.» Con su enlace personal sí ve el porqué en su lista.
- En un servicio que se paga antes solo salen horas que empiezan después de que se acabe el tiempo para pagar.
- `mi`, `mi-enlace` e `i` quedan reservados: el slug de un servicio no puede ser ninguno.
- **Contra quien quiera llenar la agenda sin pagar:** se mantienen el sello, la trampa y el tope diario por red. Se suman
  2 apartados vigentes por red y, tras 3 que vencieron sin pago en 24 horas (por persona o por red): «Escríbenos para
  agendar.» La red se cuenta en la caché con su huella (los apartados que salieron de ella); no se guarda en el apartado.
- El token del enlace personal no queda en los registros de Caddy ni en `tracked_links` (`LinkRewriter` no lo cambia por un
  enlace rastreado).

### 8.10 Las pasarelas

- `CreatePaymentLink` acepta `expires_at` exacto (hoy el mínimo es una hora), `booking_id`, `return_url` y `lead: false`.
- **Mercado Pago:** en las citas se excluye el efectivo con `payment_methods.excluded_payment_types: [{id: 'ticket'}]`,
  porque un pago en Efecty tarda más que el apartado. `back_urls` lleva de vuelta a la página de la cita, con
  `auto_return`. **[verificar]** que PSE siga disponible y que llegue el aviso `pending`.
- **Wompi:** `redirect_url` para volver. No se conoce una forma de excluir el efectivo por enlace **[verificar]**; si
  alguien paga así, lo resuelve el pago tardío. **[verificar]** si avisa transacciones `PENDING`.
- `ApplyGatewayPayment` hoy ignora un pago pendiente. Ahora guarda `processing_at` si el enlace es de una cita.

---

## 9. Dos personas a la vez

| Caso | Cómo se resuelve |
|---|---|
| Dos personas tocan la misma hora | Un solo candado por negocio (`igr:booking:{ws}`, espera hasta 5 s). La segunda ve los horarios que siguen libres |
| La misma persona de tu equipo en dos servicios | Hoy cada servicio tiene su candado. Con el candado por negocio y la revisión `lockForUpdate` sobre citas **y** apartados, no se cruzan |
| Una persona toca dos horas de un servicio con máximo 1 | El máximo se revisa otra vez **dentro** del candado. La segunda recibe «Ya tienes tu cita» con la primera |
| Choque en la base | `DB::transaction` con 3 intentos |
| El candado no se libera a tiempo | `BookingBusy`: «Hay varias reservas a la vez. Inténtalo de nuevo.» No un error 500 |
| Dos avisos del mismo pago | `SettlePaymentLink` marca el enlace una vez; `ConfirmPaidHold` toma `igr:booking:hold:{id}`; la cita usa el `id` del apartado: la clave primaria es la última barrera |
| El pago entra mientras vence | Vencer y confirmar usan el mismo candado del apartado. Gana uno; el otro ve el estado nuevo |
| El cliente toca dos veces | El mismo apartado y el mismo mensaje. No hay otro enlace |
| Dos asesores inician una acción | Índice único en `active_conversation_id`. El segundo recibe 409 con el nombre de quien la inició |
| Un toque y un texto a la vez | El toque lo atiende `ChatBookingReply`; `AdvanceChatTask` revisa que la acción siga viva antes de escribir |

La llamada a la pasarela **nunca** va dentro del candado de la agenda. `ChangeAppointment::reschedule` pasa al mismo
candado.

---

## 10. Datos

Siete migraciones, todas nuevas. Los servicios que ya existen quedan como hoy: abiertos, en la página y el chat, sin pago.

**`2027_10_05_100100_add_rules_to_booking_services`**

| Columna | Tipo | De fábrica |
|---|---|---|
| `access` | string 12 (`public`, `restricted`) | `public` |
| `access_rule` | json, `{"tags": [], "segments": []}` | null |
| `on_page`, `on_chat` | bool | true |
| `offer_when` | string 300 | null |
| `max_per_contact` | tinyint | null |
| `max_per_contact_days` | smallint (null: en total) | null |
| `payment_mode` | string 10 (`none`, `before`) | `none` |
| `hold_minutes` | smallint | 30 |
| `free_rule` | json, como `access_rule` | null |
| `payment_account_id` | char 26 (null: la preferida) | null |
| `refund_hours` | smallint (null: no se devuelve) | 24 |

**`2027_10_05_100200_create_booking_holds_table`**

- `id` (char 26: será el de la cita), `workspace_id`, `contact_id`, `service_id`, `staff_id`, `conversation_id`, `site_id`,
  `lead_id`, `payment_link_id`, `created_by`.
- `starts_at`, `ends_at`, `status` (string 12), `end_reason` (string 16), `channel` (string 16), `price` (18,2),
  `currency` (char 3).
- `pay_until`, `held_until`, `extended_at`, `reminded_at`, `finished_at`.
- `notes`, `answers` (cifrados), `source` (json), `manage_token` (cifrado), `manage_token_hash` (char 64), fechas.
- Índices: `(status, held_until)`, `(workspace_id, staff_id, starts_at)`, `(workspace_id, contact_id, status)`,
  `(workspace_id, manage_token_hash)`, `(payment_link_id)`.

**`2027_10_05_100300_add_payment_to_appointments`:** `payment_status` (string 12), `price` (18,2), `currency` (char 3),
`payment_link_id` (char 26). Índice `(workspace_id, payment_status)`.

**`2027_10_05_100400_add_booking_to_payment_links`:** `booking_id` (char 26) y `processing_at`. Índice
`(workspace_id, booking_id)`. `created_via` acepta `booking`.

**`2027_10_05_100500_create_booking_access_links_table`:** `id`, `workspace_id`, `contact_id`, `token_hash` (char 64,
único), `created_via` (`chat`, `team`, `page`), `created_by`, `expires_at`, `last_used_at`, `uses`, `revoked_at`, fechas.
Índices `(workspace_id, contact_id)` y `(expires_at)`. El enlace en claro solo se muestra al crearlo.

**`2027_10_05_100600_create_chat_question_sets_table`:** `id`, `workspace_id`, `name` (80), `shortcut` (32), `intro`,
`outro` (300), `questions` (json: `id`, `text`, `type`, `options`, `optional`, `field`), `active`, `created_by`, fechas.
Único `(workspace_id, shortcut)`.

**`2027_10_05_100700_create_chat_tasks_table`**

- `id`, `workspace_id`, `conversation_id`, `contact_id`, `kind` (`booking`, `questions`), `status`, `end_reason` (24).
- `active_conversation_id` (char 26, **único**; se vacía al terminar): una acción viva por chat.
- `step` (32), `data` y `summary` (cifrados), `question_set_id`, `booking_id`, `after` (`team`, `ai`), `prior` (json con
  `ai_mode`, `ai_hold` y `ai_resume_at`).
- `prompts`, `misses`, `last_inbound_id`, `started_by`, `ended_by`, `last_prompt_at`, `expires_at`, `ended_at`, fechas.
- Índices: `(status, expires_at)`, `(workspace_id, conversation_id, created_at)`, `(workspace_id, contact_id)`.

`conversations` no cambia: `ai_hold` (string 16) acepta el valor `task`.

**Prefijos públicos:** `hd_` (apartado), `bal_` (enlace personal), `qs_` (preguntas), `ctk_` (acción).

**Se borra solo:** enlaces personales, 90 días después de vencer. `chat_tasks.data`, a los 90 días de terminar (la nota
del chat queda).

---

## 11. API

Dentro de `/api/w/{workspace}`. Todo con `BelongsToWorkspace`; lo ajeno es 404.

| Ruta | Permiso | Qué hace |
|---|---|---|
| `POST`, `PATCH bookings/services…` | `manageServices` | Ya existen: aceptan los campos nuevos |
| `GET bookings/services/for/{contact}` | `useLeads` y ver a esa persona | Lo que puede agendar y por qué: `{data: ServiceForContact[], links: ActiveAccessLink[]}` (sus enlaces personales vigentes, sin la dirección) |
| `POST bookings/appointments` | `useLeads` | Ya existe: suma `skip_rule`, `waive` y `waive_reason` (`manageServices`). Responde 201 con la cita o con el apartado y su enlace |
| `GET bookings/appointments` | `useLeads` | Suma `holds` del rango y los conteos de los tres filtros |
| `POST bookings/holds/{hold}/resend`, `/release` | `useLeads` | Reenviar el enlace o soltar la hora |
| `POST bookings/holds/{hold}/place` | `useLeads` | Poner hora a un pago que no la tiene |
| `POST bookings/appointments/{ap}/cancel` | `useLeads` | Ya existe: `{reason?, refund?}` suma `refund_amount` (solo una parte) y `expected` (0.85.0) |
| `POST bookings/appointments/{ap}/refunded` | `manageServices` | «Ya la devolví»: `{amount?, expected?, keep?}` (0.85.0). Sin `amount`, lo acordado al cancelar o todo lo que queda |
| `POST bookings/holds/{hold}/refunded` | `manageServices` | «Ya la devolví» de un pago sin hora: siempre completo |
| `POST bookings/access-links`, `DELETE bookings/access-links/{bal}` | `useLeads` | Crear (`{contact, via?: chat\|email, conversation?}`; `sent_via` null: hay que copiarlo) o anular |
| `GET inbox/conversations/{cnv}/actions` | quien atiende el chat | Las acciones, si se pueden y por qué no; servicios y juegos de preguntas para esa persona |
| `POST inbox/conversations/{cnv}/tasks` | quien atiende el chat | `{kind, service?, date?, part?, question_set?, skip?, after}`. 20 por minuto |
| `POST inbox/conversations/{cnv}/tasks/{ctk}/stop` | quien atiende el chat | Detener |
| `GET inbox/question-sets` | `useInbox` | Listar |
| `POST`, `PATCH`, `DELETE inbox/question-sets…` | `manageInbox` | Crear, editar, borrar |

«Quien atiende el chat» es `InboxAccess::find`: `useInbox` y, sin `viewAllContacts`, solo sus chats. Un asesor puede
iniciar todas las acciones. No puede agendar sin cobro ni saltarse una restricción.

Crear pide el módulo del plan (`RequirePlanModule:bookings` o `:inbox`). Detener, soltar, devolver y poner hora **no** lo
piden: lo pagado se atiende aunque el plan haya cambiado.

**La forma exacta de cada respuesta** son los tipos de `features/agenda/types.ts` (`ServiceForContact`, `BookingHold`,
`AppointmentPayment`, `PaymentCounts`, `BookResult`, `AccessLink`) y de `features/inbox/types.ts` (`ChatActions`, `ChatTask`,
`StartChatTask`, `ChatQuestionSet`). El hub responde así y las respuestas simuladas de la interfaz los usan. La lista de chats
lleva solo `task_kind`; el chat abierto, `task` y `hold`.

La API pública v1 no agenda hoy y sigue igual. Cuando lo haga, usará `ScheduleAppointment` con `identity = typed`.

---

## 12. Eventos del contrato

`docs/eventos.md` sube a la siguiente versión libre (la 20: la 19 la tomó la 0.78.0). Solo cambian eventos del hub: ningún
sitio envía nada nuevo.

- `appointment.booked`: `location` acepta `whatsapp`; suma los opcionales `paid` (bool), `price` y `currency`. **Sale al
  confirmar, no al apartar.**
- `appointment.cancelled`: `reason` puede ser `refunded`.
- No hay evento de «apartó y no pagó» en la primera versión.

Dentro del hub: `PaymentLinkSettled`, `PaymentLinkReversed`, y en el chat el evento `chat_task`. `ChatBookingReply` usa
`channel = inbox` si la cita salió de una acción del asesor, `agent` en los demás casos, y el canal real en el origen del
lead.

---

## 13. Consentimiento, horario y costo

| Mensaje | Qué es | Consentimiento de marketing | Horario legal y tope |
|---|---|---|---|
| Horarios, preguntas y confirmaciones de una acción | Servicio, dentro de la ventana de 24 h | No | No |
| Enlace de pago de la hora que acaba de elegir, recordatorio de 10 minutos y «liberamos tu hora» | Servicio | No | No |
| Correo con el enlace de pago, el enlace personal o la cita | Transaccional | No | No |
| «Agenda otra vez», «te faltó pagar» al otro día, ofertas | **Comercial** | Sí | Sí. **No lo hace esta función** |

- Una acción solo empieza si la ventana está abierta (`ConversationWindow::OPEN`). El estado `human_agent` de Messenger e
  Instagram no sirve: Meta lo reserva a mensajes escritos por una persona.
- Imagina Whats, Zender y el chat de la web no tienen esa ventana. Para no revivir un chat viejo sin permiso, la acción pide
  que la persona haya escrito en las últimas 24 horas.
- Una baja termina la acción y no sale nada más.
- **Costo:** con la API oficial, cada mensaje de servicio cuenta después de los primeros 1.000 del mes por número
  (`docs/cumplimiento.md` §5). Agendar usa de 2 a 4 mensajes; un juego de preguntas, uno por pregunta y dos más. Lo dicen
  el editor de preguntas y Consumo.
- **Derechos del consumidor:** quien paga a distancia puede tener derecho a retractarse o a que le reversen el pago (en
  Colombia, Ley 1480 de 2011, arts. 47 y 51) **[verificar con abogado]**. El pie de la página de pago muestra la
  política de la agenda, enlaza la de datos del negocio (los términos no tienen dirección propia) y dice cuándo se devuelve.

---

## 14. Datos personales, aislamiento y auditoría

- **Cifrado:** notas y respuestas del apartado, datos y resumen de la acción, y los tokens. De los enlaces personales solo
  se guarda la huella.
- **Nunca se piden** documentos, tarjetas ni contraseñas. Lo revisa el servidor al guardar las preguntas.
- **Registros técnicos:** solo IDs; si hace falta un dato, `Pii::mask()`. Los tokens de los enlaces, nunca.
- **Las páginas con token** van con `no-store`, `noindex` y `Referrer-Policy: no-referrer`.
- **Uniones de perfiles** (`ContactTables`): `booking_holds`, `chat_tasks` y `booking_access_links` van en `MOVE`; las dos
  primeras, también en `CHATS`. `MergeContactsTest` falla si una tabla con `contact_id` se olvida.
  `chat_tasks.active_conversation_id` no se mueve (es única: el chat que queda puede tener su propia acción) y por eso está en
  `ContactTables::CHAT_MARKS`. Al unir dos chats, el Grupo 3 termina la acción del que se cierra con `merged`.
- **Borrar a una persona** (`DeleteContactData`): borra sus apartados, acciones y enlaces, y anula los enlaces de pago
  vivos. El pago queda sin nombre, como hoy. **Exportar** suma los apartados y las respuestas.
- **Aislamiento:** todo por `workspace_id`, también los candados y las claves de Redis. El token de una cita se busca dentro
  del negocio de la clave de la página. Un toque con el ID de otro negocio o de otra persona no hace nada.
- **IA:** `chat_task_reader` recibe la pregunta, las opciones y la respuesta, sin nombre ni teléfono (`PiiScrubber`).

**Auditoría** (Registro de actividad, en palabras): `booking_hold.created`, `.paid`, `.expired`, `.released`, `.placed`,
`appointment.payment_waived` (con quién y por qué), `appointment.rule_skipped`, `appointment.refund_due` y
`appointment.refunded` (con cuánto se devuelve y cuánto se queda el negocio, 0.85.0), `booking_access_link.created`, `.revoked`, `chat_task.started`, `.ended`, `question_set.created`,
`.updated`, `.deleted` y `payments.duplicate`.

---

## 15. Planes

Nada de esto crea un módulo ni un precio nuevos.

| Función | Módulo que ya existe |
|---|---|
| Reglas por servicio, pago antes y enlace personal | `bookings` |
| Acciones, «Pedir datos» y preguntas del equipo | `inbox` |
| `/agendar` | `inbox` y `bookings` |
| Entender respuestas escritas con IA | `ai_agent`, dentro del presupuesto de IA del plan. Sin él, la acción funciona con botones y fechas |

Los cobros van a la cuenta de Mercado Pago o Wompi del negocio. La plataforma no recibe ese dinero ni cobra comisión.

---

## 16. Pruebas

**Reglas, página y enlace personal**
- Cualquiera, por etiqueta, por grupo dinámico y por grupo a mano; mayúsculas y tildes; perfil unido.
- ClickHouse caído: vale la última pertenencia; sin ella, no puede y no es gratis.
- El teléfono de un cliente con plan escrito en la página **no** da la hora gratis ni muestra el servicio restringido.
- Un servicio restringido responde igual que uno que no existe (código y cuerpo).
- «Pedir mi enlace»: la misma respuesta con y sin cuenta; el correo va al guardado; topes por red y por destino.
- Enlace vencido, anulado, de otro negocio y usado varias veces. Máximo 1 en total y 1 cada 30 días.
- Los servicios de antes de la migración se comportan igual.

**Apartar y cobrar**
- Se aparta, se paga a tiempo y queda **una** cita con el mismo ID y el mismo token.
- Dos avisos del mismo pago, el aviso y la revisión a la vez, y un fallo a mitad de la confirmación.
- Dos personas a la misma hora; la misma persona del equipo en dos servicios; cita contra apartado.
- Vence, y el hueco vuelve a salir aunque la tarea programada no haya corrido.
- Pago tardío con hora libre, con hora ocupada, con otro apartado vigente y con la cita ya pasada.
- PSE en proceso: extiende una vez y no dos.
- La pasarela falla al crear el enlace; no responde al vencer.
- Un pago que se mudó a otro apartado no se procesa dos veces. Un pago de alguien que ya se borró avisa al equipo.
- Pago doble: una sola cita, un aviso y una sola venta en «Dinero generado».
- Devolución de una cita futura, pasada y sin hora. Cancelar antes y después del límite. Mover sin cobrar otra vez.
- El lead «Página web nueva» sigue abierto al pagar una hora de soporte.
- Un apartado no suma en ninguna de las doce lecturas de §6.3, ni entra a grupos ni dispara automatizaciones.
- Una cuenta de cobros desconectada no vuelve gratis el servicio.

**Acciones**
- Agendar con botones, con lista y con números, en WhatsApp oficial, no oficial, Messenger, Instagram y la web.
- «El viernes en la tarde» sin IA; «me queda mejor saliendo del trabajo» con IA; una fecha inventada por la IA se rechaza.
- El asesor escribe, escribe desde la app del celular, contesta una llamada, toma, cierra o une el chat: se detiene una vez.
- La IA no responde, no hay bienvenida ni seguimiento mientras corre. Al terminar, vuelve al estado correcto.
- Dos respuestas en 2 segundos cuentan como una. Dos asesores a la vez: 409.
- Ventana cerrada, `human_agent`, número en pausa, sin plan, sin servicios: cada motivo con su texto.
- Un toque a un botón viejo, después de detener la acción, todavía agenda; un número viejo, no.
- Una pregunta de número que se puede saltar: responder «1» guarda 1, no salta.
- Las respuestas parciales quedan guardadas; no pisan lo que puso una persona; no se guarda nada sensible.

**Interfaz (Vitest)**
- `/` al principio muestra los dos grupos; en medio de una frase, solo respuestas rápidas; el atajo exacto del negocio gana.
- Teclado completo, celular a 360 px, la barra con textos largos y los motivos en gris.

**De punta a punta (Playwright)**
- Los tres casos de §2, por el chat y por la página, con las pasarelas simuladas.

**Aislamiento:** cada tabla nueva entra en las pruebas automáticas por `workspace_id`.

---

## 17. Grupos de trabajo

Un paso previo corto y cuatro grupos. Cada archivo tiene **un solo dueño**; quien necesite un cambio en uno ajeno, lo pide.

### Paso 0 — Base (primero, solo)

Las siete migraciones, los modelos (`BookingHold`, `BookingAccessLink`, `ChatTask`, `ChatQuestionSet`) con sus ayudas de
prueba (el hub no usa fábricas de Eloquent: `bookingHold()` y `bookingAccessLink()` en `Bookings/BookingFixtures.php`,
`chatTaskRunning()` y `chatTaskQuestions()` en `Inbox/ChatTaskFixtures.php`), y las firmas de §6.1 y §6.2 con su
comportamiento de hoy: todo permitido y sin pago. Además:

- **Los tres que hoy agendan pasan a `ScheduleAppointment`** (página, panel y chat), con su prueba de arquitectura.
- **Separa los archivos que tocarían dos grupos:** `saveService` y `deleteService` pasan a `BookingServiceController`;
  `manage`, `act` e `ics` de la página pública pasan a `BookingManageController`. Lo que comparten la página y la cita queda
  en `BookingPageParts` (calendario, marca, tarjeta del servicio) y `BookingTicket` (los datos de `bookings.manage`). Sin
  cambiar rutas ni respuestas.
- Registra las tablas en `ContactTables`, las acciones de §14 en `AuditActions` y `task` en el comentario de `ai_hold`.
- Crea los textos vacíos `agenda-rules.json`, `agenda-payment.json` y `chat-actions.json` en los tres idiomas, y los declara
  en las rutas de la agenda y la bandeja.
- Escribe los tipos de TypeScript de §11 (`features/agenda/types.ts`, `features/inbox/types.ts`).
- Agrega `PaymentLinkSettled` y `PaymentLinkReversed` (sin emitirlos) y el contrato `BookingChatMessages` (§8.2) con una
  versión que no hace nada.
- Registra en el catálogo de avisos los tres nuevos: «Terminó una acción», «Pagó y le falta hora» y «Pago repetido».

**Listo cuando:** la aplicación se comporta igual que antes y las pruebas siguen en verde.

### Grupo 1 — Reglas, página y enlace personal

- `Bookings/Rules/*`, `Bookings/Access/*`, `Models/BookingService.php`, `Http/BookingServiceController.php`,
  `routes/api/booking-services.php`.
- `Http/Public/{BookingPageController,BookingPageParts,PublicBooking}.php`, `routes/public/bookings.php`,
  `resources/views/bookings/{services,page,_*,access,…}` (menos `hold`).
- `Messaging/Forms/{Support/ChatForms,Actions/SendChatForm}.php`.
- `config/igr-public.php` (topes de la página).
- Interfaz: `features/agenda/{ServiceEditor,ServicesTab,PageTab}.tsx` y `ServiceRules.tsx`, `ServiceTryOut.tsx`,
  `rulesApi.ts` (nuevos). Textos en `agenda-rules.json`.

### Grupo 2 — Apartar, cobrar y devolver

- `Bookings/Holds/*`, `Bookings/Data/*`, `Bookings/Exceptions/*`, `Bookings/Contracts/*`, `Models/{BookingHold,Appointment}.php`,
  `routes/api/bookings.php`, `Bookings/Actions/*` (con `ScheduleAppointment`), `Support/{SlotFinder,ManageToken,AppointmentEvents}`,
  `Console/*`, `Bookings/ModuleServiceProvider.php`, `config/igr-bookings.php`, `Http/BookingController.php`,
  `Http/BookingHoldController.php`, `routes/api/booking-holds.php`, `routes/public/booking-holds.php` (el estado del
  apartado), `Http/Public/{BookingManageController,BookingTicket}.php`, `views/bookings/{hold,manage}.blade.php`.
- `Domain/Payments/*`, `Agency/Queries/MoneyGenerated.php`, `Notices/Jobs/NotifyAppointmentTeam.php`,
  `Privacy/Actions/*`, `Console/Commands/RetentionPurgeCommand.php` (lo de «Se borra solo» de §10), esquemas de eventos y
  `docs/eventos.md`.
- Interfaz: `features/agenda/{AgendaPage,CalendarTab,HourGrid,MonthGrid,AppointmentList,AppointmentPanel,BookDialog}.tsx`,
  `api.ts`, `model.ts` y `types.ts`. Textos en `agenda-payment.json`.

### Grupo 3 — El chat agenda y pregunta (hub)

En dos entregas:

- **3a, la agenda en el chat:** `Bookings/Chat/*` (`ChatBookingReply`, `ChatBookingIds`, `ChatSlots`, `BookingAgentTools` y
  `HoldChatMessages`, la versión real de `BookingChatMessages`), `Agent/Support/PromptBuilder.php` y los arreglos de §1.2.
- **3b, las acciones:** `Inbox/Tasks/*`, `routes/api/chat-tasks.php`, `config/igr-inbox.php`, `Inbox/ModuleServiceProvider.php`,
  los archivos de §8.7 y la función `chat_task_reader` en `config/igr-ai.php`.

### Grupo 4 — Interfaz de la bandeja

- `features/inbox/{Composer,ChatPane,ChatPremium,ConversationListPane}.tsx`, `lib.ts`, `types.ts`, `chatBus.ts`, `api.ts`.
- Nuevos: `ChatActionsMenu.tsx`, `StartBookingDialog.tsx`, `StartQuestionsDialog.tsx`, `TaskBar.tsx`, `HoldCard.tsx`,
  `QuestionSets.tsx`. Textos en `chat-actions.json`.

### Orden y dependencias

```
Paso 0 ──► Grupo 1 ─┐
       ──► Grupo 2 ─┼─► Unión: los tres casos de punta a punta, documentos y CHANGELOG
       ──► Grupo 3 ─┤
       ──► Grupo 4 ─┘   (con respuestas simuladas de §11 hasta que 3 esté listo)
```

- Los cuatro trabajan a la vez después del paso 0. El 3 usa las firmas de la base: mientras 1 y 2 no terminen, todo se
  puede agendar y nada se cobra.
- Se une en este orden: 1, 2, 3a, 3b y 4. **Se puede publicar por partes:** 1, 2 y 3a resuelven las citas con reglas y
  pago; 3b y 4, las acciones en el chat.
- `routeTexts.ts` ya declara los tres textos nuevos y su prueba acepta que un módulo siga vacío. Si una pantalla usa textos de
  otro módulo, se regenera con `UPDATE_ROUTE_TEXTS=1` y lo declarado de los vacíos se conserva.
- «Se paga antes» y «Solo algunas personas» no se muestran en el editor hasta tener 1, 2 y 3a: con menos, el chat dejaría
  una hora apartada sin mandar el enlace.
- Al unir, se actualizan `docs/modulos.md` (M11, M18), `docs/modelo-de-datos.md`, `docs/inteligencia.md`,
  `docs/cumplimiento.md`, `hub/CLAUDE.md` y `docs/CHANGELOG.md`.

---

## 18. Fuera de la primera versión

- Pagar una cita con un producto de WooCommerce.
- Devolver el dinero desde la plataforma con la API de la pasarela.
- Cupones y propinas en las citas.
- Convertir en pago una cita gratis ya agendada («esta era de soporte por horas»).
- Automatización «Apartó y no pagó». Es comercial: necesita consentimiento, horario y su evento.
- Iniciar una acción con la ventana cerrada, con una plantilla.
- El enlace personal o el de pago por plantilla de WhatsApp.
- Preguntas como un solo formulario de WhatsApp, con condiciones entre preguntas o que las inicie el agente.
- Comandos creados por el negocio y ejecutar desde el chat sus acciones propias o una automatización.
- Pausar una acción y seguirla después.
- Apartar también en Google Calendar o en Outlook mientras espera el pago.

### 18.1 Anticipos y paquetes (hechos en la 0.82.0 y la 0.83.0)

Aprobadas por el dueño; sirven a cualquier negocio que use la agenda. El diseño completo está en `anticipos-citas.md` y
`paquetes-sesiones.md`; esto es lo que se acordó antes de programar:

1. **0.82.0 Anticipos.** Pagar solo una parte para reservar (salones, clínicas, restaurantes, talleres).
   - En «Se paga antes de confirmar» se elige cuánto: todo, un porcentaje o un valor fijo.
   - La página, el chat y el agente dicen siempre las dos cifras: cuánto se paga hoy y cuánto queda para el día de la cita.
   - La cita muestra lo que falta. El equipo lo cobra con otro enlace o marca «Ya lo pagó aquí». El total se cuenta una vez.
   - Si la persona cancela, se devuelve o no lo mismo que hoy: lo que diga el servicio.
2. **0.83.0 Paquetes de sesiones.** Comprar varias y agendarlas cuando quiera (gimnasios, terapias, clases, horas de soporte).
   - Un paquete tiene nombre, cuántas sesiones, de qué servicios, precio y hasta cuándo sirve.
   - Se vende con un enlace de pago (página, chat o equipo), o el equipo lo registra a mano si ya lo pagaron.
   - Cada cita agendada descuenta una sesión y una cancelada a tiempo la devuelve. Nunca queda en negativo.
   - La persona ve cuántas le quedan en su enlace personal y el agente se lo dice cuando pregunta. El dinero cuenta al vender
     el paquete, no en cada cita.

En las dos: nada se enciende solo, los servicios de hoy siguen igual y el dinero va a la cuenta del negocio.

---

## 19. Por confirmar con el dueño

Ninguna frena el desarrollo: todo queda diseñado con la recomendación y se cambia en la configuración, salvo la 3, la 6 y
la 8, que van en el código.

1. **El precio de la hora de soporte y su duración.** *Recomendación:* 60 minutos, al precio que hoy cobran por fuera.
   Hay que ponerlo antes de encender el cobro.
2. **El tiempo para pagar.** *Recomendación:* 30 minutos. Con PSE en proceso, se da media hora más una vez.
3. **Con qué se paga primero.** *Recomendación:* enlace automático de Mercado Pago o Wompi. Comprarla como producto en la
   página web, después. Falta saber cuál de las dos cuentas tienen conectada.
4. **Cómo se marca a quien tiene plan.** *Recomendación:* la etiqueta «Plan de soporte», puesta y quitada desde Imagina
   Base según el estado del plan. Si alguien no paga su mensualidad, ¿pierde la agenda gratis ese día o al final del mes?
   Recomendado: al final del periodo pagado.
5. **La asesoría gratis.** *Recomendación:* una por persona, en total. El equipo puede dar otra a mano.
6. **Qué pasa si el asesor escribe durante una acción.** *Recomendación:* se detiene. En WhatsApp oficial,
   los horarios ya enviados siguen sirviendo. Pausar y seguir confunde más al cliente.
7. **Devoluciones.** *Recomendación:* se devuelve si cancela con 24 horas o más; siempre, si cancela el negocio; no, si no
   asiste. Conviene que un abogado revise el texto por el derecho de retracto.
8. **Quién puede agendar sin cobrar.** *Recomendación:* solo dueño y administradores, con motivo.
9. **Tope de horas gratis para clientes con plan.** Hoy no tienen. *Recomendación:* seguir sin tope y usar «Máximo por
   persona» si alguien abusa.

---

## 20. Comprobar antes de encender [verificar]

1. Mercado Pago: excluir el efectivo sin quitar PSE, la vuelta con `back_urls` y el aviso de un PSE pendiente.
2. Wompi: `redirect_url`, vencimientos de 15 a 30 minutos y si avisa transacciones pendientes.
3. Un pago real que empieza antes de vencer y se aprueba después, en las dos pasarelas.
4. Pagar dos veces el mismo enlace de Mercado Pago después de cerrarlo.
5. Las listas de WhatsApp con «Ver otros días» en iPhone, Android y WhatsApp Web.
