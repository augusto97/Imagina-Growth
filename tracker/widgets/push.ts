/*
 * Avisos del navegador en la tienda (igr-push.js, 0.57.0, plugin 0.1.20, api-connector.md §7.2, cumplimiento.md
 * §10.8). El plugin lo encola con `defer` después de `igr-tracker`, solo con `ons.ps` encendido. No pasa por el runtime
 * de widgets (no tiene espacio) y el tracker no crece. ≤ 2 KB gzip: sin las ayudas de los paquetes de widgets.
 *
 * - No hace nada sin `serviceWorker`, `PushManager` o `Notification`, con el permiso `denied`, en iPhone o iPad fuera
 *   del modo app (pantalla de inicio) o si el hub no manda `push` en `widgets.json`.
 * - `window.igrPush = {available(source?), subscribe(source, text)}` para los otros paquetes («Avísame en este
 *   navegador» de `igr-w-commerce.js`). El permiso se pide **dentro del toque** de la persona, nunca al cargar.
 * - En el carrito y en el pago (con `ask.cart`), una tarjeta discreta con los textos de `prompt`: «Sí, avísame» suscribe
 *   y «Ahora no» la esconde 30 días (`localStorage` `igr_push_later`). No sale si este navegador ya está suscrito ni sin
 *   el `aid` (consentimiento de analítica).
 *
 * El service worker es `/?igr_sw=1` (lo sirve el plugin) con el scope `/igr-push/`: nunca controla las páginas.
 */
import { bytes } from './lib/push';
import type { IgrPush, PushCfg, PushSub } from './lib/types';

interface PWin {
    igrConfig?: { widgetsUrl?: string; pushSw?: string };
    igrPage?: { type?: string };
    igr?: { consent?: () => { analytics?: boolean } };
    __igrWidgets?: { push?: PushCfg };
    igrPush?: IgrPush;
}

const W = window as unknown as PWin;
const N = navigator as Navigator & { standalone?: boolean };
const LATER = 'igr_push_later';
// La tarjeta flotante abajo a la izquierda (el chat y WhatsApp van a la derecha), a todo el ancho en el celular.
const CSS =
    '.c{position:fixed;left:12px;right:12px;bottom:calc(12px + env(safe-area-inset-bottom));z-index:2147483000;max-width:330px;padding:16px;border-radius:12px;background:#fff;color:#111;box-shadow:0 4px 24px #0004;font:14px/1.45 system-ui,sans-serif}' +
    'p{margin:0 0 12px}#t{font-weight:700;font-size:16px;margin:0 0 4px}' +
    'button{font:inherit;font-weight:600;cursor:pointer;border-radius:8px;padding:9px 16px;margin:0 8px 4px 0;border:1px solid #111;background:#111;color:#fff}.s{background:none;color:inherit;border-color:#999}';

let cfg: PushCfg | undefined;

/** ¿Este navegador puede recibir avisos? (en iPhone y iPad, solo con la tienda instalada en la pantalla de inicio). */
export function supported(): boolean {
    return (
        'serviceWorker' in N &&
        'PushManager' in window &&
        'Notification' in window &&
        Notification.permission !== 'denied' &&
        // El iPad con iPadOS se presenta como un Mac con pantalla táctil.
        (!(/iP(hone|ad|od)/.test(N.userAgent) || (N.platform === 'MacIntel' && N.maxTouchPoints > 1)) || !!N.standalone)
    );
}

/** `push` de `widgets.json`: el que pidió este paquete o el que ya dejó el tracker para el runtime. */
function conf(): PushCfg | undefined {
    const c = cfg || (W.__igrWidgets && W.__igrWidgets.push);
    return c && c.key && c.subscribe ? c : undefined;
}

export function available(source?: string): boolean {
    const c = conf();
    return !!c && supported() && ((source !== 'cart' && source !== 'watch') || !!(c.ask && c.ask[source]));
}

/** El `aid` solo con consentimiento de analítica (como el resto del tracker). */
function aid(): string | undefined {
    try {
        if (W.igr && W.igr.consent && W.igr.consent().analytics) return (document.cookie.match(/(?:^|; )_igr_aid=([\w-]+)/) || [])[1];
    } catch {
        /* sin tracker */
    }
}

/** Scope del service worker: `/igr-push/` junto a `/?igr_sw=1` (también con WordPress en una subcarpeta). */
const sw = (): URL => new URL((W.igrConfig && W.igrConfig.pushSw) || '/?igr_sw=1', location.href);
const scope = (): string => new URL('igr-push/', sw()).href;

