import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import type {
    BillingCycle,
    BillingStatus,
    Invoice,
    Meter,
    PlanInfo,
    Subscription,
} from "@/features/billing/api";
import { api } from "@/lib/api";

/* Panel interno de la plataforma (hub/CLAUDE.md §16, solo superadmin). Rutas en hub/routes/platform.php. */

const base = "/api/platform";

/** El estado puesto a mano y vigente (0.81.0): la revisión automática no lo toca mientras dure. */
export interface BillingByHand {
    reason: string | null;
    /** Sin fecha: hasta que alguien lo cambie. */
    until: string | null;
    at: string | null;
    by: string | null;
}

/** El freno de un negocio que se pasó del volumen de su plan (0.81.0); null: no tiene. */
export type UsageBrake = "grace" | "suspended" | null;

export interface PlatformWorkspace {
    id: string;
    name: string;
    usage_status?: UsageBrake;
    usage_grace_ends_at?: string | null;
    usage: Meter;
    ai: Meter;
    overrides: Record<string, boolean>;
}

export interface PlatformAccount {
    id: string;
    name: string;
    type: string;
    plan_id: string | null;
    billing_cycle: BillingCycle;
    /** El último mes que cubre su factura anual (Y-m), si todavía cubre alguno. */
    paid_until: string | null;
    billing_status: BillingStatus;
    grace_ends_at: string | null;
    trial_ends_at?: string | null;
    by_hand?: BillingByHand | null;
    open_invoices: number;
    overdue_invoices: number;
    /** El cobro automático que tiene activo, si paga así (0.74.0). */
    subscription?: Subscription | null;
    workspaces: PlatformWorkspace[];
}

export interface PlatformOverview {
    /** 0.77.0: lo del servidor que tiene un problema (el punto rojo de «Instalación», `PlatformAlerts`). */
    alerts?: { key: string; reason: string; title: string; detail: string; tab: string }[];
    accounts: PlatformAccount[];
    plans: PlatformPlan[];
    modules: string[];
    plan_requests: {
        id: string;
        account_id: string | null;
        account: string | null;
        from_plan: string | null;
        to_plan: string;
        billing_cycle: BillingCycle | null;
        note: string | null;
        created_at: string | null;
    }[];
}

export interface PlatformHealth {
    ingest:
        | {
              shard: number;
              length: number;
              pending: number;
              lag_seconds: number;
          }[]
        | null;
    rejections_24h: { reason: string; count: number }[];
    failed_deliveries_24h: {
        channel: string;
        provider: string | null;
        count: number;
    }[];
    conversion_failures_24h:
        | {
              platform: string;
              workspace_id: string | null;
              workspace: string | null;
              count: number;
          }[]
        | null;
    ai_cost_month: {
        workspace_id: string;
        workspace: string;
        cost_usd: number;
        budget_usd: number | null;
        pct: number | null;
    }[];
    time: string;
}

export interface InvoiceDraft {
    period: string;
    currency: string;
    lines: { concept: string; quantity: number; unit_price: string }[];
    /** 12: paga el año completo del plan para esos negocios (`InvoiceSuggestion`). */
    months: number;
    businesses: number;
    paid_until: string | null;
}

const keys = {
    overview: ["platform", "overview"] as const,
    health: ["platform", "health"] as const,
};

export function usePlatformOverview(enabled: boolean) {
    return useQuery({
        queryKey: keys.overview,
        queryFn: ({ signal }) =>
            api.get<PlatformOverview>(`${base}/overview`, signal),
        enabled,
    });
}

export function usePlatformHealth(enabled: boolean) {
    return useQuery({
        queryKey: keys.health,
        queryFn: ({ signal }) =>
            api.get<PlatformHealth>(`${base}/health`, signal),
        enabled,
        refetchInterval: 30_000,
    });
}

function useInvalidate() {
    const qc = useQueryClient();
    return () => void qc.invalidateQueries({ queryKey: ["platform"] });
}

export function useAssignPlan() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: { account: string; plan_id: string | null; billing_cycle?: BillingCycle }) => {
            const { account, ...body } = v;
            return api.put(`${base}/accounts/${account}/plan`, body);
        },
        onSuccess: done,
    });
}

