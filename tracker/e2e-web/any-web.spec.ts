import { expect, test, type Locator, type Page } from '@playwright/test';
import { BANNER, CHAT, type Event, FORM, html, hub, LINE, pages, PORT, product, reset, start, stop } from './webs';

/*
 * Lo que tiene que pasar en una web de verdad con el código de una línea, en otro dominio y sin nuestro plugin (0.95.0, docs/diseno/en-cualquier-web.md §2,
 * §3 y §5). El script es el compilado y el navegador, real: aquí se ve lo que las pruebas con la página simulada no alcanzan.
 */
const SHOP = `http://tienda.test:${PORT}`;
const errors: string[] = [];

test.beforeAll(start);
test.afterAll(stop);
test.beforeEach(({ page }) => {
    reset();
    errors.length = 0;
    page.on('pageerror', (e) => errors.push(e.message));
});
test.afterEach(() => expect(errors).toEqual([]));

const chat = (page: Page): Locator => page.locator('[data-igr-w="chat"]');
const bubble = (page: Page): Locator => page.getByRole('button', { name: 'Chatea con nosotros' });
const box = (page: Page): Locator => page.getByRole('textbox', { name: 'Escribe tu mensaje' });
const events = (name = 'page.viewed'): Event[] => hub.events.filter((e) => e.event === name);
const seen = (): string[] => events().map((e) => `${e.context.page.path} ${e.context.page.title}`);
const kept = (page: Page): Promise<string[]> =>
    page.evaluate(() => [...document.cookie.split('; ').map((c) => c.split('=')[0] as string), ...Object.keys(localStorage), ...Object.keys(sessionStorage)].filter(Boolean).sort());
/** Lo que se va a contar ya salió: el script lo junta y lo manda cada pocos segundos, o al irse. */
const flush = async (page: Page): Promise<void> => {
    await page.evaluate(() => (window as unknown as { igr: { push: (c: unknown[]) => void } }).igr.push(['flush']));
    await page.waitForTimeout(300);
};
const until = (what: () => unknown): Promise<void> => expect.poll(what, { timeout: 12_000 }).toBeTruthy();

/** Una web que cambia de página sin recargar. `wait`: lo que tarda en pintar la nueva; `early`: su router guardó `pushState` antes de que llegáramos. */
function single(wait = 300, extra = '', early = false): void {
    const parts: Record<string, [string, string, string]> = {
        '/': ['Mi tienda', '<h1>Bienvenida</h1>', ''],
        '/products/camiseta-azul': ['Camiseta azul', '<h1>Camiseta azul</h1>', product('/products/camiseta-azul', 'Camiseta azul', '45000')],
        '/products/gorra-roja': ['Gorra roja', '<h1>Gorra roja</h1>', product('/products/gorra-roja', 'Gorra roja', '30000')],
        '/checkout': ['Pagar', '<h1>Pagar</h1>', ''],
        '/contacto': ['Contacto', `<h1>Contacto</h1><div data-igr-slot="form" data-igr-ctx='{"widgetId":"wg_form"}'></div>`, ''],
    };
    const router = `<script>
        const PARTS = ${JSON.stringify(parts).replace(/<\//g, '<\\/')};
        const push = ${early ? 'history.pushState.bind(history)' : '(...a) => history.pushState(...a)'};
        const paint = () => setTimeout(() => {
            const [title, main, data] = PARTS[location.pathname] || ['Página', '<h1>Página</h1>', ''];
            document.title = title;
            document.querySelector('main').innerHTML = main;
            document.getElementById('data').innerHTML = data;
        }, ${wait});
        window.visit = (path) => { push({ router: 1 }, '', path); paint(); };
        addEventListener('click', (e) => { const a = e.target.closest && e.target.closest('a'); if (a) { e.preventDefault(); visit(a.getAttribute('href')); } });
        addEventListener('popstate', paint);
    </script>`;
    for (const [path, [title, main, data]] of Object.entries(parts)) pages.set('tienda.test' + path, html(title, main, `${extra}${router}${LINE}<div id="data" hidden>${data}</div>`));
}
const visit = (page: Page, path: string): Promise<void> => page.evaluate((p) => (window as unknown as { visit: (p: string) => void }).visit(p), path);

