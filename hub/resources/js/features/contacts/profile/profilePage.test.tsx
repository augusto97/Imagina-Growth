import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect } from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { row as quote } from '@/features/sales-quotes/fixtures';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import type { ContactProfile, ContactServices } from '../api';
import { ProfilePage } from './ProfilePage';

/* El perfil de la persona (0.84.0): dos acciones a la vista, nada en cero y los títulos en orden para el lector de pantalla. */

const base = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'manageWorkspace', 'viewAllContacts', 'viewCustomerPii', 'editContacts', 'manageContacts', 'mergeContacts', 'exportContacts', 'manageMarketing', 'useInbox', 'useLeads'],
    connections: { site: 'connected', channels: ['whatsapp'] },
} as unknown as Workspace;
const clinic = { ...base, business_type: 'services', site_type: 'services', modules: ['inbox', 'services', 'bookings'] } as unknown as Workspace;
const shop = { ...base, business_type: 'store', site_type: 'store', modules: ['inbox', 'services'] } as unknown as Workspace;

const stats = { orders_count: 0, revenue_total_ws: '0.00', aov_ws: '0.00', first_order_at: null, last_order_at: null, avg_days_between_orders: null, refunds_count: 0, coupon_orders_ratio: null, charges_count: 0, charges_total: '0.00' };
const person = (over: Partial<ContactProfile> = {}): ContactProfile =>
    ({
        id: 'ct_1', name: 'Ana Gómez', first_name: 'Ana', last_name: 'Gómez', email: 'ana@correo.co', phone: '+573001112233', pii_visible: true, relationship: null, city: 'Cali', region_code: null, country: 'CO',
        birthday: null, renewal_at: null, lifecycle_stage: 'lead', tags: [], custom_attributes: {}, form_answers: [], hdyhau: null, first_source: null, first_order_source: null, rfm: null,
        clv: { historic: '0.00', predicted_12m: null, predicted_reason: null }, churn: { band: null }, expected_next_order_at: null, consents: {}, stats, monthly: [], merged_count: 0, merged_into: null,
        first_seen_at: '2026-12-01T15:00:00Z', last_seen_at: null, currency: 'COP', conversation: null, ...over,
    });
const totals = { won_value: '0.00', appointments_completed: 0, appointments_no_show: 0, appointments_upcoming: 0, quotes: 0 };
const event = (n: number) => ({ id: `ev_${n}`, event: 'form.submitted', occurred_at: `2026-12-1${n}T15:00:00Z`, channel: null, path: null, summary: { form: `Formulario ${n}` } });

let profile = person();
let services: Partial<ContactServices> = {};
let events: unknown[] = [];
let desktop = true;
let where = '';
function Where() {
    const { search } = useLocation();
    useEffect(() => {
        where = search;
    }, [search]);
    return null;
}

const mount = (workspace = clinic, url = '/w/ws_1/contactos/ct_1') => {
    render(
        <MemoryRouter initialEntries={[url]}>
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me }}>
                        <Routes>
                            <Route path="/w/:ws/contactos/:contactId" element={<ProfilePage />} />
                        </Routes>
                        <Where />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </QueryClientProvider>
        </MemoryRouter>,
    );
    return userEvent.setup({ pointerEventsCheck: 0 });
};
const actions = () => within(screen.getByRole('group', { name: 'Acciones con Ana Gómez' }));
const names = () => [...actions().queryAllByRole('link'), ...actions().queryAllByRole('button')].map((el) => el.getAttribute('aria-label') ?? el.textContent);

