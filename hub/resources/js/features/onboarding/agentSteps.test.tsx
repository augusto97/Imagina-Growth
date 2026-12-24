import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { Toaster } from '@/components/ui/toaster';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { LIVE_POLL_MS, livePollMs } from './api';
import { AgentStep } from './steps/AgentStep';
import { TryStep } from './steps/TryStep';
import type { AgentLearn, AgentStepDraft, Onboarding, OnboardingStep } from './types';

/* «Tu agente aprende» y «Pruébalo y elige cómo atiende» (0.15.0, docs/diseno/enfoque-v3.md §5). */

// jsdom no desplaza: el chat de práctica baja a la última respuesta con scrollIntoView.
Element.prototype.scrollIntoView = vi.fn();

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const workspace = {
    id: 'ws_1',
    name: 'Tienda Café',
    slug: 'cafe',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageWorkspace', 'useInbox', 'manageInbox'],
    requires_two_factor: false,
    business_type: 'store',
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Ana Gómez', email: 'ana@cafe.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function onboarding(agent: Partial<Extract<OnboardingStep, { key: 'agent' }>> = {}, tryStep: Partial<Extract<OnboardingStep, { key: 'try' }>> = {}): Onboarding {
    return {
        status: 'in_progress',
        business_type: 'store',
        suggested_business_type: 'store',
        vertical: 'store',
        suggested_vertical: 'store',
        verticals: [],
        current_step: 'agent',
        steps: [
            { key: 'business', done: true },
            { key: 'connect', done: true, site_id: 'st_1', pending: false, history: { done: true, status: 'completed', progress: 1, site_id: 'st_1' }, learned: null },
            { key: 'channels', done: true, channels: { whatsapp: 'active', email: null } },
            {
                key: 'agent',
                done: false,
                available: true,
                ai: true,
                templates: [
                    { key: 'seller', name: 'Vendedor', description: 'Responde y cierra ventas.', instructions: '', recommended: true },
                    { key: 'support', name: 'Atención', description: 'Resuelve dudas.', instructions: '', recommended: false },
                ],
                profile_filled: 0,
                faqs: 0,
                learn: 'idle',
                has_site: true,
                ...agent,
            },
            {
                key: 'try',
                done: false,
                available: true,
                ai: true,
                agent: { enabled: false, mode: 'off', when: 'always' },
                practice: ['¿Qué medios de pago reciben?', '¿Hacen envíos a mi ciudad?'],
                channel_connected: true,
                whatsapp_number: '573001234567',
                ...tryStep,
            },
            { key: 'strategies', done: false, active: [] },
            { key: 'done', done: false },
        ],
        progress: { completed: 3, total: 6 },
        welcome_seen: true,
        skipped_at: null,
        completed_at: null,
        workspace: { name: 'Tienda Café', country: 'CO', currency: 'COP', timezone: 'America/Bogota' },
        recommended: [],
        timeline: [],
    };
}

function json(body: unknown, status = 200) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function server(state: Onboarding, learn: AgentLearn, saved: { draft: AgentStepDraft | null } = { draft: null }) {
    const calls: { url: string; method: string; body?: unknown }[] = [];
    let current = learn;
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            calls.push({ url, method, body: typeof init?.body === 'string' ? JSON.parse(init.body) : undefined });
            if (url.includes('csrf-cookie')) return Promise.resolve(new Response(null, { status: 204 }));
            if (url.includes('/onboarding/agent/learn')) {
                if (method === 'POST') current = { status: 'running', started_at: '2026-12-06T14:00:00Z' };
                return Promise.resolve(json({ learn: current }, method === 'POST' ? 202 : 200));
            }
            if (url.includes('/onboarding/agent/draft')) {
                if (method === 'GET') return Promise.resolve(json({ draft: saved.draft }));
                saved.draft = JSON.parse(init?.body as string) as AgentStepDraft;
                return Promise.resolve(new Response(null, { status: 204 }));
            }
            if (url.includes('/onboarding/agent/apply')) {
                return Promise.resolve(json({ result: { template: 'seller', profile: 2, faqs: 1, questions: 1, skipped_faqs: 0 }, onboarding: state }));
            }
            if (url.includes('/onboarding/agent/start')) {
                return Promise.resolve(json({ agent: { enabled: true, mode: 'auto', when: 'no_reply' }, onboarding: state }));
            }
            if (url.includes('/agent/knowledge')) {
                return Promise.resolve(
                    json({
                        profile: { scope: null, sections: { hours: 'Lunes a sábado de 9 a 7' }, words: 5, max_words: 2000 },
                        sources: [],
                        usage: { sources: 0, words: 5, max_sources: 50, max_words: 20000 },
                        gaps_open: 0,
                        limits: { file_mb: 10, file_types: [], web_import_pages: 20, profile_words: 2000 },
                        site_url: null,
                        can_manage: true,
                    }),
                );
            }
            if (url.includes('/agent/sandbox')) {
                return Promise.resolve(json({ id: 'trn_1', status: 'replied', reply: 'Recibimos tarjeta, PSE y Nequi.', handoff_reason: null, flagged: false, tool_calls: [], validation: {} }));
            }
            if (url.includes('/review') || url.includes('/teach')) return Promise.resolve(json({ id: 'trn_1', review_status: 'ok' }));
            return Promise.resolve(json({}));
        }),
    );
    return calls;
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/configurar']}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    {node}
                    <Toaster />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

