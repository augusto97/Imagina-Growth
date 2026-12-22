import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { TestDialog } from './TestDialog';

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', locale: 'es-CO', currency: 'COP' } }), useCan: () => true }));

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('probar una automatización (0.81.0)', () => {
    it('se busca a la persona por su nombre, sin pedir el ID', async () => {
        const user = userEvent.setup();
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: [{ id: 'ct_7', name: 'Ana Ruiz', email: null, phone: '+573001112233' }] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ steps: [], outcome: 'completed' });
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <TestDialog flowId="fl_1" open onOpenChange={() => undefined} nodes={[]} />
            </QueryClientProvider>,
        );
        await user.type(screen.getByLabelText('Con los datos de (opcional)'), 'Ana');
        await user.click(await screen.findByRole('button', { name: /Ana Ruiz/ }));
        expect(get.mock.calls[0]?.[0]).toContain('/contacts?q=Ana');
        await user.type(screen.getByRole('textbox', { name: /WhatsApp|teléfono|Teléfono|número/i }), '+573009998877');
        await user.keyboard('{Enter}');
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/fl_1/test', { contact_id: 'ct_7', phone: '+573009998877' });
    });
});
