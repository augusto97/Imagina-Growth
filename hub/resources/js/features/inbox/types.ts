import type { AdWindow } from './adWindow';
import type { CaseBrief } from '@/features/cases/types';
import type { Charges } from '@/features/payments/api';
import type { BookingHold, ServiceForContact } from '@/features/agenda/types';
import type { OtherAssistantNow } from '@/features/channels/api';
/* Bandeja de conversaciones (M11). Formas de la API de routes/api/inbox.php. */

import type { RoutingAccount, RoutingLimits, RoutingOptions, RoutingRule, TeamRef } from './routing';
import type { ChatScore, Resolution, Sentiment } from '@/features/agent/quality';
import type { QuoteLineInput, QuoteTermsInput } from '@/features/sales-quotes/totals';
import type { Relationship } from '@/features/contacts/relationship';
import type { Asks, LeadStatus, LostHint } from '@/features/leads/close/types';
import type { LeadQualification } from '@/features/leads/qualification';
import type { Brief, FormAnswer, PreviousOrder, Stage, Temperature } from '@/features/leads/types';
import type { QuoteRow } from '@/features/sales-quotes/types';
import type { CallStats } from './calls/stats';
import type { LaterPresetKey } from './later';
import type { ChatMention, NoteMention } from './mentions/types';
import type { CloseSettings, Outcome } from './outcomes/types';
import type { OrderActionsOfOrder } from './orderActions';
import type { ShipmentFacts } from './shipment';
import type { PersonStatus } from './teamStatus';

export type ConversationStatus = 'open' | 'pending' | 'closed';
export type AiMode = 'off' | 'assist' | 'auto';
/**
 * `personal`: los chats de familia, amigos, equipo y proveedores, que no están en las demás vistas (lote 0.4.2). `mentioned` (0.88.0): «Te
 * nombraron», aquellos donde a quien mira lo nombraron con «@» en una nota.
 */
export type InboxView = 'all' | 'mine' | 'unassigned' | 'ai' | 'needs_person' | 'personal' | 'mentioned';
/**
 * Por qué la IA no sigue los ajustes del agente en un chat (0.8.0): `person` alguien eligió el modo de este chat,
 * `team` el equipo está escribiendo (vuelve en `ai_resume_at` o al cerrar), `handoff` la IA lo pasó a una persona,
 * `review` (0.22.0) una respuesta espera la aprobación de una persona, `task` (0.79.0) corre una acción que inició un asesor.
 */
export type AiHold = 'person' | 'team' | 'handoff' | 'review' | 'task' | null;
/** `personal`: charla de familia o amigos (no crea leads ni la atiende la IA). */
export type Intent = 'purchase' | 'support' | 'complaint' | 'optout' | 'personal' | 'other';
/** Canal de la conversación (Messenger e Instagram desde la Fase 5; el chat de la web, `web`, desde la 0.21.0; el correo, desde la 0.96.0). */
export type InboxChannel = 'whatsapp' | 'messenger' | 'instagram' | 'web' | 'email';

/**
 * El visitante de un chat de la web (0.21.0, docs/diseno/chat-web.md §3.6): `online` si consultó hace menos de 30 s,
 * la última página que miraba (URL sin consulta y título) y de dónde llegó. `whatsapp_conversation_id`: la conversación
 * de WhatsApp del mismo contacto, si dejó su número y ya existe («Seguir por WhatsApp» la abre en la bandeja).
 */
export interface WebVisitor {
    online: boolean;
    last_seen_at: string | null;
    page: { url: string; title: string | null } | null;
    source: string | null;
    whatsapp_conversation_id?: string | null;
}
/** open: < 24 h; human_agent: Messenger e Instagram, solo una persona hasta 7 días; closed: nada (o plantilla en WhatsApp). */
export type WindowState = 'open' | 'human_agent' | 'closed';

export interface ConversationSummary {
    id: string;
    /** `relationship`: qué es para el negocio (null = sin marcar). */
    contact: { id: string; name: string; relationship?: Relationship | null } | null;
    channel: InboxChannel;
    window_state: WindowState;
    human_agent_until: string | null;
    status: ConversationStatus;
    assignee: { id: string; name: string | null } | null;
    /** El equipo del chat (0.39.0): sin dueño, espera en la cola de ese equipo. */
    team?: TeamRef | null;
    labels: string[];
    intent: Intent | null;
    ai_mode: AiMode;
    ai_hold?: AiHold;
    ai_resume_at?: string | null;
    handoff_reason: string | null;
    unread_count: number;
    /** Bloqueado (0.80.0): desde cuándo y hasta dónde llega. */
    blocked?: { at: string; scope: BlockScope } | null;
    last_message_at: string | null;
    awaiting_since: string | null;
    /** Desde cuándo espera a una persona; null si no espera a ninguna (0.88.0, `WaitingChats::since`). */
    waiting_since?: string | null;
    /** Pospuesto (0.88.0): cuándo vuelve a «Abiertas». Cuenta mientras está en espera. */
    snoozed_until?: string | null;
    /** Atención medible (0.47.0): la espera en curso pasó el tiempo máximo de respuesta. */
    late?: boolean;
    window_expires_at: string | null;
    window_open: boolean;
    /** WhatsApp no oficial (Imagina Whats, Zender): no hay ventana de 24 h, se escribe libre siempre (0.9.0). */
    no_window?: boolean;
    first_response_seconds: number | null;
    /** La nota del chat (1 a 5, 0.18.0) si ya se calificó. */
    quality_score?: number | null;
    /** Solo en el chat de la web (0.21.0): si el visitante sigue en el sitio y qué página mira. */
    visitor?: WebVisitor | null;
    /** De qué es el correo (0.96.0): el asunto con el que empezó el chat. */
    subject?: string | null;
    preview?: {
        direction: 'in' | 'out';
        text: string | null;
        /** `image`, `audio`, `document`… (0.9.0): la lista lo dice cuando el mensaje es un archivo sin texto. */
        type?: string;
        /** Cómo se llama el archivo (0.87.0). */
        file?: string | null;
        /** Con `type` `erased` (0.88.0): qué era el archivo que alguien borró. */
        erased?: ErasedKind | null;
        /** `ai` (0.23.2) cuando el último mensaje lo escribió la IA: la lista dice «IA:» en vez de «Tú:». */
        by?: 'ai' | null;
        /** Si no fue la IA, quién lo escribió (0.81.0): `me` es quien mira la lista; `auto`, una campaña o una automatización. */
        /** `other` (0.87.0): otro asistente conectado al mismo número. */
        author?: { kind: 'me' | 'user' | 'auto' | 'phone' | 'other'; name: string | null } | null;
        at: string | null;
        /** Por qué no salió el último mensaje, en palabras (0.84.0). La fila dice «No salió». */
        undelivered?: string | null;
    } | null;
    /** Una respuesta de la IA que espera la aprobación de una persona (0.22.0, `aiReview.ts`). */
    ai_review?: AiReview | null;
    /** La IA le preguntó algo al equipo (0.87.0, `teamQuestion.ts`): espera respuesta, o ya la tiene y falta enviársela al cliente. */
    ai_question?: AiQuestionMark | null;
    /** El agente de IA que atiende el chat (0.23.0, el principal incluido); null o sin llegar si no hay varios agentes. */
    ai_agent?: InboxAiAgent | null;
    /** Qué acción corre en el chat (0.79.0): la etiqueta «Agendando» o «Pidiendo datos» de la lista. */
    task_kind?: ChatTaskKind | null;
    /** Desde cuándo se sabe que otro asistente tiene este chat en Meta (0.87.0): la IA y los flujos no lo contestan. */
    other_assistant?: string | null;
    /** Cómo terminó y desde cuándo se sabe (0.88.0); null si se cerró sin decirlo. Al reabrir queda el de la última vez. */
    outcome?: Outcome | null;
    outcome_at?: string | null;
    /** A quien mira lo nombraron en una nota de este chat (0.88.0); `guest`: solo lo puede abrir por eso. */
    mention?: ChatMention | null;
}

/** Las acciones que corren dentro del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4 y §11). */
export type ChatTaskKind = 'booking' | 'questions';
export type ChatTaskStatus = 'running' | 'done' | 'stopped' | 'expired' | 'failed';
/** Cómo terminó una acción (`ChatTask::END_REASONS` del hub). */
export type ChatTaskEnd =
    | 'booked'
    | 'held'
    | 'answered'
    | 'team_stopped'
    | 'team_wrote'
    | 'taken'
    | 'asked_person'
    | 'upset'
    | 'not_now'
    | 'other_topic'
    | 'not_understood'
    | 'chat_closed'
    | 'opt_out'
    | 'merged'
    | 'no_answer'
    | 'too_long'
    | 'send_failed'
    | 'channel_down'
    | 'other_assistant';

