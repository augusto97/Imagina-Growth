import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { SheetChooser } from './SheetChooser';
import { sheetProblem, type SheetPick } from './api';

/* Elegir una hoja de Google y su pestaña (0.90.0, docs/diseno/conexiones-abiertas.md §2.1). */

const workspace = { id: 'ws_1', name: 'Tienda', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', capabilities: {} } as unknown as Workspace;
const PRICES = { id: 'hoja_precios', name: 'Precios', url: 'https://docs.google.com/spreadsheets/d/hoja_precios/edit' };

function answers(map: Record<string, unknown>) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const key = Object.keys(map).find((k) => path.endsWith(k));
        const value = key === undefined ? undefined : map[key];
        if (value === undefined) return Promise.reject(new Error(`sin respuesta: ${path}`));
        return value instanceof Error ? Promise.reject(value) : (Promise.resolve(value));
    });
}

function show(initial: SheetPick | null = null, error?: string) {
    const seen: (SheetPick | null)[] = [];
    function Host() {
        const [value, setValue] = useState(initial);
        return (
            <SheetChooser
                value={value}
                error={error}
                onChange={(pick) => {
                    seen.push(pick);
                    setValue(pick);
                }}
            />
        );
    }
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                    <Host />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return seen;
}

describe('SheetChooser', () => {
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('sin cuenta conectada dice dónde conectarla y no pide elegir', async () => {
        answers({ '/sheets': { connected: false, account: null, files: [] } });
        show();
        expect((await screen.findByRole('link', { name: i18n.t('sheets.connect.action') })).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=sheets');
        expect(screen.queryByRole('combobox')).toBeNull();
    });

    it('elige la hoja y después la pestaña; cambiar de hoja olvida la pestaña', async () => {
        answers({
            '/sheets': { connected: true, account: 'tienda@gmail.com', files: [{ id: PRICES.id, name: 'Precios viejos' }, { id: 'hoja_otra', name: 'Otra' }] },
            '/files/hoja_precios': { file: { ...PRICES, tabs: [{ id: 0, name: 'Lista' }, { id: 7, name: 'Domicilios' }] } },
            '/files/hoja_otra': { file: { ...PRICES, id: 'hoja_otra', name: 'Otra', tabs: [{ id: 3, name: 'A' }, { id: 4, name: 'B' }] } },
        });
        const seen = show();
        const file = await screen.findByLabelText(i18n.t('sheets.file'));
        await userEvent.selectOptions(file, 'hoja_precios');
        const tab = await screen.findByLabelText<HTMLSelectElement>(i18n.t('sheets.tab'));
        // Google dice cómo se llama ahora.
        expect(screen.getByRole('option', { name: 'Precios' })).toBeTruthy();
        // La primera pestaña es la número 0: también se puede elegir.
        await userEvent.selectOptions(tab, '0');
        expect(seen.at(-1)).toEqual({ file_id: 'hoja_precios', file_name: 'Precios', tab_id: 0, tab_name: 'Lista' });
        expect(tab.value).toBe('0');
        await userEvent.selectOptions(file, 'hoja_otra');
        expect(seen.at(-1)).toBeNull();
        expect((await screen.findByLabelText<HTMLSelectElement>(i18n.t('sheets.tab'))).value).toBe('');
    });

    it('con una sola pestaña no pregunta cuál', async () => {
        answers({ '/sheets': { connected: true, account: null, files: [{ id: PRICES.id, name: PRICES.name }] }, '/files/hoja_precios': { file: { ...PRICES, tabs: [{ id: 9, name: 'Hoja 1' }] } } });
        const seen = show();
        await userEvent.selectOptions(await screen.findByLabelText(i18n.t('sheets.file')), 'hoja_precios');
        await waitFor(() => expect(seen).toEqual([null, { file_id: 'hoja_precios', file_name: 'Precios', tab_id: 9, tab_name: 'Hoja 1' }]));
        expect(screen.queryByLabelText(i18n.t('sheets.tab'))).toBeNull();
    });

    it('la que ya estaba elegida se ve aunque no esté en la lista, y si no se puede abrir dice por qué', async () => {
        const gone = new ApiError(422, 'sheets_gone', 'No encontramos esa hoja: se borró.', {}, { reason: 'gone' });
        answers({ '/sheets': { connected: true, account: null, files: [] }, '/files/hoja_precios': gone });
        show({ file_id: 'hoja_precios', file_name: 'Precios', tab_id: 0, tab_name: 'Lista' });
        expect((await screen.findByLabelText<HTMLSelectElement>(i18n.t('sheets.file'))).value).toBe('hoja_precios');
        expect((await screen.findByRole('alert')).textContent).toContain('No encontramos esa hoja');
        expect(screen.getByRole('button', { name: i18n.t('common.retry') })).toBeTruthy();
    });

    it('si la cuenta dejó de dar permiso, el botón es volver a conectarla', async () => {
        answers({ '/sheets': { connected: true, account: null, files: [{ id: PRICES.id, name: PRICES.name }] }, '/files/hoja_precios': new ApiError(422, 'x', 'Vuelve a conectarlo.', {}, { reason: 'auth' }) });
        show();
        await userEvent.selectOptions(await screen.findByLabelText(i18n.t('sheets.file')), 'hoja_precios');
        expect((await screen.findByRole('link', { name: i18n.t('sheets.reconnect') })).getAttribute('href')).toContain('tarjeta=sheets');
    });

    it('crea una hoja nueva ahí mismo, con los títulos que se digan, y queda elegida', async () => {
        answers({ '/sheets': { connected: true, account: null, files: [] }, '/files/hoja_nueva': { file: { ...PRICES, id: 'hoja_nueva', name: 'Recados', tabs: [{ id: 0, name: 'Hoja 1' }] } } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ file: { id: 'hoja_nueva', name: 'Recados', url: PRICES.url, tabs: [{ id: 0, name: 'Hoja 1' }] } });
        const seen = show();
        await userEvent.click(await screen.findByRole('button', { name: i18n.t('sheets.create.open') }));
        await userEvent.click(screen.getByRole('button', { name: i18n.t('sheets.create.action') }));
        expect(screen.getByText(i18n.t('sheets.create.nameNeeded'))).toBeTruthy();
        expect(post).not.toHaveBeenCalled();
        await userEvent.type(screen.getByLabelText(i18n.t('sheets.create.name')), 'Recados');
        await userEvent.type(screen.getByLabelText(new RegExp(i18n.t('sheets.create.titles'))), 'Nombre, Teléfono{Enter}');
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/sheets/files', { name: 'Recados', columns: [{ title: 'Nombre' }, { title: 'Teléfono' }] });
        await waitFor(() => expect(seen.at(-1)).toEqual({ file_id: 'hoja_nueva', file_name: 'Recados', tab_id: 0, tab_name: 'Hoja 1' }));
        expect((await screen.findByRole('link', { name: i18n.t('sheets.open') })).getAttribute('href')).toBe(PRICES.url);
    });

    it('buscar otra en su Google solo se ofrece si la plataforma ya puede abrir esa ventana', async () => {
        answers({ '/sheets': { connected: true, account: null, files: [], picker: true } });
        show();
        expect(await screen.findByRole('button', { name: i18n.t('sheets.picker.open') })).toBeTruthy();
        cleanup();
        answers({ '/sheets': { connected: true, account: null, files: [] } });
        show();
        await screen.findByRole('button', { name: i18n.t('sheets.create.open') });
        expect(screen.queryByRole('button', { name: i18n.t('sheets.picker.open') })).toBeNull();
    });

    it('el error de guardar va en lo que falta', async () => {
        answers({ '/sheets': { connected: true, account: null, files: [{ id: PRICES.id, name: PRICES.name }] } });
        show(null, 'Elige una hoja.');
        await screen.findByLabelText(i18n.t('sheets.file'));
        expect(screen.getByText('Elige una hoja.')).toBeTruthy();
    });
});

describe('sheetProblem', () => {
    it('lee el motivo de la respuesta, o nada', () => {
        expect(sheetProblem(new ApiError(422, 'x', '', {}, { reason: 'busy' }))).toBe('busy');
        expect(sheetProblem(new ApiError(500, 'x', ''))).toBeNull();
        expect(sheetProblem(new Error('x'))).toBeNull();
    });
});
