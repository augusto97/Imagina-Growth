import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { inboxKeys } from './api';
import type { ConversationDetail } from './types';

/**
 * El seguimiento automático de un chat (0.73.0, modulos.md M11): cuál mensaje sigue, cuándo y por qué canal
 * (`GET inbox/conversations/{id}/follow-up`), y detenerlo o retomarlo.
 */
export interface NextFollowUp {
    /** `next`: sale solo a `at`. `blocked`: tocaba, pero no hay por dónde. `stopped`: se detuvo y se puede retomar. */
    state: 'next' | 'blocked' | 'stopped';
    step: number;
    total: number;
    at: string | null;
    channel: string | null;
    via: 'text' | 'template' | 'email' | null;
    /** Meta cobra esta plantilla. */
    paid: boolean;
    reason: string | null;
}

/** Motivos con texto propio (`inbox.followUp.reasons.*`); los demás dicen «ahora no se le puede escribir». */
const BLOCKED_REASONS = [
    'no_consent',
    'unsubscribed',
    'suppressed',
    'no_address',
    'outside_24h_window',
    'no_template',
    'channel_unavailable',
    'quality_low',
    'excluded_registry',
    'contact_blocked',
    'open_complaint',
    // Tiene un caso abierto por un reclamo (0.91.0).
    'open_case',
    'not_customer',
    // Lo contesta otro asistente conectado al mismo número (0.87.0).
    'other_assistant',
];

/**
 * Solo se pregunta si puede haber uno: el chat sigue abierto y lo último lo escribimos nosotros. Así abrir un chat que
 * espera respuesta no hace una consulta de más.
 */
export function mayFollowUp(c: Pick<ConversationDetail, 'status' | 'messages'>): boolean {
    return c.status !== 'closed' && c.messages.length > 0 && c.messages[c.messages.length - 1]?.direction === 'out';
}

/** Lo que dice la barra del chat. `when` es la hora en ISO; `channel`, solo si sale por un canal distinto al del chat. */
export function followUpLine(n: NextFollowUp, chatChannel: string): { key: string; values: { n: number; total: number }; when: string | null; channel: string | null; reason: string | null } {
    const values = { n: n.step, total: n.total };
    if (n.state === 'next') {
        const channel = n.channel !== null && n.channel !== chatChannel ? n.channel : null;
        return { key: channel ? 'inbox.followUp.nextVia' : 'inbox.followUp.next', values, when: n.at, channel, reason: null };
    }
    if (n.state === 'blocked') {
        return { key: 'inbox.followUp.blocked', values, when: null, channel: null, reason: `inbox.followUp.reasons.${n.reason !== null && BLOCKED_REASONS.includes(n.reason) ? n.reason : 'other'}` };
    }
    return { key: `inbox.followUp.stopped.${n.reason === 'cancelled' || n.reason === 'finished' || n.reason === 'unsent' ? n.reason : 'other'}`, values, when: null, channel: null, reason: null };
}

export const followUpKey = (ws: string, id: string) => ['ws', ws, 'inbox', 'follow-up', id] as const;

/** Cambia con cada mensaje y con cada línea de la historia (alguien lo detuvo, salió uno): la barra se pone al día sola. */
function stamp(c: ConversationDetail): string {
    return `${c.messages[c.messages.length - 1]?.id ?? ''}:${c.events?.[c.events.length - 1]?.id ?? 0}:${c.ai_mode}`;
}

export function useNextFollowUp(ws: string, c: ConversationDetail) {
    return useQuery({
        queryKey: [...followUpKey(ws, c.id), stamp(c)] as const,
        queryFn: ({ signal }) => api.get<{ data: NextFollowUp | null }>(`${wsPath(ws)}/inbox/conversations/${c.id}/follow-up`, signal).then((r) => r.data),
        enabled: mayFollowUp(c),
        staleTime: 60_000,
    });
}

export function useSetFollowUp(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (active: boolean) => api.put<{ data: NextFollowUp | null }>(`${wsPath(ws)}/inbox/conversations/${id}/follow-up`, { active }),
        onSettled: () => {
            void qc.invalidateQueries({ queryKey: followUpKey(ws, id) });
            void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) });
        },
    });
}
