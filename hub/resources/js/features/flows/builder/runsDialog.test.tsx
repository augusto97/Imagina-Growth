import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import type { FlowRunRow, GraphNode } from '../types';
import { RunsDialog } from './RunsDialog';

/* 0.84.0, guía v5: quién va por la automatización, en filas; sin nadie no hay nada que filtrar, y el paso se nombra por lo que hace. */

const workspace = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', timezone: 'America/Bogota', abilities: ['manageMarketing'], role: 'marketing' } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura' }, workspaces: [workspace] } as unknown as Me;
const wait = (id: string, value: number): GraphNode => ({ id, type: 'wait', config: { mode: 'duration', duration: { value, unit: 'days' } } });
const nodes: GraphNode[] = [wait('n2', 4), wait('n5', 9), { id: 'n7', type: 'coupon', config: { kind: 'percent', amount: '10' } }];
const run = (id: string, patch: Partial<FlowRunRow>): FlowRunRow => ({
    id, contact: { id: `ct_${id}`, name: `Persona ${id}` }, status: 'waiting', current_node_id: 'n2', is_holdout: false, exit_reason: null, next_run_at: '2026-12-27T15:00:00Z', started_at: '2026-12-23T15:00:00Z', ended_at: null, ...patch,
});

function dialog(rows: (status: string) => FlowRunRow[]) {
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        const data = rows(new URL(url, 'http://x').searchParams.get('status') ?? '');
        return Promise.resolve({ data, meta: { total: data.length, page: 1, last_page: 1 } });
    });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ me, workspace }}>
                    <RunsDialog flowId="fl_1" open onOpenChange={() => undefined} nodes={nodes} options={undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return get;
}

beforeAll(() => loadTexts(['flows']));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('quién va por la automatización', () => {
    it('sin nadie todavía lo dice y no ofrece filtros', async () => {
        dialog(() => []);
        expect(await screen.findByText('Nadie ha entrado todavía.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Esperando' })).toBeNull();
        expect(screen.queryByRole('radio', { name: 'Esperando' })).toBeNull();
        expect(screen.queryByRole('tab', { name: 'Esperando' })).toBeNull();
    });

    it('una fila por persona: en qué va o por qué salió, y el paso por lo que hace, nunca con su ID', async () => {
        dialog(() => [run('1', {}), run('2', { current_node_id: 'n7', status: 'active', next_run_at: null }), run('3', { status: 'exited', exit_reason: 'unsubscribed', current_node_id: null, ended_at: '2026-12-23T16:00:00Z' })]);
        await screen.findAllByRole('listitem');
        const row = (name: string) => within(screen.getAllByRole('listitem').find((li) => li.textContent.includes(name)) ?? document.body);
        expect(row('Persona 1').getByRole('link', { name: 'Persona 1' })).toHaveAttribute('href', '/w/ws_1/contactos/ct_1');
        // Hay dos «Esperar»: se distinguen por cuánto esperan.
        expect(row('Persona 1').getByText(/^Paso: Espera 4 días · sigue el /)).toBeInTheDocument();
        expect(row('Persona 2').getByText('Paso: Generar cupón único')).toBeInTheDocument();
        expect(row('Persona 3').getByText('Salió · Se dio de baja')).toBeInTheDocument();
        expect(screen.queryByText(/n2|n7/)).toBeNull();
    });

    it('si empezó por lo que dijo el cliente, se ve la frase (0.93.0)', async () => {
        dialog(() => [run('1', { said: 'quiero que me devuelvan la plata' }), run('2', { said: null })]);
        const rows = await screen.findAllByRole('listitem');
        expect(rows[0]).toHaveTextContent('Dijo: «quiero que me devuelvan la plata»');
        expect(rows[1]).not.toHaveTextContent('Dijo');
    });

    it('un estado sin nadie deja volver a verlos todos', async () => {
        const user = userEvent.setup();
        dialog((status) => (status === '' ? [run('1', {})] : []));
        await screen.findByRole('listitem');
        const filters = screen.getByLabelText('Estado');
        await user.click(within(filters).getByText('Falló'));
        expect(await screen.findByText('Nadie está en ese estado.')).toBeInTheDocument();
        await user.click(within(screen.getByLabelText('Estado')).getByText('Todos'));
        expect(await screen.findByRole('listitem')).toBeInTheDocument();
    });
});
