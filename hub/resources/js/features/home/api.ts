import { queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type {
    AgentSales,
    AgentNeeds,
    DetailMetric,
    DetailPeriod,
    DismissReason,
    FirstWeek,
    Home,
    HomeAway,
    HomeConversations,
    HomeDetail,
    HomeKpis,
    HomeMoney,
    KpiKey,
    TodayItem,
    WaitingChat,
} from './types';

/* El Inicio nuevo: GET /api/w/{ws}/home. Lo caro viene en caché del servidor; aquí se refresca cada minuto. */

export const homeKeys = {
    home: (ws: string) => ['ws', ws, 'home'] as const,
    detail: (ws: string, metric: DetailMetric, period: DetailPeriod) => ['ws', ws, 'home', 'detail', metric, period] as const,
};

/** El Inicio (también para precargarlo al pasar el puntero por el menú). */
export function homeQuery(ws: string) {
    return queryOptions({ queryKey: homeKeys.home(ws), queryFn: ({ signal }) => api.get<Home>(`${wsPath(ws)}/home`, signal), staleTime: 30_000 });
}

export function useHome(ws: string, enabled = true) {
    return useQuery({ ...homeQuery(ws), refetchInterval: 60_000, enabled });
}

/** «Abrir cada número» (0.15.0): los chats o las ventas detrás de una cifra del Inicio, solo cuando se abre. */
export function useHomeDetail(ws: string, metric: DetailMetric | null, period: DetailPeriod) {
    return useQuery({
        queryKey: homeKeys.detail(ws, metric ?? 'chats', period),
        queryFn: ({ signal }) => api.get<HomeDetail>(`${wsPath(ws)}/home/detail?metric=${encodeURIComponent(metric ?? '')}&period=${period}`, signal),
        enabled: metric !== null,
        staleTime: 30_000,
    });
}

/**
 * Descartar una sugerencia de «Para hoy» por 30 días con su motivo (0.15.0). Sale de la lista en el momento y
 * `undo` la devuelve («Deshacer» en el aviso, sin preguntar antes).
 */
export function useDismissToday(ws: string) {
    const qc = useQueryClient();
    const key = homeKeys.home(ws);
    const dismiss = useMutation({
        mutationFn: ({ item, reason }: { item: TodayItem; reason: DismissReason }) =>
            api.post<{ key: string; until: string }>(`${wsPath(ws)}/home/today/dismiss`, { key: item.key, reason }),
        onMutate: async ({ item }) => {
            await qc.cancelQueries({ queryKey: key, exact: true });
            const previous = qc.getQueryData<Home>(key);
            if (previous) {
                qc.setQueryData<Home>(key, { ...previous, today: previous.today.filter((i) => i.key !== item.key) });
            }
            return { previous };
        },
        onError: (_error, _vars, context) => {
            if (context?.previous) {
                qc.setQueryData(key, context.previous);
            }
        },
    });
    const undo = useMutation({
        mutationFn: (item: TodayItem) => api.delete<{ key: string }>(`${wsPath(ws)}/home/today/dismiss?key=${encodeURIComponent(item.key)}`),
        onSettled: () => qc.invalidateQueries({ queryKey: key, exact: true }),
    });
    return { dismiss, undo };
}

// ── Lógica pura ─────────────────────────────────────────────────────────────

/** Qué va primero en el Inicio (enfoque v3 §4): las conversaciones, o la invitación a conectar WhatsApp. */
export function conversationsMode(conversations: Pick<HomeConversations, 'available'> | null): 'hidden' | 'connect' | 'live' {
    if (conversations === null) {
        return 'hidden';
    }
    return conversations.available ? 'live' : 'connect';
}

/** «Mientras no estabas» se muestra solo si pasó algo desde la visita anterior. */
export function awayHasNews(away: HomeAway | null): away is HomeAway {
    return away !== null && away.attended + away.new_chats + away.sales.orders + away.waiting > 0;
}

/** Las partes de «Tu agente necesita» con algo pendiente, cada una con su parte de «Por revisar». */
export function agentNeedRows(needs: AgentNeeds | null): { key: Exclude<keyof AgentNeeds, 'total'>; count: number; to: string }[] {
    if (needs === null || needs.total === 0) {
        return [];
    }
    const parts: Record<Exclude<keyof AgentNeeds, 'total'>, string> = { questions: 'preguntas', proposals: 'orden', lessons: 'reglas', gaps: 'vacios' };
    return (Object.keys(parts) as (keyof typeof parts)[])
        .filter((k) => needs[k] > 0)
        .map((k) => ({ key: k, count: needs[k], to: `bandeja/agente?seccion=revisar&parte=${parts[k]}` }));
}

/** «La primera semana de tu agente» se esconde al completarla. */
export function firstWeekOpen(week: FirstWeek | null): week is FirstWeek {
    return week !== null && week.total > 0 && week.completed < week.total;
}

/** El embudo corto del mes, con el ancho de cada barra frente a los chats (mínimo visible si hay algo). */
export function funnelSteps(funnel: HomeConversations['funnel']): { key: 'chats' | 'attended' | 'resolved_alone' | 'bought'; value: number; pct: number }[] {
    const top = Math.max(funnel.chats, funnel.attended, 1);
    return (['chats', 'attended', 'resolved_alone', 'bought'] as const).map((key) => ({
        key,
        value: funnel[key],
        pct: funnel[key] > 0 ? Math.max(4, Math.round((funnel[key] / top) * 100)) : 0,
    }));
}

/** El tiempo ahorrado en horas y minutos. */
export function savedTime(minutes: number): { hours: number; minutes: number } {
    return { hours: Math.floor(minutes / 60), minutes: minutes % 60 };
}

/** La IA frente al equipo en las ventas desde conversaciones (porcentajes que suman 100, o null sin ventas). */
export function salesSplit(sales: Pick<HomeConversations['sales'], 'ai' | 'team' | 'leads'>): { ai: number; team: number; leads: number } | null {
    const ai = Number(sales.ai.revenue);
    const team = Number(sales.team.revenue);
    const leads = Number(sales.leads.revenue);
    const total = ai + team + leads;
    if (total <= 0) {
        return null;
    }
    // Cada parte redondeada y lo que falte para 100 a la más grande: una parte en $ 0 nunca sale con «1%».
    const raw = { ai: (ai / total) * 100, team: (team / total) * 100, leads: (leads / total) * 100 };
    const out = { ai: Math.round(raw.ai), team: Math.round(raw.team), leads: Math.round(raw.leads) };
    const top = (['ai', 'team', 'leads'] as const).reduce((a, b) => (raw[b] > raw[a] ? b : a));
    out[top] += 100 - out.ai - out.team - out.leads;
    return out;
}

/**
 * «Por agente» (0.23.0): lo vendido por cada agente de IA, de más a menos, con su parte del total de los agentes. Solo
 * con más de un agente (con uno, la tarjeta es la de siempre) y cuando alguno vendió (todo en $ 0 no dice nada); filas
 * sin forma se ignoran.
 */
export function agentSales(sales: { agents?: unknown }): (AgentSales & { pct: number })[] {
    const list: unknown[] = Array.isArray(sales.agents) ? (sales.agents as unknown[]) : [];
    const rows = list.filter((a): a is AgentSales => {
        if (typeof a !== 'object' || a === null) return false;
        const r = a as Record<string, unknown>;
        return typeof r.key === 'string' && typeof r.name === 'string' && Number.isFinite(Number(r.revenue));
    });
    if (rows.length < 2) {
        return [];
    }
    const total = rows.reduce((sum, a) => sum + Math.max(0, Number(a.revenue)), 0);
    if (total <= 0 && !rows.some((a) => a.orders > 0)) {
        return [];
    }
    return rows
        .map((a) => ({ ...a, orders: Number.isFinite(a.orders) ? a.orders : 0, pct: total > 0 ? Math.round((Math.max(0, Number(a.revenue)) / total) * 100) : 0 }))
        .sort((a, b) => Number(b.revenue) - Number(a.revenue));
}

/** Adónde lleva «Atender» un chat que espera. */
export function chatLink(chat: Pick<WaitingChat, 'id'>): string {
    return `bandeja/${chat.id}`;
}

/** Qué muestra la tarjeta héroe: el dinero generado, o el potencial cuando todavía no hay (o es muy poco). */
export function heroMode(home: Pick<Home, 'money' | 'potential'>): 'money' | 'potential' | 'empty' {
    if (!home.money.low) {
        return 'money';
    }
    return home.potential !== null ? 'potential' : Number(home.money.total) > 0 ? 'money' : 'empty';
}

/** La tendencia del dinero generado frente al mes anterior. */
export function moneyTrend(money: Pick<HomeMoney, 'change_pct'>): 'up' | 'down' | 'flat' | null {
    if (money.change_pct === null) {
        return null;
    }
    return money.change_pct > 0 ? 'up' : money.change_pct < 0 ? 'down' : 'flat';
}

/** Las acciones de «Para hoy» que bloquean el resto (conectar la web o un canal) van destacadas. */
export function isBlocking(item: Pick<TodayItem, 'kind'>): boolean {
    return item.kind === 'connect_site' || item.kind === 'connect_channel' || item.kind === 'import_failed';
}

/**
 * Adónde lleva una acción de «Para hoy». Mientras el asistente no termine, conectar la web o un canal abre su paso del
 * asistente (con la espera en vivo y lo que desbloquea), no la pantalla de configuración.
 */
export function todayLink(item: Pick<TodayItem, 'kind' | 'to'>, setupOpen: boolean): string {
    if (setupOpen && item.kind === 'connect_site') {
        return 'configurar?paso=connect';
    }
    if (setupOpen && item.kind === 'connect_channel') {
        return 'configurar?paso=channels';
    }
    return item.to;
}

/** Hacia dónde es bueno que se mueva un KPI (la primera respuesta, cuanto menos mejor). */
export function kpiBetter(key: KpiKey): 'up' | 'down' {
    return key === 'first_response_minutes' ? 'down' : 'up';
}

/** La serie de 30 días de un KPI para su minigráfica, o undefined si el servidor no la manda. */
export function kpiSeries(kpis: Pick<HomeKpis, 'series' | 'series_keys'>, key: KpiKey): number[] | undefined {
    if (!kpis.series_keys.includes(key)) {
        return undefined;
    }
    const values = kpis.series.map((p) => p[key] ?? 0);
    // Una línea plana en cero no dice nada: sin minigráfica hasta que haya datos.
    return values.some((v) => v !== 0) ? values : undefined;
}
