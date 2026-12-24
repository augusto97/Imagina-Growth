import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { CommandPalette } from '@/components/layout/CommandPalette';
import { navContext } from '@/components/layout/nav';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import { useUi } from '@/stores/ui';
import { createOptions, useQuick } from './model';
import { QuickHost } from './QuickHost';

/*
 * ⌘K también crea (0.84.0, U23): «nueva cita», «nueva persona», «nuevo chat», «cobrar» y «nueva campaña» abren lo que ya existe, sin
 * buscar primero su pantalla.
 */

const OWNER: Ability[] = ['viewWorkspace', 'viewDashboards', 'manageWorkspace', 'viewAllContacts', 'viewAssignedContacts', 'editContacts', 'manageMarketing', 'useInbox', 'useLeads'];
const clinic = (over: Partial<Workspace> = {}): Workspace =>
    ({
        id: 'ws_1',
        name: 'Clínica Sonrisas',
        locale: 'es-CO',
        currency: 'COP',
        country: 'CO',
        timezone: 'America/Bogota',
        settings: {},
        role: 'owner',
        abilities: OWNER,
        business_type: 'services',
        vertical: 'health',
        modules: ['inbox', 'ai_agent', 'services', 'bookings'],
        connections: { site: 'connected', channels: ['whatsapp'], payments: true, charges: true },
        ...over,
    }) as unknown as Workspace;
const options = (over: Partial<Workspace> = {}) => createOptions(navContext(clinic(over)));

describe('qué se puede crear desde ⌘K', () => {
    it('todo, para quien administra un negocio con agenda y cobros', () => {
        expect(options()).toEqual(['contact', 'booking', 'chat', 'charge', 'quote', 'campaign']);
    });

    it('lo que no aplica al negocio, no está en el plan o no está conectado no sale', () => {
        expect(options({ business_type: 'store', modules: ['inbox'], connections: { site: 'connected', channels: ['whatsapp'], payments: false } })).toEqual(['contact', 'chat', 'campaign']);
        expect(options({ connections: { site: 'connected', channels: [], payments: true } as unknown as Workspace['connections'] })).toEqual(['contact', 'booking', 'quote', 'campaign']);
    });

    it('«Abrir un caso» sale en un negocio que ya los usa (0.91.0)', () => {
        const cases = { site: 'connected', channels: ['whatsapp'], payments: true, charges: true, cases: true } as Workspace['connections'];
        expect(options({ connections: cases })).toEqual(['contact', 'booking', 'chat', 'charge', 'quote', 'case', 'campaign']);
        expect(options({ connections: cases, modules: ['services', 'bookings'] })).not.toContain('case');
        expect(options({ connections: cases, abilities: ['viewWorkspace', 'viewDashboards'] })).toEqual([]);
    });

    it('cada rol ve lo que puede hacer', () => {
        expect(options({ abilities: ['useInbox', 'viewAssignedContacts'] })).toEqual(['chat', 'charge']);
        expect(options({ abilities: ['viewWorkspace', 'viewDashboards'] })).toEqual([]);
        // Cotizar (0.92.0) es de quien usa el embudo, también en una tienda.
        expect(options({ abilities: ['useInbox', 'useLeads', 'viewAssignedContacts'], business_type: 'store' })).toContain('quote');
    });
});

