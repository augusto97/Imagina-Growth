/*
 * Qué página es cuando no hay un plugin que lo diga (0.95.0, docs/diseno/en-cualquier-web.md §5): la forma de su dirección en cada plataforma y lo
 * que la web publica para Google (`application/ld+json`, `og:type` y `product:price:*`). Un dato mal escrito no rompe nada y, en una duda, es
 * «otra». El pago se reconoce antes que todo lo demás: ahí nunca aparece nada nuestro.
 */
import type { PageData } from '../types';
import { cut, ID, QUERY } from '../util';

type Bag = Record<string, unknown>;

/** El idioma o el país que muchas webs ponen de primero. */
const LANG = /^\/(?:es|en|pt|fr|it|de|ca|mx|co|ve|ar|cl|pe|ec|uy|us|br)(?:-[a-z]{2,4})?(?=\/|$)/;
const PAY = /\/(?:checkouts?|pago|pagar|finalizar-(?:compra|pedido)|payment|paypal-checkout)(?:\/|$)/;
/** Páginas de pago que no se conocen por su dirección: la de PrestaShop, la de WooCommerce y cualquiera con el campo de la tarjeta. */
const CARD = 'body#checkout,body.woocommerce-checkout,[autocomplete*=cc-]';
const BLOG = /^\/(?:blogs?|posts?|noticias|articulos?|news)(?:\/|$)/;
const ITEM = /^(?:\/(?:collections|colecciones|categorias?|categories)\/[^/]+)?(\/(?:products?|productos?|product-page|(?:shop|store|tienda)\/p)\/([^/]+))$/;
const LIST = /^\/(?:collections?|colecciones|categor(?:y|ies|ias?)|product-category|categoria-producto|shop|store|tienda|products|productos|catalogo)(?:\/([^/]+))?(?:\/|$)/;
const REST: [string, RegExp][] = [
    ['home', /^\/(?:index\.\w+|home|inicio)?$/],
    ['cart', /^\/(?:cart|cart-page|carrito|carro|shopping-cart)$/],
    ['search', /^\/(?:search|buscar|busqueda|search-results|resultados)(?:\/|$)/],
    ['account', /^\/(?:account|my-account|mi-cuenta|cuenta|login)(?:\/|$)/],
    ['thankyou', /^\/(?:thank-you(?:-page)?|gracias|order-confirmation|pedido-recibido)(?:\/|$)/],
];

const text = (v: unknown, n = 300): string => (typeof v === 'object' ? '' : cut(v, n).replace(/\s+/g, ' ').trim());
const list = (v: unknown): Bag[] => ([] as unknown[]).concat(v).filter((x) => x && typeof x === 'object') as Bag[];
const meta = (n: string): string => document.querySelector('meta[property="' + n + '"]')?.getAttribute('content') || '';
const h1 = (): string => text(document.querySelector('h1')?.textContent);
const data = (): string[] => Array.from(document.querySelectorAll('script[type="application/ld+json"]'), (s) => s.textContent || '');
const og = (): string => ['og:type', 'og:title', 'product:price:amount'].map(meta).join('|');

/** El título de la página, sin el «(2)» que le pone el chat con los mensajes sin leer. */
export const title = (): string => document.title.replace(/^\(\d+\) /, '');

/** Lo que la página dice de sí misma: para saber cuándo la web ya pintó la nueva y no tomar por suyo lo que quedó de la anterior. */
export const facts = (): string => ['', title(), h1(), og(), ...data(), ''].join('\n');

