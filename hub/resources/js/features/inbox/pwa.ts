/*
 * PWA de la bandeja: manifiesto y service worker (notificaciones push), que se agregan al abrir la bandeja. El color de
 * las barras del celular es el del fondo de la app: `theme-color` y el manifiesto del tema elegido los pone
 * `lib/systemBars.ts` (el manifiesto también cambia cuando se cambia el tema).
 */

import { INBOX_MANIFESTS } from '@/lib/systemBars';
import { effectiveTheme, useUi } from '@/stores/ui';

export function installPwa(): void {
    if (typeof document === 'undefined') return;
    if (!document.querySelector('link[rel="manifest"]')) {
        const link = document.createElement('link');
        link.rel = 'manifest';
        link.href = INBOX_MANIFESTS[effectiveTheme(useUi.getState())];
        document.head.appendChild(link);
    }
    if ('serviceWorker' in navigator && window.isSecureContext) {
        void navigator.serviceWorker.register('/inbox-sw.js', { scope: '/' }).catch(() => undefined);
    }
}

/** Pide permiso y suscribe este navegador a Web Push con la llave pública VAPID del hub. */
export async function subscribePush(publicKey: Uint8Array): Promise<PushSubscriptionJSON | null> {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) return null;
    const permission = await Notification.requestPermission();
    if (permission !== 'granted') return null;
    const registration = await navigator.serviceWorker.ready;
    const sub = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: publicKey as BufferSource,
    });
    return sub.toJSON();
}
