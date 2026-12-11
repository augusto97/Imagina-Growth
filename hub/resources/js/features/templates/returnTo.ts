/**
 * `?volver=<ruta>` (0.28.0): de dónde vino quien edita una plantilla (un paso de una automatización, el asistente de una
 * campaña). Solo se vuelve a una ruta del panel, nunca a otro sitio.
 */
export function safeReturn(value: string | null | undefined): string | null {
    if (!value || !value.startsWith('/w/') || value.startsWith('//') || value.includes('\\')) return null;
    return value;
}

/** La misma ruta con `?volver=` (para abrir una plantilla sin perder de dónde se vino). */
export function withReturn(path: string, back: string | null): string {
    return back ? `${path}${path.includes('?') ? '&' : '?'}volver=${encodeURIComponent(back)}` : path;
}
