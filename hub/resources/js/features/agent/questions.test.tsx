import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { answerProblem, defaultSaveAs, REVIEW_PARTS, STUDIO_SECTIONS, studioPart, studioSection, VIEWER_REVIEW_PARTS, VIEWER_SECTIONS } from './logic';
import { QuestionCard, QuestionsList, ReviewQuestionsButton } from './Questions';
import { StudioNav } from './Studio';
import type { AgentQuestion, KnowledgeConflict, QuestionsResponse } from './types';

/* «Te pregunta» (0.13.0; en «Por revisar» desde la 0.14.0): lo que el agente le pregunta al dueño para mejorar, cómo se responde y dónde queda. */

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
        question: 'Varios clientes preguntan si hacen envíos a Medellín. ¿Los hacen?',
        theme: null,
        chats: 0,
        kind: 'unknown',
        target: 'faq',
        status: 'pending',
        why: 'Me lo preguntaron 3 veces esta semana.',
        situation: '¿Hacen envíos a Medellín?',
        examples: ['¿Hacen envíos a Medellín?', '¿Mandan a Medallo?'],
        team: 'Sí, enviamos con Servientrega y llega en 2 a 4 días.',
        replies: [],
        differ: false,
        proposed_answer: 'Sí, enviamos a Medellín con Servientrega. Llega en 2 a 4 días hábiles.',
        answer: null,
        saved_as: null,
        result_id: null,
        asks: 3,
        origin: 'ai',
        created_at: '2026-12-05T15:00:00Z',
        answered_at: null,
        ...patch,
    };
}

function response(data: AgentQuestion[], patch: Partial<QuestionsResponse> = {}): QuestionsResponse {
    return { ask: true, max_pending: 8, last_review_at: '2026-12-05T14:00:00Z', counts: { pending: data.length, answered: 0, dismissed: 0 }, data, ...patch };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** El hub de mentira: la revisión de choques responde `conflicts` y lo demás, `answer`. */
function mockPost(conflicts: KnowledgeConflict[] = [], answer: unknown = { data: question({ status: 'answered' }) }) {
    return vi.spyOn(api, 'post').mockImplementation((path: string) => Promise.resolve(path.endsWith('/agent/knowledge/check') ? { conflicts } : answer));
}

function answerCalls(post: ReturnType<typeof mockPost>) {
    return post.mock.calls.filter(([path]) => path.includes('/agent/questions/'));
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Te pregunta»: la lógica', () => {
    it('dónde guarda la respuesta según lo que sugiere el agente', () => {
        expect(defaultSaveAs('faq')).toEqual({ saveAs: 'faq', profileKey: 'other' });
        expect(defaultSaveAs('lesson')).toEqual({ saveAs: 'lesson', profileKey: 'other' });
        expect(defaultSaveAs('profile:hours')).toEqual({ saveAs: 'profile', profileKey: 'hours' });
        expect(defaultSaveAs('profile:inventada')).toEqual({ saveAs: 'faq', profileKey: 'other' });
    });

    it('qué falta para guardar: respuesta, el largo de una regla; «que lo atienda mi equipo» no pide respuesta', () => {
        expect(answerProblem('faq', '  ')).toBe('empty');
        expect(answerProblem('faq', 'Sí, enviamos.')).toBeNull();
        expect(answerProblem('lesson', 'x'.repeat(281))).toBe('tooLongRule');
        expect(answerProblem('faq', 'x'.repeat(281))).toBeNull();
        expect(answerProblem('handoff', '')).toBeNull();
    });

    it('las direcciones de antes llevan a «Por revisar» → «Te pregunta», que solo ve quien administra la bandeja', () => {
        expect(STUDIO_SECTIONS).toContain('revisar');
        expect(studioSection(new URLSearchParams('seccion=preguntas'), STUDIO_SECTIONS)).toBe('revisar');
        expect(studioPart(new URLSearchParams('seccion=preguntas'), REVIEW_PARTS)).toBe('preguntas');
        // Quien no administra la bandeja entra a «Por revisar» solo para ver sus respuestas (0.32.0).
        expect(studioSection(new URLSearchParams('seccion=revisar&parte=preguntas'), VIEWER_SECTIONS)).toBe('revisar');
        expect(studioPart(new URLSearchParams('seccion=revisar&parte=preguntas'), VIEWER_REVIEW_PARTS)).toBe('respuestas');
    });
});

