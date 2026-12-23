import {
    Bell,
    Bot,
    Cake,
    Calculator,
    CalendarCheck,
    CalendarClock,
    CalendarRange,
    CalendarX,
    CreditCard,
    Eye,
    FileText,
    Gauge,
    Gift,
    GraduationCap,
    HeartHandshake,
    House,
    Inbox,
    ListChecks,
    Mail,
    MapPin,
    Megaphone,
    MessageCircle,
    MessageCircleQuestion,
    MessagesSquare,
    Moon,
    MousePointerClick,
    PackageCheck,
    PackagePlus,
    PartyPopper,
    RadioTower,
    RefreshCw,
    Repeat,
    RotateCcw,
    ShoppingCart,
    Sparkles,
    Share2,
    Star,
    ThumbsUp,
    Ticket,
    Truck,
    Undo2,
    Users,
    Wallet,
    Zap,
    type LucideIcon,
} from 'lucide-react';
import type { TFunction } from 'i18next';
import type { IconTone } from '@/components/ui/icon-tile';
import type { RequirementKey, StrategyCatalog, StrategyGoal, StrategyKey, StrategyRequirement, StrategyStatus, StrategySummary } from './types';

/* Cómo se ven las estrategias (docs/diseno/rediseno-v2.md §6): ícono y color por objetivo, el tono de cada estado, la
 * acción principal de una tarjeta y los filtros del catálogo. Lógica pura, con pruebas en presentation.test.ts. */

export const GOAL_STYLE: Record<StrategyGoal, { icon: LucideIcon; tone: IconTone }> = {
    recover_sales: { icon: ShoppingCart, tone: 'orange' },
    sell_again: { icon: Repeat, tone: 'indigo' },
    loyalty: { icon: Gift, tone: 'rose' },
    capture: { icon: MousePointerClick, tone: 'teal' },
    reputation: { icon: Star, tone: 'amber' },
    attention: { icon: MessagesSquare, tone: 'violet' },
    ads: { icon: Megaphone, tone: 'sky' },
    services: { icon: CalendarCheck, tone: 'emerald' },
};

/** El ícono de cada estrategia (el color es el de su objetivo). */
const ICONS: Partial<Record<StrategyKey, LucideIcon>> = {
    abandoned_cart: ShoppingCart,
    abandoned_checkout: CreditCard,
    payment_pending: Wallet,
    cod_confirm: Truck,
    browse_abandonment: Eye,
    second_purchase: Repeat,
    replenishment: RefreshCw,
    winback: HeartHandshake,
    ai_reactivate: Sparkles,
    back_in_stock: Bell,
    loyalty_points: Gift,
    birthday: Cake,
    referrals: Share2,
    welcome_popup: MousePointerClick,
    whatsapp_button: MessageCircle,
    product_quiz: ListChecks,
    review_request: Star,
    nps: Gauge,
    google_reviews: MapPin,
    ai_sales_agent: Bot,
    inbox_assignment: Inbox,
    after_hours: Moon,
    ads_conversions: RadioTower,
    ads_audiences: Users,
    service_lead: Zap,
    chat_qualification: MessageCircleQuestion,
    appointment_reminders: CalendarClock,
    renewal: RotateCcw,
    quote_calculator: Calculator,
    lead_nurture: Mail,
    quote_followup: FileText,
    appointment_confirmation: CalendarCheck,
    no_show_recovery: CalendarX,
    post_service: ThumbsUp,
    periodic_service: CalendarRange,
    event_registration: Ticket,
    enrollment_followup: GraduationCap,
    property_interest: House,
    lost_lead_revival: Undo2,
    new_client_welcome: PartyPopper,
    services_reactivation: HeartHandshake,
    cross_sell: PackagePlus,
    delivery_check: PackageCheck,
    first_purchase_anniversary: Cake,
    web_chat: MessagesSquare,
};

export function strategyStyle(strategy: Pick<StrategySummary, 'key' | 'goal'>): { icon: LucideIcon; tone: IconTone } {
    const goal = GOAL_STYLE[strategy.goal];
    return { icon: ICONS[strategy.key] ?? goal.icon, tone: goal.tone };
}

export type BadgeTone = 'success' | 'warning' | 'secondary' | 'outline' | 'brand' | 'info';

/** La insignia de cada estado (siempre con texto: el color nunca va solo). */
export function statusBadge(status: StrategyStatus): BadgeTone {
    switch (status) {
        case 'active':
            return 'success';
        case 'attention':
            return 'warning';
        case 'waiting':
            return 'info';
        case 'paused':
            return 'secondary';
        case 'available':
            return 'brand';
        case 'not_in_plan':
            return 'info';
        default:
            return 'outline';
    }
}

