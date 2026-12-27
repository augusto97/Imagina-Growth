import type { BusinessHours } from '@/features/settings/hours';
import type { DraftSummary, InstructionSection } from './procedures';
import type { AiUnavailable } from './aiUnavailable';

export type AgentMode = 'off' | 'assist' | 'auto';

/** Cómo habla (0.10.0): estilo, trato, emojis, largo de los mensajes y un saludo opcional. */
export interface AgentPersonality {
    style: 'warm' | 'professional' | 'cheerful' | 'direct';
    address: 'tu' | 'usted';
    emojis: 'none' | 'few' | 'some';
    length: 'short' | 'normal' | 'detailed';
    greeting: string | null;
}

/** Qué puede hacer (0.10.0): cada habilidad prendida o apagada; pasar a una persona siempre está. */
export const SKILLS = ['products', 'cart', 'orders', 'loyalty', 'booking', 'qualification', 'quotes', 'knowledge', 'files', 'reviews'] as const;
export type AgentSkill = (typeof SKILLS)[number];

/**
 * Seguimiento cuando el cliente deja de responder (0.10.0; completo desde la 0.73.0, `followUp.ts`): `steps` son las horas
 * de espera antes de cada mensaje, contadas desde el anterior.
 */
export interface AgentFollowUp {
    enabled: boolean;
    steps: number[];
    /** También cuando lo último lo escribió una persona del equipo. */
    team: boolean;
    /** Los mensajes de uno o más días después, a la hora en que la persona suele responder. */
    best_hour: boolean;
    /** El último mensaje de las primeras 24 horas lleva la pregunta de permiso. */
    ask_permission: boolean;
    /** Si por ese chat ya no se puede, por WhatsApp o correo. */
    other_channels: boolean;
    /** Usar la plantilla de reactivación aunque Meta la cobre. */
    paid_templates: boolean;
}

/** Lo que logró el seguimiento en el periodo (0.73.0): respuestas y ventas de los 7 días siguientes. */
export interface FollowUpResults {
    sent: number;
    chats: number;
    replied: number;
    reply_rate: number | null;
    orders: number;
    revenue: string;
    currency: string;
}

/** `GET agent/follow-ups` (0.73.0). */
export interface FollowUpOverview {
    days: number;
    enabled: boolean;
    results: FollowUpResults;
    waiting: number;
    channels: { official: boolean; unofficial: boolean; template: boolean; email: boolean };
}

/**
 * Cuándo y a quién responde el agente (0.8.0): siempre al instante, si nadie del equipo responde en `wait_minutes` (y
 * fuera del horario al instante, con `instant_out_of_hours`) o solo fuera del horario; a todos o solo a los contactos
 * nuevos. `resume_hours`: horas sin que el equipo escriba para que la IA vuelva a un chat que tomó una persona (null:
 * cuando se cierra el chat).
 */
export interface AgentAttention {
    when: 'always' | 'no_reply' | 'out_of_hours';
    wait_minutes: number;
    instant_out_of_hours: boolean;
    who: 'everyone' | 'new_contacts';
    resume_hours: number | null;
}

/**
 * Cómo aprende (0.12.0): `auto` aprende solo cómo responder (los datos con cifras siempre esperan tu aprobación),
 * `review` te pide aprobar todo y `off` no aprende. `memory`: si recuerda lo que cada persona le dijo.
 */
export const LEARNING_MODES = ['auto', 'review', 'off'] as const;
export type LearningMode = (typeof LEARNING_MODES)[number];

export interface AgentLearning {
    mode: LearningMode;
    memory: boolean;
    /** «Te pregunta para mejorar» (0.13.0): una vez al día revisa sus chats y te pregunta lo que no sabe. */
    ask: boolean;
    /** «Ordena lo que sabe» (0.14.0): una vez al día revisa todo lo que sabe y te propone arreglar lo que choca o se repite. */
    organize: boolean;
}

export const POLICY_KEYS = ['shipping', 'returns', 'payment_methods', 'hours', 'other'] as const;
export type PolicyKey = (typeof POLICY_KEYS)[number];

