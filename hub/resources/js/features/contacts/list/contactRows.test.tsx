import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import type { Business } from '../business';
import type { ColumnKey } from './columns';
import { ContactRows } from './ContactRows';

/* Personas cabe sin deslizar de lado a 1280 px (0.84.0): la ciudad sale desde 1536, salvo que la persona haya elegido sus columnas. */

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, abilities: [] } as unknown as Workspace;
const show = (business: Partial<Business>, columns?: ColumnKey[]) =>
    render(
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                <ContactRows rows={[]} business={business as Business} selected={null} onToggle={() => undefined} onTogglePage={() => undefined} columns={columns} />
            </WorkspaceContext.Provider>
        </MemoryRouter>,
    );
const city = () => screen.getByRole('columnheader', { name: 'Ciudad', hidden: true }).className;

afterEach(cleanup);

describe('las columnas de Personas', () => {
    it('de fábrica, la ciudad sale solo cuando cabe', () => {
        show({ servicesOnly: true, services: true });
        expect(city()).toContain('igr:2xl:table-cell');
        cleanup();
        show({ servicesOnly: false, services: false });
        expect(city()).toContain('igr:2xl:table-cell');
    });

    it('si la persona eligió sus columnas, se ven las que eligió', () => {
        show({ servicesOnly: true, services: true }, ['lead', 'value', 'tags', 'city']);
        expect(city()).toContain('igr:lg:table-cell');
        expect(city()).not.toContain('igr:2xl:table-cell');
    });
});
