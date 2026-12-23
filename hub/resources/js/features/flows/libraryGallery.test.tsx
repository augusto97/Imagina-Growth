import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { LibraryGallery } from './LibraryGallery';
import type { LibraryFlow } from './types';

/* 0.84.0, guía v5: la biblioteca muestra tres recomendadas en tarjetas y el resto en filas, con «Desde cero» de primera. */

const workspace = { id: 'ws_1', name: 'Clínica', locale: 'es-CO', timezone: 'America/Bogota', business_type: 'services', abilities: ['manageMarketing'], role: 'marketing' } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [workspace] } as unknown as Me;
const flow = (number: number, name: string, patch: Partial<LibraryFlow> = {}): LibraryFlow => ({
    key: `f${number}`, number, name, description: `Qué hace ${name}.`, phase: 2, available: true, module: null, trigger: null, templates: [], missing_templates: [], created_flow_id: null,
    steps: 3, goal_event: null, goal: 'appointments', audience: 'services', verticals: null, rank: null, strategy: null, channels: ['whatsapp'], messages: 1, discount: null, ...patch,
});
const LIBRARY = [
    flow(1, 'Confirmación de cita', { rank: 1 }), flow(2, 'Recordatorio de cita', { rank: 2 }), flow(3, 'Lead de servicios', { rank: 3, goal: 'convert_leads' }), flow(4, 'No asistió', { rank: 4 }), flow(5, 'Control periódico'),
    flow(6, 'Carrito abandonado', { audience: 'store', goal: 'recover_sales' }),
];

function gallery(onPreview = vi.fn(), onFromScratch = vi.fn()) {
    vi.spyOn(api, 'get').mockResolvedValue({ data: LIBRARY, meta: { whatsapp_connected: true, goals: ['recover_sales', 'convert_leads', 'appointments'], vertical: null, business_type: 'services' } });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ me, workspace }}>
                        <LibraryGallery preview={null} onPreview={onPreview} onFromScratch={onFromScratch} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return { onPreview, onFromScratch };
}

beforeAll(() => loadTexts(['flows', 'strategies']));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la biblioteca de automatizaciones', () => {
    it('tres recomendadas en tarjetas y el resto en filas; una clínica no ve las de tienda', async () => {
        const user = userEvent.setup();
        const { onPreview, onFromScratch } = gallery();
        const recommended = await screen.findByRole('region', { name: 'Recomendadas para tu negocio' });
        for (const name of ['Confirmación de cita', 'Recordatorio de cita', 'Lead de servicios']) {
            expect(within(recommended).getByText(name)).toBeInTheDocument();
        }
        expect(within(recommended).queryByText('No asistió')).toBeNull();

        const others = within(screen.getByRole('region', { name: 'Biblioteca' }));
        const rows = others.getAllByRole('listitem');
        expect(rows.map((r) => /Desde cero|No asistió|Control periódico|Carrito abandonado/.exec(r.textContent)?.[0])).toEqual(['Desde cero', 'No asistió', 'Control periódico']);
        // La cuenta es la de lo que se ve, no la de toda la biblioteca.
        expect(screen.getByText(/^5 automatizaciones/)).toBeInTheDocument();

        // Toda la fila se toca.
        await user.click(others.getByRole('button', { name: /^No asistió/ }));
        expect(onPreview).toHaveBeenCalledWith('f4');
        await user.click(others.getByRole('button', { name: /^Desde cero/ }));
        expect(onFromScratch).toHaveBeenCalledTimes(1);
    });

    it('al buscar, solo lo que coincide, en filas; sin nada, se borra la búsqueda de un toque', async () => {
        const user = userEvent.setup();
        gallery();
        const search = await screen.findByRole('searchbox', { name: 'Buscar en la biblioteca' });
        await user.type(search, 'recordatorio');
        expect(screen.queryByRole('region', { name: 'Recomendadas para tu negocio' })).toBeNull();
        expect(within(screen.getByRole('region', { name: 'Biblioteca' })).getAllByRole('listitem')).toHaveLength(1);

        await user.clear(search);
        await user.type(search, 'zzz');
        expect(screen.getByText('Nada coincide con «zzz»')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Borrar la búsqueda' }));
        expect(screen.getByRole('region', { name: 'Recomendadas para tu negocio' })).toBeInTheDocument();
    });
});