test('sale el chat, y el agente sabe qué producto mira la persona', async ({ page }) => {
    await page.goto(SHOP + '/products/camiseta-azul?utm_source=instagram&correo=ana@correo.co&token=secreto');
    await bubble(page).click();
    await box(page).fill('¿Hay en talla M?');
    await box(page).press('Enter');
    await until(() => hub.messages[0]);
    expect(hub.messages[0]).toMatchObject({ text: '¿Hay en talla M?', page: { title: 'Camiseta azul | Mi tienda', type: 'product' } });
    await flush(page);
    expect(events('product.viewed')[0]?.properties).toMatchObject({ name: 'Camiseta azul', price: '45000', currency: 'COP', in_stock: true });
    expect(events()[0]).toMatchObject({ source: { platform: 'web', type: 'browser' }, context: { page_type: 'product', consent: { analytics: true, marketing: false } } });
    // De la dirección sale solo lo que se entiende.
    const sent = JSON.stringify([hub.events, hub.messages, hub.seen]);
    expect(sent).toContain('utm_source=instagram');
    expect(sent).not.toMatch(/correo\.co|secreto/);
});

test('lo que se escribe en los formularios de la web no se lee', async ({ page }) => {
    pages.set('tienda.test/', html('Mi tienda', '<form onsubmit="return false"><input name="email" aria-label="Correo"><input type="password" aria-label="Clave"><button>Entrar</button></form>'));
    await page.goto(SHOP);
    await expect(chat(page)).toBeAttached();
    await page.getByLabel('Correo').fill('ana@correo.co');
    await page.getByLabel('Clave').fill('muysecreta');
    await page.getByRole('button', { name: 'Entrar' }).click();
    await flush(page);
    expect(JSON.stringify([hub.events, hub.asked])).not.toMatch(/correo\.co|muysecreta/);
});

for (const modern of [true, false]) {
    test.describe(modern ? 'una web que no recarga' : 'una web que no recarga, en un navegador de antes', () => {
        test.beforeEach(async ({ page }) => {
            if (!modern) await page.addInitScript(() => Object.defineProperty(window, 'navigation', { value: undefined }));
        });

        test('el chat sigue abierto con lo escrito y pasa al producto nuevo; atrás y adelante también cuentan', async ({ page }) => {
            single(400);
            await page.goto(SHOP + '/products/camiseta-azul');
            await bubble(page).click();
            await box(page).fill('¿Y cuánto');
            await page.getByRole('link', { name: 'Gorra roja' }).click();
            await expect(page.locator('h1')).toHaveText('Gorra roja');
            await expect(box(page)).toHaveValue('¿Y cuánto');
            await expect.poll(async () => (await flush(page), seen())).toEqual(['/products/camiseta-azul Camiseta azul', '/products/gorra-roja Gorra roja']);
            await box(page).fill('¿Y cuánto cuesta?');
            await box(page).press('Enter');
            await until(() => hub.messages[0]);
            expect(hub.messages[0]?.page).toMatchObject({ title: 'Gorra roja', type: 'product' });
            expect(events('product.viewed').map((e) => e.properties['name'])).toEqual(['Camiseta azul', 'Gorra roja']);

            await page.goBack();
            await expect.poll(async () => (await flush(page), seen().at(-1))).toBe('/products/camiseta-azul Camiseta azul');
            await page.goForward();
            await expect.poll(async () => (await flush(page), seen().length)).toBe(4);
            expect(seen().at(-1)).toBe('/products/gorra-roja Gorra roja');
            // Quien atiende ve la página en la que sigue.
            await expect.poll(() => hub.seen.at(-1)).toContain('/products/gorra-roja');
            await expect(chat(page)).toHaveCount(1);
        });

        test('en el pago se esconde y vuelve al salir', async ({ page }) => {
            single();
            await page.goto(SHOP);
            await bubble(page).click();
            await expect(box(page)).toBeVisible();
            await visit(page, '/checkout');
            await expect(box(page)).toBeHidden();
            await expect(bubble(page)).toBeHidden();
            await expect.poll(async () => (await flush(page), events().at(-1)?.context.page_type)).toBe('checkout');
            await page.goBack();
            await expect(box(page)).toBeVisible();
        });

        test('no estorba a una web que cambia pushState por su cuenta', async ({ page }) => {
            single(200, '', true);
            await page.goto(SHOP);
            await expect(chat(page)).toBeAttached();
            await page.evaluate(() => {
                const own = history.pushState;
                history.pushState = function (this: History, ...a: Parameters<History['pushState']>) {
                    document.documentElement.dataset['pushes'] = String(Number(document.documentElement.dataset['pushes'] ?? 0) + 1);
                    return own.apply(this, a);
                };
                history.pushState({}, '', '/products/camiseta-azul');
            });
            expect(await page.locator('html').getAttribute('data-pushes')).toBe('1');
            await page.getByRole('link', { name: 'Gorra roja' }).click(); // su router guardó la función de antes: no pasa por la nuestra
            await expect.poll(async () => (await flush(page), seen().at(-1))).toBe('/products/gorra-roja Gorra roja');
            expect(new Set(seen()).size).toBe(seen().length);
        });
    });
}

