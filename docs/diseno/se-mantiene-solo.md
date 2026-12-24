# Se entiende y se mantiene solo (0.89.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.89.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.89.0 |
|---|---|---|
| **«¿Qué hago hoy?»** | Hay cinco tarjetas que piden algo y un correo que cuenta lo de ayer sin decir qué hacer | Hasta tres puntos, cada uno con su cifra y un botón que deja el arreglo listo para aprobar |
| **«¿Mis automatizaciones están sirviendo?»** | Dicen «Activa» aunque hace dos semanas no entre nadie | Un estado en palabras: funcionando, por revisar, no está enviando o esperando, con la causa y cómo se arregla |
| **«¿Cómo las mejoro?»** | Hay cifras, y cada quien saca su conclusión | Una mejora por semana, con el cambio ya hecho en el borrador y lo que pasó después |
| **Empezar de cero** | Se elige «Salud» y hay que escribir casi todo | Se elige «Clínica dental» y queda en borrador el agente, las preguntas, el embudo, las automatizaciones y las pruebas |
| **«¿Por qué la IA pasa tantos chats?»** | Un porcentaje y preguntas sueltas | «32 chats se pasaron porque no sabe tus tiempos de entrega», y se contesta ahí mismo |

**Reglas de las cinco:** nada se envía, se prende ni se publica sin que una persona lo apruebe. Cada cifra sale de los datos; la IA solo pone nombres y redacta.
Lo que no tiene nada que decir, no aparece.

## 2. «Para hoy»: el asistente escribe primero

### 2.1 Qué se ve

- **En el Inicio,** «Para hoy» muestra **tres puntos como mucho**. Cada uno: qué pasa, con su cifra («49 clientes valiosos llevan más de lo normal sin comprar»); por qué
  importa («Compraron $95.981.800 el último año»); un botón y un menú con «Más tarde», «Ya lo hice» y «No me interesa». «Ver los otros 4» abre el resto.
- **El botón dice lo que hace:** «Dejar lista la campaña», «Contestar aquí», «Prender», «Ver qué pasó». Al tocarlo se abre una hoja con el arreglo: a cuántas personas
  llega, el mensaje como lo verá el cliente, cuánto cuesta, cuándo sale; y dos botones, **Aprobar** y **Cambiar**. «Cambiar» abre el editor con todo puesto.
- **Sin nada pendiente** dice «Hoy no hay nada por arreglar» y una línea de cómo fue ayer.
- **En el correo, en WhatsApp y en el celular** llegan los mismos puntos en el resumen de cada mañana, después de lo de ayer. Al tocar uno se abre el Inicio en ese punto.
- **«Pregúntale a la IA»** abre con esos puntos y sus botones si todavía no se han visto; y «¿qué hago hoy?» responde lo mismo, nunca otra lista.
- «Tu agente necesita» y «Te conviene prender» dejan de ser tarjetas del Inicio: entran como puntos. La tarjeta de estrategias queda con las que están prendidas.

### 2.2 Cuándo calla

- Un punto se **avisa una vez**. Vuelve a salir en el aviso si empeoró de verdad (la mitad más) o a los 7 días. En el Inicio sigue hasta que se arregle o se descarte.
- «No me interesa» lo quita 90 días; «Más tarde», 3 días; «Ya lo hice», 30. Vale para esa persona, como hoy.
- Si ayer no hubo movimiento y no hay puntos nuevos, ese día no llega nada.
- Nunca más de un aviso al día. La hora se elige en «Mis avisos» (de 6 a 11 de la mañana; 7 de fábrica) y también «Solo días hábiles».

### 2.3 De dónde salen

`Home\Brief\MorningBrief` junta lo de cada **fuente** (`BriefSource`: `points(Workspace, BriefContext): list<BriefPoint>`), quita lo repetido y ordena. Cada `BriefPoint` lleva: clave estable, grupo, título,
motivo, cifra (`magnitude`, para saber si empeoró), dinero si lo hay, el arreglo (`fix`) y a quién le sirve (permiso que hace falta).

