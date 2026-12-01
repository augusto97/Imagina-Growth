/* Bandeja de conversaciones (M11). Formas de la API de routes/api/inbox.php. */

import type { Relationship } from '@/features/contacts/relationship';
import type { LeadQualification } from '@/features/leads/qualification';
import type { Brief, Temperature } from '@/features/leads/types';

export type ConversationStatus = 'open' | 'pending' | 'closed';
export type AiMode = 'off' | 'assist' | 'auto';
/** `personal`: los chats de familia, amigos, equipo y proveedores, que no están en las demás vistas (lote 0.4.2). */
export type InboxView = 'all' | 'mine' | 'unassigned' | 'ai' | 'needs_person' | 'personal';
/**
 * Por qué la IA no sigue los ajustes del agente en un chat (0.8.0): `person` alguien eligió el modo de este chat,
 * `team` el equipo está escribiendo (vuelve en `ai_resume_at` o al cerrar), `handoff` la IA lo pasó a una persona.
 */
export type AiHold = 'person' | 'team' | 'handoff' | null;
/** `personal`: charla de familia o amigos (no crea leads ni la atiende la IA). */
export type Intent = 'purchase' | 'support' | 'complaint' | 'optout' | 'personal' | 'other';
/** Canal de la conversación (Messenger e Instagram desde la Fase 5). */
export type InboxChannel = 'whatsapp' | 'messenger' | 'instagram';
/** open: < 24 h; human_agent: Messenger, solo una persona hasta 7 días; closed: nada (o plantilla en WhatsApp). */
export type WindowState = 'open' | 'human_agent' | 'closed';

export interface ConversationSummary {
    id: string;
    /** `relationship`: qué es para el negocio (null = sin marcar). */
    contact: { id: string; name: string; relationship?: Relationship | null } | null;
    channel: InboxChannel;
    window_state: WindowState;
    human_agent_until: string | null;
    status: ConversationStatus;
    assignee: { id: string; name: string | null } | null;
    labels: string[];
    intent: Intent | null;
    ai_mode: AiMode;
    ai_hold?: AiHold;
    ai_resume_at?: string | null;
    handoff_reason: string | null;
    unread_count: number;
    last_message_at: string | null;
    awaiting_since: string | null;
    window_expires_at: string | null;
    window_open: boolean;
    first_response_seconds: number | null;
    preview?: {
        direction: 'in' | 'out';
        text: string | null;
        at: string | null;
    } | null;
}

/** Una cuenta que conversa en la bandeja (WhatsApp, Messenger, Instagram) y su estado. */
export interface InboxAccount {
    id: string;
    channel: InboxChannel;
    name: string;
    identity: string | null;
    status: 'active' | 'paused' | 'error' | 'disconnected';
}

export interface ConversationList {
    data: ConversationSummary[];
    next_before: string | null;
    /** `personal`: chats personales abiertos con mensajes sin leer (no cuentan en las demás). */
    counts: { mine: number; unassigned: number; unread: number; personal?: number; needs_person?: number };
    /** Las cuentas que conversan, para avisar si alguna hay que reconectarla. */
    accounts?: InboxAccount[];
}

export interface ChatMessage {
    id: string;
    direction: 'in' | 'out';
    kind: string;
    source: string;
    type: string;
    text: string | null;
    /** Editado desde la app de WhatsApp Business del celular (coexistencia). */
    edited: boolean;
    template: string | null;
    status: string;
    /** `phone`: lo escribió el negocio desde la app de WhatsApp Business del celular (coexistencia). */
    author: { kind: 'ai' | 'user' | 'phone'; name: string } | null;
    attachments: {
        kind: string;
        mime: string | null;
        caption: string | null;
    }[];
    failed_reason: string | null;
    /** Lo que el número no pudo mandar de una plantilla compuesta como texto (`header_media`, `button`). */
    degraded?: string[];
    /** Messenger e Instagram: URL del adjunto en Meta (caduca). */
    media_url: string | null;
    at: string | null;
    delivered_at: string | null;
    read_at: string | null;
}

export interface ConversationNote {
    id: string;
    body: string;
    author: string | null;
    /** La dejó la IA al pasar el chat a una persona (el resumen para el equipo). */
    by_ai?: boolean;
    at: string | null;
}

/** La historia del chat entre los mensajes (0.8.0): traspasos, pausas de la IA, asignaciones, cierres. */
export interface ChatEvent {
    id: number;
    kind: 'handoff' | 'ai_mode' | 'assigned' | 'unassigned' | 'status';
    at: string;
    actor: { kind: 'ai' | 'system' | 'user' | 'phone'; name: string | null };
    data: { reason?: string; mode?: string; to?: string; user?: string };
}