describe('Tu agente aprende', () => {
    it('propone la ficha y las preguntas frecuentes, y guarda solo lo aprobado', async () => {
        const state = onboarding();
        const calls = server(state, {
            status: 'ready',
            profile: { about: 'Tostadores de café de especialidad en Manizales.', offer: 'Café en grano y molido desde $38.000.' },
            faqs: [
                { question: '¿Hacen envíos?', answer: 'Sí, a todo el país.', source: 'web' },
                { question: '¿Venden al por mayor?', answer: 'Sí, desde 10 kilos.', source: 'chats' },
            ],
            questions: [
                { text: '¿Qué medios de pago recibes?', key: 'payment_methods' },
                { text: '¿Tienen descafeinado?', key: null },
            ],
            sources: { pages: 8, chats: 25 },
        });
        const onNext = vi.fn();
        render(wrap(<AgentStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={onNext} busy={false} />));

        // Paso 4 de 6, con la plantilla recomendada ya elegida y lo que leyó.
        expect(screen.getByText('Paso 4 de 6')).toBeTruthy();
        expect(screen.getByRole<HTMLInputElement>('radio', { name: /Vendedor/ }).checked).toBe(true);
        expect(await screen.findByText(/Leyó 8 páginas y 25 conversaciones/)).toBeTruthy();
        // La propuesta llena los temas vacíos; lo que ya sabía se conserva.
        await waitFor(() => expect(screen.getByLabelText<HTMLTextAreaElement>(/Qué hace tu negocio/).value).toBe('Tostadores de café de especialidad en Manizales.'));
        expect(screen.getByLabelText<HTMLTextAreaElement>(/Horario de atención/).value).toBe('Lunes a sábado de 9 a 7');

        // Desmarca una pregunta frecuente y responde lo que no sabía.
        await userEvent.click(screen.getByRole('checkbox', { name: /¿Venden al por mayor\?/ }));
        await userEvent.type(screen.getByLabelText('¿Tienen descafeinado?'), 'Sí, en grano.');
        await userEvent.click(screen.getByRole('button', { name: /Guardar y seguir/ }));

        await waitFor(() => expect(onNext).toHaveBeenCalled());
        const apply = calls.find((c) => c.url.includes('/agent/apply'));
        expect(apply?.body).toEqual({
            template: 'seller',
            profile: { about: 'Tostadores de café de especialidad en Manizales.', offer: 'Café en grano y molido desde $38.000.' },
            faqs: [
                { question: '¿Hacen envíos?', answer: 'Sí, a todo el país.' },
                { question: '¿Tienen descafeinado?', answer: 'Sí, en grano.' },
            ],
            questions: [{ text: '¿Qué medios de pago recibes?', key: 'payment_methods' }],
        });
        expect(await screen.findByText(/tu agente ya sabe 2 temas y 1 pregunta frecuente/)).toBeTruthy();
    });

    it('lee la web y los chats al pedirlo', async () => {
        const state = onboarding();
        const calls = server(state, { status: 'idle' });
        render(wrap(<AgentStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} busy={false} />));
        await userEvent.click(await screen.findByRole('button', { name: /Aprender de mi negocio/ }));
        expect(await screen.findByText('Leyendo tu web y tus chats…')).toBeTruthy();
        expect(calls.some((c) => c.url.includes('/onboarding/agent/learn') && c.method === 'POST')).toBe(true);
    });

    it('sin el agente en el plan lo explica y deja seguir', async () => {
        const state = onboarding({ available: false, ai: undefined, templates: undefined });
        const calls = server(state, { status: 'idle' });
        const onNext = vi.fn();
        render(wrap(<AgentStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={onNext} busy={false} />));
        expect(screen.getByText('El agente con IA no está en tu plan')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver planes' }).getAttribute('href')).toBe('/w/ws_1/facturacion');
        await userEvent.click(screen.getByRole('button', { name: /Continuar/ }));
        expect(onNext).toHaveBeenCalled();
        expect(calls.some((c) => c.url.includes('/agent/'))).toBe(false);
    });

    it('sin IA pide lo básico a mano', () => {
        const state = onboarding({ ai: false });
        server(state, { status: 'idle' });
        render(wrap(<AgentStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} busy={false} />));
        expect(screen.getByText(/La IA no está encendida en tu cuenta todavía/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Aprender de mi negocio/ })).toBeNull();
        expect(screen.getByLabelText(/Medios de pago/)).toBeTruthy();
    });
});

