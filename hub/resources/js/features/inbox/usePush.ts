import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useInboxSettings, usePushSubscribe } from './api';
import { base64UrlToBytes } from './lib';
import { subscribePush } from './pwa';

/**
 * Avisos con la app cerrada (Web Push) en este navegador: si se pueden, si ya están activos y cómo activarlos. Los
 * usan los ajustes de la bandeja y «Avisos y apariencia».
 */
export function usePush() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    const subscribe = usePushSubscribe(workspace.id);
    const key = settings.data?.push_public_key ?? null;
    const supported = typeof window !== 'undefined' && 'serviceWorker' in navigator && 'PushManager' in window && window.isSecureContext;
    const [active, setActive] = useState<boolean | null>(null);

    useEffect(() => {
        if (!supported) return;
        let alive = true;
        void navigator.serviceWorker.getRegistration('/').then(async (registration) => {
            const sub = registration ? await registration.pushManager.getSubscription() : null;
            if (alive) setActive(sub !== null);
        });
        return () => {
            alive = false;
        };
    }, [supported]);

    const enable = useCallback(async () => {
        if (!key) return;
        try {
            const sub = await subscribePush(base64UrlToBytes(key));
            if (!sub?.endpoint || !sub.keys?.p256dh || !sub.keys.auth) {
                toast.error(t('inbox.settings.pushDenied'));
                return;
            }
            subscribe.mutate(
                { endpoint: sub.endpoint, keys: { p256dh: sub.keys.p256dh, auth: sub.keys.auth } },
                {
                    onSuccess: () => {
                        setActive(true);
                        toast.success(t('inbox.settings.pushOn'));
                    },
                },
            );
        } catch {
            toast.error(t('inbox.settings.pushDenied'));
        }
    }, [key, subscribe, t]);

    return { available: supported && key !== null, active, enable, pending: subscribe.isPending };
}