describe('⌘K crea', () => {
    const ana = { id: 'ct_1', name: 'Ana Gómez', email: null, phone: '+573001112233' };
    const where = () => screen.getByTestId('donde').textContent;
    function Where() {
        const { pathname, search } = useLocation();
        return <p data-testid="donde">{pathname + search}</p>;
    }
    const mount = (workspace = clinic()) =>
        render(
            <MemoryRouter initialEntries={['/w/ws_1/hoy']}>
                <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
                    <TooltipProvider>
                        <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me }}>
                            <Where />
                            <Palette />
                            <QuickHost />
                        </WorkspaceContext.Provider>
                    </TooltipProvider>
                </QueryClientProvider>
            </MemoryRouter>,
        );
    function Palette() {
        return useUi((s) => s.commandOpen) ? <CommandPalette /> : null;
    }
    const type = async (user: ReturnType<typeof userEvent.setup>, text: string) => {
        await user.type(screen.getByRole('combobox', { name: 'Paleta de comandos' }), text);
        await waitFor(() => expect(document.querySelector('[cmdk-item][data-selected="true"]')).not.toBeNull());
        await user.keyboard('{Enter}');
    };

    beforeAll(async () => {
        await loadAllTexts();
        vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
        Element.prototype.scrollIntoView = () => undefined;
    });
    beforeEach(() => {
        useUi.setState({ commandOpen: true });
        useQuick.setState({ what: null });
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/contacts') ? { data: [ana] } : { data: [] }));
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it.each([
        ['nueva cita', '/w/ws_1/agenda?nueva='],
        ['agendar', '/w/ws_1/agenda?nueva='],
        ['nueva campaña', '/w/ws_1/campanas/nueva'],
        ['nueva cotización', '/w/ws_1/hoy?cotizar=nueva'],
        ['cotizar', '/w/ws_1/hoy?cotizar=nueva'],
        ['cotizaciones', '/w/ws_1/leads?tab=cotizaciones'],
    ])('«%s» y Enter lleva a hacerlo', async (text, path) => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        mount();
        await type(user, text);
        expect(where()).toBe(path);
        expect(useUi.getState().commandOpen).toBe(false);
    });

    it('«nuevo» y «nueva» muestran todo lo que se puede crear', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        mount();
        for (const text of ['nuevo', 'nueva']) {
            const box = screen.getByRole('combobox', { name: 'Paleta de comandos' });
            await user.clear(box);
            await user.type(box, text);
            for (const name of ['Nueva persona', 'Nueva cita', 'Nuevo chat', 'Cobrar', 'Nueva cotización', 'Nueva campaña']) expect(screen.getByRole('option', { name })).toBeVisible();
        }
    });

    it('«nueva persona» abre el mismo formulario de Personas, encima de la pantalla donde estás', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        mount();
        await type(user, 'nueva persona');
        expect(await screen.findByRole('dialog', { name: 'Nueva persona' })).toBeInTheDocument();
        expect(where()).toBe('/w/ws_1/hoy');
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('«nuevo chat» pregunta con quién y abre el chat de esa persona, sin tocar el mouse', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        mount();
        await type(user, 'nuevo chat');
        expect(await screen.findByRole('dialog', { name: 'Nuevo chat' })).toBeInTheDocument();
        await waitFor(() => expect(screen.getByLabelText('Persona')).toHaveFocus());
        await user.keyboard('ana');
        await screen.findByRole('option', { name: /Ana Gómez/ });
        await user.keyboard('{Enter}');
        expect(where()).toBe('/w/ws_1/bandeja?contacto=ct_1');
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('«cobrar» abre el mismo «Nuevo cobro» de Cobros: a quién y cuánto, sin abrirle un chat a quien no tiene', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const post = vi.spyOn(api, 'post');
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.endsWith('/payment-links') ? { ready: true, provider: 'Wompi', currency: 'COP', links: [], has_chat: false } : { data: [ana] }),
        );
        mount();
        await type(user, 'cobrar');
        const who = () => screen.getByLabelText('¿A quién le cobras?');
        await waitFor(() => expect(who()).toHaveFocus());
        await user.keyboard('ana');
        await screen.findByRole('option', { name: /Ana Gómez/ });
        await user.keyboard('{Enter}');
        expect(await screen.findByText('No tiene un chat contigo: copia o comparte el enlace.')).toBeInTheDocument();
        expect(screen.getByRole('dialog', { name: 'Nuevo cobro' })).toBeInTheDocument();
        expect(screen.getByLabelText('Concepto')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        expect(where()).toBe('/w/ws_1/hoy');
        await user.click(screen.getByRole('button', { name: 'Cambiar' }));
        expect(who()).toHaveFocus();
        // Sin una lista a la vista, Escape cierra el diálogo a la primera.
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('los casos se encuentran antes de que salgan en el menú, por como cada quien los llama; sus ajustes, solo quien administra (0.91.0)', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        mount();
        await type(user, 'pqr');
        expect(where()).toBe('/w/ws_1/casos');
        cleanup();
        useUi.setState({ commandOpen: true });
        mount(clinic({ abilities: [...OWNER, 'manageInbox'] }));
        await type(user, 'ajustes de los casos');
        expect(where()).toBe('/w/ws_1/casos/ajustes');
    });

    it('«abrir un caso» pregunta de quién es, encima de la pantalla donde estás (0.91.0)', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        mount(clinic({ connections: { site: 'connected', channels: ['whatsapp'], cases: true } }));
        await type(user, 'abrir un caso');
        expect(await screen.findByRole('dialog', { name: 'Abrir un caso' })).toBeInTheDocument();
        await waitFor(() => expect(screen.getByLabelText('¿De quién es?')).toHaveFocus());
        expect(where()).toBe('/w/ws_1/hoy');
    });

    it('sin una pasarela, «cobrar» lleva a conectarla a quien puede; a los demás no les sale', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const off = { site: 'connected', channels: ['whatsapp'], payments: false } as Workspace['connections'];
        mount(clinic({ connections: off }));
        await type(user, 'cobrar');
        expect(where()).toBe('/w/ws_1/conexiones?tarjeta=cobros');
        cleanup();
        useUi.setState({ commandOpen: true });
        mount(clinic({ connections: off, abilities: ['useInbox', 'viewAssignedContacts'] }));
        await user.type(screen.getByRole('combobox', { name: 'Paleta de comandos' }), 'cobrar');
        expect(screen.queryByText('Conectar cobros')).toBeNull();
    });
});
