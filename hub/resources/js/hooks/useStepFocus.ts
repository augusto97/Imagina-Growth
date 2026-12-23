import { type RefObject, useEffect, useRef } from 'react';
import { focusOn } from '@/lib/focus';

const TITLES = 'h1, h2, h3, legend';
const FIELD = 'input, textarea, select, [contenteditable="true"]';

/** Lo que nombra el paso: lo que lleve `data-step-title` o, si no hay, su primer título a la vista. */
function titleOf(box: HTMLElement): HTMLElement {
    if (box.matches(TITLES)) return box;
    const first = (selector: string) => [...box.querySelectorAll<HTMLElement>(selector)].find((node) => (node as Partial<HTMLElement>).checkVisibility?.() ?? true);
    return first('[data-step-title]') ?? first(TITLES) ?? box;
}

/** El paso nuevo se ve desde arriba: vuelve al comienzo lo que se haya bajado (la página o el cuerpo de un cajón). */
function toTop(node: HTMLElement): void {
    for (let up: HTMLElement | null = node; up !== null; up = up.parentElement) {
        if (up.scrollTop > 0) {
            up.scrollTop = 0;
            return;
        }
    }
}

/**
 * Pasar de paso en un asistente (0.84.0). «Continuar» deja de estar o cambia de nombre: el foco se perdía y un lector de pantalla no
 * decía que ya era otro paso. Ahora va al título del paso nuevo, que queda a la vista desde arriba, y Tab sigue desde ahí. Si el paso ya
 * puso el foco en un campo (`autoFocus`), no se mueve; el primero que se ve tampoco lo mueve.
 *
 *     const stepBox = useStepFocus(step);
 *     <div ref={stepBox}>{step === 'audience' ? … : …}</div>
 *
 * Va en lo que envuelve los pasos, o en el título mismo si es siempre el mismo elemento. Un paso sin título marca la frase que lo
 * explica con `data-step-title`.
 */
export function useStepFocus<T extends HTMLElement = HTMLDivElement>(step: string | number): RefObject<T | null> {
    const box = useRef<T>(null);
    const seen = useRef(step);
    useEffect(() => {
        if (seen.current === step) return;
        seen.current = step;
        const node = box.current;
        if (node === null) return;
        toTop(node);
        if (!(document.activeElement?.matches(FIELD) ?? false)) focusOn(titleOf(node));
    }, [step]);
    return box;
}
