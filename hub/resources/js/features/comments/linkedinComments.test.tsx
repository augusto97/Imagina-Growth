import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { CommentAccount, CommentsPage as CommentsPageData, SocialComment } from './api';
import { CommentsPage } from './CommentsPage';
import { aiPageData, pageAccount } from './fixtures';
import { canMessagePrivately, COMMENT_NETWORKS, failingAccounts, parseNetwork, privateState, visibleNetworks } from './logic';

/*
 * Los comentarios de la página de LinkedIn (0.66.0): la red en el filtro solo si está conectada, sin mensaje privado ni
 * ocultar (LinkedIn no deja). Que la IA solo responde en público se prueba en `commentAiPage.test.tsx` (0.86.0).
 */

const workspace = {
    id: 'ws_1',
    name: 'Consultores Andinos',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'owner',
    abilities: ['useInbox', 'useAi', 'manageWorkspace'],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Camilo', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

function wrap(node: ReactNode, path = '/w/ws_1/comentarios') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const linkedinAccount: CommentAccount = { id: 'cha_9', name: 'Consultores Andinos', network: 'linkedin', active: true, comments_since: '2026-12-01T00:00:00Z', ai: false };
const facebookAccount: CommentAccount = { id: 'cha_1', name: 'Consultores Andinos FB', network: 'facebook', active: true, comments_since: '2026-12-01T00:00:00Z', ai: false };

const comment = (over: Partial<SocialComment> = {}): SocialComment => ({
    id: 'smc_9',
    network: 'linkedin',
    account: { id: 'cha_9', name: 'Consultores Andinos' },
    author: null,
    body: '¿Tienen cupos para la asesoría de enero?',
    status: 'open',
    hidden: false,
    is_reply: false,
    commented_at: new Date(Date.now() - 3_600_000).toISOString(),
    post: { url: 'https://www.linkedin.com/feed/update/urn:li:share:7/', text: 'Abrimos la agenda de enero', image: null },
    reply: null,
    private: null,
    can_private: false,
    can_hide: false,
    ai: null,
    ...over,
});

const page = (rows: SocialComment[], accounts: CommentAccount[]): CommentsPageData => ({
    data: rows,
    meta: { next: null, status: 'open', open: { linkedin: rows.length }, review: 0, accounts, private_days: 7 },
});

function mockGet(data: CommentsPageData) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path.includes('/comment-replies')
                ? { data: { network: 'facebook', enabled: false, rules: [], last_error: null, stats: { days: 30, sent: 0, replied: 0 }, limits: {} } }
                : path.endsWith('/inbox/comments/ai')
                  ? { data: aiPageData({ accounts: [pageAccount({ id: 'cha_9', name: 'Consultores Andinos', network: 'linkedin', settings: { public: 'review' } })] }) }
                  : data,
        ),
    );
}

describe('comentarios de LinkedIn: lógica', () => {
    it('LinkedIn es una red de comentarios, sin mensaje privado', () => {
        expect(COMMENT_NETWORKS).toContain('linkedin');
        expect(parseNetwork('linkedin')).toBe('linkedin');
        expect(canMessagePrivately('linkedin')).toBe(false);
        expect(canMessagePrivately('instagram')).toBe(true);
        expect(privateState({ network: 'linkedin', private: null, can_private: false })).toBe('none');
        expect(privateState({ network: 'facebook', private: null, can_private: false })).toBe('expired');
        expect(privateState({ private: null, can_private: true })).toBe('available');
    });

    it('solo avisa de las cuentas activas cuya última consulta falló', () => {
        const failing = { ...linkedinAccount, error: 'LinkedIn no dio permiso para esto.' };
        expect(failingAccounts([linkedinAccount, facebookAccount])).toEqual([]);
        expect(failingAccounts([failing, facebookAccount])).toEqual([failing]);
        expect(failingAccounts([{ ...failing, active: false }])).toEqual([]);
        expect(failingAccounts([{ ...failing, error: '' }])).toEqual([]);
    });

    it('el filtro muestra solo las redes conectadas y la que ya se eligió', () => {
        expect(visibleNetworks([linkedinAccount], null)).toEqual(['linkedin']);
        expect(visibleNetworks([facebookAccount, linkedinAccount], null)).toEqual(['facebook', 'linkedin']);
        expect(visibleNetworks([linkedinAccount], 'instagram')).toEqual(['instagram', 'linkedin']);
    });
});

