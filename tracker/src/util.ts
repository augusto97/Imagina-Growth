/* Utilidades sin dependencias. Todo lo que toca el navegador tolera errores. */

/** Todo navegador que entiende este archivo (es2018) tiene `crypto.getRandomValues`, también sin HTTPS. */
const bytes = (n: number): Uint8Array => crypto.getRandomValues(new Uint8Array(n));

function uuidFrom(b: Uint8Array, version: number): string {
    b[6] = ((b[6] as number) & 15) | (version << 4);
    b[8] = ((b[8] as number) & 63) | 128;
    return Array.from(b, (x) => (x + 256).toString(16).slice(1))
        .join('')
        .replace(/(.{8})(.{4})(.{4})(.{4})/, '$1-$2-$3-$4-');
}

/** UUID v4 para el ID anónimo. */
export function uuid4(): string {
    return uuidFrom(bytes(16), 4);
}

/** UUID v7 (ordenado por tiempo) para cada evento. */
export function uuid7(ms: number = Date.now()): string {
    const b = bytes(16);
    let t = ms;
    for (let i = 5; i >= 0; i--) {
        b[i] = t % 256;
        t = Math.floor(t / 256);
    }
    return uuidFrom(b, 7);
}

/** Token corto sin caracteres ambiguos (I, O, 0, 1): `K7Q2`. */
export function shortToken(len = 5): string {
    const abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    let s = '';
    for (const x of bytes(len)) s += abc[x % 32];
    return s;
}

export function getCookie(name: string): string | null {
    const m = document.cookie.match('(?:^|; )' + name + '=([^;]*)');
    if (!m) return null;
    try {
        return decodeURIComponent(m[1] as string);
    } catch {
        return null;
    }
}

export function setCookie(name: string, value: string, seconds: number, domain?: string): void {
    document.cookie =
        name + '=' + encodeURIComponent(value) + '; Max-Age=' + Math.round(seconds) + '; Path=/; SameSite=Lax' +
        (location.protocol === 'https:' ? '; Secure' : '') + (domain ? '; Domain=' + domain : '');
}

/** Acceso a localStorage / sessionStorage que nunca lanza (Safari privado, cuotas). */
export function store(kind: 'l' | 's', key: string, value?: string | null): string | null {
    try {
        const s = kind === 'l' ? localStorage : sessionStorage;
        if (value === undefined) return s.getItem(key);
        if (value === null) s.removeItem(key);
        else s.setItem(key, value);
    } catch {
        /* sin almacenamiento */
    }
    return null;
}

/** Lo que en la consulta dice de qué producto o página se trata (`producto.php?id=88`), y lo que se busca, con el nombre que cada web le pone. */
export const ID = /^(?:id|p|pid|page_id|sku|cod(?:igo)?|\w*(?:produc|item|articulo)\w*)$/i;
export const QUERY = /^(?:q|query|s|search|buscar|busqueda|keyword)$/i;
const KEEP = /^(?:utm_\w+|\w*clid|[gw]braid|li_fat_id|ref|variant|cat\w*|\w*(?:categor|collec|colec)\w*)$/i;

/**
 * La URL sin lo que no debe salir del sitio: `_igr`, claves de pedido y de restablecer (`key`, `order_key`), tokens,
 * nonces, contraseñas, firmas, correos y teléfonos en la consulta, ni un `#` con parámetros (tracker/CLAUDE.md §4).
 */
export function cleanUrl(href: string): URL {
    const url = new URL(href);
    const q = url.searchParams;
    Array.from(q.keys()).forEach((k) => {
        // En una web que no conocemos, un formulario puede dejar en la dirección lo que la persona escribió: solo pasa lo que se entiende (0.95.0).
        if ((__WEB__ ? !(KEEP.test(k) || ID.test(k) || QUERY.test(k)) : /^(_igr|key|order_key|auth|code|login|email|phone)$|token|nonce|secret|pass(word)?$|pwd$|sig(nature)?$/i.test(k)) || /@/.test(q.get(k) || '')) q.delete(k);
    });
    if (/[=@]/.test(url.hash)) url.hash = '';
    return url;
}

export function cut(v: unknown, n: number): string {
    return String(v == null ? '' : v).slice(0, n);
}

export function idle(fn: () => void): void {
    const w = window as unknown as { requestIdleCallback?: (cb: () => void, o?: { timeout: number }) => void };
    if (w.requestIdleCallback) w.requestIdleCallback(fn, { timeout: 2000 });
    else setTimeout(fn, 1);
}
