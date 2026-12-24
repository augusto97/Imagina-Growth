import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { alertText } from './AlertCards';
import { inboxKeys } from './api';
import { useApprovalDrafts } from './approval';
import { ChatPremiumBridge } from './ChatPremium';
import { Composer } from './Composer';
import { keepDraft } from './lib';
import { QuestionRowMark, TeamQuestionCard } from './TeamQuestionCard';
import { useQuestionDrafts, useWantedAnswer } from './teamQuestion';
import type { AiApproval, AiQuestion, ApprovalField, ConversationDetail, InboxPeek } from './types';
import { WouldAsk } from './WouldAsk';

/* «La IA pide permiso» (0.90.0, docs/diseno/conexiones-abiertas.md §5): lo que quiere hacer con sus datos, y se decide en dos toques. */

const workspace = {
    id: 'ws_1',
    name: 'Restaurante',
    slug: 'restaurante',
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

const BASE = '/api/w/ws_1/inbox/conversations/cnv_1/ai-question/atq_1';
const ALLOW = `${BASE}/allow`;
const DENY = `${BASE}/deny`;

const field = (patch: Partial<ApprovalField>): ApprovalField => ({ key: 'x', label: 'X', type: 'string', value: '', text: '', editable: true, required: true, options: [], ...patch });

const FIELDS = [
    field({ key: 'name', label: 'A nombre de', value: 'Ana Gómez', text: 'Ana Gómez' }),
    field({ key: 'people', label: 'Personas', type: 'integer', value: 4, text: '4' }),
    field({ key: 'at', label: 'Cuándo', type: 'datetime', value: '2027-01-08T19:30', text: 'viernes 8 de enero, 7:30 p. m.' }),
    field({ key: 'zone', label: 'Zona', type: 'enum', value: 'Terraza', text: 'Terraza', options: ['Terraza', 'Salón'] }),
    field({ key: 'note', label: 'Nota', value: null, text: '', required: false }),
];

function approval(patch: Partial<AiApproval> = {}): AiApproval {
    return { name: 'Reservar mesa', system: 'el sistema de reservas', fields: FIELDS, changed: [], decision: null, why: null, problem: null, cannot: null, wrote: null, ...patch };
}

function question(patch: Partial<AiQuestion> = {}, wants: Partial<AiApproval> = {}): AiQuestion {
    return {
        id: 'atq_1',
        state: 'asks',
        kind: 'approval',
        question: 'Reservar mesa: Ana Gómez, 4 personas',
        context: null,
        options: [],
        remember: false,
        asked_at: new Date().toISOString(),
        due_at: new Date(Date.now() + 11.5 * 60_000).toISOString(),
        answer: null,
        answered_by: null,
        reason: null,
        approval: approval(wants),
        ...patch,
    };
}

function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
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
        preview: { direction: 'out', text: 'Lo confirmo con el equipo y te cuento por aquí.', at: new Date().toISOString() },
        ai_questions: [question()],
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    };
}

let client: QueryClient;
let onHub: ConversationDetail;

