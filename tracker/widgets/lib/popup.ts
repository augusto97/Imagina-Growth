/*
 * Lo que convierte en el popup, el teaser y la ruleta (0.30.0, revisión de módulos W3 y W4): «Recíbelo por WhatsApp»,
 * «No, gracias» y «Aplicar a mi carrito». Lo cargan igr-w-capture.js e igr-w-wheel.js; el quiz no.
 */
import { applyButton } from './coupon';
import { h } from './dom';
import type { Extras, Frame } from './forms';
import type { Ctx, Live } from './types';

export const POPUP_CSS =
    '.no{display:block;margin:6px auto 0;padding:8px 12px;background:none;border:0;color:inherit;text-decoration:underline;font-size:14px}' +
    '.or{text-align:center;margin:10px 0 6px;font-size:13px}' +
    // Verde de WhatsApp con texto oscuro (9,7:1).
    '.wa{display:flex;align-items:center;justify-content:center;border-radius:8px;padding:12px 16px;background:#25d366;color:#0b141a;font-weight:700;text-decoration:none;text-align:center}' +
    '.ap{margin:0 0 8px}.ap button{width:100%}';

/** Alfabeto de los códigos de WhatsApp del hub (`WaCodes`): sin letras ni números que se confunden. */
const ABC = 'ACDEFGHJKMNPQRTUVWXY34679';

/** Código del toque: `W` + 7, el que va en «(ref: …)» del mensaje y el que el hub espera (`WidgetClaimCode`). */
export function claimCode(): string {
    const b = new Uint8Array(7);
    crypto.getRandomValues(b);
    let s = 'W';
    for (const n of b) s += ABC[n % 25];
    return s;
}

/** Avisa al hub del toque antes de abrir WhatsApp (sin esperar: `keepalive` aunque el celular cambie a la app). */
function register(x: Ctx, live: Live, code: string): void {
    try {
        void fetch(x.base + 'widgets/' + encodeURIComponent(live.id) + '/whatsapp', {
            method: 'POST',
            keepalive: true,
            credentials: 'omit',
            headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
            body: JSON.stringify({ code, anonymous_id: x.aid(), variant: live.variant, page_url: x.pageUrl(), referral_code: x.ref() || undefined }),
        }).catch(() => undefined);
    } catch {
        /* sin red */
    }
}

/**
 * «Recíbelo por WhatsApp» (W3): abre WhatsApp con el mensaje y el código; cuando la persona escribe, el hub le entrega
 * el cupón (o gira la ruleta) en el chat. Para la frecuencia cuenta como un cierre (0.84.0): si no envía el mensaje, el widget
 * le vuelve a salir; si lo envía, el hub ya la reconoce.
 */
function claim(f: Frame, live: Live, x: Ctx, show: (...n: Node[]) => void): Node[] {
    const c = live.content.claim;
    const num = c ? String(c.number || '').replace(/\D/g, '') : '';
    if (!c || num.length < 8) return [];
    const code = claimCode();
    // El botón y el mensaje los manda el hub (`PublicWidgetConfig`), con sus valores de fábrica.
    const label = c.label || 'WhatsApp';
    const text = (c.text ? c.text + ' ' : '') + '(ref: ' + code + ')';
    const href = 'https://wa.me/' + num + '?text=' + encodeURIComponent(text);
    const link = (t: string): HTMLAnchorElement => h('a', { class: 'wa', href, target: '_blank', rel: 'noopener' }, t);
    const a = link(label);
    a.addEventListener('click', () => {
        register(x, live, code);
        try {
            (window as unknown as { igr: { push: (...c: unknown[]) => number } }).igr.push(['track', 'cta.clicked', { kind: 'whatsapp', target: href.slice(0, 2048), label: label.slice(0, 300), wa_ref: code }]);
        } catch {
            /* sin tracker */
        }
        f.submitted = true;
        x.mark(live, 'claim');
        x.track('widget.submitted', live);
        show(h('div', { class: 'ok', role: 'status', tabindex: '-1' }, h('p', null, 'Abrimos WhatsApp: envía el mensaje que preparamos y te llega tu ' + (live.kind === 'spin_wheel' ? 'premio' : 'cupón') + ' al instante.'), link('Abrir WhatsApp')));
    });
    return [h('p', { class: 'or' }, 'o'), a];
}

/** «No, gracias» (W4): cierra como la X (cuenta el cierre para la frecuencia). Solo en el diálogo. */
function decline(f: Frame, live: Live): Node[] {
    const t = live.content.decline;
    if (!t || !f.box.classList.contains('dl')) return [];
    const b = h('button', { type: 'button', class: 'no' }, t);
    b.addEventListener('click', () => f.close());
    return [b];
}

/** Lo del popup, el teaser y la ruleta para `capture()`. */
export const extras: Extras = {
    first: (f, live, x, show) => [...claim(f, live, x, show), ...decline(f, live)],
    coupon: (code) => (__WEB__ ? null : applyButton(code, 'Aplicar a mi carrito')), // solo WooCommerce tiene la API del carrito
};
