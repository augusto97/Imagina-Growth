# Cómo se escribe un oficio

Un oficio deja listo un negocio en un toque: quien empieza elige «Clínica dental» y le quedan **en borrador** el agente, las situaciones, las preguntas, el embudo, las etiquetas, los datos, las automatizaciones, las plantillas, los servicios, las respuestas rápidas y las pruebas (0.89.0, `docs/diseno/se-mantiene-solo.md` §5). Cada oficio es un archivo de esta carpeta. No hay que tocar código.

## En cinco pasos

1. Copia el que más se parezca y ponle su clave: `estetica_spa.json` (minúsculas, sin tildes, con guion bajo).
2. Antes de escribir, imagina **sus chats de una semana**: qué preguntan primero, qué los frena, qué dato pide siempre quien atiende, qué pasa cuando alguien se queja. Eso es el oficio; el resto es molde.
3. Corre la prueba: `php artisan test tests/Feature/Kits/KitFilesTest.php`. Dice todo lo que hay que corregir y en qué parte del archivo. Y la del buscador: `npx vitest run resources/js/features/kits`.
4. Corre `tests/Feature/Kits/KitRoundTripTest.php`: lo aplica completo en un negocio nuevo, lo deshace y revisa que no quede nada ni salga un corchete.
5. **Léelo en la app como si fueras su dueño**, en el celular: Configuración → Tu negocio → «Lo de tu oficio», con cada parte abierta. Repite con el negocio en México y en Venezuela.

## El molde

| Parte | Qué lleva | Cuántas | Largo |
|---|---|---|---|
| `name` · `summary` | Cómo se llama a sí mismo ese negocio · qué hace el agente, en una frase que empieza por el verbo («Orienta…»): se lee «tu agente orienta…» | | 3–40 · 30–110 |
| `icon` | Uno de `resources/js/features/kits/icons.ts` | | |
| `vertical` | Su tipo de negocio (`config/igr-verticals.php`) | | |
| `position` | Su lugar en la lista. En orden de §5.2, de diez en diez: clínica dental 10, estética y spa 20… servicios del hogar 150 | | |
| `match` | Palabras que delatan ese oficio en el nombre, la web o la ficha del negocio, para sugerirlo (ver «Que se sugiera y se encuentre el que es»). También con ellas se busca en la lista | 2–16 | |
| `search` | Las que además escribiría su dueño en el buscador y que no alcanzan para sugerirlo: «doctor», «perro», «bar» | 4–30 | |
| `examples` | Para quién es, como se lee en la lista: «Peluquerías, barberías, uñas y masajes». Lo que su nombre no dice, para que cada quien reconozca el suyo. Solo lo que el oficio de verdad trae: si dice «uñas», hay una situación, una pregunta y un servicio de uñas | | 15–42 |
| `blanks` | «Completa estos datos»: lo que solo sabe el dueño | 5–8 | pregunta 10–120, ejemplo 10–160 |
| `agent` | Personalidad, de qué temas habla (`scope` completa «Atiendes solo temas de…») e instrucciones por secciones; `limites` y `casos` son obligatorias | 3–6 secciones | suman hasta 5.000 |
| `procedures` | Las situaciones: cuándo, qué hace (pasos), cuidado con, cuándo pasa a una persona, un mensaje de ejemplo | 6–10 | pasos 80–1.800 |
| `faqs` | Las diez preguntas que de verdad le hacen por WhatsApp | 10 | respuesta 20–420 |
| `pipeline` | Las etapas, o `null` si las de su tipo ya sirven. Primera `new`; últimas `won` y `lost` | 4–8 etapas | etiqueta 3–30 |
| `labels` · `fields` | Con qué ordena los chats · qué guarda de cada persona | 4–8 · 2–6 | etiqueta hasta 32 |
| `flows` · `templates` | Claves de la biblioteca de automatizaciones y de la galería de plantillas | 3–8 · 1–6 | |
| `services` | Los de la agenda: nombre, duración y cuándo ofrecerlo. **Sin precio** | 0–8 | |
| `quick_replies` | Lo que el equipo escribe todos los días | 4–10 | 20–400 |
| `tests` | Conversaciones para comprobar que responde bien; una, al menos, termina en una persona | 4–8 | |

- **Lo que se ve primero:** la primera pregunta de `faqs` que no lleva espacios es el chat de ejemplo de la revisión, y el primer mensaje de las primeras cuatro `tests` son las preguntas para practicar. Que sean las más típicas.
- **Preguntas que solo responde el dueño** («¿Atienden niños?»): `"answer": null` y un `hint` que diga qué responder. Hasta dos.
- **Un dato sensible** (salud, creencias): `"sensitive": true` y sin `ai_fill`. Los demás llevan `ai_fill` y `ai_hint`, o nadie los llena.

## Que se sugiera y se encuentre el que es

Se cuentan las palabras de `match` que salen en el nombre, la web y la ficha del negocio, y se sugiere el oficio que más tenga. Si dos empatan, no se sugiere ninguno, salvo un servicio que empata con una tienda: una veterinaria que además vende es veterinaria.

