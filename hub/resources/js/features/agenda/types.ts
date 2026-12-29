import type { PaymentLink } from '@/features/payments/api';
import type { BusinessHours } from '@/features/settings/hours';

export type Location = 'onsite' | 'online' | 'phone' | 'whatsapp';
export type AppointmentStatus = 'booked' | 'confirmed' | 'rescheduled' | 'cancelled' | 'completed' | 'no_show';
export type AppointmentAction = 'confirm' | 'complete' | 'no-show' | 'cancel' | 'reschedule' | 'staff';
export type QuestionType = 'text' | 'textarea' | 'select';
/** El calendario que conecta una persona (0.60.0). */
export type CalendarProvider = 'google' | 'microsoft';
/** La reunión que crea una cita en línea: Meet con Google, Teams con Microsoft (0.60.0). */
export type MeetingProvider = 'google_meet' | 'teams';
/** Por qué una cita que pide reunión no la tiene: `pending` = se está creando. */
export type MeetingIssue = 'no_staff' | 'no_calendar' | 'other_calendar' | 'reconnect' | 'teams_unavailable' | 'pending';

/** Una pregunta propia del servicio al agendar (0.59.0). El `id` amarra las respuestas: se conserva al editarla. */
export interface Question {
    id?: string;
    label: string;
    type: QuestionType;
    required: boolean;
    options: string[];
}

/*
 * Reglas, horas apartadas y pago de las citas (0.79.0, docs/diseno/acciones-chat-citas-pago.md §11). Lo que se suma a una
 * respuesta que ya existía es opcional: un hub anterior no lo manda.
 */

/** Quién cumple una regla: basta con una etiqueta o un grupo (`sg_…`). */
export interface ContactRule {
    tags: string[];
    segments: string[];
}
export type ServiceAccess = 'public' | 'restricted';
export type PaymentMode = 'none' | 'before';
/** Cuánto se paga para reservar (0.82.0): todo, un porcentaje del precio o un valor fijo. */
export type DepositType = 'full' | 'percent' | 'fixed';
/** El anticipo de un servicio, con la cuenta que hizo el servidor. Sin precio no hay cifras; `above_price`: cobra todo. */
export interface ServiceDeposit {
    type: DepositType;
    value: string | null;
    amount: string | null;
    balance: string | null;
    above_price: boolean;
}
/** Qué hay que arreglar en el servicio: no se puede cobrar o su regla usa un grupo o una etiqueta que ya no existe. */
export type ServiceIssue = 'payment_off' | 'missing_rule';

/** Por qué una persona no puede agendar un servicio (`BookingDecision` del hub). */
/** `package_expires` y `package_used` (0.83.0): su paquete vence antes de esa hora o ya no le quedan sesiones. */
export type BookingBlock = 'inactive' | 'plan' | 'restricted' | 'place' | 'max_reached' | 'payment_off' | 'package_expires' | 'package_used';

/** Si una persona puede agendar un servicio y si lo paga. */
export interface BookingDecision {
    allowed: boolean;
    reason: BookingBlock | null;
    /** `none` no se cobra, `before` paga antes, `free` se cobra pero esta persona no paga, `package` usa una sesión de su paquete (0.83.0). */
    payment: 'none' | 'before' | 'free' | 'package';
    /** Lo que paga ahora. */
    amount: string | null;
    currency: string | null;
    /** Lo que vale y lo que queda después de reservar (0.82.0); sin anticipo, `balance` es «0.00». */
    total?: string | null;
    balance?: string | null;
    hold_minutes: number;
    /** La etiqueta o el grupo que le dio el acceso o la gratuidad. */
    because: string | null;
    /** Con `package`: de cuál sale, lo que le queda ya en palabras y hasta cuándo puede quedar la cita (null: sin límite). */
    package?: { id: string; name: string; left_text: string; available: number; bookable_until: string | null } | null;
    /** Con `package`: lo que pasaría si se cobra aparte. */
    without_package?: { payment: 'none' | 'before' | 'free'; amount: string | null; currency: string | null } | null;
}

/** Un servicio para una persona (`GET bookings/services/for/{contact}`, «Probar con una persona» y las acciones del chat). */
export interface ServiceForContact {
    service: { id: string; name: string; duration_min: number; location: Location; color: string | null };
    decision: BookingDecision;
    /** Con `max_reached`, cuándo lo usó. */
    last_at?: string | null;
}

