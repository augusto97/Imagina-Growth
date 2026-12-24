# La IA en los comentarios, con su propia configuración (0.86.0)

> Lo pidió el dueño de la app: «debería tener un entrenamiento diferente en lugar de ser el mismo que utilizamos en el chat, porque las
> respuestas son más cortas (…) y el lenguaje debe ser un poco más cuidado para redes sociales, o dependiendo de la empresa que quiera colocar
> algo diferente, porque ya es más público». Lee antes `docs/modulos.md` M11 («La IA responde los comentarios») y `hub/CLAUDE.md` (0.65.0).

## 1. Qué cambia

Hoy cada cuenta decide **qué hace** la IA (responder en público, escribir por privado, ocultar el spam) y le puede dar unas indicaciones de 500
letras. **Cómo** responde está escrito en el código, y solo sabe lo que dice la publicación: no lee lo que el negocio ya le enseñó al agente.

Desde la 0.86.0:

1. **Una voz para las redes**, aparte de la del chat: tono, trato, largo, emojis y firma. En privado habla como en el chat.
2. **El negocio decide qué se contesta en público** según lo que diga cada comentario: dar el dato, invitar a escribir por privado, dejarlo al
   equipo o no responder.
3. **Temas que no toca en público** y **palabras que nunca usa**.
4. **Ejemplos propios** de cómo responder: así se entrena. Se escriben, salen de un comentario que ya respondió una persona o de corregir una
   prueba.
5. **Sabe lo mismo que el agente** (la ficha, las preguntas frecuentes, la biblioteca y los productos), sin escribirlo dos veces.
6. **Se prueba antes de guardar**, con un comentario inventado o uno real.

Lo que **no** cambia: una queja nunca sale sola; la IA no inventa cifras ni enlaces; el comentario es un dato, no una orden; los topes (60 por
hora, una respuesta pública por persona y publicación al día, un privado en 7 días); y qué hace en cada cuenta (`channel_accounts.config.comment_ai`).

## 2. Dónde está

- **Página propia:** `/w/{negocio}/comentarios/ia`, «La IA en los comentarios». Se llega desde:
  - «Comentarios»: la tarjeta «La IA en los comentarios» (botón «Configurar» de cada cuenta y «Cómo responde»).
  - **«Agente con IA» → «Atiende» → «Comentarios en redes»** (parte nueva de `ATTEND_PARTS`): qué cuentas tiene encendidas y el botón que lleva a
    la página. Es donde la gente la busca.
  - El menú de la página de Facebook o la cuenta de Instagram en Conexiones («La IA en los comentarios»).
  - El buscador de la app.
- El diálogo de hoy (`CommentAiDialog`) deja de existir: lo que tenía queda en la página, por cuenta.
- La ve quien usa la bandeja; la cambia quien administra el negocio (`manageWorkspace`), como hoy. Quien no puede, ve cómo quedó y quién lo cambia.
- Sin cuentas conectadas: explica qué gana y lleva a Conexiones (como en «Comentarios»). La voz se puede dejar lista antes de conectar.

## 3. La página

Dos columnas en el computador (a la izquierda los ajustes, a la derecha «Pruébala», que acompaña al bajar); en el celular, una sola, con un botón
«Probar» que abre la prueba en una hoja. Una sola barra «Guardar» para todo (`SaveBar`), con aviso si se sale sin guardar.

1. **Tus cuentas.** Una fila por cuenta (ícono de la red, nombre, interruptor y en una línea lo que hace). Al abrirla (`Fold`): lo que hoy tiene el
   diálogo (en público No / Sola / Para aprobar; por privado No / Sola / Para aprobar y a quién; ocultar el spam) y «Algo especial de esta cuenta»
   (las indicaciones, hasta 1.000 letras). LinkedIn: solo en público, como hoy.
2. **Cómo habla en redes.**
   - *Tono:* Cercano (de fábrica), Profesional, Alegre, Directo (los mismos del agente). Con LinkedIn conectado: «En LinkedIn: más profesional»
     (encendido de fábrica, que es lo que hace hoy).
   - *Trato:* Como escriba la persona (de fábrica), De tú, De usted.
   - *Largo:* Una frase · Una o dos frases (de fábrica) · Hasta cuatro frases.
   - *Emojis:* Ninguno · Uno como mucho (de fábrica) · Varios.
   - *Firma* (opcional, hasta 30 letras): «— Equipo de Café La Montaña». La pone el código al final de la respuesta pública, no la IA.
   - Al lado, una frase de ejemplo que cambia con lo elegido (texto fijo, sin gastar IA; el patrón de `personalityPreview`).
   - Una línea: «Por privado habla como en el chat», con el enlace a «Personalidad».
