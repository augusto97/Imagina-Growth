import type { FxMeta } from '@/components/ui/fx-note';
import type { CostMeta } from '@/features/analytics/cost';
import type { NeedRule } from '@/features/campaigns/coupon-need/need';
import type { ReplySalesResult, SalesSum } from '@/features/campaigns/money';
import type { WaNumber } from '@/features/templates/wa/api';
/* Formas de la API de flujos (hub/app/Domain/Flows/Http, modulos.md M09). */

export type FlowStatus = 'draft' | 'active' | 'paused' | 'archived';

export interface Filter {
    prop: string;
    operator: string;
    value?: string | number | (string | number)[] | null;
}

export type WatchUnit = 'minutes' | 'hours' | 'days';

/** Lo propio de cada momento: en qué canales, equipos, servicios, etapas o tipos (vacío: todos) y si cuenta los de contraentrega (`cod`). */
export type WatchSettings = Record<string, string[] | boolean>;

export type Trigger =
    | { type: 'event'; event: string | null; filters: Filter[] }
    | { type: 'segment'; segment_id: string | null; on: 'entered' | 'exited'; filters?: Filter[] }
    | { type: 'date'; attribute: string | null; offset_days: number; hour: number }
    | { type: 'threshold'; metric: string | null; operator: string; value: number | null }
    /** «Cuando algo no pasa» (0.93.0): qué no pasa, cuánto tiempo y lo propio de cada momento (`WatchOption`). `dropped`: lo que quedó mirando todo al copiarla. */
    | { type: 'watch'; moment: string | null; for: { value: number | null; unit: WatchUnit }; business_hours: boolean; settings: WatchSettings; dropped?: string[] }
    /** «Si el cliente dice…» (0.93.0): la idea, con las palabras del negocio. */
    | { type: 'says'; phrase: string }
    | { type: 'manual' }
    | { type: 'webhook' }
    | { type: null };

export interface Goal {
    event: string;
    filters?: Filter[];
}

export interface ReentryPolicy {
    mode: 'once' | 'every_days' | 'always';
    days?: number;
}

export interface GraphNode {
    id: string;
    type: string;
    config: Record<string, unknown>;
    position?: { x: number; y: number };
}

export interface GraphEdge {
    from: string;
    to: string;
    branch?: string | null;
}

export interface Graph {
    nodes: GraphNode[];
    edges: GraphEdge[];
}

export interface FlowStats {
    entered: number;
    live: number;
    converted: number;
    /** En «Cuando algo no pasa» (0.93.0), cuántas veces terminó antes porque ya no hacía falta. */
    not_needed?: number;
}

/** El resultado del mes de una automatización (GET flows, FlowListResults). */
export interface FlowMonthResult {
    /** Dinero generado este mes (MoneyGenerated, cada venta una sola vez). */
    revenue: string;
    orders: number;
    /** Cuántos lograron la meta este mes (compraron, agendaron, avanzaron…), sin el grupo de control. */
    conversions: number;
    messages: number;
    /**
     * El recorrido del mes en personas (0.34.0 M8): entraron (sin el grupo de control ni las pruebas), les llegó al menos
     * un mensaje y lograron la meta. Quien entra dos veces cuenta una.
     */
    entered?: number;
    received?: number;
    converted?: number;
    /** Quiénes respondieron en su chat este mes y lo que se vendió después ahí (M6). */
    replied?: number;
    chat_sales?: SalesSum;
    /** Comparación con el grupo de control de los últimos 90 días. */
    control: {
        treatment_n: number;
        treatment_converted: number;
        holdout_n: number;
        holdout_converted: number;
        /** Al menos 30 en cada grupo. */
        enough: boolean;
        /** Diferencia de tasas (fracción): expuestos − control. */
        difference: number | null;
    };
    /** Personas que entraron cada día de los últimos 30 (0.61.0, la minigráfica de la fila); la posición 0 es la más antigua. */
    daily?: number[];
}

