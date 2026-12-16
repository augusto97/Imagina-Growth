import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import texts from '@/locales/es-CO/intelligence.json';
import { WeeklyEmpty } from './WeeklyEmpty';

/* El informe semanal antes del primero (0.61.0): cómo llega el correo del lunes, marcado «Ejemplo», y el botón. */

afterEach(cleanup);

function show(business: 'store' | 'services', canGenerate: boolean) {
    const ws = { id: 'ws_1', name: 'Pinturas', currency: 'COP', locale: 'es-CO', business_type: business, abilities: [], modules: [], connections: {} } as unknown as Workspace;
    render(
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>
                <WeeklyEmpty canGenerate={canGenerate} action={canGenerate ? <button type="button">{texts.intelligence.reports.generate}</button> : null} />
            </WorkspaceContext.Provider>
        </MemoryRouter>,
    );
}

describe('informe semanal sin informes', () => {
    const r = texts.intelligence.reports;

    it('muestra el correo de ejemplo de una tienda con sus 5 cifras, qué pasó y 3 acciones, y el botón para escribirlo ya', () => {
        show('store', true);
        expect(screen.getByRole('group', { name: r.example.label })).toBeTruthy();
        expect(screen.getByText(r.example.badge)).toBeTruthy();
        expect(screen.getByText('Tu semana en Pinturas')).toBeTruthy();
        expect(screen.getByText(r.example.figures.sales)).toBeTruthy();
        expect(screen.getByText(r.example.store.what)).toBeTruthy();
        expect(screen.getAllByRole('listitem').filter((li) => li.textContent.startsWith('1. '))).toHaveLength(1);
        expect(screen.getByText(r.emptyHelpNow)).toBeTruthy();
        expect(screen.getByRole('button', { name: r.generate })).toBeTruthy();
    });

    it('un negocio de servicios ve sus cifras (contactos, citas, negocios) y quien no puede escribirlo, cuándo llega', () => {
        show('services', false);
        expect(screen.getByText(r.example.figures.appointments)).toBeTruthy();
        expect(screen.queryByText(r.example.figures.orders)).toBeNull();
        expect(screen.getByText(r.emptyHelpWait)).toBeTruthy();
        expect(screen.queryByRole('button', { name: r.generate })).toBeNull();
    });
});
