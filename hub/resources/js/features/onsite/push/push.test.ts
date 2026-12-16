import { describe, expect, it } from 'vitest';
import {
    DEFAULT_LIMITS,
    browserKey,
    clickRate,
    clip,
    hasPushActivity,
    contactPushOf,
    fillSample,
    isHttpsUrl,
    limitsOf,
    newTotal,
    nodeLimits,
    nodeLinks,
    notificationSample,
    platformKey,
    pluginOf,
    promptProblems,
    pushNodeConfig,
    pushNodeProblems,
    pushTextOf,
    pushTextProblems,
    rateLimitedRecently,
    samplePrice,
    serverFieldErrors,
    settingsBody,
    settingsDirty,
    settingsOf,
    sourceKey,
    statsOf,
    watchPushAvailable,
} from './push';

/* Avisos del navegador (0.57.0): la lógica de la pantalla, el paso `send_push`, «Avísame» y el perfil. */

const prompt = { title: '¿Te avisamos?', body: 'Te avisamos si tu carrito sigue esperando.', accept: 'Sí, avísame', dismiss: 'Ahora no' };

describe('lo que llega del hub', () => {
    it('los topes del hub mandan y lo que falta sale de fábrica', () => {
        expect(limitsOf(null)).toEqual(DEFAULT_LIMITS);
        expect(limitsOf({ title: 50, body: 0, per_week: 2 })).toEqual({ ...DEFAULT_LIMITS, title: 50, per_week: 2 });
    });

    it('los ajustes llegan completos: apagado si no dice lo contrario y preguntando en los dos lugares', () => {
        expect(settingsOf(undefined)).toEqual({ enabled: false, ask: { cart: true, watch: true }, prompt: { title: '', body: '', accept: '', dismiss: '' } });
        expect(settingsOf({ enabled: true, ask: { cart: false, watch: true }, prompt })).toEqual({ enabled: true, ask: { cart: false, watch: true }, prompt });
    });

    it('las cifras faltantes quedan en cero y la moneda sale del espacio de trabajo', () => {
        const stats = statsOf({ active: 12, new: { cart: 3, watch: 2, prompt: 0 }, sent: 40, clicked: 6 }, 'COP');
        expect(stats).toMatchObject({ days: 30, active: 12, sent: 40, clicked: 6, unsubscribed: 0, expired: 0, rate_limited_at: null });
        expect(stats.sales).toEqual({ count: 0, amount: '0', currency: 'COP' });
        expect(newTotal(stats)).toBe(5);
        expect(statsOf({ rate_limited_at: '' }, 'MXN').rate_limited_at).toBeNull();
    });

    it('sin suscritos, envíos ni ventas no hay actividad que mostrar (0.61.0)', () => {
        expect(hasPushActivity(statsOf({}, 'COP'))).toBe(false);
        expect(hasPushActivity(statsOf({ new: { cart: 1, watch: 0, prompt: 0 } }, 'COP'))).toBe(true);
        expect(hasPushActivity(statsOf({ expired: 2 }, 'COP'))).toBe(true);
        expect(hasPushActivity(statsOf({ active: 3 }, 'COP'))).toBe(true);
    });

    it('la tasa de clics no se inventa sin envíos y nunca pasa del 100 %', () => {
        expect(clickRate({ sent: 0, clicked: 0 })).toBeNull();
        expect(clickRate({ sent: 40, clicked: 6 })).toBeCloseTo(0.15);
        expect(clickRate({ sent: 2, clicked: 5 })).toBe(1);
    });

    it('los sitios con plugin viejo: solo los que traen ID, y el mínimo de fábrica si no llega', () => {
        expect(pluginOf(undefined)).toEqual({ min: '0.1.20', old_sites: [] });
        const old = { id: 'sit_1', name: 'Tienda', plugin_version: '0.1.19' };
        expect(pluginOf({ min: '0.1.21', old_sites: [old, null as never] })).toEqual({ min: '0.1.21', old_sites: [old] });
    });

    it('el freno de Chrome (429) se avisa si fue en la última semana', () => {
        const now = Date.parse('2026-12-15T12:00:00Z');
        expect(rateLimitedRecently(null, now)).toBe(false);
        expect(rateLimitedRecently('2026-12-14 08:00:00', now)).toBe(true);
        expect(rateLimitedRecently('2026-12-08T12:00:00Z', now)).toBe(true);
        expect(rateLimitedRecently('2026-12-01T12:00:00Z', now)).toBe(false);
        expect(rateLimitedRecently('no es fecha', now)).toBe(false);
    });
});

describe('los textos de la tarjeta', () => {
    it('marca lo vacío y lo que pasa del tope de cada campo', () => {
        expect(promptProblems(prompt, DEFAULT_LIMITS)).toEqual({});
        const problems = promptProblems({ ...prompt, title: '  ', accept: 'x'.repeat(25) }, DEFAULT_LIMITS);
        expect(problems).toEqual({ title: { problem: 'required', max: 60 }, accept: { problem: 'tooLong', max: 24 } });
    });

    it('guarda sin espacios de más y solo hay cambios si cambió algo de verdad', () => {
        const saved = settingsOf({ enabled: true, prompt });
        const draft = { ...saved, prompt: { ...saved.prompt, title: '  ¿Te avisamos?  ' } };
        expect(settingsBody(draft).prompt.title).toBe('¿Te avisamos?');
        expect(settingsDirty(draft, saved)).toBe(false);
        expect(settingsDirty({ ...saved, ask: { cart: false, watch: true } }, saved)).toBe(true);
    });

    it('los errores 422 del hub van a su campo', () => {
        expect(serverFieldErrors({ 'prompt.title': 'Muy largo', 'settings.prompt.accept': 'Falta', 'ask.cart': 'Mal', enabled: 'No' })).toEqual({
            title: 'Muy largo',
            accept: 'Falta',
            ask: 'Mal',
            enabled: 'No',
        });
    });
});

