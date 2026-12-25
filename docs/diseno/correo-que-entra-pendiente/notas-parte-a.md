# Notas de la parte A (0.96.0): recibir los correos

Rama local `wip-096-a` en `$S/n96-a`, sobre `0e4b690a`. Migraciones `960101` y `960102`. Textos nuevos: `email-in.json` y `other-mail.json`.

## (a) Historial

**Los correos de tus clientes, en la misma bandeja que WhatsApp**

- **Conecta `ventas@tunegocio.com` en dos minutos, sin dar tu clave.** En Conexiones → Correo → «Recibir», escribes tu correo, la app ve dónde está (Gmail, Google Workspace, Outlook, Microsoft 365 u otro) y te muestra los pasos de ese sitio. Tú lo reenvías a una dirección que te damos; el original sigue en tu buzón. Hasta diez direcciones, cada una con su nombre y con la persona o el equipo al que le llega.
- **El código de Gmail ya no es un problema.** Gmail manda una confirmación a la dirección nueva, que nadie podría abrir. Aquí sale en la pantalla con el botón para confirmarla, y te avisa si la pidió una cuenta que no es la tuya.
- **¿Tu empresa usa Microsoft 365?** Suele tener bloqueado el reenvío. Te lo decimos antes de empezar, con el mensaje listo para pedírselo a quien lo administra.
- **Sabes que funciona:** te mandas un correo y lo ves llegar. Si no llega, la app te dice las tres causas más comunes en tu caso.
- **Solo entra lo que escribió una persona.** Los boletines, las facturas, los avisos automáticos y el spam quedan en «Otros correos», dentro de Conversaciones: sin sonar, sin contar como pendientes, y se borran solos a los 30 días.
- **¿Esperabas uno que quedó ahí?** Dices «Este sí es un chat» y los siguientes de esa dirección entran solos. Al revés, en un chat dices «No es un chat» y no vuelve a entrar. Lo que tu equipo dijo se ve y se olvida en los ajustes de la bandeja.
- **¿Alguien de tu equipo te reenvió el correo de un cliente?** La app encuentra quién lo escribió y te pregunta si lo pone en su chat.
- **Si dejan de llegar correos, te enteras.** Cada dirección se mide con lo que recibe siempre: ni un domingo ni un festivo cuentan. Te dice qué revisar y te deja probarlo ahí mismo.
- **Los correos con códigos o enlaces para entrar a una cuenta** (el banco, las redes) solo los abre quien administra el negocio.

**Para quien administra la plataforma**

- **Plataforma → Ajustes → Correo que entra** deja todo listo con «Preparar ahora»: crea lo que falta en Amazon sin tocar lo que ya tenías y dice, uno por uno, qué permiso o qué registro falta, listo para copiar. También se puede recibir por Cloudflare u otro servicio.
- La revisión de la instalación y un correo avisan si algo se dañó o si a nadie le está llegando nada.

Nada se prende solo: mientras no se prepare, los negocios no ven la función, y nada le escribe a un cliente.

## (b) hub/CLAUDE.md

