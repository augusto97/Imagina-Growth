import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { Friction, FrictionChats, FrictionCheck, FrictionDetail, FrictionResult } from './frictions';
import { FrictionHost } from './FrictionHost';
import { SummarySection } from './Summary';
import type { AgentQuestion } from './types';

/* «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6): los renglones de «Cómo va», contestar, ver los chats, probar y si sirvió. */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas La 14',
    slug: 'pinturas',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function question(patch: Partial<AgentQuestion> = {}): AgentQuestion {
    return {
        id: 'aqs_1',
        question: '¿En cuántos días entregas y a qué ciudades?',
        theme: 'tus tiempos de entrega',
        chats: 32,
        kind: 'unknown',
        target: 'faq',
        status: 'pending',
        why: null,
        situation: '¿Cuánto se demora el envío?',
        examples: ['¿Cuánto se demora el envío?', '¿Cuándo llega?'],
        team: null,
        replies: [{ text: 'De 3 a 5 días hábiles.', times: 4 }],
        differ: false,
        proposed_answer: 'De 3 a 5 días hábiles.',
        answer: null,
        saved_as: null,
        result_id: null,
        asks: 9,
        origin: 'friction',
        created_at: '2026-12-05T15:00:00Z',
        answered_at: null,
        ...patch,
    };
}

const SHEET = 'bandeja/agente?seccion=resumen&freno=';

function friction(patch: Partial<Friction> = {}): Friction {
    return { id: 'aqs_1', kind: 'unknown', theme: 'tus tiempos de entrega', label: '¿Cuánto se demora el envío?', name: null, count: 32, all_passed: true, since: null, to: `${SHEET}aqs_1`, question: question(), ...patch };
}

const slots = friction({ id: 'bs_1', kind: 'slots', theme: null, label: null, name: 'Limpieza facial', count: 9, all_passed: false, to: 'agenda?pestana=personas&servicio=bs_1', question: null });
const action = friction({ id: 'aga_1', kind: 'action', theme: null, label: null, name: 'Consultar la garantía', count: 2, all_passed: false, to: 'bandeja/agente?seccion=atiende&parte=acciones', question: null });

const taught = question({ status: 'answered', answer: 'De 3 a 5 días hábiles.', saved_as: 'faq', result_id: 'kns_1', answered_at: '2026-12-20T15:00:00Z' });

function result(patch: Partial<FrictionResult> = {}): FrictionResult {
    return { id: 'aqs_1', theme: 'tus tiempos de entrega', label: '¿Cuánto se demora el envío?', state: 'better', days: 30, before: 32, after: 1, answered_at: '2026-11-20T15:00:00Z', ...patch };
}

const check: FrictionCheck = {
    status: 'done',
    total: 3,
    ok: 2,
    at: '2026-12-20T15:10:00Z',
    items: [
        { asked: '¿Cuánto se demora el envío?', said: 'Se demora de 3 a 5 días hábiles.', result: 'ok', why: null },
        { asked: '¿Cuándo llega?', said: 'De 3 a 5 días hábiles.', result: 'ok', why: null },
        { asked: '¿Y a Pasto?', said: 'Mañana mismo.', result: 'off', why: 'Dijo otra cosa.' },
    ],
};

interface Hub {
    data: Friction[];
    results: FrictionResult[];
    detail: FrictionDetail;
    chats: FrictionChats;
    performance: Record<string, unknown>;
}

