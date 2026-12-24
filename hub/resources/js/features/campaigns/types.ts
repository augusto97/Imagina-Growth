import type { FxMeta } from '@/components/ui/fx-note';
import type { CostFields, CostMeta } from '@/features/analytics/cost';
import type { ApprovalNeed, CampaignApproval } from '@/features/approvals/types';
import type { WaNumber } from '@/features/templates/wa/api';
import type { CouponNeed, CouponSplit, NeedReport } from './coupon-need/need';
import type { StatusGroup } from './list';
import type { CampaignMoney, MonthMoney, ReplySalesResult } from './money';
import type { Pace } from './pace/pace';
/* Formas JSON de la API de campañas (hub/routes/api/campaigns.php, modulos.md M10). */

export type CampaignChannel = 'email' | 'whatsapp' | 'sms';
export type CampaignStatus = 'draft' | 'scheduled' | 'preparing' | 'sending' | 'sent' | 'paused' | 'cancelled' | 'awaiting_meta';

/**
 * Espera de Meta (M5): mientras espera, cuándo y quién la dejó esperando; si Meta rechazó
 * la plantilla, la campaña vuelve a borrador con el motivo y el consejo.
 */
export interface MetaWait {
    since?: string;
    by?: number | null;
    rejected_at?: string;
    template?: string | null;
    code?: string;
    reason?: string | null;
    message?: string;
    advice?: string | null;
}
export type SendMode = 'now' | 'scheduled' | 'contact_timezone' | 'best_time';
export type RuleType = 'purchased_within_days' | 'messaged_within_days' | 'has_consent' | 'never_purchased';
export type VariantKey = 'A' | 'B' | 'C' | 'D';
/** De qué mensaje se habla: el de una versión o el que va sin cupón (0.94.0), que no entra en la prueba A/B. */
export type MessageKey = VariantKey | 'plain';

export interface AudienceRule {
    type: RuleType;
    days?: number;
    channel?: CampaignChannel;
}

export interface Audience {
    segments_include: string[];
    segments_exclude: string[];
    all_contacts: boolean;
    rules_include: AudienceRule[];
    rules_exclude: AudienceRule[];
}

export interface Variant {
    key: VariantKey;
    template_id: string | null;
    weight: number;
}

export interface AbConfig {
    sample_pct: number;
    metric: 'clicks' | 'revenue';
    wait_hours: number;
}

export interface PolicyBucket {
    reason: string;
    label: string;
    count: number;
}

/** Una plantilla de WhatsApp que Meta no aprobó (0.26.1): la campaña no se aprueba con ella. */
export interface TemplateIssue {
    variant: string;
    /** `other_number`: no está aprobada en el número elegido; `number_gone`: ese número ya no está conectado (0.77.0). */
    code: 'missing' | 'not_linked' | 'pending' | 'rejected' | 'paused' | 'disabled' | 'other_number' | 'number_gone';
    message: string;
    name: string | null;
}

/** Lo que le falta a un mensaje para poder enviarse (0.78.0): sin asunto, vacío, un SMS sin cómo darse de baja… */
export interface MessageIssue {
    variant: string;
    code: string;
    message: string;
}

/** La campaña pasa del límite diario de Meta (0.78.0). `spread`: ya está repartida a `per_day` personas por día. */
export interface MetaLimit {
    limit: number;
    recipients: number;
    per_day: number;
    days: number;
    spread: boolean;
}

/** Cómo quedó la prueba A/B (0.78.0): con empate o sin datos, el resto recibe la primera. */
export type AbOutcome = 'winner' | 'tie' | 'no_data';

/** Cupón único por persona (0.34.0, M13): las reglas guardadas en la campaña. */
export type CouponKind = 'percent' | 'fixed_cart' | 'free_shipping';

export interface CampaignCouponRules {
    kind: CouponKind;
    /** «10.00»: porcentaje o monto en la moneda de la tienda; «0.00» en envío gratis. */
    amount: string;
    expires_in_days: number;
    minimum_amount: string | null;
    prefix: string;
}

/** Lo que se manda a `PATCH campaigns/{id}` (null quita el cupón). */
export interface CouponBody {
    kind: CouponKind;
    amount: number;
    expires_in_days: number;
    minimum_amount: number | null;
    prefix: string | null;
}

/** Las fallas seguidas de la tienda al crear los cupones (`stats.coupon`). */
export interface CouponState {
    failures: number;
    paused_until: string;
    /** Solo si la campaña se pausó por las fallas. */
    paused_at?: string;
}

