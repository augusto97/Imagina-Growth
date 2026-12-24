import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { detectConsent } from '../../src/consent';
import type { Envelope } from '../../src/types';
import { BANNERS } from '../../src/web/banners';
import { setUrl } from '../helpers';
import { bootWeb, go, resetWeb } from './helpers';

/** El permiso de las cookies en una web sin nuestro plugin: se le pregunta a quien lo pidió, y mientras no responda no se mide a nadie (0.95.0). */
const W = window as unknown as Record<string, unknown>;
const { cases } = JSON.parse(readFileSync(join(__dirname, '../../../connector/tests/fixtures/consent-banners.json'), 'utf8')) as {
    cases: { banner: string; cookies: Record<string, string>; analytics: boolean | null; marketing: boolean | null }[];
};
let sent: Envelope[] = [];

beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2027-11-26T15:00:00Z'));
    resetWeb();
    setUrl('https://mitienda.com/?utm_source=meta', 'https://l.facebook.com/');
    sent = [];
    vi.stubGlobal('Blob', class { constructor(public parts: string[]) {} });
    Object.defineProperty(navigator, 'sendBeacon', { configurable: true, value: (_u: string, b: { parts: string[] }) => (sent.push(...(JSON.parse(b.parts[0] as string) as { events: Envelope[] }).events), true) });
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response('{"widgets":[]}'))));
});
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const wait = async (ms: number) => {
    await vi.advanceTimersByTimeAsync(ms);
    (window as unknown as { igr: { flush: () => void } }).igr.flush();
};
const ours = () => (document.cookie.match(/_igr_(aid|sid|src|consent)=[^;]+/g) || []).length + localStorage.length + sessionStorage.length;
const views = () => sent.filter((e) => e.event === 'page.viewed');
const consent = (e: Envelope | undefined) => e?.context['consent'];
const banner = () => document.head.querySelector('script[src$="igr-banner.js"]');
const OWN = { text: 'Usamos cookies', accept: 'Aceptar', reject: 'Solo las necesarias' };

/** Shopify: la API llega cuando se pide, y dice lo que configuró la tienda, dónde está la persona y lo que respondió. */
function shopify(o: { analytics: boolean; marketing?: boolean; raw?: string; after?: number; error?: unknown }) {
    const loadFeatures = vi.fn((_list: unknown, done: (e?: unknown) => void) => {
        setTimeout(() => {
            if (!o.error) {
                (W['Shopify'] as Record<string, unknown>)['customerPrivacy'] = {
                    analyticsProcessingAllowed: () => o.analytics,
                    marketingAllowed: () => o.marketing ?? o.analytics,
                    currentVisitorConsent: () => ({ analytics: o.raw ?? '', marketing: o.raw ?? '' }),
                    setTrackingConsent: () => {
                        throw new Error('nunca lo llamamos nosotros');
                    },
                };
            }
            done(o.error);
        }, o.after ?? 0);
    });
    W['Shopify'] = { loadFeatures };
    return loadFeatures;
}
const answer = (analyticsAllowed: boolean, marketingAllowed: boolean) => document.dispatchEvent(new CustomEvent('visitorConsentCollected', { detail: { analyticsAllowed, marketingAllowed } }));

