import { useEffect, useRef } from 'react';
import { isMacPlatform } from '@/components/layout/Sidebar';
import { goPending, isTypingTarget, modalOpen, overlayOpen } from '@/hooks/useShortcuts';

export { isTypingTarget };

/*
 * Atajos de la bandeja (0.19.0, competencia-experiencia.md §3 #17). Una letra sola nunca se dispara mientras se escribe
 * (en el editor, el buscador o cualquier campo); ⌘J / Ctrl+J sí, porque no escribe nada. Tampoco la que sigue a una «g»
 * (0.84.0): esa es de la navegación (`useShortcuts`), y «g e» cerraba el chat en lugar de abrir Equipo.
 *
 * ⌘Z / Ctrl+Z deshace el último envío (0.88.0) con la caja del editor vacía; con algo escrito, en esa caja o en cualquier otra,
 * sigue siendo la de deshacer lo escrito.
 *
 * ⌘F / Ctrl+F busca en el chat (0.88.0), también mientras se escribe. Con la barra ya abierta no se toca: la segunda vez abre la del
 * navegador, que es la que necesita quien busca en toda la página. En Mac, Ctrl+F mueve el cursor y se deja en paz.
 */

export type InboxShortcut = 'next' | 'previous' | 'assignMe' | 'take' | 'giveBack' | 'note' | 'reply' | 'close' | 'pending' | 'suggest' | 'undoSend' | 'search' | 'pick' | 'pickThrough' | 'unpick' | 'help';

export interface ShortcutDef {
    action: InboxShortcut;
    /** Teclas como se muestran (`mod` = ⌘ en Mac, Ctrl en lo demás; `shift` = Mayús). */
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
    { action: 'search', keys: ['mod', 'F'] },
    { action: 'undoSend', keys: ['mod', 'Z'] },
    // Varios chats a la vez (0.88.0, `bulk/`).
    { action: 'pick', keys: ['X'] },
    { action: 'pickThrough', keys: ['shift', 'X'] },
    { action: 'unpick', keys: ['Esc'] },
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
    x: 'pick',
};

export interface KeyLike {
    key: string;
    metaKey: boolean;
    ctrlKey: boolean;
    altKey: boolean;
    shiftKey: boolean;
}

/** ¿Es la caja del editor de un chat, sin nada escrito? */
export function isEmptyComposer(target: EventTarget | null): boolean {
    return target instanceof HTMLTextAreaElement && target.id.startsWith('inbox-composer-') && target.value === '';
}

/** La acción de una tecla, o null. `empty`: se está en la caja del editor, vacía. */
export function inboxShortcutFor(e: KeyLike, typing: boolean, empty = false, mac = false): InboxShortcut | null {
    const mod = e.metaKey || e.ctrlKey;
    if ((mac ? e.metaKey && !e.ctrlKey : e.ctrlKey && !e.metaKey) && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'f') return 'search';
    if (mod && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'j') return 'suggest';
    if (mod && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'z') return typing && !empty ? null : 'undoSend';
    if (mod || e.altKey || typing) return null;
    if (e.key === '?') return 'help';
    if (e.key === 'Escape') return 'unpick';
    if (e.shiftKey) return e.key.toLowerCase() === 'x' ? 'pickThrough' : null;
    return LETTERS[e.key.toLowerCase()] ?? null;
}

/** Una tecla como está escrita en el teclado. */
export function keyName(key: string, mac: boolean): string {
    if (key === 'mod') return mac ? '⌘' : 'Ctrl';
    if (key === 'shift') return mac ? '⇧' : 'Mayús';
    return key;
}

/** «⌘ J» o «Ctrl J», para un `title` o un `aria-keyshortcuts`. */
export function shortcutText(keys: readonly string[], mac: boolean): string {
    return keys.map((k) => keyName(k, mac)).join(mac ? '' : '+');
}

/** Cómo le dice `aria-keyshortcuts` a las teclas que aquí se escriben distinto. */
const ARIA_KEYS: Record<string, string> = { shift: 'Shift', Esc: 'Escape', '?': 'Shift+?' };

/** Para `aria-keyshortcuts` (la forma que piden los lectores de pantalla). */
export function ariaShortcut(keys: readonly string[], mac: boolean): string {
    return keys.map((k) => (k === 'mod' ? (mac ? 'Meta' : 'Control') : (ARIA_KEYS[k] ?? k))).join('+');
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
 * puede sugerir en este chat), ⌘J sigue abriendo «Pregúntale a la IA». No actúa con un diálogo, un menú o una lista
 * abiertos, ni con la letra que sigue a una «g».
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
            const action = inboxShortcutFor(event, isTypingTarget(event.target), isEmptyComposer(event.target), isMacPlatform());
            if (action === null) return;
            // Con un diálogo o un menú abiertos, las teclas son de ellos; una letra sola tampoco actúa con una lista abierta
            // ni después de una «g».
            if (action === 'suggest' || action === 'search' ? modalOpen() : goPending() || overlayOpen()) return;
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
