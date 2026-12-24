import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { PaymentLink } from '@/features/payments/api';
import { cans, row } from '@/features/sales-quotes/fixtures';
import type { QuoteRow } from '@/features/sales-quotes/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { LeadDrawer } from './LeadDrawer';
import { partlyPaid } from './logic';
import type { Activity, LeadDetail, LeadRow, Stage } from './types';
import { useStageMove } from './useStageMove';

/* «Anotar un pago» en un lead (0.85.0): de dónde sale, qué dice antes de guardar, cuánto falta y cómo queda en la historia. */

const workspace = { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', country: 'CO', settings: {}, modules: null, abilities: ['useLeads', 'viewAllContacts', 'editContacts', 'viewWorkspace'] } as unknown as Workspace;
const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'won', label: 'Ganado', kind: 'won' },
    { key: 'lost', label: 'Perdido', kind: 'lost' },
];
const paidLink = (over: Partial<PaymentLink> = {}): PaymentLink => ({
    id: 'pyl_1', kind: 'payment', concept: 'Implante dental', amount: '150000.00', currency: 'COP', provider: 'manual', provider_label: 'En el negocio', status: 'paid', url: null, expires_at: null,
    paid_at: '2026-12-10T15:00:00Z', paid_amount: '150000.00', payment_method: 'efectivo', created_at: '2026-12-10T15:00:00Z', note: 'Recibió Marta', can_undo: true, ...over,
});
const lead = (over: Partial<LeadDetail> = {}): LeadDetail =>
    ({
        id: 'ld_1', stage: 'new', pipeline_stages: STAGES, contact: { id: 'ct_1', name: 'Ana Pérez', city: 'Bogotá' }, service: 'Implante dental', value: '500000.00', currency: 'COP', owner: null, score: 40,
        temperature: 'warm', origin: 'whatsapp', channel: null, email: null, phone: null, source: { has_gclid: false, has_fbclid: false }, score_reasons: [], brief: {}, brief_updated_at: null, qualification: null,
        tasks: [], activities: [], won_at: null, lost_at: null, first_response_at: null, next_step: null, next_step_at: null, offline_conversion_at: null, external_crm_id: null, created_at: '2026-12-01T10:00:00Z',
        last_activity_at: null, paid: null, won_by_payment: false, won_order: false, charges: { ready: false, provider: null, currency: null, links: [] }, ...over,
    }) as unknown as LeadDetail;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

async function sheet(data: LeadDetail, quotes: QuoteRow[] = []) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/contacts/ct_1/sales-quotes')) return Promise.resolve({ live: quotes, data: quotes });
        if (url.includes('/notices')) return Promise.resolve({ data: [] });
        if (url.includes('/leads/ld_1')) return Promise.resolve(data);
        if (url.includes('/leads/settings')) return Promise.resolve({ pipelines: [] });
        if (url.includes('/services/contacts/')) return Promise.resolve({ appointments: [], quotes: [] });
        return Promise.resolve({ data: [] });
    });
    render(wrap(<LeadDrawer id="ld_1" onClose={() => undefined} />));
    return within(await screen.findByRole('dialog', { name: 'Ana Pérez' }));
}

function Mover({ lead: l, to }: { lead: LeadRow; to: string }) {
    const { request, dialog } = useStageMove(STAGES);
    return (
        <>
            <button onClick={() => request(l, STAGES.find((s) => s.key === to) as Stage)}>mover</button>
            {dialog}
        </>
    );
}

beforeAll(() => loadAllTexts());
beforeEach(() => useToasts.setState({ toasts: [] }));
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('cuánto va pagado', () => {
    it('solo dice algo si pagó una parte', () => {
        expect(partlyPaid({ value: '500000.00', paid: null })).toBeNull();
        expect(partlyPaid({ value: null, paid: '150000.00' })).toBeNull();
        expect(partlyPaid({ value: '500000.00', paid: '500000.00' })).toBeNull();
        expect(partlyPaid({ value: '500000.00', paid: '150000.00' })).toEqual({ paid: '150000.00', due: '350000.00', ratio: 0.3 });
    });
});