| Fuente | Qué trae |
|---|---|
| Configuración | Lo que falta para que algo funcione (sin sitio, historial que falló, sin canal) |
| Dinero que se pierde ya | Chats que esperan (solo en el aviso: en el Inicio ya se ven arriba), pagos por revisar, cobros sin pagar, leads sin atender |
| Automatizaciones | La que no está enviando o dejó de correr (§3) y la mejora de la semana (§4) |
| Agente | Lo que más frena (§6), preguntas del agente sin contestar, algo aprendido por aprobar |
| Recomendaciones | Los hallazgos abiertos, como hoy (`OpenInsights`) |
| Estrategia por prender | La que más podría generar, solo si falta dinero generado |

**Orden:** primero lo que está perdiendo dinero ahora, después lo que puede traer más, después lo que mejora. **Un punto por grupo** entre los tres primeros: nunca tres cosas de lo mismo. Lo que ya
grita arriba en rojo (canal caído, IA sin saldo) no se repite.

### 2.4 El arreglo listo

`fix.kind`: `campaign` (deja el borrador con el grupo, el texto y la hora), `answer` (campo para contestar ahí mismo), `flow` (prende una de la biblioteca, mostrando sus mensajes y el descuento), `flow_change` (§4), `link` (lleva
al lugar). `POST home/brief/{key}/prepare` devuelve la vista previa y `POST home/brief/{key}/apply` la aprueba, con el permiso de cada cosa. Usan las acciones que ya existen (`RunInsightAction`, `AnswerAgentQuestion`, `PublishFlow`…).

- **Campaña:** el texto lo escribe la IA al preparar (una vez; se guarda) con los hechos del punto, o sale de la plantilla de la galería si no hay IA. Por WhatsApp, solo con una plantilla que Meta ya aprobó; si no
  hay ninguna que sirva, lo dice y ofrece correo o mandar la plantilla a revisión. «Aprobar» la programa para la próxima hora permitida y dice cuál; pasa por la misma revisión de siempre (`ReviewCampaign`), y si algo la bloquea, lo explica ahí.
- **Quien no puede enviar campañas** ve «Dejarla para aprobación»: queda por aprobar y le llega al dueño.
- Si las cifras cambiaron desde que se abrió la hoja, lo dice antes de aprobar.

Guarda: `home_brief_states` (`hbs_`: clave, persona, cuándo se vio, cuándo y con qué cifra se avisó, qué se aprobó y qué quedó hecho). Los descartes siguen en `home_dismissals`.

## 3. El estado de cada automatización

### 3.1 Cuatro estados, en palabras

| Estado | Cuándo | Qué se ve |
|---|---|---|
| **Funcionando** | Entra gente a su ritmo y los mensajes salen | «12 personas esta semana» |
| **Por revisar** | Sale a medias: la mitad o más de quienes entran no recibe nada, o 1 de cada 5 mensajes falla (con 20 personas o más en 30 días) | El motivo principal: «18 de 30 no dieron permiso para WhatsApp ni correo» |
| **No está enviando** | Falla el canal, la plantilla o el otro sistema (lo de hoy), o **dejó de correr** | La causa y el botón que la arregla |
| **Esperando** | Nadie ha cumplido todavía lo que la inicia, y es normal | «Todavía no hay cumpleaños esta semana» |

Color y dibujo distintos para cada uno, y siempre con la palabra. Arriba de la lista: «6 funcionando · 1 no está enviando», y se filtra por estado. La misma franja sale dentro de la automatización.

### 3.2 «Dejó de correr»

- **Regla, con su propio ritmo:** con 14 días o más activa y 8 personas o más en los 60 días anteriores, se mira el hueco más largo que haya tenido entre una entrada y otra. Si lleva **más del doble de ese hueco** sin que entre nadie (y
  mínimo 3 días), dejó de correr. Una de cumpleaños con huecos de diez días no alarma a los doce; una de carritos que corre a diario sí, al cuarto día.
