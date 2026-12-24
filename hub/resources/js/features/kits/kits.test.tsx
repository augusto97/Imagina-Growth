import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { Toaster } from '@/components/ui/toaster';
import { BusinessStep } from '@/features/onboarding/steps/BusinessStep';
import type { Onboarding, OnboardingUpdate } from '@/features/onboarding/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { dropUnsaved } from '@/lib/unsaved';
import { KitCard } from './KitCard';
import { KitPage } from './KitPage';
import type { AppliedKit, KitList, KitOption, KitPreview } from './types';

/* «Negocio listo por oficio» (0.89.0, docs/diseno/se-mantiene-solo.md §5): elegirlo, revisarlo, completar los datos y probarlo. */

Element.prototype.scrollIntoView = vi.fn();

afterEach(() => {
    cleanup();
    dropUnsaved();
    vi.unstubAllGlobals();
});

const workspace = {
    id: 'ws_1',
    name: 'Sonrisa',
    country: 'CO',
    currency: 'COP',
    timezone: 'America/Bogota',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageWorkspace', 'manageInbox', 'useInbox'],
    business_type: 'services',
} as unknown as Workspace;
const me = { user: { id: 'usr_1', is_platform_admin: false }, workspaces: [workspace] } as unknown as Me;

const option = (key: string, name: string, vertical: KitOption['vertical'], score = 0, fits = true): KitOption => ({ key, name, icon: 'toothbrush', examples: `Quien hace ${name}, y más`, summary: `Hace lo de ${name}.`, vertical, fits, score, words: [key], type: '' });
const dental = option('clinica_dental', 'Clínica dental', 'health');
const spa = option('estetica_spa', 'Estética y spa', 'health');
const ropa = option('ropa_calzado', 'Ropa y calzado', 'store', 0, false);
const academia: KitOption = { ...option('academia', 'Academia o cursos', 'education', 0, false), examples: 'Idiomas, música y baile' };

const applied = (patch: Partial<AppliedKit> = {}): AppliedKit => ({ kit: 'clinica_dental', name: 'Clínica dental', icon: 'toothbrush', applied_at: '2026-12-20T15:00:00Z', undo_until: '2026-12-27T15:00:00Z', can_undo: true, ...patch });

const preview = (patch: Partial<KitPreview> = {}): KitPreview => ({
    kit: { key: 'clinica_dental', name: 'Clínica dental', icon: 'toothbrush', examples: 'Odontología general, ortodoncia y niños', summary: 'Orienta sin diagnosticar.', vertical: 'health', practice: ['¿Cuánto vale ponerse brackets?'], address: 'tu' },
    applied: null,
    other: null,
    blanks: [
        { key: 'pagos', label: 'Formas de pago', question: '¿Cómo se puede pagar?', example: 'Efectivo y tarjeta', profile: 'payment_methods', chips: ['efectivo', 'tarjeta', 'transferencia'], value: '', source: null, note: null },
        { key: 'direccion', label: 'Dirección', question: '¿Dónde queda la clínica?', example: 'La calle y el número', profile: 'contact', chips: [], value: '', source: null, note: 'Escríbenos al WhatsApp' },
        { key: 'horario', label: 'Horario', question: '¿En qué horario atiendes?', example: 'Entre semana', profile: 'hours', chips: [], value: 'Lunes a viernes, todo el día.', source: 'hours', note: null },
    ],
    parts: [
        { key: 'procedures', group: 'agent', blocked: null, optional: false, notice: null, items: [{ key: 'urgencia', title: 'Dolor o urgencia', state: 'new', detail: [{ label: 'Qué hace', text: '1. Contesta con calma.\n2. Pasa el chat.' }], needs: [], reason: null }] },
        {
            key: 'faqs',
            group: 'agent',
            blocked: null,
            optional: false,
            notice: null,
            items: [
                { key: 'f1', title: '¿Puedo pagar en cuotas?', state: 'waiting', detail: [{ label: null, text: 'Puedes pagar así: [pagos].' }], needs: ['pagos'], reason: null },
                { key: 'f2', title: '¿Atienden niños?', state: 'ask', detail: [{ label: 'Qué responder', text: 'Di desde qué edad.' }], needs: [], reason: null },
            ],
        },
        {
            key: 'labels',
            group: 'customers',
            blocked: null,
            optional: false,
            notice: null,
            items: [
                { key: 'l1', title: 'Urgencia', state: 'have', detail: [], needs: [], reason: null },
                { key: 'l2', title: 'Brackets', state: 'new', detail: [{ label: 'La pone cuando', text: 'Pregunta por brackets.' }], needs: [], reason: null },
            ],
        },
        { key: 'services', group: 'bookings', blocked: 'Tu plan no incluye la agenda.', optional: false, notice: null, items: [{ key: 's1', title: 'Limpieza dental', state: 'new', detail: [], needs: [], reason: null }] },
    ],
    try: { included: true, available: true, reason: null, live: false },
    ...patch,
});