describe('«Tu avance se guarda solo» (0.81.0)', () => {
    const step = (state: Onboarding) => <AgentStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} busy={false} />;

    it('guarda el borrador al dejar de escribir y lo recupera al volver', async () => {
        const state = onboarding({ ai: false });
        const saved: { draft: AgentStepDraft | null } = { draft: null };
        server(state, { status: 'idle' }, saved);
        const first = render(wrap(step(state)));
        await waitFor(() => expect(screen.getByLabelText<HTMLTextAreaElement>(/Horario de atención/).value).toBe('Lunes a sábado de 9 a 7'));
        await userEvent.type(screen.getByLabelText(/Qué hace tu negocio/), 'Tostamos café.');
        expect(await screen.findByText(/Borrador guardado/, undefined, { timeout: 3_000 })).toBeTruthy();
        expect(saved.draft?.profile).toEqual({ about: { text: 'Tostamos café.', base: '' } });

        first.unmount();
        render(wrap(step(state)));
        await waitFor(() => expect(screen.getByLabelText<HTMLTextAreaElement>(/Qué hace tu negocio/).value).toBe('Tostamos café.'));
    });

    it('al volver atrás guarda lo último sin esperar', async () => {
        const state = onboarding({ ai: false });
        const saved: { draft: AgentStepDraft | null } = { draft: null };
        server(state, { status: 'idle' }, saved);
        const view = render(wrap(step(state)));
        await waitFor(() => expect(screen.getByLabelText<HTMLTextAreaElement>(/Horario de atención/).value).toBe('Lunes a sábado de 9 a 7'));
        await userEvent.type(screen.getByLabelText(/Medios de pago/), 'Nequi');
        view.unmount();
        await waitFor(() => expect(saved.draft?.profile.payment_methods?.text).toBe('Nequi'));
    });

    it('si alguien ya guardó otro dato, no lo pisa: ofrece lo tuyo', async () => {
        const state = onboarding({ ai: false });
        const calls = server(state, { status: 'idle' }, { draft: { template: null, profile: { hours: { text: 'Todos los días de 8 a 8', base: '' } }, faq_off: [], answers: [] } });
        render(wrap(step(state)));
        await waitFor(() => expect(screen.getByLabelText<HTMLTextAreaElement>(/Horario de atención/).value).toBe('Lunes a sábado de 9 a 7'));
        expect(await screen.findByText(/Lo tuyo era: «Todos los días de 8 a 8»/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Usar lo mío' }));
        expect(screen.getByLabelText<HTMLTextAreaElement>(/Horario de atención/).value).toBe('Todos los días de 8 a 8');
        await userEvent.click(screen.getByRole('button', { name: /Guardar y seguir/ }));
        await waitFor(() => expect(calls.find((c) => c.url.includes('/agent/apply'))?.body).toEqual({ template: 'seller', profile: { hours: 'Todos los días de 8 a 8' } }));
    });
});

describe('Pruébalo y elige cómo atiende', () => {
    it('responde una pregunta de práctica, se aprueba y queda atendiendo', async () => {
        const state = onboarding();
        const calls = server(state, { status: 'idle' });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));

        await userEvent.click(screen.getByRole('button', { name: '¿Qué medios de pago reciben?' }));
        expect(await screen.findByText('Recibimos tarjeta, PSE y Nequi.')).toBeTruthy();
        expect(calls.find((c) => c.url.includes('/agent/sandbox'))?.body).toEqual({ messages: [{ role: 'user', content: '¿Qué medios de pago reciben?' }], config: 'published' });

        await userEvent.click(screen.getByRole('button', { name: /Así está bien/ }));
        expect(await screen.findByText('Anotado: así responde.')).toBeTruthy();
        expect(calls.some((c) => c.url.includes('/agent/turns/trn_1/review') && c.method === 'PUT')).toBe(true);

        // Cuándo responde y el enlace para escribirle desde el celular.
        expect(screen.getByRole('link', { name: /Abrir WhatsApp/ }).getAttribute('href')).toContain('https://wa.me/573001234567?text=');
        await userEvent.click(screen.getByRole('radio', { name: /Si tu equipo no responde/ }));
        await userEvent.click(screen.getByRole('button', { name: /Dejarlo atendiendo/ }));
        await waitFor(() => expect(calls.find((c) => c.url.includes('/onboarding/agent/start'))?.body).toEqual({ when: 'no_reply', follow_up: true }));
    });

    it('«Retomar a quien deja de responder» viene prendido y se puede quitar (0.73.0)', async () => {
        const state = onboarding();
        const calls = server(state, { status: 'idle' });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        const toggle = screen.getByRole('switch', { name: 'Retomar a quien deja de responder' });
        expect(toggle.getAttribute('aria-checked')).toBe('true');
        await userEvent.click(toggle);
        await userEvent.click(screen.getByRole('button', { name: /Dejarlo atendiendo/ }));
        await waitFor(() => expect(calls.find((c) => c.url.includes('/onboarding/agent/start'))?.body).toMatchObject({ follow_up: false }));
    });

    it('quien ya tiene el agente atendiendo ve el seguimiento como lo dejó', () => {
        const state = onboarding({}, { agent: { enabled: true, mode: 'auto', when: 'always', follow_up: false } });
        server(state, { status: 'idle' });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        expect(screen.getByRole('switch', { name: 'Retomar a quien deja de responder' }).getAttribute('aria-checked')).toBe('false');
    });

    it('«Lo hago después» también guarda el horario que cambió; si no se pudo guardar, se queda aquí (0.84.0)', async () => {
        const state = onboarding();
        const calls = server(state, { status: 'idle' });
        const onNext = vi.fn();
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={onNext} onGoTo={() => undefined} busy={false} />));
        await userEvent.click(screen.getByRole('switch', { name: 'Abre el sábado' }));
        await userEvent.click(screen.getByRole('button', { name: /Lo hago después/ }));
        await waitFor(() => expect(onNext).toHaveBeenCalledTimes(1));
        expect(calls.filter((c) => c.method === 'PATCH')).toEqual([{ url: '/api/w/ws_1', method: 'PATCH', body: { business_hours: expect.objectContaining({ sat: '08:00-18:00' }) as unknown } }]);

        // Un día sin franja válida: no sigue y el error queda a la vista (aquí lo guardado sigue siendo el de la prueba).
        await userEvent.click(screen.getByRole('switch', { name: 'Abre el sábado' }));
        await userEvent.clear(screen.getByLabelText('Hora en que cierra el sábado'));
        await userEvent.click(screen.getByRole('button', { name: /Lo hago después/ }));
        expect(onNext).toHaveBeenCalledTimes(1);
        expect(screen.getAllByRole('alert').length).toBeGreaterThan(0);
    });

    it('sin cambios en el horario sigue sin guardar nada', async () => {
        const state = onboarding();
        const calls = server(state, { status: 'idle' });
        const onNext = vi.fn();
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={onNext} onGoTo={() => undefined} busy={false} />));
        await userEvent.click(screen.getByRole('button', { name: /Lo hago después/ }));
        await waitFor(() => expect(onNext).toHaveBeenCalledTimes(1));
        expect(calls.some((c) => c.method === 'PATCH')).toBe(false);
    });

    it('«Yo lo diría así» enseña la respuesta para esa pregunta', async () => {
        const state = onboarding();
        const calls = server(state, { status: 'idle' });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        await userEvent.type(screen.getByLabelText('Tu pregunta'), '¿Tienen tienda física?');
        await userEvent.click(screen.getByRole('button', { name: 'Preguntar' }));
        await userEvent.click(await screen.findByRole('button', { name: /Yo lo diría así/ }));
        const field = screen.getByLabelText('Cómo lo dirías tú');
        await userEvent.clear(field);
        await userEvent.type(field, 'Sí, en Manizales, en la calle 23.');
        await userEvent.click(screen.getByRole('button', { name: 'Enséñale' }));
        expect(await screen.findByText('Listo: la próxima vez lo dice así.')).toBeTruthy();
        expect(calls.find((c) => c.url.includes('/teach'))?.body).toEqual({ kind: 'faq', question: '¿Tienen tienda física?', answer: 'Sí, en Manizales, en la calle 23.' });
    });

    it('sin IA lo explica y deja seguir sin prenderlo', () => {
        const state = onboarding({}, { ai: false });
        server(state, { status: 'idle' });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        expect(screen.getByText(/por ahora tu equipo responde desde la bandeja/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Dejarlo atendiendo/ })).toBeNull();
        expect(screen.getByRole('button', { name: /Continuar/ })).toBeTruthy();
    });
});

