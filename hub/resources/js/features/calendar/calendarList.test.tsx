import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/i18n';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { CalendarPage } from './CalendarPage';
import type { CalendarMoment, CalendarResponse } from './types';

/* El calendario comercial en lista (0.84.0, guía v5): una sola fecha manda y no se repite abajo; a quién le llega se dice una vez. */

const moment = (over: Partial<CalendarMoment>): CalendarMoment => ({
    key: 'navidad', year: 2027, name: 'Navidad', date: '2027-12-24', ends: '2027-12-24', send_on: '2027-11-30', notice_from: '2027-11-20', days_left: 20, ideas: ['Guía de regalos'], overridden: false,
    campaign: { for: 'store', channel: 'whatsapp', template_key: 'wa_gal_promotion', template_name: 'Promoción', subject: null, segment_key: null, segment_name: null }, campaign_id: null, ...over,
});

const answer: CalendarResponse = {
    country: 'CO', business_type: 'store', vertical: 'store', sending: { channel: 'whatsapp', notice: null, people: 316 },
    holidays: [{ date: '2099-01-01', name: 'Año Nuevo' }],
    data: [
        moment({ key: 'vacaciones_fin_ano', name: 'Vacaciones de fin de año', date: '2027-12-15', ends: '2028-01-13', days_left: 5 }),
        moment({}),
        moment({ key: 'san_valentin', year: 2028, name: 'San Valentín', date: '2028-02-14', ends: '2028-02-14', days_left: 60, campaign_id: 'cmp_1' }),
    ],
};

function show(abilities = ['viewDashboards', 'manageMarketing']) {
    const workspace = { id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <CalendarPage />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('Calendario comercial en lista', () => {
    beforeEach(() => {
        vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(answer));
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('la próxima fecha sale una sola vez y es la única con el botón lleno', async () => {
        show();
        await screen.findByRole('heading', { name: 'Navidad' });
        expect(screen.getAllByText('Vacaciones de fin de año')).toHaveLength(1);
        expect(screen.getByRole('button', { name: 'Crear la campaña en un clic' }).dataset.variant ?? 'brand').toBe('brand');
        const row = screen.getByRole('heading', { name: 'Navidad' }).closest('li') as HTMLElement;
        expect(within(row).getByRole('button', { name: 'Crear la campaña de Navidad' }).className).not.toMatch(/bg-primary(\s|$)/);
        expect(screen.getByRole('link', { name: 'Abrir la campaña de San Valentín' })).toBeTruthy();
    });

    it('dice una vez por dónde sale y a cuántas personas les llega', async () => {
        show();
        await screen.findByRole('heading', { name: 'Navidad' });
        expect(screen.getAllByText(/les llega a las 316 personas que aceptaron promociones/)).toHaveLength(1);
        expect(document.body.textContent).not.toContain('con el mensaje «Promoción»');
    });

    it('los festivos van al final', async () => {
        show();
        const holidays = await screen.findByRole('heading', { name: 'Próximos festivos' });
        const last = screen.getByRole('heading', { name: 'San Valentín' });
        expect(last.compareDocumentPosition(holidays) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });
});
