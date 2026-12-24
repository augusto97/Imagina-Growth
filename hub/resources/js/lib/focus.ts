/*
 * El foco del teclado y del lector de pantalla cuando algo se abre encima de la página y se cierra. Radix solo lo devuelve
 * a un `DialogTrigger`, y en el panel los diálogos los abre la pantalla con su propio estado: sin esto, al cerrar uno el
 * foco caía al comienzo de la página y había que recorrerla otra vez.
 */

/** Quién abrió algo: el elemento que tenía el foco y, si estaba dentro de un menú o de otro diálogo, quién abrió ese. */
export interface Opener {
    node: HTMLElement | null;
    /** El botón del menú, cuando se abrió desde una de sus opciones (la opción desaparece al cerrarse el menú). */
    menuButton: HTMLElement | null;
    /** El diálogo desde el que se abrió, por si ya no está al volver. */
    dialog: Element | null;
}

const PRESSABLE = 'button, a[href], input, select, textarea, summary, [tabindex], [role="menuitem"], [role="option"]';
const DIALOGS = '[role="dialog"], [role="alertdialog"]';

/** Quién abrió cada diálogo: así un diálogo que abre otro y se cierra no corta la cadena. */
const openers = new WeakMap<Element, Opener>();

// Lo último que se activó, con el mouse, el dedo o el teclado: Safari no le da el foco a un botón cuando se toca, y un botón que
// cierra su diálogo para abrir otro ya no está cuando el segundo aparece.
let pressed: { node: HTMLElement; at: number } | null = null;
if (typeof document !== 'undefined') {
    document.addEventListener(
        'click',
        (e) => {
            const node = e.target instanceof Element ? e.target.closest<HTMLElement>(PRESSABLE) : null;
            pressed = node ? { node, at: performance.now() } : null;
        },
        true,
    );
}

function current(): HTMLElement | null {
    const active = document.activeElement;
    if (active instanceof HTMLElement && active !== document.body) return active;
    return pressed !== null && performance.now() - pressed.at < 1500 ? pressed.node : null;
}

/** El botón del menú donde está `node` (y, en un submenú, el del menú de más afuera). */
function menuButtonOf(node: HTMLElement | null): HTMLElement | null {
    let menu = node?.closest('[role="menu"]') ?? null;
    let button: HTMLElement | null = null;
    for (let i = 0; menu !== null && i < 5; i++) {
        button = document.getElementById(menu.getAttribute('aria-labelledby') ?? '');
        menu = button?.closest('[role="menu"]') ?? null;
    }
    return button;
}

/** Al abrir: quién tiene el foco ahora. */
export function openerNow(): Opener {
    const node = current();
    const menuButton = menuButtonOf(node);
    return { node, menuButton, dialog: (menuButton ?? node)?.closest(DIALOGS) ?? null };
}

/** Une un diálogo con quien lo abrió (al quedar en la página). */
export function rememberOpener(dialog: Element, opener: Opener): void {
    openers.set(dialog, opener);
}

function canFocus(node: HTMLElement | null): node is HTMLElement {
    return node !== null && node.isConnected && !node.matches(':disabled') && (typeof node.checkVisibility !== 'function' || node.checkVisibility());
}

function targetOf(opener: Opener, depth = 0): HTMLElement | null {
    if (canFocus(opener.node)) return opener.node;
    if (canFocus(opener.menuButton)) return opener.menuButton;
    const before = opener.dialog === null ? undefined : openers.get(opener.dialog);
    return before === undefined || depth > 5 ? null : targetOf(before, depth + 1);
}

/** Lleva el foco a algo que no se toca (un título, un panel): un lector de pantalla lo lee y Tab sigue desde ahí. Sin contorno. */
export function focusOn(node: HTMLElement): void {
    if (!node.hasAttribute('tabindex')) node.tabIndex = -1;
    if (node.tabIndex < 0) node.classList.add('igr:outline-none');
    node.focus({ preventScroll: true });
}

/** El contenido de la página (lo mismo que «Saltar al contenido»): su título o, si no tiene, el panel. */
export function focusMain(): void {
    const main = document.getElementById('igr-main');
    const target = main?.querySelector<HTMLElement>('h1') ?? main;
    if (target) focusOn(target);
}

/**
 * Al cerrar: devuelve el foco a quien lo abrió. Si ya no está (se borró esa fila), va al contenido de la página, no al comienzo. Si
 * otra cosa ya tomó el foco (el título de la pantalla a la que se fue, el campo que se tocó), la deja.
 */
export function returnFocus(opener: Opener): void {
    if (document.activeElement !== null && document.activeElement !== document.body) return;
    const target = targetOf(opener);
    if (target !== null) target.focus({ preventScroll: true });
    else focusMain();
}

/** `ref` de lo que recibe el foco al salir, sin mover lo que se está leyendo: con `autoFocus`, un diálogo con una lista larga empezaba por la mitad (0.92.0). */
export function focusInPlace(node: HTMLElement | null): void {
    node?.focus({ preventScroll: true });
}