for (const [where, path, main = '<h1>Pagar</h1>'] of [
    ['Shopify', '/checkouts/cn/Z2NwLXVzLWVhc3Q/es-co'],
    ['Tiendanube', '/checkout/v3/start/88/abc'],
    ['Wix, Webflow o Squarespace', '/checkout'],
    ['un WordPress con el código', '/finalizar-compra/'],
    ['una a la medida, por el campo de la tarjeta', '/pedido/88', '<h1>Tu pedido</h1><input autocomplete="cc-number" aria-label="Tarjeta">'],
] as [string, string, string?][]) {
    test(`en el pago de ${where} no aparece nada nuestro`, async ({ page }) => {
        hub.config = { consentMode: 'strict', banner: BANNER };
        pages.set('tienda.test' + path, html('Pagar', main));
        await page.goto(SHOP + path);
        await expect.poll(() => hub.asked).toContain('/p/js/abcabcabcabc/igr-web.js');
        await page.waitForTimeout(1500);
        await expect(page.locator('[data-igr-w],[data-igr-banner]')).toHaveCount(0);
        expect(hub.asked.filter((a) => /widgets|banner/.test(a))).toEqual([]);
    });
}

test('pegado dos veces funciona una sola vez', async ({ page }) => {
    pages.set('tienda.test/', html('Mi tienda', `<h1>Bienvenida</h1>${LINE}`, LINE + LINE));
    await page.goto(SHOP);
    await expect(chat(page)).toBeAttached();
    await flush(page);
    await expect(chat(page)).toHaveCount(1);
    expect(events()).toHaveLength(1);
    expect(hub.asked.filter((a) => a.endsWith('igr-web.js'))).toHaveLength(1);
});

test('si en la página está el plugin, manda el plugin', async ({ page }) => {
    pages.set('tienda.test/', html('Mi tienda', '<h1>Bienvenida</h1><script>window.igrConfig = { siteKey: "pk_plugin", platform: "woocommerce" };</script>'));
    await page.goto(SHOP);
    await page.waitForTimeout(800);
    expect(hub.asked).toEqual(['/p/pk_prueba/web.js']);
});

test('un dato mal escrito en la página no rompe nada', async ({ page }) => {
    pages.set('tienda.test/products/camiseta-azul', html('Camiseta azul', '<h1>Camiseta azul</h1>', `${LINE}<script type="application/ld+json">{ "@type": "Product", "name": "Camiseta" "offers": </script>`));
    await page.goto(SHOP + '/products/camiseta-azul');
    await expect(chat(page)).toBeAttached();
    // Es un producto por su dirección; se le da tiempo a la web de pintarlo y, si no llega, cuenta con lo que se sabe.
    await expect.poll(async () => (await flush(page), events()[0]?.context.page_type)).toBe('product');
    expect(JSON.stringify(hub.events)).not.toContain('"price"');
});

test('el permiso de Shopify que llega tarde: antes no se guarda nada, después sale todo, y si la persona dice que no, se borra', async ({ page }) => {
    hub.config = { web: 'shopify', consentMode: 'auto' };
    const shop = `<script>window.Shopify = { loadFeatures: (list, done) => setTimeout(() => {
        Shopify.customerPrivacy = { analyticsProcessingAllowed: () => true, marketingAllowed: () => false, currentVisitorConsent: () => ({ analytics: '' }) };
        done();
    }, 2500) };</script>`;
    pages.set('tienda.test/', html('Mi tienda', '<h1>Bienvenida</h1>', shop + LINE));
    await page.goto(SHOP);
    await expect(chat(page)).toBeAttached();
    await flush(page);
    expect(await kept(page)).toEqual([]);
    expect(hub.events).toEqual([]);

    await expect.poll(async () => (await flush(page), events().length)).toBe(1);
    // Lo dejó pasar la tienda, no la persona.
    expect(events()[0]?.context.consent).toEqual({ analytics: true, marketing: false, source: 'none' });
    expect(events()[0]?.identity.anonymous_id).toBeTruthy();
    expect(await kept(page)).toContain('_igr_aid');

    await page.evaluate(() => document.dispatchEvent(new CustomEvent('visitorConsentCollected', { detail: { analyticsAllowed: false, marketingAllowed: false } })));
    await expect.poll(() => kept(page)).toEqual([]);
});

