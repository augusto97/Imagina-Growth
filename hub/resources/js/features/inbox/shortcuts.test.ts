import { describe, expect, it } from 'vitest';
import { ariaShortcut, INBOX_SHORTCUTS, inboxShortcutFor, isTypingTarget, shortcutText } from './shortcuts';

const key = (k: string, mods: Partial<{ metaKey: boolean; ctrlKey: boolean; altKey: boolean; shiftKey: boolean }> = {}) => ({
    key: k,
    metaKey: false,
    ctrlKey: false,
    altKey: false,
    shiftKey: false,
    ...mods,
});

describe('atajos de la bandeja', () => {
    it('traduce cada letra a su acción', () => {
        expect(inboxShortcutFor(key('j'), false)).toBe('next');
        expect(inboxShortcutFor(key('K'), false)).toBe('previous');
        expect(inboxShortcutFor(key('a'), false)).toBe('assignMe');
        expect(inboxShortcutFor(key('t'), false)).toBe('take');
        expect(inboxShortcutFor(key('i'), false)).toBe('giveBack');
        expect(inboxShortcutFor(key('n'), false)).toBe('note');
        expect(inboxShortcutFor(key('r'), false)).toBe('reply');
        expect(inboxShortcutFor(key('e'), false)).toBe('close');
        expect(inboxShortcutFor(key('s'), false)).toBe('pending');
        expect(inboxShortcutFor(key('?', { shiftKey: true }), false)).toBe('help');
        expect(inboxShortcutFor(key('z'), false)).toBeNull();
    });

    it('elegir chats (0.88.0): X, con Mayús hasta ese y Escape para salir; nada mientras se escribe', () => {
        expect(inboxShortcutFor(key('x'), false)).toBe('pick');
        expect(inboxShortcutFor(key('X', { shiftKey: true }), false)).toBe('pickThrough');
        expect(inboxShortcutFor(key('Escape'), false)).toBe('unpick');
        expect(inboxShortcutFor(key('Escape'), true)).toBeNull();
        expect(inboxShortcutFor(key('x'), true)).toBeNull();
        expect(inboxShortcutFor(key('x', { ctrlKey: true }), false)).toBeNull();
        expect(inboxShortcutFor(key('X', { shiftKey: true, metaKey: true }), false)).toBeNull();
        expect(shortcutText(['shift', 'X'], false)).toBe('Mayús+X');
        expect(ariaShortcut(['shift', 'X'], true)).toBe('Shift+X');
        expect(ariaShortcut(['Esc'], true)).toBe('Escape');
    });

    it('no se dispara mientras se escribe, salvo ⌘J', () => {
        expect(inboxShortcutFor(key('e'), true)).toBeNull();
        expect(inboxShortcutFor(key('?', { shiftKey: true }), true)).toBeNull();
        expect(inboxShortcutFor(key('j', { metaKey: true }), true)).toBe('suggest');
        expect(inboxShortcutFor(key('j', { ctrlKey: true }), false)).toBe('suggest');
    });

    it('no confunde combinaciones con otras teclas', () => {
        expect(inboxShortcutFor(key('e', { metaKey: true }), false)).toBeNull();
        expect(inboxShortcutFor(key('e', { altKey: true }), false)).toBeNull();
        expect(inboxShortcutFor(key('E', { shiftKey: true }), false)).toBeNull();
        expect(inboxShortcutFor(key('j', { metaKey: true, shiftKey: true }), false)).toBeNull();
    });

    it('sabe dónde se escribe', () => {
        const input = document.createElement('input');
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        const textarea = document.createElement('textarea');
        const div = document.createElement('div');
        const editable = document.createElement('div');
        editable.contentEditable = 'true';
        const combo = document.createElement('button');
        combo.setAttribute('role', 'combobox');
        expect(isTypingTarget(input)).toBe(true);
        expect(isTypingTarget(textarea)).toBe(true);
        expect(isTypingTarget(checkbox)).toBe(false);
        expect(isTypingTarget(div)).toBe(false);
        expect(isTypingTarget(combo)).toBe(true);
        expect(isTypingTarget(null)).toBe(false);
    });

    it('muestra las teclas como en cada sistema', () => {
        expect(shortcutText(['mod', 'J'], true)).toBe('⌘J');
        expect(shortcutText(['mod', 'J'], false)).toBe('Ctrl+J');
        expect(ariaShortcut(['mod', 'J'], true)).toBe('Meta+J');
        expect(ariaShortcut(['?'], false)).toBe('Shift+?');
        // Cada acción tiene una sola combinación.
        expect(new Set(INBOX_SHORTCUTS.map((s) => s.keys.join('+'))).size).toBe(INBOX_SHORTCUTS.length);
    });
});
