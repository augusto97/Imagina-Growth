/*
 * El formato de WhatsApp de un mensaje, sin textos de i18n: lo usan «Pruébalo en vivo» del agente y la vista previa del
 * chat de la web (`features/onsite/ChatPreview.tsx`) sin cargar los textos del agente con esa pantalla (docs/rendimiento.md §7.1).
 */

/**
 * Un pedazo del mensaje como lo pinta WhatsApp: texto normal, *negrita*, _cursiva_, ~tachado~, ```monoespaciado``` (o
 * `código` en línea, 0.27.0) o un enlace (solo http y https).
 */
export type ChatPiece = {
    kind: 'text' | 'bold' | 'italic' | 'strike' | 'mono' | 'link';
    text: string;
};

/**
 * El texto de una respuesta en pedazos con el formato de WhatsApp (0.6.0), para que «Pruébalo en vivo» se vea como le
 * llega al cliente y no con asteriscos sueltos. Sin HTML: la vista arma los elementos con estos pedazos.
 */
export function chatPieces(text: string): ChatPiece[] {
    const out: ChatPiece[] = [];
    // El monoespaciado va primero: lo que hay adentro (asteriscos, enlaces) se muestra tal cual, como en WhatsApp.
    const pattern = /```([\s\S]+?)```|`([^`\n]+)`|(https?:\/\/[^\s]+)|\*([^*\n]+)\*|(?<![\p{L}\p{N}])_([^_\n]+)_(?![\p{L}\p{N}])|~([^~\n]+)~/giu;
    let last = 0;
    for (const m of text.matchAll(pattern)) {
        const at = m.index;
        if (at > last) out.push({ kind: 'text', text: text.slice(last, at) });
        if (m[1] !== undefined || m[2] !== undefined) out.push({ kind: 'mono', text: m[1] ?? m[2] ?? '' });
        else if (m[3] !== undefined) {
            // Un punto o una coma pegados al final no son parte del enlace.
            const url = m[3].replace(/[.,;:!?)]+$/u, '');
            out.push({ kind: 'link', text: url });
            if (url.length < m[3].length) out.push({ kind: 'text', text: m[3].slice(url.length) });
        } else if (m[4] !== undefined) out.push({ kind: 'bold', text: m[4] });
        else if (m[5] !== undefined) out.push({ kind: 'italic', text: m[5] });
        else if (m[6] !== undefined) out.push({ kind: 'strike', text: m[6] });
        last = at + m[0].length;
    }
    if (last < text.length) out.push({ kind: 'text', text: text.slice(last) });
    return out;
}