- **Recibir correos (0.96.0, `docs/diseno/correo-que-entra.md` §9, «Lo que agregó la parte A»).** Dónde recibe la plataforma lo dice **`Email\Reception\Reception`** y nadie más: `ready()` (hay dominio y `inbound.ready_for` es el de esta vía, región y dominio), `via()` (`amazon` o `door`), `failing()` (algo de lo que recibe ya no está: avisa, no apaga). «¿Se puede conectar?» es `Mailboxes::ready()`.
- **Todo correo entra por `ReceiveEmail::accept`** (o `tooLarge`, con las cabeceras). Amazon: `SesInboundController` → `AmazonInbox` (baja, guarda y después borra de Amazon; 503 si algo falla; `igr:mail:sweep` recoge cada 10 minutos lo que se quedó). La otra puerta: `MailDoorController` → `MailDoor` (`X-IGR-Signature` = HMAC-SHA256 de `{hora}.{destinatario}.{sha256 del cuerpo}`). Sus topes van en tres sitios que revisa `MailDoorTest`: `WebhookBodyLimit`, `post_max_size` (28M) y Caddy (30 MB).
- **`ReceivingSetup`** intenta todos los pasos que no dependen entre sí y dice el permiso exacto. Un paso nuevo va en `STEPS` y en `platformSettings.inbound.steps`. Nunca activa ni cambia un conjunto de reglas ajeno. En las pruebas nunca se llama a Amazon: `Support/ReceptionFixtures.php` trae uno de mentira.
- **Un buzón es una cuenta que recibe y no envía** (`ChannelAccount::MAILBOX`): no entra en `ChannelHealth::check`, no se maneja por `channels/*` salvo para quitarla (`DELETE channels/{id}`), y lo de sus rutas es `mailboxes/*`. «A quién le llega» es una regla del reparto (`Inbox\Support\AccountRoute`), no una columna.
- **`HandleInboundEmail` decide qué es un chat, en este orden:** los `MailTaker` (nunca con un spam que se dejó pasar), lo que dijo el equipo (`MailSenders`), quién lo escribió, el tope por hora (`inbound_mail.per_hour`, 20). Un motivo nuevo va en `InboundEmail::REASONS`, en `otherMail.reason` y en `otherMail.why`.
- **De qué dirección se habla** al recordar es `InboundEmail::sender()` (el remitente de un programa; quien escribe, si es una persona). `senderProven()` y `proven()` dicen si su dominio la firmó: sin eso, ni entra un spam ni se toca nada de la persona.
- **Lo que se rescató a mano lleva `payload.mail.other` y `no_ai`:** no lo contesta la IA ni empieza una automatización. Uno reenviado lleva además `mail.passed_by`.
- **Quién ve «Otros correos»:** `OtherMail::visible()`; lo que trae con qué entrar a una cuenta (`MailAccess`), solo quien administra. Nunca se devuelve el HTML ni un enlace dentro del texto.
- **Dejaron de llegar (`MailSilence`, `MailRhythm`, `MailIsBack`):** problema `ChannelFault::QUIET`, con el mismo camino de avisos de los canales. Una causa nueva por proveedor va en `MailSilence::message`. Volver a conectar pasa por `Mailboxes::startOver`.
- **`SnsMessageVerifier::check($mensaje, $temas)`:** el tema de los correos que entran no sirve en `/webhooks/ses`, ni al revés. `topicAllowed` ya no existe.
- **`DnsResolver::mx()`** devuelve `null` si no se pudo mirar y `[]` si el dominio no recibe: no son lo mismo, y con `null` no se sigue.
- Panel: `features/mailboxes` (la pestaña «Recibir»), `features/inbox/mail` (lo de la bandeja) y `features/platform/ReceptionSettings.tsx`. Pruebas: `tests/Feature/Messaging/{MailReception,MailDoor,MailboxApi,GmailConfirmation,OtherMail,MailSilence}Test.php`, `tests/Feature/Platform/InboundMailSettingsTest.php`, `tests/Tenancy/InboundMailTenancyTest.php` y `tests/Unit/Messaging/MailRhythmTest.php`. «Recepción lista» en una prueba: `config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()])` después de poner el dominio.

En `infra/`: el Caddyfile tiene la ruta `/webhooks/mail/*` con su tope y sin la clave en el registro; el anterior quedó en `infra/caddy/history/0.95.0.Caddyfile`. Hay que cambiar ese nombre si la 0.95.0 se publica con otro número.

## (c) Asistente

Para `knowledge.md`. La pantalla nueva es `/w/{ws}/bandeja/otros-correos`; lo demás está en Conexiones.

En «Conexiones»:

