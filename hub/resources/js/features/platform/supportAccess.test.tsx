import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { api, ApiError } from '@/lib/api';
import { EnterSupportForm, OpenSupportEntries } from './SupportEntries';
import { reasonProblem, SUPPORT_REASON_MAX } from './supportAccess';

/*
 * Entrar como soporte a un negocio desde Plataforma → Clientes (0.44.0, modulos.md M22): con un motivo, directo al
 * negocio, y las entradas abiertas arriba de la lista de clientes.
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function renderWith(ui: React.ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_own/plataforma']}>
                <Routes>
                    <Route path="/w/ws_own/plataforma" element={ui} />
                    <Route path="/w/:ws" element={<p>Dentro del negocio</p>} />
                </Routes>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const form = (
    <Dialog open>
        <DialogContent>
            <DialogTitle>Cliente</DialogTitle>
            <EnterSupportForm workspace={{ id: 'ws_c', name: 'Café Sierra' }} onCancel={() => undefined} />
        </DialogContent>
    </Dialog>
);

describe('el motivo', () => {
    it('pide al menos 5 letras y como mucho 255', () => {
        expect(reasonProblem('')).toBe('reasonShort');
        expect(reasonProblem('  eh  ')).toBe('reasonShort');
        expect(reasonProblem('No le llegan los mensajes')).toBeNull();
        expect(reasonProblem('a'.repeat(SUPPORT_REASON_MAX + 1))).toBe('reasonLong');
    });
});

describe('Entrar como soporte', () => {
    it('sin motivo no entra; con motivo entra y va directo al negocio', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ workspace_id: 'ws_c', support_session: 'sup_1', expires_at: '2026-12-14T18:00:00Z' });
        renderWith(form);

        expect(screen.getByText('Entrar a Café Sierra como soporte')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Entrar al negocio' }));
        expect(await screen.findByText('Escribe el motivo (al menos 5 letras).')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: '  Revisar por qué no le llegan los mensajes ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Entrar al negocio' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/workspaces/ws_c/support', { reason: 'Revisar por qué no le llegan los mensajes' }));
        expect(await screen.findByText('Dentro del negocio')).toBeTruthy();
    });

    it('muestra lo que responde el servidor sobre el motivo', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'Este negocio está cerrado.', { reason: 'Este negocio está cerrado: solo su dueño puede descargar sus datos o volver a abrirlo.' }));
        renderWith(form);
        fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: 'Revisar la tienda' } });
        fireEvent.click(screen.getByRole('button', { name: 'Entrar al negocio' }));
        expect(await screen.findByText('Este negocio está cerrado: solo su dueño puede descargar sus datos o volver a abrirlo.')).toBeTruthy();
    });
});

describe('Entradas abiertas', () => {
    it('lista cada entrada con su motivo, para abrirla o salir', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({
            data: [{ workspace_id: 'ws_c', workspace_name: 'Café Sierra', reason: 'Revisar el agente', started_at: '2026-12-14T10:00:00Z', expires_at: '2026-12-14T11:00:00Z' }],
        });
        const del = vi.spyOn(api, 'delete').mockResolvedValue({ closed: true });
        renderWith(<OpenSupportEntries />);

        expect(await screen.findByText('Café Sierra')).toBeTruthy();
        expect(screen.getByText(/Revisar el agente/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Abrir' }).getAttribute('href')).toBe('/w/ws_c');
        fireEvent.click(screen.getByRole('button', { name: 'Salir' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/api/platform/workspaces/ws_c/support'));
    });

    it('sin entradas abiertas no muestra nada', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        renderWith(<OpenSupportEntries />);
        await waitFor(() => expect(get).toHaveBeenCalledWith('/api/platform/support'));
        expect(screen.queryByText('Estás adentro como soporte')).toBeNull();
    });
});