describe('Shopify', () => {
    it('donde la tienda no pide permiso, mide desde la primera visita', async () => {
        const load = shopify({ analytics: true });
        await bootWeb({ web: 'shopify' });
        await wait(50);
        expect(load).toHaveBeenCalledWith([{ name: 'consent-tracking-api', version: '1.0' }], expect.any(Function));
        // `none`: la persona no respondió nada. En la app, «sí» a los anuncios es solo lo que alguien contestó.
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: true, source: 'none' });
        expect(views()[0]?.identity['anonymous_id']).toBeTruthy();
    });

    it('si responde tarde, no mide a nadie antes y no pierde la visita de quien ya había aceptado', async () => {
        shopify({ analytics: true, raw: 'yes', after: 2500 });
        await bootWeb({ web: 'shopify' });
        await wait(2400);
        expect(sent).toEqual([]);
        expect(ours()).toBe(0);
        await wait(200);
        expect(views()).toHaveLength(1);
        expect(views()[0]?.identity['anonymous_id']).toBeTruthy();
        expect(views()[0]?.context['utm']).toEqual({ source: 'meta' });
        expect(views()[0]?.occurred_at).toBe('2027-11-26T15:00:00.000Z'); // la hora de la visita, no la de la respuesta
    });

    it('quien acepta en el aviso queda contado con su anuncio; antes no se guarda nada', async () => {
        shopify({ analytics: false });
        await bootWeb({ web: 'shopify' });
        await wait(3000);
        expect(sent).toEqual([]);
        expect(ours()).toBe(0);
        answer(true, false);
        await wait(10);
        expect(views()).toHaveLength(1);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: false, source: 'shopify' });
        expect(views()[0]?.context['first_touch']).toMatchObject({ utm: { source: 'meta' } });
    });

    it('quien no acepta cuenta como una página vista, sin nada que lo identifique', async () => {
        shopify({ analytics: false, raw: 'no' });
        await bootWeb({ web: 'shopify' });
        await wait(50);
        (W['igr'] as unknown[]).push(['track', 'custom.algo', {}]);
        await wait(50);
        expect(sent.map((e) => e.event)).toEqual(['page.viewed']);
        expect(sent[0]?.identity).toEqual({});
        expect(sent[0]?.context['utm']).toBeUndefined();
        expect(ours()).toBe(0);
    });

    it('quien nunca responde también cuenta así, después de un rato o al irse', async () => {
        shopify({ analytics: false });
        await bootWeb({ web: 'shopify' });
        await wait(16_000);
        expect(views().map((e) => e.identity)).toEqual([{}]);
        expect(ours()).toBe(0);
    });

    it('al retirar el permiso se borran nuestras cookies y lo que quedaba guardado', async () => {
        shopify({ analytics: true, raw: 'yes' });
        await bootWeb({ web: 'shopify' });
        await wait(50);
        sessionStorage.setItem('_igr_rq', '[]');
        localStorage.setItem('_igr_wf', '{"wg_1":{"v":3}}'); // cuántas veces vio cada aviso
        sessionStorage.setItem('igr_chat_p', '1');
        sessionStorage.setItem('igr_chat_o', '1');
        expect(ours()).toBeGreaterThan(3);
        answer(false, false);
        await wait(10);
        expect(ours()).toBe(0);
        expect([localStorage.length, sessionStorage.length]).toEqual([0, 0]);
    });

    it('si su API falla no se sabe quién dijo que no: no se mide a nadie', async () => {
        shopify({ analytics: true, error: new Error('bloqueada') });
        await bootWeb({ web: 'shopify' });
        await wait(16_000);
        expect(views().map((e) => e.identity)).toEqual([{}]);
        expect(ours()).toBe(0);
    });

    it('en estricto hace falta un sí de la persona: si la tienda no pregunta, preguntamos nosotros', async () => {
        shopify({ analytics: true });
        await bootWeb({ web: 'shopify', consentMode: 'strict', banner: OWN });
        await wait(50);
        expect(sent).toEqual([]);
        expect(ours()).toBe(0);
        expect(banner()).toBeTruthy();
        document.cookie = '_igr_consent=a1m1; Path=/';
        (W['igr'] as unknown[]).push(['consent', { analytics: true, marketing: true, source: 'igr-banner' }]);
        await wait(10);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: true, source: 'igr-banner' });
    });

    it('en estricto, si la tienda ya está preguntando, no salen dos avisos', async () => {
        shopify({ analytics: false });
        await bootWeb({ web: 'shopify', consentMode: 'strict', banner: OWN });
        await wait(5000);
        expect(banner()).toBeNull();
        expect(ours()).toBe(0);
    });

    it('nunca lee ni cambia sus cookies', async () => {
        document.cookie = '_tracking_consent=%7B%22con%22%3A%7B%22CMP%22%3A%7B%22a%22%3A%221%22%7D%7D%7D; Path=/';
        shopify({ analytics: false });
        await bootWeb({ web: 'shopify' });
        await wait(1000);
        expect(ours()).toBe(0);
        expect(document.cookie).toContain('_tracking_consent=');
    });
});