/** Lo que impide aprobar la campaña por su cupón: sin tienda conectada o un mensaje que no muestra el código. */
export interface CouponIssue {
    code: 'no_site' | 'no_code';
    message: string;
    variants: string[];
}

export interface ComplianceCheck {
    checked_at: string;
    checked: number;
    estimated: boolean;
    channel_available: boolean;
    /** Quienes la reciben, a su hora o más tarde (0.84.0; ausente en las revisiones de antes: `willReceive`). */
    will_receive?: number;
    /** A su hora. */
    will_send: number;
    deferred: PolicyBucket[];
    deferred_total?: number;
    excluded: PolicyBucket[];
    excluded_total: number;
    first_send_at: string | null;
    last_send_at: string | null;
    holdout: number;
    audience: number;
    /** Ausente en las revisiones guardadas antes de la 0.26.1. */
    template_issues?: TemplateIssue[];
    /** Ausente en las revisiones guardadas antes de la 0.34.0. */
    coupon_issues?: CouponIssue[];
    /** Ausente en las revisiones guardadas antes de la 0.78.0, igual que `meta_limit`. */
    message_issues?: MessageIssue[];
    meta_limit?: MetaLimit | null;
    /** Con cupón (0.94.0): cuántas de esas personas compran sin descuento y cuánto se deja de regalar. */
    coupon_split?: CouponSplit | null;
    /** Dominio de correo nuevo (0.75.0): los días que tomará con el tope de cada día; null si sale el mismo día. */
    warmup?: { days: number; first_day: number; finish_on: string } | null;
}

/** Cuánto lleva una campaña en envío o en pausa (0.75.0): lo que salió de verdad y por qué espera el resto. */
export interface CampaignProgress {
    sent: number;
    total: number;
    waiting: number;
    reason: string | null;
    next_at: string | null;
}

export interface CostEstimate {
    channel: CampaignChannel;
    recipients: number;
    by_country: { country: string; recipients: number; rate_usd: number | null; total_usd: number }[];
    total_usd: number;
    currency: string;
    total_local: number | null;
    /** La tasa y la fuente que se citan junto a `total_local` (revisión 2026-12); ausente en las revisiones de antes. */
    fx?: FxMeta | null;
    rates_effective_from: string | null;
    rates_stale: boolean;
    missing_rates: boolean;
    /** Lo cobra el proveedor de correo del negocio según su plan (0.81.0): no se muestra una cifra. */
    unpriced?: boolean;
    note: string;
}

export interface CampaignSummary {
    id: string;
    name: string;
    channel: CampaignChannel;
    status: CampaignStatus;
    /** Qué se puede hacer con ella en la lista (0.84.0): archivar las que ya terminaron; borrar los borradores y las canceladas que no enviaron nada. */
    archived?: boolean;
    can_archive?: boolean;
    can_delete?: boolean;
    send_mode: SendMode;
    send_at: string | null;
    /** «No enviar después de…» (0.78.0); null o ausente: sin límite. */
    send_until?: string | null;
    /** A cuántas personas por día (0.78.0); null o ausente: a todas de una vez. */
    daily_cap?: number | null;
    /** Por tandas, al ritmo del equipo (0.93.0); null o ausente: de una vez. */
    pace?: Pace | null;
    started_at: string | null;
    finished_at: string | null;
    holdout_pct: number;
    is_ab: boolean;
    winner_variant: VariantKey | null;
    ab_outcome?: AbOutcome | null;
    recipients_estimate: number | null;
    cost_estimate_usd: number | null;
    created_at: string | null;
    updated_at: string | null;
    /** Solo en la lista y para las que ya empezaron. */
    recipients?: number | null;
    sent?: number | null;
    /** Solo en la lista y para las que ya empezaron: ventas, respuestas y ventas en el chat (M6). */
    money?: CampaignMoney | null;
    /** Solo en la lista y para las que ya empezaron (0.61.0): cómo le fue al envío. */
    delivery?: ListDelivery | null;
    /** Solo en la lista y mientras se envía o está en pausa (0.75.0). */
    progress?: CampaignProgress | null;
    /** Cómo va la aprobación de quien la aprueba (0.94.0); null o ausente: no se ha pedido. */
    approval?: CampaignApproval | null;
    /** Solo en la lista (0.61.0): el mensaje, para la miniatura; null si aún no tiene. */
    message?: ListMessage | null;
}

export interface ListDelivery {
    sent: number;
    delivered: number;
    read: number;
    opened: number;
    clicked: number;
}

