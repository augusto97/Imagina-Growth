import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* API e integraciones (M19): docs/api-publica.md. */

export interface EcosystemPreset {
    key: string;
    name: string;
    scopes: string[];
    events: string[];
    connected: boolean;
    /** Tokens activos del producto (0.34.0, A14). */
    connections?: number;
    connected_at?: string | null;
    last_used_at?: string | null;
    /** Dónde empieza «Conectar» en el producto (https), si su equipo ya lo ofrece. */
    connect_url?: string | null;
    /** El camino que ya funciona sin ese botón (0.80.0): la lista de Base, los pasos de Reports o los avisos de Proposals. */
    way?: 'sync' | 'report' | 'signals' | null;
    /** Conectado sin token (0.80.0): la sincronización con Base o los avisos de Proposals, y su último paso. */
    link?: { status: 'ok' | 'error' | 'pending'; since: string | null; at: string | null; detail: string | null } | null;
}

/** Imagina Proposals (0.80.0): la dirección para sus avisos y a qué etapa pasa el lead con cada uno. */
export const PROPOSAL_STEPS = ['viewed', 'signed', 'paid'] as const;
export type ProposalStep = (typeof PROPOSAL_STEPS)[number];
export interface ProposalsOverview {
    connection: {
        url: string;
        ready: boolean;
        stages: Partial<Record<ProposalStep, string>>;
        last_event_at: string | null;
        last_result: 'test' | 'moved' | 'noted' | 'no_contact' | 'no_lead' | null;
    } | null;
    stages: Array<{ key: string; label: string }>;
}

export interface IntegrationsOverview {
    plan: { api: boolean; mcp: boolean };
    rate_limit_per_minute: number;
    requests_this_month: number;
    base_url: string;
    mcp_url: string;
    docs_url: string;
    scopes: string[];
    default_scopes: string[];
    events: Record<string, string[]>;
    ecosystem: EcosystemPreset[];
    /** El flujo de autorización de los productos (docs/api-publica.md §8.1). */
    authorize_url?: string;
    token_url?: string;
}

export interface ApiClientRow {
    id: string;
    name: string;
    kind: 'token' | 'mcp';
    preset: string | null;
    scopes: string[];
    token_prefix: string | null;
    last_used_at: string | null;
    revoked_at: string | null;
    created_at: string | null;
    /** 0.81.0: hasta cuándo sirve (null: no vence) y si se le pueden cambiar el nombre, los permisos y esa fecha. */
    expires_at?: string | null;
    editable?: boolean;
    /** Conectado con OAuth (Claude como conector, 0.34.0): no tiene token que mostrar, sino quién lo conectó. */
    oauth?: boolean;
    connected_by?: string | null;
}

export interface WebhookRow {
    id: string;
    name: string | null;
    url: string;
    events: string[];
    include_pii: boolean;
    preset: string | null;
    status: 'active' | 'failing' | 'paused';
    consecutive_failures: number;
    last_success_at: string | null;
    /** Un corte (0.80.0): desde cuándo falla, cuántas entregas esperan a que vuelva y cuándo se prueba otra vez. */
    failing_since?: string | null;
    holding?: boolean;
    waiting?: number;
    next_probe_at?: string | null;
    /** `failing`: se pausó solo porque estuvo días sin responder. */
    paused_reason?: string | null;
    /** Hasta cuándo sirve también la clave anterior (0.81.0), después de cambiarla. */
    previous_secret_until?: string | null;
    created_at: string | null;
}

export interface DeliveryRow {
    id: string;
    event: string;
    event_id: string;
    attempt: number;
    kind: 'event' | 'retry' | 'replay' | 'ping';
    state: 'ok' | 'failed' | 'pending' | 'sending' | 'held';
    status_code: number | null;
    duration_ms: number | null;
    error: string | null;
    next_attempt_at: string | null;
    created_at: string;
}

export interface McpDraft {
    id: string;
    status: 'draft' | 'applied' | 'discarded';
    name: string | null;
    description: string | null;
    definition: unknown;
    client_id: string | null;
    applied_id: string | null;
    created_at: string | null;
}

export interface WebhookInput {
    name?: string | null;
    url?: string;
    events?: string[];
    include_pii?: boolean;
    status?: 'active' | 'paused';
}

const base = (ws: string) => ['ws', ws, 'integrations'] as const;

export function useIntegrations(ws: string) {
    return useQuery({
        queryKey: [...base(ws), 'overview'],
        queryFn: ({ signal }) => api.get<IntegrationsOverview>(`${wsPath(ws)}/integrations`, signal),
    });
}

export function useApiTokens(ws: string) {
    return useQuery({
        queryKey: [...base(ws), 'tokens'],
        queryFn: ({ signal }) =>
            api
                .get<{
                    data: ApiClientRow[];
                }>(`${wsPath(ws)}/integrations/tokens`, signal)
                .then((r) => r.data),
    });
}

export function useCreateToken(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: { name: string; kind: 'token' | 'mcp'; scopes: string[]; expires_on: string | null }) =>
            api.post<{ data: ApiClientRow; token: string }>(`${wsPath(ws)}/integrations/tokens`, input),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

