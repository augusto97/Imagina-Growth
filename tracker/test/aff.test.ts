/* Código de un solo uso por clic para afiliados (igr-aff.js, 0.56.0, plugin 0.1.19). */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { hubFetch, tick } from './whelpers';

const W = window as unknown as Record<string, unknown>;
const AID = 'c3b0f4a2-1111-4b2b-9d3e-aaaaaaaaaaaa';
const OK = { code: 'ANA-7K2Q9X', label: '10 % de descuento', name: 'Ana', expires_at: '2099-01-01T00:00:00Z' };

/** Tracker simulado: consentimiento y los suscriptores de `igr.on`. */
function tracker(analytics: boolean): { subs: Array<() => void>; set: (v: boolean) => void } {
    const state = { analytics };
    const subs: Array<() => void> = [];
    W['igr'] = { consent: () => ({ analytics: state.analytics, marketing: false }), on: (fn: () => void) => subs.push(fn) };
    return { subs, set: (v) => (state.analytics = v) };
}

function cookie(name: string): string | null {
    const m = document.cookie.match('(?:^|; )' + name + '=([^;]*)');
    return m ? decodeURIComponent(m[1] ?? '') : null;
}

const toast = (): HTMLElement | null => document.querySelector('.igr-aff');

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json' };
    document.cookie = '_igr_aid=' + AID + '; path=/';
});

