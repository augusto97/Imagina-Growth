import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { feedNote, moveQuestion, nextAnswer, qaProblems } from './qa';
import { QuestionDialog } from './QuestionDialog';
import { QuestionsTab } from './QuestionsTab';
import { ReviewCard } from './ReviewCard';
import { SettingsTab } from './SettingsTab';
import type { GoogleFeedOptions, ProductQuestion, ProductQuestionsResponse, Review, ReviewSettings, ReviewSettingsResponse } from './types';

/*
 * Preguntas de la ficha y feed para Google Shopping (0.56.0): la lógica pura, la tarjeta del feed y la de preguntas en
 * Ajustes, la pestaña «Preguntas» (publicar, ocultar, reordenar), el diálogo que llega desde el chat y «Sugerir
 * respuesta» en la respuesta del dueño.
 */

const workspace = {
    id: 'ws_1', name: 'Pinturas del Eje', slug: 'eje', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO',
    settings: {}, status: 'active', role: 'owner', abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'useInbox', 'useAi'], requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const settings: ReviewSettings = {
    request: {
        enabled: false, trigger: 'completed', days: 7, category_days: [], channels: ['email'], email_template_id: null, whatsapp_template_id: null,
        sms_template_id: null, skip_reviewed: true, kind: 'marketing', reclassify_reason: null, link_days: 60,
    },
    moderation: { mode: 'manual' },
    google_review_url: null,
    publish_to_store: true,
    reply_author: null,
    storefront: { ai_summary: true, write: true },
    qa: { enabled: true },
};
const feed = (over: Partial<GoogleFeedOptions> = {}): GoogleFeedOptions => ({ enabled: false, url: null, stats: { reviews: 64, products: 10, with_gtin: 7 }, min_for_stars: 50, ...over });
const settingsResponse = (f: GoogleFeedOptions = feed(), oldSites: { id: string; name: string; plugin_version: string | null }[] = []): ReviewSettingsResponse => ({
    settings,
    options: {
        templates: { email: [], whatsapp: [], sms: [] }, categories: [], loyalty_active: false, rewards: { review: 0, media: 0 }, photos_supported: true, can_reclassify: true,
        storefront: { plugin: { version: '0.1.12', old_sites: [] }, ai_available: true, summaries: 0, min_reviews: 3 },
        google_feed: f,
        qa: { plugin: { version: '0.1.19', old_sites: oldSites }, published: 3 },
    },
});

const question = (over: Partial<ProductQuestion>): ProductQuestion => ({
    id: 'pq_1', product_id: 'prd_1', question: '¿Sirve para exteriores?', answer: 'Sí, resiste lluvia y sol.', status: 'published', position: 0, source: 'manual',
    conversation_id: null, created_at: null, updated_at: null, ...over,
});
const questionsResponse = (over: Partial<ProductQuestionsResponse['meta']> = {}): ProductQuestionsResponse => ({
    data: [
        {
            product: { id: 'prd_1', name: 'Vinilo Tipo 1', sku: 'V1', image: null, url: 'https://eje.co/p/vinilo' },
            published: 1,
            questions: [question({}), question({ id: 'pq_2', question: '¿Cuánto rinde?', answer: null, status: 'draft', position: 1, source: 'chat', conversation_id: 'cnv_1' })],
            updated_at: null,
        },
    ],
    meta: { enabled: true, plugin: { version: '0.1.19', old_sites: [] }, limits: { items: 30, question: 300, answer: 1000 }, ai_available: true, ...over },
});

let calls: { url: string; method: string; body: unknown }[] = [];
let routes: Record<string, unknown> = {};

