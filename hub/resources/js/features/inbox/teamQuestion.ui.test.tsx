import { QueryClient, QueryClientProvider, useQuery, type UseQueryResult } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode, useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { inboxKeys, type ListFilters } from './api';
import { ChatPremiumBridge } from './ChatPremium';
import { Composer } from './Composer';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { keepDraft } from './lib';
import { TeamQuestionCard } from './TeamQuestionCard';
import { useQuestionDrafts, useWantedAnswer } from './teamQuestion';
import type { AiQuestion, ConversationDetail, ConversationList, ConversationSummary } from './types';

/* La IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): contestar en segundos y no perder lo escrito. */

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

const ASK = '/api/w/ws_1/inbox/conversations/cnv_1/ai-question/atq_1/answer';

function question(patch: Partial<AiQuestion> = {}): AiQuestion {
    return {
        id: 'atq_1',
        state: 'asks',
        question: '¿Hacen domicilios a Chía los domingos?',
        context: 'Quiere recibir su pedido este domingo.',
        options: ['Sí, hasta las 12', 'No, los domingos no'],
        remember: true,
        asked_at: new Date().toISOString(),
        due_at: new Date(Date.now() + 11.5 * 60_000).toISOString(),
        answer: null,
        answered_by: null,
        reason: null,
        ...patch,
    };
}

function summary(patch: Partial<ConversationSummary> = {}): ConversationSummary {
    return {
        id: 'cnv_1',
        contact: { id: 'cnt_1', name: 'Ana Gómez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'auto',
        ai_hold: null,
        handoff_reason: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: { direction: 'out', text: 'Déjame confirmarlo con el equipo y te cuento por aquí.', at: new Date().toISOString() },
        ...patch,
    };
}

function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    return { ...summary(), ai_questions: [question()], messages: [], has_more: false, notes: [], ...patch };
}

let client: QueryClient;
let onHub: ConversationDetail;

function wrap(node: ReactNode, ws: Workspace = workspace, at = '/') {
    client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** El chat como en la pantalla: la tarjeta, el editor y el puente de los avisos leen lo que hay guardado del chat. */
function Chat() {
    const chat = useQuery({ queryKey: inboxKeys.detail('ws_1', 'cnv_1'), queryFn: () => api.get<ConversationDetail>('/api/w/ws_1/inbox/conversations/cnv_1'), staleTime: Infinity }).data;
    if (!chat) return null;
    return (
        <>
            <TeamQuestionCard c={chat} />
            <Composer c={chat} agentOn />
            <ChatPremiumBridge c={chat} agentOn canSuggest />
        </>
    );
}

/** El chat ya guardado, como cuando la bandeja está abierta. */
function openChat(c: ConversationDetail, at?: string) {
    const view = wrap(<Chat />, workspace, at);
    client.setQueryData(inboxKeys.detail('ws_1', 'cnv_1'), c);
    render(view);
}

function answerGets() {
    return vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me'
                ? me
                : path === '/api/w/ws_1/inbox/conversations/cnv_1'
                  ? onHub
                  : path.endsWith('/actions')
                    ? { actions: [], ai: true, services: [], pick_preview: null, question_sets: [] }
                    : { data: [] },
        ),
    );
}