/** Wix: su administrador llega después y avisa cuando está listo. */
function wix(o: { analytics: boolean; advertising?: boolean; defaultPolicy: boolean }) {
    let changed: ((e: unknown) => void) | undefined;
    const now = { ...o };
    W['consentPolicyManager'] = {
        getCurrentConsentPolicy: () => ({ defaultPolicy: now.defaultPolicy, policy: { essential: true, functional: true, analytics: now.analytics, advertising: now.advertising ?? now.analytics, dataToThirdParty: true } }),
        onConsentPolicyChanged: (fn: (e: unknown) => void) => (changed = fn),
    };
    return (analytics: boolean, advertising: boolean) => {
        Object.assign(now, { analytics, advertising, defaultPolicy: false });
        changed?.({ policy: { essential: true, analytics, advertising } });
    };
}

describe('Wix', () => {
    it('espera a que llegue su administrador y respeta a quien ya aceptó', async () => {
        await bootWeb({ web: 'wix' });
        await wait(1500);
        expect(sent).toEqual([]);
        expect(ours()).toBe(0);
        wix({ analytics: true, advertising: false, defaultPolicy: false });
        dispatchEvent(new Event('consentPolicyManagerReady'));
        await wait(10);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: false, source: 'wix' });
        expect(views()[0]?.identity['anonymous_id']).toBeTruthy();
    });

    it('sin aviso configurado cuenta las visitas, pero nada de anuncios: nadie dijo que sí', async () => {
        wix({ analytics: true, defaultPolicy: true });
        await bootWeb({ web: 'wix' });
        await wait(50);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: false, source: 'none' });
    });

    it('acepta, y después se arrepiente', async () => {
        const change = wix({ analytics: false, defaultPolicy: true });
        await bootWeb({ web: 'wix' });
        await wait(2000);
        expect(sent).toEqual([]);
        change(true, true);
        await wait(10);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: true, source: 'wix' });
        change(false, false);
        await wait(10);
        expect(ours()).toBe(0);
    });

    it('si nunca llega, vale lo que se eligió en la app', async () => {
        await bootWeb({ web: 'wix' });
        await wait(7000);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: false, source: 'none' });
    });

    it('la respuesta que llega en otra página no pierde la campaña con la que entró', async () => {
        const change = wix({ analytics: false, defaultPolicy: true });
        await bootWeb({ web: 'wix' });
        await wait(1000);
        go('/nosotros', () => (document.title = 'Nosotros'));
        await wait(1000);
        expect(views().map((e) => e.identity)).toEqual([{}]); // la primera ya se fue sin saberse
        change(true, false);
        await wait(10);
        expect(views()).toHaveLength(2);
        expect(views()[1]?.context['first_touch']).toMatchObject({ utm: { source: 'meta' } });
        expect((views()[1]?.context['page'] as { path: string }).path).toBe('/nosotros');
    });
});

describe('Webflow', () => {
    const wf = (choice: string) => (W['wf'] = { ready: (fn: () => void) => fn(), getUserTrackingChoice: () => choice });
    it.each([
        ['allow', 'informed', { analytics: true, marketing: false, source: 'webflow' }],
        ['deny', 'informed', { analytics: false, marketing: false, source: 'webflow' }],
        ['none', 'informed', { analytics: true, marketing: false, source: 'none' }],
    ])('con %s en %s', async (choice, consentMode, expected) => {
        wf(choice);
        await bootWeb({ web: 'webflow', consentMode });
        await wait(50);
        expect(consent(views()[0])).toEqual(expected);
    });

    it('sin `wf` no hay nada que leer', async () => {
        await bootWeb({ web: 'webflow' });
        await wait(50);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: false, source: 'none' });
    });
});

