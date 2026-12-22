/**
 * El aviso del sistema de una llamada que suena con la app en segundo plano. En Android una página no puede crear avisos
 * (`new Notification` falla, y dentro de un efecto tumbaba la bandeja justo cuando hay que contestar): ahí lo muestra el
 * service worker, que al tocarlo abre `url` (0.78.0). Devuelve cómo quitarlo.
 */
export function showCallNotice(title: string, notice: { body: string; tag: string; url: string }): () => void {
    const options = { body: notice.body, tag: notice.tag, requireInteraction: true };
    try {
        const n = new Notification(title, options);
        n.onclick = () => {
            window.focus();
            n.close();
        };
        return () => n.close();
    } catch {
        const worker = 'serviceWorker' in navigator ? navigator.serviceWorker.getRegistration('/').catch(() => undefined) : Promise.resolve(undefined);
        const shown = worker.then(async (w) => {
            await w?.showNotification(title, { ...options, icon: '/inbox-icon-192.png', badge: '/inbox-icon-192.png', data: { url: notice.url } });
            return w;
        });
        return () => {
            void shown
                .then((w) => w?.getNotifications({ tag: notice.tag }))
                .then((list) => list?.forEach((n) => n.close()))
                .catch(() => undefined);
        };
    }
}