/** `auto`: según sus facturas y su volumen; los demás quedan «a mano» hasta la fecha o hasta que alguien lo cambie. */
export interface BillingStatusInput {
    status: BillingStatus | "auto";
    reason?: string;
    /** AAAA-MM-DD. En prueba, cuándo termina (obligatoria). */
    until?: string;
    grace_days?: number;
}

export function useSetBillingStatus() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: BillingStatusInput & { account: string }) => {
            const { account, ...body } = v;
            return api.put<{ id: string; billing_status: BillingStatus }>(
                `${base}/accounts/${account}/billing-status`,
                body,
            );
        },
        onSuccess: done,
    });
}

export function useSetFeature() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: {
            workspace: string;
            feature: string;
            enabled: boolean | null;
        }) =>
            api.put(`${base}/workspaces/${v.workspace}/features/${v.feature}`, {
                enabled: v.enabled,
            }),
        onSuccess: done,
    });
}

export function useInvoiceDraft(account: string | null) {
    return useQuery({
        queryKey: ["platform", "invoice-draft", account],
        queryFn: ({ signal }) =>
            api.get<InvoiceDraft>(
                `${base}/accounts/${account ?? ""}/invoice-draft`,
                signal,
            ),
        enabled: account !== null,
        staleTime: 0,
    });
}

export function useCreateInvoice() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: {
            account: string;
            period: string;
            currency: string;
            lines: InvoiceDraft["lines"];
            months: number;
            businesses: number;
            notes?: string;
            send: boolean;
        }) => {
            const { account, ...body } = v;
            return api.post<Invoice & { sent_to?: number | null }>(
                `${base}/accounts/${account}/invoices`,
                body,
            );
        },
        onSuccess: done,
    });
}

export function usePlanRequestAction() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: { id: string; action: "apply" | "reject" }) =>
            api.post(`${base}/plan-requests/${v.id}/${v.action}`),
        onSuccess: done,
    });
}

export const platformInvoicePdfUrl = (invoice: string) =>
    `${base}/invoices/${encodeURIComponent(invoice)}/pdf`;

/** Total de una factura en borrador, calculado igual que el servidor (redondeo a 2 decimales por línea). */
export function draftTotal(lines: InvoiceDraft["lines"]): number {
    return lines.reduce(
        (sum, l) =>
            sum + Math.round(l.quantity * Number(l.unit_price) * 100) / 100,
        0,
    );
}

/** Retraso de ingesta: aviso desde 60 s, crítico desde 300 s. */
export function lagState(seconds: number): "ok" | "warning" | "critical" {
    if (seconds >= 300) return "critical";
    if (seconds >= 60) return "warning";
    return "ok";
}

/* ── Planes y clientes (administración de la plataforma) ─────────────────────────────── */

export interface PlatformPlan extends Omit<PlanInfo, "metric"> {
    /** `either`: pedidos si el negocio tiene tienda; si no, contactos activos (`included_contacts`). */
    metric: "orders" | "contacts" | "either";
    included_contacts: number | null;
    public: boolean;
    archived: boolean;
    /** Lo que rige en una cuenta sin plan (0.98.0): no se ofrece ni se asigna. */
    no_plan?: boolean;
    accounts?: number;
}

export interface PlansPayload {
    plans: PlatformPlan[];
    modules: string[];
    limits: string[];
}

export interface PlanInput {
    id?: string;
    name: string;
    metric: PlatformPlan["metric"];
    included: number;
    included_contacts: number | null;
    clients_included: number | null;
    extra_client_usd: number | null;
    extra_client_cop: number | null;
    ai_by_consumption: boolean;
    modules: string[];
    limits: Record<string, number | null>;
    price_usd: number;
    price_cop: number | null;
    plus_tax: boolean;
    public: boolean;
}

export function usePlatformPlans(enabled = true) {
    return useQuery({
        queryKey: ["platform", "plans"],
        queryFn: () => api.get<PlansPayload>(`${base}/plans`),
        enabled,
    });
}

