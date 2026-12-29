// CI del tracker (tracker/CLAUDE.md §9): tamaño gzip y nada de eval ni new Function.
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

const wordpress = {
    'tracker.min.js': 6144,
    'igr-pixels.js': 3072,
    'igr-banner.js': 2048,
    // Widgets (Fase 3): el runtime y un paquete por familia, cada uno bajo demanda.
    // 0.67.0 (seguridad, G7): +256 porque la dirección de la página que los widgets mandan al hub pasa por el mismo
    // `cleanUrl` del tracker (sin la clave del pedido, tokens, contraseñas ni correos en la consulta).
    // 0.84.0: +512 por el tiempo máximo de cada petición (un botón se quedaba en «Enviando…»), los popups que esperan a que
    // la persona termine con el aviso de cookies, el chat o lo que escribe, los botones de abajo que se apilan solos y
    // volver a mostrar el widget a quien se quedó sin su cupón.
    'igr-widgets.js': 5888,
    // Popup al nivel de Privy (0.30.0, W2–W4): hoja inferior en el celular, imagen al lado, «No, gracias», cuenta
    // regresiva, aplicar el cupón al carrito y «Recíbelo por WhatsApp». Solo cargan cuando un widget de captación aplica
    // y después de la página; el quiz comparte el formulario y la hoja inferior, sin lo demás (lib/popup.ts).
    // 0.34.0 (W11): +256 por los estilos de diseño (redondeado, recto, llamativo) en el formulario compartido; las formas
    // van como variables CSS del hub y el paquete solo las aplica.
    // 0.84.0: +256 en la captación porque pregunta por el cupón que la tienda todavía está creando y lo muestra al llegar.
    'igr-w-capture.js': 8704,
    'igr-w-wheel.js': 8448,
    // 0.34.0 (W12): +256 por la barra de progreso (con el camino más largo de las ramas), las opciones con imagen y el
    // resultado en rejilla; solo carga donde hay un quiz.
    // 0.98.0 (plugin 0.1.33): +64 por el «+ IVA» de los productos del resultado.
    'igr-w-quiz.js': 7488,
    // 0.59.0 (plugin 0.1.21): +640 por el botón a la medida compartido con el chat (lib/launcher.ts: forma, tamaño, sombra,
    // separación y lado en el celular como variables del hub, la animación para llamar la atención y aparecer a los N
    // segundos o al bajar el N %). Solo carga en sitios con el botón de WhatsApp y después de la página.
    'igr-w-wa.js': 3712,
    'igr-w-commerce.js': 6656, // 0.34.0 (W8): «Agregar al carrito» en cada tarjeta y «Llévalos juntos» con el total; solo carga donde hay un slot de comercio
    'igr-w-reviews.js': 5120,
    // 0.30.0 (W6): suma el botón flotante con su panel, la página del programa ([igr_program]), el historial y las formas de
    // ganar, y el color de la tienda (W2); solo carga donde está el programa. 0.84.0: +768 por «Tus cupones» con «Copiar» y
    // «Usar ahora» (lib/coupon.ts), la pregunta antes de canjear y la espera del cupón que la tienda no alcanzó a crear.
    'igr-w-loyalty.js': 6912,
    'igr-w-survey.js': 3072,
    'igr-w-quote.js': 5120, // un paso por pregunta, tarjetas y el precio animado; solo carga donde está el cotizador
    // Chat de la web (0.26.0): solo carga en sitios con el chat y después de la página (tracker/CLAUDE.md §8). 0.72.0: +256
    // por la conexión abierta, que quita casi todas las consultas del navegador mientras el chat está a la vista. 0.84.0:
    // +128 por los mensajes de a uno (dos seguidos abrían dos conversaciones), la confirmación de que es una persona y el
    // cursor dentro del chat a pantalla completa. 0.90.0: +512 por lo que cambia en la conversación al comprobar quién es (el
    // código nuevo del chat sin perder un mensaje, las otras pestañas y el chat bloqueado cuando vence); la tarjeta va aparte.
    // 0.91.0: +128 por el enlace a las peticiones, quejas y reclamos al pie y por abrirse solo con `#igr-chat`.
    'igr-w-chat.js': 13312,
    // Comprobar quién es (0.90.0, plugin 0.1.31): la tarjeta del correo o el WhatsApp y del código. Solo baja si el negocio lo
    // encendió, hay algo que comprobar y el chat está abierto.
    'igr-w-verify.js': 2816,
    // Conversión en la tienda (0.55.0, plugin 0.1.18): la barra de envío gratis, «sale hoy» y cuenta regresiva (con la
    // barra de arriba que empuja la página, lib/pin.ts, compartida con la de captación), el botón de compra fijo, los
    // sugeridos con «Agregar» por la Store API y la popularidad. ≤ 6,25 KB porque son cuatro widgets en un paquete; solo
    // carga en una tienda donde alguno de ellos aplica y después de la página. 0.84.0: +128 por el país de los precios
    // cuando WordPress solo dice «es» y porque las barras cuentan el espacio que ya ocupa el aviso de cookies.
    'igr-w-store.js': 6528,
    // El aviso por segmento (0.78.0, plugin 0.1.27): salió de igr-w-commerce.js porque el de arriba está en todas las
    // páginas. Trae la barra que empuja la página (lib/pin.ts) y el recuerdo del cierre; solo carga con un aviso activo.
    'igr-w-notice.js': 3584,
    // «Usar saldo» y, desde la 0.56.0 (plugin 0.1.19), el canje de puntos en el checkout (+256: la lista de recompensas
    // con «Canjear», el canje en el hub, aplicar el cupón por el plugin y sus mensajes); solo carga en el checkout con sesión.
    // 0.84.0: +512 por los cupones que la persona ya tiene («Usar»), la pregunta antes de canjear y la espera del cupón.
    'igr-wallet.js': 2816,
    // Código único por visita de un afiliado (0.56.0, plugin 0.1.19): el plugin lo encola en todas las páginas públicas
    // cuando algún afiliado tiene códigos únicos, así que va con un límite propio y pequeño (objetivo < 1,5 KB). Sin
    // `?ref=` en la URL no hace nada.
    'igr-aff.js': 1536,
    // Avisos del navegador (0.57.0, plugin 0.1.20): el plugin encola `igr-push.js` en las páginas públicas con `ps`
    // encendido (la tarjeta del carrito y del pago, y `window.igrPush` para «Avísame en este navegador»), y sirve el
    // service worker `igr-push-sw.js` en `/?igr_sw=1`. Ninguno pasa por el tracker ni por el runtime de widgets.
    'igr-push.js': 2048,
    'igr-push-sw.js': 1536,
};
/*
 * Los mismos, para una web sin nuestro plugin (0.95.0, hub/resources/web-bundles; los sirve el hub en `/p/js/{versión}/`). Un WordPress nunca los carga.
 * `igr-line.js` es `web.js` sin la configuración de cada web, que le pone el hub: con ella no pasa de 2 KB (`WebLineFileTest`).
 */
