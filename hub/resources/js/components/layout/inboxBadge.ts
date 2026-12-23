import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { Workspace } from '@/api/types';
import { api } from '@/lib/api';

/*
 * El número de Conversaciones en el menú (0.25.1): los chats que esperan a una persona y los sin leer, de `GET inbox/badge`,
 * la misma consulta (y la misma llave de la caché) con la que `InboxAlertsHost` pone el número en la pestaña. Aquí solo
 * se lee: quien la mantiene al día es ese anfitrión, que ya está montado para quien atiende la bandeja.
 */

export interface InboxBadgeCounts {
    unread: number;
    /** Los que pasó la IA y nadie ha tomado: con ellos se avisa, no son el número. */
    needs_person: number;
    /** Todos los que esperan a una persona: el mismo número del Inicio y de la bandeja (0.84.0). */
    waiting?: number;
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
    /** `warning` si algún chat espera a una persona. */
    tone: 'brand' | 'warning';
    unread: number;
    waiting: number;
}

/**
 * La pastilla de Conversaciones: los chats que esperan a una persona o, si no hay, los sin leer; nada si no hay ninguno. Antes iban primero
 * los sin leer, en el color de «esperan»: el menú decía 1 y el Inicio, 2.
 */
export function inboxBadgeView(counts: InboxBadgeCounts | undefined): InboxBadgeView | null {
    if (!counts) return null;
    const unread = Math.max(0, counts.unread);
    const waiting = Math.max(0, counts.waiting ?? counts.needs_person);
    const count = waiting > 0 ? waiting : unread;
    if (count === 0) return null;
    return { text: count > 99 ? '99+' : String(count), count, tone: waiting > 0 ? 'warning' : 'brand', unread, waiting };
}