/** La acción de un chat, para la barra. */
export interface ChatTask {
    id: string;
    kind: ChatTaskKind;
    status: ChatTaskStatus;
    end_reason: ChatTaskEnd | null;
    /** El servicio o el juego de preguntas; null: el servicio lo elige el cliente. */
    name: string | null;
    /** `booking`: cuántos horarios se le ofrecieron. */
    offered: number | null;
    /** `questions`: en cuál va y cuántas son. */
    question: number | null;
    questions: number | null;
    /** Quién sigue al terminar: el equipo o la IA. */
    after: 'team' | 'ai';
    started_by: string | null;
    started_at: string;
    expires_at: string | null;
}

/** Las acciones del menú de un chat (`/agendar`, `/pedir-datos`, `/cobrar`, `/cotizar`, `/enlace-agenda`, `/formulario`, `/comprobar`, `/caso`). */
export type ChatActionKey = 'booking' | 'questions' | 'charge' | 'quote' | 'package' | 'access_link' | 'form' | 'identity' | 'case';
/** Por qué una acción no se puede ahora (sale en gris con su texto). */
export type ChatActionBlock =
    | 'window_closed'
    | 'human_agent'
    | 'plan'
    | 'no_services'
    | 'no_payments'
    | 'channel_down'
    | 'running'
    | 'unsupported'
    | 'other_assistant'
    // «Comprobar quién es» (0.90.0): apagado, sin por dónde mandar el código, ya comprobado, ya no está o pidió demasiados.
    | 'identity_off'
    | 'identity_no_channel'
    | 'identity_done'
    | 'identity_gone'
    | 'identity_spent';

export interface ChatAction {
    key: ChatActionKey;
    available: boolean;
    reason: ChatActionBlock | null;
    /** Con `running`: quién la inició. */
    by?: string | null;
}

/** Un tipo de pregunta (`ChatQuestionSet::QUESTION_TYPES` del hub). */
export type ChatQuestionType = 'text' | 'number' | 'date' | 'choice' | 'yes_no' | 'email';

export interface ChatQuestion {
    /** Se conserva al editarla. */
    id?: string;
    text: string;
    type: ChatQuestionType;
    options: string[];
    optional: boolean;
    /** El campo del contacto donde se guarda; null = solo en el resumen. */
    field: string | null;
}

/** Un juego de preguntas del equipo (`GET inbox/question-sets`); `shortcut` va sin `/`. */
export interface ChatQuestionSet {
    id: string;
    name: string;
    shortcut: string;
    intro: string | null;
    outro: string | null;
    questions: ChatQuestion[];
    active: boolean;
}

/** `GET inbox/conversations/{id}/actions`: lo que se puede hacer en este chat con esta persona. */
export interface ChatActions {
    actions: ChatAction[];
    /** «Sigue la IA» solo se ofrece con el agente encendido. */
    ai: boolean;
    /** `preview`: el primer mensaje como le va a llegar. */
    services: (ServiceForContact & { preview: string | null })[];
    /** El primer mensaje con «Que elija el cliente». */
    pick_preview: string | null;
    /** `known`: lo que ya se sabe de la persona, por el `id` de la pregunta. */
    question_sets: (ChatQuestionSet & { known: Record<string, string>; preview: string | null })[];
    /** «Comprobar quién es» (0.90.0), solo en el chat de la web: el mensaje que le va a llegar y el chat (`wg_…`) donde se prende. */
    identity?: { preview: string; widget: string | null } | null;
}

/**
 * En qué va «Comprobar quién es» en un chat de la web (0.90.0, `CheckForTeam` del hub): se lo pidieron o ya lo comprobó. `to`, tapado
 * («a•••@correo.co»). `problem`: ese dato no es de nadie, o el código no le llegó (a la persona no se le dice).
 */
export interface ChatIdentity {
    state: 'asked' | 'proven';
    channel: 'email' | 'whatsapp' | null;
    to: string | null;
    at: string;
    until: string | null;
    problem: 'nobody' | 'failed' | null;
}

/** `POST inbox/conversations/{id}/tasks`. Sin `service`, lo elige el cliente; `skip`: los `id` de las preguntas apagadas. */
export interface StartChatTask {
    kind: ChatTaskKind;
    service?: string | null;
    /** `soon`, `week` o un día (`2027-01-05`). */
    date?: string | null;
    part?: 'morning' | 'afternoon' | 'evening' | null;
    question_set?: string;
    skip?: string[];
    after: 'team' | 'ai';
}

/** Un agente de IA en la bandeja (0.23.0): su clave (`main` = el principal), su nombre y su emoji. */
export interface InboxAiAgent {
    key: string;
    name: string;
    avatar: string | null;
}

/**
 * La respuesta que espera aprobación (0.22.0): el turno, el tema (`complaint`, `refund`, `legal`, `health` o la clave de
 * uno propio, con su título), cuándo vence y si el cliente escribió después (`stale`). En el chat llega con el texto.
 */
export interface AiReview {
    turn: string;
    topic: string;
    topic_title?: string | null;
    due_at: string | null;
    stale: boolean;
    text?: string | null;
    /** Los archivos de la biblioteca que salen con la respuesta al aprobarla (0.87.0). */
    files?: SuggestedFile[];
}

/** La marca de la lista (0.87.0): cuántas esperan respuesta y hasta cuándo la primera, o que hay una lista para enviar. */
export interface AiQuestionMark {
    state: 'asks' | 'ready';
    count: number;
    due_at: string | null;
    /** La primera no pregunta un dato: pide permiso para hacer algo (0.90.0). */
    kind?: 'approval';
}

/**
 * Lo que la IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2). `asks`: espera respuesta hasta `due_at`;
 * `telling`: ya le contestaron y se lo está diciendo al cliente; `ready`: la respuesta le toca enviarla a una persona, por `reason`.
 *
 * Con `kind: 'approval'` pide permiso para hacer algo (0.90.0, docs/diseno/conexiones-abiertas.md §5): `question` es lo que quiere hacer
 * en palabras, `answer` cómo quedó y `approval` los datos. Pasa además por `doing`: alguien lo autorizó y se está haciendo.
 */
export interface AiQuestion {
    id: string;
    state: 'asks' | 'doing' | 'telling' | 'ready';
    kind?: 'approval';
    approval?: AiApproval;
    question: string;
    context: string | null;
    /** Respuestas cortas para contestar con un toque. */
    options: string[];
    /** «Que lo recuerde para otros clientes» viene marcado. */
    remember: boolean;
    asked_at: string;
    due_at: string | null;
    answer: string | null;
    answered_by: string | null;
    reason: 'window' | 'ai' | 'channel' | 'taken' | null;
    /** `saved`: la IA ya lo sabe para otros clientes; `proposed`: falta que lo apruebe quien la administra. */
    learned?: 'saved' | 'proposed' | null;
}

/** Un dato de lo que la IA quiere hacer: `text` es como se lee y `value` lo que va en su campo al cambiarlo. */
export interface ApprovalField {
    key: string;
    label: string;
    /** `money`, un número en `currency`; `datetime`, «2027-01-08T16:30» en la hora del negocio; `other` se ve y no se cambia. */
    type: 'string' | 'number' | 'integer' | 'boolean' | 'enum' | 'date' | 'datetime' | 'money' | 'other';
    options: string[];
    value: unknown;
    text: string;
    required: boolean;
    editable: boolean;
    currency?: string;
}

/** Lo que la IA quiere hacer y le toca autorizar a una persona (0.90.0). */
export interface AiApproval {
    name: string;
    /** Dónde se hace: «tu agenda», «tu cuenta de cobros», el sistema del negocio. */
    system: string;
    fields: ApprovalField[];
    changed: { key: string; label: string; from: string; to: string }[];
    decision: 'allowed' | 'denied' | null;
    why: string | null;
    /** Qué pasó la última vez que se intentó: no se hizo y sigue esperando. */
    problem: string | null;
    /** Por qué ya no se puede hacer: queda decir que no o tomar el chat. */
    cannot: string | null;
    /** Lo que escribió el cliente después de que la IA lo pidió: se autoriza sabiendo qué dijo. */
    wrote: { id: string; text: string; at: string | null } | null;
    /** Lo que se ve con su propia forma y no como una lista de datos (0.92.0): una cotización. */
    card?: QuoteCard;
}

/** La cotización que armó la IA (0.92.0), renglón por renglón. Los precios van en `currency`. */
export interface QuoteCard {
    kind: 'quote';
    currency: string;
    /** `price` null: falta; lo pone una persona. `source` «ai»: lo escribió la IA porque no está en el catálogo. */
    lines: (QuoteLineInput & { name: string; unit: string | null; amount: string | null; source: 'catalog' | 'service' | 'hand' | 'ai' })[];
    terms: Omit<QuoteTermsInput, 'currency'>;
    subtotal: string;
    tax: string;
    total: string;
    deposit: string;
    /** Cuántas cosas no tienen precio: con una sola no se puede mandar. */
    missing: number;
    /** «2027-01-08», si se manda hoy. */
    valid_until: string;
    /** Lo especial que pidió el cliente, con sus palabras. */
    note: string | null;
    /** Por qué la tiene que ver una persona. */
    review: string[];
    /** La que ya tiene, si le cambia algo. */
    was: { number: number | null; total: string } | null;
    /** Dónde se abre completa, sin `/w/ws_…/`. */
    path: string | null;
}

