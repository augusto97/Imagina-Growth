/*
 * Código de un solo uso por clic para afiliados (igr-aff.js, 0.56.0, plugin 0.1.19, api-connector.md §8.3). El plugin
 * lo encola en todas las páginas públicas solo con `aff` encendido, junto al tracker. Sin `?ref=` no hace nada. Con
 * `ref`, y si en esta sesión no se pidió ya el código de ese `ref` (`sessionStorage` `igr_aff`), pide
 * `POST /p/{clave}/affiliate/code {ref, aid}`, deja la cookie `igr_cpn` (la aplica `PendingCoupon` del plugin al agregar
 * al carrito o al abrir el carrito) y muestra un aviso corto y accesible. Respeta el consentimiento como el resto del
 * tracker: solo con consentimiento de analítica, que es cuando existe el `aid`; si llega después (el banner), lo
 * intenta con el siguiente evento del tracker. Una sola petición por página.
 */
interface AWin {
    igrConfig?: { widgetsUrl?: string };
    igr?: { consent?: () => { analytics?: boolean }; on?: (fn: () => void) => void };
}

export interface AffCode {
    code?: string;
    label?: string | null;
    name?: string | null;
    expires_at?: string | null;
}

const W = window as unknown as AWin;
const KEY = 'igr_aff';
const WEEK = 604800;
let asked = false;

/** `?ref=` de la URL con el formato del contrato, o null. */
export function refParam(href: string = location.href): string | null {
    const r = new URL(href).searchParams.get('ref');
    return r && /^[A-Za-z0-9_-]{3,32}$/.test(r) ? r : null;
}

/** «Tu descuento de Ana (10 % de descuento) ya está guardado: se aplica en el carrito». */
export function notice(d: AffCode): string {
    return 'Tu descuento' + (d.name ? ' de ' + d.name : '') + (d.label ? ' (' + d.label + ')' : '') + ' ya está guardado: se aplica en el carrito';
}

/**
 * Segundos de la cookie: hasta que vence el código, como mucho una semana (la de «Aplicar a mi carrito»).
 * El hub manda la fecha (`Y-m-d`) en la hora de la tienda y el cupón vale ese día completo.
 */
export function maxAge(expires?: string | null, now: number = Date.now()): number {
    const e = expires || '';
    const s = Math.floor((Date.parse(/^\d{4}-\d{2}-\d{2}$/.test(e) ? e + 'T23:59:59' : e) - now) / 1000);
    return s > 0 ? Math.min(s, WEEK) : WEEK;
}

function toast(text: string): void {
    const box = document.createElement('div');
    box.className = 'igr-aff';
    box.setAttribute('role', 'status');
    box.setAttribute('aria-live', 'polite');
    box.style.cssText =
        'position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483000;width:max-content;max-width:min(92vw,440px);display:flex;gap:12px;align-items:center;padding:12px 14px;border-radius:10px;background:#111827;color:#fff;font:14px/1.4 system-ui,sans-serif;box-shadow:0 6px 24px rgba(0,0,0,.25)';
    const span = document.createElement('span');
    const x = document.createElement('button');
    x.type = 'button';
    x.textContent = '×';
    x.setAttribute('aria-label', 'Cerrar');
    x.style.cssText = 'background:none;border:0;color:inherit;font-size:20px;line-height:1;cursor:pointer;padding:0 4px';
    const close = (): void => box.remove();
    x.addEventListener('click', close);
    box.append(span, x);
    document.body.append(box);
    // El texto entra después de que la región existe, para que el lector de pantalla lo anuncie.
    setTimeout(() => (span.textContent = text), 50);
    setTimeout(close, 15000);
}

function remember(r: string): void {
    try {
        sessionStorage.setItem(KEY, r);
    } catch {
        /* sin almacenamiento */
    }
}

export function run(): void {
    const r = refParam();
    const base = (W.igrConfig?.widgetsUrl || '').replace(/widgets\.json(\?.*)?$/, '');
    if (asked || !r || !base) return;
    let ok = false;
    try {
        ok = !!W.igr?.consent?.().analytics;
    } catch {
        /* sin tracker */
    }
    const aid = (document.cookie.match(/(?:^|; )_igr_aid=([A-Za-z0-9-]{8,64})(?:;|$)/) || [])[1];
    if (!ok || !aid) return;
    try {
        if (sessionStorage.getItem(KEY) === r) return;
    } catch {
        /* sin almacenamiento: se pide igual, una vez por página */
    }
    asked = true;
    fetch(base + 'affiliate/code', { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain;charset=UTF-8' }, body: JSON.stringify({ ref: r, aid }) })
        .then((res) =>
            res
                .json()
                .catch(() => ({}))
                .then((d: AffCode) => {
                    // 404 not_available o unknown_site, 422 invalid_request: ese `ref` no da códigos
                    // (un referido, un afiliado sin códigos únicos o una referencia mal escrita).
                    if (res.status === 404 || res.status === 422) remember(r);
                    if (!res.ok || !d.code || !/^[A-Za-z0-9_-]{3,40}$/.test(d.code)) return;
                    remember(r);
                    document.cookie = 'igr_cpn=' + encodeURIComponent(d.code) + ';path=/;max-age=' + maxAge(d.expires_at) + ';samesite=lax' + (location.protocol === 'https:' ? ';secure' : '');
                    toast(notice(d));
                }),
        )
        .catch(() => undefined);
}

try {
    run();
    // Consentimiento que llega después (banner): el tracker solo emite eventos con consentimiento de analítica.
    W.igr?.on?.(() => run());
} catch {
    /* nunca hacia la página */
}
