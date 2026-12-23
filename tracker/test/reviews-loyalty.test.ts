import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { ctx, fakeTracker, hubFetch, renderer, tick, type Call } from './whelpers';

const W = window as unknown as Record<string, unknown>;

function slot(kind: string): HTMLElement {
    const s = document.createElement('div');
    s.setAttribute('data-igr-slot', kind);
    document.body.append(s);
    return s;
}

/** El segundo toque de «Canjear», con la pregunta a la vista. */
async function yes(b?: HTMLButtonElement): Promise<void> {
    await tick(420);
    b?.click();
    await tick();
}

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    setUrl('https://tienda.co/producto/pintura/');
});

const page1 = {
    summary: { avg: 4.8, count: 23, distribution: { '5': 20, '4': 2, '3': 1, '2': 0, '1': 0 } },
    reviews: [{ id: 'rv_1', rating: 5, title: 'Excelente', body: 'Cubre muy bien', author: 'Ana R.', verified: true, media: [{ url: 'https://cdn.test/1.jpg', type: 'image', thumb: 'https://cdn.test/1t.jpg' }], created_at: '2026-11-01T10:00:00Z', reply: '¡Gracias, Ana!' }],
    next_page: 2,
};

afterEach(() => void vi.useRealTimers());

describe('reseñas', () => {
    it('lista con resumen, compra verificada, fotos diferidas, respuesta y «ver más»', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/reviews': (u) => [200, u.searchParams.get('page') === '1' ? page1 : { reviews: [{ id: 'rv_2', rating: 4, body: 'Bien', author: 'Luis P.' }], next_page: null }] });
        const x = await ctx();
        await import('../widgets/reviews');
        const s = slot('reviews');
        renderer('reviews')(s, null, x, { productId: '88', layout: 'list' });
        await tick();
        expect(Object.fromEntries(calls[0]?.url.searchParams ?? [])).toEqual({ product_id: '88', page: '1', per_page: '5', with_media: '0', sort: 'recent' });
        const root = s.shadowRoot as ShadowRoot;
        expect(root.querySelector('.big')?.textContent).toBe('4,8');
        expect(root.querySelector('.rv h3')?.textContent).toBe('Excelente');
        expect(root.querySelector('.vf')?.textContent).toContain('Compra verificada');
        expect(root.querySelector('.md img')?.getAttribute('loading')).toBe('lazy');
        expect(root.querySelector('.rp')?.textContent).toBe('Respuesta de la tienda: ¡Gracias, Ana!');
        (Array.from(root.querySelectorAll('button')).find((b) => b.textContent === 'Ver más reseñas') as HTMLButtonElement).click();
        await tick();
        expect(root.querySelectorAll('.rv')).toHaveLength(2);
        expect(Array.from(root.querySelectorAll('button')).some((b) => b.textContent === 'Ver más reseñas')).toBe(false);
        // La foto abre un diálogo que se cierra con Esc.
        (root.querySelector('.md button') as HTMLButtonElement).click();
        const dlg = root.querySelector('[role=dialog]') as HTMLElement;
        expect(dlg.getAttribute('aria-modal')).toBe('true');
        dlg.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(root.querySelector('[role=dialog]')).toBeNull();
    });

    it('reseñas que venden: resumen con IA, filtros «Con fotos» y por estrellas y «Escribir reseña»', async () => {
        fakeTracker(true);
        const sold = {
            ...page1,
            summary: { ...page1.summary, with_media: 4 },
            ai_summary: { text: 'Los clientes destacan que cubre bien.', positives: ['Cubre en una mano', 7, ''], negatives: ['Olor fuerte'], count: 23 },
            write_url: 'https://growth.test/r/escribir/pk_1?p=88',
        };
        const calls = hubFetch({ '/reviews': (u) => [200, u.searchParams.get('rating') === '4' ? { reviews: [], next_page: null } : sold] });
        const x = await ctx();
        await import('../widgets/reviews');
        const s = slot('reviews');
        renderer('reviews')(s, null, x, { productId: '88', layout: 'list' });
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        const ai = root.querySelector('.ai') as HTMLElement;
        expect(ai.querySelector('h3')?.textContent).toBe('Lo que dicen los clientes');
        expect(ai.textContent).toContain('Lo que más gusta: Cubre en una mano');
        expect(ai.textContent).toContain('A tener en cuenta: Olor fuerte');
        expect(ai.textContent).toContain('Resumen hecho con IA a partir de 23 reseñas');
        const write = root.querySelector('.wr a') as HTMLAnchorElement;
        expect(write.textContent).toBe('Escribir reseña');
        expect(write.getAttribute('href')).toBe('https://growth.test/r/escribir/pk_1?p=88');
        expect(write.getAttribute('target')).toBe('_blank');

        const btn = (label: string) => Array.from(root.querySelectorAll('button')).find((b) => (b.getAttribute('aria-label') ?? b.textContent) === label) as HTMLButtonElement;
        btn('Con fotos (4)').click();
        await tick();
        expect(calls.at(-1)?.url.searchParams.get('with_media')).toBe('1');
        expect(calls.at(-1)?.url.searchParams.get('page')).toBe('1');
        expect(btn('Con fotos (4)').getAttribute('aria-pressed')).toBe('true');
        expect(btn('Todas').getAttribute('aria-pressed')).toBe('false');

        btn('Ver solo las de 4 estrellas (2)').click();
        await tick();
        expect(calls.at(-1)?.url.searchParams.get('rating')).toBe('4');
        expect(root.querySelector('.rl')?.textContent).toBe('No hay reseñas con este filtro.');
        expect(Array.from(root.querySelectorAll('button')).some((b) => b.textContent === 'Ver más reseñas')).toBe(false);
        // Las estrellas sin reseñas no se pueden elegir.
        expect(btn('Ver solo las de 2 estrellas (0)')).toBeUndefined();

        btn('Todas').click();
        await tick();
        expect(calls.at(-1)?.url.searchParams.has('rating')).toBe(false);
        expect(calls.at(-1)?.url.searchParams.get('with_media')).toBe('0');
        expect(root.querySelectorAll('.rv')).toHaveLength(1);
    });

    it('sin reseñas invita a escribir la primera y nunca usa un enlace que no sea http(s)', async () => {
        fakeTracker(true);
        hubFetch({ '/reviews': (u) => [200, { summary: { count: 0 }, reviews: [], write_url: u.searchParams.get('product_id') === '88' ? 'https://growth.test/r/escribir/pk_1?p=88' : 'javascript:alert(1)' }] });
        const x = await ctx();
        await import('../widgets/reviews');
        const a = slot('reviews');
        const b = slot('reviews');
        renderer('reviews')(a, null, x, { productId: '88', layout: 'list' });
        renderer('reviews')(b, null, x, { productId: '91', layout: 'list' });
        await tick();
        expect(a.shadowRoot?.textContent).toContain('Este producto aún no tiene reseñas.');
        expect(a.shadowRoot?.querySelector('.wr a')?.getAttribute('href')).toBe('https://growth.test/r/escribir/pk_1?p=88');
        expect(b.shadowRoot?.querySelector('.wr')).toBeNull();
        expect(b.shadowRoot?.querySelector('.ai')).toBeNull();
    });

    it('las insignias de la página van en una sola petición', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/reviews/badges': () => [200, { '88': { avg: 4.8, count: 23 }, '91': { avg: 0, count: 0 } }] });
        const x = await ctx();
        await import('../widgets/reviews');
        const a = slot('reviews');
        const b = slot('reviews');
        renderer('reviews')(a, null, x, { productId: '88', layout: 'badge' });
        renderer('reviews')(b, null, x, { productId: '91', layout: 'badge' });
        await tick(10);
        expect(calls).toHaveLength(1);
        expect(calls[0]?.url.searchParams.get('product_ids')).toBe('88,91');
        expect(a.shadowRoot?.querySelector('[role=img]')?.getAttribute('aria-label')).toBe('4,8 de 5 estrellas, 23 reseñas');
        expect(b.hidden).toBe(true);
    });
});

