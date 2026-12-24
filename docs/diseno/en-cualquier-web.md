# En cualquier web (0.95.0)

*Aprobado por el dueño el 24 de diciembre de 2026 («sí, haz todo lo que recomiendas»). Sale de `docs/competencia-plataformas-2026-12.md`
(0.95.0). Los nombres de los archivos son de `hub/`, salvo los de `tracker/`.*

## 1. Qué cambia, en una frase por punto

| | Hoy | Con la 0.95.0 |
|---|---|---|
| **El chat y los formularios** | Solo en WordPress, con el plugin | En Shopify, Wix, Webflow, Squarespace, Tiendanube o una web a la medida, con **una línea** que se pega una vez |
| **Saber dónde pegarla** | — | Se escribe la dirección de la web y la app dice con qué está hecha y los pasos, con el código listo para copiar |
| **Los productos** | Solo los de WooCommerce | Los del archivo que la tienda ya le manda a Google, al día dos veces por día |
| **Un precio que cambió** | — | El agente dice de cuándo es el dato y, si importa, lo confirma antes de prometerlo |

**Reglas de todas:** la web nunca se pone lenta por nosotros: la línea carga sin detener la página y, si nuestro servidor no responde, la web sigue igual. Todo lo que ya existe para WordPress sigue igual, y quien tiene WordPress sigue con el plugin, que hace más.

## 2. Una línea y listo

- **Conexiones → Tu web → «Conectar una web».** Se escribe la dirección. La app la mira y dice: «Tu tienda está en Shopify». Si es WordPress, lleva al plugin de siempre. Si no la reconoce, se elige de una lista.
- **Los pasos de esa plataforma,** cortos, con el botón para copiar el código y el enlace a la ayuda oficial. Lo que esa plataforma pide va antes de empezar: «En Wix tu sitio debe estar publicado y con un dominio propio».
- **«Mandárselo a quien maneja mi web»:** un enlace con esas mismas instrucciones y el código, sin cuenta. Muchos dueños no entran al panel de su web.
- **«Ya la pegué»** la revisa y contesta en palabras: «Funciona: ya la vimos en tu página de inicio», «El código no está en esa página: revisa que hayas publicado los cambios» o «Está, pero tu web no deja cargar nuestro servidor», con qué pedirle a quien la maneja. También se da cuenta sola con la primera visita.
- **Después no hay que tocarla más.** Lo que se cambia en la app (textos, colores, widgets nuevos, apagar el chat) se ve en la web sin volver a pegar nada.

## 3. Qué funciona y qué no

La pantalla lo dice antes de empezar y cada función que no aplica no aparece, o explica por qué:

| Con la línea de código | Solo con WordPress y WooCommerce |
|---|---|
| Chat con el agente, con lo que la persona está mirando | Pedidos, carritos y su recuperación |
| Botón de WhatsApp, y de qué campaña vino cada chat | Cupones creados por la app |
| Formularios, popups, barras, quiz y calculadora | Puntos, saldo y referidos en la tienda |
| Páginas vistas, campañas y clics | Reseñas y preguntas en la ficha del producto |
| El botón de la agenda y sus citas | Avisos del navegador y «Avísame cuando llegue» |
| Los productos del archivo, en el chat, los correos y el quiz | Existencias al momento y estado del pedido |

- **Las ventas de una tienda que no es WooCommerce** entran como hasta hoy: los cobros por enlace, los leads ganados y la API. No se promete leer los pedidos de Shopify.
- **En el pago nunca aparece nada nuestro,** igual que en WordPress.

## 4. Los productos, desde el archivo de Google

- **«¿Dónde están tus productos?»** Se pega el enlace del archivo, o se sube. Por plataforma dice dónde encontrarlo. Sirven el XML y el de texto que piden Google, Meta y TikTok, y el de las colecciones de Shopify.
- **Antes de usarlo, una muestra:** «842 productos. Así se ven», con foto, nombre y precio, y lo que no se entendió. Si falta la moneda o un precio se puede leer de dos formas, se pregunta una vez; los que vienen sin precio se cuentan y se dice cuáles son.
- **Se actualiza solo dos veces al día** y con «Actualizar ahora». La pantalla dice cuándo fue la última y qué cambió.
- **Nunca se queda sin catálogo por un archivo malo.** Si no abre, trae errores o de repente trae menos de la mitad de los productos, se queda el anterior, se avisa y se pregunta antes de quitar nada.
- **Un producto que ya no viene** deja de ofrecerse en la siguiente actualización buena; lo que ya se conversó o se envió no cambia.
- **El agente dice de cuándo es el dato** solo cuando importa: si le preguntan si hay, si el archivo tiene más de un día o si van a pagar. «Según nuestro catálogo de hoy sí hay en talla M. ¿Te lo confirmo?». Para confirmarlo le pregunta al equipo (0.87.0).
- **No cobra solo con esos precios.** Deja el enlace de pago listo para que una persona lo mande con un toque.

