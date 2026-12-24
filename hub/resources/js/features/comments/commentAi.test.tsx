import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { aiBadge, aiBodyFrom, aiFormFrom, aiFormProblems, aiHasWork, aiProposal, aiSummary, type CommentAiSettings, toggleIntent } from './ai';
import type { CommentAiPageData } from './aiPage';
import type { CommentsPage as CommentsPageData, SocialComment } from './api';
import { CommentsPage } from './CommentsPage';
import { aiPageData, pageAccount } from './fixtures';
import { statusFilters } from './logic';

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
                <At />
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** En qué dirección quedó la pantalla. */
function At() {
    const { pathname, hash } = useLocation();
    return <span data-testid="at">{`${pathname}${hash}`}</span>;
}

const off: CommentAiSettings = { enabled: false, public: 'off', private: 'off', private_scope: 'interest', private_intents: [], private_keywords: [], hide_spam: false, instructions: '' };
const limits = { keywords: 10, keyword: 30, instructions: 500, per_hour: 60, reply_days: 7 };

const comment = (over: Partial<SocialComment> = {}): SocialComment => ({
    id: 'smc_1',
    network: 'facebook',
    account: { id: 'cha_1', name: 'Pinturas La 14' },
    author: 'Luisa Gómez',
    body: '¿Cuánto vale el galón terracota?',
    status: 'open',
    hidden: false,
    is_reply: false,
    commented_at: new Date(Date.now() - 3_600_000).toISOString(),
    post: null,
    reply: null,
    private: null,
    can_private: true,
    ai: null,
    ...over,
});

const review = (over: Partial<NonNullable<SocialComment['ai']>> = {}): SocialComment['ai'] => ({
    status: 'review',
    reason: null,
    intent: 'price',
    topic: null,
    public_draft: '¡Hola Luisa! Te escribimos por privado con el precio.',
    private_draft: 'Hola Luisa, el galón terracota cuesta $89.900.',
    at: new Date().toISOString(),
    ...over,
});

const page = (rows: SocialComment[], reviewCount = 0, aiOn = true): CommentsPageData => ({
    data: rows,
    meta: { next: null, status: 'open', open: { facebook: rows.length }, review: reviewCount, accounts: [{ id: 'cha_1', name: 'Pinturas La 14', network: 'facebook', active: true, comments_since: '2026-12-01T00:00:00Z', ai: aiOn }], private_days: 7 },
});

function mockGet(data: CommentsPageData, ai: CommentAiPageData = aiPageData({ accounts: [pageAccount({ settings: { enabled: true, public: 'review', private: 'auto', hide_spam: true } })] })) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.includes('/comment-replies')
                ? { data: { network: 'facebook', enabled: false, rules: [], last_error: null, stats: { days: 30, sent: 0, replied: 0 }, limits: {} } }
                : path.endsWith('/inbox/comments/ai')
                  ? { data: ai }
                  : data,
        ),
    );
}

