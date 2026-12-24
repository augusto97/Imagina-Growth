import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useCallback } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { useShortcuts } from '@/hooks/useShortcuts';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { useUi } from '@/stores/ui';
import { LAYOUT_CLASS, effectiveSidebarCollapsed, pageLayout } from './pageLayout';
import { CommandPalette } from './CommandPalette';
import { Sidebar } from './Sidebar';

const workspace: Workspace = {
    id: 'ws_1',
    name: 'Café del Eje',
    slug: 'cafe-del-eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    industry: null,
    legal_name: null,
    privacy_policy_url: null,
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'viewAssignedContacts', 'viewAllContacts', 'manageMarketing', 'useInbox'],
    requires_two_factor: false,
};

const me: Me = {
    user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafedeleje.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function renderSidebar(
    mode: 'fixed' | 'drawer' = 'fixed',
    ws: Workspace = workspace,
    path = '/w/ws_1/contactos',
    badge?: { unread: number; needs_person: number; comments?: number },
    props: { collapsed?: boolean; onToggle?: () => void; subnavIcons?: boolean } = {},
) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    if (badge) client.setQueryData(['ws', ws.id, 'inbox', 'badge'], badge);
    return render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[path]}>
                    <WorkspaceContext.Provider value={{ workspace: ws, me: { ...me, workspaces: [ws] } }}>
                        <Sidebar mode={mode} {...props} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    useUi.setState({ sidebarCollapsed: false });
    // jsdom no trae ResizeObserver y el tooltip (floating-ui) lo usa para ubicarse.
    if (!('ResizeObserver' in globalThis)) {
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe() {}
                unobserve() {}
                disconnect() {}
            },
        );
    }
});
afterEach(cleanup);

