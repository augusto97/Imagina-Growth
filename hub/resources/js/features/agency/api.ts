import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys as appKeys, wsPath } from '@/api/queries';
import type { AgencyRole, WorkspaceRole } from '@/api/types';
import { postMultipart } from '@/features/contacts/api';
import type { AccessProfile } from '@/features/platform/accessProfiles';
import { api } from '@/lib/api';

/* Capa de agencia (modulos.md M22). Rutas en hub/routes/api/agency.php. */

export type HealthStatus = 'healthy' | 'degraded' | 'disconnected' | 'no_sites';

/* Salud por conversaciones (0.31.0, A4): `ClientConversations` y `ClientHealth` en el hub. */
export type ClientLevel = 'critical' | 'attention' | 'ok';
export type ClientSignal =
    | 'whatsapp_down'
    | 'ai_unavailable'
    | 'fallen'
    | 'waiting_long'
    | 'whatsapp_problem'
    | 'waiting'
    | 'agent_off'
    | 'no_whatsapp'
    | 'setup'
    | 'site_disconnected'
    | 'site_degraded';
export type WhatsappState = 'active' | 'problem' | 'down' | 'none' | 'not_in_plan';
export type AgentState = 'on' | 'off' | 'no_ai' | 'not_in_plan';

export interface ClientConversations {
    whatsapp: { state: WhatsappState; accounts: number; active: number };
    agent: { state: AgentState; mode: 'off' | 'assist' | 'auto'; ai_reason: 'disabled' | 'plan' | 'budget' | 'own_key' | 'own_models' | 'own_error' | 'own_budget' | null };
    waiting: { count: number; oldest_since: string | null; minutes: number | null };
    setup: { finished: boolean; completed: number; total: number } | null;
    /** null mientras se calculan sus cifras. */
    sales: { currency: string; total: string; orders: number } | null;
}

/** Las citas que se agendaron este mes y cuánto costó en anuncios cada persona que llegó (`AdVisitsBrief` en el hub). */
export interface ClientVisits {
    currency: string;
    visits: number;
    arrived: number;
    upcoming: number;
    unmarked: number;
    spend: string | null;
    cost_per_arrival: string | null;
}

export interface ClientState {
    level: ClientLevel;
    reason: ClientSignal | null;
    signals: ClientSignal[];
    urgency: number;
}
export type PortableKind = 'flow' | 'segment' | 'widget' | 'template' | 'campaign' | 'agent';
export const PORTABLE_KINDS: PortableKind[] = ['flow', 'segment', 'widget', 'template', 'campaign', 'agent'];

export interface AgencyClient {
    id: string;
    name: string;
    account: { id: string; name: string } | null;
    country: string;
    currency: string;
    /** Sus cifras todavía se calculan (0.84.0): sin dinero, sin ventas por chat y sin plan, nunca en ceros. */
    pending: boolean;
    /** No se pudieron calcular hace un momento; el hub lo intenta otra vez en un rato. */
    failed: boolean;
    health: { status: HealthStatus; sites: number; connected: number; last_event_at: string | null; minutes_since_event: number | null };
    money: {
        currency: string;
        total: string;
        orders: number;
        store_total: string;
        share_pct: number;
        previous_total: string;
        delta_pct: number | null;
        top_module: string | null;
    } | null;
    /** Sus citas del mes (0.94.0); null sin agenda o sin citas. Lo que se guardó antes de esa versión no las trae. */
    visits?: ClientVisits | null;
    critical_insights: number;
    usage: { plan: string | null; metric: 'orders' | 'contacts'; used: number | null; limit: number | null; pct: number | null };
    billing: { status: string | null; trial_ends_at: string | null; grace_ends_at: string | null };
    conversations: ClientConversations;
    /** Lo que se le cayó, con las palabras del aviso (0.87.0). `covers`: la señal general que ya cuenta con más detalle. */
    fallen: { text: string; covers: ClientSignal | null }[];
    state: ClientState;
}

export interface AgencyOverview {
    /** `earnings`: quien mira ve lo que gana la agencia (0.94.0); las cifras van aparte, en `earnings/api.ts`. */
    accounts: { id: string; name: string; billing_status: string | null; can_manage: boolean; earnings?: boolean }[];
    clients: AgencyClient[];
    totals: {
        clients: number;
        money_by_currency: Record<string, number>;
        critical_insights: number;
        disconnected: number;
        over_limit: number;
        needs_attention: number;
        waiting: number;
        pending: number;
    };
    /** Hay cifras calculándose: se vuelve a preguntar (`overviewPoll`). */
    refreshing: boolean;
}