/** A quién va una campaña en la lista: «todos» o los dos primeros segmentos y cuántos más. */
export interface ListAudience {
    all: boolean;
    segments: string[];
    more: number;
    excluded: number;
}

export interface ListMessage {
    channel: CampaignChannel;
    name: string;
    subject: string | null;
    /** El inicio del texto con sus variables Liquid (sin cortar una a la mitad). */
    preview: string | null;
}

/** Una fila de la lista: el resumen con lo que solo trae la lista. */
export type CampaignListRow = CampaignSummary & { audience?: ListAudience | null };

/** En qué página va la lista y cuántas hay con esos filtros (0.84.0). */
export interface PageMeta {
    total: number;
    page: number;
    per_page: number;
}

/**
 * GET campaigns: una página de la lista, cuántas hay en cada grupo (con el canal elegido), los canales que aparecen y el
 * total del mes (M6) con el mismo tramo del mes anterior (0.61.0).
 */
export interface CampaignList {
    data: CampaignListRow[];
    meta: PageMeta & {
        counts: Record<StatusGroup, number>;
        channels: CampaignChannel[];
    } & MonthMeta;
}

export interface MonthMeta {
    currency: string;
    month: MonthMoney;
    window_days: number;
    /** Null si el negocio casi no existía en ese tramo: no hay con qué comparar. */
    previous?: MonthMoney | null;
    sent?: { month: number; previous: number };
}

/** GET campaigns?basic=1: sin cifras. */
export interface BasicCampaigns {
    data: CampaignSummary[];
    meta: PageMeta;
}

/**
 * El mensaje de cada versión (0.62.0). Es de la campaña (`owned`): no sale en Plantillas y se borra con ella. Una campaña
 * de antes puede apuntar a una plantilla de Plantillas (`owned = false`): para cambiarla se edita una copia.
 */
export interface CampaignMessage {
    variant: MessageKey;
    /** `tpl_…`: se edita con la API de plantillas. */
    id: string;
    owned: boolean;
    name: string;
    channel: CampaignChannel;
    updated_at: string | null;
    /** Si ya muestra el código del cupón (`{{ cupon.codigo }}`), una pista: la revisión decide. */
    shows_coupon?: boolean;
}

/** Con qué empieza el mensaje de una versión (`POST campaigns/{id}/message`). */
export type MessageStart = { from: 'blank' } | { from: 'template'; template_id: string } | { from: 'design'; key: string };

export interface CampaignDetail extends CampaignSummary {
    audience: Audience;
    template_id: string | null;
    /** El número de WhatsApp desde el que sale (0.77.0); null o ausente: automático. */
    channel_account_id?: string | null;
    variants: Variant[];
    /** El mensaje de cada versión con el suyo (0.62.0), en el orden de las versiones. */
    messages?: CampaignMessage[];
    ab_config: AbConfig | null;
    cost_estimate: CostEstimate | null;
    compliance_check: ComplianceCheck | null;
    meta_wait?: MetaWait | null;
    editable: boolean;
    /** Cupón único por persona (0.34.0); null o ausente: sin cupón. */
    coupon?: CampaignCouponRules | null;
    coupon_state?: CouponState | null;
    /** El cupón, solo para quien lo necesita (0.94.0): la regla y quiénes esperan su mensaje; null o ausente: el cupón va para todos. */
    coupon_need?: CouponNeed | null;
    /** 0.77.0: en pausa porque el canal, la plantilla o el plan no la dejan salir; null si la pausó una persona. */
    hold?: CampaignHold | null;
    /** Lo que falta para programarla (0.94.0), y por qué si nadie la ha pedido. */
    approval_need?: ApprovalNeed | null;
    approval_why?: string | null;
}

/** Lo que detiene la campaña. `auto`: sigue sola cuando se arregle; `ready`: ya se arregló y espera que alguien la reanude. */
export interface CampaignHold {
    reason: string;
    message: string;
    at: string;
    auto: boolean;
    ready: boolean;
}

