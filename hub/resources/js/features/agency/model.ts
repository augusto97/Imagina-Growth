import type { AgencyClient, AgencyReportRow, ClientLevel, ClientSignal, ReportReview, SendAllCounts } from './api';

/* Lógica pura del panel de agencia (con pruebas en agency.test.ts y health.test.tsx). */

export type ClientSort = 'urgency' | 'conversations' | 'money' | 'delta' | 'usage' | 'name';
/** Cada orden va en el sentido que sirve: arriba lo urgente, lo que más vende, lo que más bajó o quien está por llegar a su tope. */
export const CLIENT_SORTS: Record<ClientSort, 'asc' | 'desc'> = { urgency: 'asc', conversations: 'desc', money: 'desc', delta: 'asc', usage: 'desc', name: 'asc' };
export type ClientFilter = 'all' | 'attention' | 'waiting' | 'whatsapp' | 'disconnected' | 'critical' | 'over_limit' | 'billing';
export const CLIENT_FILTERS: ClientFilter[] = ['all', 'attention', 'waiting', 'whatsapp', 'disconnected', 'critical', 'over_limit', 'billing'];

export function isOverLimit(c: AgencyClient): boolean {
    return c.usage.pct !== null && c.usage.pct >= 100;
}

export function billingNeedsAttention(c: AgencyClient): boolean {
    return c.billing.status === 'grace' || c.billing.status === 'suspended';
}

/*
 * Salud por conversaciones (0.31.0, A4). El nivel de cada señal es el de `ClientHealth::SIGNALS` en el hub (en el mismo
 * orden, de lo más urgente a lo menos); el hub ya manda el estado y las señales de cada cliente.
 */
export const SIGNAL_LEVEL: Record<ClientSignal, Exclude<ClientLevel, 'ok'>> = {
    whatsapp_down: 'critical',
    ai_unavailable: 'critical',
    fallen: 'critical',
    waiting_long: 'critical',
    whatsapp_problem: 'attention',
    waiting: 'attention',
    agent_off: 'attention',
    no_whatsapp: 'attention',
    setup: 'attention',
    site_disconnected: 'attention',
    site_degraded: 'attention',
};

export type ChipTone = 'destructive' | 'warning' | 'success';

export interface HealthChip {
    signal: ClientSignal | 'billing' | 'over_limit' | 'critical' | 'ok';
    tone: ChipTone;
    /** Clave del texto (con `count` si tiene plural). */
    key: string;
    params: Record<string, number>;
    /** «hace 3 horas»: la clave y la cantidad, para traducir aparte y pasar como `since`. */
    since?: { key: string; count: number };
    /** Lo que ya viene en palabras del hub (lo que se le cayó). */
    text?: string;
}

export function levelTone(level: ClientLevel): ChipTone {
    return level === 'critical' ? 'destructive' : level === 'attention' ? 'warning' : 'success';
}

/** Cuánto lleva esperando, en la unidad que se lee mejor: minutos (al menos 1), horas hasta 2 días y luego días. */
export function waitSince(minutes: number): { key: string; count: number } {
    const m = Math.max(1, Math.floor(minutes));
    if (m < 60) {
        return { key: 'agency.wait.minutes', count: m };
    }
    if (m < 48 * 60) {
        return { key: 'agency.wait.hours', count: Math.floor(m / 60) };
    }
    return { key: 'agency.wait.days', count: Math.floor(m / (24 * 60)) };
}

/** Una señal en palabras: la clave del texto, sus cifras y su tono. */
export function signalChip(c: AgencyClient, signal: ClientSignal): HealthChip {
    const tone = levelTone(SIGNAL_LEVEL[signal]);
    switch (signal) {
        case 'waiting':
        case 'waiting_long': {
            const w = c.conversations.waiting;
            return { signal, tone, key: 'agency.signals.waiting', params: { count: w.count }, since: waitSince(w.minutes ?? 0) };
        }
        case 'ai_unavailable':
            return { signal, tone, key: `agency.signals.ai_unavailable_${c.conversations.agent.ai_reason ?? 'disabled'}`, params: {} };
        case 'setup':
            return { signal, tone, key: 'agency.signals.setup', params: { done: c.conversations.setup?.completed ?? 0, total: c.conversations.setup?.total ?? 0 } };
        default:
            return { signal, tone, key: `agency.signals.${signal}`, params: {} };
    }
}

/** Lo que no es de sus conversaciones ni de su web pero también pide algo: el pago, el tope del plan y los hallazgos críticos. */
function accountChips(c: AgencyClient): HealthChip[] {
    const chips: HealthChip[] = [];
    if (billingNeedsAttention(c)) {
        chips.push({ signal: 'billing', tone: c.billing.status === 'suspended' ? 'destructive' : 'warning', key: `agency.signals.billing_${c.billing.status}`, params: {} });
    }
    if (isOverLimit(c)) {
        chips.push({ signal: 'over_limit', tone: 'warning', key: 'agency.signals.over_limit', params: {} });
    }
    if (c.critical_insights > 0) {
        chips.push({ signal: 'critical', tone: 'warning', key: 'agency.signals.critical', params: { count: c.critical_insights } });
    }
    return chips;
}