describe('menú por secciones (rediseño v2 §3)', () => {
    it('muestra las secciones con nombre de resultado y despliega la subnavegación de la actual', () => {
        renderSidebar();
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        const names = [...nav.querySelectorAll(':scope > ul > li > a')].map((a) => a.textContent);
        expect(names).toEqual(['Inicio', 'Conversaciones', 'Clientes', 'Resultados', 'Estrategias', 'Configuración']);
        // /contactos es parte de Clientes: la sección lleva a su página de entrada y se despliega con sus pantallas.
        expect(within(nav).getByRole('link', { name: 'Clientes' })).toHaveAttribute('href', '/w/ws_1/clientes');
        const sub = within(nav).getByRole('list', { name: 'Secciones de Clientes' });
        expect(within(sub).getByRole('link', { name: 'Personas' })).toHaveAttribute('aria-current', 'page');
        expect(within(sub).getByRole('link', { name: 'Grupos de clientes' })).toHaveAttribute('href', '/w/ws_1/segmentos');
        expect(within(nav).queryByRole('link', { name: 'Automatizaciones' })).not.toBeInTheDocument();
        expect(within(nav).getByRole('link', { name: 'Inicio' })).toHaveAttribute('href', '/w/ws_1');
    });

    it('una pantalla que no sale en el menú de ese negocio despliega igual su sección (Leads de anuncios en una tienda, 0.59.0)', () => {
        const ws: Workspace = { ...workspace, business_type: 'store', in_use: [], nav_pins: [] };
        renderSidebar('fixed', ws, '/w/ws_1/leads-de-anuncios');
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        expect(within(nav).getByRole('group', { name: 'Secciones de Estrategias' })).toBeInTheDocument();
        // Antes la sección no se reconocía y el menú quedaba cerrado.
        expect(within(nav).getByRole('link', { name: 'Todas las herramientas' })).toBeInTheDocument();
        // Lo que ya conoce del menú (el punto de «nuevo») no pasa a las demás pruebas.
        localStorage.clear();
    });

    it('«Crear con IA» despliega Estrategias pero no marca Plantillas como la pantalla actual (0.59.0)', () => {
        const ws: Workspace = { ...workspace, in_use: ['templates'], nav_pins: [] };
        renderSidebar('fixed', ws, '/w/ws_1/copiloto');
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        const tree = within(nav).getByRole('group', { name: 'Secciones de Estrategias' });
        expect(within(tree).getByRole('link', { name: 'Plantillas' })).not.toHaveAttribute('aria-current');
        // En Plantillas sí.
        cleanup();
        renderSidebar('fixed', ws, '/w/ws_1/plantillas');
        const again = within(screen.getByRole('navigation', { name: 'Navegación principal' })).getByRole('group', { name: 'Secciones de Estrategias' });
        expect(within(again).getByRole('link', { name: 'Plantillas' })).toHaveAttribute('aria-current', 'page');
        localStorage.clear();
    });

    it('ninguna entrada se parte en dos renglones: el nombre se corta con «…» y el tooltip lo dice completo (0.59.0)', () => {
        renderSidebar('fixed', workspace, '/w/ws_1/consentimiento');
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        const sub = within(nav).getByRole('list', { name: 'Secciones de Configuración' });
        const link = within(sub).getByRole('link', { name: 'Privacidad y consentimiento' });
        const label = link.querySelector('[data-truncate]');
        expect(label).toHaveTextContent('Privacidad y consentimiento');
        expect(label).toHaveClass('igr:truncate');
        for (const entry of within(sub).getAllByRole('link')) {
            expect(entry.querySelector('[data-truncate]') ?? entry, entry.textContent).toHaveClass('igr:truncate');
        }
    });

    it('Estrategias muestra solo las herramientas en uso, fijadas o abierta, por grupo, y lleva a todas', () => {
        const ws: Workspace = { ...workspace, in_use: ['flows', 'reviews'], nav_pins: ['campaigns'] };
        renderSidebar('fixed', ws, '/w/ws_1/en-el-sitio/banners');
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        const tree = within(nav).getByRole('group', { name: 'Secciones de Estrategias' });
        const links = within(tree)
            .getAllByRole('link')
            .map((a) => a.textContent);
        expect(links).toEqual(['Automatizaciones', 'Campañas', 'Banners personalizados', 'Reseñas', 'Todas las herramientas']);
        // El título del grupo va en un renglón con su nombre corto; el completo, al pasar el puntero (0.59.0).
        expect(within(tree).getByRole('list', { name: 'Mensajes y campañas' })).toBeInTheDocument();
        expect(within(tree).getByText('Mensajes y campañas')).toHaveAttribute('title', 'Mensajes automáticos y campañas');
        expect(within(tree).getByText('Mensajes y campañas')).toHaveClass('igr:truncate');
        expect(within(tree).getByRole('link', { name: 'Banners personalizados' })).toHaveAttribute('aria-current', 'page');
        expect(within(tree).getByRole('link', { name: 'Todas las herramientas' })).toHaveAttribute('href', '/w/ws_1/estrategias?vista=herramientas');
        // La fijada se puede quitar; la abierta (sin uso) se puede fijar.
        expect(within(tree).getByRole('button', { name: 'Quitar del menú: Campañas' })).toBeInTheDocument();
        expect(within(tree).getByRole('button', { name: 'Fijar en el menú: Banners personalizados' })).toBeInTheDocument();
        expect(within(tree).queryByRole('link', { name: 'Referidos y afiliados' })).not.toBeInTheDocument();
    });

    it('en la página de entrada, la sección es la página actual', () => {
        renderSidebar('fixed', workspace, '/w/ws_1/clientes');
        expect(screen.getByRole('link', { name: 'Clientes' })).toHaveAttribute('aria-current', 'page');
    });

    it('una sección que todavía no puede servir lleva un candado con su motivo para el lector de pantalla', () => {
        renderSidebar('fixed', { ...workspace, abilities: [...workspace.abilities, 'useInbox'], connections: { site: 'none', channels: [] } });
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        expect(within(nav).getByRole('link', { name: /^Conversaciones ?\(Necesita un canal conectado\)$/ })).toBeInTheDocument();
        expect(within(nav).getByRole('link', { name: /^Resultados ?\(Necesita tu web conectada\)$/ })).toBeInTheDocument();
        expect(within(nav).getByRole('link', { name: 'Clientes' })).toBeInTheDocument();
    });

    it('Agencia y Plataforma van aparte, en su propio grupo', () => {
        const admin: Workspace = { ...workspace, abilities: [...workspace.abilities, 'viewAgency', 'platformAdmin'] };
        renderSidebar('fixed', admin);
        const group = screen.getByRole('group', { name: 'Administración' });
        expect(
            within(group)
                .getAllByRole('link')
                .map((a) => a.textContent),
        ).toEqual(['Agencia', 'Plataforma']);
    });
});

