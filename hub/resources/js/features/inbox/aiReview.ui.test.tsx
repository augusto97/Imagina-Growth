import { QueryClient, QueryClientProvider, type UseQueryResult } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { ListFilters } from './api';
import { AiReviewCard } from './AiReview';
import { focusReview } from './aiReview';
import { Composer } from './Composer';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import type { AiReview, ConversationDetail, ConversationList, ConversationSummary } from './types';

/* Aprobar las respuestas en temas delicados (0.22.0, docs/diseno/acciones-revisor.md §2): la tarjeta, editar, la lista. */

const workspace = {
    id: 'ws_1',
    name: 'Imagina La Web',
    slug: 'imagina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: false, services: true },
    business_type: 'services',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function summary(patch: Partial<ConversationSummary> = {}): ConversationSummary {
    return {
        id: 'cnv_1',
        contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'auto',
        ai_hold: 'review',
        handoff_reason: null,
        unread_count: 1,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: { direction: 'in', text: 'Quiero que me devuelvan el dinero', at: new Date().toISOString() },
        ...patch,
    };
}

function review(patch: Partial<AiReview> = {}): AiReview {
    return {
        turn: 'atn_1',
        topic: 'refund',
        due_at: new Date(Date.now() + 11.5 * 60_000).toISOString(),
        stale: false,
        text: 'Lamento lo que pasó. Ya revisamos tu pedido y te devolvemos el dinero en 3 días.',
        ...patch,
    };
}

function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    return { ...summary({ ai_review: review() }), messages: [], has_more: false, notes: [], ...patch };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** Lo que pide el editor al montarse (quién soy y las respuestas rápidas). */
function answerGets() {
    return vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me' ? me : path.endsWith('/contacts/relationship-types') ? { data: [] } : path.endsWith('/inbox/quick-replies') ? { data: [] } : {},
        ),
    );
}