export interface AgentSettings {
    enabled: boolean;
    default_mode: AgentMode;
    /** Los temas y las políticas se editan en «Lo que sabe» (la ficha del negocio); aquí solo se leen. */
    scope: string | null;
    tone: string | null;
    /** Nombre con el que se presenta (0.6.0); vacío: «del equipo de …». */
    persona_name: string | null;
    policies: Record<PolicyKey, string>;
    /**
     * Cuándo pasa el chat a tu equipo (0.8.0): la IA lo decide leyendo la conversación. Las palabras y la intención son
     * opcionales y siempre lo pasan; `on_sale` y `on_booking`, cuando el cliente decide comprar o agenda una cita.
     */
    handoff_rules: {
        keywords: string[];
        intents: string[];
        on_sale: boolean;
        on_booking: boolean;
        /** Te avisa cuando el cliente concreta algo (decide comprar, deja los datos, pide que lo llamen) y sigue atendiendo (0.14.0). */
        notify_sale: boolean;
        /** Si no pudo escuchar una nota de voz ni ver una foto o un PDF (0.16.0): le pide al cliente que lo escriba o te pasa el chat. */
        unreadable_media?: 'ask' | 'handoff';
        /** Cuando no sabe algo (0.87.0): se lo pregunta a tu equipo y sigue atendiendo (de fábrica), o te pasa el chat. */
        unknown_answer?: 'ask_team' | 'handoff';
        /** Minutos de tu horario que espera esa respuesta antes de pasar el chat (0.87.0): uno de `TEAM_WAITS`. */
        team_wait_minutes?: number;
    };
    /** Cuándo y a quién responde (0.8.0). */
    attention: AgentAttention;
    /** El estudio (0.10.0). */
    personality: AgentPersonality;
    avatar: string | null;
    instructions: string | null;
    /** Las instrucciones por secciones (0.17.0): título, texto y cuándo aplica; las de antes llegan como la primera. */
    instruction_sections?: InstructionSection[];
    /** `actions` (0.22.0): la habilidad que prende o apaga todas las acciones propias (`action_<clave>`). */
    skills: Record<AgentSkill, boolean> & { actions?: boolean };
    follow_up: AgentFollowUp;
    /** Cómo aprende y si recuerda (0.12.0). */
    learning: AgentLearning;
    discount_rules: { enabled: boolean; coupon_code: string | null; min_subtotal: number | string | null; description: string | null };
    max_steps: number;
    /** La revisión de una persona en temas delicados (0.22.0, `reviewer.ts`); un hub de antes no la manda. */
    review?: ReviewSettings;
    /** Lo que ordena en el chat (0.24.0, `organize.ts`): etiquetas, campos del contacto, notas y cerrar; un hub de antes no lo manda. */
    organize?: OrganizeSettings;
    /** Lo que puede cobrar (0.80.0, `charges.ts`): la lista del negocio con sus valores; un hub de antes no lo manda. */
    charges?: ChargeSettings;
    /** Cómo atiende los correos (0.96.0, `mail.ts`), aparte de los chats; un hub de antes no lo manda. */
    mail?: MailRules;
    updated_at?: string | null;
}

/** Qué hace con un correo: nada, deja el borrador para que alguien lo mande o contesta. */
export type MailMode = 'off' | 'assist' | 'auto';

export interface MailExample {
    id: string;
    mail: string;
    reply: string;
}

/** Cómo atiende los correos (`AgentMail` del hub). `addresses`: solo las direcciones (`cha_…`) que hacen algo distinto de las demás. */
export interface MailRules {
    mode: MailMode;
    addresses: Record<string, MailMode>;
    tone: string | null;
    length: 'short' | 'normal' | 'detailed';
    emojis: 'none' | 'few' | 'some';
    greeting: string | null;
    closing: string | null;
    examples: MailExample[];
}

/** Una dirección que recibe correos. */
export interface AgentMailbox {
    id: string;
    name: string;
    address: string;
}

export interface ChargeItem {
    /** El nombre corto con el que la IA lo elige; lo pone el hub al guardar uno nuevo. */
    key: string | null;
    concept: string;
    amount: string;
    kind: 'payment' | 'deposit';
    when: string | null;
}

