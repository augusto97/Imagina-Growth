import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode } from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { ChatMessages } from '@/features/inbox/ChatMessages';
import type { ChatMessage, ConversationDetail } from '@/features/inbox/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { TrainingSection } from './Training';
import {
    canSend,
    draftedChange,
    editableQuestion,
    editsPayload,
    emptyEdit,
    hasPendingChanges,
    keptChanges,
    type Training,
    type TrainingMessage,
    type TrainingResponse,
    trainingLink,
    trainingStartFromParams,
    withoutStartParams,
} from './training';
import type { ProposalChange } from './types';

/*
 * «Entrenar» (0.38.0, inteligencia.md §6.20): el chat para enseñarle y corregir al agente. Cómo empieza (también desde
 * «Corregir» en la bandeja), qué manda al hub al aplicar, y que quien no administra la bandeja lo manda a revisión.
 */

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

const TURN = 'agt_01JQ8W0Z5Y6X7V8T9S0R1Q2P3N';
const QUESTION = 'aqs_01JQ8W0Z5Y6X7V8T9S0R1Q2P3N';

const faq: ProposalChange = { op: 'create', ref: null, type: 'faq', label: 'Pregunta frecuente', question: '¿Envían a Cali?', before: null, after: 'Sí, enviamos a Cali con Servientrega.' };
const profile: ProposalChange = { op: 'edit', ref: 'profile:shipping', type: 'profile', label: 'Envíos', question: null, before: 'Solo Bogotá.', after: 'Bogotá y Cali.' };
const rule: ProposalChange = { op: 'delete', ref: 'lesson:1', type: 'rule', label: 'Regla', question: null, before: 'No enviamos fuera de Bogotá.', after: null };

function agentMessage(patch: Partial<TrainingMessage> = {}): TrainingMessage {
    return { id: 'atm_2', role: 'agent', text: 'Entendido. Esto cambiaría:', ask: 'free', changes: [faq, profile], change_status: 'pending', origin: 'ai', created_at: '2026-12-02T15:00:00Z', ...patch };
}

function training(patch: Partial<Training> = {}): Training {
    return {
        id: 'ats_1',
        kind: 'free',
        status: 'open',
        context: { kind: 'free', turn: null, question: null, customer: null, reply: null },
        messages: [{ id: 'atm_1', role: 'agent', text: '¿Qué quieres enseñarme o corregirme?', ask: 'free', changes: [], change_status: null, origin: null, created_at: '2026-12-02T15:00:00Z' }],
        created_at: '2026-12-02T15:00:00Z',
        ...patch,
    };
}

function response(patch: Partial<TrainingResponse> = {}): TrainingResponse {
    return { data: null, can_apply: true, ai_available: true, ai_unavailable: null, text_max: 2000, pending_questions: 0, ...patch };
}

function Where() {
    const location = useLocation();
    return <span data-testid="where">{location.search}</span>;
}

function wrap(node: ReactNode, url = '/w/ws_1/bandeja/agente?seccion=entrenar') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[url]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <Routes>
                            <Route
                                path="*"
                                element={
                                    <>
                                        {node}
                                        <Where />
                                    </>
                                }
                            />
                        </Routes>
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function mockGet(res: TrainingResponse) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/agent/training') ? res : {}));
}

