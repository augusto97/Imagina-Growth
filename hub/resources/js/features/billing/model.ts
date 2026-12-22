import type { BillingStatus, Meter, MeterState, PlanInfo, PlatformReturn, ReturnSource } from './api';

/* Reglas de presentación de «Plan y facturación», sin React (se prueban con Vitest). */

/** Avisos al 80 % y al 100 % (M21). El servidor manda el estado; esto lo recalcula si falta el límite. */
export function meterState(pct: number | null): MeterState {
    if (pct === null) return 'ok';
    if (pct >= 100) return 'critical';
    if (pct >= 80) return 'warning';
    return 'ok';
}

/** Ancho de la barra: nunca pasa del 100 % aunque el uso lo supere. */
export function meterWidth(meter: Pick<Meter, 'value' | 'limit'>): number {
    if (meter.limit === null || meter.limit <= 0) return 0;
    return Math.max(0, Math.min(1, meter.value / meter.limit));
}

/** Medidores que van arriba (con límite del plan) y el resto como conteos. */
export function splitMeters(meters: Meter[]): {
    limited: Meter[];
    counts: Meter[];
} {
    return {
        limited: meters.filter((m) => m.limit !== null),
        counts: meters.filter((m) => m.limit === null),
    };
}

/**
 * Conteos internos que no se le muestran al cliente (0.34.0, A13): los eventos registrados y los tokens o el costo de
 * la IA sin un límite del plan. Con un límite, el presupuesto de IA sí se ve como medidor.
 */
export const INTERNAL_METRICS = ['events', 'ai_tokens', 'ai_cost_usd'] as const;

/** Los conteos del mes que sí dicen algo al dueño: sin los internos y sin ceros sueltos. */
export function visibleCounts(counts: Meter[]): Meter[] {
    const internal: readonly string[] = INTERNAL_METRICS;
    return counts.filter((m) => !internal.includes(m.metric) && m.value > 0);
}

/** El uso todavía no se calculó este mes: se dice en palabras con «Actualizar» en lugar de mostrar ceros. */
export function usagePending(usage: { computed_at: string | null }): boolean {
    return usage.computed_at === null;
}

export type Banner = {
    tone: 'warning' | 'critical';
    kind: 'grace' | 'suspended' | 'trial';
    until: string | null;
} | null;

/** Franja de aviso: gracia (todo sigue hasta una fecha) o suspendida (marketing e importaciones en pausa). */
export function billingBanner(status: BillingStatus, graceEndsAt: string | null, trialEndsAt: string | null, now: Date = new Date()): Banner {
    if (status === 'suspended') return { tone: 'critical', kind: 'suspended', until: null };
    if (status === 'grace') return { tone: 'warning', kind: 'grace', until: graceEndsAt };
    if (status === 'trial' && trialEndsAt !== null) {
        const days = (new Date(trialEndsAt).getTime() - now.getTime()) / 86_400_000;
        return days <= 3 ? { tone: 'warning', kind: 'trial', until: trialEndsAt } : null;
    }
    return null;
}

/** Precio del plan en la moneda del espacio (COP si existe, si no USD). */
export function planPrice(plan: PlanInfo, currency: string): { amount: string; currency: string } {
    if (currency === 'COP' && plan.price_cop !== null) return { amount: plan.price_cop, currency: 'COP' };
    return { amount: plan.price_usd, currency: 'USD' };
}

/** Pagando el año (0.72.0): lo que sale cada mes y el total de los doce, con el descuento (`PlanPricing::annual`). */
export function annualPrice(amount: string | number, discountPct: number): { month: number; year: number } {
    const year = (Number(amount) * 12 * (100 - discountPct)) / 100;
    return { month: year / 12, year };
}

/** Lo que paga una agencia por cada cliente después de los incluidos, en la misma moneda del precio del plan. */
export function extraClientPrice(plan: PlanInfo, currency: string): { amount: string; currency: string } | null {
    if (plan.clients_included == null) return null;
    if (currency === 'COP' && plan.price_cop !== null) return plan.extra_client_cop == null ? null : { amount: plan.extra_client_cop, currency: 'COP' };
    return plan.extra_client_usd == null ? null : { amount: plan.extra_client_usd, currency: 'USD' };
}

/** Planes de entrada para cualquier negocio (estrategia.md §6): se comparan aunque se midan distinto. */
export const PLANS_FOR_EVERYONE = ['inicio', 'conversaciones'] as const;

/**
 * Planes comparables: los de la misma métrica (tiendas por pedidos, servicios por contactos), los que sirven para
 * cualquier negocio (`either`) y los de entrada («Inicio» y «Conversaciones»), del más barato al más caro. Los de agencia
 * van al final: su precio es por todos los clientes y no se compara con los demás.
 */