- **La causa, en este orden** (`FlowSilence`):
  1. El sitio no manda datos → «Tu web no manda datos desde el martes» y «Reconectar».
  2. Llegan datos, pero no lo que la inicia → «No ha llegado ningún carrito abandonado desde el 12 de diciembre» y qué revisar.
  3. Llega, pero nadie cumple las condiciones → «Llegaron 34 carritos y ninguno pasa tus condiciones: total mayor a $500.000» y «Ver las condiciones».
  4. Cumplen, pero ya habían pasado → «Esas 34 personas ya la recibieron y entra una sola vez por persona» y «Cambiarlo».
  5. El grupo quedó vacío → «El grupo «Clientes VIP» no tiene a nadie nuevo desde…».
  6. No se sabe → «No encontramos la causa» con «Hacer una prueba».
- Lo revisa `igr:flows:health` una vez al día por negocio (y al abrir la lista, con 10 minutos de caché). Avisa **una vez** a quienes administran, en la campana y en «Para hoy»; cuando vuelve a correr, el punto se quita solo.
- Pausada, en borrador o esperando a Meta no entra en esto.

Guarda: `flow_health` (una fila por automatización: estado, motivo, causa, desde cuándo, revisada, avisada). `FlowHealth::of()` reemplaza a `FlowAttention::of()` en la lista y lo usa por dentro.

## 4. Una mejora por semana

- **Una sola por negocio y por semana** (los lunes a la mañana), la que más mueve, con datos suficientes. Sale arriba de la lista de automatizaciones, en «Para hoy» y dentro de la automatización.
- Se ve **antes y después**: «Hoy el primer mensaje sale a las 6 horas. Con 1 hora…», y el recorrido con el cambio marcado. **Aplicar** publica el cambio; **Ver y ajustar** abre el borrador; **No, gracias** no lo vuelve a proponer.
- Reglas (`Flows\Suggestions\*`, cada una con su mínimo de datos y sin prometer resultados):

| Regla | Cuándo | Qué cambia |
|---|---|---|
| Falta el canal que leen | Solo manda correo y 4 de cada 10 que entran tienen permiso de WhatsApp | Agrega antes el WhatsApp de esa automatización |
| Un solo intento | Carrito, pago pendiente o cotización con un solo mensaje | Agrega el segundo, un día después |
| Llega tarde | El primer mensaje de un carrito sale después de 4 horas | Lo pasa a 1 hora |
| Regala el descuento | El cupón va en el primer mensaje | Lo deja solo en el último |
| Nadie abre | Menos de 15 % abre un correo con 100 envíos o más | Prueba otro asunto con la mitad (A/B), escrito por la IA |
| Mensaje que sobra | El último no logró nada en 100 envíos | Lo quita |
| Responden y nadie se entera | 5 personas o más respondieron y no hay paso que avise | Agrega el aviso al equipo |

- **No toca lo que alguien está editando:** si la automatización tiene un borrador sin publicar, la mejora espera.
- **Después dice cómo le fue,** a los 14 o 28 días, comparando el mismo tramo: «Desde el cambio compran 12 de cada 100; antes, 8». Con pocos datos, lo dice y espera. Si empeoró, ofrece volver a como estaba.

Guarda: `flow_suggestions` (`fsg_`: regla, cifras, versión base, cambio, estado, quién la aplicó y el resultado).

## 5. Negocio listo por oficio

### 5.1 Qué se ve

- **Al empezar,** debajo del tipo de negocio y **en el mismo paso** (no suma uno a la primera vez): «¿Cuál se parece más al tuyo?», con los oficios de ese tipo y «Ninguno de estos», que sigue como siempre. Cada uno dice para quién es («Peluquerías, barberías, uñas y masajes») y, al tocarlo, qué hará su agente. El que más se parece por
  el nombre, la web o la ficha va marcado «Sugerido»; si dos se parecen igual, escoge la persona.