describe('«Te pregunta»: responder', () => {
    it('una que deja varios chats sin respuesta dice cuántos y los abre; si el equipo dijo cosas distintas, se elige (0.89.0)', async () => {
        const user = userEvent.setup();
        const replies = [
            { text: 'Sí, en 2 días.', times: 3 },
            { text: 'No llegamos allá.', times: 1 },
        ];
        render(wrap(<QuestionCard question={question({ chats: 32, differ: true, replies, proposed_answer: null, origin: 'friction' })} />));
        // La misma cifra de «Lo que más te frena», no la de cuando se hizo la pregunta.
        expect(screen.getByRole('link', { name: '32 chats sin respuesta en los últimos 30 días' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=resumen&freno=aqs_1&ver=chats');
        expect(screen.queryByText('Lo preguntaron 3 veces')).not.toBeInTheDocument();
        const field = screen.getByLabelText('Tu respuesta');
        expect(field).toHaveValue('');
        await user.click(screen.getByRole('radio', { name: /Sí, en 2 días\./ }));
        expect(field).toHaveValue('Sí, en 2 días.');
    });

    it('muestra la pregunta con lo que vio y la respuesta sugerida, revisa que no choque y la enseña como pregunta frecuente', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(response([question()]));
        const post = mockPost();
        const user = userEvent.setup();
        render(wrap(<QuestionsList ask status="pending" />));

        const card = (await screen.findByRole('heading', { name: /hacen envíos a Medellín\. ¿Los hacen\?/ })).closest('li') as HTMLElement;
        expect(within(card).getByText('Me lo preguntaron 3 veces esta semana.')).toBeTruthy();
        expect(within(card).getByText('Lo preguntaron 3 veces')).toBeTruthy();
        expect(within(card).getByText('«¿Mandan a Medallo?»')).toBeTruthy();
        const answer = within(card).getByLabelText<HTMLTextAreaElement>('Tu respuesta');
        expect(answer.value).toBe('Sí, enviamos a Medellín con Servientrega. Llega en 2 a 4 días hábiles.');
        expect(within(card).getByLabelText<HTMLInputElement>('Pregunta del cliente').value).toBe('¿Hacen envíos a Medellín?');

        await user.click(within(card).getByRole('button', { name: 'Enseñar' }));
        // Primero revisa si choca con algo que ya sabe; como no choca, guarda de una vez.
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/knowledge/check', {
                text: 'Sí, enviamos a Medellín con Servientrega. Llega en 2 a 4 días hábiles.',
                question: '¿Hacen envíos a Medellín?',
                ref: null,
            }),
        );
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', {
                answer: 'Sí, enviamos a Medellín con Servientrega. Llega en 2 a 4 días hábiles.',
                save_as: 'faq',
                situation: '¿Hacen envíos a Medellín?',
                profile_key: null,
            }),
        );
        await waitFor(() => expect(useToasts.getState().toasts.map((t) => t.title)).toContain('Listo: ya lo sabe. Quedó en tus preguntas frecuentes.'));
    });

    it('si choca con algo que ya sabe, lo muestra y deja reemplazarlo, guardar los dos o volver a escribir', async () => {
        const clash: KnowledgeConflict = {
            ref: 'kns_1',
            type: 'faq',
            label: '¿Hacen envíos a Medellín?',
            text: 'No enviamos fuera de Bogotá.',
            relation: 'conflict',
            reason: 'Dice que no envían fuera de Bogotá y ahora que sí envían a Medellín.',
            replaceable: true,
        };
        const post = mockPost([clash]);
        const user = userEvent.setup();
        render(wrap(<QuestionCard question={question()} />));

        await user.click(screen.getByRole('button', { name: 'Enseñar' }));
        const dialog = await screen.findByRole('dialog', { name: 'Esto choca con algo que ya sabe' });
        expect(within(dialog).getByText('No enviamos fuera de Bogotá.')).toBeTruthy();
        expect(within(dialog).getByText('Dice que no envían fuera de Bogotá y ahora que sí envían a Medellín.')).toBeTruthy();
        expect(answerCalls(post)).toHaveLength(0);

        // «Cambiar lo que escribí» cierra sin guardar.
        await user.click(within(dialog).getByRole('button', { name: 'Cambiar lo que escribí' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(answerCalls(post)).toHaveLength(0);

        // «Reemplazar lo de antes» guarda y manda lo que reemplaza.
        await user.click(screen.getByRole('button', { name: 'Enseñar' }));
        await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Reemplazar lo de antes' }));
        await waitFor(() =>
            expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', {
                answer: 'Sí, enviamos a Medellín con Servientrega. Llega en 2 a 4 días hábiles.',
                save_as: 'faq',
                situation: '¿Hacen envíos a Medellín?',
                profile_key: null,
                replaces: ['kns_1'],
            }),
        );

        // «Guardar los dos» guarda sin reemplazar.
        await user.click(screen.getByRole('button', { name: 'Enseñar' }));
        await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Guardar los dos' }));
        await waitFor(() => expect(answerCalls(post)).toHaveLength(2));
        expect(answerCalls(post)[1]?.[1]).not.toHaveProperty('replaces');
    });

    it('lo que no se reemplaza desde aquí (la ficha) se puede guardar igual y avisa dónde cambiarlo', async () => {
        mockPost([{ ref: 'profile:shipping', type: 'profile', label: 'Envíos', text: 'Solo en Bogotá.', relation: 'conflict', reason: '', replaceable: false }]);
        const user = userEvent.setup();
        render(wrap(<QuestionCard question={question()} />));

        await user.click(screen.getByRole('button', { name: 'Enseñar' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByText(/La ficha, las instrucciones y los procedimientos no se reemplazan desde aquí/)).toBeTruthy();
        expect(within(dialog).queryByRole('button', { name: /Reemplazar/ })).toBeNull();
        expect(within(dialog).getByRole('button', { name: 'Guardar igual' })).toBeTruthy();
    });

    it('si la revisión de choques falla, guarda igual: nunca bloquea enseñarle', async () => {
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) =>
            (path.endsWith('/agent/knowledge/check') ? Promise.reject(new Error('caído')) : Promise.resolve({ data: question({ status: 'answered' }) })),
        );
        const user = userEvent.setup();
        render(wrap(<QuestionCard question={question()} />));

        await user.click(screen.getByRole('button', { name: 'Enseñar' }));
        await waitFor(() => expect(answerCalls(post)).toHaveLength(1));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('una respuesta a medio escribir queda como sin guardar; la que sugirió el agente, tal cual, no', async () => {
        const closing = () => {
            const e = new Event('beforeunload', { cancelable: true });
            window.dispatchEvent(e);
            return e.defaultPrevented;
        };
        const user = userEvent.setup();
        render(wrap(<QuestionCard question={question()} />));
        expect(closing()).toBe(false);
        await user.type(screen.getByLabelText('Tu respuesta'), ' También los domingos.');
        expect(closing()).toBe(true);
    });

    it('la respuesta que dejó lista el oficio no dice que salió de lo que respondió el equipo', () => {
        const { rerender } = render(wrap(<QuestionCard question={question()} />));
        expect(screen.getByText(/Te propone esta respuesta con lo que respondió tu equipo/)).toBeTruthy();
        rerender(wrap(<QuestionCard question={question({ origin: 'setup', kind: 'confirm', team: null, why: 'La dejó lista tu oficio. Revísala antes de que la use.' })} />));
        expect(screen.queryByText(/con lo que respondió tu equipo/)).toBeNull();
        expect(screen.getByText('La dejó lista tu oficio. Revísala antes de que la use.')).toBeTruthy();
    });

    it('como regla avisa si es muy larga; en la ficha elige la parte; «que lo atienda mi equipo» no pide respuesta ni revisa choques', async () => {
        const post = mockPost();
        const user = userEvent.setup();
        render(wrap(<QuestionCard question={question({ proposed_answer: null, team: null, examples: [] })} />));

        const card = screen.getByRole('heading', { name: /¿Los hacen\?/ }).closest('li') as HTMLElement;
        const teach = within(card).getByRole<HTMLButtonElement>('button', { name: 'Enseñar' });
        expect(teach.disabled).toBe(true);

        await user.selectOptions(within(card).getByLabelText('Guardar como'), 'lesson');
        await user.type(within(card).getByLabelText('Tu respuesta'), 'x'.repeat(10));
        expect(teach.disabled).toBe(false);

        await user.selectOptions(within(card).getByLabelText('Guardar como'), 'profile');
        await user.selectOptions(within(card).getByLabelText('Parte de la ficha'), 'shipping');
        await user.click(teach);
        await waitFor(() =>
            expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', { answer: 'xxxxxxxxxx', save_as: 'profile', situation: null, profile_key: 'shipping' }),
        );
        const checks = post.mock.calls.filter(([path]) => path.endsWith('/agent/knowledge/check')).length;

        await user.selectOptions(within(card).getByLabelText('Guardar como'), 'handoff');
        await user.clear(within(card).getByLabelText('Qué dice mientras tanto (opcional)'));
        await user.click(within(card).getByRole('button', { name: 'Guardar' }));
        await waitFor(() =>
            expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', { answer: '', save_as: 'handoff', situation: null, profile_key: null }),
        );
        expect(post.mock.calls.filter(([path]) => path.endsWith('/agent/knowledge/check'))).toHaveLength(checks);
    });

    it('«No aplica» la descarta', async () => {
        const post = mockPost([], { data: question({ status: 'dismissed' }) });
        const user = userEvent.setup();
        render(wrap(<QuestionCard question={question()} />));

        await user.click(screen.getByRole('button', { name: 'No aplica' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/aqs_1/dismiss'));
        await waitFor(() => expect(useToasts.getState().toasts.map((t) => t.title)).toContain('Listo: no te lo vuelve a preguntar.'));
    });
});

describe('«Te pregunta»: sin preguntas', () => {
    it('sin preguntas lo dice y revisa ya mismo si se lo pides', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(response([]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ queued: true });
        const user = userEvent.setup();
        render(
            wrap(
                <>
                    <ReviewQuestionsButton ask />
                    <QuestionsList ask status="pending" />
                </>,
            ),
        );

        expect(await screen.findByText('No tiene preguntas por ahora')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Revisar ahora' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/review'));
    });

    it('apagado, lo dice y no deja revisar', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(response([], { ask: false }));
        render(
            wrap(
                <>
                    <ReviewQuestionsButton ask={false} />
                    <QuestionsList ask={false} status="pending" />
                </>,
            ),
        );
        expect(await screen.findByText('No te está preguntando')).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Revisar ahora' }).disabled).toBe(true);
    });
});

describe('«Por revisar» en la navegación del estudio', () => {
    it('muestra cuántas cosas esperan respuesta, y nada si no hay', () => {
        const { rerender } = render(wrap(<StudioNav sections={STUDIO_SECTIONS} value="resumen" onChange={() => undefined} badges={{ revisar: 3 }} />));
        expect(screen.getByRole('button', { name: /Por revisar.*3 por responder/ })).toBeTruthy();
        rerender(wrap(<StudioNav sections={STUDIO_SECTIONS} value="resumen" onChange={() => undefined} badges={{ revisar: 0 }} />));
        expect(screen.getByRole('button', { name: /Por revisar/ }).textContent).not.toContain('por responder');
    });
});
