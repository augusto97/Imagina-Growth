import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { dropDraft, readDraft, type SaveDraft, type SaveTarget, type SheetExport } from './exports';
import { SaveToSheetDialog } from './SaveToSheetDialog';
import { useSaveToSheet } from './useSaveToSheet';

/* «Guardar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): se termina sin leer nada y con las filas de verdad a la vista. */

const t = i18n.t.bind(i18n);
const workspace = (more: Partial<Workspace> = {}) =>
    ({ id: 'ws_1', name: 'Clínica Sol', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['manageWorkspace'], connections: { site: 'none', channels: [], sheets: true }, ...more }) as unknown as Workspace;

const overview = { connected: true, status: 'active', configured: true, picker: false, account: 'clinica@gmail.com', uses: { exports: 0, broken: 0, actions: 0 }, files: [] as { id: string; name: string }[] };
const choices = {
    subjects: [
        { subject: 'leads', name: 'Pacientes', pipelines: [{ id: 'lpl_a', name: 'Consultas' }, { id: 'lpl_b', name: 'Cirugías' }] },
        { subject: 'appointments', name: 'Citas', pipelines: [] },
        { subject: 'form', name: 'Formularios', pipelines: [] },
    ],
    forms: [
        { form: 'landing', form_id: 'lnd_1', form_key: null, name: 'Valoración gratis', where: null },
        { form: 'ad', form_id: 'las_1', form_key: '998', name: 'Cotiza', where: 'Clínica Sol' },
    ],
};
const preview = {
    what: 'Pacientes',
    file: 'Pacientes · Clínica Sol',
    columns: [
        { key: 'arrived_at', title: 'Llegó el', kind: 'datetime', chosen: true },
        { key: 'name', title: 'Nombre', kind: 'text', chosen: true },
        { key: 'value', title: 'Valor', kind: 'money', chosen: true },
        { key: 'city', title: 'Ciudad', kind: 'text', chosen: false },
    ],
    codes: ['P-4K2M', 'P-9XQ1'],
    rows: [
        ['24/12/2026 9:15', 'Marta Ruiz', '$ 250.000', 'Pereira'],
        ['23/12/2026 18:02', 'Juan Pérez', '', 'Cali'],
    ],
    counts: { 0: 0, 30: 42, 90: 120, 365: 800 },
    past_max: 40000,
};
const made: SheetExport = {
    id: 'shl_9',
    subject: 'leads',
    pipeline_id: null,
    form: null,
    form_id: null,
    form_key: null,
    what: 'Pacientes',
    file: { id: 'hoja_nueva', name: 'Pacientes · Clínica Sol' },
    tab: 'Pacientes',
    url: 'https://docs.google.com/spreadsheets/d/hoja_nueva/edit#gid=0',
    columns: [],
    status: 'on',
    closed: false,
    problem: null,
    waiting: null,
    rows: 0,
    progress: { done: 0, total: null },
    written_at: null,
    since: '2026-11-24T00:00:00-05:00',
};

function answers(map: { overview?: object; saved?: SheetExport[]; preview?: object | Error } = {}) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/preview?')) return map.preview instanceof Error ? Promise.reject(map.preview) : Promise.resolve({ ...preview, ...map.preview });
        if (path.endsWith('/choices')) return Promise.resolve(choices);
        if (path.endsWith('/exports')) return Promise.resolve({ data: map.saved ?? [], max: 20 });
        if (path.endsWith('/sheets')) return Promise.resolve({ ...overview, ...map.overview });
        return Promise.reject(new Error(`sin respuesta: ${path}`));
    });
}

const providers = (node: React.ReactNode, ws = workspace(), at = '/w/ws_1/leads?pipeline=lpl_b') => (
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <MemoryRouter initialEntries={[at]}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: ws, me: {} as never }}>{node}</WorkspaceContext.Provider>
            </TooltipProvider>
        </MemoryRouter>
    </QueryClientProvider>
);

