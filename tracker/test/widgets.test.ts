import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { BASE, ctx, fakeTracker, hubFetch, overlay, renderer, tick, tracked } from './whelpers';
import type { WidgetCfg } from '../widgets/lib/types';

const W = window as unknown as Record<string, unknown>;
const key = (el: Element, k: string): void => void el.dispatchEvent(new KeyboardEvent('keydown', { key: k, bubbles: true, composed: true }));

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    document.documentElement.removeAttribute('style');
    delete (document as unknown as Record<string, unknown>)['elementsFromPoint'];
    setUrl('https://tienda.co/');
});

const popupCfg: WidgetCfg = {
    id: 'wg_01',
    kind: 'popup',
    slot: null,
    variants: [{ key: 'a', weight: 100 }],
    content: {
        title: '10% en tu primera compra',
        body: 'Déjanos tu WhatsApp',
        fields: [{ key: 'phone', type: 'tel', required: true, label: 'Tu WhatsApp' }],
        consents: [{ channel: 'whatsapp', label: 'Quiero recibir ofertas por WhatsApp.', version: 'v3' }],
        cta: 'Quiero mi cupón',
        success: '¡Listo! Tu cupón es {{codigo}}',
    },
};

describe('captación', () => {
    it('popup accesible: diálogo modal, etiquetas y casillas sin marcar; envía y muestra el cupón', async () => {
        setUrl('https://tienda.co/?ref=ANA7K2');
        const pushed = fakeTracker(true);
        document.cookie = '_igr_aid=aid-12345678; Path=/';
        const calls = hubFetch({ '/submit': () => [200, { ok: true, coupon: { code: 'BIENV-7K2Q', expires_at: '2026-12-31T23:59:59Z' }, double_opt_in: false }] });
        const x = await ctx([popupCfg]);
        await import('../widgets/capture');
        const live = x.live(popupCfg);
        renderer('popup')(null, live, x, {});
        const root = overlay('popup');
        const dlg = root.querySelector('[role=dialog]') as HTMLElement;
        expect(dlg.getAttribute('aria-modal')).toBe('true');
        expect(root.getElementById(dlg.getAttribute('aria-labelledby') ?? '')?.textContent).toBe('10% en tu primera compra');
        const input = root.querySelector('input[name=phone]') as HTMLInputElement;
        expect(root.querySelector('label[for="' + input.id + '"]')?.textContent).toBe('Tu WhatsApp');
        expect(input.type).toBe('tel');
        const cb = root.querySelector('input[type=checkbox]') as HTMLInputElement;
        expect(cb.checked).toBe(false);
        expect(cb.closest('label')?.textContent).toBe('Quiero recibir ofertas por WhatsApp.');
        expect(root.querySelector('button[aria-label=Cerrar]')).not.toBeNull();

        // Vacío: error accesible y sin envío.
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(input.getAttribute('aria-invalid')).toBe('true');
        expect(root.getElementById(input.getAttribute('aria-describedby') ?? '')?.textContent).toBe('Este dato es obligatorio.');
        expect(calls).toHaveLength(0);

        input.value = '300 123 4567';
        cb.click();
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();
        expect(calls[0]?.url.href).toBe(BASE + 'widgets/wg_01/submit');
        expect(calls[0]?.body).toEqual({ anonymous_id: 'aid-12345678', variant: 'a', page_url: 'https://tienda.co/?ref=ANA7K2', step: 1, fields: { phone: '300 123 4567' }, consents: { whatsapp: true }, referral_code: 'ANA7K2' });
        const ok = root.querySelector('[role=status]') as HTMLElement;
        expect(ok.textContent).toContain('¡Listo! Tu cupón es BIENV-7K2Q');
        expect(ok.querySelector('strong')?.textContent).toBe('BIENV-7K2Q');
        expect(tracked(pushed)).toEqual(['widget.submitted']);
        expect(JSON.parse(localStorage.getItem('_igr_wf') ?? '{}')['wg_01'].s).toBeGreaterThan(0);

        // Cerrar después de enviar no cuenta como cierre.
        key(dlg, 'Escape');
        expect(document.querySelector('[data-igr-w=popup]')).toBeNull();
        expect(tracked(pushed)).toEqual(['widget.submitted']);
    });

    it('Esc cierra y registra widget.closed; los errores 422 van al campo', async () => {
        const pushed = fakeTracker(true);
        hubFetch({ '/submit': () => [422, { errors: { phone: ['El número no es válido.'] } }] });
        const x = await ctx([popupCfg]);
        await import('../widgets/capture');
        renderer('popup')(null, x.live(popupCfg), x, {});
        const root = overlay('popup');
        const input = root.querySelector('input[name=phone]') as HTMLInputElement;
        input.value = '3001234';
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();
        expect(root.getElementById(input.getAttribute('aria-describedby') ?? '')?.textContent).toBe('El número no es válido.');
        expect(root.querySelector('[role=alert]')?.textContent).toBe('Revisa los datos e inténtalo de nuevo.');
        key(root.querySelector('[role=dialog]') as HTMLElement, 'Escape');
        expect(document.querySelector('[data-igr-w=popup]')).toBeNull();
        expect(tracked(pushed)).toEqual(['widget.closed']);
        expect(JSON.parse(localStorage.getItem('_igr_wf') ?? '{}')['wg_01'].c).toBeGreaterThan(0);
    });

    it('dos pasos: correo y después WhatsApp con sus casillas; «No, gracias» muestra el cupón del primero; el incrustado va en el slot', async () => {
        fakeTracker(true);
        const calls = hubFetch({
            '/submit': (_u, b) => (b?.['step'] === 1 ? [200, { ok: true, message: 'Tu cupón es BIENV-1', coupon: { code: 'BIENV-1' }, double_opt_in: false, next_step: 2 }] : [200, { ok: true, message: 'Ya estás en la lista' }]),
        });
        const email = { channel: 'email', label: 'Ofertas por correo.', version: 'v1' };
        const wa = { channel: 'whatsapp', label: 'Ofertas por WhatsApp.', version: 'v1' };
        const two: WidgetCfg = {
            ...popupCfg,
            id: 'wg_2',
            kind: 'two_step',
            content: {
                title: '10% en tu primera compra',
                body: 'Escribe tu correo',
                consents: [email, wa],
                steps: [
                    { title: '10%', fields: [{ key: 'email', type: 'email', required: true, label: 'Tu correo' }], consents: [email], cta: 'Continuar' },
                    { title: '¿También por WhatsApp?', fields: [{ key: 'phone', type: 'tel', required: true, label: 'Tu WhatsApp' }], consents: [wa], cta: 'Sí, por WhatsApp', no: 'No, gracias' },
                ],
            },
        };
        const x = await ctx([two]);
        await import('../widgets/capture');
        renderer('two_step')(null, x.live(two), x, {});
        const root = overlay('two_step');
        // Sin pregunta previa: el primer paso es el formulario del correo, con su casilla y sin «No, gracias».
        expect(root.querySelector('input[name=email]')).not.toBeNull();
        expect(Array.from(root.querySelectorAll('.ck span')).map((e) => e.textContent)).toEqual(['Ofertas por correo.']);
        expect(Array.from(root.querySelectorAll('.ac button')).map((b) => b.textContent)).toEqual(['Continuar']);
        (root.querySelector('input[name=email]') as HTMLInputElement).value = 'ana@correo.co';
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();
        expect(calls[0]?.body).toMatchObject({ step: 1, fields: { email: 'ana@correo.co' }, consents: { email: false } });
        // Segundo paso: el WhatsApp con su casilla y el botón para saltárselo.
        expect(root.querySelector('input[name=phone]')).not.toBeNull();
        expect(Array.from(root.querySelectorAll('.ck span')).map((e) => e.textContent)).toEqual(['Ofertas por WhatsApp.']);
        const skip = Array.from(root.querySelectorAll<HTMLButtonElement>('.ac button')).find((b) => b.textContent === 'No, gracias');
        skip?.click();
        expect(calls).toHaveLength(1);
        expect((root.querySelector('[role=status] strong') as HTMLElement).textContent).toBe('BIENV-1');

        const slot = document.createElement('div');
        slot.setAttribute('data-igr-slot', 'form');
        document.body.append(slot);
        const emb: WidgetCfg = { ...popupCfg, id: 'wg_3', kind: 'embedded_form', slot: 'form' };
        renderer('form')(slot, x.live(emb), x, { widgetId: 'wg_3' });
        expect(slot.shadowRoot?.querySelector('section.in input[name=phone]')).not.toBeNull();
        expect(slot.shadowRoot?.querySelector('[role=dialog]')).toBeNull();
    });

    it('barra con enlace: el clic cuenta como envío', async () => {
        const pushed = fakeTracker(true);
        const bar: WidgetCfg = { id: 'wg_b', kind: 'bar', content: { title: 'Envío gratis', body: 'desde $150.000', cta: 'Ver tienda', url: 'https://tienda.co/tienda/' }, design: { position: 'bottom' } };
        const x = await ctx([bar]);
        await import('../widgets/capture');
        renderer('bar')(null, x.live(bar), x, {});
        const root = overlay('bar');
        expect(root.querySelector('.br.bottom[role=region]')).not.toBeNull();
        const a = root.querySelector('a.go') as HTMLAnchorElement;
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        expect(tracked(pushed)).toEqual(['widget.submitted']);
    });

    it('barra: el enlace solo va a una página http(s) o a una ruta del sitio, nunca javascript: ni otro dominio (0.67.0, G6)', async () => {
        fakeTracker(true);
        const x = await ctx([]);
        await import('../widgets/capture');
        const cases: [string, boolean][] = [
            ['javascript:alert(1)', false],
            ['JaVaScRiPt:fetch(1)', false],
            ['//evil.com', false],
            ['/\\evil.com', false],
            ['data:text/html,<script>1</script>', false],
            ['/gracias', true],
            ['https://tienda.co/x', true],
        ];
        for (const [url, ok] of cases) {
            document.body.innerHTML = '';
            const bar: WidgetCfg = { id: 'wg_b', kind: 'bar', content: { title: 'Envío gratis', cta: 'Ver tienda', url }, design: { position: 'bottom' } };
            renderer('bar')(null, x.live(bar), x, {});
            expect(overlay('bar').querySelector('a.go')?.getAttribute('href') ?? null, url).toBe(ok ? url : null);
        }
    });

    it('barra de arriba (E6): colores del tema, empuja la página y corre el encabezado fijo; la X lo devuelve todo', async () => {
        fakeTracker(true);
        document.body.innerHTML = '<header id="hd" style="position:fixed;top:0;left:0;right:0">Menú</header>';
        const hd = document.getElementById('hd') as HTMLElement;
        Object.defineProperty(document, 'elementsFromPoint', { configurable: true, value: () => [hd] });
        const tall = vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockImplementation(function (this: HTMLElement) {
            return this.classList.contains('br') ? 44 : 64;
        });
        const bar: WidgetCfg = {
            id: 'wg_b',
            kind: 'bar',
            content: { title: 'Envío gratis', body: 'desde $150.000', cta: 'Ver tienda', url: 'https://tienda.co/tienda/' },
            design: { position: 'top', bg: '#111827', text: '#ffffff', accent: '#facc15', accent_text: '#111827' },
        };
        const x = await ctx([bar]);
        await import('../widgets/capture');
        renderer('bar')(null, x.live(bar), x, {});
        const root = overlay('bar');
        const box = root.querySelector('.br.top') as HTMLElement;
        expect(['--b', '--t', '--a', '--at'].map((k) => box.style.getPropertyValue(k).trim())).toEqual(['#111827', '#ffffff', '#facc15', '#111827']);
        // El texto del tema sobre el fondo del tema y el botón con el acento (como la vista previa del panel).
        expect(root.querySelector('style')?.textContent).toContain('.br{position:fixed;left:0;right:0;z-index:2147483000;background:var(--b);color:var(--t)');
        expect(root.querySelector('style')?.textContent).toContain('.br .go,.br .op{background:var(--a);color:var(--at)');
        // Celular: una línea con el texto cortado.
        expect(root.querySelector('style')?.textContent).toContain('@media (max-width:600px){.br{flex-wrap:nowrap');
        const de = document.documentElement;
        expect(de.style.getPropertyValue('margin-top')).toBe('44px');
        expect(de.style.getPropertyPriority('margin-top')).toBe('important');
        expect(hd.style.getPropertyValue('top')).toBe('44px');
        expect(box.style.top).toBe('0px');

        // Tocar el texto lo muestra completo.
        (root.querySelector('p') as HTMLElement).click();
        expect(box.classList.contains('o')).toBe(true);

        (root.querySelector('button.x') as HTMLElement).click();
        expect(de.style.getPropertyValue('margin-top')).toBe('');
        // El encabezado vuelve a su `top` de antes (el del tema).
        expect(hd.style.getPropertyValue('top')).toBe('0px');
        expect(hd.style.getPropertyPriority('top')).toBe('');
        expect(document.querySelector('[data-igr-w=bar]')).toBeNull();
        tall.mockRestore();
    });

    it('barra con formulario: en el celular el botón abre el formulario; Esc también devuelve la página; abajo no empuja', async () => {
        fakeTracker(true);
        const bar: WidgetCfg = {
            id: 'wg_b',
            kind: 'bar',
            content: { title: 'Envío gratis', fields: [{ key: 'email', type: 'email', required: true, label: 'Tu correo' }], cta: 'Quiero el 10%' },
            design: { position: 'top' },
        };
        const x = await ctx([bar]);
        await import('../widgets/capture');
        renderer('bar')(null, x.live(bar), x, {});
        const root = overlay('bar');
        const op = root.querySelector('button.op') as HTMLButtonElement;
        expect(op.textContent).toBe('Quiero el 10%');
        expect(op.nextElementSibling?.tagName).toBe('FORM');
        op.click();
        expect(root.querySelector('.br')?.classList.contains('o')).toBe(true);
        expect(document.documentElement.style.getPropertyValue('margin-top')).toBe('0px');
        root.querySelector('.br')?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, composed: true }));
        expect(document.documentElement.style.getPropertyValue('margin-top')).toBe('');
        expect(document.querySelector('[data-igr-w=bar]')).toBeNull();

        renderer('bar')(null, x.live({ ...bar, design: { position: 'bottom' } }), x, {});
        expect(overlay('bar').querySelector('.br.bottom')).not.toBeNull();
        expect(document.documentElement.style.getPropertyValue('margin-top')).toBe('');
    });

    it('teaser (E7): el botón va con el acento de la marca y su texto legible', async () => {
        fakeTracker(true);
        const tz: WidgetCfg = { ...popupCfg, id: 'wg_t', kind: 'teaser', content: { ...popupCfg.content, teaser: '10% para ti' }, design: { accent: '#7a1f1f', accent_text: '#ffffff' } };
        const x = await ctx([tz]);
        await import('../widgets/capture');
        renderer('teaser')(null, x.live(tz), x, {});
        const tab = overlay('teaser').querySelector('button.tz') as HTMLButtonElement;
        expect(tab.textContent).toBe('10% para ti');
        expect([tab.style.getPropertyValue('--a').trim(), tab.style.getPropertyValue('--at').trim()]).toEqual(['#7a1f1f', '#ffffff']);
    });

    it('ruleta: el premio lo decide el hub y la ruleta gira hasta esa casilla', async () => {
        fakeTracker(true);
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('reduce'), addEventListener: () => undefined }));
        hubFetch({ '/submit': () => [200, { ok: true, prize: { key: '15', label: '15% de descuento' }, coupon: { code: 'RULETA-15' } }] });
        const spin: WidgetCfg = { ...popupCfg, id: 'wg_s', kind: 'spin_wheel', content: { ...popupCfg.content, slices: [{ key: '5', label: '5%' }, { key: '10', label: '10%' }, { key: '15', label: '15%' }, { key: 'envio', label: 'Envío' }] } };
        const x = await ctx([spin]);
        await import('../widgets/wheel');
        renderer('spin_wheel')(null, x.live(spin), x, {});
        const root = overlay('spin_wheel');
        expect(root.querySelectorAll('.wl')).toHaveLength(4);
        expect(root.querySelector('.sr')?.textContent).toBe('Premios posibles: 5%, 10%, 15%, Envío.');
        (root.querySelector('input[name=phone]') as HTMLInputElement).value = '3001234567';
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        for (let i = 0; i < 50 && !root.querySelector('[role=status]'); i++) await tick(10);
        expect((root.querySelector('.wh') as HTMLElement).style.transform).toBe('rotate(' + (1800 - 2.5 * 90) + 'deg)');
        expect(root.querySelector('[role=status] h3')?.textContent).toBe('15% de descuento');
        expect(root.querySelector('[role=status] strong')?.textContent).toBe('RULETA-15');
    });

    it('ruleta: si el cupón no se pudo crear no cae en ningún premio y muestra el mensaje del hub (0.81.0)', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, { ok: true, message: 'No pudimos crear tu cupón. Inténtalo más tarde.' }] });
        const spin: WidgetCfg = { ...popupCfg, id: 'wg_s2', kind: 'spin_wheel', content: { ...popupCfg.content, slices: [{ key: '5', label: '5%' }, { key: '10', label: '10%' }] } };
        const x = await ctx([spin]);
        await import('../widgets/wheel');
        renderer('spin_wheel')(null, x.live(spin), x, {});
        const root = overlay('spin_wheel');
        (root.querySelector('input[name=phone]') as HTMLInputElement).value = '3001234567';
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        for (let i = 0; i < 50 && !root.querySelector('[role=status]'); i++) await tick(10);
        expect((root.querySelector('.wh') as HTMLElement).style.transform).toBe('');
        expect(root.querySelector('[role=status] h3')).toBeNull();
        expect(root.querySelector('[role=status]')?.textContent).toContain('No pudimos crear tu cupón');
    });

    it('quiz con ramas: respuestas al hub y productos del resultado', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/submit': () => [200, { ok: true, message: 'Tu acabado ideal', products: [{ id: '88', name: 'Pintura Mate', price: '150000.00', currency: 'COP', url: 'https://tienda.co/p/88', image: 'https://tienda.co/88.jpg' }] }] });
        const qz: WidgetCfg = {
            id: 'wg_q',
            kind: 'quiz',
            slot: 'quiz',
            content: { title: '¿Qué pintura necesitas?' },
            quiz: {
                questions: [
                    { id: 'q1', text: '¿Dónde vas a pintar?', options: [{ key: 'int', label: 'Interior', next: 'q2' }, { key: 'ext', label: 'Exterior', next: 'q3' }] },
                    { id: 'q2', text: '¿Qué acabado?', options: [{ key: 'mate', label: 'Mate' }] },
                    { id: 'q3', text: '¿Clima?', options: [{ key: 'lluvia', label: 'Lluvioso' }] },
                ],
            },
        };
        const slot = document.createElement('div');
        document.body.append(slot);
        const x = await ctx([qz]);
        await import('../widgets/quiz');
        renderer('quiz')(slot, x.live(qz), x, {});
        const root = slot.shadowRoot as ShadowRoot;
        expect(root.querySelector('h3')?.textContent).toBe('¿Dónde vas a pintar?');
        (Array.from(root.querySelectorAll('.qo button')).find((b) => b.textContent === 'Exterior') as HTMLButtonElement).click();
        expect(root.querySelector('h3')?.textContent).toBe('¿Clima?');
        (root.querySelector('.qo button') as HTMLButtonElement).click();
        await tick();
        expect(calls[0]?.body?.['answers']).toEqual({ q1: 'ext', q3: 'lluvia' });
        expect(root.querySelector('.pc .pn')?.textContent).toBe('Pintura Mate');
        expect(root.querySelector('.pc img')?.getAttribute('loading')).toBe('lazy');
    });

    it('quiz con barra de progreso, opciones con imagen y el resultado en rejilla (W12)', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, { ok: true, message: 'Tu acabado ideal', products: [{ id: '88', name: 'Pintura Mate', price: '150000.00', currency: 'COP', url: 'https://tienda.co/p/88' }] }] });
        const qz: WidgetCfg = {
            id: 'wg_q2',
            kind: 'quiz',
            slot: 'quiz',
            content: { title: 'Tu pintura' },
            quiz: {
                questions: [
                    {
                        id: 'q1',
                        text: '¿Dónde vas a pintar?',
                        options: [
                            { key: 'int', label: 'Interior', next: 'q2', image: 'https://tienda.co/int.jpg' },
                            { key: 'ext', label: 'Exterior', next: 'end', image: 'javascript:alert(1)' },
                        ],
                    },
                    { id: 'q2', text: '¿Qué acabado?', options: [{ key: 'mate', label: 'Mate' }, { key: 'brillo', label: 'Brillante', next: 'q1' }] },
                    { id: 'q3', text: '¿Clima?', options: [{ key: 'lluvia', label: 'Lluvioso' }] },
                ],
            },
        };
        const slot = document.createElement('div');
        document.body.append(slot);
        const x = await ctx([qz]);
        await import('../widgets/quiz');
        renderer('quiz')(slot, x.live(qz), x, {});
        const root = slot.shadowRoot as ShadowRoot;
        // El camino más largo: q1 → q2 → q3 (un salto hacia atrás no cuenta dos veces).
        const bar = root.querySelector('[role=progressbar]') as HTMLElement;
        expect(bar.getAttribute('aria-label')).toBe('Pregunta 1 de 3');
        expect(bar.getAttribute('aria-valuenow')).toBe('1');
        expect((bar.firstElementChild as HTMLElement).style.width).toBe('33%');
        // Con imagen, las opciones van en tarjetas; solo las URL http(s).
        expect(root.querySelector('.qo')?.classList.contains('qi')).toBe(true);
        const imgs = root.querySelectorAll('.qo img');
        expect(imgs).toHaveLength(1);
        expect(imgs[0]?.getAttribute('src')).toBe('https://tienda.co/int.jpg');
        expect(imgs[0]?.getAttribute('alt')).toBe('');
        (Array.from(root.querySelectorAll('.qo button')).find((b) => b.textContent === 'Interior') as HTMLButtonElement).click();
        expect(root.querySelector('[role=progressbar]')?.getAttribute('aria-label')).toBe('Pregunta 2 de 3');
        // Sin imágenes, la lista de siempre.
        expect(root.querySelector('.qo')?.classList.contains('qi')).toBe(false);
        (Array.from(root.querySelectorAll('.qo button')).find((b) => b.textContent === 'Mate') as HTMLButtonElement).click();
        expect(root.querySelector('[role=progressbar]')?.getAttribute('aria-label')).toBe('Pregunta 3 de 3');
        (root.querySelector('.qo button') as HTMLButtonElement).click();
        await tick();
        expect(root.querySelector('.qg .pg .pc .pn')?.textContent).toBe('Pintura Mate');
    });
});

