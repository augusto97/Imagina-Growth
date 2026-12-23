/* Canje de puntos en el checkout (0.56.0, plugin 0.1.19): igr-wallet.js con `[data-igr-points]`. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { hubFetch, tick } from './whelpers';

const W = window as unknown as Record<string, unknown>;
const TOKEN = 'x.' + 'a'.repeat(64);
const PLUGIN = 'https://tienda.co/?wc-ajax=igr_points_apply';

const me = {
    wallet: { balance: '0.00', currency: 'COP' },
    points: { balance: 1250, pending: 0, currency_name: 'puntos' },
    rewards: [
        { id: 'rw_desc', name: 'Descuento', label: '$10.000 de descuento', points: 500, kind: 'coupon_fixed', affordable: true, min_order: '$50.000' },
        { id: 'rw_envio', name: 'Envío gratis', label: 'Envío gratis', points: 800, kind: 'free_shipping', affordable: true, min_order: null },
        { id: 'rw_saldo', name: '$20.000 de saldo', points: 500, kind: 'wallet', affordable: true },
        { id: 'rw_caro', name: '20 % de descuento', label: '20 % de descuento', points: 5000, kind: 'coupon_percent', affordable: false },
    ],
};

function slot(wallet = false): HTMLElement {
    const w = wallet
        ? ' data-ajax="https://tienda.co/?wc-ajax=igr_wallet_redeem" data-nonce="n123"'
        : '';
    const inner = wallet ? '<div data-igr-wallet hidden style="display:none"><span data-igr-wallet-text></span> <button type="button">Usar saldo</button><span data-igr-wallet-msg role="status"></span></div>' : '';
    document.body.innerHTML =
        '<div class="igr-slot igr-wallet" data-igr-slot="wallet"' + w + ' data-points-ajax="' + PLUGIN + '" data-points-nonce="p456" hidden style="display:none">' + inner + '<div data-igr-points hidden style="display:none"></div></div>';
    return document.querySelector('[data-igr-slot=wallet]') as HTMLElement;
}

function points(s: HTMLElement): HTMLElement {
    return s.querySelector('[data-igr-points]') as HTMLElement;
}

function buttons(s: HTMLElement): HTMLButtonElement[] {
    return Array.from(points(s).querySelectorAll('button'));
}

/** «Canjear» y, con la pregunta a la vista, «Sí, canjear» (0.84.0). */
async function redeem(b?: HTMLButtonElement): Promise<void> {
    b?.click();
    await tick(420);
    b?.click();
}

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    setUrl('https://tienda.co/finalizar-compra/');
    W['igrUser'] = { token: TOKEN };
    W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json', currency: 'COP' };
    delete W['jQuery'];
    delete W['wp'];
});

afterEach(() => void vi.useRealTimers());