/** Lo que el agente puede cobrar (`AgentCharges` del hub). `currency`: en la que se escribieron los valores. */
export interface ChargeSettings {
    enabled: boolean;
    currency: string | null;
    per_person: number;
    per_day: number;
    items: ChargeItem[];
}

/**
 * Ordenar el chat (0.24.0, `ChatOrganizing` del hub): etiquetas de una lista con cuándo ponerlas, los campos del contacto
 * que la IA puede llenar, una nota interna y cerrar cuando cumplió su objetivo. Todo apagado de fábrica.
 */
export interface OrganizeSettings {
    labels: { enabled: boolean; list: { name: string; when: string }[] };
    fields: { enabled: boolean };
    notes: { enabled: boolean; when: string | null };
    close: { enabled: boolean; when: string | null };
    /** Pasar al lead a una etapa siguiente del embudo cuando el chat lo muestra (0.46.0); un hub de antes no lo manda. */
    stage: { enabled: boolean };
}

/** Lo que el agente ordenó (o habría ordenado en «Pruébalo») en un turno: `validation.organize`. */
export type OrganizeOp =
    | { kind: 'label'; label?: string; labels?: string[] }
    | { kind: 'field'; key: string; label?: string; value?: string | number | boolean; result?: string }
    | { kind: 'note'; text?: string }
    /** `result` (0.88.0): cómo terminó, con el nombre que le puso el negocio. */
    | { kind: 'close'; reason?: string; result?: string; skipped?: 'not_replied' | 'waiting_choice' | 'already_closed' | 'not_ai' | 'waiting_team' | 'waiting_order' }
    | { kind: 'stage'; from: string; to: string; label?: string; reason?: string; skipped?: 'moved' | 'no_lead' };

/** Lo que se guarda desde «Configurar»: sin los temas ni las políticas (son de la ficha, en «Lo que sabe»). */
export type SettingsPayload = Omit<AgentSettings, 'scope' | 'policies' | 'updated_at' | 'instructions'> & { instructions?: string | null };

export interface AgentSettingsResponse {
    /** En el estudio, el borrador (`?view=draft`); en la bandeja, lo publicado. */
    settings: AgentSettings;
    /** Cómo atiende hoy, aunque haya cambios sin publicar (0.77.0). */
    live?: { attention: AgentAttention };
    ai_available: boolean;
    /** Por qué no está disponible (0.26.1): null o ausente si lo está. */
    ai_unavailable?: AiUnavailable | null;
    store_connected: boolean;
    can_manage: boolean;
    /** Las cuentas activas que conversan (whatsapp, messenger, instagram, web y email si hay un buzón): dónde responde. */
    channels?: string[];
    /** Las direcciones que reciben correos (0.96.0). */
    mailboxes?: AgentMailbox[];
    /** El único horario de Tu negocio, un horario por día (0.34.0, `features/settings/hours.ts`); null si no lo han definido. */
    business_hours?: BusinessHours | null;
    /** Servicios: preguntas de calificación de Leads y servicios de la agenda que puede ofrecer en el chat. */
    services?: { qualification: { sets: number; active: number }; booking: { module: boolean; services: number; packages?: string[] } };
    /** Lo que falta publicar (0.17.0). */
    draft?: DraftSummary;
    /** Para conectar Claude o ChatGPT (0.90.0): la dirección y si el plan lo incluye. */
    mcp?: { url: string; in_plan: boolean };
}

/**
 * `skipped`: un seguimiento que no hacía falta (0.10.0). `superseded`: la persona escribió otra vez mientras la IA
 * preparaba la respuesta y no se envió; el turno del mensaje nuevo contestó todo junto (0.12.0). También si alguien del equipo
 * se encargó antes de que la IA respondiera (0.84.0, motivo `team_first`). `transferred`: pasó el chat a otro agente (0.23.0).
 */
export type TurnStatus = 'replied' | 'suggested' | 'handoff' | 'transferred' | 'blocked' | 'failed' | 'skipped' | 'superseded' | 'awaiting_approval';

