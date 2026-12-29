import type { BalanceMethod } from '@/features/agenda/types';
import type { PaymentLink } from '@/features/payments/api';

/*
 * Paquetes de sesiones (0.83.0, docs/diseno/paquetes-sesiones.md): lo que se vende y lo que compró cada persona. Todas las cifras
 * vienen del servidor (`PackageFigures`, `PackagePrices`): aquí no se suma, no se resta ni se divide.
 */

export type PackageState = 'on_sale' | 'paused' | 'archived';
/** Qué impide venderlo: sin servicios activos (de ninguna forma), o sin cuenta de cobros o en otra moneda (solo con enlace). */
export type PackageIssue = 'services' | 'account' | 'currency';
export type PackageAction = 'pause' | 'resume' | 'archive' | 'restore';

export interface PackageService {
    id: string;
    name: string;
    active: boolean;
    color: string | null;
    slug: string;
}

export interface SessionPackage {
    /** `pkg_…` */
    id: string;
    name: string;
    services: PackageService[];
    sessions: number;
    price: string;
    /** Se muestra con «+ IVA» al final (0.98.0); se cobra el precio. */
    plus_tax?: boolean;
    currency: string;
    per_session: string;
    /** Lo que ahorra en cada sesión; null si algún servicio no tiene precio o no hay ahorro. */
    savings: string | null;
    valid_days: number | null;
    return_hours: number | null;
    book_after_expiry: boolean;
    on_page: boolean;
    on_chat: boolean;
    offer_when: string | null;
    state: PackageState;
    issue: PackageIssue | null;
    sold: number;
    in_use: number;
}

export interface PackagesData {
    data: SessionPackage[];
    currency: string;
    can_manage: boolean;
}

/** Cuánto dura desde la compra; null es que no vence. */
export const VALID_DAYS = [30, 60, 90, 180, 365] as const;
export const SESSIONS = { min: 2, max: 200 } as const;
export const MAX_RETURN_HOURS = 720;

export interface PackageInput {
    name: string;
    service_ids: string[];
    sessions: number;
    price: string;
    plus_tax: boolean;
    valid_days: number | null;
    return_hours: number | null;
    book_after_expiry: boolean;
    on_page: boolean;
    on_chat: boolean;
    offer_when: string | null;
}

export interface PackagePreview {
    per_session: string;
    savings: string | null;
    currency: string;
}

export type PurchaseStatus = 'pending' | 'active' | 'used' | 'expired' | 'refunded';

export interface PackagePurchase {
    /** `pku_…` */
    id: string;
    package_id: string;
    name: string;
    status: PurchaseStatus;
    services: PackageService[];
    total: number;
    used: number;
    available: number;
    lost: number;
    price: string;
    currency: string;
    per_session: string;
    expires_at: string | null;
    /** Solo si está vigente. */
    expires_in_days: number | null;
    return_hours: number | null;
    valid_days: number | null;
    book_after_expiry: boolean;
    paid_at: string | null;
    created_at: string | null;
    /** false: «No contar esta venta». */
    counts: boolean;
    via: string;
    manual: boolean;
    method: string | null;
    refunded: { amount: string | null; at: string | null } | null;
    link: PaymentLink | null;
    contact?: { id: string; name: string | null; email: string | null; phone: string | null } | null;
}

export type MovementKind = 'purchase' | 'use' | 'return' | 'adjust' | 'expire' | 'refund';

export interface PackageMovement {
    id: string;
    kind: MovementKind;
    amount: number;
    at: string | null;
    by: string | null;
    reason: string | null;
    appointment_id: string | null;
    appointment_at: string | null;
}

export interface PurchaseAppointment {
    id: string;
    status: string;
    starts_at: string;
    service: string | null;
    /** Gastó una sesión y no ha vuelto. */
    spent: boolean;
    /** No asistió o canceló tarde: el equipo la puede devolver. */
    returnable: boolean;
}

export interface PurchaseDetail extends PackagePurchase {
    note: string | null;
    sold_by: string | null;
    movements: PackageMovement[];
    appointments: PurchaseAppointment[];
    /** `returned` (0.84.0): lo que ya se le devolvió a medias en la pasarela; `suggested` no lo pide otra vez. */
    refund: { suggested: string; max: string; returned?: string; currency: string; scheduled: number } | null;
    can_manage: boolean;
}

export const PURCHASE_STATES = ['all', 'active', 'expiring', 'unused', 'finished', 'pending', 'refunded'] as const;
export type PurchaseState = (typeof PURCHASE_STATES)[number];

export interface PurchaseFilters {
    state: PurchaseState;
    /** `pkg_…`; vacío, todos. */
    package: string;
    q: string;
}

export interface PurchasesPage {
    data: PackagePurchase[];
    next_cursor: string | null;
    counts: Record<PurchaseState, number>;
}

/** Los paquetes de una persona. `has_packages`: el negocio tiene alguno para vender. */
export interface ContactPackages {
    data: PackagePurchase[];
    can_manage: boolean;
    has_packages: boolean;
}

export interface SellResult {
    data: PackagePurchase;
    link: PaymentLink;
}

export interface RegisterInput {
    contact: string;
    amount: string;
    method: BalanceMethod;
    paid_on: string;
    already_used: number;
    /** Solo lo manda quien administra la agenda. */
    counts?: boolean;
    expires_on: string | null;
    note: string | null;
}
