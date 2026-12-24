# La venta se cierra en el chat (0.92.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.92.0). Los nombres de los archivos son de `hub/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.92.0 |
|---|---|---|
| **Cotizar** | El cotizador de la web da un rango; el precio en firme se escribe a mano en el chat o en otro programa | Una cotización con renglones, hecha en un minuto desde el chat, con los precios del catálogo |
| **Aceptar y pagar** | «Listo, hágale», y después se pide el anticipo por aparte | En la misma página la acepta, la firma y paga el anticipo |
| **Saber en qué va** | Se escribe para preguntar si la vio | La app avisa cuando la abre, cuando la acepta y cuando se va a vencer |
| **Los datos del embudo** | Cada quien llena lo que se acuerda | Cada etapa pide lo que necesita, ya escrito con lo que el cliente dijo en el chat |
| **Por qué se pierden** | Texto libre: no se puede sumar | Una lista corta, con el motivo que la IA leyó ya marcado, y cuánto cuesta cada uno |
| **Después de una llamada** | Se marca hecha y se olvida | «¿Cómo te fue?» y el siguiente paso, con un toque |
| **Venir de otro CRM** | Se traen personas, no ventas en curso | Se trae el embudo completo, con una muestra antes y con deshacer |

**Reglas de todas:** la IA propone y una persona confirma. **Ningún precio lo escribe la IA**: sale del catálogo, de la agenda o de una persona. Nada de esto obliga a cambiar cómo trabaja hoy quien ya tiene su embudo: los datos por etapa y la lista
de motivos se prenden.

## 2. La cotización

### 2.1 Hacerla

- **Acciones → «Cotizar»** en el chat, y el mismo botón en el lead y en el perfil. En una tienda y en un negocio de servicios.
- **Los renglones vienen propuestos** con lo que la persona pidió: la IA lee el chat y busca en el catálogo y en los servicios de la agenda. Cada uno trae **el precio de hoy**. Lo que no está en el catálogo queda con el precio en blanco, señalado, y no se puede mandar así.
- **Cada renglón:** nombre, detalle, cantidad (también 2,5), unidad si hace falta (m², hora), precio y descuento. Se agregan buscando, se ordenan arrastrando y se escriben a mano. Puede ser **opcional**: el cliente lo marca en la página y el total cambia.
- **Arriba, tres cosas:** hasta cuándo vale (15 días si no se cambia), el anticipo (ninguno, un porcentaje o un valor) y las condiciones. Se recuerdan de la anterior.
- **Impuestos:** «los precios ya los incluyen», «se suman aparte» con su porcentaje, o ninguno. Se elige una vez en los ajustes; un renglón puede llevar otro porcentaje o no llevar («Más» en el renglón), porque un mismo negocio vende cosas con IVA y sin IVA. El documento se llama **cotización** y dice que no es una factura.
- **Guardar como plantilla** y **duplicar**, para lo que se cotiza siempre igual.
- El total lo calcula el hub con aritmética exacta, y es el mismo en el panel, en la página y en el PDF.

### 2.2 Mandarla

- **Primero se ve tal como la verá el cliente**, en el celular. Sale por el chat con un botón «Ver la cotización»; si el chat está cerrado, con la plantilla «Tu cotización está lista»; si no, por correo. O se copia el enlace.
- Lleva **un número** seguido por negocio, para hablar de ella.
- **Cambiarla después de mandarla** hace otra versión: el enlace es el mismo y muestra la última. Una que ya se aceptó no se cambia: se hace otra. Si el cliente tenía abierta la anterior y la acepta, la página le muestra lo que cambió antes de seguir.

### 2.3 Lo que ve el cliente

