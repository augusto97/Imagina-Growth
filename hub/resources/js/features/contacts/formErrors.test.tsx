import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { BookDialog } from '@/features/agenda/BookDialog';
import type { BookingOverview } from '@/features/agenda/types';
import { EditableFields } from '@/features/leads/LeadDrawer';
import NewLeadDialog from '@/features/leads/NewLeadDialog';
import type { LeadDetail } from '@/features/leads/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, toApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import NewContactDialog from './NewContactDialog';

/* Los formularios que más se usan dicen qué falta y dónde (0.84.0, U9): marcan el campo, llevan el foco y no lo dejan en un aviso que se va. */

const workspace = { id: 'ws_1', name: 'Clínica', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['useLeads', 'editContacts'] } as unknown as Workspace;

function mount(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return userEvent.setup({ pointerEventsCheck: 0 });
}

const nobody = () => undefined;
const field = (name: string | RegExp) => screen.getByRole('textbox', { name });
const person = { id: 'ct_1', name: 'Ana Gómez', email: null, phone: '+573001234567' };

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Nueva persona', () => {
    it('vacía: marca el nombre y el foco va ahí; después, los dos campos por donde se puede escribir', async () => {
        const user = mount(<NewContactDialog open onOpenChange={nobody} onSaved={nobody} />);
        const save = screen.getByRole('button', { name: 'Guardar persona' });
        await user.click(save);
        expect(field('Nombre')).toHaveFocus();
        expect(field('Nombre')).toBeInvalid();
        expect(field('Nombre')).toHaveAccessibleDescription(/nombre/i);
        await user.type(field('Nombre'), 'Ana Gómez');
        await user.click(save);
        await waitFor(() => expect(field('WhatsApp')).toHaveFocus());
        expect(field('WhatsApp')).toBeInvalid();
        expect(field('Correo')).toBeInvalid();
        await user.type(field('Correo'), 'ana@');
        await user.click(save);
        await waitFor(() => expect(field('Correo')).toHaveFocus());
        expect(field('WhatsApp')).toBeValid();
    });
});

describe('Nueva cita', () => {
    it('si esa hora ya está ocupada, lo dice en el diálogo y se queda ahí', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.includes('/contacts/ct_1') ? person : url.includes('/slots') ? { data: [{ start: '2026-12-22T15:00:00Z', end: '2026-12-22T15:30:00Z', staff_id: null }] } : { data: [] }),
        );
        vi.spyOn(api, 'post').mockRejectedValue(toApiError(422, { message: 'x', errors: { start: ['Esa hora ya está ocupada. Elige otra.'] } }));
        const data = { services: [{ id: 'svc_1', name: 'Corte', active: true, staff_ids: [] }], staff: [] } as unknown as BookingOverview;
        const user = mount(<BookDialog data={data} tz="America/Bogota" today="2026-12-22" initialContactId="ct_1" initialStart="2026-12-22T15:00:00Z" onClose={nobody} />);
        const book = await screen.findByRole('button', { name: 'Agendar cita' });
        await waitFor(() => expect(book).toBeEnabled());
        await user.click(book);
        expect(await screen.findByText('Esa hora ya está ocupada. Elige otra.')).toHaveAttribute('role', 'alert');
        expect(useToasts.getState().toasts).toEqual([]);
    });
});

describe('Leads', () => {
    it('la ficha: el error va en su campo, no en un aviso', async () => {
        vi.spyOn(api, 'patch').mockRejectedValue(toApiError(422, { message: 'x', errors: { service: ['El servicio es muy largo.'] } }));
        const lead = { id: 'ld_1', value: null, service: 'Ortodoncia', next_step: null, next_step_at: null, pipeline_stages: [] } as unknown as LeadDetail;
        const user = mount(<EditableFields lead={lead} />);
        await user.type(field(/^Servicio/), ' y más');
        await user.click(screen.getByRole('button', { name: /^Guardar/ }));
        await waitFor(() => expect(field(/^Servicio/)).toHaveFocus());
        expect(field(/^Servicio/)).toHaveAccessibleDescription('El servicio es muy largo.');
        expect(useToasts.getState().toasts).toEqual([]);
    });

    it('lead nuevo: lo mismo con el valor', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('contacts') ? { data: [person] } : { data: [] }));
        vi.spyOn(api, 'post').mockRejectedValue(toApiError(422, { message: 'x', errors: { value: ['El valor es muy alto.'] } }));
        const user = mount(<NewLeadDialog open onOpenChange={nobody} onCreated={nobody} />);
        await user.type(screen.getByLabelText('Persona'), 'Ana');
        await user.click(await screen.findByRole('option', { name: /Ana Gómez/ }));
        await user.type(field(/^Valor/), '900');
        await user.click(screen.getByRole('button', { name: 'Crear lead' }));
        await waitFor(() => expect(field(/^Valor/)).toHaveFocus());
        expect(field(/^Valor/)).toBeInvalid();
        expect(field(/^Valor/)).toHaveAccessibleDescription(/El valor es muy alto/);
    });
});
