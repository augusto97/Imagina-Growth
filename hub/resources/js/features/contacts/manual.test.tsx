import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ContactPicker } from './ContactPicker';
import NewContactDialog from './NewContactDialog';
import { emptyManualForm, manualPayload, manualProblem, prefillFromQuery } from './manual';

/* «Agregar una persona a mano» (K1): lo puro y el diálogo. */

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
    role: 'agent',
    abilities: ['viewWorkspace', 'useLeads'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Luisa', email: 'luisa@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo puro', () => {
    it('lo que se escribió en el buscador va al campo que le corresponde', () => {
        expect(prefillFromQuery('ana@correo.co').email).toBe('ana@correo.co');
        expect(prefillFromQuery('+57 300 123 4567').phone).toBe('+57 300 123 4567');
        expect(prefillFromQuery('3001234567').phone).toBe('3001234567');
        expect(prefillFromQuery('Ana María').name).toBe('Ana María');
        expect(prefillFromQuery('  ')).toEqual(emptyManualForm());
    });

    it('pide nombre, WhatsApp o correo y cómo dio el permiso', () => {
        const form = emptyManualForm();
        expect(manualProblem(form)).toBe('name');
        form.name = 'Ana';
        expect(manualProblem(form)).toBe('reach');
        form.email = 'no-es-correo';
        expect(manualProblem(form)).toBe('email');
        form.email = '';
        form.phone = '3001234567';
        form.permissions.whatsapp.on = true;
        expect(manualProblem(form)).toBe('how');
        form.permissions.whatsapp.how = 'in_person';
        expect(manualProblem(form)).toBeNull();
        // El permiso de un canal sin dirección no cuenta.
        form.permissions.email = { on: true, how: '', note: '' };
        expect(manualProblem(form)).toBeNull();
    });

    it('sin permiso marcado no manda consentimiento; con permiso, el canal, cómo y la nota', () => {
        const form = { ...emptyManualForm(), name: '  Ana   María ', phone: '300 123 4567', email: '' };
        expect(manualPayload(form)).toEqual({ name: 'Ana María', phone: '300 123 4567', email: null, permissions: [] });
        form.permissions.whatsapp = { on: true, how: 'phone_call', note: '  Llamó el lunes ' };
        form.permissions.email = { on: true, how: 'written', note: '' };
        expect(manualPayload(form).permissions).toEqual([{ channel: 'whatsapp', how: 'phone_call', note: 'Llamó el lunes' }]);
    });
});

describe('Nueva persona', () => {
    it('guarda con el permiso y su forma, y avisa', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'ct_1', name: 'Ana Gómez', email: null, phone: '+573001234567', created: true, consents: ['whatsapp'], skipped: [] });
        const saved = vi.fn();
        render(wrap(<NewContactDialog open onOpenChange={() => undefined} initial={prefillFromQuery('3001234567')} onSaved={saved} />));
        const user = userEvent.setup();

        await user.click(screen.getByRole('button', { name: 'Guardar persona' }));
        expect(screen.getByText('Escribe el nombre.')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        await user.type(screen.getByLabelText('Nombre'), 'Ana Gómez');
        await user.click(screen.getByLabelText('Por WhatsApp'));
        await user.click(screen.getByRole('button', { name: 'Guardar persona' }));
        expect(screen.getByText('Elige cómo te dio el permiso.')).toBeTruthy();

        await user.selectOptions(screen.getByLabelText('¿Cómo te lo dio?'), 'in_person');
        await user.click(screen.getByRole('button', { name: 'Guardar persona' }));
        await waitFor(() => expect(saved).toHaveBeenCalled());
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts', {
            name: 'Ana Gómez',
            phone: '3001234567',
            email: null,
            permissions: [{ channel: 'whatsapp', how: 'in_person', note: null }],
        });
        expect(useToasts.getState().toasts[0]?.title).toBe('Ana Gómez quedó en tus personas');
        // Sin correo no se puede marcar el permiso por correo.
        expect(screen.getByLabelText<HTMLInputElement>('Por correo').disabled).toBe(true);
    });
});

describe('ContactPicker', () => {
    it('si no aparece nadie, ofrece agregar a la persona con lo que se escribió', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        const chosen = vi.fn();
        render(wrap(<ContactPicker id="p" value={null} onChange={chosen} canAdd />));
        const user = userEvent.setup();
        await user.type(screen.getByPlaceholderText('Busca por nombre, WhatsApp o correo'), 'Rosa Pérez');
        const add = await screen.findByRole('button', { name: 'Agregar «Rosa Pérez» como persona nueva' });
        await user.click(add);
        expect((await screen.findByLabelText<HTMLInputElement>('Nombre')).value).toBe('Rosa Pérez');
    });

    it('quien no puede agregar personas solo busca', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        render(wrap(<ContactPicker id="p" value={null} onChange={() => undefined} canAdd={false} />));
        const user = userEvent.setup();
        await user.type(screen.getByPlaceholderText('Busca por nombre, WhatsApp o correo'), 'Rosa');
        expect(await screen.findByText('No hay nadie con ese nombre, WhatsApp o correo.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Agregar/ })).toBeNull();
    });
});
