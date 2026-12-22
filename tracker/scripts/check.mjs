// CI del tracker (tracker/CLAUDE.md §9): tamaño gzip y nada de eval ni new Function.
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

const dir = new URL('../../connector/assets/', import.meta.url).pathname;
const limits = {
    'tracker.min.js': 6144,
    'igr-pixels.js': 3072,
    'igr-banner.js': 2048,
    // Widgets (Fase 3): el runtime y un paquete por familia, cada uno bajo demanda.
    // 0.67.0 (seguridad, G7): +256 porque la dirección de la página que los widgets mandan al hub pasa por el mismo
    // `cleanUrl` del tracker (sin la clave del pedido, tokens, contraseñas ni correos en la consulta).
    'igr-widgets.js': 5376,
    // Popup al nivel de Privy (0.30.0, W2–W4): hoja inferior en el celular, imagen al lado, «No, gracias», cuenta
    // regresiva, aplicar el cupón al carrito y «Recíbelo por WhatsApp». Solo cargan cuando un widget de captación aplica
    // y después de la página; el quiz comparte el formulario y la hoja inferior, sin lo demás (lib/popup.ts).
    // 0.34.0 (W11): +256 por los estilos de diseño (redondeado, recto, llamativo) en el formulario compartido; las formas
    // van como variables CSS del hub y el paquete solo las aplica.
    'igr-w-capture.js': 8448,
    'igr-w-wheel.js': 8448,
    // 0.34.0 (W12): +256 por la barra de progreso (con el camino más largo de las ramas), las opciones con imagen y el
    // resultado en rejilla; solo carga donde hay un quiz.
    'igr-w-quiz.js': 7424,
    // 0.59.0 (plugin 0.1.21): +640 por el botón a la medida compartido con el chat (lib/launcher.ts: forma, tamaño, sombra,
    // separación y lado en el celular como variables del hub, la animación para llamar la atención y aparecer a los N
    // segundos o al bajar el N %). Solo carga en sitios con el botón de WhatsApp y después de la página.
    'igr-w-wa.js': 3712,
    'igr-w-commerce.js': 6656, // 0.34.0 (W8): «Agregar al carrito» en cada tarjeta y «Llévalos juntos» con el total; solo carga donde hay un slot de comercio
    'igr-w-reviews.js': 5120,
    'igr-w-loyalty.js': 6144, // 0.30.0 (W6): suma el botón flotante con su panel, la página del programa ([igr_program]), el historial y las formas de ganar, y el color de la tienda (W2); solo carga donde está el programa
    'igr-w-survey.js': 3072,
    'igr-w-quote.js': 5120, // un paso por pregunta, tarjetas y el precio animado; solo carga donde está el cotizador
    // Chat de la web (0.26.0): solo carga en sitios con el chat y después de la página (tracker/CLAUDE.md §8). 0.72.0: +256
    // por la conexión abierta, que quita casi todas las consultas del navegador mientras el chat está a la vista.
    'igr-w-chat.js': 12544,
    // Conversión en la tienda (0.55.0, plugin 0.1.18): la barra de envío gratis, «sale hoy» y cuenta regresiva (con la
    // barra de arriba que empuja la página, lib/pin.ts, compartida con la de captación), el botón de compra fijo, los
    // sugeridos con «Agregar» por la Store API y la popularidad. ≤ 6,25 KB porque son cuatro widgets en un paquete; solo
    // carga en una tienda donde alguno de ellos aplica y después de la página.
    'igr-w-store.js': 6400,
    // El aviso por segmento (0.78.0, plugin 0.1.27): salió de igr-w-commerce.js porque el de arriba está en todas las
    // páginas. Trae la barra que empuja la página (lib/pin.ts) y el recuerdo del cierre; solo carga con un aviso activo.
    'igr-w-notice.js': 3584,
    // «Usar saldo» y, desde la 0.56.0 (plugin 0.1.19), el canje de puntos en el checkout (+256: la lista de recompensas
    // con «Canjear», el canje en el hub, aplicar el cupón por el plugin y sus mensajes); solo carga en el checkout con sesión.
    'igr-wallet.js': 2304,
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
// Un service worker no tiene `window` ni `document`: si el paquete los nombra, falla al instalarse.
const NO_DOM = ['igr-push-sw.js'];
let failed = false;
for (const [file, limit] of Object.entries(limits)) {
    const code = readFileSync(dir + file);
    const size = gzipSync(code, { level: 9 }).length;
    const bad = /\beval\s*\(|new\s+Function\s*\(/.test(code.toString());
    const dom = NO_DOM.includes(file) && /\b(window|document|localStorage|sessionStorage)\b/.test(code.toString());
    const ok = size <= limit && !bad && !dom;
    failed ||= !ok;
    console.log(`${ok ? '✓' : '✗'} ${file}: ${size} B gzip (límite ${limit})${bad ? ' · usa eval o new Function' : ''}${dom ? ' · nombra window, document o el almacenamiento (es un service worker)' : ''}`);
}
process.exit(failed ? 1 : 0);
