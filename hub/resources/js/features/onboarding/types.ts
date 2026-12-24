import type { BusinessType, StrategyDetail, StrategyKey, StrategyRequirement, StrategySummary, Vertical } from '@/features/strategies/types';

/* El asistente de configuración (docs/diseno/rediseno-v2.md §4): GET/PUT /api/w/{ws}/onboarding y
 * POST /api/w/{ws}/onboarding/strategies (App\Domain\Onboarding). */

export type OnboardingStatus = 'not_started' | 'in_progress' | 'skipped' | 'completed';

/** El orden lo da el servidor (`steps`): una tienda conecta su web primero; un negocio de servicios, su WhatsApp. */
export type OnboardingStepKey = 'business' | 'connect' | 'channels' | 'agent' | 'try' | 'strategies' | 'done';

export type ImportStatus = 'queued' | 'running' | 'paused' | 'completed' | 'failed' | null;

interface StepBase<K extends OnboardingStepKey> {
    key: K;
    /** Hecho según los datos reales (no según lo que se marcó). */
    done: boolean;
}

export type OnboardingStep =
    | StepBase<'business'>
    | (StepBase<'connect'> & {
          site_id: string | null;
          pending: boolean;
          /** La importación del historial corre sola después de conectar (0.15.0: ya no es un paso aparte). */
          history: HistoryImport;
          /** Lo que ya se aprendió mientras se importa (sin datos personales); null sin web conectada. */
          learned?: LearnedSoFar | null;
      })
    | (StepBase<'channels'> & { channels: { whatsapp: 'active' | 'down' | null; email: 'active' | 'down' | null } })
    | (StepBase<'agent'> & AgentStepDetails)
    | (StepBase<'try'> & TryStepDetails)
    | (StepBase<'strategies'> & { active: StrategyKey[] })
    | StepBase<'done'>;

export interface HistoryImport {
    done: boolean;
    status: ImportStatus;
    progress: number | null;
    site_id: string | null;
}

/** El oficio que se eligió en el primer paso y dejó listo lo suyo (0.89.0). */
export interface StepKit {
    key: string;
    name: string;
    /** Clave de `kitIcon`. */
    icon: string;
}

/** «Tu agente aprende» (0.15.0, docs/diseno/enfoque-v3.md §5): sin el agente en el plan, solo `available: false`. */
export interface AgentStepDetails {
    available: boolean;
    kit?: StepKit | null;
    /** La IA responde en este espacio de trabajo (clave, encendido y tope del mes). */
    ai?: boolean;
    /** Por qué no hay IA (`AiAvailability`, 0.81.0); null si responde. */
    ai_reason?: string | null;
    templates?: AgentTemplateOption[];
    /** Temas de la ficha con texto y preguntas frecuentes guardadas. */
    profile_filled?: number;
    faqs?: number;
    learn?: AgentLearnStatus;
    has_site?: boolean;
}

/** «Pruébalo y elige cómo atiende» (0.15.0). */
export interface TryStepDetails {
    available: boolean;
    kit?: StepKit | null;
    /** Con un oficio (0.89.0), cuántos cambios esperan en el borrador: se publican al dejarlo atendiendo. */
    draft?: number;
    ai?: boolean;
    ai_reason?: string | null;
    agent?: { enabled: boolean; mode: 'off' | 'assist' | 'auto'; when: AgentWhen; follow_up?: boolean };
    /** Preguntas de ejemplo para practicar, según el tipo de negocio. */
    practice?: string[];
    /** Hay un canal de conversación (WhatsApp, Messenger o Instagram) conectado. */
    channel_connected?: boolean;
    /** El WhatsApp del negocio, solo dígitos, para escribirle desde el celular. */
    whatsapp_number?: string | null;
    /** El enlace de wa.me con el saludo ya escrito (0.20.0); null sin WhatsApp. */
    whatsapp_link?: string | null;
    /** El QR de ese enlace como data URI de SVG, para escanearlo desde otro celular (0.20.0). */
    whatsapp_qr?: string | null;
}

/** Un mensaje del chat de prueba desde el celular (`GET onboarding/agent/live`, 0.20.0). */
export interface TryChatMessage {
    id: string;
    direction: 'in' | 'out';
    /** Quién lo escribió: el cliente (tú, desde el celular), el agente, alguien del equipo, la app de WhatsApp u otro asistente (0.87.0). */
    author: 'customer' | 'ai' | 'team' | 'phone' | 'other';
    type: string;
    text: string | null;
    at: string | null;
}

/** El chat de prueba que llegó desde el celular después de abrir el paso. */
export interface TryChat {
    id: string;
    name: string;
    messages: TryChatMessage[];
    /** El último mensaje es del cliente: falta la respuesta. */
    waiting_reply: boolean;
    /** En Meta lo contesta otro asistente (0.87.0): tu agente no va a responder hasta recuperar el número. */
    other_assistant?: boolean;
}

