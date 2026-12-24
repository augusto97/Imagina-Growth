import type { OnboardingStatus, OnboardingStepKey } from '@/features/onboarding/types';
import type { BusinessType, MonthRange, StrategyKey, StrategyPotential, StrategySummary } from '@/features/strategies/types';
import type { MoneyDaily } from './pace';

/*
 * El Inicio (docs/diseno/rediseno-v2.md §5 y docs/diseno/enfoque-v3.md §4): GET /api/w/{ws}/home
 * (App\Domain\Home\Queries\HomeOverview y, desde la 0.15.0, HomeConversations).
 */

/** Lo que generó cada estrategia (o lo que no es una estrategia: campañas, afiliados, otras automatizaciones). */
export interface MoneyBreakdownRow {
    strategy: StrategyKey | null;
    bucket: string;
    name: string;
    revenue: string;
    orders: number;
}

export interface HomeMoney {
    /** Montos como texto decimal en la moneda del espacio de trabajo. */
    total: string;
    orders: number;
    /** Todas las ventas del negocio en el mes (lo que la plataforma ayudó y lo que no). */
    store_total: string;
    share_pct: number;
    previous: { total: string; orders: number; share_pct: number; from: string; to: string };
    /** Contra el mes anterior; null si el anterior fue 0. */
    change_pct: number | null;
    breakdown: MoneyBreakdownRow[];
    /**
     * «Tu dinero del mes» en sus partes (0.29.0, R2; `MoneyGenerated::parts`): la suma es `total`. `chats` es la misma
     * cifra de `conversations.sales` (IA, equipo y clientes ganados por un chat).
     */
    parts: MoneyParts;
    /** En cero o bajo: el Inicio muestra el potencial. */
    low: boolean;
    /** «Cómo va el mes» (0.61.0): lo generado cada día de este mes y del mes pasado completo (`HomeOverview::moneyDaily`). */
    daily?: MoneyDaily;
}

export interface MoneyParts {
    chats: SalesPart & { ai: SalesPart; team: SalesPart; leads: SalesPart };
    flows: SalesPart;
    campaigns: SalesPart;
    /** Lo demás, con su reparto por módulo (`modules`, 0.59.0: formularios, citas, cotizador, referidos…). */
    other: SalesPart & { modules?: (SalesPart & { key: string })[] };
}

export interface HomePotential extends StrategyPotential {
    strategy: StrategyKey;
    name: string;
    status: 'available' | 'needs_setup' | 'paused';
}

export type TodayKind =
    | 'connect_site'
    | 'import_running'
    | 'import_failed'
    | 'connect_channel'
    | 'strategy_attention'
    | 'reply_conversations'
    | 'contact_leads'
    | 'insight'
    | 'activate_strategy';

/** Una acción de «Para hoy» con su enlace (ruta relativa a /w/:ws) y por qué importa. Los textos ya vienen traducidos. */
export interface TodayItem {
    kind: TodayKind;
    key: string;
    group: 'setup' | 'strategy' | 'conversations' | 'leads' | 'insight';
    title: string;
    why: string;
    action: string;
    to: string;
    priority: number;
    strategy: StrategyKey | null;
    /** El problema de una estrategia que necesita atención (`strategies.problems`), p. ej. `ai_unavailable`. */
    problem?: string;
    count?: number;
    since?: string | null;
    amount?: string | null;
    insight_id?: string;
    severity?: 'critical' | 'warning' | 'opportunity' | 'info';
    /** Se puede descartar por 30 días con un motivo (recomendaciones y estrategias sugeridas). */
    dismissible?: boolean;
}

/** Por qué se descarta una sugerencia de «Para hoy» (App\Domain\Home\Actions\DismissTodayItem::REASONS). */
export const DISMISS_REASONS = ['done', 'not_relevant', 'later'] as const;
export type DismissReason = (typeof DISMISS_REASONS)[number];

// ── Conversaciones (0.15.0, enfoque v3 §4) ─────────────────────────────────

/**
 * Un chat que espera a una persona: la IA lo pasó al equipo (`handoff`) o sigue sin respuesta. `last` es lo último que escribió
 * por ese canal, solo para quien usa la bandeja (0.84.0). `asks`: la IA espera que alguien le conteste algo para decírselo (0.87.0).
 */
export interface WaitingChat {
    id: string;
    name: string;
    channel: string | null;
    since: string | null;
    handoff: boolean;
    asks?: boolean;
    last?: { text: string | null; type: string } | null;
}

export interface SalesPart {
    revenue: string;
    orders: number;
}

/** Ventas desde conversaciones (MoneyGenerated::fromConversations, inteligencia.md §5.6): la métrica que guía. */
export interface ConversationSales {
    currency: string;
    from: string;
    to: string;
    total: string;
    orders: number;
    /** Lo que cerró el agente con IA, lo que cerró el equipo desde la bandeja y los clientes ganados que llegaron por un chat. */
    ai: SalesPart;
    team: SalesPart;
    leads: SalesPart;
    /** Todas las ventas del negocio en el periodo, para el porcentaje. */
    store_total: string;
    share_pct: number;
    /** «Cómo lo contamos»: la ventana de atribución en días. */
    window_days: number;
    previous: { total: string; orders: number; from: string; to: string };
    change_pct: number | null;
    /** Varios agentes (0.23.0): lo vendido por cada agente de IA (el principal con `main`); solo con más de un agente. */
    agents?: AgentSales[];
}