describe('WhatsApp', () => {
    it('agrega el token de atribución y envía cta.clicked antes de abrir', async () => {
        const pushed = fakeTracker(true);
        const wa: WidgetCfg = { id: 'wg_wa', kind: 'wa_widget', wa: { number: '573001234567', text: 'Hola, quiero información', position: 'right' }, content: { cta: 'Escríbenos' } };
        const x = await ctx([wa], { waRef: { enabled: false, widgets: true, format: '{text} (ref: {token})', numbers: [] } });
        await import('../widgets/wa');
        renderer('wa_widget')(null, x.live(wa), x, {});
        const a = overlay('wa').querySelector('a') as HTMLAnchorElement;
        expect(a.getAttribute('aria-label')).toBe('Escríbenos');
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        const text = new URL(a.href).searchParams.get('text') ?? '';
        const m = text.match(/^Hola, quiero información \(ref: ([A-Z2-9]{5})\)$/);
        expect(m).not.toBeNull();
        const cta = pushed.find((c) => c[1] === 'cta.clicked');
        expect(cta?.[2]).toMatchObject({ kind: 'whatsapp', wa_ref: m?.[1] });
        expect(pushed.some((c) => c[0] === 'flush')).toBe(true);
    });
});

describe('encuesta ¿cómo nos conociste?', () => {
    it('se pinta en el slot, es accesible y envía la respuesta con el token del pedido', async () => {
        const calls = hubFetch({ '/answers': () => [202, { ok: true }] });
        const pushed = fakeTracker(true);
        W['igrOrder'] = { orderId: '1234', token: 'eyJvcmRlciI6IjEyMzQifQ.' + 'b'.repeat(64) };
        const sv = { id: 'sv_01', kind: 'hdyhau_survey', slot: 'thankyou', title: 'Una pregunta rápida', question: '¿Cómo nos conociste?', options: [{ key: 'instagram', label: 'Instagram' }, { key: 'google', label: 'Google' }], allow_other: true, other_label: 'Otro', thanks: '¡Gracias!' };
        document.body.innerHTML = '<div data-igr-slot="thankyou"></div>';
        const x = await ctx();
        await import('../widgets/survey');
        const slot = document.querySelector('[data-igr-slot]') as HTMLElement;
        renderer('thankyou')(slot, null, x, { widget: sv });
        const root = slot.shadowRoot as ShadowRoot;
        const radios = root.querySelectorAll('input[type=radio]');
        expect(radios).toHaveLength(3);
        for (const r of radios) expect(root.querySelector('label[for="' + r.id + '"]')).not.toBeNull();
        expect(root.querySelector('legend')?.textContent).toBe('¿Cómo nos conociste?');
        (radios[0] as HTMLInputElement).click();
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();
        expect(calls[0]?.url.href).toBe(BASE + 'surveys/sv_01/answers');
        expect(calls[0]?.body).toMatchObject({ answer: 'instagram', other: null, order_token: (W['igrOrder'] as { token: string }).token });
        expect(root.textContent).toContain('¡Gracias!');
        expect(localStorage.getItem('_igr_sv_1234')).toBe('1');
        expect(tracked(pushed)).toEqual(['widget.shown', 'widget.submitted']);
    });
});