describe('barra lateral contraíble (U9)', () => {
    it('se contrae a íconos con su nombre accesible, lo recuerda y vuelve a expandirse', async () => {
        const user = userEvent.setup();
        renderSidebar();
        const toggle = screen.getByRole('button', { name: 'Contraer la barra lateral' });
        expect(toggle).toHaveAttribute('aria-expanded', 'true');

        await user.click(toggle);
        expect(useUi.getState().sidebarCollapsed).toBe(true);
        const expand = screen.getByRole('button', { name: 'Expandir la barra lateral' });
        expect(expand).toHaveAttribute('aria-expanded', 'false');
        expect(document.getElementById('igr-sidebar')).toHaveClass('igr:w-14');
        // Contraída, cada sección sigue siendo un enlace con nombre y sin la subnavegación (va arriba del contenido).
        expect(screen.getByRole('link', { name: 'Clientes' })).toHaveAttribute('aria-current', 'page');
        expect(screen.queryByRole('link', { name: 'Personas' })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Inicio' })).toHaveAttribute('href', '/w/ws_1');
        expect(screen.getByRole('button', { name: 'Buscar o ir a…' })).toBeInTheDocument();

        await user.click(expand);
        expect(useUi.getState().sidebarCollapsed).toBe(false);
        expect(document.getElementById('igr-sidebar')).toHaveClass('igr:w-60');
    });

    it('con la barra contraída, el nombre aparece en un tooltip al enfocar con el teclado', async () => {
        useUi.setState({ sidebarCollapsed: true });
        const user = userEvent.setup();
        renderSidebar();
        await user.tab();
        await user.tab();
        expect(document.activeElement).toHaveAccessibleName(/Café del Eje/);
        expect(await screen.findByRole('tooltip')).toHaveTextContent('Café del Eje');
    });

    it('«App en el celular» está en el menú de la cuenta, para cualquier perfil (0.85.0)', async () => {
        renderSidebar('fixed', { ...workspace, role: 'viewer', abilities: ['viewWorkspace'] });
        await userEvent.click(screen.getByRole('button', { name: /Laura Gómez/ }));
        expect(await screen.findByRole('menuitem', { name: 'App en el celular' })).toBeInTheDocument();
    });

    it('en el panel del celular siempre va expandida y sin el botón de contraer', () => {
        useUi.setState({ sidebarCollapsed: true });
        renderSidebar('drawer');
        expect(screen.queryByRole('button', { name: /barra lateral/i })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Clientes' })).toHaveTextContent('Clientes');
        expect(document.querySelector('aside')).toHaveClass('igr:w-60');
    });
});

describe('⌘K con las secciones', () => {
    it('agrupa por sección y encuentra una pantalla por su nombre de antes', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        useUi.setState({ commandOpen: true });
        const user = userEvent.setup();
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter initialEntries={['/w/ws_1']}>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <CommandPalette />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        expect(screen.getByRole('option', { name: /Estrategias · resumen/ })).toBeInTheDocument();
        await user.type(screen.getByRole('combobox'), 'flujos');
        expect(screen.getByRole('option', { name: /Automatizaciones/ })).toBeInTheDocument();
        expect(screen.queryByRole('option', { name: /Personas/ })).not.toBeInTheDocument();
        // «Instalar la app» y «activar notificaciones» llevan a «App en el celular» (0.85.0).
        for (const words of ['instalar app', 'activar notificaciones', 'celular']) {
            await user.clear(screen.getByRole('combobox'));
            await user.type(screen.getByRole('combobox'), words);
            expect(screen.getByRole('option', { name: /App en el celular/ })).toBeInTheDocument();
        }
        useUi.setState({ commandOpen: false });
    });

    it('las herramientas que no salen en el menú siguen en ⌘K, también por el nombre de la sección de antes', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        useUi.setState({ commandOpen: true });
        const user = userEvent.setup();
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const ws: Workspace = { ...workspace, in_use: [], nav_pins: [] };
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter initialEntries={['/w/ws_1']}>
                    <WorkspaceContext.Provider value={{ workspace: ws, me: { ...me, workspaces: [ws] } }}>
                        <CommandPalette />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        await user.type(screen.getByRole('combobox'), 'en tu web');
        expect(screen.getByRole('option', { name: /Popups y formularios|Formularios/ })).toBeInTheDocument();
        useUi.setState({ commandOpen: false });
    });

    it('ordena por la calidad de la coincidencia y deja «Preguntar a la IA» al final (0.59.0)', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        useUi.setState({ commandOpen: true });
        const user = userEvent.setup();
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const ws: Workspace = { ...workspace, abilities: [...workspace.abilities, 'manageBilling', 'manageWorkspace', 'useAi'] };
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter initialEntries={['/w/ws_1']}>
                    <WorkspaceContext.Provider value={{ workspace: ws, me: { ...me, workspaces: [ws] } }}>
                        <CommandPalette />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        const box = screen.getByRole('combobox');
        await user.type(box, 'factur');
        let options = screen.getAllByRole('option').map((o) => o.textContent);
        expect(options[0]).toMatch(/Plan y facturación/);
        expect(options.at(-1)).toMatch(/Preguntar a la IA: «factur»/);
        expect(screen.queryByRole('option', { name: /Páginas de captura/ })).not.toBeInTheDocument();
        // El nombre exacto gana a lo que solo lo menciona en sus palabras de apoyo.
        await user.clear(box);
        await user.type(box, 'bandeja');
        options = screen.getAllByRole('option').map((o) => o.textContent);
        expect(options[0]).toMatch(/^Bandeja/);
        expect(options.at(-1)).toMatch(/Preguntar a la IA/);
        // Sin nada que coincida, la IA queda sola y elegida.
        await user.clear(box);
        await user.type(box, 'cuánto vendí ayer');
        expect(screen.getAllByRole('option')).toHaveLength(1);
        expect(screen.getByRole('option', { name: /Preguntar a la IA/ })).toHaveAttribute('aria-selected', 'true');
        useUi.setState({ commandOpen: false });
    });

    it('encuentra cómo responde la IA en los comentarios, solo quien usa la bandeja (0.86.0)', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        const user = userEvent.setup();
        for (const [abilities, found] of [
            [workspace.abilities, true],
            [workspace.abilities.filter((a) => a !== 'useInbox'), false],
        ] as const) {
            useUi.setState({ commandOpen: true });
            const ws: Workspace = { ...workspace, abilities: [...abilities] };
            const view = render(
                <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                    <MemoryRouter initialEntries={['/w/ws_1']}>
                        <WorkspaceContext.Provider value={{ workspace: ws, me: { ...me, workspaces: [ws] } }}>
                            <CommandPalette />
                        </WorkspaceContext.Provider>
                    </MemoryRouter>
                </QueryClientProvider>,
            );
            await user.type(screen.getByRole('combobox'), 'ia comentarios');
            expect(screen.queryAllByRole('option', { name: 'La IA en los comentarios' })).toHaveLength(found ? 1 : 0);
            useUi.setState({ commandOpen: false });
            view.unmount();
        }
    });

    it('encuentra la página de ayuda del negocio, solo quien administra el agente (0.91.0)', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        const user = userEvent.setup();
        for (const [abilities, found] of [
            [[...new Set([...workspace.abilities, 'useInbox', 'manageInbox'])], true],
            [workspace.abilities.filter((a) => a !== 'manageInbox'), false],
        ] as const) {
            useUi.setState({ commandOpen: true });
            const ws: Workspace = { ...workspace, abilities: [...abilities] };
            const view = render(
                <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                    <MemoryRouter initialEntries={['/w/ws_1']}>
                        <WorkspaceContext.Provider value={{ workspace: ws, me: { ...me, workspaces: [ws] } }}>
                            <CommandPalette />
                            <PathProbe />
                        </WorkspaceContext.Provider>
                    </MemoryRouter>
                </QueryClientProvider>,
            );
            await user.type(screen.getByRole('combobox'), 'preguntas frecuentes');
            const options = screen.queryAllByRole('option', { name: 'Página de ayuda para tus clientes' });
            expect(options).toHaveLength(found ? 1 : 0);
            if (options[0]) {
                await user.click(options[0]);
                expect(screen.getByTestId('path').textContent).toBe('/w/ws_1/bandeja/agente?seccion=conocimiento&parte=ayuda');
            }
            useUi.setState({ commandOpen: false });
            view.unmount();
        }
    });
});

