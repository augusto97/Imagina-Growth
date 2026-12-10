/* «Hoy», el asistente del vendedor (M18): formas de la API de routes/api/leads.php (leads/today). */

import type { Temperature } from '@/features/leads/types';

export type TodayKind = 'reply' | 'first_contact' | 'confirm_booking' | 'task' | 'next_step' | 'no_show' | 'stale';

/** En el orden de urgencia de `TodayList::ORDER`. */
export const TODAY_KINDS: TodayKind[] = ['reply', 'first_contact', 'confirm_booking', 'task', 'next_step', 'no_show', 'stale'];

/** Los de la agenda (0.27.0, K3): sus textos van en `today.chat.*`. */
export const BOOKING_KINDS: TodayKind[] = ['confirm_booking', 'no_show'];

/** La persona del ítem: «Abrir chat» con su id y «Llamar» con su teléfono. */
export interface TodayContact {
    id: string;
    name: string | null;
    phone: string | null;
}

/** Lo último que escribió el cliente, recortado por el hub. */
export interface TodayLastMessage {
    text: string | null;
    type: string;
    at: string | null;
    channel: string | null;
}

export interface TodayAppointment {
    id: string;
    starts_at: string;
    status: string;
    service: string | null;
    staff: string | null;
}

export interface TodayItem {
    key: string;
    kind: TodayKind;
    since: string | null;
    due_at: string | null;
    days: number | null;
    overdue: boolean;
    lead: {
        id: string;
        name: string | null;
        city: string | null;
        service: string | null;
        stage: string;
        stage_label: string;
        temperature: Temperature;
        brief_temperature: string | null;
        score: number;
        next_step: string | null;
    } | null;
    task: { id: string; kind: 'task' | 'call'; title: string; source: 'user' | 'flow' } | null;
    owner: { id: string; name: string } | null;
    contact?: TodayContact | null;
    last_message?: TodayLastMessage | null;
    appointment?: TodayAppointment | null;
}

export interface TodayResponse {
    items: TodayItem[];
    counts: Partial<Record<TodayKind, number>>;
    stale_days: number;
    owner: string;
    can_see_all: boolean;
}

export type ReachMode = 'text' | 'template' | 'email' | 'none';

export interface Suggestion {
    text: string | null;
    source: 'ai' | 'fallback';
    reason?: string | null;
    reach: { mode: ReachMode; channel: string | null; reason: string | null };
}

export interface SendResult {
    status: 'queued' | 'duplicate' | 'deferred' | 'denied';
    mode: ReachMode;
    channel: string | null;
    until: string | null;
    reason: string | null;
    message?: string;
}
