/*
 * Los casos en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2). Lo que manda el hub en `Cases\Queries\CaseList`, `CaseDetail` y `CaseNew`.
 */

export const CASE_KINDS = ['request', 'complaint', 'claim', 'return', 'warranty', 'suggestion'] as const;
export type CaseKind = (typeof CASE_KINDS)[number];

export type CaseStatus = 'received' | 'reviewing' | 'waiting' | 'resolved' | 'cancelled';

/** Cómo va el plazo: ya pasó, es hoy, faltan tres días hábiles o menos, o hay tiempo. null: ya no corre. */
export type CaseTone = 'late' | 'today' | 'soon' | 'ok' | null;

export interface CasePerson {
    id: string;
    name: string | null;
}

export interface CaseRow {
    id: string;
    number: number;
    kind: CaseKind;
    status: CaseStatus;
    waiting_on: 'customer' | 'other' | null;
    /** El día para volver a mirarlo, si espera a otra empresa. */
    check_on: string | null;
    title: string;
    via: 'chat' | 'form' | 'agent' | 'team' | 'api';
    /** `can_open`: su ficha. null: la persona pidió borrar sus datos. */
    contact: (CasePerson & { phone: string | null; can_open: boolean }) | null;
    /** `here`: todavía atiende en el negocio. */
    owner: (CasePerson & { here: boolean }) | null;
    team: { id: string; name: string } | null;
    received_at: string;
    due_at: string;
    /** El último día para responder, en la fecha del negocio. */
    due_on: string;
    tone: CaseTone;
    /** Días hábiles que faltan; en negativo, los que ya pasaron. null si se cerró. */
    left: number | null;
    resolved_at: string | null;
    took: number | null;
    on_time: boolean | null;
    rating: number | null;
    reopened: number;
    /** Lo que nadie del equipo ha visto: `new`, llegó solo (por la página, por el agente o desde otro sistema) y nadie lo ha abierto; `added`, el cliente agregó algo después. */
    news: 'new' | 'added' | null;
    /** El número del pedido. */
    order: string | null;
    /** El pedido o la factura que escribió, si no se encontró. */
    reference: string | null;
    steps: { done: number; total: number } | null;
}

/**
 * Para la franja del chat, el perfil y «ya tiene uno abierto». `id` null: lo lleva otra persona y no se puede abrir; solo se sabe su número, en qué
 * va, su fecha y quién lo tiene.
 */
export type CaseBrief = Omit<CaseRow, 'id'> & { id: string | null; reopen_until: string | null };

export interface CaseFile {
    id: string;
    name: string;
    mime: string;
    size: number;
    image: boolean;
    /** Lo mandó el cliente. */
    theirs: boolean;
}

/** Por dónde le salió al cliente y si le llegó. */
export interface CaseSent {
    via: string;
    state: 'waiting' | 'page' | 'sent' | 'delivered' | 'read' | 'failed';
    problem: string | null;
}

interface Responsible {
    owner: string | null;
    team: string | null;
}

interface EventBase {
    id: string;
    actor: 'team' | 'customer' | 'agent' | 'app';
    by: string | null;
    mine: boolean;
    /** El cliente lo ve en su página. */
    visible: boolean;
    at: string;
    body: string | null;
    files: CaseFile[];
    sent: CaseSent | null;
}

export type CaseEvent = EventBase &
    (
        | { kind: 'opened' | 'reviewing' | 'note' | 'told' | 'added' | 'reopened' | 'cancelled' }
        | { kind: 'assigned'; from: Responsible; to: Responsible }
        | { kind: 'edited'; fields: string[]; kinds: [CaseKind, CaseKind] | null }
        | { kind: 'waiting'; on: 'customer' | 'other' | null; check_on: string | null }
        | { kind: 'extended'; from: string | null; until: string }
        | { kind: 'step'; done: boolean }
        | { kind: 'resolved'; on_time: boolean | null; took: number | null }
        | { kind: 'rated'; rating: number | null }
    );

export interface CaseStep {
    key: string;
    label: string;
    done_at: string | null;
    by: string | null;
}

export type CaseVia = 'chat' | 'whatsapp' | 'template' | 'email' | 'page';

/** Qué falta para poder escribirle por algo mejor que su página. */
export type CaseMissing = 'known' | 'template' | 'email_account' | 'address' | 'blocked';

/** Por dónde le va a llegar lo que se le escriba, para decirlo antes de mandarlo. */
export interface CaseRoute {
    via: CaseVia;
    channel: string | null;
    account: string | null;
    /** Estaba en el chat de la página y ya se fue: lo ve cuando vuelva. */
    away: boolean;
    missing: CaseMissing[];
    /** El correo que escribió al abrirlo, si no es el de su ficha. */
    to: string | null;
}