const show = (props: { target?: SaveTarget; draft?: SaveDraft } = {}, at?: string) => render(providers(<SaveToSheetDialog open onOpenChange={() => undefined} {...props} />, undefined, at));
const press = async (name: string) => userEvent.click(await screen.findByRole('button', { name }));
const titles = () => screen.getAllByRole('columnheader').map((th) => th.textContent);

describe('Guardar en una hoja', () => {
    beforeEach(() => dropDraft('ws_1'));
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('se termina sin elegir nada: lo de fábrica ya sirve', async () => {
        answers();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: made });
        show();
        expect((await screen.findByRole<HTMLInputElement>('radio', { name: /Pacientes/ })).checked).toBe(true);
        await press(t('common.continue'));
        // Sin otra hoja que ofrecer no se pregunta en cuál: se ve cómo va a quedar, con sus filas de verdad.
        expect(await screen.findByText('Marta Ruiz')).toBeTruthy();
        expect(screen.getByText('P-4K2M')).toBeTruthy();
        expect(titles()).toEqual(['Código', 'Llegó el', 'Nombre', 'Valor']);
        expect(screen.getByText(/Pacientes, en la hoja nueva «Pacientes · Clínica Sol»/)).toBeTruthy();
        expect(screen.getByRole<HTMLInputElement>('radio', { name: '30 días' }).getAttribute('aria-checked')).toBe('true');
        expect(screen.getByText('De una vez llegan 42 filas. Lo nuevo entra solo.')).toBeTruthy();
        // Antes de empezar se dice qué lleva la hoja, junto al botón: en el celular lo de arriba queda por fuera.
        const start = screen.getByRole('button', { name: t('sheets.save.start') });
        expect(start.parentElement?.textContent).toContain(t('sheets.save.how.care'));
        expect(screen.getByText(new RegExp(t('sheets.save.how.copy')))).toBeTruthy();
        await press(t('sheets.save.start'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports', { subject: 'leads', days: 30, columns: ['arrived_at', 'name', 'value'] });
        // Listo: la hoja a un toque y dónde se ve después.
        expect(await screen.findByText(t('sheets.save.done.title'))).toBeTruthy();
        expect(screen.getByRole('link', { name: t('sheets.open') }).getAttribute('href')).toBe(made.url);
        expect(screen.getByRole('link', { name: t('sheets.save.done.seeLink') }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=sheets&hoja=shl_9');
    });

    it('desde una lista abre con lo suyo ya elegido; las columnas se mueven, se quitan y se agregan', async () => {
        const get = answers();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: made });
        show({ target: { subject: 'leads', pipeline_id: 'lpl_b' } });
        await screen.findByText('Marta Ruiz');
        expect(get.mock.calls.some(([path]) => path.endsWith('/preview?subject=leads&pipeline_id=lpl_b'))).toBe(true);
        await press(t('sheets.save.how.column', { title: 'Nombre' }));
        await userEvent.click(await screen.findByRole('menuitem', { name: t('sheets.save.how.left') }));
        expect(titles()).toEqual(['Código', 'Nombre', 'Llegó el', 'Valor']);
        await press(t('sheets.save.how.column', { title: 'Valor' }));
        // La última no se puede mover a la derecha.
        expect(screen.queryByRole('menuitem', { name: t('sheets.save.how.right') })).toBeNull();
        await userEvent.click(await screen.findByRole('menuitem', { name: t('sheets.save.how.remove') }));
        await press(t('sheets.save.how.add'));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Ciudad' }));
        expect(titles()).toEqual(['Código', 'Nombre', 'Llegó el', 'Ciudad']);
        expect(within(screen.getAllByRole('row')[1] as HTMLElement).getAllByRole('cell').map((td) => td.textContent)).toEqual(['P-4K2M', 'Marta Ruiz', '24/12/2026 9:15', 'Pereira']);
        await userEvent.click(screen.getByRole('radio', { name: 'Nada' }));
        expect(screen.getByText(t('sheets.save.how.sinceNone'))).toBeTruthy();
        await press(t('sheets.save.start'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports', { subject: 'leads', pipeline_id: 'lpl_b', days: 0, columns: ['name', 'arrived_at', 'city'] });
    });

    it('un formulario tiene que decir cuál', async () => {
        const get = answers();
        show();
        await userEvent.click(await screen.findByRole('radio', { name: /Formularios/ }));
        await press(t('common.continue'));
        expect(await screen.findByText(t('sheets.save.what.formNeeded'))).toBeTruthy();
        await userEvent.selectOptions(screen.getByLabelText(t('sheets.save.what.whichForm')), 'las_1/998');
        await press(t('common.continue'));
        await screen.findByText('Marta Ruiz');
        expect(get.mock.calls.some(([path]) => path.endsWith('/preview?subject=form&form=ad&form_id=las_1&form_key=998'))).toBe(true);
    });

    it('con hojas en uso pregunta en cuál, y en una que ya existe agrega una pestaña', async () => {
        answers({ overview: { files: [{ id: 'hoja_a', name: 'Consultorio' }, { id: 'hoja_b', name: 'Contabilidad' }] } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: made });
        show({ target: { subject: 'appointments' } });
        expect((await screen.findByRole<HTMLInputElement>('radio', { name: /Una hoja nueva/ })).checked).toBe(true);
        await userEvent.click(screen.getByRole('radio', { name: /Una que ya usas aquí/ }));
        await userEvent.selectOptions(screen.getByLabelText(t('sheets.file')), 'hoja_b');
        expect(screen.getByText(t('sheets.save.where.tabNote'))).toBeTruthy();
        await press(t('common.continue'));
        expect(await screen.findByText(/en una pestaña nueva de «Contabilidad»/)).toBeTruthy();
        await press(t('sheets.save.start'));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/exports', expect.objectContaining({ subject: 'appointments', file_id: 'hoja_b' }));
    });

    it('sin la cuenta de Google se ve igual cómo va a quedar, y lo elegido espera a que vuelva', async () => {
        answers({ overview: { connected: false, status: 'none', account: null } });
        const assign = vi.fn();
        vi.stubGlobal('location', { assign, pathname: '/', search: '', href: 'http://localhost/', origin: 'http://localhost' });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://accounts.google.com/o/oauth2/v2/auth' });
        show({ target: { subject: 'leads', pipeline_id: 'lpl_b' } });
        await screen.findByText('Marta Ruiz');
        expect(screen.queryByRole('button', { name: t('sheets.save.start') })).toBeNull();
        await userEvent.click(screen.getByRole('radio', { name: '90 días' }));
        await press(t('sheets.save.connect'));
        await waitFor(() => expect(assign).toHaveBeenCalledWith('https://accounts.google.com/o/oauth2/v2/auth'));
        expect(post).toHaveBeenCalledTimes(1);
        expect(readDraft('ws_1')).toEqual({ target: { subject: 'leads', pipeline_id: 'lpl_b' }, columns: null, days: 90, from: '/w/ws_1/leads?pipeline=lpl_b' });
    });

    it('al volver de Google sigue en el último paso con lo que había, y no crea nada solo', async () => {
        answers();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: made });
        show({ draft: { target: { subject: 'leads', pipeline_id: 'lpl_b' }, columns: ['name', 'city'], days: 90, from: '/w/ws_1/leads' } }, '/w/ws_1/conexiones?tarjeta=sheets');
        await screen.findByText('Marta Ruiz');
        expect(titles()).toEqual(['Código', 'Nombre', 'Ciudad']);
        expect(screen.getByRole('radio', { name: '90 días' }).getAttribute('aria-checked')).toBe('true');
        expect(post).not.toHaveBeenCalled();
        await press(t('sheets.save.start'));
        expect((await screen.findByRole('link', { name: t('sheets.save.done.back') })).getAttribute('href')).toBe('/w/ws_1/leads');
        expect(readDraft('ws_1')).toBeNull();
    });

    it('si ya se guarda, lo dice y deja la hoja a un toque', async () => {
        answers({ saved: [{ ...made, id: 'shl_1', progress: null, written_at: '2026-12-24T10:00:00-05:00', file: { id: 'x', name: 'Mis pacientes' } }] });
        show({ target: { subject: 'leads' } });
        expect(await screen.findByText(t('sheets.save.taken', { file: 'Mis pacientes' }))).toBeTruthy();
        expect(screen.getByRole('link', { name: t('sheets.open') }).getAttribute('href')).toBe(made.url);
        // Quien sigue ya lo leyó: no se repite en cada paso.
        cleanup();
        answers({ overview: { files: [{ id: 'x', name: 'Mis pacientes' }] }, saved: [{ ...made, id: 'shl_1', file: { id: 'x', name: 'Mis pacientes' } }] });
        show({ target: { subject: 'leads' } });
        expect(await screen.findByText(t('sheets.save.taken', { file: 'Mis pacientes' }))).toBeTruthy();
        await press(t('common.continue'));
        await screen.findByText('Marta Ruiz');
        expect(screen.queryByText(t('sheets.save.taken', { file: 'Mis pacientes' }))).toBeNull();
    });

    it('sin datos todavía se ven los títulos y se dice qué va a llegar ahí', async () => {
        answers({ preview: { rows: [], codes: [], counts: { 0: 0, 30: 0, 90: 0, 365: 0 } } });
        show({ target: { subject: 'leads' } });
        expect(await screen.findByText(t('sheets.save.how.empty'))).toBeTruthy();
        expect(titles()).toEqual(['Código', 'Llegó el', 'Nombre', 'Valor']);
        expect(screen.getByRole('radio', { name: 'Nada' }).getAttribute('aria-checked')).toBe('true');
    });

    it('si hay más de lo que se trae de una vez, no promete todo', async () => {
        answers({ preview: { counts: { 0: 0, 30: 40000, 90: 61250, 365: 61250 } } });
        show({ target: { subject: 'leads' } });
        expect(await screen.findByText('De una vez llegan 40.000 filas. Lo nuevo entra solo.')).toBeTruthy();
        await userEvent.click(screen.getByRole('radio', { name: 'Un año' }));
        expect(screen.getByText('De una vez llegan las 40.000 más recientes. Lo nuevo entra solo.')).toBeTruthy();
    });

    it('si Google no deja, dice por qué y lo elegido sigue ahí', async () => {
        answers();
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'sheets_busy', 'Google está ocupado. Intenta en un minuto.', {}, { reason: 'busy' }));
        show({ target: { subject: 'leads' } });
        await press(t('sheets.save.start'));
        expect((await screen.findByRole('alert')).textContent).toContain('Google está ocupado');
        expect(titles()).toEqual(['Código', 'Llegó el', 'Nombre', 'Valor']);
    });
});

describe('junto a la descarga de una lista', () => {
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    function List() {
        const { button, dialog } = useSaveToSheet({ subject: 'leads' });
        return (
            <>
                {button}
                {dialog}
            </>
        );
    }

    it('solo a quien administra el negocio, y si ya se puede conectar Google', async () => {
        const { rerender } = render(providers(<List />, workspace({ abilities: ['viewAnalytics'] as never })));
        expect(screen.queryByRole('button')).toBeNull();
        rerender(providers(<List />, workspace({ connections: { site: 'none', channels: [], sheets: false } })));
        expect(screen.queryByRole('button')).toBeNull();
        answers();
        rerender(providers(<List />));
        await press(t('sheets.save.open'));
        expect(await screen.findByText('Marta Ruiz')).toBeTruthy();
    });
});
