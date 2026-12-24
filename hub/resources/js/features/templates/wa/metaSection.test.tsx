import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { MetaTemplatesSection } from './MetaTemplatesSection';

/* 0.80.0: si Meta no borró la plantilla, el diálogo sigue abierto con el motivo y la plantilla no desaparece. */

const workspace = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', timezone: 'America/Bogota', abilities: ['manageMarketing'], role: 'marketing' } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [workspace] } as unknown as Me;
const number = { id: 'cha_1', channel: 'whatsapp', provider: 'meta_cloud', display_name: 'Ventas', identity: '+573000000000', status: 'active', is_default: true };
const template = { id: 'wat_1', account_id: 'cha_1', name: 'igr_oferta', language: 'es_CO', category: 'MARKETING', status: 'APPROVED', quality: null, components: [{ type: 'BODY', text: 'Hola' }], rejected_reason: null, synced_at: null };

beforeAll(() => loadTexts(['templates', 'channels', 'contacts']));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

it('una rechazada dice en palabras por qué y qué cambiar, y su idioma se lee', async () => {
    const rejected = { ...template, status: 'REJECTED', rejected_reason: 'INVALID_FORMAT', rejected_text: 'el formato no es válido', rejected_advice: 'Revisa que no empiece ni termine con un dato.' };
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/wa-templates') ? { data: [rejected] } : { data: [number] }));
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ me, workspace }}>
                    <MetaTemplatesSection />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    expect(await screen.findByText('Meta la rechazó: el formato no es válido. Revisa que no empiece ni termine con un dato.')).toBeInTheDocument();
    expect(screen.queryByText(/INVALID_FORMAT/)).toBeNull();
    expect(screen.getByText('Marketing · Español (Colombia)')).toBeInTheDocument();
    // Rechazada no se puede usar: solo queda corregirla o eliminarla.
    expect(screen.queryByRole('button', { name: 'Usar' })).toBeNull();
});

it('la del código para comprobar quién es no se usa ni se edita: su texto es de Meta', async () => {
    const user = userEvent.setup();
    const code = { ...template, name: 'codigo_de_comprobacion', category: 'AUTHENTICATION', components: [{ type: 'BODY', text: '{{1}} es tu código de verificación.' }] };
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/wa-templates') ? { data: [code] } : { data: [number] }));
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ me, workspace }}>
                    <MetaTemplatesSection />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    expect(await screen.findByText('Autenticación · Español (Colombia) · Su texto lo pone Meta')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Usar' })).toBeNull();
    await user.click(screen.getByRole('button', { name: 'Más acciones de «Codigo de comprobacion»' }));
    expect(await screen.findByRole('menuitem', { name: 'Eliminar' })).toBeInTheDocument();
    expect(screen.queryByRole('menuitem', { name: 'Editar' })).toBeNull();
});

it('muestra por qué Meta no borró la plantilla y no la quita de la lista', async () => {
    const user = userEvent.setup();
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/wa-templates') ? { data: [template] } : { data: [number] }));
    const remove = vi.spyOn(api, 'delete').mockRejectedValue(new ApiError(422, 'validation', 'Error', { template: 'Meta no borró la plantilla: Too many requests' }));
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ me, workspace }}>
                    <MetaTemplatesSection />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await user.click(await screen.findByRole('button', { name: 'Más acciones de «Oferta»' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Eliminar' }));
    const dialog = screen.getByRole('alertdialog');
    await user.click(within(dialog).getByRole('button', { name: /^Eliminar/ }));
    expect(remove).toHaveBeenCalledWith('/api/w/ws_1/wa-templates/wat_1');
    expect(await within(dialog).findByText('Meta no borró la plantilla: Too many requests')).toBeInTheDocument();
    expect(screen.getByText('Oferta')).toBeInTheDocument();
});
