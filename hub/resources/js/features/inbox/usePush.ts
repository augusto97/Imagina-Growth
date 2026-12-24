import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, apiRequest } from '@/lib/api';
import { currentPush, pushBlock, pushRemembered, rememberPush } from '@/lib/browserPush';
import { blockedByError } from '@/lib/staleQuery';
import { runningInstalled } from '@/lib/systemBars';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useInboxSettings } from './api';
import { base64UrlToBytes } from './lib';
import { signedWith, subscribePush } from './pwa';

export const pushUrl = (ws: string) => `${wsPath(ws)}/inbox/push/subscriptions`;

/** ¿El hub avisa a este navegador en este negocio?, y con qué llave avisa ahora. */
async function askHub(ws: string, sub: PushSubscription | null): Promise<{ active: boolean; key: string | null }> {
    const { active, key } = await api.post<{ active: boolean; key: string | null }>(`${pushUrl(ws)}/check`, { endpoint: sub?.endpoint ?? null });
    return { active: active && sub !== null && (!key || signedWith(sub, base64UrlToBytes(key))), key };
}

/** ¿Este navegador recibe los avisos de este negocio? Lo dice el hub: la suscripción es una sola para todos. */
export const pushStateQuery = (ws: string) => ({
    queryKey: ['ws', ws, 'inbox', 'push', 'state'] as const,
    queryFn: async (): Promise<boolean> => {
        const sub = await currentPush();
        return sub !== null && (await askHub(ws, sub)).active;
    },
});

/** Suscribe el navegador y lo registra en este negocio; falso si la persona o el navegador no lo permiten. */
async function register(ws: string, key: string): Promise<boolean> {
    const sub = await subscribePush(base64UrlToBytes(key)).catch(() => null);
    if (!sub?.endpoint || !sub.keys?.p256dh || !sub.keys.auth) return false;
    await api.post<{ id: string }>(pushUrl(ws), { endpoint: sub.endpoint, keys: { p256dh: sub.keys.p256dh, auth: sub.keys.auth } });
    return true;
}

/**
 * Los avisos que estaban activos aquí (0.84.0): `on`, siguen; `lost`, ya no llegan y no se pudieron encender solos; `off`, nunca se
 * activaron o se desactivaron. A quien no los usa no le cuesta ninguna petición.
 */
type PushKept = 'on' | 'off' | 'lost';

export const keptQuery = (ws: string, user: string) => ({
    queryKey: ['ws', ws, 'inbox', 'push', 'kept', user] as const,
    queryFn: async (): Promise<PushKept> => {
        const remembered = pushRemembered(user, ws);
        const sub = await currentPush().catch(() => null);
        if (pushBlock() !== null || (sub === null && !remembered)) return 'off';
        const here = await askHub(ws, sub);
        if (here.active) {
            rememberPush(user, ws, true);
            return 'on';
        }
        if (!remembered || !here.key) return 'off';
        // Sin el permiso hay que tocar un botón: el navegador no deja pedirlo solo.
        return Notification.permission === 'granted' && (await register(ws, here.key)) ? 'on' : 'lost';
    },
    staleTime: 30 * 60_000,
    retry: false,
});

/** Lo de `keptQuery`, para la línea de la bandeja. */
export function usePushKept(): PushKept | undefined {
    const { workspace, me } = useWorkspace();
    return useQuery(keptQuery(workspace.id, me.user.id)).data;
}

/**
 * Revisa al abrir la app (y al volver a ella después de media hora) que los avisos que estaban activos aquí sigan llegando, y si no,
 * los enciende: al cerrar sesión se quitan del navegador, y el navegador también los vence por su cuenta (lo dice el service worker).
 * Antes ese celular se quedaba sin avisos y nadie lo decía.
 */
export function usePushKeeper(): void {
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const kept = usePushKept();
    useEffect(() => {
        if (kept === 'on') qc.setQueryData(pushStateQuery(workspace.id).queryKey, true);
    }, [kept, qc, workspace.id]);
    useEffect(() => {
        const worker = 'serviceWorker' in navigator ? navigator.serviceWorker : null;
        const listen = (e: MessageEvent) => {
            if ((e.data as { type?: string } | null)?.type === 'igr:push-changed') void qc.invalidateQueries({ queryKey: ['ws', workspace.id, 'inbox', 'push'] });
        };
        worker?.addEventListener('message', listen);
        return () => worker?.removeEventListener('message', listen);
    }, [qc, workspace.id]);
}

/**
 * Avisos con la app cerrada (Web Push) en este navegador: por qué no se pueden (`block`), si ya están activos **en este negocio**
 * (lo dice el hub desde la 0.78.0: el navegador tiene una sola suscripción para todos), cómo activarlos y cómo desactivarlos. Los
 * usan los ajustes de la bandeja y «Avisos y apariencia».
 */
export function usePush() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const qc = useQueryClient();
    const settings = useInboxSettings(workspace.id);
    const key = settings.data?.push_public_key ?? null;
    const own = pushBlock() ?? (settings.data !== undefined && key === null ? ('hub' as const) : null);
    const block = me.impersonation ? ('support' as const) : own;
    const available = block === null && key !== null;
    const state = useQuery({ ...pushStateQuery(workspace.id), enabled: available });

    const settle = useCallback(
        (on: boolean) => {
            rememberPush(me.user.id, workspace.id, on);
            qc.setQueryData(pushStateQuery(workspace.id).queryKey, on);
            qc.setQueryData<PushKept>(keptQuery(workspace.id, me.user.id).queryKey, on ? 'on' : 'off');
        },
        [qc, me.user.id, workspace.id],
    );
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const enable = useMutation({
        mutationFn: (publicKey: string) => register(workspace.id, publicKey),
        onSuccess: (done) => {
            if (!done) {
                toast.error(t(runningInstalled() ? 'inbox.settings.pushDeniedApp' : 'inbox.settings.pushDenied'));
                return;
            }
            settle(true);
            toast.success(t('inbox.settings.pushOn'));
        },
        onError: fail,
    });

    // Solo en este negocio: la suscripción del navegador puede servirle a otro.
    const disable = useMutation({
        mutationFn: async () => {
            const sub = await currentPush();
            if (sub !== null) await apiRequest(pushUrl(workspace.id), { method: 'DELETE', body: { endpoint: sub.endpoint } });
        },
        onSuccess: () => {
            settle(false);
            toast.success(t('inbox.settings.pushOff'));
        },
        onError: fail,
    });

    return {
        block,
        available,
        /** Null mientras se pregunta. Si no se pudo saber, se ofrece activarlas: hacerlo dos veces no cambia nada. */
        active: state.data ?? (blockedByError(state) ? false : null),
        enable: () => {
            if (key !== null) enable.mutate(key);
        },
        disable: () => disable.mutate(),
        /** Se perdieron y la persona no los quiere aquí: no se le vuelve a decir. */
        forget: () => settle(false),
        pending: enable.isPending || disable.isPending,
    };
}
