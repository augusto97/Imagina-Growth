import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * La regla «Toda campaña necesita aprobación» (0.94.0) y a quién se le puede pedir. Aparte de `api.ts` porque se ve en Privacidad y
 * consentimiento: así esa pantalla no carga lo de Campañas.
 */

export interface TeamPerson {
    id: string;
    name: string;
    email: string;
    role: string;
    agency: boolean;
}

/** Alguien sin cuenta: su nombre y por dónde le llega el enlace. */
export interface GuestPerson {
    name: string;
    channel: 'email' | 'whatsapp';
    contact: string;
}

/** «Toda campaña necesita aprobación», y de quién. */
export interface ApprovalRule {
    required: boolean;
    can_manage: boolean;
    can_approve: boolean;
    approvers: string[];
    people: (TeamPerson & { approves: boolean; always: boolean })[];
    guest: GuestPerson | null;
}

export interface ApprovalRuleBody {
    required: boolean;
    users: string[];
    guest: GuestPerson | null;
}

const key = (ws: string) => ['ws', ws, 'approvals', 'rule'] as const;
const url = (ws: string) => `${wsPath(ws)}/approvals/rule`;

export function useApprovalRule(ws: string) {
    return useQuery({ queryKey: key(ws), queryFn: () => api.get<ApprovalRule>(url(ws)) });
}

/** Con otra regla cambia lo que le falta a cada borrador: las campañas se vuelven a pedir. */
export function useSaveApprovalRule(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: ApprovalRuleBody) => api.put<ApprovalRule>(url(ws), body),
        onSuccess: (rule) => {
            qc.setQueryData(key(ws), rule);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'campaigns'] });
        },
    });
}
