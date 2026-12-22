/* Fidelización (modulos.md M13): formas de la API de LoyaltyController. */

export type ProgramStatus = 'draft' | 'active' | 'paused';
export type ThresholdType = 'spend_12m' | 'points_12m' | 'orders_12m';
export type RewardKind = 'coupon_fixed' | 'coupon_percent' | 'free_shipping' | 'free_product' | 'wallet';
export const REWARD_KINDS: RewardKind[] = ['coupon_fixed', 'coupon_percent', 'free_shipping', 'free_product', 'wallet'];
/** Puntos fijos de M13. Los de referidos se configuran en el programa de referidos (M14). */
export const FIXED_REASONS = ['signup', 'birthday', 'review', 'review_media', 'profile'] as const;
export type FixedReason = (typeof FIXED_REASONS)[number];

export interface EarnRules {
    per_amount: { points: number; amount: string };
    basis?: 'without_shipping' | 'total';
    category_multipliers?: { category_id: string; multiplier: number }[];
    campaigns?: { name: string; multiplier: number; starts_on: string; ends_on: string }[];
    signup?: number;
    birthday?: number;
    review?: number;
    review_media?: number;
    profile?: number;
    /** Compras en el local desde la bandeja (0.56.0): apagada por defecto; sin tope no se enciende. */
    in_store?: { enabled: boolean; max_amount: string | null };
}

export interface Program {
    id: string | null;
    status: ProgramStatus;
    currency_name: string;
    /** El singular que dio el negocio (0.59.0); null = el sugerido. */
    currency_singular?: string | null;
    /** El singular que sugiere el hub para el nombre de ahora. */
    currency_singular_suggested?: string;
    earn_rules: EarnRules;
    redeem_rules: { min_points: number; coupon_expiry_days: number };
    expiry_policy: { months: number; warning_days: number };
    pending_days: number;
    wallet_rules: { cashback_pct: string | number };
}

export interface TierBenefits {
    multiplier: number;
    free_shipping: boolean;
    early_access: boolean;
    gifts: string;
}

export interface Tier {
    id: string;
    name: string;
    rank: number;
    threshold_type: ThresholdType;
    threshold: string;
    benefits: TierBenefits;
    /** «Envío gratis» guardado antes de la 0.78.0: la tienda no lo da en el pago hasta que el negocio lo confirme. */
    free_shipping_pending?: boolean;
    wc_role: string | null;
    members: number | null;
}

export interface Reward {
    id: string;
    name: string;
    kind: RewardKind;
    points_cost: number;
    value: string;
    config: { min_order: string | null; expires_in_days: number | null; product_id: string | null };
    status: 'active' | 'archived';
    redeemed: number | null;
}

export interface Explainer {
    title: string;
    intro: string;
    sections: { key: string; title: string; items: string[] }[];
}

export type LauncherPosition = 'left' | 'right';

/** El programa en la tienda (0.30.0, W6): el botón flotante de recompensas. */
export interface Storefront {
    launcher: boolean;
    position: LauncherPosition;
}

/** Los sitios con un plugin anterior al que muestra el programa fuera de Mi cuenta (`PluginRelease::STORE_WIDGETS_V2`). */
export interface StorePlugin {
    version: string;
    old_sites: { id: string; name: string; plugin_version: string | null }[];
}

export interface LoyaltyOverview {
    program: Program;
    tiers: Tier[];
    rewards: Reward[];
    categories: { id: string; name: string }[];
    currency: string;
    explainer: Explainer | null;
    storefront: Storefront;
    plugin: StorePlugin;
    /** Los sitios cuyo plugin aún no da el envío gratis del nivel en el pago (`PluginRelease::VIP_SHIPPING`, 0.78.0). */
    vip_shipping: StorePlugin;
}

export interface MonthlyStat {
    month: string;
    issued: number;
    redeemed: number;
    expired: number;
}

export interface LoyaltyStats {
    members: number;
    points_outstanding: number;
    points_pending: number;
    wallet_outstanding: string;
    point_value: string | null;
    points_liability: string | null;
    monthly: MonthlyStat[];
    by_tier: { id: string; name: string; members: number }[];
    redemptions_30d: number;
    redeemed_orders_revenue_30d: string;
    /** Los últimos 30 días contra los 30 anteriores (0.61.0). */
    period?: StatsPeriod;
    /** Lo que compran los miembros frente a los demás clientes identificados (0.61.0). */
    revenue_split?: RevenueSplit;
}

export interface StatsPeriod {
    days: number;
    new_members: number;
    new_members_prev: number;
    issued: number;
    issued_prev: number;
    redeemed: number;
    redeemed_prev: number;
    redemptions: number;
    redemptions_prev: number;
}

export interface RevenueGroup {
    revenue: string;
    orders: number;
    customers: number;
}

export interface RevenueSplit {
    days: number;
    members: RevenueGroup;
    others: RevenueGroup;
}

export interface Member {
    id: string;
    name: string;
    email: string | null;
    points: number;
    wallet: string;
    tier: { id: string; name: string } | null;
    points_expiring: number;
    points_expiring_at: string | null;
    orders_count: number;
}

export interface Paged<T> {
    data: T[];
    meta: { page: number; last_page: number; total: number };
}

export interface LedgerEntry {
    id: string;
    kind: 'points' | 'wallet';
    delta: number | string;
    balance_after: number | string;
    currency: string | null;
    status: 'pending' | 'confirmed' | 'reversed' | 'expired';
    /** Cómo terminó una entrada pendiente (la fila original no cambia). */
    settled?: 'confirmed' | 'reversed' | null;
    reason: string;
    ref_type: string | null;
    ref_id: string | null;
    parent_id: string | null;
    expires_at: string | null;
    created_at: string | null;
    /** Una compra en el local (0.56.0): el valor, la nota, quién la sumó y si quien mira aún la puede anular. */
    in_store?: InStoreDetail | null;
}

export interface InStoreDetail {
    amount: string | null;
    note: string | null;
    by: string | null;
    voided: boolean;
    voidable: boolean;
}

export interface Balances {
    points: number;
    pending: number;
    wallet: string;
    expiring: number;
    expiring_at: string | null;
}

export interface TierProgress {
    id: string | null;
    name: string | null;
    benefits: string[];
    next_id: string | null;
    next_name: string | null;
    next_threshold_type: ThresholdType | null;
    next_threshold: string | null;
    value: number | null;
    progress_pct: number;
}

export interface ContactLoyalty {
    program: { status: ProgramStatus; currency_name: string; currency_singular?: string } | null;
    currency: string;
    balances: Balances;
    tier: TierProgress | null;
    ledger: LedgerEntry[];
    meta: { page: number; last_page: number; total: number };
    rewards: Reward[];
}

export interface Adjustment {
    kind: 'points' | 'wallet';
    direction: 'add' | 'remove';
    amount: number;
    reason: 'manual' | 'refund' | 'goodwill' | 'correction';
    note: string;
}
