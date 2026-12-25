/*
 * Formularios de captación compartidos por igr-w-capture.js, igr-w-wheel.js e igr-w-quiz.js (M12):
 * contenedor (modal, esquina, barra o slot) accesible, campos con etiqueta, casillas
 * de consentimiento sin marcar con el texto y la versión del hub, envío y mensaje final.
 */
import { copyButton, h, loc, overlayHost, place, shadow, uid, type Placed } from './dom';
import type { ConsentText, Coupon, Ctx, Design, Field, Live, Res, Step, SubmitResult } from './types';

export const FORM_CSS =
    '.bd{position:fixed;inset:0;z-index:2147483000;background:var(--ov,rgba(17,24,39,.55));display:flex;align-items:center;justify-content:center;padding:16px}' +
    '.dl,.in{position:relative;background:var(--b);color:var(--t);border-radius:var(--r,14px);padding:24px;font-family:var(--ff,inherit)}h2,h2+p{text-align:var(--ta,start)}' +
    '.dl{width:100%;max-width:var(--w,440px);max-height:calc(100vh - 32px);overflow:auto;box-shadow:var(--sh,0 20px 50px rgba(0,0,0,.3));border-top:var(--bt,0)}.dl:focus{outline:0}' +
    '.fs{padding:0}.fs .dl{max-width:none;max-height:none;height:100%;border-radius:0;display:flex;flex-direction:column;justify-content:center;align-items:center}.fs .dl>*{width:100%;max-width:480px}' +
    '.cn{position:fixed;right:16px;bottom:16px;z-index:2147483000;width:calc(100% - 32px);max-width:360px}.cn .dl{padding:20px}' +
    '.in{border:1px solid #e5e7eb;border-top:var(--bt,1px solid #e5e7eb)}.f input{border-radius:var(--ir,8px)}.x{position:absolute;top:6px;right:6px;z-index:2;background:var(--b);border:0;border-radius:999px;color:var(--t);font-size:24px;line-height:1;padding:6px 10px}' +
    '.f{margin:0 0 12px}.l{display:block;font-weight:600;font-size:14px;margin-bottom:4px}.ck{display:flex;gap:8px;align-items:flex-start;font-size:13px;margin:0 0 10px}.ck input{margin-top:3px}' +
    '.ac{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px}.ok{text-align:center}.cp{display:flex;gap:8px;align-items:center;justify-content:space-between;border:2px dashed var(--a);border-radius:8px;padding:8px 12px;margin:12px 0}' +
    '.cp strong{font-size:20px;letter-spacing:1px}.sm{font-size:13px;opacity:.8}' +
    // W2 y W4 (0.30.0): el botón principal ancho y siempre a la vista (pegado abajo si el formulario no cabe).
    '.dl .ac{position:sticky;bottom:-1px;z-index:1;background:var(--b);padding:8px 0 2px}.dl .ac [type=submit],.in .ac [type=submit]{flex:1 1 100%;padding:12px 16px;font-size:16px;font-weight:var(--fw,700);border-radius:var(--br,8px);text-transform:var(--tt,none)}' +
    // La imagen arriba (`image_top`), al lado en el diálogo del escritorio (`image_left`) y pequeña arriba en el celular; en una pantalla baja no va.
    '.im{display:block;width:100%;max-height:220px;object-fit:cover;border-radius:8px;margin:0 0 12px}' +
    '.dl.il{display:grid;grid-template-columns:2fr 3fr;max-width:var(--wi,720px);padding:0}.il>.im{height:100%;max-height:none;margin:0;border-radius:var(--r,14px) 0 0 var(--r,14px)}.bdy{padding:24px;min-width:0}' +
    '@media (max-height:560px){.im{display:none}}' +
    // Celular: hoja que sube desde abajo, sin tapar la barra del sistema.
    '@media (max-width:600px){.bd:not(.fs){align-items:flex-end;padding:0}.bd:not(.fs) .dl,.cn .dl{max-width:none;max-height:92dvh;border-radius:18px 18px 0 0;padding-bottom:calc(24px + env(safe-area-inset-bottom))}' +
    '.cn{right:0;bottom:0;width:100%;max-width:none}.dl.il{display:block;padding:0 0 env(safe-area-inset-bottom)}.im,.il>.im{height:140px;max-height:140px;border-radius:18px 18px 0 0}.dl:not(.il) .im{border-radius:8px}}' +
    '@media (prefers-reduced-motion:no-preference){.dl{animation:igri .2s ease-out}@keyframes igri{from{opacity:0;transform:translateY(8px)}}' +
    '@media (max-width:600px){.bd:not(.fs) .dl{animation-name:igru}@keyframes igru{from{transform:translateY(100%)}}}}';

