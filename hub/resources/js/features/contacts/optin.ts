import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/**
 * «Pedir permiso» de promociones por WhatsApp (0.33.0, K12; `Capture\Support\TeamOptIn`): la pregunta con dos botones
 * sale como mensaje de servicio mientras la ventana de 24 h está abierta. Solo se ofrece en `available`.
 */
export const OPTIN_STATES = ['available', 'granted', 'revoked', 'declined', 'not_business', 'no_whatsapp', 'window_closed', 'asked_recently'] as const;
export type OptInState = (typeof OPTIN_STATES)[number];

export interface OptInStatus {
    state: OptInState;
    asked_at: string | null;
    conversation: string | null;
}

/** De dónde se pide: el perfil (el último chat de WhatsApp que ve quien pide) o un chat de la bandeja. */
export type OptInSource = { kind: 'contact'; id: string } | { kind: 'conversation'; id: string };

const path = (ws: string, source: OptInSource) =>
    source.kind === 'contact'
        ? `${wsPath(ws)}/contacts/${encodeURIComponent(source.id)}/whatsapp-optin`
        : `${wsPath(ws)}/inbox/conversations/${encodeURIComponent(source.id)}/whatsapp-optin`;

export const optInKey = (ws: string, source: OptInSource) => ['ws', ws, 'whatsapp-optin', source.kind, source.id] as const;

export function useOptInStatus(ws: string, source: OptInSource, enabled = true) {
    return useQuery({
        queryKey: optInKey(ws, source),
        queryFn: ({ signal }) => api.get<OptInStatus>(path(ws, source), signal),
        enabled,
        staleTime: 30_000,
    });
}

export function useAskOptIn(ws: string, source: OptInSource) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<OptInStatus & { status: string; message_id: string | null }>(path(ws, source), {}),
        onSettled: () => {
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'whatsapp-optin'] });
        },
    });
}

/**
 * Qué mostrar: `ask` solo con la ventana abierta y sin respuesta; `info` el motivo en palabras (la clave de
 * `contacts.optin.state`); `hide` donde no aporta (en la bandeja, sin WhatsApp o si no es del negocio).
 */
export function optInView(state: OptInState | undefined, where: 'profile' | 'inbox'): 'ask' | 'info' | 'hide' {
    if (state === undefined) return 'hide';
    if (state === 'available') return 'ask';
    if (where === 'inbox' && (state === 'no_whatsapp' || state === 'not_business' || state === 'granted')) return 'hide';
    return 'info';
}