export interface AgencyTemplate {
    id: string;
    account_id: string;
    kind: PortableKind;
    name: string;
    description: string | null;
    source_workspace: string | null;
    includes: { templates: number; segments: number };
    warnings: string[];
    created_at: string | null;
    updated_at: string | null;
}

export interface ApplyResult {
    workspace_id: string;
    workspace: string;
    ok: boolean;
    kind?: PortableKind;
    id?: string;
    name?: string;
    warnings?: string[];
    error?: string;
}

export interface ReportSummary {
    id: string;
    period: string;
    month: string;
    currency: string;
    generated: number;
    change_pct: number | null;
    summary_source: 'ai' | 'fallback' | null;
    has_pdf: boolean;
    /** Hasta qué día tiene datos si se armó antes de terminar el mes (borrador, AAAA-MM-DD); null si está completo. */
    data_until: string | null;
    /** El mes sigue corriendo: mandarlo pide confirmar (`draft: true`). */
    in_progress: boolean;
    sent_at: string | null;
    recipients: { count: number; masked: string[] };
    created_at: string | null;
    summary?: string | null;
}

/** En qué va el reporte de un cliente ese mes («Revisar antes de enviar», 0.29.0). */
export type ReviewStatus = 'sent' | 'queued' | 'failed' | 'draft' | 'ready' | 'pending';

export interface ReportReview {
    status: ReviewStatus;
    /** Por qué no salió (`no_recipients`, `error`), solo con `failed`. */
    error: string | null;
    /** La nota de la agencia para ese mes (va en el PDF). */
    note: string | null;
    note_at: string | null;
    /** La nota se cambia hasta que el reporte sale. */
    editable: boolean;
}

export interface AgencyReportRow {
    workspace_id: string;
    workspace: string;
    period: string;
    owners: number;
    /** El mes todavía no termina en la zona horaria del cliente: no sale en lote. */
    in_progress: boolean;
    report: ReportSummary | null;
    review: ReportReview;
}

export type SendAllCounts = { queued: number; already_sent: number; already_queued: number; draft: number };

export interface DomainRecord {
    type: 'CNAME' | 'TXT';
    name: string;
    value: string;
}

export interface CustomDomain {
    id: string;
    host: string;
    purpose: 'panel' | 'links' | 'booking' | 'tracking';
    workspace: string | null;
    status: 'pending' | 'verified' | 'failed';
    verified_at: string | null;
    last_error: string | null;
    records: DomainRecord[];
}

export interface BrandingForm {
    brand_name: string | null;
    logo_url?: string | null;
    primary_color: string | null;
    sender_name: string | null;
    sender_email: string | null;
    support_email: string | null;
    white_label: boolean;
}

export interface AgencyBrandingAccount {
    id: string;
    name: string;
    can_manage: boolean;
    branding: BrandingForm;
    sender_verified_in: number;
    workspaces: { id: string; name: string }[];
    domains: CustomDomain[];
    cname_target: string;
}

/** Para qué negocio es un kit (0.31.0, A3): el cliente nuevo queda con ese tipo si aún no lo eligió. */
export type KitBusiness = 'store' | 'services' | 'both';

/** Una estrategia prendida de un cliente que se puede copiar, con las piezas que viajan. */
export interface CopyableStrategy {
    key: string;
    name: string;
    goal: string;
    audience: KitBusiness;
    pieces: { kind: 'flow' | 'widget'; id: string; name: string }[];
    /** Tiene partes que no se copian (programas, reseñas, el agente): se configuran al prenderla. */
    partial: boolean;
}

/** Lo que pasó en cada cliente de destino al copiar una estrategia. */
export interface StrategyCopyResult {
    workspace_id: string;
    workspace: string;
    ok: boolean;
    key?: string;
    name?: string;
    items?: { kind: string; id: string; name: string }[];
    warnings?: string[];
    error?: string;
}

/** Un kit de la agencia: el agente y varias estrategias para empezar un cliente nuevo. */
export interface AgencyKit {
    id: string;
    account_id: string;
    name: string;
    description: string | null;
    business: KitBusiness;
    agent: boolean;
    strategies: string[];
    warnings: string[];
    source_workspace: string | null;
    created_at: string | null;
}

