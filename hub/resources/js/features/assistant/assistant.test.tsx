import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { CommandPalette } from '@/components/layout/CommandPalette';
import { Sidebar } from '@/components/layout/Sidebar';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import texts from '@/locales/es-CO/assistant.json';
import { useUi } from '@/stores/ui';
import type { BriefPoint } from '@/features/brief/types';
import { AssistantPanel } from './AssistantPanel';
import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { SUGGESTION_KEYS, historyFor, pageFromPath, useAssistant } from './model';
import { SECTIONS } from '@/components/layout/nav';
import { ASSISTANT_PAGES, pagePath } from './pages';
import { suggestionKey } from './suggestions';

const workspace = {
    id: 'ws_1',
    name: 'Café del Eje',
    slug: 'cafe',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'viewAssignedContacts', 'viewAllContacts', 'useAi'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Laura', email: 'laura@cafe.test', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: true },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: React.ReactNode, path = '/w/ws_1/contactos/ct_01J000000000000000000000AB', ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[path]}>
                    <WorkspaceContext.Provider value={{ workspace: ws, me: { ...me, workspaces: [ws] } }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>
    );
}

function answer(patch: Record<string, unknown> = {}) {
    return {
        id: 'adq_01J000000000000000000000AA',
        question: '¿Qué le ofrezco?',
        answer: 'Lleva 4 pedidos: ofrécele tu programa de puntos.',
        status: 'answered',
        query: null,
        result: null,
        source: 'ai',
        saved_as: null,
        context: 'contact',
        actions: [{ kind: 'page', prompt: null, page: 'campaigns' }],
        fallback_reason: null,
        created_at: null,
        ...patch,
    };
}

function json(body: unknown, status = 201) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

const point = (key: string, patch: Partial<BriefPoint> = {}): BriefPoint => ({
    key,
    group: 'insights',
    urgency: 'gain',
    title: `Punto ${key}`,
    why: `Por qué ${key}`,
    action: `Arreglar ${key}`,
    fix: { kind: 'campaign', to: `hallazgos/${key}` },
    dismissible: true,
    seen: false,
    requested_by: null,
    ...patch,
});

/** Lo de hoy por un lado y lo que responde el asistente, en orden, por el otro; `calls`, lo que se pidió. */
function server(answers: Response[] = [], today: { points: BriefPoint[]; more: BriefPoint[] } | 'fails' = { points: [], more: [] }) {
    const calls: { method: string; url: string; body: unknown }[] = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            calls.push({ method: init?.method ?? 'GET', url, body: typeof init?.body === 'string' ? JSON.parse(init.body) : undefined });
            if (url.endsWith('/home/brief/seen')) return Promise.resolve(new Response(null, { status: 204 }));
            if (url.endsWith('/home/brief')) return Promise.resolve(today === 'fails' ? json({ message: 'Error' }, 500) : json(today, 200));
            return Promise.resolve(answers.shift() ?? json({ message: 'Error' }, 500));
        }),
    );
    return calls;
}
const asked = (calls: { url: string; body: unknown }[]) => calls.filter((c) => c.url.endsWith('/ai/assistant')).map((c) => c.body as { page: unknown; question: string; history: { question: string; answer: string }[] });

