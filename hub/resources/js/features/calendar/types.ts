import type { CampaignChannel, CampaignSummary } from '@/features/campaigns/types';
import type { BusinessType, Vertical } from '@/features/strategies/types';

/*
 * Calendario comercial (modulos.md M10 «Calendario comercial»): los momentos de cada país con su campaña sugerida
 * (GET /api/w/{ws}/calendar) y las excepciones de la plataforma (GET/PUT/DELETE /api/platform/calendar).
 */

export type CalendarCountry = 'CO' | 'MX' | 'VE';

/** Claves estables de los momentos (CommercialCalendar::EVENTS); cada país tiene los suyos. */
export type MomentKey =
    | 'ano_nuevo'
    | 'inscripciones_enero'
    | 'regreso_clases_a'
    | 'san_valentin'
    | 'declaracion_islr_ve'
    | 'semana_santa'
    | 'declaracion_anual_mx'
    | 'dia_nino_co'
    | 'dia_nino_mx'
    | 'dia_madre'
    | 'dia_madre_mx'
    | 'hot_sale'
    | 'dia_padre'
    | 'vacaciones_mitad_ano_co'
    | 'prima_junio'
    | 'vacaciones_verano_mx'
    | 'dia_nino_ve'
    | 'vacaciones_escolares_ve'
    | 'declaracion_renta_co'
    | 'regreso_clases_mx'
    | 'regreso_clases_ve'
    | 'amor_amistad'
    | 'halloween'
    | 'buen_fin'
    | 'cierre_ano_b2b'
    | 'black_friday'
    | 'cyberlunes'
    | 'vacaciones_fin_ano'
    | 'prima_diciembre'
    | 'navidad';

/** Para quién es la campaña sugerida: tienda, cualquier negocio de servicios o una vertical. */
export type CampaignAudience = 'store' | 'services' | Vertical;

export interface SuggestedCampaign {
    for: CampaignAudience;
    /** El canal del espacio de trabajo (CalendarChannel, 0.28.0): null si no hay WhatsApp oficial ni correo conectado. */
    channel: CampaignChannel | null;
    /** Clave de la galería (gal_promotion, wa_gal_promotion…). */
    template_key: string;
    template_name: string | null;
    /** Asunto propuesto (con variables Liquid); solo por correo. */
    subject: string | null;
    /** Segmento del sistema (rfm_…) o null para todos los que aceptaron correo. */
    segment_key: string | null;
    segment_name: string | null;
}

/**
 * En qué va el WhatsApp que nombra una fecha grande (0.85.0, `CalendarWhatsApp` en el hub). `missing`: no se ha mandado a Meta;
 * `paused`: Meta lo pausó, lo desactivó o lo archivó por no usarse.
 */
export type DateWhatsAppStatus = 'missing' | 'review' | 'approved' | 'rejected' | 'paused';

export interface DateWhatsApp {
    status: DateWhatsAppStatus;
    /** Su plantilla de la galería (wa_date_navidad). Dos fechas pueden compartirla: la prima de junio y la de diciembre. */
    template_key: string;
    /** La de Plantillas (`tpl_…`), si el negocio ya la tiene. */
    template_id: string | null;
    /** El nombre de la fecha: «Navidad», «Prima». */
    name: string;
    /** Para decir de cuál es: «de Navidad», «del Día de la Madre», «de la prima». */
    mention_of: string;
    /** Por qué la rechazó Meta, en palabras; null si no lo dijo. */
    reason: string | null;
    /** Lo que se mandaría a revisión (con variables Liquid); solo mientras falta mandarlo. */
    message: { text: string; footer: string | null; buttons: { type: 'QUICK_REPLY' | 'URL' | 'VOICE_CALL'; text: string }[] } | null;
}

export interface CalendarMoment {
    key: MomentKey;
    year: number;
    name: string;
    /** Inicio y fin del momento (Y-m-d, en la zona del espacio de trabajo). */
    date: string;
    ends: string;
    /** Día sugerido para enviar la campaña. */
    send_on: string;
    /** Desde cuándo se avisa en el calendario y en las recomendaciones. */
    notice_from: string;
    days_left: number;
    ideas: string[];
    /** La plataforma movió la fecha de este año. */
    overridden: boolean;
    campaign: SuggestedCampaign;
    /** La campaña ya creada desde el calendario (`cmp_…`, en borrador o programada); null si no hay o se canceló. */
    campaign_id: string | null;
    /** Su WhatsApp propio (0.85.0); null si la fecha no tiene uno o si el WhatsApp del negocio no pasa por Meta. */
    whatsapp?: DateWhatsApp | null;
}

/**
 * Por qué no sale por WhatsApp: el número oficial no tiene completa la conexión con Meta, solo hay un WhatsApp no
 * oficial (no manda campañas) o no hay WhatsApp.
 */
export type CalendarNotice = 'official_incomplete' | 'unofficial' | 'no_whatsapp';

/** Por qué canal salen las campañas del calendario (CalendarChannel en el hub, revisión de módulos M7). */
export interface CalendarSending {
    channel: 'whatsapp' | 'email' | null;
    notice: CalendarNotice | null;
    /** A cuántas personas les llega: las que aceptaron promociones por ese canal (0.84.0). */
    people?: number | null;
}

export interface CalendarResponse {
    country: CalendarCountry;
    business_type: BusinessType;
    vertical: Vertical;
    sending: CalendarSending;
    /** Los festivos del país desde este mes hasta el año siguiente (0.61.0): ese día no sale marketing. */
    holidays?: Holiday[];
    data: CalendarMoment[];
}

export interface Holiday {
    date: string;
    name: string;
}

/** POST calendar/{clave}/campaign: la campaña en borrador (201 nueva, 200 ya existía). */
export type CalendarCampaignResult = CampaignSummary & { created: boolean };

/** POST calendar/{clave}/whatsapp: en qué quedó; `sent` false si Meta ya lo tenía. */
export interface PrepareDateResult {
    key: MomentKey;
    sent: boolean;
    whatsapp: DateWhatsApp | null;
}

// ── Plataforma (superadmin con 2FA) ─────────────────────────────────────────

export interface CalendarOverride {
    starts_on: string | null;
    ends_on: string | null;
    /** Ese año no se hace. */
    disabled: boolean;
    note: string | null;
}

export interface PlatformCalendarEvent {
    key: MomentKey;
    name: string;
    /** La fecha según la regla (sin excepciones). */
    rule_date: string | null;
    /** La que rige (null si ese año está apagado). */
    date: string | null;
    ends: string | null;
    audiences: CampaignAudience[];
    override: CalendarOverride | null;
}

export interface PlatformCalendarResponse {
    country: CalendarCountry;
    year: number;
    countries: CalendarCountry[];
    events: PlatformCalendarEvent[];
}

export interface CalendarOverrideInput {
    country: CalendarCountry;
    key: MomentKey;
    year: number;
    /** Obligatoria salvo con `disabled`; del mismo año. */
    starts_on?: string | null;
    ends_on?: string | null;
    disabled?: boolean;
    note?: string | null;
}
