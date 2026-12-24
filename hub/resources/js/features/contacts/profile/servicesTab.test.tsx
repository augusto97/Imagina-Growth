import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import type { ContactAppointment, ContactServices } from '../api';
import { ServicesTab } from './ServicesTab';

/* Las citas de una persona en su perfil (y en la ficha del lead, con las mismas piezas). */

const workspace = { id: 'ws_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['useLeads'] } as unknown as Workspace;
const appointment = (patch: Partial<ContactAppointment>): ContactAppointment => ({
    id: 'ap_1', status: 'confirmed', starts_at: '2027-01-06T20:00:00Z', ends_at: '2027-01-06T21:00:00Z', service: 'Clase por horas', staff: null, channel: 'page', ...patch,
});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(cleanup);

describe('lo que falta por cobrar de una cita (0.82.0)', () => {
    it('lo dice solo en la que debe y lleva a cobrarla en la agenda', () => {
        const data: ContactServices = {
            currency: 'COP', leads: [], quotes: [], totals: { won_value: '0.00', appointments_completed: 0, appointments_no_show: 0, appointments_upcoming: 2, quotes: 0 },
            appointments: [appointment({ balance_due: '56000.00', currency: 'COP' }), appointment({ id: 'ap_2', service: 'Asesoría', balance_due: null, currency: 'COP' }), appointment({ id: 'ap_3', service: 'Valoración' })],
        };
        render(
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <ServicesTab data={data} error={null} onRetry={() => undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>,
        );
        const due = screen.getByRole('link', { name: 'Falta por cobrar $56.000' });
        expect(due.getAttribute('href')).toBe('/w/ws_1/agenda?cita=ap_1');
        expect(within(due.closest('li') as HTMLElement).getByText('Clase por horas')).toBeTruthy();
        expect(screen.getAllByText(/Falta por cobrar/)).toHaveLength(1);
        // El cotizador de la página solo sale si lo usó: sus cotizaciones están en su tarjeta (0.92.0).
        expect(screen.queryByRole('heading', { name: 'Del cotizador de tu página' })).toBeNull();
    });
});
