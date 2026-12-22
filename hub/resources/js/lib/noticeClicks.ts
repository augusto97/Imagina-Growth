/**
 * Tocar un aviso del celular con la app abierta (0.77.0): el service worker (`public/inbox-sw.js`) manda la ruta y la app
 * va a ese chat, cita o lead sin recargarse, aunque sea de otro negocio. Si nadie contesta, el service worker recarga la
 * ventana con esa ruta.
 */
export function listenNoticeClicks(go: (path: string) => void): void {
    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return;
    navigator.serviceWorker.addEventListener('message', (event: MessageEvent<unknown>) => {
        const data = (event.data ?? {}) as { type?: unknown; url?: unknown };
        if (data.type !== 'igr:open' || typeof data.url !== 'string' || !/^\/(w\/|bandeja\b)/.test(data.url)) return;
        event.ports[0]?.postMessage('ok');
        go(data.url);
    });
}