export type CaseAbout =
    | { type: 'order'; id: string; number: string; status: string; total: string; currency: string; at: string | null }
    | { type: 'appointment'; id: string; service: string; status: string; at: string };

export interface CaseLimits {
    files: number;
    fileMb: number;
    totalMb: number;
    types: string[];
}

export interface CaseDetail extends CaseRow {
    subject: string | null;
    what: string;
    /** Lo escribió la persona en el formulario: eso no se cambia. */
    theirs: boolean;
    /** Lo lee en la página de su caso: lo escribió, o se lo confirmó al agente (0.93.0). */
    reads: boolean;
    by: string | null;
    /** false: nadie comprobó que quien lo escribió sea esa persona. */
    known: boolean;
    sender: { name: string | null; email: string | null; phone: string | null } | null;
    email: string | null;
    days: number;
    first_due_on: string | null;
    checklist: CaseStep[];
    answer: string | null;
    cancel_reason: string | null;
    cancelled_at: string | null;
    reopen_until: string | null;
    about: CaseAbout | null;
    /** De cuál viene. `id` null: no lo puede abrir. */
    parent: { id: string | null; number: number } | null;
    /** Los que se abrieron después por lo mismo. */
    next: { id: string | null; number: number }[];
    conversation_id: string | null;
    history: CaseEvent[];
    /** El último paso que se vio: lo que se manda después para no pisar a nadie. */
    version: string | null;
    news_at: string | null;
    route: CaseRoute | null;
    link: string | null;
    /** Lo que dice la ficha del agente sobre cambios y devoluciones. */
    policy: string | null;
    limits: CaseLimits;
}

export const CASE_STATES = ['open', 'mine', 'unassigned', 'soon', 'late', 'waiting', 'resolved', 'all'] as const;
export type CaseState = (typeof CASE_STATES)[number];

/** Los días hacia atrás de los que ya se cerraron; 0 es todo. */
export const CASE_PERIODS = [30, 90, 365, 0] as const;
export type CasePeriod = (typeof CASE_PERIODS)[number];

export interface CaseFilters {
    state: CaseState;
    days: CasePeriod;
    q: string;
}

export interface CaseFigures {
    open: number;
    late: number;
    resolved: number;
    on_time: number;
    /** Días hábiles que tardan en promedio; null si no se ha resuelto ninguno. */
    days: number | null;
}

export interface CasesPageData {
    data: CaseRow[];
    next_page: number | null;
    totals: Record<CaseState, number>;
    figures: CaseFigures;
    /** Hay alguno que puede ver, en cualquier fecha. */
    any: boolean;
}

export interface CaseKindOption {
    key: CaseKind;
    days: number;
    due_on: string;
    /** Lo que le llega al cliente; `{enlace}` es el de su caso. */
    message: string;
}

export interface CaseChatFile {
    id: string;
    kind: string;
    mime: string | null;
    name: string | null;
    size: number | null;
    at: string | null;
    chosen: boolean;
}

/** Lo que necesita «Abrir un caso». */
export interface CaseNew {
    contact: { id: string; name: string; phone: string | null };
    conversation_id: string | null;
    number: number;
    kinds: CaseKindOption[];
    /** Lo último que escribió, si fue otro día (`2026-12-23T15:04`, en la hora del negocio). */
    said_at: string | null;
    route: CaseRoute;
    text: string | null;
    ai: boolean;
    files: CaseChatFile[];
    limits: CaseLimits;
    orders: Extract<CaseAbout, { type: 'order' }>[];
    appointments: Extract<CaseAbout, { type: 'appointment' }>[];
    open: CaseBrief[];
    solved: CaseBrief[];
    owner: CasePerson | null;
    team: { id: string; name: string } | null;
}

/** Lo que propone la IA al abrirlo. */
export interface CaseIntake {
    kind: CaseKind | null;
    subject: string;
    what: string;
    order: string | null;
}

export interface CaseSettings {
    kinds: Record<CaseKind, { on: boolean; days: number }>;
    owner: { id: string; name: string | null; here: boolean } | null;
    team: { id: string; name: string } | null;
    steps: { return: string[]; warranty: string[] };
    quiet: boolean;
    menu: boolean;
}

export interface CaseSettingsData {
    settings: CaseSettings;
    country: string;
    /** Los días que da la ley de ese país para responder un reclamo; null si no dice. */
    legal: number | null;
    limits: { days: number; steps: number; step: number };
    /** «Casos» ya sale en el menú sin pedirlo (ya hubo uno, o la página los recibe). */
    alone: boolean;
}
