import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { CommentsPage as CommentsPageData, SocialComment } from './api';
import { CommentsPage } from './CommentsPage';
import { channelOf, commentsQuery, openTotal, parseAccount, parseNetwork, parseStatus, pendingAccounts, postExcerpt, privateDaysLeft, privateState, textProblem } from './logic';

/* «Comentarios» (0.53.0, modulos.md M11): la lógica de la pantalla y la lista con sus acciones. */

describe('la lógica de Comentarios', () => {
    it('lee los filtros de la dirección y arma la consulta sin los valores por defecto', () => {
        expect(parseStatus('done')).toBe('done');
        expect(parseStatus('raro')).toBe('open');
        expect(parseStatus(null)).toBe('open');
        expect(parseNetwork('instagram')).toBe('instagram');
        expect(parseNetwork('tiktok')).toBeNull();
        expect(parseAccount('cha_01JABCDEFGHJKMNPQRSTVWXYZ0')).toBe('cha_01JABCDEFGHJKMNPQRSTVWXYZ0');
        expect(parseAccount('cha_1; drop')).toBeNull();
        expect(commentsQuery({ status: 'open', network: null, account: null }, null)).toBe('');
        expect(commentsQuery({ status: 'hidden', network: 'facebook', account: 'cha_X' }, '1765.smc_Y')).toBe('status=hidden&network=facebook&account=cha_X&before=1765.smc_Y');
    });

    it('dice si todavía se puede escribir por privado y cuántos días quedan', () => {
        expect(privateState({ private: { at: 'x' }, can_private: false })).toBe('sent');
        expect(privateState({ private: null, can_private: true })).toBe('available');
        expect(privateState({ private: null, can_private: false })).toBe('expired');
        const now = new Date('2026-12-10T15:00:00Z');
        expect(privateDaysLeft('2026-12-10T14:00:00Z', 7, now)).toBe(7);
        expect(privateDaysLeft('2026-12-04T16:00:00Z', 7, now)).toBe(2);
        expect(privateDaysLeft('2026-12-01T00:00:00Z', 7, now)).toBe(0);
    });

    it('revisa el texto, cuenta los pendientes, recorta la publicación y elige el ícono', () => {
        expect(textProblem('   ', 10)).toBe('empty');
        expect(textProblem('a'.repeat(11), 10)).toBe('long');
        expect(textProblem(' hola ', 10)).toBeNull();
        expect(openTotal({ facebook: 3, instagram: 2 })).toBe(5);
        expect(openTotal({})).toBe(0);
        expect(postExcerpt('  Nuevo   color\nterracota ')).toBe('Nuevo color terracota');
        expect(postExcerpt('a'.repeat(100), 10)).toBe(`${'a'.repeat(9)}…`);
        expect(postExcerpt('   ')).toBeNull();
        expect(channelOf('facebook')).toBe('messenger');
        expect(channelOf('instagram')).toBe('instagram');
        expect(pendingAccounts([{ active: true, comments_since: null }, { active: true, comments_since: '2026-12-01' }, { active: false, comments_since: null, ai: false }])).toHaveLength(1);
    });
});

const workspace = {
    id: 'ws_1',
    name: 'Pinturas La 14',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'owner',
    abilities: ['useInbox', 'useAi', 'manageWorkspace'],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Camilo', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

function wrap(node: ReactNode, ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/comentarios']}>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const comment = (over: Partial<SocialComment> = {}): SocialComment => ({
    id: 'smc_1',
    network: 'facebook',
    account: { id: 'cha_1', name: 'Pinturas La 14' },
    author: 'Luisa Gómez',
    body: '¿Tienen el terracota en galón?',
    status: 'open',
    hidden: false,
    is_reply: false,
    commented_at: new Date(Date.now() - 3_600_000).toISOString(),
    post: { url: 'https://facebook.com/p/900', text: 'Nuevo color terracota', image: null },
    reply: null,
    private: null,
    can_private: true,
    ai: null,
    ...over,
});

const page = (rows: SocialComment[], accounts: CommentsPageData['meta']['accounts'] = [{ id: 'cha_1', name: 'Pinturas La 14', network: 'facebook', active: true, comments_since: '2026-12-01T00:00:00Z', ai: false }]): CommentsPageData => ({
    data: rows,
    meta: { next: null, status: 'open', open: { facebook: rows.length }, review: 0, accounts, private_days: 7 },
});

