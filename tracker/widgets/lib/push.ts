/* Lo que comparten la página (igr-push.js) y el service worker (igr-push-sw.js) de los avisos del navegador. Sin DOM. */

/** Llave pública VAPID (base64url, con o sin relleno) como bytes, para `applicationServerKey`. */
export function bytes(key: string): Uint8Array<ArrayBuffer> {
    const s = atob(key.replace(/-/g, '+').replace(/_/g, '/'));
    const out = new Uint8Array(s.length);
    for (let i = 0; i < s.length; i++) out[i] = s.charCodeAt(i);
    return out;
}