/** Una cuenta que conversa en la bandeja (WhatsApp, Messenger, Instagram, el chat de la web) y su estado. */
export interface InboxAccount {
    id: string;
    channel: InboxChannel;
    name: string;
    identity: string | null;
    status: InboxAccountStatus;
}

/** `reconnecting` (0.75.0): Meta está pasando el número a otro celular: recibe y lo que se escriba espera a que vuelva. */
export type InboxAccountStatus = 'active' | 'reconnecting' | 'paused' | 'error' | 'disconnected';

export interface ConversationList {
    data: ConversationSummary[];
    next_before: string | null;
    /** `personal`: chats personales abiertos con mensajes sin leer (no cuentan en las demás). */
    /** `ai_review` (0.22.0): las respuestas de la IA que esperan aprobación. */
    /** `unread_view` (0.59.1): los chats con mensajes sin leer de lo que se ve (vista, estado y filtros): el número de «No leídos». */
    counts: {
        mine: number;
        unassigned: number;
        unread: number;
        unread_view?: number;
        personal?: number;
        needs_person?: number;
        ai_review?: number;
        /** Los chats donde la IA espera que el equipo le conteste algo (0.87.0). */
        ai_question?: number;
        /** Los que esperan sin dueño porque nadie está «Disponible» (0.84.0); 0 si alguien lo está o no hay qué repartir. */
        nobody?: number;
        /** «Te nombraron» (0.88.0): los que le falta ver. */
        mentioned?: number;
    };
    /** El chat que lleva más esperando a una persona (C8, 0.27.0): «Atender el siguiente». */
    next_waiting?: string | null;
    /** Las cuentas que conversan, para avisar si alguna hay que reconectarla. */
    accounts?: InboxAccount[];
    /** Los agentes de IA (0.23.0), para el filtro «Agente»; vacío o sin llegar si solo está el principal. */
    ai_agents?: InboxAiAgent[];
    /** Los equipos de la bandeja (0.39.0), para el filtro «Equipo» y la cola. */
    teams?: TeamRef[];
    /** Los filtros que tienen sentido en el negocio (0.59.2, `InboxFilterOptions`): canales conectados, intenciones que hay… */
    available?: FilterAvailability;
}

/** Qué filtros de la lista pueden traer algo (0.59.2). Sin llegar (un hub anterior), se ofrece todo. */
export interface FilterAvailability {
    channels: InboxChannel[];
    intents: string[];
    quality: boolean;
    ai: boolean;
    personal: boolean;
    /** Cómo terminó ya algún chat (0.88.0), con `none` si alguno se cerró sin decirlo. */
    outcomes?: string[];
    /** Lo nombraron en algún chat que todavía puede abrir (0.88.0). */
    mentioned?: boolean;
}

/** Por qué no salió un mensaje (0.84.0, `DeliveryProblem` del hub). */
export interface DeliveryProblem {
    /** En palabras de quien atiende. */
    text: string;
    /** Lo que dijo WhatsApp o Meta, para quien da soporte. */
    detail: string | null;
    /** Sirve «Volver a enviar» (`useConversationActions().retry`). */
    retry: boolean;
    /** Qué hacer cuando no: mandar una plantilla, cambiar el texto, revisar la conexión del canal o recuperar el chat que tiene otro asistente (0.87.0). */
    fix: 'template' | 'edit' | 'connection' | 'other_assistant' | null;
}

export interface ChatMessage {
    id: string;
    /** De qué envío del editor es (0.85.0): su `client_id` y, en los mensajes que siguen de un texto largo, `client_id:2`… */
    client_id?: string | null;
    direction: 'in' | 'out';
    kind: string;
    source: string;
    type: string;
    text: string | null;
    /** Editado desde la app de WhatsApp Business del celular (coexistencia). */
    edited: boolean;
    template: string | null;
    status: string;
    /** `phone`: lo escribió el negocio desde la app de WhatsApp Business del celular (coexistencia). */
    /** `auto`: la bienvenida o la ausencia que sale sola cuando la IA no responde (0.32.0). */
    /** `other`: lo contestó otro asistente conectado al mismo número (0.87.0). */
    author: { kind: 'ai' | 'user' | 'phone' | 'auto' | 'other'; name: string } | null;
    /** Lo que se mandó con el mensaje; `ready`: el archivo está guardado y se ve en `inbox/attachments/{id}` (0.9.0). */
    attachments: ChatAttachment[];
    failed_reason: string | null;
    /** No salió (0.84.0): por qué, si sirve volver a enviarlo y, si no, la salida. */
    problem?: DeliveryProblem | null;
    /** Aplazado (0.10.3): a qué hora sale y por qué (`account_cap`, `provider_cap`, `outside_hours`, `sunday`, `holiday`). */
    deferred_until?: string | null;
    deferred_reason?: string | null;
    /** Lo que el número no pudo mandar de una plantilla compuesta como texto (`header_media`, `button`). */
    degraded?: string[];
    /** Messenger e Instagram: URL del adjunto en Meta (caduca). */
    media_url: string | null;
    /** Ubicación que compartió el cliente (0.10.2). */
    location?: SharedLocation | null;
    /** Tarjetas de contacto que compartió el cliente (0.10.2). */
    contacts?: SharedContact[] | null;
    /** El pedido que armó en el catálogo de WhatsApp (0.80.0). */
    order?: CatalogOrder | null;
    /** Emoji con el que el cliente reaccionó a este mensaje (0.10.2). */
    reaction?: string | null;
    /** La nota de voz en texto (0.16.0): `pending` mientras se transcribe, `failed` con el motivo. */
    transcript?: MediaTranscript | null;
    /** Lo que la IA ve en la foto o el PDF (0.16.0); en un comprobante, lo visible y siempre sin verificar. */
    vision?: MediaVision | null;
    /** Un enlace para comprar o pagar que salió por el chat (0.16.0): enviado, abierto o pagado. */
    sell?: SellInfo | null;
    /** Lo que ve el cliente (0.27.0): las tarjetas de producto, carrito o pago, las mismas del chat de la web. */
    cards?: ChatCard[];
    /** El mensaje que cita (0.27.0); `id` null: no está en la bandeja (un estado o uno de antes de conectar el número). */
    quoted?: ChatQuoted | null;
    /** El turno del agente que escribió esta respuesta (0.38.0): con él se ve en qué se basó y se corrige (`AiReply`). */
    ai_turn?: string | null;
    /** Ya la corrigieron (0.87.0): está aplicada o espera revisión. */
    ai_fix?: 'applied' | 'sent' | null;
    /** El archivo que alguien del equipo borró (0.88.0, `EraseFile.tsx`): `type` es `erased` y `text`, lo que el cliente escribió junto a él. */
    erased?: ErasedFile | null;
    /** Si es un correo (0.96.0): asunto, quién más estaba, firma y lo citado. */
    mail?: MailInfo;
    /** Solo en pantalla (0.88.0, `held.ts`): la última burbuja de un envío que se puede deshacer o que no salió. */
    held?: HeldMark;
    at: string | null;
    delivered_at: string | null;
    read_at: string | null;
}

/** Una dirección de un correo, con su nombre si lo trae. */
export interface MailAddress {
    email: string;
    name?: string;
}

/** Lo que un correo tiene además de su texto (`MailRow` del hub, 0.96.0). */
export interface MailInfo {
    subject: string;
    from: MailAddress | null;
    /** Lo escribió alguien que estaba copiado, no la persona del chat. */
    guest: boolean;
    /** Se comprobó que lo mandó esa dirección. */
    proven: boolean;
    to: MailAddress[];
    cc: MailAddress[];
    /** Quiénes más estaban: sin el negocio y sin quien escribió («Responder a todos»). */
    others: MailAddress[];
    signature: string | null;
    /** Los correos anteriores que traía abajo. */
    previous: string | null;
    /** No trae nada escrito: es solo una imagen o vino vacío. */
    only: 'image' | 'empty' | null;
    /** Se puede ver como lo mandó, y bajar. */
    original: boolean;
    download: boolean;
    /** De los que iban en copia, a quién no le llegó. */
    missed?: string[];
}

