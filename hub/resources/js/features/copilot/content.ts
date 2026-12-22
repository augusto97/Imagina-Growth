/*
 * Lo que escribió la IA desde un editor, en bloques para leerlo y copiarlo (0.81.0). Cada tipo guarda su forma (variantes,
 * el cuerpo de un WhatsApp, un correo por secciones, una página): de todas salen sus textos, sin las claves técnicas.
 */

/** Claves que no son texto para la persona: el tipo de sección, a dónde va un botón, los datos de las variables… */
const TECHNICAL = new Set(['type', 'link', 'source', 'category', 'problems', 'left_out', 'variables', 'kind', 'key', 'index']);

function strings(value: unknown): string[] {
    if (typeof value === 'string') return value.trim() !== '' ? [value.trim()] : [];
    if (Array.isArray(value)) return value.flatMap(strings);
    if (value !== null && typeof value === 'object') return Object.entries(value).flatMap(([key, v]) => (TECHNICAL.has(key) ? [] : strings(v)));
    return [];
}

export function contentBlocks(output: unknown): string[] {
    if (output === null || typeof output !== 'object') return strings(output);
    const { text, body, ...rest } = output as Record<string, unknown>;
    // Un WhatsApp trae el mismo cuerpo dos veces: con los datos del contacto (`text`) y numerado para Meta (`body`).
    const parts = [typeof text === 'string' && text.trim() !== '' ? text : body, ...Object.entries(rest).filter(([key]) => !TECHNICAL.has(key)).map(([, v]) => v)];
    return parts.flatMap((part) => (Array.isArray(part) ? part.map((item) => strings(item).join('\n')) : [strings(part).join('\n')])).filter((block) => block !== '');
}
