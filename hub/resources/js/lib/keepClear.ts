/*
 * Que un aviso no tape lo que la persona va a tocar (0.84.0): «Enviar» en un chat, el «Guardar» que se queda pegado abajo o el pie
 * de un cajón. Lo que se desplaza no cuenta: se puede mover.
 */

const PRESSABLE = 'button, a[href], input, select, textarea, [role="button"], [contenteditable="true"]';

/**
 * La parte fija donde está algo que se toca (su barra, o él mismo si la pantalla no se desplaza); null si se puede desplazar. Un cajón es fijo
 * de arriba abajo: de él solo cuenta su pie (0.92.0).
 */
function fixedPart(node: Element): Element | null {
    let foot: Element | null = null;
    for (let n: Element | null = node; n !== null && n !== document.body; n = n.parentElement) {
        const style = getComputedStyle(n);
        if (n.hasAttribute('data-igr-footer')) foot = n;
        if (style.position === 'sticky' || style.position === 'fixed') return foot ?? n;
        if (/auto|scroll/.test(style.overflowY) && n.scrollHeight > n.clientHeight + 1) return null;
    }
    return node;
}

/** El borde de arriba de lo que quedaría tapado entre esas alturas, o null si no hay nada. */
function coveredTop(box: Element, left: number, right: number, top: number, bottom: number): number | null {
    let covered: number | null = null;
    // Una ventana alta se mira cada 30 px como mucho (0.92.0): entre tres puntos cabía la barra del celular.
    const rows = Math.max(2, Math.ceil(((bottom - top) * 0.96) / 30));
    const heights = bottom - top > 90 ? Array.from({ length: rows + 1 }, (_, i) => 0.02 + (0.96 * i) / rows) : [0.1, 0.5, 0.9];
    for (const x of [0.02, 0.25, 0.5, 0.75, 0.98]) {
        for (const y of heights) {
            const under = document.elementsFromPoint(left + (right - left) * x, top + (bottom - top) * y).find((node) => !box.contains(node));
            const pressable = under?.closest(PRESSABLE);
            const part = pressable ? fixedPart(pressable) : null;
            if (part !== null) covered = Math.min(covered ?? Infinity, part.getBoundingClientRect().top);
        }
    }
    return covered;
}

/** Cuánto hay que subir `box` (puesto abajo) para no tapar nada que se toque; 0 si no hace falta o no hay dónde. */
export function liftToClear(box: Element, gap = 8): number {
    if (typeof document.elementsFromPoint !== 'function') return 0;
    const { left, right, bottom, height } = box.getBoundingClientRect();
    let lift = 0;
    for (let i = 0; i < 5 && height > 0; i++) {
        const top = coveredTop(box, left, right, bottom - lift - height, bottom - lift);
        if (top === null) return lift;
        lift = bottom - top + gap;
        if (lift > window.innerHeight / 2) return 0;
    }
    return 0;
}
