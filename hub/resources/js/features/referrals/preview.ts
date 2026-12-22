/**
 * Lógica pura de las pantallas de referidos y afiliados (0.61.0): los rangos con su periodo anterior, la variación, el
 * regalo y el mensaje como los ve el amigo, el embudo del periodo y los totales de comisiones.
 */
import { isoDay } from './labels';
import type { Affiliate, DiscountKind, Report, ReferrerRewardType } from './types';

export interface RangeWithPrevious {
    from: string;
    to: string;
    prevFrom: string;
    prevTo: string;
}

const DAY = 86_400_000;

/** Los últimos `days` días hasta hoy (incluido) y los `days` días justo antes, en la hora local. */
export function rangeWithPrevious(days: number, now: Date = new Date()): RangeWithPrevious {
    const end = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const start = new Date(end.getTime() - (days - 1) * DAY);
    const prevEnd = new Date(start.getTime() - DAY);
    const prevStart = new Date(prevEnd.getTime() - (days - 1) * DAY);
    return { from: isoDay(start), to: isoDay(end), prevFrom: isoDay(prevStart), prevTo: isoDay(prevEnd) };
}

/** Variación como fracción (0,12 = +12 %). Sin base anterior no hay comparación: null. */
export function change(current: number, previous: number | null | undefined): number | null {
    if (previous === null || previous === undefined || !Number.isFinite(previous) || previous <= 0 || !Number.isFinite(current)) return null;
    return (current - previous) / previous;
}

/** El descuento como se lee en el mensaje: «10%», «$20.000» o «Envío gratis» (igual que el hub). */
export function discountText(kind: DiscountKind, amount: string | number | null, money: (value: number) => string, freeShipping: string): string {
    if (kind === 'free_shipping') return freeShipping;
    const n = Number(amount ?? 0);
    const value = Number.isFinite(n) ? n : 0;
    return kind === 'percent' ? `${String(value)}%` : money(value);
}

export interface ReferrerRewardDraft {
    type: ReferrerRewardType;
    points: string | number | null;
    amount: string | number | null;
    couponKind: DiscountKind | null;
}

/** Lo que gana quien refiere, en el orden de las palabras del hub: «500 puntos», «$20.000 de saldo a favor», «Un cupón de 10%». */
export function referrerRewardParts(r: ReferrerRewardDraft): { kind: 'points'; points: number } | { kind: 'wallet'; amount: number } | { kind: 'coupon'; couponKind: DiscountKind; amount: number } {
    const amount = Number(r.amount ?? 0);
    if (r.type === 'wallet') return { kind: 'wallet', amount: Number.isFinite(amount) ? amount : 0 };
    if (r.type === 'coupon') return { kind: 'coupon', couponKind: r.couponKind ?? 'percent', amount: Number.isFinite(amount) ? amount : 0 };
    const points = Math.max(0, Math.floor(Number(r.points ?? 0)));
    return { kind: 'points', points: Number.isFinite(points) ? points : 0 };
}

/** El texto para compartir con las variables reemplazadas (las mismas que el hub). */
export function shareMessage(template: string, vars: { gift: string; store: string; link: string; code: string }): string {
    return template.replaceAll('{regalo}', vars.gift).replaceAll('{negocio}', vars.store).replaceAll('{tienda}', vars.store).replaceAll('{enlace}', vars.link).replaceAll('{codigo}', vars.code);
}

/** ¿El texto lleva el enlace o el código? Sin ninguno, el amigo no tendría cómo usar el regalo (el hub lo rechaza). */
export function shareHasLink(template: string): boolean {
    return template.trim() === '' || template.includes('{enlace}') || template.includes('{codigo}');
}

export interface FunnelStep {
    key: 'signups' | 'orders' | 'rewarded';
    value: number;
    /** Fracción respecto al primer paso (0..1), o null si el primero es 0. */
    share: number | null;
}

/** Del periodo: amigos que llegaron, los que compraron y los que ya dieron su recompensa. */
export function referralFunnel(kpis: Pick<Report['kpis'], 'signups' | 'referral_orders' | 'rewarded'>): FunnelStep[] {
    const top = Math.max(kpis.signups, kpis.referral_orders, kpis.rewarded);
    const steps: [FunnelStep['key'], number][] = [
        ['signups', kpis.signups],
        ['orders', kpis.referral_orders],
        ['rewarded', kpis.rewarded],
    ];
    return steps.map(([key, value]) => ({ key, value, share: top > 0 ? value / top : null }));
}

export interface CommissionTotals {
    active: number;
    orders: number;
    revenue: number;
    pending: number;
    approved: number;
    paid: number;
}

/** Totales de todos los afiliados: lo vendido, lo que falta aprobar, lo que hay que pagar y lo ya pagado. */
export function commissionTotals(list: Affiliate[]): CommissionTotals {
    const out: CommissionTotals = { active: 0, orders: 0, revenue: 0, pending: 0, approved: 0, paid: 0 };
    for (const a of list) {
        if (a.status === 'active') out.active += 1;
        const s = a.stats;
        if (!s) continue;
        const commission = Number(s.commission) || 0;
        const pending = Number(s.pending) || 0;
        const approved = Number(s.approved) || 0;
        out.orders += s.orders;
        out.revenue += Number(s.revenue) || 0;
        out.pending += pending;
        out.approved += approved;
        out.paid += Math.max(0, commission - pending - approved);
    }
    return out;
}

/** Para las barras de una lista: cada valor frente al mayor (0..1). */
export function shares(values: number[]): number[] {
    const max = Math.max(0, ...values);
    return values.map((v) => (max > 0 ? Math.max(0, v) / max : 0));
}
