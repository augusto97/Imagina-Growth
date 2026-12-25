import { beforeEach, describe, expect, it } from 'vitest';
import { facts, pageKey, recognise, shapeOf } from '../../src/web/page';

/** Una web sin plugin no dice qué página es: se reconoce por su dirección y por lo que publica para Google (0.95.0). */
const at = (url: string, old = '') => recognise(new URL(url, 'https://mitienda.com'), old);
const ld = (v: unknown): string => '<script type="application/ld+json">' + (typeof v === 'string' ? v : JSON.stringify(v)) + '</script>';
const product = (o: Record<string, unknown> = {}) => ({
    '@context': 'https://schema.org',
    '@type': 'Product',
    name: 'Tenis Rojos',
    offers: { '@type': 'Offer', price: '129900.00', priceCurrency: 'COP', availability: 'https://schema.org/InStock' },
    ...o,
});

beforeEach(() => {
    document.head.innerHTML = '';
    document.body.innerHTML = '';
    document.body.className = document.body.id = '';
    document.title = 'Mi tienda';
});

describe('qué página es, por su dirección', () => {
    it.each([
        // Inicio, también con el idioma o el país delante.
        ['/', 'home'],
        ['/es', 'home'],
        ['/es-co/', 'home'],
        ['/index.html', 'home'],
        ['/inicio', 'home'],
        // Producto, con la forma de cada plataforma.
        ['/products/tenis-rojos', 'product'],
        ['/es/products/tenis-rojos?variant=41', 'product'],
        ['/collections/zapatos/products/tenis-rojos', 'product'],
        ['/productos/tenis-rojos/', 'product'],
        ['/product-page/tenis-rojos', 'product'],
        ['/product/tenis-rojos', 'product'],
        ['/producto/tenis-rojos/', 'product'],
        ['/shop/p/tenis-rojos', 'product'],
        ['/store/p/tenis-rojos', 'product'],
        // Colección.
        ['/collections', 'category'],
        ['/collections/zapatos', 'category'],
        ['/productos', 'category'],
        ['/category/zapatos', 'category'],
        ['/product-category/zapatos/', 'category'],
        ['/categoria-producto/zapatos/', 'category'],
        ['/shop', 'category'],
        ['/tienda/', 'category'],
        // Carrito.
        ['/cart', 'cart'],
        ['/cart-page', 'cart'],
        ['/carrito/', 'cart'],
        // Búsqueda.
        ['/search?q=tenis', 'search'],
        ['/buscar?q=tenis', 'search'],
        ['/?s=tenis', 'search'],
        // Blog.
        ['/blog', 'blog'],
        ['/blogs/noticias/como-elegir', 'blog'],
        ['/post/como-elegir', 'blog'],
        // Cuenta y gracias.
        ['/account/login', 'account'],
        ['/mi-cuenta/', 'account'],
        ['/order-confirmation', 'thankyou'],
        ['/thank-you-page/abc', 'thankyou'],
        // En una duda, «otra».
        ['/nosotros', 'other'],
        ['/p/contacto.html', 'other'],
        ['/productividad', 'other'],
        ['/tiendas', 'other'],
        ['/cartagena', 'other'],
    ])('%s es %s', (url, type) => {
        expect(at(url).type).toBe(type);
    });
});

describe('en el pago nunca aparece nada nuestro', () => {
    it.each([
        ['Shopify', '/checkouts/cn/abc123'],
        ['Shopify con el número de la tienda', '/12345/checkouts/abc123'],
        ['Shopify con idioma', '/es/checkout'],
        ['Squarespace', '/checkout?cartToken=abc'],
        ['Webflow', '/checkout'],
        ['Webflow con PayPal', '/paypal-checkout'],
        ['Wix', '/checkout?appSectionParams=1'],
        ['Tiendanube', '/checkout/v3/start/123/abc'],
        ['Tiendanube, el último paso', '/checkout/v3/next/123/abc'],
        ['WooCommerce con la línea', '/finalizar-compra/'],
        ['el pedido por pagar de WooCommerce', '/checkout/order-pay/55/?key=wc_1'],
        ['a la medida', '/pago'],
        ['a la medida, por pasos', '/compra/pagar/2'],
        ['con la dirección después del #', '/tienda#!/~/checkout'],
        ['con la dirección después del # sin exclamación', '/#/checkout/pago'],
        ['en mayúsculas', '/Checkout'],
        ['en su propio subdominio', 'https://checkout.mitienda.com/abc'],
        ['en el subdominio de pagos', 'https://pagos.mitienda.com/f/1'],
    ])('%s: %s', (_who, url) => {
        expect(at(url).type).toBe('checkout');
        expect(shapeOf(new URL(url, 'https://mitienda.com')).type).toBe('checkout');
    });

    it('una página con el campo de la tarjeta es el pago, diga lo que diga su dirección', () => {
        document.body.innerHTML = '<form><input autocomplete="section-pago cc-number"></form>';
        expect(at('/servicios/plan-anual').type).toBe('checkout');
        document.body.innerHTML = '';
        document.body.id = 'checkout';
        expect(at('/pedido').type).toBe('checkout');
        document.body.id = '';
        document.body.className = 'page woocommerce-checkout';
        expect(at('/terminar').type).toBe('checkout');
    });

    it.each([
        ['un artículo del blog que habla del pago', '/blog/checkout', 'blog'],
        ['un producto que se llama así', '/products/checkout', 'product'],
        ['una página que explica los pagos', '/medios-de-pago', 'other'],
        ['una palabra que solo se parece', '/checkout-tips', 'other'],
    ])('%s no lo es: %s', (_what, url, type) => {
        expect(at(url).type).toBe(type);
    });
});