function toastTitles() {
    return useToasts.getState().toasts.map((t) => t.title);
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la tarjeta de la respuesta que espera aprobación', () => {
    it('el aviso «Revisar» del celular la trae a la vista y le da el foco', async () => {
        answerGets();
        const scroll = vi.fn();
        Element.prototype.scrollIntoView = scroll;
        render(wrap(<AiReviewCard c={detail()} />));
        const card = screen.getByRole('region', { name: 'Respuesta de la IA que espera tu aprobación' });
        focusReview();
        await waitFor(() => expect(document.activeElement).toBe(card));
        expect(scroll).toHaveBeenCalledWith({ block: 'nearest' });
    });

    it('muestra el tema, cuándo vence y el texto, y aprobar la envía', async () => {
        answerGets();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        render(wrap(<AiReviewCard c={detail()} />));

        const card = screen.getByRole('region', { name: 'Respuesta de la IA que espera tu aprobación' });
        expect(within(card).getByText('La IA preparó esta respuesta')).toBeTruthy();
        expect(within(card).getByText('Reembolso')).toBeTruthy();
        expect(within(card).getByText('vence en 12 min')).toBeTruthy();
        expect(within(card).getByText(/te devolvemos el dinero en 3 días/)).toBeTruthy();
        expect(within(card).queryByRole('button', { name: 'Preparar otra respuesta' })).toBeNull();

        await user.click(within(card).getByRole('button', { name: 'Aprobar y enviar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-review/approve', undefined));
        await waitFor(() => expect(toastTitles()).toContain('Aprobaste la respuesta y salió al cliente'));
    });

    it('descartar deja el chat con el equipo', async () => {
        answerGets();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        render(wrap(<AiReviewCard c={detail()} />));

        await user.click(screen.getByRole('button', { name: 'Descartar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-review/discard'));
        await waitFor(() => expect(toastTitles()).toContain('Descartaste la respuesta: el chat queda con tu equipo'));
    });

    it('si el cliente escribió después, lo dice y ofrece preparar otra', async () => {
        answerGets();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        render(wrap(<AiReviewCard c={detail({ ai_review: review({ stale: true, topic: 'garantias', topic_title: 'Garantías' }) })} />));

        expect(screen.getByText('Garantías')).toBeTruthy();
        expect(screen.getByRole('status').textContent).toContain('El cliente escribió después.');
        await user.click(screen.getByRole('button', { name: 'Preparar otra respuesta' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-review/regenerate'));
    });

    it('aprobar una que quedó vieja avisa que no salió', async () => {
        answerGets();
        vi.spyOn(api, 'post').mockResolvedValue({ stale: true });
        const user = userEvent.setup();
        render(wrap(<AiReviewCard c={detail()} />));

        await user.click(screen.getByRole('button', { name: 'Aprobar y enviar' }));
        await waitFor(() => expect(toastTitles()).toContain('No se envió porque el cliente escribió después. Prepara otra respuesta.'));
    });

    it('sin revisión no se ve nada', () => {
        answerGets();
        render(wrap(<AiReviewCard c={detail({ ai_review: null })} />));
        expect(screen.queryByRole('region', { name: 'Respuesta de la IA que espera tu aprobación' })).toBeNull();
    });
});

describe('editar la respuesta en el editor', () => {
    it('«Editar» la pasa al editor y enviar la aprueba con el texto cambiado', async () => {
        answerGets();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        const c = detail({ ai_suggestion: { id: 'atn_1', text: 'Lamento lo que pasó.', flagged: false } });
        render(
            wrap(
                <>
                    <AiReviewCard c={c} />
                    <Composer c={c} agentOn />
                </>,
            ),
        );

        // La sugerencia del mismo turno no se repite debajo de la tarjeta.
        expect(screen.queryByText('Sugerencia de la IA')).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Editar' }));
        const box = screen.getByRole<HTMLTextAreaElement>('textbox');
        await waitFor(() => expect(box.value).toContain('te devolvemos el dinero en 3 días'));
        expect(screen.getByText('Estás editando la respuesta de la IA.')).toBeTruthy();

        await user.clear(box);
        await user.type(box, 'Te devolvemos el dinero mañana.');
        await user.keyboard('{Enter}');
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/ai-review/approve', { text: 'Te devolvemos el dinero mañana.' }),
        );
        // No salió como un mensaje aparte.
        expect(post).not.toHaveBeenCalledWith(expect.stringContaining('/messages'), expect.anything());
        await waitFor(() => expect(toastTitles()).toContain('Enviaste la respuesta con tus cambios'));
        await waitFor(() => expect(box.value).toBe(''));
    });

    it('«Es otro mensaje» vuelve al editor de siempre', async () => {
        answerGets();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        const c = detail();
        render(
            wrap(
                <>
                    <AiReviewCard c={c} />
                    <Composer c={c} agentOn />
                </>,
            ),
        );

        await user.click(screen.getByRole('button', { name: 'Editar' }));
        await user.click(await screen.findByRole('button', { name: 'Es otro mensaje' }));
        expect(screen.queryByText('Estás editando la respuesta de la IA.')).toBeNull();
        await user.click(screen.getByRole('textbox'));
        await user.keyboard('{Enter}');
        await waitFor(() => expect(post).toHaveBeenCalled());
        expect(post.mock.calls[0]?.[0]).not.toContain('/ai-review/');
    });
});

describe('la lista', () => {
    function Pane({ data }: { data: ConversationList }) {
        const [filters, setFilters] = useState<ListFilters>(DEFAULT_FILTERS);
        const list = { data, isPending: false, isError: false, error: null, refetch: vi.fn() } as unknown as UseQueryResult<ConversationList>;
        return (
            <>
                <ConversationListPane selected={undefined} onSelect={() => undefined} list={list} filters={filters} onFiltersChange={setFilters} />
                <output data-testid="filters">{JSON.stringify(filters)}</output>
            </>
        );
    }

    it('marca el chat y el filtro «Esperan tu aprobación» se prende y se apaga', async () => {
        answerGets();
        const user = userEvent.setup();
        const data: ConversationList = {
            data: [summary({ ai_review: review() }), summary({ id: 'cnv_2', contact: { id: 'cnt_2', name: 'Pedro Ruiz', relationship: null }, ai_hold: undefined })],
            next_before: null,
            counts: { mine: 0, unassigned: 2, unread: 2, ai_review: 1 },
        };
        render(wrap(<Pane data={data} />));

        expect(screen.getAllByRole('img', { name: 'Una respuesta de la IA espera tu aprobación' })).toHaveLength(1);
        const chip = screen.getByRole('button', { name: /Esperan tu aprobación/ });
        expect(chip.getAttribute('aria-pressed')).toBe('false');
        await user.click(chip);
        expect(JSON.parse(screen.getByTestId('filters').textContent)).toMatchObject({ ai_review: true });
        expect(chip.getAttribute('aria-pressed')).toBe('true');
        await user.click(chip);
        expect(JSON.parse(screen.getByTestId('filters').textContent)).not.toHaveProperty('ai_review');
    });

    it('sin ninguna esperando, el filtro no aparece', () => {
        answerGets();
        const data: ConversationList = { data: [summary({ ai_hold: undefined })], next_before: null, counts: { mine: 0, unassigned: 1, unread: 1, ai_review: 0 } };
        render(wrap(<Pane data={data} />));
        expect(screen.queryByRole('button', { name: /Esperan tu aprobación/ })).toBeNull();
        expect(screen.queryByRole('img', { name: 'Una respuesta de la IA espera tu aprobación' })).toBeNull();
    });
});