/** El desempeño del agente en el estudio (0.10.0, `GET agent/performance`). */
export interface AgentPerformance {
    days: number;
    conversations: number;
    /** 0.94.0: los que terminaron en un caso. Van aparte: ni en `resolved_alone` ni en contra, y `resolved_rate` es sobre los demás. */
    ended_in_case?: number;
    resolved_alone: number;
    resolved_rate: number | null;
    handoffs: number;
    handoff_reasons: { reason: string; count: number }[];
    replies: number;
    suggestions: number;
    failed: number;
    follow_ups: number;
    /** 0.73.0: si está prendido, lo que logró y, apagado, cuántos chats esperan a un cliente que no volvió a escribir. */
    follow_up?: { enabled: boolean; waiting: number | null; results: FollowUpResults | null };
    sales: { orders: number; revenue: string; currency: string };
    avg_latency_ms: number | null;
    /** Solo para quien administra la bandeja. */
    cost_usd: number | null;
    flagged: number;
    /**
     * Las marcas de la revisión de turnos (0.10.0) y, desde la 0.22.0, las respuestas que pidieron la aprobación de una
     * persona: pedidas, aprobadas sin cambios, editadas, descartadas, vencidas y la mediana de minutos hasta aprobar.
     */
    reviews: {
        ok: number;
        wrong: number;
        needs_fix: number;
        requested?: number;
        approved?: number;
        edited?: number;
        discarded?: number;
        expired?: number;
        median_minutes?: number | null;
    };
    gaps_open: number;
    /** 0.87.0: las acciones que fallan porque el sistema del negocio no contesta bien. */
    actions_failing?: number;
    daily: { date: string; replied: number; handoffs: number }[];
    /** Lo que aprendió del equipo (0.12.0): lecciones en uso, por aprobar y aprendidas en el periodo; preguntas que te hizo y esperan respuesta (0.13.0). */
    learning?: { active: number; pending: number; learned: number; questions?: number };
    /** Lo que le preguntó al equipo (0.87.0): cuántas, contestadas, la mediana en contestar y los chats en los que dio la respuesta sin pasarlos. */
    team_questions?: { asked: number; answered: number; median_minutes: number | null; kept: number };
    /** Los procedimientos que más usó en el periodo, con sus chats, traspasos y ventas (0.17.0). */
    procedures?: { key: string; name: string; chats: number; handoffs: number; orders: number; revenue: string }[];
    /** El periodo anterior del mismo largo, con las mismas reglas (0.32.0, C5): para comparar cada cifra. */
    previous?: AgentPeriodFigures;
}

/** Las cifras que se comparan con el periodo anterior (0.32.0, C5). */
export interface AgentPeriodFigures {
    conversations: number;
    resolved_alone: number;
    resolved_rate: number | null;
    handoffs: number;
    sales: { orders: number; revenue: string };
}

/**
 * «Lo de hoy» arriba del estudio (0.32.0, C5; `GET agent/today`): los chats que atendió la IA hoy, los que esperan a
 * una persona (el número de «Por atender» de la bandeja), lo que vendió la IA hoy y si es la primera vez del agente
 * (nunca se ha prendido o no sabe nada del negocio).
 */
export interface AgentToday {
    since: string;
    attending: number;
    waiting: number;
    sold: { revenue: string; orders: number; currency: string };
    first_time: boolean;
}

/* ---- El revisor en temas delicados (0.22.0) ---- */

/** Los temas de fábrica: una queja, un reembolso, un tema legal o de salud. */
export const REVIEW_TOPICS = ['complaint', 'refund', 'legal', 'health'] as const;
export type ReviewTopic = (typeof REVIEW_TOPICS)[number];

export interface ReviewSettings {
    enabled: boolean;
    topics: Record<ReviewTopic, boolean>;
    custom: { key: string; title: string; description: string }[];
    timeout_minutes: number;
    on_timeout: 'handoff' | 'send';
    hold_message: boolean;
    hold_text: string;
}

/* ---- El agente ordena lo que sabe (0.14.0, `GET agent/proposals`) ---- */