/** Lo que vendió un agente de IA en el mes (0.23.0, `agentSales` lo pone en su forma). */
export interface AgentSales {
    key: string;
    name: string;
    avatar: string | null;
    revenue: string;
    orders: number;
}

export interface HomeConversations {
    /** Hay un canal de conversación conectado o chats del mes; si no, el Inicio invita a conectar WhatsApp. */
    available: boolean;
    channel: { connected: boolean; whatsapp: 'active' | 'down' | null };
    /** `ai_unavailable` (0.26.1): prendido pero sin IA (`disabled`, `plan` o `budget`); null si puede responder. */
    agent: { enabled: boolean; mode: string; on: boolean; when: string; ai_unavailable?: 'disabled' | 'plan' | 'budget' | 'own_key' | 'own_models' | 'own_error' | 'own_budget' | null };
    /** `questions` (0.87.0): en cuántos la IA le pregunta algo al equipo. */
    waiting: { count: number; questions?: number; oldest_since: string | null; top: WaitingChat[] };
    today: { attended: number; resolved_alone: number; replies: number };
    sales: ConversationSales;
    /** El embudo corto del mes: chats → los atendió la IA → los resolvió sola → compraron. */
    funnel: { chats: number; attended: number; resolved_alone: number; bought: number; revenue: string };
    /**
     * El tiempo que ahorró la IA: cada respuesta vale lo que tarda tu equipo en responder (`measured`, mediana de `samples`
     * respuestas suyas, 0.33.0) o, si aún no se puede medir, el supuesto de un minuto.
     */
    time_saved: { minutes: number; replies: number; minutes_per_reply: number; measured: boolean; samples: number };
    services: { leads_today: number; appointments_today: number } | null;
}

/** «Mientras no estabas»: desde la visita anterior de la persona al Inicio. */
export interface HomeAway {
    from: string;
    attended: number;
    resolved_alone: number;
    sales: { total: string; orders: number };
    waiting: number;
    new_chats: number;
}

/** «Mientras dormías» (0.33.0): lo que atendió y vendió la IA en el último tramo fuera del horario del equipo. */
export interface HomeNight {
    from: string;
    to: string;
    attended: number;
    resolved_alone: number;
    sales: { total: string; orders: number };
    minutes_saved: number;
}

/** «Tu agente necesita»: lo que espera en «Por revisar» y, desde la 0.87.0, las acciones que fallan. */
export interface AgentNeeds {
    actions?: number;
    questions: number;
    proposals: number;
    lessons: number;
    gaps: number;
    total: number;
}

export interface FirstWeekStep {
    key: 'channel' | 'profile' | 'reviews';
    done: boolean;
    count?: number;
    target?: number;
    /** Ruta relativa a /w/:ws. */
    to: string;
}

/** «La primera semana de tu agente». */
export interface FirstWeek {
    steps: FirstWeekStep[];
    completed: number;
    total: number;
}

/** Lo que frena ventas ahora (WhatsApp caído, plantillas rechazadas, tope de IA). */
export interface HomeAlert {
    key: 'whatsapp_down' | 'templates_rejected' | 'ai_off' | 'ai_plan' | 'ai_budget' | 'ai_own_key' | 'ai_own_models' | 'ai_own_error' | 'ai_own_budget';
    to: string;
    count?: number;
}

/** Qué puede abrir la persona desde las cifras (los nombres de los clientes solo si ve todos los contactos). */
export interface HomeCan {
    open_chats: boolean;
    open_sales: boolean;
    see_names: boolean;
    manage_agent: boolean;
}

/** Las cifras del Inicio que se abren (GET home/detail, App\Domain\Home\Queries\HomeDetail). */
export type DetailMetric =
    | 'waiting'
    | 'chats'
    | 'attended'
    | 'resolved_alone'
    // Los pasos del embudo de Resultados (0.33.0, R6): con respuesta y con enlace o carrito.
    | 'replied'
    | 'linked'
    | 'conversation_sales'
    // Todas las ventas del negocio (0.76.0): «Ventas» de «Tu negocio» y de Resultados, con de qué está hecha (`parts`).
    | 'sales'
    | 'ai_sales'
    | 'team_sales'
    | 'lead_sales'
    | 'generated'
    | 'flow_sales'
    | 'campaign_sales'
    | 'other_sales'
    // Las ventas de una estrategia (0.34.0, A7: «Ver los pedidos»), con `strategy`.
    | 'strategy_sales';
/** `range` (0.33.0, R6): las fechas de Resultados, con `DetailRange`. */
export type DetailPeriod = 'month' | 'today' | 'away' | 'night' | 'range';

