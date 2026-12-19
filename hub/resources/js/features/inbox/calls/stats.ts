/*
 * Cifras de las llamadas de WhatsApp (0.35.0, docs/diseno/llamadas-whatsapp.md §6): el tipo que da el hub
 * (`CallStats::handle`, en `GET inbox/metrics` → `calls` y en `GET analytics/summary` → `conversations.calls`) y la
 * lógica pura de qué se muestra. Las ventas de una llamada no se cuentan aparte: son las del chat, en `MoneyGenerated`.
 * Archivo sin React ni la API, para que Resultados lo importe sin cargar la bandeja.
 */

import type { FxMeta } from '@/components/ui/fx-note';

export interface CallPersonStats {
    id: string;
    name: string;
    answered: number;
    rejected: number;
    answer_seconds: number | null;
    duration_seconds: number | null;
    talk_seconds: number;
}

/** Las llamadas que hizo el negocio (0.36.0, `CallStats::outbound`): costo real de Meta o estimado por la tabla de tarifas. */
export interface CallOutboundStats {
    made: number;
    answered: number;
    talk_seconds: number;
    /** En la moneda del negocio; null si falta una tasa de cambio. */
    cost: number | null;
    currency: string;
    /** Al menos una sin el costo real de Meta: se calculó con la tabla de tarifas (**[verificar]**). */
    estimated: boolean;
    /** La tasa y la fuente si el costo se pasó de otra moneda; null o ausente si no (revisión 2026-12). */
    fx?: FxMeta | null;
}

/** Las cifras de un periodo; null en la API cuando las llamadas no se ofrecen en ese espacio de trabajo. */
export interface CallStats {
    received: number;
    answered: number;
    missed: number;
    /** Perdidas ÷ (contestadas + perdidas), de 0 a 1; null sin llamadas terminadas. */
    missed_rate: number | null;
    /** Promedio de segundos entre que empezó a sonar y alguien contestó. */
    answer_seconds: number | null;
    /** Duración promedio de las contestadas. */
    duration_seconds: number | null;
    /** Tiempo total en llamadas. */
    talk_seconds: number;
    by_person: CallPersonStats[];
    by_day: { date: string; received: number; answered: number; missed: number }[];
    /** 0.36.0: las que hizo el negocio desde el chat. */
    outbound?: CallOutboundStats;
}

/** Hay llamadas que mostrar (sin llamadas no se pintan ceros sueltos). */
export function hasCalls(stats: CallStats | null | undefined): stats is CallStats {
    return stats !== null && stats !== undefined && stats.received > 0;
}

/** Hizo llamadas en el periodo (0.36.0). */
export function hasOutbound(stats: CallStats | null | undefined): stats is CallStats & { outbound: CallOutboundStats } {
    return stats !== null && stats !== undefined && (stats.outbound?.made ?? 0) > 0;
}

/** Las personas que contestaron o rechazaron alguna, de la que más contestó a la que menos. */
export function callPeople(stats: CallStats): CallPersonStats[] {
    return stats.by_person.filter((p) => p.answered + p.rejected > 0).sort((a, b) => b.answered - a.answered || b.talk_seconds - a.talk_seconds || a.name.localeCompare(b.name));
}

/** Tono de las perdidas: más de una de cada cinco es para revisar los turnos. */
export const MISSED_WARN = 0.2;

export function missedTone(stats: CallStats): 'ok' | 'warn' {
    return stats.missed_rate !== null && stats.missed_rate > MISSED_WARN ? 'warn' : 'ok';
}
