import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import '@/lib/i18n';
import { DashboardNav } from './AnalyticsPage';
import { visibleGroups } from './results';

/* La fila de tableros (0.84.0): pestañas normales; el nombre del grupo encima repetía el de la pestaña. */

afterEach(cleanup);

const show = (audience: { store: boolean; services: boolean }, slug: 'services' | 'overview') =>
    render(
        <MemoryRouter initialEntries={['/w/ws_1/analitica']}>
            <DashboardNav slug={slug} groups={visibleGroups(audience)} base="/w/ws_1" search="" />
        </MemoryRouter>,
    );

describe('la fila de tableros', () => {
    it('con cuatro o menos son pestañas en todas las pantallas, sin el grupo encima ni un selector', () => {
        show({ store: false, services: true }, 'services');
        const nav = screen.getByRole('navigation', { name: 'Tableros de analítica' });
        expect(within(nav).getAllByRole('link').map((a) => a.textContent)).toEqual(['Contactos y formularios', 'Mensajería']);
        expect(nav.textContent).toBe('Contactos y formulariosMensajería');
        expect(screen.queryByRole('group')).toBeNull();
        expect(screen.queryByRole('combobox')).toBeNull();
    });

    it('con muchos, el grupo lo oye un lector de pantalla y el selector del celular no repite una etiqueta encima del nombre', () => {
        const { container } = show({ store: true, services: false }, 'overview');
        expect(within(screen.getByRole('navigation')).getByRole('group', { name: 'Clientes' })).toBeTruthy();
        expect(screen.getByRole('combobox', { name: 'Tablero' })).toBeTruthy();
        expect(container.querySelector('label')).toBeNull();
        expect(within(screen.getByRole('navigation')).queryByText('Mensajes')).toBeNull();
    });
});
