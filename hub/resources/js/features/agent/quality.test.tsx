import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { listQuery } from '@/features/inbox/api';
import { REVIEW_PARTS, STUDIO_SECTIONS, TEST_PARTS, VIEWER_SECTIONS, reviewTotal, studioPart, studioSection } from './logic';
import { PublishBar } from './Publish';
import { ExperiencePart, QualitySection } from './Quality';
import {
    type ChatScore,
    type QualityResponse,
    type RunDetail,
    type TestCaseInput,
    type TestRun,
    type TestsResponse,
    caseProblem,
    casePayload,
    distributionRows,
    emptyCase,
    expectedText,
    formatScore,
    inboxFilterUrl,
    inboxQualityFilter,
    runProgress,
    runTone,
    scoreDelta,
    scoreTone,
    topicTrend,
    undoMinutesLeft,
} from './quality';
import { RunDialog, TestCaseDialog, TestCasesPart } from './TestCases';

/* Calidad medible (0.18.0): la lógica pura, «Desempeño», «Experiencia», el editor de casos y «Probar antes de publicar». */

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

const TOPIC = 'act_01JQ00000000000000000000AA';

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

function score(patch: Partial<ChatScore> = {}): ChatScore {
    return {
        id: 'acs_1',
        score: 2,
        reason: 'El cliente preguntó dos veces por el envío y no le respondieron el costo.',
        resolution: 'unresolved',
        sentiment: 'negative',
        topic: { id: TOPIC, name: 'Envíos' },
        outcome: null,
        outcome_value: null,
        ai_involved: true,
        low: true,
        flagged_message_id: 'msg_1',
        review_status: 'pending',
        scored_at: '2026-12-05T15:00:00Z',
        conversation: { id: 'cnv_1', contact: 'Laura' },
        flagged: { id: 'msg_1', direction: 'out', text: 'Con gusto, ¿me das tu dirección?', at: '2026-12-05T14:00:00Z' },
        ...patch,
    };
}

function quality(patch: Partial<QualityResponse['overview']> = {}, rest: Partial<QualityResponse> = {}): QualityResponse {
    return {
        overview: {
            days: 30,
            scored: 12,
            average: 3.7,
            previous_average: 3.2,
            previous_scored: 9,
            ai_rate: 0.5,
            team_rate: 0.4,
            unresolved_rate: 0.1,
            negative_rate: 0.2,
            low: 3,
            sales: 2,
            revenue: '180000',
            distribution: { '1': 1, '2': 2, '3': 2, '4': 3, '5': 4 },
            daily: [
                { date: '2026-12-04', average: 3.5, chats: 5 },
                { date: '2026-12-05', average: 3.9, chats: 7 },
            ],
            worst: [score()],
            ...patch,
        },
        topics: [
            { id: TOPIC, name: 'Envíos', chats: 6, previous: 2, change: 4, ai_rate: 0.5, average: 2.8, sales: 1, revenue: '90000' },
            { id: 'act_01JQ00000000000000000000BB', name: 'Precios', chats: 4, previous: 0, change: 4, ai_rate: 0.75, average: 4.2, sales: 0, revenue: '0' },
        ],
        settings: { score_chats: true, test_before_publish: false },
        usage: { month: 12, cap: 2000 },
        ai_available: true,
        can_manage: true,
        ...rest,
    };
}

function run(patch: Partial<TestRun> = {}): TestRun {
    return {
        id: 'atr_1',
        target: 'compare',
        purpose: 'before_publish',
        status: 'done',
        cases_total: 2,
        passed: 3,
        failed: 1,
        errors: 0,
        regressions: 1,
        version_number: 4,
        draft_changes: 1,
        created_at: '2026-12-05T15:00:00Z',
        finished_at: '2026-12-05T15:01:00Z',
        ...patch,
    };
}