export function subscribe(source: string, text?: string): Promise<PushSub | null> {
    const c = conf() as PushCfg;
    if (!available(source)) return Promise.resolve(null);
    // El permiso, ya: dentro del toque (Firefox y Safari no dejan pedirlo después de esperar otra cosa).
    return Promise.all([
        Notification.requestPermission(),
        navigator.serviceWorker.register(sw().href, { scope: scope() }).then(
            // `pushManager.subscribe` necesita el service worker activo (`serviceWorker.ready` no llega: no controla la página).
            (g) =>
                new Promise<ServiceWorkerRegistration>((r) => {
                    const w = g.installing || g.waiting;
                    if (g.active || !w) r(g);
                    else w.addEventListener('statechange', () => /^(activated|redundant)$/.test(w.state) && r(g));
                }),
        ),
    ])
        .then(([p, g]) => {
            if (p !== 'granted') return null;
            const pm = g.pushManager;
            const o = { userVisibleOnly: true, applicationServerKey: bytes(c.key as string) };
            return (
                pm
                    .subscribe(o)
                    // Una suscripción vieja con otra llave (el sitio cambió las suyas): se cambia por una nueva.
                    .catch(() =>
                        pm
                            .getSubscription()
                            .then((s) => s && s.unsubscribe())
                            .then(() => pm.subscribe(o)),
                    )
                    .then((s) => {
                        const j = s.toJSON();
                        return fetch(c.subscribe as string, {
                            method: 'POST',
                            credentials: 'omit',
                            headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
                            body: JSON.stringify({ endpoint: j.endpoint, keys: j.keys, source, aid: aid(), page_url: location.origin + location.pathname, text }),
                        });
                    })
                    // `201 {id, token}`; un error del hub no trae `token`.
                    .then((r) => r.json())
                    .then((d: PushSub) => (d.token ? d : null))
            );
        })
        .catch(() => null);
}

function later(): boolean {
    try {
        return Date.now() - Number(localStorage.getItem(LATER)) < 2592e6;
    } catch {
        return true;
    }
}

/** La tarjeta con los textos de `prompt`. */
function card(p: NonNullable<PushCfg['prompt']>): void {
    // Etiqueta propia: no hereda reglas de `div` del tema ni choca con los `<igr-w>` de los widgets.
    const host = document.createElement('igr-push');
    const root = host.attachShadow({ mode: 'open' });
    // Marcado fijo; los textos del hub entran con `textContent`.
    root.innerHTML =
        '<style>' + CSS + '</style><div class="c" role="dialog" aria-labelledby="t" aria-describedby="b"><p id="t"></p><p id="b" role="status"></p><button type="button"></button><button type="button" class="s"></button></div>';
    const [t, b] = root.querySelectorAll('p');
    const [ok, no] = root.querySelectorAll('button');
    const close = (): void => {
        try {
            localStorage.setItem(LATER, '' + Date.now());
        } catch {
            /* sin almacenamiento */
        }
        host.remove();
    };
    t!.textContent = p.title || '';
    b!.textContent = p.body || '';
    ok!.textContent = p.accept || 'Sí, avísame';
    no!.textContent = p.dismiss || 'Ahora no';
    no!.onclick = close;
    ok!.onclick = () => {
        ok!.disabled = no!.disabled = true;
        void subscribe('cart', [p.title, p.body].join(' ')).then((s) => {
            // Dijo que no en el aviso del navegador: no se vuelve a preguntar en 30 días.
            if (!s && Notification.permission !== 'granted') return close();
            // El texto cambia en la región `status` (el lector de pantalla lo anuncia) y la tarjeta se va sola.
            b!.textContent = s ? 'Listo: te avisaremos en este navegador.' : 'No pudimos activar los avisos ahora.';
            ok!.remove();
            no!.remove();
            setTimeout(close, 4000);
        });
    };
    document.body.append(host);
}

/**
 * En el carrito y en el pago, con `ask.cart`, el `aid` y sin «Ahora no» reciente: pide `widgets.json` (el tracker no lo
 * pide en el pago) y muestra la tarjeta si este navegador no tiene ya la suscripción de la tienda.
 */
export function init(): void {
    const t = W.igrPage && W.igrPage.type;
    const u = W.igrConfig && W.igrConfig.widgetsUrl;
    if ((t !== 'cart' && t !== 'checkout') || !u || !supported() || !aid() || later()) return;
    fetch(u + '?page_type=' + t + '&path=' + encodeURIComponent(location.pathname), { credentials: 'omit' })
        .then((r) => r.json())
        .then((d: { push?: PushCfg }) => {
            const p = ((cfg = d.push) || {}).prompt;
            const sc = scope();
            if (available('cart') && p && (p.title || p.body))
                return navigator.serviceWorker
                    .getRegistration(sc)
                    .then((g) => (g && g.scope === sc ? g.pushManager.getSubscription() : null))
                    .then((s) => s || card(p));
        })
        // Nunca hacia la página.
        .catch(() => undefined);
}

W.igrPush = { available, subscribe };
if (document.readyState === 'complete') init();
else addEventListener('load', init);
