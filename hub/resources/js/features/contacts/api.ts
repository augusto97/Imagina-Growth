import { keepPreviousData, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { Paginated } from '@/api/types';
import { ApiError, api, ensureCsrf, isApiError, toApiError } from '@/lib/api';
import type { ContactPush } from '@/features/onsite/push/push';
import type { Relationship } from './relationship';
import type { ProfileField } from './fields';
import type { FormAnswer } from './formAnswers';

/* Perfil 360, lista e importación de contactos (modulos.md M03). Formas de hub/app/Domain/Contacts. */

export type ContactSort = 'last_seen' | 'last_order' | 'revenue' | 'orders' | 'created' | 'lead_score';
export type ConsentChannel = 'email' | 'whatsapp' | 'sms';
/** Cómo se le puede escribir: WhatsApp (teléfono o identidad de WhatsApp) o correo, aceptara o no promociones. */
export type ContactReach = 'whatsapp' | 'email';

export interface ContactFilters {
    q: string;
    stage: string;
    city: string;
    rfm_segment: string;
    /** Tiene WhatsApp o correo (aunque no haya aceptado promociones). */
    reach: '' | ContactReach;
    /** Aceptó promociones (marketing) por ese canal. */
    consent: '' | ConsentChannel;
    buyers: '' | '1' | '0';
    tag: string;
    /** Grupo de clientes (segmento) al que pertenece: `sg_…`. */
    segment: string;
    /** Temperatura de su lead abierto (negocios de servicios). */
    temperature: '' | 'hot' | 'warm' | 'cold';
    /** «¿Quién es?»: `customer`, `personal`, `team`, `supplier` o un tipo propio `c_…` (K13). */
    relationship: string;
    /** Un campo propio del contacto (su clave) y, opcional, el valor que debe tener (K13). */
    field: string;
    field_value: string;
    /** Escribió por cualquier canal en los últimos N días (K13). */
    wrote_days: string;
    sort: ContactSort;
    page: number;
}

/** El lead abierto de una persona en la lista (negocios de servicios). */
export interface ContactRowLead {
    id: string;
    stage: string;
    stage_label: string;
    temperature: 'hot' | 'warm' | 'cold';
    score: number;
    value: string | null;
    service: string | null;
    /** ¿Ya le respondieron? */
    answered: boolean;
    created_at: string | null;
}

export interface ContactListRow {
    id: string;
    name: string;
    email: string | null;
    phone: string | null;
    city: string | null;
    lifecycle_stage: string | null;
    orders_count: number;
    revenue_total_ws: string;
    last_order_at: string | null;
    last_seen_at: string | null;
    rfm_segment: string | null;
    hdyhau: string | null;
    tags: string[];
    created_at?: string | null;
    /** Canales de marketing con consentimiento vigente. */
    consents?: ConsentChannel[];
    /** Con `services`: su lead abierto y su próxima cita. */
    lead?: ContactRowLead | null;
    next_appointment_at?: string | null;
    /** Lo último que escribió (K13, `LastInbound`): el texto solo para quien usa la bandeja. */
    last_message?: ContactLastMessage | null;
}

export interface ContactLastMessage {
    text: string | null;
    type: string;
    at: string | null;
    channel: string | null;
}

export interface ConsentState {
    status: 'granted' | 'revoked' | (string & {});
    source: string | null;
    version: string | null;
    at: string | null;
}

export interface Touch {
    channel?: string;
    utm_source?: string;
    utm_medium?: string;
    utm_campaign?: string;
    at?: string;
    via?: string;
}

export interface MonthlyPoint {
    month: string;
    orders: number;
    revenue: string;
}

export interface ContactProfile {
    id: string;
    name: string;
    first_name: string | null;
    last_name: string | null;
    email: string | null;
    phone: string | null;
    pii_visible: boolean;
    /** Qué es para el negocio (lote 0.4.2); null = sin marcar. */
    relationship?: Relationship | null;
    /** Por qué ahora no le llegan promociones aunque tenga permiso (0.91.0): `open_case`, está reclamando. */
    promos_paused?: 'open_case' | null;
    city: string | null;
    region_code: string | null;
    country: string | null;
    birthday: string | null;
    renewal_at: string | null;
    lifecycle_stage: string | null;
    tags: string[];
    custom_attributes: Record<string, unknown>;
    /** Lo que respondió en los formularios (0.75.0); vacío si quien mira no puede ver datos personales. */
    form_answers?: FormAnswer[];
    /** Los campos propios del negocio (0.24.0): nombre, tipo y opciones; un hub de antes no los manda. */
    custom_fields?: ProfileField[];
    /** Los campos cuyo valor guardó el agente con IA desde un chat (y sigue igual). */
    ai_filled?: Record<string, { at: string | null; conversation: string | null }>;
    hdyhau: string | null;
    first_source: Touch | null;
    first_order_source: Touch | null;
    rfm: { segment: string; r: number | null; f: number | null; m: number | null; computed_at: string | null } | null;
    clv: { historic: string; predicted_12m: string | null; predicted_reason: string | null };
    churn: { band: string | null; reason?: string; risk?: number | null };
    expected_next_order_at: string | null;
    predictions?: {
        p_alive: number | null;
        expected_orders_90d: number | null;
        next_order_reason: string | null;
        method: { churn: 'model' | 'heuristic' };
        reliability: { clv: 'high' | 'medium' | 'low' | null; churn: 'high' | 'medium' | 'low' | null; edno: 'high' | 'medium' | 'low' | null };
        engagement_score: number | null;
        preferred_hour: number | null;
        preferred_channel: string | null;
        price_band: string | null;
    };
    consents: Record<string, ConsentState>;
    stats: {
        orders_count: number;
        revenue_total_ws: string;
        aov_ws: string;
        first_order_at: string | null;
        last_order_at: string | null;
        avg_days_between_orders: number | string | null;
        refunds_count: number;
        coupon_orders_ratio: number | string | null;
        /** Lo que pagó por enlaces de cobro, en la moneda del negocio (0.80.0). */
        charges_count?: number;
        charges_total?: string;
    };
    monthly: MonthlyPoint[];
    merged_count: number;
    /** Si se fusionó en otro contacto, el ID del que quedó. */
    merged_into: string | null;
    first_seen_at: string | null;
    last_seen_at: string | null;
    currency: string;
    /** Su conversación más reciente de la bandeja (el botón «Escribir» la abre). */
    conversation?: { id: string; channel: string; last_message_at: string | null } | null;
    /** Los avisos del navegador que aceptó en la tienda (0.57.0); un hub de antes no lo manda. */
    push?: ContactPush;
}

export interface TimelineEvent {
    id: string;
    event: string;
    occurred_at: string;
    source: string | null;
    channel: string | null;
    device: string | null;
    path: string | null;
    summary: Record<string, string | number>;
}

export interface TimelinePage {
    data: TimelineEvent[];
    next_before: string | null;
}

export interface ContactOrder {
    id: string;
    number: string | null;
    status: string;
    is_paid: boolean;
    is_cod: boolean;
    created_at: string | null;
    paid_at: string | null;
    total: string;
    refunded: string | null;
    currency: string | null;
    payment_method: string | null;
    coupons: string[];
    city: string | null;
    channel_last: string | null;
    order_index: number | null;
    items: { name: string; sku: string | null; qty: string; line_total: string }[];
}

export interface AffinityRow {
    id?: string;
    name: string;
    purchases: number;
    revenue?: number;
    views?: number;
}

export interface ContactProducts {
    categories: AffinityRow[];
    brands: AffinityRow[];
    products: AffinityRow[];
    affinity: unknown;
}

export interface ContactIdentity {
    type: string;
    label: string;
    display: string;
    site: string | null;
    first_seen_at: string | null;
    last_seen_at: string | null;
}

export interface ContactMerge {
    id: string;
    loser_id: string;
    reason: string;
    created_at: string | null;
    reverted_at: string | null;
    can_revert: boolean;
}

export interface ContactConsentRow {
    channel: string;
    purpose: string;
    status: string;
    source: string | null;
    version: string | null;
    granted_at: string | null;
    revoked_at: string | null;
}

export interface ConsentEvidence {
    channel: string;
    action: string;
    source: string | null;
    version: string | null;
    occurred_at: string | null;
    evidence: { page_url?: string; event?: string; order_id?: string; form_snapshot?: unknown; note?: string };
}

export interface ContactPrivacy {
    consents: ContactConsentRow[];
    evidence: ConsentEvidence[];
    requests: { id: string; kind: 'access' | 'delete'; status: string; due_at: string | null; downloadable: boolean }[];
    /** Los canales por los que ya no se le escribe y por qué (0.80.0); un hub anterior no lo manda. */
    blocked?: { channel: string; reason: string; since: string | null; detail: string | null }[];
}

export interface ContactNote {
    id: string;
    body: string;
    author: string | null;
    mine: boolean;
    created_at: string | null;
}

export interface ContactUpdate {
    /** 0.78.0: se mandan solo si cambiaron; null los quita. Si ya son de otra persona, `addressConflict` dice de quién. */
    phone?: string | null;
    email?: string | null;
    first_name?: string | null;
    last_name?: string | null;
    city?: string | null;
    region_code?: string | null;
    birthday?: string | null;
    renewal_at?: string | null;
    tags?: string[];
    custom_attributes?: Record<string, unknown>;
}

/** El 422 de un teléfono o un correo que ya es de otra persona; `contact` viene solo para quien puede unir perfiles. */
export interface AddressConflict {
    field: 'phone' | 'email';
    contact: ContactListRow | null;
}

export function addressConflict(error: unknown): AddressConflict | null {
    const body = isApiError(error) ? (error.body as { conflict?: AddressConflict } | null) : null;
    return body?.conflict ?? null;
}

const contact = (ws: string, id: string) => `${wsPath(ws)}/contacts/${encodeURIComponent(id)}`;

export const contactKeys = {
    list: (ws: string, filters: ContactFilters) => ['ws', ws, 'contacts', 'list', filters] as const,
    all: (ws: string) => ['ws', ws, 'contacts'] as const,
    profile: (ws: string, id: string) => ['ws', ws, 'contact', id] as const,
    part: (ws: string, id: string, part: string, ...rest: unknown[]) => ['ws', ws, 'contact', id, part, ...rest] as const,
    imports: (ws: string) => ['ws', ws, 'contact-imports'] as const,
    import: (ws: string, id: string) => ['ws', ws, 'contact-imports', id] as const,
};

/** Filtros que comparten la lista, la exportación y «Agregar a un grupo». */
export const FILTER_KEYS = ['q', 'stage', 'city', 'rfm_segment', 'reach', 'consent', 'buyers', 'tag', 'segment', 'temperature', 'relationship', 'field', 'field_value', 'wrote_days'] as const;

/** Convierte los filtros en la consulta de GET contacts (solo lo que tiene valor). `services`: suma el lead y la cita. */
export function filtersToParams(filters: ContactFilters, services = false): URLSearchParams {
    const params = new URLSearchParams({ page: String(filters.page) });
    for (const key of FILTER_KEYS) {
        const value = filters[key].trim();
        if (value !== '') {
            params.set(key, value);
        }
    }
    if (filters.sort !== 'last_seen') {
        params.set('sort', filters.sort);
    }
    if (services) {
        params.set('services', '1');
    }
    return params;
}

export function useContactList(ws: string, filters: ContactFilters, enabled = true, services = false) {
    return useQuery({
        queryKey: [...contactKeys.list(ws, filters), services] as const,
        queryFn: ({ signal }) => api.get<Paginated<ContactListRow>>(`${wsPath(ws)}/contacts?${filtersToParams(filters, services).toString()}`, signal),
        placeholderData: keepPreviousData,
        enabled,
    });
}

/** A quién aplica una acción masiva: las elegidas o todas las que cumplen los filtros. */
export type ContactSelection = { ids: string[] } | { all: true; filters: ContactFilters };

/** Los parámetros de una acción masiva (los mismos de la lista, sin página ni orden). */
export function selectionParams(selection: ContactSelection): URLSearchParams {
    if ('ids' in selection) {
        const params = new URLSearchParams();
        for (const id of selection.ids) {
            params.append('ids[]', id);
        }
        return params;
    }
    const params = filtersToParams(selection.filters);
    params.delete('page');
    params.delete('sort');
    params.set('all', '1');
    return params;
}

/** La URL de la exportación a CSV (la descarga el navegador con la sesión). */
export function contactsExportUrl(ws: string, selection: ContactSelection): string {
    return `${wsPath(ws)}/contacts/export?${selectionParams(selection).toString()}`;
}

/** Las personas de una acción masiva en el cuerpo de un POST. */
function selectionBody(selection: ContactSelection): Record<string, unknown> {
    return 'ids' in selection ? { ids: selection.ids } : { ...Object.fromEntries(selectionParams(selection).entries()), all: true };
}

/** Pone o quita etiquetas a varias personas (0.78.0). `full`: las que ya tienen el máximo de etiquetas. */
export function useBulkTags(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ selection, add, remove }: { selection: ContactSelection; add?: string[]; remove?: string[] }) =>
            api.post<{ changed: number; selected: number; full: number }>(`${wsPath(ws)}/contacts/tags`, { ...selectionBody(selection), add, remove }),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: contactKeys.all(ws) });
        },
    });
}