const web = {
    'igr-line.js': 384,
    // El tracker más lo que en WordPress ya resuelve el plugin en PHP: reconocer la página y el producto (~1,8 KB), seguir a la web que cambia de
    // página sin recargar (~0,5 KB) y preguntarle el permiso a Shopify, Wix, Webflow o al aviso de cookies que haya (~1,3 KB, con la lista de avisos).
    // La meta eran 8 KB. Partirlo en dos archivos le sumaba otra descarga a cada página de producto, que es donde menos conviene.
    'igr-web.js': 9984,
    'igr-pixels.js': 3072,
    'igr-banner.js': 2048,
    // Con lo que cambia de página sin recargar: el que deja de valer se va, el que vale aparece y el chat sigue abierto con lo escrito.
    'igr-widgets.js': 6656,
    'igr-w-capture.js': 8448, // sin «Aplicar a mi carrito», que es de WooCommerce
    'igr-w-wheel.js': 7936,
    'igr-w-quiz.js': 7680,
    'igr-w-wa.js': 3968,
    'igr-w-quote.js': 5120,
    'igr-w-chat.js': 13696,
    'igr-w-verify.js': 2816,
};
// Un service worker no tiene `window` ni `document`: si el paquete los nombra, falla al instalarse.
const NO_DOM = ['igr-push-sw.js'];
let failed = false;
for (const [folder, limits] of Object.entries({ 'connector/assets/': wordpress, 'hub/resources/web-bundles/': web })) {
    console.log(folder);
    const dir = new URL('../../' + folder, import.meta.url).pathname;
    for (const [file, limit] of Object.entries(limits)) {
        const code = readFileSync(dir + file);
        const size = gzipSync(code, { level: 9 }).length;
        const bad = /\beval\s*\(|new\s+Function\s*\(/.test(code.toString());
        const dom = NO_DOM.includes(file) && /\b(window|document|localStorage|sessionStorage)\b/.test(code.toString());
        const ok = size <= limit && !bad && !dom;
        failed ||= !ok;
        console.log(`${ok ? '✓' : '✗'} ${file}: ${size} B gzip (límite ${limit})${bad ? ' · usa eval o new Function' : ''}${dom ? ' · nombra window, document o el almacenamiento (es un service worker)' : ''}`);
    }
}
process.exit(failed ? 1 : 0);