function wrap(node: ReactNode, at = '/') {
    client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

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

function openChat(c: ConversationDetail, at?: string) {
    onHub = c;
    const view = wrap(<Chat />, at);
    client.setQueryData(inboxKeys.detail('ws_1', 'cnv_1'), c);
    render(view);
}

const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description ?? null]);
const card = () => screen.getByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' });
const button = (name: string | RegExp) => within(card()).getByRole<HTMLButtonElement>('button', { name });
const composerBox = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    useQuestionDrafts.setState({ drafts: {} });
    useApprovalDrafts.setState({ drafts: {} });
    useWantedAnswer.setState({ chat: null, after: null });
    localStorage.clear();
    keepDraft('cnv_1', '', 'customer');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path === '/api/w/ws_1/inbox/conversations/cnv_1' ? onHub : path.endsWith('/actions') ? { actions: [], ai: true, services: [], pick_preview: null, question_sets: [] } : { data: [] }),
    );
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo que la IA quiere hacer', () => {
    it('se ve con sus datos y «Hacerlo» lo hace de un toque, tal como se vio', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [question({ state: 'telling', answer: 'Reservar mesa quedó hecho', answered_by: 'Dueño' }, { decision: 'allowed' })] }));
        const user = userEvent.setup();
        openChat(detail());

        expect(within(card()).getByText('La IA pide permiso')).toBeTruthy();
        expect(within(card()).getByText('espera 12 min más')).toBeTruthy();
        expect(within(card()).getByText('Reservar mesa')).toBeTruthy();
        expect(within(card()).getByText('En el sistema de reservas')).toBeTruthy();
        const terms = within(card()).getAllByRole('term').map((x) => x.textContent);
        const said = within(card()).getAllByRole('definition').map((x) => x.textContent);
        // Lo que la IA dejó vacío no ocupa un renglón.
        expect(terms).toEqual(['A nombre de', 'Personas', 'Cuándo', 'Zona']);
        expect(said).toEqual(['Ana Gómez', '4', 'viernes 8 de enero, 7:30 p. m.', 'Terraza']);

        await user.click(button('Hacerlo'));
        await waitFor(() => expect(post).toHaveBeenCalledWith(ALLOW, {}));
        await waitFor(() => expect(toasts()).toEqual([['Quedó hecho', 'La IA se lo cuenta a Ana.']]));
        expect(within(card()).getByText('La IA le está contando a Ana en qué quedó')).toBeTruthy();
        expect(within(card()).queryByRole('button', { name: 'Hacerlo' })).toBeNull();
    });

    it('quien solo entra porque la nombraron ve qué quiere hacer, sin los botones de quien lleva el chat', () => {
        openChat(detail({ mention: { guest: true } as ConversationDetail['mention'] }));
        expect(within(card()).getByText('La IA pide permiso')).toBeTruthy();
        expect(within(card()).getAllByRole('definition').map((x) => x.textContent)).toContain('Ana Gómez');
        expect(within(card()).getByText('Lo decide quien lleva el chat.')).toBeTruthy();
        expect(within(card()).queryAllByRole('button')).toEqual([]);
    });

    it('«Cambiar algo» deja cambiar cada dato y manda lo que cambió', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [] }));
        const user = userEvent.setup();
        openChat(detail());

        await user.click(button('Cambiar algo'));
        // El cursor va a lo primero que se puede cambiar.
        expect(document.activeElement).toBe(within(card()).getByRole('textbox', { name: 'A nombre de' }));
        const people = within(card()).getByRole<HTMLInputElement>('textbox', { name: 'Personas' });
        expect(people.value).toBe('4');
        await user.clear(people);
        await user.type(people, '6');
        await user.selectOptions(within(card()).getByRole('combobox', { name: 'Zona' }), 'Salón');
        expect(within(card()).getByLabelText<HTMLInputElement>('Cuándo').value).toBe('2027-01-08T19:30');
        // Lo que quedó vacío también se puede llenar.
        expect(within(card()).getByRole('textbox', { name: /^Nota/ })).toBeTruthy();
        await user.click(button('Hacerlo así'));
        await waitFor(() => expect(post).toHaveBeenCalledWith(ALLOW, { changes: { people: '6', zone: 'Salón' } }));
        await waitFor(() => expect(useApprovalDrafts.getState().drafts).toEqual({}));
    });

    it('un valor en pesos dice cuánto es mientras se cambia, y viaja sin puntos', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [] }));
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [question({}, { name: 'Cobrar', system: 'tu cuenta de cobros', fields: [field({ key: 'amount', label: 'Valor', type: 'money', currency: 'COP', value: '80000.00', text: '$80.000' })] })] }));

        await user.click(button('Cambiar algo'));
        const amount = within(card()).getByRole<HTMLInputElement>('textbox', { name: 'Valor' });
        expect(within(card()).getByText(/=\s*\$\s*80\.000/)).toBeTruthy();
        await user.clear(amount);
        await user.type(amount, '60.000');
        await user.keyboard('{Enter}');
        await waitFor(() => expect(post).toHaveBeenCalledWith(ALLOW, { changes: { amount: '60000' } }));
    });

    it('un dato que no sirve lo dice en su campo, sin perder lo escrito', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'http', 'El dato «Personas» debe ser un número.', {}, { error: 'invalid', field: 'people' }));
        const user = userEvent.setup();
        openChat(detail());

        await user.click(button('Cambiar algo'));
        const people = within(card()).getByRole<HTMLInputElement>('textbox', { name: 'Personas' });
        await user.clear(people);
        await user.click(button('Hacerlo así'));
        const error = await within(card()).findByText('El dato «Personas» debe ser un número.');
        expect(people.getAttribute('aria-describedby')).toContain(error.id);
        expect(people.getAttribute('aria-invalid')).toBe('true');
        expect(toasts()).toEqual([]);
    });

    it('«No» son dos toques y el motivo es opcional', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [] }));
        const user = userEvent.setup();
        openChat(detail());

        await user.click(button('No'));
        expect(within(card()).getByText('La IA se lo dice a Ana con sus palabras.')).toBeTruthy();
        await user.click(button('Decir que no'));
        await waitFor(() => expect(post).toHaveBeenCalledWith(DENY, {}));
        await waitFor(() => expect(toasts()).toEqual([['No se hace', 'La IA se lo dice a Ana.']]));
    });

    it('el motivo se escribe y se manda con Enter; «Volver» y Escape no deciden nada', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [] }));
        const user = userEvent.setup();
        openChat(detail());

        await user.click(button('No'));
        await user.keyboard('Uy{Escape}');
        expect(button('Hacerlo')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();
        await user.click(button('No'));
        const why = within(card()).getByRole<HTMLInputElement>('textbox', { name: /¿Por qué no\?/ });
        expect(why.value).toBe('');
        expect(document.activeElement).toBe(why);
        await user.type(why, 'Ese día no abrimos{Enter}');
        await waitFor(() => expect(post).toHaveBeenCalledWith(DENY, { why: 'Ese día no abrimos' }));
    });
});