/** Las fechas de Resultados (Y-m-d, la final incluida). */
export interface DetailRange {
    from: string;
    to: string;
}

export interface DetailChatRow {
    id: string;
    name: string;
    channel: string | null;
    status: string;
    handoff: boolean;
    /** La IA le pregunta algo al equipo (0.87.0). */
    asks?: boolean;
    at: string | null;
    waiting_since: string | null;
}

export interface DetailSaleRow {
    /** `charge` (0.51.0): un cobro, por enlace o anotado a mano; desde la 0.85.0 también cada pago de un lead que se ganó pagando. */
    kind: 'order' | 'lead' | 'charge';
    id: string;
    number: string | null;
    amount: string;
    at: string | null;
    /** Qué la explica: ai | team | leads, o el módulo (flows, campaigns…). */
    by: string;
    contact: { id: string; name: string | null } | null;
    conversation_id: string | null;
}

interface DetailBase {
    metric: DetailMetric;
    period: DetailPeriod;
    from: string;
    to?: string;
    currency: string;
    total: number;
}

export type HomeDetail = (DetailBase & { kind: 'conversations'; rows: DetailChatRow[] }) | (DetailBase & { kind: 'sales'; rows: DetailSaleRow[]; parts?: DetailSalePart[] });

/** De qué está hecha «Ventas» (`metric=sales`): pedidos, cobros y los clientes que el equipo marcó como ganados; solo lo que hubo. */
export interface DetailSalePart {
    kind: DetailSaleRow['kind'];
    total: string;
    count: number;
}

export interface KpiValue {
    /** null cuando no hay con qué calcularlo (p. ej. tiempo de primera respuesta sin contactos respondidos). */
    value: number | null;
    previous: number | null;
    change_pct: number | null;
}

export type StoreKpi = 'revenue' | 'orders' | 'new_customers' | 'returning_customers';

/** Negocio sin tienda (§11.2): nada de pedidos ni carritos. */
export type ServicesKpi = 'leads' | 'first_response_minutes' | 'appointments_booked' | 'appointments_attended' | 'close_rate' | 'won_value';

export type KpiKey = StoreKpi | ServicesKpi;

export type KpiUnit = 'money' | 'count' | 'minutes' | 'percent';

export interface KpiDefinition {
    unit: KpiUnit;
    label: string;
    /** Cómo se calcula, para la ayuda «?». */
    help: string;
}

export interface KpiPeriod {
    from: string;
    to: string;
    timezone: string;
    granularity: 'day' | 'week' | 'month';
    compare: { mode: string; from: string; to: string } | null;
}

export interface HomeKpis {
    /** `store`: ventas y clientes; `services`: contactos, respuesta, citas y cierre; `both`: los dos grupos. */
    kind: 'store' | 'services' | 'both';
    available: boolean;
    period: KpiPeriod;
    /** Los KPI que aplican a este negocio, en el orden en que se muestran: la UI no adivina. */
    applicable: KpiKey[];
    definitions: Partial<Record<KpiKey, KpiDefinition>>;
    metrics: Partial<Record<KpiKey, KpiValue>>;
    /** Las métricas que trae la serie de 30 días (minigráficas). */
    series_keys: KpiKey[];
    series: ({ date: string } & Partial<Record<KpiKey, number>>)[];
    /** De dónde vienen los contactos del mes (negocios sin tienda). */
    lead_sources: { origin: string; label: string; count: number }[];
}

export interface HealthNotice {
    site_id: string;
    host: string;
    state: 'lagging' | 'no_data';
    causes: { key: string; severity: string; params: Record<string, string | number> }[];
}

export interface HomeSetup {
    status: OnboardingStatus;
    /** La tarjeta de progreso se ve mientras el asistente no termine. */
    visible: boolean;
    current_step: OnboardingStepKey;
    completed: number;
    total: number;
    /** Si la persona con sesión ya vio la bienvenida (la primera vez el Inicio la lleva a verla). */
    welcome_seen: boolean;
}

export interface Home {
    workspace: { name: string; currency: string; timezone: string };
    greeting: { name: string | null };
    period: { key: 'month' } & MonthRange;
    business_type: BusinessType;
    setup: HomeSetup;
    alerts: HomeAlert[];
    /** null sin la bandeja en el plan. */
    conversations: HomeConversations | null;
    away: HomeAway | null;
    night: HomeNight | null;
    /** null sin el agente con IA en el plan. */
    agent_needs: AgentNeeds | null;
    first_week: FirstWeek | null;
    money: HomeMoney;
    /** Solo con el dinero en cero o bajo. */
    potential: HomePotential | null;
    /** Máximo 5, en orden de prioridad. */
    today: TodayItem[];
    /** Las activas, de la que más generó a la que menos, con el cambio frente al mes anterior. */
    strategies: { active: (StrategySummary & { previous_revenue?: string; change_pct?: number | null })[]; suggested: StrategySummary[] };
    kpis: HomeKpis;
    health: HealthNotice[];
    can: HomeCan;
}
