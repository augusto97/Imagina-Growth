import { describe, expect, it } from 'vitest';
import type { Site } from '@/api/types';
import type { ChannelAccount } from '@/features/channels/api';
import type { Mailbox } from '@/features/mailboxes/api';
import type { Destination } from '@/features/measurement/api';
import type { SheetsOverview } from '@/features/sheets/api';
import texts from '@/locales/es-CO/connections.json';
import type { Connection, ProviderInfo } from './api';
import { adsStatus, authorizedImaginaWhats, calendarStatus, CARD_KEYS, cardFromParam, channelStatus, channelsTabTarget, emailStatus, essentialsFor, GROUPS, linkedinProducts, linkedinStatus, nextStep, sendsCtaClicks, sheetsStatus, summarize, toggleCtaClicks, webStatus } from './hub';

const site = (over: Partial<Site> = {}): Site => ({
    id: 'sit_1',
    name: 'Tienda',
    url: 'https://tienda.co',
    host: 'tienda.co',
    platform: 'woocommerce',
    install: 'plugin',
    can: ['widgets', 'visits', 'orders', 'coupons', 'loyalty', 'product_page', 'push', 'restock', 'live_stock', 'own_forms', 'commands'],
    status: 'connected',
    plugin_version: '0.2.0',
    wp_version: null,
    wc_version: null,
    connected_at: '2026-11-01T00:00:00Z',
    last_seen_at: null,
    last_event_at: null,
    backfill: null,
    health_status: { state: 'ok', causes: [], checked_at: '2026-11-20T00:00:00Z' },
    ...over,
});

const account = (over: Partial<ChannelAccount>): ChannelAccount =>
    ({
        id: 'cha_1',
        channel: 'whatsapp',
        provider: 'meta_cloud',
        display_name: 'WhatsApp',
        identity: '+57 300 000 0000',
        status: 'active',
        is_default: true,
        domain: null,
        from_email: null,
        ...over,
    }) as ChannelAccount;

const connection = (over: Partial<Connection> = {}): Connection =>
    ({ id: 'oac_1', provider: 'google', kind: 'workspace', status: 'active', account_name: 'Tienda Ads', connections: [], ...over }) as unknown as Connection;
const provider = (connections: Connection[]): ProviderInfo => ({ key: 'google', configured: true, missing: [], redirect_uri: null, connections });
const destination = (over: Partial<Destination> = {}): Destination => ({ id: 'dst_1', platform: 'google', status: 'active', events_enabled: ['order.paid'], last_error: null, pixel_id: 'G-1', ...over }) as Destination;

