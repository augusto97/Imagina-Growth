import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { PickMenu } from '@/components/ui/pick-menu';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { moveAsks } from './logic';
import type { LeadRow, Stage } from './types';
import { useStageMove } from './useStageMove';

/* Mover un lead desde el tablero y su ficha (0.84.0): confirmar al sacar uno ganado, la misma venta al devolverlo y «Deshacer». */

const workspace = { id: 'ws_1', name: 'Pinturas Andina', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: ['useLeads'] } as unknown as Workspace;
const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'offer', label: 'Oferta', kind: 'open' },
    { key: 'won', label: 'Compró', kind: 'won' },
    { key: 'loyal', label: 'Cliente fiel', kind: 'won' },
    { key: 'lost', label: 'No compró', kind: 'lost' },
];
const stage = (key: string) => STAGES.find((s) => s.key === key) as Stage;
const lead = (more: Partial<LeadRow>) => ({ id: 'ld_1', stage: 'new', value: null, won_at: null, ...more }) as LeadRow;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function Mover({ lead: l, to }: { lead: LeadRow; to: string }) {
    const { request, dialog } = useStageMove(STAGES);
    return (
        <>
            <button onClick={() => request(l, stage(to))}>mover</button>
            {dialog}
        </>
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const move = async (l: LeadRow, to: string) => {
    const user = userEvent.setup();
    render(wrap(<Mover lead={l} to={to} />));
    await user.click(screen.getByRole('button', { name: 'mover' }));
    return user;
};

describe('mover un lead', () => {
    it('solo pregunta cuando hace falta', () => {
        expect(moveAsks({ won_at: null }, stage('offer'))).toBe(false);
        expect(moveAsks({ won_at: null }, stage('won'))).toBe(true);
        expect(moveAsks({ won_at: null }, stage('lost'))).toBe(true);
        expect(moveAsks({ won_at: '2026-12-14T15:00:00Z' }, stage('offer'))).toBe(true);
        expect(moveAsks({ won_at: '2026-12-14T15:00:00Z' }, stage('lost'))).toBe(true);
        expect(moveAsks({ won_at: '2026-12-14T15:00:00Z' }, stage('loyal'))).toBe(false);
    });

    it('sacar uno ganado dice qué pasa con esa venta y lo confirma', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        const user = await move(lead({ stage: 'won', won_at: '2026-12-14T15:00:00Z', value: '500000.00' }), 'offer');
        const dialog = screen.getByRole('dialog', { name: '¿Sacarlo de «Compró»?' });
        expect(dialog.textContent).toMatch(/Esta venta de \$\s?500\.000 deja de contar/);
        expect(post).not.toHaveBeenCalled();
        await user.click(within(dialog).getByRole('button', { name: 'Mover a «Oferta»' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/ld_1/stage', { stage: 'offer', leave_won: true });
    });

    it('si lo ganó un pedido, ese pedido sigue contando; al perderlo también lo dice', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({});
        await move(lead({ stage: 'won', won_at: '2026-12-14T15:00:00Z', value: '180000.00', won_order: true }), 'lost');
        expect(screen.getByRole('dialog', { name: 'Marcar como perdido' }).textContent).toContain('El pedido que pagó sigue contando');
    });

    it('al devolverlo pregunta si es la venta de su pedido', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        const back = lead({ stage: 'offer', value: '180000.00', previous_order: { number: '2001', amount: '180000.00' } });
        const user = await move(back, 'won');
        const dialog = screen.getByRole('dialog', { name: 'Marcar como ganado' });
        expect(within(dialog).queryByLabelText('Valor del negocio')).toBeNull();
        await user.click(within(dialog).getByRole('button', { name: 'Marcar ganado' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/ld_1/stage', { stage: 'won', same_order: true });

        await user.click(screen.getByRole('button', { name: 'mover' }));
        await user.click(screen.getByRole('radio', { name: 'Otra venta' }));
        await user.type(screen.getByLabelText('Valor del negocio'), '90000');
        await user.click(screen.getByRole('button', { name: 'Marcar ganado' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/ld_1/stage', { stage: 'won', value: '90000', same_order: false });
    });

    it('ofrece «Deshacer» en el aviso', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ stage: 'new' });
        await move(lead({}), 'offer');
        await waitFor(() => expect(useToasts.getState().toasts[0]?.action?.label).toBe('Deshacer'));
        useToasts.getState().toasts[0]?.action?.onClick();
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/ld_1/stage/undo'));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('Volvió a «Nuevo»'));
    });

    it('si acaba de pagar y la pantalla no lo sabía, lo dice antes de sacarlo', async () => {
        const post = vi.spyOn(api, 'post').mockRejectedValueOnce(new ApiError(422, 'validation', 'x', { leave_won: 'Este lead ya está en «Compró»' })).mockResolvedValue({});
        const user = await move(lead({}), 'offer');
        const dialog = await screen.findByRole('dialog', { name: '¿Sacarlo de «Compró»?' });
        expect(dialog.textContent).toContain('Acaba de pasar a «Compró», seguramente porque pagó.');
        expect(useToasts.getState().toasts).toHaveLength(0);
        await user.click(within(dialog).getByRole('button', { name: 'Cancelar' }));
        expect(post).toHaveBeenCalledTimes(1);
    });
});

describe('la etapa y el vendedor con el teclado (K23)', () => {
    it('las flechas recorren sin cambiar nada; Enter elige y el foco vuelve al campo', async () => {
        const user = userEvent.setup();
        const pick = vi.fn();
        render(wrap(<PickMenu label="Etapa" value="new" options={STAGES.map((s) => ({ value: s.key, label: s.label }))} onPick={pick} />));
        const field = screen.getByRole('button', { name: 'Etapa Nuevo' });
        field.focus();
        await user.keyboard('{Enter}');
        expect(await screen.findByRole('menuitemradio', { name: 'Nuevo' })).toHaveAttribute('aria-checked', 'true');
        await user.keyboard('{ArrowDown}');
        expect(pick).not.toHaveBeenCalled();
        await user.keyboard('{Enter}');
        expect(pick).toHaveBeenCalledExactlyOnceWith('offer');
        await waitFor(() => expect(field).toHaveFocus());
    });
});