/** Agrega personas a un grupo fijo que ya existe (`segment_id`) o a uno nuevo (`name`). */
export function useAddToGroup(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ selection, segment_id, name }: { selection: ContactSelection; segment_id?: string; name?: string }) => {
            return api.post<{ segment: { id: string; name: string; member_count: number }; added: number; selected: number }>(`${wsPath(ws)}/contacts/group`, {
                ...selectionBody(selection),
                ...(segment_id ? { segment_id } : { name }),
            });
        },
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'segments'] });
        },
    });
}

/** «Guardar como grupo» (K13): los filtros de la lista se vuelven un grupo que se actualiza solo. La búsqueda no se guarda. */
export function useSaveAsGroup(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ filters, name }: { filters: ContactFilters; name: string }) => {
            const params = filtersToParams(filters);
            params.delete('page');
            return api.post<{ segment: { id: string; name: string }; search_ignored: boolean }>(`${wsPath(ws)}/contacts/save-as-group`, {
                ...Object.fromEntries(params.entries()),
                name,
            });
        },
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'segments'] });
        },
    });
}

/* Lo de servicios de una persona (leads, citas y cotizaciones): GET services/contacts/{id}. */

export interface ContactServiceLead {
    id: string;
    stage: string;
    stage_label: string;
    stage_kind: 'open' | 'won' | 'lost';
    temperature: 'hot' | 'warm' | 'cold';
    score: number;
    service: string | null;
    value: string | null;
    /** Lo que ha pagado (0.85.0). */
    paid?: string | null;
    origin: string;
    next_step: string | null;
    next_step_at: string | null;
    first_response_at: string | null;
    created_at: string | null;
    won_at: string | null;
    lost_at: string | null;
    /** El motivo de la lista (0.92.0) y, aparte, lo que se escribió. */
    lost_label?: string | null;
    lost_reason: string | null;
    /** Vino de otro programa sin el servicio (0.92.0): cómo se llamaba allá. */
    need?: string | null;
}