describe('Conexiones: el estado de cada tarjeta en palabras', () => {
    it('tu web: sin sitio, sin terminar, sin datos, con atraso o al día', () => {
        expect(webStatus([]).label).toBe('webNone');
        expect(webStatus([site({ status: 'pending' })])).toMatchObject({ tone: 'attention', label: 'webPending' });
        expect(webStatus([site({ status: 'disconnected' })])).toMatchObject({ tone: 'attention', label: 'webDisconnected' });
        expect(webStatus([site({ health_status: { state: 'no_data', causes: [], checked_at: '' } })]).label).toBe('webNoData');
        expect(webStatus([site({ status: 'degraded' })]).label).toBe('webLagging');
        expect(webStatus([site()])).toMatchObject({ tone: 'on', label: 'webOk', detail: 'tienda.co' });
        // Con la línea de código (0.95.0) lo que falla es el código, no «los datos».
        const line = (cause: string) => site({ install: 'script', platform: 'shopify', health_status: { state: 'no_data', causes: [{ key: cause, severity: 'error', params: {} }], checked_at: '' } as never });
        expect(webStatus([line('line_gone')])).toMatchObject({ tone: 'attention', label: 'webCode' });
        expect(webStatus([line('line_blocked')])).toMatchObject({ tone: 'attention', label: 'webCode' });
    });

    it('canales: la cuenta activa y su número; solo los problemas piden atención', () => {
        expect(channelStatus([], 'whatsapp')).toMatchObject({ tone: 'off', label: 'notConnected' });
        expect(channelStatus([account({})], 'whatsapp')).toMatchObject({ tone: 'on', label: 'connected', detail: '+57 300 000 0000' });
        // Por Imagina Whats o Zender también está bien conectado: dice por dónde, sin pedir atención (0.79.0).
        expect(channelStatus([account({ provider: 'zender' })], 'whatsapp')).toMatchObject({ tone: 'on', label: 'viaZender' });
        expect(channelStatus([account({ provider: 'imagina_whats' })], 'whatsapp')).toMatchObject({ tone: 'on', label: 'viaImaginaWhats', detail: '+57 300 000 0000' });
        expect(channelStatus([account({ provider: 'imagina_whats' }), account({})], 'whatsapp')).toMatchObject({ tone: 'on', label: 'connected', params: { count: 2 } });
        expect(channelStatus([account({ provider: 'imagina_whats', problem: 'x' } as never)], 'whatsapp')).toMatchObject({ tone: 'attention', label: 'problem' });
        expect(channelStatus([account({ status: 'error' })], 'whatsapp').label).toBe('error');
        // En pausa sigue recibiendo, y reconectándose con Meta no está ni desconectado ni listo (0.75.0).
        expect(channelStatus([account({ status: 'paused' })], 'whatsapp')).toMatchObject({ tone: 'attention', label: 'channelPaused' });
        expect(channelStatus([account({ status: 'reconnecting' })], 'whatsapp')).toMatchObject({ tone: 'attention', label: 'reconnecting' });
        expect(channelStatus([account({ status: 'reconnecting' }), account({})], 'whatsapp')).toMatchObject({ tone: 'on', label: 'connected' });
        expect(channelStatus([account({ status: 'disconnected' })], 'whatsapp').tone).toBe('off');
        // Desconectado con conversaciones (sigue en connections.channels): se pide reconectar, no «sin conectar».
        expect(channelStatus([account({ status: 'disconnected' })], 'whatsapp', true)).toMatchObject({ tone: 'attention', label: 'disconnected' });
        expect(channelStatus([account({})], 'messenger').tone).toBe('off');
    });

    it('correo: dominio propio verificado, SMTP o DNS pendiente', () => {
        expect(emailStatus([account({ channel: 'email', provider: 'ses', from_email: 'hola@tienda.co' })])).toMatchObject({ tone: 'on', label: 'emailDomain', detail: 'hola@tienda.co' });
        expect(emailStatus([account({ channel: 'email', provider: 'smtp' })]).label).toBe('emailSmtp');
        // 0.58.0: con un proveedor por API, también «desde tu dominio»; sin verificar el dominio allá, falta verificarlo.
        expect(emailStatus([account({ channel: 'email', provider: 'brevo', from_email: 'hola@tienda.co' })])).toMatchObject({ tone: 'on', label: 'emailDomain', detail: 'hola@tienda.co' });
        expect(emailStatus([account({ channel: 'email', provider: 'mailgun', status: 'pending', domain: 'tienda.co' })])).toMatchObject({ tone: 'attention', label: 'emailDns', detail: 'tienda.co' });
        expect(emailStatus([account({ channel: 'email', provider: 'ses', status: 'pending', domain: 'tienda.co' })])).toMatchObject({ tone: 'attention', label: 'emailDns', detail: 'tienda.co' });
        expect(emailStatus(undefined).tone).toBe('off');
    });

    it('correo: también lo que se recibe (0.96.0); primero lo que se cayó y después lo que falta', () => {
        const sends = [account({ channel: 'email', provider: 'ses', from_email: 'hola@tienda.co' })];
        const box = (over: Partial<Mailbox> = {}) => ({ id: 'imb_1', public_address: 'ventas@tienda.co', last_received_at: '2026-12-24T10:00:00Z', confirmation: null, problem: null, ...over }) as Mailbox;
        const waiting = box({ last_received_at: null });
        expect(emailStatus(sends, [box()])).toMatchObject({ tone: 'on', label: 'emailBoth', detail: 'hola@tienda.co' });
        // Entran y no hay con qué contestarlos.
        expect(emailStatus([], [box()])).toMatchObject({ tone: 'attention', label: 'mailOnly', detail: 'ventas@tienda.co' });
        expect(emailStatus(sends, [waiting])).toMatchObject({ tone: 'attention', label: 'mailWaiting' });
        expect(emailStatus([account({ channel: 'email', provider: 'ses', status: 'pending', domain: 'tienda.co' })], [waiting])).toMatchObject({ label: 'emailDns' });
        expect(emailStatus(sends, [box({ problem: { code: 'quiet', since: null, message: 'x' } })])).toMatchObject({ tone: 'attention', label: 'mailStopped', detail: 'ventas@tienda.co' });
        expect(emailStatus(sends, [])).toMatchObject({ tone: 'on', label: 'emailDomain' });
        for (const label of ['emailBoth', 'mailOnly', 'mailWaiting', 'mailConfirm', 'mailStopped']) expect(texts.connections.hub.status).toHaveProperty(label);
    });

    it('anuncios: con un clic, faltan las cuentas, venció, a mano o con errores de entrega', () => {
        expect(adsStatus(undefined, undefined).label).toBe('notConnected');
        expect(adsStatus(provider([connection()]), undefined).label).toBe('pickAccounts');
        expect(adsStatus(provider([connection({ status: 'expired' })]), destination()).label).toBe('reconnect');
        expect(adsStatus(provider([connection()]), destination())).toMatchObject({ tone: 'on', label: 'sending', detail: 'Tienda Ads' });
        expect(adsStatus(provider([]), destination())).toMatchObject({ tone: 'on', label: 'sendingManual', detail: 'G-1' });
        expect(adsStatus(provider([]), destination({ last_error: 'token inválido' })).label).toBe('deliveryError');
        expect(adsStatus(provider([]), destination({ status: 'paused' })).label).toBe('paused');
        expect(calendarStatus(2)).toMatchObject({ tone: 'on', params: { count: 2 } });
        expect(calendarStatus(0).tone).toBe('off');
        // Conectada pero con el acceso vencido: no sale en verde (0.77.0).
        expect(calendarStatus(2, 1)).toMatchObject({ tone: 'attention', label: 'calendarReconnect', params: { count: 1 } });
    });

    it('LinkedIn: sin conectar, vencida, sin cuenta elegida, con productos por aprobar, con errores o enviando', () => {
        const info = (over: Partial<NonNullable<Connection['linkedin']>> = {}, conn: Partial<Connection> = {}): ProviderInfo => ({
            ...provider([
                connection({
                    provider: 'linkedin',
                    account_name: 'Ana Ruiz',
                    uses: ['ads', 'pages', 'leads', 'conversions', 'comments'],
                    linkedin: { ad_accounts: [{ urn: 'urn:li:sponsoredAccount:507404993', name: 'Tienda Ads' }], pages: [], ad_account: 'urn:li:sponsoredAccount:507404993', page: null, missing_products: [], assets_error: null, reconnect_by: null, ...over },
                    ...conn,
                }),
            ]),
            key: 'linkedin',
        });
        expect(linkedinStatus(undefined, undefined)).toMatchObject({ tone: 'off', label: 'notConnected' });
        expect(linkedinStatus(info({}, { status: 'expired' }), undefined)).toMatchObject({ tone: 'attention', label: 'reconnect', detail: 'Ana Ruiz' });
        expect(linkedinStatus(info({ ad_account: null }), undefined)).toMatchObject({ label: 'pickAccounts', detail: 'Ana Ruiz' });
        expect(linkedinStatus(info({ missing_products: [{ use: 'leads', product: 'Lead Sync API' }] }), undefined)).toMatchObject({ label: 'linkedinMissing', params: { count: 1 }, detail: 'Tienda Ads' });
        expect(linkedinStatus(info(), destination({ platform: 'linkedin', last_error: 'La regla no existe' })).label).toBe('deliveryError');
        expect(linkedinStatus(info(), destination({ platform: 'linkedin' }))).toMatchObject({ tone: 'on', label: 'linkedinOn', detail: 'Tienda Ads' });
    });

    it('LinkedIn: qué producto quedó y cuál falta, en el orden leads, conversiones y comentarios', () => {
        expect(linkedinProducts(null)).toEqual([
            { use: 'leads', granted: false },
            { use: 'conversions', granted: false },
            { use: 'comments', granted: false },
        ]);
        const linkedin = { ad_accounts: [], pages: [], ad_account: null, page: null, missing_products: [{ use: 'comments', product: 'Community Management API' }], assets_error: null, reconnect_by: null };
        expect(linkedinProducts({ uses: ['ads', 'leads', 'conversions'], linkedin }).map((p) => p.granted)).toEqual([true, true, false]);
        // Un uso que LinkedIn no devolvió en el permiso también falta, aunque no venga en missing_products.
        expect(linkedinProducts({ uses: ['ads', 'leads'], linkedin: null }).map((p) => p.granted)).toEqual([true, false, false]);
    });

    it('los clics que valen se prenden y apagan sin tocar los demás eventos', () => {
        expect(sendsCtaClicks(destination())).toBe(false);
        expect(toggleCtaClicks(['order.paid'], true)).toEqual(['order.paid', 'cta.clicked']);
        expect(toggleCtaClicks(['order.paid', 'cta.clicked'], false)).toEqual(['order.paid']);
        expect(sendsCtaClicks(destination({ events_enabled: ['cta.clicked'] }))).toBe(true);
    });

    it('las rutas de antes abren la tarjeta que corresponde', () => {
        expect(cardFromParam('correo')).toBe('email');
        expect(cardFromParam('whatsapp')).toBe('whatsapp');
        expect(cardFromParam('meta_whatsapp')).toBe('whatsapp');
        expect(cardFromParam('imagina_whats')).toBe('whatsapp');
        expect(cardFromParam('nada')).toBeNull();
        expect(channelsTabTarget('email')).toEqual({ to: 'card', card: 'email' });
        expect(channelsTabTarget('sms')).toEqual({ to: 'card', card: 'sms' });
        expect(channelsTabTarget('suppressions')).toEqual({ to: 'suppressions' });
        expect(channelsTabTarget(null)).toEqual({ to: 'hub' });
    });

    it('al volver autorizado de Imagina Whats abre el diálogo en lugar del aviso (0.34.0, A14)', () => {
        expect(authorizedImaginaWhats('imagina_whats', 'ok')).toBe(true);
        expect(authorizedImaginaWhats('imagina_whats', 'error')).toBe(false);
        expect(authorizedImaginaWhats('meta_whatsapp', 'ok')).toBe(false);
        expect(authorizedImaginaWhats(null, null)).toBe(false);
    });

    it('un canal conectado que no está enviando pide atención, no dice «Conectado» (0.77.0)', () => {
        const wa = (over: object) => ({ channel: 'whatsapp', provider: 'meta_cloud', status: 'active', is_default: true, identity: '+57 300', display_name: 'WhatsApp', ...over }) as unknown as ChannelAccount;
        const problem = { code: 'auth', since: null, message: 'x', action: 'token' };
        expect(channelStatus([wa({ is_default: false, identity: '+57 301', problem }), wa({})], 'whatsapp')).toMatchObject({ tone: 'attention', label: 'problem', detail: '+57 301' });
        expect(channelStatus([wa({ restriction: { message: 'x', start: true, reply: false } })], 'whatsapp')).toMatchObject({ tone: 'attention', label: 'restricted' });
        // Un aviso de Meta que no frena nada no cambia el estado.
        expect(channelStatus([wa({ restriction: { message: 'x', start: false, reply: false } })], 'whatsapp').label).toBe('connected');
        expect(emailStatus([wa({ channel: 'email', provider: 'smtp', from_email: 'hola@moda.co', problem })])).toMatchObject({ tone: 'attention', label: 'problem', detail: 'hola@moda.co' });
    });

    it('el resumen cuenta lo que funciona y lo que pide atención', () => {
        expect(summarize({ web: { tone: 'on', label: 'webOk' }, whatsapp: { tone: 'attention', label: 'error' }, email: { tone: 'off', label: 'notConnected' } }, ['web', 'whatsapp', 'email'])).toEqual({
            on: 1,
            total: 3,
            attention: ['whatsapp'],
        });
    });

    it('cada tarjeta y cada estado tienen su texto', () => {
        const hub = (texts as unknown as { connections: { hub: { cards: Record<string, { name: string; allows: string }>; groups: Record<string, { title: string }>; status: Record<string, string> } } }).connections.hub;
        for (const key of CARD_KEYS) {
            expect(hub.cards[key]?.name, key).toBeTruthy();
            expect(hub.cards[key]?.allows, key).toBeTruthy();
        }
        for (const g of GROUPS) expect(hub.groups[g.key]?.title, g.key).toBeTruthy();
        const labels = ['webNone', 'webPending', 'webDisconnected', 'webNoData', 'webLagging', 'notConnected', 'disconnected', 'connected_one', 'viaImaginaWhats', 'viaZender', 'error', 'paused', 'channelPaused', 'reconnecting', 'problem', 'restricted', 'pending', 'emailDomain', 'emailSmtp', 'emailDns', 'reconnect', 'pickAccounts', 'deliveryError', 'sending', 'sendingManual', 'calendarOn_one', 'calendarReconnect_one', 'calendarReconnect_other', 'spendOnly', 'webOk_one', 'linkedinOn', 'linkedinMissing_one', 'linkedinMissing_other'];
        for (const label of labels) expect(hub.status[label], label).toBeTruthy();
    });
});