/** Un enlace personal vigente: su dirección no se vuelve a mostrar, solo se puede anular. */
export interface ActiveAccessLink {
    id: string;
    created_via: string;
    created_at: string | null;
    expires_at: string;
    last_used_at: string | null;
}

/**
 * Una hora apartada: `held` espera el pago hasta `pay_until`, `unplaced` pagó y le falta hora. `booked` y `refunded` son
 * finales.
 */
export type HoldStatus = 'held' | 'booked' | 'expired' | 'released' | 'unplaced' | 'refunded';

export interface BookingHold {
    /** `hd_…`; al confirmarse, la cita es `ap_` con lo mismo que sigue. */
    id: string;
    status: HoldStatus;
    channel: string;
    starts_at: string;
    ends_at: string;
    service: Appointment['service'];
    staff_id: string | null;
    contact: Appointment['contact'];
    /** Lo que cobra el enlace: todo o el anticipo. */
    price: string;
    /** Con un anticipo (0.82.0), lo que vale completa; null si el enlace cobra todo. */
    total?: string | null;
    currency: string;
    pay_until: string;
    /** La pasarela avisó que el pago está en proceso (un PSE). */
    processing: boolean;
    /** El enlace para pagarla; null si ya no se puede pagar. */
    payment_url: string | null;
    conversation_id: string | null;
    /** Con `unplaced`, el pago que hizo: hace falta para devolverlo (solo en la agenda). */
    payment?: AppointmentPayment | null;
}

/** null: la cita no se cobraba antes. `package`: usó una sesión de un paquete (0.83.0), sin precio ni saldo. */
export type PaymentStatus = 'waived' | 'paid' | 'refund_due' | 'refunded' | 'package';

/** El pago de una cita, para su ficha. */
export interface AppointmentPayment {
    status: PaymentStatus;
    /** Lo que queda cobrado: si le devolvieron una parte (`refunded`, 0.84.0), sin ella. */
    amount: string | null;
    refunded?: string | null;
    currency: string | null;
    provider: string | null;
    method: string | null;
    paid_at: string | null;
    /** El número del pago en la pasarela, para buscarlo al devolverlo. */
    payment_id: string | null;
}

/** Los filtros de la agenda: esperando pago, pagó y le falta hora, por devolver y falta por cobrar (0.82.0). */
export interface PaymentCounts {
    held: number;
    unplaced: number;
    refund_due: number;
    balance?: number;
}

/**
 * Lo que vale, lo que pagó y lo que falta de una cita que se reservó con un anticipo (0.82.0). Todo lo calcula el servidor;
 * null si pagó todo al reservar o no se cobra.
 */
export interface BookingBalance {
    total: string;
    /** Lo que pagó para reservar. */
    reserved: string;
    /** Todo lo que ha pagado: el anticipo y lo que lleva del saldo. */
    paid: string;
    due: string;
    /** Lo que se decidió no cobrar. */
    waived: string;
    currency: string;
}

/** Con qué pagó en el negocio. */
export const BALANCE_METHODS = ['cash', 'transfer', 'card_reader', 'other'] as const;
export type BalanceMethod = (typeof BALANCE_METHODS)[number];

/** Un pago del saldo: por el enlace o en el negocio (`manual`). */
export interface BalancePayment {
    /** `pyl_…` */
    id: string;
    status: 'paid' | 'refunded';
    manual: boolean;
    /** Lo que contó para esta cita; «0.00» si sobró todo o se devolvió. */
    amount: string;
    /** Lo que pagó de más y hay que devolver; «0.00» si no sobró nada. */
    extra: string;
    /** Lo que ya se le devolvió a medias (0.84.0); `amount` no lo cuenta. */
    refunded?: string | null;
    currency: string;
    provider_label: string | null;
    method: string | null;
    /** El número del pago en la pasarela. */
    payment_id: string | null;
    paid_at: string | null;
    /** Quién lo registró. */
    by: string | null;
    note: string | null;
    can_undo: boolean;
}

/** El saldo en la ficha de la cita: el enlace vigente, cada pago y lo que puede hacer quien mira. */
export interface BalanceDetail extends BookingBalance {
    link: (PaymentLink & { processing: boolean }) | null;
    payments: BalancePayment[];
    can_charge: boolean;
    can_record: boolean;
    can_waive: boolean;
}