function PathProbe() {
    const location = useLocation();
    return <span data-testid="path">{location.pathname + location.search}</span>;
}

function ShortcutsProbe({ onToggle }: { onToggle: () => void }) {
    const noop = useCallback(() => undefined, []);
    useShortcuts({ onPalette: noop, onGo: () => false, onToggleSidebar: onToggle });
    return <input aria-label="campo" />;
}

describe('⌘B / Ctrl+B', () => {
    afterEach(() => {
        cleanup();
    });

    it('contrae la barra fuera de los campos de texto, no dentro (ahí es negrita)', () => {
        let calls = 0;
        render(<ShortcutsProbe onToggle={() => calls++} />);
        act(() => {
            fireEvent.keyDown(window, { key: 'b', ctrlKey: true });
            fireEvent.keyDown(window, { key: 'B', metaKey: true });
        });
        expect(calls).toBe(2);
        fireEvent.keyDown(screen.getByLabelText('campo'), { key: 'b', ctrlKey: true });
        fireEvent.keyDown(window, { key: 'b' });
        fireEvent.keyDown(window, { key: 'b', ctrlKey: true, shiftKey: true });
        expect(calls).toBe(2);
    });
});

describe('la bandeja a todo lo alto (0.59.0)', () => {
    it('en la bandeja la barra va plegada a íconos por debajo de 1536 px, salvo que la persona la abra', () => {
        // Las demás pantallas siguen la preferencia de siempre.
        expect(effectiveSidebarCollapsed('default', false, true, false)).toBe(false);
        expect(effectiveSidebarCollapsed('fullBleed', true, null, true)).toBe(true);
        // En la bandeja, sin preferencia propia: plegada por debajo de 1536 y como la global por encima.
        expect(effectiveSidebarCollapsed('fill', false, null, false)).toBe(true);
        expect(effectiveSidebarCollapsed('fill', false, null, true)).toBe(false);
        expect(effectiveSidebarCollapsed('fill', true, null, true)).toBe(true);
        // Lo que la persona eligió en la bandeja manda, en cualquier ancho.
        expect(effectiveSidebarCollapsed('fill', true, false, false)).toBe(false);
        expect(effectiveSidebarCollapsed('fill', false, true, true)).toBe(true);
    });

    it('plegada, la sección actual muestra sus pantallas como íconos con nombre y el botón usa el toggle de la pantalla', async () => {
        const user = userEvent.setup();
        const onToggle = vi.fn();
        renderSidebar('fixed', workspace, '/w/ws_1/bandeja', undefined, { collapsed: true, onToggle, subnavIcons: true });
        expect(document.getElementById('igr-sidebar')).toHaveClass('igr:w-14');
        const icons = screen.getByRole('list', { name: 'Secciones de Conversaciones' });
        expect(within(icons).getByRole('link', { name: 'Bandeja' })).toHaveAttribute('aria-current', 'page');
        expect(within(icons).getByRole('link', { name: 'Mis tableros' })).toHaveAttribute('href', '/w/ws_1/tableros');
        // La preferencia global no cambia: la bandeja guarda la suya.
        await user.click(screen.getByRole('button', { name: 'Expandir la barra lateral' }));
        expect(onToggle).toHaveBeenCalledTimes(1);
        expect(useUi.getState().sidebarCollapsed).toBe(false);
    });

    it('sin subnavIcons (las pantallas normales), plegada no repite la subnavegación', () => {
        renderSidebar('fixed', workspace, '/w/ws_1/bandeja', undefined, { collapsed: true });
        expect(screen.queryByRole('list', { name: 'Secciones de Conversaciones' })).not.toBeInTheDocument();
    });
});

