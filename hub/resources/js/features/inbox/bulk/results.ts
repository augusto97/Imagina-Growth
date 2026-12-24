import { dateTimeFormat } from '@/lib/intlCache';
import type { LaterPresetKey } from '../later';
import { type ClockContext, clockText, timeText } from '../teamStatus';

/*
 * Lo que se pide para varios chats y cómo se dice lo que pasó (0.88.0, docs/diseno/equipo-en-orden.md §2.1): qué cambió, cuántos siguen
 * igual y por qué. El hub decide (`BulkChats`); aquí solo van las palabras. Lógica pura, con pruebas en `results.test.ts`.
 */

/** Lo de cada acción (`InboxBulkController@store`). */
export type BulkRequest =
    | { action: 'assign'; user_id: string | null }
    | { action: 'assign'; team_id: string }
    | { action: 'labels'; labels_add: string[]; labels_remove: string[] }
    | { action: 'snooze'; preset: LaterPresetKey }
    | { action: 'snooze'; at: string }
    /** `outcome`: cómo terminaron, el mismo para todos. */
    | { action: 'close'; outcome?: string }
    | { action: 'read' }
    | { action: 'give_back' }
    | { action: 'quick_reply'; quick_reply_id: string };

/** Por qué un chat se quedó como estaba (`BulkChats::REASONS`). */
export type BulkReason = 'same' | 'closed' | 'review' | 'taken' | 'gone' | 'labels_full' | 'someone_elses' | 'ai_on' | 'no_ai' | 'steps' | 'failed';

export interface BulkResult {
    done: number;
    skipped: { reason: BulkReason; count: number }[];
    /** Lo que no se pudo de una respuesta rápida, en palabras. */
    missing: { text: string; count: number }[];
    /** Con qué se deshace, si algo cambió. */
    undo: string | null;
    /** Los que pasaron a un equipo y nadie recibió todavía. */
    queued: number;
    /** Al posponer: cuándo vuelven. */
    until?: string;
}

/** A quién o con qué se hizo, para decirlo: la persona, el equipo, la respuesta rápida o cómo terminaron los chats. */
export interface BulkNames {
    name?: string;
    me?: boolean;
}

export interface BulkText {
    title: string;
    detail?: string;
}

/** «4:00 p. m.» si es hoy; si no, «mié 18, 9:00 a. m.». Para el menú, donde «Mañana a las 9» ya va escrito al lado. */
export function shortTime(iso: string, clock: ClockContext): string {
    const { locale, timeZone, now } = clock;
    const day = (at: Date) => dateTimeFormat(locale, { weekday: 'short', day: 'numeric', timeZone }).format(at);
    const at = day(new Date(iso));
    return at === day(now) ? timeText(iso, clock) : `${at}, ${timeText(iso, clock)}`;
}

const listOf = (parts: string[], locale: string) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(parts);

/** «ya estaban cerrados» o, si son varios motivos, «2 ya estaban cerrados y 1 lo tomó otra persona». */
function whyText(skipped: BulkResult['skipped'], { t, locale }: ClockContext): string {
    const [first] = skipped;
    if (skipped.length === 1 && first) return t(`inboxBulk.why.${first.reason}`, { count: first.count });
    return listOf(skipped.map((s) => `${s.count} ${t(`inboxBulk.why.${s.reason}`, { count: s.count })}`), locale);
}

function doneKey(request: BulkRequest, names: BulkNames): string {
    if (request.action === 'close' && request.outcome !== undefined) return 'closeAs';
    if (request.action !== 'assign') return request.action;
    if ('team_id' in request) return 'team';
    if (request.user_id === null) return 'unassign';
    return names.me ? 'assignMe' : 'assign';
}

/** Lo que dice el aviso al terminar. */
export function bulkText(request: BulkRequest, result: BulkResult, names: BulkNames, clock: ClockContext): BulkText {
    const { t, locale } = clock;
    const kept = result.skipped.reduce((sum, s) => sum + s.count, 0);
    const missing = result.missing.map((m) => t('inboxBulk.result.missing', { text: m.text, chats: t('inboxBulk.result.chats', { count: m.count }) }));
    if (result.done === 0) {
        const why = kept > 0 ? `${whyText(result.skipped, clock)}.` : '';
        return { title: t('inboxBulk.result.none'), detail: [why.charAt(0).toLocaleUpperCase(locale) + why.slice(1), ...missing].filter(Boolean).join(' ') || undefined };
    }
    const values = { count: result.done, name: names.name ?? '', when: result.until ? clockText(result.until, clock) : '' };
    const detail = [
        result.queued > 0 ? t('inboxBulk.result.queued', { count: result.queued, name: names.name ?? '' }) : '',
        kept > 0 ? t('inboxBulk.result.kept', { count: kept, why: whyText(result.skipped, clock) }) : '',
        ...missing,
    ];
    return { title: t(`inboxBulk.done.${doneKey(request, names)}`, values), detail: detail.filter(Boolean).join(' ') || undefined };
}

/** Lo que dice «Deshacer»: cuántos volvieron y cuántos no, porque alguien ya los cambió. */
export function undoText({ undone, kept }: { undone: number; kept: number }, { t }: Pick<ClockContext, 't'>): BulkText {
    if (undone === 0) return { title: t('inboxBulk.result.undoNone') };
    return { title: t('inboxBulk.result.undone', { count: undone }), detail: kept > 0 ? t('inboxBulk.result.undoKept', { count: kept }) : undefined };
}

/** Los que se quedan elegidos para hacerles algo más: etiquetar o marcar como leídos casi nunca es lo único. */
export function keepsPicks(request: BulkRequest, result: Pick<BulkResult, 'done'>): boolean {
    return result.done === 0 || request.action === 'labels' || request.action === 'read';
}
