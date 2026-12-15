import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { leadKeys } from './api';

/* Equipo de ventas (0.54.0, modulos.md M18): el informe por asesor y «Tu ritmo». */

export const TEAM_PERIODS = ['month', 'last_month', '30', '90'] as const;
export type TeamPeriod = (typeof TEAM_PERIODS)[number];

export interface ChatSales {
    orders: number;
    revenue: string;
}

export interface SellerRow {
    id: string;
    name: string;
    /** Falso si ya no está en el espacio de trabajo pero tiene leads o tareas. */
    member: boolean;
    new_leads: number;
    won: number;
    won_value: string;
    lost: number;
    close_rate: number | null;
    open: number;
    unattended: number;
    overdue_tasks: number;
    tasks_done: number;
    first_response_median: number | null;
    chat_sales: ChatSales;
    connected_seconds: number;
}

export interface TeamReport {
    period: TeamPeriod;
    from: string;
    to: string;
    currency: string;
    sellers: SellerRow[];
    unassigned: { open: number; unattended: number; won: number; won_value: string; overdue_tasks: number };
    totals: { won: number; won_value: string; close_rate: number | null; unattended: number; overdue_tasks: number; chat_revenue: string };
}

export interface PacePeriod {
    won: number;
    won_value: string;
    lost: number;
    close_rate: number | null;
    attended: number;
    tasks_done: number;
    chat_sales: ChatSales;
}

export interface SalesPace {
    user: string;
    from: string;
    to: string;
    previous_from: string;
    previous_to: string;
    currency: string;
    current: PacePeriod;
    previous: PacePeriod;
    now: { open: number; unattended: number; overdue_tasks: number };
    days: { day: number; value: string; previous: string }[];
}

export const teamKeys = {
    report: (ws: string, period: TeamPeriod) => [...leadKeys.all(ws), 'team-report', period] as const,
    pace: (ws: string, user: string) => [...leadKeys.all(ws), 'pace', user] as const,
};

export function useTeamReport(ws: string, period: TeamPeriod) {
    return useQuery({
        queryKey: teamKeys.report(ws, period),
        staleTime: 60_000,
        queryFn: ({ signal }) => api.get<TeamReport>(`${wsPath(ws)}/leads/team-report?period=${period}`, signal),
    });
}

/** `user` = `me` o el ID público de una persona; vacío no consulta. */
export function useSalesPace(ws: string, user: string) {
    return useQuery({
        queryKey: teamKeys.pace(ws, user),
        enabled: user !== '',
        staleTime: 60_000,
        queryFn: ({ signal }) => api.get<SalesPace>(`${wsPath(ws)}/leads/pace?user=${encodeURIComponent(user)}`, signal),
    });
}

/** El periodo de la URL (`?periodo=`) o el mes en curso. */
export function parsePeriod(raw: string | null): TeamPeriod {
    return (TEAM_PERIODS as readonly string[]).includes(raw ?? '') ? (raw as TeamPeriod) : 'month';
}

export const SELLER_SORTS = ['won_value', 'close_rate', 'unattended', 'chat_sales'] as const;
export type SellerSort = (typeof SELLER_SORTS)[number];

/** Ordena el equipo por la columna elegida (de mayor a menor; sin tasa al final) y, si empatan, por nombre. */
export function sortSellers(rows: readonly SellerRow[], by: SellerSort): SellerRow[] {
    const key = (r: SellerRow): number => {
        switch (by) {
            case 'close_rate':
                return r.close_rate ?? -1;
            case 'unattended':
                return r.unattended;
            case 'chat_sales':
                return Number(r.chat_sales.revenue);
            default:
                return Number(r.won_value);
        }
    };
    return [...rows].sort((a, b) => key(b) - key(a) || a.name.localeCompare(b.name));
}

/** Lo que pide atención de una persona: leads sin atender o tareas vencidas. */
export function needsAttention(row: Pick<SellerRow, 'unattended' | 'overdue_tasks'>): boolean {
    return row.unattended > 0 || row.overdue_tasks > 0;
}

/** Horas conectadas en palabras cortas: null si no se conectó. */
export function connectedHours(seconds: number): { h: number; m: number } | null {
    if (seconds <= 0) return null;
    const min = Math.round(seconds / 60);
    return { h: Math.floor(min / 60), m: min % 60 };
}

/**
 * La serie de «Tu ritmo» para `TrendChart`: el dinero ganado acumulado por día de este mes (`data`) y el del mismo día
 * del mes pasado (`previous`), alineados por posición.
 */
export function paceSeries(pace: Pick<SalesPace, 'from' | 'previous_from' | 'days'>): { data: { date: string; value: number }[]; previous: { date: string; value: number }[] } {
    const month = pace.from.slice(0, 8);
    const prevMonth = pace.previous_from.slice(0, 8);
    const prevDays = daysInMonth(pace.previous_from);
    return {
        data: pace.days.map((d) => ({ date: `${month}${pad(d.day)}`, value: Number(d.value) })),
        previous: pace.days.map((d) => ({ date: `${prevMonth}${pad(Math.min(d.day, prevDays))}`, value: Number(d.previous) })),
    };
}

function daysInMonth(ymd: string): number {
    const [y, m] = ymd.split('-').map(Number);
    return new Date(Date.UTC(y ?? 1970, m ?? 1, 0)).getUTCDate();
}

function pad(n: number): string {
    return String(n).padStart(2, '0');
}