const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description ?? null]);
const answerBox = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Tu respuesta a la IA' });
const composerBox = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    useQuestionDrafts.setState({ drafts: {} });
    useWantedAnswer.setState({ chat: null, after: null });
    localStorage.clear();
    keepDraft('cnv_1', '', 'customer');
    Element.prototype.scrollIntoView = vi.fn();
    onHub = detail();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la tarjeta de la pregunta', () => {
    it('dice qué pregunta y hasta cuándo espera; una respuesta corta llena el campo y se manda', async () => {
        answerGets();
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [question({ state: 'telling', answer: 'Sí, hasta las 12', answered_by: 'Dueño', learned: 'saved' })] }));
        const user = userEvent.setup();
        openChat(detail());

        const card = screen.getByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' });
        expect(within(card).getByText('La IA te pregunta')).toBeTruthy();
        expect(within(card).getByText('espera 12 min más')).toBeTruthy();
        expect(within(card).getByText('¿Hacen domicilios a Chía los domingos?')).toBeTruthy();
        expect(within(card).getByText('Quiere recibir su pedido este domingo.')).toBeTruthy();
        const send = within(card).getByRole<HTMLButtonElement>('button', { name: 'Responder a la IA' });
        expect(send.disabled).toBe(true);
        expect(answerBox().placeholder).toBe('Tu respuesta. La IA se la dice a Ana.');

        await user.click(within(card).getByRole('button', { name: 'Sí, hasta las 12' }));
        expect(answerBox().value).toBe('Sí, hasta las 12');
        expect(document.activeElement).toBe(answerBox());
        await user.click(send);
        await waitFor(() => expect(post).toHaveBeenCalledWith(ASK, { answer: 'Sí, hasta las 12', remember: true }));
        await waitFor(() => expect(toasts()).toEqual([['La IA se lo dice a Ana', 'También lo recordará para otros clientes.']]));
        // Mientras se lo dice al cliente, ya no hay nada que contestar.
        expect(screen.queryByRole('textbox', { name: 'Tu respuesta a la IA' })).toBeNull();
        expect(within(card).getByText('La IA le está dando tu respuesta a Ana')).toBeTruthy();
        expect(useQuestionDrafts.getState().drafts).toEqual({});
    });

    it('Enter la manda y Mayús + Enter hace otro renglón; la casilla que se quita no lo recuerda', async () => {
        answerGets();
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [] }));
        const user = userEvent.setup();
        openChat(detail());

        await user.click(screen.getByRole('checkbox', { name: 'Que lo recuerde para otros clientes' }));
        await user.type(answerBox(), 'Sí{Shift>}{Enter}{/Shift}hasta las 12');
        expect(post).not.toHaveBeenCalled();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(post).toHaveBeenCalledWith(ASK, { answer: 'Sí\nhasta las 12', remember: false }));
        await waitFor(() => expect(toasts()).toEqual([['La IA se lo dice a Ana', null]]));
    });

    it('con dos preguntas va una a la vez, la más antigua primero', async () => {
        answerGets();
        const second = question({ id: 'atq_2', question: '¿El local tiene parqueadero?', options: [] });
        vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [second] }));
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [question(), second] }));

        expect(screen.getByText('1 de 2')).toBeTruthy();
        expect(screen.queryByText('¿El local tiene parqueadero?')).toBeNull();
        await user.type(answerBox(), 'Sí');
        await user.keyboard('{Enter}');
        expect(await screen.findByText('¿El local tiene parqueadero?')).toBeTruthy();
        expect(screen.queryByText('1 de 2')).toBeNull();
        // La siguiente queda lista para escribir, con el campo vacío.
        await waitFor(() => expect(document.activeElement).toBe(answerBox()));
        expect(answerBox().value).toBe('');
    });

    it('a un asesor le dice que lo que recuerde queda por aprobar', () => {
        answerGets();
        render(wrap(<TeamQuestionCard c={detail()} />, { ...workspace, role: 'agent', abilities: ['viewWorkspace', 'useInbox'] } as unknown as Workspace));
        expect(screen.getByRole('button', { name: 'Que lo recuerde para otros clientes: ayuda' }).getAttribute('aria-description')).toMatch(/^Queda por aprobar/);
    });

    it('si otra persona contestó primero lo dice, y lo que escribió queda para mandárselo al cliente', async () => {
        answerGets();
        onHub = detail({ ai_questions: [question({ state: 'telling', answer: 'No, los domingos no', answered_by: 'Laura' })] });
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(409, 'http', 'Laura ya contestó: «No, los domingos no».', {}, { error: 'resolved', status: 'answered', answer: 'No, los domingos no' }));
        const user = userEvent.setup();
        openChat(detail());

        await user.type(answerBox(), 'Sí, hasta las 12');
        await user.click(screen.getByRole('button', { name: 'Responder a la IA' }));
        expect(await screen.findByText('Laura ya contestó: «No, los domingos no»')).toBeTruthy();
        expect(screen.getByText('Lo que escribiste: «Sí, hasta las 12»')).toBeTruthy();
        expect(toasts()).toEqual([]);

        await user.click(screen.getByRole('button', { name: 'Pasarlo al mensaje' }));
        expect(composerBox().value).toBe('Sí, hasta las 12');
        expect(screen.queryByText('Laura ya contestó: «No, los domingos no»')).toBeNull();
    });

    it('si no se pudo enviar, lo dice y no se pierde lo escrito', async () => {
        answerGets();
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(500, 'server', ''));
        const user = userEvent.setup();
        openChat(detail());

        await user.type(answerBox(), 'Sí, hasta las 12{Enter}');
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(answerBox().value).toBe('Sí, hasta las 12');
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Responder a la IA' }).disabled).toBe(false);
    });

    it('la pregunta que se va mientras escribe no se lleva lo escrito', async () => {
        answerGets();
        const user = userEvent.setup();
        openChat(detail());
        await user.type(answerBox(), 'Sí, hasta las 12');
        act(() => void client.setQueryData(inboxKeys.detail('ws_1', 'cnv_1'), detail({ ai_questions: [] })));
        expect(await screen.findByText('La IA ya no espera esta respuesta')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Quitar' }));
        expect(screen.queryByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' })).toBeNull();
    });

    it('«Tomar el chat» lo toma y lo escrito pasa al mensaje', async () => {
        answerGets();
        const taken = detail({ ai_questions: [], ai_mode: 'off', ai_hold: 'team', assignee: { id: 'usr_1', name: 'Dueño' } });
        const post = vi.spyOn(api, 'post').mockResolvedValue(taken);
        const user = userEvent.setup();
        openChat(detail());

        await user.type(answerBox(), 'Sí, hasta las 12');
        await user.click(screen.getByRole('button', { name: 'Tomar el chat' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/take', { seen: null }));
        await waitFor(() => expect(composerBox().value).toBe('Sí, hasta las 12'));
        expect(screen.queryByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' })).toBeNull();
    });

    it('sin preguntas no se ve nada', () => {
        answerGets();
        render(wrap(<TeamQuestionCard c={detail({ ai_questions: [] })} />));
        expect(screen.queryByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' })).toBeNull();
    });
});

describe('la respuesta que le toca enviar a una persona', () => {
    const ready = (patch: Partial<AiQuestion>) => question({ state: 'ready', answer: 'Sí, hasta las 12', answered_by: 'Laura', due_at: null, ...patch });

    it('con las 24 horas de WhatsApp cerradas, lleva a las plantillas', async () => {
        answerGets();
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [ready({ reason: 'window' })], window_state: 'closed', window_open: false, window_expires_at: new Date(Date.now() - 60_000).toISOString() }));

        expect(screen.getByText('Falta enviarle esta respuesta a Ana')).toBeTruthy();
        expect(screen.getByText('Sí, hasta las 12')).toBeTruthy();
        expect(screen.getByText(/La contestó Laura\. Pasaron más de 24 horas desde su último mensaje: WhatsApp solo deja enviarle una plantilla\./)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Copiar la respuesta' })).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Enviar una plantilla' }));
        expect(await screen.findByRole('dialog', undefined, { timeout: 5000 })).toBeTruthy();
    });

    it('si la IA no pudo, un toque la pasa al mensaje', async () => {
        answerGets();
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [ready({ reason: 'ai' })], ai_hold: 'handoff' }));

        expect(screen.getByText(/La IA no pudo enviarla\./)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Pasarla al mensaje' }));
        expect(composerBox().value).toBe('Sí, hasta las 12');
    });
});

