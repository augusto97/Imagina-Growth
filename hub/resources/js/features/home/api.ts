import { queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { AgentNeeds, AgentSales, DetailMetric, DetailPeriod, DetailRange, DismissReason, FirstWeek, Home, HomeAway, HomeConversations, HomeDetail, HomeKpis, HomeMoney, HomeNight, KpiKey, MoneyParts, TodayItem, WaitingChat } from './types';

/* El Inicio nuevo: GET /api/w/{ws}/home. Lo caro viene en caché del servidor; aquí se refresca cada minuto. */

export const homeKeys = {
    home: (ws: string) => ['ws', ws, 'home'] as const,
    detail: (ws: string, metric: DetailMetric, period: DetailPeriod, range?: DetailRange | null, strategy?: string | null) =>
        ['ws', ws, 'home', 'detail', metric, period, range?.from ?? null, range?.to ?? null, strategy ?? null] as const,
};

/** El Inicio. */
export function homeQuery(ws: string) {
    return queryOptions({ queryKey: homeKeys.home(ws), queryFn: ({ signal }) => api.get<Home>(`${wsPath(ws)}/home`, signal), staleTime: 30_000 });
}

/**
 * La precarga al pasar el puntero por el menú (0.84.0, auditoría 84 R27): pide el Inicio con `prefetch=1`, que no cuenta como
 * visita («Mientras no estabas» contaba desde el puntero). El dato queda por renovar: la pantalla se ve al momento y su propio
 * pedido marca la visita.
 */
export async function prefetchHome(qc: QueryClient, ws: string): Promise<void> {
    // Con el Inicio a la vista no hace falta: se renueva solo cada minuto.
    const queryKey = homeKeys.home(ws);
    if (qc.getQueryCache().find({ queryKey, exact: true })?.isActive()) {
        return;
    }
    const answers = () => qc.getQueryState(queryKey)?.dataUpdateCount ?? 0;
    const before = answers();
    await qc.query({ ...homeQuery(ws), queryFn: ({ signal }) => api.get<Home>(`${wsPath(ws)}/home?prefetch=1`, signal) });
    if (answers() > before) {
        await qc.invalidateQueries({ queryKey, exact: true });
    }
}

export function useHome(ws: string, enabled = true) {
    return useQuery({ ...homeQuery(ws), refetchInterval: 60_000, enabled });
}

/** La URL del detalle de una cifra; con `range` (0.33.0, R6), las fechas de Resultados. */
export function homeDetailUrl(ws: string, metric: DetailMetric, period: DetailPeriod, range?: DetailRange | null, strategy?: string | null): string {
    const dates = period === 'range' && range ? `&from=${encodeURIComponent(range.from)}&to=${encodeURIComponent(range.to)}` : '';
    // «Ver los pedidos» de una estrategia (0.34.0, A7).
    const of = metric === 'strategy_sales' && strategy ? `&strategy=${encodeURIComponent(strategy)}` : '';
    return `${wsPath(ws)}/home/detail?metric=${encodeURIComponent(metric)}&period=${period}${dates}${of}`;
}

/** «Abrir cada número» (0.15.0): los chats o las ventas detrás de una cifra del Inicio o de Resultados, solo cuando se abre. */
export function useHomeDetail(ws: string, metric: DetailMetric | null, period: DetailPeriod, range?: DetailRange | null, strategy?: string | null) {
    return useQuery({
        queryKey: homeKeys.detail(ws, metric ?? 'chats', period, range, strategy),
        queryFn: ({ signal }) => api.get<HomeDetail>(homeDetailUrl(ws, metric ?? 'chats', period, range, strategy), signal),
        enabled: metric !== null && (period !== 'range' || !!range) && (metric !== 'strategy_sales' || !!strategy),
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

/**
 * «Mientras no estabas» se muestra solo si pasó algo desde la visita anterior y, con «Mientras dormías» en pantalla,
 * solo si agrega algo: con las mismas cifras de la noche y nada nuevo, es la misma noticia dos veces (0.59.0).
 */
export function awayHasNews(away: HomeAway | null, withWaiting = true, night: HomeNight | null = null): away is HomeAway {
    if (away === null || away.attended + away.new_chats + away.sales.orders + (withWaiting ? away.waiting : 0) === 0) {
        return false;
    }
    return !(sameAsNight(away, night) && away.sales.orders === night?.sales.orders && away.new_chats === 0 && (!withWaiting || away.waiting === 0));
}

/** Lo que atendió y resolvió la IA mientras no estabas es lo mismo que ya dice «Mientras dormías»: no se repite. */
export function sameAsNight(away: HomeAway, night: HomeNight | null): boolean {
    return nightHasNews(night) && away.attended === night.attended && away.resolved_alone === night.resolved_alone;
}

/** «Mientras dormías» solo si la IA atendió o vendió algo fuera del horario del equipo. */
export function nightHasNews(night: HomeNight | null): night is HomeNight {
    return night !== null && night.attended + night.sales.orders > 0;
}

/** Las partes de «Tu agente necesita» con algo pendiente, cada una con su parte de «Por revisar» (las acciones que fallan, con las acciones). */
export function agentNeedRows(needs: AgentNeeds | null): { key: Exclude<keyof AgentNeeds, 'total'>; count: number; to: string }[] {
    if (needs === null || needs.total === 0) {
        return [];
    }
    const parts: Record<Exclude<keyof AgentNeeds, 'total'>, string> = {
        actions: 'atiende&parte=acciones',
        questions: 'revisar&parte=preguntas',
        proposals: 'revisar&parte=orden',
        lessons: 'revisar&parte=reglas',
        gaps: 'revisar&parte=vacios',
    };
    return (Object.keys(parts) as (keyof typeof parts)[]).map((k) => ({ key: k, count: needs[k] ?? 0, to: `bandeja/agente?seccion=${parts[k]}` })).filter((row) => row.count > 0);
}

/** «La primera semana de tu agente» se esconde al completarla. */
export function firstWeekOpen(week: FirstWeek | null): week is FirstWeek {
    return week !== null && week.total > 0 && week.completed < week.total;
}

/** El embudo corto del mes, con el ancho de cada barra frente a los chats (mínimo visible si hay algo). */
export function funnelSteps(funnel: HomeConversations['funnel']): { key: 'chats' | 'attended' | 'resolved_alone' | 'bought'; value: number; pct: number }[] {
    // Nada de ceros sueltos (0.33.0, R13): sin chats en el mes no hay embudo (la tarjeta lo dice en una frase) y, si la
    // IA no atendió ninguno, el embudo va de los chats a las ventas sin los dos pasos de la IA en cero.
    if (funnel.chats <= 0 && funnel.attended <= 0) {
        return [];
    }
    const top = Math.max(funnel.chats, funnel.attended, 1);
    const keys = funnel.attended > 0 ? (['chats', 'attended', 'resolved_alone', 'bought'] as const) : (['chats', 'bought'] as const);
    return keys.map((key) => ({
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

/** Adónde lleva «Atender» un chat que espera; si la IA pregunta algo (0.87.0), con el cursor en la respuesta. */
export function chatLink(chat: Pick<WaitingChat, 'id' | 'asks'>): string {
    return `bandeja/${chat.id}${chat.asks ? '?accion=contestar' : ''}`;
}

/**
 * Qué muestra la tarjeta héroe: el dinero generado, o el potencial cuando todavía no hay (o es muy poco). Con ventas
 * desde los chats siempre el dinero (0.29.0, R2): es la cifra que guía y no se esconde detrás del potencial.
 */
export function heroMode(home: Pick<Home, 'money' | 'potential'>): 'money' | 'potential' | 'empty' {
    if (!home.money.low || Number(home.money.parts.chats.revenue) > 0) {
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

export type MoneyPartKey = 'chats' | 'flows' | 'campaigns' | 'other';

export interface MoneyPartSub {
    key: string;
    /** Clave del texto (`home.money.parts.sub.ai`, `home.money.parts.module.quotes`). */
    label: string;
    metric: DetailMetric;
    revenue: string;
    orders: number;
}

export interface MoneyPartRow {
    key: MoneyPartKey;
    /** Clave del texto de la fila: la parte o, si lo demás es un solo módulo o se abre en sus módulos, el módulo. */
    label: string;
    metric: DetailMetric;
    revenue: string;
    orders: number;
    /** Ancho de la barra frente a la parte más grande (4 a 100). */
    bar: number;
    /** Dentro de los chats, la IA, el equipo y los clientes ganados; dentro de lo demás, cada módulo. Solo lo que vendió. */
    sub: MoneyPartSub[];
}

const PART_METRIC: Record<MoneyPartKey, DetailMetric> = { chats: 'conversation_sales', flows: 'flow_sales', campaigns: 'campaign_sales', other: 'other_sales' };
const CHAT_PART_METRIC = { ai: 'ai_sales', team: 'team_sales', leads: 'lead_sales' } as const;

const sold = (p: { revenue: string; orders: number }) => p.orders > 0 || Number(p.revenue) > 0;

/**
 * «Generado este mes» en filas (0.29.0, R2): primero los chats (con la IA y el equipo debajo), después las
 * automatizaciones, las campañas y lo demás; solo las partes que vendieron algo, en ese orden fijo (el dueño las ubica
 * siempre en el mismo lugar). Sin partes (un servidor de antes) no hay filas.
 *
 * Lo demás dice de dónde salió (0.59.0): con un solo módulo, la fila lleva su nombre («Cotizador»); con varios, van
 * debajo; y si es lo único que vendió (lo común en un negocio de servicios) cada módulo es su propia fila, en lugar de
 * un «Lo demás» al 100 %.
 */
export function moneyPartRows(parts: MoneyParts | undefined): MoneyPartRow[] {
    if (!parts) {
        return [];
    }
    const keys: MoneyPartKey[] = ['chats', 'flows', 'campaigns', 'other'];
    const present = keys.filter((key) => sold(parts[key]));
    const modules: MoneyPartSub[] = (parts.other.modules ?? [])
        .filter(sold)
        .map((m) => ({ key: m.key, label: `home.money.parts.module.${m.key}`, metric: 'other_sales', revenue: m.revenue, orders: m.orders }));
    const bar = (revenue: string, top: number) => Math.max(4, Math.round(((Number(revenue) || 0) / top) * 100));
    if (present.length === 1 && present[0] === 'other' && modules.length > 1) {
        const top = Math.max(1, ...modules.map((m) => Number(m.revenue) || 0));
        return modules.map((m) => ({ key: 'other', label: m.label, metric: m.metric, revenue: m.revenue, orders: m.orders, bar: bar(m.revenue, top), sub: [] }));
    }
    const top = Math.max(1, ...present.map((key) => Number(parts[key].revenue) || 0));
    return present.map((key) => ({
        key,
        label: key === 'other' && modules.length === 1 ? (modules[0]?.label ?? 'home.money.parts.other') : `home.money.parts.${key}`,
        metric: PART_METRIC[key],
        revenue: parts[key].revenue,
        orders: parts[key].orders,
        bar: bar(parts[key].revenue, top),
        sub:
            key === 'chats'
                ? (['ai', 'team', 'leads'] as const)
                      .filter((k) => sold(parts.chats[k]))
                      .map((k) => ({ key: k, label: `home.money.parts.sub.${k}`, metric: CHAT_PART_METRIC[k], revenue: parts.chats[k].revenue, orders: parts.chats[k].orders }))
                : key === 'other' && modules.length > 1
                  ? modules
                  : [],
    }));
}

/**
 * La franja del Inicio en el celular (0.29.0, R5): lo vendido por los chats en el mes, cuántos esperan a una persona
 * (`WaitingChats`, la misma cuenta del bloque de conversaciones) y el chat que «Atender» abre: uno en el que la IA le
 * pregunta algo al equipo (0.87.0) o, si no hay, el que más espera (`waiting.top[0]`, el mismo de «Atender el siguiente» de la bandeja). Sin ventas, nada de «$0»; sin permiso de la
 * bandeja, sin «Atender».
 */
export function mobileStrip(conv: Pick<HomeConversations, 'sales' | 'waiting'>, canOpen: boolean): { sold: string | null; waiting: number; next: WaitingChat | null } {
    return {
        sold: Number(conv.sales.total) > 0 ? conv.sales.total : null,
        waiting: conv.waiting.count,
        next: canOpen && conv.waiting.count > 0 ? (conv.waiting.top[0] ?? null) : null,
    };
}
