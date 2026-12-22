import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { toast } from '@/stores/toast';
import { AffiliateDialog } from './AffiliateDialog';
import { ArchivedAffiliates } from './ArchivedAffiliates';
import { StoreCouponDialog } from './StoreCouponDialog';
import type { Affiliate } from './types';

/* 0.81.0: ver y restaurar afiliados archivados, el máximo del cupón de un creador y la comisión por su propia compra. */

const workspace = { id: 'ws_1', name: 'Tienda Andina', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'marketing', abilities: ['manageMarketing'], modules: [] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Marketing', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const laura: Affiliate = {
    id: 'af_1', name: 'Laura Creadora', kind: 'influencer', status: 'archived', email: null, has_email: false, payout_info: null, coupon_codes: ['LAURA15'], link_code: 'LAURA',
    commission: { type: 'percent', value: '10.00', basis: 'net' }, commission_label: 'Comisión: 10 %', material: [], portal_sent_at: null, created_at: null,
    stats: { orders: 4, revenue: '480000.00', commission: '48000.00', pending: '0.00', approved: '0.00' },
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('afiliados archivados', () => {
    it('los muestra al abrirlos y restaura uno, diciendo qué cupón ya es de otro', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ data: [laura] });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...laura, status: 'active', coupon_codes: [], dropped_coupons: ['LAURA15'] });
        const ok = vi.spyOn(toast, 'success');
        wrap(<ArchivedAffiliates />);
        await user.click(await screen.findByRole('button', { name: '1 afiliado archivado' }));
        expect(screen.getByRole('link', { name: 'Laura Creadora' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Restaurar a Laura Creadora' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/affiliates/af_1/restore'));
        expect(ok).toHaveBeenCalledWith(expect.stringContaining('Laura Creadora volvió'), 'Volvió sin el cupón LAURA15: ahora es de otro afiliado.');
    });

    it('sin archivados no aparece nada', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        wrap(<ArchivedAffiliates />);
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(screen.queryByRole('button')).toBeNull();
    });
});

describe('el cupón de un creador', () => {
    it('dice para cuántas compras sirve y deja cambiarlo, hasta 1.000', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...laura, status: 'active' });
        wrap(<StoreCouponDialog affiliate={laura} onClose={() => undefined} />);
        const uses = screen.getByLabelText('Para cuántas compras');
        expect(uses).toHaveValue('1000');
        await user.type(screen.getByLabelText('Código'), 'laura20');
        await user.clear(uses);
        await user.type(uses, '5000');
        expect(screen.getByText('Elige entre 1 y 1.000 compras.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Crear cupón' })).toBeDisabled();
        await user.clear(uses);
        await user.type(uses, '150');
        await user.click(screen.getByRole('button', { name: 'Crear cupón' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/affiliates/af_1/store-coupon', { code: 'LAURA20', kind: 'percent', amount: 10, usage_limit: 150 }));
    });
});

describe('la comisión por su propia compra', () => {
    it('viene encendida y se envía apagada al apagarla', async () => {
        const user = userEvent.setup();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(laura);
        wrap(<AffiliateDialog affiliate={{ ...laura, status: 'active' }} onClose={() => undefined} />);
        const own = screen.getByRole('switch', { name: 'También gana por sus propias compras' });
        expect(own).toBeChecked();
        await user.click(own);
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patch).toHaveBeenCalled());
        expect(patch.mock.calls[0]?.[1]).toMatchObject({ commission: { own_orders: false } });
    });
});