export interface CampaignOptions {
    /** `audience` (0.84.0): para qué tipo de negocio es un grupo automático; null = para todos (o es propio). */
    segments: { id: string; name: string; member_count: number; is_system: boolean; folder: string | null; audience?: 'store' | 'services' | null }[];
    templates: {
        id: string;
        name: string;
        channel: CampaignChannel;
        category: string;
        subject: string | null;
        status: string;
        /** Estado en Meta de una plantilla de WhatsApp (APPROVED, PENDING, REJECTED…), o null si no se ha enviado. */
        wa_status?: string | null;
        /** Si el mensaje ya muestra el código del cupón (`{{ cupon.codigo }}`), una pista: la revisión decide. */
        shows_coupon?: boolean;
    }[];
    active_channels: CampaignChannel[];
    /** Los números de WhatsApp desde los que puede salir (0.77.0): se pregunta cuál solo si hay varios. */
    whatsapp_numbers?: WaNumber[];
    /** Canales conectados que no mandan marketing (un WhatsApp no oficial): la campaña dice por qué. */
    marketing_blocked?: CampaignChannel[];
    rules: RuleType[];
    workspace: { timezone: string; country: string; currency: string };
    /** ¿Hay una tienda conectada que cree los cupones? (0.34.0). */
    coupons?: { available: boolean; max_days: number; prefix_max: number };
    wa_rates: { effective_from: string | null; stale: boolean; source_url: string };
}

export interface CalendarEvent {
    key: string;
    name: string;
    date: string;
    ends: string;
    starts_communicating: string;
    ideas: string[];
}

export interface CalendarResponse {
    year: number;
    country: 'CO' | 'MX' | 'VE';
    events: CalendarEvent[];
    campaigns: CampaignSummary[];
}

export interface VariantScore {
    sent: number;
    clicks: number;
    click_rate: number;
    revenue: number;
    revenue_per_sent: number;
}

export interface Uplift {
    treatment: { recipients: number; converted: number; rate: number; revenue_per_recipient: number };
    control: { recipients: number; converted: number; rate: number; revenue_per_recipient: number };
    lift: number;
    lift_relative: number | null;
    ci_low: number;
    ci_high: number;
    significant: boolean;
    incremental_revenue: number;
    window_days: number;
    complete: boolean;
}

export interface CampaignReport {
    currency: string;
    recipients: { total: number; holdout: number; by_status: Record<string, number>; reasons: { status: string; reason: string; count: number }[] };
    /** Solo mientras se envía o está en pausa (0.75.0). */
    progress?: CampaignProgress | null;
    delivery: {
        queued: number;
        sent: number;
        delivered: number;
        read: number;
        opened: number;
        opened_excludes_mpp: boolean;
        clicked: number;
        unsubscribed: number;
        failed: number;
        click_rate: number | null;
    };
    revenue: { orders: number; total: number };
    /** Quiénes respondieron en su chat y lo que se vendió después ahí (M6). */
    replies?: ReplySalesResult & { window_days: number };
    /** Costo estimado de los mensajes de la campaña y su retorno (F11). */
    cost: CostFields & { meta: CostMeta };
    variants: Record<string, VariantScore>;
    winner_variant: VariantKey | null;
    ab_outcome?: AbOutcome | null;
    /** Las que empataron. */
    ab_tied?: string[];
    uplift: Uplift | null;
    /** Con cupón: cuántos se crearon y cuántos se usaron (0.34.0); null sin cupón. */
    coupons?: { issued: number; redeemed: number } | null;
    /** Con el cupón solo para quien lo necesita (0.94.0): lo que compró cada grupo y si convino. */
    coupon_need?: NeedReport | null;
}

export interface ReviewResponse {
    cost: CostEstimate;
    compliance: ComplianceCheck;
    campaign: CampaignDetail;
}

/** A quién llega de verdad la audiencia: por canal, cuántos aceptaron marketing (POST campaigns/{id}/audience-count). */
export interface AudienceReach {
    count: number;
    by_channel?: Record<CampaignChannel, { consented: number; connected: boolean }>;
    /** Escribirles a todos los que aceptaron WhatsApp, con la tarifa de marketing de Meta de su país. */
    whatsapp_cost?: { usd: number; local: number | null; currency: string; fx?: FxMeta | null } | null;
}

/** La ventana legal explicada (GET campaigns/send-window). */
export interface SendWindow {
    country: string;
    timezone: string;
    requested_at: string;
    sends_at: string;
    moved: boolean;
    /** Por qué se mueve: `sunday`, `holiday`, `outside_hours` o `past` (la hora ya pasó). */
    reason: 'sunday' | 'holiday' | 'outside_hours' | 'past' | null;
    /** La franja del día pedido [desde, hasta), o null si ese día no se envía. */
    requested_window: [string, string] | null;
    /** Días completos que se salta (domingos y festivos). */
    skipped: { date: string; reason: string; holiday: string | null }[];
    /** El festivo del día pedido. */
    holiday: string | null;
    /** «A la hora de cada contacto» o «mejor hora»: cada uno tiene la suya. */
    per_contact: boolean;
    /** Día ISO (1 = lunes) → [desde, hasta). */
    windows: Record<string, [string, string]>;
}