/** Cambiar el nombre, los permisos o el vencimiento sin cambiar la clave (0.81.0): lo que la usa sigue conectado. */
export function useUpdateToken(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, ...input }: { id: string; name: string; scopes: string[]; expires_on: string | null }) =>
            api.patch<{ data: ApiClientRow }>(`${wsPath(ws)}/integrations/tokens/${id}`, input),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useRevokeToken(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete<{ data: ApiClientRow }>(`${wsPath(ws)}/integrations/tokens/${id}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useConnectPreset(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: { preset: string; webhook_url: string | null }) =>
            api.post<{
                data: ApiClientRow;
                token: string;
                webhook: WebhookRow | null;
                secret: string | null;
            }>(`${wsPath(ws)}/integrations/ecosystem/${input.preset}`, {
                webhook_url: input.webhook_url,
            }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

/** «Desconectar» un producto de Imagina: revoca sus tokens y borra sus webhooks. */
export function useDisconnectPreset(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (preset: string) => api.delete<{ revoked: number }>(`${wsPath(ws)}/integrations/ecosystem/${preset}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useProposalsConnection(ws: string) {
    return useQuery({
        queryKey: [...base(ws), 'proposals'],
        queryFn: ({ signal }) => api.get<ProposalsOverview>(`${wsPath(ws)}/integrations/imagina-proposals`, signal),
    });
}

export function useProposalsActions(ws: string) {
    const qc = useQueryClient();
    const path = `${wsPath(ws)}/integrations/imagina-proposals`;
    const onSuccess = () => qc.invalidateQueries({ queryKey: base(ws) });
    return {
        start: useMutation({ mutationFn: () => api.post<ProposalsOverview>(path), onSuccess }),
        save: useMutation({ mutationFn: (input: { secret?: string; stages: Partial<Record<ProposalStep, string>> }) => api.put<ProposalsOverview>(path, input), onSuccess }),
        leave: useMutation({ mutationFn: () => api.delete<ProposalsOverview>(path), onSuccess }),
    };
}

export function useWebhooks(ws: string) {
    return useQuery({
        queryKey: [...base(ws), 'webhooks'],
        queryFn: ({ signal }) => api.get<{ data: WebhookRow[] }>(`${wsPath(ws)}/webhooks`, signal).then((r) => r.data),
    });
}

export function useSaveWebhook(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, ...input }: WebhookInput & { id?: string }) =>
            id
                ? api.patch<{ data: WebhookRow; secret?: string }>(`${wsPath(ws)}/webhooks/${id}`, input)
                : api.post<{ data: WebhookRow; secret: string }>(`${wsPath(ws)}/webhooks`, input),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useDeleteWebhook(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete<{ ok: boolean }>(`${wsPath(ws)}/webhooks/${id}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useRotateSecret(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ secret: string; previous_secret_until: string | null }>(`${wsPath(ws)}/webhooks/${id}/rotate-secret`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useWebhookDeliveries(ws: string, id: string | null, failedOnly: boolean) {
    return useQuery({
        queryKey: [...base(ws), 'deliveries', id, failedOnly],
        enabled: id !== null,
        queryFn: ({ signal }) =>
            api.get<{ data: DeliveryRow[]; next_before: string | null }>(`${wsPath(ws)}/webhooks/${id}/deliveries${failedOnly ? '?status=failed' : ''}`, signal),
    });
}

export function usePingWebhook(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ data: DeliveryRow }>(`${wsPath(ws)}/webhooks/${id}/ping`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useReplayDelivery(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ data: DeliveryRow }>(`${wsPath(ws)}/webhook-deliveries/${id}/replay`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

/** «Reenviar los que fallaron desde…» (0.80.0): vuelven a la fila los que nunca llegaron desde esa hora. */
export function useReplayFailed(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, since }: { id: string; since: string }) =>
            api.post<{ queued: number; more: boolean; data: WebhookRow }>(`${wsPath(ws)}/webhooks/${id}/replay-failed`, { since }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: base(ws) }),
    });
}

export function useMcpDrafts(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: [...base(ws), 'mcp-drafts'],
        enabled,
        queryFn: ({ signal }) =>
            api
                .get<{
                    data: McpDraft[];
                }>(`${wsPath(ws)}/integrations/mcp-drafts`, signal)
                .then((r) => r.data),
    });
}

export function useReviewMcpDraft(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, action }: { id: string; action: 'approve' | 'discard' }) => api.post<{ data: McpDraft }>(`${wsPath(ws)}/integrations/mcp-drafts/${id}/${action}`),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: base(ws) });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'segments'] });
        },
    });
}

/** Permisos sugeridos para un token MCP: lo que permite el rol de un dueño, menos ver correos y teléfonos completos. */
export const MCP_SCOPES = ['analytics:read', 'segments:read', 'contacts:read', 'leads:read', 'leads:write', 'campaigns:write', 'agent:read', 'agent:write'];

/** Comando para conectar el servidor en Claude Code. */
export function claudeCodeCommand(mcpUrl: string): string {
    return `claude mcp add --transport http imagina-growth ${mcpUrl} --header "Authorization: Bearer igr_…"`;
}