- **Una página sin cuenta**, con el logo y el color del negocio: los renglones, el total, el anticipo, hasta cuándo vale y las condiciones. Se lee bien en un celular viejo, funciona sin JavaScript para leerla y se descarga en PDF.
- **«Aceptar»** pide el nombre y la firma con el dedo (o escrita). Queda guardado **qué aceptó exactamente**, con su huella, la fecha, la hora y a quién se le mandó; la persona recibe su copia. No es una firma digital certificada y no se dice que lo sea.
  Se puede pedir además un código al WhatsApp o al correo de la persona, el mismo de la 0.90.0, para comprobar que es ella.
- **Y paga ahí mismo** el anticipo, o todo, con la pasarela del negocio. Sin pasarela, ve cómo pagar con lo que el negocio escribió. Lo que falta queda a la vista de los dos y se cobra con un toque.
- **«Tengo una pregunta»** abre el chat con el número de la cotización ya escrito. **«No por ahora»** pregunta por qué con la lista de motivos (§4), y nada más.
- **Vencida**, no se puede aceptar: «Pedir que la actualicen» le avisa a quien la hizo, que la renueva con un toque.

### 2.4 Saber en qué va

- **«Ana abrió tu cotización»**, la primera vez y, después, como mucho una al día. También cuando la acepta, cuando dice que no y el día antes de vencerse si no ha contestado. Le llega a quien la mandó, por donde recibe sus avisos.
- **Abrirla es abrirla:** no cuentan la vista previa que arma WhatsApp, los robots de los correos ni alguien del propio equipo. Sin esto el aviso miente.
- **En el chat y en el lead, una franja:** «Cotización 1042 · $3.400.000 · La abrió hace 10 minutos», con **Ver**, **Recordársela** (el mensaje ya escrito) y **Cobrar el anticipo**.
- **Embudo → Cotizaciones:** todas, por estado (borrador, enviada, abierta, aceptada, vencida, no aceptada), con cuánto hay esperando respuesta y cuánto se aceptó en el mes.
- **Al aceptarla:** el lead toma su valor. Si pagó, el pago lo gana, con la regla de siempre (`LeadMoney`: suma lo que ya pagó). Si no, le avisa a quien la hizo y él lo marca como ganado con un toque, o se elige en los ajustes que pase solo.
- **La automatización «Cotización sin respuesta»** (la 22) arranca también con estas, una sola vez por cotización, y se detiene al aceptarla, al rechazarla o si la persona escribe.

### 2.5 El agente la prepara

- **Habilidad «Cotizar»**, apagada al actualizar. Cuando alguien pide precio de varias cosas, el agente la arma con el catálogo y **la deja lista para aprobar**: a tu equipo le llega «Ana pide 3 cosas, $2.400.000» con **Mandarla**, **Cambiar algo** o **No**. Es lo mismo de «El agente le pregunta a tu equipo» (0.87.0).
- Se puede elegir que **la mande sola** cuando todos los renglones tienen precio en el catálogo y el total no pasa del valor que se ponga. Nunca pone un descuento.
- Contesta «¿ya vieron mi cotización?», «¿hasta cuándo vale?» y «¿cómo pago?» con los datos de verdad.

## 3. Los datos que pide cada etapa

- **Embudo → Ajustes → Etapas:** en cada una, «Para llegar aquí hace falta…» y se marcan los datos: valor, servicio, próximo paso, lo que necesita, ciudad, para cuándo, presupuesto y los campos propios. Cada uno, **obligatorio** o **por si lo sabes**.
- **Al mover la tarjeta** (arrastrando, desde el chat o en el celular) sale solo lo que falta, **ya escrito con lo que el cliente dijo**, con su frase debajo. Se confirma con un toque. Si no falta nada, no sale nada.
- **Solo frena a las personas.** Un pago, un pedido, una automatización, el agente o la API mueven el lead igual, y lo que falte queda señalado en la tarjeta.
- Al mover varios a la vez pasan los completos y la pantalla dice cuáles quedaron y qué les falta.
- La app propone un juego por etapa según el oficio, sin prenderlo.

