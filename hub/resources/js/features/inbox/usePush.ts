import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, apiRequest } from '@/lib/api';
import { currentPush } from '@/lib/browserPush';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useInboxSettings } from './api';
import { base64UrlToBytes } from './lib';
import { subscribePush } from './pwa';

const pushUrl = (ws: string) => `${wsPath(ws)}/inbox/push/subscriptions`;

/** ¿Este navegador recibe los avisos de este negocio? Lo dice el hub: la suscripción es una sola para todos. */
export const pushStateQuery = (ws: string) => ({
    queryKey: ['ws', ws, 'inbox', 'push'] as const,
    queryFn: async (): Promise<boolean> => {
        const sub = await currentPush();
        return sub === null ? false : (await api.post<{ active: boolean }>(`${pushUrl(ws)}/check`, { endpoint: sub.endpoint })).active;
    },
});

/**
 * Avisos con la app cerrada (Web Push) en este navegador: si se pueden, si ya están activos **en este negocio** (lo dice el
 * hub desde la 0.78.0: el navegador tiene una sola suscripción para todos), cómo activarlos y cómo desactivarlos. Los usan
 * los ajustes de la bandeja y «Avisos y apariencia».
 */
export function usePush() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const settings = useInboxSettings(workspace.id);
    const key = settings.data?.push_public_key ?? null;
    const supported = typeof window !== 'undefined' && 'serviceWorker' in navigator && 'PushManager' in window && window.isSecureContext;
    const available = supported && key !== null;
    const url = pushUrl(workspace.id);
    const { queryKey } = pushStateQuery(workspace.id);

    const state = useQuery({ ...pushStateQuery(workspace.id), enabled: available });
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const subscribe = useMutation({
        mutationFn: (sub: { endpoint: string; keys: { p256dh: string; auth: string } }) => api.post<{ id: string }>(url, sub),
        onSuccess: () => {
            qc.setQueryData(queryKey, true);
            toast.success(t('inbox.settings.pushOn'));
        },
        onError: fail,
    });
    const { mutate } = subscribe;
    const enable = useCallback(async () => {
        if (!key) return;
        try {
            const sub = await subscribePush(base64UrlToBytes(key));
            if (!sub?.endpoint || !sub.keys?.p256dh || !sub.keys.auth) {
                toast.error(t('inbox.settings.pushDenied'));
                return;
            }
            mutate({ endpoint: sub.endpoint, keys: { p256dh: sub.keys.p256dh, auth: sub.keys.auth } });
        } catch {
            toast.error(t('inbox.settings.pushDenied'));
        }
    }, [key, mutate, t]);

    // Solo en este negocio: la suscripción del navegador puede servirle a otro.
    const disable = useMutation({
        mutationFn: async () => {
            const sub = await currentPush();
            if (sub !== null) await apiRequest(url, { method: 'DELETE', body: { endpoint: sub.endpoint } });
        },
        onSuccess: () => {
            qc.setQueryData(queryKey, false);
            toast.success(t('inbox.settings.pushOff'));
        },
        onError: fail,
    });

    return { available, active: state.data ?? null, enable, disable: () => disable.mutate(), pending: subscribe.isPending || disable.isPending };
}