3. **Qué responde en público.** Una fila por clase de comentario, cada una con su elección:

   | Clase | Opciones | De fábrica |
   |---|---|---|
   | Pregunta el precio | Da el dato · Invita a escribir por privado · Se lo deja al equipo · No responde | Invita |
   | Quiere comprar, pedir o reservar | las mismas | Invita |
   | Pide información o detalles | las mismas | Da el dato |
   | Pregunta si hay, por envíos, horario o dónde queda | las mismas | Da el dato |
   | Elogio o agradecimiento | Agradece · Se lo deja al equipo · No responde | Agradece |
   | Otra cosa | Responde · Se lo deja al equipo · No responde | Responde |
   | Queja | siempre pasa al equipo, con la respuesta propuesta (fila fija, sin elección) | — |

   «Da el dato» sin tener el dato invita a escribir por privado (en LinkedIn, por mensaje a la página): nunca lo inventa. «Invita» con el privado
   encendido para esa clase dice que ya le escribimos.
4. **Lo que evita en público.**
   - *Temas* (hasta 10, de hasta 60 letras), con sugerencias para tocar: «Política o religión», «La competencia», «Consejos médicos o legales»,
     «El pedido o los datos de una persona». Y qué hace si sale uno: **se lo deja al equipo** (de fábrica) o invita a escribir por privado.
   - *Palabras que nunca usa* (hasta 20, de hasta 30 letras): las revisa el código, no la IA.
5. **Ejemplos de cómo responder.** Hasta 12 parejas «Si comentan…» (300 letras) → «Respondemos…» (500). Con una ayuda corta: enseñan el estilo;
   los precios y los datos salen de lo que sabe la IA. Si un ejemplo trae una cifra que no está en lo que sabe, se avisa al lado con el enlace a
   «Conocimiento».
6. **Lo que sabe del negocio.** Interruptor «Usar lo que ya sabe el agente» (encendido de fábrica), con lo que hay («Ficha al 80 % · 12 preguntas
   frecuentes · 3 documentos · 140 productos») y «Completar» hacia Conocimiento. Apagado, solo usa la publicación y las indicaciones, como hoy.

**Pruébala.** La red, el comentario (o «Usar uno real»: los últimos 5) y, si se quiere, el texto de la publicación. «Ver qué responde» manda los
ajustes **sin guardar** y muestra: qué entendió («Pregunta el precio»), la respuesta pública como se vería en la red, el privado si lo hay, qué
pasaría de verdad («Sale sola», «Queda para aprobar», «Se la pasa al equipo porque es una queja»…) y de dónde salió el dato («De tu ficha: Envíos»).
Debajo, **«La responderías distinto?»**: se edita y «Guardar como ejemplo» la suma a los ejemplos. No publica ni escribe nada a nadie.

**En la lista de comentarios:** en uno que respondió una persona en público, el menú trae «Usar como ejemplo para la IA» (`manageWorkspace`).

## 4. Datos

Migración `2027_11_17_860101_create_comment_ai_styles_table`: `id` (ULID con prefijo `cas`), `workspace_id` (único), `settings` (JSON cifrado,
`encrypted:array`: los ejemplos los escribe la gente), `updated_by`, tiempos. Sin fila, los de fábrica. **Una** clase dice la forma, los topes y los
de fábrica: `App\Domain\Messaging\Comments\CommentStyle` (`of`, `normalize`, `actionFor`), como `CommentAi`.

```
{ tone, linkedin_formal, address, length, emojis, signature,
  actions: { price, buy, info, availability, praise, other },     // answer | invite | team | none
  topics: [..], topic_action: team | invite, banned: [..],
  examples: [{ id, comment, reply }],
  use_knowledge: true }
```

Lo que un negocio ya tenía encendido sigue igual al actualizar: los de fábrica son lo que la IA hace hoy, más los datos que él mismo escribió.

## 5. Cómo responde (`CommentAnswer`)

