import type { TFunction } from 'i18next';

/** Lo que cabe en dos renglones del celular. */
const FITS = 62;

/**
 * Los primeros nombres de una lista y cuántos faltan: «Urgencia, Brackets, Estética dental y 3 más». Entran hasta `max` y los que
 * quepan; las preguntas van seguidas, sin coma.
 */
export function firstNames(t: TFunction, names: readonly string[], max = 3): string {
    const shown = names.slice(0, max).filter((_, i) => i === 0 || names.slice(0, i + 1).join(', ').length <= FITS);
    const comma = shown.every((n) => n.endsWith('?')) ? ' ' : ', ';
    if (names.length > shown.length) return t('kits.line.more', { names: shown.join(comma), count: names.length - shown.length });
    return shown.length > 1 ? t('kits.line.and', { names: shown.slice(0, -1).join(comma), last: shown.at(-1) }) : (shown[0] ?? '');
}