describe('los avisos que se leen por su cookie', () => {
    it('son los mismos del plugin: una sola lista (Consent\\Banners)', () => {
        const php = readFileSync(join(__dirname, '../../../connector/src/Consent/Banners.php'), 'utf8');
        const known = php.slice(php.indexOf('private const KNOWN'), php.indexOf('public static function active'));
        const rows: Record<string, string[]> = {};
        for (const [, key, body] of known.matchAll(/\n\t\t'(\w+)'\s*=>\s*array\(([\s\S]*?)\n\t\t\),/g)) {
            const at = (body as string).indexOf("'row'");
            rows[(key as string).replace(/_/g, '-')] = Array.from((body as string).slice(at + 5).replace(/^\s*\/\/.*$/gm, '').matchAll(/'((?:[^'\\]|\\.)*)'/g), (m) => (m[1] as string).replace(/\\'/g, "'"));
        }
        expect(Object.keys(rows).length).toBeGreaterThan(7);
        const mine = Object.fromEntries(BANNERS.map(([source, ...row]) => [source, row]));
        for (const [key, row] of Object.entries(rows)) if (row.length) expect([key, mine[key]]).toEqual([key, row]);
        // OneTrust no es un plugin de WordPress; Complianz y el nuestro los lee cada lado por su cuenta: no tienen fila allá.
        expect(BANNERS.map((b) => b[0]).filter((k) => !rows[k]?.length)).toEqual(['onetrust', 'complianz', 'igr-banner']);
    });

    it.each(cases.map((c) => [c.banner + ' ' + JSON.stringify(c.cookies), c] as const))('lee igual que el plugin: %s', (_name, c) => {
        const none = { analytics: false, marketing: false, source: 'nadie' };
        for (const [name, value] of Object.entries(c.cookies)) document.cookie = name + '=' + encodeURIComponent(value);
        const got = detectConsent(none, BANNERS);
        if (c.analytics === null) expect(got).toBe(none);
        else expect(got).toMatchObject({ analytics: c.analytics, marketing: c.marketing });
    });

    it.each([
        ['cookieyes', 'cookieyes-consent=consentid:x,consent:yes,action:yes,necessary:yes,analytics:yes,advertisement:no', { analytics: true, marketing: false }],
        ['onetrust', 'OptanonAlertBoxClosed=2027-11-26T15:00:00.000Z; OptanonConsent=isGpcEnabled%3D0%26groups%3DC0001%253A1%252CC0002%253A1%252CC0004%253A0', { analytics: true, marketing: false }],
        ['onetrust', 'OptanonAlertBoxClosed=2027-11-26T15:00:00.000Z; OptanonConsent=isGpcEnabled=0&groups=C0001%3A1%2CC0002%3A0%2CC0004%3A0', { analytics: false, marketing: false }],
    ])('%s respondido', async (source, cookies, expected) => {
        for (const c of cookies.split('; ')) document.cookie = c + '; Path=/';
        await bootWeb({ consentMode: 'auto' });
        await wait(50);
        expect(consent(views()[0])).toEqual({ ...expected, source });
    });

    it.each(['https://consent.cookiebot.com/uc.js', 'https://cdn-cookieyes.com/client_data/x/script.js', 'https://cdn.cookielaw.org/scripttemplates/otSDKStub.js', 'https://cdn.iubenda.com/cs/iubenda_cs.js'])('con uno sin responder se espera: %s', async (src) => {
        document.head.insertAdjacentHTML('beforeend', '<script type="text/plain" src="' + src + '"></script>');
        await bootWeb({ consentMode: 'auto', banner: undefined });
        await wait(1000);
        expect(sent).toEqual([]);
        expect(ours()).toBe(0);
        document.cookie = 'cookieyes-consent=analytics:yes,advertisement:yes; Path=/';
        document.body.click();
        await wait(500);
        expect(views()[0]?.identity['anonymous_id']).toBeTruthy();
    });

    it('Cookiebot avisa cuando le responden', async () => {
        document.head.insertAdjacentHTML('beforeend', '<script type="text/plain" src="https://consent.cookiebot.com/uc.js"></script>');
        W['Cookiebot'] = { hasResponse: false };
        await bootWeb({ consentMode: 'auto' });
        await wait(1000);
        expect(sent).toEqual([]);
        W['Cookiebot'] = { hasResponse: true, consent: { statistics: true, marketing: false } };
        dispatchEvent(new Event('CookiebotOnAccept'));
        await wait(10);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: false, source: 'cookiebot' });
    });
});