export interface Frame {
    root: ShadowRoot;
    box: HTMLElement;
    close: () => void;
    submitted: boolean;
    /** Se quedó sin su cupón: al cerrar, el widget le vuelve a salir (0.84.0). */
    again?: boolean;
    /** Cómo lo encuentra el runtime cuando la web pasa a otra página sin recargar (0.95.0). */
    placed?: Placed;
}

/**
 * Variables del diseño del widget: fondo, texto, acento y el texto sobre el acento (`accent_text`: el texto de los
 * botones). El hub ya los manda legibles (4,5:1, `PublicWidgetConfig::design`). Con un estilo de diseño (0.34.0, W11)
 * suma sus variables: la forma del cuadro, del botón y de los campos (FORM_CSS las usa con la forma clásica de respaldo).
 */
export function designVars(d: Design): string {
    let s = (d.bg ? '--b:' + d.bg + ';' : '') + (d.text ? '--t:' + d.text + ';' : '') + (d.accent ? '--a:' + d.accent + ';' : '') + (d.accent_text ? '--at:' + d.accent_text + ';' : '');
    // El estilo de diseño (0.34.0, W11): variables fijas del hub, nunca texto del cliente.
    for (const k in d.vars) if (k.startsWith('--')) s += k + ':' + d.vars[k] + ';';
    return s;
}

/**
 * Contenedor del widget: modal (centro o pantalla completa), esquina, barra o incrustado en un slot. El de esquina toma el
 * cursor solo si lo pidió la persona (`asked`): si salió solo, se quedaba con lo que estaba escribiendo (0.84.0).
 */
export function frame(live: Live, x: Ctx, layout: string, slot: HTMLElement | null, css = '', asked?: unknown): Frame {
    const host = slot || overlayHost(live.kind);
    const root = shadow(host, FORM_CSS + css);
    const d = live.design;
    const vars = designVars(d);
    const title = uid('t');
    const prev = document.activeElement as HTMLElement | null;
    const modal = layout === 'center' || layout === 'fullscreen';
    let box: HTMLElement;
    const f: Frame = { root, box: h('div'), close: () => undefined, submitted: false };
    if (__WEB__ && !slot) f.placed = place(live.id, host);
    f.close = (): void => {
        if (slot) return;
        const back = modal || document.activeElement === host;
        host.remove();
        x.mark(live, 'close');
        if (f.again) x.mark(live, 'again');
        if (!f.submitted) x.track('widget.closed', live);
        // Donde estaba, sin mover la página.
        if (back) prev?.focus?.({ preventScroll: true });
    };
    const closer = (): HTMLButtonElement => {
        const b = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
        b.addEventListener('click', f.close);
        return b;
    };
    if (slot) {
        box = h('section', { class: 'in', style: vars, 'aria-labelledby': title });
        root.append(box);
    } else if (layout === 'bar') {
        box = h('div', { class: 'br ' + (d.position === 'bottom' ? 'bottom' : 'top'), role: 'region', 'aria-labelledby': title, style: vars });
        root.append(box);
        box.append(closer());
    } else {
        box = h('div', { class: 'dl', role: 'dialog', 'aria-modal': modal ? 'true' : 'false', 'aria-labelledby': title, tabindex: '-1', style: vars });
        // El fondo oscuro también lleva las variables: `--ov` (0.59.0) se lee en `.bd`, que envuelve al cuadro.
        const wrap = modal ? h('div', { class: 'bd' + (layout === 'fullscreen' ? ' fs' : ''), style: vars }, box) : h('div', { class: 'cn' }, box);
        if (modal) wrap.addEventListener('click', (e) => e.target === wrap && f.close());
        root.append(wrap);
        box.append(closer());
        if (modal || asked) setTimeout(() => box.focus(), 0);
    }
    root.addEventListener('keydown', (ev) => {
        const e = ev as KeyboardEvent;
        if (e.key === 'Escape' && !slot) f.close();
        if (e.key !== 'Tab' || !modal) return;
        const els = Array.from(box.querySelectorAll<HTMLElement>('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled])'));
        const first = els[0];
        const last = els[els.length - 1];
        const active = root.activeElement;
        if (e.shiftKey && (active === first || active === box)) {
            e.preventDefault();
            last?.focus();
        } else if (!e.shiftKey && active === last) {
            e.preventDefault();
            first?.focus();
        }
    });
    box.setAttribute('data-title', title);
    f.box = box;
    return f;
}