const me = {
    points: { balance: 1532, pending: 282, currency_name: 'Puntos Pintor', expiring: { points: 120, at: '2026-12-31' } },
    tier: { name: 'Plata', next_name: 'Oro', progress_pct: 64, benefits: ['Envío gratis'] },
    wallet: { balance: '35000.00', currency: 'COP' },
    referral: { code: 'ANA7K2', link: 'https://tienda.co/?ref=ANA7K2', share_text: 'Te regalo 10% en Pinturas La 14', friend_reward: '10% en su primera compra', referrer_reward: '500 puntos' },
    rewards: [
        { id: 'rw_1', name: '$20.000 de descuento', points: 500, kind: 'coupon_fixed' },
        { id: 'rw_2', name: 'Kit de brochas', points: 5000, kind: 'product' },
    ],
};

describe('el visor de fotos y videos de una reseña (0.84.0, S33)', () => {
    it('Tab va del botón al video y vuelve, con Mayús también; Esc devuelve el cursor', async () => {
        fakeTracker(true);
        const video = { ...page1.reviews[0], media: [{ url: 'https://cdn.test/1.mp4', type: 'video', thumb: 'https://cdn.test/1t.jpg' }] };
        hubFetch({ '/reviews': () => [200, { ...page1, reviews: [video], next_page: null }] });
        const x = await ctx();
        await import('../widgets/reviews');
        const s = slot('reviews');
        renderer('reviews')(s, null, x, { productId: '88', layout: 'list' });
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        const opener = root.querySelector('.rl button') as HTMLButtonElement;
        opener.focus();
        opener.click();
        const box = root.querySelector('.lb') as HTMLElement;
        expect(root.activeElement?.getAttribute('aria-label')).toBe('Cerrar');
        // Entre el botón y los controles del video se mueve el navegador; los bordes devuelven el cursor al visor.
        const tab = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
        root.activeElement?.dispatchEvent(tab);
        expect(tab.defaultPrevented).toBe(false);
        const edges = box.querySelectorAll<HTMLElement>('span[tabindex="0"]');
        expect(edges).toHaveLength(2);
        edges[1]?.focus();
        expect(root.activeElement?.getAttribute('aria-label')).toBe('Cerrar');
        edges[0]?.focus();
        expect(root.activeElement?.tagName).toBe('VIDEO');
        root.activeElement?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(root.querySelector('.lb')).toBeNull();
        expect(root.activeElement).toBe(opener);
    });
});

