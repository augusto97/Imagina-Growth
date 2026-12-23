/*
 * Cálculos de la conversión en la tienda (igr-w-store.js, 0.55.0), sin pintar nada para probarlos solos: el tiempo que
 * falta en palabras, la cuenta regresiva, el siguiente día de despacho en la hora del negocio (con sus festivos), el
 * avance hacia el envío gratis, qué botón nativo de «Agregar al carrito» usar, el umbral de la popularidad y la cookie
 * `_igr_add` del plugin 0.1.18.
 */

/** Una cookie del sitio (null si no está o no se puede leer). */
export function cookie(name: string): string | null {
    const m = document.cookie.match('(?:^|; )' + name + '=([^;]*)');
    try {
        return m ? decodeURIComponent(m[1] as string) : null;
    } catch {
        return null;
    }
}

/** Cambia `{llave}` por su valor; una llave que no se conoce queda como está. */
export function fill(tpl: string | undefined, v: Record<string, string>): string {
    return String(tpl || '').replace(/\{(\w+)\}/g, (m, k: string) => v[k] ?? m);
}

/** «2 h 15 min», «2 h» o «15 min» (los minutos hacia arriba: nunca «0 min»). */
export function remaining(ms: number): string {
    const t = Math.max(1, Math.ceil(ms / 6e4));
    const h = Math.floor(t / 60);
    const m = t % 60;
    return h ? h + ' h' + (m ? ' ' + m + ' min' : '') : m + ' min';
}

/** «2 d 03:15:20» o «03:15:20» (los segundos hacia arriba: «00:00:00» es cuando ya terminó). */
export function clock(ms: number): string {
    const s = Math.max(0, Math.ceil(ms / 1e3));
    const d = Math.floor(s / 86400);
    const p = (n: number): string => (n < 10 ? '0' : '') + n;
    return (d ? d + ' d ' : '') + p(Math.floor(s / 3600) % 24) + ':' + p(Math.floor(s / 60) % 60) + ':' + p(s % 60);
}

/**
 * «Sale hoy» en la hora del negocio (`tz`): si hoy despacha (está en `days`, 1 = lunes … 7 = domingo, y no en `off`) y
 * falta para el corte (`cutoff`, «HH:MM»), `{left}` con los milisegundos que faltan; si no, el siguiente día de despacho
 * en los próximos 14 días, `{day}` = «mañana» o «el lunes». null sin día de despacho, con un corte que no es una hora o
 * con una zona horaria que el navegador no conoce.
 */
export function ship(now: number, tz: string, cutoff: string, days: number[], off: string[]): { left: number } | { day: string } | null {
    const c = /^([01]?\d|2[0-3]):([0-5]\d)$/.exec(cutoff);
    if (!c) return null;
    const cut = (Number(c[1]) * 60 + Number(c[2])) * 60;
    try {
        const f = new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
        for (let i = 0; i < 15; i++) {
            const t = now + i * 864e5;
            const p: Record<string, string> = {};
            for (const x of f.formatToParts(t)) p[x.type] = x.value;
            const date = p['year'] + '-' + p['month'] + '-' + p['day'];
            if (days.indexOf(new Date(date).getUTCDay() || 7) < 0 || off.indexOf(date) >= 0) continue;
            if (i) return { day: i < 2 ? 'mañana' : 'el ' + new Intl.DateTimeFormat('es', { weekday: 'long', timeZone: tz }).format(t) };
            const sec = (Number(p['hour']) * 60 + Number(p['minute'])) * 60 + Number(p['second']);
            if (sec < cut) return { left: (cut - sec) * 1e3 };
        }
    } catch {
        /* zona horaria desconocida */
    }
    return null;
}

/** Envío gratis: lo que falta (al centavo), el avance en % y si ya lo tiene. */
export function freeShip(cart: number, amount: number): { left: number; pct: number; done: boolean } {
    const left = Math.max(0, Math.round((amount - cart) * 100) / 100);
    return { left, pct: Math.min(100, Math.max(0, (cart / amount) * 100)), done: !left };
}

/** El botón nativo de «Agregar al carrito» de la ficha, en este orden: clásico, formulario y bloques. */
export function buyButton(): HTMLElement | null {
    for (const s of ['.single_add_to_cart_button', 'form.cart [type=submit]', '.wc-block-components-product-button__button', '.wp-block-add-to-cart-form [type=submit]']) {
        const e = document.querySelector<HTMLElement>(s);
        if (e) return e;
    }
    return null;
}

/** ¿Hay que elegir algo antes (producto con variaciones o el botón deshabilitado)? Entonces se lleva al formulario. */
export function toForm(b: HTMLElement): boolean {
    return !!document.querySelector('form.variations_form') || (b as HTMLButtonElement).disabled || b.classList.contains('disabled');
}

/** La cifra de popularidad que se puede mostrar: un entero ≥ `min` (5 si no llega) y nunca menor que 3; si no, null. */
export function popular(v: unknown, min: unknown): number | null {
    const n = v == null || v === '' ? NaN : Number(v);
    return isFinite(n) && n >= Math.max(3, Number(min) || 5) ? Math.floor(n) : null;
}

/** El producto de la cookie `_igr_add` (`<id>.<unix>`) si se agregó hace `max` segundos o menos; si no, null. */
export function added(v: string | null, now: number, max = 120): string | null {
    const m = /^(\d{1,20})\.(\d{1,12})$/.exec(v || '');
    return m && now / 1e3 - Number(m[2]) <= max ? (m[1] as string) : null;
}
