/* Leads (M18): tipos de la API. Las cifras de dinero llegan como texto decimal. */
import type { FormAnswer } from "@/features/contacts/formAnswers";
import type { ContactChat } from "@/features/inbox/chatPeek";
import type { Charges } from "@/features/payments/api";
import type { OutcomeKey } from "@/features/outcome/types";
import type { Asks, LeadStatus, LostHint } from "./close/types";
import type { LeadQualification } from "./qualification";
import type { StageRules, StageRulesLimits } from "./stageRules";

export type { FormAnswer };

export type Temperature = "cold" | "warm" | "hot";
export type Origin =
    | "form"
    | "whatsapp"
    | "messenger"
    | "instagram"
    | "web_chat"
    | "email"
    | "quote"
    | "booking"
    | "manual"
    | "api"
    | "landing"
    | "meta_lead_ads"
    | "google_lead_form"
    | "linkedin_lead_form"
    /** Vino en un archivo de otro programa (0.92.0): no se elige en la regla de un embudo. */
    | "import";
/** Los caminos por los que puede llegar solo un lead: los que se eligen en la regla de un embudo (0.78.0). */
export const INTAKE_ORIGINS: Origin[] = ["form", "landing", "whatsapp", "messenger", "instagram", "web_chat", "email", "meta_lead_ads", "google_lead_form", "linkedin_lead_form", "quote", "booking", "api"];
export type StageKind = "open" | "won" | "lost";

export interface Stage {
    key: string;
    label: string;
    kind: StageKind;
}

export interface Pipeline {
    id: string;
    name: string;
    is_default: boolean;
    stages: Stage[];
    /** Qué leads nuevos entran solos a un embudo propio (0.78.0); el principal recibe los demás. */
    intake?: PipelineIntake;
}

export interface PipelineIntake {
    services: string[];
    origins: Origin[];
}

export interface PreviousOrder {
    number: string | null;
    amount: string;
}

export interface LeadRow {
    id: string;
    stage: string;
    pipeline_id: string | null;
    contact: { id: string; name: string | null; city: string | null } | null;
    service: string | null;
    value: string | null;
    currency: string;
    owner: { id: string; name: string } | null;
    score: number;
    temperature: Temperature;
    origin: Origin;
    channel: string | null;
    channel_label: string | null;
    next_step: string | null;
    next_step_at: string | null;
    stage_changed_at: string | null;
    first_response_at: string | null;
    last_activity_at: string | null;
    won_at: string | null;
    lost_at: string | null;
    lost_reason: string | null;
    created_at: string | null;
    /** Lo ganó un pedido de la tienda: esa venta cuenta como pedido (0.84.0). */
    won_order?: boolean;
    /** Lo que ha pagado de este negocio (0.85.0); null si nada. */
    paid?: string | null;
    /** Lo ganó un pago: en las ventas cuenta lo que va pagando, no su valor (0.85.0). */
    won_by_payment?: boolean;
    /** Salió de ganado y ese pedido sigue siendo una venta: al devolverlo se pregunta si es la misma (0.84.0). */
    previous_order?: PreviousOrder | null;
    /**
     * El chat de la persona con los permisos de la bandeja (K2, 0.27.0): en la lista y el tablero solo el último
     * mensaje; en el detalle, los últimos 3. Sin la bandeja, null.
     */
    chat?: ContactChat | null;
    /** En el tablero (0.46.0): lleva en su etapa más días que los de «Configurar etapa». */
    stale?: boolean;
    /** Lo que le falta de lo que pide su etapa, en palabras (0.92.0). */
    missing?: string[];
    /** En qué quedó la conversación, en una línea (0.92.0). */
    status?: LeadStatus | null;
    /** Su próxima tarea o llamada, la que toca primero (0.92.0). */
    task?: { title: string; due_at: string | null } | null;
    /** Abierto y sin nada pendiente: ni próximo paso, ni tarea, ni cita (0.92.0). */
    idle?: boolean;
    /** Por qué se perdió (0.92.0): el motivo de la lista y su nombre (`lost_label`); `lost_reason` es el detalle. */
    lost_reason_key?: string | null;
    lost_label?: string | null;
    /** El motivo que se propone si se pierde. */
    lost_hint?: LostHint | null;
    /** Vino de otro programa sin el servicio (0.92.0): cómo se llamaba allá. */
    need?: string | null;
}

export interface ScoreReason {
    signal: string;
    points: number;
    at: string | null;
    detail: Record<string, unknown> | null;
    reason: string | null;
}

export interface Activity {
    id: number;
    kind: string;
    actor: "system" | "ai" | "api" | "user";
    actor_name: string | null;
    data: Record<string, unknown>;
    at: string;
}