// jsdom no desplaza: el chat baja a la última respuesta con scrollIntoView.
Element.prototype.scrollIntoView = vi.fn();

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Entrenar»: la lógica', () => {
    it('empieza según la URL: corregir una respuesta, responder una pregunta o la entrevista; lo demás no', () => {
        expect(trainingStartFromParams(new URLSearchParams(`respuesta=${TURN}`))).toEqual({ kind: 'turn', turn: TURN });
        expect(trainingStartFromParams(new URLSearchParams(`pregunta=${QUESTION}`))).toEqual({ kind: 'question', question: QUESTION });
        expect(trainingStartFromParams(new URLSearchParams('empezar=preguntas'))).toEqual({ kind: 'interview' });
        expect(trainingStartFromParams(new URLSearchParams('empezar=corregir'))).toEqual({ kind: 'free' });
        expect(trainingStartFromParams(new URLSearchParams('respuesta=msg_123'))).toBeNull();
        expect(trainingStartFromParams(new URLSearchParams('respuesta=agt_<script>'))).toBeNull();
        expect(trainingStartFromParams(new URLSearchParams('seccion=entrenar'))).toBeNull();
        expect(withoutStartParams(new URLSearchParams(`seccion=entrenar&respuesta=${TURN}&agente=ventas`)).toString()).toBe('seccion=entrenar&agente=ventas');
        expect(trainingLink({ turn: TURN })).toBe(`bandeja/agente?seccion=entrenar&respuesta=${TURN}`);
        expect(trainingLink({ question: QUESTION })).toBe(`bandeja/agente?seccion=entrenar&pregunta=${QUESTION}`);
        expect(trainingLink({ begin: 'preguntas' })).toBe('bandeja/agente?seccion=entrenar&empezar=preguntas');
    });

    it('se manda con texto, sin pasar del tope y sin otra respuesta en camino', () => {
        expect(canSend('  ', 2000, false)).toBe(false);
        expect(canSend('Sí enviamos a Cali', 2000, false)).toBe(true);
        expect(canSend('Sí enviamos a Cali', 2000, true)).toBe(false);
        expect(canSend('x'.repeat(2001), 2000, false)).toBe(false);
    });

    it('al aplicar solo van los cambios tocados; quitar todos deja cero; uno vacío no se aplica', () => {
        const changes = [faq, profile, rule];
        expect(editsPayload(changes, {})).toEqual({});
        // Tocar sin cambiar el texto no cuenta.
        expect(editsPayload(changes, { 0: { text: `  ${faq.after}  ` } })).toEqual({});
        expect(editsPayload(changes, { 0: { text: 'Sí, a Cali en 3 días.', question: '¿Envían a Cali y Medellín?' }, 2: { skip: true } })).toEqual({
            0: { text: 'Sí, a Cali en 3 días.', question: '¿Envían a Cali y Medellín?' },
            2: { skip: true },
        });
        expect(keptChanges(changes, { 1: { skip: true } })).toBe(2);
        expect(keptChanges(changes, { 0: { skip: true }, 1: { skip: true }, 2: { skip: true } })).toBe(0);
        expect(emptyEdit(changes, { 1: { text: '   ' } })).toBe(true);
        expect(emptyEdit(changes, { 1: { text: '   ', skip: true } })).toBe(false);
        expect(draftedChange(profile, { text: 'Bogotá, Cali y Medellín.' }).after).toBe('Bogotá, Cali y Medellín.');
        expect(draftedChange(rule, { text: 'x' }).after).toBeNull();
        expect(editableQuestion(faq)).toBe(true);
        expect(editableQuestion(profile)).toBe(false);
    });

    it('sabe si la conversación tiene cambios sin aplicar', () => {
        expect(hasPendingChanges(training())).toBe(false);
        expect(hasPendingChanges(training({ messages: [agentMessage()] }))).toBe(true);
        expect(hasPendingChanges(training({ messages: [agentMessage({ change_status: 'applied' })] }))).toBe(false);
        expect(hasPendingChanges(null)).toBe(false);
    });
});

