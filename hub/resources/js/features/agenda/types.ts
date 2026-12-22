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
}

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
}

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
    /** 0.69.8: su calendario no deja leer lo ocupado (falta el permiso); null = sin problema conocido. */
    busy_problem?: 'permission' | null;
    /** Citas por atender (0.78.0): al quitarla se pregunta quién las recibe. */
    upcoming?: number;
}

export interface AvailabilityException {
    date: string;
    closed?: boolean;
    start?: string;
    end?: string;
}

export interface AvailabilityRow {
    id: string;
    staff_id: string | null;
    weekday: number;
    start: string;
    end: string;
    exceptions: AvailabilityException[];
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
}
