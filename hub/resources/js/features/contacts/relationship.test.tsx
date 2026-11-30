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
import { RelationshipBadge, RelationshipMenu } from './RelationshipMenu';
import { RelationshipNumbersDialog } from './RelationshipNumbersDialog';
import { isBusiness, isNonBusiness, parsePhones } from './relationship';

const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'useLeads', 'editContacts'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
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

describe('relación del contacto', () => {
    it('separa una lista de números pegada y sabe qué cuenta como negocio', () => {
        expect(parsePhones('300 123 4567\n+57 310 987 6543, 300 123 4567;  \nmamá')).toEqual(['300 123 4567', '+57 310 987 6543']);
        expect(isBusiness(null)).toBe(true);
        expect(isBusiness('customer')).toBe(true);
        expect(isBusiness('personal')).toBe(false);
        expect(isNonBusiness('supplier')).toBe(true);
        expect(isNonBusiness(undefined)).toBe(false);
    });

    it('«¿Quién es?» marca a un familiar con un clic y dice qué pasó con su lead', async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(api, 'put').mockResolvedValue({ id: 'ct_1', relationship: 'personal', dismissed_leads: 1 });
        render(wrap(<RelationshipMenu contactId="ct_1" value={null} />));

        await user.click(screen.getByRole('button', { name: '¿Quién es?' }));
        expect(screen.getByText('Es del equipo')).toBeInTheDocument();
        expect(screen.getByText(/no reciben mensajes de marketing y la IA no les responde/)).toBeInTheDocument();
        await user.click(screen.getByRole('menuitem', { name: 'Es personal: familia o amigo' }));

        expect(put).toHaveBeenCalledWith('/api/w/ws_1/contacts/ct_1/relationship', { relationship: 'personal' });
        await waitFor(() => expect(useToasts.getState().toasts[0]).toMatchObject({ title: 'Marcado como familia o amigo', description: 'Su lead abierto salió del embudo, sin contar como perdido.' }));
    });

    it('con un lead abierto pregunta antes, y se quita la marca desde el mismo menú', async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(api, 'put').mockResolvedValue({ id: 'ct_1', relationship: 'team', dismissed_leads: 1 });
        const { rerender } = render(wrap(<RelationshipMenu contactId="ct_1" value={null} hasOpenLead />));

        await user.click(screen.getByRole('button', { name: '¿Quién es?' }));
        await user.click(screen.getByRole('menuitem', { name: 'Es del equipo' }));
        expect(put).not.toHaveBeenCalled();
        expect(screen.getByRole('alertdialog', { name: '¿Sacar su lead del embudo?' })).toHaveTextContent('«Equipo»');
        await user.click(screen.getByRole('button', { name: 'Es del equipo' }));
        expect(put).toHaveBeenCalledWith('/api/w/ws_1/contacts/ct_1/relationship', { relationship: 'team' });

        put.mockResolvedValue({ id: 'ct_1', relationship: null, dismissed_leads: 0 });
        rerender(wrap(<RelationshipMenu contactId="ct_1" value="team" />));
        await user.click(screen.getByRole('button', { name: 'Equipo' }));
        await user.click(screen.getByRole('menuitem', { name: 'Quitar la marca' }));
        expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/contacts/ct_1/relationship', { relationship: null });
    });

    it('la insignia solo aparece si está marcado', () => {
        const { container } = render(wrap(<RelationshipBadge value={null} />));
        expect(container).toBeEmptyDOMElement();
        render(wrap(<RelationshipBadge value="supplier" />));
        expect(screen.getByText('Proveedor')).toBeInTheDocument();
    });

    it('marca una lista de números y cuenta los que no son contactos', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ updated: 1, dismissed_leads: 0, phones_not_found: 1, phones_invalid: 0 });
        render(wrap(<RelationshipNumbersDialog open onOpenChange={() => undefined} />));

        expect(screen.getByRole('button', { name: 'Marcar' })).toBeDisabled();
        await user.type(screen.getByLabelText('Números'), '300 123 4567{enter}310 987 6543');
        expect(screen.getByText('2 números')).toBeInTheDocument();
        await user.selectOptions(screen.getByLabelText('Marcar como'), 'team');
        await user.click(screen.getByRole('button', { name: 'Marcar' }));

        expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts/relationship', { relationship: 'team', phones: ['300 123 4567', '310 987 6543'] });
        expect(await screen.findByText('1 número no es de ningún contacto.')).toBeInTheDocument();
    });

    it('en lote con personas elegidas no pide números', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ updated: 2, dismissed_leads: 0, phones_not_found: 0, phones_invalid: 0 });
        const closed = vi.fn();
        render(wrap(<RelationshipNumbersDialog open onOpenChange={closed} contactIds={['ct_1', 'ct_2']} />));

        expect(screen.getByRole('heading', { name: 'Marcar a 2 personas' })).toBeInTheDocument();
        expect(screen.queryByLabelText('Números')).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Marcar' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/contacts/relationship', { relationship: 'personal', contact_ids: ['ct_1', 'ct_2'] });
        await waitFor(() => expect(closed).toHaveBeenCalledWith(false));
    });
});