describe('pageLayout', () => {
    it('la ruta más profunda decide: lienzo, llenar el alto o la columna normal', () => {
        expect(pageLayout([undefined, null])).toBe('default');
        expect(pageLayout([undefined, { fullBleed: true }])).toBe('fullBleed');
        expect(pageLayout([{ fullBleed: true }, { fill: true }])).toBe('fill');
        expect(pageLayout([{ fill: true }, undefined])).toBe('fill');
        // «fill» llena el alto y en el celular va de borde a borde (sin márgenes por debajo de md).
        expect(LAYOUT_CLASS.fill).toContain('igr:h-full');
        expect(LAYOUT_CLASS.fill).not.toMatch(/(^| )igr:p[xy]?-/);
    });
});

describe('Conversaciones a la vista (0.25.1)', () => {
    it('la entrada lleva directo a la bandeja y muestra los chats sin leer', () => {
        renderSidebar('fixed', workspace, '/w/ws_1/contactos', { unread: 7, needs_person: 0 });
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        const link = within(nav).getByRole('link', { name: /^Conversaciones/ });
        expect(link).toHaveAttribute('href', '/w/ws_1/bandeja');
        expect(link).toHaveTextContent('7');
        expect(link).toHaveAccessibleName(/^Conversaciones ?\(7 chats sin leer\)$/);
    });

    it('sin nada pendiente no hay número', () => {
        renderSidebar('fixed', workspace, '/w/ws_1/contactos', { unread: 0, needs_person: 0 });
        const nav = screen.getByRole('navigation', { name: 'Navegación principal' });
        expect(within(nav).getByRole('link', { name: 'Conversaciones' })).toHaveTextContent(/^Conversaciones$/);
    });
});

it('dice cuántos comentarios esperan, en su entrada (0.78.0)', () => {
    renderSidebar('fixed', workspace, '/w/ws_1/bandeja', { unread: 0, needs_person: 0, comments: 100 });
    expect(screen.getByRole('link', { name: /^Comentarios\s*\(99\+ pendientes\)$/ })).toBeTruthy();
    cleanup();
    renderSidebar('fixed', workspace, '/w/ws_1/bandeja', { unread: 0, needs_person: 0, comments: 1 }, { collapsed: true, subnavIcons: true });
    expect(screen.getByRole('link', { name: 'Comentarios · 1 pendiente' })).toBeTruthy();
    cleanup();
    renderSidebar('fixed', workspace, '/w/ws_1/bandeja', { unread: 0, needs_person: 0 });
    expect(screen.getByRole('link', { name: 'Comentarios' })).toBeTruthy();
});