/** La ficha que llena la IA con la conversación: cada campo con su frase de origen y quién lo puso. */
export type BriefKey =
    | "need"
    | "quantity"
    | "city"
    | "zone"
    | "timing"
    | "budget"
    | "temperature";

export const BRIEF_KEYS: BriefKey[] = [
    "need",
    "quantity",
    "city",
    "zone",
    "timing",
    "budget",
    "temperature",
];

export interface BriefField {
    value: string | null;
    by: "ai" | "user";
    quote: string | null;
    reason: string | null;
    at: string | null;
}

export type Brief = Record<BriefKey, BriefField | null>;

/** Tarea o llamada del vendedor (salen en «Hoy»). */
export interface LeadTask {
    id: string;
    kind: "task" | "call";
    title: string;
    note: string | null;
    status: "open" | "done";
    /** `call`: una llamada de WhatsApp hecha desde la app (0.92.0). */
    source: "user" | "flow" | "call";
    due_at: string;
    done_at: string | null;
    /** Cómo le fue (0.92.0). */
    outcome?: OutcomeKey | null;
    owner_id: string | null;
}

/** Un formulario del sitio con sus preguntas y las que el negocio eligió no guardar (0.75.0). */
export interface SiteForm {
    id: string;
    name: string;
    site: string | null;
    questions: { key: string; label: string }[];
    skip: string[];
    last_at: string | null;
}

export interface LeadDetail extends LeadRow {
    pipeline_stages: Stage[];
    email: string | null;
    phone: string | null;
    source: {
        channel?: string;
        utm_source?: string;
        utm_medium?: string;
        utm_campaign?: string;
        page?: string;
        form_name?: string;
        referrer_host?: string;
        has_gclid: boolean;
        has_fbclid: boolean;
        is_test?: boolean;
        /** Un lead de anuncios que Meta no entregó y se trajo después (0.80.0). */
        is_recovered?: boolean;
    };
    /** Lo que respondió en los formularios (0.75.0); un hub de antes no lo manda. */
    form_answers?: FormAnswer[];
    score_reasons: ScoreReason[];
    brief: Brief;
    brief_updated_at: string | null;
    qualification?: LeadQualification | null;
    tasks: LeadTask[];
    offline_conversion_at: string | null;
    external_crm_id: string | null;
    activities: Activity[];
    /** Los cobros por enlace de la persona (0.51.0); null si el lead no tiene contacto. */
    charges?: Charges | null;
    /** Al crear a mano (0.78.0): la persona ya tenía un lead abierto y es ese. */
    already_open?: boolean;
    /** Lo que le falta de su etapa, listo para completarlo (0.92.0). */
    asks?: Asks | null;
}

export interface BoardColumn extends Stage {
    count: number;
    value: string;
    leads: LeadRow[];
    /** Lo de la etapa (0.46.0): lo que hace la IA, sus preguntas, cuándo pasa y a los cuántos días está quieto. */
    rules?: StageRules;
    /** Cuántos leads de la etapa llevan más días que `rules.stale_days`. */
    stale?: number;
}

export interface BoardResponse {
    pipeline: Pipeline;
    currency: string;
    columns: BoardColumn[];
    /** El periodo de los ganados y perdidos que trae (0.81.0). */
    closed?: ClosedPeriod;
    /** Cuántos cerrados hay antes de ese periodo. */
    closed_before?: number;
    /** La etapa que cuenta como lead calificado para Meta (0.46.0), o null si ninguna. */
    qualified_stage?: string | null;
    limits?: StageRulesLimits;
}

export interface ListResponse {
    pipeline: Pipeline;
    data: LeadRow[];
    meta: { page: number; last_page: number; total: number };
}

export type ClosedPeriod = "7" | "30" | "90" | "365" | "all";

export interface LeadFilters {
    pipeline?: string;
    /** Buscar por nombre, teléfono o correo (índice ciego en el hub, K14). */
    q?: string;
    contact?: string;
    stage?: string;
    owner?: string;
    temperature?: Temperature | "";
    source?: string;
    service?: string;
    status?: "open" | "won" | "lost" | "all" | "";
    /** Por qué se perdieron (0.92.0): la clave de un motivo de la lista, o «none». */
    reason?: string;
    /** Abiertos sin nada pendiente (0.92.0). */
    idle?: "1" | "";
    /** De qué periodo son los ganados y perdidos (0.81.0), en días; vacío: 30 en el tablero y todos en la lista. */
    closed?: ClosedPeriod | "";
    sort?: "recent" | "score" | "value" | "activity";
    page?: number;
}

