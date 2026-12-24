/*
 * Captación (igr-w-capture.js, M12): popup (centro, esquina o pantalla completa),
 * formulario incrustado, barra, teaser, dos pasos (correo y después WhatsApp, con
 * «No, gracias» en el segundo) y bienvenida de referido. Los diálogos llevan «No, gracias», «Recíbelo por WhatsApp» y
 * «Aplicar a mi carrito» (lib/popup.ts, 0.30.0).
 * La ruleta (igr-w-wheel.js) y el quiz (igr-w-quiz.js) van aparte.
 */
import { h, linkUrl, overlayHost, place, register, shadow } from './lib/dom';
import { FORM_CSS, capture, designVars, frame, sent, type Frame } from './lib/forms';
import { low, pin } from './lib/pin';
import { POPUP_CSS, extras } from './lib/popup';
import type { Renderer } from './lib/types';

const CSS =
    // Barra: fondo y texto del tema (como la vista previa del panel) y el botón con el acento; todo legible (designVars).
    '.br{position:fixed;left:0;right:0;z-index:2147483000;background:var(--b);color:var(--t);padding:10px 52px 10px 16px;display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:center;box-shadow:0 1px 6px rgba(0,0,0,.15)}' +
    '.br.top{top:0}.br.bottom{bottom:0}.br p{margin:0}.br .x{top:50%;transform:translateY(-50%)}.br form{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.br .f{margin:0}.br .l{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}' +
    '.br button[type=submit],.br .go,.br .op{background:var(--a);color:var(--at);border:1px solid var(--a);text-decoration:none;border-radius:8px;padding:9px 16px;font-weight:600}.br .e{color:inherit}.br .op{display:none}' +
    // Celular: una sola línea (texto cortado, el botón y la X); el formulario se abre con el botón y el texto completo al tocarlo.
    '@media (max-width:600px){.br{flex-wrap:nowrap;justify-content:flex-start;gap:8px;padding:6px 44px 6px 12px;font-size:14px}.br>p{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    '.br .op,.br .go{display:inline-block;flex:none;padding:6px 12px}.br:not(.o) form{display:none}.br.o{flex-wrap:wrap}.br.o>p{white-space:normal}.br.o .op{display:none}.br.o form{flex:1 1 100%}.br .x{padding:6px 8px}}' +
    '.tz{position:fixed;bottom:calc(16px + var(--igb,0px) + var(--igs,0px));left:16px;z-index:2147482998;border-radius:999px;box-shadow:0 6px 20px rgba(0,0,0,.25)}.tz.right{left:auto;right:16px}' +
    POPUP_CSS;

/** La barra de arriba empuja la página (lib/pin.ts); la X y Esc (`f.close`) la devuelven. */
function pinFrame(f: Frame): void {
    let undo = pin(f.box);
    if (__WEB__ && f.placed) {
        // La página nueva puede traer otro encabezado: se corre el que haya.
        f.placed.turn = (on) => {
            undo();
            if (on) undo = pin(f.box);
        };
    }
    // La X (su oyente ya está puesto) y Esc (llama a `f.close`).
    f.box.querySelector('.x')?.addEventListener('click', __WEB__ ? () => undo() : undo);
    const close = f.close;
    f.close = (): void => {
        undo();
        close();
    };
}

function overlay(layout?: string): Renderer {
    return (_host, live, x, c) => {
        if (live) capture(frame(live, x, layout || live.design.layout || 'center', null, CSS, c['asked']), live, x, { extras });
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
            const url = linkUrl(c.url);
            const go = url ? h('a', { class: 'go', href: url }, c.cta || 'Ver más') : null;
            go?.addEventListener('click', () => {
                sent(f, live, x);
            });
            box.replaceChildren(...keep, h('p', { id: box.getAttribute('data-title') || '' }, h('strong', null, c.title || ''), c.body ? ' ' + c.body : ''), go || '');
        }
        // Tocar el texto cortado lo muestra completo.
        box.addEventListener('click', (e) => {
            if (e.target instanceof Element && e.target.closest('p')) box.classList.add('o');
        });
        if (live.design.position === 'bottom') low(box);
        else pinFrame(f);
    },
    teaser: (_host, live, x) => {
        if (!live) return;
        const host = overlayHost('teaser');
        if (__WEB__) place(live.id, host);
        const root = shadow(host, FORM_CSS + CSS);
        const pos = live.design.position === 'right' ? ' right' : '';
        // El botón con el acento de la marca y su texto legible.
        const tab = h('button', { type: 'button', class: 'tz' + pos, 'aria-haspopup': 'dialog', style: designVars(live.design) }, live.content.teaser || live.content.title || 'Ver oferta');
        root.append(tab);
        x.stack(4, tab);
        tab.addEventListener('click', () => {
            host.remove();
            capture(frame(live, x, live.design.layout || 'center', null, CSS, 1), live, x, { extras });
        });
    },
});
