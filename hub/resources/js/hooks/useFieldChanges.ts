import { QueryClientContext } from '@tanstack/react-query';
import { useContext, useEffect, useRef, type RefObject } from 'react';

type Value = string | boolean;

const FIELDS = 'input, textarea, select, [contenteditable="true"], [role="switch"], [role="checkbox"]';
/** No guardan nada: un buscador, lo que solo se lee y los que no son un campo. */
const NOT_A_FIELD = 'input[type="search"], input[type="hidden"], input[type="button"], input[type="submit"], [readonly], [role="searchbox"], [role="combobox"], [role="search"] *';
const FOOTER = '[data-igr-footer]';

function valueOf(field: Element): Value {
    if (field instanceof HTMLInputElement) return field.type === 'checkbox' || field.type === 'radio' ? field.checked : field.value;
    if (field instanceof HTMLTextAreaElement || field instanceof HTMLSelectElement) return field.value;
    return field.getAttribute('aria-checked') ?? field.textContent;
}

/**
 * ¿La persona cambió algún campo de esta caja y no lo ha guardado? Lo usan los diálogos y cajones para no botar lo escrito
 * (0.84.0), sin que cada pantalla lleve su propia cuenta:
 *
 * - Compara con lo que había justo antes de tocar cada campo: si se deja como estaba, no cuenta. Lo que se llena solo (los datos
 *   que llegan del hub, un precio que se calcula) tampoco.
 * - Solo mira lo que se guarda con un botón: los campos de un `<form>` o de una caja con pie (`DialogFooter`, `SheetFooter`). Un
 *   filtro que se aplica al momento no se pierde al cerrar.
 * - Al pasar de paso con un botón del pie («Siguiente»), lo del paso anterior sigue contando aunque ya no se vea.
 * - Deja de contar cuando el hub responde que lo guardó, aunque la caja siga abierta, y con «Cancelar» (`cancelLabel`), que ya es
 *   una respuesta.
 */
export function useFieldChanges(box: RefObject<HTMLElement | null>, { footer = true, cancelLabel }: { footer?: boolean; cancelLabel?: string } = {}): () => boolean {
    const before = useRef(new Map<Element, Value>());
    /** Lo que la persona cambió y cuándo fue la última vez. */
    const touched = useRef(new Map<Element, number>());
    /** Lo cambiado en un paso anterior, que ya no está en la página. */
    const carried = useRef(new Set<Element>());
    const actedAt = useRef(-Infinity);
    const client = useContext(QueryClientContext);

    useEffect(() => {
        const node = box.current;
        if (!node) return;
        const forget = (field: Element) => {
            touched.current.delete(field);
            carried.current.delete(field);
        };
        // Antes de cada toque o tecla: cómo está cada campo que la persona todavía no ha cambiado.
        const look = () => {
            for (const field of node.querySelectorAll(FIELDS)) {
                if (!touched.current.has(field)) before.current.set(field, valueOf(field));
            }
        };
        const change = (e: Event) => {
            const field = e.target instanceof Element ? e.target.closest(FIELDS) : null;
            if (field && !field.matches(NOT_A_FIELD)) touched.current.set(field, performance.now());
        };
        const click = (e: Event) => {
            const target = e.target instanceof Element ? e.target : null;
            if (target?.closest('[role="switch"], [role="checkbox"]')) change(e);
            const button = target?.closest('button');
            if (!button) return;
            const foot = button.closest(FOOTER);
            if (cancelLabel !== undefined && button.textContent.trim() === cancelLabel) {
                const area = foot ? node : (button.closest('form') ?? button.parentElement);
                for (const field of [...touched.current.keys()]) if (!field.isConnected || area?.contains(field)) forget(field);
                return;
            }
            if (foot || button.type === 'submit') actedAt.current = performance.now();
            if (foot) for (const field of touched.current.keys()) if (node.contains(field) && before.current.get(field) !== valueOf(field)) carried.current.add(field);
        };
        const submit = () => {
            actedAt.current = performance.now();
        };
        const steps = ['pointerdown', 'focusin', 'keydown'] as const;
        for (const type of steps) node.addEventListener(type, look, true);
        for (const type of ['input', 'change'] as const) node.addEventListener(type, change, true);
        node.addEventListener('click', click, true);
        node.addEventListener('submit', submit, true);
        return () => {
            for (const type of steps) node.removeEventListener(type, look, true);
            for (const type of ['input', 'change'] as const) node.removeEventListener(type, change, true);
            node.removeEventListener('click', click, true);
            node.removeEventListener('submit', submit, true);
        };
    }, [box, cancelLabel]);

    useEffect(() => {
        if (!client) return;
        const sent = new Map<number, { at: number; values: Map<Element, Value> }>();
        return client.getMutationCache().subscribe((event) => {
            if (event.type !== 'updated') return;
            const id = event.mutation.mutationId;
            const now = performance.now();
            if (event.action.type === 'pending') {
                if (now - actedAt.current < 2000) sent.set(id, { at: now, values: new Map([...touched.current.keys()].map((field) => [field, valueOf(field)])) });
                return;
            }
            if (event.action.type !== 'success' && event.action.type !== 'error') return;
            const saved = sent.get(id);
            sent.delete(id);
            if (saved === undefined || event.action.type === 'error') return;
            for (const [field, value] of saved.values) {
                carried.current.delete(field);
                // Lo que siguió escribiendo mientras se guardaba sigue sin guardar, contra lo que se mandó.
                if ((touched.current.get(field) ?? 0) > saved.at) before.current.set(field, value);
                else touched.current.delete(field);
            }
        });
    }, [client]);

    return () => {
        const node = box.current;
        if (!node) return false;
        const saves = footer && node.querySelector(FOOTER) !== null;
        return [...touched.current.keys()].some((field) => {
            if (!node.contains(field)) return carried.current.has(field);
            if (before.current.get(field) === valueOf(field)) return false;
            const form = field.closest('form');
            return saves || (form !== null && node.contains(form));
        });
    };
}
