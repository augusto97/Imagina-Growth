import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import type { ClientMember } from './api';
import { MemberRow, type PersonAction } from './MemberProfile';
import { ReviewAccessForm } from './ReviewAccess';

/*
 * Cuenta para el revisor de Meta o Google desde Plataforma → Clientes (0.44.1, guia-apps-oauth.md §1.6): unos días sin la verificación
 * en dos pasos, con la fecha a la vista y la opción de volver a pedirla.
 */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const member = (over: Partial<ClientMember> = {}): ClientMember => ({ id: 'usr_1', name: 'Revisor Meta', email: 'revisor@ejemplo.com', role: 'owner', review_until: null, can_review: true, ...over });
const workspace = { id: 'ws_p', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', abilities: [] } as unknown as Workspace;

function show(node: ReactNode) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>{node}</WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

const row = (m: ClientMember, onAct: (action: PersonAction) => void = () => undefined) => show(<MemberRow account="acc_1" workspace="ws_1" member={m} onAct={onAct} />);

describe('Cuenta para revisor', () => {
    it('explica para qué es y la da por los días elegidos', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ user: { id: 'usr_1', review_until: '2027-01-13T15:00:00Z' } });
        const onClose = vi.fn();
        show(<ReviewAccessForm member={member()} onClose={onClose} />);
        expect(screen.getByText(/no puede recibir el código de la verificación en dos pasos/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Durante'), { target: { value: '30' } });
        fireEvent.click(screen.getByRole('button', { name: 'Dejar entrar sin el código' }));

        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        const [url, body] = put.mock.calls[0] ?? [];
        expect(url).toMatch(/\/platform\/users\/usr_1\/review-access$/);
        expect(body).toEqual({ days: 30 });
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });

    it('se pide desde el menú de la persona', async () => {
        const onAct = vi.fn();
        const user = row(member(), onAct);
        await user.click(screen.getByRole('button', { name: 'Más acciones de Revisor Meta' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Cuenta para revisor' }));
        expect(onAct).toHaveBeenCalledWith('review');
    });

    it('con la cuenta vigente muestra hasta cuándo y vuelve a pedir el código', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ user: { id: 'usr_1', review_until: null } });
        const user = row(member({ review_until: '2027-01-13T15:00:00Z' }));
        expect(screen.getByText(/Revisor sin código hasta el/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Más acciones de Revisor Meta' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Volver a pedir el código' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[1]).toEqual({ days: null });
    });

    it('no se ofrece a quien administra la plataforma', async () => {
        const user = row(member({ can_review: false }));
        await user.click(screen.getByRole('button', { name: 'Más acciones de Revisor Meta' }));
        expect((await screen.findAllByRole('menuitem')).map((i) => i.textContent)).toEqual(['Sacar del negocio']);
    });
});