> - **Recibir correos en la bandeja:** Conexiones → Correo → «Recibir» → «Recibir un correo aquí». Escribes tu correo, eliges a quién le llega y la app te da una dirección. Pones un reenvío de tu correo a esa dirección y te mandas un correo para probar. No se pide la clave y el original sigue en tu buzón. Hasta 10 direcciones. Lo conecta quien maneja las conexiones.
> - **Si no sale la opción,** la plataforma todavía no puede recibir correos: escríbele a soporte.
> - **Gmail:** Configuración → «Ver todos los ajustes» → «Reenvío y correo POP/IMAP» → «Añadir una dirección de reenvío», pega la que te dimos y sigue. Gmail manda una confirmación que sale en nuestra pantalla: toca «Confirmar en Google». Después elige «Reenviar una copia del correo entrante a…» con «conservar la copia de Gmail en Recibidos» y «Guardar cambios». Para solo una parte, crea un filtro con «Reenviarlo a»: la app te da el texto. Gmail no reenvía lo que manda a spam.
> - **Google Workspace:** los mismos pasos. Si no ves la opción, quien administra el correo tiene apagado el reenvío: la app te da el mensaje para pedírselo.
> - **Outlook.com o Hotmail:** Configuración → Correo → «Reenvío e IMAP» → «Habilitar reenvío», pega la dirección y «Guardar».
> - **Microsoft 365:** Configuración → Correo → «Reenvío» → «Habilitar reenvío» → «Guardar». Antes, quien administra el correo tiene que permitirlo: suele venir bloqueado. La app te da el mensaje. Si te llega un rebote con «5.7.520 Access denied», es eso.
> - **Otro (tu hosting, Zoho…):** busca «Reenvío» o «Redirección» donde administras el correo y deja una copia en tu buzón. Si te manda un código, está en Conversaciones → «Otros correos».
> - **«Llegó, pero sin decir quién escribió»:** en la regla de tu correo usa «redirigir» en vez de «reenviar».
> - **«Dejaron de llegar correos»:** casi siempre alguien apagó el reenvío en ese buzón. La tarjeta dice qué revisar y «Probar ahora» lo comprueba. El aviso se quita solo con el primero que vuelve.
> - **Para contestar** desde el chat hay que conectar también el envío, en la pestaña «Enviar».

En «Conversaciones»:

> - **«Otros correos»** (Conversaciones → «Más»): los que llegaron y no abrieron un chat, con el porqué: boletines, avisos automáticos, rebotes, spam y lo que mandó tu propio equipo. Se borran solos a los 30 días. Si buscas un correo y no está en la bandeja, míralo ahí.
> - **«Este sí es un chat»** lo pasa a la bandeja; si dejas marcada la casilla, los siguientes de esa dirección entran solos. **«No es un chat»**, en el menú del chat, hace lo contrario. Lo recordado está en Conversaciones → Ajustes → «Direcciones recordadas».
> - **«No puedo abrir un correo»:** si trae un código o un enlace para entrar a una cuenta, solo lo abre quien administra el negocio. Del spam se ve quién dice ser y el asunto.
> - **«Mandó más de 20 correos en una hora»:** los primeros están en su chat y los demás en «Otros correos».

Para quien administra la plataforma:

> - **Correo que entra** (Plataforma → Ajustes): escribe el subdominio que propone la app, guárdalo y toca «Preparar ahora». Si falta un permiso de Amazon, dice cuál y trae la política para copiar; si falta el registro MX, su valor. Nunca pongas ese MX en un dominio que ya recibe correo.
> - **«Desde el … no le llega nada a nadie»:** varias direcciones se callaron a la vez, así que lo más probable es que falle la recepción y no los negocios. Revisa que el registro MX del subdominio siga como estaba, toca «Revisar otra vez» y manda un correo de prueba a una de las direcciones. A los negocios no se les avisa.

## (d) Pendientes, choques y decisiones

**Sin confirmar con un correo o una cuenta de verdad** (también en `docs/guias-conexiones.md` §4). Ninguna pantalla lo afirma:

