import type { Me, Workspace } from '@/api/types';
import type { KnowledgeResponse } from '@/features/agent/knowledge';
import type { HelpFinding, HelpItem, HelpPage, HelpSearch } from './types';

/* Una pinturería con parte de lo que sabe su agente en la página de ayuda: lo usan las pruebas de esta carpeta. */

export const workspace = {
    id: 'ws_1',
    name: 'Pinturas Demo',
    slug: 'pinturas',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'],
    requires_two_factor: false,
} as unknown as Workspace;

export const me = { user: { id: 'usr_1', name: 'Quien administra', email: 'admin@pinturas.test', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as unknown as Me;

export const PAGE_URL = 'https://growth.test/p/pk_1/ayuda';

export const COST: HelpFinding = { kind: 'cost', why: 'Habla de tus costos, de lo que ganas o de hasta dónde puedes bajar el precio.', text: 'Nuestro costo es 40.000', mark: 'cost:aaa' };
export const EMAIL: HelpFinding = { kind: 'team_email', why: 'Trae el correo de alguien de tu equipo.', text: 'laura@pinturas.test', mark: 'email:bbb' };

export function item(patch: Partial<HelpItem>): HelpItem {
    return {
        id: 'kns_envio',
        kind: 'faq',
        title: '¿Cuánto tarda un envío?',
        lead: 'De dos a cinco días.',
        topic: 'envios',
        state: 'off',
        findings: [],
        url: null,
        updated_at: '2026-12-20T15:00:00Z',
        votes: { yes: 0, no: 0, wanted: [] },
        ...patch,
    };
}

/** Dos que se ven, una lista, una con algo interno y una que dejó de verse. */
export const ITEMS: HelpItem[] = [
    item({ id: 'profile:shipping', kind: 'profile', title: '¿Cómo son los envíos?', lead: 'A todo el país.', state: 'on', url: `${PAGE_URL}/envios`, votes: { yes: 8, no: 2, wanted: [] } }),
    item({ id: 'kns_nequi', title: '¿Puedo pagar con Nequi?', lead: 'Sí, y con Daviplata.', topic: 'pagos', state: 'on', url: `${PAGE_URL}/puedo-pagar-con-nequi`, votes: { yes: 1, no: 3, wanted: ['pagar en cuotas'] } }),
    item({}),
    item({ id: 'kns_mayor', title: 'Precio al por mayor', lead: 'Nuestro costo es 40.000…', topic: null, findings: [COST] }),
    item({ id: 'kns_garantia', title: '¿Qué garantía tienen?', lead: 'Un año. Escribe a laura@pinturas.test', topic: 'cambios', state: 'held', findings: [EMAIL] }),
];

export function page(patch: Partial<HelpPage> = {}, settings: Partial<HelpPage['settings']> = {}): HelpPage {
    return {
        settings: {
            on: true,
            title: null,
            intro: null,
            index: false,
            topics: [
                { key: 'envios', name: 'Envíos' },
                { key: 'cambios', name: 'Cambios y devoluciones' },
                { key: 'pagos', name: 'Pagos' },
            ],
            ...settings,
        },
        default_title: 'Ayuda de Pinturas Demo',
        url: PAGE_URL,
        counts: { on: 2, held: 1, off: 2 },
        ways: [
            { key: 'whatsapp', label: 'Escribir por WhatsApp' },
            { key: 'chat', label: 'Abrir el chat de nuestra web' },
        ],
        site: { url: 'https://pinturas.test', plugin: '0.1.32', ready: true, needs: '0.1.32' },
        can_manage: true,
        ...patch,
    };
}

export const SEARCHES: HelpSearch[] = [
    { id: 'aaa', query: 'factura electrónica', times: 4, last_at: '2026-12-20T15:00:00Z', known: null },
    { id: 'bbb', query: 'tiempo de entrega', times: 1, last_at: '2026-12-19T15:00:00Z', known: { id: 'kns_envio', title: '¿Cuánto tarda un envío?' } },
];

const source = (id: string, question: string, body: string) => ({
    id,
    kind: 'faq' as const,
    title: question,
    status: 'ready' as const,
    error: null,
    error_message: null,
    url: null,
    file_name: null,
    bytes: 40,
    question,
    body,
    chunks: 1,
    words: 6,
    synced_at: null,
    updated_at: null,
    can_resync: false,
});

export function knowledge(patch: Partial<KnowledgeResponse> = {}): KnowledgeResponse {
    return {
        profile: { scope: null, sections: { about: '', offer: '', shipping: 'A todo el país.', hours: '', contact: '', payment_methods: '', returns: '', faq: '', other: '' }, words: 4, max_words: 3000 },
        sources: [
            { ...source('kns_nequi', '¿Puedo pagar con Nequi?', 'Sí, y con Daviplata.'), help: { state: 'on', topic: 'pagos', url: `${PAGE_URL}/puedo-pagar-con-nequi` } },
            { ...source('kns_garantia', '¿Qué garantía tienen?', 'Un año. Escribe a laura@pinturas.test'), help: { state: 'held', topic: 'cambios', url: null } },
            { ...source('kns_mayor', 'Precio al por mayor', 'Nuestro costo es 40.000 y se vende en 90.000.'), help: { state: 'off', topic: null, url: null } },
        ],
        usage: { sources: 3, words: 40, max_sources: 200, max_words: 300000 },
        gaps_open: 0,
        limits: { file_mb: 10, file_types: ['pdf'], web_import_pages: 30, profile_words: 3000 },
        site_url: 'https://pinturas.test',
        can_manage: true,
        ...patch,
    };
}