describe('invitar a referir en la página de gracias (0.34.0, W7)', () => {
    const token = 'eyJvcmRlciI6IjEyMzQifQ.' + 'c'.repeat(64);
    const link = { code: 'ANA7K2', link: 'https://tienda.co/?ref=ANA7K2', share_text: 'Te regalo 10% en Tienda: https://tienda.co/?ref=ANA7K2', friend_reward: '10% en su primera compra', referrer_reward: '500 puntos' };

    it('espera el pedido, muestra «Comparte por WhatsApp» con el enlace y cuenta el clic', async () => {
        let n = 0;
        const calls = hubFetch({ '/referral/order': (_u, body) => (body ? [202, { ok: true }] : ++n < 2 ? [202, { pending: true }] : [200, link]) });
        W['igrOrder'] = { orderId: '1234', token };
        document.body.innerHTML = '<div data-igr-slot="thankyou"></div>';
        const x = await ctx();
        const sv = await import('../widgets/survey');
        const slot = document.querySelector('[data-igr-slot]') as HTMLElement;
        const done = sv.invite(slot, { friend_reward: '10% en su primera compra', referrer_reward: '500 puntos' }, token, x, [5]);
        const root = slot.shadowRoot as ShadowRoot;
        const card = root.querySelector('.r') as HTMLElement;
        expect(card.getAttribute('aria-busy')).toBe('true');
        expect(root.textContent).toContain('Tu amigo recibe 10% en su primera compra y tú recibes 500 puntos cuando compre.');
        await done;
        expect(calls.filter((c) => !c.body).map((c) => c.url.searchParams.get('t'))).toEqual([token, token]);
        expect(calls[0]?.url.href.startsWith(BASE + 'referral/order?')).toBe(true);
        expect(card.getAttribute('aria-busy')).toBe('false');
        const wa = root.querySelector('a.w') as HTMLAnchorElement;
        expect(wa.textContent).toBe('Comparte por WhatsApp');
        expect(wa.getAttribute('href')).toBe('https://wa.me/?text=' + encodeURIComponent(link.share_text));
        expect(wa.getAttribute('rel')).toBe('noopener noreferrer');
        wa.addEventListener('click', (e) => e.preventDefault());
        wa.click();
        await tick();
        expect(calls.at(-1)?.body).toEqual({ t: token, channel: 'whatsapp' });
    });

    it('se quita sin avisar si el pedido no llega, el token venció o el programa se apagó', async () => {
        for (const reply of [[202, { pending: true }], [401, { error: 'invalid_token' }], [404, { error: 'program_inactive' }]] as [number, unknown][]) {
            hubFetch({ '/referral/order': () => reply });
            document.body.innerHTML = '<div data-igr-slot="thankyou"></div>';
            const x = await ctx();
            const sv = await import('../widgets/survey');
            const slot = document.querySelector('[data-igr-slot]') as HTMLElement;
            await sv.invite(slot, { friend_reward: '10% en su primera compra' }, token, x, [1, 1]);
            expect(slot.shadowRoot?.querySelector('.r')).toBeNull();
        }
    });

    it('el runtime la pinta con o sin encuesta, solo en la página de gracias con el token del pedido', async () => {
        hubFetch({ '/referral/order': () => [200, link] });
        W['igrOrder'] = { orderId: '1234', token };
        document.body.innerHTML = '<div data-igr-slot="thankyou"></div>';
        const x = await ctx();
        await import('../widgets/survey');
        const slot = document.querySelector('[data-igr-slot]') as HTMLElement;
        renderer('thankyou')(slot, null, x, { widget: undefined, referral: { friend_reward: '10% en su primera compra', referrer_reward: '500 puntos' } });
        await tick();
        expect(slot.shadowRoot?.querySelector('.r h2')?.textContent).toBe('¿Le cuentas a un amigo?');
        expect(slot.shadowRoot?.querySelector('fieldset')).toBeNull();
        // Sin el token del pedido no hay a quién invitar.
        W['igrOrder'] = { orderId: '1234' };
        document.body.innerHTML = '<div data-igr-slot="thankyou"></div>';
        const other = document.querySelector('[data-igr-slot]') as HTMLElement;
        renderer('thankyou')(other, null, x, { referral: { friend_reward: '10%' } });
        expect(other.shadowRoot).toBeNull();
    });
});

