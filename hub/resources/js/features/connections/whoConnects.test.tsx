import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { ConnectionAlertsNotice } from './AlertsNotice';
import type { ConnectionAlert } from './api';
import { WhatsAppSheet } from './Sheets';

/* Quién conecta (0.84.0, P12): quien no administra veía «Conectar» y terminaba en «No tienes permiso»; y nadie decía a quién pedirlo. */

const MANAGE = ['viewWorkspace', 'manageWorkspace'];
const AGENT = ['viewWorkspace'];
const members = [
    { id: 'usr_1', name: 'Ana Agente', role: 'agent' },
    { id: 'usr_2', name: 'Laura Dueña', role: 'owner' },
];

const alert = (over: Partial<ConnectionAlert>): ConnectionAlert => ({
    kind: 'channel',
    id: 'cha_1',
    provider: 'meta_cloud',
    subject: 'whatsapp',
    state: 'disconnected',
    name: '+57 300 0000000',
    expires_at: null,
    message: null,
    ...over,
});

function show(ui: React.ReactElement, abilities: string[], alerts: ConnectionAlert[] = []) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/alerts') ? { data: alerts } : { members, invitations: [], seats: null }));
    const workspace = { id: 'ws_1', role: 'agent', abilities, locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>{ui}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('volver a conectar lo que se cayó', () => {
    it('lleva a la tarjeta del número, también desde Conexiones', async () => {
        show(<ConnectionAlertsNotice />, MANAGE, [alert({})]);
        expect((await screen.findByRole('link', { name: 'Reconectar' })).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
    });

    it('quien no administra ve a quién pedírselo, sin botón', async () => {
        show(<ConnectionAlertsNotice />, AGENT, [alert({})]);
        expect(await screen.findByText('Pídele a Laura Dueña que lo vuelva a conectar.')).toBeInTheDocument();
        expect(screen.queryByRole('link')).toBeNull();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('varios avisos van en uno solo, lo urgente primero', async () => {
        show(<ConnectionAlertsNotice />, MANAGE, [alert({ kind: 'connection', id: 'oac_1', provider: 'meta', subject: 'workspace', state: 'expires_1d', name: null }), alert({})]);
        expect(await screen.findByText('2 conexiones necesitan atención')).toBeInTheDocument();
        expect(screen.getAllByRole('alert')).toHaveLength(1);
        expect(screen.getAllByRole('listitem').map((li) => li.querySelector('p')?.textContent)).toEqual(['Tu WhatsApp +57 300 0000000 se desconectó', 'Meta (Facebook e Instagram) vence mañana']);
    });
});

it('la hoja de WhatsApp dice a quién pedirle que conecte, en vez de los botones', async () => {
    show(<WhatsAppSheet accounts={[]} meta={undefined} signup={undefined} />, AGENT);
    expect(await screen.findByText('Pídele a Laura Dueña que conecte un canal.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Conectar/ })).toBeNull();
});
