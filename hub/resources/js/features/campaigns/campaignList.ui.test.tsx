import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { CalendarPage } from '@/features/calendar/CalendarPage';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { CampaignsPage } from './CampaignsPage';
import type { CampaignList, CampaignListRow } from './types';

/*
 * La lista de campañas (0.84.0, M10): una página a la vez, con los filtros y la búsqueda en el servidor (antes traía todas
 * con sus cifras y tardaba más cada mes).
 */

const workspace = { id: 'ws_1', name: 'Pinturas', slug: 'pinturas', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', industry: null, legal_name: null, privacy_policy_url: null, settings: {}, status: 'active', role: 'marketing', abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'] as Ability[], requires_two_factor: false, business_type: 'store' } as Workspace;
const me: Me = { user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@pinturas.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

export function row(over: Partial<CampaignListRow> = {}): CampaignListRow {
    return {
        id: 'cmp_1', name: 'Navidad en la tienda', channel: 'whatsapp', status: 'sent', send_mode: 'now', send_at: null, started_at: '2026-12-02T15:00:00Z', finished_at: '2026-12-02T16:00:00Z',
        holdout_pct: 0, is_ab: false, winner_variant: null, recipients_estimate: 900, cost_estimate_usd: null, created_at: null, updated_at: '2026-12-02T16:00:00Z',
        audience: { all: false, segments: ['Clientes VIP'], more: 0, excluded: 0 }, message: { channel: 'whatsapp', name: 'Oferta', subject: null, preview: 'Hola' }, progress: null,
        recipients: 900, sent: 890, money: { revenue: '1200000.00', orders: 14, replied: 40, chat_sales: { revenue: '0.00', orders: 0 } }, delivery: { sent: 890, delivered: 850, read: 500, opened: 0, clicked: 90 }, ...over,
    };
}

const month = { from: '2026-12-01', to: '2026-12-31', revenue: '1200000.00', orders: 14, replied: 40, chat_sales: { revenue: '0.00', orders: 0 } };
function list(rows: CampaignListRow[], over: Partial<CampaignList['meta']> = {}): CampaignList {
    return {
        data: rows,
        meta: { total: rows.length, page: 1, per_page: 20, counts: { all: rows.length, active: 0, draft: 0, sent: rows.length, cancelled: 0, archived: 0 }, channels: ['whatsapp'], currency: 'COP', window_days: 5, month, previous: { ...month, from: '2026-11-01', to: '2026-11-15', revenue: '900000.00', orders: 9, replied: 25 }, sent: { month: 890, previous: 700 }, ...over },
    };
}

let asked: string[] = [];
function open(answer: (path: string) => unknown, url = '/w/ws_1/campanas', element = <CampaignsPage />) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/campaigns') || path.includes('/calendar')) asked.push(path.replace(/^.*\/w\/ws_1/, ''));
        return Promise.resolve(path.includes('/calendar?') ? { country: 'CO', data: [], holidays: [], sending: { channel: 'whatsapp', notice: null } } : answer(path));
    });
    const router = createMemoryRouter([{ path: '/w/:ws/campanas/*', element }], { initialEntries: [url] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <RouterProvider router={router} />
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}

beforeAll(async () => {
    await loadTexts(['campaigns', 'templates', 'copilot', 'ui']);
});
beforeEach(() => {
    asked = [];
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la lista de campañas', () => {
    const many = { total: 45, counts: { all: 45, active: 1, draft: 4, sent: 40, cancelled: 0, archived: 0 } };

    it('los filtros y la búsqueda los hace el servidor, y al cambiarlos vuelve a la primera página', async () => {
        const router = open(() => list([row()], many), '/w/ws_1/campanas?pagina=2');
        expect(await screen.findByText('Navidad en la tienda')).toBeTruthy();
        expect(asked).toContain('/campaigns?page=2');

        fireEvent.click(screen.getByRole('button', { name: /Enviadas/ }));
        await waitFor(() => expect(asked).toContain('/campaigns?group=sent'));
        expect(router.state.location.search).toBe('?estado=sent');

        fireEvent.change(screen.getByRole('textbox', { name: /Busca/ }), { target: { value: 'navidad' } });
        await waitFor(() => expect(asked).toContain('/campaigns?group=sent&q=navidad'));
    });

    it('dice cuáles se ven de cuántas y pasa a la siguiente página', async () => {
        open((path) => list([row({ id: path.includes('page=2') ? 'cmp_2' : 'cmp_1', name: path.includes('page=2') ? 'La veintiuna' : 'La primera' })], { ...many, page: path.includes('page=2') ? 2 : 1 }));
        expect(await screen.findByText('La primera')).toBeTruthy();
        expect(screen.getByText('1 a 20 de 45')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Página anterior' })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Página siguiente' }));
        expect(await screen.findByText('La veintiuna')).toBeTruthy();
        expect(screen.getByText('21 a 40 de 45')).toBeTruthy();
    });

    it('si ninguna coincide, deja quitar los filtros', async () => {
        open((path) => (path.includes('group=draft') ? list([], { ...many, total: 0 }) : list([row()], many)), '/w/ws_1/campanas?estado=draft');
        fireEvent.click(await screen.findByRole('button', { name: 'Quitar los filtros' }));
        expect(await screen.findByText('Navidad en la tienda')).toBeTruthy();
    });

    it('sin campañas muestra por dónde empezar, no una lista vacía', async () => {
        open(() => list([], { counts: { all: 0, active: 0, draft: 0, sent: 0, cancelled: 0, archived: 0 }, channels: [] }));
        expect(await screen.findByRole('heading', { name: 'Aún no tienes campañas' })).toBeTruthy();
    });

    it('una que ya terminó se archiva con «Deshacer» y las archivadas tienen su filtro (0.84.0, revisión M29)', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(row({ archived: true }));
        open((path) => list(path.includes('group=archived') ? [row({ archived: true, name: 'La vieja' })] : [row({ can_archive: true })], { counts: { ...many.counts, archived: 1 } }));
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Acciones de Navidad en la tienda' }));
        expect(screen.queryByRole('menuitem', { name: /Eliminar/ })).toBeNull();
        await user.click(await screen.findByRole('menuitem', { name: 'Archivar' }));
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/campaigns/cmp_1/archive');
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('«Navidad en la tienda» quedó archivada'));

        await user.click(screen.getByRole('button', { name: /Archivadas/ }));
        await user.click(await screen.findByRole('button', { name: 'Acciones de La vieja' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Volver a mostrar' }));
        await waitFor(() => expect(post.mock.calls[1]?.[0]).toBe('/api/w/ws_1/campaigns/cmp_1/restore'));
    });

    it('una cancelada que no envió nada se puede eliminar', async () => {
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        open(() => list([row({ status: 'cancelled', can_archive: true, can_delete: true, sent: null, delivery: null })]));
        const user = userEvent.setup();
        await user.click(await screen.findByRole('button', { name: 'Acciones de Navidad en la tienda' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Eliminar la campaña' }));
        expect(await screen.findByText(/No alcanzó a enviar nada/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Eliminar la campaña' }));
        await waitFor(() => expect(remove.mock.calls[0]?.[0]).toBe('/api/w/ws_1/campaigns/cmp_1'));
    });

    it('el calendario del mes las pide todas, sin cifras', async () => {
        open((path) => (path.includes('basic=1') ? { data: [row()], meta: { total: 1, page: 1, per_page: 500 } } : list([])), '/w/ws_1/campanas/calendario?vista=mes&mes=2026-12', <CalendarPage />);
        await waitFor(() => expect(asked).toContain('/campaigns?basic=1&per_page=500'));
        expect(asked.filter((p) => p.startsWith('/campaigns') && !p.includes('basic=1'))).toEqual([]);
    });
});
