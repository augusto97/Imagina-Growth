import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import '@/lib/i18n';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import type { GraphNode } from '../types';
import { TestDialog } from './TestDialog';

const nodes = [
    { id: 'wa', type: 'send_whatsapp', config: {} },
    { id: 'tag', type: 'tag', config: {} },
] as unknown as GraphNode[];

function show() {
    const workspace = { id: 'ws_1', name: 'Estudio', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['manageMarketing'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                <TestDialog flowId="fl_1" open onOpenChange={() => undefined} nodes={nodes} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

describe('Probar una automatización (0.84.0, revisión M17)', () => {
    beforeEach(() => {
        vi.spyOn(api, 'get').mockImplementation(() => new Promise(() => undefined));
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('cada paso dice qué pasó y por qué, sin códigos', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            run_id: 'run_1', status: 'completed',
            steps: [
                { node_id: 'wa', outcome: 'denied', details: { reason: 'template_error', error: 'Falta elegir qué va en el botón 1 de la plantilla de WhatsApp.' } },
                { node_id: 'wa', outcome: 'denied', details: { reason: 'no_test_recipient' } },
                { node_id: 'tag', outcome: 'continue', details: {} },
            ],
        });
        show();
        fireEvent.change(screen.getByLabelText('Tu WhatsApp para la prueba'), { target: { value: '300 123 4567' } });
        fireEvent.click(screen.getByRole('button', { name: 'Probar' }));
        expect(await screen.findByText('Falta elegir qué va en el botón 1 de la plantilla de WhatsApp.')).toBeTruthy();
        expect(screen.getByText('Falta tu WhatsApp o tu correo para la prueba.')).toBeTruthy();
        expect(document.body.textContent).not.toMatch(/template_error|no_test_recipient/);
        expect(post.mock.calls[0]?.[1]).toEqual({ contact_id: null, phone: '300 123 4567' });
        expect(screen.getByRole('button', { name: 'Probar otra vez' })).toBeTruthy();
    });

    it('si el teléfono no sirve, lo dice en su campo', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'Datos', { phone: 'Revisa el número.' }));
        show();
        fireEvent.change(screen.getByLabelText('Tu WhatsApp para la prueba'), { target: { value: '12' } });
        fireEvent.click(screen.getByRole('button', { name: 'Probar' }));
        await waitFor(() => expect(screen.getAllByText('Revisa el número.')).toHaveLength(1));
        expect(screen.getByLabelText('Tu WhatsApp para la prueba').getAttribute('aria-invalid')).toBe('true');
    });
});
