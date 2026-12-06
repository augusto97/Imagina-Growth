import { useEffect, useRef } from 'react';

/*
 * Atajos de la bandeja (0.19.0, competencia-experiencia.md §3 #17). Una letra sola nunca se dispara mientras se escribe
 * (en el editor, el buscador o cualquier campo); ⌘J / Ctrl+J sí, porque no escribe nada.
 */

export type InboxShortcut = 'next' | 'previous' | 'assignMe' | 'take' | 'giveBack' | 'note' | 'reply' | 'close' | 'pending' | 'suggest' | 'help';

export interface ShortcutDef {
    action: InboxShortcut;
    /** Teclas como se muestran (`mod` = ⌘ en Mac, Ctrl en lo demás). */
    keys: readonly string[];
}

/** En el orden de la hoja de atajos. */
export const INBOX_SHORTCUTS: readonly ShortcutDef[] = [
    { action: 'next', keys: ['J'] },
    { action: 'previous', keys: ['K'] },
    { action: 'reply', keys: ['R'] },
    { action: 'note', keys: ['N'] },
    { action: 'assignMe', keys: ['A'] },
    { action: 'take', keys: ['T'] },
    { action: 'giveBack', keys: ['I'] },
    { action: 'pending', keys: ['S'] },
    { action: 'close', keys: ['E'] },
    { action: 'suggest', keys: ['mod', 'J'] },
    { action: 'help', keys: ['?'] },
];

const LETTERS: Record<string, InboxShortcut> = {
    j: 'next',
    k: 'previous',
    r: 'reply',
    n: 'note',
    a: 'assignMe',
    t: 'take',
    i: 'giveBack',
    s: 'pending',
    e: 'close',
};

export interface KeyLike {
    key: string;
    metaKey: boolean;
    ctrlKey: boolean;
    altKey: boolean;
    shiftKey: boolean;
}

/** ¿El foco está en algo donde se escribe? */
export function isTypingTarget(target: EventTarget | null): boolean {
    if (typeof HTMLElement === 'undefined' || !(target instanceof HTMLElement)) return false;
    if (target.isContentEditable) return true;
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)) {
        // Una casilla o un interruptor no escriben.
        return !(target instanceof HTMLInputElement && ['checkbox', 'radio', 'button', 'submit', 'range'].includes(target.type));
    }
    const role = target.getAttribute('role');
    return role === 'textbox' || role === 'combobox' || role === 'searchbox';
}

/** La acción de una tecla, o null. */
export function inboxShortcutFor(e: KeyLike, typing: boolean): InboxShortcut | null {
    const mod = e.metaKey || e.ctrlKey;
    if (mod && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'j') return 'suggest';
    if (mod || e.altKey || typing) return null;
    if (e.key === '?') return 'help';
    if (e.shiftKey) return null;
    return LETTERS[e.key.toLowerCase()] ?? null;
}

/** «⌘ J» o «Ctrl J», para un `title` o un `aria-keyshortcuts`. */
export function shortcutText(keys: readonly string[], mac: boolean): string {
    return keys.map((k) => (k === 'mod' ? (mac ? '⌘' : 'Ctrl') : k)).join(mac ? '' : '+');
}

/** Para `aria-keyshortcuts` (la forma que piden los lectores de pantalla). */
export function ariaShortcut(keys: readonly string[], mac: boolean): string {
    return keys.map((k) => (k === 'mod' ? (mac ? 'Meta' : 'Control') : k === '?' ? 'Shift+?' : k)).join('+');
}

export function shortcutOf(action: InboxShortcut): readonly string[] {
    return INBOX_SHORTCUTS.find((s) => s.action === action)?.keys ?? [];
}

/** El chat de al lado en la lista (J el siguiente, K el anterior); sin chat abierto, el primero. null en las puntas. */
export function neighborOf(ids: readonly string[], current: string | null | undefined, delta: 1 | -1): string | null {
    const index = current ? ids.indexOf(current) : -1;
    if (index === -1) return ids[0] ?? null;
    return ids[index + delta] ?? null;
}

export type ShortcutHandlers = Partial<Record<InboxShortcut, () => void>>;

/**
 * Escucha los atajos mientras la bandeja está a la vista. Solo actúa con lo que se le pasa: sin `suggest` (la IA no
 * puede sugerir en este chat), ⌘J sigue abriendo «Pregúntale a la IA». No actúa con un diálogo o un menú abiertos.
 */
export function useInboxShortcuts(handlers: ShortcutHandlers, enabled = true): void {
    const ref = useRef(handlers);
    useEffect(() => {
        ref.current = handlers;
    });
    useEffect(() => {
        if (!enabled) return undefined;
        const listener = (event: KeyboardEvent) => {
            if (event.defaultPrevented || event.isComposing || event.repeat) return;
            const action = inboxShortcutFor(event, isTypingTarget(event.target));
            if (action === null) return;
            // Con un diálogo o un menú abiertos, las teclas son de ellos.
            if (document.querySelector('[role="dialog"][data-state="open"], [role="menu"][data-state="open"], [role="alertdialog"]')) return;
            const run = ref.current[action];
            if (!run) return;
            event.preventDefault();
            // ⌘J es también «Pregúntale a la IA» (en toda la app): aquí, con un chat donde la IA sugiere, gana sugerir.
            event.stopImmediatePropagation();
            run();
        };
        // En la fase de captura, para ganarle a ⌘J del asistente.
        window.addEventListener('keydown', listener, true);
        return () => window.removeEventListener('keydown', listener, true);
    }, [enabled]);
}