describe('Conexiones con el siguiente paso (0.34.0, A12)', () => {
    const on = { tone: 'on' as const, label: 'connected_one' };
    const off = { tone: 'off' as const, label: 'notConnected' };
    const broken = { tone: 'attention' as const, label: 'error' };

    it('lo esencial depende del tipo de negocio, con WhatsApp primero', () => {
        expect(essentialsFor({ businessType: 'store', site: 'none', canSeeSites: true })).toEqual(['whatsapp', 'web', 'email', 'meta']);
        expect(essentialsFor({ businessType: 'services', site: 'none', canSeeSites: true })).toEqual(['whatsapp', 'email', 'meta']);
        expect(essentialsFor({ businessType: 'services', site: 'connected', canSeeSites: true })).toEqual(['whatsapp', 'web', 'email', 'meta']);
        expect(essentialsFor({ businessType: null, site: 'none', canSeeSites: true })).toEqual(['whatsapp', 'email', 'meta']);
        expect(essentialsFor({ businessType: 'store', site: 'connected', canSeeSites: false })).toEqual(['whatsapp', 'email', 'meta']);
    });

    it('un negocio sin WordPress llega a completo', () => {
        const essentials = essentialsFor({ businessType: 'services', site: 'none', canSeeSites: true });
        const summary = summarize({ whatsapp: on, email: on, meta: on, web: off }, essentials);
        expect(summary.on).toBe(summary.total);
        expect(nextStep({ whatsapp: on, email: on, meta: on, web: off }, essentials)).toBeNull();
    });

    it('el siguiente paso arregla primero lo que falla y después conecta lo que falta, en orden', () => {
        const essentials = essentialsFor({ businessType: 'store', site: 'connected', canSeeSites: true });
        expect(nextStep({ whatsapp: on, web: on, email: off, meta: broken }, essentials)).toEqual({ card: 'meta', action: 'fix' });
        expect(nextStep({ whatsapp: on, web: on, email: off, meta: off }, essentials)).toEqual({ card: 'email', action: 'connect' });
        expect(nextStep({ whatsapp: off, web: off, email: off, meta: off }, essentials)).toEqual({ card: 'whatsapp', action: 'connect' });
        expect(nextStep({}, essentials)).toBeNull();
    });

    it('las conversaciones van primero y cada paso tiene su texto', () => {
        expect(GROUPS[0]?.key).toBe('conversations');
        const next = (texts as unknown as { connections: { hub: { next: Record<string, Record<string, string>> } } }).connections.hub.next;
        for (const card of ['whatsapp', 'web', 'email', 'meta']) {
            expect(next.connect?.[card], card).toBeTruthy();
            expect(next.fix?.[card], card).toBeTruthy();
            expect(next.why?.[card], card).toBeTruthy();
        }
    });
});