/** Las de una señal. Lo que se le cayó (0.87.0) va cosa por cosa, y la señal general que ya cuenta con más detalle no se repite. */
function signalChips(c: AgencyClient, signal: ClientSignal): HealthChip[] {
    if (signal === 'fallen') {
        return c.fallen.map(({ text }) => ({ ...signalChip(c, signal), text }));
    }
    return c.fallen.some((f) => f.covers === signal) ? [] : [signalChip(c, signal)];
}

/** Lo que el cliente tiene por revisar, de lo más urgente a lo menos; sin nada, «Todo en orden». */
export function healthChips(c: AgencyClient): HealthChip[] {
    const chips = [...c.state.signals.flatMap((s) => signalChips(c, s)), ...accountChips(c)];
    return chips.length > 0 ? chips : [{ signal: 'ok', tone: 'success', key: 'agency.signals.ok', params: {} }];
}

/** ¿El cliente necesita atención? Algo en sus conversaciones o su web, hallazgos críticos, sobre el límite o la facturación atrasada. */
export function needsAttention(c: AgencyClient): boolean {
    return c.state.level !== 'ok' || c.critical_insights > 0 || isOverLimit(c) || billingNeedsAttention(c);
}

function hasSignal(c: AgencyClient, ...signals: ClientSignal[]): boolean {
    return signals.some((s) => c.state.signals.includes(s));
}

export function matchesFilter(c: AgencyClient, filter: ClientFilter): boolean {
    switch (filter) {
        case 'attention':
            return needsAttention(c);
        case 'waiting':
            return c.conversations.waiting.count > 0;
        case 'whatsapp':
            return hasSignal(c, 'whatsapp_down', 'whatsapp_problem', 'no_whatsapp') || c.fallen.some((f) => f.covers === 'whatsapp_problem');
        case 'disconnected':
            return c.health.status === 'disconnected';
        case 'critical':
            return c.critical_insights > 0;
        case 'over_limit':
            return isOverLimit(c);
        case 'billing':
            return billingNeedsAttention(c);
        default:
            return true;
    }
}

/** Cuántos clientes hay en cada filtro (para el número de cada opción). */
export function filterCounts(clients: AgencyClient[]): Record<ClientFilter, number> {
    return Object.fromEntries(CLIENT_FILTERS.map((f) => [f, clients.filter((c) => matchesFilter(c, f)).length])) as Record<ClientFilter, number>;
}

export function filterClients(clients: AgencyClient[], filter: ClientFilter, search: string): AgencyClient[] {
    const q = search.trim().toLocaleLowerCase('es');
    return clients.filter((c) => {
        if (q !== '' && !c.name.toLocaleLowerCase('es').includes(q) && !(c.account?.name ?? '').toLocaleLowerCase('es').includes(q)) {
            return false;
        }
        return matchesFilter(c, filter);
    });
}

/** Por urgencia (como el hub): el motivo más urgente, luego quien lleva más esperando y quien tiene más chats esperando. */
export function compareUrgency(a: AgencyClient, b: AgencyClient): number {
    const key = (c: AgencyClient) => [c.state.urgency, -(c.conversations.waiting.minutes ?? -1), -c.conversations.waiting.count];
    const ka = key(a);
    const kb = key(b);
    for (let i = 0; i < ka.length; i++) {
        const d = (ka[i] ?? 0) - (kb[i] ?? 0);
        if (d !== 0) {
            return d;
        }
    }
    return 0;
}

/** Las monedas de los clientes, la más usada primero: al ordenar por dinero van juntas (sin tasa de cambio no se pueden mezclar). */
function currencyOrder(clients: AgencyClient[]): string[] {
    const count = new Map<string, number>();
    for (const { money } of clients) {
        if (money) {
            count.set(money.currency, (count.get(money.currency) ?? 0) + 1);
        }
    }
    return [...count].sort(([a, n], [b, m]) => m - n || a.localeCompare(b)).map(([currency]) => currency);
}