export function useSavePlan() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: { editing: string | null; plan: PlanInput }) =>
            v.editing === null
                ? api.post(`${base}/plans`, v.plan)
                : api.patch(`${base}/plans/${v.editing}`, v.plan),
        onSuccess: done,
    });
}

export function usePlanArchive() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: { plan: string; archive: boolean }) =>
            api.post(
                `${base}/plans/${v.plan}/${v.archive ? "archive" : "restore"}`,
                {},
            ),
        onSuccess: done,
    });
}

export interface ClientPerson {
    id: string;
    name: string;
    email: string;
    role: string;
    /** 0.81.0: tiene la verificación en dos pasos y se le puede restablecer (no administra la plataforma). */
    can_reset_two_factor?: boolean;
}

/** Una persona de un espacio de trabajo del cliente; `review_until`: cuenta para el revisor sin 2FA (0.44.1). */
export interface ClientMember extends ClientPerson {
    review_until: string | null;
    can_review: boolean;
    /** 0.68.0: se puede entrar como esta persona (no administra la plataforma). */
    can_impersonate?: boolean;
}

/** Días que se ofrecen para una cuenta para el revisor (el hub acepta de 1 a 30). */
export const REVIEW_DAYS = [7, 14, 30] as const;

export interface ClientDetail {
    id: string;
    name: string;
    type: "direct" | "agency";
    legal_name: string | null;
    country: string;
    billing_email: string | null;
    plan_id: string | null;
    billing_status: BillingStatus;
    grace_ends_at?: string | null;
    trial_ends_at?: string | null;
    by_hand?: BillingByHand | null;
    created_at: string | null;
    account_users: ClientPerson[];
    workspaces: {
        id: string;
        name: string;
        country: string;
        currency: string;
        sites: number;
        usage_status?: UsageBrake;
        usage_grace_ends_at?: string | null;
        created_at: string | null;
        members: ClientMember[];
        invitations: {
            id: string;
            email: string;
            role: string;
            expires_at: string | null;
        }[];
    }[];
}

export interface WorkspaceInput {
    name: string;
    country: string;
    currency: string;
    timezone: string;
}

export interface NewClientInput {
    name: string;
    type: "direct" | "agency";
    country: string;
    plan_id: string | null;
    owner_email: string;
    /** 0.67.1: perfil de la persona invitada (antes siempre «Dueño»). */
    role: string;
    workspace: WorkspaceInput;
}

export function useClientDetail(id: string | null) {
    return useQuery({
        queryKey: ["platform", "client", id],
        queryFn: () =>
            api
                .get<{ account: ClientDetail }>(`${base}/accounts/${id}`)
                .then((r) => r.account),
        enabled: id !== null,
    });
}

export function useCreateClient() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: NewClientInput) =>
            api.post<{ account: ClientDetail; invite_url: string }>(
                `${base}/accounts`,
                v,
            ),
        onSuccess: done,
    });
}

export function useUpdateClient() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: {
            id: string;
            data: Partial<
                Pick<
                    ClientDetail,
                    "name" | "legal_name" | "billing_email" | "country" | "type"
                >
            >;
        }) => api.patch(`${base}/accounts/${v.id}`, v.data),
        onSuccess: done,
    });
}

export function useAddClientWorkspace() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: {
            id: string;
            data: WorkspaceInput & { owner_email?: string; role?: string };
        }) =>
            api.post<{ invite_url: string | null }>(
                `${base}/accounts/${v.id}/workspaces`,
                v.data,
            ),
        onSuccess: done,
    });
}

export function useInviteToClient() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: {
            id: string;
            workspace_id: string;
            email: string;
            role: string;
            account_owner?: boolean;
        }) =>
            api.post<{ invite_url: string }>(
                `${base}/accounts/${v.id}/invitations`,
                {
                    workspace_id: v.workspace_id,
                    email: v.email,
                    role: v.role,
                    account_owner: v.account_owner ?? false,
                },
            ),
        onSuccess: done,
    });
}

