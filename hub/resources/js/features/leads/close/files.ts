import { numberFormat } from '@/lib/intlCache';
import type { LeadFiles } from './types';

/* Los archivos de una venta (0.92.0, docs/diseno/venta-en-el-chat.md §7). */

/** Lo mismo que acepta el hub (`InboxMedia`); en el celular ofrece la cámara y la galería. */
export const FILE_TYPES = 'image/*,application/pdf,.doc,.docx,.xls,.xlsx,audio/*,video/*';

/** «72 KB», «1,4 MB». */
export function fileSize(bytes: number, locale: string): string {
    const kb = bytes / 1024;
    return kb < 1024 ? `${numberFormat(locale, { maximumFractionDigits: 0 }).format(Math.max(1, kb))} KB` : `${numberFormat(locale, { maximumFractionDigits: 1 }).format(kb / 1024)} MB`;
}

/** Por qué no se pueden subir, dicho antes de mandarlos: cada uno tiene su tope y juntos también. */
export function uploadProblem(files: readonly File[], have: number, limits: LeadFiles['limits']): { key: 'heavy' | 'many' | 'full' | 'together'; values: Record<string, string | number> } | null {
    const mb = 1024 * 1024;
    const heavy = files.find((f) => f.size > limits.fileMb * mb);
    if (heavy) return { key: 'heavy', values: { name: heavy.name, max: limits.fileMb } };
    if (files.length > limits.files) return { key: 'many', values: { max: limits.files } };
    if (have + files.length > limits.max) return { key: 'full', values: { max: limits.max, have } };
    if (files.reduce((sum, f) => sum + f.size, 0) > limits.totalMb * mb) return { key: 'together', values: { max: limits.totalMb } };
    return null;
}