function tests(patch: Partial<TestsResponse> = {}): TestsResponse {
    return {
        cases: [
            {
                id: 'atc_1',
                name: 'Envío a Medellín',
                messages: ['¿Envían a Medellín?'],
                criteria: [{ kind: 'must', text: 'Decir el costo del envío' }],
                situation: {},
                expect: { handoff: null, procedure: null, tools: [] },
                status: 'active',
                origin: 'own',
                from_chat: false,
                last_result: 'pass',
                last_run_at: '2026-12-05T15:00:00Z',
                updated_at: '2026-12-05T15:00:00Z',
            },
        ],
        suggestions: [],
        last_run: null,
        settings: { score_chats: true, test_before_publish: true },
        limits: { max_cases: 20, daily_runs: 10, runs_today: 0, max_saved: 50 },
        procedures: [],
        tools: [],
        suggesting: false,
        suggest_result: null,
        ai_available: true,
        can_manage: true,
        ...patch,
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica pura', () => {
    it('cuenta los minutos que quedan para deshacer', () => {
        const now = Date.parse('2026-12-05T15:10:00Z');
        expect(undoMinutesLeft('2026-12-05T15:00:00Z', 15, now)).toBe(5);
        expect(undoMinutesLeft('2026-12-05T14:00:00Z', 15, now)).toBe(0);
    });

    it('limpia el caso antes de guardarlo y dice qué le falta', () => {
        const input: TestCaseInput = { ...emptyCase(), name: '  Envío  ', messages: [' Hola ', ''], criteria: [{ kind: 'must', text: '  ' }], situation: { hours: 'closed', customer: undefined } };
        expect(casePayload(input)).toMatchObject({ name: 'Envío', messages: ['Hola'], criteria: [], situation: { hours: 'closed' } });
        expect(caseProblem(input)).toBe('nothing');
        expect(caseProblem({ ...input, expect: { handoff: true, procedure: null, tools: [] } })).toBeNull();
        expect(caseProblem({ ...input, name: '' })).toBe('name');
        expect(caseProblem({ ...input, messages: [' '] })).toBe('messages');
    });

    it('da el tono y el avance de una corrida', () => {
        expect(runTone(run())).toBe('danger');
        expect(runTone(run({ regressions: 0 }))).toBe('warning');
        expect(runTone(run({ regressions: 0, failed: 0 }))).toBe('success');
        expect(runTone(run({ status: 'running' }))).toBe('neutral');
        expect(runProgress(run({ status: 'running', passed: 1, failed: 1, errors: 0 }))).toBe(0.5);
        expect(runProgress(run({ target: 'draft', cases_total: 0 }))).toBe(0);
    });

    it('pinta las notas con su tono, su formato y su cambio', () => {
        expect([1, 2, 3, 4, 5, null].map(scoreTone)).toEqual(['danger', 'danger', 'warning', 'success', 'success', 'neutral']);
        expect(formatScore(3.66, 'es-CO')).toBe('3,7');
        expect(formatScore(null, 'es-CO')).toBe('—');
        expect(scoreDelta(3.7, 3.2)).toBe(0.5);
        expect(scoreDelta(3.7, null)).toBeNull();
        expect(distributionRows({ '1': 1, '5': 3 }).map((r) => [r.score, r.chats, r.share])).toEqual([
            ['1', 1, 0.25],
            ['2', 0, 0],
            ['3', 0, 0],
            ['4', 0, 0],
            ['5', 3, 0.75],
        ]);
        expect(topicTrend({ chats: 3, previous: 0 })).toBe('new');
        expect(topicTrend({ chats: 3, previous: 1 })).toBe('up');
        expect(topicTrend({ chats: 1, previous: 3 })).toBe('down');
        expect(topicTrend({ chats: 0, previous: 0 })).toBe('same');
    });

    it('lleva de «Desempeño» a la bandeja filtrada y la bandeja lo entiende', () => {
        const url = inboxFilterUrl({ quality: 'low', topic: TOPIC, topicName: 'Envíos' });
        expect(url).toBe(`bandeja?nota=baja&tema=${TOPIC}&tema_nombre=Env%C3%ADos`);
        const filter = inboxQualityFilter(new URLSearchParams(url.split('?')[1]));
        expect(filter).toEqual({ quality: 'low', topic: TOPIC, topicName: 'Envíos' });
        // Un tema que no es un ID público no se manda a la API.
        expect(inboxQualityFilter(new URLSearchParams('tema=1 OR 1=1&nota=alta'))).toEqual({});
        expect(listQuery({ view: 'all', status: 'all', q: '', label: '', intent: '', channel: '', ...filter })).toBe(`?status=all&quality=low&topic=${TOPIC}`);
    });

    it('dice lo esperado de una revisión exacta en palabras', () => {
        const t = (k: string) => i18n.t(k);
        expect(expectedText(true, t)).toBe('Sí');
        expect(expectedText('devoluciones', t)).toBe('devoluciones');
        expect(expectedText({ x: 1 }, t)).toBe('');
    });

    it('suma «Desempeño», «Historial», «Experiencia» y los casos al estudio (desde la 0.32.0, como partes)', () => {
        expect(STUDIO_SECTIONS).not.toContain('calidad');
        expect(TEST_PARTS).toContain('versiones');
        expect(VIEWER_SECTIONS).toEqual(['resumen', 'revisar', 'entrenar', 'conectar']);
        expect(REVIEW_PARTS).toContain('experiencia');
        expect(studioSection(new URLSearchParams('seccion=historial'), STUDIO_SECTIONS)).toBe('probar');
        expect(studioPart(new URLSearchParams('seccion=historial'), TEST_PARTS)).toBe('versiones');
        expect(studioSection(new URLSearchParams('seccion=calidad'), VIEWER_SECTIONS)).toBe('resumen');
        expect(studioPart(new URLSearchParams('seccion=casos'), TEST_PARTS)).toBe('casos');
        expect(studioPart(new URLSearchParams('seccion=probar'), TEST_PARTS)).toBe('chat');
        expect(reviewTotal({ preguntas: 1, orden: 0, reglas: 0, vacios: 0, experiencia: 2 })).toBe(3);
    });
});