### 4.1 Cómo quedó (parte C)

- **Lo que se acepta** se reconoce por lo que trae el archivo, no por su nombre: XML de Google (RSS o Atom), texto separado por tabuladores, comas o punto y coma, y el Atom de las colecciones de Shopify, que se sigue página por página. En UTF-8 o Windows-1252, con HTML dentro, comprimido o no. Uno cortado, vacío, un Excel o una página
  con su contraseña se dice con esas palabras. El enlace pasa por el mismo cuidado que los demás (nunca una dirección de adentro de una red) y sus redirecciones también.
- **Un precio que se lee de dos formas** no se adivina. «15.000» en pesos colombianos, chilenos, argentinos, guaraníes o colones son quince mil. En otra moneda, si ningún otro precio del archivo lo aclara, se pregunta con un producto suyo. Un archivo puede traer dos monedas: cada producto va en la suya.
- **Las tallas y los colores** son un solo producto: «desde $179.900», y cada una con su precio, su enlace y si hay. Si el archivo no dice si hay, se dice «sin dato»; nunca que hay.
- **De cuándo es el dato** es la hora en que la tienda confirmó lo que está en uso, no la del último intento. Un archivo que no abrió o que espera una respuesta no lo hace más nuevo.
- **Lo que se pregunta antes de tocar el catálogo:** trae menos de la mitad de los productos, más de la mitad de los precios cambió más del 60 %, o dejó de decir la moneda. Con «no», se quedan los de antes y no se vuelve a preguntar por lo mismo. Si el archivo vuelve a venir bien, la pregunta desaparece sola.
- **El aviso** sale al segundo intento automático fallido, uno por problema. Lo que falla con «Actualizar ahora» ya se ve en la pantalla.
- **Quitarlos se deshace durante siete días.** Si la web pasa a tener el plugin con WooCommerce, los del archivo se retiran solos cuando llega el primero de la tienda.
- **Qué hace el agente según la edad** (inteligencia.md §6.33). Hasta un día, el precio va como está y la fecha solo si preguntan si hay o van a pagar. De uno a tres días, dice de cuándo es una vez en el chat. Con más de tres, ni el precio ni si hay se dan como seguros: le pregunta al equipo y, si no hay a quién, manda el enlace. No queda en
  manos de la instrucción: si a la respuesta le falta, el código lo agrega.
- **El cobro que deja listo** (`prepare_product_charge`) lleva el precio del catálogo y su fecha, y siempre lo revisa una persona, aunque el negocio deje cobrar solo al agente. Si nadie lo puede revisar, comparte el enlace del producto.
- **Lo que sale sin que nadie lo revise** (la ficha y las fotos que manda el equipo, las tarjetas del chat, las respuestas a comentarios, los productos de los correos y el quiz) va sin precio y sin decir si hay cuando el catálogo pasa de tres días; el de hoy se ve en el enlace. En los correos, la lista «en oferta» queda vacía:
  anunciar un precio que ya cambió obliga a la tienda. Uno que no trae precio no se recomienda solo (`Commerce\Feed\Support\FeedPrices`).
- **En una cotización que arma el agente,** un precio de hace días o un producto del que no se sabe si hay hacen que la vea el equipo, aunque el agente las mande solo.
- **Sin carrito ni enlace de pago de la tienda:** «Vender desde el chat» los ofrece para mandarlos, y dice de cuándo es el catálogo.
- **Con varias webs,** después de la que manda sus pedidos responde por el negocio la que tiene sus productos en un archivo, aunque todavía le falte el código: por WhatsApp el agente ya puede vender (`Site::mainSite`).

## 5. Por dentro, lo que no puede fallar

- **Una web sin plugin no es una web caída.** Nadie le pide la versión del plugin ni le manda comandos. Que no haya visitas un domingo no es una falla: se avisa solo si la línea **desapareció** de la página (se revisa una vez al día) y el chat o un formulario estaban funcionando ahí.
- **Una sola regla dice qué puede cada web** (`SiteCapabilities`), y todas las pantallas, las estrategias, los requisitos y las herramientas del agente la usan. Hoy hay lugares que miran `platform`: se pasan a esta regla.
- **Webs que cambian de página sin recargar** (Wix y las hechas a la medida): cada página cuenta, y los formularios siguen sus reglas de página.
- **La misma privacidad:** respeta el aviso de cookies que reconoce, y si no hay uno, usa lo que se eligió en la app (sin permiso no se guarda nada en el navegador). No se lee lo que la persona escribe en otros formularios de la web.
- **El dominio manda:** la línea solo funciona en las direcciones que el negocio escribió; se pueden sumar otras.
- **Con la marca de la agencia,** la línea sale de su dominio.
- **Peso:** la línea trae un archivo de menos de 2 KB comprimido; lo demás se carga después de la página y solo si se usa. Con pruebas que lo miden, como las del script de hoy.