/** La dirección sin el idioma, la colección por la que se entró ni la barra final. La que va después de `#!/` también es una página. */
function route(u: URL): string {
    const p = (u.pathname + (/^#!?\//.test(u.hash) ? u.hash.slice(1) : '')).toLowerCase().replace(LANG, '').replace(/(.)\/+$/, '$1') || '/';
    const m = ITEM.exec(p);
    return m ? (m[1] as string) : p;
}

const param = (u: URL, re: RegExp): string => (Array.from(u.searchParams).find(([k, v]) => v && re.test(k)) || ['', ''])[1];

/** La misma para la misma página: no cambia con un `#`, un filtro ni las marcas de un anuncio (lo demás de la consulta no dice qué página es). */
export function pageKey(u: URL): string {
    let k = route(u) + '?';
    u.searchParams.forEach((v, n) => (k += ID.test(n) || QUERY.test(n) ? n + '=' + v + '&' : ''));
    return k;
}

/** Con qué se nombra lo que muestra: el de la consulta o el último tramo de la dirección. */
const idOf = (u: URL): string => cut(param(u, ID) || route(u).split('/').pop(), 64);

/** Qué página es solo por su dirección: lo que se sabe apenas la web cambia, antes de que la pinte. */
export function shapeOf(u: URL): PageData {
    const p = route(u);
    if (BLOG.test(p)) return { type: 'blog' };
    if (ITEM.test(p)) return { type: 'product', objectId: idOf(u), objectType: 'product' };
    if (PAY.test(p) || /^(?:checkout|pagos?|pay)\./i.test(u.hostname)) return { type: 'checkout' };
    let type = (REST.find((r) => r[1].test(p)) || ['other'])[0];
    if (type === 'home' && u.searchParams.get('s')) type = 'search';
    if (type === 'search') {
        const query = cut(param(u, QUERY), 300);
        return query ? { type, search: { query } } : { type };
    }
    const c = LIST.exec(p);
    if (type !== 'other' || !c) return { type };
    return c[1] ? { type: 'category', objectId: idOf(u), objectType: 'category' } : { type: 'category' };
}

/** Los `Product` de un `ld+json`, sueltos, en una lista, en `@graph` o como lo principal de la página. Los de un listado no cuentan. */
function products(v: unknown): Bag[] {
    return list(v).flatMap((n) => (/\bProduct(Group)?\b/.test(String(n['@type'])) ? [n] : products([n['@graph'], n['mainentity']].flat())));
}

/** Los precios de un producto y los de sus variantes, cada uno con lo que diga quien lo contiene (la dirección, la moneda, si hay). */
function prices(v: unknown, up?: Bag): Bag[] {
    return list(v).flatMap((n) => {
        const o = { ...up, ...n };
        return [o, ...prices([n['offers'], n['hasvariant'], n['pricespecification']].flat(), o)];
    });
}

/** El precio tal como lo publica la web, o nada: uno en cero o que no se entiende no se inventa. */
function price(v: unknown): string {
    const p = text(v);
    return /^\d{1,16}(\.\d{1,6})?$/.test(p) && Number(p) ? p : '';
}
const cost = (o: Bag): string => price(o['price'] ?? o['lowprice']);

/** ¿Hay? Lo que no se entiende queda sin decir. */
const stock = (v: unknown): boolean | undefined => (/out.?of|sold|discont/i.test(String(v)) ? false : /stock|store|limited|online|order|sale/i.test(String(v)) ? true : undefined);

function product(u: URL, shape: PageData, old: string): PageData['product'] {
    const here = pageKey(u);
    const same = (v: unknown): boolean => {
        try {
            return !!v && pageKey(new URL(v as string, u)) === here;
        } catch {
            return false;
        }
    };
    const fresh: Bag[] = [];
    let p: Bag | undefined;
    for (const s of data()) {
        try {
            // Hay webs que escriben `Offers` y `Price`: los nombres se leen en minúscula.
            for (const x of products(JSON.parse(s.replace(/"[@\w]+"\s*:/g, (k) => k.toLowerCase())))) {
                if (!p && [x, ...prices(x)].some((o) => same(o['url']) || same(o['@id']))) p = x;
                if (!old.includes(s)) fresh.push(x);
            }
        } catch {
            /* un JSON mal escrito: se sigue con los demás */
        }
    }
    const one = fresh[0];
    if (!p && one && (shape.type === 'product' || (!fresh[1] && !one['url']))) p = one;
    const tags = /product/.test(meta('og:type')) && !old.includes(og());
    if (!p && !tags) return undefined;
    const all = p ? prices(p) : [];
    const variant = u.searchParams.get('variant');
    const mine = variant ? all.filter((o) => String(o['url']).indexOf(variant) >= 0) : [];
    const some = mine[0] ? mine : all;
    const offer = some.find(cost);
    const has = some.map((o) => stock(o['availability']));
    const cur = text(offer?.['pricecurrency']) || meta('product:price:currency');
    return {
        id: cut(text(p?.['productid'] ?? p?.['productgroupid']) || meta('product:retailer_item_id') || idOf(u), 64),
        variationId: variant ? cut(variant, 64) : undefined,
        sku: text(p?.['sku'], 100) || undefined,
        // Puede venir con `&amp;` o con etiquetas: se lee, no se ejecuta.
        name: text(new DOMParser().parseFromString(text(p?.['name']) || meta('og:title') || title(), 'text/html').body.textContent),
        price: (offer ? cost(offer) : price(meta('product:price:amount'))) || undefined,
        currency: /^[A-Z]{3}$/.test(cur) ? cur : undefined,
        inStock: has.includes(true) || (has.includes(false) ? false : stock(meta('product:availability'))),
    };
}

/** La página completa, ya pintada. `old`: lo que decía la anterior (`facts`), que la web pudo dejar puesto. */
export function recognise(u: URL, old = ''): PageData {
    const s = shapeOf(u);
    if (s.type === 'checkout' || document.querySelector(CARD)) return { type: 'checkout' };
    if (/category|product|other/.test(s.type as string)) {
        const p = product(u, s, old);
        if (p) return { type: 'product', objectId: p.id, objectType: 'product', product: p };
        if (s.objectId && s.type === 'category') {
            const name = h1();
            s.name = name && !old.includes('\n' + name + '\n') ? name : cut(title(), 200);
        }
    }
    return s;
}