describe('«Responder» desde el aviso del celular', () => {
    it('pone el cursor en la respuesta, también si la pregunta llega un momento después de abrir el chat', async () => {
        answerGets();
        openChat(detail({ ai_questions: [] }), '/w/ws_1/bandeja/cnv_1?accion=contestar');
        expect(screen.queryByRole('textbox', { name: 'Tu respuesta a la IA' })).toBeNull();
        await waitFor(() => expect(document.activeElement).toBe(answerBox()));
        expect(toasts()).toEqual([]);
    });

    it('si ya la contestaron, lo dice', async () => {
        answerGets();
        onHub = detail({ ai_questions: [], events: [{ id: 3, kind: 'team_answered', at: new Date().toISOString(), actor: { kind: 'user', name: 'Laura' }, data: { question: '¿Hacen domicilios a Chía los domingos?', reply: 'No' } }] });
        openChat(detail({ ai_questions: [] }), '/w/ws_1/bandeja/cnv_1?accion=contestar');
        await waitFor(() => expect(toasts()).toEqual([['Laura ya contestó esa pregunta', null]]));
        expect(useWantedAnswer.getState().chat).toBeNull();
    });

    it('sin señal no dice nada que no sepa', async () => {
        answerGets().mockImplementation((path: string) => (path === '/api/w/ws_1/inbox/conversations/cnv_1' ? Promise.reject(new ApiError(503, 'server', '')) : Promise.resolve({ data: [] })));
        openChat(detail({ ai_questions: [] }), '/w/ws_1/bandeja/cnv_1?accion=contestar');
        await waitFor(() => expect(client.getQueryState(inboxKeys.detail('ws_1', 'cnv_1'))?.status).toBe('error'));
        expect(toasts()).toEqual([]);
    });

    it('«Enviar plantilla» abre las plantillas', async () => {
        answerGets();
        openChat(detail({ ai_questions: [] }), '/w/ws_1/bandeja/cnv_1?accion=plantilla');
        expect(await screen.findByRole('dialog', undefined, { timeout: 5000 })).toBeTruthy();
    });
});

