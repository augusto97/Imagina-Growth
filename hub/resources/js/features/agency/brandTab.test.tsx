import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { BrandTab } from './BrandTab';

/* Agencia → Marca y dominios (0.84.0): se guarda desde la barra, subir el logo no borra lo escrito y los registros DNS se copian. */

const workspace = { id: 'ws_1', name: 'Mi agencia', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: ['viewAgency'] } as unknown as Workspace;

const key = ['ws', 'ws_1', 'agency', 'branding'];

const account = (logo: string | null = null) => ({
    accounts: [
        {
            id: 'acc_1',
            name: 'Mi agencia',
            can_manage: true,
            branding: { brand_name: 'Imagina La Web', primary_color: null, sender_name: null, sender_email: null, support_email: null, white_label: false, logo_url: logo },
            sender_verified_in: 0,
            workspaces: [],
            cname_target: 'growth.imagina.cloud',
            domains: [
                {
                    id: 'dom_1',
                    host: 'panel.miagencia.com',
                    purpose: 'panel',
                    workspace: null,
                    status: 'pending',
                    verified_at: null,
                    last_error: null,
                    records: [{ type: 'CNAME', name: 'panel.miagencia.com', value: 'growth.imagina.cloud' }],
                },
            ],
        },
    ],
});

function show() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(key, account());
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, base: '/w/ws_1' } as never}>
                <MemoryRouter>
                    <BrandTab />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return client;
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Marca y dominios de la agencia', () => {
    it('«Guardar marca» sale solo con un cambio y «Descartar» lo deja como estaba', async () => {
        show();
        expect(screen.queryByRole('button', { name: 'Guardar marca' })).toBeNull();
        const name = screen.getByLabelText<HTMLInputElement>('Nombre de la marca');
        await userEvent.type(name, ' SAS');
        expect(screen.getByRole('button', { name: 'Guardar marca' })).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(name.value).toBe('Imagina La Web');
        expect(screen.queryByRole('button', { name: 'Guardar marca' })).toBeNull();
        // Escribir y borrar en un campo vacío no es un cambio.
        await userEvent.type(screen.getByLabelText('Nombre del remitente'), 'A{Backspace}');
        expect(screen.queryByRole('button', { name: 'Guardar marca' })).toBeNull();
    });

    it('guarda lo escrito', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({});
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        show();
        await userEvent.type(screen.getByLabelText('Correo de soporte'), 'hola@miagencia.com');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar marca' }));
        const sent = [...put.mock.calls, ...patch.mock.calls];
        expect(sent).toHaveLength(1);
        expect(sent[0]?.[1]).toMatchObject({ brand_name: 'Imagina La Web', support_email: 'hola@miagencia.com' });
    });

    it('lo que no se pudo guardar queda en su campo y lo escrito sigue ahí', async () => {
        vi.spyOn(api, 'put').mockRejectedValue(new ApiError(422, 'validation', 'Revisa los datos.', { sender_email: 'Escribe un correo válido.' }));
        show();
        const email = screen.getByLabelText<HTMLInputElement>('Correo del remitente');
        await userEvent.type(email, 'hola@miagencia');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar marca' }));
        expect(await screen.findByText('Escribe un correo válido.')).toBeTruthy();
        expect(email.getAttribute('aria-invalid')).toBe('true');
        expect(email.value).toBe('hola@miagencia');
        expect(screen.getByRole('button', { name: 'Guardar marca' })).toBeTruthy();
    });

    it('subir el logo no borra lo que se estaba escribiendo', async () => {
        const client = show();
        await userEvent.type(screen.getByLabelText('Nombre del remitente'), 'Equipo');
        client.setQueryData(key, account('https://cdn.test/logo.png'));
        await waitFor(() => expect(document.querySelector('img[src="https://cdn.test/logo.png"]')).not.toBeNull());
        expect(screen.getByLabelText<HTMLInputElement>('Nombre del remitente').value).toBe('Equipo');
    });

    it('cada registro DNS trae su nombre y su valor para copiar', () => {
        show();
        const group = screen.getByRole('group', { name: 'Registro CNAME' });
        expect(group.textContent).toContain('CNAME');
        expect(screen.getByLabelText<HTMLInputElement>('Valor').value).toBe('growth.imagina.cloud');
        expect(screen.getByRole('button', { name: 'Copiar valor' })).toBeTruthy();
    });
});