/**
 * `conflict`: dos cosas dicen algo distinto; `duplicate`: lo mismo dos veces; `move`: está en el lugar equivocado;
 * `clarify`: algo confuso; `taught` (0.38.0): lo que alguien del equipo le enseñó en «Entrenar» y espera aprobación;
 * `page` (0.78.0): una página web cambió un precio o una política y el agente la releyó solo (es un aviso, no hay qué aplicar);
 * `hidden_order` (0.87.0): una fuente trae un texto que intenta darle órdenes al agente (otro aviso: él no le hace caso).
 */
export const PROPOSAL_KINDS = ['conflict', 'duplicate', 'move', 'clarify', 'taught', 'page', 'hidden_order'] as const;
export type ProposalKind = (typeof PROPOSAL_KINDS)[number];

/** De dónde salió un texto que intenta darle órdenes al agente (0.87.0): una página, un archivo, un producto, una reseña, un sistema… */
export interface HiddenOrderSource {
    type: 'page' | 'file' | 'product' | 'question' | 'review' | 'system' | 'store';
    /** `kns_…` en una página o un archivo; la clave de la acción en un sistema. */
    ref: string;
    name: string;
    url: string | null;
    /** Lo que dice, recortado y sin datos personales. */
    text: string;
}
export type ProposalStatus = 'pending' | 'applied' | 'dismissed' | 'stale';

/** Dónde vive cada cosa que sabe: la ficha, una pregunta frecuente, un texto, un documento, una regla o las instrucciones. */
export type KnowledgeItemType = 'profile' | 'faq' | 'text' | 'doc' | 'rule' | 'instructions' | 'procedure' | 'other';

export interface ProposalChange {
    op: 'edit' | 'delete' | 'create';
    ref: string | null;
    type: KnowledgeItemType;
    label: string;
    question: string | null;
    /** Cómo está hoy (null si se agrega). */
    before: string | null;
    /** Cómo quedaría (null si se quita). */
    after: string | null;
}

export interface ProposalOption {
    label: string;
    note: string | null;
    changes: ProposalChange[];
}

export interface AgentProposal {
    id: string;
    kind: ProposalKind;
    impact: 'high' | 'medium' | 'low';
    title: string;
    summary: string;
    /** Lo que necesita que le digas (en un choque: ¿cuál es lo correcto?). */
    question: string | null;
    options: ProposalOption[];
    /** Lo que encontró: cada cosa con su texto de hoy. */
    items: { ref: string; type: KnowledgeItemType; label: string; question: string | null; text: string | null; exists: boolean }[];
    /** Solo en `hidden_order` (0.87.0). */
    source?: HiddenOrderSource | null;
    status: ProposalStatus;
    chosen: number | null;
    /** `training`: lo mandó alguien desde «Entrenar» (0.38.0). */
    origin: 'ai' | 'rules' | 'training' | 'mcp';
    created_at: string | null;
    resolved_at: string | null;
}

export interface ProposalsResponse {
    organize: boolean;
    reviewing: boolean;
    last_review_at: string | null;
    /** Cambió algo de lo que sabe desde la última revisión. */
    changed_since_review: boolean;
    max_pending: number;
    counts: Record<ProposalStatus, number>;
    pending_by_kind: Record<ProposalKind, number>;
    data: AgentProposal[];
}

/** Antes de enseñarle algo: con qué choca o qué repite (`POST agent/knowledge/check`). */
export interface KnowledgeConflict {
    ref: string;
    type: KnowledgeItemType;
    label: string;
    text: string;
    relation: 'conflict' | 'duplicate';
    reason: string;
    /** Se puede reemplazar desde aquí (preguntas frecuentes, textos y reglas; la ficha y las instrucciones se cambian a mano). */
    replaceable: boolean;
}

/** Una lección del agente (0.12.0, `GET agent/lessons`). */
export type LessonStatus = 'active' | 'pending' | 'dismissed';
export type LessonSource = 'correction' | 'team_reply' | 'edited' | 'manual' | 'question' | 'review' | 'training';