/** Lo que el kit dejó en el cliente nuevo, todo en borrador. */
export interface KitApplied {
    name: string;
    items: { kind: 'agent' | 'strategy'; name: string }[];
    warnings: string[];
}

export interface NewKit {
    source_workspace: string;
    name: string;
    description?: string;
    business: KitBusiness;
    agent: boolean;
    strategies: string[];
}

const base = (ws: string) => `${wsPath(ws)}/agency`;
const keys = {
    overview: (ws: string) => ['ws', ws, 'agency', 'overview'] as const,
    templates: (ws: string) => ['ws', ws, 'agency', 'templates'] as const,
    kits: (ws: string) => ['ws', ws, 'agency', 'kits'] as const,
    strategies: (ws: string, client: string) => ['ws', ws, 'agency', 'strategies', client] as const,
    items: (ws: string, client: string, kind: string) => ['ws', ws, 'agency', 'items', client, kind] as const,
    reports: (ws: string, month: string) => ['ws', ws, 'agency', 'reports', month] as const,
    branding: (ws: string) => ['ws', ws, 'agency', 'branding'] as const,
    clientReports: (ws: string) => ['ws', ws, 'reports'] as const,
};

/**
 * Cada cuánto se vuelve a pedir el tablero mientras el hub calcula las cifras que faltan (0.84.0): cada 3 segundos y, si ya va un
 * minuto, cada medio minuto. Con todo calculado no se pregunta más.
 */
export function overviewPoll(data: { refreshing: boolean } | undefined, answers: number): number | false {
    return data?.refreshing ? (answers <= 20 ? 3000 : 30_000) : false;
}

export function useAgencyOverview(ws: string) {
    return useQuery({
        queryKey: keys.overview(ws),
        queryFn: ({ signal }) => api.get<AgencyOverview>(`${base(ws)}/overview?partial=1`, signal),
        refetchInterval: (q) => overviewPoll(q.state.data, q.state.dataUpdateCount),
    });
}

export interface NewAgencyClient {
    account_id: string;
    name: string;
    country: string;
    currency: string;
    timezone: string;
    invite_email?: string;
    /** 0.67.1: cualquier perfil del negocio; sin elegir, administrador. */
    invite_role?: AccessProfile;
    /** Un kit de la misma agencia: el cliente nace con el agente y las estrategias en borrador. */
    kit_id?: string;
}

/** Alta de un cliente de la agencia: un espacio nuevo en su cuenta y, si se da, la invitación al dueño. */
export function useCreateAgencyClient(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: NewAgencyClient) =>
            api.post<{ workspace_id: string; name: string; invite_url: string | null; kit: KitApplied | null }>(`${base(ws)}/clients`, body),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: keys.overview(ws) });
            void qc.invalidateQueries({ queryKey: ['me'] });
        },
    });
}

export function useEnterClient(ws: string) {
    return useMutation({
        mutationFn: ({ client, reason }: { client: string; reason?: string }) =>
            api.post<{ workspace_id: string; support_session: string | null }>(`${base(ws)}/clients/${encodeURIComponent(client)}/enter`, { reason }),
    });
}

export function useClientItems(ws: string, client: string, kind: PortableKind) {
    return useQuery({
        queryKey: keys.items(ws, client, kind),
        enabled: client !== '',
        queryFn: ({ signal }) =>
            api.get<{ items: { id: string; name: string; detail: string | null }[] }>(`${base(ws)}/clients/${encodeURIComponent(client)}/items?kind=${kind}`, signal),
    });
}

export function useAgencyTemplates(ws: string) {
    return useQuery({ queryKey: keys.templates(ws), queryFn: ({ signal }) => api.get<{ templates: AgencyTemplate[] }>(`${base(ws)}/templates`, signal) });
}

export function useSaveTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { source_workspace: string; kind: PortableKind; id: string; name?: string; description?: string }) =>
            api.post<{ template: AgencyTemplate }>(`${base(ws)}/templates`, body),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.templates(ws) }),
    });
}

