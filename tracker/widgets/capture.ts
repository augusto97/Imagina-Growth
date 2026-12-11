/*
 * Captación (igr-w-capture.js, M12): popup (centro, esquina o pantalla completa),
 * formulario incrustado, barra, teaser, dos pasos (correo y después WhatsApp, con
 * «No, gracias» en el segundo) y bienvenida de referido. Los diálogos llevan «No, gracias», «Recíbelo por WhatsApp» y
 * «Aplicar a mi carrito» (lib/popup.ts, 0.30.0).
 * La ruleta (igr-w-wheel.js) y el quiz (igr-w-quiz.js) van aparte.
 */
import { h, overlayHost, register, shadow } from './lib/dom';
import { FORM_CSS, capture, designVars, frame, sent, type Frame } from './lib/forms';
import { POPUP_CSS, extras } from './lib/popup';
import type { Ctx, Live } from './lib/types';

const CSS =
    // Barra: fondo y texto del tema (como la vista previa del panel) y el botón con el acento; todo legible (designVars).
    '.br{position:fixed;left:0;right:0;z-index:2147483000;background:var(--b);color:var(--t);padding:10px 52px 10px 16px;display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:center;box-shadow:0 1px 6px rgba(0,0,0,.15)}' +
    '.br.top{top:0}.br.bottom{bottom:0}.br p{margin:0}.br .x{top:50%;transform:translateY(-50%)}.br form{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.br .f{margin:0}.br .l{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}' +
    '.br button[type=submit],.br .go,.br .op{background:var(--a);color:var(--at);border:1px solid var(--a);text-decoration:none;border-radius:8px;padding:9px 16px;font-weight:600}.br .e{color:inherit}.br .op{display:none}' +
    // Celular: una sola línea (texto cortado, el botón y la X); el formulario se abre con el botón y el texto completo al tocarlo.
    '@media (max-width:600px){.br{flex-wrap:nowrap;justify-content:flex-start;gap:8px;padding:6px 44px 6px 12px;font-size:14px}.br>p{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    '.br .op,.br .go{display:inline-block;flex:none;padding:6px 12px}.br:not(.o) form{display:none}.br.o{flex-wrap:wrap}.br.o>p{white-space:normal}.br.o .op{display:none}.br.o form{flex:1 1 100%}.br .x{padding:6px 8px}}' +
    '.tz{position:fixed;bottom:16px;left:16px;z-index:2147482999;border-radius:999px;box-shadow:0 6px 20px rgba(0,0,0,.25)}.tz.right{left:auto;right:16px}' +
    POPUP_CSS;

/**
 * La barra de arriba no tapa el encabezado del sitio: empuja la página con un margen en `<html>` del alto de la barra
 * (debajo de la barra de administración de WordPress, si está) y corre lo que esté fijo o pegado arriba (el menú del
 * tema), con su alto al día (el formulario abierto en el celular, el mensaje final). Al cerrarla, todo vuelve.
 */
function pin(f: Frame): void {
    const bar = f.box;
    const de = document.documentElement;
    const st = de.style;
    const old = st.getPropertyValue('margin-top');
    const base = parseFloat(getComputedStyle(de).marginTop) || 0;
    bar.style.top = base + 'px';
    const moved: [HTMLElement, number, string][] = [];
    const seen: Element[] = [];
    for (const px of [8, innerWidth / 2, innerWidth - 8]) {
        for (const hit of document.elementsFromPoint?.(px, base + 2) ?? []) {
            for (let e: Element | null = hit; e && e !== document.body && e !== de && seen.indexOf(e) < 0; e = e.parentElement) {
                seen.push(e);
                const cs = getComputedStyle(e);
                const el = e as HTMLElement;
                // Un menú fijo o pegado arriba; nunca un widget ni algo que ocupa media pantalla (un fondo, un menú abierto).
                if ((cs.position === 'fixed' || cs.position === 'sticky') && cs.top !== 'auto' && e.tagName !== 'IGR-W' && el.offsetHeight < innerHeight / 2) {
                    moved.push([el, parseFloat(cs.top) || 0, el.style.getPropertyValue('top')]);
                    break;
                }
            }
        }
    }
    const apply = (): void => {
        const hgt = bar.offsetHeight;
        st.setProperty('margin-top', base + hgt + 'px', 'important');
        for (const [el, t] of moved) el.style.setProperty('top', t + hgt + 'px', 'important');
    };
    apply();
    const ro = typeof ResizeObserver === 'function' ? new ResizeObserver(apply) : null;
    ro?.observe(bar);
    const undo = (): void => {
        ro?.disconnect();
        if (old) st.setProperty('margin-top', old);
        else st.removeProperty('margin-top');
        for (const [el, , o] of moved) {
            if (o) el.style.setProperty('top', o);
            else el.style.removeProperty('top');
        }
    };
    // La X (su oyente ya está puesto) y Esc (llama a `f.close`).
    bar.querySelector('.x')?.addEventListener('click', undo);
    const close = f.close;
    f.close = (): void => {
        undo();
        close();
    };
}

function overlay(layout?: string): (host: HTMLElement | null, live: Live | null, x: Ctx) => void {
    return (_host, live, x) => {
        if (!live) return;
        capture(frame(live, x, layout ?? live.design.layout ?? 'center', null, CSS), live, x, { extras });
    };
}

register({
    popup: overlay(),
    referral_welcome: overlay(),
    two_step: overlay('center'),
    /** Formulario incrustado en un slot (embedded_form o dos pasos: los pasos van en `content.steps`). */
    form: (host, live, x) => {
        if (host && live) capture(frame(live, x, 'inline', host, CSS), live, x);
    },
    bar: (_host, live, x) => {
        if (!live) return;
        const f = frame(live, x, 'bar', null, CSS);
        const c = live.content;
        const box = f.box;
        if (c.fields?.length || c.steps?.length) {
            capture(f, live, x, { compact: true });
            // En el celular el formulario se abre con este botón (la barra queda en una línea).
            const op = h('button', { type: 'button', class: 'op' }, c.cta || 'Ver más');
            op.addEventListener('click', () => {
                box.classList.add('o');
                box.querySelector('input')?.focus();
            });
            box.querySelector('form')?.before(op);
        } else {
            const keep = Array.from(box.children);
            const go = c.url ? h('a', { class: 'go', href: c.url }, c.cta || 'Ver más') : null;
            go?.addEventListener('click', () => {
                sent(f, live, x);
            });
            box.replaceChildren(...keep, h('p', { id: box.getAttribute('data-title') ?? '' }, h('strong', null, c.title ?? ''), c.body ? ' ' + c.body : ''), go ?? '');
        }
        // Tocar el texto cortado lo muestra completo.
        box.addEventListener('click', (e) => {
            if (e.target instanceof Element && e.target.closest('p')) box.classList.add('o');
        });
        if (live.design.position !== 'bottom') pin(f);
    },
    teaser: (_host, live, x) => {
        if (!live) return;
        const host = overlayHost('teaser');
        const root = shadow(host, FORM_CSS + CSS);
        const pos = live.design.position === 'right' ? ' right' : '';
        // El botón con el acento de la marca y su texto legible.
        const tab = h('button', { type: 'button', class: 'tz' + pos, 'aria-haspopup': 'dialog', style: designVars(live.design) }, live.content.teaser || live.content.title || 'Ver oferta');
        root.append(tab);
        tab.addEventListener('click', () => {
            host.remove();
            capture(frame(live, x, live.design.layout ?? 'center', null, CSS), live, x, { extras });
        });
    },
});
