import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useMemo } from 'react';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { examplesFrom, hasLiquid } from './content';
import type { SmsLimits } from './sms';

/* Plantillas y contenido (modulos.md M08). Rutas en hub/routes/api/templates.php. */

export type TemplateChannel = 'email' | 'sms' | 'whatsapp';
export type TemplateCategory = 'marketing' | 'utility' | 'transactional';
export type TemplateStatus = 'draft' | 'ready' | 'archived';

export const CHANNELS: TemplateChannel[] = ['email', 'sms', 'whatsapp'];
export type WaApprovalStatus = 'APPROVED' | 'PENDING' | 'REJECTED' | 'PAUSED' | 'DISABLED' | 'IN_APPEAL' | 'PENDING_DELETION' | 'DELETED' | 'LIMIT_EXCEEDED';
export const CATEGORIES: TemplateCategory[] = ['marketing', 'utility', 'transactional'];

export interface TemplateCheck {
    level: 'error' | 'warning';
    code: string;
    message: string;
}

export interface TemplateSummary {
    id: string;
    channel: TemplateChannel;
    name: string;
    category: TemplateCategory;
    subject: string | null;
    /** Asunto del correo o inicio del SMS, para la lista. */
    excerpt: string | null;
    /** El texto (hasta 280 letras, sin cortar una variable) para la miniatura de la lista (0.61.0); el preencabezado en un correo. */
    preview?: string | null;
    status: TemplateStatus;
    library_key: string | null;
    wa_template_name: string | null;
    /** Estado de la revisión de Meta de la plantilla enlazada; null si no está enlazada. */
    wa_status: WaApprovalStatus | null;
    wa_rejected_reason: string | null;
    /** El rechazo de Meta en palabras y qué cambiar (0.28.0). */
    wa_rejected_text?: string | null;
    wa_rejected_advice?: string | null;
    /** El cambio de una aprobada que Meta revisa o rechazó (0.78.0): mientras tanto sigue saliendo la de antes. */
    wa_change?: WaChange | null;
    /** La campaña de la que es el mensaje (0.62.0); null en una plantilla de Plantillas. */
    campaign_id?: string | null;
    /** En cuántas automatizaciones y campañas se usa (solo en la lista). */
    usage?: { flows: number; campaigns: number } | null;
    /** De qué habla, qué necesita y si es solo para automatizaciones (0.84.0, `TemplateNeeds`; solo en la lista). */
    about?: string[];
    needs?: string[];
    automation_only?: boolean;
    created_at: string | null;
    updated_at: string | null;
}

export interface WaChange {
    status: WaApprovalStatus;
    rejected_reason: string | null;
    rejected_text: string | null;
    rejected_advice: string | null;
}

/** Mapeo de cada parámetro de la plantilla de WhatsApp a una expresión Liquid. */
export interface WaVariables {
    header?: Record<string, string>;
    header_media?: string | null;
    body?: Record<string, string>;
    buttons?: Record<string, string>;
}

export interface TemplateDetail extends TemplateSummary {
    /** La huella de lo que se abrió (0.78.0): va en `base_revision` al guardar. */
    revision?: string;
    preheader: string | null;
    body_mjml: string | null;
    body_html: string | null;
    body_text: string | null;
    /** SMS de hasta 2 partes (cuestan el doble); solo el dueño lo cambia. */
    sms_allow_multipart: boolean;
    /** SMS: largos que el hub usa para contar el peor caso (enlace rastreado, baja, nombre del negocio). */
    sms_limits: SmsLimits | null;
    editor_state: string | null;
    wa_template_id: string | null;
    variables: WaVariables;
    /** Pie y botones del WhatsApp escrito en el editor (0.28.0). */
    wa_compose: WaCompose | null;
    /**
     * ¿Hay número oficial (se envía a Meta) o solo uno no oficial (el texto sale tal cual)? `calls` (0.36.0): se ofrecen
     * «Llamar por WhatsApp» y «Pedir permiso para llamar» (interruptor encendido y un número oficial con las llamadas activas).
     */
    wa_numbers: { official: boolean; text_only: boolean; calls?: boolean } | null;
    checks: TemplateCheck[];
}

