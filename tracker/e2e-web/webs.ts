/*
 * El hub y las webs de una prueba en un solo servidor (0.95.0): cada nombre de dominio es un sitio distinto, como en la vida real. El navegador los busca
 * todos en esta máquina (`playwright.web.config.ts`). El script es el de verdad: los archivos de `hub/resources/web-bundles`, con la configuración que el hub le pone a
 * `web.js` (`Sites\Web\WebLineFile`).
 */
import { readFileSync, existsSync } from 'node:fs';
import { createServer, type IncomingMessage, type ServerResponse } from 'node:http';
import { join } from 'node:path';

export const PORT = 8095;
const HUB = `http://hub.test:${PORT}`;
const BUNDLES = join(import.meta.dirname, '../../hub/resources/web-bundles');

export interface Event {
    event: string;
    identity: { anonymous_id?: string };
    source: { platform: string; type: string };
    context: { page: { url: string; path: string; title: string }; page_type: string; consent: { analytics: boolean; marketing: boolean; source: string } };
    properties: Record<string, unknown>;
}
type Page = Record<string, unknown>;
type Html = string | ((url: URL) => string);

/** Lo que publica una web: el texto de la dirección (`tienda.test/ropa`) y su HTML. Con `*` al final, todas las que empiezan así. */
export const pages = new Map<string, Html>();
export const hub = {
    /** `slow`: la petición queda abierta, sin respuesta. `down`: se corta la conexión. */
    state: 'ok' as 'ok' | 'slow' | 'down',
    events: [] as Event[],
    asked: [] as string[],
    messages: [] as { text: string; page: Page }[],
    seen: [] as string[],
    widgets: [] as Page[],
    config: {} as Page,
    domains: ['tienda.test'],
};

const PRODUCT = (path: string, name: string, price: string): string =>
    `<script type="application/ld+json">${JSON.stringify({ '@context': 'https://schema.org', '@type': 'Product', name, url: `http://tienda.test:${PORT}${path}`, offers: { '@type': 'Offer', price, priceCurrency: 'COP', availability: 'https://schema.org/InStock' } })}</script>`;
export const product = PRODUCT;

export const LINE = `<script src="${HUB}/p/pk_prueba/web.js" async></script>`;
const CSS = 'body{margin:0;font:16px/1.5 system-ui,sans-serif;color:#1f2937}header,main{padding:20px;max-width:960px;margin:0 auto}header a{margin-right:16px;color:#374151}main{min-height:1200px}';
export const html = (title: string, main: string, head = LINE): string =>
    `<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${title}</title><style>${CSS}</style>${head}</head>` +
    `<body><header><a href="/">Inicio</a><a href="/products/camiseta-azul">Camiseta azul</a><a href="/products/gorra-roja">Gorra roja</a><a href="/checkout">Pagar</a></header><main>${main}</main></body></html>`;

export const CHAT = {
    id: 'wg_chat',
    kind: 'web_chat',
    slot: null,
    priority: 50,
    gives_coupon: false,
    targeting: { trigger: { type: 'immediate' } },
    design: { accent: '#4f46e5', color: '#4f46e5', position: 'right', launcher: 'icon' },
    content: { title: 'Chatea con nosotros', greeting: '¡Hola! ¿En qué te ayudo?', placeholder: 'Escribe tu mensaje', contact: 'off', suggestions: [] },
    chat: { agent_name: 'Sofía', whatsapp_number: null, privacy_url: null, consent: { email: null, whatsapp: null } },
};
export const FORM = {
    id: 'wg_form',
    kind: 'embedded_form',
    slot: 'form',
    priority: 40,
    gives_coupon: false,
    targeting: { trigger: { type: 'immediate' } },
    design: { bg: '#ffffff', text: '#111827', accent: '#4f46e5', accent_text: '#ffffff' },
    content: { title: 'Escríbenos', body: 'Te respondemos hoy.', fields: [{ key: 'email', type: 'email', required: true, label: 'Correo' }], consents: [], cta: 'Enviar', success: '¡Gracias!' },
};
export const BANNER = { text: 'Usamos cookies para medir las visitas.', accept: 'Aceptar', reject: 'Solo las necesarias', privacyLabel: 'Política de privacidad' };

/** `web.js`, como lo arma el hub. */
function line(): string {
    const conf = {
        siteId: 'st_01JD3QG7Y2V8K6N4M5P9R0S1T2',
        siteKey: 'pk_prueba',
        endpoint: `${HUB}/v1/b`,
        platform: 'web',
        web: 'other',
        consentMode: 'informed',
        country: 'CO',
        currency: 'COP',
        waRef: { enabled: false, format: '{text} (ref: {token})', numbers: [], widgets: true },
        widgetsUrl: `${HUB}/p/pk_prueba/widgets.json`,
        widgetsJs: `${HUB}/p/js/abcabcabcabc/igr-widgets.js`,
        ...hub.config,
    };
    return readFileSync(join(BUNDLES, 'igr-line.js'), 'utf8').replace('__IGR_LINE__', JSON.stringify({ d: hub.domains, s: `${HUB}/p/js/abcabcabcabc/igr-web.js`, c: conf }));
}

