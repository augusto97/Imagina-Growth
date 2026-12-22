import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, toApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { ContactProfile } from '../api';
import { DataTab } from './DataTab';

/* Corregir el teléfono y el correo desde el perfil (0.78.0). */

const workspace = {
    id: 'ws_1',
    name: 'Ferretería El Tornillo',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    abilities: ['viewWorkspace', 'mergeContacts', 'editContacts'],
} as unknown as Workspace;

const profile = {
    id: 'ct_1',
    name: 'Ana Gómez',
    first_name: 'Ana',
    last_name: 'Gómez',
    email: 'a**@e******.com',
    phone: '+57*******233',
    country: 'CO',
    currency: 'COP',
    custom_attributes: {},
    custom_fields: [],
    clv: { historic: '0', predicted_12m: null, predicted_reason: null },
} as unknown as ContactProfile;

const url = '/api/w/ws_1/contacts/ct_1';

function mount() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <DataTab profile={profile} />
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

describe('teléfono y correo del perfil', () => {
    it('guardar otra cosa no manda el teléfono ni el correo tapados; al cambiarlos, sí', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ ...profile, phone: '+57*******999' });
        mount();
        await userEvent.type(screen.getByLabelText('Ciudad'), 'Cali');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patch).toHaveBeenCalledTimes(1));
        expect(patch.mock.calls[0]?.[1]).not.toHaveProperty('phone');
        expect(patch.mock.calls[0]?.[1]).not.toHaveProperty('email');

        const phone = screen.getByLabelText('Teléfono');
        await userEvent.clear(phone);
        await userEvent.type(phone, '300 111 9999');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patch).toHaveBeenCalledTimes(2));
        expect(patch.mock.calls[1]?.[1]).toMatchObject({ phone: '300 111 9999', city: 'Cali' });
        expect(patch.mock.calls[1]?.[1]).not.toHaveProperty('email');
        await waitFor(() => expect(screen.getByLabelText<HTMLInputElement>('Teléfono').value).toBe('+57*******999'));
    });

    it('si es de otra persona, ofrece unirlas y después guarda el dato', async () => {
        const message = 'Ese teléfono ya es de otra persona. Si es la misma, une los dos perfiles.';
        const patch = vi
            .spyOn(api, 'patch')
            .mockRejectedValueOnce(toApiError(422, { message, errors: { phone: [message] }, conflict: { field: 'phone', contact: { id: 'ct_2', name: 'Ana G.', email: null, phone: '+573001119999', orders_count: 1 } } }))
            .mockResolvedValue(profile);
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'ct_1', merge_id: 'mrg_1' });
        mount();
        const phone = screen.getByLabelText('Teléfono');
        await userEvent.clear(phone);
        await userEvent.type(phone, '3001119999');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect((await screen.findByRole('link', { name: 'Ana G.' })).getAttribute('href')).toBe('/w/ws_1/contactos/ct_2');
        await userEvent.click(screen.getByRole('button', { name: 'Unir perfiles' }));
        await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Fusionar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(`${url}/merge`, { other_id: 'ct_2' }));
        // Solo lo que había quedado a medias: los campos propios que trajo el otro perfil no se pisan.
        await waitFor(() => expect(patch).toHaveBeenLastCalledWith(url, { phone: '3001119999' }));
    });
});