describe('«Solo pagó una parte» al marcarlo ganado', () => {
    it('lleva a anotar el pago con el valor que ya se había escrito', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ link: paidLink(), links: [] });
        vi.spyOn(api, 'get').mockResolvedValue({ live: [], data: [] });
        const user = userEvent.setup();
        render(wrap(<Mover lead={lead({ value: null })} to="won" />));
        await user.click(screen.getByRole('button', { name: 'mover' }));
        await user.type(screen.getByLabelText('Valor del negocio'), '800000');
        await user.click(screen.getByRole('button', { name: 'Solo pagó una parte' }));

        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar un pago' }));
        expect(screen.queryByRole('dialog', { name: 'Marcar como ganado' })).toBeNull();
        expect(dialog.getByText(/Queda en «Ganado» y en tus ventas cuenta lo que va pagando\. A la persona no se le manda nada\./)).toBeInTheDocument();
        await user.click(await dialog.findByRole('button', { name: 'Anotar el pago' }));
        expect(dialog.queryByLabelText('Valor completo del negocio (opcional)')).toBeNull();
        expect(dialog.getByText('Escribe cuánto pagó.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        await user.type(dialog.getByLabelText('Cuánto pagó (COP)'), '150.000');
        await user.click(dialog.getByRole('radio', { name: 'Transferencia' }));
        await user.type(dialog.getByLabelText('Nota para tu equipo (opcional)'), 'Comprobante 8842');
        await user.click(dialog.getByRole('button', { name: 'Anotar el pago' }));
        await waitFor(() => expect(post).toHaveBeenCalledOnce());
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/ld_1/payments', { amount: '150000', method: 'transfer', note: 'Comprobante 8842', value: '800000', client_id: expect.any(String) as string });
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('Pago anotado'));
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Anotar un pago' })).toBeNull());
    });

    it('si se vuelve por la venta de su pedido no lo ofrece', async () => {
        const user = userEvent.setup();
        render(wrap(<Mover lead={lead({ previous_order: { number: '2001', amount: '180000.00' } })} to="won" />));
        await user.click(screen.getByRole('button', { name: 'mover' }));
        expect(screen.queryByRole('button', { name: 'Solo pagó una parte' })).toBeNull();
    });
});

describe('sacar de ganado uno que ya pagó', () => {
    const leaving = async (more: Partial<LeadDetail>) => {
        const user = userEvent.setup();
        render(wrap(<Mover lead={lead({ stage: 'won', won_at: '2026-12-10T15:00:00Z', ...more })} to="new" />));
        await user.click(screen.getByRole('button', { name: 'mover' }));
        return screen.getByRole('dialog', { name: '¿Sacarlo de «Ganado»?' }).textContent;
    };

    it('dice qué sigue contando', async () => {
        expect(await leaving({ paid: '150000.00', won_by_payment: true })).toMatch(/Los \$150\.000 que ya pagó siguen contando en tus ventas/);
        cleanup();
        expect(await leaving({ paid: '150000.00' })).toMatch(/Esta venta de \$500\.000 deja de contar en tus resultados, menos los \$150\.000 que ya pagó\./);
        cleanup();
        expect(await leaving({})).toMatch(/Esta venta de \$500\.000 deja de contar en tus resultados\./);
    });
});

