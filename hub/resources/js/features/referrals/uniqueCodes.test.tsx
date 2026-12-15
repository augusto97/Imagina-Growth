import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AffiliateDialog } from './AffiliateDialog';
import type { Affiliate, AffiliateInput } from './types';
import { toUniqueCodesDraft, uniqueCodesPayload, uniqueCodesProblem } from './uniqueCodes';

/* Código de un solo uso por clic para afiliados (0.56.0): el borrador, lo que se envía y el interruptor del diálogo. */

const workspace = {
    id: 'ws_1',
    name: 'Tienda Andina',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'marketing',
    abilities: ['manageMarketing'],
    modules: [],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Marketing', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const laura: Affiliate = {
    id: 'af_1', name: 'Laura Influencer', kind: 'influencer', status: 'active', email: null, has_email: false, payout_info: null, coupon_codes: ['LAURA15'], link_code: 'LAURA',
    commission: { type: 'percent', value: '10.00', basis: 'net' }, commission_label: 'Comisión: 10 %', material: [], portal_sent_at: null, created_at: null,
    unique_codes: { enabled: true, kind: 'percent', amount: '15.00', expires_in_days: 5 }, unique_codes_label: '15 % de descuento', unique_stats: { issued: 3, used: 1 },
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrap(node: React.ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('el ajuste del código único', () => {
    it('arranca apagado con 10 % y 7 días, y vuelve con los valores guardados', () => {
        expect(toUniqueCodesDraft(undefined)).toEqual({ enabled: false, kind: 'percent', amount: '10', days: '7' });
        expect(toUniqueCodesDraft(laura.unique_codes)).toEqual({ enabled: true, kind: 'percent', amount: '15', days: '5' });
        expect(toUniqueCodesDraft({ enabled: true, kind: 'free_shipping', amount: '0.00', expires_in_days: 3 }).amount).toBe('10');
    });

    it('marca el descuento vacío, el porcentaje de más y los días fuera de rango solo si está encendido', () => {
        const on = { enabled: true, kind: 'percent' as const, amount: '10', days: '7' };
        expect(uniqueCodesProblem(on)).toBeNull();
        expect(uniqueCodesProblem({ ...on, amount: '0' })).toBe('amount');
        expect(uniqueCodesProblem({ ...on, amount: '120' })).toBe('percent');
        expect(uniqueCodesProblem({ ...on, kind: 'fixed_cart', amount: '15000' })).toBeNull();
        expect(uniqueCodesProblem({ ...on, kind: 'free_shipping', amount: '' })).toBeNull();
        expect(uniqueCodesProblem({ ...on, days: '61' })).toBe('days');
        expect(uniqueCodesProblem({ ...on, enabled: false, amount: '0' })).toBeNull();
    });

    it('no envía nada si nunca se encendió; al apagarlo conserva lo de antes', () => {
        const off = { enabled: false, kind: 'percent' as const, amount: '10', days: '7' };
        expect(uniqueCodesPayload(off, undefined)).toBeUndefined();
        expect(uniqueCodesPayload(off, { enabled: false, kind: 'percent', amount: '10.00', expires_in_days: 7 })).toBeUndefined();
        expect(uniqueCodesPayload(off, laura.unique_codes)).toEqual({ enabled: false, kind: 'percent', amount: 15, expires_in_days: 5 });
        expect(uniqueCodesPayload({ enabled: true, kind: 'fixed_cart', amount: '15000', days: '3' }, undefined)).toEqual({ enabled: true, kind: 'fixed_cart', amount: 15000, expires_in_days: 3 });
        expect(uniqueCodesPayload({ enabled: true, kind: 'free_shipping', amount: '10', days: '3' }, undefined)).toEqual({ enabled: true, kind: 'free_shipping', amount: null, expires_in_days: 3 });
    });
});

describe('el diálogo del afiliado', () => {
    it('enciende «Un código distinto por cada visita» y lo envía con el descuento y los días', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ...laura, id: 'af_2' });
        wrap(<AffiliateDialog affiliate={null} onClose={() => undefined} />);
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Sofía Creadora' } });
        expect(screen.queryByLabelText('Vence en (días)')).toBeNull();
        fireEvent.click(screen.getByRole('switch', { name: 'Un código distinto por cada visita' }));
        fireEvent.change(screen.getByLabelText('Porcentaje (%)'), { target: { value: '12' } });
        fireEvent.change(screen.getByLabelText('Vence en (días)'), { target: { value: '10' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear afiliado' }));

        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        const body = post.mock.calls[0]?.[1] as AffiliateInput;
        expect(body.unique_codes).toEqual({ enabled: true, kind: 'percent', amount: 12, expires_in_days: 10 });
    });

    it('no guarda con un porcentaje de más', () => {
        const patch = vi.spyOn(api, 'patch');
        wrap(<AffiliateDialog affiliate={laura} onClose={() => undefined} />);
        fireEvent.change(screen.getByLabelText('Porcentaje (%)'), { target: { value: '150' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(screen.getByText('El porcentaje no puede pasar de 100.')).toBeTruthy();
        expect(patch).not.toHaveBeenCalled();
    });
});