/** El hub de mentira: responde según la ruta y guarda lo que se le manda. */
function hub(patch: Partial<Hub> = {}, post: (path: string, body: unknown) => unknown = () => ({ conflicts: [] })) {
    const state: Hub = {
        data: [],
        results: [],
        detail: { question: question(), gone: false, to: 'bandeja/agente?seccion=conocimiento', chats: 3, check: null },
        chats: { kind: 'unknown', theme: 'tus tiempos de entrega', label: '¿Cuánto se demora el envío?', name: null, total: 0, visible: 0, page: 1, more: false, data: [] },
        performance: {},
        ...patch,
    };
    const perf = {
        days: 30, conversations: 12, resolved_alone: 9, resolved_rate: 0.75, handoffs: 3, handoff_reasons: [], replies: 40, suggestions: 0, failed: 0, follow_ups: 0, sales: { orders: 3, revenue: '300000.00', currency: 'COP' },
        avg_latency_ms: 1800, cost_usd: 0.5, flagged: 0, reviews: { ok: 0, wrong: 0, needs_fix: 0 }, gaps_open: 0, daily: [], previous: null,
    };
    const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/agent/performance')) return Promise.resolve({ ...perf, ...state.performance });
        if (path.includes('/chats')) return Promise.resolve(state.chats);
        if (path.endsWith('/check')) return Promise.resolve(state.detail);
        if (path.endsWith('/agent/frictions')) return Promise.resolve({ days: 30, data: state.data, results: state.results });
        return Promise.resolve({});
    });
    const send = vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        const answer = path.endsWith('/agent/knowledge/check') ? { conflicts: [] } : post(path, body);
        return answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer);
    });
    return { state, get, send };
}

function Address() {
    const { pathname, search } = useLocation();
    return <p data-testid="address">{`${pathname}${search}`}</p>;
}

const onGo = vi.fn();

