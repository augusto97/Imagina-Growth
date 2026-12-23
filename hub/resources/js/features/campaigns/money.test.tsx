import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { MoneyCell, MonthSummary } from './CampaignsPage';
import { hasMoney, repliesLine } from './money';
import type { CampaignSummary } from './types';

/* Dinero y respuestas en campañas y automatizaciones (M6 de la revisión de diciembre). */

const t = i18n.t.bind(i18n);

const workspace = {
    id: 'ws_1',
    name: 'Moda Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageMarketing'],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false };

function wrap(children: ReactNode) {
    return (
        <TooltipProvider>
            <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
        </TooltipProvider>
    );
}

const campaign = (money: CampaignSummary['money']): CampaignSummary => ({
    id: 'cmp_1',
    name: 'Navidad',
    channel: 'whatsapp',
    status: 'sent',
    send_mode: 'now',
    send_at: null,
    started_at: '2026-12-02T10:00:00Z',
    finished_at: null,
    holdout_pct: 0,
    is_ab: false,
    winner_variant: null,
    recipients_estimate: null,
    cost_estimate_usd: null,
    created_at: null,
    updated_at: null,
    money,
});

afterEach(cleanup);

describe('repliesLine', () => {
    it('dice quiénes respondieron y cuántas ventas se cerraron en el chat', () => {
        expect(repliesLine(t, 'campaigns.money', { replied: 84, chat_sales: { revenue: '1200000.00', orders: 12 } }, 'es-CO')).toBe('respondieron 84 → 12 ventas en el chat');
        expect(repliesLine(t, 'flows.money', { replied: 1, chat_sales: { revenue: '50000.00', orders: 1 } }, 'es-CO')).toBe('respondió 1 → 1 venta en el chat');
        expect(repliesLine(t, 'campaigns.money', { replied: 1200, chat_sales: { revenue: '0.00', orders: 0 } }, 'es-CO')).toBe('respondieron 1.200');
    });

    it('sin respuestas no dice nada', () => {
        expect(repliesLine(t, 'campaigns.money', { replied: 0, chat_sales: { revenue: '0.00', orders: 0 } }, 'es-CO')).toBeNull();
        expect(repliesLine(t, 'campaigns.money', null, 'es-CO')).toBeNull();
    });

    it('hasMoney: ventas o respuestas', () => {
        expect(hasMoney({ revenue: '0.00', orders: 0, replied: 0, chat_sales: { revenue: '0.00', orders: 0 } })).toBe(false);
        expect(hasMoney({ revenue: '0.00', orders: 0, replied: 3, chat_sales: { revenue: '0.00', orders: 0 } })).toBe(true);
        expect(hasMoney(null)).toBe(false);
    });
});

describe('la lista de campañas', () => {
    it('cada campaña dice cuánto vendió y quiénes respondieron', () => {
        render(wrap(<MoneyCell campaign={campaign({ revenue: '100000.00', orders: 1, replied: 84, chat_sales: { revenue: '600000.00', orders: 12 } })} currency="COP" store />));
        expect(screen.getByText(/Vendió/)).toHaveTextContent('100.000');
        expect(screen.getByText('respondieron 84 → 12 ventas en el chat')).toBeInTheDocument();
    });

    it('sin tienda solo dice las respuestas; sin nada, «Sin ventas aún»', () => {
        render(wrap(<MoneyCell campaign={campaign({ revenue: '100000.00', orders: 1, replied: 2, chat_sales: { revenue: '600000.00', orders: 1 } })} currency="COP" store={false} />));
        expect(screen.queryByText(/Vendió/)).not.toBeInTheDocument();
        expect(screen.getByText('respondieron 2')).toBeInTheDocument();
        cleanup();
        render(wrap(<MoneyCell campaign={campaign({ revenue: '0.00', orders: 0, replied: 0, chat_sales: { revenue: '0.00', orders: 0 } })} currency="COP" store />));
        expect(screen.getByText('Sin ventas aún')).toBeInTheDocument();
    });

    it('arriba, el total del mes', () => {
        const meta = { currency: 'COP', window_days: 5, month: { from: '2026-12-01', to: '2026-12-31', revenue: '250000.00', orders: 3, replied: 84, chat_sales: { revenue: '600000.00', orders: 12 } } };
        render(wrap(<MonthSummary meta={meta} store />));
        expect(screen.getByText('Vendieron este mes')).toBeInTheDocument();
        expect(screen.getByText('3 ventas')).toBeInTheDocument();
        expect(screen.getByText('Te respondieron este mes')).toBeInTheDocument();
        // Sin repetir cuántas respondieron, que ya es la cifra (0.84.0).
        expect(screen.getByText(/^12 ventas en el chat: .*600\.000$/)).toBeInTheDocument();
    });

    it('con el mes en cero no sale ninguna cifra, y sin dato anterior no se compara (0.84.0)', () => {
        const zero = { currency: 'COP', window_days: 5, month: { from: '2026-12-01', to: '2026-12-31', revenue: '0.00', orders: 0, replied: 0, chat_sales: { revenue: '0.00', orders: 0 } }, sent: { month: 0, previous: 0 } };
        const { container, rerender } = render(wrap(<MonthSummary meta={zero} store />));
        expect(container.querySelector('dl')).toBeNull();
        rerender(wrap(<MonthSummary meta={{ ...zero, month: { ...zero.month, replied: 2 } }} store />));
        expect(container.querySelector('dl')).not.toBeNull();
        expect(container.textContent).not.toMatch(/mes anterior|respondieron 2/);
    });
});