export type ContactAppointmentStatus = 'booked' | 'confirmed' | 'rescheduled' | 'cancelled' | 'completed' | 'no_show';

export interface ContactAppointment {
    id: string;
    status: ContactAppointmentStatus;
    starts_at: string;
    ends_at: string;
    service: string | null;
    staff: string | null;
    channel: string;
    /** Lo que falta por cobrar de una cita reservada con un anticipo (0.82.0); null si no debe nada. */
    balance_due?: string | null;
    currency?: string | null;
}

export interface ContactQuote {
    id: string;
    created_at: string;
    calculator: string | null;
    estimate_min: string | null;
    estimate_max: string | null;
    currency: string;
    lead_id: string | null;
}

export interface ContactServices {
    currency: string;
    leads: ContactServiceLead[];
    appointments: ContactAppointment[];
    quotes: ContactQuote[];
    totals: { won_value: string; appointments_completed: number; appointments_no_show: number; appointments_upcoming: number; quotes: number };
}

export function useContactServices(ws: string, id: string, enabled = true) {
    return useQuery({
        queryKey: contactKeys.part(ws, id, 'services'),
        queryFn: ({ signal }) => api.get<ContactServices>(`${wsPath(ws)}/services/contacts/${encodeURIComponent(id)}`, signal),
        enabled: enabled && id !== '',
        staleTime: 30_000,
    });
}

