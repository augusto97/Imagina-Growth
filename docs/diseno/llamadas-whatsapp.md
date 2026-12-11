# Llamadas de WhatsApp en la bandeja (0.35.0, en la hoja de ruta)

> Parte de la hoja de ruta de `docs/estrategia.md` §8. Lee antes `docs/modulos.md` M07 y M11, `docs/cumplimiento.md`
> §4 y §5 y `hub/CLAUDE.md` §8. Métrica que mueve: ventas desde conversaciones. Validado contra la documentación
> oficial de Meta (Cloud API Calling) el 11 de diciembre de 2026; lo marcado **[verificar]** se confirma con una app y
> un número reales antes de construir.

---

## 1. Qué es

El cliente toca «Llamar» en el chat de WhatsApp del negocio y **una persona del equipo contesta desde la bandeja**, en
el navegador, sin otro programa ni otro teléfono. La llamada queda en la historia del chat («Llamada de 4 min, la
atendió Ana») y cuenta en los resultados como parte de esa conversación.

Decisiones de producto (del dueño, no negociables):

- **Solo con la API oficial** (WhatsApp Cloud API de Meta). Los números no oficiales (Imagina Whats y Zender) no tienen
  llamadas en la plataforma.
- **Contesta una persona.** El agente con IA nunca contesta ni hace llamadas, no habla por voz y no escucha la
  llamada. No hay contestador automático ni menú de opciones por voz.
- **Sin grabación ni transcripción.** El hub manda siempre `recording` y `transcription` en `DISABLED` y no guarda
  audio. Solo guarda los datos de la llamada (quién, cuándo, cuánto duró y quién la atendió).

## 2. Lo que dice Meta (validación)

