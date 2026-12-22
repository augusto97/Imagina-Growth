import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { Workspace } from '@/api/types';
import { api } from '@/lib/api';

/*
 * El número de Conversaciones en el menú (0.25.1): chats sin leer y los que esperan a una persona, de `GET inbox/badge`,
 * la misma consulta (y la misma llave de la caché) con la que `InboxAlertsHost` pone el número en la pestaña. Aquí solo
 * se lee: quien la mantiene al día es ese anfitrión, que ya está montado para quien atiende la bandeja.
 */

export interface InboxBadgeCounts {
    unread: number;
    needs_person: number;
    /** Comentarios de redes pendientes (0.78.0), si hay; el hub cuenta hasta 100. */
    comments?: number;
}

/** ¿Esta persona atiende la bandeja en este espacio? (permiso y módulo; sin módulos en la respuesta, el permiso basta). */
export function attendsInbox(workspace: Pick<Workspace, 'abilities' | 'modules'>): boolean {
    return workspace.abilities.includes('useInbox') && (workspace.modules === undefined || workspace.modules.includes('inbox'));
}

/** El chat abierto en la URL (`/bandeja/cnv_…`), o null. */
export function conversationInPath(pathname: string): string | null {
    const match = /\/bandeja\/(cnv_[0-9A-Z]{26})/.exec(pathname);
    return match?.[1] ?? null;
}

export function useInboxBadgeCounts(workspace: Pick<Workspace, 'id' | 'abilities' | 'modules'>): InboxBadgeCounts | undefined {
    return useQuery({
        queryKey: ['ws', workspace.id, 'inbox', 'badge'] as const,
        queryFn: ({ signal }) => api.get<InboxBadgeCounts>(`${wsPath(workspace.id)}/inbox/badge`, signal),
        enabled: attendsInbox(workspace),
        staleTime: 30_000,
    }).data;
}

/** El número de «Comentarios» en el menú (0.78.0), o null si no hay pendientes. */
export function commentsBadge(counts: InboxBadgeCounts | undefined): string | null {
    const n = counts?.comments ?? 0;
    return n <= 0 ? null : n > 99 ? '99+' : String(n);
}

export interface InboxBadgeView {
    /** Lo que se escribe en la pastilla («99+» desde 100). */
    text: string;
    count: number;
    /** `warning` si algún chat espera a una persona (la IA lo pasó o espera aprobación). */
    tone: 'brand' | 'warning';
    unread: number;
    needsPerson: number;
}

/** La pastilla de Conversaciones: los chats sin leer o, si no hay, los que esperan a una persona; nada si no hay ninguno. */
export function inboxBadgeView(counts: InboxBadgeCounts | undefined): InboxBadgeView | null {
    if (!counts) return null;
    const unread = Math.max(0, counts.unread);
    const needsPerson = Math.max(0, counts.needs_person);
    const count = unread > 0 ? unread : needsPerson;
    if (count === 0) return null;
    return { text: count > 99 ? '99+' : String(count), count, tone: needsPerson > 0 ? 'warning' : 'brand', unread, needsPerson };
}