describe('el producto, con lo que la web publica para Google', () => {
    it('lee el nombre, el precio, la moneda y si hay', () => {
        document.head.innerHTML = ld(product({ sku: 'TR-1', productID: '8811' }));
        expect(at('/products/tenis-rojos')).toEqual({
            type: 'product',
            objectId: '8811',
            objectType: 'product',
            product: { id: '8811', sku: 'TR-1', name: 'Tenis Rojos', price: '129900.00', currency: 'COP', inStock: true },
        });
    });

    it('también dentro de @graph, en una lista o como página principal', () => {
        for (const v of [{ '@context': 'https://schema.org', '@graph': [{ '@type': 'WebSite' }, product()] }, [{ '@type': 'Organization' }, product()], { '@type': 'WebPage', mainEntity: product() }, product({ '@type': ['Product', 'Thing'] })]) {
            document.head.innerHTML = ld(v);
            expect(at('/producto/tenis-rojos').product).toMatchObject({ name: 'Tenis Rojos', price: '129900.00', currency: 'COP' });
        }
    });

    it('con variantes toma la que se está viendo y, sin elegir, la primera con precio', () => {
        document.head.innerHTML = ld({
            '@type': 'ProductGroup',
            productGroupID: '77',
            name: 'Camisa',
            hasVariant: [
                { '@type': 'Product', offers: { url: 'https://mitienda.com/products/camisa?variant=1', price: 50000, priceCurrency: 'COP', availability: 'http://schema.org/OutOfStock' } },
                { '@type': 'Product', offers: { url: 'https://mitienda.com/products/camisa?variant=2', price: 62000.5, priceCurrency: 'COP', availability: 'http://schema.org/InStock' } },
            ],
        });
        expect(at('/products/camisa').product).toMatchObject({ id: '77', price: '50000', inStock: true });
        expect(at('/products/camisa?variant=2').product).toMatchObject({ price: '62000.5', inStock: true, variationId: '2' });
        expect(at('/products/camisa?variant=1').product).toMatchObject({ price: '50000', inStock: false });
    });

    it('un precio desde (AggregateOffer) y uno con sus condiciones también sirven', () => {
        document.head.innerHTML = ld(product({ offers: { '@type': 'AggregateOffer', lowPrice: '89000', highPrice: '99000', priceCurrency: 'COP' } }));
        expect(at('/products/x').product).toMatchObject({ price: '89000', currency: 'COP' });
        document.head.innerHTML = ld(product({ offers: [{ '@type': 'Offer', priceSpecification: [{ price: '45.90', priceCurrency: 'USD' }] }] }));
        expect(at('/products/x').product).toMatchObject({ price: '45.90', currency: 'USD' });
    });

    it('sin precio, o con uno que no se entiende, no se inventa', () => {
        for (const price of [undefined, '', 'Consultar', '$ 129.900', '0', 0, '1.299,00']) {
            document.head.innerHTML = ld(product({ offers: { price, priceCurrency: 'COP' } }));
            const p = at('/products/tenis-rojos');
            expect(p.type).toBe('product');
            expect(p.product?.price).toBeUndefined();
            expect(p.product?.name).toBe('Tenis Rojos');
        }
    });

    it('sin decir si hay, no se afirma', () => {
        document.head.innerHTML = ld(product({ offers: { price: '10', priceCurrency: 'COP' } }));
        expect(at('/products/x').product?.inStock).toBeUndefined();
    });

    it('un JSON mal escrito no rompe nada y se sigue con lo demás', () => {
        document.head.innerHTML = ld('{"@type":"Product", "name": "Roto",') + ld('null') + ld('"texto"') + ld('') + ld(product());
        expect(at('/products/tenis-rojos').product?.name).toBe('Tenis Rojos');
        document.head.innerHTML = ld('{"@type":"Product", "name": "Roto",');
        expect(at('/products/tenis-rojos')).toMatchObject({ type: 'product', objectId: 'tenis-rojos' });
    });

    it('con og:type y product:price:*', () => {
        document.head.innerHTML =
            '<meta property="og:type" content="product"><meta property="og:title" content="Silla &amp; mesa"><meta property="product:price:amount" content="350000"><meta property="product:price:currency" content="COP"><meta property="product:availability" content="out of stock"><meta property="product:retailer_item_id" content="S-9">';
        expect(at('/catalogo-2027/silla')).toMatchObject({ type: 'product', product: { id: 'S-9', name: 'Silla & mesa', price: '350000', currency: 'COP', inStock: false } });
    });

    it('una web a la medida se reconoce por sus datos y se identifica por su consulta', () => {
        document.head.innerHTML = ld(product());
        expect(at('/producto.php?id=88&utm_source=meta')).toMatchObject({ type: 'product', objectId: '88', product: { id: '88' } });
        expect(at('/tenis-rojos-de-cuero')).toMatchObject({ type: 'product', objectId: 'tenis-rojos-de-cuero' });
    });

    it('una lista de productos es una colección, no un producto', () => {
        document.head.innerHTML = ld([product(), product({ name: 'Otros' })]) + ld({ '@type': 'ItemList', itemListElement: [product()] });
        expect(at('/collections/zapatos')).toMatchObject({ type: 'category', objectId: 'zapatos' });
        expect(at('/destacados').type).toBe('other');
        document.head.innerHTML = ld([product({ name: 'Relacionado', url: '/products/otro' }), product({ url: 'https://mitienda.com/es/products/tenis-rojos' })]);
        expect(at('/products/tenis-rojos').product?.name).toBe('Tenis Rojos');
    });

    it('un producto en los datos no convierte en ficha el inicio, el blog ni el carrito', () => {
        document.head.innerHTML = ld(product());
        for (const [url, type] of [['/', 'home'], ['/blog/tenis', 'blog'], ['/cart', 'cart'], ['/checkout', 'checkout']] as const) expect(at(url)).toEqual({ type });
    });

    it('los datos de la página de antes, que la web dejó puestos, no son de esta', () => {
        document.head.innerHTML = ld(product({ url: '/products/tenis-rojos' }));
        const old = facts();
        expect(at('/nosotros', old)).toEqual({ type: 'other' });
        expect(at('/products/camisa', old)).toMatchObject({ type: 'product', objectId: 'camisa' });
        expect(at('/products/camisa', old).product?.price).toBeUndefined();
        // Volvió a la misma ficha: ahí sí son suyos.
        expect(at('/products/tenis-rojos', old).product?.price).toBe('129900.00');
    });
});

