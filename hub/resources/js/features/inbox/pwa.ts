/*
 * PWA de la bandeja: el service worker (notificaciones push), que se registra al abrir la bandeja. El manifiesto ya lo
 * trae la página en todas las pantallas, con el color del modo que se ve (`app.blade.php` y `lib/systemBars.ts`, que
 * lo cambia con el tema); aquí solo se pone si faltara.
 */

import { syncManifest } from '@/lib/systemBars';

export function installPwa(): void {
    if (typeof document === 'undefined') return;
    if (!document.querySelector('link[rel="manifest"]')) syncManifest(document.documentElement.classList.contains('dark'));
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