/** Si la IA va a responder un chat que espera y a qué hora, o si ahora atiende el equipo (0.8.0). */
export interface AiStatus {
    reply_at: string | null;
    team_hours: boolean;
}

/** El número de la conversación y lo que puede mandar (ChannelCapabilities del hub). */
export interface ConversationAccount {
    name: string;
    provider: string;
    official: boolean;
    templates: boolean;
    buttons: boolean;
    media: boolean;
    options_as: 'buttons' | 'numbered';
}

export interface ConversationDetail extends ConversationSummary {
    account?: ConversationAccount | null;
    messages: ChatMessage[];
    has_more: boolean;
    notes: ConversationNote[];
    /** Lo que la IA le dejó al equipo al pasarle el chat. */
    handoff_summary?: string | null;
    ai_status?: AiStatus;
    /** La respuesta que sugiere la IA para el último mensaje, si nadie lo respondió todavía. */
    ai_suggestion?: { id: string; text: string; flagged: boolean } | null;
    events?: ChatEvent[];
}

export interface ContactPanelData {
    contact: {
        id: string;
        name: string;
        phone: string | null;
        city: string | null;
        lifecycle_stage: string | null;
        orders_count: number;
        revenue_total: string;
        rfm_segment: string | null;
        points: number;
        tier: string | null;
        wallet: string;
    };
    orders: {
        id: string;
        number: string | null;
        status: string;
        total: string;
        currency: string | null;
        created_at: string | null;
    }[];
    cart: {
        status: string;
        items_count: number;
        subtotal: string;
        currency: string | null;
        items: { name: string | null; qty: number }[];
        restore_url: string | null;
    } | null;
    segments: string[];
    last_product_viewed: {
        product_id: string;
        name: string;
        at: string;
    } | null;
    origin: {
        ad: boolean;
        source: string | null;
        first_source: Record<string, unknown> | null;
    };
    /** El lead abierto del contacto con la ficha que llena la IA (solo con permiso de leads). */
    lead?: PanelLead | null;
}

export interface PanelLead {
    id: string;
    stage: string;
    stage_label: string;
    service: string | null;
    score: number;
    temperature: Temperature;
    owner: { id: string; name: string } | null;
    brief: Brief;
    brief_updated_at: string | null;
    qualification?: LeadQualification | null;
    can_open: boolean;
}

export type SendType = 'text' | 'template' | 'product' | 'cart_link' | 'payment_link' | 'coupon';

export interface SendBody {
    type: SendType;
    client_id: string;
    text?: string;
    template_id?: string;
    variables?: Record<string, string>;
    product_id?: string;
    items?: { product_id: string; qty: number }[];
    coupon?: string;
    kind?: 'percent' | 'fixed_cart' | 'free_shipping';
    amount?: number;
    days?: number;
}

export interface SendResult {
    status: 'queued' | 'duplicate' | 'deferred' | 'denied';
    message_id: string | null;
    until: string | null;
    reason: string | null;
    text: string | null;
    message?: string;
}

export interface QuickReply {
    id: string;
    shortcut: string;
    title: string;
    body: string;
}

export interface InboxProduct {
    id: string;
    name: string;
    sku: string | null;
    price: string | null;
    currency: string | null;
    in_stock: boolean;
    image: string | null;
    url: string | null;
}

export interface InboxTemplate {
    id: string;
    name: string;
    category: string;
    variables: string[];
}

export interface InboxAgent {
    id: string;
    name: string;
    online: boolean;
}

export interface InboxSettings {
    auto_assign: boolean;
    rules: { intent?: Intent; label?: string; user: string }[];
    push_public_key: string | null;
}

export interface Seconds {
    count: number;
    avg: number | null;
    median: number | null;
}

export interface InboxMetrics {
    days: number;
    opened: number;
    resolved: number;
    first_response: Seconds;
    resolution: Seconds;
    sales: {
        orders: number;
        revenue: string;
        ai: { orders: number; revenue: string };
    };
    ai: {
        turns: number;
        replied: number;
        handoffs: number;
        handoff_rate: number | null;
        messages: number;
    };
    agents: {
        id: string;
        name: string;
        conversations: number;
        messages: number;
        resolved: number;
        first_response: Seconds;
        orders: number;
        revenue: string;
    }[];
}