/** Lo mismo del mismo tramo del mes anterior, para comparar (0.61.0). */
export interface FlowPreviousTotals {
    revenue: string;
    orders: number;
    conversions: number;
    messages: number;
    entered: number;
}

export interface FlowListMeta {
    month: { from: string; to: string };
    currency: string;
    control_days: number;
    min_group: number;
    /** El total del mes: el dinero del módulo de automatizaciones (el de Resultados) y las respuestas (M6). */
    totals?: SalesSum &
        ReplySalesResult & {
            /** 0.61.0: metas, mensajes y personas del mes, la minigráfica de todas y el mismo tramo del mes anterior. */
            conversions?: number;
            messages?: number;
            entered?: number;
            daily?: number[];
            /** Null si el negocio casi no existía en ese tramo: no hay con qué comparar. */
            previous?: FlowPreviousTotals | null;
        };
    window_days?: number;
}

export interface FlowSummary {
    id: string;
    name: string;
    description: string | null;
    status: FlowStatus;
    template_key: string | null;
    trigger: Trigger;
    goal: Goal | null;
    holdout_pct: number;
    has_published: boolean;
    activated_at: string | null;
    /** Espera que Meta apruebe sus textos de WhatsApp para activarse sola; `reason`, si Meta rechazó uno. */
    waiting?: { since: string; reason: string | null } | null;
    updated_at: string | null;
    stats: FlowStats;
    /** Solo en la lista. */
    month?: FlowMonthResult | null;
    /** La estrategia que la usa (si viene de la biblioteca). */
    strategy?: string | null;
    /** Solo en la lista (0.61.0): los canales de sus envíos y cuántos pasos tiene (sin el disparador). */
    channels?: ('whatsapp' | 'email' | 'sms' | 'push' | 'chat')[];
    /** Los canales que le faltan por conectar a una sin activar (0.84.0), en el detalle. */
    missing_channels?: ('whatsapp' | 'email' | 'sms' | 'messenger' | 'instagram')[];
    /** Cómo está la activa (0.89.0): funcionando, por revisar, sin enviar o esperando, con la causa y dónde se arregla; null si no está activa. */
    health?: FlowHealth | null;
    steps?: number;
}

export type FlowHealthState = 'working' | 'review' | 'stopped' | 'waiting';

/** El estado de una activa (`FlowHealth`, docs/diseno/se-mantiene-solo.md §3.1). Los textos llegan escritos: dicen lo que se comprobó. */
export interface FlowHealth {
    state: FlowHealthState;
    /** Qué pasa; null si todo va bien. */
    cause: string | null;
    message: string;
    /** Qué revisar. */
    hint: string | null;
    /** El botón que lleva a donde se arregla; el camino es dentro del negocio, sin `/w/ws_…/`. */
    action: { label: string; path: string } | null;
    since: string | null;
    /** Las condiciones del comienzo que nadie cumplió, por su lugar en la lista. */
    failing: number[];
    /** Dejó de correr por algo que puede ser normal: se ofrece «Es normal». */
    can_accept: boolean;
}

export type SuggestionStatus = 'open' | 'drafted' | 'waiting' | 'applied' | 'dismissed' | 'expired' | 'reverted';

/** Aplicar, «Ver y ajustar», «No, gracias», volver a como estaba, dejar el asunto nuevo o «Entendido». */
export type SuggestionDecision = 'apply' | 'draft' | 'dismiss' | 'revert' | 'keep' | 'close';

/** La mejora de la semana (0.89.0, docs/diseno/se-mantiene-solo.md §4). Los textos llegan escritos, con cifras que salen de los datos. */
export interface FlowSuggestion {
    id: string;
    rule: string;
    status: SuggestionStatus;
    flow: { id: string; name: string };
    title: string;
    why: string;
    change: string;
}

/** Una que ya se decidió y tiene algo que contar: cómo le fue, que espera a Meta, que está en el borrador o que ya no aplica. */
export interface SuggestionNote {
    id: string;
    status: SuggestionStatus;
    flow: { id: string; name: string };
    title: string;
    verdict: 'better' | 'same' | 'worse' | 'told' | 'few' | 'problem' | null;
    text: string;
    advice: string | null;
    span: string | null;
    actions: ('revert' | 'keep' | 'dismiss')[];
}

