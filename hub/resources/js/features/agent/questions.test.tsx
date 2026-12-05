import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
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
import { answerProblem, defaultSaveAs, STUDIO_SECTIONS, studioSection, VIEWER_SECTIONS } from './logic';
import { QuestionsSection } from './Questions';
import { StudioNav } from './Studio';
import type { AgentQuestion, AgentSettings, QuestionsResponse } from './types';

/* «Te pregunta» (0.13.0): lo que el agente le pregunta al dueño para mejorar, cómo se responde y dónde queda. */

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
        kind: 'unknown',
        target: 'faq',
        status: 'pending',
        why: 'Me lo preguntaron 3 veces esta semana.',
        situation: '¿Hacen envíos a Medellín?',
        examples: ['¿Hacen envíos a Medellín?', '¿Mandan a Medallo?'],
        team: 'Sí, enviamos con Servientrega y llega en 2 a 4 días.',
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

const settings = { learning: { mode: 'auto', memory: true, ask: true } } as AgentSettings;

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

function Harness({ initial = settings, onChange = () => undefined }: { initial?: AgentSettings; onChange?: (s: AgentSettings) => void }) {
    const [s, setS] = useState<AgentSettings>(initial);
    return (
        <QuestionsSection
            s={s}
            set={(patch) => {
                const next = { ...s, ...patch };
                setS(next);
                onChange(next);
            }}
        />
    );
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

    it('la sección va en la URL y solo la ve quien administra la bandeja', () => {
        expect(STUDIO_SECTIONS).toContain('preguntas');
        expect(studioSection(new URLSearchParams('seccion=preguntas'), STUDIO_SECTIONS)).toBe('preguntas');
        expect(studioSection(new URLSearchParams('seccion=preguntas'), VIEWER_SECTIONS)).toBe('resumen');
    });
});

describe('«Te pregunta»: responder', () => {
    it('muestra la pregunta con lo que vio y la respuesta sugerida, y la enseña como pregunta frecuente', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(response([question()]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: question({ status: 'answered' }) });
        const user = userEvent.setup();
        render(wrap(<Harness />));

        const card = (await screen.findByRole('heading', { name: /hacen envíos a Medellín\. ¿Los hacen\?/ })).closest('li') as HTMLElement;
        expect(within(card).getByText('Me lo preguntaron 3 veces esta semana.')).toBeTruthy();
        expect(within(card).getByText('Lo preguntaron 3 veces')).toBeTruthy();
        expect(within(card).getByText('«¿Mandan a Medallo?»')).toBeTruthy();
        const answer = within(card).getByLabelText<HTMLTextAreaElement>('Tu respuesta');
        expect(answer.value).toBe('Sí, enviamos a Medellín con Servientrega. Llega en 2 a 4 días hábiles.');
        expect(within(card).getByLabelText<HTMLInputElement>('Pregunta del cliente').value).toBe('¿Hacen envíos a Medellín?');

        await user.click(within(card).getByRole('button', { name: 'Enseñar' }));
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

    it('como regla avisa si es muy larga; en la ficha elige la parte; «que lo atienda mi equipo» no pide respuesta', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(response([question({ proposed_answer: null, team: null, examples: [] })]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: question({ status: 'answered' }) });
        const user = userEvent.setup();
        render(wrap(<Harness />));

        const card = (await screen.findByRole('heading', { name: /¿Los hacen\?/ })).closest('li') as HTMLElement;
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

        await user.selectOptions(within(card).getByLabelText('Guardar como'), 'handoff');
        await user.clear(within(card).getByLabelText('Qué dice mientras tanto (opcional)'));
        await user.click(within(card).getByRole('button', { name: 'Guardar' }));
        await waitFor(() =>
            expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/agent/questions/aqs_1/answer', { answer: '', save_as: 'handoff', situation: null, profile_key: null }),
        );
    });

    it('«No aplica» la descarta', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(response([question()]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: question({ status: 'dismissed' }) });
        const user = userEvent.setup();
        render(wrap(<Harness />));

        await user.click(await screen.findByRole('button', { name: 'No aplica' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/aqs_1/dismiss'));
        await waitFor(() => expect(useToasts.getState().toasts.map((t) => t.title)).toContain('Listo: no te lo vuelve a preguntar.'));
    });
});

describe('«Te pregunta»: sin preguntas y el interruptor', () => {
    it('sin preguntas lo dice, revisa ya mismo si se lo pides y el interruptor va a los ajustes', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(response([]));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ queued: true });
        const onChange = vi.fn();
        const user = userEvent.setup();
        render(wrap(<Harness onChange={onChange} />));

        expect(await screen.findByText('No tiene preguntas por ahora')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Revisar ahora' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/questions/review'));

        await user.click(screen.getByRole('switch', { name: /Que me pregunte lo que no sabe/ }));
        expect(onChange).toHaveBeenLastCalledWith(expect.objectContaining({ learning: { mode: 'auto', memory: true, ask: false } }));
        expect(await screen.findByText('No te está preguntando')).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Revisar ahora' }).disabled).toBe(true);
    });
});

describe('«Te pregunta» en la navegación del estudio', () => {
    it('muestra cuántas esperan respuesta, y nada si no hay', () => {
        const { rerender } = render(wrap(<StudioNav sections={STUDIO_SECTIONS} value="resumen" onChange={() => undefined} badges={{ preguntas: 3 }} />));
        expect(screen.getByRole('button', { name: /Te pregunta.*3 por responder/ })).toBeTruthy();
        rerender(wrap(<StudioNav sections={STUDIO_SECTIONS} value="resumen" onChange={() => undefined} badges={{ preguntas: 0 }} />));
        expect(screen.getByRole('button', { name: /Te pregunta/ }).textContent).not.toContain('por responder');
    });
});