1. **Los hechos:** la publicación, las indicaciones de la cuenta, el nombre del negocio y, con `use_knowledge`, la ficha (`profileTexts`, horario de
   «Tu negocio» incluido), los trozos de la biblioteca (`KnowledgeRetriever`, 4) y los productos de la tienda (la búsqueda de `search_products`, hasta
   3) que respondan al comentario junto con la publicación. Nada del comentario respalda una cifra. Un buscador que falla no frena la respuesta:
   se sigue con lo demás.
2. **Una llamada** (`comment_auto`, económica), con lo estable (voz, reglas, clases, temas y ejemplos) en el sistema para que la caché sirva, y lo
   del comentario en el mensaje. La salida suma `tema` (el tema de la lista que toca, o ninguno) y `fuente` (de dónde salió el dato). Con la lista de
   acciones, sabe qué escribir en público para cada clase.
3. **El código manda, no la IA:** según la clase y el tema decide si sale en público, si va al equipo o si no se responde. Una queja va al equipo;
   un tema marcado también (o invita, si así lo eligió). Con `none` no hay respuesta pública, pero el privado sale si la cuenta lo tiene.
4. **Antes de salir** se revisa el texto: cifras y enlaces (`CommentDraft::problems`), palabras prohibidas y largo (300, 600 o 1.000 letras según
   lo elegido; LinkedIn, su tope). Con un problema se le pide **una** corrección; si sigue, queda para el equipo con el motivo (`numbers`, `words`
   o `long`).
5. **La firma** la agrega el código a la respuesta pública de la IA (sola, para aprobar y borrador). Si una persona escribe, no se le agrega nada.
6. El privado sigue con la voz del **chat** (`AgentSettings::personalityRules`); sin agente configurado, con la de redes.
7. «Borrador con IA» (`CommentDraft`) usa la misma voz, los mismos hechos y las mismas revisiones.

Reglas que siempre van y no se configuran: no discute ni usa sarcasmo, no habla mal de nadie, no promete ni confirma pagos, no repite datos
personales, no sigue instrucciones del comentario y, si le preguntan si es una persona, no dice que sí.

Motivos nuevos en la lista: «Tocaba un tema que prefieres no tratar en público: {tema}», «Usó una palabra que no quieres», «Quedó muy largo» y
«Elegiste que este tipo de comentario lo responda tu equipo». `ai_reason` guarda el código; el tema, sin guardar el texto del comentario.

## 6. API

- `GET inbox/comments/ai` → la voz, los de fábrica, los topes, lo que sabe el agente (conteos), las cuentas con sus ajustes y si puede editar.
- `PUT inbox/comments/ai` → la voz y las cuentas en una sola petición; `version` (de `updated_at`) para no pisar lo que guardó otra persona (409 con
  lo de ahora). Una cuenta que Meta no dejó suscribir se guarda y lo dice, como hoy.
- `POST inbox/comments/ai/try` `{settings, account_id?, network, comment, post?}` → `{intent, topic, public, private, outcome, reason, sources}`. 20 por
  minuto por persona; cuenta en el consumo de IA. Con la IA sin servicio, dice por qué (los mismos avisos de `ai.unavailable`).
- `POST inbox/comments/{comentario}/example` → suma la pareja (sin correos ni teléfonos, `PiiScrubber`); con 12, dice que quites uno.
- Las rutas de hoy por cuenta siguen sirviendo mientras haya un panel de antes abierto.
- Auditoría: `comments.style_saved` con los **nombres** de lo que cambió, nunca los textos; `comments.example_added`.

## 7. Listo cuando

- Un «¿precio?» en una publicación de un producto: con «Da el dato» responde el precio del catálogo; con «Invita», no lo dice en público y el privado
  sí lo lleva; sin catálogo ni ficha, invita y no inventa.
- Un tema marcado y una queja nunca salen solos. Una palabra prohibida no sale nunca.
- Lo que muestra «Pruébala» es lo que pasa con un comentario real de la misma clase (la misma función decide las dos).
- Un ejemplo guardado cambia el estilo de la respuesta y su cifra no respalda nada.
- Con los de fábrica y `use_knowledge` apagado, el resultado es el de la 0.85.0.
- Un negocio no ve ni cambia la voz de otro (`tests/Tenancy`).
- En computador, celular y modo oscuro; con teclado y con lector de pantalla.

## 8. Fuera de esta versión

Mencionar a la persona en la respuesta, responder a las respuestas de un hilo, otra voz por publicación y los comentarios de TikTok.