/** Imagen, título y texto del widget. */
export function head(f: Frame, title?: string, body?: string, image?: string | null): Node[] {
    const id = f.box.getAttribute('data-title') || uid('t');
    return [image ? h('img', { class: 'im', src: image, alt: '' }) : null, h('h2', { id }, title || ''), body ? h('p', null, body) : null].filter(Boolean) as Node[];
}

/** La imagen del primer paso según `image_layout` (W2): ninguna con `text_only`; sin el dato (un hub de antes), arriba. */
function picture(live: Live): string | null {
    return live.design.image_layout === 'text_only' ? null : live.content.image || live.design.image || null;
}

function fieldInput(fd: Field, id: string, err: string): HTMLElement {
    const type = fd.type || 'text';
    const common = { id, name: fd.key, required: !!fd.required, 'aria-required': fd.required ? 'true' : null, 'aria-describedby': err, placeholder: fd.placeholder || null };
    if (type === 'select') {
        return h('select', common, h('option', { value: '' }, 'Elige una opción'), ...(fd.options || []).map((o) => h('option', { value: o.key }, o.label)));
    }
    const auto: Record<string, string> = { email: 'email', tel: 'tel', phone: 'tel', first_name: 'given-name', last_name: 'family-name', name: 'name', birthday: 'bday' };
    return h('input', { ...common, type: type === 'phone' ? 'tel' : type, inputmode: type === 'tel' || type === 'phone' ? 'tel' : null, autocomplete: auto[fd.key] || auto[type] || null, maxlength: 200 });
}

/** Valida en el navegador; el hub vuelve a validar. */
function invalid(fd: Field, v: string): string | null {
    if (!v) return fd.required ? 'Este dato es obligatorio.' : null;
    const t = fd.type || '';
    if ((t === 'email' || fd.key === 'email') && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(v)) return 'Escribe un correo válido.';
    if ((t === 'tel' || t === 'phone' || fd.key === 'phone') && v.replace(/\D/g, '').length < 7) return 'Escribe un número válido.';
    return null;
}

function fmtDate(iso?: string | null): string {
    if (!iso) return '';
    // «2026-12-01» es la fecha en la hora de la tienda: a mediodía para que no cambie de día con la zona.
    const d = new Date(iso.length === 10 ? iso + 'T12:00' : iso);
    // «15 de diciembre»; el año solo si no es este.
    return isNaN(d.getTime()) ? '' : d.toLocaleDateString(loc(), { day: 'numeric', month: 'long', year: d.getFullYear() === new Date().getFullYear() ? undefined : 'numeric' });
}

