import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { useUi } from '@/stores/ui';
import { TooltipProvider } from '@/components/ui/tooltip';
import { BottomNav, bottomSections } from './BottomNav';
import { MobileNav } from './MobileNav';
import { conversationInPath, type InboxBadgeCounts, inboxBadgeView } from './inboxBadge';
import { navContext, SECTIONS, sectionLink, visibleSections } from './nav';

/*
 * Conversaciones a la vista (0.25.1): la barra de abajo del celular, el número de chats y «Conversaciones» directo a la
 * bandeja.
 */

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

function phone(on: boolean) {
    vi.stubGlobal('matchMedia', (query: string) => ({
        matches: on && query.includes('max-width: 767px'),
        media: query,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
    }));
}

function renderBar(path: string, badge: InboxBadgeCounts | null = null, ws: Workspace = workspace, top = false) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    if (badge) client.setQueryData(['ws', ws.id, 'inbox', 'badge'], badge);
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { ...me, workspaces: [ws] } }}>
                    {top ? (
                        <TooltipProvider>
                            <MobileNav />
                        </TooltipProvider>
                    ) : null}
                    <BottomNav />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    phone(true);
    useUi.setState({ mobileMenuAt: null });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('barra de abajo del celular', () => {
    it('Inicio, Conversaciones (a la bandeja), Clientes, Resultados y Menú; marca la sección actual', () => {
        renderBar('/w/ws_1/contactos');
        const nav = screen.getByRole('navigation', { name: 'Accesos rápidos' });
        // «Conversaciones» no cabe en un quinto de un celular: abajo se llama «Chats».
        expect(within(nav).getAllByRole('link').map((a) => a.textContent)).toEqual(['Inicio', 'Chats', 'Clientes', 'Resultados']);
        expect(within(nav).getByRole('link', { name: 'Chats' })).toHaveAttribute('href', '/w/ws_1/bandeja');
        expect(within(nav).getByRole('link', { name: 'Clientes' })).toHaveAttribute('aria-current', 'page');
        expect(within(nav).getByRole('link', { name: 'Inicio' })).not.toHaveAttribute('aria-current');
        expect(within(nav).getByRole('button', { name: 'Menú' })).toBeInTheDocument();
    });

    it('«Menú» abre el menú completo en esta página', () => {
        renderBar('/w/ws_1/contactos');
        fireEvent.click(screen.getByRole('button', { name: 'Menú' }));
        expect(useUi.getState().mobileMenuAt).toBe('/w/ws_1/contactos');
    });

    it('lleva el número de los que esperan a una persona, dicho también para el lector de pantalla', () => {
        renderBar('/w/ws_1', { unread: 3, needs_person: 0, waiting: 1 });
        const link = screen.getByRole('link', { name: /^Chats/ });
        expect(link).toHaveTextContent(/^1\s*Chats/);
        expect(link).toHaveAccessibleName(/^Chats ?\(1 espera a una persona, 3 chats sin leer\)$/);
    });

    it('con un chat abierto en el celular no se pinta (el editor necesita ese espacio); en la tableta sí', () => {
        const chat = '/w/ws_1/bandeja/cnv_01HZZZZZZZZZZZZZZZZZZZZZZZ';
        renderBar(chat);
        expect(screen.queryByRole('navigation', { name: 'Accesos rápidos' })).not.toBeInTheDocument();
        cleanup();
        phone(false);
        renderBar(chat);
        expect(screen.getByRole('navigation', { name: 'Accesos rápidos' })).toBeInTheDocument();
    });

    it('un solo menú (0.81.0): arriba no se repite si está «Menú» abajo; con un chat abierto en el celular no sale ninguna barra', () => {
        renderBar('/w/ws_1/contactos', null, workspace, true);
        expect(screen.getByRole('button', { name: /^Buscar/ })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Abrir el menú' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Menú' })).toBeInTheDocument();
        cleanup();
        renderBar('/w/ws_1/bandeja/cnv_01HZZZZZZZZZZZZZZZZZZZZZZZ', null, workspace, true);
        expect(screen.queryByRole('banner')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Menú' })).toBeNull();
        cleanup();
        // Sin barra de abajo (nada de lo suyo sale ahí), el menú sigue arriba.
        renderBar('/w/ws_1/ajustes', null, { ...workspace, abilities: [] }, true);
        expect(Boolean(screen.queryByRole('button', { name: 'Abrir el menú' }))).toBe(screen.queryByRole('button', { name: 'Menú' }) === null);
    });

    it('sin la bandeja (rol sin permiso), Conversaciones no sale', () => {
        renderBar('/w/ws_1', null, { ...workspace, abilities: ['viewWorkspace', 'viewDashboards', 'viewAssignedContacts'] });
        const nav = screen.getByRole('navigation', { name: 'Accesos rápidos' });
        expect(within(nav).queryByRole('link', { name: /Chats/ })).not.toBeInTheDocument();
    });
});

describe('Conversaciones directo a la bandeja', () => {
    it('la sección lleva a la bandeja si se puede ver; si no, a su página de entrada', () => {
        const ctx = navContext(workspace);
        const conversations = SECTIONS.find((s) => s.key === 'conversations');
        const customers = SECTIONS.find((s) => s.key === 'customers');
        if (!conversations || !customers) throw new Error('faltan secciones');
        expect(sectionLink('/w/ws_1', conversations, ctx)).toBe('/w/ws_1/bandeja');
        expect(sectionLink('/w/ws_1', customers, ctx)).toBe('/w/ws_1/clientes');
        expect(sectionLink('/w/ws_1', { ...conversations, items: [] }, ctx)).toBe('/w/ws_1/conversaciones');
    });

    it('las secciones de la barra de abajo salen en su orden y sin las que la persona no ve', () => {
        const all = visibleSections(navContext(workspace));
        expect(bottomSections(all).map((s) => s.key)).toEqual(['home', 'conversations', 'customers', 'results']);
        expect(bottomSections(all.filter((s) => s.key !== 'results')).map((s) => s.key)).toEqual(['home', 'conversations', 'customers']);
    });
});

describe('el número de Conversaciones', () => {
    it('los que esperan a una persona, como en el Inicio y la bandeja (0.84.0); si no hay, los sin leer; «99+» desde 100; nada en cero', () => {
        expect(inboxBadgeView(undefined)).toBeNull();
        expect(inboxBadgeView({ unread: 0, needs_person: 0, waiting: 0 })).toBeNull();
        // `needs_person` son solo los que pasó la IA: el número es `waiting`, que también cuenta los que nadie ha respondido.
        expect(inboxBadgeView({ unread: 1, needs_person: 0, waiting: 2 })).toMatchObject({ text: '2', tone: 'warning', unread: 1 });
        expect(inboxBadgeView({ unread: 0, needs_person: 1, waiting: 2 })).toMatchObject({ text: '2', tone: 'warning' });
        expect(inboxBadgeView({ unread: 4, needs_person: 0, waiting: 0 })).toMatchObject({ text: '4', tone: 'brand' });
        expect(inboxBadgeView({ unread: 140, needs_person: 0, waiting: 0 })).toMatchObject({ text: '99+', count: 140 });
    });

    it('el chat abierto se lee de la URL', () => {
        expect(conversationInPath('/w/ws_1/bandeja/cnv_01HZZZZZZZZZZZZZZZZZZZZZZZ')).toBe('cnv_01HZZZZZZZZZZZZZZZZZZZZZZZ');
        expect(conversationInPath('/w/ws_1/bandeja')).toBeNull();
        expect(conversationInPath('/w/ws_1/bandeja/agente')).toBeNull();
    });
});
