import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { Toaster } from '@/components/ui/toaster';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { dropUnsaved, hasUnsaved } from '@/lib/unsaved';
import { inWorkspace, opensFix, pointPath } from './api';
import type { FixResult, FixSheetData, Prepared } from './fix';
import { FixHost } from './FixHost';
import type { BriefPoint } from './types';

/* El arreglo listo de un punto de «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.4): la misma hoja sirve para cualquier tipo de punto. */

const workspace = {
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
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'manageInbox', 'useAi'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Ana', email: 'ana@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const point = (patch: Partial<BriefPoint> = {}): BriefPoint => ({
    key: 'insight:ins_1',
    group: 'insights',
    urgency: 'gain',
    title: '49 clientes valiosos llevan más de lo normal sin comprar',
    why: 'Han comprado $95.981.800 en total.',
    action: 'Dejar lista la campaña',
    fix: { kind: 'campaign', to: 'hallazgos/ins_1' },
    dismissible: true,
    seen: true,
    requested_by: null,
    ...patch,
});

const sheet = (patch: Partial<FixSheetData> = {}): FixSheetData => ({
    title: 'Un correo para quienes dejaron de comprar',
    summary: '49 clientes valiosos llevan más de lo normal sin comprar',
    figures: [
        { key: 'people', label: 'Le llega a', value: '47 personas', hint: 'De 49 del grupo, 2 no aceptaron recibir promociones por correo.' },
        { key: 'cost', label: 'Cuesta', value: 'Según tu plan de correo' },
        { key: 'when', label: 'Sale', value: 'hoy a las 3:10 p. m.' },
    ],
    preview: { kind: 'email', subject: 'Te extrañamos', preheader: 'Hace rato no sabemos de ti', html: '<p>Hola</p>' },
    steps: [],
    changes: [],
    question: null,
    discount: null,
    choices: [],
    notes: [],
    blocked: null,
    approve: { label: 'Aprobar' },
    edit: { label: 'Cambiar' },
    request: null,
    decline: null,
    writing: false,
    seen: { subject: 'abc', people: 47 },
    ...patch,
});

const opened = (patch: Partial<FixSheetData> = {}, rest: Partial<Extract<Prepared, { sheet: unknown }>> = {}): Prepared => ({ point: point(), sheet: sheet(patch), requested: null, ...rest });
const result = (patch: Partial<FixResult> = {}): FixResult => ({ status: 'done', message: 'Lista: sale hoy a las 3:10 p. m. para 47 personas.', to: 'campanas/cmp_1', to_label: 'Abrir la campaña', go: false, undo: true, more: null, ...patch });

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

interface Call {
    path: string;
    body: { input?: Record<string, unknown>; mode?: string; seen?: Record<string, unknown> };
}

/** Un hub de mentira: `prepare` y `apply` responden con lo que se les diga y queda anotado qué se pidió. */
function hub(answers: { prepare: (input: Record<string, unknown>, times: number) => Prepared | Response | Promise<Response>; apply?: (body: Call['body'], times: number) => unknown; undo?: unknown; knowledge?: unknown }) {
    const calls: Call[] = [];
    const of = (end: string) => calls.filter((c) => c.path.endsWith(end));
    vi.stubGlobal(
        'fetch',
        vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            if (url.includes('csrf-cookie')) return new Response(null, { status: 204 });
            const body = (typeof init?.body === 'string' ? JSON.parse(init.body) : {}) as Call['body'];
            const call: Call = { path: url.replace('/api/w/ws_1/', ''), body };
            calls.push(call);
            const send = async (answer: unknown) => ((await answer) instanceof Response ? ((await answer) as Response) : json(await answer));
            if (url.endsWith('/prepare')) return send(answers.prepare(body.input ?? {}, of('/prepare').length));
            if (url.endsWith('/apply')) return send(answers.apply?.(body, of('/apply').length) ?? { result: result() });
            if (url.endsWith('/undo')) return send(answers.undo ?? { message: 'Listo: no se le envía a nadie.' });
            if (url.includes('knowledge/check')) return json(answers.knowledge ?? { conflicts: [] });
            return json({});
        }),
    );
    return { calls, of };
}

function Where() {
    const { pathname, search } = useLocation();
    return <output data-testid="where">{pathname + search}</output>;
}
const where = () => screen.getByTestId('where').textContent;