/** Cambia el perfil de una persona en un negocio del cliente (0.67.1); `role` null la saca de ese negocio. */
export function useMemberProfile() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: {
            account: string;
            workspace: string;
            user: string;
            role: string | null;
        }) =>
            v.role === null
                ? api.delete<{ account: ClientDetail }>(
                      `${base}/accounts/${v.account}/members/${v.user}?workspace_id=${encodeURIComponent(v.workspace)}`,
                  )
                : api.put<{ account: ClientDetail }>(
                      `${base}/accounts/${v.account}/members/${v.user}`,
                      { workspace_id: v.workspace, role: v.role },
                  ),
        onSuccess: done,
    });
}

/** Anula una invitación pendiente de un negocio del cliente (0.67.1). */
export function useRevokeClientInvitation() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: { account: string; invitation: string }) =>
            api.delete<{ account: ClientDetail }>(
                `${base}/accounts/${v.account}/invitations/${v.invitation}`,
            ),
        onSuccess: done,
    });
}

/** Cuenta para el revisor de Meta o Google (0.44.1): `days` null vuelve a pedir la 2FA. */
export function useReviewAccess() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: (v: { user: string; days: number | null }) =>
            api.put<{ user: { id: string; review_until: string | null } }>(
                `${base}/users/${v.user}/review-access`,
                { days: v.days },
            ),
        onSuccess: done,
    });
}

/** «Restablecer verificación» (0.81.0): pide el motivo, la contraseña y un código de quien lo hace. */
export function useResetTwoFactor() {
    const done = useInvalidate();
    return useMutation({
        mutationFn: ({
            user,
            ...data
        }: {
            user: string;
            reason: string;
            password: string;
            code: string;
        }) =>
            api.post<{ sessions: number }>(
                `${base}/users/${user}/reset-two-factor`,
                data,
            ),
        onSuccess: done,
    });
}

/** Zona horaria y moneda por defecto según el país (se pueden cambiar). */
export const COUNTRY_DEFAULTS: Record<
    string,
    { currency: string; timezone: string }
> = {
    CO: { currency: "COP", timezone: "America/Bogota" },
    MX: { currency: "MXN", timezone: "America/Mexico_City" },
    VE: { currency: "USD", timezone: "America/Caracas" },
    PE: { currency: "PEN", timezone: "America/Lima" },
    CL: { currency: "CLP", timezone: "America/Santiago" },
    EC: { currency: "USD", timezone: "America/Guayaquil" },
    AR: { currency: "ARS", timezone: "America/Argentina/Buenos_Aires" },
    PA: { currency: "USD", timezone: "America/Panama" },
    CR: { currency: "USD", timezone: "America/Costa_Rica" },
    GT: { currency: "USD", timezone: "America/Guatemala" },
    DO: { currency: "USD", timezone: "America/Santo_Domingo" },
    US: { currency: "USD", timezone: "America/New_York" },
    ES: { currency: "EUR", timezone: "Europe/Madrid" },
};

/** Moneda y zona horaria sugeridas para un país (Colombia si no está en la lista). */
export function countryDefaults(country: string): {
    currency: string;
    timezone: string;
} {
    return (
        COUNTRY_DEFAULTS[country] ?? {
            currency: "COP",
            timezone: "America/Bogota",
        }
    );
}

/* ── Correo del sistema ─────────────────────────────────────────────────────────────── */

export interface PlatformMail {
    configured: boolean;
    mailer: string;
    from_address: string;
    from_name: string;
}

export function usePlatformMail(enabled = true) {
    return useQuery({
        queryKey: ["platform", "mail"],
        queryFn: () => api.get<PlatformMail>(`${base}/mail`),
        enabled,
    });
}

/** Lo que dice la prueba del correo de la plataforma (MailTest en el hub). */
export interface MailTestResult {
    sent: boolean;
    reason?:
        | "from_missing"
        | "connection"
        | "auth"
        | "tls"
        | "sender"
        | "other";
    message: string;
    detail?: string;
    to: string;
    from: string;
    mailer: string;
    host: string | null;
    server_response?: string | null;
    message_id?: string | null;
}

export function useMailTest() {
    return useMutation({
        mutationFn: (body: { to?: string } = {}) =>
            api.post<MailTestResult>(`${base}/mail/test`, body),
    });
}