describe('lo que hay que saber antes de decidir', () => {
    it('si el cliente escribió otra cosa, se ve y se hace sabiéndolo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [] }));
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [question({}, { wrote: { id: 'msg_9', text: 'Mejor para seis personas', at: null } })] }));

        expect(within(card()).getByText('Ana escribió después: «Mejor para seis personas»')).toBeTruthy();
        await user.click(button('Hacerlo de todas formas'));
        await waitFor(() => expect(post).toHaveBeenCalledWith(ALLOW, { seen: 'msg_9' }));
    });

    it('si el cliente escribió mientras lo miraba, no se hace: se vuelve a pedir el chat y se ve qué dijo', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(409, 'http', 'El cliente escribió después.', {}, { error: 'wrote', seen: 'msg_9' }));
        const user = userEvent.setup();
        openChat(detail());
        onHub = detail({ ai_questions: [question({}, { wrote: { id: 'msg_9', text: 'Mejor para seis personas', at: null } })] });

        await user.click(button('Hacerlo'));
        expect(await within(card()).findByText('Ana escribió después: «Mejor para seis personas»')).toBeTruthy();
        expect(button('Hacerlo de todas formas')).toBeTruthy();
        expect(toasts()).toEqual([]);
    });

    it('lo que ya no se puede hacer lo dice, y queda decir que no o tomar el chat', () => {
        openChat(detail({ ai_questions: [question({}, { cannot: 'Esta acción ya no existe.' })] }));
        expect(within(card()).getByText('Esta acción ya no existe.')).toBeTruthy();
        expect(within(card()).getAllByRole('button').map((b) => b.textContent)).toEqual(['No', 'Tomar el chat']);
    });

    it('si el sistema no lo hizo, dice por qué y se puede cambiar o repetir', () => {
        openChat(detail({ ai_questions: [question({}, { problem: 'El sistema respondió: «No hay mesas a esa hora».' })] }));
        expect(within(card()).getByText('No se hizo. El sistema respondió: «No hay mesas a esa hora».')).toBeTruthy();
        expect(button('Hacerlo')).toBeTruthy();
        expect(button('Cambiar algo')).toBeTruthy();
    });

    it('si otra persona lo decidió primero, lo dice y la tarjeta se va', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(409, 'http', 'Laura ya lo autorizó y quedó hecho.', {}, { error: 'resolved', status: 'answered' }));
        const user = userEvent.setup();
        openChat(detail());
        onHub = detail({ ai_questions: [] });

        await user.click(button('Hacerlo'));
        await waitFor(() => expect(toasts()).toEqual([['Laura ya lo autorizó y quedó hecho.', null]]));
        await waitFor(() => expect(screen.queryByRole('region', { name: 'Lo que la IA le pregunta a tu equipo' })).toBeNull());
    });

    it('mientras se hace no se puede decidir otra vez', () => {
        openChat(detail({ ai_questions: [question({ state: 'doing' })] }));
        expect(within(card()).getByText('Se está haciendo: Reservar mesa')).toBeTruthy();
        expect(within(card()).queryAllByRole('button')).toEqual([]);
    });

    it('«Tomar el chat» lo toma', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [], ai_mode: 'off', ai_hold: 'team' }));
        const user = userEvent.setup();
        openChat(detail());
        await user.click(button('Tomar el chat'));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/take', { seen: null }));
    });

    it('una pregunta y un permiso esperan juntos, de a uno y el más antiguo primero', async () => {
        const second: AiQuestion = { ...question({ id: 'atq_2', question: '¿El local tiene parqueadero?' }), kind: undefined, approval: undefined };
        vi.spyOn(api, 'post').mockResolvedValue(detail({ ai_questions: [second] }));
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [question(), second] }));
        expect(within(card()).getByText('1 de 2')).toBeTruthy();
        await user.click(button('Hacerlo'));
        expect(await within(card()).findByText('La IA te pregunta')).toBeTruthy();
        expect(within(card()).getByText('¿El local tiene parqueadero?')).toBeTruthy();
    });
});