export function useApplyTemplate(ws: string) {
    return useMutation({
        mutationFn: ({ template, workspaces, name }: { template: string; workspaces: string[]; name?: string }) =>
            api.post<{ results: ApplyResult[] }>(`${base(ws)}/templates/${encodeURIComponent(template)}/apply`, { workspaces, name }),
    });
}

export function useCopyBetweenClients(ws: string) {
    return useMutation({
        mutationFn: (body: { source_workspace: string; kind: PortableKind; id: string; workspaces: string[] }) =>
            api.post<{ results: ApplyResult[] }>(`${base(ws)}/copy`, body),
    });
}

export function useDeleteTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (template: string) => api.delete<{ ok: boolean }>(`${base(ws)}/templates/${encodeURIComponent(template)}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.templates(ws) }),
    });
}

/** Las estrategias prendidas de un cliente que se pueden copiar a otros o guardar en un kit. */
export function useClientStrategies(ws: string, client: string) {
    return useQuery({
        queryKey: keys.strategies(ws, client),
        enabled: client !== '',
        queryFn: ({ signal }) => api.get<{ strategies: CopyableStrategy[] }>(`${base(ws)}/clients/${encodeURIComponent(client)}/strategies`, signal),
    });
}

/** «Copiar esta estrategia a…»: llega en borrador a cada cliente; uno que falla no detiene a los demás. */
export function useCopyStrategy(ws: string) {
    return useMutation({
        mutationFn: (body: { source_workspace: string; strategy: string; workspaces: string[] }) =>
            api.post<{ results: StrategyCopyResult[] }>(`${base(ws)}/strategies/copy`, body),
    });
}

export function useAgencyKits(ws: string, enabled = true) {
    return useQuery({ queryKey: keys.kits(ws), enabled, queryFn: ({ signal }) => api.get<{ kits: AgencyKit[] }>(`${base(ws)}/kits`, signal) });
}

export function useSaveKit(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: NewKit) => api.post<{ kit: AgencyKit }>(`${base(ws)}/kits`, body),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.kits(ws) }),
    });
}

export function useDeleteKit(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (kit: string) => api.delete<{ ok: boolean }>(`${base(ws)}/kits/${encodeURIComponent(kit)}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.kits(ws) }),
    });
}

export function useAgencyReports(ws: string, month: string) {
    return useQuery({
        queryKey: keys.reports(ws, month),
        queryFn: ({ signal }) => api.get<{ month: string; clients: AgencyReportRow[] }>(`${base(ws)}/reports?month=${month}`, signal),
        // Mientras alguno está en cola, se vuelve a pedir para ver cómo termina.
        refetchInterval: (q) => (q.state.data?.clients.some((c) => c.review.status === 'queued') ? 5000 : false),
    });
}

/* La nota de la agencia de un cliente y mes (409 si el reporte ya salió). */
export function useAgencyReportNote(ws: string, month: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ client, note }: { client: string; note: string }) =>
            api.put<{ client: AgencyReportRow }>(`${base(ws)}/reports/${encodeURIComponent(client)}/note`, { month, note }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.reports(ws, month) }),
    });
}

/* «Enviar a todos»: uno por cliente y mes; no reenvía lo enviado ni repite lo que está en cola. */
export function useAgencySendAll(ws: string, month: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ month: string; counts: SendAllCounts; clients: AgencyReportRow[] }>(`${base(ws)}/reports/send-all`, { month }),
        onSuccess: (res) => qc.setQueryData(keys.reports(ws, month), { month: res.month, clients: res.clients }),
    });
}

/** «Revisar antes de enviar»: el PDF tal como va a salir, con la nota, sin guardarlo. */
export const agencyReportPreviewUrl = (ws: string, client: string, month: string) =>
    `${base(ws)}/reports/${encodeURIComponent(client)}/preview?month=${encodeURIComponent(month)}`;

export function useAgencyGenerateReport(ws: string, month: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ client, send }: { client: string; send: boolean }) =>
            api.post<{ report: ReportSummary; sent: { status: string; count: number } | null }>(`${base(ws)}/reports/${encodeURIComponent(client)}/generate`, { month, send }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.reports(ws, month) }),
    });
}

export function useAgencySendReport(ws: string, month: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ client, report, draft = false }: { client: string; report: string; draft?: boolean }) =>
            api.post<{ sent: { status: string; count: number } }>(`${base(ws)}/reports/${encodeURIComponent(client)}/${encodeURIComponent(report)}/send`, { draft }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.reports(ws, month) }),
    });
}