/** Lo que hay que devolver de una cita y de qué pagos sale, con cuánto de cada uno (0.82.0): si se acordó una parte (0.85.0), solo esa. */
export interface AppointmentRefund {
    amount: string;
    currency: string | null;
    /** `id`: `pyl_…`, el mismo de `BalancePayment`. */
    payments: (AppointmentPayment & { kind: string; id: string })[];
}

/**
 * La cuenta con la que se decide cuánto devolver, al cancelarla o con «Ya la devolví» (0.85.0): cuánto pagó, cuánto se le ha devuelto, cuánto
 * queda y cuánto se le debe (`due`: todo lo que queda, o lo que falta de la parte que se acordó; «0.00» si sigue en pie o ya se cerró), con los
 * pagos en el orden en que sale el dinero (del último del saldo al que reservó la cita).
 */
export interface AppointmentReturnable {
    total: string;
    returned: string;
    left: string;
    due: string;
    currency: string | null;
    payments: (AppointmentPayment & { kind: string })[];
}

/** `POST …/cancel` de una pagada: sin `refund`, se le devuelve; con `refund_amount`, solo esa parte. `expected`: lo que quedaba al abrirla. */
export interface AppointmentCancelled {
    refund?: boolean;
    refund_amount?: string;
    expected?: string;
}

/** `POST …/refunded`: cuánto se le devolvió; con `keep`, nada más. `expected`: lo que quedaba al abrirla. */
export interface AppointmentRefunded {
    amount?: string;
    keep?: boolean;
    expected: string;
}

/** `POST …/balance-link`: el enlace y, si se mandó por el chat, qué pasó con el mensaje. */
export interface BalanceLinkResult {
    appointment: Appointment;
    balance: BalanceDetail | null;
    link: PaymentLink;
}

/** `POST …/balance-paid`, deshacer y `waive-balance`. */
export interface BalanceResult {
    appointment: Appointment;
    balance: BalanceDetail | null;
}

/** `GET bookings/appointments` */
export interface AppointmentsPage {
    data: Appointment[];
    holds?: BookingHold[];
    counts?: PaymentCounts;
    /** Hay más de las que llegaron (0.84.0). */
    more?: boolean;
    /** Cuántas hay de cada estado en ese rango, con las personas y los servicios elegidos. */
    statuses?: Record<AppointmentGroup, number>;
}

/** Los estados como los agrupa el calendario (`statusGroup`). */
export type AppointmentGroup = 'pending' | 'confirmed' | 'completed' | 'no_show' | 'cancelled';

/** `GET bookings/appointment-days` (0.84.0): cuántas hay cada día del negocio y, con `top`, las primeras. */
export interface AppointmentDays {
    /** `busy`: hay algo sin cancelar, sin mirar los filtros. */
    days: Record<string, { busy: boolean; count: number; holds: number }>;
    statuses: Record<AppointmentGroup, number>;
    data: Appointment[];
    holds: BookingHold[];
    counts?: PaymentCounts;
}

/** `POST bookings/appointments`: la cita o, si se paga antes, la hora apartada con su enlace. */
export type BookResult = Appointment | { hold: BookingHold; sent_via: 'chat' | 'email' | null };

/** `POST bookings/access-links`: `url` solo llega al crearlo. `sent_via` null: no salió, hay que copiarlo. */
export interface AccessLink {
    id: string;
    url: string;
    expires_at: string;
    sent_via: 'chat' | 'email' | null;
}

export interface BookingSettings {
    enabled: boolean;
    page_title: string | null;
    intro: string | null;
    /** Color de la página de reservas (#RRGGBB); null = el de la marca. */
    color: string | null;
    /** Nombres de las imágenes subidas (las direcciones vienen en `BookingOverview.images`). */
    logo: string | null;
    cover: string | null;
    show_price: boolean;
    show_duration: boolean;
    require_phone: boolean;
    ask_notes: boolean;
    notes_label: string | null;
    policy: string | null;
    success_message: string | null;
    redirect_url: string | null;
    ask_email: boolean;
    require_email: boolean;
    consent_channels: string[];
    whatsapp_templates: Partial<Record<'confirmation' | 'reminder' | 'rescheduled' | 'cancelled', string | null>>;
    auto_no_show: boolean;
    reminder_hours: number[];
    /** Qué lleva el evento de la cita en Google Calendar u Outlook (0.80.0); sin él, un hub anterior. */
    calendar_event?: CalendarEventContent;
}