describe('canje de puntos en el checkout', () => {
    it('formatea la compra mínima si llega como monto', async () => {
        const rewards = [{ id: 'rw_m', label: '10 % de descuento', points: 300, kind: 'coupon_percent', affordable: true, min_order: '50000.00' }];
        hubFetch({ '/me': () => [200, { ...me, rewards }] });
        const s = slot();
        await import('../widgets/wallet');
        await tick();
        expect(points(s).querySelector('li')?.textContent).toMatch(/^10 % de descuento · 300 puntos · compra mínima de \$\s?50\.000 Canjear$/);
    });

    it('muestra los puntos y solo las recompensas que alcanzan, sin las de saldo', async () => {
        hubFetch({ '/me': () => [200, me] });
        const s = slot();
        await import('../widgets/wallet');
        await tick();
        expect(s.hidden).toBe(false);
        expect(s.style.display).toBe('');
        expect(points(s).hidden).toBe(false);
        expect(points(s).querySelector('p')?.textContent).toBe('Tienes 1.250 puntos.');
        const items = Array.from(points(s).querySelectorAll('li')).map((li) => li.textContent);
        expect(items).toEqual(['$10.000 de descuento · 500 puntos · compra mínima de $50.000 Canjear', 'Envío gratis · 800 puntos Canjear']);
        expect(buttons(s).map((b) => b.getAttribute('aria-label'))).toEqual(['Canjear $10.000 de descuento', 'Canjear Envío gratis']);
        expect(points(s).querySelector('[role=status]')?.getAttribute('aria-live')).toBe('polite');
    });

    it('con 1 punto dice el nombre en singular (0.59.0)', async () => {
        const rewards = [{ id: 'rw_1', label: 'Envío gratis', points: 1, kind: 'free_shipping', affordable: true, min_order: null }];
        hubFetch({ '/me': () => [200, { ...me, points: { balance: 1, pending: 0, currency_name: 'Puntos Pintor', currency_singular: 'Punto Pintor' }, rewards }] });
        const s = slot();
        await import('../widgets/wallet');
        await tick();
        expect(points(s).querySelector('p')?.textContent).toBe('Tienes 1 Punto Pintor.');
        expect(points(s).querySelector('li')?.textContent).toBe('Envío gratis · 1 Punto Pintor Canjear');
        expect(points(s).textContent).not.toContain('1 Puntos');
    });

    it('canjea en el hub, aplica el cupón por el plugin, dice hasta cuándo queda y refresca el checkout', async () => {
        const triggered: string[] = [];
        W['jQuery'] = () => ({ trigger: (ev: string) => triggered.push(ev) });
        const invalidate = vi.fn();
        W['wp'] = { data: { dispatch: (store: string) => (store === 'wc/store/cart' ? { invalidateResolutionForStore: invalidate } : undefined) } };
        const calls = hubFetch({
            '/me/redeem': () => [200, { ok: true, balance: 750, coupon: { code: 'PUNTOS-7K2Q9X', description: 'Canje de puntos: Descuento', expires_at: '2026-12-22' } }],
            '/me': () => [200, me],
            '/': () => [200, { ok: true, message: 'Listo: aplicamos tu cupón.', code: 'PUNTOS-7K2Q9X' }],
        });
        const s = slot();
        await import('../widgets/wallet');
        await tick();
        await redeem(buttons(s)[0]);
        expect(buttons(s).every((b) => b.disabled)).toBe(true);
        await tick();
        expect(calls[0]?.url.href).toBe('https://hub.test/p/pk_x/me?token=' + encodeURIComponent(TOKEN));
        expect(calls[1]?.url.href).toBe('https://hub.test/p/pk_x/me/redeem');
        expect(calls[1]?.body).toEqual({ token: TOKEN, reward_id: 'rw_desc' });
        expect(calls[2]?.url.href).toBe(PLUGIN);
        expect(calls[2]?.body).toEqual({ security: 'p456', code: 'PUNTOS-7K2Q9X' });
        expect(points(s).querySelector('[role=status]')?.textContent).toBe('Listo: aplicamos tu cupón. Si no terminas la compra, el cupón queda en tu cuenta hasta el 22 de diciembre.');
        expect(points(s).querySelector('p')?.textContent).toBe('Tienes 750 puntos.');
        expect(points(s).querySelector('ul')).toBeNull();
        expect(triggered).toEqual(['update_checkout']);
        expect(invalidate).toHaveBeenCalledTimes(1);
    });

    it('errores con mensaje propio: sin puntos, ocupado y no se pudo crear; los botones vuelven', async () => {
        let answer: [number, unknown] = [422, { ok: false, error: { code: 'insufficient_points', message: 'No tienes puntos suficientes.' } }];
        const calls = hubFetch({ '/me/redeem': () => answer, '/me': () => [200, me] });
        const s = slot();
        await import('../widgets/wallet');
        await tick();
        const status = (): string | null | undefined => points(s).querySelector('[role=status]')?.textContent;

        await redeem(buttons(s)[1]);
        await tick();
        expect(status()).toBe('No tienes puntos suficientes para esta recompensa.');
        expect(buttons(s).some((b) => b.disabled)).toBe(false);

        answer = [429, { ok: false, error: { code: 'rate_limited' } }];
        await redeem(buttons(s)[1]);
        await tick();
        expect(status()).toBe('Estamos procesando otro canje. Inténtalo de nuevo en unos segundos.');

        answer = [422, { ok: false, error: { code: 'not_redeemed', message: 'Ya estamos procesando otro canje. Intenta de nuevo en un momento.' } }];
        await redeem(buttons(s)[1]);
        await tick();
        expect(status()).toBe('Ya estamos procesando otro canje. Intenta de nuevo en un momento.');

        answer = [502, {}];
        await redeem(buttons(s)[1]);
        await tick();
        expect(status()).toBe('No pudimos crear tu cupón ahora. Inténtalo de nuevo.');
        expect(buttons(s)).toHaveLength(2);
        // Nunca se llamó al plugin: no hubo cupón.
        expect(calls.some((c) => c.url.href === PLUGIN)).toBe(false);
    });

    it('si el plugin no lo aplica, da el código para escribirlo a mano', async () => {
        hubFetch({
            '/me/redeem': () => [200, { ok: true, balance: 450, coupon: { code: 'PUNTOS-AB12CD', expires_at: '2027-01-05' } }],
            '/me': () => [200, me],
            '/': () => [422, { ok: false, message: 'El monto mínimo para este cupón es $50.000.' }],
        });
        const s = slot();
        await import('../widgets/wallet');
        await tick();
        await redeem(buttons(s)[0]);
        await tick();
        expect(points(s).querySelector('[role=status]')?.textContent).toBe(
            'El monto mínimo para este cupón es $50.000. Tu cupón es PUNTOS-AB12CD: escríbelo en el campo de cupón. Si no terminas la compra, el cupón queda en tu cuenta hasta el 5 de enero.',
        );
        expect(points(s).querySelector('ul')).toBeNull();
    });

    describe('sin gastar los puntos de más (0.84.0)', () => {
        const mine = { id: 'cpn_1', code: 'PUNTOS-7K2Q', description: '$10.000 de descuento', expires_at: '2026-12-31', status: 'ready', reward_id: 'rw_desc' };

        it('un toque pregunta; el doble toque no canjea y «No» lo deja como estaba', async () => {
            const calls = hubFetch({ '/me/redeem': () => [200, { ok: true, balance: 750, coupon: { code: 'X-1' } }], '/me': () => [200, me], '/': () => [200, { ok: true }] });
            const s = slot();
            await import('../widgets/wallet');
            await tick();
            const status = (): string | null | undefined => points(s).querySelector('[role=status]')?.textContent;
            const b = buttons(s)[0] as HTMLButtonElement;
            b.click();
            b.click();
            await tick();
            expect(calls).toHaveLength(1);
            expect(status()).toBe('¿Canjear 500 puntos por $10.000 de descuento?');
            expect(b.textContent).toBe('Sí, canjear');
            buttons(s).find((x) => x.textContent === 'No')?.click();
            expect(b.textContent).toBe('Canjear');
            expect(status()).toBe('');
            expect(buttons(s).map((x) => x.textContent)).toEqual(['Canjear', 'Canjear']);
        });

        it('los cupones que ya tiene se usan ahí mismo, aunque no le queden puntos, y esa recompensa no se ofrece', async () => {
            const triggered: string[] = [];
            W['jQuery'] = () => ({ trigger: (ev: string) => triggered.push(ev) });
            const later = { ...mine, id: 'cpn_2', code: null, description: 'Envío gratis', status: 'pending', reward_id: 'rw_envio' };
            const calls = hubFetch({ '/me': () => [200, { ...me, points: { ...me.points, balance: 0 }, rewards: [], coupons: [mine, later] }], '/': () => [200, { ok: true, message: 'Listo: aplicamos tu cupón.' }] });
            const s = slot();
            await import('../widgets/wallet');
            await tick();
            expect(points(s).hidden).toBe(false);
            expect(points(s).textContent).toContain('Tus cupones');
            expect(points(s).querySelector('li')?.textContent).toBe('$10.000 de descuento · vence el 31 de diciembre Usar');
            expect(points(s).querySelectorAll('li')).toHaveLength(1);
            expect(buttons(s)[0]?.getAttribute('aria-label')).toBe('Usar $10.000 de descuento');
            buttons(s)[0]?.click();
            await tick();
            expect(calls[1]?.url.href).toBe(PLUGIN);
            expect(calls[1]?.body).toEqual({ security: 'p456', code: 'PUNTOS-7K2Q' });
            expect(points(s).querySelector('[role=status]')?.textContent).toBe('Listo: aplicamos tu cupón.');
            expect(triggered).toEqual(['update_checkout']);

            vi.resetModules();
            hubFetch({ '/me': () => [200, { ...me, coupons: [mine] }] });
            const both = slot();
            await import('../widgets/wallet');
            await tick();
            expect(Array.from(points(both).querySelectorAll('li')).map((l) => l.textContent)).toEqual(['$10.000 de descuento · vence el 31 de diciembre Usar', 'Envío gratis · 800 puntos Canjear']);
        });

        it('si la tienda tarda en crear el cupón, lo espera y lo aplica solo', async () => {
            let asked = 0;
            const calls = hubFetch({
                '/me/redeem': () => [200, { ok: true, balance: 750, pending: { coupon: 'cpn_1' }, message: 'Estamos creando tu cupón.' }],
                '/me': () => [200, ++asked < 3 ? { ...me, coupons: asked > 1 ? [{ ...mine, code: null, status: 'pending' }] : [] } : { ...me, coupons: [mine] }],
                '/': () => [200, { ok: true, message: 'Listo: aplicamos tu cupón.' }],
            });
            const s = slot();
            await import('../widgets/wallet');
            await tick();
            vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
            const b = buttons(s)[0] as HTMLButtonElement;
            b.click();
            await vi.advanceTimersByTimeAsync(450);
            b.click();
            await vi.advanceTimersByTimeAsync(10);
            const status = (): string | null | undefined => points(s).querySelector('[role=status]')?.textContent;
            expect(status()).toBe('Estamos creando tu cupón.');
            await vi.advanceTimersByTimeAsync(7000);
            vi.useRealTimers();
            expect(calls.at(-1)?.body).toEqual({ security: 'p456', code: 'PUNTOS-7K2Q' });
            expect(status()).toBe('Listo: aplicamos tu cupón. Si no terminas la compra, el cupón queda en tu cuenta hasta el 31 de diciembre.');
        });
    });

    it('sin recompensas que alcancen, sin sesión o sin el canje en el slot no muestra nada', async () => {
        const calls = hubFetch({ '/me': () => [200, { ...me, rewards: me.rewards.map((r) => ({ ...r, affordable: r.kind === 'wallet' })) }] });
        const s = slot();
        await import('../widgets/wallet');
        await tick();
        expect(s.hidden).toBe(true);
        expect(points(s).hidden).toBe(true);
        expect(calls).toHaveLength(1);

        // Sin token no pide nada.
        vi.resetModules();
        delete W['igrUser'];
        const none = hubFetch({ '/me': () => [200, me] });
        slot();
        await import('../widgets/wallet');
        await tick();
        expect(none).toHaveLength(0);

        // Un slot sin saldo ni puntos (plugin sin esas partes) no pide /me.
        vi.resetModules();
        W['igrUser'] = { token: TOKEN };
        const empty = hubFetch({ '/me': () => [200, me] });
        document.body.innerHTML = '<div data-igr-slot="wallet" hidden></div>';
        await import('../widgets/wallet');
        await tick();
        expect(empty).toHaveLength(0);
    });

    it('saldo y puntos en el mismo slot con una sola consulta a /me', async () => {
        const calls = hubFetch({ '/me': () => [200, { ...me, wallet: { balance: '35000.00', currency: 'COP' } }] });
        const s = slot(true);
        await import('../widgets/wallet');
        await tick();
        expect(calls).toHaveLength(1);
        expect((s.querySelector('[data-igr-wallet]') as HTMLElement).hidden).toBe(false);
        expect(s.querySelector('[data-igr-wallet-text]')?.textContent).toContain('35.000');
        expect(points(s).hidden).toBe(false);
        expect(buttons(s)).toHaveLength(2);
    });

    it('fechas en palabras', async () => {
        const { day } = await import('../widgets/wallet');
        expect(day('2026-12-22')).toBe('22 de diciembre');
        expect(day('2027-01-05T00:00:00Z')).toBe('5 de enero');
        expect(day('')).toBe('');
        expect(day(undefined)).toBe('');
    });
});