function open(key = 'insight:ins_1', { abilities = workspace.abilities, entries }: { abilities?: Workspace['abilities']; entries?: (string | { pathname: string; search?: string; state?: unknown })[] } = {}) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={entries ?? [`/w/ws_1?punto=${encodeURIComponent(key)}`]}>
                    <WorkspaceContext.Provider value={{ workspace: { ...workspace, abilities }, me }}>
                        <FixHost />
                        <Where />
                        <Toaster />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

const dialog = (name: string | RegExp) => screen.findByRole('dialog', { name });

// La hoja se baja al abrir el primer arreglo: aquí ya está, para que un equipo lento no agote la espera de la primera prueba.
beforeAll(() => import('./FixSheet'));

afterEach(() => {
    cleanup();
    dropUnsaved();
    vi.unstubAllGlobals();
});

describe('a dónde lleva un punto', () => {
    it('lo que se arregla en una hoja va al Inicio con su punto; lo demás, a su pantalla', () => {
        expect(pointPath(point())).toBe('?punto=insight%3Ains_1');
        expect(pointPath(point({ fix: { kind: 'link', to: 'cobros?estado=revisar' } }))).toBe('cobros?estado=revisar');
        expect([opensFix('?punto=a'), opensFix('cobros')]).toEqual([true, false]);
        expect(inWorkspace('/w/ws_1', 'cobros?estado=revisar')).toBe('/w/ws_1/cobros?estado=revisar');
        // Lo que manda el asistente y el aviso para abrir un arreglo empieza por «?».
        expect(inWorkspace('/w/ws_1', '?punto=insight%3Ains_1')).toBe('/w/ws_1?punto=insight%3Ains_1');
        expect(inWorkspace('/w/ws_1', '')).toBe('/w/ws_1');
    });
});

