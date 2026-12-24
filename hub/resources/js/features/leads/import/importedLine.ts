import type { TFunction } from 'i18next';
import { type ImportSource, SOURCES } from './api';
import { GUIDES } from './logic';

/** «Kommo», «una hoja de cálculo» u «otro programa»: de dónde vino, para decirlo dentro de una frase. */
export function programName(source: unknown, t: TFunction): string {
    const known = SOURCES.includes(source as ImportSource) ? (source as ImportSource) : 'other';
    return GUIDES[known].name ?? t(`leadsImport.from.${known as 'sheet' | 'other'}`);
}

const HAPPENED = ['joined', 'completed', 'born', 'won', 'lost'];

/** Lo que dice la historia de un lead que vino de otro programa: de cuál, en qué iba allá y cuándo se creó, se ganó o se perdió. */
export function importedLine(data: Record<string, unknown>, t: TFunction): string {
    const word = (key: string): string => (typeof data[key] === 'string' ? data[key].trim() : '');
    const kind = HAPPENED.includes(word('outcome')) ? word('outcome') : 'created';
    const [stage, pipeline, status] = [word('stage'), word('pipeline'), word('status')];
    const where = stage !== '' ? t(pipeline !== '' ? 'leadsImport.timeline.stageIn' : 'leadsImport.timeline.stage', { stage, pipeline }) : status !== '' ? t('leadsImport.timeline.status', { status }) : null;
    return [[t(`leadsImport.timeline.${kind}`, { from: programName(data.from, t) }), where].filter(Boolean).join(': '), word('reason')].filter(Boolean).join(' · ');
}
