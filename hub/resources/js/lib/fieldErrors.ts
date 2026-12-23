/*
 * Los errores de un formulario (0.84.0). Verlos en rojo debajo del campo no alcanza: con un lector de pantalla no se sabía que algo
 * faltaba y «Guardar» parecía no servir. Aquí cada error queda unido a su campo y, al guardar, el foco va al primero que falla. Lo usa
 * `FieldError` (`components/ui/misc.tsx`), así que vale para todos los formularios sin hacer nada en cada uno.
 */

const CONTROL = 'input:not([type="hidden"]), select, textarea, [role="switch"], [role="combobox"], [role="radiogroup"], [contenteditable="true"]';
const ACTION = 'button, [role="button"], input[type="submit"]';
/** Botones que cambian algo en vez de guardar o seguir: después de tocar uno, el foco se queda ahí. */
const TOGGLE = '[role="switch"], [role="tab"], [role="radio"], [role="checkbox"], [role="option"], [role^="menuitem"], [aria-pressed], [aria-expanded]';
const LAYER = '[role="dialog"], [role="alertdialog"]';

export const ERROR_ATTRIBUTE = 'data-igr-field-error';
/** Lo que tarda la página en tomar su alto nuevo cuando aparece un error. */
const SETTLE_MS = 60;

/** Los campos de cada error que se ve. */
const fields = new WeakMap<Element, HTMLElement[]>();
/** Los campos que marcó esto y no la pantalla: al corregirse, se desmarcan. */
const marked = new WeakSet<Element>();

/** Lo último que hizo la persona, si fue guardar o seguir: el botón o el formulario, dónde estaba el foco y qué campos había. */
let acted: { on: Element; from: Element | null; known: WeakSet<Element> } | null = null;

const layerOf = (node: Element) => node.closest(LAYER);

function act(on: Element): void {
    // También los botones: el selector de perfil es uno.
    acted = { on, from: document.activeElement, known: new WeakSet((layerOf(on) ?? document).querySelectorAll(`${CONTROL}, button`)) };
}

/**
 * ¿Se puede llevar el foco a `field`? Solo si la persona acaba de guardar o de seguir, no se ha movido desde entonces y el campo ya
 * estaba ahí (un paso nuevo, o una fila que se acaba de agregar, no le quita el foco a nadie).
 */
function mayLead(field: HTMLElement): boolean {
    if (acted === null || !acted.on.isConnected || !acted.known.has(field) || layerOf(acted.on) !== layerOf(field)) return false;
    const active = document.activeElement;
    return active === null || active === document.body || active === acted.from || active === acted.on;
}

const isBefore = (a: Node, b: Node) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;

/** El campo del que habla un error: el de la única etiqueta de su bloque o, sin etiqueta, el único control. Con varios, es del formulario. */
function fieldBeside(error: HTMLElement): HTMLElement | null {
    const block = error.parentElement;
    if (block === null) return null;
    const controls = [...block.querySelectorAll<HTMLElement>(CONTROL)].filter((node) => isBefore(node, error));
    // La etiqueta que envuelve su casilla no le pone nombre a un campo del bloque.
    const labels = [...block.querySelectorAll('label')].filter((node) => isBefore(node, error) && node.querySelector(CONTROL) === null);
    if (labels.length > 1) return null;
    const named = labels[0] === undefined || labels[0].htmlFor === '' ? null : document.getElementById(labels[0].htmlFor);
    return named ?? (controls.length === 1 ? (controls[0] ?? null) : null);
}

const describedBy = (field: Element) => (field.getAttribute('aria-describedby') ?? '').split(/\s+/).filter(Boolean);

function join(field: HTMLElement, error: string): void {
    const ids = describedBy(field);
    if (!ids.includes(error)) field.setAttribute('aria-describedby', [error, ...ids].join(' '));
    // Un botón (el selector de perfil) no admite `aria-invalid`; lo que la pantalla ya marcó no se toca.
    if (field.matches(CONTROL) && !field.hasAttribute('aria-invalid')) {
        field.setAttribute('aria-invalid', 'true');
        marked.add(field);
    }
}