export interface SuggestionOverview {
    suggestion: FlowSuggestion | null;
    notes: SuggestionNote[];
}

/** Un mensaje que la mejora pone o cambia, con datos de ejemplo. */
export interface SuggestionMessage {
    channel: 'whatsapp' | 'email' | 'sms';
    subject: string | null;
    preheader: string | null;
    html: string | null;
    text: string;
    footer: string | null;
    buttons: { text: string; url: boolean; call: boolean }[];
}

/** El antes y después. Si ya no se puede aplicar, `note` dice por qué y no hay recorridos. */
export interface SuggestionDetail extends FlowSuggestion {
    note: string | null;
    graph: { before: Graph; after: Graph } | null;
    marks?: { added: string[]; changed: string[]; removed: string[] };
    trigger?: Trigger;
    goal?: Goal | null;
    /** Los mensajes que todavía no existen en el negocio, para decir su nombre en el recorrido. */
    templates?: TemplateOption[];
    messages?: Record<string, SuggestionMessage>;
    subjects?: { before: string; after: string } | null;
    /** Lo que cobraría Meta por los WhatsApp nuevos; null si no cobra. */
    cost?: { people: number; unit: { usd: number; local: number | null }; month: { usd: number; local: number | null }; currency: string; fx: FxMeta | null } | null;
    /** Meta tiene que aprobar un mensaje antes. */
    approval?: string | null;
}

export interface FlowVersionRef {
    id: string;
    version: number;
    published_at: string | null;
}

/**
 * Algo que se puede esperar «Cuando algo no pasa» (0.93.0, `WatchedMoment`). `direction`: lleva ese tiempo (`after`) o falta ese tiempo
 * (`before`). `min` y `max` en segundos. `available`: este negocio lo puede usar (sin agenda no hay citas). Sus palabras: `flows.watch.<key>`.
 */
export interface WatchOption {
    key: string;
    subject: string;
    direction: 'after' | 'before';
    units: WatchUnit[];
    min: number;
    max: number;
    default: { value: number; unit: WatchUnit };
    /** Se puede contar solo el tiempo en que el negocio está abierto. */
    business_hours: boolean;
    data: string[];
    /** El evento con la misma forma que lo que trae: con él se ofrecen sus condiciones. */
    like: string | null;
    available: boolean;
    /** Lo que se puede elegir en cada ajuste; sin nada que elegir, la frase no lo pregunta. */
    choices?: Record<string, { value: string; label: string }[]>;
    /** Lo que la app ya hace sola con lo mismo («Cerrar los chats quietos»…) y dónde se cambia; el camino es dentro del negocio. */
    alongside?: { text: string; action: string | null; path: string | null }[];
    /** Las otras automatizaciones activas que empiezan por lo mismo. */
    flows?: { id: string; name: string }[];
}

/** Lo que se le puede hacer al chat (0.93.0): `outcome_mode`, si al cerrar se pregunta cómo terminó; `promo_waits`, las horas que espera una promoción a quien está chateando. */
export interface FlowChatOptions {
    teams: { id: string; name: string }[];
    outcomes: { key: string; name: string; color: string }[];
    outcome_mode: string;
    ai: boolean;
    promo_waits: number | null;
}

/**
 * Antes de activar o publicar (0.78.0): quienes quedaron a medias en la pausa, quienes ya cumplen la cifra y, en «Cuando algo no pasa»
 * (0.93.0), cuántos ya están así. Esos últimos no entran salvo que la persona lo pida (`only_new` en false).
 */
export interface FlowEntry {
    waiting: { people: number; since: string | null } | null;
    threshold: { people: number; whatsapp: number; whatsapp_cost: { usd: number; local: number | null; currency: string; fx: FxMeta | null } | null } | null;
    watch?: { already: number; dropped?: string[] } | null;
}