export interface WaButton {
    /** `VOICE_CALL`: «Llamar por WhatsApp» (0.36.0), con los días que sirve (`ttl_days`). */
    type: 'URL' | 'QUICK_REPLY' | 'VOICE_CALL';
    text: string;
    url?: string;
    payload?: string;
    ttl_days?: number;
}

export interface WaCompose {
    footer: string | null;
    buttons: WaButton[];
    /** «Pedir permiso para llamar» (0.36.0): Meta pone su botón para aceptar las llamadas; va sin otros botones. */
    call_permission?: boolean;
}

export type TemplateInput = Partial<
    Pick<
        TemplateDetail,
        'name' | 'category' | 'subject' | 'preheader' | 'body_mjml' | 'body_html' | 'body_text' | 'sms_allow_multipart' | 'editor_state' | 'wa_template_id' | 'variables' | 'wa_compose'
    >
> & { status?: 'draft' | 'ready'; channel?: TemplateChannel; base_revision?: string };

export interface WaComponent {
    type: string;
    sub_type?: string;
    index?: number;
    parameters: Record<string, unknown>[];
}

export interface PreviewResult {
    ok: boolean;
    subject: string | null;
    preheader: string | null;
    html: string | null;
    text: string | null;
    whatsapp: { name: string; language: string; components: WaComponent[] } | null;
    sms: { encoding: 'GSM-7' | 'UCS-2'; length: number; segments: number } | null;
    checks: TemplateCheck[];
    contact: { id: string; name: string } | null;
    /** WhatsApp escrito en el editor: pie y botones para la burbuja. */
    wa_compose?: WaCompose | null;
}

export interface LibraryEntry {
    key: string;
    name: string;
    flow: number;
    channel: 'email' | 'sms';
    category: TemplateCategory;
    description: string;
    subject: string | null;
    preheader: string | null;
    text: string | null;
    has_industry_copy: boolean;
    installed_id: string | null;
}

export interface LibraryResponse {
    industry: string | null;
    industries: string[];
    data: LibraryEntry[];
}

export interface VariableItem {
    expr: string;
    label: string;
    example: string;
    phase?: number;
}

export interface VariableGroup {
    key: string;
    label: string;
    items: VariableItem[];
}

export interface WaSlots {
    header: string[];
    header_media: 'image' | 'video' | 'document' | null;
    body: string[];
    buttons: { index: number; type: string; text: string; needs_value: boolean }[];
}

export interface WaSource {
    id: string;
    name: string;
    language: string;
    category: string;
    status: string;
    slots: WaSlots;
    components: { type: string; format?: string; text?: string; buttons?: { type: string; text?: string; url?: string }[] }[];
}

export interface BusinessProfile {
    name: string;
    address: string;
    contact: string;
    whatsapp: string;
    logo_url: string;
}

const base = (ws: string) => `${wsPath(ws)}/templates`;
export const templateKeys = {
    all: (ws: string) => ['ws', ws, 'templates'] as const,
    lists: (ws: string) => ['ws', ws, 'templates', 'list'] as const,
    list: (ws: string, filters: object) => ['ws', ws, 'templates', 'list', filters] as const,
    one: (ws: string, id: string) => ['ws', ws, 'templates', 'one', id] as const,
    library: (ws: string, industry: string | null) => ['ws', ws, 'templates', 'library', industry] as const,
};
const keys = templateKeys;

