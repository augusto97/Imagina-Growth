import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ImportPreview, ImportTotals, LeadImport, Match } from './api';
import { ImportRunPage } from './ImportRunPage';
import { ImportStartPage } from './ImportStartPage';

/* «Traer mi embudo» (0.92.0): subir el archivo, decir qué es cada cosa, ver cómo queda, traerlo y deshacerlo. */

const workspace = {
    id: 'ws_1',
    name: 'Taller La 23',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    abilities: ['viewWorkspace', 'manageServices', 'manageMembers'],
    capabilities: { store: false, services: true },
} as unknown as Workspace;

const totals = (more: Partial<ImportTotals> = {}): ImportTotals => ({ rows: 0, open: 0, won: 0, lost: 0, completed: 0, kept: 0, joined: 0, repeated: 0, known: 0, skipped: 0, rejected: 0, incomplete: 0, new_people: 0, known_people: 0, ...more });

const match: Match = {
    order: 'dmy',
    order_known: true,
    example: null,
    currency: 'COP',
    currency_known: true,
    country: 'CO',
    existing: 'complete',
    pipelines: [{ name: 'Ventas', to: 'lpl_1', rows: 40 }],
    stages: [
        { pipeline: 'Ventas', name: 'Primer contacto', rows: 12, open: 12, to: 'new' },
        { pipeline: 'Ventas', name: 'Medición', rows: 5, open: 5, to: 'create' },
    ],
    statuses: [{ name: 'Archivada', rows: 3, to: 'lost' }],
    owners: [{ name: 'Marta R.', rows: 20, to: null }],
    reasons: [{ name: 'muy caro', rows: 4, to: 'Precio' }],
};

const draft: LeadImport = {
    id: 'lim_1',
    source: 'kommo',
    program: 'Kommo',
    filename: 'leads.csv',
    people_filename: null,
    status: 'draft',
    by: 'Paola',
    totals: totals(),
    created_at: '2026-12-24T15:00:00Z',
    started_at: null,
    finished_at: null,
    undo_until: null,
    undone_at: null,
    can_resume: false,
    can_discard: true,
    rows: 40,
    done: 0,
    truncated: false,
    untitled: false,
    unread: [],
    other_sheets: [],
    same_file: null,
    columns: [
        { name: 'Lead title', filled: 40, examples: ['Cocina integral'], is: 'title' },
        { name: 'Contact', filled: 40, examples: ['Ana Ruiz'], is: 'contact_name' },
        { name: 'Work phone', filled: 38, examples: ['300 123 4567'], is: 'phone' },
        { name: 'Mobile phone', filled: 4, examples: ['310 555 1212'], is: 'phone' },
        { name: 'Sale', filled: 30, examples: ['1250000'], is: 'value' },
        { name: 'Budget', filled: 6, examples: ['900000'], is: 'note' },
        { name: 'Closest task', filled: 0, examples: [], is: 'next_step' },
    ],
    people_columns: [],
    people_rows: 0,
    fields: { deals: ['title', 'value', 'contact_name', 'phone', 'email', 'next_step', 'note', 'ignore'], people: ['contact_name', 'phone', 'email', 'contact_id', 'note', 'ignore'], many: ['phone', 'email', 'note', 'ignore'] },
    match,
    here: {
        pipelines: [
            {
                id: 'lpl_1',
                name: 'Ventas',
                stages: [
                    { key: 'new', label: 'Nuevo', kind: 'open' },
                    { key: 'quoted', label: 'Cotizado', kind: 'open' },
                    { key: 'won', label: 'Ganado', kind: 'won' },
                    { key: 'lost', label: 'Perdido', kind: 'lost' },
                ],
            },
            { id: 'lpl_2', name: 'Mantenimiento', stages: [{ key: 'new', label: 'Nuevo', kind: 'open' }] },
        ],
        team: [{ id: 'usr_1', name: 'Marta Ramírez' }],
        reasons: ['Precio', 'No respondió'],
        currency: 'COP',
    },
    missing: [],
    preview: null,
    issues: [],
    issues_file: false,
    undo: null,
    board: null,
};