describe('«Entrenar»: la pantalla', () => {
    it('sin conversación ofrece «Hazme preguntas» (con las de «Te pregunta») y «Quiero corregir algo»; empezar abre el chat', async () => {
        mockGet(response({ pending_questions: 3 }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: training({ kind: 'interview', messages: [{ ...(training().messages[0] as TrainingMessage), text: '¿Cuál es tu horario de atención?' }] }) });
        render(wrap(<TrainingSection />));

        expect(await screen.findByText(/Empiezo por las 3 preguntas que esperan en «Te pregunta»/)).toBeTruthy();
        expect(screen.getByText('Quiero corregir algo')).toBeTruthy();
        await userEvent.click(screen.getAllByRole('button', { name: 'Hazme preguntas' })[0] as HTMLElement);

        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/training', { kind: 'interview' });
        expect(await screen.findByText('¿Cuál es tu horario de atención?')).toBeTruthy();
        expect(screen.getByRole('textbox', { name: /Escribe tu respuesta/ })).toBeTruthy();
    });

    it('responde, ve el antes y el después, edita uno, quita otro y aplica: al hub solo va lo que tocó', async () => {
        mockGet(response({ data: training() }));
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) => {
            if (path.endsWith('/messages')) {
                return Promise.resolve({ data: [{ id: 'atm_owner', role: 'owner', text: 'Sí enviamos a Cali.', ask: null, changes: [], change_status: null, origin: null, created_at: null }, agentMessage()] });
            }
            return Promise.resolve({ data: agentMessage({ change_status: 'applied', changes: [{ ...faq, after: 'Sí, a Cali en 3 días.' }] }) });
        });
        render(wrap(<TrainingSection />));

        const box = await screen.findByRole('textbox', { name: /Escribe tu respuesta/ });
        await userEvent.type(box, 'Sí enviamos a Cali.{Enter}');
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/training/ats_1/messages', { text: 'Sí enviamos a Cali.' });

        expect(await screen.findByText('Propongo 2 cambios')).toBeTruthy();
        expect(screen.getByText('Solo Bogotá.')).toBeTruthy();
        expect(screen.getByText('Bogotá y Cali.')).toBeTruthy();

        await userEvent.click(screen.getAllByRole('button', { name: 'Editar' })[0] as HTMLElement);
        const text = screen.getByRole('textbox', { name: 'Cómo quedaría' });
        await userEvent.clear(text);
        await userEvent.type(text, 'Sí, a Cali en 3 días.');
        await userEvent.click(screen.getByRole('button', { name: 'Listo' }));
        await userEvent.click(screen.getAllByRole('button', { name: 'Quitar' })[1] as HTMLElement);
        await userEvent.click(screen.getByRole('button', { name: 'Aplicar el cambio' }));

        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/training/messages/atm_2/apply', { edits: { 0: { text: 'Sí, a Cali en 3 días.' }, 1: { skip: true } } });
        expect(await screen.findByText('Aplicado')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Aplicar/ })).toBeNull();
    });

    it('quien no administra la bandeja lo manda a revisión; «Descartar» no cambia nada', async () => {
        mockGet(response({ can_apply: false, data: training({ messages: [agentMessage()] }) }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: agentMessage({ change_status: 'dismissed' }) });
        render(wrap(<TrainingSection />));

        expect(await screen.findByRole('button', { name: 'Enviar a revisión' })).toBeTruthy();
        expect(screen.getByText('Quien administra la bandeja lo aplica desde «Por revisar».')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/training/messages/atm_2/dismiss');
        expect(await screen.findByText('No se cambió nada.')).toBeTruthy();
    });

    it('desde «Corregir» empieza con esa respuesta, muestra qué se corrige y limpia la URL', async () => {
        mockGet(response({ data: null }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            data: training({
                kind: 'turn',
                context: { kind: 'turn', turn: TURN, question: null, customer: '¿Hacen envíos a Cali?', reply: 'No hacemos envíos a Cali.' },
                messages: [{ ...(training().messages[0] as TrainingMessage), text: 'Revisemos esta respuesta mía. ¿Qué hice mal?' }],
            }),
        });
        render(wrap(<TrainingSection />, `/w/ws_1/bandeja/agente?seccion=entrenar&respuesta=${TURN}`));

        expect(await screen.findByText('La respuesta que estás corrigiendo')).toBeTruthy();
        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/training', { kind: 'turn', turn: TURN });
        expect(screen.getByText('No hacemos envíos a Cali.')).toBeTruthy();
        await waitFor(() => expect(screen.getByTestId('where').textContent).toBe('?seccion=entrenar'));
    });

    it('con cambios sin aplicar, «Nueva conversación» pregunta antes y vuelve a elegir cómo empezar', async () => {
        mockGet(response({ data: training({ messages: [agentMessage()] }) }));
        render(wrap(<TrainingSection />));

        await userEvent.click(await screen.findByRole('button', { name: 'Nueva conversación' }));
        const dialog = await screen.findByRole('alertdialog');
        expect(within(dialog).getByText(/hay cambios sin aplicar/)).toBeTruthy();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Empezar otra' }));
        expect(await screen.findByText('Quiero corregir algo')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Volver a la conversación' }));
        expect(await screen.findByText('Propongo 2 cambios')).toBeTruthy();
    });

    it('sin IA lo dice y sigue: lo ordenado con reglas lleva su aviso', async () => {
        mockGet(response({ ai_available: false, ai_unavailable: 'disabled', data: training({ messages: [agentMessage({ origin: 'rules' })] }) }));
        render(wrap(<TrainingSection />));

        // Una línea: dónde se conecta la IA ya lo dice el aviso de arriba de la página.
        expect(await screen.findByText(/Sin IA ordena con reglas simples/)).toBeTruthy();
        expect(screen.queryByRole('status')).toBeNull();
        expect(screen.queryByRole('link')).toBeNull();
        expect(screen.getByText('Ordenado sin IA')).toBeTruthy();
        expect(screen.getByText(/Lo ordené sin IA/)).toBeTruthy();
    });
});

describe('«Corregir» en la bandeja', () => {
    function message(over: Partial<ChatMessage>): ChatMessage {
        return {
            id: 'msg_1',
            direction: 'out',
            kind: 'service',
            source: 'inbox',
            type: 'text',
            text: 'No hacemos envíos a Cali.',
            edited: false,
            template: null,
            status: 'sent',
            author: { kind: 'ai', name: 'Asistente IA' },
            attachments: [],
            failed_reason: null,
            media_url: null,
            at: new Date().toISOString(),
            delivered_at: null,
            read_at: null,
            ...over,
        };
    }

    it('la respuesta de la IA con su turno lleva a «Entrenar»; la del equipo no', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({});
        const chat = {
            id: 'cnv_1',
            contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
            channel: 'whatsapp',
            window_state: 'open',
            status: 'open',
            assignee: null,
            labels: [],
            ai_mode: 'auto',
            ai_hold: null,
            unread_count: 0,
            last_message_at: new Date().toISOString(),
            window_open: true,
            messages: [
                message({ id: 'msg_ai', ai_turn: TURN }),
                message({ id: 'msg_team', text: 'Sí enviamos, disculpa.', author: { kind: 'user', name: 'Ana' }, ai_turn: null }),
            ],
            has_more: false,
            notes: [],
        } as unknown as ConversationDetail;
        render(wrap(<ChatMessages c={chat} />, '/w/ws_1/bandeja'));

        const links = await screen.findAllByRole('link', { name: 'Corregir' });
        expect(links).toHaveLength(1);
        expect((links[0] as HTMLElement).getAttribute('href')).toBe(`/w/ws_1/bandeja/agente?seccion=entrenar&respuesta=${TURN}`);
    });
});