export function useTemplates(ws: string, filters: { channel?: TemplateChannel | ''; status?: TemplateStatus | 'all' | ''; q?: string } = {}) {
    const params = new URLSearchParams();
    if (filters.channel) params.set('channel', filters.channel);
    if (filters.status) params.set('status', filters.status);
    if (filters.q) params.set('q', filters.q);
    const qs = params.toString();
    return useQuery({
        queryKey: keys.list(ws, filters),
        queryFn: ({ signal }) => api.get<{ data: TemplateSummary[]; meta?: { whatsapp_connected: boolean; whatsapp_text_only?: boolean } }>(`${base(ws)}${qs ? `?${qs}` : ''}`, signal),
        placeholderData: keepPreviousData,
    });
}

export function useTemplate(ws: string, id: string) {
    return useQuery({
        queryKey: keys.one(ws, id),
        queryFn: ({ signal }) => api.get<TemplateDetail>(`${base(ws)}/${id}`, signal),
        staleTime: Infinity,
    });
}

/** Lo que el editor necesita para empezar una en blanco (los números de WhatsApp, los topes del SMS), sin crear nada (0.84.0). */
export function useBlankTemplate(ws: string, channel: TemplateChannel) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'blank', channel],
        queryFn: ({ signal }) => api.get<TemplateDetail>(`${base(ws)}/blank?channel=${channel}`, signal),
        staleTime: Infinity,
    });
}

/** Guarda la del editor: con `id` vacío (en blanco) la crea; después la cambia. */
export function useSaveTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, channel, data }: { id: string; channel: TemplateChannel; data: TemplateInput }) =>
            id === '' ? api.post<TemplateDetail>(base(ws), { channel, ...data }) : api.patch<TemplateDetail>(`${base(ws)}/${id}`, data),
        onSuccess: (t) => {
            qc.setQueryData(keys.one(ws, t.id), t);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates', 'list'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates', 'library'] });
        },
    });
}

export function useCreateTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: TemplateInput & { channel: TemplateChannel; name: string }) => api.post<TemplateDetail>(base(ws), data),
        onSuccess: (t) => {
            qc.setQueryData(keys.one(ws, t.id), t);
            void qc.invalidateQueries({ queryKey: keys.all(ws) });
        },
    });
}

export function useUpdateTemplate(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: TemplateInput) => api.patch<TemplateDetail>(`${base(ws)}/${id}`, data),
        onSuccess: (t) => {
            qc.setQueryData(keys.one(ws, id), t);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates', 'list'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'templates', 'library'] });
        },
    });
}

export function useDuplicateTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<TemplateDetail>(`${base(ws)}/${id}/duplicate`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.all(ws) }),
    });
}