Fuente: [Cloud API Calling](https://developers.facebook.com/documentation/business-messaging/whatsapp/calling), sus
páginas de llamadas que hace el cliente, llamadas que hace el negocio, permisos, precios y referencia.

| Tema | Lo que dice la documentación | Qué significa para nosotros |
|---|---|---|
| Disponibilidad | Las llamadas que hace el cliente están donde está la Cloud API. Las que hace el negocio, en todos esos países menos Estados Unidos, Canadá, Egipto, Vietnam y Nigeria | Colombia y México, sí. Venezuela no aparece en ninguna exclusión **[verificar]** |
| Requisitos del número | En la Cloud API (no en la app de WhatsApp Business), suscripción al campo `calls` del webhook, permiso `whatsapp_business_messaging` y un **límite de al menos 2.000 destinatarios únicos al día** | Un número nuevo (límite de 250) no puede activar llamadas todavía: la pantalla lo dice en palabras y cuándo podría. Los números en **coexistencia** (app + API) probablemente no pueden **[verificar]** |
| Activar | `POST /{phone-number-id}/settings` con `calling.status`, `call_icon_visibility`, `call_hours` (horario semanal con zona horaria, hasta 2 franjas por día y 20 días especiales) y `callback_permission_status` | El horario de llamadas sale del **horario único del negocio** (A11, 0.34.0) con sus festivos; fuera de él Meta no deja llamar |
| Llamada entrante | Webhook `calls` → `connect` con la oferta SDP; el negocio responde `pre_accept` y luego `accept` con la respuesta SDP, o `reject`; hay unos **30 a 60 segundos** para contestar; si no, el cliente ve «No contestada» y llega `terminate` | La bandeja tiene que sonar en vivo (Reverb) y la respuesta debe salir en segundos |
| Audio | WebRTC (ICE + DTLS + SRTP) con Opus; también SIP (que apaga los webhooks y la API de llamadas del número) | El navegador de quien atiende es el extremo WebRTC; el hub solo pasa la señal (SDP). Sin SIP ni servidor de medios en la primera versión |
| Fin | `terminate` desde cualquiera de los dos lados; el webhook trae `status`, inicio, fin y duración | Se guarda el registro de la llamada; el negocio siempre manda `terminate` al colgar |
| Grabación | `recording` y `transcription` existen en la API, con aviso hablado a las dos partes | Siempre `DISABLED` |
| Precio | Las llamadas que hace el cliente son **gratis**. Las del negocio se cobran por minuto (pulsos de 6 s) según el país del número llamado | Las entrantes no le cuestan nada al negocio. Las salientes las paga a Meta desde su cuenta, como los mensajes (`cumplimiento.md` §5) |
| Llamadas del negocio | Necesitan permiso del cliente (mensaje con botón o plantilla; temporal de 7 días o permanente), máximo 1 pedido cada 24 h y 2 cada 7 días; 4 llamadas seguidas sin contestar quitan el permiso; hasta 100 llamadas conectadas cada 24 h por número. Con `callback_permission_status`, quien llamó da permiso temporal para devolverle la llamada. En Colombia y México hay «llamadas por calidad», sin pedir permiso salvo que el cliente lo haya negado | La segunda parte (devolver la llamada) es posible y tiene reglas claras |
| Botón y enlace | Botón `voice_call` en mensajes y plantillas; enlace `wa.me/call/{número}` (no funciona en WhatsApp de escritorio) | «Llamar por WhatsApp» en el botón flotante, el chat de la web y las campañas |
| Reportes | El webhook de fin trae la duración; `call_analytics` da costo, llamadas completadas y duración promedio | Cifras de llamadas en el estudio y en Resultados |

Lo que la documentación no dice y se prueba antes de construir **[verificar]**: que el navegador pueda ser el extremo
WebRTC sin un servidor de medios (la oferta de Meta usa ICE estándar, así que se espera que sí); si hace falta TURN
propio detrás de firewalls estrictos; cuántas llamadas simultáneas permite un número; el tope de duración; los números
en coexistencia y Venezuela.

## 3. Cómo funciona

### 3.1 Primera parte: el cliente llama y una persona contesta

1. **Activar** (Conexiones → WhatsApp → el número oficial → «Llamadas»): solo el dueño o un administrador. La pantalla
   revisa los requisitos y dice cuál falta («Tu número todavía puede escribirles a 250 personas al día; las llamadas
   necesitan 2.000»). Al activar, el hub manda `calling.status = ENABLED`, el horario del negocio como `call_hours`
   (con los festivos del país) y `callback_permission_status`. Si el horario cambia, se vuelve a mandar.
2. **Quién recibe:** las personas del equipo que atienden la bandeja y tienen el permiso «Contestar llamadas», con la
   bandeja abierta y su estado «Disponible». Se respeta el reparto de chats: suena primero quien tiene el chat
   asignado; si no contesta en 15 segundos, o el chat no tiene a nadie, suena a todos los disponibles.
3. **Suena:** llega `connect` → el hub crea la llamada (`ringing`), la asocia al contacto y a su conversación (la crea
   si no existe, como un mensaje entrante) y avisa por Reverb. En la bandeja aparece la tarjeta de la llamada con el
   nombre, su último mensaje y «Contestar» o «Rechazar», con sonido y aviso del navegador.
4. **Contestar:** el navegador pide el micrófono (la primera vez explica por qué), crea la conexión WebRTC con la
   oferta de Meta, manda su respuesta SDP al hub y el hub hace `pre_accept` y `accept` con `recording` y
   `transcription` en `DISABLED`. La primera persona que contesta se queda la llamada; a las demás deja de sonarles.
   Si nadie contesta antes del tiempo de Meta, el hub manda `reject`.
5. **En la llamada:** silenciar, colgar, el tiempo que lleva y el chat a la vista para escribir o anotar mientras
   habla. El agente con IA se pausa en ese chat mientras dura la llamada, como cuando una persona responde.
6. **Al colgar:** `terminate` → la llamada queda `completed` con su duración y quién la atendió. En la historia del
   chat: «Llamada de 4 min · la atendió Ana» o «Llamada perdida». Una llamada perdida deja el chat esperando a una
   persona (`WaitingChats`) y sale en «Hoy».
7. **Fuera de horario:** Meta no deja llamar fuera del horario del negocio. Si la llamada llega y nadie está
   disponible, se rechaza al instante y el chat recibe la ausencia automática de la 0.32.0, si está prendida.

### 3.2 Segunda parte: devolver la llamada

«Llamar» en el chat solo cuando hay permiso: el del cliente que acaba de llamar (permiso temporal de 7 días) o uno
pedido con el botón de Meta («¿Te podemos llamar?»). Pedir permiso respeta los topes de Meta (1 cada 24 h y 2 cada 7
días) y la ventana de 24 horas. Una llamada que hace el negocio para vender es comercial: pasa por el horario legal de
`SendPolicy` (Ley 2300 en Colombia, `cumplimiento.md` §4; nunca domingos ni festivos) y por el límite de frecuencia.
El costo por minuto se muestra antes de llamar. La IA nunca inicia llamadas.

### 3.3 Fuera de alcance

Grabar o transcribir llamadas, el agente con IA por voz, contestador o menú por voz, SIP o centrales telefónicas,
llamadas por números no oficiales, por Instagram o Messenger, videollamadas y llamadas de grupo. La bandeja en el
celular contesta mientras la página está abierta; que suene con el teléfono bloqueado necesita una app nativa y queda
para después.

## 4. Datos

Tabla nueva `calls` (todo con `workspace_id`): `conversation_id`, `contact_id`, `channel_account_id`,
`provider_call_id` (único por cuenta), `direction` (`in` | `out`), `status` (`ringing`, `answered`, `completed`,
`missed`, `rejected`, `failed`), `answered_by` (usuario), `started_at`, `answered_at`, `ended_at`,
`duration_seconds`, `cost_minor` y `currency` (solo las salientes, de `call_analytics`) y `end_reason`. **Sin audio ni
texto de la llamada.** El SDP no se guarda: solo pasa por la memoria del proceso y por el canal privado de Reverb de
quien contesta. Exportar y borrar los datos del contacto incluyen sus llamadas. El evento de la historia del chat es
`call` (`ConversationEvent`), con la duración y quién atendió.

## 5. Medición

- **Estudio y Resultados:** llamadas recibidas, contestadas, perdidas, tiempo hasta contestar y duración promedio,
  por persona y por día. La tasa de llamadas perdidas sale en las recomendaciones si sube.
- **Ventas:** una llamada es parte de la conversación. Un pedido que llega después de una llamada cuenta en «ventas
  desde conversaciones» con la misma regla del chat (`MoneyGenerated::fromConversations`), sin una cifra aparte.

## 6. Seguridad y cumplimiento

- El webhook se verifica con la firma de Meta como los demás (`X-Hub-Signature-256`).
- Solo quien tiene el permiso «Contestar llamadas» recibe la señal de una llamada; el canal de Reverb es privado por
  usuario y por espacio de trabajo.
- Sin grabación: no hay aviso de grabación que dar ni audio que proteger. La política de privacidad dice que las
  llamadas no se graban y que se guardan su fecha, su duración y quién atendió.
- Las llamadas que hace el negocio son comunicaciones comerciales cuando venden: horario legal, festivos y límite de
  frecuencia de `SendPolicy`, igual que un mensaje de marketing.

## 7. Plan

1. **Prueba con una app real** (antes de escribir la versión): activar llamadas en un número oficial con límite de
   2.000, contestar desde Chrome y Safari solo con WebRTC del navegador, medir el tiempo de conexión, probar detrás de
   una red corporativa (¿hace falta TURN?), dos llamadas a la vez, coexistencia y un número de Venezuela.
2. **0.35.0 — Primera parte:** activar con requisitos en palabras, horario desde el horario único, sonar y contestar en
   la bandeja, llamada perdida, historia del chat, cifras y pruebas (webhook con firma, aislamiento por espacio de
   trabajo, quien no tiene el permiso no recibe la señal, `recording` siempre `DISABLED`).
3. **Después — Segunda parte:** devolver la llamada con permiso, «¿Te podemos llamar?», costo antes de llamar y
   `SendPolicy`, y el botón «Llamar por WhatsApp» en el botón flotante, el chat de la web y las plantillas.
