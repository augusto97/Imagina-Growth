import type { ImportSource, ImportStatus, ImportTotals, LeadImport, Match } from './api';

/* Reglas de «Traer mi embudo» (0.92.0): los pasos de cada programa, por dónde se abre y qué falta. El servidor las vuelve a revisar. */

/** Los pasos para bajar el archivo (`leadsImport.how.*`), leídos de la ayuda oficial de cada programa el 24 de diciembre de 2026. */
export const GUIDES: Record<ImportSource, { name: string | null; steps: number; note?: boolean; help?: string; english?: boolean }> = {
    kommo: { name: 'Kommo', steps: 3, note: true, help: 'https://support.kommo.com/docs/data-export', english: true },
    hubspot: { name: 'HubSpot', steps: 4, help: 'https://knowledge.hubspot.com/es/import-and-export/export-records' },
    pipedrive: { name: 'Pipedrive', steps: 4, note: true, help: 'https://support.pipedrive.com/es/article/exporting-data-from-pipedrive' },
    zoho: { name: 'Zoho CRM', steps: 2, note: true },
    bitrix24: { name: 'Bitrix24', steps: 3, note: true, help: 'https://helpdesk.bitrix24.com/open/19804796/', english: true },
    clientify: { name: 'Clientify', steps: 3, note: true, help: 'https://ayuda.clientify.com/es/articles/11138173-new-como-exportar-oportunidades' },
    sheet: { name: null, steps: 3 },
    other: { name: null, steps: 2, note: true },
};

/** Los pasos que van en la dirección (`?paso=`), después de subir el archivo. */
export const STEPS = ['columnas', 'etapas', 'revisar'] as const;
export type Step = (typeof STEPS)[number];

const COLUMN_GAPS = ['reach', 'link', 'order', 'stages'];

/** El paso donde se arregla lo que falta. */
export const stepOfGap = (what: string): Step => (COLUMN_GAPS.includes(what) ? 'columnas' : 'etapas');

/** En cuál se abre: el que diga la dirección y, si no, donde iba. */
export function currentStep(asked: string | null, status: ImportStatus): Step {
    if ((STEPS as readonly string[]).includes(asked ?? '')) return asked as Step;
    return status === 'ready' || status === 'checking' ? 'revisar' : 'columnas';
}

/** Las columnas que dicen ser lo mismo que una anterior, si eso solo puede salir de una: su lugar → el de la otra. */
export function repeatedColumns(columns: readonly string[], many: readonly string[]): Map<number, number> {
    const seen = new Map<string, number>();
    const repeated = new Map<number, number>();
    columns.forEach((field, i) => {
        if (many.includes(field)) return;
        const first = seen.get(field);
        if (first === undefined) seen.set(field, i);
        else repeated.set(i, first);
    });
    return repeated;
}

/** «03/04/2026» leída con el día y con el mes primero, en fechas que se pueden escribir con letras. */
export function bothReadings(example: string): { dmy: Date; mdy: Date } | null {
    const parts = /(\d{1,2})\D(\d{1,2})\D(\d{4}|\d{2})/.exec(example);
    if (!parts) return null;
    const [a, b, y] = [Number(parts[1]), Number(parts[2]), Number(parts[3])];
    const year = y < 100 ? 2000 + y : y;
    return { dmy: new Date(Date.UTC(year, b - 1, a)), mdy: new Date(Date.UTC(year, a - 1, b)) };
}

/** Las ventas nuevas: el mismo número que suman las cifras de arriba. */
export const brought = (t: ImportTotals): number => t.open + t.won + t.lost;

/** ¿Hay algo que traer? También cuenta lo que se escribe en una venta que ya está. */
export const entering = (t: ImportTotals): number => brought(t) + t.completed + t.joined;

/** Las clases de filas que hay que contar aparte, en el orden en que importan. */
export const ROW_KINDS = ['rejected', 'incomplete', 'joined', 'completed', 'kept', 'repeated', 'known', 'skipped'] as const;

/** Cuánto va, de 0 a 1; null si todavía no se sabe. */
export function progressOf(job: Pick<LeadImport, 'status' | 'rows' | 'done' | 'totals' | 'undo'>): number | null {
    if (job.status === 'undoing') {
        const all = brought(job.totals);
        return all === 0 || !job.undo ? null : Math.min(0.99, (job.undo.leads + job.undo.kept_leads) / all);
    }
    return job.rows === 0 || job.done === 0 ? null : Math.min(0.99, job.done / job.rows);
}

/** ¿Hay algo que emparejar? */
export const hasMatches = (match: Match): boolean => match.stages.length > 0 || match.statuses.length > 0 || match.owners.length > 0 || match.reasons.length > 0 || match.pipelines.some((p) => p.name !== '');