export function comparablePlans(plans: PlanInfo[], current: PlanInfo | null): PlanInfo[] {
    const metric = current === null || current.either === true ? undefined : current.metric;
    const forEveryone: readonly string[] = PLANS_FOR_EVERYONE;
    const list = metric ? plans.filter((p) => p.metric === metric || p.either === true || forEveryone.includes(p.id)) : plans;
    const agency = (p: PlanInfo) => Number(p.clients_included != null);
    return [...list].sort((a, b) => agency(a) - agency(b) || Number(a.price_usd) - Number(b.price_usd));
}

/** Filas de límites en «Comparar planes». */
export const LIMIT_ROWS = ['emails', 'ai_budget_usd', 'users', 'api_requests_per_minute'] as const;
export type LimitRow = (typeof LIMIT_ROWS)[number];

/**
 * Qué dice una celda de «Comparar planes» (E20): sin la clave del límite o con el volumen en 0 no hay tope («Sin límite»,
 * nunca «0»); los correos en 0 son «No incluido» (sin envío por la plataforma). Sin clave, la IA y la API usan el valor
 * de la plataforma, que el cliente no ve: «—».
 */
export type LimitCell = { kind: 'unlimited' } | { kind: 'notIncluded' } | { kind: 'platform' } | { kind: 'money'; value: number } | { kind: 'number'; value: number };

export function limitCell(row: LimitRow | 'included', value: number | null | undefined): LimitCell {
    if (row === 'included') {
        return value === undefined || value === null || value <= 0 ? { kind: 'unlimited' } : { kind: 'number', value };
    }
    if (value === undefined || value === null) {
        return row === 'users' || row === 'emails' ? { kind: 'unlimited' } : { kind: 'platform' };
    }
    if (row === 'emails' && value === 0) return { kind: 'notIncluded' };
    return row === 'ai_budget_usd' ? { kind: 'money', value } : { kind: 'number', value };
}

/* «Lo que te devolvió la plataforma» (0.29.0, A2). */

/**
 * Qué dice la frase principal: `ratio` (generó X; pagas Y: N veces), `generated` (sin precio que comparar: solo lo que
 * generó) o `empty` (todavía no generó ventas). `reason` explica la falta de veces (plan sin costo o sin tasa de cambio).
 */
export type ReturnHeadline = { kind: 'ratio' | 'generated' | 'empty'; reason: 'free' | 'no_rate' | null };

export function returnHeadline(r: PlatformReturn): ReturnHeadline {
    const reason = r.reason === 'free' || r.reason === 'no_rate' ? r.reason : null;
    if (r.current.generated <= 0) return { kind: 'empty', reason };
    if (r.current.ratio !== null && r.price !== null) return { kind: 'ratio', reason: null };
    return { kind: 'generated', reason };
}

/** «2,8» / «3»: las veces con un decimal solo si hace falta (como `MonthlyReportSummary::times`). */
export function formatTimes(ratio: number, locale = 'es-CO'): string {
    return new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(ratio);
}

/** Las fuentes con ventas, de la que más aportó a la que menos, con su parte del total (0–100). */
export function returnSources(r: PlatformReturn): (ReturnSource & { share: number })[] {
    const total = r.current.generated;
    return [...r.current.sources]
        .filter((s) => s.revenue > 0)
        .sort((a, b) => b.revenue - a.revenue)
        .map((s) => ({ ...s, share: total > 0 ? Math.round((s.revenue / total) * 1000) / 10 : 0 }));
}

/**
 * Las columnas de «Comparar planes» según cuántos hay (0.59.0): todos en una fila cuando caben, sin dejar el plan
 * actual solo en una fila de abajo (cinco planes en cuatro columnas lo dejaban así). Mide el ancho de la sección
 * (`@container`), no el de la ventana: con la barra lateral abierta o cerrada se reparte igual.
 */
export function planGridClass(count: number): string {
    if (count >= 6) return 'igr:@xl:grid-cols-2 igr:@3xl:grid-cols-3';
    if (count === 5) return 'igr:@xl:grid-cols-2 igr:@3xl:grid-cols-3 igr:@5xl:grid-cols-5';
    if (count === 4) return 'igr:@xl:grid-cols-2 igr:@4xl:grid-cols-4';
    return count === 3 ? 'igr:@2xl:grid-cols-3' : 'igr:@xl:grid-cols-2';
}

/**
 * Lo que suma cada plan frente al anterior de la lista (0.61.0, como las tarjetas de precios de Stripe): «Todo lo de
 * Inicio, más:» y sus funciones nuevas. El primero no tiene anterior y muestra las suyas.
 */
export function planHighlights(plans: PlanInfo[]): { id: string; previous: string | null; added: string[] }[] {
    return plans.map((p, i) => {
        const prev = i > 0 ? plans[i - 1] : undefined;
        return { id: p.id, previous: prev?.name ?? null, added: prev === undefined ? [...p.modules] : p.modules.filter((m) => !prev.modules.includes(m)) };
    });
}