export function sortClients(clients: AgencyClient[], sort: ClientSort, dir: 'asc' | 'desc' = CLIENT_SORTS[sort]): AgencyClient[] {
    const sign = dir === 'asc' ? 1 : -1;
    const byName = (a: AgencyClient, b: AgencyClient) => a.name.localeCompare(b.name, 'es');
    if (sort === 'urgency') {
        return [...clients].sort((a, b) => compareUrgency(a, b) * sign || byName(a, b));
    }
    if (sort === 'name') {
        return [...clients].sort((a, b) => byName(a, b) * sign);
    }
    const currencies = sort === 'money' || sort === 'conversations' ? currencyOrder(clients) : [];
    const value = (c: AgencyClient): number => {
        switch (sort) {
            case 'delta':
                return c.money?.delta_pct ?? Number.NEGATIVE_INFINITY;
            case 'usage':
                return c.usage.pct ?? -1;
            case 'conversations':
                return Number(c.conversations.sales?.total ?? 0);
            default:
                return Number(c.money?.total ?? 0);
        }
    };
    const compare = (a: AgencyClient, b: AgencyClient): number => {
        // Los que aún se calculan no compiten: van al final, en cualquier sentido.
        if (a.money === null || b.money === null) {
            return Number(a.money === null) - Number(b.money === null);
        }
        const byCurrency = currencies.indexOf(a.money.currency) - currencies.indexOf(b.money.currency);
        const [va, vb] = [value(a), value(b)];
        return byCurrency !== 0 ? byCurrency : va === vb ? 0 : va < vb ? -sign : sign;
    };
    return [...clients].sort((a, b) => compare(a, b) || byName(a, b));
}

/** Lo generado en el mes: primero en la moneda del panel y aparte las demás que tienen algo (entre monedas no se suma). */
export function moneyLines(byCurrency: Record<string, number>, own: string): { currency: string; total: number }[] {
    const lines = Object.entries(byCurrency)
        .filter(([, total]) => total > 0)
        .map(([currency, total]) => ({ currency, total }))
        .sort((a, b) => Number(b.currency === own) - Number(a.currency === own) || a.currency.localeCompare(b.currency));
    return lines.length > 0 ? lines : [{ currency: own, total: 0 }];
}

/** «▲ 12,5 %» / «▼ 3 %» / «—». */
export function formatDelta(pct: number | null | undefined, locale = 'es-CO'): string {
    if (pct === null || pct === undefined || !Number.isFinite(pct)) {
        return '—';
    }
    const n = new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(Math.abs(pct));
    return `${pct >= 0 ? '▲' : '▼'} ${n} %`;
}

/** El mes anterior al de `now`, como AAAA-MM. */
export function previousMonth(now: Date = new Date()): string {
    const d = new Date(now.getFullYear(), now.getMonth() - 1, 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

/** El mes de `now`, como AAAA-MM: el último del que se puede ver un reporte (0.76.0). */
export function currentMonth(now: Date = new Date()): string {
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
}

/** Normaliza lo que se escribe como dominio: sin esquema, ruta ni mayúsculas. */
export function normalizeHost(input: string): string {
    return (input.trim().toLowerCase().replace(/^https?:\/\//, '').split('/')[0] ?? '').replace(/\.$/, '');
}

/* «Revisar antes de enviar» del reporte mensual (0.29.0). */

/** El largo máximo de la nota de la agencia (`MonthlyReportReview::NOTE_MAX`). */
export const REPORT_NOTE_MAX = 1500;

export type ReviewBadge = { tone: 'success' | 'info' | 'warning' | 'destructive' | 'outline'; key: string };

/** La insignia del estado del reporte de un cliente: enviado, en cola, no salió, borrador, listo o sin generar. */
export function reviewBadge(review: ReportReview | undefined): ReviewBadge {
    switch (review?.status) {
        case 'sent':
            return { tone: 'success', key: 'agency.monthly.status.sent' };
        case 'queued':
            return { tone: 'info', key: 'agency.monthly.status.queued' };
        case 'failed':
            return { tone: 'destructive', key: review.error === 'no_recipients' ? 'agency.monthly.status.failed_no_recipients' : 'agency.monthly.status.failed' };
        case 'draft':
            return { tone: 'warning', key: 'agency.monthly.status.draft' };
        case 'ready':
            return { tone: 'outline', key: 'agency.monthly.status.ready' };
        default:
            return { tone: 'outline', key: 'agency.monthly.status.pending' };
    }
}

/** Lo que falta para enviar: clientes que no han recibido el reporte de un mes ya terminado y tienen a quién mandárselo. */
export function pendingSends(rows: AgencyReportRow[]): number {
    return rows.filter((r) => r.review.status !== 'sent' && r.review.status !== 'queued' && r.owners > 0 && !r.in_progress).length;
}

/** Caracteres que quedan para la nota (nunca negativo). */
export function noteLeft(note: string): number {
    return Math.max(0, REPORT_NOTE_MAX - note.length);
}

/** ¿Cambió la nota? (los espacios de los lados no cuentan; vacía = sin nota). */
export function noteChanged(saved: string | null, draft: string): boolean {
    return (saved ?? '').trim() !== draft.trim();
}

/** Las partes del aviso de «Enviar a todos», solo las que tienen algo. */
export function sendAllParts(counts: SendAllCounts): { key: string; count: number }[] {
    return (
        [
            { key: 'agency.monthly.sendAll.queued', count: counts.queued },
            { key: 'agency.monthly.sendAll.already_sent', count: counts.already_sent },
            { key: 'agency.monthly.sendAll.already_queued', count: counts.already_queued },
            { key: 'agency.monthly.sendAll.draft', count: counts.draft },
        ] as const
    ).filter((p) => p.count > 0);
}