export const agencyReportPdfUrl = (ws: string, client: string, report: string) =>
    `${base(ws)}/reports/${encodeURIComponent(client)}/${encodeURIComponent(report)}/pdf`;

export function useAgencyBranding(ws: string) {
    return useQuery({ queryKey: keys.branding(ws), queryFn: ({ signal }) => api.get<{ accounts: AgencyBrandingAccount[] }>(`${base(ws)}/branding`, signal) });
}

/** La marca sale en el menú lateral desde /me y el espacio de trabajo: se recargan los dos. */
function refreshBranding(qc: ReturnType<typeof useQueryClient>, ws: string): void {
    void qc.invalidateQueries({ queryKey: ['ws', ws] });
    void qc.invalidateQueries({ queryKey: ['me'] });
}

export function useUpdateBranding(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ account, body }: { account: string; body: Omit<BrandingForm, 'logo_url'> }) =>
            api.put<{ ok: boolean }>(`${base(ws)}/branding/${encodeURIComponent(account)}`, body),
        onSuccess: () => refreshBranding(qc, ws),
    });
}

export function useUploadLogo(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ account, file }: { account: string; file: File }) => {
            const form = new FormData();
            form.append('logo', file);
            return postMultipart<{ logo_url: string }>(`${base(ws)}/branding/${encodeURIComponent(account)}/logo`, form);
        },
        onSuccess: () => refreshBranding(qc, ws),
    });
}

export function useDeleteLogo(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (account: string) => api.delete<{ ok: boolean }>(`${base(ws)}/branding/${encodeURIComponent(account)}/logo`),
        onSuccess: () => refreshBranding(qc, ws),
    });
}

export function useAddDomain(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { account_id: string; host: string; purpose: CustomDomain['purpose']; workspace_id?: string }) =>
            api.post<{ domain: CustomDomain }>(`${base(ws)}/domains`, body),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.branding(ws) }),
    });
}

export function useVerifyDomain(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (domain: string) => api.post<{ domain: CustomDomain }>(`${base(ws)}/domains/${encodeURIComponent(domain)}/verify`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.branding(ws) }),
    });
}

