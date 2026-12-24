import type { BadgeProps } from '@/components/ui/badge';
import { formatMoney } from '@/lib/format';
import type { QuoteTask } from './open';
import type { QuoteRow, QuoteState } from './types';

/** El color de cada estado, el mismo en el chat, en el perfil, en la lista y en la cotización abierta. */
export const STATE_TONE: Record<QuoteState, BadgeProps['variant']> = { draft: 'secondary', sent: 'info', viewed: 'default', accepted: 'success', declined: 'outline', expired: 'warning', cancelled: 'outline' };

/** Un borrador se sigue escribiendo; lo que el cliente ya tiene se mira primero. */
export const isDraft = (quote: Pick<QuoteRow, 'state'>): boolean => quote.state === 'draft';

/** Las que esperan una respuesta de la persona. */
export const isWaiting = (quote: Pick<QuoteRow, 'state'>): boolean => quote.state === 'sent' || quote.state === 'viewed';

/** Cuánto es. Null si todavía no tiene ningún precio: «$0» diría que es gratis, y lo que falta ya se dice al lado. */
export const amountOf = (q: Pick<QuoteRow, 'total' | 'currency' | 'missing'>, locale: string): string | null => (q.missing > 0 && Number(q.total) === 0 ? null : formatMoney(q.total, q.currency, locale));

/** Cómo se llama el botón que cobra lo que sigue; null si hoy no hay nada que cobrarle o ya viene un pago en camino. */
export function chargeKey(q: Pick<QuoteRow, 'state' | 'money' | 'can'>): 'chargeDeposit' | 'chargeLeft' | 'charge' | null {
    const due = q.money;
    if (due === null || due.kind === null || due.processing || !q.can.pay) return null;
    // A una que todavía espera respuesta solo se le cobra con un enlace: al pagarlo la acepta. Una aceptada también se cobra por fuera.
    if (q.state !== 'accepted' && !q.can.charge) return null;
    return due.kind === 'deposit' ? 'chargeDeposit' : Number(due.paid) > 0 ? 'chargeLeft' : 'charge';
}

export interface QuickAction {
    /** La clave, dentro de `quoteStrip.do`. */
    key: 'continue' | 'remind' | 'renew' | NonNullable<ReturnType<typeof chargeKey>>;
    task?: QuoteTask;
}

/** Lo que se espera antes de proponer un recordatorio: a quien se la acaban de mandar o la está mirando no se le insiste. */
const REMIND_AFTER_MS = 60 * 60_000;

/** Ya es hora de recordársela. Antes también se puede, pero no se propone. */
export function timeToRemind(q: Pick<QuoteRow, 'sent_at' | 'viewed_at' | 'reminded_at' | 'can'>, now: Date): boolean {
    const last = Math.max(...[q.sent_at, q.viewed_at, q.reminded_at].map((at) => (at === null ? 0 : Date.parse(at))));
    return q.can.remind && now.getTime() - last >= REMIND_AFTER_MS;
}

/** Lo que sigue con ella, lo más importante primero. Vacío: no hay nada por hacer y solo se mira. */
export function quickActions(q: QuoteRow, now: Date): QuickAction[] {
    if (q.state === 'draft') return [{ key: 'continue' }];
    if (q.state === 'expired') return q.can.renew ? [{ key: 'renew', task: 'renovar' }] : [];
    const charge = chargeKey(q);
    return [...(timeToRemind(q, now) ? [{ key: 'remind', task: 'recordar' } as const] : []), ...(charge !== null ? [{ key: charge, task: 'cobrar' } as const] : [])];
}

export interface StateLine {
    /** La clave, dentro de `quoteStrip.now`. */
    key: string;
    /** Cuándo pasó: se dice «hace 10 minutos». */
    ago?: string;
    /** Hasta qué día vale. */
    day?: string;
    count?: number;
}

/** Qué pasa hoy con ella, en una frase: lo último que importa y no toda su historia. */
export function stateLine(q: QuoteRow): StateLine {
    if (q.state === 'draft') return q.missing > 0 ? { key: 'draftMissing', count: q.missing } : { key: 'draft', ago: q.updated_at ?? undefined };
    if (q.state === 'accepted') {
        if (q.money?.processing) return { key: 'processing' };
        if (q.money !== null && q.money.kind === null && Number(q.money.paid) > 0) return { key: 'paid', ago: q.money.paid_at ?? undefined };
        if (q.money !== null && Number(q.money.paid) > 0) return { key: 'partlyPaid' };
        return { key: 'accepted', ago: q.accepted_at ?? undefined };
    }
    if (q.state === 'viewed') return { key: 'viewed', ago: q.viewed_at ?? undefined };
    if (q.state === 'sent') return { key: 'sent', ago: q.sent_at ?? undefined };
    if (q.state === 'declined') return { key: 'declined', ago: q.decline?.at ?? undefined };
    if (q.state === 'expired') return { key: 'expired', day: q.valid_until ?? undefined };
    return { key: 'cancelled' };
}