- Sin tildes y desde el principio de la palabra: «odonto» vale para «odontología» y «odontólogo». Las de tres letras o menos cuentan enteras: «spa» no es «Spartan».
- Una palabra que también dicen otros («clínica», «taller», «centro») no va sola. Una frase que lo aclara, sí, y suma: «Estética canina» es de la veterinaria porque tiene «canin» y «estetica canina».
- Agrega en `tests/Feature/Kits/KitMatchTest.php` un negocio inventado que podría existir y los nombres que se le parecen y no son.
- El buscador usa `match`, `search`, su nombre, `examples` y su tipo de negocio, con la misma regla del comienzo de la palabra. Ojo con los comienzos cortos: «taco» también es «tacones», y «auto», «autoescuela» (pon «tacos» y «autos»). Agrega en `resources/js/features/kits/search.test.ts` lo que escribiría su dueño.
- Solo palabras de quien de verdad saldría bien servido. Un psicólogo no es un consultorio médico: es mejor que la app diga «Todavía no tenemos «psicólogo»».

## Los espacios

Lo que cambia de un negocio a otro va como `[clave]`, declarado en `blanks`. Se escribe una vez y llena todos los textos; lo que quede vacío se lo pregunta el agente al dueño, y un texto con un espacio sin llenar **no se usa**.

- La respuesta la escribe otra persona, con sus palabras: el espacio va **después de dos puntos o empezando la frase, y la cierra**. «Puedes pagar así: [pagos].», nunca «Aceptamos [pagos] en la sede».
- Piensa en la peor respuesta posible («no hacemos») y lee la frase con ella.
- Van en `faqs`, `quick_replies` y `tests`. En las instrucciones y las situaciones se dice **«la ficha»** («di el precio desde que está en la ficha»): así vale aunque el dato cambie.
- `profile` es la parte de la ficha donde se guarda. Dos datos pueden ir a la misma.
- `chips` son respuestas de un toque («efectivo», «transferencia»). Solo donde con tocarlas la respuesta queda **completa**: nunca en precios, dirección ni horario. En minúscula, sin punto ni comas por dentro (se unen con comas), con el trato del oficio, y ninguna dentro de otra.

## Cómo suena

- Español neutro, frases cortas, como hablaría esa persona con su cliente. «Sacar la muela», no «exodoncia».
- `"address"` es «tu» o «usted», y manda en todo lo que lee el cliente.
- **Nada del negocio se inventa:** ni precios, ni horas, ni marcas, ni ciudades, ni tiempos. La prueba no deja pasar un solo número: los que sí van se escriben con letras («dos opciones»).
- **Nada se promete:** ni resultados de salud, legales o de dinero, ni que algo queda reservado, pagado o aprobado. Eso lo confirma una persona. Tampoco cuándo le responden («hoy», «ya lo llaman»): el agente no sabe si hay alguien. Di que el equipo ya lo tiene.
- En `limites`, lo que ese oficio no puede decir (salud: no diagnostica ni receta; comida: no asegura que un plato es seguro para una alergia; inmuebles: no descarta a nadie por quién es).
- En `casos`, lo que pasa a una persona **de inmediato**: urgencias, quejas, dinero de vuelta, menores.
- Nada de documentos de identidad, claves ni datos de tarjetas por el chat.

## Lo que hay que saber del agente

- En los pasos, la herramienta va después de «con»: «Busca horarios con offer_appointment_slots y ofrece dos». Quien lo revisa lo lee sin ese pedazo, así que la frase tiene que tener sentido sin él. Y va en `tools`.
- Cada tipo de negocio deja habilidades apagadas y sus herramientas no se pueden nombrar: en una **tienda**, la agenda y las preguntas para calificar; en los **servicios**, el carrito y los puntos.
- `request_order_change` cancela o cambia la dirección de un pedido sin despachar. Un cambio de talla, una devolución o un reembolso los hace una persona.
- La agenda atiende **una reserva a la vez por persona del equipo**. Lo que tiene cupos (mesas, clases con varios) lo confirma una persona: el agente pide los datos y pasa el chat.
- Las etapas `proposal`, `quoted` y `offer` cuentan como cotización enviada y prenden el seguimiento «Cotización sin respuesta». Usa una de esas solo si de verdad hubo cotización.
- Si el oficio comparte una etapa con las de su tipo, que signifique lo mismo: a un negocio que ya tiene personas ahí solo le cambia el nombre.
- El estudio trae plantillas de situaciones para cualquier negocio (`ProcedureTemplates`: `agendar`, `reprogramar`, `cotizar`, `precios`, `primera_vez`, `urgencias`; en tiendas, `devoluciones`, `cambio_talla`, `contraentrega`, `envios`, `transferencia`, `agotado`, `mayoristas`). Si la tuya sirve para lo mismo, dilo con `"same_as": ["agendar"]`: al que ya la usa se le deja la suya, porque dos para una misma situación harían dudar al agente.
- Lee la descripción de cada automatización antes de elegirla: es la que verá el dueño.

## Colombia, México y Venezuela

- `co`, `mx` y `ve` van dentro de cualquier parte y reemplazan lo que cambia («¿Pides aval?»). El texto común lo leen también los demás países: lo que solo existe en uno («EPS», «IMSS», «SENIAT») va en el suyo, y la prueba no lo deja pasar en otra parte.
- `"mx": {"words": {…}}`, en la raíz, cambia palabras en todos los textos. Acepta frases, y las largas van primero: úsalas para que el género quede bien («la torta» → «el pastel»). Una palabra que no aparece en ningún texto es un error.
- Más útil que traducir: escribe desde el principio la palabra que vale en los tres («menú» y no «carta»).
- Lee cada país completo, no solo lo que cambiaste: en México nadie pregunta «¿cuánto vale?» sino «¿cuánto cuesta?», ni busca «habitaciones» sino «recámaras».
