/*
 * Service worker de la bandeja (PWA de M11). Solo notificaciones push: no guarda páginas ni respuestas de la API en caché
 * (los mensajes son datos personales).
 *
 * El aviso dice de qué se trata (0.77.0): `title` y `body` (quién escribió y qué, una cita, un pago…). El contenido llega
 * cifrado de extremo a extremo (RFC 8291) y lo descifra el navegador: Google, Apple y Mozilla no lo ven. Con «Mostrar el
 * mensaje en el aviso» apagado, el hub no manda lo que escribió el cliente.
 *
 * Un aviso por chat (`tag`): el nuevo reemplaza al anterior. Suena si `ring` no es falso; el hub lo decide (como mucho una
 * vez cada 2 minutos por chat). **Siempre se muestra un aviso por cada push**, aunque falle algo: si no, iOS le quita el
 * permiso a la app y Chrome pone uno genérico.
 *
 * Botones (0.19.0): «Tomar» y «Responder» abren el chat con `?accion=tomar` o `?accion=responder`; la bandeja hace la
 * acción con la sesión de la persona (el service worker no llama a la API). Desde la 0.22.0, «Revisar» abre el chat con
 * `?accion=revisar` (la respuesta que espera aprobación). Desde la 0.87.0, `answer` abre el chat para contestar lo que pregunta la
 * IA (`?accion=contestar`) y `template`, con las plantillas (`?accion=plantilla`). Desde la 0.88.0, «¿Ya volviste?» trae «Sí,
 * disponible» (`?accion=volver`) y «15 minutos más» (`?accion=mas`): los hace `StatusStrip` en la pantalla en que esté la app.
 */
const ACTIONS = { take: 'tomar', reply: 'responder', review: 'revisar', answer: 'contestar', template: 'plantilla', back: 'volver', more: 'mas' };
const ICON = '/inbox-icon-192.png';
// Si el push llega sin datos o no se puede leer: qué hacer, y a la bandeja del último negocio (`/bandeja` en la SPA).
const FALLBACK = { title: 'Tienes mensajes sin leer en Conversaciones', url: '/bandeja' };

// La versión nueva se instala y toma el control sin esperar a que se cierre la app.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
// Sin manejador de `fetch` (0.42.0, docs/rendimiento.md): uno vacío hacía pasar cada petición por el service worker
// (Chrome lo salta con un aviso en la consola; Safari y Firefox no). Chrome ofrece instalar la app sin él desde la 108
// en Android y la 112 en escritorio; todo responde desde la red, como antes.

const text = (value) => (typeof value === 'string' ? value.trim() : '');

/** La ruta de la app que abre el aviso: nunca otro sitio, aunque el enlace venga completo. */
function appPath(value) {
    try {
        const url = new URL(text(value) || FALLBACK.url, self.location.origin);
        return url.origin === self.location.origin ? url.pathname + url.search + url.hash : FALLBACK.url;
    } catch {
        return FALLBACK.url;
    }
}

/** Safari guarda `tag` pero no reemplaza el aviso anterior (WebKit 258922): se cierra antes, sin esperar más de un segundo. */
function closeSame(tag) {
    const close = self.registration.getNotifications({ tag }).then((list) => list.forEach((n) => n.close()));
    return Promise.race([close, new Promise((done) => setTimeout(done, 1000))]).catch(() => undefined);
}

async function show(data) {
    const title = text(data.title) || FALLBACK.title;
    const basic = { body: text(data.body), icon: ICON, badge: ICON, tag: text(data.tag) || 'igr-inbox', data: { url: appPath(data.url) } };
    const options = {
        ...basic,
        actions: (Array.isArray(data.actions) ? data.actions : [])
            .filter((a) => a && ACTIONS[a.action] && text(a.title))
            .slice(0, 2)
            .map((a) => ({ action: a.action, title: a.title })),
    };
    const ring = data.ring !== false;
    const renotifies = typeof Notification !== 'undefined' && 'renotify' in Notification.prototype;
    if (ring && renotifies) options.renotify = true;
    if (!ring) options.silent = true;
    try {
        if (!renotifies) await closeSame(basic.tag);
        await self.registration.showNotification(title, options);
    } catch {
        await self.registration.showNotification(title, basic);
    }
}

self.addEventListener('push', (event) => {
    let data = null;
    try {
        data = event.data ? event.data.json() : null;
    } catch {
        data = null;
    }
    event.waitUntil(show(data && typeof data === 'object' ? data : {}));
});

/** Le pide a la app abierta que vaya al chat sin recargarse; falso si no contesta (una pestaña vieja o dormida). */
function ask(client, url) {
    return new Promise((done) => {
        const channel = new MessageChannel();
        const timer = setTimeout(() => done(false), 1200);
        channel.port1.onmessage = () => {
            clearTimeout(timer);
            done(true);
        };
        client.postMessage({ type: 'igr:open', url }, [channel.port2]);
    });
}

/** Solo ventanas de la app: una página pública del mismo dominio (una reserva, un pago) no se toca. */
const isApp = (client) => /^\/(w\/|bandeja|seguridad|login|$)/.test(new URL(client.url).pathname);

async function open(url) {
    const app = (await self.clients.matchAll({ type: 'window', includeUncontrolled: true })).filter(isApp);
    const client = app.find((c) => c.focused) || app.find((c) => c.visibilityState === 'visible') || app[0];
    if (!client) return self.clients.openWindow(url);
    await client.focus().catch(() => undefined);
    if (await ask(client, url)) return undefined;
    // `navigate` falla si este service worker no controla la ventana.
    return client.navigate(url).catch(() => self.clients.openWindow(url));
}

/*
 * El navegador cambió o venció la suscripción (0.84.0): desde ahora no llega ningún aviso hasta registrar otra, y eso lo hace la app
 * con la sesión de la persona (`usePushKeeper`). Si está abierta, se le dice; si no, el último aviso posible pide abrirla.
 */
async function lost() {
    const app = (await self.clients.matchAll({ type: 'window', includeUncontrolled: true })).filter(isApp);
    if (app.length > 0) {
        app.forEach((client) => client.postMessage({ type: 'igr:push-changed' }));
        return;
    }
    await self.registration
        .showNotification('Abre la app para seguir recibiendo avisos', { body: 'Este dispositivo dejó de recibirlos.', icon: ICON, badge: ICON, tag: 'igr-push', data: { url: '/bandeja' } })
        .catch(() => undefined);
}

self.addEventListener('pushsubscriptionchange', (event) => event.waitUntil(lost()));

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(appPath(event.notification.data && event.notification.data.url), self.location.origin);
    if (ACTIONS[event.action]) url.searchParams.set('accion', ACTIONS[event.action]);
    event.waitUntil(open(url.pathname + url.search + url.hash));
});
