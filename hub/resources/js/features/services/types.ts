/*
 * Resultados de un negocio sin tienda (modulos.md M18 «Resultados de servicios»): GET /api/w/{ws}/services/results.
 * Los montos llegan como texto decimal ("2400000.00") en la moneda del espacio de trabajo.
 */
import type { CompareMode } from '@/features/analytics/api';

export type ResultsDays = 7 | 30 | 90 | 365;
export type ResultsGranularity = 'day' | 'week' | 'month';
export type KpiUnit = 'count' | 'minutes' | 'percent' | 'money';
export type ServicesKpiKey = 'leads' | 'first_response_minutes' | 'appointments_booked' | 'appointments_attended' | 'close_rate' | 'won_value';
export type AttributionGroupKey = 'chats' | 'forms' | 'ads' | 'bookings' | 'quotes' | 'charges' | 'other';

/** Los mismos indicadores del Inicio de servicios, frente al periodo con el que se compara. */
export interface ServicesKpi {
    value: number | null;
    previous: number | null;
    change_pct: number | null;
}

export interface ResultsPeriod {
    from: string;
    to: string;
    timezone: string;
    granularity: ResultsGranularity;
    compare: { mode: CompareMode; from: string; to: string } | null;
}

export interface LeadSourceRow {
    /** Canal de la fuente (paid_social, organic_search, whatsapp…) o `unknown`. */
    channel: string;
    label: string;
    /** Los que llegaron en el periodo. */
    leads: number;
    /** Los que se ganaron en el periodo, aunque hubieran llegado antes: suman lo mismo que `won`. */
    won: number;
    won_value: string;
    conversion_rate: number | null;
    /** De los que se cerraron en el periodo, cuántos se ganaron (la misma «Tasa de cierre» de arriba). */
    close_rate: number | null;
}

export interface LeadOriginRow {
    /** form, whatsapp, instagram, messenger, web_chat, booking, quote, manual, api… */
    origin: string;
    label: string;
    count: number;
}

export interface ResultsSeriesPoint {
    /** Día, lunes de la semana o primer día del mes. */
    date: string;
    leads: number;
    won: number;
    won_value: string;
}

export interface FunnelStage {
    stage: string;
    label: string;
    kind: 'open' | 'won' | 'lost';
    /** Leads del periodo que llegaron a esa etapa (o más allá, en las abiertas). */
    leads: number;
    rate: number | null;
}

export interface ServicesResults {
    period: ResultsPeriod;
    currency: string;
    units: Record<ServicesKpiKey, KpiUnit>;
    kpis: Record<ServicesKpiKey, ServicesKpi>;
    leads: {
        total: number;
        conversion_rate: number | null;
        open: { count: number; hot: number; unanswered: number };
        first_response: { answered: number; unanswered: number; median_seconds: number | null; within_15m: number; within_15m_rate: number | null };
        by_source: LeadSourceRow[];
        by_origin: LeadOriginRow[];
        series: ResultsSeriesPoint[];
        funnel: { pipeline: { id: string; name: string }; stages: FunnelStage[] };
    };
    appointments: {
        booked: number;
        completed: number;
        no_show: number;
        cancelled: number;
        /** Del periodo y todavía activas (agendada, confirmada o reprogramada). */
        pending: number;
        confirmed: number;
        /** Las que vienen (desde ahora, de cualquier fecha). */
        upcoming: number;
        /** Cumplidas ÷ (cumplidas + no asistidas). */
        attendance_rate: number | null;
    };
    quotes: {
        sent: number;
        from_calculator: number;
        /** Leads que entraron a una etapa de cotización, propuesta u oferta. */
        proposals: number;
        /** Las que se hicieron con renglones en el panel, el chat o el agente (0.92.0), ya mandadas. */
        made: number;
        accepted: number;
        accepted_value: string;
        acceptance_rate: number | null;
        stages: string[];
    };
    won: { count: number; value: string };
    /** Por dónde llegó cada venta (una vez cada una), con el mismo reparto de «Generado este mes» (0.84.0). */
    attribution: {
        window_days: number;
        won: number;
        /** Todos los grupos menos «otros» (manuales y de la API): el mismo dinero generado del Inicio (0.76.0). */
        platform_value: string;
        groups: Array<{ key: AttributionGroupKey; label: string; count: number; value: string }>;
        /** Las automatizaciones y campañas que ayudaron (clic o respuesta en los días antes de ganarse): no son otra parte de la suma. */
        flows: Array<{ id: string; name: string; count: number; value: string }>;
        campaigns: Array<{ id: string; name: string; count: number; value: string }>;
    };
}

/** Un periodo fijo (`days`) o uno propio (`from` y `to`, Y-m-d, hasta 400 días). */
export type ResultsRange = { days: ResultsDays } | { from: string; to: string; compare?: CompareMode };