/** Lo que hace el botón de una tarjeta: prender, ver qué falta, revisar, reanudar, ver el plan o nada (próximamente). */
export type CardAction = 'activate' | 'resume' | 'fix' | 'review' | 'view' | 'plan' | 'soon';

export function cardAction(strategy: Pick<StrategySummary, 'status'>): CardAction {
    switch (strategy.status) {
        case 'available':
            return 'activate';
        case 'paused':
            return 'resume';
        case 'needs_setup':
            return 'fix';
        case 'attention':
            return 'review';
        case 'active':
        case 'waiting':
            return 'view';
        case 'not_in_plan':
            return 'plan';
        default:
            return 'soon';
    }
}

/** Los estados se filtran en cuatro grupos que la persona entiende. */
export type StatusFilter = 'all' | 'on' | 'ready' | 'setup' | 'soon';

export function statusGroup(status: StrategyStatus): Exclude<StatusFilter, 'all'> {
    switch (status) {
        case 'active':
        case 'attention':
        case 'waiting':
            return 'on';
        case 'available':
        case 'paused':
            return 'ready';
        case 'needs_setup':
        case 'not_in_plan':
            return 'setup';
        default:
            return 'soon';
    }
}

/** Los estados de una prendida, en el orden en que se dicen: primero las que trabajan y después lo que pide algo. */
const ON_STATUSES = ['active', 'attention', 'waiting'] as const;

/** Cuántas prendidas hay de cada estado (0.84.0, auditoría 84 M3): solo `active` está trabajando de verdad. */
export function workCounts(strategies: readonly Pick<StrategySummary, 'status'>[]): Record<(typeof ON_STATUSES)[number], number> {
    const out = { active: 0, attention: 0, waiting: 0 };
    for (const { status } of strategies) {
        if (status === 'active' || status === 'attention' || status === 'waiting') out[status]++;
    }
    return out;
}

/** «3 prendidas y trabajando» o «3 prendidas: 2 trabajando y 1 por revisar»; vacío sin ninguna prendida. */
export function workLine(strategies: readonly Pick<StrategySummary, 'status'>[], t: TFunction, locale: string): string {
    const counts = workCounts(strategies);
    const groups = ON_STATUSES.filter((status) => counts[status] > 0);
    const total = groups.reduce((sum, status) => sum + counts[status], 0);
    if (total === 0) return '';
    if (counts.active === total) return t('strategies.work.all', { count: total });
    const list = groups.map((status) => t(`strategies.work.${status}`, { count: counts[status] }));
    return list.length === 1 ? (list[0] ?? '') : t('strategies.work.mixed', { count: total, list: new Intl.ListFormat(locale, { type: 'conjunction' }).format(list) });
}

export interface CatalogFilter {
    goal: StrategyGoal | 'all';
    status: StatusFilter;
    /** También las que no aplican al tipo de negocio (las de tienda para una clínica, por ejemplo). */
    showAll: boolean;
}

/**
 * El catálogo por objetivo con los filtros aplicados: en cada objetivo, primero las prendidas, después las listas, las
 * que piden algo y al final las de «Próximamente»; sin `showAll`, solo las que le sirven al negocio.
 */
export function filterCatalog(
    catalog: Pick<StrategyCatalog, 'goals' | 'data'>,
    filter: CatalogFilter,
): { goal: StrategyCatalog['goals'][number]; items: StrategySummary[] }[] {
    const order: Record<Exclude<StatusFilter, 'all'>, number> = { on: 0, ready: 1, setup: 2, soon: 3 };
    return catalog.goals
        .filter((g) => filter.goal === 'all' || g.key === filter.goal)
        .map((goal) => ({
            goal,
            items: catalog.data
                .filter((s) => s.goal === goal.key && (filter.showAll || s.relevant) && (filter.status === 'all' || statusGroup(s.status) === filter.status))
                .sort((a, b) => order[statusGroup(a.status)] - order[statusGroup(b.status)] || (a.recommended_rank ?? 99) - (b.recommended_rank ?? 99)),
        }))
        .filter((g) => g.items.length > 0);
}

/** Los objetivos que tienen algo para este negocio (las pestañas del filtro). */
export function relevantGoals(catalog: Pick<StrategyCatalog, 'goals' | 'data'>, showAll: boolean): StrategyCatalog['goals'] {
    return catalog.goals.filter((g) => catalog.data.some((s) => s.goal === g.key && (showAll || s.relevant)));
}

