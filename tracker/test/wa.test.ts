/* Botón de WhatsApp con contexto (0.30.0, W9): color, saludo según el horario del negocio y texto de la ficha. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { ctx, fakeTracker, overlay, renderer } from './whelpers';
import { waGreeting, waProductText } from '../widgets/lib/wa';
import type { WaHours, WidgetCfg } from '../widgets/lib/types';

const W = window as unknown as Record<string, unknown>;

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.restoreAllMocks();
    vi.useRealTimers();
    sessionStorage.clear();
    delete W['igrPage'];
    setUrl('https://tienda.co/');
});

// Lunes a viernes de 8:00 a 18:00 en Bogotá (UTC−5), con el 8 de diciembre de festivo.
const hours: WaHours = {
    tz: 'America/Bogota',
    days: [1, 2, 3, 4, 5],
    start: 480,
    end: 1080,
    off: ['2026-12-08'],
    open: 'Te respondemos en minutos',
    closed: ['Te respondemos hoy a las 8:00', 'Te respondemos mañana a las 8:00', 'Te respondemos el {d} a las 8:00'],
};
/** Una hora de Bogotá como instante. */
const bogota = (iso: string): number => Date.parse(iso + '-05:00');

describe('saludo según el horario', () => {
    it('dentro del horario responde en minutos', () => {
        expect(waGreeting(hours, bogota('2026-12-10T10:30:00'))).toBe('Te respondemos en minutos'); // jueves
    });

    it('antes de abrir dice hoy; al cerrar, mañana; el viernes en la noche, el lunes', () => {
        expect(waGreeting(hours, bogota('2026-12-10T06:15:00'))).toBe('Te respondemos hoy a las 8:00');
        expect(waGreeting(hours, bogota('2026-12-10T18:00:00'))).toBe('Te respondemos mañana a las 8:00');
        expect(waGreeting(hours, bogota('2026-12-11T20:00:00'))).toBe('Te respondemos el lunes a las 8:00'); // viernes
    });

    it('usa la hora del negocio, no la del visitante', () => {
        // 23:30 en UTC es 18:30 en Bogotá: cerrado aunque en Madrid ya sea de madrugada.
        expect(waGreeting(hours, Date.parse('2026-12-10T23:30:00Z'))).toBe('Te respondemos mañana a las 8:00');
        expect(waGreeting(hours, Date.parse('2026-12-10T14:00:00Z'))).toBe('Te respondemos en minutos');
    });

    it('un festivo no abre: el martes festivo dice mañana y el lunes en la noche, el miércoles', () => {
        expect(waGreeting(hours, bogota('2026-12-08T10:00:00'))).toBe('Te respondemos mañana a las 8:00');
        expect(waGreeting(hours, bogota('2026-12-07T19:00:00'))).toBe('Te respondemos el miércoles a las 8:00');
    });

    it('sin días o con una zona horaria desconocida no saluda', () => {
        expect(waGreeting({ ...hours, days: [] }, bogota('2026-12-10T10:00:00'))).toBe('');
        expect(waGreeting({ ...hours, tz: 'Marte/Olympus' }, bogota('2026-12-10T10:00:00'))).toBe('');
    });
});

describe('texto de la ficha', () => {
    it('llena el producto y la dirección solo en una ficha', () => {
        const tpl = 'Hola, me interesa {producto}: {url}';
        expect(waProductText(tpl, { type: 'product', product: { name: 'Café $5 & más' } }, 'https://tienda.co/p/cafe')).toBe('Hola, me interesa Café $5 & más: https://tienda.co/p/cafe');
        expect(waProductText(tpl, { type: 'category' }, 'https://tienda.co/c')).toBe('');
        expect(waProductText(null, { type: 'product', product: { name: 'Café' } }, 'x')).toBe('');
    });
});