describe('«Desempeño»', () => {
    it('muestra las cifras y cada una lleva a sus chats', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.includes('/agent/quality/trends')) return Promise.resolve({ text: 'La nota subió de 3,2 a 3,7.', source: 'ai' });
            if (path.includes('/agent/quality')) return Promise.resolve(quality());
            return Promise.reject(new Error(path));
        });
        render(wrap(<QualitySection onGo={() => undefined} />));
        expect(await screen.findByText('3,7 / 5')).toBeInTheDocument();
        expect(screen.getByText('+0,5')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver estos chats' })).toHaveAttribute('href', '/w/ws_1/bandeja?nota=baja');
        expect(screen.getByRole('link', { name: 'Laura' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1');
        expect(screen.getByRole('link', { name: 'Envíos' })).toHaveAttribute('href', `/w/ws_1/bandeja?tema=${TOPIC}&tema_nombre=Env%C3%ADos`);
        expect(await screen.findByText('La nota subió de 3,2 a 3,7.')).toBeInTheDocument();
    });

    it('sin chats calificados enseña cómo funciona y lo enciende', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(quality({ scored: 0, average: null, worst: [], daily: [] }, { topics: [], settings: { score_chats: false, test_before_publish: false } }));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ settings: { score_chats: true, test_before_publish: false } });
        render(wrap(<QualitySection onGo={() => undefined} />));
        expect(await screen.findByText('Califica tus chats para saber qué mejorar')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Calificar mis chats' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/quality/settings', { score_chats: true }));
    });

    it('sin IA lo dice en una línea: el aviso que manda es el de arriba de la página', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/trends') ? { text: '', source: 'empty' } : quality({}, { ai_available: false })));
        render(wrap(<QualitySection onGo={() => undefined} />));
        expect(await screen.findByText(/no se están calificando/)).toBeInTheDocument();
        expect(screen.queryByRole('status')).toBeNull();
        expect(screen.getByText('3,7 / 5')).toBeInTheDocument();
    });
});