## 4. Por qué se pierden

- **Una lista corta por negocio**, que se cambia: es caro, compró en otro lado, no volvió a contestar, no era el momento, no tenemos lo que busca, estamos lejos, otro. Debajo, un detalle si se quiere.
- **La IA marca el que leyó en el chat**, con la frase. Sin nada claro, no marca ninguno.
- **Lo que ya estaba escrito a mano no se pierde:** la app agrupa los textos parecidos («muy caro», «precio alto») y propone a qué motivo van; una persona dice que sí.
- **«Por qué se pierden»**, en los indicadores del embudo: cuántos y **cuánto dinero** por cada motivo, en qué etapa y con qué cambió frente al periodo anterior. Con una sugerencia cuando hay con qué: si pesa «no volvió a contestar», el seguimiento automático.
- El motivo va también en los filtros, en la exportación, en la API y en los grupos de clientes («perdidos por precio»), para volver a escribirles cuando cambie.

## 5. «¿Cómo te fue?» y lo que sigue

- **Al marcar hecha una llamada o una tarea** salen dos preguntas de un toque: **cómo te fue** (contestó, no contestó, quedó de avisar, otro) y **qué sigue**: volver a llamar (mañana a la misma hora), escribirle (con el mensaje propuesto), agendar o nada. Se puede cerrar sin contestar.
- Con «no contestó» varias veces, propone escribirle en vez de llamar otra vez.
- Queda en la historia del lead, y el próximo paso ya no se pierde: **un lead abierto sin nada pendiente** se ve en el tablero.

## 6. En qué va, en una línea

- **Cada tarjeta dice en qué quedó**, sin abrirla: «Espera los colores que le ibas a mandar», «Pidió hablar el lunes». Sale de la misma lectura que ya llena la ficha del lead, sin gastar otra vez, y se renueva cuando hay mensajes nuevos.
- **Si no hay IA o no hay nada claro, la escribe el código:** «Abrió la cotización hace 2 días», «Le escribiste hace 3 días y no ha contestado», «Cita mañana a las 3 p. m.».
- Nunca trae una cifra ni una fecha que no esté en los datos (la misma regla de siempre).

## 7. Los archivos de la venta

- En un archivo que llegó al chat, **«Guardar en el negocio»**: la foto del sitio, el plano, el comprobante. Aparece en **Archivos** del lead con quién lo guardó y de qué chat viene. También se suben ahí.
- Se guarda aparte: no se borra cuando se vencen los archivos del chat. Se borra con los datos de la persona.

## 8. Traer el embudo de otro CRM

- **Embudo → Más acciones → «Traer mi embudo»:** se sube el archivo que baja Kommo, HubSpot, Pipedrive, Clientify, Bitrix24 o una hoja propia. En la pantalla, los pasos para bajarlo de cada uno, tal como están en su documentación.
- **Las columnas se reconocen por su nombre** en español, inglés y portugués, y se confirman. Los programas las cambian según el idioma y lo que cada quien eligió, así que nada se da por hecho.
- **Las etapas se emparejan una por una:** cada etapa del archivo con una de aquí, o «crear esta etapa». Igual con los responsables y los motivos de pérdida.
- **Antes de traer nada**, una muestra de cómo quedan las primeras filas y un resumen: cuántas personas nuevas, cuántas ya estaban, cuántas ventas abiertas, ganadas y perdidas, y qué filas tienen problemas.
- **Entra en silencio:** sin avisos, sin bienvenidas, sin automatizaciones, sin webhooks y sin mandarles conversiones a los anuncios. Las ventas ganadas antes quedan en la historia de cada persona con su fecha, y **no se suman** a lo que generó la app.
- **Nadie queda con permiso** para recibir promociones por venir en el archivo.
- **Deshacer** durante 7 días: quita lo que trajo y nadie tocó.

## 9. Lo que no entra

