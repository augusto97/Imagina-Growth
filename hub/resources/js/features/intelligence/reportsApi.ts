import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { ReportSummary } from '@/features/agency/api';
import { api } from '@/lib/api';

/*
 * Informes (Resultados → Informes): el mensual con marca (M22, rutas `reports…` de routes/api/agency.php) y el semanal
 * del analista (rutas `ai/reports…`). Las mutaciones (generar, enviar) son las de features/agency/api.ts y
 * features/intelligence/api.ts; esta lista usa la misma llave que la de la agencia, así se refresca sola.
 */

export interface Recipients {
    count: number;
    /** Correos enmascarados (d***@g*****.co). */
    masked: string[];
}

export interface MonthlyReportsIndex {
    reports: ReportSummary[];
    can_manage: boolean;
    last_month: string;
    recipients: { monthly: Recipients; weekly: Recipients };
    /** Si a quien mira le llegan por correo; null si no es a quien le llegan (0.84.0). */
    emails: ReportEmails | null;
}

export type ReportKind = 'monthly' | 'weekly';
export type ReportEmails = Record<ReportKind, boolean>;

/** Los hechos del informe mensual (App\Domain\Agency\Reports\MonthlyReportFacts): lo único que puede citar el resumen. */
export interface MonthlyFacts {
    negocio: string;
    modo: 'tienda' | 'servicios';
    mes: string;
    /** `datos_hasta`: el día en que se armó si el mes no había terminado (borrador); null con el mes completo. */
    periodo: { desde: string; hasta: string; mes: string; datos_hasta?: string | null };
    moneda: string;
    dinero_generado: {
        total: number;
        pedidos: number;
        ventas_tienda: number;
        participacion_pct: number;
        mes_anterior: number;
        cambio_vs_anterior_pct: number | null;
        por_modulo: { clave: string; modulo: string; ventas: number; pedidos: number; participacion_pct: number }[];
    };
    kpis: { clave: string; nombre: string; valor: number; unidad: 'money' | 'count'; anterior: number; cambio_pct: number | null }[];
    hallazgos: { titulo: string; severidad: string; impacto: number | null }[];
    /** Lo de los chats y lo que devolvió frente al plan: no van si no hay (los informes de antes de la 0.29.0 tampoco los traen). */
    conversaciones?: { mes: { vendido: number; vendido_por_la_ia: number; vendido_por_el_equipo: number; negocios_cerrados_por_chat: number } };
    retorno?: { precio_plan: number | null; veces: number | null };
}

/** Los hechos del de la semana (App\Domain\Intelligence\Ai\Features\Analyst\WeeklyFacts) que se pintan aquí. */
export interface WeeklyFacts {
    moneda?: string;
    indicadores?: { metrica: string; nombre: string; unidad: 'money' | 'count' | 'percent'; semana: number; semana_anterior: number; cambio_vs_anterior_pct?: number | null }[];
    conversaciones?: { semana: { vendido: number }; semana_anterior: { vendido: number } };
}

export type MonthlyReportDetail = ReportSummary & { summary?: string | null; facts?: MonthlyFacts };

const indexKey = (ws: string) => ['ws', ws, 'reports'];

/** Prende o apaga el informe por correo para quien lo toca: se ve al instante y vuelve como estaba si no se pudo guardar. */
export function useReportEmail(ws: string) {
    const client = useQueryClient();
    return useMutation({
        mutationFn: (body: { report: ReportKind; on: boolean }) => api.put<Pick<MonthlyReportsIndex, 'emails' | 'recipients'>>(`${wsPath(ws)}/reports/email`, body),
        onMutate: ({ report, on }) => {
            const before = client.getQueryData<MonthlyReportsIndex>(indexKey(ws));
            if (before?.emails) client.setQueryData<MonthlyReportsIndex>(indexKey(ws), { ...before, emails: { ...before.emails, [report]: on } });
            return before;
        },
        onError: (_error, _body, before) => {
            if (before) client.setQueryData(indexKey(ws), before);
        },
        onSuccess: (saved) => client.setQueryData<MonthlyReportsIndex>(indexKey(ws), (now) => (now ? { ...now, ...saved } : now)),
    });
}

export function useMonthlyReports(ws: string) {
    return useQuery({ queryKey: indexKey(ws), queryFn: ({ signal }) => api.get<MonthlyReportsIndex>(`${wsPath(ws)}/reports`, signal) });
}

export function useMonthlyReport(ws: string, id: string | null) {
    return useQuery({
        queryKey: ['ws', ws, 'reports', 'one', id ?? ''],
        enabled: id !== null,
        queryFn: async ({ signal }) => (await api.get<{ report: MonthlyReportDetail }>(`${wsPath(ws)}/reports/${encodeURIComponent(id ?? '')}`, signal)).report,
    });
}

/** Lo que va a llegar el día 1 (los hechos del mes anterior, sin guardarlo ni escribir el resumen). */
export function useMonthlyPreview(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: ['ws', ws, 'reports', 'preview'],
        enabled,
        staleTime: 5 * 60_000,
        queryFn: ({ signal }) => api.get<{ period: string; facts: MonthlyFacts }>(`${wsPath(ws)}/reports/preview`, signal),
    });
}