describe('«Experiencia»', () => {
    it('enseña una regla desde un chat que salió mal y lo marca como revisado', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ items: [score()], counts: { pending: 1 } });
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) => Promise.resolve(path.includes('/review') ? { id: 'acs_1', review_status: 'taught' } : { data: { id: 'agl_1' } }));
        render(wrap(<ExperiencePart />));
        expect(await screen.findByText('Con gusto, ¿me das tu dirección?')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Enseñar una regla' }));
        await userEvent.type(screen.getByLabelText('La regla para la próxima vez'), 'Di el costo del envío antes de pedir la dirección.');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar la regla' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/quality/scores/acs_1/review', { action: 'taught' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/lessons', { lesson: 'Di el costo del envío antes de pedir la dirección.' });
    });

    it('sin chats con nota baja lo celebra', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ items: [], counts: { pending: 0 } });
        render(wrap(<ExperiencePart />));
        expect(await screen.findByText('Ningún chat salió mal')).toBeInTheDocument();
    });
});

describe('casos de prueba', () => {
    const buttons = () => screen.getAllByRole('button').map((b) => b.textContent);

    it('sin casos solo ofrece crear el primero: nada apagado ni ajustes que todavía no sirven', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(tests({ cases: [], last_run: null, ai_available: false }));
        render(wrap(<TestCasesPart />));
        expect(await screen.findByText('Asegúrate de que el agente sigue respondiendo bien')).toBeInTheDocument();
        expect(buttons()).toEqual(['Nuevo caso']);
        expect(screen.queryByRole('switch')).toBeNull();
        expect(screen.queryByRole('status')).toBeNull();
    });

    it('sin casos y con IA también puede sugerirlos', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(tests({ cases: [], last_run: null }));
        render(wrap(<TestCasesPart />));
        await screen.findByText('Asegúrate de que el agente sigue respondiendo bien');
        expect(buttons()).toEqual(['Nuevo caso', 'Sugerir casos']);
    });

    it('con casos y sin IA dice en una línea que no se pueden correr, sin botones apagados', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(tests({ ai_available: false }));
        render(wrap(<TestCasesPart />));
        expect(await screen.findByText(/Sin IA no se pueden correr/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Nuevo caso' })).toBeEnabled();
        expect(screen.queryByRole('button', { name: /Correr|Comparar|Sugerir/ })).toBeNull();
        expect(screen.queryByRole('status')).toBeNull();
    });

    it('no guarda un caso que no revisa nada y guarda el limpio', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ case: tests().cases[0] });
        render(wrap(<TestCaseDialog open onOpenChange={() => undefined} initial={emptyCase()} />));
        await userEvent.type(screen.getByLabelText('Nombre'), 'Envío a Medellín');
        await userEvent.type(screen.getByLabelText('Mensaje 1'), '¿Envían a Medellín?');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar caso' }));
        expect(await screen.findByText('Agrega al menos una frase de «debe» o «no debe», o algo exacto que revisar.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        await userEvent.type(screen.getByLabelText('Frase 1'), 'Decir el costo');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar caso' }));
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/tests', expect.objectContaining({ name: 'Envío a Medellín', messages: ['¿Envían a Medellín?'], criteria: [{ kind: 'must', text: 'Decir el costo' }] })),
        );
    });

    it('con más casos que el tope, el botón y el resultado dicen cuántos corren de verdad (0.78.0)', async () => {
        const many = tests({
            cases: ['a', 'b', 'c'].flatMap((id) => tests().cases.slice(0, 1).map((one) => ({ ...one, id: `atc_${id}`, name: `Caso ${id}` }))),
            limits: { ...tests().limits, max_cases: 2 },
            settings: { score_chats: true, test_before_publish: false },
        });
        const detail: RunDetail = { run: run({ regressions: 0, failed: 0, errors: 0, cases_total: 2 }), cases: [] };
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/runs/') ? detail : many));
        vi.spyOn(api, 'post').mockResolvedValue({ run: run({ status: 'queued' }) });
        render(wrap(<TestCasesPart />));
        expect(await screen.findByRole('button', { name: 'Correr 2 de 3 casos' })).toBeInTheDocument();
        cleanup();
        render(wrap(<PublishBar draft={{ pending: 1, updated_at: '2026-12-05T14:00:00Z', published_at: null, version: 4 }} dirty={false} />));
        await userEvent.click(await screen.findByRole('button', { name: 'Correr 2 de 3 casos' }));
        expect(await screen.findByText(/Se probaron 2 de 3 casos/)).toBeInTheDocument();
    });

    it('el resultado de un caso dice qué le preguntaría al equipo (0.87.0) y qué le pediría permiso para hacer (0.90.0)', async () => {
        const transcript = [{ role: 'user', content: '¿Reciben mascotas?' }, { role: 'assistant', content: 'Déjame confirmarlo con el equipo.', status: 'suggested', asks: ['¿Reciben mascotas en el hotel?'], wants: ['Reservar: Ana, el viernes'] }];
        const result = { target: 'draft', status: 'fail', error: null, transcript, verdicts: [], checks: [], summary: {} };
        vi.spyOn(api, 'get').mockResolvedValue({ run: run({ status: 'done', failed: 1 }), cases: [{ case: { id: 'atc_1', name: 'Mascotas' }, regression: false, results: { draft: result } }] });
        render(wrap(<RunDialog runId="atr_1" onOpenChange={() => undefined} />));
        expect(await screen.findByText('Aquí le preguntaría a tu equipo: ¿Reciben mascotas en el hotel?')).toBeInTheDocument();
        expect(screen.getByText('Aquí le pediría permiso a tu equipo: Reservar: Ana, el viernes')).toBeInTheDocument();
    });

    it('con «Probar siempre antes de publicar», publicar corre los casos y avisa lo que dejó de funcionar', async () => {
        const detail: RunDetail = {
            run: run(),
            cases: [
                {
                    case: { id: 'atc_1', name: 'Envío a Medellín' },
                    regression: true,
                    results: {
                        published: { target: 'published', status: 'pass', error: null, transcript: [{ role: 'assistant', content: 'El envío vale 12.000.' }], verdicts: [], checks: [], summary: {} },
                        draft: { target: 'draft', status: 'fail', error: null, transcript: [{ role: 'assistant', content: '¿Me das tu dirección?' }], verdicts: [{ kind: 'must', text: 'Decir el costo', pass: false, reason: 'No dijo el costo.' }], checks: [], summary: {} },
                    },
                },
            ],
        };
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/runs/') ? detail : tests()));
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) =>
            Promise.resolve(path.endsWith('/agent/tests/run') ? { run: run({ status: 'queued' }) } : { version: { id: 'agv_1', number: 5, published_at: '2026-12-05T15:00:00Z', changes: 1 }, draft: { pending: 0 } }),
        );
        render(wrap(<PublishBar draft={{ pending: 1, updated_at: '2026-12-05T14:00:00Z', published_at: null, version: 4 }} dirty={false} />));
        await userEvent.click(await screen.findByRole('button', { name: 'Probar y publicar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/tests/run', { target: 'compare', purpose: 'before_publish' }));
        expect(await screen.findByText('1 caso que pasaba con lo publicado falla con el borrador. Revísalo antes de publicar.')).toBeInTheDocument();
        expect(screen.getByText('No dijo el costo.')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Publicar de todos modos' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/config/publish'));
    });
});