export interface Kpis {
    from: string;
    to: string;
    days: number;
    currency: string;
    leads: number;
    won_in_cohort: number;
    conversion_rate: number | null;
    won: { count: number; value: string };
    open: { count: number; hot: number; unanswered: number };
    first_response: {
        answered: number;
        unanswered: number;
        median_seconds: number | null;
        within_15m: number;
        within_15m_rate: number | null;
    };
    by_source: {
        channel: string;
        label: string;
        leads: number;
        won: number;
        won_value: string;
        conversion_rate: number | null;
    }[];
    funnel: {
        stage: string;
        label: string;
        kind: StageKind;
        leads: number;
        rate: number | null;
    }[];
}

/** El embudo de leads del lunes (leads/funnel): la semana frente a la anterior. */
export interface FunnelStage {
    key: string;
    label: string;
    kind: StageKind;
    reached: number;
    previous: number;
    conversion: number | null;
    previous_conversion: number | null;
    change_points: number | null;
}

export interface FirstResponseWeek {
    leads: number;
    answered: number;
    median_seconds: number | null;
    within_15m_rate: number | null;
}

export interface LeadFunnelWeek {
    pipeline: { id: string; name: string };
    week: { from: string; to: string };
    previous_week: { from: string; to: string };
    stages: FunnelStage[];
    drop: {
        from: string;
        from_label: string;
        to: string;
        to_label: string;
        conversion: number;
        entered: number;
        passed: number;
        cohort: number;
        days: number;
    } | null;
    lost: {
        count: number;
        previous: number;
        reasons: { reason: string | null; count: number }[];
        by_stage: { stage: string; label: string; count: number }[];
    };
    stalled: {
        stage: string;
        label: string;
        count: number;
        max_days: number;
        buckets: { up_to_14: number; from_15_to_30: number; over_30: number };
    }[];
    stale_days: number;
    first_response: { week: FirstResponseWeek; previous: FirstResponseWeek };
    won: {
        week: { count: number; value: string };
        previous: { count: number; value: string };
    };
    conclusion: { text: string; source: "ai" | "fallback" };
    currency: string;
}

export interface TeamMember {
    id: string;
    name: string;
    role: string;
}

export interface Seller {
    id: string;
    user: { id: string; name: string | null };
    phone: string | null;
    services: string[];
    active: boolean;
    open_leads: number;
    last_assigned_at: string | null;
}

export interface ScoringRules {
    points: Record<string, number>;
    pricing_paths: string[];
    service_cities: string[];
    personal_domains: string[];
    thresholds: { warm: number; hot: number };
    ai_max_points: number;
}

export interface AlertRules {
    on_hot: boolean;
    on_new: boolean;
    channel: "whatsapp" | "email";
    whatsapp_template_id: string | null;
}

export interface AssistantRules {
    stale_days: number;
    whatsapp_template_id: string | null;
    digest: boolean;
}

export interface LeadSettings {
    scoring: ScoringRules;
    alerts: AlertRules;
    assignment: { mode: "round_robin" | "rules" | "none" };
    /** @deprecated lo mismo que `chat_leads !== 'off'`; se conserva por compatibilidad. */
    whatsapp_leads: boolean;
    /** «Crear leads de los chats» (lote 0.4.2): automáticamente, sugerírmelos para confirmar o nunca. */
    chat_leads: ChatLeadsMode;
    /** Un lead abierto pasa solo a ganado cuando la persona paga un pedido en la tienda (0.41.0); encendido de fábrica. */
    win_on_order?: boolean;
    /** Preguntar «¿Cómo te fue?» al terminar una llamada o una tarea (0.92.0); encendido de fábrica. */
    ask_outcome?: boolean;
    ai_qualify: boolean;
    ai_brief: boolean;
    assistant: AssistantRules;
    ai_available: boolean;
    signals: string[];
    sellers: Seller[];
    pipelines: Pipeline[];
    whatsapp_templates: { id: string; name: string; category: string }[];
    can_manage: boolean;
}

export type ChatLeadsMode = 'auto' | 'suggest' | 'off';
export const CHAT_LEADS_MODES: readonly ChatLeadsMode[] = ['auto', 'suggest', 'off'];

/** Por qué un lead de chat podría no serlo (LeadReviewController). */
export type WeakReason = 'personal_chat' | 'no_purchase_intent' | 'unclear_intent' | 'from_phonebook';

/** GET leads/review: chats por confirmar (modo «sugerir») y leads de chats con señales débiles. */
export interface LeadReview {
    suggested: {
        conversation_id: string;
        contact: { id: string; name: string } | null;
        channel: string | null;
        confidence: number | null;
        preview: string | null;
        suggested_at: string | null;
    }[];
    weak: {
        lead_id: string;
        contact: { id: string; name: string } | null;
        origin: string;
        reasons: WeakReason[];
        created_at: string | null;
    }[];
}