async function answer(req: IncomingMessage, res: ServerResponse, url: URL): Promise<void> {
    let body = '';
    for await (const part of req) body += String(part);
    const send = (data: unknown, status = 200, type = 'application/json'): void => {
        res.writeHead(status, { 'Content-Type': type + '; charset=utf-8', 'Access-Control-Allow-Origin': String(req.headers.origin ?? '*'), 'Cache-Control': 'no-store' });
        res.end(typeof data === 'string' ? data : JSON.stringify(data));
    };
    const path = url.pathname;
    hub.asked.push(path + (path.endsWith('widgets.json') ? '?' + url.searchParams.get('page_type') : ''));
    if (hub.state === 'down') return void req.socket.destroy();
    if (hub.state === 'slow') return;
    const file = /^\/p\/js\/\w+\/(igr-[a-z-]+\.js)$/.exec(path)?.[1];
    if (file) return existsSync(join(BUNDLES, file)) ? send(readFileSync(join(BUNDLES, file), 'utf8'), 200, 'text/javascript') : send('', 404, 'text/javascript');
    if (path === '/p/pk_prueba/web.js') return send(line(), 200, 'text/javascript');
    if (path === '/v1/b') {
        hub.events.push(...(JSON.parse(body) as { events: Event[] }).events);
        return send({ accepted: 1 }, 202);
    }
    if (path === '/p/pk_prueba/widgets.json') return send({ widgets: hub.widgets, consents: [] });
    if (path === '/p/pk_prueba/visitor.json') return send({ known: false, returning: false, subscribed: {}, country: 'CO', segments: [] });
    if (path === '/p/pk_prueba/chat/messages' && req.method === 'POST') {
        const said = JSON.parse(body) as { text: string; page: Page; client_id: string };
        hub.messages.push({ text: said.text, page: said.page });
        const id = 'msg_' + hub.messages.length;
        return send({ chat_token: 'ct_1', message: { id, from: 'visitor', text: said.text, at: new Date().toISOString(), client_id: said.client_id }, cursor: id, check: null }, 201);
    }
    if (path === '/p/pk_prueba/chat/messages') {
        hub.seen.push(String(url.searchParams.get('page_url')));
        return send({ messages: [], cursor: url.searchParams.get('after'), typing: false, status: 'open', agent: { name: 'Sofía', kind: 'ai' }, poll_ms: 1000, rated: false, known: false, live: null, check: null });
    }
    return send({ error: 'unknown' }, 404);
}

function web(res: ServerResponse, url: URL): void {
    const at = url.hostname.replace(/^www\./, '') + url.pathname;
    const key = pages.has(at) ? at : [...pages.keys()].find((k) => k.endsWith('*') && at.startsWith(k.slice(0, -1)));
    const page = key ? pages.get(key) : undefined;
    res.writeHead(page ? 200 : 404, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end(page ? (typeof page === 'string' ? page : page(url)) : 'No está');
}

const server = createServer((req, res) => {
    const url = new URL(req.url ?? '/', `http://${req.headers.host}`);
    if (url.hostname === 'hub.test') answer(req, res, url).catch(() => res.destroy());
    else web(res, url);
});

export const start = (): Promise<void> => new Promise((done) => server.listen(PORT, '127.0.0.1', done));
export const stop = (): Promise<void> => new Promise((done) => {
    server.closeAllConnections();
    server.close(() => done());
});

/** Una tienda de tres páginas que recarga, con el código puesto, el chat y sin aviso de cookies: cada prueba cambia lo suyo. */
export function reset(): void {
    Object.assign(hub, { state: 'ok', events: [], asked: [], messages: [], seen: [], widgets: [CHAT], config: {}, domains: ['tienda.test', 'www.tienda.test'] });
    pages.clear();
    pages.set('tienda.test/', html('Mi tienda', '<h1>Bienvenida</h1>'));
    pages.set('tienda.test/products/camiseta-azul', html('Camiseta azul | Mi tienda', '<h1>Camiseta azul</h1>', LINE + PRODUCT('/products/camiseta-azul', 'Camiseta azul', '45000')));
    pages.set('tienda.test/products/gorra-roja', html('Gorra roja | Mi tienda', '<h1>Gorra roja</h1>', LINE + PRODUCT('/products/gorra-roja', 'Gorra roja', '30000')));
    pages.set('tienda.test/checkout', html('Pagar', '<h1>Pagar</h1>'));
}