/** Algo que ya está así antes de prenderla (GET flows/{id}/already, 0.93.0): quién es, desde cuándo y dónde se abre. */
export interface AlreadyRow {
    id: string;
    contact: { id: string; name: string } | null;
    since: string;
    /** El pedido, la cotización, el caso o el servicio, con su nombre. */
    what: string | null;
    amount: string | null;
    currency: string | null;
    path: string | null;
}

export interface AlreadyPage {
    data: AlreadyRow[];
    /** `direction`: lleva desde `since` (`after`) o pasa en `since` (`before`). */
    meta: { total: number; page: number; last_page: number; moment: string | null; direction: 'after' | 'before' | null };
}

/** Los ajustes que esperan en el borrador hasta publicar (0.78.0). */
export type PendingSetting = 'trigger' | 'goal' | 'reentry_policy' | 'exclusions';

export interface FlowDetail extends FlowSummary {
    pending?: PendingSetting[];
    /** La huella de lo que se abrió: vuelve al guardar para no escribir encima de lo de otra pestaña (0.78.0). */
    revision?: string;
    reentry_policy: ReentryPolicy;
    exclusions: string[];
    graph: Graph;
    has_draft: boolean;
    draft_version: number | null;
    current_version: FlowVersionRef | null;
    versions: FlowVersionRef[];
    issues: Record<string, string[]>;
    /** Lo único que falta es que Meta apruebe sus mensajes de WhatsApp (0.84.0): se puede activar y queda esperando. */
    waits_for_meta?: boolean;
    webhook: { url: string } | null;
    webhook_secret: string | null;
    migrated?: number;
    activated?: boolean;
    /** Ya la tenía: no se creó otra (0.84.0, revisión M11). */
    existing?: boolean;
}

export interface NodeTypeOption {
    type: string;
    category: 'wait' | 'logic' | 'action' | 'control' | 'trigger';
    phase: number | null;
    branches: (string | null)[] | 'dynamic';
    /** «Aviso del navegador» (`send_push`, 0.57.0): los topes del título y el texto. */
    limits?: { title: number; body: number };
    /** «Aviso del navegador»: a dónde puede llevar (`cart`, `product`, `store`, `url`). */
    links?: string[];
}

export interface TemplateOption {
    id: string;
    name: string;
    channel: 'email' | 'whatsapp' | 'sms';
    category: string;
    library_key: string | null;
    status: string;
    /** Lo que el paso muestra del mensaje (M3): el asunto del correo, el texto con sus variables Liquid y el estado de Meta. */
    subject?: string | null;
    preview?: string | null;
    wa_status?: string | null;
    wa_rejected_reason?: string | null;
    /** Si con el chat abierto puede salir como mensaje del chat (0.94.0); null: todavía no se sabe cómo quedó en Meta. */
    chat_fits?: boolean | null;
    /** De qué habla y qué necesita (0.84.0, `TemplateNeeds`): «carrito», «pedido», «cita»… */
    about?: string[];
    needs?: string[];
}