/** Con quién es la cita e invitarlo, lo mismo sin invitar a nadie, o solo el servicio. */
export type CalendarEventContent = 'invite' | 'details' | 'service';

export interface Service {
    id: string;
    name: string;
    slug: string;
    description: string | null;
    duration_min: number;
    /** Minutos libres después de cada cita. */
    buffer_min: number;
    /** Minutos libres antes de cada cita. */
    buffer_before_min: number;
    price: string | null;
    /** Se muestra con «+ IVA» al final (0.98.0); se cobra el precio. */
    plus_tax?: boolean;
    location: Location;
    /** La dirección, el número o el enlace de la videollamada (este solo se ve después de agendar). */
    location_detail: string | null;
    /** La reunión que se crea con cada cita en línea; null = el enlace fijo de `location_detail` o ninguno. */
    meeting_provider: MeetingProvider | null;
    color: string | null;
    staff_ids: string[];
    min_notice_hours: number;
    max_days_ahead: number;
    /** Cada cuántos minutos se ofrecen las horas; null = cada 15. */
    slot_interval_min: number | null;
    /** Tope de citas de este servicio por día; null = sin tope. */
    max_per_day: number | null;
    questions: Question[];
    active: boolean;
    /** Reglas (0.79.0). `access_rule` cuenta con `restricted`; `free_rule`, con `before`: quién no lo paga. */
    access?: ServiceAccess;
    access_rule?: ContactRule | null;
    on_page?: boolean;
    on_chat?: boolean;
    /** Cuándo ofrecerlo: lo lee el agente, el cliente no. */
    offer_when?: string | null;
    /** null = sin límite; `max_per_contact_days` null = una sola vez en total. */
    max_per_contact?: number | null;
    max_per_contact_days?: number | null;
    payment_mode?: PaymentMode;
    hold_minutes?: number;
    free_rule?: ContactRule | null;
    /** La cuenta de cobros (`pya_…`); null = la preferida. */
    payment_account_id?: string | null;
    /** Se devuelve si cancela con esas horas o más; null = no se devuelve. */
    refund_hours?: number | null;
    issue?: ServiceIssue | null;
    /** Cuánto se paga para reservar (0.82.0); se guarda con `deposit_type` y `deposit_value`. */
    deposit?: ServiceDeposit;
}

/** Lo que se manda al guardar un servicio. */
export type ServiceInput = Partial<Service> & { deposit_type?: DepositType; deposit_value?: string | null };

export interface Staff {
    id: string;
    name: string;
    email: string | null;
    timezone: string;
    color: string | null;
    user_id: string | null;
    active: boolean;
    calendar_connected: boolean;
    calendar_provider: CalendarProvider | null;
    /** La cuenta del calendario (enmascarada si quien mira no ve datos personales). */
    calendar_email: string | null;
    /** Solo Microsoft: si su cuenta puede crear reuniones de Teams; null = no se sabe. */
    teams: boolean | null;
    /** El estado real de su calendario (0.77.0): `reconnect` = dejó de aceptar el acceso; null = no conectó ninguno. */
    calendar_status?: 'ok' | 'reconnect' | null;
    /** 0.69.8: su calendario no deja leer lo ocupado (`permission`) o lleva rato sin responder (`down`, 0.84.0); null = sin problema conocido. */
    busy_problem?: 'permission' | 'down' | null;
    /** Citas por atender (0.78.0): al quitarla se pregunta quién las recibe. */
    upcoming?: number;
}

export interface AvailabilityException {
    date: string;
    closed?: boolean;
    start?: string;
    end?: string;
}

/** Una franja de la semana que rige. `weekday` 0: solo trae fechas especiales (la semana es la de Tu negocio, 0.84.0). */
export interface AvailabilityRow {
    staff_id: string | null;
    weekday: number;
    start: string;
    end: string;
    exceptions: AvailabilityException[];
}

/** De dónde sale el horario del negocio para las citas (0.84.0): el de Tu negocio (`general`) u otro (`own`). */
export interface AgendaHours {
    own: boolean;
    differs: boolean;
    general: BusinessHours | null;
}

export interface PageImages {
    logo: string | null;
    cover: string | null;
}

