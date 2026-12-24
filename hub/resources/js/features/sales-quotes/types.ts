import type { MessageChannel } from '@/features/channels/api';
import type { PaymentLink } from '@/features/payments/api';
import type { QuoteLineInput, QuoteTermsInput } from './totals';

/*
 * Las cotizaciones en el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2): lo que devuelven las rutas `sales-quotes` del hub
 * (`QuotePresenter`, `QuoteCatalog`, `QuoteProposal`, `QuoteSendController`). El cotizador de la web es otra cosa: vive en `features/quotes`.
 */

/** `sent` y `viewed` esperan respuesta. Se llama `expired` desde el momento en que vence, aunque nadie la haya tocado. */
export type QuoteState = 'draft' | 'sent' | 'viewed' | 'accepted' | 'declined' | 'expired' | 'cancelled';

export interface QuoteMoneyNow {
    paid: string;
    left: string;
    /** Qué sigue por cobrar: el anticipo, todo o lo que falta, o null si ya no debe nada. */
    kind: 'deposit' | 'payment' | null;
    next: string;
    /** Hay un pago en camino: no se cobra otra vez hasta que se confirme. */
    processing: boolean;
    paid_at: string | null;
    /** El enlace que ya se le mandó y sigue vivo. */
    link: PaymentLink | null;
    /** Por qué no se le puede mandar un enlace para pagar. */
    blocked: 'no_account' | 'currency' | null;
}

export type QuoteCan = Record<'edit' | 'send' | 'remind' | 'charge' | 'pay' | 'renew' | 'accept' | 'decline' | 'cancel' | 'delete', boolean>;

/** Una cotización en la lista, en la franja del chat o en el perfil. */
export interface QuoteRow {
    id: string;
    /** Lo toma al mandarla: un borrador no tiene. */
    number: number | null;
    /** Su nombre o, si no tiene, «Cotización 1042». */
    name: string;
    title: string | null;
    state: QuoteState;
    is_template: boolean;
    version: number;
    revision: number;
    total: string;
    currency: string;
    /** Solo en un borrador: cuántos renglones tiene. */
    count: number | null;
    /** Y a cuántos les falta el precio. */
    missing: number;
    contact: { id: string; name: string | null; phone: string | null; can_open: boolean } | null;
    conversation_id: string | null;
    lead_id: string | null;
    owner: { id: string; name: string | null } | null;
    /** De dónde salió: `inbox`, `lead`, `contact`, `ai` o `api`. */
    via: string;
    valid_until: string | null;
    expires_at: string | null;
    sent_at: string | null;
    viewed_at: string | null;
    views: number;
    reminded_at: string | null;
    accepted_at: string | null;
    /** Por qué dijo que no: `label` es el motivo como lo tiene el negocio en su lista. */
    decline: { reason: string | null; label: string | null; note: string | null; at: string | null } | null;
    updated_at: string | null;
    money: QuoteMoneyNow | null;
    can: QuoteCan;
}

/** Un renglón como lo guarda el hub. */
export interface QuoteLineData extends QuoteLineInput {
    id: string | null;
    name: string;
    detail: string | null;
    unit: string | null;
    source: 'catalog' | 'service' | 'hand' | 'ai';
    product_id: string | null;
    service_id: string | null;
}

/** Todo lo que se escribe en el editor, en la forma que pide el hub (`QuoteInput`). */
export interface QuoteFormData extends Omit<QuoteTermsInput, 'currency'> {
    title: string | null;
    lines: QuoteLineData[];
    terms: string | null;
    valid_days: number | null;
    valid_until: string | null;
    verify: boolean;
}

/** Qué pasa hoy en el catálogo con el producto o el servicio de cada renglón. */
export interface CatalogNow {
    now: string | null;
    /** Cambió de precio desde que se puso. */
    moved: boolean;
    /** Ya no está en el catálogo o en la agenda. */
    gone: boolean;
}

export interface QuoteEvent {
    kind: 'created' | 'sent' | 'viewed' | 'changed' | 'renewed' | 'reminded' | 'asked' | 'accepted' | 'declined' | 'expired' | 'cancelled';
    version: number;
    by: string | null;
    at: string | null;
    data: { channel?: string; until?: string; by?: string; reason?: string; what?: string; signature?: string; verified?: string; [k: string]: unknown };
}