/** Cómo sale lo que se responda en un chat de correo (0.96.0, `MailReply::preview` del hub). */
export interface MailReplyInfo {
    to: string | null;
    subject: string;
    /** Hay con qué enviar. */
    ready: boolean;
    /** Desde qué dirección le llega, y si es la del negocio. */
    from: string | null;
    own: boolean;
    /** La dirección del negocio a la que escriben. */
    public: string | null;
    /** Quiénes más estaban en el último correo: «Responder a todos». */
    others: MailAddress[];
    /** La firma de quien lo abre; null si la quitó. */
    signature: string | null;
    /** Qué hace la IA con los correos de esta dirección; un hub de antes no lo manda. */
    ai?: AiMode;
}

/** Qué era el archivo que se borró; `file`, lo que se compartió de otra app. */
export type ErasedKind = 'image' | 'audio' | 'video' | 'document' | 'sticker' | 'file';

/** La constancia de un archivo borrado (`ErasedFile` del hub): quién, cuándo y por qué, sin el contenido. */
export interface ErasedFile {
    what: ErasedKind;
    /** Uno de `ERASE_REASONS`. */
    reason: string;
    /** Con «Otro motivo», lo que escribió quien lo borró. */
    note?: string;
    by: string | null;
    at: string;
    /** También se borró lo que el cliente escribió junto al archivo. */
    text?: boolean;
}

/** Por qué no se entendió un audio, una foto o un PDF (`MediaUnderstanding::REASONS` del hub). */
export type MediaReason = 'download' | 'too_long' | 'too_large' | 'limit' | 'unavailable' | 'provider' | 'empty' | 'unsupported' | 'off';

export type MediaState = 'pending' | 'done' | 'failed';

export interface MediaTranscript {
    status: MediaState;
    reason?: MediaReason;
    text?: string;
    language?: string;
    duration?: number;
    provider?: string;
}

export type VisionKind = 'product_photo' | 'payment_receipt' | 'screenshot' | 'document' | 'other';

/** Lo visible de un comprobante: el monto normalizado («85000.00») y lo demás como se lee. */
export interface ReceiptInfo {
    amount?: string;
    currency?: string;
    reference?: string;
    date?: string;
    bank?: string;
}

export interface MediaVision {
    status: MediaState;
    reason?: MediaReason;
    kind?: VisionKind;
    description?: string;
    receipt?: ReceiptInfo | null;
}

/** Una tarjeta de la burbuja (0.27.0, `WebChatRich::cards` del hub): un producto con su foto o el enlace de compra o pago. */
export type ChatCard =
    | {
          kind: 'product';
          url: string;
          title: string;
          image?: string;
          /** Sin precio: el catálogo no lo tiene o es de hace días (0.95.0). */
          price?: string;
          regular_price?: string;
          /** Se muestra con «+ IVA» al final (0.98.0). */
          plus_tax?: boolean;
          currency?: string;
          out_of_stock?: boolean;
      }
    | { kind: 'cart' | 'payment'; url: string };

export interface ChatQuoted {
    id: string | null;
    /** De quién es; sin `id` puede venir igual si WhatsApp lo dijo (0.79.0), o null si no se sabe. */
    direction: 'in' | 'out' | null;
    type: string | null;
    text: string | null;
    /** El adjunto (`att_…`) de una foto citada que ya está guardada, para la miniatura (0.79.0). */
    image?: string | null;
}

export interface SellInfo {
    /** `charge` (0.51.0): un enlace de Mercado Pago o Wompi de «Cobrar». `quote` (0.92.0): una cotización, que además se acepta. */
    kind: 'cart' | 'payment' | 'pending_payment' | 'charge' | 'quote';
    status: 'sent' | 'opened' | 'accepted' | 'paid';
    /** La cotización, para abrirla. */
    quote?: string;
}

export interface SharedLocation {
    lat: number;
    lng: number;
    name?: string | null;
    address?: string | null;
}

export interface SharedContact {
    name: string;
    phones: string[];
    email?: string | null;
    company?: string | null;
}

/** Un pedido del catálogo de WhatsApp (0.80.0). `name` e `image` si el producto está en el catálogo; `more`: los que no caben. */
export interface CatalogOrder {
    items: { id: string; qty: number; price?: string; currency?: string; name?: string; image?: string }[];
    total?: string;
    currency?: string;
    more?: number;
}

/** El anuncio desde el que escribió (0.80.0), hasta 30 días después. */
export interface ChatAd {
    title?: string;
    body?: string;
    url?: string;
    image?: string;
    video?: boolean;
    at: string;
}

/** Hasta dónde llega un bloqueo (0.80.0, `ChatBlock` del hub). */
export type BlockScope = 'provider' | 'window' | 'here' | 'failed';

/** Una persona bloqueada (`GET inbox/blocked`); `id` es el de su chat. */
export interface BlockedPerson {
    id: string;
    name: string;
    channel: InboxChannel;
    account: string | null;
    scope: BlockScope;
    at: string | null;
    by: string | null;
}

export interface ChatAttachment {
    id?: string;
    kind: string;
    mime: string | null;
    caption: string | null;
    /** Con qué nombre se mandó (0.87.0): «Lista de precios 2027.pdf». */
    name?: string | null;
    size?: number | null;
    ready?: boolean;
    /** Por qué no se pudo bajar (0.23.4, `InboxMedia::PROBLEMS`): la burbuja lo dice y deja volver a intentar. */
    problem?: MediaProblem | null;
    /** Todavía no sale (0.88.0, `held.ts`): cómo se ve desde este aparato. */
    local?: { preview: string | null; voice: boolean };
}

/** Por qué no se guardó un archivo que mandó el cliente: el código, el HTTP y el servidor que respondió. */
export interface MediaProblem {
    code: string;
    status?: number;
    host?: string;
    /** Cuándo se registró (cambia con cada intento fallido). */
    at?: string;
}

/** Un archivo subido para enviarlo desde el chat (queda una hora a la espera). */
export interface InboxUpload {
    id: string;
    name: string;
    kind: 'image' | 'document' | 'video' | 'audio';
    mime: string;
    size: number;
    /** Una nota de voz grabada en la bandeja (Ogg con Opus, 0.37.0): WhatsApp oficial la muestra como nota de voz. */
    voice?: boolean;
}

/** Los números de la bandeja para la pestaña del navegador y los avisos (0.9.0). */
export interface InboxBadge {
    unread: number;
    needs_person: number;
    /** En cuántos chats le pregunta algo la IA al equipo, si hay (0.87.0). */
    questions?: number;
    /** Mis equipos (`itm_…`), si estoy en alguno (0.78.0). */
    teams?: string[];
}

/** Lo justo de un chat para el aviso con la app abierta (nombre y comienzo del último mensaje). */
export interface InboxPeek {
    id: string;
    name: string;
    channel: InboxChannel;
    preview: string | null;
    type?: string;
    assignee: string | null;
    ai_hold: AiHold;
    /** Lo que la IA espera que conteste el equipo (0.87.0); `question_kind: 'approval'` si pide permiso para hacerlo (0.90.0). */
    question?: string | null;
    question_kind?: 'approval';
}

export interface ConversationNote {
    id: string;
    body: string;
    author: string | null;
    /** La dejó la IA al pasar el chat a una persona (el resumen para el equipo). */
    by_ai?: boolean;
    /** Instrucción para la IA en este chat (0.16.0); `active` mientras no la quiten ni se cierre el chat. */
    for_ai?: boolean;
    active?: boolean;
    at: string | null;
    /** A quiénes nombra (0.88.0): cómo quedó escrito en la nota y si es a quien la lee. */
    mentions?: NoteMention[];
}

/** Una instrucción para la IA que rige en el chat (0.16.0): la sigue antes que las generales, sin romper sus reglas. */
export interface AiInstruction {
    id: string;
    body: string;
    author: string | null;
    at: string | null;
}

/** Por qué la IA no respondió el último mensaje del cliente (`AiNoReply` del hub, 0.16.0). */
export type NoReplyReason =
    | 'no_balance'
    | 'own_budget'
    | 'ai_disabled'
    | 'provider'
    | 'unreadable'
    | 'blocked'
    | 'not_customer'
    | 'team_hours'
    | 'understanding'
    | 'window_closed'
    | 'reconnecting'
    | 'channel_off'
    | 'unknown';

/** Lo que leyó la IA de la biblioteca para sugerir («Según: …»). */
export interface SuggestionSource {
    id: string;
    title: string;
}

