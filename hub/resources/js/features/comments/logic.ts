/*
 * «Comentarios» (0.53.0, modulos.md M11): la lógica pura de la pantalla. Los topes repiten los del hub:
 * `CommentActions::REPLY_MAX` (respuesta pública) y `CommentReplies::MESSAGE_MAX` (mensaje privado).
 */

export type CommentNetwork = 'instagram' | 'facebook';

export type CommentStatusFilter = 'open' | 'done' | 'hidden' | 'all';

export const COMMENT_NETWORKS: readonly CommentNetwork[] = ['instagram', 'facebook'];

export const STATUS_FILTERS: readonly CommentStatusFilter[] = ['open', 'done', 'hidden', 'all'];

export const REPLY_MAX = 1000;

export const PRIVATE_MAX = 900;

export interface CommentFilters {
    status: CommentStatusFilter;
    network: CommentNetwork | null;
    account: string | null;
}

export function parseStatus(raw: string | null): CommentStatusFilter {
    return STATUS_FILTERS.includes(raw as CommentStatusFilter) ? (raw as CommentStatusFilter) : 'open';
}

export function parseNetwork(raw: string | null): CommentNetwork | null {
    return COMMENT_NETWORKS.includes(raw as CommentNetwork) ? (raw as CommentNetwork) : null;
}

export function parseAccount(raw: string | null): string | null {
    return raw !== null && /^cha_[0-9A-Z]{26}$/.test(raw) ? raw : null;
}

/** La consulta de `GET inbox/comments` (sin los valores por defecto). */
export function commentsQuery(filters: CommentFilters, before: string | null): string {
    const q = new URLSearchParams();
    if (filters.status !== 'open') q.set('status', filters.status);
    if (filters.network !== null) q.set('network', filters.network);
    if (filters.account !== null) q.set('account', filters.account);
    if (before !== null) q.set('before', before);
    return q.toString();
}

/** El canal de la bandeja de cada red (el ícono): los comentarios de Facebook llegan por la página de Messenger. */
export function channelOf(network: CommentNetwork): 'instagram' | 'messenger' {
    return network === 'instagram' ? 'instagram' : 'messenger';
}

export type PrivateState = 'sent' | 'available' | 'expired';

/** Si ya se le escribió por privado, si todavía se puede (Meta deja uno solo y hasta N días) o si ya no. */
export function privateState(comment: { private: unknown; can_private: boolean }): PrivateState {
    if (comment.private !== null) return 'sent';
    return comment.can_private ? 'available' : 'expired';
}

/** Cuántos días quedan para escribirle por privado (redondeado hacia arriba; 0 si ya pasó). */
export function privateDaysLeft(commentedAt: string, days: number, now: Date = new Date()): number {
    const end = new Date(commentedAt).getTime() + days * 86_400_000;
    const left = (end - now.getTime()) / 86_400_000;
    return left <= 0 ? 0 : Math.ceil(left);
}

export type TextProblem = 'empty' | 'long' | null;

export function textProblem(text: string, max: number): TextProblem {
    const clean = text.trim();
    if (clean === '') return 'empty';
    return clean.length > max ? 'long' : null;
}

/** Las cuentas activas cuyos comentarios todavía no llegan (conectadas antes de la 0.53.0). */
export function pendingAccounts<T extends { active: boolean; comments_since: string | null }>(accounts: T[]): T[] {
    return accounts.filter((a) => a.active && a.comments_since === null);
}

/** Los pendientes de todas las redes. */
export function openTotal(open: Partial<Record<CommentNetwork, number>>): number {
    return COMMENT_NETWORKS.reduce((sum, n) => sum + (open[n] ?? 0), 0);
}

/** El texto de la publicación recortado para la tarjeta. */
export function postExcerpt(text: string | null | undefined, max = 90): string | null {
    if (text === null || text === undefined) return null;
    const clean = text.replace(/\s+/g, ' ').trim();
    if (clean === '') return null;
    return clean.length > max ? `${clean.slice(0, max - 1).trimEnd()}…` : clean;
}