- **Un buscador encuentra el suyo entre los quince** por el oficio, por quien lo hace o por lo que vende («odontólogo», «barbería», «zapatos»), sin importar tildes. Si es de otro tipo de negocio, también lo cambia arriba y lo dice. Si no hay uno, lo dice y la lista sigue ahí.
- **«Esto queda listo para que lo revises»:** arriba, un chat de ejemplo de ese oficio con la respuesta de verdad; debajo, una lista con casillas y lo que trae cada cosa a un toque: cómo habla el agente y qué hace; las situaciones que sabe manejar; las preguntas que
  hacen tus clientes; las etapas del embudo; las automatizaciones; las plantillas; las etiquetas y los datos que guarda de cada persona; los servicios de la agenda; las respuestas rápidas y las pruebas. Los pasos se leen sin nombres de herramientas.
- **«Completa estos 7 datos»:** solo lo que nadie más sabe (precio desde, dirección, horario, medios de pago, tiempo de entrega…). Se escribe una vez y llena los espacios de todos los textos; donde alcanza con tocar, trae respuestas de un toque (`chips`: «efectivo», «transferencia»), y debajo se ve cómo
  queda la respuesta del agente. Lo que se deje vacío queda como pregunta pendiente del agente. Lo que ya se sabe (la ficha, «Por revisar», el horario y la dirección de Tu negocio) viene puesto, y si no falta ninguno esta pantalla no sale.
- **Todo queda en borrador o apagado.** La última pantalla es un chat para «Probar al agente» con las preguntas de ese oficio, no «Prender todo». Debajo, lo que quedó, con el enlace a cada cosa. Sin un canal conectado, lo del agente dice que se abre al conectar uno (nunca lleva a una pantalla cerrada) y el botón es «Conectar un canal».
- **Para quien ya usa la app:** Configuración → Tu negocio → «Dejar todo listo para mi oficio», con el buscador, los de su tipo de negocio y, debajo, los demás. Solo agrega lo que falta («Ya tienes 4 de 6; se agregan 2») y **nunca cambia lo que ya escribiste**. «Deshacer» quita lo que se
  agregó y no se ha tocado, durante 7 días.

### 5.2 Los oficios

Quince para empezar: **clínica dental, estética y spa, consultorio médico, gimnasio, veterinaria; ropa y calzado, belleza y cuidado, hogar y ferretería; restaurante, hotel u hospedaje; academia o cursos; inmobiliaria; taller; abogados y
contadores; servicios del hogar.** Cada uno es un archivo `resources/kits/<clave>.json` con el mismo molde (la guía para escribirlo, con los largos y las trampas, es `resources/kits/LEEME.md`):

`name`, `icon`, `vertical`, `position` (su lugar en la lista), `match` (palabras para sugerirlo y encontrarlo), `search` (las que solo lo encuentran: «doctor», «bar»), `examples` (para quién es), `summary` (qué hará su agente), `blanks` (los datos que se piden: clave, cómo se llama, pregunta, ejemplo, a qué parte de la ficha va y, si sirve, `chips`), `agent` (tono, temas e instrucciones por secciones), `procedures`,
`faqs` (pregunta y respuesta con espacios; hasta dos sin respuesta, que solo puede dar el dueño), `pipeline` (solo si mejora el de su tipo), `labels`, `fields`, `flows` (claves de la biblioteca), `templates` (claves de la galería), `services` (nombre y duración, sin precio), `quick_replies` y `tests`.

**Cómo se escribe:** español neutro, frases cortas, como hablaría esa persona con su cliente. Sin precios, horarios, marcas ni ciudades: van como espacio por llenar. Sin prometer resultados de salud, legales ni de dinero. Urgencias, quejas y casos delicados pasan a una
persona. Lo que cambia por país va en `co`, `mx` y `ve`; el texto común lo leen los demás países y no nombra lo que existe en uno solo («EPS», «IMSS», «SENIAT»). Los espacios van en las preguntas, las respuestas rápidas y las pruebas; en las instrucciones y las situaciones se dice «la ficha», así siguen valiendo aunque el dato falte o cambie.

### 5.3 Cómo se aplica

