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
/** La de lo que pregunta la IA en ese chat (0.87.0, `InboxAlerts::questionTag`): un mensaje nuevo del cliente no la tapa. */
const questionTag = (chat: string) => `pregunta-${chat}`;

async function registration(): Promise<ServiceWorkerRegistration | undefined> {
    return 'serviceWorker' in navigator ? navigator.serviceWorker.getRegistration('/').catch(() => undefined) : undefined;
}

/**
 * El aviso del sistema de un chat con la app en segundo plano (0.77.0). Lo muestra el service worker: así queda uno solo
 * con el del push, al tocarlo abre el chat y funciona en Android, donde una página no puede crear avisos. Con `silent` no
 * suena: este navegador también recibe el push **de este negocio** (0.78.0) y suena ese, no los dos.
 */
export async function showChatNotice(notice: { title: string; body: string; chat: string | null; url: string; silent: boolean; question?: boolean }): Promise<boolean> {
    const worker = await registration();
    if (!worker) return false;
    const tag = notice.question && notice.chat !== null ? questionTag(notice.chat) : chatTag(notice.chat);
    // Safari no reemplaza el aviso anterior con la misma etiqueta: se cierra antes.
    if (notice.chat !== null && typeof Notification !== 'undefined' && !('renotify' in Notification.prototype)) await closeTagged(worker, tag);
    return worker
        .showNotification(notice.title, { body: notice.body, silent: notice.silent, tag, icon: '/inbox-icon-192.png', badge: '/inbox-icon-192.png', data: { url: notice.url } })
        .then(() => true)
        .catch(() => false);
}

async function closeTagged(worker: ServiceWorkerRegistration, tag: string): Promise<void> {
    const notices = await worker.getNotifications({ tag }).catch(() => []);
    notices.forEach((n) => n.close());
}

/** Al abrir un chat se quitan sus avisos de la pantalla del celular, como en WhatsApp: el del mensaje y el de lo que pregunta la IA. */
export async function clearChatNotices(chat: string): Promise<void> {
    const worker = await registration();
    if (worker) await Promise.all([closeTagged(worker, chatTag(chat)), closeTagged(worker, questionTag(chat))]);
}

/** ¿La suscripción es de esta llave? Con otra (el hub cambió la suya) no le llega ningún aviso. Si no se sabe, sí. */
export function signedWith(sub: PushSubscription, publicKey: Uint8Array): boolean {
    const own = (sub as { options?: PushSubscriptionOptions }).options?.applicationServerKey;
    if (!own) return true;
    const bytes = new Uint8Array(own);
    return bytes.length === publicKey.length && bytes.every((b, i) => b === publicKey[i]);
}

/** Suscribe este navegador a Web Push con la llave pública VAPID del hub, pidiendo permiso si falta; null si no lo dan. */
export async function subscribePush(publicKey: Uint8Array): Promise<PushSubscriptionJSON | null> {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) return null;
    if (Notification.permission !== 'granted' && (await Notification.requestPermission()) !== 'granted') return null;
    if ((await registration()) === undefined) installPwa();
    const worker = await navigator.serviceWorker.ready;
    // El navegador no deja suscribirse con otra llave mientras quede la de antes.
    const old = await worker.pushManager.getSubscription();
    if (old !== null && !signedWith(old, publicKey)) await old.unsubscribe();
    const sub = await worker.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: publicKey as BufferSource,
    });
    return sub.toJSON();
}
