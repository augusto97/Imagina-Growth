import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import texts from '@/locales/es-CO/measurement.json';
import { MeasurementEmpty } from './MeasurementEmpty';

/*
 * Anuncios y conversiones sin plataformas (0.61.0): qué se le cuenta a cada una, cómo conectar y un ejemplo marcado de
 * cómo se verán los envíos, en lugar del dibujo y «Cómo funciona».
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function show(business: 'store' | 'services', canManage: boolean, onManual = vi.fn()) {
    const ws = { id: 'ws_1', name: 'Negocio', currency: 'COP', locale: 'es-CO', business_type: business, abilities: [], modules: [], connections: {} } as unknown as Workspace;
    render(
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: { is_platform_admin: false } } as unknown as Me }}>
                <MeasurementEmpty canManage={canManage} onManual={onManual} />
            </WorkspaceContext.Provider>
        </MemoryRouter>,
    );
    return onManual;
}

describe('Anuncios y conversiones sin plataformas', () => {
    it('dice qué recibe cada plataforma, ofrece conectar y muestra el ejemplo marcado', () => {
        const onManual = show('store', true);
        const e = texts.measurement.empty;
        expect(screen.getByText(e.title)).toBeTruthy();
        expect(screen.getAllByText(e.notConnected)).toHaveLength(4);
        expect(screen.getByText(e.sends.store.meta)).toBeTruthy();
        expect(screen.getByText(e.sends.store.linkedin)).toBeTruthy();
        expect(screen.getByText(e.example)).toBeTruthy();
        expect(screen.getByRole('group', { name: e.exampleLabel })).toBeTruthy();
        expect(screen.getByRole('link', { name: e.connect }).getAttribute('href')).toBe('/w/ws_1/conexiones');
        fireEvent.click(screen.getByRole('button', { name: e.manual }));
        expect(onManual).toHaveBeenCalledOnce();
    });

    it('a quien no administra le dice a quién pedírselo, sin botones', () => {
        show('store', false);
        expect(screen.getByText(texts.measurement.empty.askAdmin)).toBeTruthy();
        expect(screen.queryByRole('link', { name: texts.measurement.empty.connect })).toBeNull();
    });
});