/** La IA de la cuenta apagada (0.65.0), para el panel de la derecha. */
const aiOff = {
    data: {
        network: 'facebook',
        settings: { enabled: false, public: 'off', private: 'off', private_scope: 'interest', private_intents: [], private_keywords: [], hide_spam: false, instructions: '' },
        ai_unavailable: null,
        stats: { days: 30, public: 0, private: 0, review: 0, team: 0, hidden: 0 },
        limits: { keywords: 10, keyword: 30, instructions: 500, per_hour: 60, reply_days: 7 },
        intents: ['price', 'buy', 'info', 'availability'],
    },
};

/** El hub de mentira: los comentarios y, para el panel de la derecha, las respuestas automáticas y la IA de la cuenta. */
function mockGet(data: CommentsPageData, replies: unknown = { data: { network: 'facebook', enabled: false, rules: [], last_error: null, stats: { days: 30, sent: 0, replied: 0 }, limits: {} } }) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/comment-replies') ? replies : path.includes('/comment-ai') ? aiOff : data));
}

describe('la pantalla de Comentarios', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('muestra el comentario con su publicación y contesta en público', async () => {
        const user = userEvent.setup();
        const get = mockGet(page([comment()]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: comment({ status: 'done', reply: { body: 'Sí', at: new Date().toISOString(), by: 'Camilo', by_ai: false, from_network: false } }) });
        render(wrap(<CommentsPage />));

        const card = await screen.findByTestId('comment-card');
        expect(within(card).getByText('Luisa Gómez')).toBeTruthy();
        expect(within(card).getByText('¿Tienen el terracota en galón?')).toBeTruthy();
        expect(within(card).getByText('Nuevo color terracota')).toBeTruthy();
        expect(within(card).getByRole('link', { name: 'Nuevo color terracota' }).getAttribute('href')).toBe('https://facebook.com/p/900');
        // Con la semana por delante no se repite el plazo en cada comentario (0.84.0).
        expect(within(card).queryByText(/mandarle un mensaje privado/)).toBeNull();
        expect(get.mock.calls.map((c) => c[0])).toContain('/api/w/ws_1/inbox/comments');

        await user.click(within(card).getByRole('button', { name: 'Responder' }));
        await user.type(within(card).getByLabelText('Respuesta en público'), 'Sí, lo tenemos en galón');
        const send = within(card).getAllByRole('button', { name: 'Responder' }).at(-1);
        if (!send) throw new Error('sin botón');
        await user.click(send);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/reply', { text: 'Sí, lo tenemos en galón' }));
    });

    it('escribe por privado y, ya enviado, enlaza al chat', async () => {
        const user = userEvent.setup();
        mockGet(page([comment(), comment({ id: 'smc_2', private: { at: new Date().toISOString(), keyword: 'PRECIO', by: null, conversation_id: 'cnv_9', by_ai: false }, can_private: false })]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: comment() });
        render(wrap(<CommentsPage />));

        const cards = await screen.findAllByTestId('comment-card');
        const second = cards[1];
        if (!second) throw new Error('sin segunda tarjeta');
        expect(within(second).getByText(/Mensaje privado automático por «PRECIO»/)).toBeTruthy();
        expect(within(second).getByRole('link', { name: 'Abrir el chat' }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_9');

        const first = cards[0];
        if (!first) throw new Error('sin tarjeta');
        await user.click(within(first).getByRole('button', { name: 'Por privado' }));
        expect(within(first).getByText(/Quedan 7 días para mandarle un mensaje privado\./)).toBeTruthy();
        await user.type(within(first).getByLabelText('Mensaje privado'), 'Hola Luisa');
        await user.click(within(first).getByRole('button', { name: 'Enviar por privado' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/private', { text: 'Hola Luisa' }));
    });

    it('dice que quedan pocos días para escribirle por privado y cuándo ya no se puede (0.84.0)', async () => {
        const ago = (days: number) => new Date(Date.now() - days * 86_400_000 + 3_600_000).toISOString();
        mockGet(page([comment({ commented_at: ago(6) }), comment({ id: 'smc_2', commented_at: ago(9), can_private: false }), comment({ id: 'smc_3', commented_at: ago(3) })]));
        render(wrap(<CommentsPage />));
        const [soon, late, calm] = await screen.findAllByTestId('comment-card');
        if (!soon || !late || !calm) throw new Error('faltan tarjetas');
        expect(within(soon).getByText('Quedan 2 días para mandarle un mensaje privado.')).toBeTruthy();
        expect(within(late).getByText('Ya no se puede mandar por privado: pasaron más de 7 días.')).toBeTruthy();
        expect(within(late).queryByRole('button', { name: 'Por privado' })).toBeNull();
        expect(within(calm).queryByText(/mensaje privado/)).toBeNull();
    });

    it('la cuenta de cada comentario y el filtro de cuentas salen solo si hacen falta (0.84.0)', async () => {
        const fb = { id: 'cha_1', name: 'Pinturas La 14', network: 'facebook' as const, active: true, comments_since: '2026-12-01T00:00:00Z', ai: false };
        mockGet(page([comment()], [fb]));
        render(wrap(<CommentsPage />));
        let card = await screen.findByTestId('comment-card');
        expect(within(card).queryByText(/en Pinturas La 14/)).toBeNull();
        expect(screen.queryByRole('combobox', { name: 'Cuenta' })).toBeNull();
        cleanup();

        mockGet(page([comment()], [fb, { ...fb, id: 'cha_2', name: 'Pinturas Sur' }]));
        render(wrap(<CommentsPage />));
        card = await screen.findByTestId('comment-card');
        expect(within(card).getByText(/en Pinturas La 14/)).toBeTruthy();
        expect(screen.getByRole('combobox', { name: 'Cuenta' })).toBeTruthy();
    });

    it('oculta, marca listo y avisa de las cuentas que faltan por activar', async () => {
        const user = userEvent.setup();
        mockGet(page([comment()], [{ id: 'cha_1', name: 'Pinturas La 14', network: 'facebook', active: true, comments_since: null, ai: false }]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: comment({ hidden: true }) });
        render(wrap(<CommentsPage />));

        expect(await screen.findByText('Falta activar los comentarios en algunas cuentas')).toBeTruthy();
        const card = await screen.findByTestId('comment-card');
        await user.click(within(card).getByRole('button', { name: 'Ocultar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/hide', { hidden: true }));
        await user.click(within(card).getByRole('button', { name: 'Listo' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/status', { status: 'done' }));
        await user.click(screen.getByRole('button', { name: 'Activar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/accounts/cha_1/subscribe', {}));
    });

    it('sin cuentas conectadas lleva a Conexiones; sin permiso de la bandeja no muestra nada', async () => {
        mockGet(page([], []));
        render(wrap(<CommentsPage />));
        expect((await screen.findByRole('link', { name: 'Ir a Conexiones' })).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=meta');
        cleanup();

        const get = vi.spyOn(api, 'get');
        get.mockClear();
        render(wrap(<CommentsPage />, { ...workspace, abilities: [] }));
        expect(screen.getByText('No tienes acceso a los comentarios')).toBeTruthy();
        expect(get).not.toHaveBeenCalled();
    });
    it('a la derecha, las respuestas automáticas de cada cuenta con sus palabras clave y lo que logran (0.61.0)', async () => {
        const get = mockGet(page([comment()]), {
            data: {
                network: 'facebook',
                enabled: true,
                rules: [
                    { keywords: ['precio', 'cuanto'], message: 'Hola, el galón cuesta $89.900.' },
                    { keywords: ['envio'], message: 'Enviamos a todo el país.' },
                    { keywords: ['color'], message: 'Tenemos 40 colores.' },
                    { keywords: ['tienda'], message: 'Estamos en el centro.' },
                ],
                last_error: null,
                stats: { days: 30, sent: 12, replied: 5 },
                limits: {},
            },
        });
        render(wrap(<CommentsPage />));
        const panel = await screen.findByTestId('auto-replies');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/comment-replies', expect.anything());
        expect(await within(panel).findByText('Encendidas')).toBeTruthy();
        expect(within(panel).getByText('precio')).toBeTruthy();
        expect(within(panel).getByText('Hola, el galón cuesta $89.900.')).toBeTruthy();
        expect(within(panel).getByText('y 1 regla más')).toBeTruthy();
        expect(within(panel).getByText('12 mensajes privados en 30 días · 5 respondieron')).toBeTruthy();
        expect(within(panel).getByRole('button', { name: 'Editar las respuestas de Pinturas La 14' })).toBeTruthy();
    });

    it('sin permiso para las conexiones no pide las reglas; sin cuentas muestra el ejemplo y no los filtros', async () => {
        const get = mockGet(page([comment()]));
        render(wrap(<CommentsPage />, { ...workspace, abilities: ['useInbox'] }));
        await screen.findByTestId('comment-card');
        expect(screen.getByText(/las configura el dueño o un administrador/)).toBeTruthy();
        expect(get.mock.calls.some((c) => c[0].includes('comment-replies'))).toBe(false);
        cleanup();

        mockGet(page([], []));
        render(wrap(<CommentsPage />));
        expect(await screen.findByRole('figure', { name: 'Así funciona' })).toBeTruthy();
        expect(screen.queryByRole('radiogroup', { name: 'Qué comentarios ver' })).toBeNull();
    });
});