export function useContactProfile(ws: string, id: string) {
    return useQuery({
        queryKey: contactKeys.profile(ws, id),
        queryFn: ({ signal }) => api.get<ContactProfile>(contact(ws, id), signal),
    });
}

export function useTimeline(ws: string, id: string, groups: string[]) {
    return useInfiniteQuery({
        queryKey: contactKeys.part(ws, id, 'timeline', groups),
        initialPageParam: null as string | null,
        queryFn: ({ pageParam, signal }) => {
            const params = new URLSearchParams();
            for (const g of groups) {
                params.append('groups[]', g);
            }
            if (pageParam !== null) {
                params.set('before', pageParam);
            }
            return api.get<TimelinePage>(`${contact(ws, id)}/timeline?${params.toString()}`, signal);
        },
        getNextPageParam: (last) => last.next_before,
    });
}

export function useContactOrders(ws: string, id: string, page: number, enabled: boolean) {
    return useQuery({
        queryKey: contactKeys.part(ws, id, 'orders', page),
        queryFn: ({ signal }) => api.get<Paginated<ContactOrder>>(`${contact(ws, id)}/orders?page=${page}`, signal),
        placeholderData: keepPreviousData,
        enabled,
    });
}

export function useContactProducts(ws: string, id: string) {
    return useQuery({
        queryKey: contactKeys.part(ws, id, 'products'),
        queryFn: ({ signal }) => api.get<ContactProducts>(`${contact(ws, id)}/products`, signal),
    });
}