describe('comentarios de LinkedIn: pantalla', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('la tarjeta solo ofrece responder en público y marcar listo, con un nombre por defecto', async () => {
        mockGet(page([comment()], [linkedinAccount]));
        render(wrap(<CommentsPage />));
        const card = await screen.findByTestId('comment-card');
        expect(within(card).getByText('Miembro de LinkedIn')).toBeInTheDocument();
        expect(within(card).getByRole('img', { name: 'LinkedIn', hidden: true })).toBeInTheDocument();
        expect(within(card).getByRole('button', { name: /Responder/ })).toBeInTheDocument();
        expect(within(card).getByRole('button', { name: /Marcar listo|Listo/ })).toBeInTheDocument();
        expect(within(card).queryByRole('button', { name: /privado/i })).not.toBeInTheDocument();
        expect(within(card).queryByRole('button', { name: /Ocultar/ })).not.toBeInTheDocument();
        // Sin «Quedan N días para mandarle un mensaje privado» ni «Ya no se puede»: LinkedIn no tiene privado.
        expect(within(card).queryByText(/mensaje privado|por privado/)).not.toBeInTheDocument();
    });

    it('con una sola red no muestra el filtro de redes ni las respuestas automáticas de Meta', async () => {
        mockGet(page([comment()], [linkedinAccount]));
        render(wrap(<CommentsPage />));
        await screen.findByTestId('comment-card');
        expect(screen.queryByRole('group', { name: 'Red' })).not.toBeInTheDocument();
        expect(screen.queryByTestId('auto-replies')).not.toBeInTheDocument();
        expect(screen.queryByText(i18n.t('comments.auto.title'))).not.toBeInTheDocument();
    });

    it('con Facebook y LinkedIn el filtro tiene las dos y nada de Instagram', async () => {
        mockGet(page([comment()], [facebookAccount, linkedinAccount]));
        render(wrap(<CommentsPage />));
        await screen.findByTestId('comment-card');
        const chips = screen.getByRole('group', { name: i18n.t('comments.networkLabel') });
        expect(within(chips).getByRole('button', { name: /LinkedIn/ })).toBeInTheDocument();
        expect(within(chips).getByRole('button', { name: /Facebook/ })).toBeInTheDocument();
        expect(within(chips).queryByRole('button', { name: /Instagram/ })).not.toBeInTheDocument();
    });

    it('si LinkedIn falló, dice por qué y lleva a revisar la conexión', async () => {
        mockGet(page([comment()], [{ ...linkedinAccount, error: 'LinkedIn no dio permiso para esto.' }]));
        render(wrap(<CommentsPage />));
        expect(await screen.findByText(i18n.t('comments.syncError.title'))).toBeInTheDocument();
        expect(screen.getByText('LinkedIn no dio permiso para esto.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: i18n.t('comments.syncError.go') })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=linkedin');
    });

    it('sin falla no hay aviso', async () => {
        mockGet(page([comment()], [linkedinAccount]));
        render(wrap(<CommentsPage />));
        await screen.findByTestId('comment-card');
        expect(screen.queryByText(i18n.t('comments.syncError.title'))).not.toBeInTheDocument();
    });

    it('sin cuentas ofrece conectar Meta o LinkedIn', async () => {
        mockGet(page([], []));
        render(wrap(<CommentsPage />));
        const link = await screen.findByRole('link', { name: /Conectar LinkedIn/ });
        expect(link).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=linkedin');
    });
});