function json(body: unknown, status = 200) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function server({ list = { kits: [dental, spa, ropa], applied: null }, one = preview(), listFails = false }: { list?: KitList; one?: KitPreview; listFails?: boolean } = {}) {
    const calls: { url: string; method: string; body?: Record<string, unknown> }[] = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            calls.push({ url, method, ...(typeof init?.body === 'string' ? { body: JSON.parse(init.body) as Record<string, unknown> } : {}) });
            if (url.includes('csrf-cookie')) return Promise.resolve(new Response(null, { status: 204 }));
            if (url.endsWith('/apply')) {
                return Promise.resolve(json({ done: { procedures: { added: 1, updated: 0, asked: 0, waiting: 0 }, faqs: { added: 1, updated: 0, asked: 1, waiting: 0 }, labels: { added: 0, updated: 0, asked: 0, waiting: 0 } }, failed: [], preview: { ...one, applied: applied() } }));
            }
            if (url.endsWith('/undo')) return Promise.resolve(json({ removed: 12, kept: ['Brackets', 'Primera cita'], failed: [], preview: one }));
            if (url.endsWith('/onboarding/kits')) return Promise.resolve(listFails ? json({ message: 'x' }, 500) : json(list));
            if (url.includes('/onboarding/kits/')) return Promise.resolve(json(one));
            if (url.includes('/agent/sandbox')) return Promise.resolve(json({ id: 'trn_1', status: 'replied', reply: 'Depende de la revisión.', handoff_reason: null, flagged: false, tool_calls: [], validation: {} }));
            return Promise.resolve(json({}));
        }),
    );
    return calls;
}

function wrap(node: ReactNode, at = '/w/ws_1/ajustes/oficio', about: Partial<Workspace> = {}) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace: { ...workspace, ...about }, me }}>
                    <Routes>
                        <Route path="/w/ws_1/bandeja/agente" element={<p>El estudio del agente</p>} />
                        <Route path="/w/ws_1/conexiones" element={<p>Tus conexiones</p>} />
                        <Route path="*" element={node} />
                    </Routes>
                    <Toaster />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const state = {
    status: 'in_progress',
    business_type: 'services',
    suggested_business_type: 'services',
    vertical: 'health',
    suggested_vertical: 'health',
    verticals: [
        { key: 'health', name: 'Salud y bienestar', examples: 'Consultorios', business_type: 'services' },
        { key: 'education', name: 'Educación', examples: 'Colegios', business_type: 'services' },
    ],
    current_step: 'business',
    steps: [{ key: 'business', done: false }, { key: 'connect', done: false }, { key: 'done', done: false }],
    workspace: { name: 'Sonrisa', country: 'CO', currency: 'COP', timezone: 'America/Bogota' },
} as unknown as Onboarding;