describe('con un oficio (0.89.0)', () => {
    const kit = { key: 'clinica_dental', name: 'Clínica dental', icon: 'toothbrush' };

    it('no ofrece cambiar cómo atiende y no manda una plantilla', async () => {
        const state = onboarding({ kit, ai: false });
        const calls = server(state, { status: 'idle' });
        const onNext = vi.fn();
        render(wrap(<AgentStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={onNext} busy={false} />));
        expect(screen.getByText('Ya quedó listo lo de «Clínica dental»')).toBeTruthy();
        expect(screen.queryByRole('radio')).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: /Guardar y seguir/ }));
        await waitFor(() => expect(onNext).toHaveBeenCalled());
        expect(calls.find((c) => c.url.includes('/agent/apply'))?.body).toEqual({});
    });

    it('practica con el borrador y lo publica al dejarlo atendiendo, diciéndolo antes', async () => {
        const state = onboarding({}, { kit, draft: 12, practice: ['¿Cuánto vale ponerse brackets?'] });
        const calls = server(state, { status: 'idle' });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        await userEvent.click(screen.getByRole('button', { name: '¿Cuánto vale ponerse brackets?' }));
        await waitFor(() => expect(calls.find((c) => c.url.includes('/agent/sandbox'))?.body).toMatchObject({ config: 'draft' }));
        expect(screen.getByText(/tu agente empieza a usar lo que revisaste de «Clínica dental»/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: /Dejarlo atendiendo/ }));
        await waitFor(() => expect(calls.find((c) => c.url.includes('/onboarding/agent/start'))?.body).toEqual({ when: 'always', follow_up: true, publish: true }));
    });

    it('con el agente ya atendiendo no publica nada por su cuenta', async () => {
        const state = onboarding({}, { kit, draft: 12, agent: { enabled: true, mode: 'auto', when: 'always', follow_up: true } });
        const calls = server(state, { status: 'idle' });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        await userEvent.click(screen.getByRole('radio', { name: /Si tu equipo no responde/ }));
        await userEvent.click(screen.getByRole('button', { name: /Guardar el cambio/ }));
        await waitFor(() => expect(calls.find((c) => c.url.includes('/onboarding/agent/start'))?.body).toEqual({ when: 'no_reply', follow_up: true }));
    });
});

