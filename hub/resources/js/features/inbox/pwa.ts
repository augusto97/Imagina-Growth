/*
 * PWA de la bandeja: el service worker (notificaciones push), que se registra al abrir la bandeja. El manifiesto ya lo
 * trae la página en todas las pantallas (`app.blade.php`, uno solo y sin color: `lib/systemBars.ts`); aquí solo se
 * pone si faltara.
 */

import { syncManifest } from '@/lib/systemBars';

export function installPwa(): void {
    if (typeof document === 'undefined') return;
    syncManifest();
    if ('serviceWorker' in navigator && window.isSecureContext) {
        void navigator.serviceWorker.register('/inbox-sw.js', { scope: '/' }).catch(() => undefined);
    }
}

/** La etiqueta de los avisos de un chat, la misma que pone el hub (`InboxAlerts::tag`): el nuevo reemplaza al anterior. */
const chatTag = (chat: string | null) => (chat === null ? 'igr-inbox' : `chat-${chat}`);

async function registration(): Promise<ServiceWorkerRegistration | undefined> {
    return 'serviceWorker' in navigator ? navigator.serviceWorker.getRegistration('/').catch(() => undefined) : undefined;
}

/**
 * El aviso del sistema de un chat con la app en segundo plano (0.77.0). Lo muestra el service worker: así queda uno solo
 * con el del push, al tocarlo abre el chat y funciona en Android, donde una página no puede crear avisos. Si este navegador
 * también recibe el push, este sale en silencio: suena el del push, no los dos.
 */
export async function showChatNotice(notice: { title: string; body: string; chat: string | null; url: string }): Promise<boolean> {
    const worker = await registration();
    if (!worker) return false;
    // Safari no reemplaza el aviso anterior con la misma etiqueta: se cierra antes.
    if (notice.chat !== null && typeof Notification !== 'undefined' && !('renotify' in Notification.prototype)) await clearChatNotices(notice.chat);
    const silent = 'pushManager' in worker && (await worker.pushManager.getSubscription().catch(() => null)) !== null;
    return worker
        .showNotification(notice.title, { body: notice.body, silent, tag: chatTag(notice.chat), icon: '/inbox-icon-192.png', badge: '/inbox-icon-192.png', data: { url: notice.url } })
        .then(() => true)
        .catch(() => false);
}

/** Al abrir un chat se quitan sus avisos de la pantalla del celular, como en WhatsApp. */
export async function clearChatNotices(chat: string): Promise<void> {
    const worker = await registration();
    const notices = await worker?.getNotifications({ tag: chatTag(chat) }).catch(() => []);
    notices?.forEach((n) => n.close());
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