beforeEach(() => {
    calls = [];
    routes = {};
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            const method = init?.method ?? 'GET';
            calls.push({ url, method, body });
            const key = Object.keys(routes).find((k) => `${method} ${url}`.includes(k));
            const out = key ? routes[key] : {};
            return Promise.resolve(new Response(JSON.stringify(typeof out === 'function' ? (out as (b: unknown) => unknown)(body) : out), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(node: ReactNode, ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: ws, me }}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('lógica de las preguntas y del feed', () => {
    it('pide producto y pregunta, respeta los límites y para publicar exige la respuesta', () => {
        expect(qaProblems({ productId: null, question: ' ', answer: '' }, false)).toEqual(['product', 'question']);
        expect(qaProblems({ productId: 'prd_1', question: 'x'.repeat(301), answer: 'y'.repeat(1001) }, false)).toEqual(['questionLong', 'answerLong']);
        expect(qaProblems({ productId: 'prd_1', question: '¿Rinde?', answer: '' }, true)).toEqual(['answerMissing']);
        expect(qaProblems({ productId: 'prd_1', question: '¿Rinde?', answer: '' }, false)).toEqual([]);
    });

    it('propone como respuesta el primer mensaje del negocio después del cliente', () => {
        const messages = [
            { id: 'm1', direction: 'in' as const, text: '¿Sirve para exteriores?' },
            { id: 'm2', direction: 'in' as const, text: 'Es para una terraza' },
            { id: 'm3', direction: 'out' as const, text: '  ' },
            { id: 'm4', direction: 'out' as const, text: ' Sí, resiste lluvia y sol. ' },
            { id: 'm5', direction: 'out' as const, text: 'Otra cosa' },
        ];
        expect(nextAnswer(messages, 'm1')).toBe('Sí, resiste lluvia y sol.');
        expect(nextAnswer(messages, 'm5')).toBe('');
        expect(nextAnswer(messages, 'no-existe')).toBe('');
    });

    it('mueve una pregunta sin salirse de la lista', () => {
        const list = [question({ id: 'a' }), question({ id: 'b' }), question({ id: 'c' })];
        expect(moveQuestion(list, 1, -1)).toEqual(['b', 'a', 'c']);
        expect(moveQuestion(list, 2, 1)).toEqual(['a', 'b', 'c']);
    });

    it('dice lo honesto del feed: vacío, faltan reseñas para las estrellas o productos sin GTIN', () => {
        expect(feedNote(feed({ stats: { reviews: 0, products: 0, with_gtin: 0 } }))).toBe('empty');
        expect(feedNote(feed({ stats: { reviews: 12, products: 3, with_gtin: 3 } }))).toBe('fewReviews');
        expect(feedNote(feed())).toBe('noGtin');
        expect(feedNote(feed({ stats: { reviews: 80, products: 4, with_gtin: 4 } }))).toBe('ok');
    });
});

describe('ajustes: Google Shopping y preguntas en la ficha', () => {
    it('enciende el feed y muestra el enlace con los pasos de Merchant Center', async () => {
        routes = {
            'GET /api/w/ws_1/reviews/settings': settingsResponse(),
            'PUT /api/w/ws_1/reviews/google-feed': { google_feed: feed({ enabled: true, url: 'https://growth.imagina.cloud/feeds/google-reviews/grf_abc.xml' }) },
        };
        show(<SettingsTab />);
        expect(await screen.findByText('Mostrar tus reseñas en Google Shopping')).toBeTruthy();
        expect(screen.getByText('64 reseñas en el feed · 7 de 10 productos con GTIN')).toBeTruthy();
        expect(screen.getByText(/3 productos no tienen GTIN y Google los empareja peor/)).toBeTruthy();
        await userEvent.click(screen.getByRole('switch', { name: 'Publicar el feed de reseñas' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PUT' && c.url.endsWith('/reviews/google-feed'))).toBe(true));
        expect(calls.find((c) => c.url.endsWith('/reviews/google-feed'))?.body).toEqual({ enabled: true });
        expect(await screen.findByDisplayValue('https://growth.imagina.cloud/feeds/google-reviews/grf_abc.xml')).toBeTruthy();
        expect(screen.getByText('En Google Merchant Center')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Cambiar el enlace' })).toBeTruthy();
    });

    it('con pocas reseñas dice cuántas faltan para las estrellas', async () => {
        routes = { 'GET /api/w/ws_1/reviews/settings': settingsResponse(feed({ stats: { reviews: 48, products: 5, with_gtin: 5 } })) };
        show(<SettingsTab />);
        expect(await screen.findByText('Google muestra las estrellas desde 50 reseñas en total: faltan 2.')).toBeTruthy();
    });

    it('apaga las preguntas frecuentes con los demás ajustes y avisa del plugin anterior', async () => {
        routes = {
            'GET /api/w/ws_1/reviews/settings': settingsResponse(feed(), [{ id: 'st_1', name: 'Tienda Eje', plugin_version: '0.1.18' }]),
            'PUT /api/w/ws_1/reviews/settings': (b: unknown) => ({ ...settingsResponse(), settings: b }),
        };
        show(<SettingsTab />);
        expect(await screen.findByText('Preguntas frecuentes en la ficha')).toBeTruthy();
        expect(screen.getByText('Actualiza el plugin a la 0.1.19')).toBeTruthy();
        expect(screen.getByText('Tienda Eje (versión 0.1.18)')).toBeTruthy();
        expect(screen.getByDisplayValue('[igr_preguntas]')).toBeTruthy();
        await userEvent.click(screen.getByRole('switch', { name: 'Mostrar las preguntas frecuentes' }));
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PUT' && c.url.endsWith('/reviews/settings'))).toBe(true));
        expect((calls.find((c) => c.method === 'PUT')?.body as ReviewSettings).qa).toEqual({ enabled: false });
    });
});

describe('pestaña Preguntas', () => {
    it('lista por producto, oculta una publicada y reordena', async () => {
        routes = { 'GET /api/w/ws_1/reviews/questions': questionsResponse() };
        show(<QuestionsTab />);
        expect(await screen.findByText('Vinilo Tipo 1')).toBeTruthy();
        expect(screen.getByText('1 publicada de 30')).toBeTruthy();
        expect(screen.getByText('Sin respuesta todavía')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Del chat' }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_1');
        // Sin respuesta no se puede publicar.
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Publicar' }).disabled).toBe(true);

        await userEvent.click(screen.getByRole('button', { name: 'Ocultar de la ficha' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PUT' && c.url.endsWith('/reviews/questions/pq_1'))).toBe(true));
        expect(calls.find((c) => c.url.endsWith('/reviews/questions/pq_1'))?.body).toEqual({ status: 'hidden' });

        await userEvent.click(screen.getAllByRole('button', { name: 'Bajar' })[0] as HTMLElement);
        await waitFor(() => expect(calls.some((c) => c.url.endsWith('/reviews/questions/reorder'))).toBe(true));
        expect(calls.find((c) => c.url.endsWith('/reviews/questions/reorder'))?.body).toEqual({ product_id: 'prd_1', ids: ['pq_2', 'pq_1'] });
    });

    it('apagadas o con un plugin anterior lo dice', async () => {
        routes = { 'GET /api/w/ws_1/reviews/questions': questionsResponse({ enabled: false, plugin: { version: '0.1.19', old_sites: [{ id: 'st_1', name: 'Tienda Eje', plugin_version: null }] } }) };
        show(<QuestionsTab />);
        expect(await screen.findByText('Las preguntas frecuentes están apagadas')).toBeTruthy();
        expect(screen.getByText('Actualiza el plugin a la 0.1.19')).toBeTruthy();
        expect(screen.getByText('Tienda Eje (versión desconocida)')).toBeTruthy();
    });

    it('sin preguntas explica cómo empezar', async () => {
        routes = { 'GET /api/w/ws_1/reviews/questions': { ...questionsResponse(), data: [] } };
        show(<QuestionsTab />);
        expect(await screen.findByText('Todavía no hay preguntas')).toBeTruthy();
        expect(screen.getByText(/«Guardar como pregunta de un producto»/)).toBeTruthy();
    });
});

describe('diálogo de la pregunta', () => {
    it('desde el chat trae la pregunta y la respuesta, pide el producto y guarda el borrador con su origen', async () => {
        routes = { 'GET /api/w/ws_1/reviews/questions/products': { data: [{ id: 'prd_1', name: 'Vinilo Tipo 1', sku: 'V1', image: null, url: null, published: 2 }] }, 'POST /api/w/ws_1/reviews/questions': question({ status: 'draft' }) };
        const agent = { ...workspace, abilities: ['viewWorkspace', 'useInbox'] } as unknown as Workspace;
        show(<QuestionDialog open onOpenChange={() => undefined} question="¿Sirve para exteriores?" answer="Sí, resiste lluvia y sol." origin={{ conversationId: 'cnv_1', messageId: 'msg_1' }} />, agent);
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByLabelText<HTMLTextAreaElement>('Pregunta').value).toBe('¿Sirve para exteriores?');
        expect(within(dialog).getByLabelText<HTMLTextAreaElement>('Respuesta').value).toBe('Sí, resiste lluvia y sol.');
        // Quien solo atiende el chat guarda borradores: no ve «Publicar», sí «Pulir con IA».
        expect(within(dialog).queryByRole('button', { name: 'Publicar' })).toBeNull();
        expect(within(dialog).getByRole('button', { name: 'Pulir con IA' })).toBeTruthy();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Guardar borrador' }));
        expect(within(dialog).getByText('Elige el producto.')).toBeTruthy();

        await userEvent.click(await within(dialog).findByRole('button', { name: /Vinilo Tipo 1/ }));
        await userEvent.click(within(dialog).getByRole('button', { name: 'Guardar borrador' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/reviews/questions'))).toBe(true));
        expect(calls.find((c) => c.method === 'POST')?.body).toEqual({
            product_id: 'prd_1',
            question: '¿Sirve para exteriores?',
            answer: 'Sí, resiste lluvia y sol.',
            status: 'draft',
            conversation_id: 'cnv_1',
            message_id: 'msg_1',
        });
    });

    it('para publicar pide la respuesta y «Pulir con IA» deja el texto en el editor', async () => {
        routes = { 'POST /api/w/ws_1/reviews/questions/polish': { question: '¿Sirve para exteriores?', answer: 'Sí. Resiste la lluvia y el sol.' } };
        show(<QuestionDialog open onOpenChange={() => undefined} product={{ id: 'prd_1', name: 'Vinilo Tipo 1', sku: null, image: null, url: null }} question="oiga sirve pa afuera?" />);
        const dialog = await screen.findByRole('dialog');
        await userEvent.click(within(dialog).getByRole('button', { name: 'Publicar' }));
        expect(within(dialog).getByText('Para publicarla, escribe la respuesta.')).toBeTruthy();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Pulir con IA' }));
        await waitFor(() => expect(within(dialog).getByLabelText<HTMLTextAreaElement>('Respuesta').value).toBe('Sí. Resiste la lluvia y el sol.'));
        expect(within(dialog).getByLabelText<HTMLTextAreaElement>('Pregunta').value).toBe('¿Sirve para exteriores?');
        expect(calls.find((c) => c.url.endsWith('/polish'))?.body).toEqual({ question: 'oiga sirve pa afuera?', answer: '', product_id: 'prd_1' });
    });
});

describe('sugerir respuesta a una reseña', () => {
    const review: Review = {
        id: 'rv_1', status: 'published', rating: 2, title: null, body: 'Llegó tarde.', author: 'Ana R.', verified: true, source: 'request',
        product: { id: 'prd_1', name: 'Vinilo Tipo 1', image: null }, contact_id: null, order: null, media: [], flags: [], flag_details: {}, reply: null,
        replied_at: null, reject_reason: null, sync_status: null, sync_error: null, on_store: true, created_at: null, published_at: null, moderated_at: null,
    };

    it('deja el borrador de la IA en el editor y publica igual que siempre', async () => {
        routes = {
            'POST /api/w/ws_1/reviews/rv_1/reply-draft': { text: 'Ana, qué pena la demora. Escríbenos por WhatsApp y lo revisamos.' },
            'PUT /api/w/ws_1/reviews/rv_1/reply': { ...review, reply: 'x' },
        };
        show(<ReviewCard review={review} />);
        await userEvent.click(screen.getByRole('button', { name: 'Responder' }));
        const dialog = await screen.findByRole('dialog');
        await userEvent.click(within(dialog).getByRole('button', { name: 'Sugerir respuesta' }));
        await waitFor(() => expect(within(dialog).getByLabelText<HTMLTextAreaElement>('Respuesta').value).toBe('Ana, qué pena la demora. Escríbenos por WhatsApp y lo revisamos.'));
        await userEvent.click(within(dialog).getByRole('button', { name: 'Guardar respuesta' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'PUT' && c.url.endsWith('/reviews/rv_1/reply'))).toBe(true));
        expect(calls.find((c) => c.method === 'PUT')?.body).toEqual({ text: 'Ana, qué pena la demora. Escríbenos por WhatsApp y lo revisamos.' });
    });

    it('sin permiso de IA no aparece', async () => {
        show(<ReviewCard review={review} />, { ...workspace, abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'] });
        await userEvent.click(screen.getByRole('button', { name: 'Responder' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).queryByRole('button', { name: 'Sugerir respuesta' })).toBeNull();
    });
});
