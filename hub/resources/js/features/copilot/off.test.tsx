import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { CopilotDialog } from './CopilotDialog';
import { CopilotPage } from './CopilotPage';
import { copilotOff } from './CopilotOff';
import es from '@/locales/es-CO/copilot.json';

/*
 * «Crear con IA» sin IA (0.84.0): salían dos avisos iguales, los botones y las ideas invitaban a pedir algo que terminaba en un error y
 * ninguno decía dónde se arregla. Ahora se dice una vez, primero, y las ideas llevan a hacerlas a mano.
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const tone = { summary: 'Cercano y directo.', traits: ['cercano'], examples: [], updated_at: '2026-12-20T12:00:00Z' };

function show(ui: 'page' | 'dialog', status: object, abilities = ['useAi', 'manageMarketing', 'manageWorkspace']) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.endsWith('/copilot/status') ? status : { data: [], meta: { next: null } }));
    const ws = { id: 'ws_1', name: 'Clínica', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', settings: {}, business_type: 'services', abilities, modules: [], connections: {} } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>
                    <TooltipProvider>{ui === 'page' ? <CopilotPage /> : <CopilotDialog kind="flow" onClose={() => undefined} />}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('Crear con IA sin IA', () => {
    it('cada motivo lleva a donde se arregla, y uno desconocido cuenta como apagada', () => {
        const fix = (reason: string | null, admin = false, manage = true) => copilotOff({ available: false, reason }, admin, manage)?.fix?.to ?? null;
        expect(['own_key', 'own_models', 'own_error', 'own_budget'].map((r) => fix(r))).toEqual(['ia', 'ia', 'ia', 'ia']);
        expect([fix('plan'), fix('budget')]).toEqual(['facturacion', 'facturacion']);
        expect([fix(null), fix('otro'), fix('own_key', false, false)]).toEqual([null, null, null]);
        expect(fix('disabled', true)).toMatch(/^plataforma/);
        expect(copilotOff({ available: true }, false, true)).toBeNull();
        expect(Object.keys(es.copilot.off.body)).toEqual(expect.arrayContaining(Object.keys(es.copilot.off.title)));
    });

    it('lo dice una sola vez, con su arreglo, y las ideas llevan a hacerlas a mano', async () => {
        show('page', { available: false, reason: 'own_key', tone: null });
        const notice = await screen.findByRole('status');
        expect(screen.getAllByRole('status')).toHaveLength(1);
        expect(within(notice).getByRole('link').getAttribute('href')).toBe('/w/ws_1/ia');
        expect(notice.textContent).toMatch(/a mano/);
        expect(screen.queryByText(/Toca una para abrir/)).toBeNull();
        expect(screen.getByRole('link', { name: 'Crear una campaña' }).getAttribute('href')).toBe('/w/ws_1/campanas/nueva');
        expect(screen.getByRole('link', { name: 'Ver automatizaciones listas' }).getAttribute('href')).toBe('/w/ws_1/flujos?tab=biblioteca');
        // Ni botones que no van a servir, ni un historial y un tono vacíos.
        expect(screen.queryAllByRole('button')).toHaveLength(0);
        expect(screen.queryByText('Tono de marca')).toBeNull();
        expect(screen.queryByText('Historial')).toBeNull();
    });

    it('a quien no administra le dice a quién pedírselo, y el tono que ya se conoce se sigue viendo', async () => {
        show('page', { available: false, reason: 'own_key', tone }, ['useAi', 'manageMarketing']);
        const notice = await screen.findByRole('status');
        expect(within(notice).queryByRole('link')).toBeNull();
        expect(screen.getByText('Cercano y directo.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Actualizar el tono' })).toBeNull();
    });

    it('desde Campañas o Automatizaciones, la ventana ofrece hacerla a mano en lugar de un formulario que falla', async () => {
        show('dialog', { available: false, reason: 'budget', tone: null });
        const dialog = await screen.findByRole('dialog');
        expect(await within(dialog).findByRole('link', { name: 'Ver automatizaciones listas' })).toBeTruthy();
        expect(within(dialog).queryByRole('textbox')).toBeNull();
        expect(within(dialog).queryByRole('button', { name: 'Proponer' })).toBeNull();
    });

    it('con IA, las ideas se tocan y los pasos son una lista', async () => {
        show('page', { available: true, reason: null, tone: null });
        expect(await screen.findByRole('button', { name: 'Campaña con IA' })).toBeTruthy();
        expect(screen.queryByRole('status')).toBeNull();
        expect(screen.getByText(/Toca una para abrir/)).toBeTruthy();
        expect(screen.getAllByRole('list').some((l) => l.tagName === 'OL' && within(l).getAllByRole('listitem').length === 3)).toBe(true);
    });
});