describe('sin nada que leer, vale lo que se eligió en la app', () => {
    it.each([
        ['auto', { analytics: true, marketing: false, source: 'none' }],
        ['informed', { analytics: true, marketing: false, source: 'none' }],
    ])('%s cuenta las visitas y nada de anuncios', async (consentMode, expected) => {
        await bootWeb({ web: 'squarespace', consentMode });
        await wait(50);
        expect(consent(views()[0])).toEqual(expected);
        expect(banner()).toBeNull();
    });

    it('estricto no guarda nada antes de aceptar y muestra nuestro aviso', async () => {
        await bootWeb({ web: 'tiendanube', consentMode: 'strict', banner: OWN });
        await wait(50);
        expect(banner()?.getAttribute('src')).toBe('https://hub.test/p/js/abc/igr-banner.js');
        await wait(16_000);
        expect(views().map((e) => e.identity)).toEqual([{}]);
        expect(ours()).toBe(0);
        go('/nosotros', () => (document.title = 'Nosotros'));
        await wait(1000);
        document.cookie = '_igr_consent=a1m0; Path=/';
        (W['igr'] as unknown[]).push(['consent', { analytics: true, marketing: false, source: 'igr-banner' }]);
        await wait(10);
        expect(views()[1]?.identity['anonymous_id']).toBeTruthy();
        expect(document.head.querySelectorAll('script[src$="igr-banner.js"]')).toHaveLength(1);
    });

    it('quien llega directo al pago no ve el aviso ahí: sale en la página siguiente', async () => {
        setUrl('https://mitienda.com/checkout');
        await bootWeb({ consentMode: 'strict', banner: OWN });
        await wait(1000);
        document.body.click();
        await wait(1000);
        expect(banner()).toBeNull();
        go('/gracias', () => (document.title = 'Gracias'));
        await wait(1000);
        expect(banner()).toBeTruthy();
    });

    it('con nuestro aviso prendido se espera la respuesta también en «según el sitio»', async () => {
        await bootWeb({ consentMode: 'auto', banner: OWN });
        await wait(50);
        expect(banner()).toBeTruthy();
        expect(sent).toEqual([]);
        document.cookie = '_igr_consent=a0m0; Path=/';
        (W['igr'] as unknown[]).push(['consent', { analytics: false, marketing: false, source: 'igr-banner' }]);
        await wait(10);
        expect(views().map((e) => e.identity)).toEqual([{}]);
        expect(document.cookie).not.toMatch(/_igr_(aid|sid|src)=[^;]/);
    });

    it('lo que diga la web por su cuenta manda y no se vuelve a preguntar', async () => {
        await bootWeb({ consentMode: 'strict' });
        (W['igr'] as unknown[]).push(['consent', { analytics: true, marketing: false, source: 'mi-aviso' }]);
        await wait(10);
        document.body.click();
        await wait(1000);
        expect(consent(views()[0])).toEqual({ analytics: true, marketing: false, source: 'mi-aviso' });
        expect(ours()).toBeGreaterThan(0);
    });
});