export interface FlowOptions {
    nodes: NodeTypeOption[];
    events: string[];
    templates: TemplateOption[];
    /** `audience` (0.84.0): para tiendas, para servicios o para los dos (null). */
    segments: { id: string; name: string; is_system: boolean; audience?: 'store' | 'services' | null }[];
    flows: { id: string; name: string }[];
    date_attributes: string[];
    /** Los datos que trae cada inicio (0.84.0, `TriggerData`), por evento y por fecha; los que no están no traen ninguno. */
    event_data?: Record<string, string[]>;
    date_data?: Record<string, string[]>;
    /** Lo normal en la tienda entre la primera y la segunda compra (`measured` = false: 45 días, pocos datos). */
    second_purchase?: { days: number; measured: boolean };
    /** Con qué regla empieza un «Cupón» solo para quien lo necesita (0.94.0, `NeedRule`). */
    coupon_need?: NeedRule;
    threshold_metrics: string[];
    watches?: WatchOption[];
    chat?: FlowChatOptions;
    /** Para asignar, crear tareas y mover la etapa del lead. */
    team?: { id: string; name: string }[];
    lead_stages?: { key: string; label: string; kind: 'open' | 'won' | 'lost'; pipeline: string }[];
    /** Para los filtros en palabras (0.81.0): los embudos y lo que informan las tiendas conectadas. */
    lead_pipelines?: { id: string; name: string }[];
    /** Los motivos por los que se pierde una venta (0.92.0); `off`: ya no se ofrece, pero sigue valiendo donde se eligió. */
    lost_reasons?: { id: string; name: string; off?: boolean }[];
    payment_methods?: { id: string; name: string }[];
    order_statuses?: { id: string; name: string }[];
    /** Los números de WhatsApp oficiales entre los que se puede elegir en el paso (0.77.0); con uno, no se pregunta. */
    whatsapp_numbers?: WaNumber[];
    /** El WhatsApp por el que salen los pasos de WhatsApp y lo que puede (ChannelCapabilities); null sin WhatsApp. */
    whatsapp?: { name: string; provider: string; official: boolean; marketing: boolean; templates: boolean; buttons: boolean; media: boolean } | null;
}

export interface LibraryFlow {
    key: string;
    number: number;
    name: string;
    description: string;
    phase: number;
    available: boolean;
    /** Ruta del módulo que hace esta automatización (Fase 3: reseñas, NPS, avisos). */
    module: string | null;
    trigger: Trigger | null;
    templates: string[];
    missing_templates: string[];
    created_flow_id: string | null;
    steps: number;
    /** Evento que la termina como lograda (compró, agendó…). */
    goal_event: string | null;
    /** Objetivo en la galería (LibraryCatalog::GOALS). */
    goal: LibraryGoal;
    audience: 'store' | 'services' | 'both';
    /** Empieza o termina con lo que manda la tienda (0.95.0): donde los pedidos no llegan, no arrancaría nunca. */
    needs_orders?: boolean;
    /** null = todas las verticales de su tipo de negocio. */
    verticals: string[] | null;
    /** Lugar en «Recomendadas para ti» para la vertical del espacio de trabajo. */
    rank: number | null;
    /** La estrategia que la usa. */
    strategy: string | null;
    /** `push`: el aviso del navegador del «Carrito abandonado» (0.57.0). `chat`: contesta en el chat donde la persona escribió (0.93.0). */
    channels: ('whatsapp' | 'email' | 'sms' | 'push' | 'chat')[];
    messages: number;
    /** El descuento que da a cada persona, en porcentaje (0.84.0); null si no da ninguno. */
    discount: number | null;
    /** La forma del recorrido para la miniatura (0.61.0); null en los que hace su módulo. */
    shape?: FlowShape | null;
    /** Lo que hace falta para que sirva y si el negocio ya lo tiene: las de «Cuando algo no pasa» (0.93.0). */
    needs?: LibraryNeed[];
}

/** Algo que hace falta para que una automatización sirva, dónde se resuelve (`path`, dentro del negocio) y con qué palabras (`action`). */
export interface LibraryNeed {
    text: string;
    ready: boolean;
    action: string;
    path: string;
}

/** Los pasos y las conexiones de un recorrido, sin su configuración (la miniatura de la galería). */
export interface FlowShape {
    nodes: { id: string; type: string; channel?: string }[];
    edges: { from: string; to: string; branch: string | null }[];
}

export type LibraryGoal = 'recover_sales' | 'sell_again' | 'loyalty' | 'capture' | 'reputation' | 'convert_leads' | 'appointments' | 'attention';

export interface LibraryMeta {
    whatsapp_connected: boolean;
    goals: LibraryGoal[];
    vertical: string | null;
    business_type: 'store' | 'services' | 'both';
}

