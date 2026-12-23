import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { SetupWizard } from './SetupWizard';
import type { LoyaltyOverview } from './types';

/* El asistente dice cada cuánto se dan los puntos fijos (0.84.0, S19): antes decía «una vez por cliente» en todos. */

afterEach(cleanup);

it('los puntos fijos dicen cada cuánto se dan de verdad', async () => {
    const workspace = { id: 'ws_1', name: 'Pinturas', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', settings: {}, abilities: ['manageMarketing'] } as unknown as Workspace;
    const data = {
        program: {
            id: 'lp_1', status: 'draft', currency_name: 'Puntos', earn_rules: { per_amount: { points: 1, amount: '1000' } }, redeem_rules: { min_points: 0, coupon_expiry_days: 30 },
            expiry_policy: { months: 12, warning_days: 15 }, pending_days: 15, wallet_rules: { cashback_pct: 0 },
        },
        tiers: [], rewards: [], categories: [], currency: 'COP', explainer: null, storefront: { launcher: false, position: 'left' }, plugin: { version: '0.1.10', old_sites: [] }, vip_shipping: { version: '0.1.27', old_sites: [] },
    } as unknown as LoyaltyOverview;
    render(
        <QueryClientProvider client={new QueryClient()}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as never }}>
                    <SetupWizard data={data} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: /Siguiente/ }));
    const often = (label: string) => screen.getByLabelText(new RegExp(`^${label}`)).closest('li')?.textContent ?? '';
    const set = async (label: string) => {
        const input = screen.getByLabelText(new RegExp(`^${label}`));
        await userEvent.clear(input);
        await userEvent.type(input, '100');
    };
    for (const label of ['Por crear su cuenta', 'En su cumpleaños', 'Por una reseña(?! con)', 'Por una reseña con foto o video', 'Por completar su perfil']) await set(label);
    expect(often('Por crear su cuenta')).toContain('Una sola vez por cliente');
    expect(often('En su cumpleaños')).toContain('Una vez al año');
    expect(often('Por una reseña(?! con)')).toContain('Por cada reseña que publiques');
    expect(often('Por una reseña con foto o video')).toContain('Se suman a los de la reseña, cada vez');
    expect(often('Por completar su perfil')).toContain('Una sola vez por cliente');
});