describe('al empezar', () => {
    function wizard() {
        const save = vi.fn<(changes: OnboardingUpdate) => Promise<void>>(() => Promise.resolve());
        wrap(<BusinessStep state={state} base="/w/ws_1" save={save} busy={false} />);
        return save;
    }

    it('pregunta cuál se parece más y, sin elegir, lo pide', async () => {
        server();
        const save = wizard();
        const group = await screen.findByRole('group', { name: '¿Cuál se parece más al tuyo?' });
        expect(within(group).getAllByRole('radio')).toHaveLength(3);
        expect(within(group).queryByRole('radio', { name: /Ropa y calzado/ })).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: /Continuar/ }));
        expect(screen.getByText(/Elige el que más se parezca/)).toBeTruthy();
        expect(document.activeElement).toBe(within(group).getAllByRole('radio')[0]);
        expect(save).not.toHaveBeenCalled();
    });

    it('quien no ve el suyo lo busca entre todos, y queda marcado también a qué se dedica', async () => {
        server({ list: { kits: [{ ...dental, score: 1 }, spa, ropa, academia], applied: null } });
        const save = wizard();
        const group = await screen.findByRole('group', { name: '¿Cuál se parece más al tuyo?' });
        expect(within(group).getByText('Con «Clínica dental», tu agente hace lo de Clínica dental.')).toBeTruthy();
        const search = within(group).getByRole('searchbox', { name: 'Busca tu oficio' });
        await userEvent.type(search, 'clases de música');
        expect(within(group).getAllByRole('radio').map((r) => (r as HTMLInputElement).value)).toEqual(['academia', 'ninguno']);
        expect(within(group).getByText('1 oficio')).toBeTruthy();

        await userEvent.click(within(group).getByRole('radio', { name: /Academia o cursos/ }));
        expect(within(group).getByText(/Arriba quedó marcado «Educación»/)).toBeTruthy();
        expect(screen.getByRole<HTMLInputElement>('radio', { name: /Educación/ }).checked).toBe(true);
        await userEvent.clear(search);
        expect(within(group).getByRole<HTMLInputElement>('radio', { name: /Academia o cursos/ }).checked).toBe(true);
        await userEvent.click(screen.getByRole('button', { name: /Ver qué queda listo/ }));
        await waitFor(() => expect(save).toHaveBeenCalledWith({ business_type: 'services', vertical: 'education', current_step: 'business' }));
    });

    it('uno de tienda que se buscó queda de primero sin decir que vende en línea; al cambiar a qué se dedica, ya no cuenta', async () => {
        server({ list: { kits: [dental, spa, ropa, academia], applied: null } });
        wizard();
        const group = await screen.findByRole('group', { name: '¿Cuál se parece más al tuyo?' });
        const search = within(group).getByRole('searchbox', { name: 'Busca tu oficio' });
        await userEvent.type(search, 'ropa');
        await userEvent.click(within(group).getByRole('radio', { name: /Ropa y calzado/ }));
        await userEvent.clear(search);
        expect(within(group).getAllByRole('radio').map((r) => (r as HTMLInputElement).value)).toEqual(['ropa_calzado', 'clinica_dental', 'estetica_spa', 'ninguno']);
        expect(within(group).queryByText(/Arriba quedó/)).toBeNull();
        await userEvent.click(screen.getByRole('radio', { name: /Educación/ }));
        expect(within(group).getAllByRole('radio').map((r) => (r as HTMLInputElement).value)).toEqual(['academia', 'ninguno']);
    });

    it('quien solo vendía en línea y busca un servicio hace las dos cosas', async () => {
        server({ list: { kits: [dental, ropa], applied: null } });
        const save = vi.fn<(changes: OnboardingUpdate) => Promise<void>>(() => Promise.resolve());
        wrap(<BusinessStep state={{ ...state, business_type: 'store', vertical: 'store' }} base="/w/ws_1" save={save} busy={false} />);
        const group = await screen.findByRole('group', { name: '¿Cuál se parece más al tuyo?' });
        await userEvent.type(within(group).getByRole('searchbox', { name: 'Busca tu oficio' }), 'dental');
        await userEvent.click(within(group).getByRole('radio', { name: /Clínica dental/ }));
        expect(within(group).getByText(/Arriba quedaron marcados «Las dos cosas» y «Salud y bienestar»/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: /Ver qué queda listo/ }));
        await waitFor(() => expect(save).toHaveBeenCalledWith({ business_type: 'both', vertical: 'health', current_step: 'business' }));
    });

    it('si no está, lo dice y deja a la vista los de su tipo de negocio', async () => {
        server();
        wizard();
        const group = await screen.findByRole('group', { name: '¿Cuál se parece más al tuyo?' });
        await userEvent.type(within(group).getByRole('searchbox', { name: 'Busca tu oficio' }), 'astronauta');
        expect(within(group).getByText(/Todavía no tenemos «astronauta»/)).toBeTruthy();
        expect(within(group).getAllByRole('radio')).toHaveLength(3);
    });

    it('con «Ninguno de estos» sigue como siempre', async () => {
        const calls = server();
        const save = wizard();
        await userEvent.click(await screen.findByRole('radio', { name: /Ninguno de estos/ }));
        await userEvent.click(screen.getByRole('button', { name: /Continuar/ }));
        await waitFor(() => expect(save).toHaveBeenCalledWith({ business_type: 'services', vertical: 'health', after: 'business' }));
        expect(calls.some((c) => c.url.includes('/kits/'))).toBe(false);
    });

    it('si no se pudieron traer los oficios, sigue sin preguntar', async () => {
        const calls = server({ listFails: true });
        const save = wizard();
        await waitFor(() => expect(calls.some((c) => c.url.endsWith('/kits'))).toBe(true));
        await userEvent.click(screen.getByRole('button', { name: /Continuar/ }));
        await waitFor(() => expect(save).toHaveBeenCalledWith(expect.objectContaining({ after: 'business' })));
        expect(screen.queryByText('¿Cuál se parece más al tuyo?')).toBeNull();
    });

    it('deja listo el oficio sin salir del paso: se revisa, se completan los datos y se prueba al agente', async () => {
        const calls = server({ list: { kits: [{ ...dental, score: 2 }, spa], applied: null } });
        const save = wizard();
        // El que más se parece ya viene marcado.
        expect((await screen.findByRole<HTMLInputElement>('radio', { name: /Clínica dental/ })).checked).toBe(true);
        await userEvent.click(screen.getByRole('button', { name: /Ver qué queda listo/ }));
        await waitFor(() => expect(save).toHaveBeenCalledWith({ business_type: 'services', vertical: 'health', current_step: 'business' }));

        expect(await screen.findByRole('heading', { name: 'Esto queda listo para que lo revises' })).toBeTruthy();
        expect(screen.getByText('Ya tienes 1 de 2; se agrega 1.')).toBeTruthy();
        expect(screen.getByText('Tu plan no incluye la agenda.')).toBeTruthy();
        expect(screen.queryByRole('checkbox', { name: /Servicios de la agenda/ })).toBeNull();
        await userEvent.click(screen.getByRole('checkbox', { name: /Etiquetas/ }));
        await userEvent.click(screen.getByRole('button', { name: /Completar mis datos/ }));

        expect(screen.getByRole('heading', { name: 'Completa estos 2 datos' })).toBeTruthy();
        expect(screen.getByText(/Escríbenos al WhatsApp/)).toBeTruthy();
        // Se responde con toques; mientras tanto ve la respuesta que recibirá un cliente.
        await userEvent.click(screen.getByRole('button', { name: 'Transferencia' }));
        await userEvent.click(screen.getByRole('button', { name: 'Efectivo' }));
        expect(screen.getByLabelText<HTMLTextAreaElement>('¿Cómo se puede pagar?').value).toBe('efectivo y transferencia');
        expect(screen.getByRole('button', { name: 'Efectivo' }).getAttribute('aria-pressed')).toBe('true');
        expect(screen.getByText(/Cuando pregunten «¿Puedo pagar en cuotas\?»/)).toBeTruthy();
        // Al escribir con sus palabras, lo que ya puso no se vuelve a ofrecer.
        await userEvent.type(screen.getByLabelText('¿Cómo se puede pagar?'), ' a tres cuotas.');
        expect(screen.queryByRole('button', { name: 'Efectivo' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Tarjeta' })).toBeTruthy();
        expect(screen.getByText('efectivo y transferencia a tres cuotas')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: /Dejar todo listo/ }));

        expect(await screen.findByRole('heading', { name: 'Listo: pruébalo y revísalo' })).toBeTruthy();
        const apply = calls.find((c) => c.url.endsWith('/kits/clinica_dental/apply'));
        expect(apply?.body).toEqual({ answers: { pagos: 'efectivo y transferencia a tres cuotas.' }, shown: { pagos: '' }, parts: ['procedures', 'faqs', 'services'] });

        await userEvent.click(screen.getByRole('button', { name: '¿Cuánto vale ponerse brackets?' }));
        expect(await screen.findByText('Depende de la revisión.')).toBeTruthy();
        expect(calls.find((c) => c.url.includes('/agent/sandbox'))?.body).toMatchObject({ config: 'draft' });

        await userEvent.click(screen.getByRole('button', { name: /Seguir/ }));
        expect(save).toHaveBeenLastCalledWith({ after: 'business' });
    });

    it('el que ya dejó listo no se vuelve a pedir, pero se puede abrir', async () => {
        server({ list: { kits: [dental, spa], applied: applied({ missing: 0 }) } });
        const save = wizard();
        await screen.findByText('Ya lo usas');
        await userEvent.click(screen.getByRole('button', { name: /Continuar/ }));
        await waitFor(() => expect(save).toHaveBeenCalledWith(expect.objectContaining({ after: 'business' })));
        await userEvent.click(screen.getByRole('button', { name: 'Ver lo que trae' }));
        expect(await screen.findByRole('heading', { name: 'Esto queda listo para que lo revises' })).toBeTruthy();
    });
});