describe('píxeles del modo completo', () => {
    it('dispara PageView y Purchase con el mismo event_id de Imagina Growth', async () => {
        let listener: ((e: unknown) => void) | undefined;
        W['igr'] = { on: (fn: (e: unknown) => void) => (listener = fn), consent: () => ({ marketing: true }) };
        W['igrConfig'] = { pixels: { meta: '123456789012345', google: 'G-ABC123' } };
        W['igrOrder'] = { eventId: '0193a7b2-6c1e-5f3a-9a51-2f6d1c0e4b7a', orderId: '1234', value: '282000.00', currency: 'COP', paid: true };
        await import('../src/pixels');
        const fbq = W['fbq'] as { queue: unknown[][] };
        listener?.({ event: 'page.viewed', event_id: 'ev-1', properties: {} });
        const calls = fbq.queue.map((a) => Array.from(a));
        expect(calls[0]).toEqual(['init', '123456789012345']);
        expect(calls).toContainEqual(['track', 'Purchase', { value: 282000, currency: 'COP' }, { eventID: '0193a7b2-6c1e-5f3a-9a51-2f6d1c0e4b7a' }]);
        expect(calls).toContainEqual(['track', 'PageView', {}, { eventID: 'ev-1' }]);
        const gtagCalls = (W['dataLayer'] as IArguments[]).map((a) => Array.from(a));
        expect(gtagCalls).toContainEqual(['event', 'purchase', { transaction_id: '1234', value: 282000, currency: 'COP' }]);
        expect(document.head.querySelector('script[src*="fbevents.js"]')).not.toBeNull();
    });
});