describe('en modo sugerencia', () => {
    it('dice qué le preguntaría al equipo', () => {
        answerGets();
        const c = detail({
            ai_questions: [],
            ai_mode: 'assist',
            messages: [],
            ai_suggestion: { id: 'atn_1', text: 'Déjame confirmarlo con el equipo.', flagged: false, asks: ['¿Hacen domicilios a Chía?'] },
        });
        openChat(c);
        expect(screen.getByText('Aquí le preguntaría a tu equipo: ¿Hacen domicilios a Chía?')).toBeTruthy();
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

    it('marca los chats con una pregunta o con una respuesta por enviar, y «Te preguntan» los deja solos', async () => {
        answerGets();
        const user = userEvent.setup();
        const data: ConversationList = {
            data: [
                summary({ ai_question: { state: 'asks', count: 1, due_at: null } }),
                summary({ id: 'cnv_2', contact: { id: 'cnt_2', name: 'Pedro Ruiz', relationship: null }, ai_hold: 'handoff', ai_question: { state: 'ready', count: 1, due_at: null } }),
                summary({ id: 'cnv_3', contact: { id: 'cnt_3', name: 'Luz Marín', relationship: null }, ai_hold: 'handoff' }),
            ],
            next_before: null,
            counts: { mine: 0, unassigned: 3, unread: 0, ai_question: 1 },
        };
        render(wrap(<Pane data={data} />));

        const row = (name: RegExp) => screen.getByRole('button', { name });
        expect(within(row(/Ana Gómez/)).getByText('Pregunta')).toBeTruthy();
        // Ya hay respuesta: eso dice qué falta, en vez de «Necesita a una persona».
        expect(within(row(/Pedro Ruiz/)).getByText('Respuesta por enviar')).toBeTruthy();
        expect(within(row(/Pedro Ruiz/)).queryByText('Necesita a una persona')).toBeNull();
        expect(within(row(/Luz Marín/)).getByText('Necesita a una persona')).toBeTruthy();

        const chip = screen.getByRole('button', { name: /Te preguntan/ });
        expect(chip.getAttribute('aria-pressed')).toBe('false');
        await user.click(chip);
        expect(JSON.parse(screen.getByTestId('filters').textContent)).toMatchObject({ ai_question: true });
        await user.click(chip);
        expect(JSON.parse(screen.getByTestId('filters').textContent)).not.toHaveProperty('ai_question');
    });

    it('sin preguntas, el filtro no aparece', () => {
        answerGets();
        render(wrap(<Pane data={{ data: [summary()], next_before: null, counts: { mine: 0, unassigned: 1, unread: 0, ai_question: 0 } }} />));
        expect(screen.queryByRole('button', { name: /Te preguntan/ })).toBeNull();
    });
});
