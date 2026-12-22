import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ContactImport, ImportPreview } from '../api';
import { ImportPage } from './ImportPage';
import { ImportStatusPage } from './ImportStatusPage';

/* Importar sin sorpresas (0.78.0): cómo se leen las fechas, los campos propios y el resultado en dos listas con su archivo. */

const workspace = {
    id: 'ws_1',
    name: 'Zapatería La 23',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    abilities: ['viewWorkspace', 'editContacts'],
    capabilities: { store: false, services: true },
} as unknown as Workspace;

function mount(path: string) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <Routes>
                        <Route path="/importar" element={<ImportPage />} />
                        <Route path="/importar/:importId" element={<ImportStatusPage />} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('importar contactos: columnas', () => {
    it('muestra cómo se leyó la primera fecha y ofrece los campos propios por su nombre', async () => {
        const preview: ImportPreview = {
            headers: ['Correo', 'Nacimiento', 'Vence', 'Horma'],
            rows: [['ana@correo.co', '05/03/1990', 'pronto', 'Ancha']],
            suggested: { Correo: 'email', Nacimiento: 'birthday', Vence: 'renewal_at', Horma: 'custom:horma' },
            fields: ['email', 'birthday', 'ignore'],
            dates: { Nacimiento: { raw: '05/03/1990', value: '1990-03-05', order: 'dmy', unread: 2 } },
        };
        document.cookie = 'XSRF-TOKEN=token';
        vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify(preview), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.endsWith('/contacts/fields') ? { data: [{ id: 'cfd_1', key: 'horma', label: 'Tipo de horma', type: 'enum', options: ['Ancha'] }] } : { data: [] }),
        );
        mount('/importar');
        await userEvent.upload(screen.getByLabelText('Elegir archivo', { selector: 'input' }), new File(['x'], 'clientes.csv', { type: 'text/csv' }));

        expect(await screen.findByText('05/03/1990 se guarda como 5 de marzo de 1990')).toBeTruthy();
        expect(screen.getByText('No entendemos 2 fechas: esas personas entran sin ella.')).toBeTruthy();
        // La columna sin ninguna fecha que se entienda lo dice.
        expect(screen.getByText(/No entendemos las fechas de esta columna/)).toBeTruthy();
        const horma = screen.getByLabelText<HTMLSelectElement>('Dato para la columna Horma');
        await waitFor(() => expect(horma.selectedOptions[0]?.textContent).toBe('Tipo de horma'));
        // Un campo propio se elige por su nombre: no pide la clave.
        expect(screen.queryByLabelText('Nombre del atributo para Horma')).toBeNull();
    });
});

describe('resultado de la importación', () => {
    it('separa las que no entraron de las incompletas, con su total, y da el archivo para corregir', async () => {
        const result: ContactImport = {
            id: 'imp_1',
            status: 'completed',
            filename: 'clientes.csv',
            totals: { rows: 400, created: 70, updated: 10, skipped: 0, invalid: 320, incomplete: 1, consents: 0 },
            errors: [
                { row: 2, message: 'Sin correo ni teléfono válido.', kind: 'rejected' },
                { row: 9, message: 'No entendimos el cumpleaños.', kind: 'incomplete' },
            ],
            issues_file: true,
            consent: null,
            created_at: '2026-12-22T10:00:00Z',
            finished_at: '2026-12-22T10:01:00Z',
        };
        vi.spyOn(api, 'get').mockResolvedValue(result);
        mount('/importar/imp_1');
        expect(await screen.findByText('No entraron 320 filas')).toBeTruthy();
        expect(screen.getByText(/Aquí ves las primeras 1/)).toBeTruthy();
        expect(screen.getByText('1 fila entró incompleta')).toBeTruthy();
        const [rejected, incomplete] = screen.getAllByRole('table') as [HTMLElement, HTMLElement];
        expect(within(rejected).queryByText('No entendimos el cumpleaños.')).toBeNull();
        expect(within(incomplete).getByText('No entendimos el cumpleaños.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Descargar filas para corregir' }).getAttribute('href')).toBe('/api/w/ws_1/contacts/imports/imp_1/issues');
    });
});