/** La historia del chat entre los mensajes (0.8.0): traspasos, pausas de la IA, asignaciones, cierres. */
export interface ChatEvent {
    id: number;
    /** `team_notified` (0.14.0): la IA le avisó al equipo que el cliente concretó algo, sin soltar el chat. */
    kind:
        | 'handoff'
        | 'ai_mode'
        | 'assigned'
        | 'unassigned'
        | 'status'
        // Cómo terminó (0.88.0): alguien cambió el resultado de un chat cerrado; `status` también lo trae al cerrarlo (`result`).
        | 'outcome'
        | 'team_notified'
        | 'action'
        | 'review_requested'
        | 'agent_routed'
        | 'agent_transferred'
        | 'agent_changed'
        // Ordenar el chat (0.24.0): las etiquetas y los datos del contacto que puso la IA (lo de una persona no llega).
        | 'label'
        // Seguimiento automático (0.73.0): salió uno, se detuvo o alguien lo retomó.
        | 'follow_up'
        | 'follow_up_off'
        | 'follow_up_on'
        | 'ai_quiet'
        | 'contact_field'
        // Chat de la web (0.26.0): el visitante calificó la atención con 1 a 5 caras al cerrarse el chat.
        | 'visitor_rating'
        // 0.32.0 (C4): alguien del equipo confirmó el pago de un pedido desde el chat.
        | 'payment_confirmed'
        // 0.32.0 (C7): alguien programó un mensaje («Enviar más tarde») o un programado no salió.
        | 'scheduled'
        | 'scheduled_failed'
        | 'scheduled_cancelled'
        // Comentarios al chat (0.32.0, C12): comentó una palabra de las reglas y se le escribió por privado.
        | 'comment_reply'
        // Pedir permiso de promociones (K12): quién preguntó y qué respondió (`answer`: yes|no).
        | 'optin_asked'
        | 'optin_answered'
        // Llamadas de WhatsApp (0.35.0): cómo terminó (`call_status`), cuánto duró (`seconds`) y quién contestó o rechazó (`user`).
        | 'call'
        | 'call_permission'
        // Equipos (0.39.0): el chat pasó a un equipo (`team` = su nombre) o salió de él; `assigned` trae `team` y `via`.
        | 'team'
        // Tableros (0.43.0): alguien movió a la persona de columna desde el chat (`board`, `column`) o la quitó (`removed`).
        | 'board'
        | 'lead_stage'
        // Atención medible (0.47.0): la espera pasó el tiempo máximo (`minutes`, `user`) y salió la encuesta «¿Cómo te atendimos?».
        | 'response_late'
        | 'rating_asked'
        // Pedidos desde el chat (0.48.0): la pregunta al cliente y cómo terminó (`kind` cancel|address|prepay, `status`, `number`).
        | 'order_action'
        // Cobros (0.51.0): el cliente pagó un enlace de Mercado Pago o Wompi (`amount`, `currency`, `concept`, `provider`, `method`).
        | 'payment_link'
        // Un pago que avisó el banco (0.96.0): qué se hizo con él (`status` paid|part|already|noted|undone, `amount`, `currency`, `concept`).
        | 'bank_payment'
        // Formularios de WhatsApp (0.52.0): se mandó uno (`status` sent|deferred) o el cliente lo llenó (`answered`, con `outcome`).
        | 'chat_form'
        // Acciones dentro del chat (0.79.0): empezó o terminó una (`kind` booking|questions, `status`, `reason` y `name`).
        | 'chat_task'
        // Bloquear (0.80.0): alguien bloqueó a la persona en este chat o la desbloqueó.
        | 'blocked'
        | 'unblocked'
        // La IA le pregunta al equipo (0.87.0): la pregunta (`question`), quién la contestó y qué (`reply`), o que nadie lo hizo a tiempo.
        | 'team_question'
        | 'team_answered'
        | 'team_question_expired'
        // Lo que había pedido permiso para hacer y ya no hace falta (0.90.0): lo retiró la IA o el cliente ya no lo quiso.
        | 'team_question_withdrawn'
        // Quedó de avisarle de un pedido (0.87.0): `number` y qué espera (`waiting_for` shipment|payment|status).
        | 'order_check'
        // Otro asistente (0.87.0): se quedó con el chat (`state` taken), volvió a llegar aquí (returned) o nos lo pasó (passed).
        | 'other_assistant'
        // Un archivo del cliente que se borró (0.88.0): no es una línea, lo usa `withoutErased` con `message`, `what` y `reason`.
        | 'file_erased'
        // Comprobar quién es en el chat de la web (0.90.0): `state` asked, verified, moved, shared, unsent, declined, left o account.
        | 'identity_check'
        // Un correo (0.96.0): `state` in (lo trajeron de «Otros correos»), out («No es un chat») o held (mandó más de `limit` en una hora).
        | 'other_mail';
    at: string;
    /** `contact` (0.22.0): el cliente confirmó o rechazó una acción. */
    actor: { kind: 'ai' | 'system' | 'user' | 'phone' | 'contact'; name: string | null; /** La automatización que lo hizo (0.93.0), para abrirla; `name` ya la dice. */ flow?: string };
    /**
     * `what` (team_notified): `sale`, `order_details`, `callback` u `other`. `action` (0.22.0): la ejecución, el nombre de
     * la acción, su estado, su clase y el motivo si falló. `review_requested`: el tema y, si es propio, su título.
     */
    data: {
        reason?: string;
        /** 0.39.0: el equipo (`team`, y en `assigned` si le llegó por un equipo). */
        team?: string;
        /** 0.46.0 (`lead_stage`): el nombre de la etapa a la que la IA pasó al lead (`to` es la clave y `reason` el porqué). */
        stage?: string | null;
        /** 0.52.0 (`chat_form`): en qué quedó la respuesta (booking, quoted, qualified, invalid, no_slot, source, no_lead, error). */
        outcome?: string;
        /** 0.88.0 (`status` al cerrar y `outcome`): el resultado, con su nombre; sin él, se cerró sin decirlo o se lo quitaron. */
        result?: string | null;
        /** 0.43.0 (`board`): el tablero y la columna con los nombres de cuando se movió; `removed` = 1 si la quitó. */
        board?: string;
        column?: string;
        removed?: number;
        mode?: string;
        to?: string;
        user?: string;
        what?: string;
        message?: string;
        /** 0.24.1 (`handoff` de la IA): la pasó por una falla suya y sigue respondiendo mientras nadie del equipo lo toma. */
        ai_keeps?: number;
        run?: string;
        name?: string;
        status?: string;
        kind?: string;
        error?: string | null;
        topic?: string;
        /** 0.24.0: las etiquetas que puso la IA (`label`) y los nombres de los datos que guardó (`contact_field`), separados por coma. */
        labels?: string;
        /** Las que quitó una automatización (0.93.0). */
        labels_removed?: string;
        fields?: string;
        title?: string | null;
        /** Varios agentes (0.23.0): `agent_routed` {to, rule, topic}, `agent_transferred` {from, to, reason}, `agent_changed` {from, to}. */
        from?: string | null;
        rule?: number | null;
        /** 0.26.0 (`visitor_rating`): la calificación del visitante, de 1 a 5. */
        score?: number | null;
        /** 0.51.0 (`payment_link`): lo pagado, por qué concepto, con qué pasarela y con qué medio. */
        amount?: string | null;
        /** 0.81.0 (`payment_link` con `short`): lo que se cobraba, cuando llegó menos. */
        expected?: string | null;
        /** 0.84.0 (`payment_link` con `refunded`): lo que queda cobrado, si devolvieron solo una parte. */
        left?: string | null;
        currency?: string | null;
        concept?: string | null;
        provider?: string | null;
        method?: string | null;
        /** 0.47.0 (`response_late`): el tiempo máximo de respuesta que pasó la espera, en minutos. */
        minutes?: number | null;
        /** 0.87.0 (`other_assistant`, con `state` taken, returned o passed): el papel de la otra app en Meta. */
        role?: string | null;
        /** 0.32.0 (`payment_confirmed`): el número del pedido. */
        number?: string | null;
        /** 0.96.0 (`payment_confirmed`): 1 si fue con el aviso del banco. */
        bank?: number | null;
        /** 0.32.0 (`scheduled`): cuándo sale el mensaje programado (ISO). */
        send_at?: string | null;
        /** 0.32.0 (`comment_reply`): la palabra de la regla que comentó y la red (`facebook` | `instagram`). */
        keyword?: string;
        network?: string;
        /** K12 (`optin_answered`): `yes` o `no`. */
        answer?: string;
        /** 0.35.0 (`call`): `completed`, `missed`, `rejected` o `failed`, y la duración en segundos. */
        call_status?: string;
        seconds?: number;
        /** 0.36.0 (`call`): `out` si la hizo el negocio. */
        direction?: 'out' | null;
        /** 0.36.0 (`call_permission`): `requested`, `granted`, `denied` o `revoked`; `permission` temporal o permanente, `via` y hasta cuándo. */
        state?: string | null;
        permission?: string | null;
        via?: string | null;
        /** 0.96.0 (`other_mail` con `held`): cuántos correos de una persona entran a su chat en una hora. */
        limit?: number | null;
        /** `assigned` y `team` (0.93.0): la idea de «Si el cliente dice…» que lo mandó ahí. */
        says?: string;
        /** También 0.88.0 (`status` a `pending`): hasta cuándo lo pospusieron. */
        until?: string | null;
        /** 0.73.0 (`follow_up`): cuál de cuántos y, si salió por otro canal, por cuál. */
        step?: number;
        total?: number;
        channel?: string;
        /** 0.87.0 (`team_question`, `team_answered`, `team_question_expired`): lo que preguntó la IA y lo que le contestaron. */
        question?: string;
        reply?: string;
        /** 0.90.0, cuando pidió permiso para hacer algo (`kind: 'approval'`): qué decidieron, por qué y qué dato cambiaron. */
        decision?: 'allowed' | 'denied' | 'unsure' | null;
        why?: string | null;
        changes?: string | null;
        /** 0.87.0 (`order_check`): qué espera del pedido `number`. */
        waiting_for?: string;
    };
}