const preview: ImportPreview = {
    totals: totals({ rows: 40, open: 17, won: 14, lost: 5, completed: 2, rejected: 2, joined: 1, new_people: 30, known_people: 4 }),
    issues: [
        { row: '9', kind: 'rejected', message: 'No hay un teléfono ni un correo.' },
        { row: '12', kind: 'joined', message: 'La sigue «Cocina integral».' },
    ],
    notices: ['Hay valores en USD: se pasan a COP.'],
    pipelines: [
        {
            id: 'lpl_1',
            name: 'Ventas',
            stages: [
                { key: 'new', label: 'Nuevo', kind: 'open', new: false, count: 12, value: '18000000.00' },
                { key: 'medicion', label: 'Medición', kind: 'open', new: true, count: 5, value: '9000000.00' },
            ],
        },
    ],
    sample: [{ row: '2', name: 'Ana Ruiz', title: 'Cocina integral', state: 'open', stage: 'Nuevo', value: '1250000.00', owner: null, known: true, phone: true, created_at: '2026-10-02T17:00:00Z', closed_at: null, next_step_at: null }],
    unused_people: 0,
    currency: 'COP',
};

const ready: LeadImport = { ...draft, status: 'ready', preview, issues_file: true };
const brought: LeadImport = {
    ...draft,
    status: 'completed',
    columns: [],
    fields: null,
    match: null,
    here: null,
    preview,
    totals: totals({ rows: 40, open: 17, won: 14, lost: 5, new_people: 30, rejected: 2 }),
    issues: [{ row: '9', kind: 'rejected', message: 'No hay un teléfono ni un correo.' }],
    issues_file: true,
    started_at: '2026-12-24T15:10:00Z',
    finished_at: '2026-12-24T15:11:00Z',
    undo_until: '2026-12-31T15:11:00Z',
    done: 40,
    can_discard: false,
};

function Where() {
    const { pathname, search } = useLocation();
    return <output data-testid="where">{pathname + search}</output>;
}
const where = () => screen.getByTestId('where').textContent;

function mount(path: string, abilities = workspace.abilities) {
    const mine = { ...workspace, abilities };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace: mine, me: { workspaces: [mine] } as never }}>
                    <Where />
                    <Routes>
                        <Route path="/w/ws_1/leads/importar" element={<ImportStartPage />} />
                        <Route path="/w/ws_1/leads/importar/:importId" element={<ImportRunPage />} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

/** El servidor de mentira: guarda lo que cambia y responde como el de verdad. */
function serve(first: LeadImport, list: LeadImport[] = []) {
    let job = first;
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.endsWith('/leads/imports') ? { data: list } : job));
    const patch = vi.spyOn(api, 'patch').mockImplementation((_url: string, change?: unknown) => {
        const next = change as { columns?: string[]; order?: 'dmy' | 'mdy'; existing?: Match['existing'] };
        job = {
            ...job,
            status: 'draft',
            preview: null,
            columns: job.columns.map((c, i) => ({ ...c, is: next.columns?.[i] ?? c.is })),
            missing: job.missing.filter((gap) => gap.what !== 'order' || next.order === undefined),
            match: job.match === null ? null : { ...job.match, order: next.order ?? job.match.order, existing: next.existing ?? job.match.existing },
        };
        return Promise.resolve(job);
    });
    const post = vi.spyOn(api, 'post').mockImplementation((url: string) => {
        if (url.endsWith('/check')) job = { ...job, status: 'ready', preview };
        if (url.endsWith('/start')) job = { ...job, status: 'running', started_at: '2026-12-24T15:10:00Z', done: 10 };
        if (url.endsWith('/undo')) job = { ...job, status: 'undoing' };
        return Promise.resolve(job);
    });
    const remove = vi.spyOn(api, 'delete').mockResolvedValue(undefined);
    return { get, patch, post, remove, set: (next: LeadImport) => (job = next) };
}