- **Dos ventas abiertas de la misma persona** y la ficha de la empresa: después, cuando alguien lo pida.
- **Contratos, firma digital certificada y factura electrónica.** Quien use Imagina Proposals sigue recibiendo aquí sus avisos.
- **Aprobar descuentos por niveles** y paquetes de productos con reglas.
- **Traer el embudo conectándose al otro CRM.** Con el archivo se resuelve en diez minutos y sin otra integración que cuidar.

## 10. Datos

| Tabla | Para qué |
|---|---|
| `sales_quotes` (`sqt_`) | Una cotización: número, versión, contacto, lead, chat, quién la hizo, moneda, impuestos, anticipo, condiciones, hasta cuándo vale, estado, totales, token, y la aceptación (nombre y firma cifrados, huella de lo aceptado, fecha) |
| `sales_quote_items` | Sus renglones, con el producto o servicio del que salió, el precio de ese día, si es opcional y si el cliente lo eligió |
| `sales_quote_events` | Qué pasó y cuándo: enviada, abierta, aceptada, no aceptada, vencida, renovada. Solo se agrega |
| `lead_files` (`lfi_`) | Archivos de la venta, privados |
| `lead_imports` (`lim_`) | Una importación: columnas, etapas emparejadas, por dónde va y lo que trajo, para deshacerla |

- `leads` suma `lost_reason_key` (el texto que ya existe queda como detalle) y `status_line`; `lead_tasks`, `outcome`; `lead_pipelines.stage_rules`, los datos que pide cada etapa; `payment_links`, `sales_quote_id`.
- Todo entra en la exportación, el borrado y la unión de contactos. Al borrar a una persona, la cotización queda con su número y su total, sin nombre, firma ni textos.
- Eventos nuevos del contrato: `quote.viewed`, `quote.accepted` y `quote.declined`; `quote.sent` suma `source: document`.

## 11. Quién construye qué

Antes de empezar, el contrato común en la rama: las tablas, los modelos, `QuoteTotals` (la única que suma) y `QuoteDesk` (crear, cambiar, mandar, abrir, aceptar, rechazar, renovar y vencer, con su historia y sus eventos), con sus pruebas.

**Las cuentas** (`app/Domain/SalesQuotes/Totals`): `QuoteTotals::of($renglones, $condiciones)`. El panel hace la misma cuenta mientras se escribe (`features/sales-quotes/totals.ts`) y las dos pasan los mismos casos (`tests/fixtures/sales-quotes/totals.json`): una regla nueva empieza por un caso. La página del cliente le pregunta al hub. Lo que no se ve a simple vista:

- Cada renglón se redondea a la moneda y el subtotal es la suma de los renglones que se ven. El precio de cada uno **no** se redondea: mil volantes a $85,50 valen $85.500; si el precio lleva decimales, se muestran.
- El impuesto se calcula sobre la suma de los renglones con el mismo porcentaje. «Ya incluidos» sin porcentaje solo dice que lo están.
- El anticipo va hacia arriba, como en las citas, y nunca pasa del total.
- `price: null` es «falta el precio» (no se puede mandar) y `0` es «sin costo».
- En un opcional, `change` es lo que de verdad cambia el total al marcarlo, con su impuesto: es la cifra que ve el cliente junto a la casilla.

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | La cotización en el panel: hacerla, mandarla, la franja, la lista, las plantillas, los ajustes y el PDF (§2.1, §2.2, §2.4) | `9201xx` | `sales-quotes.json` |
| **B** | La página del cliente, la aceptación, el pago, los avisos, la automatización y el agente que la prepara (§2.3, §2.4, §2.5) | `9202xx` | `sales-quotes-public.json` |
| **C** | Los datos por etapa, los motivos, «¿Cómo te fue?», en qué va y los archivos (§3 a §7) | `9203xx` | `leads-close.json` |
| **D** | Traer el embudo (§8) | `9204xx` | `leads-import.json` |
