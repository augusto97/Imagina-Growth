/* «¿Cómo te fue?» (0.92.0, docs/diseno/venta-en-el-chat.md §5). Va en el arranque de la app: no importa nada del embudo. */

export type OutcomeKey = 'answered' | 'no_answer' | 'will_tell' | 'other';
export const OUTCOMES: readonly OutcomeKey[] = ['answered', 'no_answer', 'will_tell', 'other'];
export type OutcomeNext = 'call' | 'write' | 'book' | 'none';

/** GET leads/outcome: a quién se llamó y qué se propone para seguir. */
export interface OutcomeAsk {
    /** «task:ltk_…» o «call:call_…». */
    key: string;
    kind: 'task' | 'call';
    title: string | null;
    person: { id: string; name: string | null };
    lead: string | null;
    outcome: OutcomeKey | null;
    /** La llamada ya dice si contestaron. */
    known: boolean;
    /** Cuántas veces seguidas no contestó antes de esta. */
    misses: number;
    /** Cuándo volver a llamar, según cómo le fue. */
    again: Record<OutcomeKey, string>;
}
