import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventLine } from '@/features/inbox/lib';
import type { ChatEvent } from '@/features/inbox/types';
import { Board } from './Board';
import { LeadCard } from './LeadCard';
import {
    addQuestion,
    cleanQuestions,
    columnActions,
    hasGuide,
    moveQuestion,
    oneByOneStages,
    parseStageParams,
    quietDays,
    removeQuestion,
    rulesBody,
    rulesDraft,
    rulesProblem,
    stageOneByOnePath,
    stageSource,
    type StageRules,
} from './stageRules';
import type { BoardColumn, BoardResponse, LeadRow, Stage } from './types';

/* El agente por etapa del embudo (0.46.0): lógica pura, el menú de cada columna, «Configurar etapa» y los quietos. */

const PIPELINE = 'lpl_01J0000000000000000000000A';

function makeWorkspace(abilities: string[]): Workspace {
    return {
        id: 'ws_1',
        name: 'Clínica Sonrisa',
        slug: 'sonrisa',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities,
        requires_two_factor: false,
    } as unknown as Workspace;
}

const ALL = ['viewWorkspace', 'useLeads', 'viewAllContacts', 'useInbox', 'manageServices', 'manageMarketing'];

function wrap(node: ReactNode, abilities = ALL) {
    const workspace = makeWorkspace(abilities);
    const me = {
        user: { id: 'usr_1', name: 'Dueña', email: 'duena@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
        workspaces: [workspace],
        require_two_factor: false,
    };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/leads']}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Routes>
                        <Route path="/w/ws_1/leads" element={node} />
                        <Route path="/w/ws_1/flujos/:id" element={<p>Editor de la automatización</p>} />
                        <Route path="/w/ws_1/leads/uno-por-uno" element={<p>Uno por uno</p>} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const rules = (over: Partial<StageRules> = {}): StageRules => ({ editable: true, qualified: false, goal: null, questions: [], advance_when: null, stale_days: null, ...over });

const lead = (id: string, name: string, stage: string, over: Partial<LeadRow> = {}): LeadRow => ({
    id, stage, pipeline_id: PIPELINE, contact: { id: `ct_${id}`, name, city: null }, service: null, value: null, currency: 'COP', owner: null, score: 40, temperature: 'warm',
    origin: 'whatsapp', channel: null, channel_label: null, next_step: null, next_step_at: null, stage_changed_at: null, first_response_at: null, last_activity_at: null, won_at: null, lost_at: null, lost_reason: null, created_at: null,
    ...over,
});

const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'qualified', label: 'Calificado', kind: 'open' },
    { key: 'won', label: 'Ganado', kind: 'won' },
    { key: 'lost', label: 'Perdido', kind: 'lost' },
];