describe('Mis recompensas', () => {
    it('una recompensa de 1 punto lleva el nombre en singular (0.59.0)', async () => {
        fakeTracker(true);
        W['igrUser'] = { ref: 'wc:77', token: 'eyJyZWYiOiJ3Yzo3NyJ9.' + 'a'.repeat(64) };
        hubFetch({ '/me': () => [200, { ...me, points: { ...me.points, currency_singular: 'Punto Pintor' }, rewards: [{ id: 'rw_9', name: 'Calcomanía', points: 1, kind: 'product' }, ...me.rewards] }] });
        const x = await ctx();
        await import('../widgets/loyalty');
        const s = slot('loyalty');
        renderer('loyalty')(s, null, x, {});
        await tick();
        const items = Array.from((s.shadowRoot as ShadowRoot).querySelectorAll('.rw li .sm:first-of-type')).map((n) => n.textContent);
        expect(items).toContain('1 Punto Pintor');
        expect(items).toContain('500 Puntos Pintor');
    });

    it('con un mínimo para canjear mayor que lo que cuesta, dice cuánto falta para ese mínimo (0.78.0)', async () => {
        fakeTracker(true);
        W['igrUser'] = { ref: 'wc:77', token: 'eyJyZWYiOiJ3Yzo3NyJ9.' + 'a'.repeat(64) };
        hubFetch({ '/me': () => [200, { ...me, points: { ...me.points, balance: 300 }, rewards: [{ id: 'rw_1', name: '$5.000 de descuento', points: 200, needed: 500, affordable: false, kind: 'coupon_fixed' }] }] });
        const x = await ctx();
        await import('../widgets/loyalty');
        const s = slot('loyalty');
        renderer('loyalty')(s, null, x, {});
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        expect((root.querySelector('.rw li button') as HTMLButtonElement).disabled).toBe(true);
        expect(root.textContent).toContain('Te faltan 200.');
        expect(root.textContent).toContain('200 Puntos Pintor');
    });

    it('a quien no tiene nivel le dice cuánto falta para el primero (0.81.0)', async () => {
        fakeTracker(true);
        W['igrUser'] = { ref: 'wc:77', token: 'eyJyZWYiOiJ3Yzo3NyJ9.' + 'a'.repeat(64) };
        hubFetch({ '/me': () => [200, { ...me, tier: { name: null, next_name: 'Bronce', progress_pct: 40, missing: 'Te faltan $60.000 en compras para llegar a Bronce.', benefits: [] } }] });
        const x = await ctx();
        await import('../widgets/loyalty');
        const s = slot('loyalty');
        renderer('loyalty')(s, null, x, {});
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        expect(Array.from(root.querySelectorAll('h3')).map((n) => n.textContent)).toContain('Tu primer nivel: Bronce');
        expect(root.querySelector('[role=progressbar]')?.getAttribute('aria-valuenow')).toBe('40');
        expect(root.textContent).toContain('Te faltan $60.000 en compras para llegar a Bronce.');
        expect(root.textContent).not.toContain('% del camino');
    });

    it('puntos, nivel, saldo, canje con cupón y enlace para compartir', async () => {
        fakeTracker(true);
        W['igrUser'] = { ref: 'wc:77', token: 'eyJyZWYiOiJ3Yzo3NyJ9.' + 'a'.repeat(64) };
        const calls = hubFetch({
            '/me': () => [200, me],
            '/me/redeem': () => [200, { coupon: { code: 'PUNTOS-9X2K', description: '$20.000', expires_at: '2027-01-31T00:00:00Z' }, balance: 1032 }],
            '/me/share': () => [202, {}],
        });
        const x = await ctx();
        await import('../widgets/loyalty');
        const s = slot('loyalty');
        renderer('loyalty')(s, null, x, {});
        await tick();
        expect(calls[0]?.url.searchParams.get('token')).toBe((W['igrUser'] as { token: string }).token);
        const root = s.shadowRoot as ShadowRoot;
        expect(root.querySelector('h2')?.textContent).toBe('Mis Puntos Pintor');
        expect(root.textContent).toContain('282 por confirmar');
        expect(root.querySelector('[role=progressbar]')?.getAttribute('aria-valuenow')).toBe('64');
        expect(root.textContent).toContain('35.000');
        const [first, second] = Array.from(root.querySelectorAll('.rw li button')) as HTMLButtonElement[];
        expect(first?.disabled).toBe(false);
        expect(second?.disabled).toBe(true);
        expect(root.textContent).toContain('Te faltan 3.468.');
        // Un toque pregunta; los puntos salen con el segundo (0.84.0).
        first?.click();
        await tick();
        expect(calls.some((c) => c.url.pathname.endsWith('/me/redeem'))).toBe(false);
        await yes(first);
        expect(calls.find((c) => c.url.pathname.endsWith('/me/redeem'))?.body).toEqual({ token: (W['igrUser'] as { token: string }).token, reward_id: 'rw_1' });
        expect(root.querySelector('.cp strong')?.textContent).toBe('PUNTOS-9X2K');
        expect(root.querySelector('.big')?.textContent).toBe('1.032');
        const share = root.querySelector('a.wa') as HTMLAnchorElement;
        expect(decodeURIComponent(share.href)).toContain('https://tienda.co/?ref=ANA7K2');
        share.addEventListener('click', (e) => e.preventDefault());
        share.click();
        await tick();
        expect(calls.find((c) => c.url.pathname.endsWith('/me/share'))?.body).toEqual({ token: (W['igrUser'] as { token: string }).token, channel: 'whatsapp' });
    });

    it('recompensa de saldo, errores del hub y texto para compartir que ya trae el enlace', async () => {
        fakeTracker(true);
        W['igrUser'] = { ref: 'wc:77', token: 'eyJyZWYiOiJ3Yzo3NyJ9.' + 'a'.repeat(64) };
        const link = 'https://tienda.co/?ref=ANA7K2';
        const data = {
            ...me,
            referral: { ...me.referral, share_text: 'Te regalo 10% en Pinturas La 14: ' + link },
            rewards: [
                { id: 'rw_1', name: '$20.000 de saldo', points: 500, kind: 'wallet' },
                { id: 'rw_3', name: 'Otro', points: 600, kind: 'coupon_fixed' },
            ],
        };
        hubFetch({
            '/me': () => [200, data],
            '/me/redeem': (_u, b) =>
                b?.['reward_id'] === 'rw_1' ? [200, { ok: true, balance: 1032, wallet: { balance: '55000.00', currency: 'COP' } }] : [422, { ok: false, error: { code: 'not_redeemed', message: 'Esta recompensa se agotó.' } }],
        });
        const x = await ctx();
        await import('../widgets/loyalty');
        const s = slot('loyalty');
        renderer('loyalty')(s, null, x, {});
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        const [first, second] = Array.from(root.querySelectorAll('.rw li button')) as HTMLButtonElement[];
        first?.click();
        await yes(first);
        expect(root.querySelector('.rw [role=status]')?.textContent).toContain('55.000');
        expect(root.querySelector('.big')?.textContent).toBe('1.032');
        second?.click();
        await yes(second);
        expect(root.textContent).toContain('Esta recompensa se agotó.');
        const href = decodeURIComponent((root.querySelector('a.wa') as HTMLAnchorElement).href);
        expect(href.split(link)).toHaveLength(2);
    });

    describe('canjear sin perder los puntos (0.84.0)', () => {
        const TOKEN = 'eyJyZWYiOiJ3Yzo3NyJ9.' + 'a'.repeat(64);
        const mine = { id: 'cpn_01JG2M7QABCDEFGHJKMNPQRSTV', code: 'PUNTOS-7K2Q', description: '$20.000 de descuento', expires_at: '2027-01-31', status: 'ready', reward_id: 'rw_1' };
        const open = async (data: unknown, extra: Record<string, unknown> = {}, more: Parameters<typeof hubFetch>[0] = {}): Promise<{ root: ShadowRoot; calls: Call[] }> => {
            fakeTracker(true);
            W['igrUser'] = { ref: 'wc:77', token: TOKEN };
            const calls = hubFetch({ '/me': () => [200, typeof data === 'function' ? (data as () => unknown)() : data], ...more });
            const x = await ctx([], extra);
            await import('../widgets/loyalty');
            const s = slot('loyalty');
            renderer('loyalty')(s, null, x, {});
            await tick();
            return { root: s.shadowRoot as ShadowRoot, calls };
        };
        const button = (root: ParentNode, t: string): HTMLButtonElement | undefined => Array.from(root.querySelectorAll('button')).find((b) => b.textContent === t);

        it('pregunta con los puntos que cuesta, deja arrepentirse y no toma un doble toque como un sí', async () => {
            const { root, calls } = await open(me, {}, { '/me/redeem': () => [200, { ok: true, coupon: { code: 'X-1' }, balance: 1032 }] });
            const li = root.querySelector('.rw li') as HTMLElement;
            const b = button(li, 'Canjear') as HTMLButtonElement;
            expect(b.getAttribute('aria-label')).toBe('Canjear: $20.000 de descuento');
            b.click();
            b.click();
            await tick();
            expect(li.querySelector('[aria-live=polite]')?.textContent).toBe('¿Canjear 500 Puntos Pintor?');
            expect(calls.some((c) => c.url.pathname.endsWith('/me/redeem'))).toBe(false);
            expect(b.textContent).toBe('Sí, canjear');
            button(li, 'No')?.click();
            expect(b.textContent).toBe('Canjear');
            expect(li.textContent).not.toContain('¿Canjear');
            expect(button(li, 'No')).toBeUndefined();
            await tick(420);
            // Volver a tocar vuelve a preguntar.
            b.click();
            await tick();
            expect(calls.some((c) => c.url.pathname.endsWith('/me/redeem'))).toBe(false);
        });

        it('«Tus cupones»: los que tiene sin usar, con «Copiar» y «Usar ahora»; esa recompensa no se canjea otra vez', async () => {
            const other = { id: 'cpn_2', code: 'BIENV-3', description: '10 % de descuento', expires_at: null, status: 'ready', reward_id: null };
            const { root, calls } = await open({ ...me, coupons: [mine, other] }, { platform: 'woocommerce' });
            const box = Array.from(root.querySelectorAll('section')).find((s) => s.querySelector('h3')?.textContent === 'Tus cupones') as HTMLElement;
            expect(Array.from(box.querySelectorAll('li')).map((l) => l.querySelector('strong')?.textContent)).toEqual(['PUNTOS-7K2Q', 'BIENV-3']);
            expect(box.textContent).toContain('$20.000 de descuento');
            expect(box.textContent).toContain('Vence el 31 de enero de 2027');
            expect(box.textContent).not.toContain('Vence el .');
            const li = root.querySelector('.rw li') as HTMLElement;
            expect(li.textContent).toContain('Ya tienes este cupón.');
            expect(li.querySelector('button')).toBeNull();
            // «Usar ahora» lo deja listo en el carrito, con las mismas reglas de los popups.
            button(box, 'Usar ahora')?.click();
            await tick();
            expect(document.cookie).toContain('igr_cpn=PUNTOS-7K2Q');
            expect(box.textContent).toContain('el descuento se aplica solo en tu carrito');
            expect(calls).toHaveLength(1);
        });

        it('fuera de WooCommerce el cupón se copia, y sin cupones no hay sección', async () => {
            const { root } = await open({ ...me, coupons: [mine] }, { platform: 'wordpress' });
            expect(button(root, 'Copiar')).toBeTruthy();
            expect(button(root, 'Usar ahora')).toBeUndefined();
            document.body.innerHTML = '';
            const none = await open({ ...me, coupons: [] });
            expect(none.root.textContent).not.toContain('Tus cupones');
        });

        it('si la tienda tarda, dice que lo está creando y aparece solo', async () => {
            const wait = { ...mine, code: null, status: 'pending' };
            let asked = 0;
            const { root, calls } = await open(
                () => (++asked < 3 ? { ...me, coupons: asked > 1 ? [wait] : [] } : { ...me, coupons: [mine] }),
                {},
                { '/me/redeem': () => [200, { ok: true, balance: 1032, again: false, pending: { coupon: mine.id }, message: 'Estamos creando tu cupón.' }] },
            );
            vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
            const b = button(root, 'Canjear') as HTMLButtonElement;
            b.click();
            await vi.advanceTimersByTimeAsync(450);
            b.click();
            await vi.advanceTimersByTimeAsync(10);
            expect(root.querySelector('.rw li')?.textContent).toContain('Estamos creando tu cupón.');
            expect(root.querySelector('.big')?.textContent).toBe('1.032');
            await vi.advanceTimersByTimeAsync(6500);
            expect(root.querySelector('.rw .cp strong')?.textContent).toBe('PUNTOS-7K2Q');
            await vi.advanceTimersByTimeAsync(30000);
            expect(calls.filter((c) => c.url.pathname.endsWith('/me'))).toHaveLength(3);
            vi.useRealTimers();
        });

        it('al volver con un cupón en camino lo dice en «Tus cupones»', async () => {
            const { root } = await open({ ...me, coupons: [{ ...mine, code: null, status: 'pending' }] });
            expect(root.textContent).toContain('Tus cupones');
            expect(root.textContent).toContain('Lo estamos creando. Vuelve en unos minutos.');
            expect(root.querySelector('.rw li')?.textContent).toContain('Ya tienes este cupón.');
        });
    });

    it('sin token o con el token vencido lo dice', async () => {
        fakeTracker(true);
        hubFetch({ '/me': () => [401, { error: 'token' }] });
        const x = await ctx();
        await import('../widgets/loyalty');
        const a = slot('loyalty');
        renderer('loyalty')(a, null, x, {});
        await tick();
        // Un plugin sin `igrConfig.account` y sin programa que mostrar: solo el aviso.
        expect(a.shadowRoot?.textContent).toContain('Inicia sesión');
        W['igrUser'] = { token: 'x.' + 'a'.repeat(64) };
        const b = slot('loyalty');
        renderer('loyalty')(b, null, x, {});
        await tick();
        expect(b.shadowRoot?.textContent).toContain('Tu sesión venció');
    });
});