export function useDeleteDomain(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (domain: string) => api.delete<{ ok: boolean }>(`${base(ws)}/domains/${encodeURIComponent(domain)}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.branding(ws) }),
    });
}

/* Vista del cliente: sus reportes mensuales. */
export function useClientReports(ws: string) {
    return useQuery({
        queryKey: keys.clientReports(ws),
        queryFn: ({ signal }) => api.get<{ reports: ReportSummary[]; can_manage: boolean; last_month: string }>(`${wsPath(ws)}/reports`, signal),
    });
}

export function useGenerateClientReport(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ month, send }: { month: string; send: boolean }) =>
            api.post<{ report: ReportSummary; sent: { status: string; count: number } | null }>(`${wsPath(ws)}/reports/generate`, { month, send }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.clientReports(ws) }),
    });
}

export function useResendClientReport(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ report, draft = false }: { report: string; draft?: boolean }) =>
            api.post<{ sent: { status: string; count: number } }>(`${wsPath(ws)}/reports/${encodeURIComponent(report)}/send`, { draft }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: keys.clientReports(ws) }),
    });
}

export const clientReportPdfUrl = (ws: string, report: string) => `${wsPath(ws)}/reports/${encodeURIComponent(report)}/pdf`;

export interface PublicBranding {
    name: string;
    logo_url: string | null;
    primary_color: string | null;
    white_label: boolean;
    /** El dominio es de una agencia (si no, la marca es la de la plataforma). */
    agency?: boolean;
}

/** La marca de la pantalla de ingreso según el dominio (marca blanca). */
export function usePublicBranding(enabled: boolean) {
    return useQuery({
        queryKey: ['public', 'branding'],
        enabled,
        staleTime: Infinity,
        retry: false,
        queryFn: ({ signal }) => api.get<{ branding: PublicBranding }>('/api/public/branding', signal),
    });
}

/* ── Agencia → Equipo (0.87.0): quién entra a los negocios de todos los clientes ─────────────────────────────────────────── */

export interface AgencyTeamPerson {
    id: string;
    name: string;
    /** Tapado para quien no lo puede cambiar. */
    email: string;
    role: AgencyRole;
    /** La única persona dueña de la agencia: ni se quita ni cambia de perfil hasta que haya otra. */
    only_owner: boolean;
    two_factor_enabled: boolean;
    last_login_at: string | null;
    /** Los negocios de la agencia donde además es del equipo: ahí sigue entrando sin este acceso. */
    teams: { id: string; name: string; role: WorkspaceRole; only_owner: boolean }[];
    /** Salió del equipo de un negocio y todavía entra a los clientes: lo decide el dueño de la agencia. */
    removed: { at: string; business: string; by_you: boolean } | null;
    /** Las claves de la API que creó y todavía sirven, por negocio. */
    keys: { id: string; business: string; count: number }[];
}

export interface AgencyTeamInvitation {
    id: string;
    email: string;
    role: AgencyRole;
    /** El negocio de cuyo equipo va a ser. */
    business: string;
    /** Quién la mandó. */
    by: string | null;
    expires_at: string;
    expired: boolean;
}

export interface AgencyTeamAccount {
    id: string;
    name: string;
    can_manage: boolean;
    /** Los nombres de sus dueños: a quién pedirle un cambio. */
    owners: string[];
    businesses: number;
    /** A qué negocio va la invitación de alguien nuevo; null si quien mira no es del equipo de ninguno donde pueda invitar. */
    invite_to: string | null;
    people: AgencyTeamPerson[];
    invitations: AgencyTeamInvitation[];
}

/** Lo que pasó al agregar: ya entra (`added`), le llegó la invitación (`invited`) o solo es del equipo de un cliente y falta confirmar (`confirm`). */
export type AddAgencyResult = { status: 'added'; name: string } | { status: 'invited'; business: string; invite_url: string } | { status: 'confirm'; name: string; teams: string[] };

export const agencyTeamPath = (ws: string) => `${base(ws)}/team`;
const teamKey = (ws: string) => ['ws', ws, 'agency', 'team'] as const;

export function useAgencyTeam(ws: string) {
    return useQuery({ queryKey: teamKey(ws), queryFn: ({ signal }) => api.get<{ accounts: AgencyTeamAccount[] }>(agencyTeamPath(ws), signal) });
}

/** Lo que cambia con el equipo de la agencia: esta lista y la línea de cada persona en «Equipo»; si fue uno mismo, a dónde entra. */
export function useAgencyTeamChanged(ws: string) {
    const qc = useQueryClient();
    return (self = false) =>
        Promise.all([
            // Quien se quitó el acceso ya no puede pedir esta lista: con lo nuevo de `me` sale de la pantalla.
            qc.invalidateQueries({ queryKey: self ? appKeys.me : teamKey(ws) }),
            qc.invalidateQueries({ queryKey: appKeys.members(ws) }),
        ]);
}

export function useAddAgencyPerson(ws: string) {
    return useMutation({
        mutationFn: (body: { account_id: string; email: string; role: AgencyRole; confirm?: boolean }) => api.post<AddAgencyResult>(agencyTeamPath(ws), body),
    });
}

export function useChangeAgencyRole(ws: string) {
    return useMutation({
        mutationFn: (v: { account: string; person: string; role: AgencyRole }) => api.patch(`${agencyTeamPath(ws)}/${v.person}`, { account_id: v.account, role: v.role }),
    });
}

/** Salió de un equipo y el dueño decide que siga entrando a los clientes. */
export function useKeepAgencyPerson(ws: string) {
    return useMutation({ mutationFn: (v: { account: string; person: string }) => api.post(`${agencyTeamPath(ws)}/${v.person}/keep`, { account_id: v.account }) });
}

/** Deja de entrar a los clientes; con `teams` sale también de los equipos donde está, menos de donde es la única persona dueña. */
export function useRemoveAgencyPerson(ws: string) {
    const changed = useAgencyTeamChanged(ws);
    return useMutation({
        mutationFn: (v: { account: string; person: string; teams: boolean; self: boolean }) =>
            api.delete<{ left: string[]; stays: { name: string; only_owner: boolean }[] }>(`${agencyTeamPath(ws)}/${v.person}`, { account_id: v.account, teams: v.teams }),
        // Termina con la lista nueva: así la confirmación se cierra cuando la fila ya no está y el foco no se pierde con ella.
        onSuccess: (_, v) => (v.self ? undefined : changed()),
    });
}