beforeEach(() => {
    void i18n.changeLanguage('es-CO');
    document.cookie = 'XSRF-TOKEN=prueba';
    useAssistant.setState({ open: false, pending: null });
    useUi.setState({ sidebarCollapsed: false, commandOpen: false });
    if (!('ResizeObserver' in globalThis)) {
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );
    }
    Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('Pregúntale a la IA: lógica', () => {
    it('sabe de qué pantalla se habla por la URL', () => {
        const base = '/w/ws_1';
        expect(pageFromPath('/w/ws_1', base)).toEqual({ kind: 'home', id: null });
        expect(pageFromPath('/w/ws_1/contactos/ct_01J000000000000000000000AB', base)).toEqual({ kind: 'contact', id: 'ct_01J000000000000000000000AB' });
        expect(pageFromPath('/w/ws_1/segmentos/sg_01J000000000000000000000AB/editar', base)).toEqual({ kind: 'segment', id: 'sg_01J000000000000000000000AB' });
        expect(pageFromPath('/w/ws_1/bandeja/cnv_01J000000000000000000000AB', base)).toEqual({ kind: 'conversation', id: 'cnv_01J000000000000000000000AB' });
        expect(pageFromPath('/w/ws_1/campanas/nueva', base)).toEqual({ kind: 'other', id: null });
        expect(pageFromPath('/w/ws_1/leads', base).kind).toBe('leads');
        expect(pageFromPath('/w/ws_1/analitica/ventas', base).kind).toBe('results');
    });

    it('manda solo lo último de la conversación con respuesta', () => {
        const turns = [
            { question: 'a', answer: 'uno', status: 'answered' },
            { question: 'b', answer: null, status: 'failed' },
            { question: 'c', answer: 'dos', status: 'answered' },
            { question: 'd', answer: 'tres', status: 'answered' },
            { question: 'e', answer: 'cuatro', status: 'answered' },
        ];
        expect(historyFor(turns).map((h) => h.question)).toEqual(['c', 'd', 'e']);
        // Los pasos propuestos viajan con su respuesta: el seguimiento («¿y el segundo?») se entiende.
        expect(historyFor([{ question: 'como inicio?', answer: 'Conecta tu web.', status: 'answered', steps: [{ text: 'Conecta tu web.' }, { text: 'Conecta WhatsApp.' }] }])[0]?.answer).toBe(
            'Conecta tu web.\n- Conecta tu web.\n- Conecta WhatsApp.',
        );
    });

    it('cada pantalla a la que lleva un paso existe en el router (la lista la comparte el hub)', () => {
        const features = resolve(__dirname, '..');
        const declared = new Set<string>();
        for (const dir of readdirSync(features)) {
            let code: string;
            try {
                code = readFileSync(join(features, dir, 'routes.tsx'), 'utf8');
            } catch {
                continue;
            }
            for (const m of code.matchAll(/path:\s*'([^']+)'/g)) declared.add(m[1] ?? '');
        }
        // Las de pantalla completa (bienvenida, asistente de configuración) y algunas sueltas (equipo) están en el router de la app.
        for (const m of readFileSync(resolve(features, '..', 'app', 'router.tsx'), 'utf8').matchAll(/path:\s*'(?:\/w\/:workspaceId\/)?([^'/][^']*)'/g)) declared.add(m[1] ?? '');
        const patterns = [...declared].filter((p) => /^[a-z]/.test(p)).map((p) => new RegExp(`^${p.replace(/:[A-Za-z]+/g, '[^/]+')}$`));
        for (const [key, path] of Object.entries(ASSISTANT_PAGES)) {
            const pathname = (path.split('?')[0] ?? '').replace('{ref}', 'abandoned_cart');
            const exists = pathname === '' || patterns.some((re) => re.test(pathname));
            expect(exists, `la pantalla «${key}» (${path}) no existe en el router`).toBe(true);
        }
        expect(pagePath('connections_web')).toBe('conexiones?tarjeta=web');
        expect(pagePath('strategy')).toBeNull();
        expect(pagePath('no_existe')).toBeNull();
    });

    // Una pantalla nueva del menú sin esto dejaba al asistente sin saber que existe (0.78.0).
    it('cada pantalla del menú está en la lista y en lo que sabe el asistente', () => {
        const knowledge = readFileSync(resolve(__dirname, '../../../assistant/knowledge.md'), 'utf8');
        // El menú lleva a la portada de «Tus datos con IA»; el asistente, directo a la pregunta.
        const alias: Record<string, string> = { inteligencia: 'inteligencia/preguntale' };
        const byPath = new Map(Object.entries(ASSISTANT_PAGES).map(([key, path]) => [path, key]));
        // Plataforma es solo del equipo que administra la instalación.
        const menu = SECTIONS.filter((s) => s.key !== 'platform').flatMap((s) => (s.items.length > 0 ? s.items.map((i) => i.to) : [s.to]));
        expect(menu.length).toBeGreaterThan(30);
        for (const to of menu) {
            const key = byPath.get(alias[to] ?? to);
            expect(key, `falta «${to}» en resources/assistant/pages.json`).toBeTypeOf('string');
            expect(knowledge.includes(`[${key}]`), `falta explicar [${key}] en resources/assistant/knowledge.md`).toBe(true);
        }
    });

    it('tiene texto para cada pantalla, cada pregunta sugerida y cada destino', () => {
        const a = texts.assistant as unknown as {
            context: Record<string, string>;
            suggestions: Record<string, Record<string, string>>;
            suggestionsServices: Record<string, Record<string, string>>;
            pages: Record<string, string>;
        };
        for (const [kind, keys] of Object.entries(SUGGESTION_KEYS)) {
            expect(a.context[kind]).toBeTypeOf('string');
            for (const key of keys) {
                expect(a.suggestions[kind]?.[key]).toBeTypeOf('string');
                // Sin tienda: las mismas preguntas, sin ventas ni productos.
                expect(a.suggestionsServices[kind]?.[key]).toBeTypeOf('string');
                expect(a.suggestionsServices[kind]?.[key]).not.toMatch(/product|vend|compr/i);
            }
        }
        expect(suggestionKey('other', 'best', true)).toBe('assistant.suggestions.other.best');
        expect(suggestionKey('other', 'best', false)).toBe('assistant.suggestionsServices.other.best');
        for (const page of Object.keys(ASSISTANT_PAGES)) expect(a.pages[page]).toBeTypeOf('string');
        expect(pagePath('agent_help_page')).toBe('bandeja/agente?seccion=conocimiento&parte=ayuda');
    });
});

describe('Pregúntale a la IA: pantalla', () => {
    it('sugiere preguntas de la pantalla, manda la pantalla y la conversación, y ofrece el paso como enlace', async () => {
        const calls = server([json(answer()), json(answer({ answer: 'Sí, está activo.', actions: [] }))]);
        useAssistant.setState({ open: true });
        render(wrap(<AssistantPanel />));

        expect(screen.getByText(/Estás viendo un cliente/)).toBeTruthy();
        fireEvent.click(await screen.findByRole('button', { name: /Qué le ofrezco a este cliente/ }));
        await waitFor(() => expect(screen.getByText('Lleva 4 pedidos: ofrécele tu programa de puntos.')).toBeTruthy());
        expect(asked(calls)[0]).toMatchObject({ page: { kind: 'contact', id: 'ct_01J000000000000000000000AB' }, history: [] });
        expect(screen.getByRole('link', { name: /Ir a Campañas/ }).getAttribute('href')).toBe('/w/ws_1/campanas');

        // La segunda pregunta lleva la primera como conversación.
        fireEvent.change(screen.getByLabelText('Tu pregunta'), { target: { value: '¿Y sigue activo?' } });
        fireEvent.keyDown(screen.getByLabelText('Tu pregunta'), { key: 'Enter' });
        await waitFor(() => expect(screen.getByText('Sí, está activo.')).toBeTruthy());
        expect(asked(calls)[1]?.history.map((h) => h.question)).toEqual(['¿Qué le ofrezco a este cliente?']);
    });

    it('abre con lo de hoy que la persona no ha visto, con sus botones, y no lo repite al volver a abrirlo (0.89.0)', async () => {
        const calls = server([], {
            points: [
                point('payments_review', { group: 'money', urgency: 'losing', title: '2 pagos por revisar', action: 'Ver los pagos', fix: { kind: 'link', to: 'cobros?estado=revisar' } }),
                point('insight:ins_1', { title: '49 clientes valiosos llevan más de lo normal sin comprar', action: 'Dejar lista la campaña' }),
                point('c', { seen: true }),
            ],
            more: [point('d'), point('e')],
        });
        act(() => useAssistant.getState().ask());
        render(wrap(<AssistantPanel />));

        const list = await screen.findByRole('list', { name: 'Para hoy' });
        expect(within(list).getAllByRole('link').map((l) => [l.textContent, l.getAttribute('href')])).toEqual([
            ['Ver los pagos', '/w/ws_1/cobros?estado=revisar'],
            ['Dejar lista la campaña', '/w/ws_1?punto=insight%3Ains_1'],
        ]);
        expect(screen.getByRole('link', { name: 'Ver los otros 2' })).toHaveAttribute('href', '/w/ws_1#para-hoy');
        // Las preguntas de esa pantalla siguen ahí, debajo.
        expect(screen.getByRole('button', { name: /Qué le ofrezco a este cliente/ })).toBeInTheDocument();
        await waitFor(() => expect(calls.find((c) => c.url.endsWith('/home/brief/seen'))?.body).toEqual({ keys: ['payments_review', 'insight:ins_1'] }));

        // Con un arreglo abierto, el panel no estorba.
        fireEvent.click(within(list).getByRole('link', { name: 'Dejar lista la campaña' }));
        expect(useAssistant.getState().open).toBe(false);
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        act(() => useAssistant.getState().ask());
        expect(await screen.findByRole('button', { name: /Cómo me fue esta semana/ })).toBeInTheDocument();
        expect(screen.queryByRole('list', { name: 'Para hoy' })).toBeNull();
        expect(calls.filter((c) => c.url.endsWith('/home/brief/seen'))).toHaveLength(1);
    });

    it('lo de hoy no estorba: lo ya visto no se repite, si falla quedan las preguntas y quien ya escribió la suya va directo a la respuesta', async () => {
        let calls = server([], { points: [point('a', { seen: true })], more: [point('b')] });
        useAssistant.setState({ open: true });
        render(wrap(<AssistantPanel />));
        expect(await screen.findByRole('button', { name: /Qué le ofrezco a este cliente/ })).toBeInTheDocument();
        expect(screen.queryByText('Punto a')).toBeNull();
        expect(calls.some((c) => c.method === 'POST')).toBe(false);
        cleanup();

        server([], 'fails');
        render(wrap(<AssistantPanel />));
        expect(await screen.findByRole('button', { name: /Qué le ofrezco a este cliente/ })).toBeInTheDocument();
        cleanup();

        calls = server([json(answer({ answer: 'Vendiste más.' }))], { points: [point('a')], more: [] });
        useAssistant.setState({ open: true, pending: '¿Cómo voy?' });
        render(wrap(<AssistantPanel />));
        expect(await screen.findByText('Vendiste más.')).toBeInTheDocument();
        expect(calls.map((c) => c.url.split('/ws_1/')[1])).toEqual(['ai/assistant']);
    });

    it('«¿Qué hago hoy?» responde la misma lista: qué pasa, por qué importa y el botón que lo arregla (0.89.0)', async () => {
        const steps = [
            { text: 'Tu WhatsApp está desconectado', why: 'Nadie recibe respuesta.', action: 'Arreglarlo', page: null, ref: null, path: 'canales' },
            { text: '49 clientes valiosos llevan más de lo normal sin comprar', why: 'Han comprado $95.981.800 en total.', action: 'Dejar lista la campaña', page: null, ref: null, path: '?punto=insight%3Ains_1' },
            { text: 'La IA está apagada', why: 'La enciende quien administra la plataforma.', action: 'Arreglarlo', page: null, ref: null, path: null },
        ];
        server([json(answer({ source: 'today', answer: 'Esto es lo de hoy.', steps, actions: [] }))]);
        useAssistant.setState({ open: true, pending: '¿Qué hago hoy?' });
        render(wrap(<AssistantPanel />, '/w/ws_1'));

        expect(await screen.findByText('Esto es lo de hoy.')).toBeInTheDocument();
        const rows = within(screen.getByRole('list', { name: 'Para hoy' })).getAllByRole('listitem');
        expect(rows.map((r) => within(r).queryByRole('link')?.getAttribute('href') ?? null)).toEqual(['/w/ws_1/canales', '/w/ws_1?punto=insight%3Ains_1', null]);
        expect(within(rows[1] as HTMLElement).getByText('Han comprado $95.981.800 en total.')).toBeInTheDocument();
        // El botón dice lo que hace; el lector de pantalla, además, de qué punto es.
        expect(screen.getByRole('link', { name: 'Dejar lista la campaña' })).toHaveAccessibleDescription('49 clientes valiosos llevan más de lo normal sin comprar');
        // Sale de los datos del negocio, no de la IA: no lleva etiqueta.
        for (const label of [i18n.t('intelligence.source.ai'), i18n.t('intelligence.source.fallback')]) expect(screen.queryByText(label)).toBeNull();
        fireEvent.click(screen.getByRole('link', { name: 'Dejar lista la campaña' }));
        expect(useAssistant.getState().open).toBe(false);
    });

    it('en el Inicio, la primera pregunta sugerida es qué hacer hoy', async () => {
        server();
        useAssistant.setState({ open: true });
        render(wrap(<AssistantPanel />, '/w/ws_1'));
        await screen.findByRole('button', { name: '¿Qué hago hoy?' });
        expect(SUGGESTION_KEYS.home[0]).toBe('today');
        for (const group of [texts.assistant.suggestions, texts.assistant.suggestionsServices]) expect(group.home.today).toBe('¿Qué hago hoy?');
    });

    it('muestra los pasos con su enlace y los manda en la conversación', async () => {
        const steps = [
            { text: 'Conecta tu web con el plugin.', page: 'connections_web', ref: null, path: 'conexiones?tarjeta=web' },
            { text: 'Prende la recuperación de carritos.', page: 'strategy', ref: 'abandoned_cart', path: 'estrategias/abandoned_cart' },
            { text: 'Revisa tu plan.', page: null, ref: null, path: null },
        ];
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(json(answer({ answer: 'Empieza por conectar tu web.', actions: [], steps })))
            .mockResolvedValueOnce(json(answer({ answer: 'Listo.', actions: [] })));
        vi.stubGlobal('fetch', fetchMock);
        useAssistant.setState({ open: true, pending: 'como inicio?' });
        render(wrap(<AssistantPanel />, '/w/ws_1/resultados'));

        await waitFor(() => expect(screen.getByText('Empieza por conectar tu web.')).toBeTruthy());
        expect(screen.getByRole('link', { name: /Conecta tu web con el plugin/ }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=web');
        expect(screen.getByRole('link', { name: /Prende la recuperación de carritos/ }).getAttribute('href')).toBe('/w/ws_1/estrategias/abandoned_cart');
        // Un paso sin pantalla se lee, pero no es un enlace.
        expect(screen.getByText('Revisa tu plan.').closest('a')).toBeNull();

        fireEvent.change(screen.getByLabelText('Tu pregunta'), { target: { value: 'ok pero quiero conectar un nuevo sitio' } });
        fireEvent.keyDown(screen.getByLabelText('Tu pregunta'), { key: 'Enter' });
        await waitFor(() => expect(screen.getByText('Listo.')).toBeTruthy());
        const second = JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string) as { history: { answer: string }[] };
        expect(second.history[0]?.answer).toContain('- Conecta tu web con el plugin.');
    });

    it('si la IA no respondió lo dice y deja volver a preguntar; un error de red también', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(json(answer({ status: 'failed', answer: 'La IA no respondió esta vez.', fallback_reason: 'provider', retryable: true, actions: [] })))
            .mockResolvedValueOnce(json(answer({ answer: 'Ahora sí: conecta tu web.', actions: [] })))
            .mockResolvedValueOnce(json({ message: 'Error del servidor' }, 500))
            .mockResolvedValueOnce(json(answer({ answer: 'Respuesta después del error.', actions: [] })));
        vi.stubGlobal('fetch', fetchMock);
        useAssistant.setState({ open: true, pending: 'como inicio?' });
        render(wrap(<AssistantPanel />, '/w/ws_1'));

        await waitFor(() => expect(screen.getByText('La IA no respondió esta vez.')).toBeTruthy());
        expect(screen.getByText('No pude responder esta vez')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: /Volver a preguntar/ }));
        await waitFor(() => expect(screen.getByText('Ahora sí: conecta tu web.')).toBeTruthy());
        expect(screen.queryByText('La IA no respondió esta vez.')).toBeNull();
        const again = JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string) as { question: string };
        expect(again.question).toBe('como inicio?');

        fireEvent.change(screen.getByLabelText('Tu pregunta'), { target: { value: '¿y luego?' } });
        fireEvent.keyDown(screen.getByLabelText('Tu pregunta'), { key: 'Enter' });
        await waitFor(() => expect(screen.getByRole('button', { name: /Volver a preguntar/ })).toBeTruthy());
        fireEvent.click(screen.getByRole('button', { name: /Volver a preguntar/ }));
        await waitFor(() => expect(screen.getByText('Respuesta después del error.')).toBeTruthy());

        // Un rechazo no ofrece reintentar: hay que preguntarlo de otra forma.
        cleanup();
        vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(json(answer({ status: 'failed', answer: 'Pregúntalo de otra forma.', fallback_reason: 'refusal', retryable: false, actions: [] }))));
        useAssistant.setState({ open: true, pending: 'algo raro' });
        render(wrap(<AssistantPanel />, '/w/ws_1'));
        await waitFor(() => expect(screen.getByText('Pregúntalo de otra forma.')).toBeTruthy());
        expect(screen.queryByRole('button', { name: /Volver a preguntar/ })).toBeNull();
    });

    it('mientras piensa dice que sigue trabajando si tarda', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        try {
            vi.stubGlobal('fetch', vi.fn().mockReturnValue(new Promise(() => {})));
            useAssistant.setState({ open: true, pending: '¿Cuánto vendí?' });
            render(wrap(<AssistantPanel />, '/w/ws_1'));
            await waitFor(() => expect(screen.getByText('Pensando…')).toBeTruthy());
            act(() => {
                vi.advanceTimersByTime(9000);
            });
            expect(screen.getByText(/Sigo pensando/)).toBeTruthy();
            act(() => {
                vi.advanceTimersByTime(35000);
            });
            expect(screen.getByText(/tardando más de lo normal/)).toBeTruthy();
        } finally {
            vi.useRealTimers();
        }
    });

    it('con la IA apagada lleva al administrador de la plataforma a encenderla', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(json(answer({ status: 'failed', answer: 'La IA está apagada.', fallback_reason: 'disabled', actions: [] }))));
        useAssistant.setState({ open: true, pending: '¿Cómo voy?' });
        render(wrap(<AssistantPanel />, '/w/ws_1'));
        await waitFor(() => expect(screen.getByText('La IA está apagada', { selector: '*' })).toBeTruthy());
        expect(screen.getByRole('link', { name: /Encender la IA/ }).getAttribute('href')).toBe('/w/ws_1/plataforma?pestana=ajustes&seccion=ai');
    });

    it('la barra lateral y ⌘K abren el asistente, solo para quien usa la IA', () => {
        render(wrap(<Sidebar />, '/w/ws_1'));
        fireEvent.click(screen.getByRole('button', { name: /Pregúntale a la IA/ }));
        expect(useAssistant.getState().open).toBe(true);
        cleanup();

        useAssistant.setState({ open: false, pending: null });
        useUi.setState({ commandOpen: true });
        render(wrap(<CommandPalette />, '/w/ws_1'));
        fireEvent.change(screen.getByRole('combobox'), { target: { value: 'ventas de ayer' } });
        act(() => {
            fireEvent.click(screen.getByText('Preguntar a la IA: «ventas de ayer»'));
        });
        expect(useAssistant.getState()).toMatchObject({ open: true, pending: 'ventas de ayer' });
        cleanup();

        const noAi = { ...workspace, abilities: ['viewWorkspace', 'viewDashboards'] } as unknown as Workspace;
        render(wrap(<Sidebar />, '/w/ws_1', noAi));
        expect(screen.queryByRole('button', { name: /Pregúntale a la IA/ })).toBeNull();
    });
});