describe('el programa visible en la tienda (0.30.0, W6)', () => {
    const TOKEN = 'eyJyZWYiOiJ3Yzo3NyJ9.' + 'b'.repeat(64);
    const account = { url: 'https://tienda.co/mi-cuenta/', rewards: 'https://tienda.co/mi-cuenta/recompensas/', register: true, ajax: 'https://tienda.co/wp-admin/admin-ajax.php' };
    const program = {
        active: true,
        explainer: {
            title: 'Programa Puntos Pintor',
            intro: 'Cada compra te da Puntos Pintor.',
            sections: [
                { key: 'earn', title: 'Cómo ganar Puntos Pintor', items: ['Gana 1 Puntos Pintor por cada $ 1.000 en tus compras.', 'Crea tu cuenta: 100 Puntos Pintor.'] },
                { key: 'redeem', title: 'Cómo usar tus Puntos Pintor', items: ['500 Puntos Pintor → $20.000 de descuento'] },
                { key: 'tiers', title: 'Niveles', items: [] },
            ],
        },
    };
    const links = (root: ShadowRoot): string[] => Array.from(root.querySelectorAll('a.bt')).map((a) => a.textContent + ' ' + (a as HTMLAnchorElement).getAttribute('href'));

    it('«Mis recompensas» completo: formas de ganar y movimientos en palabras', async () => {
        fakeTracker(true);
        W['igrUser'] = { ref: 'wc:77', token: TOKEN };
        hubFetch({
            '/me': () => [
                200,
                {
                    ...me,
                    ways_to_earn: ['Gana 1 Puntos Pintor por cada $ 1.000 en tus compras.', 'Deja una reseña: 50 Puntos Pintor.'],
                    history: [
                        { date: '2026-12-08', points: 282, label: 'Tu compra', state: 'pending' },
                        { date: '2026-12-01', points: -500, label: 'Canjeaste una recompensa', state: 'confirmed' },
                        { date: '2026-11-20', points: 90, label: 'Tu compra', state: 'reversed' },
                    ],
                },
            ],
        });
        const x = await ctx();
        await import('../widgets/loyalty');
        const s = slot('loyalty');
        renderer('loyalty')(s, null, x, {});
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        const heads = Array.from(root.querySelectorAll('h3')).map((e) => e.textContent);
        expect(heads).toContain('Cómo ganar más Puntos Pintor');
        expect(heads).toContain('Tus movimientos');
        expect(root.textContent).toContain('Deja una reseña: 50 Puntos Pintor.');
        const rows = Array.from(root.querySelectorAll('.hs li'));
        expect(rows).toHaveLength(3);
        expect(rows[0]?.textContent).toContain('Tu compra');
        expect(rows[0]?.textContent).toContain('8 de diciembre de 2026 · por confirmar');
        expect(rows[0]?.querySelector('strong')?.textContent).toBe('+282');
        expect(rows[1]?.querySelector('strong.ng')?.textContent).toBe('-500');
        expect(rows[2]?.querySelector('del')?.textContent).toBe('+90');
        expect(rows[2]?.textContent).toContain('anulados');
    });

    it('en una página en caché pide el token al plugin una sola vez y muestra lo de la persona', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/admin-ajax.php': () => [200, { token: TOKEN }], '/me': () => [200, me] });
        const x = await ctx([], { account });
        await import('../widgets/loyalty');
        const a = slot('loyalty');
        const b = slot('loyalty');
        renderer('loyalty')(a, null, x, {});
        renderer('loyalty')(b, null, x, {});
        await tick();
        const ajax = calls.filter((c) => c.url.pathname.endsWith('/admin-ajax.php'));
        expect(ajax).toHaveLength(1);
        expect(ajax[0]?.url.searchParams.get('action')).toBe('igr_token');
        expect(calls.find((c) => c.url.pathname.endsWith('/me'))?.url.searchParams.get('token')).toBe(TOKEN);
        expect(a.shadowRoot?.querySelector('h2')?.textContent).toBe('Mis Puntos Pintor');
        expect(b.shadowRoot?.querySelector('.big')?.textContent).toBe('1.532');
    });

    it('sin sesión muestra el programa con «Crear mi cuenta» e «Iniciar sesión»', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/admin-ajax.php': () => [200, { token: null }], '/program': () => [200, program] });
        const x = await ctx([], { account });
        await import('../widgets/loyalty');
        const s = slot('loyalty');
        renderer('loyalty')(s, null, x, {});
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        expect(calls.some((c) => c.url.pathname.endsWith('/me'))).toBe(false);
        expect(root.querySelector('h2')?.textContent).toBe('Programa Puntos Pintor');
        expect(links(root)).toEqual(['Crear mi cuenta https://tienda.co/mi-cuenta/', 'Iniciar sesión https://tienda.co/mi-cuenta/']);
        // Las secciones vacías no se pintan.
        expect(Array.from(root.querySelectorAll('h3')).map((e) => e.textContent)).toEqual(['Cómo ganar Puntos Pintor', 'Cómo usar tus Puntos Pintor']);

        // Sin registro abierto en la tienda, solo «Iniciar sesión».
        vi.resetModules();
        hubFetch({ '/admin-ajax.php': () => [500, {}], '/program': () => [200, program] });
        const y = await ctx([], { account: { ...account, register: false } });
        await import('../widgets/loyalty');
        const t = slot('loyalty');
        renderer('loyalty')(t, null, y, {});
        await tick();
        expect(links(t.shadowRoot as ShadowRoot)).toEqual(['Iniciar sesión https://tienda.co/mi-cuenta/']);
    });

    it('[igr_program]: la página del programa; con sesión lleva a «Mis recompensas» y sin programa se recoge', async () => {
        fakeTracker(true);
        W['igrUser'] = { ref: 'wc:77', token: TOKEN };
        const calls = hubFetch({ '/program': () => [200, program] });
        const x = await ctx([], { account });
        await import('../widgets/loyalty');
        const s = slot('program');
        renderer('program')(s, null, x, {});
        await tick();
        const root = s.shadowRoot as ShadowRoot;
        expect(calls.some((c) => c.url.pathname.endsWith('/me'))).toBe(false);
        expect(root.textContent).toContain('Cada compra te da Puntos Pintor.');
        expect(links(root)).toEqual(['Ver mis recompensas https://tienda.co/mi-cuenta/recompensas/']);

        hubFetch({ '/program': () => [200, { active: false }] });
        const off = slot('program');
        renderer('program')(off, null, x, {});
        await tick();
        expect(off.hidden).toBe(true);
    });

    it('el botón de recompensas abre un panel accesible que se llena al abrirlo y se cierra con Esc', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/admin-ajax.php': () => [200, { token: null }], '/program': () => [200, program] });
        const x = await ctx([], { account });
        await import('../widgets/loyalty');
        renderer('rewards')(null, null, x, { position: 'right', label: 'Mis recompensas', currency_name: 'Puntos Pintor' });
        renderer('rewards')(null, null, x, { position: 'right' });
        expect(document.querySelectorAll('[data-igr-w=rewards]')).toHaveLength(1);
        const root = (document.querySelector('[data-igr-w=rewards]') as HTMLElement).shadowRoot as ShadowRoot;
        const btn = root.querySelector('button.lb') as HTMLButtonElement;
        const panel = root.querySelector('[role=dialog]') as HTMLElement;
        expect(btn.className).toContain('R');
        expect(btn.textContent).toBe('Mis recompensas');
        expect(btn.getAttribute('aria-expanded')).toBe('false');
        expect(panel.hidden).toBe(true);
        // Nada se pide hasta que se abre.
        expect(calls).toHaveLength(0);

        btn.click();
        await tick();
        expect(panel.hidden).toBe(false);
        expect(btn.getAttribute('aria-expanded')).toBe('true');
        expect(root.getElementById(panel.getAttribute('aria-labelledby') ?? '')?.textContent).toBe('Mis recompensas');
        expect(root.activeElement?.getAttribute('aria-label')).toBe('Cerrar');
        expect(panel.querySelector('h2')?.textContent).toBe('Programa Puntos Pintor');
        expect(links(root)).toHaveLength(2);

        panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(panel.hidden).toBe(true);
        expect(root.activeElement).toBe(btn);
        // Abrirlo otra vez no vuelve a pedir nada.
        btn.click();
        await tick();
        expect(calls).toHaveLength(2);
    });

    it('el runtime pinta el botón solo si widgets.json lo trae, con Mi cuenta en el plugin y no donde ya está el programa', async () => {
        fakeTracker(true);
        W['igrPage'] = { type: 'home' };
        W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1', currency: 'COP', account };
        W['__igrWidgets'] = { widgets: [], rewards: { position: 'left', label: 'Mis recompensas' } };
        const rewards = vi.fn();
        W['__igrW'] = { r: { rewards } };
        const rt = await import('../widgets/runtime');
        await tick(10);
        expect(rt.CHUNKS['rewards']).toBe('loyalty');
        expect(rt.CHUNKS['program']).toBe('loyalty');
        expect(rewards).toHaveBeenCalledTimes(1);
        expect(rewards.mock.calls[0]?.[3]).toEqual({ position: 'left', label: 'Mis recompensas' });

        // Con «Mis recompensas» apagado en el plugin (sin `igrConfig.account`) no hay a dónde llevar: sin botón.
        reset();
        vi.resetModules();
        fakeTracker(true);
        W['igrPage'] = { type: 'home' };
        W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1', currency: 'COP' };
        W['__igrWidgets'] = { widgets: [], rewards: { position: 'left' } };
        const off = vi.fn();
        W['__igrW'] = { r: { rewards: off } };
        await import('../widgets/runtime');
        await tick(10);
        expect(off).not.toHaveBeenCalled();

        reset();
        vi.resetModules();
        fakeTracker(true);
        W['igrPage'] = { type: 'account' };
        W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1', currency: 'COP', account };
        W['__igrWidgets'] = { widgets: [], rewards: { position: 'left' } };
        const again = vi.fn();
        W['__igrW'] = { r: { rewards: again, loyalty: vi.fn() } };
        slot('loyalty');
        await import('../widgets/runtime');
        await tick(10);
        expect(again).not.toHaveBeenCalled();

        // Tampoco en la página del programa (`[igr_program]`): ya está todo ahí.
        reset();
        vi.resetModules();
        fakeTracker(true);
        W['igrPage'] = { type: 'page' };
        W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1', currency: 'COP', account };
        W['__igrWidgets'] = { widgets: [], rewards: { position: 'left' } };
        const onProgram = vi.fn();
        W['__igrW'] = { r: { rewards: onProgram, program: vi.fn() } };
        slot('program');
        await import('../widgets/runtime');
        await tick(10);
        expect(onProgram).not.toHaveBeenCalled();
    });
});