describe('la colección y la búsqueda', () => {
    it('la colección lleva su nombre', () => {
        document.body.innerHTML = '<h1>\n  Zapatos   de cuero </h1>';
        expect(at('/collections/zapatos')).toEqual({ type: 'category', objectId: 'zapatos', objectType: 'category', name: 'Zapatos de cuero' });
        expect(at('/tienda')).toEqual({ type: 'category' });
    });

    it('la búsqueda lleva lo que se buscó, con el nombre que cada web le pone', () => {
        for (const url of ['/search?q=tenis+rojos', '/buscar?query=tenis%20rojos', '/search?search=tenis+rojos', '/?s=tenis+rojos', '/busqueda?buscar=tenis+rojos']) {
            expect(at(url)).toEqual({ type: 'search', search: { query: 'tenis rojos' } });
        }
    });
});

describe('qué es otra página y qué no', () => {
    const key = (url: string): string => pageKey(new URL(url, 'https://mitienda.com'));
    it.each([
        ['/zapatos', '/zapatos#opiniones'],
        ['/zapatos', '/zapatos?color=rojo&orden=precio'],
        ['/zapatos', '/zapatos/'],
        ['/products/x', '/products/x?variant=2'],
        ['/', '/?utm_source=meta&fbclid=1'],
    ])('%s y %s son la misma', (a, b) => {
        expect(key(a)).toBe(key(b));
    });
    it.each([
        ['/zapatos', '/camisas'],
        ['/producto.php?id=88', '/producto.php?id=89'],
        ['/search?q=tenis', '/search?q=camisa'],
        ['/tienda#!/zapatos', '/tienda#!/camisas'],
    ])('%s y %s son dos', (a, b) => {
        expect(key(a)).not.toBe(key(b));
    });
});