describe('botón', () => {
    const cfg = (wa: NonNullable<WidgetCfg['wa']>): WidgetCfg => ({ id: 'wg_wa', kind: 'wa_widget', wa, content: { title: '¿Te ayudamos? Escríbenos', cta: 'Abrir WhatsApp' } });

    it('pinta el color legible del hub, el título del editor y el saludo arriba', async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(bogota('2026-12-10T19:00:00'));
        fakeTracker(true);
        const w = cfg({ number: '573001234567', text: 'Hola', position: 'left', bg: '#6051D9', fg: '#FFFFFF', hours });
        const x = await ctx([w]);
        await import('../widgets/wa');
        renderer('wa_widget')(null, x.live(w), x, {});
        const host = document.querySelector('[data-igr-w="wa"]') as HTMLElement;
        expect(host.style.getPropertyValue('--b')).toBe('#6051D9');
        expect(host.style.getPropertyValue('--f')).toBe('#FFFFFF');
        const root = overlay('wa');
        const a = root.querySelector('a') as HTMLAnchorElement;
        expect(a.getAttribute('aria-label')).toBe('¿Te ayudamos? Escríbenos');
        expect(a.className).toBe('left');
        const p = root.querySelector('p[role=status]') as HTMLElement;
        expect(p.firstChild?.textContent).toBe('Te respondemos mañana a las 8:00');
        expect(p.className).toBe('left');

        // Cerrarlo no abre WhatsApp y no vuelve en la sesión.
        let opened = 0;
        a.addEventListener('click', (e) => {
            e.preventDefault();
            opened++;
        });
        (p.querySelector('button[aria-label=Cerrar]') as HTMLButtonElement).click();
        expect(root.querySelector('p')).toBeNull();
        expect(opened).toBe(0);
        expect(sessionStorage.getItem('igr_wa_g')).toBe('1');
    });

    it('tocar el saludo abre WhatsApp; sin horario no hay saludo y el verde de siempre', async () => {
        fakeTracker(true);
        const w = cfg({ number: '573001234567', text: 'Hola', hours });
        const x = await ctx([w], { waRef: { enabled: false, widgets: false } });
        await import('../widgets/wa');
        renderer('wa_widget')(null, x.live(w), x, {});
        const root = overlay('wa');
        const a = root.querySelector('a') as HTMLAnchorElement;
        let opened = 0;
        a.addEventListener('click', (e) => {
            e.preventDefault();
            opened++;
        });
        (root.querySelector('p') as HTMLElement).click();
        expect(opened).toBe(1);

        document.body.innerHTML = '';
        const plain = cfg({ number: '573001234567', text: 'Hola' });
        renderer('wa_widget')(null, x.live(plain), x, {});
        const host = document.querySelector('[data-igr-w="wa"]') as HTMLElement;
        expect(host.style.getPropertyValue('--b')).toBe('#13803A');
        expect(overlay('wa').querySelector('p')).toBeNull();
    });

    it('«Llamar por WhatsApp» (0.36.0): solo si el hub manda el enlace, arriba del botón y con el saludo más arriba', async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(bogota('2026-12-10T19:00:00'));
        fakeTracker(true);
        const w = cfg({ number: '573001234567', text: 'Hola', position: 'left', hours, call: { url: 'https://wa.me/call/573001234567', label: 'Llamar por WhatsApp' } });
        const x = await ctx([w]);
        await import('../widgets/wa');
        renderer('wa_widget')(null, x.live(w), x, {});
        const root = overlay('wa');
        const call = root.querySelector('a.c') as HTMLAnchorElement;
        expect(call.getAttribute('href')).toBe('https://wa.me/call/573001234567');
        expect(call.getAttribute('aria-label')).toBe('Llamar por WhatsApp');
        expect(call.className).toBe('c left');
        expect((root.querySelector('p[role=status]') as HTMLElement).className).toBe('left u');

        document.body.innerHTML = '';
        renderer('wa_widget')(null, x.live(cfg({ number: '573001234567', text: 'Hola' })), x, {});
        expect(overlay('wa').querySelector('a.c')).toBeNull();
        expect(overlay('wa').querySelectorAll('a')).toHaveLength(1);
    });

    it('la llamada solo con un enlace de WhatsApp y los colores solo si son #… (0.67.0, G18)', async () => {
        fakeTracker(true);
        const x = await ctx([]);
        await import('../widgets/wa');
        for (const url of ['javascript:alert(1)', 'https://evil.com/call', '//wa.me/call/573001234567', 'https://wa.me.evil.com/call/1']) {
            document.body.innerHTML = '';
            renderer('wa_widget')(null, x.live(cfg({ number: '573001234567', text: 'Hola', call: { url, label: 'Llamar' } })), x, {});
            expect(overlay('wa').querySelector('a.c'), url).toBeNull();
        }
        document.body.innerHTML = '';
        renderer('wa_widget')(null, x.live(cfg({ number: '573001234567', text: 'Hola', bg: 'red;background:url(//x)', fg: '#FFFFFF' })), x, {});
        let host = document.querySelector('[data-igr-w="wa"]') as HTMLElement;
        expect(host.getAttribute('style')).not.toContain('url(');
        expect(host.style.getPropertyValue('--b').trim()).toBe('#13803A');
        expect(host.style.getPropertyValue('--f').trim()).toBe('#FFFFFF');

        // Las variables del botón a la medida tampoco cierran la declaración ni cargan nada.
        document.body.innerHTML = '';
        const w = { ...cfg({ number: '573001234567', text: 'Hola' }), design: { vars: { '--bs': '64px', '--lb': '#000;background:url(//x)', '--sh': 'url(//x)' } } };
        renderer('wa_widget')(null, x.live(w), x, {});
        host = document.querySelector('[data-igr-w="wa"]') as HTMLElement;
        expect(host.style.getPropertyValue('--bs').trim()).toBe('64px');
        expect(host.getAttribute('style')).not.toContain('url(');
    });

    it('en la ficha prellena el producto y su dirección sin la consulta, con la referencia de atribución', async () => {
        setUrl('https://tienda.co/producto/cafe-origen/?utm_source=ig&fbclid=abc');
        W['igrPage'] = { type: 'product', product: { id: '88', name: 'Café de origen' } };
        const pushed = fakeTracker(true);
        const w = cfg({ number: '573001234567', text: 'Hola, quiero información', product: 'Hola, me interesa {producto}: {url}' });
        const x = await ctx([w], { waRef: { enabled: false, widgets: true, format: '{text} (ref: {token})', numbers: [] } });
        await import('../widgets/wa');
        renderer('wa_widget')(null, x.live(w), x, {});
        const a = overlay('wa').querySelector('a') as HTMLAnchorElement;
        expect(new URL(a.href).searchParams.get('text')).toBe('Hola, me interesa Café de origen: https://tienda.co/producto/cafe-origen/');
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        expect(new URL(a.href).searchParams.get('text')).toMatch(/^Hola, me interesa Café de origen: https:\/\/tienda\.co\/producto\/cafe-origen\/ \(ref: [A-Z2-9]{5}\)$/);
        expect(pushed.find((c) => c[1] === 'cta.clicked')?.[2]).toMatchObject({ kind: 'whatsapp' });

        // Fuera de una ficha, el texto de siempre.
        document.body.innerHTML = '';
        W['igrPage'] = { type: 'category' };
        renderer('wa_widget')(null, x.live(w), x, {});
        expect(new URL((overlay('wa').querySelector('a') as HTMLAnchorElement).href).searchParams.get('text')).toBe('Hola, quiero información');
    });
});
