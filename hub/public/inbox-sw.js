/*
 * Service worker de la bandeja (PWA de M11). Solo notificaciones push: no guarda
 * páginas ni respuestas de la API en caché (los mensajes son datos personales).
 * El aviso no trae el texto del mensaje: solo el título y el enlace a la conversación.
 * Botones del aviso (0.19.0): «Tomar» y «Responder» abren el chat con `?accion=tomar` o `?accion=responder`; la
 * bandeja hace la acción con la sesión de la persona (el service worker no llama a la API). Desde la 0.22.0, «Revisar»
 * abre el chat con `?accion=revisar` (la respuesta que espera aprobación).
 */
const ACTIONS = { take: 'tomar', reply: 'responder', review: 'revisar' };
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
// Sin manejador de `fetch` (0.42.0, docs/rendimiento.md): uno vacío hacía pasar cada petición por el service worker
// (Chrome lo salta con un aviso en la consola; Safari y Firefox no). Chrome ofrece instalar la app sin él desde la 108
// en Android y la 112 en escritorio; todo responde desde la red, como antes.

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = {};
    }
    const title = typeof data.title === 'string' ? data.title : 'Nuevo mensaje en la bandeja';
    const actions = Array.isArray(data.actions)
        ? data.actions
              .filter((a) => a && typeof a.action === 'string' && ACTIONS[a.action] && typeof a.title === 'string')
              .slice(0, 2)
              .map((a) => ({ action: a.action, title: a.title }))
        : [];
    event.waitUntil(
        self.registration.showNotification(title, {
            icon: '/inbox-icon-192.png',
            badge: '/inbox-icon-192.png',
            tag: typeof data.tag === 'string' ? data.tag : 'igr-inbox',
            actions,
            data: { url: typeof data.url === 'string' && data.url.startsWith('/') ? data.url : '/' },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const base = event.notification.data && event.notification.data.url ? event.notification.data.url : '/';
    const param = event.action ? ACTIONS[event.action] : null;
    const url = param ? base + (base.includes('?') ? '&' : '?') + 'accion=' + param : base;
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
            for (const client of list) {
                if ('focus' in client) {
                    client.navigate(url);
                    return client.focus();
                }
            }
            return self.clients.openWindow(url);
        }),
    );
});
