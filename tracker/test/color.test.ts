import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { ctx, fakeTracker, hubFetch, overlay, renderer, tick } from './whelpers';
import { contrast, ink, lum, mix, siteColor, storeCss } from '../widgets/lib/color';
import type { WidgetCfg } from '../widgets/lib/types';

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    setUrl('https://tienda.co/');
});

describe('colores legibles (0.26.1, E6 y E7)', () => {
    it('contraste WCAG, texto que se lee y mezcla', () => {
        expect(contrast('#000000', '#ffffff')).toBeCloseTo(21, 5);
        expect(contrast('#4f46e5', '#ffffff')).toBeCloseTo(6.29, 1);
        expect(Number.isNaN(lum('amarillo'))).toBe(true);
        expect(ink('#facc15', '#ffffff')).toBe('#111827');
        expect(ink('#4f46e5', '#ffffff')).toBe('#ffffff');
        expect(ink('#111827')).toBe('#ffffff');
        expect(ink('#767676')).toBe('#ffffff');
        expect(mix('#000000', '#ffffff', 0.5)).toBe('#808080');
        expect(mix('#1d4ed8', '#1d4ed8', 0.3)).toBe('#1d4ed8');
    });

    it('el color de la marca del sitio: variable del tema, theme-color o nada si es casi blanco', () => {
        document.body.style.setProperty('--ast-global-color-0', '#7A1F1F');
        expect(siteColor()).toBe('#7a1f1f');
        document.body.style.removeProperty('--ast-global-color-0');
        expect(siteColor()).toBeNull();
        document.head.innerHTML = '<meta name="theme-color" content="rgb(4, 120, 87)">';
        expect(siteColor()).toBe('#047857');
        document.head.innerHTML = '<meta name="theme-color" content="#fff">';
        expect(siteColor()).toBeNull();
    });
});

describe('el color de la tienda en los espacios (W2)', () => {
    it('primero el de la marca del hub con su texto; si no, el del tema del sitio; si no, nada', () => {
        expect(storeCss({ accent: '#7A1F1F', accent_text: '#FFFFFF' })).toBe(':host{--a:#7A1F1F;--at:#FFFFFF}');
        // Un texto que no se lee sobre el color se corrige (el hub ya lo manda legible; esto es por si acaso).
        expect(storeCss({ accent: '#FACC15', accent_text: '#FFFFFF' })).toBe(':host{--a:#FACC15;--at:#111827}');
        document.body.style.setProperty('--e-global-color-primary', '#047857');
        expect(storeCss({ accent: 'rojo' })).toBe(':host{--a:#047857;--at:#ffffff}');
        expect(storeCss(undefined)).toBe(':host{--a:#047857;--at:#ffffff}');
        document.body.style.removeProperty('--e-global-color-primary');
        expect(storeCss(undefined)).toBe('');
    });
});

