import type { InboxTeam } from '../routing';
import type { ConversationDetail, InboxAgent } from '../types';
import type { ChatMention } from './types';

/** Un equipo de ejemplo: Ana escribe, Laura está disponible y Pedro almuerza. */
export const AGENTS: InboxAgent[] = [
    { id: 'usr_ana', name: 'Ana Ruiz', status: 'available', back_at: null, online: true, version: 'v1' },
    { id: 'usr_laura', name: 'Laura Gómez', status: 'available', back_at: null, online: true, version: 'v1' },
    { id: 'usr_pedro', name: 'Pedro  Ruiz ', status: 'lunch', back_at: null, online: false, version: 'v1' },
];

const member = (id: string) => {
    const { name, status, back_at, online } = AGENTS.find((a) => a.id === id) ?? { name: id, status: null, back_at: null, online: false };
    return { id, name, status, back_at, online, open: 0 };
};

/** «Ventas» tiene a otra persona; «Gerencia», solo a quien escribe. */
export const TEAMS: InboxTeam[] = [
    { id: 'itm_ventas', name: 'Ventas', method: 'round_robin', mine: true, waiting: 0, members: [member('usr_ana'), member('usr_pedro')] },
    { id: 'itm_gerencia', name: 'Gerencia', method: 'round_robin', mine: true, waiting: 0, members: [member('usr_ana')] },
];

/** La nombraron y todavía no lo ve; el chat es suyo o ve todos. */
export const NAMED: ChatMention = { note: 'cnn_1', by: 'Carlos Vélez', at: '2026-12-24T15:00:00Z', until: '2027-01-23T15:00:00Z', seen: false, guest: false };

/** Entra al chat solo porque la nombraron: lo lleva otra persona. */
export const GUEST: ChatMention = { note: 'cnn_1', by: 'Carlos Vélez', at: '2026-12-24T15:00:00Z', until: '2027-01-23T15:00:00Z', seen: true, guest: true };

/** Un chat de WhatsApp oficial con la ventana abierta. */
export function chat(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    const now = new Date().toISOString();
    return {
        id: 'cnv_1',
        contact: { id: 'cnt_1', name: 'Carlos Pérez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        handoff_reason: null,
        unread_count: 0,
        last_message_at: now,
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: { direction: 'in', text: '¿Me dejas el 10 %?', at: now },
        account: {
            name: 'WhatsApp',
            provider: 'meta_cloud',
            official: true,
            templates: true,
            buttons: true,
            media: true,
            media_types: ['image', 'video', 'document', 'audio'],
            options_as: 'buttons',
        },
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    };
}
