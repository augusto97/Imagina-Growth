/*
 * Emojis del editor de la bandeja (0.9.0): los que más se usan para atender clientes, por grupos. Sin librería: el
 * sistema los dibuja.
 */
export const EMOJI_GROUPS: { key: 'faces' | 'hands' | 'business' | 'symbols'; emojis: string[] }[] = [
    { key: 'faces', emojis: ['😊', '😀', '😁', '😂', '🤣', '😅', '😉', '😍', '🥰', '😘', '🤗', '🤩', '😎', '🤔', '😌', '😴', '😢', '😭', '😮', '😳', '🙏', '😇', '🥳', '😬'] },
    { key: 'hands', emojis: ['👍', '👌', '👏', '🙌', '🤝', '👋', '✌️', '🤞', '💪', '👉', '👇', '☝️', '✍️', '🫶', '👀', '🙋'] },
    { key: 'business', emojis: ['🛒', '🛍️', '📦', '🚚', '💳', '💵', '🏷️', '🎁', '📅', '⏰', '📍', '📞', '📲', '💬', '📝', '📄', '🧾', '🏪', '🔥', '⭐', '✨', '🎉', '💯', '🆕'] },
    { key: 'symbols', emojis: ['✅', '❌', '⚠️', '❗', '❓', 'ℹ️', '➡️', '⬇️', '❤️', '💙', '💚', '💛', '🧡', '💜', '🖤', '🤍'] },
];

/** Mete el emoji donde está el cursor (o al final) y devuelve el texto y la nueva posición del cursor. */
export function insertAt(text: string, insert: string, start: number | null, end: number | null): { text: string; cursor: number } {
    const from = start === null ? text.length : Math.max(0, Math.min(start, text.length));
    const to = end === null ? from : Math.max(from, Math.min(end, text.length));
    return { text: text.slice(0, from) + insert + text.slice(to), cursor: from + insert.length };
}