/**
 * Vencimiento del cupón (W4): con 48 horas o menos, una cuenta regresiva que se detiene al salir de la página (el
 * lector de pantalla oye la fecha una vez, no cada segundo); si no, «Vence el 15 de diciembre».
 */
function expiry(c?: Coupon): HTMLElement | null {
    const date = fmtDate(c && c.expires_at);
    const left = (c && c.expires_in) || 0;
    if (left <= 0 || left > 172800) return date ? h('p', { class: 'sm' }, 'Vence el ' + date + '.') : null;
    const end = Date.now() + left * 1000;
    const t = h('span', { 'aria-hidden': 'true' });
    const tick = (): void => {
        const s = Math.max(0, Math.round((end - Date.now()) / 1000));
        t.textContent = 'Vence en ' + (s >= 3600 ? Math.floor(s / 3600) + ' h ' : '') + Math.floor((s % 3600) / 60) + ' min ' + (s % 60) + ' s';
        if (s > 0 && (t.isConnected || !t.dataset['on'])) setTimeout(tick, 1000);
        t.dataset['on'] = '1';
    };
    tick();
    return h('p', { class: 'sm' }, t, date ? h('span', { class: 'sr' }, 'Vence el ' + date + '.') : '');
}

/** Lo que agregan el popup, el teaser y la ruleta (lib/popup.ts) sin que lo cargue el quiz. */
export interface Extras {
    /** Debajo del formulario del primer paso; `show` reemplaza el paso (deja el título y la X). */
    first?: (f: Frame, live: Live, x: Ctx, show: (...n: Node[]) => void) => Node[];
    /** Junto al cupón: «Aplicar a mi carrito». */
    coupon?: (code: string) => Node | null;
}

/** Mensaje final: cupón con «Copiar» y productos del quiz (el hub ya pide confirmar el correo en `message` con doble opt-in). */
export function success(live: Live, x: Ctx, res: SubmitResult, products?: (res: SubmitResult) => Node | null, more?: Extras['coupon']): HTMLElement {
    const code = res.coupon?.code || '';
    const msg = res.message || (live.content.success || '¡Listo! Ya quedaste registrado.').replace(/\{\{\s*codigo\s*\}\}/g, code);
    const rc = res.referral_coupon?.code || '';
    return h(
        'div',
        { class: 'ok', role: 'status', tabindex: '-1' },
        res.prize ? h('h3', null, res.prize.label) : null,
        h('p', null, msg),
        code ? h('div', { class: 'cp' }, h('strong', null, code), copyButton(code)) : null,
        code && more ? more(code) : null,
        res.coupon?.description ? h('p', { class: 'sm' }, res.coupon.description) : null,
        code ? expiry(res.coupon) : null,
        rc ? h('div', { class: 'cp' }, h('span', null, 'Regalo de tu amigo:'), h('strong', null, rc), copyButton(rc)) : null,
        products ? products(res) : null,
    );
}

interface FormOpts {
    step: number;
    fields: Field[];
    consents: ConsentText[];
    cta?: string;
    answers?: Record<string, string>;
    compact?: boolean;
    /** Botón para saltarse este paso (`steps[].no`). */
    no?: string;
    skip?: () => void;
    done: (res: SubmitResult) => void;
}