`Onboarding\Kits\{KitCatalog, KitPreview, ApplyKit, UndoKit}` y una clase por parte (`Kits\Parts\*`). Cada parte usa la acción que ya existe (`SaveAgentProcedure`, `SaveQuickReply`, `SaveContactField`, `CreateFlowFromLibrary::draft` sin activar, `ApplyVerticalDefaults::setPipeline` para el embudo…), en una transacción por parte: si una falla, las
demás quedan, se dice cuál faltó y «Reintentar» manda esa sola. **La vista previa y aplicar salen de la misma lista** (`KitPart::items`), así que no pueden decir cosas distintas. Lo que ya existe se reconoce por su nombre, sin tildes ni mayúsculas; y una situación, también si el negocio tiene prendida la
plantilla del estudio que sirve para lo mismo (`same_as`: «Ya tienes «Agendar una cita» para lo mismo y se queda la tuya»), porque dos para una misma situación harían dudar al agente.

**Topes:** se respetan los que hay (situaciones, fuentes de lo que sabe el agente, etiquetas, datos por persona, pruebas, largo de las instrucciones y los módulos del plan) y se avisa antes, en cada cosa («No cabe: tu plan permite 200 fuentes en lo que sabe el agente», «Tu plan no incluye…»). La app **no tiene** tope de número de
automatizaciones, así que el ejemplo de la propuesta («Tu plan permite 5 automatizaciones») no aplica: todas quedan en borrador.

Guarda: `business_kits` (`bkt_`: oficio, qué creó cada parte con su huella, los datos que se escribieron —cifrados—, quién, cuándo y si se deshizo).

**Prueba automática de cada archivo** (`tests/Feature/Kits/KitFilesTest.php`): el molde completo, los largos que acepta cada cosa, que las claves de automatizaciones, plantillas y herramientas existan y sirvan en ese tipo de negocio, que todo `[espacio]` esté declarado y en su lugar, y que no haya cifras de precio, horas, marcas ni entidades de otro país, en los tres países.
Otra (`KitRoundTripTest.php`) aplica cada oficio completo en un negocio nuevo, revisa que nada quede prendido ni con corchetes, y lo deshace. Y `KitMatchTest.php` pone nombres de negocio inventados: se sugiere el que es, y ninguno si el nombre no alcanza.

### 5.4 Lo que se decidió al construirlo (0.89.0)

- **Ni un corchete a un cliente.** Hasta ahora el agente podía repetir «Atendemos en [dirección]» si alguien dejaba un espacio sin llenar. Ahora sabe que ese dato falta y no lo inventa (`UnfilledBlanks`), y una respuesta con corchetes no sale: se corrige y, si insiste, el chat pasa a una persona (`ReplyGuard`; en los comentarios queda para el equipo). Las preguntas y las respuestas rápidas del oficio que esperan un dato ni siquiera se crean (inteligencia.md §6.7).
- **Con el agente ya atendiendo,** las preguntas y respuestas no entran directo, porque lo que sabe no tiene borrador: esperan en «Por revisar» con la respuesta lista, y el final lo dice («10 en «Por revisar»») y lleva ahí. Lo demás espera en el borrador del estudio.
- **Un embudo con personas no viene elegido.** Es la única parte que se nota de una vez. Se cambia solo si la persona marca la casilla, que dice que cambian los nombres de las etapas y cada persona sigue en la suya. Uno con etapas propias no se cambia nunca.
- **Un dato vacío** queda como pregunta, salvo que esa parte de la ficha ya diga algo del negocio. Borrar un dato que venía de la ficha no la borra, y lo que la persona reescribe solo reemplaza lo que vio completo en la pantalla (`shown`).
- **Lo que alguien quitó no vuelve:** si se vuelve a aplicar, lo borrado a mano se dice («Se quitó antes») y no se agrega otra vez.
- **Deshacer algo que ya se publicó** lo quita del borrador del agente: los chats siguen igual hasta que alguien publique. Si antes de publicar se vuelve a aplicar, regresa lo mismo, sin repetirse.
- **Al empezar, «Dejarlo atendiendo» publica** lo del oficio, diciéndolo ahí mismo: si no, el agente quedaría respondiendo sin lo que la persona acaba de revisar.
- **La mesa, la habitación, el pedido y el cambio de talla los confirma una persona:** la agenda atiende una reserva a la vez por persona del equipo (no tiene cupos) y la app no hace cambios de producto.
- **Lo que cada oficio deja siempre a una persona.** Salud y estética: no opina de síntomas, resultados ni medicamentos, y una señal de urgencia va a urgencias antes que nada. Gimnasio: lesiones y corazón, y congelar o cancelar el plan. Veterinaria: nunca una dosis; una urgencia pasa de una vez. Tiendas: alergias, medidas, y lo que lleva gas,
  electricidad o estructura. Hotel: la reserva, y nunca pide la tarjeta por el chat ni dice si alguien está hospedado. Taller: no adivina la falla; con frenos o humo, que no lo mueva. Abogados y contadores: ni consejo ni pronóstico; una captura o un plazo que se vence pasa ya, y no confirma quién es cliente. Servicios del hogar: con gas o un corto, primero
  ponerse a salvo; el precio, después de ver.
