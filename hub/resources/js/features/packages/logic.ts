import type { TFunction } from 'i18next';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import type { PackageMovement, PackagePurchase, PurchaseFilters, PurchaseState } from './types';
import { PURCHASE_STATES } from './types';

/*
 * Un paquete en palabras para el equipo (0.83.0). Las cifras ya vienen hechas; aquí solo se eligen la frase y el color. Los textos del
 * servidor (`left_text`, `position`) le hablan al cliente («Te quedan 6»), así que el equipo tiene los suyos («Le quedan 6»).
 */

type Place = { locale: string; timezone: string };
type Tone = 'success' | 'warning' | 'secondary' | 'outline';

/** Con cuántos días o menos se marca «Por vencer», como el filtro de Vendidos (`PurchaseList::SOON_DAYS`). */
export const SOON_DAYS = 15;

export type PurchaseBadge = 'active' | 'expiring' | 'used' | 'expired' | 'refunded' | 'pending';

export function purchaseBadge(p: Pick<PackagePurchase, 'status' | 'expires_in_days'>): { key: PurchaseBadge; tone: Tone } {
    if (p.status === 'active') return p.expires_in_days !== null && p.expires_in_days <= SOON_DAYS ? { key: 'expiring', tone: 'warning' } : { key: 'active', tone: 'success' };
    if (p.status === 'pending') return { key: 'pending', tone: 'warning' };
    return { key: p.status, tone: p.status === 'used' ? 'secondary' : 'outline' };
}

/** «Le quedan 6 de 10», «Usó las 10 sesiones» o, si venció o se devolvió, cuántas alcanzó a usar. */
export function leftText(p: Pick<PackagePurchase, 'status' | 'total' | 'used' | 'available'>, t: TFunction): string {
    if (p.status === 'active') return t('packages.left', { count: p.available, total: p.total });
    if (p.status === 'used') return t('packages.leftUsed', { total: p.total });
    if (p.status === 'pending') return t('packages.sessions', { count: p.total });
    return t('packages.leftExpired', { used: p.used, total: p.total });
}

/** «Vence el 21 mar 2027», «Venció el…» o «No vence»; null si no se ha pagado o ya se cerró. */
export function expiryText(p: Pick<PackagePurchase, 'status' | 'expires_at'>, ws: Place, t: TFunction): string | null {
    if (p.status === 'pending' || p.status === 'refunded') return null;
    if (p.expires_at === null) return t('packages.noExpiry');
    return t(p.status === 'expired' ? 'packages.expired' : 'packages.expires', { date: formatDate(p.expires_at, ws.locale, ws.timezone) });
}

/** ¿El enlace para pagarlo todavía sirve? */
export function linkWorks(p: Pick<PackagePurchase, 'link'>, now: number): boolean {
    return p.link !== null && p.link.status === 'pending' && p.link.url !== null && (p.link.expires_at === null || Date.parse(p.link.expires_at) > now);
}

/** Una línea de la historia: «Usó una sesión: cita del 4 ene, 3:00 p. m.». */
export function movementText(m: PackageMovement, ws: Place, t: TFunction): string {
    const count = Math.abs(m.amount);
    const when = m.appointment_at !== null ? formatDateTime(m.appointment_at, ws.locale, ws.timezone) : null;
    switch (m.kind) {
        case 'purchase':
            return t('packages.movements.purchase', { count });
        case 'use':
            return when !== null ? t('packages.movements.useFor', { when }) : t('packages.movements.use');
        case 'return':
            return when !== null ? t('packages.movements.returnFor', { when }) : t('packages.movements.return');
        case 'adjust':
            return t(m.amount > 0 ? 'packages.movements.added' : 'packages.movements.removed', { count });
        case 'expire':
            return t(m.amount > 0 ? 'packages.movements.revived' : 'packages.movements.expire', { count });
        case 'refund':
            return t('packages.movements.refund', { count });
    }
}

/** «$450.000 con transferencia, el 4 ene 2027». */
export function paidText(p: Pick<PackagePurchase, 'price' | 'currency' | 'method' | 'paid_at'>, ws: Place, t: TFunction): string {
    const [amount, date] = [formatMoney(p.price, p.currency, ws.locale), formatDate(p.paid_at, ws.locale, ws.timezone)];
    return p.method !== null ? t('packages.detail.paidWith', { amount, method: p.method, date }) : t('packages.detail.paidOn', { amount, date });
}

export function parsePurchaseState(raw: string | null): PurchaseState {
    return PURCHASE_STATES.find((s) => s === raw) ?? 'active';
}

/** Los estados que se ofrecen: los que casi siempre están vacíos solo aparecen cuando hay algo. */
export function visibleStates(counts: Record<PurchaseState, number> | undefined, current: PurchaseFilters['state']): PurchaseState[] {
    return PURCHASE_STATES.filter((s) => (s !== 'pending' && s !== 'refunded') || s === current || (counts?.[s] ?? 0) > 0);
}