export function useContactIdentities(ws: string, id: string) {
    return useQuery({
        queryKey: contactKeys.part(ws, id, 'identities'),
        queryFn: ({ signal }) => api.get<{ identities: ContactIdentity[]; merges: ContactMerge[] }>(`${contact(ws, id)}/identities`, signal),
    });
}

export function useContactPrivacy(ws: string, id: string) {
    return useQuery({
        queryKey: contactKeys.part(ws, id, 'privacy'),
        queryFn: ({ signal }) => api.get<ContactPrivacy>(`${contact(ws, id)}/privacy`, signal),
    });
}

export function useContactNotes(ws: string, id: string) {
    return useQuery({
        queryKey: contactKeys.part(ws, id, 'notes'),
        queryFn: async ({ signal }) => (await api.get<{ data: ContactNote[] }>(`${contact(ws, id)}/notes`, signal)).data,
    });
}

export function useUpdateContact(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: ContactUpdate) => api.patch<ContactProfile>(contact(ws, id), data),
        onSuccess: (profile) => {
            qc.setQueryData(contactKeys.profile(ws, id), profile);
            void qc.invalidateQueries({ queryKey: contactKeys.all(ws) });
        },
    });
}

export function useAddNote(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (body: string) => (await api.post<{ data: ContactNote[] }>(`${contact(ws, id)}/notes`, { body })).data,
        onSuccess: (notes) => qc.setQueryData(contactKeys.part(ws, id, 'notes'), notes),
    });
}