describe('en la ficha del lead', () => {
    it('uno abierto lo tiene en «Más», también sin una pasarela conectada', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ link: paidLink(), links: [] });
        const user = userEvent.setup();
        const view = await sheet(lead({ value: null }));
        expect(view.queryByTestId('charges-card')).toBeNull();
        await user.click(view.getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anotar un pago' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar un pago' }));
        await user.type(dialog.getByLabelText('Cuánto pagó (COP)'), '90000');
        await user.type(dialog.getByLabelText('Valor completo del negocio (opcional)'), '200000');
        await user.click(dialog.getByRole('button', { name: 'Anotar el pago' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/ld_1/payments', { amount: '90000', method: 'cash', note: null, value: '200000', client_id: expect.any(String) as string }));
    });

    it('el que se ganó pagando dice cuánto falta y lo trae escrito', async () => {
        const user = userEvent.setup();
        const view = await sheet(lead({ stage: 'won', won_at: '2026-12-10T15:00:00Z', paid: '150000.00', won_by_payment: true, charges: { ready: false, provider: null, currency: null, links: [paidLink()] } }));
        const card = within(view.getByTestId('charges-card'));
        expect(card.getByText('Pagó $150.000 de $500.000')).toBeInTheDocument();
        expect(card.getByText('Faltan $350.000')).toBeInTheDocument();
        expect(card.getByRole('progressbar', { name: 'Pagó $150.000 de $500.000' })).toHaveAttribute('aria-valuenow', '30');
        expect(card.getByText('En tus ventas cuenta lo que va pagando.')).toBeInTheDocument();
        expect(card.getByText('Nota: Recibió Marta')).toBeInTheDocument();
        // Solo anota pagos a mano: no se le insiste con conectar una pasarela.
        expect(card.queryByText(/No hay Mercado Pago ni Wompi/)).toBeNull();
        await user.click(card.getByRole('button', { name: 'Anotar un pago' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar un pago' }));
        expect(dialog.getByLabelText('Cuánto pagó (COP)')).toHaveValue('350000');
        expect(dialog.getByText(/^Faltan \$350\.000\. En tus ventas cuenta lo que va pagando\.$/)).toBeInTheDocument();
    });

    it('el que ganó el equipo dice que su venta ya cuenta completa', async () => {
        const user = userEvent.setup();
        const view = await sheet(lead({ stage: 'won', won_at: '2026-12-10T15:00:00Z', paid: '150000.00', charges: { ready: false, provider: null, currency: null, links: [paidLink()] } }));
        expect(within(view.getByTestId('charges-card')).getByText('Se marcó ganado a mano: en tus ventas ya cuenta completo.')).toBeInTheDocument();
        await user.click(view.getByRole('button', { name: 'Anotar un pago' }));
        expect(await screen.findByText(/Esta venta ya cuenta completa, con su valor de \$500\.000/)).toBeInTheDocument();
    });

    it('al que ganó un pedido no se le anotan pagos aquí', async () => {
        const view = await sheet(lead({ stage: 'won', won_at: '2026-12-10T15:00:00Z', won_order: true }));
        expect(view.queryByRole('button', { name: 'Más acciones' })).toBeNull();
        expect(view.queryByRole('button', { name: 'Anotar un pago' })).toBeNull();
    });

    it('si el servidor no lo acepta, dice por qué y deja lo escrito', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'x', { status: 'Esta venta es la de su pedido en la tienda.' }));
        const user = userEvent.setup();
        const view = await sheet(lead());
        await user.click(view.getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anotar un pago' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar un pago' }));
        await user.type(dialog.getByLabelText('Cuánto pagó (COP)'), '90000');
        await user.click(dialog.getByRole('button', { name: 'Anotar el pago' }));
        expect(await dialog.findByText('Esta venta es la de su pedido en la tienda.')).toBeInTheDocument();
        expect(dialog.getByLabelText('Cuánto pagó (COP)')).toHaveValue('90000');
    });

    it('se deshace con una pregunta antes', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ link: paidLink({ status: 'cancelled', can_undo: false }), links: [] });
        const user = userEvent.setup();
        const view = await sheet(lead({ stage: 'won', won_at: '2026-12-10T15:00:00Z', paid: '150000.00', won_by_payment: true, charges: { ready: false, provider: null, currency: null, links: [paidLink()] } }));
        await user.click(within(view.getByTestId('charges-card')).getByRole('button', { name: 'Deshacer' }));
        const ask = within(await screen.findByRole('alertdialog'));
        expect(ask.getByText('¿Deshacer el pago de $150.000?')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        await user.click(ask.getByRole('button', { name: 'Deshacer el pago' }));
        await waitFor(() => expect(post).toHaveBeenCalledExactlyOnceWith('/api/w/ws_1/payments/links/pyl_1/undo', {}));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('El pago quedó deshecho'));
    });
});