beforeAll(async () => {
    await loadAllTexts();
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.stubGlobal('IntersectionObserver', class { observe() {} unobserve() {} disconnect() {} });
    Element.prototype.scrollIntoView = () => undefined;
});
beforeEach(() => {
    profile = person();
    services = {};
    events = [event(1)];
    desktop = true;
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('min-width') ? desktop : query.includes('max-width') ? !desktop : false, media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/services/contacts/ct_1')) return Promise.resolve({ currency: 'COP', leads: [], appointments: [], quotes: [], totals, ...services });
        if (/\/contacts\/ct_1$/.test(url)) return Promise.resolve(profile);
        if (url.includes('/timeline')) return Promise.resolve({ data: events, next_before: null });
        if (url.includes('/highlights')) return Promise.reject(new Error('sin destacados'));
        return Promise.resolve({ data: [] });
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('El perfil de la persona', () => {
    it('deja a la vista escribir, agendar y cotizar, y lo demás en «Más acciones»; «Crear lead» se ofrece una sola vez', async () => {
        const user = mount();
        await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
        expect(names()).toEqual(['Escribir por WhatsApp', 'Agendar cita', 'Cotizar', 'Más acciones']);
        await waitFor(() => expect(screen.getAllByRole('button', { name: 'Crear lead' })).toHaveLength(1));
        // Qué es para el negocio se dice y se cambia junto al nombre.
        expect(screen.getByRole('button', { name: '¿Quién es?' })).toBeInTheDocument();
        await user.click(actions().getByRole('button', { name: 'Más acciones' }));
        expect(await screen.findByRole('menuitem', { name: 'Agregar a un grupo' })).toBeInTheDocument();
    });

    it('en el celular, «Citas y cotizaciones» también trae sus cotizaciones; en el computador están al lado', async () => {
        const quotes = { live: [quote({ name: 'Cocina', title: 'Cocina', state: 'viewed' })], data: [] };
        const before = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation((url: string) => (url.endsWith('/contacts/ct_1/sales-quotes') ? Promise.resolve({ ...quotes, data: quotes.live }) : before?.(url)) as Promise<never>);
        desktop = false;
        mount(clinic, '/w/ws_1/contactos/ct_1?tab=citas');
        const panel = await screen.findByRole('tabpanel', { name: 'Citas y cotizaciones' });
        expect(await within(panel).findByRole('link', { name: 'Cocina' })).toBeInTheDocument();
        cleanup();
        desktop = true;
        mount(clinic, '/w/ws_1/contactos/ct_1?tab=citas');
        expect(await screen.findByRole('link', { name: 'Cocina' })).toBeInTheDocument();
        expect(within(screen.getByRole('tabpanel', { name: 'Citas y cotizaciones' })).queryByRole('link', { name: 'Cocina' })).toBeNull();
    });

    it('en el celular el botón de escribir es corto y conserva su nombre completo', async () => {
        desktop = false;
        mount();
        await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
        expect(actions().getByRole('link', { name: 'Escribir por WhatsApp' })).toHaveTextContent(/^Escribir$/);
    });

    it('en el celular quedan dos a la vista, y «Cotizar» en «Más acciones» abre su hoja (0.92.0)', async () => {
        desktop = false;
        const user = mount();
        await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
        expect(names()).toEqual(['Escribir por WhatsApp', 'Agendar cita', 'Más acciones']);
        await user.click(actions().getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Cotizar' }));
        expect(where).toBe('?cotizar=ct_1');
    });

    it('en una tienda también se cotiza (0.92.0), y «Agregar a un grupo» va en «Más acciones»', async () => {
        const user = mount(shop);
        await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
        expect(names()).toEqual(['Escribir por WhatsApp', 'Cotizar', 'Más acciones']);
        await user.click(actions().getByRole('button', { name: 'Más acciones' }));
        expect(await screen.findByRole('menuitem', { name: 'Agregar a un grupo' })).toBeInTheDocument();
    });

    it('«Escribir un correo» pide el asunto y abre el chat; solo si el negocio recibe correos y la persona tiene uno (0.96.0)', async () => {
        const mails = { ...shop, connections: { site: 'connected', channels: ['mailbox'] } } as unknown as Workspace;
        const post = vi.spyOn(api, 'post').mockResolvedValue({ conversation_id: 'cnv_9' });
        profile = person({ phone: null });
        const user = mount(mails);
        await user.click(await screen.findByRole('button', { name: 'Escribir un correo' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Escribir un correo a Ana Gómez' }));
        expect(dialog.getByRole('button', { name: 'Empezar a escribir' })).toBeDisabled();
        await user.type(dialog.getByLabelText('Asunto'), 'Tu cotización');
        await user.click(dialog.getByRole('button', { name: 'Empezar a escribir' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations', { contact_id: 'ct_1', subject: 'Tu cotización' }));
        cleanup();
        profile = person({ email: null, phone: null });
        mount(mails);
        await screen.findByRole('heading', { level: 1 });
        expect(screen.queryByRole('button', { name: 'Escribir un correo' })).toBeNull();
    });

    it('quien no usa el embudo no cotiza: la segunda sigue siendo «Agregar a un grupo»', async () => {
        mount({ ...shop, abilities: shop.abilities.filter((a) => a !== 'useLeads') });
        await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
        expect(names()).toEqual(['Escribir por WhatsApp', 'Agregar a un grupo', 'Más acciones']);
    });

    it('con todo en cero no muestra cifras ni una gráfica vacía; con algo, solo lo que hay', async () => {
        mount();
        await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
        await screen.findByText('Formulario 1');
        for (const label of ['Valor ganado', 'Citas cumplidas', 'No asistió', 'Cotizaciones']) expect(screen.queryByText(label, { selector: 'dt *' })).toBeNull();
        cleanup();

        services = { totals: { ...totals, won_value: '900000.00', appointments_completed: 2 } };
        mount();
        const figures = await screen.findByLabelText('Cifras');
        expect(figures).toHaveTextContent('$900.000');
        expect(figures).not.toHaveTextContent('Cotizaciones');
        cleanup();

        mount(shop);
        await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
        await screen.findByText('Formulario 1');
        expect(screen.queryByText('Compras por mes')).toBeNull();
        expect(screen.queryByText('Ticket promedio')).toBeNull();
    });

    it('los títulos van en orden (h1, h2, h3) en el computador y en el celular', async () => {
        for (const wide of [true, false]) {
            desktop = wide;
            mount();
            await screen.findByRole('heading', { level: 1, name: 'Ana Gómez' });
            await waitFor(() => expect(screen.getAllByRole('heading').length).toBeGreaterThan(3));
            const levels = screen.getAllByRole('heading').map((h) => Number(h.getAttribute('aria-level') ?? h.tagName.slice(1)));
            expect(levels[0]).toBe(1);
            levels.forEach((level, i) => expect(level - (levels[i - 1] ?? 0), levels.join(',')).toBeLessThanOrEqual(1));
            cleanup();
        }
    });

    it('la historia corta no lleva filtros; «De dónde llegó» solo dice lo que se sabe', async () => {
        mount();
        await screen.findByText('Formulario 1');
        expect(screen.queryByRole('group', { name: 'Filtrar la actividad' })).toBeNull();
        expect(screen.queryByText('Sin datos')).toBeNull();
        expect(screen.queryByText('No ha respondido la encuesta')).toBeNull();
        expect(screen.getByText('Lo vimos por primera vez')).toBeInTheDocument();
        cleanup();

        events = Array.from({ length: 9 }, (_, i) => event(i + 1));
        mount();
        await screen.findByText('Formulario 1');
        expect(screen.getByRole('group', { name: 'Filtrar la actividad' })).toBeInTheDocument();
    });
});