describe('ruleta con el color de la marca (E7)', () => {
    it('casillas vecinas nunca del mismo color (también la última con la primera) y texto legible en cada una', async () => {
        const { paint } = await import('../widgets/wheel');
        for (const accent of ['#7a1f1f', '#facc15', '#4f46e5', '#25d366', 'rojo', undefined]) {
            for (let n = 2; n <= 12; n++) {
                const c = paint(accent, n);
                expect(c).toHaveLength(n);
                c.forEach((s, i) => {
                    const next = c[(i + 1) % n] as { bg: string };
                    expect(s.bg, accent + ' n=' + n + ' i=' + i).not.toBe(next.bg);
                    expect(contrast(s.bg, s.fg)).toBeGreaterThanOrEqual(4.5);
                });
            }
        }
        expect(paint('#7a1f1f', 4)[0]?.bg).toBe('#7a1f1f');
        // Sin un color válido, el azul de siempre.
        expect(paint(undefined, 2)[0]?.bg).toBe('#1d4ed8');
    });

    it('las etiquetas de la mitad izquierda se voltean (nunca de cabeza), también donde se detiene', async () => {
        fakeTracker(true);
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('reduce'), addEventListener: () => undefined }));
        hubFetch({ '/submit': () => [200, { ok: true, prize: { key: 'b', label: 'B' } }] });
        const slices = ['a', 'b', 'c', 'd', 'e'].map((k) => ({ key: k, label: k.toUpperCase() }));
        const spin: WidgetCfg = {
            id: 'wg_s',
            kind: 'spin_wheel',
            content: { title: 'Gira', fields: [{ key: 'phone', type: 'tel', required: true, label: 'WhatsApp' }], cta: 'Girar', slices },
            design: { accent: '#7a1f1f' },
        };
        const x = await ctx([spin]);
        await import('../widgets/wheel');
        renderer('spin_wheel')(null, x.live(spin), x, {});
        const root = overlay('spin_wheel');
        const labels = Array.from(root.querySelectorAll<HTMLElement>('.wl'));
        // Quieta: con 5 casillas de 72° (centros a -54°, 18°, 90°, 162° y 234° desde las 3), la D y la E quedan a la izquierda.
        const flipped = (): string[] => labels.filter((l) => l.classList.contains('f')).map((l) => l.textContent ?? '');
        expect(flipped()).toEqual(['D', 'E']);
        expect(labels[3]?.style.transform).toBe('rotate(' + (3.5 * 72 - 90 - 180) + 'deg)');
        expect(labels[1]?.style.transform).toBe('rotate(' + (1.5 * 72 - 90) + 'deg)');
        // Cada etiqueta con el texto que se lee sobre su casilla.
        expect(labels[0]?.style.color).toBe('#ffffff');

        (root.querySelector('input[name=phone]') as HTMLInputElement).value = '3001234567';
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        for (let i = 0; i < 50 && !root.querySelector('[role=status]'); i++) await tick(10);
        // Gira hasta la B: lo que queda a la izquierda cambia con el giro.
        const r = 1800 - 1.5 * 72;
        expect((root.querySelector('.wh') as HTMLElement).style.transform).toBe('rotate(' + r + 'deg)');
        const left = labels.filter((_, i) => {
            const at = ((((i + 0.5) * 72 - 90 + r) % 360) + 360) % 360;
            return at > 90 && at < 270;
        });
        expect(flipped()).toEqual(left.map((l) => l.textContent));
    });
});

describe('banner de estilo «marca» (E7)', () => {
    it('usa el color de la marca del sitio con su texto legible; los demás estilos, su color fijo', async () => {
        fakeTracker(true);
        document.body.style.setProperty('--e-global-color-primary', '#facc15');
        hubFetch({ '/banner': (u) => [200, { banner: { text: 'Envío gratis', style: u.searchParams.get('placement') === 'top' ? 'brand' : 'info' } }] });
        const x = await ctx([]);
        await import('../widgets/commerce');
        await import('../widgets/notice');
        const a = document.createElement('div');
        a.setAttribute('data-igr-slot', 'banner');
        const b = a.cloneNode() as HTMLElement;
        document.body.append(a, b);
        renderer('banner')(a, null, x, { placement: 'account' });
        renderer('banner')(b, null, x, { placement: 'top' });
        await tick(30);
        const top = overlay('banner').querySelector('.bn') as HTMLElement;
        expect(top.className).toBe('bn brand top');
        // El color va en el `:host` del espacio (W2, storeCss), con su texto legible.
        expect((top.parentNode as ShadowRoot).querySelector('style')?.textContent).toContain(':host{--a:#facc15;--at:#111827}');
        const info = a.shadowRoot?.querySelector('.bn') as HTMLElement;
        expect(info.className).toBe('bn info');
        expect(info.getAttribute('style')).toBeNull();
        expect(a.shadowRoot?.querySelector('style')?.textContent).toContain('.bn.info{background:#1e40af;color:#fff}');
    });
});
