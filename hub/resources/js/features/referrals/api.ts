import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { Affiliate, AffiliateDetail, AffiliateInput, Conversion, ConversionList, ConversionStatus, Payout, Program, ProgramInput, Referral, ReferralList, ReferralStatus, Report } from './types';

export const referralKeys = {
    all: (ws: string) => ['ws', ws, 'referrals'] as const,
    program: (ws: string) => ['ws', ws, 'referrals', 'program'] as const,
    list: (ws: string, filter: ReferralFilter) => ['ws', ws, 'referrals', 'list', filter] as const,
    report: (ws: string, from: string, to: string) => ['ws', ws, 'referrals', 'report', from, to] as const,
    affiliates: (ws: string) => ['ws', ws, 'referrals', 'affiliates'] as const,
    affiliate: (ws: string, id: string) => ['ws', ws, 'referrals', 'affiliates', id] as const,
    conversions: (ws: string, status: ConversionStatus | '', page: number, held: boolean) => ['ws', ws, 'referrals', 'conversions', status, page, held] as const,
    payouts: (ws: string) => ['ws', ws, 'referrals', 'payouts'] as const,
};

export interface ReferralFilter {
    status: ReferralStatus | '';
    review: boolean;
    /** Los de pedidos anteriores que esperan aprobación (0.78.0). */
    held?: boolean;
    page: number;
}

const base = (ws: string) => wsPath(ws);

export function useProgram(ws: string) {
    return useQuery({ queryKey: referralKeys.program(ws), queryFn: ({ signal }) => api.get<Program>(`${base(ws)}/referrals/program`, signal) });
}

export function useSaveProgram(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: ProgramInput) => api.put<Program>(`${base(ws)}/referrals/program`, input),
        onSuccess: (program) => qc.setQueryData(referralKeys.program(ws), program),
    });
}

export function useReferrals(ws: string, filter: ReferralFilter) {
    const params = new URLSearchParams({ page: String(filter.page) });
    if (filter.status !== '') params.set('status', filter.status);
    if (filter.review || filter.held) params.set('review', filter.held ? 'held' : 'pending');
    return useQuery({
        queryKey: referralKeys.list(ws, filter),
        queryFn: ({ signal }) => api.get<ReferralList>(`${base(ws)}/referrals?${params.toString()}`, signal),
        placeholderData: (previous) => previous,
    });
}

export function useReviewReferral(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, decision }: { id: string; decision: 'approve' | 'reject' }) => api.post<Referral>(`${base(ws)}/referrals/${encodeURIComponent(id)}/${decision}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: referralKeys.all(ws) }),
    });
}

/** Aprobar de una vez lo de pedidos anteriores (0.78.0): las recompensas de referidos o las comisiones de afiliados. */
export function useApproveHeld(ws: string, kind: 'referrals' | 'affiliate-conversions') {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ approved: number }>(`${base(ws)}/${kind}/approve-held`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: referralKeys.all(ws) }),
    });
}

export function useDecideConversion(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, decision }: { id: string; decision: 'approve' | 'reject' }) => api.post<Conversion>(`${base(ws)}/affiliate-conversions/${encodeURIComponent(id)}/${decision}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: referralKeys.all(ws) }),
    });
}

export function useReport(ws: string, from: string, to: string) {
    return useQuery({
        queryKey: referralKeys.report(ws, from, to),
        queryFn: ({ signal }) => api.get<Report>(`${base(ws)}/referrals/report?from=${from}&to=${to}`, signal),
        placeholderData: (previous) => previous,
    });
}

export function useAffiliates(ws: string) {
    return useQuery({ queryKey: referralKeys.affiliates(ws), queryFn: async ({ signal }) => (await api.get<{ data: Affiliate[] }>(`${base(ws)}/affiliates`, signal)).data });
}

/** Los archivados (0.81.0), para verlos y restaurarlos. */
export function useArchivedAffiliates(ws: string) {
    return useQuery({
        queryKey: [...referralKeys.affiliates(ws), 'archived'],
        queryFn: async ({ signal }) => (await api.get<{ data: Affiliate[] }>(`${base(ws)}/affiliates?archived=1`, signal)).data,
    });
}

export function useAffiliate(ws: string, id: string | undefined) {
    return useQuery({
        queryKey: referralKeys.affiliate(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<AffiliateDetail>(`${base(ws)}/affiliates/${encodeURIComponent(id ?? '')}`, signal),
        enabled: id !== undefined,
    });
}

export function useAffiliateActions(ws: string) {
    const qc = useQueryClient();
    const refresh = () => void qc.invalidateQueries({ queryKey: referralKeys.all(ws) });
    const one = (id: string) => `${base(ws)}/affiliates/${encodeURIComponent(id)}`;
    return {
        create: useMutation({ mutationFn: (input: AffiliateInput) => api.post<Affiliate>(`${base(ws)}/affiliates`, input), onSuccess: refresh }),
        update: useMutation({ mutationFn: ({ id, input }: { id: string; input: Partial<AffiliateInput> }) => api.patch<Affiliate>(one(id), input), onSuccess: refresh }),
        archive: useMutation({ mutationFn: (id: string) => api.delete<{ ok: boolean }>(one(id)), onSuccess: refresh }),
        restore: useMutation({ mutationFn: (id: string) => api.post<Affiliate & { dropped_coupons: string[] }>(`${one(id)}/restore`), onSuccess: refresh }),
        portalLink: useMutation({
            mutationFn: ({ id, email }: { id: string; email: boolean }) => api.post<{ url: string; sent: boolean; reason: string | null }>(`${one(id)}/portal-link`, { email }),
            onSuccess: refresh,
        }),
        storeCoupon: useMutation({
            mutationFn: ({ id, ...coupon }: { id: string; code: string; kind: string; amount: number | null; usage_limit: number }) => api.post<Affiliate>(`${one(id)}/store-coupon`, coupon),
            onSuccess: refresh,
        }),
    };
}

export function useConversions(ws: string, status: ConversionStatus | '', page: number, held = false) {
    const params = new URLSearchParams({ page: String(page) });
    if (status !== '') params.set('status', status);
    if (held) params.set('held', '1');
    return useQuery({
        queryKey: referralKeys.conversions(ws, status, page, held),
        queryFn: ({ signal }) => api.get<ConversionList>(`${base(ws)}/affiliate-conversions?${params.toString()}`, signal),
        placeholderData: (previous) => previous,
    });
}

export function usePayouts(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: referralKeys.payouts(ws),
        queryFn: async ({ signal }) => (await api.get<{ data: Payout[] }>(`${base(ws)}/affiliate-conversions/payouts`, signal)).data,
        enabled,
    });
}

export function useMarkPaid(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (ids: string[]) => api.post<{ updated: number }>(`${base(ws)}/affiliate-conversions/mark-paid`, { ids }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: referralKeys.all(ws) }),
    });
}

export const payoutsCsvUrl = (ws: string) => `${base(ws)}/affiliate-conversions/payouts.csv`;
