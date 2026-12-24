import { create } from 'zustand';
import { isApiError } from '@/lib/api';
import { parseMoney, parseNumber } from '@/lib/money';
import type { AiApproval, ApprovalField, ChatEvent } from './types';

/*
 * Lo que la IA pide permiso para hacer (0.90.0, docs/diseno/conexiones-abiertas.md §5). Aquí va la lógica, con pruebas en
 * `approval.test.ts`; la tarjeta está en `ApprovalCard.tsx`.
 */

/** El tope del motivo al decir que no (`DecideApproval::WHY_MAX`). */
export const WHY_MAX = 300;

/** Las palabras de la tarjeta: las de una cotización (0.92.0) son otras, «Mandarla» y no «Hacerlo». */
export function approvalWords(approval: Pick<AiApproval, 'card'>, key: string): string {
    return `inbox.approval.${approval.card?.kind === 'quote' ? 'quote.' : ''}${key}`;
}

/** Lo que va en el campo de un dato antes de tocarlo. */
export function fieldText(field: Pick<ApprovalField, 'value'>): string {
    const { value } = field;
    return typeof value === 'string' ? value : typeof value === 'number' || typeof value === 'boolean' ? String(value) : '';
}

/** Como lo entiende el hub: un número o un valor sin puntos de miles. Lo que no se entiende va tal cual, y él dice qué le pasa. */
function clean(field: Pick<ApprovalField, 'type'>, text: string): string {
    const written = text.trim();
    if (field.type !== 'money' && field.type !== 'number' && field.type !== 'integer') return written;
    const read = written.startsWith('-') ? null : field.type === 'money' ? parseMoney(written) : parseNumber(written);
    return read === null ? written : String(read);
}

/** Solo los datos que de verdad cambiaron: con ellos se hace, y quedan en la historia como «antes» y «ahora». */
export function changesOf(fields: ApprovalField[], typed: Record<string, string>): Record<string, string> {
    return Object.fromEntries(
        fields.flatMap((f) => {
            const now = typed[f.key];
            if (!f.editable || now === undefined || clean(f, now) === clean(f, fieldText(f))) return [];
            return [[f.key, clean(f, now)] as const];
        }),
    );
}

/** Por qué no se hizo (`Support\ApprovalProblem` en el hub): el código y, si es de un dato, cuál. */
export function approvalError(e: unknown): { code: string; field: string | null } | null {
    if (!isApiError(e) || typeof e.body !== 'object' || e.body === null) return null;
    const { error, field } = e.body as { error?: unknown; field?: unknown };
    return typeof error === 'string' ? { code: error, field: typeof field === 'string' ? field : null } : null;
}

/**
 * Lo que pidió permiso para hacer, en la historia del chat: qué quería, quién lo autorizó (y qué le cambió) o quién dijo que no, si nadie
 * decidió a tiempo o si ya no hizo falta. `who`: quién decidió; vacío si no se sabe. Sin los textos (se borraron por antiguos) sigue
 * diciendo qué pasó.
 */
export function approvalEventLine(e: ChatEvent, who: string): { key: string; values: Record<string, string> } {
    const line = (key: string, values: Record<string, string> = {}) => ({ key: `inbox.timeline.${key}`, values });
    const { question = '', reply = '', decision, why, changes } = e.data;
    const asked = (key: string) => (question === '' ? line(`${key}Plain`) : line(key, { question }));
    if (e.kind === 'team_question') return asked('wanted');
    if (e.kind === 'team_question_expired') return asked('wantedExpired');
    if (e.kind === 'team_question_withdrawn') return asked(e.actor.kind === 'contact' ? 'wantedUnwanted' : 'wantedDropped');
    const team = who === '' ? 'Team' : '';
    if (decision === 'unsure') return line(`wantedUnsure${team}`, { name: who });
    if (decision === 'denied') return line(`wantedNo${team}${why ? '' : 'Plain'}`, { name: who, why: why ?? '' });
    if (reply === '') return line(`wantedYes${team}Plain`, { name: who });
    return changes ? line(`wantedYes${team}Changed`, { name: who, reply, changes }) : line(`wantedYes${team}`, { name: who, reply });
}

/* ---- Lo que se está cambiando o el motivo a medias ---- */

interface ApprovalDraft {
    /** Qué se está haciendo con ella: verla, cambiarle algo o decir que no. */
    step: 'look' | 'change' | 'deny';
    typed: Record<string, string>;
    why: string;
}

const EMPTY: ApprovalDraft = { step: 'look', typed: {}, why: '' };

/** Sobrevive a cambiar de chat y a que la tarjeta se vuelva a pintar, como la respuesta de una pregunta. Solo en memoria. */
export const useApprovalDrafts = create<{ drafts: Record<string, ApprovalDraft> }>()(() => ({ drafts: {} }));

export const approvalDraft = (drafts: Record<string, ApprovalDraft>, id: string): ApprovalDraft => drafts[id] ?? EMPTY;

export function keepApproval(id: string, change: Partial<ApprovalDraft>): void {
    useApprovalDrafts.setState(({ drafts }) => ({ drafts: { ...drafts, [id]: { ...approvalDraft(drafts, id), ...change } } }));
}

export function dropApproval(id: string): void {
    useApprovalDrafts.setState(({ drafts }) => ({ drafts: Object.fromEntries(Object.entries(drafts).filter(([key]) => key !== id)) }));
}