test('en estricto, sin aceptar no queda nada en el navegador; al aceptar, sí', async ({ page }) => {
    hub.config = { consentMode: 'strict', banner: BANNER };
    await page.goto(SHOP);
    await expect(page.getByText('Usamos cookies')).toBeVisible();
    await bubble(page).click();
    await expect(box(page)).toBeVisible(); // el chat no necesita permiso: lo abre la persona
    await flush(page);
    expect(await kept(page)).toEqual([]);
    await page.getByRole('button', { name: 'Cerrar' }).click();

    await page.getByRole('button', { name: 'Aceptar' }).click();
    await expect(page.getByText('Usamos cookies')).toBeHidden();
    await expect.poll(() => kept(page)).toEqual(expect.arrayContaining(['_igr_aid', '_igr_consent']));
    await flush(page);
    expect(events()[0]?.context.consent).toEqual({ analytics: true, marketing: true, source: 'igr-banner' });
    await page.reload();
    await expect(chat(page)).toBeAttached();
    await expect(page.getByText('Usamos cookies')).toBeHidden();
});

test('«Solo las necesarias» cuenta la visita sin nada que la identifique', async ({ page }) => {
    hub.config = { consentMode: 'strict', banner: BANNER };
    await page.goto(SHOP);
    await page.getByRole('button', { name: 'Solo las necesarias' }).click();
    await expect.poll(async () => (await flush(page), events().length)).toBe(1);
    expect(events()[0]?.identity.anonymous_id ?? null).toBeNull();
    expect(await kept(page)).toEqual(['_igr_consent']);
});

for (const state of ['down', 'slow'] as const) {
    test(`con nuestro servidor ${state === 'down' ? 'caído' : 'sin responder'}, la web sigue igual`, async ({ page }) => {
        hub.state = state;
        const t0 = Date.now();
        await page.goto(SHOP, { waitUntil: 'domcontentloaded' });
        expect(Date.now() - t0).toBeLessThan(2000);
        await expect(page.getByRole('heading', { name: 'Bienvenida' })).toBeVisible();
        await page.getByRole('link', { name: 'Gorra roja' }).click();
        await expect(page.getByRole('heading', { name: 'Gorra roja' })).toBeVisible();
        expect(await kept(page)).toEqual([]);
    });
}

test('se cae a mitad de una visita: el chat no se cierra y lo escrito no se pierde', async ({ page }) => {
    await page.goto(SHOP);
    await bubble(page).click();
    hub.state = 'down';
    await box(page).fill('¿Hacen envíos?');
    await box(page).press('Enter');
    await expect(page.getByRole('button', { name: /reintentar/i })).toBeVisible();
    hub.state = 'ok';
    await page.getByRole('button', { name: /reintentar/i }).click();
    await until(() => hub.messages[0]);
    expect(hub.messages[0]?.text).toBe('¿Hacen envíos?');
});

test('con la dirección en mayúsculas o con www funciona; en una que no es suya, no', async ({ page }) => {
    for (const at of [`http://TIENDA.test:${PORT}/`, `http://www.tienda.test:${PORT}/`]) {
        await page.goto(at);
        await expect(chat(page)).toBeAttached();
    }
    pages.set('copia.test/', html('Copia', '<h1>Copia</h1>'));
    await flush(page);
    Object.assign(hub, { asked: [], events: [] });
    await page.goto(`http://copia.test:${PORT}/`);
    await page.waitForTimeout(800);
    expect(hub.asked.filter((a) => a !== '/v1/b')).toEqual(['/p/pk_prueba/web.js']);
    await expect(chat(page)).toHaveCount(0);
});

test('un formulario dentro de la página, aunque la web lo pinte tarde', async ({ page }) => {
    hub.widgets = [CHAT, FORM];
    single(1200);
    await page.goto(SHOP);
    await visit(page, '/contacto');
    await expect(page.locator('main').getByRole('textbox', { name: 'Correo' })).toBeVisible();
    await expect(page.locator('main').getByText('Te respondemos hoy.')).toBeVisible();
});

test.describe('en el celular', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('el chat ocupa la pantalla y la página no se mueve de lado', async ({ page }) => {
        single();
        await page.goto(SHOP + '/products/camiseta-azul');
        await bubble(page).tap();
        await expect(box(page)).toBeVisible();
        if (process.env['IGR_E2E_SHOTS']) await page.screenshot({ path: process.env['IGR_E2E_SHOTS'] + '/celular.png' });
        await page.getByRole('button', { name: 'Cerrar' }).tap();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(0);
        await visit(page, '/products/gorra-roja');
        await expect(bubble(page)).toBeVisible();
    });
});