/** Borra una nota. `undo` la devuelve igual (`useRestoreNote`) durante unos minutos. */
export function useDeleteNote(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (noteId: string) => api.delete<{ ok: boolean; undo: string }>(`${wsPath(ws)}/notes/${encodeURIComponent(noteId)}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: contactKeys.part(ws, id, 'notes') }),
    });
}

export function useRestoreNote(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (undo: string) => (await api.post<{ data: ContactNote[] }>(`${wsPath(ws)}/notes/undo`, { undo })).data,
        onSuccess: (notes) => qc.setQueryData(contactKeys.part(ws, id, 'notes'), notes),
    });
}

/** Invalida todo lo del perfil (tras fusionar, revertir o cambiar consentimientos). */
function useInvalidateProfile(ws: string) {
    const qc = useQueryClient();
    return (id: string) => {
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'contact', id] });
        void qc.invalidateQueries({ queryKey: contactKeys.all(ws) });
    };
}

export function useMergeContact(ws: string, id: string) {
    const invalidate = useInvalidateProfile(ws);
    return useMutation({
        mutationFn: (otherId: string) => api.post<ContactProfile & { merge_id: string }>(`${contact(ws, id)}/merge`, { other_id: otherId }),
        onSuccess: () => invalidate(id),
    });
}

/** Posibles duplicados del perfil (0.33.0, K15): el mismo nombre con otro dato; `same_city` los pone primero. */
export type DuplicateRow = ContactListRow & { same_city: boolean };

export function usePossibleDuplicates(ws: string, id: string, enabled: boolean) {
    return useQuery({
        queryKey: contactKeys.part(ws, id, 'duplicates'),
        queryFn: () => api.get<{ data: DuplicateRow[] }>(`${contact(ws, id)}/duplicates`),
        enabled,
        staleTime: 60_000,
    });
}

/** «No es la misma persona»: no se vuelve a sugerir desde ninguno de los dos perfiles. */
export function useDismissDuplicate(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (otherId: string) => api.post<{ ok: boolean }>(`${contact(ws, id)}/duplicates/dismiss`, { other_id: otherId }),
        onSuccess: (_data, otherId) => {
            qc.setQueryData<{ data: DuplicateRow[] }>(contactKeys.part(ws, id, 'duplicates'), (prev) => (prev ? { data: prev.data.filter((r) => r.id !== otherId) } : prev));
            void qc.invalidateQueries({ queryKey: contactKeys.part(ws, otherId, 'duplicates') });
        },
    });
}

export function useRevertMerge(ws: string, id: string) {
    const invalidate = useInvalidateProfile(ws);
    return useMutation({
        mutationFn: (mergeId: string) => api.post<{ ok: boolean; contact_id: string }>(`${wsPath(ws)}/merges/${encodeURIComponent(mergeId)}/revert`),
        onSuccess: () => invalidate(id),
    });
}

export function useRecordConsent(ws: string, id: string) {
    const qc = useQueryClient();
    const invalidate = useInvalidateProfile(ws);
    return useMutation({
        mutationFn: (data: { channel: string; action: 'granted' | 'revoked'; note: string }) => api.post<ContactPrivacy>(`${contact(ws, id)}/consents`, data),
        onSuccess: (privacy) => {
            qc.setQueryData(contactKeys.part(ws, id, 'privacy'), privacy);
            invalidate(id);
        },
    });
}

/* Importación (CSV, Excel o .vcf) ----------------------------------------- */

export type ImportField =
    | 'email'
    | 'phone'
    | 'first_name'
    | 'last_name'
    | 'city'
    | 'region_code'
    | 'country'
    | 'birthday'
    | 'renewal_at'
    | 'tags'
    | 'consent_email'
    | 'consent_whatsapp'
    | 'consent_sms'
    | 'ignore'
    | `custom:${string}`;

/** Cómo se leyeron las fechas de una columna (0.78.0): la primera, su orden y cuántas no se entienden. */
export interface DateColumn {
    raw: string;
    value: string;
    order: 'dmy' | 'mdy';
    unread: number;
}

export interface ImportPreview {
    headers: string[];
    rows: string[][];
    suggested: Record<string, ImportField>;
    fields: ImportField[];
    /** 0.33.0 (K15): el tipo de archivo; el hub convierte el Excel y el .vcf a CSV. */
    kind?: 'csv' | 'xlsx' | 'vcf';
    /** Contactos del .vcf sin teléfono ni correo, que no se importan. */
    dropped?: number;
    /** El archivo pasó del tope de filas: se importan las primeras. */
    truncated?: boolean;
    /** Por encabezado, solo las columnas que traen fechas. */
    dates?: Record<string, DateColumn>;
}

/** Cómo se obtuvo la autorización (ConsentDeclaration::LEGAL_BASES del hub, cumplimiento.md §3.1). */
export const LEGAL_BASES = ['online_form', 'checkout_checkbox', 'written_form', 'recorded_call', 'messaging_optin'] as const;
export type LegalBasis = (typeof LEGAL_BASES)[number];

export interface ImportConsent {
    channels: ConsentChannel[];
    source: string;
    date: string;
    legal_basis?: LegalBasis;
}

export interface ContactImport {
    id: string;
    /** csv o history (consentimiento declarado del historial del plugin) */
    kind?: 'csv' | 'history';
    status: 'queued' | 'running' | 'completed' | 'failed' | (string & {});
    filename: string;
    totals: { rows: number; created: number; updated: number; skipped: number; invalid: number; incomplete?: number; consents?: number };
    /** Las primeras filas de cada clase; `kind` no viene en las importaciones de antes de la 0.78.0. */
    errors: { row: number; message: string; kind?: 'rejected' | 'incomplete' | 'stopped' }[];
    /** Hay un archivo con todas las filas con problemas (7 días) y quien mira lo puede bajar. */
    issues_file?: boolean;
    consent: ImportConsent | null;
    created_at: string | null;
    finished_at: string | null;
}

/** POST multipart con la sesión de Sanctum (lib/api solo envía JSON). */
export async function postMultipart<T>(path: string, form: FormData): Promise<T> {
    const send = async () => {
        await ensureCsrf();
        const xsrf = document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='));
        const headers: Record<string, string> = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        if (xsrf) {
            headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrf.slice('XSRF-TOKEN='.length));
        }
        return fetch(path, { method: 'POST', body: form, headers, credentials: 'same-origin' });
    };
    let response: Response;
    try {
        response = await send();
        if (response.status === 419) {
            await ensureCsrf(true);
            response = await send();
        }
    } catch {
        throw new ApiError(0, 'network', '', {}, null);
    }
    const text = await response.text();
    let parsed: unknown;
    try {
        parsed = text === '' ? null : JSON.parse(text);
    } catch {
        parsed = text;
    }
    if (!response.ok) {
        throw toApiError(response.status, parsed);
    }
    return parsed as T;
}

export function usePreviewImport(ws: string) {
    return useMutation({
        mutationFn: (file: File) => {
            const form = new FormData();
            form.append('file', file);
            return postMultipart<ImportPreview>(`${wsPath(ws)}/contacts/imports/preview`, form);
        },
    });
}

export function useStartImport(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: { file: File; mapping: Record<string, ImportField>; consent: ImportConsent | null }) => {
            const form = new FormData();
            form.append('file', data.file);
            form.append('mapping', JSON.stringify(data.mapping));
            if (data.consent !== null) {
                form.append('consent', JSON.stringify(data.consent));
            }
            return postMultipart<ContactImport>(`${wsPath(ws)}/contacts/imports`, form);
        },
        onSuccess: () => void qc.invalidateQueries({ queryKey: contactKeys.imports(ws) }),
    });
}

export function useImports(ws: string, enabled = true) {
    return useQuery({
        queryKey: contactKeys.imports(ws),
        queryFn: async ({ signal }) => (await api.get<{ data: ContactImport[] }>(`${wsPath(ws)}/contacts/imports`, signal)).data,
        enabled,
    });
}

export function useImport(ws: string, id: string) {
    const qc = useQueryClient();
    return useQuery({
        queryKey: contactKeys.import(ws, id),
        queryFn: async ({ signal }) => {
            const data = await api.get<ContactImport>(`${wsPath(ws)}/contacts/imports/${encodeURIComponent(id)}`, signal);
            if (data.status === 'completed') {
                void qc.invalidateQueries({ queryKey: contactKeys.all(ws) });
            }
            return data;
        },
        refetchInterval: (query) => (query.state.data && ['completed', 'failed'].includes(query.state.data.status) ? false : 1500),
    });
}

/** CSV con las filas que no entraron o entraron incompletas, para corregirlas y subirlas otra vez (0.78.0). */
export function importIssuesUrl(ws: string, id: string): string {
    return `${wsPath(ws)}/contacts/imports/${encodeURIComponent(id)}/issues`;
}

/** Consentimiento del historial que importó el plugin de un sitio (auditoría F7). */
export function useDeclareHistoryConsent(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: { site: string; consent: ImportConsent }) => api.post<ContactImport>(`${wsPath(ws)}/contacts/imports/history`, data),
        onSuccess: () => void qc.invalidateQueries({ queryKey: ['ws', ws, 'contact-imports'] }),
    });
}
