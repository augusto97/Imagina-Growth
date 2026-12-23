import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { locatePage, navContext, visibleSections } from '@/components/layout/nav';
import { PageContext } from '@/components/layout/pageContext';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { SectionSummary } from './api';
import { samePlace, SectionHomePage, shownFigures } from './SectionHomePage';

/*
 * La portada de una sección (v5, docs/diseno/rediseno-v5.md): lo primero que conviene hacer y las cifras en una sola pieza,
 * sin decir dos veces el mismo dato ni poner dos botones que llevan a lo mismo, y las herramientas en una lista.
 */

const ABILITIES: Ability[] = ['viewWorkspace', 'viewDashboards', 'useInbox', 'manageInbox', 'editContacts', 'viewAllContacts', 'manageSites', 'manageMembers', 'manageWorkspace', 'useLeads'];

function workspace(patch: Partial<Workspace> = {}): Workspace {
    return {
        id: 'ws_1',
        name: 'Negocio de prueba',
        slug: 'prueba',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities: ABILITIES,
        requires_two_factor: false,
        connections: { site: 'connected', channels: ['whatsapp'] },
        ...patch,
    } as unknown as Workspace;
}

function summary(patch: Partial<SectionSummary>): SectionSummary {
    return {
        section: 'conversations',
        business_type: 'services',
        currency: 'COP',
        month: { from: '2026-12-01', to: '2026-12-23' },
        figures: [
            { key: 'waiting', value: 3, unit: 'count', to: 'bandeja' },
            { key: 'open', value: 9, unit: 'count', to: 'bandeja' },
            { key: 'unassigned', value: 4, unit: 'count', to: 'bandeja' },
            { key: 'money', value: 250000, unit: 'money', to: 'analitica' },
        ],
        next: { kind: 'reply', to: 'bandeja', params: { count: 3 } },
        ...patch,
    };
}

function open(path: string, data: SectionSummary, ws = workspace()) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/sections/') && !url.includes('strategies') ? data : { data: [] }));
    const nav = navContext(ws);
    const place = locatePage(visibleSections(nav), nav, `/w/ws_1/${path}`, '/w/ws_1');
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: ws, me: { id: 'usr_1' } as unknown as Me }}>
                <TooltipProvider>
                    <PageContext.Provider value={place ? { ...place, base: '/w/ws_1' } : null}>
                        <MemoryRouter initialEntries={[`/w/ws_1/${path}`]}>
                            <SectionHomePage />
                        </MemoryRouter>
                    </PageContext.Provider>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('qué cifras se muestran', () => {
    it('quita la que ya dice «Empieza por aquí» y deja las demás', () => {
        const figures = summary({}).figures;
        expect(shownFigures('conversations', figures, { kind: 'reply' }).map((f) => f.key)).toEqual(['open', 'unassigned', 'money']);
        expect(shownFigures('conversations', figures, { kind: 'assign' }).map((f) => f.key)).toEqual(['waiting', 'open', 'money']);
        expect(shownFigures('conversations', figures, { kind: 'agent' })).toHaveLength(4);
        expect(shownFigures('conversations', figures, null)).toHaveLength(4);
    });

    it('en Configuración no hay cifras: cada fila dice cómo está', () => {
        expect(shownFigures('settings', [{ key: 'members', value: 1, unit: 'count', to: 'equipo' }], null)).toEqual([]);
    });

    it('dos rutas son el mismo lugar sin mirar lo que va después de «?»', () => {
        expect(samePlace('equipo?invitar=1', 'equipo?invitar=1')).toBe(true);
        expect(samePlace('sitios?conectar=1', 'sitios')).toBe(true);
        expect(samePlace('bandeja', 'bandeja/agente')).toBe(false);
    });
});

describe('la portada', () => {
    it('dice una sola vez cuántos esperan, sin repetir el botón, y cada cifra lleva a su lista', async () => {
        open('conversaciones', summary({}));
        expect(await screen.findByRole('heading', { name: '3 clientes esperan tu respuesta' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Responder' })).toHaveAttribute('href', '/w/ws_1/bandeja');
        expect(screen.queryByText('Esperan respuesta')).toBeNull();
        expect(screen.queryByRole('link', { name: 'Abrir la bandeja' })).toBeNull();
        expect(screen.getByRole('link', { name: 'Sin asignar: 4' })).toHaveAttribute('href', '/w/ws_1/bandeja');
        expect(screen.getByRole('link', { name: /^Generado por tus chats: / })).toHaveAttribute('href', '/w/ws_1/analitica');
        const tools = screen.getByRole('list', { name: 'Lo que hay en Conversaciones' });
        expect(within(tools).getByRole('link', { name: /Bandeja/ })).toHaveAttribute('href', '/w/ws_1/bandeja');
    });

    it('el botón de arriba sí sale cuando lleva a otra parte', async () => {
        open('conversaciones', summary({ next: { kind: 'agent', to: 'bandeja/agente', params: [] } }));
        expect(await screen.findByRole('heading', { name: 'Deja que la IA responda por ti' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Abrir la bandeja' })).toHaveAttribute('href', '/w/ws_1/bandeja');
        expect(screen.getByRole('link', { name: 'Esperan respuesta: 3' })).toBeInTheDocument();
    });

    it('Configuración no repite «Invitar a tu equipo» ni pone un cuadro con «1»', async () => {
        open(
            'configuracion',
            summary({
                section: 'settings',
                figures: [
                    { key: 'sites', value: 1, unit: 'count', to: 'sitios' },
                    { key: 'channels', value: 1, unit: 'count', to: 'canales' },
                    { key: 'members', value: 1, unit: 'count', to: 'equipo' },
                ],
                next: { kind: 'invite', to: 'equipo?invitar=1', params: [] },
            }),
        );
        expect(await screen.findByRole('link', { name: 'Invitar' })).toHaveAttribute('href', '/w/ws_1/equipo?invitar=1');
        expect(screen.queryByRole('link', { name: 'Invitar a tu equipo' })).toBeNull();
        expect(screen.queryByText('Personas del equipo')).toBeNull();
        expect(screen.getByText('Solo tú por ahora')).toBeInTheDocument();
    });
});