/** Un mensaje del recorrido de un flujo listo, con los datos de ejemplo (GET flows/library/{key}). */
export interface LibraryMessage {
    node_id: string;
    /** `push`: un aviso del navegador; su vista previa sale del paso (título y texto), no de una plantilla. `chat`: la respuesta en el chat (0.93.0). */
    channel: 'whatsapp' | 'email' | 'sms' | 'push' | 'chat';
    template_key: string;
    name: string | null;
    kind: string;
    subject: string | null;
    preheader: string | null;
    text: string | null;
    buttons: string[];
    /** false: una de WhatsApp aprobada que eliges tú (sin texto propio). */
    in_library: boolean;
    /** El mensaje anuncia el cupón de la automatización. */
    coupon: boolean;
}

export interface LibraryFlowPreview {
    key: string;
    number: number;
    name: string;
    description: string;
    module: string | null;
    trigger: Trigger | null;
    goal: Goal | null;
    reentry_policy: ReentryPolicy | null;
    graph: Graph | null;
    messages: LibraryMessage[];
    /** El de la biblioteca (0.84.0), aunque se esté viendo con otro. `removable`: sin él todavía queda algo por enviar. */
    discount: { percent: number; expires_in_days: number; removable: boolean } | null;
    /** false: da un cupón y no hay tienda conectada que lo cree. */
    coupons_available: boolean;
    whatsapp_connected: boolean;
    /** Meta tiene que revisar algún mensaje antes de que empiece. */
    needs_approval: boolean;
    needs?: LibraryNeed[];
}

export interface GroupStats {
    entered: number;
    live: number;
    converted: number;
    finished: number;
    filtered: number;
    /** Terminaron antes porque ya no hacía falta (0.93.0). */
    not_needed?: number;
    rate: number | null;
    revenue: string;
    revenue_per_contact: string | null;
}

export interface Uplift {
    available: boolean;
    reason?: 'no_holdout' | 'small_sample';
    treatment_rate?: number;
    holdout_rate?: number;
    difference?: number;
    ci_low?: number;
    ci_high?: number;
    relative?: number | null;
    significant?: boolean;
    treatment_n?: number;
    holdout_n?: number;
}

export interface NodeStats {
    reached: number;
    outcomes: Record<string, number>;
    converted: number;
    messages: { sent?: number; delivered?: number; opened?: number; clicked?: number; failed?: number };
}

export interface FlowAnalytics {
    summary: {
        entered: number;
        live: number;
        converted: number;
        not_needed?: number;
        conversion_rate: number | null;
        goal_revenue: string;
        attributed_orders: number;
        attributed_revenue: string;
        /** Quiénes respondieron en su chat en el periodo y lo que se vendió después ahí (M6). */
        replied?: number;
        chat_sales?: SalesSum;
        window_days?: number;
        /** Costo estimado de los mensajes del flujo en el periodo y su retorno (F11). */
        cost: number | null;
        cost_usd: number;
        roi: number | null;
        cost_per_sale: number | null;
    };
    cost_meta: CostMeta;
    treatment: GroupStats;
    holdout: GroupStats;
    uplift: Uplift;
    nodes: Record<string, NodeStats>;
}

export interface FlowRunRow {
    id: string;
    contact: { id: string; name: string } | null;
    status: 'active' | 'waiting' | 'completed' | 'exited' | 'failed';
    current_node_id: string | null;
    is_holdout: boolean;
    exit_reason: string | null;
    /** «Si el cliente dice…» (0.93.0): con qué frase entró. Un hub anterior no lo manda. */
    said?: string | null;
    next_run_at: string | null;
    started_at: string;
    ended_at: string | null;
    /** Por qué entró («Llevaba 32 minutos sin respuesta») y, si terminó antes, qué había pasado (0.93.0). Los textos llegan escritos. */
    watch?: { why: string | null; ended: { text: string; at: string | null } | null } | null;
    /** Los pasos que no se hicieron y por qué (0.93.0); `by`, quién se adelantó (`usr_…`). */
    undone?: { node_id: string; reason: string; by: string | null }[];
}

export interface TestStep {
    node_id: string;
    outcome: string;
    details: Record<string, unknown>;
}

export interface TestResult {
    run_id: string;
    status: string;
    steps: TestStep[];
}
