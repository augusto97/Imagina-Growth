import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ImportPreview } from '../api';
import { ImportPage } from './ImportPage';

/* Importar desde Excel y desde los contactos del celular (0.33.0, revisión de módulos K15). */

const workspace = {
    id: 'ws_1',
    name: 'Ferretería El Tornillo',
    slug: 'tornillo',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'editContacts'],
    requires_two_factor: false,
    capabilities: { store: false, services: true },
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@tornillo.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const vcfPreview: ImportPreview = {
    headers: ['Nombre', 'Apellido', 'Teléfono', 'Correo', 'Ciudad', 'Cumpleaños', 'Empresa'],
    rows: [['Pedro', 'Gómez', '(300) 765-4321', '', 'Manizales', '1985-07-20', '']],
    suggested: { Nombre: 'first_name', Apellido: 'last_name', Teléfono: 'phone', Correo: 'email', Ciudad: 'city', Cumpleaños: 'birthday', Empresa: 'ignore' },
    fields: ['email', 'phone', 'first_name', 'last_name', 'city', 'birthday', 'ignore'],
    kind: 'vcf',
    dropped: 2,
    truncated: false,
};

function mount(preview: ImportPreview) {
    document.cookie = 'XSRF-TOKEN=token';
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify(preview), { status: 200, headers: { 'Content-Type': 'application/json' } }));
    vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <ImportPage />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return fetchSpy;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('importar contactos', () => {
    it('acepta CSV, Excel y los contactos del celular, y dice cómo exportarlos', () => {
        mount(vcfPreview);
        const input = screen.getByLabelText('Elegir archivo');
        expect(input.getAttribute('accept')).toContain('.xlsx');
        expect(input.getAttribute('accept')).toContain('.vcf');
        expect(screen.getByText(/¿Contactos del celular\? En Android/)).toBeTruthy();
    });

    it('con un .vcf avisa los contactos sin teléfono ni correo y que no traen permiso para promociones', async () => {
        const fetchSpy = mount(vcfPreview);
        const user = userEvent.setup();
        await user.upload(screen.getByLabelText('Elegir archivo'), new File(['BEGIN:VCARD'], 'contactos.vcf', { type: 'text/vcard' }));

        expect(await screen.findByText('2 contactos del archivo no tienen teléfono ni correo: no se importan.')).toBeTruthy();
        expect(fetchSpy).toHaveBeenCalledWith('/api/w/ws_1/contacts/imports/preview', expect.objectContaining({ method: 'POST' }));
        await user.click(screen.getByRole('button', { name: /Continuar/ }));
        expect(await screen.findByText(/Los contactos de tu celular no traen una autorización para promociones/)).toBeTruthy();
    });

    it('con un Excel que pasó del tope dice que entran las primeras filas', async () => {
        mount({ ...vcfPreview, kind: 'xlsx', dropped: 0, truncated: true });
        const user = userEvent.setup();
        await user.upload(screen.getByLabelText('Elegir archivo'), new File(['PK'], 'clientes.xlsx'));

        expect(await screen.findByText(/entran las primeras 100.000/)).toBeTruthy();
        expect(screen.queryByText(/no tienen teléfono ni correo/)).toBeNull();
        await user.click(screen.getByRole('button', { name: /Continuar/ }));
        expect(screen.queryByText(/Los contactos de tu celular/)).toBeNull();
    });
});