function open(at = '', { manages = true, aiReady = true }: { manages?: boolean; aiReady?: boolean } = {}) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const abilities = manages ? workspace.abilities : ['viewWorkspace', 'useInbox'];
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/bandeja/agente${at}`]}>
                <WorkspaceContext.Provider value={{ workspace: { ...workspace, abilities } as Workspace, me }}>
                    <TooltipProvider>
                        <SummarySection params={new URLSearchParams()} onGo={onGo} review={manages ? { preguntas: 4, orden: 0, reglas: 0, vacios: 0 } : null} />
                        <FrictionHost aiReady={aiReady} />
                        <Address />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return { client, user: userEvent.setup() };
}

const card = () => screen.findByRole('region', { name: 'Lo que más te frena' });
const inside = (rows: HTMLElement[], i: number) => within(rows[i] as HTMLElement);
const sheet = () => screen.findByRole('dialog');

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    onGo.mockReset();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la tarjeta en «Cómo va»', () => {
    it('dice qué pasa, en cuántos chats y qué hacer; lo primero lleva el botón lleno', async () => {
        hub({ data: [action, friction({ question: question({ proposed_answer: null, replies: [] }) }), slots] });
        open();
        const box = await card();
        expect(within(box).getByText('Lo que deja más chats sin resolver en los últimos 30 días.')).toBeInTheDocument();
        const rows = within(box).getAllByRole('listitem');
        expect(rows).toHaveLength(3);
        expect(rows[0]).toHaveTextContent('La acción «Consultar la garantía» está fallando: 2 chats la necesitaron');
        expect(inside(rows, 0).getByRole('link', { name: 'Revisar la acción' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=atiende&parte=acciones');
        expect(inside(rows, 0).queryByRole('link', { name: /Ver los chats/ })).not.toBeInTheDocument();
        expect(rows[1]).toHaveTextContent('32 chats pasaron a tu equipo porque la IA no sabe tus tiempos de entrega');
        expect(inside(rows, 1).getByRole('link', { name: 'Contestar aquí' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?freno=aqs_1');
        expect(inside(rows, 1).getByRole('link', { name: 'Ver los chats' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?freno=aqs_1&ver=chats');
        expect(rows[2]).toHaveTextContent('9 personas pidieron cita para «Limpieza facial» y no había espacio');
        expect(inside(rows, 2).getByRole('link', { name: 'Ver los horarios' })).toHaveAttribute('href', '/w/ws_1/agenda?pestana=personas&servicio=bs_1');
        // Lo que ya se dice aquí no se repite en «Para que responda mejor».
        expect(screen.queryByText(/acción con fallas/)).not.toBeInTheDocument();
    });

    it('si en alguno la IA preguntó o dijo que no sabía, no dice que todos pasaron; y sin nombre, muestra lo que preguntan', async () => {
        hub({ data: [friction({ all_passed: false, theme: null, question: question({ theme: null, differ: true, proposed_answer: null }) })] });
        open();
        const row = within(await card()).getByRole('listitem');
        expect(row).toHaveTextContent('En 32 chats la IA se quedó sin respuesta: no sabe responder «¿Cuánto se demora el envío?»');
        expect(row).toHaveTextContent('Tu equipo lo ha respondido de formas distintas');
    });

    it('sin frenos no hay tarjeta, y las otras preguntas se cuentan sin las que ya se dicen arriba', async () => {
        hub();
        open();
        expect(await screen.findByText('Tu agente tiene 4 preguntas para ti')).toBeInTheDocument();
        expect(screen.queryByRole('region', { name: 'Lo que más te frena' })).not.toBeInTheDocument();
        cleanup();

        hub({ data: [friction()], performance: { actions_failing: 1 } });
        open();
        await card();
        expect(await screen.findByText('Tu agente tiene 3 preguntas más para ti')).toBeInTheDocument();
        expect(screen.getByText('1 acción con fallas en tu sistema')).toBeInTheDocument();
    });

    it('con algo por atender arriba, debajo no dice que todo está al día', async () => {
        hub({ data: [friction({ question: null, to: null })] });
        open('', { manages: false });
        await card();
        expect(await screen.findByText('Chats atendidos')).toBeInTheDocument();
        expect(screen.queryByText('Todo está al día.')).not.toBeInTheDocument();
        expect(screen.queryByText('Para que responda mejor')).not.toBeInTheDocument();
        cleanup();

        // Un dato del periodo sí se cuenta: no dice que no falte nada.
        hub({ data: [friction({ question: null, to: null })], performance: { follow_ups: 5 } });
        open('', { manages: false });
        await card();
        expect(await screen.findByText('5 seguimientos enviados')).toBeInTheDocument();
        expect(screen.queryByText('Todo está al día.')).not.toBeInTheDocument();
    });

    it('quien no administra la bandeja lo ve sin el botón de contestar y puede ver los chats', async () => {
        hub({ data: [friction({ question: null, to: null })] });
        open('', { manages: false });
        const row = within(await card()).getByRole('listitem');
        expect(row).toHaveTextContent('32 chats pasaron a tu equipo porque la IA no sabe tus tiempos de entrega');
        expect(within(row).getAllByRole('link')).toHaveLength(1);
        expect(within(row).getByRole('link', { name: 'Ver los chats' })).toBeInTheDocument();
    });

    it('dice si sirvió con periodos iguales, y si es pronto no canta victoria', async () => {
        hub({
            results: [
                result({ id: 'aqs_2', state: 'early', days: 2, before: 3, after: 0, answered_at: new Date(Date.now() - 2 * 86_400_000).toISOString() }),
                result(),
                result({ id: 'aqs_3', theme: null, label: '¿Dan garantía?', state: 'flat', days: 12, before: 3, after: 2 }),
            ],
        });
        open();
        const box = await card();
        expect(box).toHaveTextContent('Por ahora no hay nada que la frene en varios chats');
        const rows = within(box).getAllByRole('listitem');
        expect(rows[0]).toHaveTextContent('Le enseñaste tus tiempos de entrega');
        expect(rows[0]).toHaveTextContent('Fue anteayer: todavía es pronto para saber si sirvió.');
        expect(rows[1]).toHaveTextContent('En los 30 días siguientes, 1 chat se quedó sin respuesta por esto; en los 30 de antes, 32.');
        expect(rows[2]).toHaveTextContent('Le enseñaste a responder «¿Dan garantía?»');
        expect(rows[2]).toHaveTextContent('En los 12 días siguientes, 2 chats se quedaron sin respuesta por esto; en los 12 de antes, 3. Sigue parecido.');
        expect(inside(rows, 1).getByRole('link')).toHaveAttribute('href', '/w/ws_1/bandeja/agente?freno=aqs_1');
    });
});

describe('contestar aquí', () => {
    it('trae lo que respondió el equipo para revisarlo, lo guarda y ofrece probarla con esos chats', async () => {
        const { state, send } = hub({ data: [friction()] }, (path) => {
            if (path.endsWith('/answer')) {
                state.detail = { ...state.detail, question: taught };
                return { data: taught };
            }
            return { check: { ...check, status: 'running', items: [], ok: 0 } };
        });
        const { user, client } = open();
        const refreshed = vi.spyOn(client, 'invalidateQueries');
        await user.click(within(await card()).getByRole('link', { name: 'Contestar aquí' }));
        const box = await sheet();
        expect(await within(box).findByText('¿En cuántos días entregas y a qué ciudades?')).toBeInTheDocument();
        // Una sola cifra: la de los chats, no la de cuando se hizo la pregunta.
        expect(within(box).getByRole('link', { name: '32 chats sin respuesta en los últimos 30 días' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?freno=aqs_1&ver=chats');
        expect(within(box).queryByText(/9 veces/)).not.toBeInTheDocument();
        const field = within(box).getByRole('textbox', { name: 'Tu respuesta' });
        expect(field).toHaveValue('De 3 a 5 días hábiles.');
        await user.clear(field);
        await user.click(within(box).getByRole('button', { name: 'Enseñárselo' }));
        expect(await within(box).findByText('Escribe la respuesta para enseñársela.')).toBeInTheDocument();
        expect(send).not.toHaveBeenCalled();

        await user.type(field, 'De 3 a 5 días hábiles a todo el país.');
        await user.click(within(box).getByRole('button', { name: 'Enseñárselo' }));
        await waitFor(() =>
            expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', { answer: 'De 3 a 5 días hábiles a todo el país.', save_as: 'faq', situation: null, profile_key: null }),
        );
        expect(await within(box).findByText('Listo: ya lo sabe. Quedó en tus preguntas frecuentes.')).toBeInTheDocument();
        // Se enteran la lista, el Inicio y «Para hoy».
        const keys = refreshed.mock.calls.map(([filters]) => JSON.stringify(filters?.queryKey));
        expect(keys).toEqual(expect.arrayContaining(['["ws","ws_1","agent"]', '["ws","ws_1","home"]', '["ws","ws_1","brief"]']));

        // Dice lo que cuesta y que no le escribe a nadie antes de empezar; nada corre sin tocarlo.
        expect(within(box).getByText('¿La probamos con 3 de esos chats?')).toBeInTheDocument();
        expect(within(box).getByText(/Tarda cerca de un minuto y usa la IA de tu plan\. No le escribe a nadie\./)).toBeInTheDocument();
        expect(send).toHaveBeenCalledTimes(2);
        await user.click(within(box).getByRole('button', { name: 'Probarla' }));
        expect(send).toHaveBeenLastCalledWith('/api/w/ws_1/agent/frictions/aqs_1/check');
        expect(await within(box).findByRole('progressbar', { name: 'Está contestando lo que preguntaron: 0 de 3' })).toBeInTheDocument();
    });

    it('si tu equipo respondió distinto lo dice, muestra las dos y no elige', async () => {
        hub({
            detail: {
                question: question({ proposed_answer: null, differ: true, replies: [{ text: 'De 3 a 5 días.', times: 4 }, { text: 'Unos 8 días.', times: 1 }] }),
                gone: false, to: 'bandeja/agente?seccion=conocimiento', chats: 3, check: null,
            },
        });
        const { user } = open('?freno=aqs_1');
        const box = await sheet();
        const group = await within(box).findByRole('group', { name: /Tu equipo ha respondido distinto/ });
        const [first, second] = within(group).getAllByRole('radio');
        expect(first).not.toBeChecked();
        expect(second).not.toBeChecked();
        expect(group).toHaveTextContent('Lo respondió 4 veces');
        const field = within(box).getByRole('textbox', { name: 'Tu respuesta' });
        expect(field).toHaveValue('');
        await user.click(second as HTMLElement);
        expect(field).toHaveValue('Unos 8 días.');
        await user.type(field, ' hábiles');
        expect(second).not.toBeChecked();
    });

    it('«Que lo atienda mi equipo» y «No aplica» la cierran y no ofrecen probar', async () => {
        const { send } = hub({ data: [friction()] }, () => ({ data: question({ status: 'answered', saved_as: 'handoff' }) }));
        const { user } = open('?seccion=resumen&freno=aqs_1');
        await user.click(await within(await sheet()).findByRole('button', { name: 'Que lo atienda mi equipo' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
        expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', { answer: '', save_as: 'handoff', situation: null, profile_key: null });
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('Listo: cuando pregunten eso, pasa el chat a tu equipo.');
        expect(screen.getByTestId('address')).toHaveTextContent('/w/ws_1/bandeja/agente?seccion=resumen');
        cleanup();

        const again = hub({ data: [friction()] }, () => ({ data: question({ status: 'dismissed' }) }));
        const other = open('?freno=aqs_1');
        await other.user.click(await within(await sheet()).findByRole('button', { name: 'No aplica' }));
        await waitFor(() => expect(again.send).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/aqs_1/dismiss'));
        await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    });
});

describe('probarla con esos chats', () => {
    it('muestra lo que contestaría ahora a cada uno, qué falló y se corrige ahí mismo', async () => {
        const { state, send } = hub({ detail: { question: taught, gone: false, to: 'bandeja/agente?seccion=conocimiento&fuente=kns_1', chats: 3, check } }, (_path, body) => {
            state.detail = { ...state.detail, question: { ...taught, answer: (body as { body: string }).body }, check: null };
            return { source: {} };
        });
        const { user, client } = open('?freno=aqs_1');
        const refreshed = vi.spyOn(client, 'invalidateQueries');
        const box = await sheet();
        expect(await within(box).findByText('Respondió bien en 2 de 3 chats')).toBeInTheDocument();
        const items = within(within(box).getByRole('list', { name: 'Lo que contestaría ahora' })).getAllByRole('listitem');
        expect(items).toHaveLength(3);
        expect(items[0]).toHaveTextContent('¿Cuánto se demora el envío?');
        expect(items[0]).toHaveTextContent('Se demora de 3 a 5 días hábiles.');
        expect(items[0]).toHaveTextContent('La responde bien');
        expect(items[2]).toHaveTextContent('Respondió otra cosa: Dijo otra cosa.');
        expect(within(box).getByRole('button', { name: 'Probar otra vez' })).toBeInTheDocument();

        // Con lo que contestó mal a la vista. Cancelar no cambia nada.
        await user.click(within(box).getByRole('button', { name: 'Corregir la respuesta' }));
        const field = within(box).getByRole('textbox', { name: 'Tu respuesta' });
        expect(field).toHaveValue('De 3 a 5 días hábiles.');
        expect(field).toHaveFocus();
        expect(within(box).getByText('Respondió otra cosa: Dijo otra cosa.')).toBeInTheDocument();
        await user.click(within(box).getByRole('button', { name: 'Cancelar' }));
        expect(within(box).queryByRole('textbox')).not.toBeInTheDocument();
        expect(send).not.toHaveBeenCalled();

        await user.click(within(box).getByRole('button', { name: 'Corregir la respuesta' }));
        const again = within(box).getByRole('textbox', { name: 'Tu respuesta' });
        await user.clear(again);
        await user.click(within(box).getByRole('button', { name: 'Guardar' }));
        expect(await within(box).findByText('Escribe la respuesta para enseñársela.')).toBeInTheDocument();
        await user.type(again, 'De 3 a 5 días hábiles; a Pasto, 8.');
        await user.click(within(box).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(send).toHaveBeenLastCalledWith('/api/w/ws_1/agent/knowledge/sources/kns_1', { body: 'De 3 a 5 días hábiles; a Pasto, 8.' }));
        expect(await within(box).findByText('Listo: quedó corregida y la usa desde ya.')).toBeInTheDocument();
        expect(refreshed.mock.calls.map(([filters]) => JSON.stringify(filters?.queryKey))).toEqual(expect.arrayContaining(['["ws","ws_1","agent"]', '["ws","ws_1","home"]', '["ws","ws_1","brief"]']));
        // Lo que salió con la de antes ya no dice nada: se prueba la de ahora.
        expect(within(box).getByText('De 3 a 5 días hábiles; a Pasto, 8.')).toBeInTheDocument();
        expect(within(box).queryByText('Respondió bien en 2 de 3 chats')).not.toBeInTheDocument();
        expect(within(box).getByRole('button', { name: 'Probarla' })).toBeInTheDocument();
    });

    it('una regla se corrige en su lugar y lo que quedó en la ficha, en la ficha', async () => {
        hub({ detail: { question: { ...taught, saved_as: 'lesson', result_id: 'agl_1' }, gone: false, to: 'bandeja/agente?seccion=conocimiento&parte=reglas', chats: 3, check: null } });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: {} });
        const { user } = open('?freno=aqs_1');
        await user.click(await within(await sheet()).findByRole('button', { name: 'Corregir la respuesta' }));
        await user.type(within(await sheet()).getByRole('textbox', { name: 'Tu respuesta' }), ' A Pasto, 8.');
        await user.click(within(await sheet()).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/agent/lessons/agl_1', { lesson: 'De 3 a 5 días hábiles. A Pasto, 8.' }));
        cleanup();

        hub({ detail: { question: { ...taught, saved_as: 'profile', result_id: 'profile:shipping' }, gone: false, to: 'bandeja/agente?seccion=conocimiento', chats: 3, check: null } });
        open('?freno=aqs_1');
        expect(await within(await sheet()).findByRole('link', { name: 'Corregir la respuesta' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=conocimiento');
    });

    it('si ya no está en lo que sabe, lo dice y la trae para enseñársela otra vez', async () => {
        const { state, send } = hub({ detail: { question: { ...taught, proposed_answer: 'Unos 4 días.' }, gone: true, to: 'bandeja/agente?seccion=conocimiento', chats: 3, check: null } }, () => {
            state.detail = { ...state.detail, question: taught, gone: false };
            return { data: taught };
        });
        const { user } = open('?freno=aqs_1');
        const box = await sheet();
        expect(await within(box).findByText('Se lo habías enseñado, pero ya no está en lo que sabe.')).toBeInTheDocument();
        expect(within(box).getByRole('textbox', { name: 'Tu respuesta' })).toHaveValue('De 3 a 5 días hábiles.');
        expect(within(box).queryByText(/Te propone esta respuesta/)).not.toBeInTheDocument();
        await user.click(within(box).getByRole('button', { name: 'Enseñárselo' }));
        await waitFor(() => expect(send).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', { answer: 'De 3 a 5 días hábiles.', save_as: 'faq', situation: null, profile_key: null }));
        expect(await within(box).findByText('Listo: ya lo sabe. Quedó en tus preguntas frecuentes.')).toBeInTheDocument();
        expect(within(box).queryByText(/ya no está en lo que sabe/)).not.toBeInTheDocument();
    });

    it('si no se puede empezar, dice por qué ahí mismo; sin IA no lo ofrece', async () => {
        hub({ detail: { question: taught, gone: false, to: 'bandeja/agente?seccion=conocimiento', chats: 3, check: null } }, () => new ApiError(422, 'validation', 'Revisa los datos.', { target: 'La IA no está disponible. Revisa tu plan.' }));
        const { user } = open('?freno=aqs_1');
        await user.click(await within(await sheet()).findByRole('button', { name: 'Probarla' }));
        expect(await within(await sheet()).findByRole('alert')).toHaveTextContent('La IA no está disponible');
        cleanup();

        hub({ detail: { question: taught, gone: false, to: 'bandeja/agente?seccion=conocimiento', chats: 3, check: null } });
        open('?freno=aqs_1', { aiReady: false });
        expect(await within(await sheet()).findByText('De 3 a 5 días hábiles.')).toBeInTheDocument();
        expect(within(await sheet()).queryByRole('button', { name: 'Probarla' })).not.toBeInTheDocument();
    });
});

describe('ver los chats', () => {
    const chats: FrictionChats = {
        kind: 'unknown', theme: 'tus tiempos de entrega', label: '¿Cuánto se demora el envío?', name: null, total: 5, visible: 2, page: 1, more: false,
        data: [
            { chat: 'cnv_1', name: 'Laura', asked: '¿Cuánto se demora el envío?', at: '2026-12-22T15:00:00Z', how: 'passed', wanted: null },
            { chat: 'cnv_2', name: 'Pedro', asked: '', at: '2026-12-21T15:00:00Z', how: 'asked', wanted: null },
        ],
    };

    it('son los mismos que se contaron, abren en la bandeja y vuelven a la lista; dice si algunos son de otras personas', async () => {
        const { get } = hub({ data: [friction()], chats });
        const { user } = open();
        await user.click(within(await card()).getByRole('link', { name: 'Ver los chats' }));
        const box = await sheet();
        expect(await within(box).findByText('5 chats sin respuesta')).toBeInTheDocument();
        expect(box).toHaveTextContent('La IA no sabe tus tiempos de entrega.');
        const rows = within(box).getAllByRole('listitem');
        expect(rows[0]).toHaveTextContent('Laura');
        expect(rows[0]).toHaveTextContent('Pasó a tu equipo');
        expect(inside(rows, 0).getByRole('link')).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1');
        expect(rows[1]).toHaveTextContent('Le preguntó a tu equipo');
        expect(box).toHaveTextContent('Ves 2 de 5: los demás los atienden otras personas.');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/agent/frictions/aqs_1/chats?page=1', expect.anything());
        // De la lista a contestar, y al cerrar queda donde estaba.
        await user.click(within(box).getByRole('link', { name: 'Contestar aquí' }));
        expect(await within(box).findByRole('textbox', { name: 'Tu respuesta' })).toBeInTheDocument();
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
        expect(screen.getByTestId('address').textContent).toBe('/w/ws_1/bandeja/agente');
    });

    it('sin espacio: personas, el día que querían y los horarios', async () => {
        hub({ chats: { ...chats, kind: 'slots', theme: null, label: null, name: 'Limpieza facial', total: 1, visible: 1, data: [{ chat: 'cnv_1', name: 'Laura', asked: '¿Tienes el sábado?', at: '2026-12-22T15:00:00Z', how: 'slots', wanted: '2026-12-26' }] } });
        open('?freno=bs_1&ver=chats');
        const box = await sheet();
        expect(await within(box).findByText('1 persona sin espacio')).toBeInTheDocument();
        expect(box).toHaveTextContent('Pidieron cita para «Limpieza facial» y no había hora.');
        expect(within(box).getByRole('listitem')).toHaveTextContent('Quería el sábado, 26 de diciembre');
        expect(within(box).getByRole('link', { name: 'Ver los horarios' })).toHaveAttribute('href', '/w/ws_1/agenda?pestana=personas&servicio=bs_1');
    });

    it('quien no administra la bandeja abre directo los chats, sin poder contestar', async () => {
        hub({ chats });
        open('?freno=aqs_1', { manages: false });
        const box = await sheet();
        expect(await within(box).findByText('5 chats sin respuesta')).toBeInTheDocument();
        expect(within(box).queryByRole('link', { name: 'Contestar aquí' })).not.toBeInTheDocument();
    });
});