describe('Pruébalo desde tu celular (0.20.0)', () => {
    const QR = 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=';
    const LINK = 'https://wa.me/573001234567?text=Hola%2C%20%C2%BFme%20das%20informaci%C3%B3n%3F';
    const since = '2026-12-20T15:00:00+00:00';
    const inbound = { id: 'msg_1', direction: 'in', author: 'customer', type: 'text', text: 'Hola, ¿me das información?', at: since };

    function liveServer(responses: unknown[]) {
        const calls: string[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((input: RequestInfo | URL) => {
                const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
                if (url.includes('csrf-cookie')) return Promise.resolve(new Response(null, { status: 204 }));
                if (url.includes('/onboarding/agent/live')) {
                    calls.push(url);
                    return Promise.resolve(json(responses[Math.min(calls.length - 1, responses.length - 1)]));
                }
                return Promise.resolve(json({}));
            }),
        );
        return calls;
    }

    afterEach(() => {
        vi.useRealTimers();
    });

    it('si en Meta contesta otro asistente, no dice que tu agente está escribiendo: explica qué pasa y cómo recuperarlo (0.87.0)', async () => {
        liveServer([{ since, chat: { id: 'cnv_1', name: 'Ana', messages: [inbound, { id: 'msg_2', direction: 'out', author: 'other', type: 'text', text: 'Hola, soy un asistente', at: since }, { ...inbound, id: 'msg_3' }], waiting_reply: true, other_assistant: true } }]);
        const state = onboarding({}, { whatsapp_link: LINK, whatsapp_qr: QR, agent: { enabled: true, mode: 'auto', when: 'always' } });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        expect(await screen.findByText('Otro asistente está contestando en este número')).toBeTruthy();
        expect(screen.getByText('Otro asistente')).toBeTruthy();
        expect(screen.queryByText('Tu agente está escribiendo…')).toBeNull();
        expect(screen.queryByText(/Tu agente todavía no está atendiendo/)).toBeNull();
        expect(screen.getByRole('button', { name: 'Cómo recuperarlo' })).toBeTruthy();
    });

    it('muestra el QR y el chat de prueba llega en vivo hasta la respuesta del agente', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const calls = liveServer([
            { since, chat: null },
            { since, chat: { id: 'cnv_1', name: 'Ana', messages: [inbound], waiting_reply: true } },
            {
                since,
                chat: {
                    id: 'cnv_1',
                    name: 'Ana',
                    messages: [inbound, { id: 'msg_2', direction: 'out', author: 'ai', type: 'text', text: '¡Hola! Claro, cuéntame qué buscas.', at: since }],
                    waiting_reply: false,
                },
            },
        ]);
        const state = onboarding({}, { whatsapp_link: LINK, whatsapp_qr: QR });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));

        expect(screen.getByRole<HTMLImageElement>('img', { name: 'Código QR para escribirle a tu WhatsApp' }).getAttribute('src')).toBe(QR);
        expect(screen.getByRole('link', { name: /Abrir WhatsApp/ }).getAttribute('href')).toBe(LINK);
        expect(await screen.findByText('Esperando tu mensaje…')).toBeTruthy();
        expect(calls[0]).not.toContain('since=');

        // Llega el mensaje: el agente todavía no está atendiendo, así que lo dice.
        await act(() => vi.advanceTimersByTimeAsync(3_100));
        expect(await screen.findByText('Llegó tu mensaje')).toBeTruthy();
        expect(screen.getByText('Hola, ¿me das información?')).toBeTruthy();
        expect(screen.getByText(/Tu agente todavía no está atendiendo/)).toBeTruthy();
        expect(calls[1]).toContain(`since=${encodeURIComponent(since)}`);

        // Responde el agente.
        await act(() => vi.advanceTimersByTimeAsync(3_100));
        expect(await screen.findByText('¡Listo! Así responde tu agente')).toBeTruthy();
        expect(screen.getByText('¡Hola! Claro, cuéntame qué buscas.')).toBeTruthy();
        expect(screen.getByRole('link', { name: /Abrir en la bandeja/ }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_1');
    });

    it('con el agente atendiendo, mientras responde dice que está escribiendo', async () => {
        liveServer([{ since, chat: { id: 'cnv_1', name: 'Ana', messages: [inbound], waiting_reply: true } }]);
        const state = onboarding({}, { whatsapp_link: LINK, whatsapp_qr: QR, agent: { enabled: true, mode: 'auto', when: 'always' } });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        expect(await screen.findByText('Tu agente está escribiendo…')).toBeTruthy();
        expect(screen.queryByText(/Tu agente todavía no está atendiendo/)).toBeNull();
    });

    it('sin WhatsApp conectado no hay QR ni chat en vivo', async () => {
        const calls = liveServer([{ since, chat: null }]);
        const state = onboarding({}, { whatsapp_number: null, whatsapp_link: null, whatsapp_qr: null });
        render(wrap(<TryStep state={state} base="/w/ws_1" onBack={() => undefined} onNext={() => undefined} onGoTo={() => undefined} busy={false} />));
        expect(screen.queryByRole('img', { name: /Código QR/ })).toBeNull();
        expect(screen.queryByText('Pruébalo desde tu celular')).toBeNull();
        expect(screen.queryByText('Esperando tu mensaje…')).toBeNull();
        await new Promise((r) => setTimeout(r, 20));
        expect(calls).toHaveLength(0);
    });
});

describe('livePollMs', () => {
    it('pregunta más seguido mientras espera el mensaje o la respuesta', () => {
        expect(livePollMs(undefined)).toBe(LIVE_POLL_MS.waiting);
        expect(livePollMs({ since: 'x', chat: null })).toBe(LIVE_POLL_MS.waiting);
        expect(livePollMs({ since: 'x', chat: { id: 'cnv_1', name: 'Ana', messages: [], waiting_reply: true } })).toBe(LIVE_POLL_MS.waiting);
        expect(livePollMs({ since: 'x', chat: { id: 'cnv_1', name: 'Ana', messages: [], waiting_reply: false } })).toBe(LIVE_POLL_MS.answered);
    });
});