1. Cómo es por dentro el mensaje de confirmación de Gmail. Se reconoce por la firma de Google y la forma del enlace, con el código de respaldo. **Es lo primero que conviene probar con una cuenta real.**
2. Que Amazon reciba en un subdominio con solo el dominio principal comprobado. Si no le basta, la pantalla da los tres CNAME del subdominio.
3. Cómo anota Amazon el destinatario y el veredicto dentro del correo guardado (`Received … for`, `X-SES-Spam-Verdict`): solo lo usa la barrida de cada 10 minutos.
4. Que el Worker de Cloudflare mande un cuerpo de hasta 25 MB con `fetch`, y cuánto permite el plan gratuito.
5. A qué servidores apunta el MX de Google y de Microsoft: de ahí sale el sitio que se propone, y la persona lo puede cambiar. No está en los hechos.

**Decisiones** (las del diseño están en `correo-que-entra.md` §2.1, §2.2, §3.1 y §6.1)

1. **Lo listo es para un dominio y una vía** (`inbound.ready_for`): una falla de después avisa a quien administra, pero no les quita la función a los negocios. Cambiar el dominio, la vía o la parte fija con negocios conectados pide confirmarlo.
2. **La regla propia va de primera en el conjunto que ya estaba activo, sin detener las demás.** De última, una regla ajena con «Stop» nos dejaría sin correos.
3. **El plan frena conectar, no recibir:** quien pierde el módulo de la bandeja no pierde correos mientras lo resuelve.
4. **El código de otro proveedor** (Zoho, un hosting) no se reconoce solo: queda en «Otros correos» con su enlace a la vista, y los pasos lo dicen.
5. **Un spam que se deja pasar necesita la firma del dominio** la próxima vez. Sin eso, cualquiera entraría a la bandeja con el nombre de un cliente. Uno con virus, nunca.
6. **Lo rescatado a mano no lo contesta la IA ni empieza automatizaciones:** ya lo está mirando una persona, y muchos son de una máquina.
7. **Un reenviado que pasó por varias manos** (de la gerencia a la recepción y de ahí aquí) es de quien escribió de afuera. Si lo escribió el mismo negocio, no se propone como el de un cliente.
8. **«Otros correos» lo ve quien ve todos los chats;** los demás, lo de sus direcciones y las que no tienen destino. Los correos con códigos, solo quien administra: muchos negocios tienen el banco a nombre de `ventas@`.
9. **El silencio se mide con el ritmo de cada dirección** y solo en las que reciben casi todos los días. Si varios negocios se callan a la vez, el aviso es para la plataforma y no para ellos.
10. **La política de privacidad de la plataforma** cuenta que se reciben correos en cuanto está lista la recepción, y la guía de cada negocio nombra a Amazon si es quien los recibe. Con otro servicio, quien administra tiene que decirlo en la suya.
11. **Un segundo archivo de textos, `other-mail.json`:** la bandeja y los ajustes no tienen por qué bajar los textos de conectar.

**Para las otras partes**

- **B:** el payload de un correo trae `mail.other` (por qué no habría sido un chat) y `mail.passed_by`; con cualquiera de los dos, el agente no contesta (`no_ai`). `provenFor` es la regla para dar datos. La línea del chat `other_mail` ya se pinta. Al terminar la prueba, si no hay con qué contestar, el asistente lleva a «Enviar».
- **C:** `PATCH mailboxes/{id}` ya acepta `bank_notices` y la API lo devuelve. El lugar del interruptor está marcado en `MailboxDialog.tsx`; no se muestra porque todavía no hace nada. Un correo que se queda la C cuenta como que el reenvío funciona, y en la prueba dice «Funciona». Tu `MailTaker` va antes de que se decida si es un chat, pero **nunca recibe un spam**: si Amazon marca así un aviso del banco (un reenvío puede perder parte de lo que lo prueba), queda en «Otros correos» y tu parte no lo ve. Conviene decirlo en la pantalla donde se enseña el banco.

**Pendiente**

- Probar la recepción con la cuenta de Amazon y un Gmail de verdad (los cinco puntos de arriba) antes de anunciarla.
- Un filtro de correo por delante del buzón (Mimecast, Proofpoint…) hace que el sitio salga como «otro». La persona lo cambia a mano.
