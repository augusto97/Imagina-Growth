/*
 * Las webs que cambian de página sin recargar (0.95.0): Wix y muchas hechas a la medida. Se oye el cambio de dirección sin estorbarle al router de
 * la web y se espera a que pinte la página nueva: recién ahí se cuenta, con su título y su producto. En WordPress nada de esto se carga.
 */
import type { PageData } from '../types';
import { facts, pageKey, recognise, shapeOf, title } from './page';

const TICK = 200;
/** Lo máximo que se espera a que la web pinte la página. Después se toma lo que haya. */
const MAX = 3000;
/** La que duró menos no la vio nadie: es el paso de una redirección. */
const MIN = 1000;

interface Next {
    url: URL;
    key: string;
    at: number;
    page: PageData;
    title: string;
    facts: string;
    /** Lecturas seguidas en las que ya no cambió nada. */
    quiet: number;
}

const W = window as unknown as { igrPage?: PageData; navigation?: { currentEntry?: unknown } & EventTarget };
/** La página que se está viendo. La barra del navegador cambia antes de que la web la pinte: lo que pasa mientras tanto es de la anterior. */
export const here = { href: '', ref: '', title: '' };
let bar = '';
let last = '';
let old = '';
let next: Next | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
let first = true;

/**
 * `soon`: la página que viene, solo por su dirección. `leave`: ya no se ve la anterior. `enter`: ya se ve la nueva (`passing`: y la web ya va para
 * la siguiente). Devuelve cómo darla por vista ya, porque la persona se va.
 */
export function follow(
    enter: (passing: boolean, first: boolean) => void,
    leave: () => void,
    soon: (type: string) => void,
    safe: (fn: () => void) => () => void,
): () => void {
    const settle = (passing = false): void => {
        const n = next;
        if (!n) return;
        next = undefined;
        clearTimeout(timer);
        if (!first) leave(); // lo que quedaba de la anterior sale con su dirección
        here.ref = here.href || document.referrer;
        here.href = n.url.href;
        here.title = n.title;
        W.igrPage = n.page;
        last = n.key;
        old = n.facts;
        enter(passing, first);
        first = false;
    };
    const look = safe(() => {
        const n = next;
        if (!n) return;
        const now = facts();
        if (now === n.facts) n.quiet++;
        else {
            n.facts = now;
            n.quiet = 0;
            n.title = title();
            // Si volvió a la misma, lo que hay puesto sí es suyo.
            n.page = recognise(n.url, n.key === last ? '' : old);
        }
        const whole = n.title && (n.page.type !== 'product' || n.page.product);
        const painted = first || (n.quiet > 1 && (n.key === last || now !== old));
        if ((whole && painted) || Date.now() - n.at >= MAX) settle();
        else timer = setTimeout(look, TICK);
    });
    const check = safe(() => {
        const url = new URL(location.href);
        const key = pageKey(url);
        if (key === bar) return;
        bar = key;
        if (next && Date.now() - next.at >= MIN) settle(true);
        clearTimeout(timer);
        const page = shapeOf(url);
        next = { url, key, at: Date.now(), page, title: '', facts: '', quiet: 0 };
        if (first) W.igrPage = page;
        soon(page.type as string);
        look();
    });

    const nav = W.navigation;
    // Los navegadores de hoy avisan el cambio solos: ahí no se toca el historial de la web. `currentEntry`: que no sea un `<nav id="navigation">`.
    if (nav && nav.currentEntry) nav.addEventListener('currententrychange', check);
    else {
        for (const name of ['pushState', 'replaceState'] as const) {
            const own = history[name];
            try {
                history[name] = function (this: History, ...a: Parameters<History['pushState']>) {
                    const r = own.apply(this, a); // primero lo de la web, con su respuesta y sus errores
                    check();
                    return r;
                };
            } catch {
                /* la web no deja cambiarlo: quedan los clics y atrás y adelante */
            }
        }
    }
    addEventListener('popstate', check);
    addEventListener('hashchange', check);
    // Un router que guardó la función de antes no pasa por la nuestra: se mira un momento después de cada clic. Y lo que dice la página se
    // anota antes de que el clic la cambie: hay webs que pintan primero y mueven la dirección después.
    addEventListener(
        'click',
        safe(() => {
            if (!next) old = facts();
            setTimeout(check, 800);
        }),
        true,
    );
    check();
    return () => settle();
}