export interface BookingOverview {
    settings: BookingSettings;
    images: PageImages;
    images_supported: boolean;
    page_url: string;
    page_qr: string;
    /** La página servida por el hub, para la vista previa (sin dominio propio). */
    preview_url: string;
    google_configured: boolean;
    /** Los calendarios que la plataforma tiene configurados. */
    calendars: Record<CalendarProvider, boolean>;
    /** Enlace para que el administrador de la empresa apruebe la app de Microsoft (0.69.7); null sin permiso o sin la app. */
    microsoft_admin_consent_url?: string | null;
    can_manage: boolean;
    timezone: string;
    services: Service[];
    staff: Staff[];
    availability: AvailabilityRow[];
    hours: AgendaHours;
}

export interface Appointment {
    id: string;
    status: AppointmentStatus;
    channel: string;
    starts_at: string;
    ends_at: string;
    service: { id: string; name: string; location: Location; color: string | null } | null;
    staff_id: string | null;
    contact: {
        id: string;
        name: string | null;
        email: string | null;
        phone: string | null;
    } | null;
    lead_id: string | null;
    calendar_synced: boolean;
    payment_status?: PaymentStatus | null;
    /** Se reservó con un anticipo (0.82.0): cuánto vale, cuánto pagó y cuánto falta; null si pagó todo o no paga. */
    balance?: BookingBalance | null;
    /** El paquete del que salió la sesión (`pku_…`, 0.83.0). */
    package_purchase_id?: string | null;
    /** La movieron o la borraron en el calendario y falta decidir (0.80.0); `new_link`: si se deja, el cliente recibe otro enlace. */
    calendar_change?: { kind: 'moved' | 'deleted'; start: string | null; end: string | null; at: string; new_link: boolean } | null;
    /** Solo en el calendario: la hora apartada que se pinta entre las citas (`holdItem`). */
    hold?: BookingHold;
}

/** El detalle de una cita (panel lateral): la nota, las respuestas, el lugar y el enlace de la persona. */
export interface AppointmentDetail extends Appointment {
    notes: string | null;
    answers: { label: string; value: string }[];
    created_at: string | null;
    location_detail: string | null;
    manage_url: string | null;
    meeting: { url: string; provider: MeetingProvider | null } | null;
    meeting_issue: MeetingIssue | null;
    payment?: AppointmentPayment | null;
    balance?: BalanceDetail | null;
    /** Lo que hay que devolver (0.82.0); null si no hay nada por devolver. */
    refund?: AppointmentRefund | null;
    /** Lo que se le puede devolver (0.85.0): de una pagada, si se cancela; de una cancelada, también si ya se cerró con una parte. */
    returnable?: AppointmentReturnable | null;
    /** La sesión del paquete que usó (0.83.0); null si no es de uno. */
    package?: AppointmentPackage | null;
}

/** «Es la 4 de 10 de su paquete · le quedan 6»: las cifras las da el servidor (`PackagePresenter::forAppointment`). */
export interface AppointmentPackage {
    purchase_id: string;
    name: string;
    status: 'pending' | 'active' | 'used' | 'expired' | 'refunded';
    /** Qué sesión es; null si ya volvió al paquete. */
    session: number | null;
    total: number;
    available: number;
    expires_at: string | null;
    returned: boolean;
    /** No asistió o canceló tarde: el equipo puede devolverle la sesión. */
    can_return: boolean;
    returns_if_contact_cancels: boolean;
}

export interface Slot {
    start: string;
    end: string;
    staff_id: string | null;
    /** Por qué un cliente no podría tomarla (0.78.0): falta poco tiempo o el día ya llegó a su tope de citas. */
    skips?: ('notice' | 'day_full')[];
}

/** Lo que pasó con las citas de una persona que se quitó de la agenda (0.78.0). */
export interface HandOverResult {
    moved: number;
    left: (Appointment & { reason: 'busy' | 'service' })[];
}

export interface BookingMetrics {
    days: number;
    booked: number;
    upcoming: number;
    completed: number;
    no_show: number;
    cancelled: number;
    no_show_rate: number | null;
    by_service: { service: string; count: number; no_show: number }[];
    by_channel: { channel: string; count: number }[];
    /**
     * Lo de las citas que se pagan antes (0.79.0); `collected` es null para quien no ve los tableros. `due` (0.82.0): lo que
     * falta de las que ya se cumplieron, de cualquier fecha. `packages` (0.83.0): lo vendido en paquetes, aparte y solo si hay ventas.
     */
    payments?: { paid: number; collected: string | null; due?: string | null; currency: string; unpaid: number; packages?: { count: number; sold: string | null } };
}
