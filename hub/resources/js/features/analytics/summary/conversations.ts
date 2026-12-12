/*
 * «Ventas desde conversaciones» arriba de Resultados (0.29.0, R1): lógica pura del bloque. El dinero llega del hub con
 * `MoneyGenerated::fromConversations` (la misma cifra del Inicio y de su hoja de detalle); aquí solo se decide qué
 * mostrar: los pasos del embudo con su porcentaje, el reparto entre la IA y el equipo y qué hacer sin chats.
 */

import type { Ability } from '@/api/types';
import type { DetailMetric } from '@/features/home/types';
import type { CallStats } from '@/features/inbox/calls/stats';

export type ConversationState = 'live' | 'connect' | 'agent_off' | 'quiet';

interface Part {
    revenue: number;
    orders: number;
}

export interface ConversationResults {
    state: ConversationState;
    total: number;
    orders: number;
    ai: Part;
    team: Part;
    leads: Part;
    share_pct: number;
    window_days: number;
    previous: { total: number; orders: number } | null;
    change_pct: number | null;
    funnel: { chats: number; replied: number; linked: number; bought: number };
    quality: { scored: number; average: number | null };
    /** Llamadas de WhatsApp del periodo (0.35.0); null si no se ofrecen. Sus ventas ya están en el total, las del chat. */
    calls?: CallStats | null;
}

export const FUNNEL_STEPS = ['chats', 'replied', 'linked', 'bought'] as const;
export type FunnelStep = (typeof FUNNEL_STEPS)[number];

/** Los cuatro pasos del embudo con su porcentaje sobre los chats (el primero no lleva porcentaje). */
export function funnelSteps(c: ConversationResults): { key: FunnelStep; value: number; pct: number | null }[] {
    const base = c.funnel.chats;
    return FUNNEL_STEPS.map((key, i) => ({ key, value: c.funnel[key], pct: i === 0 || base <= 0 ? null : Math.min(1, c.funnel[key] / base) }));
}

/** Quién cerró las ventas: la IA, el equipo y los clientes ganados por un chat, solo los que vendieron algo. */
export function salesSplit(c: ConversationResults): { key: 'ai' | 'team' | 'leads'; revenue: number; orders: number; share: number }[] {
    return (['ai', 'team', 'leads'] as const)
        .map((key) => ({ key, revenue: c[key].revenue, orders: c[key].orders, share: c.total > 0 ? c[key].revenue / c.total : 0 }))
        .filter((p) => p.orders > 0);
}

/** Sin chats en el periodo, la acción que sirve (nunca ceros sueltos). null cuando hay datos. */
export function emptyAction(state: ConversationState): { to: string; ability: Ability } | null {
    switch (state) {
        case 'connect':
            return { to: 'conexiones?tarjeta=whatsapp', ability: 'manageWorkspace' };
        case 'agent_off':
            return { to: 'bandeja/agente?seccion=atiende&parte=horario', ability: 'manageInbox' };
        case 'quiet':
            return { to: 'bandeja', ability: 'useInbox' };
        default:
            return null;
    }
}

/**
 * La hoja que abre cada cifra (0.33.0, R6: la misma del Inicio con las fechas de Resultados): los pasos del embudo con
 * sus chats y el dinero con sus ventas.
 */
export const STEP_DETAIL = { chats: 'chats', replied: 'replied', linked: 'linked', bought: 'conversation_sales' } as const satisfies Record<FunnelStep, DetailMetric>;
export const SPLIT_DETAIL = { ai: 'ai_sales', team: 'team_sales', leads: 'lead_sales' } as const satisfies Record<'ai' | 'team' | 'leads', DetailMetric>;

/** El enlace a «Desempeño» del agente (la nota de cada chat). */
export const QUALITY_LINK = 'bandeja/agente?seccion=calidad';

/** Las llamadas del periodo en Métricas de la bandeja (0.35.0). */
export const CALLS_LINK = 'bandeja?tab=metricas';