function part(field: HTMLElement, error: string): void {
    const ids = describedBy(field).filter((id) => id !== error);
    if (ids.length > 0) field.setAttribute('aria-describedby', ids.join(' '));
    else field.removeAttribute('aria-describedby');
    // Con dos errores sobre el mismo campo sigue marcado hasta que se corrija el último.
    const other = [...document.querySelectorAll(`[${ERROR_ATTRIBUTE}]`)].some((node) => node.id !== error && fields.get(node)?.includes(field));
    if (marked.has(field) && !other) {
        field.removeAttribute('aria-invalid');
        marked.delete(field);
    }
}

let waiting: HTMLElement[] = [];

/** Los errores de un mismo intento aparecen juntos: el foco va al primero de la página, no al último que se pintó. */
function leadToFirst(field: HTMLElement): void {
    waiting.push(field);
    if (waiting.length > 1) return;
    queueMicrotask(() => {
        const [first] = waiting.filter((node) => node.isConnected).sort((a, b) => (isBefore(a, b) ? -1 : 1));
        waiting = [];
        if (first !== undefined && mayLead(first)) first.focus();
    });
}

/**
 * Un error que acaba de aparecer: lo une a su campo (`ids`, o el que tiene al lado) y lleva el foco. Si el foco no se mueve (la persona
 * está escribiendo, ya está en ese campo o el error es de todo el formulario) el lector lo dice con `role="alert"`. Devuelve cómo soltarlo.
 */
export function showProblem(error: HTMLElement, ids: readonly string[]): () => void {
    const beside = ids.length === 0 ? fieldBeside(error) : null;
    const own = ids.length === 0 ? (beside === null ? [] : [beside]) : ids.map((id) => document.getElementById(id)).filter((node) => node !== null);
    fields.set(error, own);
    for (const field of own) join(field, error.id);
    const [first] = own;
    const here = first !== undefined && first === document.activeElement;
    if (first === undefined || here || !mayLead(first)) error.setAttribute('role', 'alert');
    // El de todo el formulario puede quedar debajo de lo que se ve (en un diálogo con el botón fijo abajo): se acerca lo justo. Se espera un
    // momento: Chrome tarda dos cuadros en separar el último elemento de una lista cuando le agregan otro debajo.
    if (first === undefined && acted?.on.isConnected && layerOf(acted.on) === layerOf(error)) {
        window.setTimeout(() => (error as Partial<HTMLElement>).scrollIntoView?.({ block: 'nearest' }), SETTLE_MS);
    }
    // El campo donde ya está el foco también cuenta: si es el primero que falla, el foco se queda.
    if (first !== undefined && (here || mayLead(first))) leadToFirst(first);
    return () => {
        for (const field of own) part(field, error.id);
    };
}

/** Un campo que vuelve a escribir sus atributos mientras se corrige (el de dinero) pierde el enlace: aquí se repone. */
export function keepProblem(error: HTMLElement): void {
    for (const field of fields.get(error) ?? []) join(field, error.id);
}

if (typeof document !== 'undefined') {
    document.addEventListener(
        'click',
        (e) => {
            const on = e.target instanceof Element ? e.target.closest(ACTION) : null;
            if (on === null || on.matches(TOGGLE)) acted = null;
            else act(on);
        },
        true,
    );
    document.addEventListener(
        'submit',
        (e) => {
            const form = e.target;
            if (!(form instanceof HTMLFormElement)) return;
            act(form);
            // Guardar otra vez sin haber corregido: el error ya estaba a la vista y no vuelve a aparecer.
            window.setTimeout(() => {
                if (acted?.on !== form) return;
                const still = [...form.querySelectorAll(`[${ERROR_ATTRIBUTE}]`)].map((node) => fields.get(node)?.[0]).find((field) => field !== undefined);
                if (still !== undefined && mayLead(still)) still.focus();
            });
        },
        true,
    );
    // Quien vuelve a escribir ya sabe qué corrige.
    document.addEventListener('input', () => (acted = null), true);
}