describe('la vista previa del aviso', () => {
    const vars = { 'producto.nombre': 'Tenis urbanos', 'tienda.nombre': 'Pinturas del Eje' };

    it('llena las variables con el ejemplo, respeta el default y muestra lo desconocido entre corchetes', () => {
        expect(fillSample('Volvió: {{ producto.nombre }}', vars)).toBe('Volvió: Tenis urbanos');
        expect(fillSample("Hola {{ contacto.nombre | default: 'amiga' }}", vars)).toBe('Hola amiga');
        expect(fillSample('{% if x %}Cupón {{ cupon.codigo_unico }}{% endif %}', vars)).toBe('Cupón [codigo unico]');
    });

    it('recorta como el hub, con «…» al final', () => {
        expect(clip('  corto  ', 10)).toBe('corto');
        expect(clip('abcdefghijkl', 6)).toBe('abcde…');
        const sample = notificationSample('x'.repeat(70), 'Tu carrito te espera en {{ tienda.nombre }}.', vars);
        expect(sample.title).toHaveLength(60);
        expect(sample.body).toBe('Tu carrito te espera en Pinturas del Eje.');
    });

    it('el precio de ejemplo va en la moneda del negocio', () => {
        expect(samplePrice('COP')).toBe(189_900);
        expect(samplePrice('MXN')).toBe(1_299);
        expect(samplePrice('EUR')).toBe(100);
    });
});

describe('el paso «Aviso del navegador»', () => {
    it('completa la configuración y no acepta un destino desconocido', () => {
        expect(pushNodeConfig({})).toEqual({ title: '', body: '', link: 'cart', url: '' });
        expect(pushNodeConfig({ title: 'Hola', link: 'otra' }).link).toBe('cart');
    });

    it('solo acepta direcciones https completas', () => {
        expect(isHttpsUrl('https://tienda.co/ofertas')).toBe(true);
        expect(isHttpsUrl('http://tienda.co')).toBe(false);
        expect(isHttpsUrl('tienda.co')).toBe(false);
        expect(isHttpsUrl('javascript:alert(1)')).toBe(false);
    });

    it('le falta el título, el texto y, si lleva a otra página, la dirección', () => {
        expect(pushNodeProblems({})).toEqual(['title', 'body']);
        expect(pushNodeProblems({ title: 'a', body: 'b', link: 'url', url: 'http://x.co' })).toEqual(['url']);
        expect(pushNodeProblems({ title: 'a', body: 'b', link: 'url', url: 'https://x.co' })).toEqual([]);
    });

    it('los destinos y los topes salen de `flows/options` y, sin ellos, de fábrica', () => {
        expect(nodeLinks(undefined)).toEqual(['cart', 'product', 'store', 'url']);
        expect(nodeLinks({ links: ['store', 'cart', 'raro'] })).toEqual(['cart', 'store']);
        expect(nodeLimits({ limits: { title: 50, body: 120 } })).toEqual({ title: 50, body: 120 });
        expect(nodeLimits({})).toEqual({ title: 60, body: 140 });
    });
});

describe('«Avísame» por el navegador', () => {
    it('el texto `push` de cada tipo, vacío si el hub no lo manda', () => {
        expect(pushTextOf({ title: 'Volvió', body: 'Ya está' })).toEqual({ title: 'Volvió', body: 'Ya está' });
        expect(pushTextOf(null)).toEqual({ title: '', body: '' });
        expect(pushTextOf({ title: 3 })).toEqual({ title: '', body: '' });
    });

    it('60 para el título y 140 para el texto', () => {
        expect(pushTextProblems({ title: 'Volvió', body: 'x'.repeat(141) })).toEqual({ body: { problem: 'tooLong', max: 140 } });
        expect(pushTextProblems({ title: '', body: 'Ya está' })).toEqual({ title: { problem: 'required', max: 60 } });
    });

    it('`push_available` se lee junto a los ajustes o dentro de ellos, y sin él está apagado', () => {
        expect(watchPushAvailable({ settings: { push_available: true } })).toBe(true);
        expect(watchPushAvailable({ push_available: true, settings: {} })).toBe(true);
        expect(watchPushAvailable({ settings: {} })).toBe(false);
        expect(watchPushAvailable({ push_available: 'sí', settings: null })).toBe(false);
    });
});

describe('el perfil del contacto', () => {
    it('navegador, sistema y fuente conocidos, o «otro»', () => {
        expect(browserKey('samsung')).toBe('samsung');
        expect(browserKey('brave')).toBe('other');
        expect(platformKey('android')).toBe('android');
        expect(platformKey(null)).toBe('other');
        expect(sourceKey('watch')).toBe('watch');
        expect(sourceKey('raro')).toBeNull();
    });

    it('un hub de antes no manda `push`: sin suscripciones', () => {
        expect(contactPushOf(undefined)).toEqual({ active: 0, browsers: [] });
        const row = { browser: 'chrome', platform: 'android', source: 'cart', since: '2026-12-10' };
        expect(contactPushOf({ active: 2, browsers: [row] })).toEqual({ active: 2, browsers: [row] });
    });
});