function board(): BoardResponse {
    const leads: Record<string, LeadRow[]> = { new: [lead('ld_1', 'Andrea Ruiz', 'new', { stale: true, stage_changed_at: new Date(Date.now() - 5 * 86_400_000).toISOString() })] };
    const extra: Record<string, Partial<BoardColumn>> = {
        new: { rules: rules({ goal: 'Averigua qué necesita.', questions: ['¿Para cuándo?'], stale_days: 3 }), stale: 1 },
        qualified: { rules: rules({ qualified: true, advance_when: 'Dio su presupuesto' }), stale: 0 },
        won: { rules: rules({ editable: false }), stale: 0 },
        lost: { rules: rules({ editable: false }), stale: 0 },
    };
    const columns: BoardColumn[] = STAGES.map((s) => ({ ...s, count: leads[s.key]?.length ?? 0, value: '0.00', leads: leads[s.key] ?? [], ...extra[s.key] }));
    return { pipeline: { id: PIPELINE, name: 'Pacientes', is_default: true, stages: STAGES }, currency: 'COP', columns, qualified_stage: 'qualified', limits: { goal: 1200, questions: 20, question: 200, advance_when: 300, stale_days: 90 } };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('configurar una etapa: la lógica', () => {
    it('arma el borrador, ordena las preguntas y guarda limpio', () => {
        const d = rulesDraft(rules({ goal: 'Averigua', questions: ['¿Qué necesitas?'], stale_days: 3, qualified: true }));
        expect(d).toEqual({ goal: 'Averigua', questions: ['¿Qué necesitas?'], advance_when: '', stale_days: '3', qualified: true });
        expect(rulesDraft(undefined).questions).toEqual(['']);

        let q = addQuestion(['a', 'b'], 20);
        expect(q).toEqual(['a', 'b', '']);
        expect(addQuestion(['a'], 1)).toEqual(['a']);
        q = moveQuestion(['a', 'b', 'c'], 2, -1);
        expect(q).toEqual(['a', 'c', 'b']);
        expect(moveQuestion(['a', 'b'], 0, -1)).toEqual(['a', 'b']);
        expect(removeQuestion(['a'], 0)).toEqual(['']);
        expect(cleanQuestions(['  ¿Para  cuándo? ', '¿para cuándo?', '', 'Presupuesto'])).toEqual(['¿Para cuándo?', 'Presupuesto']);

        expect(rulesBody({ goal: '  Averigua  qué necesita ', questions: ['x', ' '], advance_when: '', stale_days: '', qualified: false })).toEqual({
            goal: 'Averigua qué necesita',
            questions: ['x'],
            advance_when: null,
            stale_days: null,
            qualified: false,
        });
    });

    it('avisa lo que el hub no acepta', () => {
        const ok = rulesDraft(undefined);
        expect(rulesProblem(ok)).toBeNull();
        expect(rulesProblem({ ...ok, goal: 'x'.repeat(1201) })).toBe('goal_long');
        expect(rulesProblem({ ...ok, questions: Array.from({ length: 21 }, (_, i) => `P${String(i)}`) })).toBe('too_many');
        expect(rulesProblem({ ...ok, questions: ['y'.repeat(201)] })).toBe('question_long');
        expect(rulesProblem({ ...ok, advance_when: 'z'.repeat(301) })).toBe('advance_long');
        expect(rulesProblem({ ...ok, stale_days: '0' })).toBe('days');
        expect(rulesProblem({ ...ok, stale_days: '91' })).toBe('days');
        expect(rulesProblem({ ...ok, stale_days: '90' })).toBeNull();
    });

    it('la guía, los quietos, la fuente uno por uno y lo que ofrece el menú', () => {
        expect(hasGuide(rules())).toBe(false);
        expect(hasGuide(rules({ questions: ['¿Cuándo?'] }))).toBe(true);
        expect(quietDays({ stage_changed_at: '2026-12-01T10:00:00Z', created_at: null }, Date.parse('2026-12-05T11:00:00Z'))).toBe(4);
        expect(quietDays({ stage_changed_at: null, created_at: null }, Date.now())).toBe(0);
        expect(stageSource(PIPELINE, 'new')).toBe(`stage:${PIPELINE}:new`);
        expect(stageOneByOnePath('ws_1', PIPELINE, 'new')).toBe(`/w/ws_1/leads/uno-por-uno?embudo=${PIPELINE}&etapa=new`);
        expect(parseStageParams(new URLSearchParams(`embudo=${PIPELINE}&etapa=new`))).toEqual({ pipeline: PIPELINE, stage: 'new' });
        expect(parseStageParams(new URLSearchParams('embudo=x&etapa=new'))).toBeNull();

        const all = { manageServices: true, manageMarketing: true, oneByOne: true };
        expect(columnActions({ kind: 'open', count: 2, rules: rules() }, all)).toEqual(['configure', 'asks', 'oneByOne', 'flow']);
        expect(columnActions({ kind: 'open', count: 0, rules: rules() }, all)).toEqual(['configure', 'asks', 'flow']);
        expect(columnActions({ kind: 'won', count: 3, rules: rules({ editable: false }) }, all)).toEqual(['asks', 'flow']);
        expect(columnActions({ kind: 'lost', count: 3, rules: rules({ editable: false }) }, all)).toEqual(['flow']);
        expect(columnActions({ kind: 'open', count: 3, rules: rules() }, { manageServices: false, manageMarketing: false, oneByOne: false })).toEqual([]);
    });
});

describe('uno por uno: elegir la etapa (0.59.0)', () => {
    it('ofrece solo las etapas abiertas de cada embudo y quita el embudo sin ninguna', () => {
        const stages = (kinds: ('open' | 'won' | 'lost')[]) => kinds.map((kind, i) => ({ key: `e${i}`, label: `Etapa ${i}`, kind }));
        expect(
            oneByOneStages([
                { id: 'lpl_a', name: 'Ventas', stages: stages(['open', 'open', 'won', 'lost']) },
                { id: 'lpl_b', name: 'Cerrado', stages: stages(['won', 'lost']) },
            ]),
        ).toEqual([{ id: 'lpl_a', name: 'Ventas', stages: [{ key: 'e0', label: 'Etapa 0' }, { key: 'e1', label: 'Etapa 1' }] }]);
    });
});

describe('el menú de cada columna', () => {
    it('dice la guía, lo calificado y los quietos; configura la etapa y guarda', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(board());
        const put = vi.spyOn(api, 'put').mockResolvedValue({ stage: 'new', rules: rules(), qualified_stage: 'new' });
        render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} />));

        const column = await screen.findByRole('region', { name: 'Nuevo' });
        expect(within(column).getByRole('img', { name: 'La IA sabe qué hacer en esta etapa' })).toBeInTheDocument();
        expect(within(column).getByText('1 quieto')).toBeInTheDocument();
        expect(screen.getByRole('img', { name: 'Cuenta como lead calificado para tus anuncios' })).toBeInTheDocument();
        expect(within(column).getByTestId('lead-stale')).toHaveTextContent('Quieto 5 días en esta etapa');

        await user.click(screen.getByRole('button', { name: 'Opciones de la etapa «Nuevo»' }));
        await user.click(screen.getByRole('menuitem', { name: 'Configurar etapa' }));
        const dialog = await screen.findByRole('dialog', { name: 'Configurar «Nuevo»' });
        expect(within(dialog).getByLabelText('Qué hace la IA en esta etapa')).toHaveValue('Averigua qué necesita.');
        expect(within(dialog).getByLabelText('Pregunta 1')).toHaveValue('¿Para cuándo?');

        await user.click(within(dialog).getByRole('button', { name: 'Agregar pregunta' }));
        await user.type(within(dialog).getByLabelText('Pregunta 2'), '¿Cuánto quieres invertir?');
        await user.click(within(dialog).getByRole('button', { name: 'Subir la pregunta 2' }));
        await user.clear(within(dialog).getByLabelText('A los cuántos días está quieto'));
        await user.type(within(dialog).getByLabelText('A los cuántos días está quieto'), '120');
        expect(within(dialog).getByText('Escribe un número de días entre 1 y 90, o déjalo vacío.')).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: 'Guardar' })).toBeDisabled();
        await user.clear(within(dialog).getByLabelText('A los cuántos días está quieto'));
        await user.type(within(dialog).getByLabelText('A los cuántos días está quieto'), '4');

        await user.click(within(dialog).getByRole('checkbox'));
        expect(within(dialog).getByText('Hoy la etapa calificada es «Calificado»: pasará a esta.')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Guardar' }));
        expect(put).toHaveBeenCalledWith(`/api/w/ws_1/leads/pipelines/${PIPELINE}/stages/new`, {
            goal: 'Averigua qué necesita.',
            questions: ['¿Cuánto quieres invertir?', '¿Para cuándo?'],
            advance_when: null,
            stale_days: 4,
            qualified: true,
        });
    });

    it('crea la automatización con el disparador de la etapa y la abre', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(board());
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'flw_1' });
        render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} />));

        await user.click(await screen.findByRole('button', { name: 'Opciones de la etapa «Calificado»' }));
        expect(screen.queryByRole('menuitem', { name: 'Escribirles uno por uno' })).toBeNull();
        await user.click(screen.getByRole('menuitem', { name: 'Crear automatización al entrar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows', { name: 'Al entrar a «Calificado»', lead_stage: { pipeline: PIPELINE, stage: 'qualified' } });
        expect(await screen.findByText('Editor de la automatización')).toBeInTheDocument();
    });

    it('«Escribirles uno por uno» lleva a la lista de la etapa; sin permisos no hay menú', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(board());
        const { unmount } = render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} />));
        await user.click(await screen.findByRole('button', { name: 'Opciones de la etapa «Nuevo»' }));
        await user.click(screen.getByRole('menuitem', { name: 'Escribirles uno por uno' }));
        expect(await screen.findByText('Uno por uno')).toBeInTheDocument();
        unmount();

        render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} />, ['viewWorkspace', 'useLeads']));
        expect(await screen.findByText('Andrea Ruiz')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Opciones de la etapa/ })).toBeNull();
    });

    it('una tarjeta cerrada no dice que está quieta', () => {
        render(wrap(<LeadCard lead={lead('ld_9', 'Ana', 'won', { stale: true, won_at: '2026-12-01T00:00:00Z' })} onOpen={() => undefined} now={Date.now()} />));
        expect(screen.queryByTestId('lead-stale')).toBeNull();
    });
});

describe('la historia del chat', () => {
    const event = (data: ChatEvent['data']): ChatEvent => ({ id: 1, kind: 'lead_stage', at: '2026-12-01T10:00:00Z', actor: { kind: 'ai', name: null }, data });

    it('dice a qué etapa pasó la IA al lead y por qué', () => {
        expect(eventLine(event({ from: 'new', to: 'qualified', stage: 'Calificado', reason: 'Dio su presupuesto' }))).toEqual({ key: 'inbox.timeline.leadStageAi', values: { stage: 'Calificado', reason: 'Dio su presupuesto' } });
        expect(eventLine(event({ to: 'qualified', stage: 'Calificado', reason: ' ' }))).toEqual({ key: 'inbox.timeline.leadStageAiNoReason', values: { stage: 'Calificado' } });
        expect(eventLine(event({ to: 'qualified' }))).toBeNull();
        expect(i18n.t('inbox.timeline.leadStageAi', { stage: 'Calificado', reason: 'Dio su presupuesto' })).toBe('La IA pasó el lead a «Calificado»: Dio su presupuesto');
    });
});