/** Si la IA va a responder un chat que espera y a qué hora, o si ahora atiende el equipo (0.8.0). */
export interface AiStatus {
    reply_at: string | null;
    team_hours: boolean;
    /** «La IA no respondió» (0.16.0): el motivo y desde cuándo espera el cliente. */
    no_reply?: { reason: NoReplyReason; since: string } | null;
}

/** El número de la conversación y lo que puede mandar (ChannelCapabilities del hub). */
export interface ConversationAccount {
    /** Si no está activo, el editor dice por qué no deja enviar (0.75.0). Sin llegar (un hub anterior), se toma por activo. */
    status?: InboxAccountStatus;
    /** 0.77.0: activo, pero no está enviando, con el motivo en palabras. `templates_only`: Meta no deja iniciar chats, responder sí. */
    problem?: { message: string; templates_only: boolean } | null;
    /** 0.87.0: otro asistente contesta los chats de este número. */
    other_assistant?: OtherAssistantNow | null;
    name: string;
    provider: string;
    official: boolean;
    templates: boolean;
    buttons: boolean;
    media: boolean;
    /** Los tipos de archivo que manda el número (WhatsApp oficial e Imagina Whats: imagen, video, documento, audio). */
    media_types?: ('image' | 'video' | 'document' | 'audio')[];
    options_as: 'buttons' | 'numbered';
    /** Cuánto cabe en un mensaje (0.84.0, `textParts.ts`); con `text_bytes`, contado en bytes (Instagram). */
    max_text?: number;
    text_bytes?: boolean;
    /** Cuánto cabe en el pie de un archivo: lo que pasa de ahí sale aparte. */
    max_caption?: number | null;
    /** «Responder a este mensaje» (0.27.0): el número le muestra la cita al cliente (WhatsApp oficial e Imagina Whats). */
    replies?: boolean;
    /** El número tiene las llamadas de WhatsApp activadas (0.36.0): el botón «Llamar» del chat. */
    calls?: boolean;
    /** 0.52.0: manda formularios de WhatsApp (agendar, cotizar, calificar) y carrusel de productos (WhatsApp oficial). */
    forms?: boolean;
    carousel?: boolean;
    /** Solo en un chat de correo (0.96.0). */
    mail?: MailReplyInfo;
}

/**
 * La nota del último tramo del chat (0.18.0). Desde la 0.88.0, de quién es, si cuenta en los promedios y si quien lo abre puede ver su detalle
 * (`opens`). Si no puede ver la nota llega sin ella: solo de qué fue el chat.
 */
export type ChatQualityNote = Omit<ChatScore, 'score' | 'resolution' | 'sentiment'> & {
    score: number | null;
    resolution: Resolution | null;
    sentiment: Sentiment | null;
    person?: { name: string | null; me: boolean } | null;
    counted?: boolean;
    excluded_by?: string | null;
    opens?: boolean;
};

export interface ConversationDetail extends ConversationSummary {
    /** La nota del último tramo del chat con su motivo y su tema (0.18.0). */
    quality?: ChatQualityNote | null;
    /** El comentario que le dejaron a quien lo abre y todavía no contesta (0.88.0). */
    quality_comment?: { id: string; text: string; by: string | null; at: string | null } | null;
    account?: ConversationAccount | null;
    /** El anuncio desde el que escribió (0.80.0). */
    ad?: ChatAd | null;
    messages: ChatMessage[];
    has_more: boolean;
    /** El cursor de los mensajes anteriores (`GET …/history?before=`, 0.26.1); null si no hay más. */
    next_before?: string | null;
    notes: ConversationNote[];
    /** Lo que la IA le dejó al equipo al pasarle el chat. */
    handoff_summary?: string | null;
    ai_status?: AiStatus;
    /** La respuesta que sugiere la IA para el último mensaje, si nadie lo respondió todavía; `sources`: lo que leyó. */
    ai_suggestion?: AiSuggestion | null;
    /** Las instrucciones para la IA que rigen en este chat (0.16.0). */
    ai_instructions?: AiInstruction[];
    events?: ChatEvent[];
    /** La acción que corre en el chat y la hora apartada que espera el pago o que ya se pagó y le falta hora (0.79.0). */
    task?: ChatTask | null;
    hold?: BookingHold | null;
    /** En el chat de la web, si ya comprobó quién es o está en eso (0.90.0). */
    identity?: ChatIdentity | null;
    /** Las cotizaciones de la persona que todavía piden algo, la que más importa primero (0.92.0). */
    quotes?: QuoteRow[];
    /** Lo que la IA le preguntó al equipo y todavía pide algo, lo más antiguo primero (0.87.0). */
    ai_questions?: AiQuestion[];
    /** Lo que uno mismo mandó y todavía puede deshacer, o no pudo salir (0.88.0). */
    held?: HeldData[];
    /** Sus casos abiertos, el que se vence antes primero; sin ninguno, el que se acaba de responder si volvió a escribir (0.91.0). */
    cases?: CaseBrief[];
}

/** Una página de mensajes anteriores de un chat con sus notas y eventos (`GET inbox/conversations/{id}/history`, 0.26.1). */
export interface ChatHistoryPage {
    messages: ChatMessage[];
    notes: ConversationNote[];
    events: ChatEvent[];
    has_more: boolean;
    next_before: string | null;
}

/** Un tramo viejo al que se llegó de un salto (0.88.0, `GET …/stretch`). */
export interface ChatStretchPage extends ChatHistoryPage {
    /** Llega hasta lo que ya se veía. */
    joined: boolean;
    /** Si no, desde dónde seguir hacia lo más nuevo. */
    next_after: string | null;
}

/** Lo que se encontró en un chat (0.88.0, `POST …/search`). */
export interface ChatSearchPage {
    /** `msg_…` o `cnn_…`, de lo más nuevo a lo más viejo. */
    hits: string[];
    /** Si quedó algo más viejo sin leer: hasta qué fecha se buscó y desde dónde seguir. */
    until: string | null;
    next: string | null;
}

export interface AiSuggestion {
    id: string;
    text: string;
    flagged: boolean;
    sources?: SuggestionSource[];
    /** Los archivos de la biblioteca que mandaría con la respuesta (0.87.0). */
    files?: SuggestedFile[];
    /** El mensaje del cliente al que responde. */
    message_id?: string;
    /** Lo que no sabe y, si atendiera sola, le preguntaría al equipo (0.87.0). */
    asks?: string[];
    /** Lo que, si atendiera sola, le pediría permiso al equipo para hacer (0.90.0). */
    wants?: string[];
}

/** Un archivo de la biblioteca que va con una respuesta de la IA: su id (`kns_…`) y con qué nombre le llega al cliente. */
export interface SuggestedFile {
    id: string;
    name: string;
}

/** Uno de los que se pueden mandar («@» en el editor, 0.87.0): los que el negocio marcó en la biblioteca del agente. */
export interface LibraryFile extends SuggestedFile {
    /** Su nombre, sin la extensión. */
    label: string;
    kind: 'document' | 'image';
    size: number;
    /** Cuándo mandarlo, en palabras del negocio. */
    when: string | null;
}

/** Lo que queda al elegir uno en un chat: el adjunto listo o, donde no salen archivos, el texto con su nombre y el enlace. */
export interface LibraryFileUse {
    text: string;
    upload: InboxUpload | null;
}

