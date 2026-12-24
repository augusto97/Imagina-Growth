import { queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { campaignKeys } from '@/features/campaigns/api';
import { api } from '@/lib/api';
import type { AnswerBody, AnswerResponse, ApprovalEntry, ApprovalProof, ApprovalRequest, ApprovalRule, ApprovalRuleBody, AskBody, AskOptions } from './types';

export const approvalKeys = {
    all: (ws: string) => ['ws', ws, 'approvals'] as const,
    options: (ws: string, campaigns: readonly string[]) => ['ws', ws, 'approvals', 'options', campaigns.join(',')] as const,
    one: (ws: string, id: string) => ['ws', ws, 'approvals', 'request', id] as const,
    history: (ws: string, campaign: string) => ['ws', ws, 'approvals', 'history', campaign] as const,
    copy: (ws: string, item: string) => ['ws', ws, 'approvals', 'copy', item] as const,
    rule: (ws: string) => ['ws', ws, 'approvals', 'rule'] as const,
};

const base = (ws: string) => `${wsPath(ws)}/approvals`;
const one = (ws: string, id: string) => `${base(ws)}/${encodeURIComponent(id)}`;

export const askOptions = (ws: string, campaigns: readonly string[]) => `${base(ws)}/options?${campaigns.map((id) => `campaigns[]=${encodeURIComponent(id)}`).join('&')}`;

/** A quién se le puede pedir y qué le falta a cada campaña. Siempre de ahora: la lista de campañas pudo cambiar. */
export function useAskOptions(ws: string, campaigns: string[]) {
    return useQuery({ queryKey: approvalKeys.options(ws, campaigns), queryFn: () => api.get<AskOptions>(askOptions(ws, campaigns)), enabled: campaigns.length > 0, staleTime: 0, gcTime: 0 });
}

export function approvalQuery(ws: string, id: string) {
    return queryOptions({ queryKey: approvalKeys.one(ws, id), queryFn: () => api.get<ApprovalRequest>(one(ws, id)) });
}

export function useApproval(ws: string, id: string, enabled = true) {
    return useQuery({ ...approvalQuery(ws, id), enabled });
}

/** Las veces que se pidió, de la última a la primera. */
export function useApprovalHistory(ws: string, campaign: string, enabled = true) {
    return useQuery({ queryKey: approvalKeys.history(ws, campaign), queryFn: () => api.get<{ data: ApprovalEntry[] }>(`${wsPath(ws)}/campaigns/${encodeURIComponent(campaign)}/approvals`), enabled });
}

/** Exactamente lo que vio quien la aprobó. */
export function useApprovalCopy(ws: string, item: string | null) {
    return useQuery({ queryKey: approvalKeys.copy(ws, item ?? ''), queryFn: () => api.get<ApprovalProof>(`${base(ws)}/copies/${encodeURIComponent(item ?? '')}`), enabled: item !== null });
}

export function useApprovalRule(ws: string) {
    return useQuery({ queryKey: approvalKeys.rule(ws), queryFn: () => api.get<ApprovalRule>(`${base(ws)}/rule`) });
}

/** Todo lo que cambia una aprobación se ve también en las campañas: la lista, el calendario y la ficha. */
export function useApprovalActions(ws: string) {
    const qc = useQueryClient();
    const refresh = (request?: ApprovalRequest) => {
        if (request) qc.setQueryData(approvalKeys.one(ws, request.id), request);
        void qc.invalidateQueries({ queryKey: campaignKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: approvalKeys.all(ws), predicate: (q) => request === undefined || q.queryKey[4] !== request.id });
    };
    return {
        ask: useMutation({ mutationFn: (body: AskBody) => api.post<ApprovalRequest>(base(ws), body), onSuccess: (r) => refresh(r) }),
        answer: useMutation({ mutationFn: ({ id, ...body }: { id: string } & AnswerBody) => api.post<AnswerResponse>(`${one(ws, id)}/answer`, body), onSuccess: (r) => refresh(r) }),
        resend: useMutation({ mutationFn: (id: string) => api.post<ApprovalRequest>(`${one(ws, id)}/resend`), onSuccess: (r) => refresh(r) }),
        cancel: useMutation({ mutationFn: ({ id, campaign }: { id: string; campaign?: string }) => api.post<{ ok: boolean }>(`${one(ws, id)}/cancel`, campaign ? { campaign } : {}), onSuccess: () => refresh() }),
        saveRule: useMutation({
            mutationFn: (body: ApprovalRuleBody) => api.put<ApprovalRule>(`${base(ws)}/rule`, body),
            onSuccess: (rule) => {
                qc.setQueryData(approvalKeys.rule(ws), rule);
                void qc.invalidateQueries({ queryKey: campaignKeys.all(ws) });
            },
        }),
    };
}
