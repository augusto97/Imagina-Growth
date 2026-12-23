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
import { aiBadge, aiBodyFrom, aiFormFrom, aiFormProblems, aiHasWork, aiProposal, aiSummary, type CommentAiData, type CommentAiSettings, toggleIntent } from './ai';
import type { CommentsPage as CommentsPageData, SocialComment } from './api';
import CommentAiDialog from './CommentAiDialog';
import { CommentsPage } from './CommentsPage';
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
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const off: CommentAiSettings = { enabled: false, public: 'off', private: 'off', private_scope: 'interest', private_intents: [], private_keywords: [], hide_spam: false, instructions: '' };
const limits = { keywords: 10, keyword: 30, instructions: 500, per_hour: 60, reply_days: 7 };
const aiData = (settings: Partial<CommentAiSettings> = {}, over: Partial<CommentAiData> = {}): CommentAiData => ({
    network: 'facebook',
    settings: { ...off, ...settings },
    ai_unavailable: null,
    stats: { days: 30, public: 0, private: 0, review: 0, team: 0, hidden: 0 },
    limits,
    intents: ['price', 'buy', 'info', 'availability'],
    ...over,
});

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
    public_draft: '¡Hola Luisa! Te escribimos por privado con el precio.',
    private_draft: 'Hola Luisa, el galón terracota cuesta $89.900.',
    at: new Date().toISOString(),
    ...over,
});

const page = (rows: SocialComment[], reviewCount = 0, aiOn = true): CommentsPageData => ({
    data: rows,
    meta: { next: null, status: 'open', open: { facebook: rows.length }, review: reviewCount, accounts: [{ id: 'cha_1', name: 'Pinturas La 14', network: 'facebook', active: true, comments_since: '2026-12-01T00:00:00Z', ai: aiOn }], private_days: 7 },
});

function mockGet(data: CommentsPageData, ai: CommentAiData = aiData({ enabled: true, public: 'review', private: 'auto', hide_spam: true })) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.includes('/comment-replies')
                ? { data: { network: 'facebook', enabled: false, rules: [], last_error: null, stats: { days: 30, sent: 0, replied: 0 }, limits: {} } }
                : path.includes('/comment-ai')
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
        expect(aiProposal(comment({ ai: review() }))).toEqual({ status: 'review', reason: null, public: review()?.public_draft, private: review()?.private_draft });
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

    it('a la derecha, lo que hace la IA en cada cuenta y lo que hizo', async () => {
        const get = mockGet(page([comment()]), aiData({ enabled: true, public: 'auto', private: 'review', hide_spam: true }, { stats: { days: 30, public: 12, private: 4, review: 2, team: 1, hidden: 3 } }));
        render(wrap(<CommentsPage />));

        const card = await screen.findByTestId('ai-card');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/comment-ai', expect.anything());
        expect(await within(card).findByText('Encendida')).toBeTruthy();
        expect(within(card).getByText('Responde sola en público')).toBeTruthy();
        expect(within(card).getByText('Deja el mensaje privado para aprobar a quien pregunta')).toBeTruthy();
        expect(within(card).getByText('Oculta el spam y los insultos')).toBeTruthy();
        expect(within(card).getByText(/12 en público · 4 por privado · 3 ocultos/)).toBeTruthy();
        expect(within(card).getByText(/2 para revisar/)).toBeTruthy();
    });

    it('si la IA no está disponible lo dice una vez, aunque haya varias cuentas (0.84.0)', async () => {
        const base = page([comment()]);
        const [first] = base.meta.accounts;
        if (!first) throw new Error('sin cuenta');
        base.meta.accounts = [first, { ...first, id: 'cha_2', name: '@pinturas', network: 'instagram' }];
        mockGet(base, aiData({ enabled: true, public: 'auto' }, { ai_unavailable: 'budget' }));
        render(wrap(<CommentsPage />));
        expect(await screen.findAllByText('Ya se usó el cupo de IA del mes: los comentarios esperan al equipo hasta el próximo mes.')).toHaveLength(1);
        expect(screen.getAllByTestId('ai-card')).toHaveLength(2);
    });

    it('sin permiso para las conexiones no pide los ajustes de la IA', async () => {
        const get = mockGet(page([comment()]));
        render(wrap(<CommentsPage />, { ...workspace, abilities: ['useInbox'] }));
        await screen.findByTestId('comment-card');
        expect(screen.getByText('La IA en los comentarios la configura el dueño o un administrador.')).toBeTruthy();
        expect(get.mock.calls.some((c) => c[0].includes('comment-ai'))).toBe(false);
    });
});

describe('la IA en los comentarios: ajustes', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('enciende, elige los casos por privado y guarda', async () => {
        const user = userEvent.setup();
        mockGet(page([]), aiData());
        const put = vi.spyOn(api, 'put').mockImplementation((_path: string, body: unknown) => Promise.resolve({ data: aiData(body as CommentAiSettings) }));
        const onClose = vi.fn();
        render(wrap(<CommentAiDialog account={{ id: 'cha_1', name: 'Pinturas La 14', network: 'facebook' }} onClose={onClose} />));

        await screen.findByText('Que la IA atienda los comentarios nuevos');
        await user.click(screen.getByRole('switch', { name: /Que la IA atienda los comentarios nuevos/ }));
        // Sin nada que hacer no guarda.
        await user.click(screen.getByRole('button', { name: 'Guardar' }));
        expect(await screen.findByText('Elige qué hace la IA: responder en público, escribir por privado u ocultar el spam.')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();

        const privateGroup = screen.getByRole('radiogroup', { name: 'Escribir por privado' });
        await user.click(within(privateGroup).getByRole('radio', { name: 'Sola' }));
        await user.click(screen.getByRole('radio', { name: /Solo en los casos que elijas/ }));
        await user.click(screen.getByRole('checkbox', { name: 'Pregunta el precio' }));
        await user.type(screen.getByLabelText('O si escribe alguna de estas palabras'), 'catálogo, info');
        await user.click(screen.getByRole('button', { name: 'Guardar' }));

        await waitFor(() =>
            expect(put).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/comment-ai', {
                enabled: true,
                public: 'off',
                private: 'auto',
                private_scope: 'some',
                private_intents: ['price'],
                private_keywords: ['catálogo', 'info'],
                hide_spam: false,
                instructions: '',
            }),
        );
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });

    it('avisa cuando la IA de la plataforma no está disponible', async () => {
        mockGet(page([]), aiData({}, { ai_unavailable: 'budget' }));
        render(wrap(<CommentAiDialog account={{ id: 'cha_1', name: 'Pinturas La 14', network: 'instagram' }} onClose={() => undefined} />));
        expect(await screen.findByText('Ya se usó el cupo de IA del mes: los comentarios esperan al equipo hasta el próximo mes.')).toBeTruthy();
        expect(screen.getByText('Para los comentarios nuevos en las publicaciones de esta página de Facebook.')).toBeTruthy();
    });
});
