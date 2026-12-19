import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ReachPanel } from './CampaignWizardPage';
import type { AudienceReach } from './types';

/* El costo de WhatsApp de la audiencia en pesos cita la tasa de cambio y su fuente (revisión 2026-12). */

afterEach(cleanup);

const workspace = {
    id: 'ws_1',
    name: 'Pinturas del Eje',
    slug: 'pinturas-del-eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'marketing',
    abilities: ['viewWorkspace', 'manageMarketing'] as Ability[],
    requires_two_factor: false,
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', email: 'l@x.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as unknown as Me;

const fx = { currency: 'COP', fx: { rate: 4000, date: '2026-12-01', source: 'open.er-api.com', manual: false, stale: false }, attribution_url: 'https://www.exchangerate-api.com' };

function show(reach: AudienceReach) {
    render(
        <WorkspaceContext.Provider value={{ workspace, me }}>
            <ReachPanel reach={reach} loading={false} defined />
        </WorkspaceContext.Provider>,
    );
}

describe('ReachPanel', () => {
    it('con el monto en pesos dice la tasa y enlaza la fuente', () => {
        show({ count: 3, whatsapp_cost: { usd: 0.25, local: 1000, currency: 'COP', fx } });
        expect(screen.getByText(/costaría unos/)).toHaveTextContent(/1 USD = 4\.000 COP\. Tasas de Exchange Rate API$/);
        expect(screen.getByRole('link', { name: 'Tasas de Exchange Rate API' })).toHaveAttribute('href', 'https://www.exchangerate-api.com');
    });

    it('en dólares (sin tasa) no hay nota de conversión', () => {
        show({ count: 3, whatsapp_cost: { usd: 0.25, local: null, currency: 'COP', fx: null } });
        expect(screen.getByText(/costaría unos/)).toBeInTheDocument();
        expect(screen.queryByText(/tasa de cambio/)).toBeNull();
        expect(screen.queryByRole('link')).toBeNull();
    });
});