describe('contarle al cliente cuando la IA no pudo', () => {
    const ready = (patch: Partial<AiQuestion>, wants: Partial<AiApproval>) => question({ state: 'ready', answered_by: 'Laura', reason: 'ai', ...patch }, wants);

    it('lo autorizado queda listo para pasarlo al mensaje', async () => {
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [ready({ answer: 'Reservar mesa quedó hecho' }, { decision: 'allowed' })] }));
        expect(within(card()).getByText('Falta contarle a Ana en qué quedó')).toBeTruthy();
        expect(within(card()).getByText(/Lo decidió Laura\. La IA no pudo decírselo\./)).toBeTruthy();
        await user.click(button('Pasarla al mensaje'));
        expect(composerBox().value).toBe('Reservar mesa quedó hecho');
    });

    it('de un «no» va el motivo, y sin motivo se abre el mensaje', async () => {
        const user = userEvent.setup();
        openChat(detail({ ai_questions: [ready({ answer: 'No: Ese día no abrimos' }, { decision: 'denied', why: 'Ese día no abrimos' })] }));
        expect(within(card()).getByText('Falta decirle a Ana que no')).toBeTruthy();
        await user.click(button('Pasarla al mensaje'));
        expect(composerBox().value).toBe('Ese día no abrimos');
        cleanup();

        keepDraft('cnv_1', '', 'customer');
        openChat(detail({ ai_questions: [ready({ answer: 'No' }, { decision: 'denied' })] }));
        await user.click(button('Escribirle'));
        await waitFor(() => expect(document.activeElement).toBe(composerBox()));
        expect(composerBox().value).toBe('');
    });
});

describe('desde el aviso, en la lista y en la prueba', () => {
    it('«Revisar» lleva a la tarjeta y no a un botón', async () => {
        openChat(detail(), '/w/ws_1/bandeja/cnv_1?accion=contestar');
        await waitFor(() => expect(card().contains(document.activeElement)).toBe(true));
        expect(document.activeElement?.tagName).toBe('DIV');
        expect(toasts()).toEqual([]);
    });

    it('si ya lo decidieron, el aviso lo dice', async () => {
        const decided = { id: 4, kind: 'team_answered' as const, at: new Date().toISOString(), actor: { kind: 'user' as const, name: 'Laura' }, data: { kind: 'approval', decision: 'allowed' as const } };
        openChat(detail({ ai_questions: [], events: [decided] }), '/w/ws_1/bandeja/cnv_1?accion=contestar');
        await waitFor(() => expect(toasts()).toEqual([['Laura ya decidió lo que pedía la IA', null]]));
    });

    it('la marca de la lista y el aviso en pantalla dicen que pide permiso', () => {
        const c = detail();
        const { rerender } = render(wrap(<QuestionRowMark c={{ ...c, ai_question: { state: 'asks', kind: 'approval', question: 'x' } } as never} />));
        expect(screen.getByText('Pide permiso')).toBeTruthy();
        rerender(wrap(<QuestionRowMark c={{ ...c, ai_question: { state: 'asks', question: 'x' } } as never} />));
        expect(screen.queryByText('Pide permiso')).toBeNull();

        const peek = { name: 'Ana', question: 'Reservar mesa: 4 personas', question_kind: 'approval' } as unknown as InboxPeek;
        expect(alertText(i18n.t.bind(i18n), 'question', peek)).toEqual({ title: 'La IA te pide permiso · Ana', body: 'Reservar mesa: 4 personas' });
    });

    it('una sugerencia o una prueba dicen lo que preguntaría y lo que pediría hacer', () => {
        render(wrap(<WouldAsk asks={['¿Abren el domingo?']} wants={['Reservar mesa: 4 personas']} />));
        expect(screen.getByText(/¿Abren el domingo\?/)).toBeTruthy();
        expect(screen.getByText('Aquí le pediría permiso a tu equipo: Reservar mesa: 4 personas')).toBeTruthy();
    });
});