describe('código único de afiliado', () => {
    it('sin ?ref= no hace nada', async () => {
        setUrl('https://tienda.co/producto/pintura/');
        tracker(true);
        const calls = hubFetch({ '/affiliate/code': () => [200, OK] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(0);
        expect(toast()).toBeNull();
    });

    it('con ?ref= pide el código, deja igr_cpn y avisa de forma accesible; en la sesión no lo vuelve a pedir', async () => {
        setUrl('https://tienda.co/?ref=ANA10&utm_source=instagram');
        tracker(true);
        const calls = hubFetch({ '/affiliate/code': () => [200, OK] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(1);
        expect(calls[0]?.url.href).toBe('https://hub.test/p/pk_x/affiliate/code');
        expect(calls[0]?.body).toEqual({ ref: 'ANA10', aid: AID });
        const init = (vi.mocked(fetch).mock.calls[0]?.[1] ?? {}) as RequestInit;
        expect(init.method).toBe('POST');
        expect(init.credentials).toBe('omit');
        expect((init.headers as Record<string, string>)['Content-Type']).toBe('text/plain;charset=UTF-8');
        expect(cookie('igr_cpn')).toBe('ANA-7K2Q9X');
        expect(sessionStorage.getItem('igr_aff')).toBe('ANA10');

        const box = toast() as HTMLElement;
        expect(box.getAttribute('role')).toBe('status');
        expect(box.getAttribute('aria-live')).toBe('polite');
        await tick(80);
        expect(box.querySelector('span')?.textContent).toBe('Tu descuento de Ana (10 % de descuento) ya está guardado: se aplica en el carrito');
        const close = box.querySelector('button') as HTMLButtonElement;
        expect(close.getAttribute('aria-label')).toBe('Cerrar');
        close.click();
        expect(toast()).toBeNull();

        // Otra página de la misma sesión con el mismo ref: nada.
        vi.resetModules();
        const again = hubFetch({ '/affiliate/code': () => [200, OK] });
        await import('../widgets/aff');
        await tick();
        expect(again).toHaveLength(0);
    });

    it('sin consentimiento de analítica no pide nada; si llega después, lo pide con el siguiente evento del tracker', async () => {
        setUrl('https://tienda.co/?ref=ANA10');
        const t = tracker(false);
        const calls = hubFetch({ '/affiliate/code': () => [200, OK] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(0);
        expect(cookie('igr_cpn')).toBeNull();
        expect(t.subs).toHaveLength(1);

        t.set(true);
        t.subs.forEach((fn) => fn());
        t.subs.forEach((fn) => fn());
        await tick();
        expect(calls).toHaveLength(1);
        expect(cookie('igr_cpn')).toBe('ANA-7K2Q9X');
    });

    it('sin el id anónimo (sin cookie) tampoco pide nada', async () => {
        setUrl('https://tienda.co/?ref=ANA10');
        document.cookie = '_igr_aid=; Max-Age=0; path=/';
        tracker(true);
        const calls = hubFetch({ '/affiliate/code': () => [200, OK] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(0);
    });

    it('una referencia que el hub rechaza (422) tampoco se vuelve a pedir en la sesión', async () => {
        setUrl('https://tienda.co/?ref=MAL-ESCRITA');
        tracker(true);
        const calls = hubFetch({ '/affiliate/code': () => [422, { ok: false, error: { code: 'invalid_request' } }] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(1);
        expect(cookie('igr_cpn')).toBeNull();
        expect(sessionStorage.getItem('igr_aff')).toBe('MAL-ESCRITA');
    });

    it('un ref que no da códigos (404) no se vuelve a pedir en la sesión; un 429 sí, en otra página', async () => {
        setUrl('https://tienda.co/?ref=REFERIDO7');
        tracker(true);
        let calls = hubFetch({ '/affiliate/code': () => [404, { ok: false, error: { code: 'not_available' } }] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(1);
        expect(cookie('igr_cpn')).toBeNull();
        expect(toast()).toBeNull();
        expect(sessionStorage.getItem('igr_aff')).toBe('REFERIDO7');

        setUrl('https://tienda.co/?ref=ANA10');
        vi.resetModules();
        calls = hubFetch({ '/affiliate/code': () => [429, { ok: false, error: { code: 'rate_limited' } }] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(1);
        expect(sessionStorage.getItem('igr_aff')).toBe('REFERIDO7');

        vi.resetModules();
        calls = hubFetch({ '/affiliate/code': () => [200, OK] });
        await import('../widgets/aff');
        await tick();
        expect(calls).toHaveLength(1);
        expect(cookie('igr_cpn')).toBe('ANA-7K2Q9X');
    });

    it('un código con formato inválido no deja la cookie', async () => {
        setUrl('https://tienda.co/?ref=ANA10');
        tracker(true);
        hubFetch({ '/affiliate/code': () => [200, { ...OK, code: '<b>x</b>' }] });
        await import('../widgets/aff');
        await tick();
        expect(cookie('igr_cpn')).toBeNull();
        expect(toast()).toBeNull();
    });

    it('textos y duración de la cookie', async () => {
        setUrl('https://tienda.co/');
        const { maxAge, notice, refParam } = await import('../widgets/aff');
        expect(notice({ name: 'Ana', label: '10 % de descuento' })).toBe('Tu descuento de Ana (10 % de descuento) ya está guardado: se aplica en el carrito');
        expect(notice({ name: null, label: 'Envío gratis' })).toBe('Tu descuento (Envío gratis) ya está guardado: se aplica en el carrito');
        expect(notice({})).toBe('Tu descuento ya está guardado: se aplica en el carrito');
        const now = Date.parse('2026-12-15T10:00:00Z');
        expect(maxAge('2026-12-16T10:00:00Z', now)).toBe(86400);
        expect(maxAge('2027-02-01T00:00:00Z', now)).toBe(604800);
        expect(maxAge(null, now)).toBe(604800);
        expect(maxAge('2026-12-01T00:00:00Z', now)).toBe(604800);
        // El hub manda solo la fecha: el cupón vale ese día completo.
        expect(maxAge('2026-12-16', now)).toBe(Math.floor((new Date(2026, 11, 16, 23, 59, 59).getTime() - now) / 1000));
        expect(refParam('https://tienda.co/?ref=ANA_10')).toBe('ANA_10');
        expect(refParam('https://tienda.co/?ref=a')).toBeNull();
        expect(refParam('https://tienda.co/?ref=<x>')).toBeNull();
    });
});
