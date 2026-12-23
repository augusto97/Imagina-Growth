import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ConfirmDeleteDialog } from './ConfirmDeleteDialog';
import { DataRequestsTable, dueTone } from './DataRequestsTable';
import type { DataRequest } from './api';

describe('borrado de datos', () => {
    it('solo se confirma escribiendo BORRAR', () => {
        const onConfirm = vi.fn();
        render(<ConfirmDeleteDialog open onOpenChange={() => undefined} onConfirm={onConfirm} loading={false} name="Ana" />);
        const button = screen.getByRole('button', { name: 'Borrar definitivamente' });
        expect(button).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Escribe BORRAR para confirmar'), { target: { value: 'borrar' } });
        expect(button).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Escribe BORRAR para confirmar'), { target: { value: 'BORRAR' } });
        expect(button).toBeEnabled();
        fireEvent.click(button);
        expect(onConfirm).toHaveBeenCalledWith('BORRAR');
    });

    it('marca las solicitudes vencidas o por vencer', () => {
        const now = new Date('2026-11-18T12:00:00Z');
        expect(dueTone({ status: 'pending', due_at: '2026-11-17T12:00:00Z' }, now)).toBe('overdue');
        expect(dueTone({ status: 'pending', due_at: '2026-11-20T12:00:00Z' }, now)).toBe('soon');
        expect(dueTone({ status: 'pending', due_at: '2026-12-10T12:00:00Z' }, now)).toBe('ok');
        expect(dueTone({ status: 'completed', due_at: '2026-11-17T12:00:00Z' }, now)).toBeNull();
        // Ya no espera a nadie del equipo: termina sola.
        expect(dueTone({ status: 'erasing', due_at: '2026-11-17T12:00:00Z' }, now)).toBeNull();
    });
});

describe('solicitudes de datos (0.78.0)', () => {
    const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, abilities: ['exportContacts'] } as unknown as Workspace;
    const request = (over: Partial<DataRequest>): DataRequest => ({
        id: 'dr_1', kind: 'access', status: 'pending', contact_id: null, origin: 'public_form', requester: null, due_at: null, completed_at: null, created_at: '2026-11-18T12:00:00Z', result: {}, downloadable: false, ...over,
    });

    it('dice quién la pidió aunque no sea cliente, y deja bajar el PDF y el archivo técnico', () => {
        render(
            <QueryClientProvider client={new QueryClient()}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                        <DataRequestsTable
                            requests={[request({ requester: 'nadie@ejemplo.com' }), request({ id: 'dr_2', status: 'completed', contact_id: 'ct_1', downloadable: true })]}
                            canExport
                            canDelete
                        />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        expect(screen.getByText('La pidió nadie@ejemplo.com')).toBeInTheDocument();
        expect(screen.getAllByText('Formulario público')).toHaveLength(2);
        expect(screen.getByRole('link', { name: 'Descargar PDF' }).getAttribute('href')).toBe('/api/w/ws_1/data-requests/dr_2/download?formato=pdf');
        expect(screen.getByRole('link', { name: 'Archivo técnico' }).getAttribute('href')).toBe('/api/w/ws_1/data-requests/dr_2/download?formato=json');
    });

    it('una que se está borrando no se ve atendida ni se puede volver a pedir (0.84.0)', () => {
        const { container } = render(
            <QueryClientProvider client={new QueryClient()}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                        <DataRequestsTable requests={[request({ kind: 'delete', status: 'erasing', origin: 'panel', due_at: '2026-11-19T12:00:00Z' })]} canExport canDelete />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        const row = within(container);
        expect(row.getByText('Borrando')).toBeInTheDocument();
        expect(row.queryByText('Atendida')).toBeNull();
        expect(row.getByText('Falta su actividad en el sitio. Termina solo.')).toBeInTheDocument();
        expect(row.queryByRole('button', { name: 'Borrar' })).toBeNull();
    });
});
