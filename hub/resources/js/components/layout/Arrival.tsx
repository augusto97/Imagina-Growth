import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { NavigationType, useLocation, useNavigationType } from 'react-router';
import { focusOn } from '@/lib/focus';
import { pageName, setHeadingName } from '@/lib/pageTitle';

/** Lo que se espera a que la pantalla nueva muestre su título; después, el foco ya no se mueve solo. */
const PATIENCE_MS = 4000;

const OPEN_LAYER = '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"], [role="menu"][data-state="open"]';

/** Con cualquiera de estos la persona ya está usando la pantalla: nada se mueve solo. */
const USES = ['pointerdown', 'keydown', 'wheel'] as const;

interface Seen {
    node: HTMLElement | null;
    text: string;
}

const scroller = () => document.getElementById('igr-main');

/** El título (`h1`) de la pantalla. Si tiene uno para el celular y otro para el computador, el que se ve. */
function headingNow(): Seen {
    const all = [...document.querySelectorAll<HTMLElement>('h1')];
    // Se mira solo si hay más de uno: preguntar si algo se ve obliga al navegador a calcular la página.
    const shown = all.length > 1 ? all.find((h) => (h as Partial<HTMLElement>).checkVisibility?.() ?? true) : undefined;
    const node = shown ?? all[0] ?? null;
    return { node, text: node?.textContent.trim() ?? '' };
}

/** ¿Sigue siendo la misma pantalla? React reutiliza el elemento del título entre dos pantallas, así que también cuenta lo que dice. */
const sameScreen = (before: Seen, now: Seen) => now.node !== null && now.node === before.node && now.text === before.text;

/** ¿El foco quedó en lo que se tocó para venir (el menú, un enlace que ya no está)? Si está en la pantalla nueva o en un diálogo, no. */
function focusIsFree(): boolean {
    const active = document.activeElement;
    const main = scroller();
    if (active === null || active === document.body || active === main) return true;
    return active.closest(OPEN_LAYER) === null && !main?.contains(active);
}

/**
 * Llegar a otra pantalla (0.84.0). En una app de una sola página el navegador no se entera, así que aquí se hace lo que haría:
 *
 * 1. La pestaña dice cómo se llama la pantalla (`lib/pageTitle.ts`).
 * 2. El foco va a su título: un lector de pantalla lo lee y Tab sigue desde ahí, no desde el menú. Si la pantalla ya puso el foco en
 *    un campo o la persona ya empezó a usarla, no se mueve; solo se dice a dónde se llegó.
 * 3. La página empieza arriba y, al volver «Atrás», donde estaba. Con un enlace a una parte (`#planes`), va a esa parte.
 *
 * Dentro de la misma pantalla (otro chat, una pestaña, un filtro) no toca nada: se sabe porque el título sigue siendo el mismo.
 */
export function Arrival() {
    const { key, pathname, hash } = useLocation();
    const kind = useNavigationType();
    const [said, setSaid] = useState('');
    /** El título de la pantalla que se está viendo; undefined hasta que se ve la primera. */
    const seen = useRef<Seen | undefined>(undefined);
    /** Hasta dónde se había bajado en cada paso del historial. */
    const places = useRef(new Map<string, number>());
    /** De dónde se viene y hasta dónde bajar; se anota antes de que `look` mire la pantalla nueva. */
    const trip = useRef<{ before: Seen | undefined; place: number }>({ before: undefined, place: 0 });

    useLayoutEffect(() => {
        const before = seen.current;
        const place = before !== undefined && kind === NavigationType.Pop ? (places.current.get(key) ?? 0) : 0;
        trip.current = { before, place };
        const main = scroller();
        if (main && before !== undefined && hash === '' && !sameScreen(before, headingNow())) main.scrollTop = place;
        // En `document` y no en el panel: al entrar a la app el panel todavía no está.
        const note = (e: Event) => {
            if (e.target instanceof HTMLElement && e.target === scroller()) places.current.set(key, e.target.scrollTop);
        };
        document.addEventListener('scroll', note, { capture: true, passive: true });
        return () => document.removeEventListener('scroll', note, { capture: true });
    }, [key, hash, kind]);

    useEffect(() => {
        const { before, place } = trip.current;
        // Al volver, la lista puede tardar en llegar hasta donde estaba: se sigue bajando mientras crece.
        let left = place;
        // La primera pantalla no mueve el foco: el navegador empieza por el comienzo, como en cualquier página.
        let waiting = before !== undefined || hash !== '';
        const arriveAt = (target: HTMLElement | null) => {
            waiting = false;
            if (target !== null && focusIsFree()) focusOn(target);
            else if (target === null || document.activeElement !== target) setSaid(pageName());
        };
        const look = () => {
            const now = headingNow();
            if (now.node !== null || seen.current !== undefined) seen.current = now;
            setHeadingName(now.text);
            const main = scroller();
            if (main && left > 0) {
                if (main.scrollTop < left) main.scrollTop = left;
                if (main.scrollTop >= left) left = 0;
            }
            if (!waiting || now.node === null) return;
            if (hash === '') {
                if (before !== undefined && !sameScreen(before, now)) arriveAt(now.node);
                return;
            }
            const part = document.getElementById(decodeURIComponent(hash.slice(1)));
            if (part === null) return;
            // jsdom no trae `scrollIntoView`: en las pruebas no hace nada.
            (part as Partial<HTMLElement>).scrollIntoView?.({ block: 'start' });
            arriveAt(part.querySelector<HTMLElement>('h2, h3') ?? part);
        };
        const stop = () => {
            left = 0;
            waiting = false;
            // Desde aquí ya se estuvo en una pantalla, aunque no tenga título: a la siguiente sí se llega.
            seen.current ??= headingNow();
        };
        const giveUp = () => {
            const now = headingNow();
            if (waiting && before !== undefined && !sameScreen(before, now)) arriveAt(now.node ?? scroller());
            stop();
        };
        look();
        const observer = new MutationObserver(look);
        observer.observe(document.getElementById('root') ?? document.body, { childList: true, characterData: true, subtree: true });
        const timer = window.setTimeout(giveUp, PATIENCE_MS);
        for (const type of USES) window.addEventListener(type, stop, { capture: true, passive: true });
        return () => {
            observer.disconnect();
            window.clearTimeout(timer);
            for (const type of USES) window.removeEventListener(type, stop, { capture: true });
            setSaid('');
        };
    }, [pathname, hash]);

    return (
        <p role="status" className="igr:sr-only">
            {said}
        </p>
    );
}