describe('la hoja del arreglo', () => {
    it('muestra a cuántos les llega, el mensaje, el costo y cuándo sale; al aprobar dice qué pasó y se puede deshacer', async () => {
        const { of } = hub({ prepare: () => opened({ notes: ['El texto lo escribió la IA para tu negocio. Léelo antes de aprobar.'] }) });
        const user = open();

        const box = await dialog('Un correo para quienes dejaron de comprar');
        expect(within(box).getByText('49 clientes valiosos llevan más de lo normal sin comprar')).toBeInTheDocument();
        expect(within(box).getByText('Le llega a').closest('div')).toHaveTextContent('47 personas');
        expect(within(box).getByText('De 49 del grupo, 2 no aceptaron recibir promociones por correo.')).toBeInTheDocument();
        expect(within(box).getByText('Cuesta').closest('div')).toHaveTextContent('Según tu plan de correo');
        expect(within(box).getByText('Sale').closest('div')).toHaveTextContent('hoy a las 3:10 p. m.');
        expect(within(box).getByRole('heading', { name: 'Así lo verá tu cliente' })).toBeInTheDocument();
        expect(within(box).getByText('Te extrañamos')).toBeInTheDocument();
        expect(within(box).getByText(/Léelo antes de aprobar/)).toBeInTheDocument();
        // Abrirla no hace nada: solo se preparó.
        expect(of('/prepare').map((c) => c.path)).toEqual(['home/brief/insight%3Ains_1/prepare']);
        expect(of('/apply')).toEqual([]);

        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));
        expect(await within(box).findByText('Lista: sale hoy a las 3:10 p. m. para 47 personas.')).toBeInTheDocument();
        expect(of('/apply')[0]?.body).toEqual({ mode: 'approve', input: {}, seen: { subject: 'abc', people: 47 } });
        expect(within(box).getByRole('link', { name: 'Abrir la campaña' })).toHaveAttribute('href', '/w/ws_1/campanas/cmp_1');
        expect(within(box).queryByRole('button', { name: 'Aprobar' })).toBeNull();

        await user.click(within(box).getByRole('button', { name: 'Deshacer' }));
        expect(await within(box).findByText('Listo: no se le envía a nadie.')).toBeInTheDocument();
        expect(of('/undo').map((c) => c.path)).toEqual(['home/brief/insight%3Ains_1/undo']);
        expect(within(box).queryByRole('button', { name: 'Deshacer' })).toBeNull();
    });

    it('la IA escribe el mensaje una sola vez, a la vista; mientras tanto no se aprueba', async () => {
        let write: (value: Response) => void = () => undefined;
        const { of } = hub({
            prepare: (input) => (input.write === true ? new Promise<Response>((done) => (write = done)) : opened({ writing: true })),
        });
        const user = open();

        const box = await dialog('Un correo para quienes dejaron de comprar');
        expect(await within(box).findByText('La IA está escribiendo el mensaje…')).toBeInTheDocument();
        // Las cifras ya se ven; el texto de la galería no se muestra para cambiarlo un segundo después.
        expect(within(box).getByText('Le llega a')).toBeInTheDocument();
        expect(within(box).queryByText('Te extrañamos')).toBeNull();
        expect(within(box).getByRole('button', { name: 'Aprobar' })).toHaveAttribute('aria-disabled', 'true');

        write(json(opened({ preview: { kind: 'email', subject: 'Tu sonrisa te espera', preheader: null, html: '<p>Hola</p>' }, seen: { subject: 'abc', people: 47, message: 'ia' } })));
        expect(await within(box).findByText('Tu sonrisa te espera')).toBeInTheDocument();
        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));
        await waitFor(() => expect(of('/apply')[0]?.body.seen).toEqual({ subject: 'abc', people: 47, message: 'ia' }));
        expect(of('/prepare').map((c) => c.body.input)).toEqual([{}, { write: true }]);
        // «Aprobar» nunca le pide a la IA que escriba.
        expect(of('/apply')[0]?.body.input).toEqual({});
    });

    it('si la IA no puede, queda el mensaje de la galería y se puede aprobar igual', async () => {
        const { of } = hub({ prepare: (input) => (input.write === true ? json({ message: 'Error' }, 500) : opened({ writing: true })) });
        const user = open();
        const box = await dialog('Un correo para quienes dejaron de comprar');
        expect(await within(box).findByText('Te extrañamos')).toBeInTheDocument();
        expect(within(box).queryByRole('alert')).toBeNull();
        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));
        expect(await within(box).findByText(/^Lista: sale hoy/)).toBeInTheDocument();
        expect(of('/prepare')).toHaveLength(2);
    });

    it('si cambió desde que la abrió, lo dice y muestra las cifras nuevas antes de aprobar', async () => {
        const now = { ...opened({ figures: [{ key: 'people', label: 'Le llega a', value: '12 personas' }], seen: { subject: 'abc', people: 12 } }), changed: true };
        const { of } = hub({ prepare: () => opened(), apply: (_, times) => (times === 1 ? now : { result: result({ message: 'Lista: sale hoy para 12 personas.' }) }) });
        const user = open();
        const box = await dialog('Un correo para quienes dejaron de comprar');
        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));

        expect(await within(box).findByText(/Cambió desde que la abriste/)).toBeInTheDocument();
        expect(within(box).getByText('Le llega a').closest('div')).toHaveTextContent('12 personas');
        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));
        expect(await within(box).findByText('Lista: sale hoy para 12 personas.')).toBeInTheDocument();
        expect(of('/apply').map((c) => c.body.seen?.people)).toEqual([47, 12]);
    });

    it('con los dos canales se elige por dónde, y se aprueba lo que se ve', async () => {
        const channel = (value: string) => [{ name: 'channel', label: 'Por dónde', value, options: [{ value: 'email', label: 'Correo' }, { value: 'whatsapp', label: 'WhatsApp' }] }];
        const { of } = hub({
            prepare: (input) =>
                input.channel === 'whatsapp'
                    ? opened({ title: 'Un WhatsApp para quienes dejaron de comprar', choices: channel('whatsapp'), preview: { kind: 'whatsapp', text: 'Hola, Laura', footer: 'Responde NO para no recibir más', buttons: [{ type: 'URL', text: 'Reservar', url: 'https://sonrisa.co' }] }, seen: { subject: 'abc', channel: 'whatsapp' } })
                    : opened({ choices: channel('email') }),
        });
        const user = open();
        const box = await dialog('Un correo para quienes dejaron de comprar');
        await user.click(within(within(box).getByRole('radiogroup', { name: 'Por dónde' })).getByRole('radio', { name: 'WhatsApp' }));
        await dialog('Un WhatsApp para quienes dejaron de comprar');
        expect(within(box).getByText('Hola, Laura')).toBeInTheDocument();
        expect(within(box).getByText('Reservar')).toBeInTheDocument();
        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));
        await waitFor(() => expect(of('/apply')[0]?.body).toEqual({ mode: 'approve', input: { channel: 'whatsapp' }, seen: { subject: 'abc', channel: 'whatsapp' } }));
    });

    it('«Cambiar» deja el borrador y abre el editor; «Atrás» no vuelve a la hoja', async () => {
        const { of } = hub({ prepare: () => opened(), apply: () => ({ result: result({ message: 'Quedó como borrador con todo puesto.', to: 'campanas/cmp_1/editar?paso=message', go: true, undo: false }) }) });
        const user = open();
        await user.click(within(await dialog('Un correo para quienes dejaron de comprar')).getByRole('button', { name: 'Cambiar' }));
        await waitFor(() => expect(where()).toBe('/w/ws_1/campanas/cmp_1/editar?paso=message'));
        expect(of('/apply')[0]?.body.mode).toBe('edit');
        expect(await screen.findByText('Quedó como borrador con todo puesto.')).toBeInTheDocument();
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('un error al aprobar se dice junto al botón y se puede intentar otra vez', async () => {
        hub({ prepare: () => opened(), apply: (_, times) => (times === 1 ? json({ message: 'Alguien de tu equipo lo está preparando ahora.', errors: { key: ['Alguien de tu equipo lo está preparando ahora.'] } }, 422) : { result: result() }) });
        const user = open();
        const box = await dialog('Un correo para quienes dejaron de comprar');
        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));
        expect(await within(box).findByRole('alert')).toHaveTextContent('Alguien de tu equipo lo está preparando ahora.');
        await user.click(within(box).getByRole('button', { name: 'Aprobar' }));
        expect(await within(box).findByText(/^Lista: sale hoy/)).toBeInTheDocument();
        expect(within(box).queryByRole('alert')).toBeNull();
    });

    it('lo que la frena se dice con su salida: una acción ahí mismo o la pantalla donde se arregla', async () => {
        const blocked = { text: 'Para enviar una promoción por WhatsApp, Meta tiene que aprobar antes el mensaje.', action: { label: 'Enviárselo a Meta', mode: 'submit_template' } };
        const { of } = hub({
            prepare: (_, times) => (times === 1 ? opened({ blocked }) : opened()),
            apply: () => ({ result: result({ status: 'pending', message: 'Meta ya lo aprobó: la campaña quedó lista para aprobar.', to: null, to_label: null, undo: false, more: 'Verla y aprobar' }) }),
        });
        const user = open();
        const box = await dialog('Un correo para quienes dejaron de comprar');
        expect(within(box).getByText(blocked.text)).toBeInTheDocument();
        expect(within(box).queryByRole('button', { name: 'Aprobar' })).toBeNull();
        await user.click(within(box).getByRole('button', { name: 'Enviárselo a Meta' }));
        expect(await within(box).findByText(/^Meta ya lo aprobó/)).toBeInTheDocument();
        expect(of('/apply')[0]?.body.mode).toBe('submit_template');
        // Lo que sigue se hace ahí mismo: la hoja se prepara otra vez.
        await user.click(within(box).getByRole('button', { name: 'Verla y aprobar' }));
        expect(await within(box).findByRole('button', { name: 'Aprobar' })).toBeEnabled();
        cleanup();

        hub({ prepare: () => opened({ blocked: { text: 'Falta por dónde enviarla.', action: { label: 'Conectar WhatsApp', to: 'conexiones?tarjeta=whatsapp' } }, edit: null }) });
        open();
        expect(await screen.findByRole('link', { name: 'Conectar WhatsApp' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=whatsapp');
    });

    it('prender algo que da un cupón: se ve de cuánto es, se cambia o se quita, y se prende con eso', async () => {
        const discount = { percent: 10, label: 'un cupón del 10 %', expires_in_days: 2, removable: true, editable: true, to: null, chosen: null };
        const { of } = hub({
            prepare: (input) =>
                opened({
                    title: 'Prende «Recupera carritos»',
                    figures: [],
                    steps: ['Espera una hora.', input.discount === 0 ? 'Le recuerda lo que dejó.' : `Le manda un cupón del ${Number(input.discount ?? 10)} %.`],
                    preview: { kind: 'messages', messages: [{ channel: 'ai', template: null, text: '¿Te ayudo a terminar?' }] },
                    discount,
                    approve: { label: 'Prender' },
                    edit: { label: 'Cambiar', to: 'estrategias/abandoned_cart' },
                    seen: { subject: 'abc', discount: Number(input.discount ?? 10) },
                }),
        });
        const user = open('strategy:abandoned_cart');
        const box = await dialog('Prende «Recupera carritos»');
        expect(within(box).getByText('Cada persona recibe un cupón del 10 %, que vence en 2 días.')).toBeInTheDocument();
        expect(within(box).getByText('Le manda un cupón del 10 %.')).toBeInTheDocument();
        expect(within(box).getByRole('link', { name: 'Cambiar' })).toHaveAttribute('href', '/w/ws_1/estrategias/abandoned_cart');

        await user.click(within(box).getByRole('button', { name: /^Cambiar el descuento/ }));
        const percent = within(box).getByLabelText('Porcentaje de descuento');
        await user.clear(percent);
        await user.type(percent, '150');
        expect(within(box).getByText('Escribe un número entero entre 1 y 100.')).toBeInTheDocument();
        expect(within(box).getByRole('button', { name: 'Prender' })).toBeDisabled();
        await user.clear(percent);
        await user.type(percent, '15');
        // Lo que se prende es lo que se ve: hasta que llegue la hoja con el 15 % no se puede prender.
        expect(within(box).getByRole('button', { name: 'Prender' })).toHaveAttribute('aria-disabled', 'true');
        expect(await within(box).findByText('Le manda un cupón del 15 %.')).toBeInTheDocument();
        await user.click(within(box).getByRole('button', { name: 'Prender' }));
        await waitFor(() => expect(of('/apply')[0]?.body).toEqual({ mode: 'approve', input: { discount: 15 }, seen: { subject: 'abc', discount: 15 } }));
    });

    it('un cambio en algo que ya funciona muestra el antes y el después', async () => {
        hub({ prepare: () => opened({ title: 'Escribir antes en «Carrito abandonado»', figures: [], preview: null, changes: [{ label: 'Primer mensaje', before: 'A las 24 horas', after: 'A la hora' }], approve: { label: 'Aplicar' } }) });
        open('flow_change:1');
        const box = await dialog('Escribir antes en «Carrito abandonado»');
        const row = within(box).getByText('Primer mensaje').closest('li');
        expect(row).toHaveTextContent(/Antes.*A las 24 horas.*Después.*A la hora/);
        expect(within(box).getByRole('button', { name: 'Aplicar' })).toBeEnabled();
        expect(within(box).queryByRole('heading', { name: 'Así lo verá tu cliente' })).toBeNull();
    });

    it('quien no puede aprobar se la deja a quien administra, y quien administra ve quién se la dejó', async () => {
        const { of } = hub({ prepare: () => opened({ approve: null, edit: null, request: { label: 'Dejársela a quien administra' } }), apply: () => ({ result: result({ message: 'Listo: le avisamos a quien administra el negocio para que lo apruebe.', to: null, to_label: null, undo: false }) }) });
        const user = open();
        const box = await dialog('Un correo para quienes dejaron de comprar');
        expect(within(box).queryByRole('button', { name: 'Aprobar' })).toBeNull();
        await user.click(within(box).getByRole('button', { name: 'Dejársela a quien administra' }));
        expect(await within(box).findByText(/le avisamos a quien administra el negocio/)).toBeInTheDocument();
        expect(of('/apply')[0]?.body.mode).toBe('request');
        cleanup();

        // Quien ya la dejó no la vuelve a pedir.
        hub({ prepare: () => opened({ approve: null, edit: null, request: { label: 'Dejársela a quien administra' } }, { requested: { by: 'Ana', at: '2026-12-10T14:00:00Z', mine: true } }) });
        open();
        const again = await dialog('Un correo para quienes dejaron de comprar');
        expect(within(again).getByText(/Ya se la dejaste a quien administra/)).toBeInTheDocument();
        expect(within(again).queryByRole('button', { name: 'Dejársela a quien administra' })).toBeNull();
        cleanup();

        hub({ prepare: () => opened({}, { requested: { by: 'Marta Ruiz', at: '2026-12-10T14:00:00Z', mine: false } }) });
        open();
        const boss = await dialog('Un correo para quienes dejaron de comprar');
        expect(within(boss).getByText('Marta Ruiz te la dejó para que la revises.')).toBeInTheDocument();
        expect(within(boss).getByRole('button', { name: 'Aprobar' })).toBeEnabled();
    });
});

describe('contestarle al agente desde «Para hoy»', () => {
    const question = (patch: Record<string, unknown> = {}) => ({
        id: 'aqs_1',
        question: '¿Atienden los domingos?',
        kind: 'unknown',
        target: 'faq',
        status: 'pending',
        why: 'Lo preguntaron y no encontró el horario.',
        situation: '¿Abren los domingos?',
        examples: ['Hola, ¿el domingo abren?'],
        team: null,
        proposed_answer: null,
        answer: null,
        saved_as: null,
        result_id: null,
        asks: 3,
        origin: 'ai',
        created_at: null,
        answered_at: null,
        save_as: 'faq',
        max: 5000,
        ...patch,
    });
    const asks = (patch: Record<string, unknown> = {}) =>
        opened({
            title: 'Enséñale a tu agente',
            summary: null,
            figures: [],
            preview: null,
            question: question(patch) as FixSheetData['question'],
            notes: ['Queda en sus preguntas frecuentes y la usa desde ya.'],
            approve: { label: 'Enseñárselo' },
            decline: { label: 'Que lo atienda mi equipo' },
            edit: { label: 'Guardarla en otro lugar', to: 'bandeja/agente?seccion=revisar&parte=preguntas' },
            seen: { subject: 'aqs_1' },
        });

    it('se contesta ahí mismo y sigue con la otra pregunta', async () => {
        const { of } = hub({
            prepare: (_, times) => (times === 1 ? asks() : asks({ id: 'aqs_2', question: '¿Tienen parqueadero?' })),
            apply: () => ({ result: result({ message: 'Listo: tu agente ya lo sabe.', to: 'bandeja/agente?seccion=conocimiento', to_label: 'Ver lo que sabe', undo: false, more: 'Contestar la siguiente' }) }),
        });
        const user = open('agent_questions');
        const box = await dialog('Enséñale a tu agente');
        expect(within(box).getByText('¿Atienden los domingos?')).toBeInTheDocument();
        expect(within(box).getByText('Lo preguntaron 3 veces')).toBeInTheDocument();

        // Sin respuesta no se enseña nada, y lo dice en el campo.
        await user.click(within(box).getByRole('button', { name: 'Enseñárselo' }));
        expect(within(box).getByLabelText('Tu respuesta')).toHaveAccessibleDescription(/Escribe la respuesta/);
        expect(of('/apply')).toEqual([]);

        await user.type(within(box).getByLabelText('Tu respuesta'), 'No, de lunes a sábado.');
        expect(hasUnsaved()).toBe(true);
        await user.click(within(box).getByRole('button', { name: 'Enseñárselo' }));
        expect(await within(box).findByText('Listo: tu agente ya lo sabe.')).toBeInTheDocument();
        expect(of('/apply')[0]?.body).toEqual({ mode: 'approve', input: { answer: 'No, de lunes a sábado.' }, seen: { subject: 'aqs_1' } });
        expect(hasUnsaved()).toBe(false);

        await user.click(within(box).getByRole('button', { name: 'Contestar la siguiente' }));
        expect(await within(box).findByText('¿Tienen parqueadero?')).toBeInTheDocument();
        expect(within(box).getByLabelText('Tu respuesta')).toHaveValue('');
    });

    it('propone lo que respondió el equipo, avisa si choca con lo que ya sabe y dice en el campo lo que está mal', async () => {
        const conflict = { ref: 'faq_9', type: 'faq', label: 'Horario', text: 'Abrimos todos los días.', relation: 'conflict', replaceable: true, reason: null };
        const { of } = hub({
            prepare: () => asks({ proposed_answer: 'De lunes a sábado, de 8 a 6.', team: 'Los domingos no abrimos.' }),
            knowledge: { conflicts: [conflict] },
            apply: () => json({ message: 'Ya le enseñaste esto.', errors: { answer: ['Ya le enseñaste esto.'] } }, 422),
        });
        const user = open('agent_questions');
        const box = await dialog('Enséñale a tu agente');
        expect(within(box).getByLabelText('Tu respuesta')).toHaveValue('De lunes a sábado, de 8 a 6.');
        // Lo que ya venía escrito no es de la persona: cerrar no pierde nada.
        expect(hasUnsaved()).toBe(false);
        await user.click(within(box).getByRole('button', { name: 'Enseñárselo' }));
        await user.click(await screen.findByRole('button', { name: /^Reemplazar/ }));
        await waitFor(() => expect(of('/apply')[0]?.body.input).toEqual({ answer: 'De lunes a sábado, de 8 a 6.', replaces: ['faq_9'] }));
        await waitFor(() => expect(within(box).getByLabelText('Tu respuesta')).toHaveAccessibleDescription(/Ya le enseñaste esto/));
    });

    it('«Que lo atienda mi equipo» no pide respuesta', async () => {
        const { of } = hub({ prepare: () => asks(), apply: () => ({ result: result({ message: 'Listo: cuando le pregunten eso, pasa el chat a tu equipo.', undo: false }) }) });
        const user = open('agent_questions');
        await user.click(within(await dialog('Enséñale a tu agente')).getByRole('button', { name: 'Que lo atienda mi equipo' }));
        expect(await screen.findByText(/pasa el chat a tu equipo/)).toBeInTheDocument();
        expect(of('/apply')[0]?.body).toEqual({ mode: 'decline', input: {}, seen: { subject: 'aqs_1' } });
    });

    it('una respuesta a medio escribir pregunta antes de perderse', async () => {
        hub({ prepare: () => asks() });
        const user = open('agent_questions');
        const box = await dialog('Enséñale a tu agente');
        await user.type(within(box).getByLabelText('Tu respuesta'), 'No abrimos');
        await user.click(within(box).getByRole('button', { name: 'Cerrar' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Seguir editando' }));
        expect(within(box).getByLabelText('Tu respuesta')).toHaveValue('No abrimos');
        await user.click(within(box).getByRole('button', { name: 'Cerrar' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Cerrar sin guardar' }));
        await waitFor(() => expect(where()).toBe('/w/ws_1'));
        expect(hasUnsaved()).toBe(false);
    });
});

describe('abrir y cerrar', () => {
    it('lo que ya no está pendiente lo dice, con lo que quedó hecho', async () => {
        hub({ prepare: () => ({ gone: true, done: result({ undo: false }) }) });
        open();
        const box = await dialog('Esto ya está resuelto');
        expect(within(box).getByText(/^Lista: sale hoy/)).toBeInTheDocument();
        expect(within(box).getByRole('link', { name: 'Abrir la campaña' })).toBeInTheDocument();
        cleanup();

        hub({ prepare: () => ({ gone: true, done: null }) });
        const user = open();
        const plain = await dialog('Esto ya no está pendiente');
        expect(within(plain).getByText(/^Alguien de tu equipo ya lo arregló/)).toBeInTheDocument();
        await user.click(within(plain).getAllByRole('button', { name: 'Cerrar' })[0] as HTMLElement);
        await waitFor(() => expect(where()).toBe('/w/ws_1'));
    });

    it('un punto que se arregla en otra pantalla lleva directo a ella', async () => {
        hub({ prepare: () => ({ point: point({ key: 'payments_review', fix: { kind: 'link', to: 'cobros?estado=revisar' } }), sheet: null, requested: null }) });
        open('payments_review');
        await waitFor(() => expect(where()).toBe('/w/ws_1/cobros?estado=revisar'));
    });

    it('si no se pudo preparar, se intenta otra vez ahí mismo', async () => {
        hub({ prepare: (_, times) => (times === 1 ? json({ message: 'Bad Gateway' }, 502) : opened()) });
        const user = open();
        await user.click(await screen.findByRole('button', { name: 'Reintentar' }));
        expect(await dialog('Un correo para quienes dejaron de comprar')).toBeInTheDocument();
    });

    it('al cerrarla se vuelve a donde se estaba, sin dejar la hoja en el historial', async () => {
        hub({ prepare: () => opened() });
        // Desde el Inicio, el botón del punto suma un paso: cerrar es volver atrás.
        const user = open('insight:ins_1', { entries: ['/w/ws_1', { pathname: '/w/ws_1', search: '?punto=insight%3Ains_1', state: { fix: true, title: 'x' } }] });
        await user.click(within(await dialog('Un correo para quienes dejaron de comprar')).getByRole('button', { name: 'Cerrar' }));
        await waitFor(() => expect(where()).toBe('/w/ws_1'));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('quien no ve el Inicio no la abre ni la pide', async () => {
        const { calls } = hub({ prepare: () => opened() });
        open('insight:ins_1', { abilities: ['viewWorkspace', 'useInbox'] as Workspace['abilities'] });
        await new Promise((done) => setTimeout(done, 30));
        expect(calls).toEqual([]);
        expect(screen.queryByRole('dialog')).toBeNull();
    });
});