export interface TryLive {
    /** La hora del servidor desde la que se mira (se reenvía en cada pregunta). */
    since: string;
    chat: TryChat | null;
}

export type AgentWhen = 'always' | 'no_reply' | 'out_of_hours';

export interface AgentTemplateOption {
    key: string;
    name: string;
    description: string;
    instructions: string;
    recommended: boolean;
}

export type AgentLearnStatus = 'idle' | 'running' | 'ready' | 'failed' | 'unavailable';

export interface LearnedFaq {
    question: string;
    answer: string;
    source: 'web' | 'chats';
}

export interface LearnedQuestion {
    text: string;
    /** El tema de la ficha que responde, o null si va como pregunta frecuente. */
    key: string | null;
}

/** `GET/POST onboarding/agent/learn`: cómo va y, lista, la propuesta (nada se guarda hasta aprobarla). */
export interface AgentLearn {
    status: AgentLearnStatus;
    reason?: string;
    started_at?: string;
    profile?: Record<string, string>;
    faqs?: LearnedFaq[];
    questions?: LearnedQuestion[];
    sources?: { pages: number; chats: number };
}

/** `GET/PUT onboarding/agent/draft` (0.81.0): lo que la persona escribió y todavía no guarda. */
export interface AgentStepDraft {
    template: string | null;
    /** Por tema: lo escrito y lo que había guardado al escribirlo (null: todavía no se sabía). */
    profile: Record<string, AgentDraftTopic>;
    faq_off: string[];
    answers: { question: string; answer: string }[];
}

export interface AgentDraftTopic {
    text: string;
    base: string | null;
}

export interface AgentApplyInput {
    template?: string | null;
    profile?: Record<string, string>;
    faqs?: { question: string; answer: string }[];
    questions?: { text: string; key?: string | null }[];
}

export interface AgentApplyResponse {
    result: { template: string | null; profile: number; faqs: number; questions: number; skipped_faqs: number };
    onboarding: Onboarding;
}

export interface AgentStartResponse {
    agent: { enabled: boolean; mode: 'off' | 'assist' | 'auto'; when: AgentWhen };
    onboarding: Onboarding;
}

/** Lo aprendido del historial: la tienda (clientes, pedidos, ventas y productos) y, para todos, personas y contactos. */
export interface LearnedSoFar {
    customers: number;
    orders: number;
    revenue: string;
    top_products: string[];
    contacts: number;
    leads: number;
    appointments: number;
    /** De dónde llegan los contactos (negocios sin tienda), los 3 primeros. */
    sources: { origin: string; label: string; count: number }[];
}

export type RecommendedStrategy = StrategySummary & Pick<StrategyDetail, 'steps' | 'preview' | 'discount'>;

export interface Onboarding {
    status: OnboardingStatus;
    /** Lo que eligió la persona; null mientras no elija. */
    business_type: BusinessType | null;
    /** Lo que dicen los datos, para precargar el paso 1. */
    suggested_business_type: BusinessType;
    /** A qué se dedica (se guarda en el espacio de trabajo y se cambia después en Configuración). */
    vertical: Vertical | null;
    suggested_vertical: Vertical;
    /** Las opciones del paso 1, con su nombre, ejemplos y el tipo de negocio que implican. */
    verticals: VerticalOption[];
    current_step: OnboardingStepKey;
    steps: OnboardingStep[];
    progress: { completed: number; total: number };
    /** De la persona con sesión en este espacio de trabajo. */
    welcome_seen: boolean;
    skipped_at: string | null;
    completed_at: string | null;
    workspace: { name: string; country: string; currency: string; timezone: string };
    /** Paso 5: las 3 recomendadas para el tipo de negocio, con su vista previa (también las ya prendidas). */
    recommended: RecommendedStrategy[];
    /** Paso 6: «qué va a pasar ahora». */
    timeline: { when: 'today' | 'week' | 'month'; text: string }[];
}

export interface VerticalOption {
    key: Vertical;
    name: string;
    examples: string;
    business_type: 'store' | 'services';
}

export interface OnboardingUpdate {
    business_type?: BusinessType;
    vertical?: Vertical;
    current_step?: OnboardingStepKey;
    /** El paso que se terminó (0.84.0): el servidor abre el que sigue para ese tipo de negocio. */
    after?: OnboardingStepKey;
    action?: 'skip' | 'resume' | 'complete';
    welcome_seen?: boolean;
}

export type ActivationResultKind = 'activated' | 'already_active' | 'needs_setup' | 'coming_soon' | 'not_in_plan' | 'forbidden';

export interface ActivationResult {
    key: StrategyKey;
    result: ActivationResultKind;
    message?: string;
    requirements?: StrategyRequirement[];
}

export interface ActivateRecommendedResponse {
    results: ActivationResult[];
    onboarding: Onboarding;
}
