/*
 * «Comentarios» (0.53.0, modulos.md M11): la lógica pura de la pantalla. Los topes repiten los del hub:
 * `CommentActions::REPLY_MAX` (respuesta pública) y `CommentReplies::MESSAGE_MAX` (mensaje privado).
 */

export type CommentNetwork = 'instagram' | 'facebook' | 'linkedin';

export type CommentStatusFilter = 'open' | 'review' | 'done' | 'hidden' | 'all';

export const COMMENT_NETWORKS: readonly CommentNetwork[] = ['instagram', 'facebook', 'linkedin'];

/** Las redes de Meta: tienen mensaje privado a quien comentó, ocultar y respuestas automáticas por palabra clave. */
export const META_NETWORKS: readonly CommentNetwork[] = ['instagram', 'facebook'];

/** ¿La red deja escribirle por privado a quien comentó? LinkedIn no (`CommentApi::canReplyPrivately`). */
export function canMessagePrivately(network: CommentNetwork): boolean {
    return META_NETWORKS.includes(network);
}

/** Las redes del filtro: solo las que tienen una cuenta conectada (o la que ya se eligió). */
export function visibleNetworks(accounts: readonly { network: CommentNetwork }[], current: CommentNetwork | null): CommentNetwork[] {
    return COMMENT_NETWORKS.filter((n) => n === current || accounts.some((a) => a.network === n));
}

export const STATUS_FILTERS: readonly CommentStatusFilter[] = ['open', 'review', 'done', 'hidden', 'all'];

/**
 * Los estados que se ofrecen: «Para revisar» (0.65.0) solo si alguna cuenta tiene la IA encendida, hay algo para revisar
 * o ya se eligió.
 */
export function statusFilters(review: number, aiOn: boolean, current: CommentStatusFilter): CommentStatusFilter[] {
    return STATUS_FILTERS.filter((s) => s !== 'review' || review > 0 || aiOn || current === 'review');
}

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

/**
 * El canal de la bandeja de cada red de Meta (el ícono y el diálogo de las respuestas automáticas): los comentarios de
 * Facebook llegan por la página de Messenger. LinkedIn tiene su propio ícono (`NetworkIcon`).
 */
export function channelOf(network: CommentNetwork): 'instagram' | 'messenger' {
    return network === 'instagram' ? 'instagram' : 'messenger';
}

/** `none`: la red no deja escribir por privado (LinkedIn). */
export type PrivateState = 'sent' | 'available' | 'expired' | 'none';

/** Si ya se le escribió por privado, si todavía se puede (Meta deja uno solo y hasta N días), si ya no o si la red no deja. */
export function privateState(comment: { network?: CommentNetwork; private: unknown; can_private: boolean }): PrivateState {
    if (comment.private !== null) return 'sent';
    if (comment.network !== undefined && !canMessagePrivately(comment.network)) return 'none';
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

/** Las cuentas activas cuyos comentarios no se pudieron traer la última vez (LinkedIn, 0.66.0). */
export function failingAccounts<T extends { active: boolean; error?: string | null }>(accounts: T[]): T[] {
    return accounts.filter((a) => a.active && typeof a.error === 'string' && a.error !== '');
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

/** La inicial de quien comentó para su avatar («Luisa Gómez» → «L»; sin nombre, «?»). */
export function initialOf(name: string | null | undefined): string {
    const clean = (name ?? '').replace(/^@/, '').trim();
    return clean === '' ? '?' : (clean[0] ?? '?').toLocaleUpperCase('es');
}

/**
 * La cuenta de Comentarios como la pide el diálogo de las respuestas automáticas de Conexiones (0.61.0): solo usa el ID,
 * el nombre y el canal (Instagram o la página de Messenger).
 */
export function replyAccount(account: { id: string; name: string; network: CommentNetwork }): { id: string; display_name: string; channel: 'instagram' | 'messenger' } {
    return { id: account.id, display_name: account.name, channel: channelOf(account.network) };
}

/** Las reglas que se ven en el panel (las primeras `max`) y cuántas quedan sin mostrar. */
export function visibleRules<T>(rules: readonly T[] | null | undefined, max = 3): { shown: T[]; more: number } {
    const list = rules ?? [];
    return { shown: list.slice(0, max), more: Math.max(0, list.length - max) };
}