/** Formulario: campos con etiqueta, casillas de consentimiento sin marcar y envío al hub. */
export function form(live: Live, x: Ctx, o: FormOpts): HTMLFormElement {
    const el = h('form', { novalidate: true });
    const inputs: { fd: Field; input: HTMLInputElement | HTMLSelectElement; err: HTMLElement }[] = [];
    for (const fd of o.fields) {
        const id = uid('f');
        const errId = id + 'e';
        const input = fieldInput(fd, id, errId) as HTMLInputElement | HTMLSelectElement;
        const err = h('span', { id: errId, class: 'e', hidden: true });
        inputs.push({ fd, input, err });
        el.append(h('div', { class: 'f' }, h('label', { for: id, class: 'l' }, fd.label ?? fd.key), input, err));
    }
    const boxes = o.consents.map((c) => {
        const cb = h('input', { type: 'checkbox', name: 'consent_' + c.channel, value: '1', 'data-version': c.version || null });
        el.append(h('label', { class: 'ck' }, cb, h('span', null, c.label)));
        return { c, cb };
    });
    const alert = h('p', { class: 'e', role: 'alert' });
    const btn = h('button', { type: 'submit' }, o.cta || 'Enviar');
    const skip = o.no && o.skip ? h('button', { type: 'button', class: 's' }, o.no) : '';
    if (skip) skip.onclick = o.skip as () => void;
    el.append(alert, h('div', { class: 'ac' }, btn, skip));
    el.addEventListener('submit', (ev) => {
        ev.preventDefault();
        alert.textContent = '';
        const fields: Record<string, string> = {};
        let bad: HTMLElement | null = null;
        for (const { fd, input, err } of inputs) {
            const v = input.value.trim();
            const msg = invalid(fd, v);
            err.hidden = !msg;
            err.textContent = msg || '';
            input.setAttribute('aria-invalid', msg ? 'true' : 'false');
            if (msg && !bad) bad = input;
            if (v) fields[fd.key] = v.slice(0, 200);
        }
        if (bad) {
            bad.focus();
            return;
        }
        const consents: Record<string, boolean> = {};
        for (const { c, cb } of boxes) consents[c.channel] = cb.checked;
        btn.disabled = true;
        void send(live, x, { step: o.step, fields, consents, answers: o.answers }).then((r) => {
            btn.disabled = false;
            const d = r.data || {};
            if (r.status === 200 && d.ok !== false) {
                o.done(d);
                return;
            }
            if (r.status === 422 && d.errors) {
                for (const { fd, input, err } of inputs) {
                    const e = d.errors[fd.key] || d.errors['fields.' + fd.key];
                    if (e) {
                        err.hidden = false;
                        err.textContent = Array.isArray(e) ? String(e[0]) : String(e);
                        input.setAttribute('aria-invalid', 'true');
                    }
                }
            }
            const m = typeof d.error === 'object' ? d.error?.message : undefined;
            alert.textContent =
                d.message || m || (r.status === 409 ? 'Ya recibiste este beneficio.' : r.status === 422 ? 'Revisa los datos e inténtalo de nuevo.' : r.status === 429 ? 'Demasiados intentos. Espera un momento.' : 'No pudimos enviar tus datos. Inténtalo de nuevo.');
        });
    });
    return el;
}

/** Ya envió: cuenta para la frecuencia, emite `widget.submitted` y cerrar ya no es un cierre. */
export function sent(f: Frame, live: Live, x: Ctx): void {
    f.submitted = true;
    x.mark(live, 'submit');
    x.track('widget.submitted', live);
}

/** POST del envío al hub con la variante, la página y el código de referido. */
export function send(live: Live, x: Ctx, b: Record<string, unknown>): Promise<Res<SubmitResult>> {
    return x.post<SubmitResult>('widgets/' + encodeURIComponent(live.id) + '/submit', { anonymous_id: x.aid(), variant: live.variant, page_url: x.pageUrl(), ...b, referral_code: x.ref() || undefined });
}

/** Pasos del formulario (`content.steps` o uno solo con los campos del widget). */
export function steps(live: Live): Step[] {
    const c = live.content;
    const own = (c.steps || []).filter((s) => s && (s.fields?.length || s.consents?.length));
    return own.length ? own : [{ title: c.title, body: c.body, fields: c.fields || [], consents: c.consents || [], cta: c.cta }];
}