describe('la IA en los comentarios: lógica', () => {
    it('el formulario va y vuelve sin perder nada y limpia las palabras', () => {
        const form = aiFormFrom({ ...off, enabled: true, private: 'review', private_scope: 'some', private_intents: ['info', 'price'], private_keywords: ['precio', 'info'] });
        expect(form.keywords).toBe('precio, info');
        const body = aiBodyFrom({ ...form, keywords: ' Precio, catálogo,, precio ', instructions: '  Tutea.  ' });
        expect(body.private_intents).toEqual(['price', 'info']);
        expect(body.private_keywords).toEqual(['Precio', 'catálogo']);
        expect(body.instructions).toBe('Tutea.');
        expect(toggleIntent(['price'], 'price')).toEqual([]);
        expect(toggleIntent(['price'], 'buy')).toEqual(['price', 'buy']);
    });

    it('pide algo que hacer, un caso o una palabra y respeta los topes', () => {
        const base = aiFormFrom({ ...off, enabled: true });
        expect(aiHasWork(base)).toBe(false);
        expect(aiFormProblems(base, limits)).toContain('nothing');
        expect(aiFormProblems({ ...base, enabled: false }, limits)).toEqual([]);
        expect(aiFormProblems({ ...base, hide_spam: true }, limits)).toEqual([]);
        const some = { ...base, private: 'auto' as const, private_scope: 'some' as const };
        expect(aiFormProblems(some, limits)).toContain('noCases');
        expect(aiFormProblems({ ...some, keywords: 'precio' }, limits)).toEqual([]);
        expect(aiFormProblems({ ...some, keywords: Array.from({ length: 11 }, (_, i) => `p${i}`).join(',') }, limits)).toContain('tooManyKeywords');
        expect(aiFormProblems({ ...some, keywords: 'x'.repeat(31) }, limits)).toContain('keywordTooLong');
        expect(aiFormProblems({ ...base, public: 'auto', instructions: 'x'.repeat(501) }, limits)).toContain('instructionsTooLong');
    });

    it('resume lo que hace en público, por privado y con el spam', () => {
        expect(aiSummary(off)).toEqual([]);
        expect(aiSummary({ ...off, enabled: true, public: 'auto', private: 'review', private_scope: 'some', hide_spam: true })).toEqual(['public.auto', 'private.review.some', 'spam']);
    });

    it('propone solo lo que falta por enviar y dice cuándo lo hizo la IA', () => {
        expect(aiProposal(comment())).toBeNull();
        expect(aiProposal(comment({ ai: review() }))).toEqual({ status: 'review', reason: null, topic: null, public: review()?.public_draft, private: review()?.private_draft });
        // Ya alguien escribió por privado: solo queda la respuesta pública.
        const sentPrivate = comment({ ai: review(), private: { at: new Date().toISOString(), keyword: null, by: 'Camilo', conversation_id: null, by_ai: false } });
        expect(aiProposal(sentPrivate)?.private).toBeNull();
        expect(aiProposal(comment({ ai: review(), status: 'removed' }))).toBeNull();
        // Lo que le pasó al equipo sin borradores se muestra con su motivo mientras siga por atender.
        expect(aiProposal(comment({ ai: review({ status: 'team', reason: 'numbers', public_draft: null, private_draft: null }) }))?.reason).toBe('numbers');
        expect(aiProposal(comment({ status: 'done', ai: review({ status: 'team', reason: 'numbers', public_draft: null, private_draft: null }) }))).toBeNull();

        expect(aiBadge(comment({ reply: { body: 'Hola', at: new Date().toISOString(), by: null, by_ai: true, from_network: false } }))).toBe('answered');
        expect(aiBadge(comment({ ai: review({ status: 'hidden', reason: 'spam' }) }))).toBe('hidden');
        expect(aiBadge(comment({ ai: review({ status: 'team', reason: 'complaint' }) }))).toBe('team');
        expect(aiBadge(comment({ ai: review() }))).toBeNull();
    });

    it('«Para revisar» aparece con la IA encendida, con algo por revisar o si ya está elegido', () => {
        expect(statusFilters(0, false, 'open')).toEqual(['open', 'done', 'hidden', 'all']);
        expect(statusFilters(2, false, 'open')).toContain('review');
        expect(statusFilters(0, true, 'open')).toContain('review');
        expect(statusFilters(0, false, 'review')).toContain('review');
    });
});