/** Cuántas no aplican al tipo de negocio (para «Ver también las N que no aplican»). */
export function hiddenCount(catalog: Pick<StrategyCatalog, 'data'>): number {
    return catalog.data.filter((s) => !s.relevant).length;
}

/** ¿Ya logró algo este mes (ventas, resultados o mensajes)? Si no, no se le pone una cifra ni una barra (0.84.0). */
export function hasAchieved(strategy: Pick<StrategySummary, 'result'>): boolean {
    const r = strategy.result;
    return r !== null && (Number(r.revenue) > 0 || (r.conversions?.count ?? 0) > 0 || (r.messages ?? 0) > 0);
}

/** El dinero que generaron este mes las estrategias (también una que se pausó después de vender este mes). */
export function monthRevenue(strategies: readonly Pick<StrategySummary, 'result'>[]): number {
    return strategies.reduce((sum, s) => sum + Number(s.result?.revenue ?? 0), 0);
}

/**
 * «Tus estrategias» arriba del catálogo (0.34.0, revisión de módulos A7): las prendidas y las que generaron algo este
 * mes, de la que más dinero trajo a la que menos (el dinero sale de MoneyGenerated, como en el Inicio).
 */
export function yourStrategies<T extends Pick<StrategySummary, 'status' | 'result'>>(strategies: readonly T[]): T[] {
    return strategies
        .filter((s) => s.result !== null && (statusGroup(s.status) === 'on' || Number(s.result.revenue) > 0))
        .sort((a, b) => Number(b.result?.revenue ?? 0) - Number(a.result?.revenue ?? 0));
}

/** El cambio del dinero frente al mismo tramo del mes anterior, como fracción (null si antes fue 0: no hay con qué comparar). */
export function revenueChange(now: number, previous: string | number | null | undefined): number | null {
    const before = Number(previous ?? 0);
    return before > 0 ? (now - before) / before : null;
}

/**
 * Lo que frena a varias estrategias a la vez (0.61.0): el primer requisito obligatorio que les falta a las que le sirven
 * al negocio, si se repite en al menos `min` de ellas y tiene adónde ir a resolverlo. Se dice una vez arriba del
 * catálogo, con su botón, y las tarjetas dejan de repetirlo.
 */
export function sharedBlocker(
    strategies: readonly Pick<StrategySummary, 'relevant' | 'status' | 'requirements'>[],
    min = 2,
): { requirement: StrategyRequirement; count: number } | null {
    const seen = new Map<RequirementKey, { requirement: StrategyRequirement; count: number }>();
    for (const s of strategies) {
        if (!s.relevant || s.status !== 'needs_setup') continue;
        const fix = s.requirements.find((r) => r.required && !r.met);
        if (!fix || fix.to === null || fix.action === null) continue;
        const entry = seen.get(fix.key);
        if (entry) entry.count++;
        else seen.set(fix.key, { requirement: fix, count: 1 });
    }
    let best: { requirement: StrategyRequirement; count: number } | null = null;
    for (const entry of seen.values()) {
        if (best === null || entry.count > best.count) best = entry;
    }
    return best !== null && best.count >= min ? best : null;
}

/** Cuántas estrategias hay en cada objetivo con los filtros de estado y «ver todas» (los números del menú de objetivos). */
export function goalCounts(catalog: Pick<StrategyCatalog, 'goals' | 'data'>, filter: Omit<CatalogFilter, 'goal'>): Record<StrategyGoal | 'all', number> {
    // Parcial mientras se arma: un objetivo que no viene en `goals` empieza en 0 igual.
    const out: Partial<Record<StrategyGoal | 'all', number>> = { all: 0 };
    for (const g of catalog.goals) out[g.key] = 0;
    for (const s of catalog.data) {
        if (!filter.showAll && !s.relevant) continue;
        if (filter.status !== 'all' && statusGroup(s.status) !== filter.status) continue;
        out[s.goal] = (out[s.goal] ?? 0) + 1;
        out.all = (out.all ?? 0) + 1;
    }
    return out as Record<StrategyGoal | 'all', number>;
}

/** La parte de cada estrategia en el dinero del mes (0 a 1 frente a la que más trajo), para la barra de «Tus estrategias». */
export function revenueShare(revenue: number, strategies: readonly Pick<StrategySummary, 'result'>[]): number {
    const top = Math.max(0, ...strategies.map((s) => Number(s.result?.revenue ?? 0)));
    return top > 0 ? Math.max(0, Math.min(1, revenue / top)) : 0;
}