describe('Google Sheets en Conexiones (0.90.0)', () => {
    const sheets = (over: Partial<SheetsOverview> = {}): SheetsOverview => ({ connected: true, status: 'active', configured: true, picker: false, account: 'clinica@gmail.com', uses: { exports: 0, broken: 0, actions: 0 }, files: [], ...over });

    it('dice si falta conectar, si hay que volver a hacerlo, cuántas hojas se llenan y cuántas se detuvieron', () => {
        expect(sheetsStatus(undefined)).toBeUndefined();
        expect(sheetsStatus(sheets({ connected: false, status: 'none', account: null }))).toEqual({ tone: 'off', label: 'notConnected' });
        expect(sheetsStatus(sheets({ connected: false, status: 'expired', uses: { exports: 2, broken: 2, actions: 0 } }))).toMatchObject({ tone: 'attention', label: 'reconnect', detail: 'clinica@gmail.com' });
        expect(sheetsStatus(sheets({ uses: { exports: 3, broken: 1, actions: 0 } }))).toMatchObject({ tone: 'attention', label: 'sheetsBroken', params: { count: 1 } });
        expect(sheetsStatus(sheets({ uses: { exports: 3, broken: 0, actions: 0 } }))).toMatchObject({ tone: 'on', label: 'sheetsOn', params: { count: 3 } });
        expect(sheetsStatus(sheets())).toMatchObject({ tone: 'on', label: 'connected' });
    });

    it('tiene su grupo, al final, y se abre también por los nombres que usa la gente', () => {
        expect(GROUPS.at(-1)).toEqual({ key: 'sheets', cards: ['sheets'] });
        for (const name of ['sheets', 'hojas', 'google_sheets']) expect(cardFromParam(name), name).toBe('sheets');
    });
});