const upload = (reply: unknown, status = 201) => vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify(reply), { status, headers: { 'Content-Type': 'application/json' } }));
const csv = (name = 'leads.csv') => new File(['Lead title,Contact'], name, { type: 'text/csv' });
const step = (name: string) => `/w/ws_1/leads/importar/lim_1?paso=${name}`;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    document.cookie = 'XSRF-TOKEN=token';
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('subir el archivo', () => {
    it('dice cómo bajarlo de ese programa y manda los dos archivos', async () => {
        serve(draft);
        const sent = upload(draft);
        mount('/w/ws_1/leads/importar');
        await userEvent.click(await screen.findByRole('radio', { name: 'Kommo' }));
        expect(screen.getByRole('heading', { name: 'Cómo bajar el archivo de Kommo' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver la ayuda de Kommo' }).getAttribute('href')).toBe('https://support.kommo.com/docs/data-export');
        expect(screen.getByText(/en tu cuenta pueden estar en español/)).toBeTruthy();

        await userEvent.upload(screen.getByLabelText('El archivo de las ventas', { selector: 'input' }), csv());
        await userEvent.upload(screen.getByLabelText(/El archivo de los contactos/, { selector: 'input' }), csv('contacts.csv'));
        await userEvent.click(screen.getByRole('button', { name: 'Leer el archivo' }));

        await waitFor(() => expect(where()).toBe('/w/ws_1/leads/importar/lim_1'));
        const form = sent.mock.calls[0]?.[1]?.body as FormData;
        expect(sent.mock.calls[0]?.[0]).toBe('/api/w/ws_1/leads/imports');
        expect([form.get('source'), (form.get('file') as File).name, (form.get('people_file') as File).name]).toEqual(['kommo', 'leads.csv', 'contacts.csv']);
        expect(await screen.findByRole('heading', { name: 'Qué es cada columna' })).toBeTruthy();
    });

    it('sin programa, sin archivo o con uno muy pesado no manda nada y dice qué falta', async () => {
        serve(draft);
        const sent = upload(draft);
        mount('/w/ws_1/leads/importar');
        await userEvent.click(await screen.findByRole('button', { name: 'Leer el archivo' }));
        expect(screen.getByText('Elige primero de dónde vienes.')).toBeTruthy();
        expect(screen.getByText('Elige el archivo que bajaste.')).toBeTruthy();
        const big = csv();
        Object.defineProperty(big, 'size', { value: 21 * 1024 * 1024 });
        await userEvent.click(screen.getByRole('radio', { name: 'Otro programa' }));
        await userEvent.upload(screen.getByLabelText('El archivo de las ventas', { selector: 'input' }), big);
        await userEvent.click(screen.getByRole('button', { name: 'Leer el archivo' }));
        expect(screen.getByText(/pesa más de 20 MB/)).toBeTruthy();
        expect(sent).not.toHaveBeenCalled();
    });

    it('si el archivo no se puede leer, lo dice al lado del archivo', async () => {
        serve(draft);
        upload({ message: 'El archivo está vacío.', errors: { file: ['El archivo está vacío.'] } }, 422);
        mount('/w/ws_1/leads/importar');
        await userEvent.click(await screen.findByRole('radio', { name: 'Excel o Google Sheets' }));
        await userEvent.upload(screen.getByLabelText('El archivo de las ventas', { selector: 'input' }), csv());
        await userEvent.click(screen.getByRole('button', { name: 'Leer el archivo' }));
        expect(await screen.findByText('El archivo está vacío.')).toBeTruthy();
        expect(where()).toBe('/w/ws_1/leads/importar');
    });

    it('lo que quedó sin terminar sale con la página, no después: nada se corre bajo el dedo', async () => {
        serve(draft, [draft]);
        mount('/w/ws_1/leads/importar');
        expect(screen.queryByRole('radio', { name: 'Kommo' })).toBeNull();
        await screen.findByRole('radio', { name: 'Kommo' });
        expect(screen.getByText(`Dejaste «${draft.filename}» sin terminar`)).toBeVisible();
    });

    it('muestra lo que ya se trajo para seguirlo, y a quien no administra le dice a quién pedírselo', async () => {
        serve(draft, [draft, { ...brought, id: 'lim_0', filename: 'viejo.xlsx' }]);
        mount('/w/ws_1/leads/importar');
        const list = await screen.findByRole('list', { name: 'Lo que has traído' });
        expect(within(list).getByRole('link', { name: /leads\.csv.*Sin terminar/ }).getAttribute('href')).toBe('/w/ws_1/leads/importar/lim_1');
        expect(within(list).getByRole('link', { name: /viejo\.xlsx.*36 ventas.*Terminada/ })).toBeTruthy();
        cleanup();
        mount('/w/ws_1/leads/importar', ['viewWorkspace'] as never);
        expect(screen.getByText('Traer un embudo es de quien administra el negocio.')).toBeTruthy();
    });
});

describe('qué es cada columna', () => {
    it('no deja dos columnas para lo mismo, guarda lo que cambió y sigue', async () => {
        const server = serve(draft);
        mount(step('columnas'));
        const budget = await screen.findByLabelText('Qué es la columna «Budget»');
        // Dos teléfonos sí pueden salir de dos columnas.
        expect(screen.queryByText(/ya dice ser eso/)).toBeNull();
        await userEvent.selectOptions(budget, 'value');
        expect(screen.getByText('«Sale» ya dice ser eso: deja una de las dos.')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(server.patch).not.toHaveBeenCalled();
        // Un archivo de verdad trae cincuenta columnas: el foco va a la que está repetida.
        await waitFor(() => expect(document.activeElement).toBe(budget));
        await userEvent.selectOptions(screen.getByLabelText('Qué es la columna «Sale»'), 'ignore');
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        await waitFor(() => expect(where()).toBe(step('etapas')));
        expect(server.patch).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1', { columns: ['title', 'contact_name', 'phone', 'phone', 'ignore', 'value', 'next_step'] });
    });

    it('las columnas vacías van aparte y no cuentan', async () => {
        serve(draft);
        mount(step('columnas'));
        expect(await screen.findByText('5 ya tienen su lugar · 1 va a la nota de cada venta')).toBeTruthy();
        const empty = screen.getByLabelText('Qué es la columna «Closest task»').closest('details');
        expect([empty?.open, empty?.querySelector('summary')?.textContent]).toEqual([false, '1 columna vacíaNo traen nada en ninguna fila.']);
        expect(screen.getByLabelText('Qué es la columna «Budget»').closest('details')).toBeNull();
    });

    it('una fecha que se puede leer de dos formas se pregunta con las dos', async () => {
        const server = serve({ ...draft, match: { ...match, order: null, order_known: false, example: '03/04/2026' }, missing: [{ what: 'order', message: 'Di si primero va el día o el mes.' }] });
        mount(step('columnas'));
        expect(await screen.findByRole('group', { name: '¿Qué día es «03/04/2026»?' })).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(screen.getByText('Di si primero va el día o el mes.')).toBeTruthy();
        expect(where()).toBe(step('columnas'));
        await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('group', { name: '¿Qué día es «03/04/2026»?' })));
        await userEvent.click(screen.getByRole('radio', { name: '3 de abril de 2026' }));
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        await waitFor(() => expect(where()).toBe(step('etapas')));
        expect(server.patch).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1', { order: 'dmy' });
    });

    it('pregunta la moneda si el archivo no la dice en todos, y avisa si hay que pasarla', async () => {
        const user = userEvent.setup();
        const api = serve(draft);
        mount(step('columnas'));
        await screen.findByRole('heading', { name: 'Qué es cada columna' });
        expect(screen.queryByRole('combobox', { name: 'Los valores están en' })).toBeNull();
        cleanup();

        api.set({ ...draft, match: { ...match, currency_known: false } });
        mount(step('columnas'));
        const currency = await screen.findByRole('combobox', { name: 'Los valores están en' });
        expect(currency).toHaveValue('COP');
        expect(currency).toHaveAccessibleDescription('Si alguno dice otra moneda, se respeta.');
        await user.selectOptions(currency, 'USD');
        expect(currency).toHaveAccessibleDescription('Se pasan a COP con la tasa de la fecha de cada venta.');
        await user.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(api.patch).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1', { currency: 'USD' });
    });

    it('sin teléfono ni correo pide el archivo de los contactos y no pierde lo que se llevaba', async () => {
        const server = serve({ ...draft, missing: [{ what: 'reach', message: 'El archivo no trae el teléfono ni el correo de nadie.' }] });
        const sent = upload({ ...draft, people_filename: 'contacts.csv', people_rows: 30, people_columns: [{ name: 'Phone', filled: 30, examples: ['300 1'], is: 'phone' }] }, 200);
        mount(step('columnas'));
        expect(await screen.findByText('El archivo no trae el teléfono ni el correo de nadie.')).toBeTruthy();
        await userEvent.selectOptions(screen.getByLabelText('Qué es la columna «Budget»'), 'ignore');
        await userEvent.upload(screen.getByLabelText('El archivo de los contactos', { selector: 'input' }), csv('contacts.csv'));
        await userEvent.click(screen.getByRole('button', { name: 'Subir los contactos' }));
        await waitFor(() => expect(sent).toHaveBeenCalled());
        expect(server.patch).toHaveBeenCalledTimes(1);
        expect(sent.mock.calls[0]?.[0]).toBe('/api/w/ws_1/leads/imports/lim_1/people');
        expect(await screen.findByLabelText('Qué es la columna «Phone»')).toBeTruthy();
    });

    it('dice lo que conviene saber del archivo', async () => {
        serve({ ...draft, untitled: true, truncated: true, unread: ['leeme.pdf'], other_sheets: ['Resumen'], same_file: { id: 'lim_0', at: '2026-12-20T15:00:00Z' } });
        mount(step('columnas'));
        expect(await screen.findByText(/Este archivo ya lo trajiste el 20/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver esa vez' }).getAttribute('href')).toBe('/w/ws_1/leads/importar/lim_0');
        expect(screen.getByText(/no trae títulos/)).toBeTruthy();
        expect(screen.getByText(/pasa de 100\.000 filas/)).toBeTruthy();
        expect(screen.getByText(/leeme\.pdf/)).toBeTruthy();
        expect(screen.getByText(/Resumen/)).toBeTruthy();
    });
});

describe('con qué va cada cosa', () => {
    it('manda solo lo que cambió: la etapa, el estado, quién la atiende y el motivo', async () => {
        const server = serve(draft);
        mount(step('etapas'));
        await userEvent.selectOptions(await screen.findByLabelText('A dónde va la etapa «Medición»'), 'quoted');
        await userEvent.selectOptions(screen.getByLabelText('Qué quiere decir «Archivada»'), 'skip');
        await userEvent.selectOptions(screen.getByLabelText('Quién es «Marta R.» aquí'), 'usr_1');
        await userEvent.selectOptions(screen.getByLabelText('Con qué motivo queda «muy caro»'), '');
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        await waitFor(() => expect(where()).toBe(step('revisar')));
        expect(server.patch).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1', {
            stages: [{ pipeline: 'Ventas', name: 'Medición', to: 'quoted' }],
            statuses: [{ name: 'Archivada', to: 'skip' }],
            owners: [{ name: 'Marta R.', to: 'usr_1' }],
            reasons: [{ name: 'muy caro', to: null }],
        });
    });

    it('cambiar de embudo se guarda de una vez, para proponer sus etapas', async () => {
        const server = serve(draft);
        mount(step('etapas'));
        await userEvent.selectOptions(await screen.findByLabelText('Dónde entra el embudo «Ventas»'), 'lpl_2');
        await waitFor(() => expect(server.patch).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1', { pipelines: [{ name: 'Ventas', to: 'lpl_2' }] }));
    });

    it('dice ventas, y no abiertas, en la etapa que las da por ganadas o perdidas', async () => {
        serve(draft);
        mount(step('etapas'));
        const picker = await screen.findByLabelText('A dónde va la etapa «Medición»');
        const row = picker.closest('li');
        expect(row?.textContent).toContain('5 abiertas');
        await userEvent.selectOptions(picker, 'won');
        expect(row?.textContent).toContain('5 ventas');
        await userEvent.selectOptions(picker, 'skip');
        expect(row?.textContent).toContain('5 abiertas');
    });

    it('lo que falta en las columnas no deja el botón muerto: sigue y el último paso dice a dónde ir', async () => {
        serve({ ...draft, missing: [{ what: 'link', message: 'Los dos archivos no tienen con qué juntarse.' }] });
        mount(step('etapas'));
        await userEvent.click(await screen.findByRole('button', { name: 'Continuar' }));
        await waitFor(() => expect(where()).toBe(step('revisar')));
        expect(screen.getByText('Los dos archivos no tienen con qué juntarse.')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Volver' }));
        expect(where()).toBe(step('etapas'));
    });

    it('si no caben las etapas lo dice aquí y no sigue', async () => {
        serve({ ...draft, missing: [{ what: 'full', message: 'En «Ventas» no caben más de 12 etapas.' }] });
        mount(step('etapas'));
        const full = await screen.findByText('En «Ventas» no caben más de 12 etapas.');
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(where()).toBe(step('etapas'));
        await waitFor(() => expect(document.activeElement?.contains(full)).toBe(true));
    });
});

describe('cómo queda', () => {
    it('revisa sin que nadie lo pida, muestra el embudo y trae con el botón', async () => {
        const server = serve(draft);
        mount(step('revisar'));
        const board = await screen.findByRole('table', { name: 'Ventas' });
        expect(server.post.mock.calls.map(([url]) => url)).toEqual(['/api/w/ws_1/leads/imports/lim_1/check']);
        const stage = within(board).getByRole('row', { name: /Medición/ });
        expect(within(stage).getByText('Nueva')).toBeTruthy();
        expect(stage.textContent).toContain('9.000.000');
        expect(screen.getByText('Las ventas viejas quedan como historia: no suman en tus resultados.')).toBeTruthy();
        expect(screen.getByText('Hay valores en USD: se pasan a COP.')).toBeTruthy();
        expect(screen.getByText('Ya está aquí')).toBeTruthy();
        expect(screen.getByText(/^El orden de las etapas nuevas/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Traer mi embudo' }));
        expect(await screen.findByRole('progressbar', { name: 'Tu embudo está entrando' })).toBeTruthy();
        expect(screen.getByText('10 de 40 filas')).toBeTruthy();
        expect(screen.getByText('Puedes cerrar esta página: sigue solo.')).toBeTruthy();
    });

    it('dice cuántas se quedan por fuera, por qué y da el archivo para corregirlas', async () => {
        serve(ready);
        mount(step('revisar'));
        const rejected = await screen.findByRole('table', { name: 'Se quedan por fuera', hidden: true });
        expect(rejected.textContent).toContain('No hay un teléfono ni un correo.');
        expect(rejected.closest('details')?.querySelector('summary')?.textContent).toContain('Se quedan por fuera2');
        // Las que se completan no traen un renglón por fila: se dice cuántas y qué se les hace.
        expect(screen.getByText('Completan una venta que ya estaba aquí')).toBeTruthy();
        expect(screen.getByText(/Aquí ves las primeras 1/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Descargar esas filas' }).getAttribute('href')).toBe('/api/w/ws_1/leads/imports/lim_1/issues');
    });

    it('sin etapas nuevas no habla de su orden', async () => {
        serve({ ...ready, preview: { ...preview, pipelines: preview.pipelines.map((p) => ({ ...p, stages: p.stages.map((s) => ({ ...s, new: false })) })) } });
        mount(step('revisar'));
        await screen.findByRole('table', { name: 'Ventas' });
        expect(screen.queryByText(/^El orden de las etapas nuevas/)).toBeNull();
    });

    it('quien ya tiene una venta abierta aquí: se elige y se revisa otra vez', async () => {
        const server = serve(ready);
        mount(step('revisar'));
        expect(await screen.findByRole('group', { name: '2 personas ya tienen una venta abierta aquí' })).toBeTruthy();
        await userEvent.click(screen.getByRole('radio', { name: /No tocarla/ }));
        await waitFor(() => expect(server.post).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1/check'));
        expect(server.patch).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1', { existing: 'keep' });
    });

    it('con algo sin decidir no revisa: dice qué falta y lleva a arreglarlo', async () => {
        const server = serve({ ...draft, missing: [{ what: 'reach', message: 'Falta el teléfono o el correo.' }] });
        mount(step('revisar'));
        expect(await screen.findByText('Falta el teléfono o el correo.')).toBeTruthy();
        expect(server.post).not.toHaveBeenCalled();
        await userEvent.click(screen.getByRole('button', { name: 'Ir a las columnas' }));
        expect(where()).toBe(step('columnas'));
    });

    it('si no hay nada nuevo no ofrece traer', async () => {
        serve({ ...ready, preview: { ...preview, totals: totals({ rows: 40, known: 40 }), sample: [] } });
        mount(step('revisar'));
        expect(await screen.findByText('No hay ventas nuevas para traer')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /^Traer/ })).toBeNull();
        expect(screen.getByText('Ya las habías traído')).toBeTruthy();
    });

    it('si no alcanzó a empezar lo dice y deja intentarlo otra vez', async () => {
        const message = 'No alcanzó a empezar y no entró nada. Inténtalo otra vez.';
        serve({ ...ready, issues: [{ row: '', kind: 'start', message }] });
        mount(step('revisar'));
        expect(await screen.findByText(message)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Traer mi embudo' })).toBeEnabled();
    });

    it('descartar pide confirmación y vuelve al principio', async () => {
        const server = serve(draft);
        mount(step('columnas'));
        await userEvent.click(await screen.findByRole('button', { name: 'Descartar' }));
        await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Descartar' }));
        await waitFor(() => expect(where()).toBe('/w/ws_1/leads/importar'));
        expect(server.remove).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1');
    });
});

describe('cómo quedó', () => {
    it('lleva al embudo y deja deshacerlo hasta el día que dice', async () => {
        const server = serve(brought);
        mount('/w/ws_1/leads/importar/lim_1');
        expect(await screen.findByRole('heading', { name: 'Tu embudo ya está aquí' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ver mi embudo' }).getAttribute('href')).toBe('/w/ws_1/leads');
        expect(screen.getByText(/Puedes deshacerlo hasta el 31/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Deshacer' }));
        const dialog = await screen.findByRole('alertdialog');
        expect(dialog.textContent).toContain('Lo que tu equipo ya movió, escribió o cobró se queda');
        await userEvent.click(within(dialog).getByRole('button', { name: 'Deshacer' }));
        await waitFor(() => expect(server.post).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1/undo'));
        expect(await screen.findByRole('heading', { name: 'Estamos quitando lo que entró' })).toBeTruthy();
    });

    it('si entró en otro embudo, abre ese y no el principal', async () => {
        serve({ ...brought, board: 'lpl_9' });
        mount('/w/ws_1/leads/importar/lim_1');
        expect((await screen.findByRole('link', { name: 'Ver mi embudo' })).getAttribute('href')).toBe('/w/ws_1/leads?pipeline=lpl_9');
    });

    it('deshecho: dice qué se quitó, qué se quedó y por qué, con el enlace a cada venta', async () => {
        serve({ ...brought, status: 'undone', undo_until: null, undo: { leads: 33, kept_leads: 3, people: 28, kept_people: 2, restored: 4, stages: 1, kept_stages: ['Medición'], why: { moved: 2, worked: 1 }, left: [{ lead: 'ld_7', why: 'moved', name: 'Ana Ruiz', about: 'Cocina integral' }, { lead: 'ld_8', why: 'worked', name: null, about: null }] } });
        mount('/w/ws_1/leads/importar/lim_1');
        expect(await screen.findByRole('heading', { name: 'Quitamos lo que nadie había tocado' })).toBeTruthy();
        expect(screen.getByText(/se quedan, porque ya tienen ventas.*«Medición»/)).toBeTruthy();
        const [ana, nobody] = within(screen.getByRole('list', { name: 'Las ventas que se quedan' })).getAllByRole('listitem');
        expect(within(ana as HTMLElement).getByRole('link', { name: 'Ana Ruiz' }).getAttribute('href')).toBe('/w/ws_1/leads?lead=ld_7');
        expect(ana?.textContent).toContain('Cocina integral · Alguien ya la cambió');
        expect(within(nobody as HTMLElement).getByRole('link', { name: 'Sin nombre' }).getAttribute('href')).toBe('/w/ws_1/leads?lead=ld_8');
        expect(nobody?.textContent).toContain('Ya tiene una tarea, una cita, una cotización o un cobro');
        // Son tres y solo se listan dos: se dice cuántas de cada una.
        expect(screen.getByText('Aquí ves las primeras 2. Las demás están en tu embudo.')).toBeTruthy();
    });

    it('si se detuvo, sigue desde donde iba', async () => {
        const server = serve({ ...brought, status: 'failed', can_resume: true });
        mount('/w/ws_1/leads/importar/lim_1');
        expect(await screen.findByText('Se detuvo antes de terminar')).toBeTruthy();
        expect(screen.getByRole('heading', { name: 'Lo que entró' })).toBeVisible();
        expect(screen.queryByText('Lo que va a entrar')).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Seguir' }));
        await waitFor(() => expect(server.post).toHaveBeenCalledWith('/api/w/ws_1/leads/imports/lim_1/start'));
    });

    it('si la cola no pudo leer el archivo, lo dice y ofrece subir otro', async () => {
        serve({ ...brought, status: 'failed', started_at: null, undo_until: null, totals: totals(), issues: [{ row: '', kind: 'file', message: 'El archivo está vacío.' }], can_discard: true });
        mount('/w/ws_1/leads/importar/lim_1');
        expect(await screen.findByText('El archivo está vacío.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Subir otro archivo' }).getAttribute('href')).toBe('/w/ws_1/leads/importar');
    });
});
