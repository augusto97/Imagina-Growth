import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventGroup } from '../labels';
import { Timeline } from './Timeline';

/* Los paquetes de sesiones en la actividad de la persona (0.83.0): qué pasó, con cuál y cuántas le quedan. */

const workspace = { id: 'ws_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['viewWorkspace'] } as unknown as Workspace;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const show = () =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <MemoryRouter>
                        <Timeline contactId="ct_1" />
                    </MemoryRouter>
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );

describe('la actividad', () => {
    it('cada evento de un paquete con su frase y sus cifras, en «Servicios»', async () => {
        const event = (id: string, name: string, summary: Record<string, string | number>) => ({ id, event: name, occurred_at: '2026-12-20T15:00:00Z', source: null, channel: null, device: null, path: null, summary: { package: '10 clases de yoga', ...summary } });
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [
                event('1', 'package.purchased', { sessions: 10 }),
                event('2', 'package.used', { sessions_left: 1 }),
                event('3', 'package.expiring', { sessions_left: 6, days_left: 7 }),
                event('4', 'package.finished', {}),
                event('5', 'package.expired', { sessions_lost: 2 }),
            ],
            next_before: null,
        });
        show();
        const line = async (title: string) => (await screen.findByText(title)).closest('li') as HTMLElement;
        expect(await line('Compró un paquete')).toHaveTextContent('10 clases de yoga · 10 sesiones');
        expect(within(await line('Usó una sesión de su paquete')).getByText(/le queda 1 sesión/)).toBeInTheDocument();
        expect(await line('Su paquete vence pronto')).toHaveTextContent('le quedan 6 sesiones · vence en 7 días');
        expect(await line('Terminó su paquete')).toHaveTextContent('10 clases de yoga');
        expect(await line('Venció su paquete')).toHaveTextContent('perdió 2 sesiones');
        expect(eventGroup('package.used')).toBe('servicios');
    });

    it('una cotización con su número y, al mandarla o aceptarla, de cuánto es (0.92.0)', async () => {
        const event = (id: string, name: string, summary: Record<string, string | number>) => ({ id, event: name, occurred_at: '2027-01-04T15:00:00Z', source: null, channel: null, device: null, path: null, summary });
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [event('1', 'quote.accepted', { quote_number: 1042, quote_value: '1200000.00' }), event('2', 'quote.viewed', { quote_number: 1042 })],
            next_before: null,
        });
        show();
        const line = async (title: string) => (await screen.findByText(title)).closest('li') as HTMLElement;
        expect(await line('Aceptó la cotización')).toHaveTextContent(/#1042 · \$\s?1\.200\.000/);
        expect(await line('Abrió su cotización')).toHaveTextContent('#1042');
        expect(eventGroup('quote.viewed')).toBe('servicios');
    });
});
