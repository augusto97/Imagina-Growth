import type { TFunction } from 'i18next';
import { caseDay, tookText, type CaseClock } from './cases';
import type { CaseDetail, CaseEvent, CaseRow, CaseSent } from './types';

/*
 * La historia de un caso, en palabras (0.91.0): las mismas que usa el PDF (`Cases\Support\CaseRecord::step`), para que lo que se entrega diga lo
 * que se vio en la pantalla. Lógica pura, con pruebas en `history.test.ts`.
 */

/** La persona o, si no hay, el equipo. */
const responsible = (r: { owner: string | null; team: string | null }): string | null => r.owner ?? r.team;

/** Qué pasó en ese paso. `via` es por dónde entró el caso. */
export function eventText(e: CaseEvent, via: CaseRow['via'], clock: CaseClock): string {
    const { t } = clock;
    switch (e.kind) {
        case 'opened':
            return t(`cases.history.opened.${via === 'team' ? 'chat' : via}`);
        case 'assigned': {
            const [from, to] = [responsible(e.from), responsible(e.to)];
            if (to === null) return t('cases.history.released');
            return from === null ? t('cases.history.took', { name: to }) : t('cases.history.passed', { from, to });
        }
        case 'edited':
            return e.kinds !== null ? t('cases.history.kind', { from: t(`cases.kinds.${e.kinds[0]}`).toLowerCase(), to: t(`cases.kinds.${e.kinds[1]}`).toLowerCase() }) : t('cases.history.edited');
        case 'waiting':
            if (e.on === 'customer') return t('cases.history.waitCustomer');
            return e.check_on !== null ? t('cases.history.waitOtherUntil', { day: caseDay(e.check_on, clock) }) : t('cases.history.waitOther');
        case 'extended':
            return e.from !== null ? t('cases.history.extended', { from: caseDay(e.from, clock), until: caseDay(e.until, clock) }) : t('cases.history.extendedUntil', { until: caseDay(e.until, clock) });
        case 'step':
            return t(e.done ? 'cases.history.stepDone' : 'cases.history.stepUndone');
        case 'resolved':
            if (e.took === null || e.on_time === null) return t('cases.history.resolved');
            return t(e.on_time ? 'cases.history.resolvedOnTime' : 'cases.history.resolvedLate', { took: tookText(e.took, t) });
        case 'reopened':
            return t(e.actor === 'team' ? 'cases.history.reopened' : 'cases.history.notSolved');
        case 'rated':
            return t('cases.history.rated', { rating: e.rating ?? 0 });
        default:
            return t(`cases.history.${e.kind}`);
    }
}

const ARRIVES: readonly CaseEvent['kind'][] = ['opened', 'added', 'reopened', 'rated'];

/** ¿Llegó del cliente? Lo escriba él, el agente con IA por él u otro sistema. Lo que la app mueve sola no cuenta. */
export const arrived = (e: Pick<CaseEvent, 'actor' | 'kind'>): boolean => e.actor !== 'team' && ARRIVES.includes(e.kind);

/** Quién lo hizo. */
export function eventWho(e: Pick<CaseEvent, 'actor' | 'by' | 'mine'>, c: Pick<CaseDetail, 'contact'>, t: TFunction): string {
    if (e.actor === 'customer') return c.contact?.name ?? t('cases.history.who.customer');
    if (e.actor !== 'team') return t(`cases.history.who.${e.actor}`);
    return e.mine ? t('cases.history.who.me') : (e.by ?? t('cases.someone'));
}

/** Por dónde le salió al cliente y si le llegó. */
export function sentText(sent: CaseSent, t: TFunction): { text: string; tone: 'muted' | 'read' | 'failed' } {
    if (sent.state === 'waiting') return { text: t('cases.sent.waiting'), tone: 'muted' };
    if (sent.state === 'page') return { text: t('cases.sent.page'), tone: 'muted' };
    if (sent.state === 'failed') return { text: `${sent.problem !== null ? t('cases.sent.failedWhy', { problem: sent.problem }) : t('cases.sent.failed')} ${t('cases.sent.stillThere')}`, tone: 'failed' };
    const via = sent.via === 'chat' ? 'chat' : sent.via === 'email' ? 'email' : 'whatsapp';
    return { text: t(`cases.sent.${sent.state}.${via}`), tone: sent.state === 'read' ? 'read' : 'muted' };
}