/** Una cotización abierta. */
export interface QuoteDetail extends QuoteRow {
    input: QuoteFormData;
    lines: CatalogNow[];
    totals: { subtotal: string; saved: string; tax: string; total: string; deposit: string; balance: string; missing: number };
    url: string | null;
    /** `verified`: por dónde confirmó el código, si se le pidió («whatsapp» o «email»). */
    accepted: { by: string | null; name: string | null; signed: boolean; verified: string | null } | null;
    /** Lo que ha pagado, el último primero; lo devuelto también está, y ya no suma. */
    payments: PaymentLink[];
    history: QuoteEvent[];
}

/** Lo que se encontró en el catálogo o en la agenda. */
export interface FoundItem {
    kind: 'product' | 'service';
    id: string;
    name: string;
    /** En una variación, lo que la distingue («Roja, M»). */
    option: string | null;
    /** null si hay que elegir cuál (`options`) o si está en otra moneda: lo escribe una persona. */
    price: string | null;
    was: string | null;
    from: string | null;
    image: string | null;
    in_stock: boolean;
    options: boolean;
}

/** Un renglón que se propone con lo que pidió la persona. Ningún precio lo escribe la IA. */
export interface ProposedLine {
    name: string;
    detail: string | null;
    unit: string | null;
    quantity: string;
    price: string | null;
    source: 'ai' | 'catalog' | 'service';
    product_id: string | null;
    service_id: string | null;
    /** Por qué hay que mirarlo: no está en el catálogo, hay que elegir cuál o hay otros que se parecen. */
    hint: 'missing' | 'options' | 'similar' | null;
    similar: number;
    search: string;
}

export interface QuoteProposal {
    title: string | null;
    from: 'order' | 'chat' | 'lead' | null;
    lines: ProposedLine[];
}

/** Para quién es: el chat, el lead o la persona. */
export type QuoteFor = { chat: string } | { lead: string } | { contact: string };

export interface QuoteStart {
    person: { id: string; name: string | null };
    chat: { id: string } | null;
    lead: { id: string; service: string | null } | null;
    currency: string;
    defaults: Omit<QuoteFormData, 'title' | 'lines' | 'valid_until'>;
    templates: QuoteRow[];
    /** El borrador que esta persona del equipo dejó a medias. */
    draft: QuoteRow | null;
}

export type SendVia = 'chat' | 'whatsapp' | 'template' | 'email';

export interface SendWay {
    key: string;
    via: SendVia;
    channel: MessageChannel;
    to: string | null;
    account: string | null;
    /** ¿Le llega con un botón? Si no, va el enlace escrito. */
    button: boolean;
    editable: boolean;
    text: string | null;
    subject: string | null;
}

export type Blocked = 'template' | 'taken' | 'social_closed' | 'channel' | 'whatsapp' | 'email_account' | 'blocked' | 'address';

export interface TemplateStatus {
    status: string;
    number: string | null;
    template: { id: string; name: string } | null;
    reason: string | null;
    advice: string | null;
}

/** Por dónde se le puede mandar hoy y, si por algún lado no, qué falta. */
export interface SendRoute {
    ways: SendWay[];
    missing: Array<{ what: Blocked }>;
    template: TemplateStatus | null;
    url: string | null;
}

export const LIST_STATES = ['waiting', 'expiring', 'sent', 'viewed', 'draft', 'accepted', 'declined', 'expired', 'cancelled', 'all'] as const;
export type ListState = (typeof LIST_STATES)[number];
export const LIST_PERIODS = ['month', '90', '365', 'all'] as const;
export type ListPeriod = (typeof LIST_PERIODS)[number];

/** Cuántas y cuánto suman, por moneda. */
export interface QuoteSum {
    count: number;
    amounts: Array<{ currency: string; amount: string }>;
}

export interface QuoteListPage {
    data: QuoteRow[];
    next_page: number | null;
    totals: Record<ListState, QuoteSum>;
    /** Lo que se aceptó este mes, con cualquier periodo. */
    month: QuoteSum;
    any: boolean;
    people: Array<{ id: string; name: string }>;
    currency: string;
}

export interface QuoteSettings {
    taxes: 'none' | 'included' | 'added';
    tax_rate: string | null;
    first_number: number;
    verify: boolean;
    win_on_accept: boolean;
    pay_by_hand: string | null;
    terms: string | null;
}

export interface QuoteSettingsState {
    settings: QuoteSettings;
    next_number: number;
    last_number: number | null;
    template: TemplateStatus;
    gateway: { provider: string; currency: string } | null;
    can_edit: boolean;
}