describe('en Configuración', () => {
    it('la tarjeta invita y, con un oficio, dice lo que falta y deja deshacer', async () => {
        const calls = server({ list: { kits: [dental], applied: applied({ missing: 2 }) } });
        wrap(<KitCard />);
        expect(await screen.findByText('Te faltan 2 datos para completar los textos.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Completar mis datos' }).getAttribute('href')).toBe('/w/ws_1/ajustes/oficio?oficio=clinica_dental&paso=datos');
        await userEvent.click(screen.getByRole('button', { name: 'Deshacer' }));
        const dialog = screen.getByRole('alertdialog');
        expect(within(dialog).getByText(/Lo que ya cambiaste, prendiste o usas se queda/)).toBeTruthy();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Deshacer' }));
        expect(await screen.findByText('Se quedó lo que alguien cambió o ya se usa: Brackets y Primera cita.')).toBeTruthy();
        expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/kits/clinica_dental/undo'))).toBe(true);
    });

    it('pasados los días ya no ofrece deshacer', async () => {
        server({ list: { kits: [dental], applied: applied({ can_undo: false, undo_until: null, missing: 0 }) } });
        wrap(<KitCard />);
        expect(await screen.findByRole('link', { name: 'Ver lo que trae' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Deshacer' })).toBeNull();
    });

    it('la página muestra primero los de su tipo de negocio', async () => {
        server();
        wrap(<KitPage />);
        const mine = (await screen.findByRole('heading', { name: 'De tu tipo de negocio' })).closest('div.igr\\:overflow-hidden') as HTMLElement;
        expect(within(mine).getAllByRole('link').map((a) => a.getAttribute('href'))).toEqual(['/w/ws_1/ajustes/oficio?oficio=clinica_dental', '/w/ws_1/ajustes/oficio?oficio=estetica_spa']);
        expect(screen.getByRole('heading', { name: 'Otros oficios' })).toBeTruthy();

        // Buscar los junta todos, sean o no de su tipo de negocio.
        const search = screen.getByRole('searchbox', { name: 'Busca tu oficio' });
        await userEvent.type(search, 'calzado');
        expect(screen.queryByRole('heading', { name: 'De tu tipo de negocio' })).toBeNull();
        expect(screen.getAllByRole('link').map((a) => a.getAttribute('href'))).toEqual(['/w/ws_1/ajustes/oficio?oficio=ropa_calzado']);
        await userEvent.clear(search);
        expect(screen.getByRole('heading', { name: 'De tu tipo de negocio' })).toBeTruthy();
    });

    it('sin nada por agregar no ofrece dejar listo', async () => {
        const have = preview({ applied: applied() });
        server({ one: { ...have, blanks: have.blanks.filter((b) => b.key === 'horario'), parts: have.parts.slice(0, 1).map((p) => ({ ...p, items: p.items.map((i) => ({ ...i, state: 'have' as const })) })) } });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental');
        expect(await screen.findByText('Ya tienes todo lo de este oficio. No hay nada por agregar.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Dejar todo listo/ })).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: /Revisar a mi agente/ }));
        expect(await screen.findByText('El estudio del agente')).toBeTruthy();
    });

    it('si a lo que falta solo le falta un dato, dice eso y no que se agrega', async () => {
        const have = preview({ applied: applied() });
        server({ one: { ...have, parts: have.parts.filter((p) => p.key === 'faqs').map((p) => ({ ...p, items: p.items.map((i) => (i.state === 'ask' ? { ...i, state: 'asked' as const } : i)) })) } });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental');
        expect(await screen.findByText('Ya tienes 1 de 2; 1 espera un dato tuyo.')).toBeTruthy();
    });

    it('un embudo que ya tiene personas no viene elegido, y dice qué cambiaría', async () => {
        const one = preview({ blanks: [] });
        const notice = 'Tu embudo ya tiene personas. Si eliges esta parte, cambian los nombres de las etapas y cada persona sigue en la suya.';
        const stages = [{ key: 'stages', title: 'Pacientes', state: 'new' as const, detail: [{ label: 'Etapas', text: 'Nuevo → En tratamiento' }, { label: 'Reemplaza', text: 'Nuevo → Paciente' }], needs: [], reason: null }];
        const calls = server({ one: { ...one, parts: [...one.parts.slice(0, 1), { key: 'pipeline', group: 'customers', blocked: null, optional: true, notice, items: stages }] } });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental');
        const box = await screen.findByRole<HTMLInputElement>('checkbox', { name: /Etapas del embudo/ });
        expect(box.checked).toBe(false);
        // Se lee sin abrir la parte, y no se repite adentro.
        expect(screen.getByText(notice)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: /Dejar todo listo/ }));
        await screen.findByRole('heading', { name: 'Lo que quedó' });
        expect(calls.find((c) => c.url.endsWith('/apply'))?.body).toEqual({ parts: ['procedures'] });
    });

    it('si solo queda eso, no insiste; y al marcarlo, se aplica', async () => {
        const one = preview({ blanks: [], applied: applied() });
        const calls = server({
            one: {
                ...one,
                parts: [
                    ...one.parts.slice(0, 1).map((p) => ({ ...p, items: p.items.map((i) => ({ ...i, state: 'have' as const })) })),
                    { key: 'pipeline', group: 'customers', blocked: null, optional: true, notice: 'Tu embudo ya tiene personas.', items: [{ key: 'stages', title: 'Pacientes', state: 'new', detail: [], needs: [], reason: null }] },
                ],
            },
        });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental');
        expect(await screen.findByRole('button', { name: /Revisar a mi agente/ })).toBeTruthy();
        await userEvent.click(screen.getByRole('checkbox', { name: /Etapas del embudo/ }));
        await userEvent.click(screen.getByRole('button', { name: /Dejar todo listo/ }));
        // Se manda por su nombre: sin la lista, el servidor no toca lo que el equipo ya usa.
        await waitFor(() => expect(calls.find((c) => c.url.endsWith('/apply'))?.body).toEqual({ parts: ['procedures', 'pipeline'] }));
    });

    it('con el agente ya atendiendo, las respuestas esperan en «Por revisar» y la lista lleva allá', async () => {
        server({ one: preview({ blanks: [], try: { included: true, available: true, reason: null, live: true } }) });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental', { connections: { site: 'none', channels: ['whatsapp'] } });
        await userEvent.click(await screen.findByRole('button', { name: /Dejar todo listo/ }));
        const row = await screen.findByRole('link', { name: /Preguntas que hacen tus clientes/ });
        expect(within(row).getByText('2 en «Por revisar»')).toBeTruthy();
        expect(row.getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=revisar');
    });

    it('«Completar mis datos» abre derecho en los datos, y con otro oficio aplicado lo dice', async () => {
        server({ one: preview({ other: applied({ kit: 'restaurante', name: 'Restaurante' }) }) });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental&paso=datos');
        expect(await screen.findByRole('heading', { name: 'Completa estos 2 datos' })).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: /Volver/ }));
        expect(await screen.findByText('Ya dejaste listo «Restaurante»')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Deshacer «Restaurante»' })).toBeTruthy();
    });

    it('sin un canal conectado no lleva a una pantalla cerrada: ofrece conectarlo', async () => {
        server({ one: preview({ blanks: [] }) });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental', { connections: { site: 'none', channels: [] } });
        await userEvent.click(await screen.findByRole('button', { name: /Dejar todo listo/ }));
        await screen.findByRole('heading', { name: 'Lo que quedó' });
        expect(screen.queryByRole('link', { name: /Situaciones que sabe manejar/ })).toBeNull();
        expect(screen.getByText(/Lo de tu agente se abre cuando conectes WhatsApp, Messenger o Instagram/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: /Conectar un canal/ }));
        expect(await screen.findByText('Tus conexiones')).toBeTruthy();
    });

    it('con un canal conectado, cada cosa lleva a donde se revisa', async () => {
        server({ one: preview({ blanks: [] }) });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental', { connections: { site: 'none', channels: ['whatsapp'] } });
        await userEvent.click(await screen.findByRole('button', { name: /Dejar todo listo/ }));
        expect((await screen.findByRole('link', { name: /Situaciones que sabe manejar/ })).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=conocimiento&parte=procedimientos');
        expect(screen.queryByText(/se abre cuando conectes/)).toBeNull();
    });

    it('si algo no se pudo guardar, dice qué y reintenta solo eso', async () => {
        const calls = server();
        const one = preview({ blanks: [] });
        const fetchNow = globalThis.fetch;
        let failing = true;
        vi.stubGlobal('fetch', (input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            if (url.includes('/kits/') && !url.endsWith('/apply') && !url.endsWith('/undo')) return Promise.resolve(json(one));
            if (url.endsWith('/apply') && failing) {
                failing = false;
                calls.push({ url, method: 'POST', body: JSON.parse(init?.body as string) as Record<string, unknown> });
                return Promise.resolve(json({ done: { procedures: { added: 1, updated: 0, asked: 0, waiting: 0 } }, failed: [{ part: 'labels', message: 'x' }], preview: { ...one, applied: applied() } }));
            }
            return fetchNow(input, init);
        });
        wrap(<KitPage />, '/w/ws_1/ajustes/oficio?oficio=clinica_dental');
        await userEvent.click(await screen.findByRole('button', { name: /Dejar todo listo/ }));
        expect(await screen.findByText('Faltó: Etiquetas. Lo demás quedó listo.')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(screen.queryByText('Algo no se pudo guardar')).toBeNull());
        const sent = calls.filter((c) => c.url.endsWith('/apply')).map((c) => c.body);
        expect(sent).toEqual([{}, { parts: ['labels'] }]);
    });
});