export interface AgentLesson {
    id: string;
    lesson: string;
    /** `behavior`: cómo responder; `fact`: un dato del negocio (con cifras, siempre se aprueba). */
    kind: 'behavior' | 'fact';
    status: LessonStatus;
    source: LessonSource;
    /** Cuántas veces lo volvió a aprender. */
    times: number;
    /** Lo que escribió el cliente, lo que propuso la IA y lo que respondió el equipo (solo quien administra la bandeja). */
    example: { customer?: string; ai?: string; team?: string } | null;
    conversation_id: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface LessonsResponse {
    learning: AgentLearning;
    max_active: number;
    counts: Record<LessonStatus, number>;
    data: AgentLesson[];
}

/** Lo que el agente te pregunta para mejorar (0.13.0, `GET agent/questions`). */
export type QuestionStatus = 'pending' | 'answered' | 'dismissed';
export const QUESTION_SAVE_AS = ['faq', 'lesson', 'profile', 'handoff'] as const;
export type QuestionSaveAs = (typeof QUESTION_SAVE_AS)[number];

export interface AgentQuestion {
    id: string;
    question: string;
    /** El nombre corto del asunto (0.89.0), que completa «no sabe…»: «tus tiempos de entrega». */
    theme: string | null;
    /** En cuántos chats de los últimos 30 días se quedó sin saberlo (0.89.0), con la misma cifra de «Lo que más te frena»; 0 si son muy pocos. */
    chats: number;
    /** `unknown`: no lo sabe; `confirm`: quiere confirmarlo; `behavior`: cómo actuar; `profile`: falta en la ficha. */
    kind: 'unknown' | 'confirm' | 'behavior' | 'profile';
    /** Dónde sugiere guardar la respuesta: `faq`, `lesson` o `profile:<parte>`. */
    target: string;
    status: QuestionStatus;
    /** Por qué lo pregunta (lo que vio). */
    why: string | null;
    /** La pregunta del cliente, como quedaría en las preguntas frecuentes. */
    situation: string | null;
    /** Cómo lo preguntaron los clientes (sin sus datos). */
    examples: string[];
    /** Lo que respondió tu equipo (si respondió). */
    team: string | null;
    /** Lo que respondió tu equipo en esos chats, con las veces que lo dijo (0.89.0). */
    replies: { text: string; times: number }[];
    /** Dijo cosas distintas: no se propone ninguna. */
    differ: boolean;
    /** La respuesta que propone con lo que respondió tu equipo. */
    proposed_answer: string | null;
    answer: string | null;
    saved_as: QuestionSaveAs | null;
    result_id: string | null;
    /** Cuántas veces lo preguntaron. */
    asks: number;
    /** `setup`: la dejó la configuración o el oficio (0.89.0); su respuesta no sale de lo que respondió el equipo. `friction`: la hizo «Lo que más te frena». */
    origin: 'ai' | 'rules' | 'setup' | 'friction';
    created_at: string | null;
    answered_at: string | null;
}

export interface QuestionsResponse {
    ask: boolean;
    max_pending: number;
    last_review_at: string | null;
    counts: Record<QuestionStatus, number>;
    data: AgentQuestion[];
}

export interface ToolCall {
    name: string;
    input: Record<string, unknown>;
    output: string | null;
    error: string | null;
}

export interface TurnRow {
    id: string;
    created_at: string | null;
    mode: 'assist' | 'auto';
    status: TurnStatus;
    is_test: boolean;
    handoff_reason: string | null;
    flagged: boolean;
    review_status: 'ok' | 'wrong' | 'needs_fix' | null;
    conversation_id: string | null;
    contact_name: string | null;
    tools: string[];
    validation_ok: boolean;
    has_cart: boolean;
    latency_ms: number | null;
}

export interface TurnDetail extends TurnRow {
    suggestion: string | null;
    tool_calls: ToolCall[];
    validation: {
        ok?: boolean;
        attempts?: { ok: boolean; unknown: string[]; needs_lookup: boolean }[];
        error?: string;
        /** Lo que contestó Anthropic (`AiProviderError`, 0.5.1): auth, billing, model, schema… */
        error_code?: string | null;
        /** El detalle técnico, solo para el administrador de la plataforma. */
        error_detail?: string | null;
        sources?: { id: string; title: string }[];
        /** Los archivos que eligió (0.87.0): `sent` salió, `pending` espera o es una prueba, `skipped` y `failed` no salieron. */
        files?: { source: string; name: string; status: string }[];
        /** Esta respuesta esperaría la aprobación de una persona (0.22.0): el tema y, si es propio, su título. */
        review?: { topic: string; title?: string | null } | null;
        /** «Pruébalo» (0.87.0): lo que no sabe y en un chat real le preguntaría al equipo; con `kind: 'approval'` (0.90.0), lo que le pediría permiso para hacer. */
        ask_team?: { question: string; context?: string | null; options?: string[]; when?: string | null; kind?: 'approval' }[];
    } | null;
    tokens_in: number;
    tokens_out: number;
    /** Lo que preguntó el cliente y lo que respondió el agente (para «Corregir y enseñar», 0.10.0). */
    customer_text?: string | null;
    reply_text?: string | null;
    /** La pregunta frecuente que se creó al corregirlo. */
    taught_source?: string | null;
    /** La lección que se creó al corregirlo (0.12.0). */
    taught_lesson?: string | null;
}

export interface ReviewSummary {
    turns: number;
    replied: number;
    suggested: number;
    handoff: number;
    blocked: number;
    failed: number;
    conversations: number;
    handoff_rate: number | null;
    flagged: number;
    orders: number;
    revenue: string;
    currency: string;
    days: number;
}

export interface ReviewResponse {
    summary: ReviewSummary;
    data: TurnRow[];
    meta: { page: number; last_page: number; total: number };
}

export type ReviewFilter = 'all' | 'flagged' | 'handoff' | 'replied' | 'suggested' | 'test';

export interface ChatMessage {
    role: 'user' | 'assistant';
    content: string;
}

export interface SandboxResult {
    id: string;
    status: TurnStatus;
    reply: string | null;
    handoff_reason: string | null;
    /** Lo que la IA le dejaría a tu equipo si pasara el chat (0.8.0). */
    handoff_summary?: string | null;
    /** Le avisaría a tu equipo sin soltar el chat (0.14.0): `sale`, `order_details`, `callback` u `other`. */
    team_notified?: string | null;
    flagged: boolean;
    tool_calls: ToolCall[];
    validation: TurnDetail['validation'];
    /** Las fuentes de la biblioteca que leyó esta respuesta («Lo que sabe», 0.5.0). */
    sources?: { id: string; title: string }[];
    /** Los archivos que le mandaría al cliente (0.87.0); en la prueba no sale nada. */
    files?: { id: string; name: string }[];
    /** Por qué no respondió (status `failed`, 0.5.1): el mensaje para quien lo ve y, al administrador, el detalle. */
    error?: AiFailure | null;
    /** Cuánto tardó la respuesta (0.6.0). */
    latency_ms?: number | null;
    /** Tokens y costo de la respuesta: solo para el administrador de la plataforma (0.6.0). */
    usage?: { tokens_in: number; tokens_out: number; tokens_cached: number; cost_usd: number | null } | null;
    /** Los procedimientos que siguió en esta respuesta (0.17.0). */
    procedures?: { id: string; key: string; name: string }[];
    /** Con qué se probó: el borrador o lo publicado (0.17.0). */
    config?: 'draft' | 'published';
    /** Varios agentes (0.23.0): quién respondió, por qué regla lo tomó (con «Según las reglas») y los traspasos. */
    agent?: { key: string; name: string; avatar: string | null } | null;
    routed?: { rule: number | null; topic: string | null } | null;
    transfers?: { from: string; to: string; reason: string | null }[];
    /** Lo que habría ordenado en el chat (0.24.0): etiquetas, campos, nota y cierre; en la prueba no se aplica. */
    organize?: OrganizeOp[];
    /** La firma del negocio (0.96.0): solo al probar un correo. */
    signature?: string | null;
}

/** `AiFailureMessage::for` del hub. */
export interface AiFailure {
    reason: string;
    code: string | null;
    message: string;
    detail: string | null;
    /** Dónde se arregla: los ajustes de la IA de la plataforma o el plan. */
    fix: 'platform_ai' | 'plan' | 'own_ai' | null;
}