describe('la IA en los comentarios: pantalla', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('muestra la propuesta, manda primero el privado y descarta', async () => {
        const user = userEvent.setup();
        mockGet(page([comment({ ai: review() })], 1));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: comment() });
        render(wrap(<CommentsPage />));

        const box = await screen.findByTestId('ai-proposal');
        expect(within(box).getByText('La IA propone')).toBeTruthy();
        expect(within(box).getByText('Hola Luisa, el galón terracota cuesta $89.900.')).toBeTruthy();
        expect(within(box).getByText('Primero el mensaje privado: la respuesta pública dice que le escribiste.')).toBeTruthy();
        expect(screen.getByRole('radio', { name: 'Para revisar (1)' })).toBeTruthy();

        const sends = within(box).getAllByRole('button', { name: 'Enviar' });
        // El público espera al privado: todavía no se puede enviar, pero sí cambiar.
        expect(sends).toHaveLength(1);
        expect(within(box).getAllByRole('button', { name: 'Editar' })).toHaveLength(2);
        // Lo que la IA ya dejó escrito no se ofrece otra vez abajo (0.84.0).
        expect(screen.queryByRole('button', { name: 'Responder' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Por privado' })).toBeNull();
        await user.click(sends[0] as HTMLButtonElement);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/private', { text: 'Hola Luisa, el galón terracota cuesta $89.900.' }));

        await user.click(within(box).getByRole('button', { name: 'Descartar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/ai/dismiss', { which: 'all' }));
    });

    it('«Editar» abre la respuesta con el texto de la IA para cambiarlo', async () => {
        const user = userEvent.setup();
        mockGet(page([comment({ ai: review({ private_draft: null }) })], 1));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: comment() });
        render(wrap(<CommentsPage />));

        const box = await screen.findByTestId('ai-proposal');
        await user.click(within(box).getByRole('button', { name: 'Editar' }));
        const area = screen.getByLabelText<HTMLTextAreaElement>('Respuesta en público');
        expect(area.value).toBe('¡Hola Luisa! Te escribimos por privado con el precio.');
        expect(screen.queryByTestId('ai-proposal')).toBeNull();
        await user.clear(area);
        await user.type(area, 'Hola Luisa, ya te escribimos');
        const send = screen.getAllByRole('button', { name: 'Responder' }).at(-1);
        if (!send) throw new Error('sin botón');
        await user.click(send);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/reply', { text: 'Hola Luisa, ya te escribimos' }));
    });

    it('dice cuando respondió la IA y lo que le pasó al equipo', async () => {
        mockGet(
            page([
                comment({
                    reply: { body: '¡Gracias! Te escribimos por privado.', at: new Date().toISOString(), by: null, by_ai: true, from_network: false },
                    private: { at: new Date().toISOString(), keyword: null, by: null, conversation_id: 'cnv_3', by_ai: true },
                    can_private: false,
                    ai: review({ status: 'answered', public_draft: null, private_draft: null }),
                }),
                comment({ id: 'smc_2', body: 'Pésimo servicio', ai: review({ status: 'team', reason: 'complaint', private_draft: null, public_draft: 'Lamentamos lo ocurrido, ¿nos escribes por privado?' }) }),
            ]),
        );
        render(wrap(<CommentsPage />));

        const cards = await screen.findAllByTestId('comment-card');
        const [answered, team] = cards;
        if (!answered || !team) throw new Error('faltan tarjetas');
        expect(within(answered).getByText('Respondió la IA')).toBeTruthy();
        expect(within(answered).getByText(/^La IA respondió/)).toBeTruthy();
        expect(within(answered).getByText(/La IA le escribió por privado/)).toBeTruthy();
        expect(within(answered).queryByTestId('ai-proposal')).toBeNull();

        expect(within(team).getByText('Para el equipo')).toBeTruthy();
        const box = within(team).getByTestId('ai-proposal');
        expect(within(box).getByText('La IA te lo pasó')).toBeTruthy();
        expect(within(box).getByText('Es una queja: revisa la respuesta antes de enviarla.')).toBeTruthy();
        expect(within(box).getByRole<HTMLButtonElement>('button', { name: 'Enviar' }).disabled).toBe(false);
    });

    it('dice qué tema evitó y qué le dejó el negocio a su equipo (0.86.0)', async () => {
        const team = (id: string, reason: string, topic: string | null) => comment({ id, ai: review({ status: 'team', reason, topic, private_draft: null, public_draft: null }) });
        mockGet(page([team('smc_1', 'topic', 'Política o religión'), team('smc_2', 'chosen', null), team('smc_3', 'words', null), team('smc_4', 'long', null)]));
        render(wrap(<CommentsPage />));
        expect(await screen.findByText('Toca un tema que prefieres no tratar en público: Política o religión.')).toBeTruthy();
        expect(screen.getByText('Elegiste que este tipo de comentario lo responda tu equipo.')).toBeTruthy();
        expect(screen.getByText('No encontró cómo decirlo sin una palabra que evitas. Respóndelo tú.')).toBeTruthy();
        expect(screen.getByText('La respuesta le quedó muy larga. Respóndelo tú.')).toBeTruthy();
    });

    describe('«Usar como ejemplo para la IA» (0.86.0)', () => {
        const replied = (over: Partial<NonNullable<SocialComment['reply']>> = {}, more: Partial<SocialComment> = {}) =>
            comment({ status: 'done', reply: { body: '¡Hola, Luisa! Claro, los sábados hasta las 2.', at: new Date().toISOString(), by: 'Camilo', by_ai: false, from_network: false, ...over }, ...more });
        const link = () => screen.queryByRole('button', { name: 'Usar como ejemplo para la IA' });

        beforeEach(() => useToasts.setState({ toasts: [] }));

        it('lo que respondió una persona en público le enseña cómo responder, y el aviso lleva a los ejemplos', async () => {
            const user = userEvent.setup();
            mockGet(page([replied()]));
            const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { added: true, total: 1 } });
            render(wrap(<CommentsPage />));
            await user.click(await screen.findByRole('button', { name: 'Usar como ejemplo para la IA' }));
            await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/comments/smc_1/example', {}));
            const [notice] = useToasts.getState().toasts;
            expect(notice).toMatchObject({ title: 'Listo: la IA aprende de esta respuesta.', tone: 'success' });
            expect(notice?.action?.label).toBe('Ver ejemplos');
            act(() => notice?.action?.onClick());
            expect(screen.getByTestId('at')).toHaveTextContent('/w/ws_1/comentarios/ia#ejemplos');
        });

        it('si ya la tenía o ya no caben más, lo dice', async () => {
            const user = userEvent.setup();
            mockGet(page([replied()]));
            const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { added: false, total: 3 } });
            render(wrap(<CommentsPage />));
            await user.click(await screen.findByRole('button', { name: 'Usar como ejemplo para la IA' }));
            await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('La IA ya tenía ese ejemplo.'));
            post.mockRejectedValue(new ApiError(422, 'validation_failed', 'Ya tienes 12 ejemplos, que son los que caben.', {}, {}));
            await user.click(screen.getByRole('button', { name: 'Usar como ejemplo para la IA' }));
            await waitFor(() => expect(useToasts.getState().toasts.at(-1)).toMatchObject({ tone: 'error', title: 'Ya tienes 12 ejemplos, que son los que caben.' }));
        });

        it.each([
            ['la respondió la IA', replied({ by: null, by_ai: true }), workspace.abilities],
            ['nadie la ha respondido en público', comment(), workspace.abilities],
            ['el comentario era solo una foto', replied({}, { body: null }), workspace.abilities],
            ['no administra el negocio', replied(), ['useInbox', 'useAi']],
        ])('no se ofrece si %s', async (_why, row, abilities) => {
            mockGet(page([row]));
            render(wrap(<CommentsPage />, { ...workspace, abilities } as Workspace));
            await screen.findByTestId('comment-card');
            expect(link()).toBeNull();
        });
    });

    it('a la derecha, lo que hace la IA en cada cuenta, lo que hizo y cómo habla', async () => {
        const get = mockGet(
            page([comment()]),
            aiPageData({
                accounts: [
                    pageAccount({ settings: { enabled: true, public: 'auto', private: 'review', hide_spam: true }, stats: { days: 30, public: 12, private: 4, review: 2, team: 1, hidden: 3 } }),
                    pageAccount({ id: 'cha_2', name: '@pinturas', network: 'instagram', settings: { enabled: false } }),
                ],
            }),
        );
        render(wrap(<CommentsPage />));

        const [card, other] = await screen.findAllByTestId('ai-card');
        if (!card || !other) throw new Error('faltan cuentas');
        // Una sola petición trae todas las cuentas (0.86.0).
        expect(get.mock.calls.filter(([url]) => url === '/api/w/ws_1/inbox/comments/ai')).toHaveLength(1);
        expect(within(card).getByText('Encendida')).toBeTruthy();
        expect(within(card).getByText('Responde sola en público')).toBeTruthy();
        expect(within(card).getByText('Deja el mensaje privado para aprobar a quien pregunta')).toBeTruthy();
        expect(within(card).getByText('Oculta el spam y los insultos')).toBeTruthy();
        expect(within(card).getByText(/12 en público · 4 por privado · 3 ocultos/)).toBeTruthy();
        expect(within(card).getByRole('link', { name: '2 para revisar' })).toHaveAttribute('href', '/w/ws_1/comentarios?estado=review&cuenta=cha_1');
        expect(within(card).getByRole('link', { name: 'Configurar la IA de Pinturas La 14' })).toHaveAttribute('href', '/w/ws_1/comentarios/ia?cuenta=cha_1');
        expect(within(other).getByText('Apagada')).toBeTruthy();
        const how = screen.getByRole('link', { name: /^Cómo responde/ });
        expect(how).toHaveAttribute('href', '/w/ws_1/comentarios/ia');
        expect(how).toHaveTextContent('Cercano, una o dos frases, un emoji como mucho');
    });

    it('si la IA no está disponible lo dice una vez, aunque haya varias cuentas (0.84.0)', async () => {
        const accounts = [pageAccount(), pageAccount({ id: 'cha_2', name: '@pinturas', network: 'instagram' })];
        mockGet(page([comment()]), aiPageData({ accounts, ai_unavailable: 'budget' }));
        render(wrap(<CommentsPage />));
        expect(await screen.findAllByText('Ya se usó el cupo de IA del mes: los comentarios esperan al equipo hasta el próximo mes.')).toHaveLength(1);
        expect(screen.getAllByTestId('ai-card')).toHaveLength(2);
    });

    it('con la IA apagada en todas las cuentas no avisa que falta: nadie la está esperando', async () => {
        mockGet(page([comment()]), aiPageData({ accounts: [pageAccount({ settings: { enabled: false } })], ai_unavailable: 'budget' }));
        render(wrap(<CommentsPage />));
        await screen.findByTestId('ai-card');
        expect(screen.queryByText(/Ya se usó el cupo/)).toBeNull();
    });

    it('quien no administra también ve qué hace la IA, y a dónde ir a verla (0.86.0)', async () => {
        mockGet(page([comment()]), aiPageData({ can_edit: false }));
        render(wrap(<CommentsPage />, { ...workspace, abilities: ['useInbox'] }));
        const card = await screen.findByTestId('ai-card');
        expect(within(card).getByText('Responde sola en público')).toBeTruthy();
        expect(within(card).getByRole('link', { name: 'Ver qué hace la IA en Pinturas La 14' })).toHaveAttribute('href', '/w/ws_1/comentarios/ia?cuenta=cha_1');
        expect(within(card).queryByRole('link', { name: /Configurar/ })).toBeNull();
    });
});