export interface ContactPanelData {
    contact: {
        id: string;
        name: string;
        phone: string | null;
        city: string | null;
        lifecycle_stage: string | null;
        orders_count: number;
        revenue_total: string;
        rfm_segment: string | null;
        points: number;
        tier: string | null;
        wallet: string;
    };
    orders: {
        id: string;
        number: string | null;
        status: string;
        total: string;
        currency: string | null;
        created_at: string | null;
        /** Pendiente de pago con su enlace de la tienda (0.16.0): se puede «Enviar enlace de pago». */
        can_pay?: boolean;
        /** Espera un pago (en espera o pendiente, no contraentrega): se puede «Confirmar pago» (0.32.0, C4). */
        can_confirm?: boolean;
        /** Por qué el sitio no deja confirmarlo todavía: un plugin anterior a la 0.1.11 o el sitio sin conexión. */
        confirm_blocked?: 'plugin_old' | 'site_off' | null;
        /** Pedidos desde el chat (0.48.0): por qué no se puede cada acción (null = se puede) y la pregunta que espera al cliente. */
        actions?: OrderActionsOfOrder['actions'];
        open_action?: OrderActionsOfOrder['open_action'];
        /** Envíos (0.49.0): el último envío del pedido, si hay. */
        shipment?: ShipmentFacts | null;
    }[];
    cart: {
        status: string;
        items_count: number;
        subtotal: string;
        currency: string | null;
        items: { name: string | null; qty: number }[];
        restore_url: string | null;
    } | null;
    segments: string[];
    last_product_viewed: {
        product_id: string;
        name: string;
        at: string;
    } | null;
    origin: {
        ad: boolean;
        source: string | null;
        first_source: Record<string, unknown> | null;
        /** Ventana gratis del anuncio de clic a WhatsApp (0.45.0); null si no aplica. */
        ad_window?: AdWindow | null;
    };
    /** El lead abierto del contacto con la ficha que llena la IA (solo con permiso de leads). */
    lead?: PanelLead | null;
    /** Sin lead abierto, ¿se ofrece «Agregar al embudo»? (0.41.0: con permiso de leads, el plan y una persona del negocio). */
    lead_offer?: boolean;
    /** Lo que el agente con IA recuerda de la persona por lo que ella escribió (0.12.0); null si no recuerda nada. */
    ai_memory?: AiMemory | null;
    /** Lo que respondió en los formularios del sitio y de los anuncios (0.75.0), los tres últimos. */
    form_answers?: FormAnswer[];
    /** Los cobros por enlace del contacto (0.51.0); null sin permiso de la bandeja para cobrar. */
    charges?: Charges | null;
    /** Hay pagos del banco por confirmar (0.96.0): se piden los que parecen ser de esta persona. */
    bank_payments?: boolean;
    /** Todas sus cotizaciones (0.92.0), también las que ya no se mueven; vacío sin permiso del embudo. */
    sales_quotes?: QuoteRow[];
    /** «Sumar compra en el local» (0.56.0): con el programa de puntos activo y la opción encendida; null si no. */
    in_store?: InStoreInfo | null;
}

/**
 * Lo que necesita la vista previa «Gana N puntos» de una compra en el local (0.56.0): la regla del programa, el
 * multiplicador del nivel de la persona por el de la campaña activa y el tope por compra (moneda del espacio de trabajo).
 */
export interface InStoreInfo {
    max_amount: string;
    currency_name: string;
    /** El nombre con 1 (0.59.0): «Gana 1 punto». */
    currency_singular?: string;
    points_per: number;
    amount_per: string;
    multiplier: number;
}

export interface AiMemory {
    facts: string[];
    pending: string | null;
    updated_at: string | null;
}

export interface PanelLead {
    id: string;
    stage: string;
    stage_label: string;
    service: string | null;
    score: number;
    temperature: Temperature;
    owner: { id: string; name: string } | null;
    brief: Brief;
    brief_updated_at: string | null;
    qualification?: LeadQualification | null;
    can_open: boolean;
    /** Las etapas de su embudo, para cambiarla desde el chat (0.41.0). */
    stages?: Stage[];
    value?: string | null;
    won_at?: string | null;
    /** Pasó a ganado solo, porque pagó un pedido (0.41.0): la venta ya cuenta como pedido, no como lead. */
    won_order?: boolean;
    /** Lo que ha pagado de este negocio y si lo ganó un pago (0.85.0). */
    paid?: string | null;
    won_by_payment?: boolean;
    /** Salió de ganado y ese pedido sigue siendo una venta: al devolverlo se pregunta si es la misma (0.84.0). */
    previous_order?: PreviousOrder | null;
    /** En qué quedó, lo que le falta de su etapa, si no tiene nada pendiente y el motivo que se propone si se pierde (0.92.0). */
    status?: LeadStatus | null;
    asks?: Asks | null;
    idle?: boolean;
    lost_hint?: LostHint | null;
}

export type SendType = 'text' | 'template' | 'product' | 'products' | 'cart_link' | 'payment_link' | 'pending_payment' | 'coupon' | 'media' | 'location';

/** La dirección para calcular el envío de un enlace de pago (0.80.0). */
export interface ShippingAddress {
    country?: string;
    state?: string;
    city?: string;
    postcode?: string;
    address_1?: string;
    address_2?: string;
}

/** Lo que responde la tienda: qué falta, sus departamentos y las formas de envío con el total que calcula. */
export interface ShippingQuote {
    needs_shipping: boolean;
    currency: string;
    country: string;
    state: string;
    countries?: { code: string; name: string }[];
    states: { code: string; name: string }[];
    fields?: Partial<Record<'state' | 'city' | 'postcode', { label: string; required: boolean }>>;
    missing: string[];
    rates: { id: string; label: string; cost: string; total: string }[];
    address: ShippingAddress;
}

export interface SendBody {
    type: SendType;
    client_id: string;
    text?: string;
    template_id?: string;
    variables?: Record<string, string>;
    product_id?: string;
    /** `products` (0.27.0): de 1 a 3 productos, cada uno con su foto si el canal manda imágenes. */
    product_ids?: string[];
    items?: { product_id: string; variation_id?: string; qty: number }[];
    /** `payment_link` de algo que se envía (0.80.0): la dirección, la tarifa elegida y el total que se vio con ella. */
    shipping?: { address: ShippingAddress; rate_id: string; total: string };
    coupon?: string;
    kind?: 'percent' | 'fixed_cart' | 'free_shipping';
    amount?: number;
    days?: number;
    /** `media`: el archivo subido antes (`InboxUpload.id`); `text` va como pie. */
    upload_id?: string;
    /** `pending_payment` (0.16.0): el pedido pendiente cuyo enlace de pago se manda. */
    order_id?: string;
    /** «Responder yo» (0.16.0): la respuesta del equipo no pausa la IA en este chat. */
    keep_ai?: boolean;
    /** «Responder a este mensaje» (0.27.0): el `msg_…` que se cita. */
    reply_to?: string;
    /** `location` (0.32.0): la ubicación del local de una respuesta rápida. */
    location?: QuickReplyPlace;
    /** La respuesta rápida que se usó (0.88.0): si el mensaje sale, el hub hace lo que dice su «Y además». */
    quick_reply_id?: string;
    /** Solo en un correo (0.96.0): los demás archivos (el primero va en `upload_id`) y a quién va en copia. */
    files?: string[];
    cc?: MailAddress[];
    /** El borrador de la IA que se manda tal cual en un correo (0.96.0): si dos personas lo envían, sale una sola vez. */
    draft_id?: string;
}

export interface SendResult {
    status: 'queued' | 'duplicate' | 'deferred' | 'denied';
    message_id: string | null;
    until: string | null;
    /** Con `deferred` (0.84.0): esa hora en la del negocio, para «Programar para esa hora»; null si no se puede programar. */
    until_local?: string | null;
    reason: string | null;
    text: string | null;
    /** `products` (0.27.0): cuántos mensajes salieron. */
    sent?: number;
    /** El texto que faltó (0.85.0): el primer mensaje salió y otro no. Lo que llegó no se vuelve a enviar. */
    rest?: string;
    message?: string;
    /** Lo que hizo la respuesta rápida con el chat (0.88.0), si iba en el envío. */
    steps?: StepsResult;
}

/** La ubicación del local de una respuesta rápida (0.32.0, C6). */
export interface QuickReplyPlace {
    lat: number;
    lng: number;
    name?: string | null;
    address?: string | null;
}

export interface QuickReply {
    id: string;
    shortcut: string;
    title: string;
    /** Puede llevar `{{ contacto.nombre }}` y los demás datos de `meta.variables` (0.32.0). */
    body: string;
    attachment?: { name: string; kind: InboxUpload['kind']; size: number } | null;
    location?: QuickReplyPlace | null;
    /** «Y además» (0.88.0): lo que hace con el chat después de enviarla. Sin mensaje, de una vez. */
    steps?: ReplyStep[];
    /** Lo mismo en palabras, en el mismo orden, con lo que ya no se puede. */
    does?: ReplyDoes[];
}

/** Un paso de una respuesta rápida (0.88.0, `QuickReplySteps` del hub): uno de cada tipo, en el orden en que corren. */
export type ReplyStep =
    | { type: 'labels'; add: string[]; remove: string[] }
    | { type: 'stage'; pipeline: string; stage: string }
    | { type: 'assign'; user: string }
    | { type: 'assign'; team: string }
    | { type: 'snooze'; preset: LaterPresetKey }
    /** `outcome`: cómo termina; sin él, se cierra sin decirlo. */
    | { type: 'close'; outcome?: string };

/** Un paso en palabras («pasa a Laura») y, si ya no se puede, por qué («Laura ya no está en el equipo»). */
export interface ReplyDoes {
    type: ReplyStep['type'];
    text: string;
    problem: string | null;
}