describe('si aceptó una cotización que todavía debe (0.92.0)', () => {
    const owes = (over: Partial<QuoteRow> = {}) =>
        row({
            id: 'sqt_9', name: 'Cocina integral', state: 'accepted', total: '2000000.00', can: cans({ edit: false, send: false, pay: true, delete: false }),
            money: { paid: '0.00', left: '2000000.00', kind: 'deposit', next: '600000.00', processing: false, paid_at: null, link: null, blocked: null }, ...over,
        });
    const record = async (quotes: QuoteRow[]) => {
        const user = userEvent.setup();
        const view = await sheet(lead(), quotes);
        await user.click(view.getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anotar un pago' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar un pago' }));
        await dialog.findByLabelText('Cuánto pagó (COP)');
        return { user, dialog };
    };

    it('sale elegida con lo que toca, y el pago va por ella', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ link: paidLink(), links: [] });
        const { user, dialog } = await record([owes(), row({ id: 'sqt_8', name: 'Otra', state: 'viewed' })]);
        const pick = dialog.getByRole('combobox', { name: '¿De qué es el pago?' });
        expect(within(pick).getAllByRole('option').map((o) => o.textContent)).toEqual(['Cotización «Cocina integral»: faltan $2.000.000', 'Otra cosa']);
        expect(pick).toHaveValue('sqt_9');
        expect(dialog.getByLabelText('Cuánto pagó (COP)')).toHaveValue('600000');
        expect(dialog.queryByLabelText('Valor completo del negocio (opcional)')).toBeNull();
        await user.click(dialog.getByRole('button', { name: 'Anotar el pago' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/ld_1/payments', { amount: '600000', method: 'cash', note: null, quote_id: 'sqt_9', client_id: expect.any(String) as string }));
    });

    it('si es de otra cosa se anota como siempre, y lo escrito no se pierde al cambiar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ link: paidLink(), links: [] });
        const { user, dialog } = await record([owes()]);
        await user.type(dialog.getByLabelText('Nota para tu equipo (opcional)'), 'Domicilio');
        await user.selectOptions(dialog.getByRole('combobox', { name: '¿De qué es el pago?' }), 'Otra cosa');
        expect(dialog.getByLabelText('Cuánto pagó (COP)')).toHaveValue('');
        await user.type(dialog.getByLabelText('Cuánto pagó (COP)'), '50000');
        // Lo que escribió la persona se queda aunque vuelva a cambiar de qué es.
        await user.selectOptions(dialog.getByRole('combobox', { name: '¿De qué es el pago?' }), 'sqt_9');
        expect(dialog.getByLabelText('Cuánto pagó (COP)')).toHaveValue('50000');
        await user.selectOptions(dialog.getByRole('combobox', { name: '¿De qué es el pago?' }), 'Otra cosa');
        await user.click(dialog.getByRole('button', { name: 'Anotar el pago' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/ld_1/payments', { amount: '50000', method: 'cash', note: 'Domicilio', client_id: expect.any(String) as string }));
    });

    it('una que ya se pagó, que espera respuesta o con un pago en camino no se ofrece', async () => {
        const money = owes().money as NonNullable<QuoteRow['money']>;
        const { dialog } = await record([owes({ money: { ...money, left: '0.00' } }), owes({ id: 'sqt_7', money: { ...money, processing: true } }), row({ state: 'sent' })]);
        expect(dialog.queryByRole('combobox')).toBeNull();
        expect(dialog.getByLabelText('Cuánto pagó (COP)')).toHaveValue('');
    });

    it('sin red para saberlo, el pago se puede anotar igual', async () => {
        const user = userEvent.setup();
        const view = await sheet(lead());
        vi.mocked(api.get).mockImplementation((url: string) => (url.endsWith('/sales-quotes') ? Promise.reject(new ApiError(0, 'network', 'x')) : Promise.resolve({ data: [] })));
        await user.click(view.getByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anotar un pago' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Anotar un pago' }));
        expect(await dialog.findByLabelText('Cuánto pagó (COP)')).toBeInTheDocument();
    });
});

describe('en la historia', () => {
    const activity = (id: number, over: Partial<Activity>): Activity => ({ id, kind: 'payment', actor: 'user', actor_name: 'Laura Gómez', data: {}, at: '2026-12-10T15:00:00Z', ...over });

    it('cada pago, su devolución y el porqué del cambio de etapa', async () => {
        const view = await sheet(
            lead({
                activities: [
                    activity(1, { data: { amount: '350000.00', method: 'transferencia' } }),
                    activity(2, { actor: 'system', actor_name: null, data: { amount: '80000.00', method: 'PSE', concept: 'Control' } }),
                    activity(3, { data: { back: '350000.00', undone: true } }),
                    activity(4, { actor: 'system', actor_name: null, data: { back: '50000.00' } }),
                    activity(5, { kind: 'stage', data: { from: 'new', to: 'won', why: 'Pagó $150.000 (efectivo)' } }),
                    activity(6, { kind: 'stage', actor: 'ai', actor_name: null, data: { from: 'new', to: 'won', why: 'Pidió la cotización' } }),
                ],
            }),
        );
        expect(view.getByText('Pagó $350.000 (transferencia)')).toBeInTheDocument();
        expect(view.getByText('Pagó $80.000 por «Control» (PSE)')).toBeInTheDocument();
        expect(view.getByText('Se deshizo el pago de $350.000')).toBeInTheDocument();
        expect(view.getByText('Se devolvieron $50.000')).toBeInTheDocument();
        // Lo que explica un pago no lo dijo la IA.
        expect(view.getByText('De «Nuevo» a «Ganado» · Pagó $150.000 (efectivo)')).toBeInTheDocument();
        expect(view.getByText('De «Nuevo» a «Ganado» · la IA: Pidió la cotización')).toBeInTheDocument();
    });

    it('solo dice que avisó a los anuncios si había alguno conectado', async () => {
        const told = (status: string) => lead({ stage: 'won', won_at: '2026-12-10T15:00:00Z', offline_conversion_at: '2026-12-10T15:00:05Z', activities: [activity(1, { kind: 'conversion', actor: 'system', actor_name: null, data: { status } })] });
        const none = await sheet(told('no_destination'));
        expect(none.getByText('No tienes anuncios conectados para avisarles de esta venta')).toBeInTheDocument();
        expect(none.queryByText(/^Enviado el/)).toBeNull();
        cleanup();
        vi.restoreAllMocks();
        const sent = await sheet(told('queued'));
        expect(sent.getByText(/^Enviado el/)).toBeInTheDocument();
    });
});