- **Con empate no se sugiere ninguno,** salvo un servicio que además vende: una veterinaria con tienda es veterinaria.
- **«Estética y spa» también es de peluquerías, barberías y uñas:** se agenda y se cuida igual, y no hay un oficio aparte que los reciba. Por eso caben ocho servicios en la agenda.

## 6. «Lo que más te frena»

- **Arriba en «Cómo va» del agente,** y como punto en «Para hoy»: hasta tres renglones. «**32 chats** se pasaron a tu equipo porque no sabe **tus tiempos de entrega**», con **Contestar aquí** y «Ver los chats».
- **Contestar aquí** abre un campo con lo que respondió tu equipo en esos chats, si dijo lo mismo, para corregirlo y guardar. Queda como pregunta frecuente (o en la ficha, si es de ahí).
- **Después ofrece comprobarlo:** «¿La probamos con 3 de esos chats?». Muestra lo que contestaría ahora a esas mismas preguntas, sin escribirle a nadie.
- **Y dice si sirvió:** «Desde que lo contestaste, 1 chat se pasó por esto; antes, 32 en 30 días».
- **Qué cuenta:** chats distintos de los últimos 30 días que la IA pasó por no saber o por no poder confirmar una cifra, los que le preguntó al equipo (0.87.0) y las preguntas que buscó y no encontró. No cuentan los que pidieron una persona, estaban molestos o ya compraban.
- **Cómo se agrupa:** cada noche, la IA (función `agent_frictions`, económica) junta los que son del mismo asunto y le pone un nombre corto; **la cuenta la hace el código**. Sin IA, agrupa por las mismas palabras. Mínimo 3 chats para mostrarlo.
- **Es la misma lista de preguntas del agente, ordenada por lo que cuesta:** no se crea otra. `ai_agent_questions` gana `theme`, `chats` y `refs.conversations`; lo nuevo del mismo asunto se suma a la pregunta que ya existe.
- También entran, con su propio arreglo, dos frenos que no son de saber: una acción del agente que falla (0.87.0) y «9 personas pidieron cita y no había espacio», con el enlace a los horarios.

## 7. Lo que no entra

Que la app cambie o envíe algo sin aprobación; más de un aviso al día; comparar negocios entre sí; y un oficio escrito por la IA al momento (los quince se escriben y se revisan a mano).

## 8. Quién construye qué

Antes de empezar, en la rama base quedan `Home\Brief\{BriefSource, BriefPoint, BriefContext}` y el registro de fuentes, para que B y D sumen la suya en su propio archivo.

| Parte | Qué | Migraciones | Textos |
|---|---|---|---|
| **A** | §2: el resumen, la hoja del arreglo, los avisos y el asistente | `2027_11_20_8901xx` | `home-brief.json` |
| **B** | §3 y §4: estados, «dejó de correr» y la mejora de la semana | `2027_11_20_8902xx` | `flows-health.json` |
| **C** | §5: el motor, las pantallas y los quince oficios | `2027_11_20_8903xx` | `kits.json` |
| **D** | §6 | `2027_11_20_8904xx` | `agent-frictions.json` |