/** Lo que hicieron los pasos en un chat. */
export interface StepsResult {
    done: string[];
    /** Lo que no se pudo, con su motivo. */
    missing: string[];
    /** Con qué se deshace, si algo cambió. */
    undo: string | null;
    /** El chat ya no le aparece a quien la usó: pasó a otra persona. */
    gone: boolean;
}

/** Lo que devuelve «usar» una respuesta rápida en un chat (0.32.0): el texto con los datos de esa persona. */
export interface QuickReplyUse {
    text: string;
    upload: InboxUpload | null;
    /** El archivo no se mandó: el canal no manda ese tipo (`channel`) o ya no está (`missing`). */
    attachment_blocked: 'channel' | 'missing' | null;
    /** Solo si el canal manda ubicaciones; si no, ya va como texto con el enlace de mapas. */
    location: QuickReplyPlace | null;
    does?: ReplyDoes[];
}

export interface QuickRepliesMeta {
    variables: string[];
    max_bytes: number;
}

export interface InboxProduct {
    id: string;
    name: string;
    sku: string | null;
    price: string | null;
    /** Se muestra con «+ IVA» al final (0.98.0). */
    plus_tax?: boolean;
    currency: string | null;
    in_stock: boolean;
    image: string | null;
    url: string | null;
    /** Tiene opciones (talla, color, licencia…): hay que elegir una para el carrito (0.24.2). */
    variable?: boolean;
    /** `false` si sale del archivo de la tienda (0.95.0): se manda con su enlace y no entra al carrito. */
    cart?: boolean;
}

/** `inbox/products`. `cart`: hay una tienda con carrito. `catalog`: de cuándo son los que salen de un archivo (0.95.0). */
export interface InboxProducts {
    data: InboxProduct[];
    cart?: boolean;
    catalog?: { at: string | null; stale: boolean } | null;
}

/** Una opción de un producto variable, con precio y stock en vivo de la tienda (0.24.2). */
export interface InboxProductOption {
    id: string;
    label: string;
    price: string | null;
    in_stock: boolean;
}

export interface InboxTemplate {
    id: string;
    name: string;
    category: string;
    variables: string[];
}

/** Quien atiende la bandeja, con en qué anda (0.88.0): `online`, si puede recibir un chat ahora. */
export interface InboxAgent extends PersonStatus {
    id: string;
    name: string;
    /** La de su estado: la manda quien se lo cambia, para no pisar un cambio que no vio. */
    version: string;
}

export interface InboxSettings {
    auto_assign: boolean;
    /** Reglas del reparto (0.39.0, `routing.ts`): gana la primera que cumple todas sus condiciones. */
    rules: RoutingRule[];
    routing: RoutingOptions;
    routing_limits: RoutingLimits;
    /** Los números y las páginas para la condición «Llega a». */
    accounts: RoutingAccount[];
    push_public_key: string | null;
    auto_reply: AutoReplySettings;
    /** Atención medible (0.47.0). */
    service?: ServiceLevelData;
    /** Si el cliente ve que leyeron su mensaje (0.80.0). */
    read_receipts?: boolean;
    /** Si al cerrar un chat se pregunta cómo terminó, y con qué lista (0.88.0). */
    close?: CloseSettings;
    /** Si avisa cuando muchos escriben por lo mismo (0.93.0). */
    incidents?: boolean;
}

export type AutoReplyKind = 'welcome' | 'away';

export interface AutoReplyPart {
    enabled: boolean;
    /** null: el texto de fábrica (`defaults`). */
    text: string | null;
}

/** Bienvenida y ausencia sin IA (0.32.0, C10): lo guardado, los textos de fábrica y cómo sale hoy. */
export interface AutoReplySettings {
    welcome: AutoReplyPart;
    away: AutoReplyPart;
    reply_minutes: number;
    defaults: Record<AutoReplyKind, string>;
    preview: Record<AutoReplyKind, string>;
    /** Cuándo vuelve el equipo, en palabras («mañana a las 8:00 a. m.»), para la vista previa. */
    back_words: string;
    text_max: number;
}

export interface Seconds {
    count: number;
    avg: number | null;
    median: number | null;
}

export interface InboxMetrics {
    days: number;
    /** Llamadas de WhatsApp del periodo (0.35.0); null si no se ofrecen. */
    calls?: CallStats | null;
    opened: number;
    resolved: number;
    /** Lo que esperó el cliente a una persona (0.76.0): desde su mensaje sin respuesta o desde que la IA pasó el chat. */
    first_response: Seconds;
    resolution: Seconds;
    sales: {
        orders: number;
        revenue: string;
        ai: { orders: number; revenue: string };
    };
    ai: {
        turns: number;
        replied: number;
        handoffs: number;
        handoff_rate: number | null;
        messages: number;
        /** La primera respuesta de la IA en cada conversación, aparte de la del equipo (0.76.0). */
        first_response: Seconds;
    };
    agents: {
        id: string;
        name: string;
        /** Ya no está en el equipo (0.81.0): sale en el periodo en que atendió. */
        gone?: boolean;
        conversations: number;
        messages: number;
        resolved: number;
        /** Desde que el chat fue suyo y sin las horas en que el negocio está cerrado (0.76.0). */
        first_response: Seconds;
        orders: number;
        revenue: string;
        /** Atención medible (0.47.0): segundos con la bandeja abierta y disponible en el periodo. */
        connected_seconds?: number;
        rating?: RatingStats;
        /** Esperas que pasaron el tiempo máximo de respuesta mientras el chat era suyo. */
        late?: number;
    }[];
    /** Calificación de los clientes (0.47.0): todas y las de los chats que atendió solo la IA. */
    rating?: RatingStats & { ai: RatingStats };
    /** Tiempo máximo de respuesta (0.47.0): si está activo, cuántos minutos y cuántas esperas lo pasaron. */
    service?: { enabled: boolean; minutes: number; late: number };
}

/** Calificaciones de 1 a 5 (0.47.0): cuántas, el promedio y la parte de 4 y 5 (0 a 1). */
export interface RatingStats {
    count: number;
    avg: number | null;
    good_pct: number | null;
}

/** Atención medible (0.47.0, `ServiceLevel` en el hub): tiempo máximo de respuesta, encuesta y cierre por inactividad. */
export interface ServiceSettings {
    /** `away` (0.88.0): «Ausente» a quien deja de responder. `mail_minutes` (0.96.0): lo que puede esperar un correo; un hub de antes no lo manda. */
    response: { enabled: boolean; minutes: number; mail_minutes?: number; hours_only: boolean; reassign: boolean; away: boolean };
    rating: { enabled: boolean };
    idle: { enabled: boolean; remind: boolean; remind_hours: number; close_hours: number; text: string | null };
}

export interface ServiceLevelData extends ServiceSettings {
    default_idle_text: string;
    limits: { minutes: [number, number]; remind_hours: [number, number]; close_hours: [number, number]; text: number };
}

/* ---- Deshacer un envío (0.88.0, `HeldSends` en el hub y `held.ts` aquí) ---- */

/** Una parte de lo que se mandó con un clic: el texto, un archivo (con su texto) o la ubicación de una respuesta rápida. */
export interface HeldItem {
    type: 'text' | 'media' | 'location';
    client_id: string;
    text: string | null;
    reply_to: string | null;
    location: QuickReplyPlace | null;
    upload: (InboxUpload & { library?: string }) | null;
    /** Solo en un correo (0.96.0): los demás archivos y a quién va en copia. */
    uploads?: (InboxUpload & { library?: string })[];
    cc?: MailAddress[];
    /** El borrador de la IA que se manda tal cual en un correo. */
    draft_id?: string;
}

/** Cómo va un envío en el hub. `items`: lo que falta por salir (vacío si ya salió). */
export interface HeldData {
    client_id: string;
    status: 'held' | 'releasing' | 'sent' | 'undone' | 'failed';
    at: string;
    keep_ai: boolean;
    /** Los milisegundos que quedan para deshacerlo. */
    release_in: number;
    /** La respuesta rápida que se usó: lo que hace con el chat corre cuando salga todo. */
    quick_reply_id?: string | null;
    /** Lo que hizo, si ya salió. */
    steps?: StepsResult;
    items: HeldItem[];
    problem: { status: string; reason: string | null; until: string | null; message?: string | null; partly?: boolean } | null;
}

/**
 * En qué va en la pantalla: `waiting` todavía se puede deshacer, `undoing` se pidió, `going` ya va saliendo, `sent` salió (falta que el
 * chat lo traiga) y `failed` no salió.
 */
export type HeldState = 'waiting' | 'undoing' | 'going' | 'sent' | 'failed';

export interface HeldMark {
    /** El `client_id` del envío. */
    send: string;
    state: HeldState;
    reason: string | null;
}