export function useArchiveTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete<{ ok: true }>(`${base(ws)}/${id}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.all(ws) }),
    });
}

export function useRestoreTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.patch<TemplateDetail>(`${base(ws)}/${id}`, { status: 'draft' }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.all(ws) }),
    });
}

/** Vista previa de una plantilla guardada (con datos de ejemplo o un contacto real). */
export function usePreviewTemplate(ws: string, id: string) {
    return useMutation({
        mutationFn: (contactId: string | null) => api.post<PreviewResult>(`${base(ws)}/${id}/preview`, contactId ? { contact_id: contactId } : {}),
    });
}

/**
 * La vista previa de una plantilla guardada para su miniatura en la lista (0.61.0): como consulta (se guarda en caché por
 * plantilla y versión) y solo cuando se ve en pantalla (`enabled`).
 */
export function useTemplateThumbnail(ws: string, id: string, version: string | null, enabled: boolean) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'thumbnail', id, version],
        queryFn: () => api.post<PreviewResult>(`${base(ws)}/${id}/preview`, {}),
        enabled,
        staleTime: 10 * 60_000,
        retry: false,
    });
}

/** Vista previa de lo que hay en el editor, sin guardar. */
export function usePreviewDraft(ws: string) {
    return useMutation({
        mutationFn: (draft: TemplateInput & { channel: TemplateChannel; contact_id?: string | null; real?: boolean }) => api.post<PreviewResult>(`${base(ws)}/preview`, draft),
    });
}

/**
 * El asunto y el preencabezado con los datos de ejemplo (0.59.0): lo que el cliente ve en su bandeja, debajo de los
 * campos del editor de correo. Solo cuando alguno lleva Liquid; el borrador va sin cuerpo (el hub lo renderiza igual).
 */
export function useSubjectPreview(ws: string, subject: string, preheader: string) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'subject-preview', subject, preheader],
        enabled: hasLiquid(subject) || hasLiquid(preheader),
        staleTime: 60_000,
        retry: false,
        placeholderData: keepPreviousData,
        queryFn: () => api.post<PreviewResult>(`${base(ws)}/preview`, { channel: 'email', subject, preheader, body_html: '', inbox: true }),
    });
}

export interface TestSendResult {
    sent: boolean;
    to: string;
    message: string;
}

/** Envía lo que hay en el editor (con datos de ejemplo) a una dirección, por el canal de correo del espacio de trabajo. */
export function useTestSendDraft(ws: string) {
    return useMutation({
        mutationFn: (draft: { subject: string; preheader: string; category: TemplateCategory; body_html: string; to: string }) => api.post<TestSendResult>(`${base(ws)}/test-send`, draft),
    });
}

/** Los datos de ejemplo del catálogo por ruta (`contacto.nombre` → «Laura»), para leer los textos sin Liquid (0.61.0). */
export function useVariableExamples(ws: string): Record<string, string> {
    const catalog = useVariableCatalog(ws);
    return useMemo(() => examplesFrom(catalog.data), [catalog.data]);
}

export function useVariableCatalog(ws: string) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'variables'],
        queryFn: ({ signal }) => api.get<{ groups: VariableGroup[] }>(`${base(ws)}/variables`, signal),
        select: (r) => r.groups,
        staleTime: Infinity,
    });
}

/** Un producto del carrusel del correo tal como se ve en el editor (`GET templates/catalog`). */
export interface EmailCatalogProduct {
    id: string;
    name: string;
    image: string | null;
    url: string | null;
    /** El precio que paga hoy (el de oferta si lo hay). */
    price: string;
    /** Se muestra con «+ IVA» al final (0.98.0). */
    plus_tax?: boolean;
    regular_price: string | null;
    on_sale: boolean;
    currency: string;
}

/** Lo que ofrece el carrusel: si hay tienda, cuántos productos tiene cada lista, las categorías y los de la lista elegida. */
export interface EmailCatalog {
    available: boolean;
    lists: { novedades: number; en_oferta: number };
    categories: { id: string; name: string; count: number }[];
    list: string;
    products: EmailCatalogProduct[];
}

export function useEmailCatalog(ws: string, list: string | null, enabled = true) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'catalog', list],
        queryFn: ({ signal }) => api.get<EmailCatalog>(`${base(ws)}/catalog?list=${encodeURIComponent(list ?? 'novedades')}`, signal),
        enabled: enabled && list !== null,
        placeholderData: keepPreviousData,
        staleTime: 60_000,
    });
}

export function useLibrary(ws: string, industry: string | null) {
    return useQuery({
        queryKey: keys.library(ws, industry),
        queryFn: ({ signal }) => api.get<LibraryResponse>(`${base(ws)}/library${industry ? `?industry=${encodeURIComponent(industry)}` : ''}`, signal),
    });
}

export function useLibraryPreview(ws: string, key: string | null, industry: string | null) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'library-preview', key, industry],
        queryFn: ({ signal }) => api.get<PreviewResult>(`${base(ws)}/library/${key}/preview${industry ? `?industry=${encodeURIComponent(industry)}` : ''}`, signal),
        enabled: key !== null,
        staleTime: 5 * 60_000,
    });
}

export function useInstallFromLibrary(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ key, industry, copy }: { key: string; industry: string | null; copy?: boolean }) =>
            api.post<TemplateDetail>(`${base(ws)}/library/${key}`, { industry, copy: copy ?? false }),
        onSuccess: (t) => {
            qc.setQueryData(keys.one(ws, t.id), t);
            void qc.invalidateQueries({ queryKey: keys.all(ws) });
        },
    });
}

export function useWaSources(ws: string, enabled = true) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'wa-sources'],
        queryFn: ({ signal }) => api.get<{ data: WaSource[] }>(`${base(ws)}/wa-sources`, signal),
        select: (r) => r.data,
        enabled,
    });
}

export function useBusinessProfile(ws: string, enabled = true) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'business-profile'],
        queryFn: ({ signal }) => api.get<BusinessProfile>(`${base(ws)}/business-profile`, signal),
        enabled,
    });
}

export function useUpdateBusinessProfile(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: Partial<BusinessProfile>) => api.put<BusinessProfile>(`${base(ws)}/business-profile`, data),
        onSuccess: (p) => qc.setQueryData(['ws', ws, 'templates', 'business-profile'], p),
    });
}

/** Búsqueda de contactos para la vista previa (API de Contactos, M03). */
export function useContactSearch(ws: string, q: string, enabled: boolean) {
    return useQuery({
        queryKey: ['ws', ws, 'templates', 'contact-search', q],
        queryFn: ({ signal }) =>
            api.get<{ data: { id: string; name: string; email: string | null; city: string | null }[] }>(`${wsPath(ws)}/contacts?q=${encodeURIComponent(q)}&per_page=10`, signal),
        select: (r) => r.data,
        enabled: enabled && q.trim().length >= 2,
        staleTime: 30_000,
    });
}

/** «Crear con IA» del editor de correo (0.63.0): los textos del correo por secciones (`ContentWriter::email`), sin HTML. */
export function useAiEmail(ws: string) {
    return useMutation({
        mutationFn: (brief: AiEmailBrief) => api.post<AiEmail>(`${wsPath(ws)}/copilot/content/email`, brief),
    });
}

/** El correo de la IA con los datos de ejemplo (el HTML ya compilado en el editor), para verlo antes de usarlo. */
export function useAiEmailPreview(ws: string) {
    return useMutation({
        mutationFn: (v: { category: TemplateCategory; subject: string; preheader: string; body_html: string }) => api.post<PreviewResult>(`${base(ws)}/preview`, { channel: 'email', ...v }),
    });
}

/* «Crear con IA» del editor de correo: el pedido (`CopilotController::email`) y lo que responde (`ContentWriter::email`). */

export type AiEmailKind = 'promo' | 'news' | 'welcome' | 'reminder' | 'thanks' | 'other';

export type AiEmailLink = 'store' | 'whatsapp' | 'book';
export type AiProductSource = 'para_ti' | 'mas_vendidos' | 'novedades' | 'en_oferta';
export type AiEmailCategory = 'marketing' | 'utility';

export interface AiButton {
    label: string;
    link: AiEmailLink;
}

export type AiEmailSection =
    | { type: 'hero'; title: string; text: string; button: AiButton | null }
    | { type: 'text'; title: string | null; text: string }
    | { type: 'features'; title: string | null; items: { title: string; text: string }[] }
    | { type: 'image_text'; title: string; text: string; button: AiButton | null }
    | { type: 'button'; button: AiButton }
    | { type: 'faq'; title: string | null; items: { q: string; a: string }[] }
    | { type: 'products'; title: string; source: AiProductSource }
    | { type: 'coupon'; title: string; text: string }
    | { type: 'book'; title: string; text: string; button: AiButton | null }
    | { type: 'whatsapp'; text: string; label: string }
    | { type: 'signature'; text: string };

/** Lo que responde el hub. */
export interface AiEmail {
    id: string;
    subject: string;
    preheader: string;
    sections: AiEmailSection[];
    /** Lo que se pidió y la IA no escribió para no inventar, en una frase; null si no dejó nada. */
    left_out: string | null;
}

/** El pedido que se manda al hub. */
export interface AiEmailBrief {
    goal: string;
    offer: string | null;
    audience: string | null;
    kind: AiEmailKind;
    category: AiEmailCategory;
}
