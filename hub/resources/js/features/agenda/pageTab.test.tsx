import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { PageTab } from './PageTab';
import type { BookingOverview, BookingSettings } from './types';

/* «Página de reservas» (0.84.0): el formulario es largo, así que guardar se ve siempre que hay cambios y los errores salen en su campo. */

const workspace = { id: 'ws_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['useLeads', 'manageServices'] } as unknown as Workspace;

const settings: BookingSettings = {
    enabled: true, page_title: null, intro: 'Hola', color: null, logo: null, cover: null, show_price: true, show_duration: true, require_phone: false, ask_notes: true, notes_label: null,
    policy: null, success_message: null, redirect_url: null, ask_email: false, require_email: false, consent_channels: [], whatsapp_templates: {}, auto_no_show: false, reminder_hours: [24],
};

const save = () => vi.mocked(api.put).mock.calls.concat(vi.mocked(api.patch).mock.calls).filter(([url]) => url.includes('/bookings/settings'));

function mount(more: Partial<BookingOverview> = {}) {
    vi.spyOn(api, 'get').mockRejectedValue(new Error('sin avisos'));
    vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://g.test/vista' });
    const kept = (_url: string, body: unknown) => Promise.resolve({ settings: { ...settings, ...(body as Partial<BookingSettings>) } });
    vi.spyOn(api, 'put').mockImplementation(kept);
    vi.spyOn(api, 'patch').mockImplementation(kept);
    const data = {
        settings, images: { logo: null, cover: null }, images_supported: true, page_url: 'https://g.test/p/k/reservar', page_qr: '', preview_url: 'https://g.test/p/k/reservar',
        services: [{ id: 'bs_1', name: 'Valoración', slug: 'valoracion', active: true, on_page: true, access: 'public' }], staff: [], can_manage: true, ...more,
    } as unknown as BookingOverview;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { user: {}, workspaces: [workspace] } as never }}>
                    <PageTab data={data} onServices={() => undefined} />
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

describe('«Página de reservas»', () => {
    it('con cambios, guardar queda a la vista en toda la página, también junto a la vista previa', async () => {
        const user = userEvent.setup();
        const { container } = mount();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();

        await user.type(screen.getByLabelText('Título'), 'Reserva tu cita');
        const bar = screen.getByRole('region', { name: 'Cambios sin guardar' });
        expect(bar.className).toContain('igr:sticky');
        // Es lo último de la página, después de la vista previa: se queda pegada hasta el final y no tapa el último campo.
        expect(container.firstElementChild?.lastElementChild).toBe(bar);
        expect(screen.getByRole('complementary', { name: 'Vista previa' }).compareDocumentPosition(bar)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);

        await user.click(within(bar).getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(screen.queryByRole('region', { name: 'Cambios sin guardar' })).toBeNull());
        expect(save()).toHaveLength(1);
        expect(save()[0]?.[1]).toMatchObject({ page_title: 'Reserva tu cita' });
    });

    it('«Descartar» deja todo como estaba', async () => {
        const user = userEvent.setup();
        mount();
        const intro = screen.getByLabelText('Bienvenida');
        await user.clear(intro);
        await user.type(intro, 'Otra cosa');
        await user.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(screen.getByLabelText('Bienvenida')).toHaveValue('Hola');
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
    });

    it('una dirección o un color mal escritos se dicen en su campo y no se guardan', async () => {
        const user = userEvent.setup();
        mount();
        const redirect = screen.getByLabelText(/Llevar a otra página/);
        await user.type(redirect, 'mi-sitio.com/gracias');
        const color = screen.getByLabelText('Color en hexadecimal');
        await user.type(color, 'azul');
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(save()).toHaveLength(0);
        expect(screen.getByText('La dirección debe empezar por https://')).toBeInTheDocument();
        expect(redirect).toHaveAttribute('aria-invalid', 'true');
        expect(screen.getByText('Escribe el color así: #2563eb')).toBeInTheDocument();
        expect(color).toHaveAttribute('aria-invalid', 'true');
    });

    it('quien no configura la agenda no ve guardar', () => {
        mount({ can_manage: false });
        expect(screen.getByLabelText('Título')).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
    });
});