/** Captura con uno o varios pasos y el mensaje final. */
export function capture(
    f: Frame,
    live: Live,
    x: Ctx,
    opts: { into?: HTMLElement; compact?: boolean; answers?: Record<string, string>; products?: (res: SubmitResult) => Node | null; after?: (res: SubmitResult, show: () => void) => void; extras?: Extras } = {},
): void {
    const all = steps(live);
    const into = opts.into || f.box;
    let got: SubmitResult = {};
    const keep = Array.from(into.children).filter((n) => n.classList.contains('x'));
    // El título se queda: el diálogo conserva su nombre accesible.
    const title = (): Node[] => {
        const tid = f.box.getAttribute('data-title') || '';
        const t = live.content.title;
        return t ? [opts.compact ? h('p', { id: tid }, h('strong', null, t)) : h('h2', { id: tid }, t)] : [];
    };
    const show = (...n: Node[]): void => {
        f.box.classList.remove('il');
        into.replaceChildren(...keep, ...title(), ...n);
    };
    const end = (): void => {
        const p = got.coupon ? undefined : got.pending;
        let out = false;
        const fin = (): void => {
            out = true;
            show(success(live, x, got, opts.products, opts.extras && opts.extras.coupon));
            (into.querySelector('[role=status]') as HTMLElement | null)?.focus?.();
        };
        // Con su cupón, o si le llega por WhatsApp o correo, cuenta como enviado; si no, le vuelve a salir (0.84.0).
        const settle = (ok: unknown): void => x.mark(live, (f.again = !ok) ? 'again' : 'submit');
        // La tienda no alcanzó a crearlo: se pregunta unos segundos más mientras la persona siga ahí.
        const ask = (n: number): void =>
            void setTimeout(() => {
                if (!p || !into.isConnected) return;
                void x.get<SubmitResult & { status?: string }>('coupons/' + p.coupon).then(({ data: d }) => {
                    const ok = d.status === 'ready';
                    if (ok || d.status === 'failed') {
                        got = { ...got, ...(ok ? d : { message: 'No pudimos crear tu cupón. Inténtalo de nuevo más tarde.' }) };
                        settle(ok);
                        if (out) fin();
                    } else if (n) ask(n - 1);
                });
            }, 2e3);
        f.submitted = true;
        settle(p ? p.sent_by : !got.retry);
        x.track('widget.submitted', live);
        if (p) ask(4);
        if (opts.after) opts.after(got, fin);
        else fin();
    };
    const render = (i: number): void => {
        const s = all[i] as Step;
        const nodes: Node[] = [];
        const img = i === 0 && !opts.compact ? picture(live) : null;
        // Imagen al lado (W2): solo en el diálogo; en la ruleta y en un espacio de la página va arriba.
        const side = !!img && live.design.image_layout === 'image_left' && into === f.box && f.box.matches('.bd>*');
        if (!opts.compact) nodes.push(...head(f, i === 0 ? live.content.title : s.title ?? live.content.title, i === 0 ? live.content.body : s.body, side ? null : img));
        else if (live.content.title) nodes.push(h('p', { id: f.box.getAttribute('data-title') || '' }, h('strong', null, live.content.title), live.content.body ? ' ' + live.content.body : ''));
        nodes.push(
            form(live, x, {
                step: i + 1,
                fields: s.fields || [],
                consents: s.consents || [],
                cta: s.cta || live.content.cta,
                answers: opts.answers,
                // Saltarse un paso posterior muestra el resultado de los anteriores (p. ej. el cupón del correo).
                no: i > 0 ? s.no : undefined,
                skip: end,
                done: (res) => {
                    got = { ...got, ...res, coupon: res.coupon || got.coupon, referral_coupon: res.referral_coupon || got.referral_coupon };
                    if (i + 1 < all.length) render(i + 1);
                    else end();
                },
            }),
        );
        const ex = opts.extras;
        if (i === 0 && !opts.compact && ex && ex.first) nodes.push(...ex.first(f, live, x, show));
        if (live.content.footer && !opts.compact) nodes.push(h('p', { class: 'sm' }, live.content.footer));
        f.box.classList.toggle('il', side);
        into.replaceChildren(...keep, ...(side ? [h('img', { class: 'im', src: img as string, alt: '' }), h('div', { class: 'bdy' }, ...nodes)] : nodes));
    };
    render(0);
}