describe('saldo en el checkout', () => {
    it('muestra el botón solo con saldo y lo aplica por el plugin', async () => {
        W['igrUser'] = { token: 'x.' + 'a'.repeat(64) };
        W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json', currency: 'COP' };
        const triggered: string[] = [];
        W['jQuery'] = () => ({ trigger: (ev: string) => triggered.push(ev) });
        const calls = hubFetch({ '/me': () => [200, { wallet: { balance: '35000.00', currency: 'COP' } }], '/': () => [200, { ok: true, message: 'Aplicamos $35.000 de tu saldo.' }] });
        document.body.innerHTML = '<div class="igr-slot igr-wallet" data-igr-slot="wallet" data-ajax="https://tienda.co/?wc-ajax=igr_wallet_redeem" data-nonce="n123" hidden><div data-igr-wallet hidden><p data-igr-wallet-text></p><button type="button">Usar saldo</button><p data-igr-wallet-msg role="status"></p></div></div>';
        await import('../widgets/wallet');
        await tick();
        const s = document.querySelector('[data-igr-slot=wallet]') as HTMLElement;
        expect(s.hidden).toBe(false);
        expect((s.querySelector('[data-igr-wallet]') as HTMLElement).hidden).toBe(false);
        expect(s.querySelector('[data-igr-wallet-text]')?.textContent).toContain('35.000');
        (s.querySelector('button') as HTMLButtonElement).click();
        await tick();
        expect(calls[1]?.url.href).toBe('https://tienda.co/?wc-ajax=igr_wallet_redeem');
        expect(s.querySelector('[data-igr-wallet-msg]')?.textContent).toBe('Aplicamos $35.000 de tu saldo.');
        expect(triggered).toEqual(['update_checkout']);
    });
});