## 6. Lo que no entra

- **Una app en la tienda de Shopify o de Wix.** Pide otra revisión y otro mantenimiento: se decide cuando haya clientes que la pidan.
- **Pedidos y clientes de esas tiendas.** La API ya los recibe si alguien los quiere mandar.
- **Leer los formularios que ya tiene la web.** Zapier o Make los mandan a la app (0.90.0).
- **Reemplazar el inventario en vivo** de WooCommerce.

## 7. Datos

- `sites` suma `install` (`plugin` o `script`), las plataformas nuevas y la última vez que se vio la línea. No hay clave secreta: con la línea nada se firma, así que nada de lo que llega por ahí se cree como una venta.
- `product_feeds` (`pfd_`): el enlace del archivo (cifrado: a veces trae una clave), la última actualización buena, el último error y cuántos productos trae. También **de cuándo es el dato**: es la misma hora para todos los de una web, y si el archivo no cambió no hay que escribir miles de filas para decirlo.
- `products.product_feed_id` dice de cuál archivo salió cada uno. Usan la misma tabla y las mismas pantallas que los de WooCommerce.
- `GET /p/{clave}/web.js` es la línea: igual para todos, con caché corta.

## 8. Quién construye qué

El contrato común ya está en la rama, con sus pruebas (`tests/Feature/Sites/{SiteCapabilities,WebLine}Test.php`): las columnas de `sites`, `products.page_key`, `SiteCapabilities`, la línea (`Sites\Web`) y la v28 del contrato de eventos (`source.platform` acepta `web`).

- **Una sola regla.** `SiteCapabilities` dice qué puede una web: `widgets`, `visits`, `product_feed`, `orders`, `coupons`, `loyalty`, `product_page`, `push`, `restock`, `live_stock`, `own_forms` y `commands`. Con la línea, las tres primeras; con el
  plugin sin WooCommerce, además los formularios propios y los comandos; con el plugin y WooCommerce, todo menos el archivo de productos, porque ya manda su catálogo. Se pregunta con `$site->can(…)`, `Site::whereCan(…)` o
  `SiteCapabilities::only()`, y en el panel con `site.can`.
- **Manda cómo se conectó, no con qué está hecha.** Un WooCommerce con la línea es una tienda (`sells`: se le habla de productos), pero no manda pedidos.
- **La primera tienda** (`storeFirst`, `mainSite`) sigue siendo la que manda pedidos, aunque haya otra web más antigua con la línea.
- **Lo que ya quedó cubierto:** `SendSiteCommand` y el cambio de clave se niegan con el nombre de la web, un carrito no arma un enlace que nadie puede abrir, y una firma no vale nada contra una web sin clave.
- **Qué producto es una página.** `Commerce\Support\ProductPage`: `key($url)` da la huella de una dirección sin el dominio, el idioma, la colección, la variante ni las marcas de los anuncios, y `find($site, $url)` trae el producto. La parte C la escribe
  en `products.page_key` al leer el archivo; la parte A la usa para decirle al agente qué está mirando la persona.
- **La línea.** `Sites\Web\WebLine` arma la dirección y el código que se copia (`url`, `code`; con la marca de la agencia, desde su dominio) y dice si el HTML de una página lo trae (`in`).
- **Se conecta sola.** Una web con la línea se crea `pending`, y así ya contesta sus widgets y recibe visitas (`Site::answers()`). La primera visita de verdad la conecta, una sola vez (`Sites\Web\SeeWebLine`: estado, fecha, historial y marca del
  negocio); después solo se anota la hora. No la conectan un robot ni otra dirección, y una que alguien desconectó no vuelve sola.
- **De la línea al plugin.** Si alguien instala después el plugin en esa web, es la misma, con su historial, y desde ese momento puede todo.

| Parte | Qué | Prefijo | Textos |
|---|---|---|---|
| **A** | La línea, las webs sin recarga, las páginas y los productos que mira la persona, y todos los lugares que hoy suponen el plugin (§2, §3 y §5) | `9501xx` | — |
| **B** | Conectar una web: reconocerla, los pasos, mandarlos, revisarla y avisar si desaparece (§2 y §3) | `9502xx` | `any-web.json` |
| **C** | Los productos desde el archivo y lo que dice el agente (§4) | `9503xx` | `product-feed.json` |
