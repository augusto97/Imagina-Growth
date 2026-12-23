import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { decisionText, depositPreview, depositTooHigh, initialRules, ruleBadges, rulesPayload, rulesSummary, type RulesForm } from './rules';
import { ServicesTab } from './ServicesTab';
import type { BookingOverview, Service, ServiceDeposit } from './types';

/* «Cuánto paga para reservar» en el servicio (0.82.0, docs/diseno/anticipos-citas.md §2). */

const workspace = {
    id: 'ws_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['useLeads', 'manageServices'],
} as unknown as Workspace;
const ws = { timezone: 'America/Bogota', locale: 'es-CO', currency: 'COP' };
const t = i18n.getFixedT('es-CO');
const plain = (text: string) => text.replace(/\s/g, ' ');

const full: ServiceDeposit = { type: 'full', value: null, amount: null, balance: null, above_price: false };
const percent: ServiceDeposit = { type: 'percent', value: '30', amount: '24000.00', balance: '56000.00', above_price: false };
const service = (patch: Partial<Service> = {}): Service => ({
    id: 'svc_1', name: 'Clase por horas', slug: 'horas', description: null, duration_min: 60, buffer_min: 0, buffer_before_min: 0, price: '80000.00', location: 'online',
    location_detail: null, meeting_provider: null, color: null, staff_ids: [], min_notice_hours: 2, max_days_ahead: 60, slot_interval_min: null, max_per_day: null, questions: [],
    active: true, access: 'public', access_rule: null, on_page: true, on_chat: true, offer_when: null, max_per_contact: null, max_per_contact_days: null, payment_mode: 'before',
    hold_minutes: 30, free_rule: null, payment_account_id: null, refund_hours: 24, issue: null, deposit: full, ...patch,
});

function mount(services: Service[]) {
    vi.spyOn(api, 'get').mockImplementation((url: string) =>
        Promise.resolve(
            url.endsWith('/payments/accounts')
                ? { data: { accounts: [{ id: 'pya_1', provider: 'wompi', provider_label: 'Wompi', name: null, currency: 'COP', is_default: true, status: 'active' }], currency: 'COP', stats: null } }
                : { data: [] },
        ),
    );
    const data = { services, staff: [], calendars: [], can_manage: true, page_url: 'https://g.test/p/k/reservar' } as unknown as BookingOverview;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <ServicesTab data={data} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const form = (patch: Partial<RulesForm> = {}): RulesForm => ({ ...initialRules(service()), ...patch });

describe('un servicio que cobra todo', () => {
    it('se guarda, se resume y se marca igual que antes', () => {
        const saved = rulesPayload(form(), service());
        expect(saved).not.toHaveProperty('deposit_type');
        expect(saved).not.toHaveProperty('deposit_value');
        // Igual con lo que mandaba el servidor de antes, que no traía `deposit`.
        const old = { ...service(), deposit: undefined } as unknown as Service;
        expect(rulesPayload(initialRules(old), old)).toEqual(saved);
        expect(plain(rulesSummary(form(), '80000', ws, t))).toBe(
            'Lo puede agendar cualquiera, por la página y el chat. Paga $80.000 antes de confirmar y tiene 30 minutos para hacerlo. Si cancela con 24 horas o más, se le devuelve.',
        );
        expect(ruleBadges(service(), ws, t)).toEqual(['Se paga antes']);
    });

    it('sin cobro no se manda nada del anticipo aunque se haya escrito', () => {
        expect(rulesPayload(form({ paid: false, deposit_type: 'percent', deposit_percent: '30' }), service())).not.toHaveProperty('deposit_type');
    });
});

describe('la cuenta del anticipo', () => {
    it('redondea hacia arriba a la unidad de la moneda y lo que falta es la resta exacta', () => {
        expect(depositPreview(form({ deposit_type: 'percent', deposit_percent: '30' }), '80000', 'COP')).toEqual({ amount: 24000, balance: 56000 });
        expect(depositPreview(form({ deposit_type: 'percent', deposit_percent: '33' }), '49999', 'COP')).toEqual({ amount: 16500, balance: 33499 });
        expect(depositPreview(form({ deposit_type: 'percent', deposit_percent: '33' }), '49.99', 'USD')).toEqual({ amount: 16.5, balance: 33.49 });
        expect(depositPreview(form({ deposit_type: 'fixed', deposit_fixed: '20000' }), '80000', 'COP')).toEqual({ amount: 20000, balance: 60000 });
    });

    it('sin precio, sin valor o fuera de los topes no inventa una cuenta', () => {
        expect(depositPreview(form({ deposit_type: 'percent', deposit_percent: '30' }), '', 'COP')).toBeNull();
        expect(depositPreview(form({ deposit_type: 'percent', deposit_percent: '' }), '80000', 'COP')).toBeNull();
        expect(depositPreview(form({ deposit_type: 'percent', deposit_percent: '95' }), '80000', 'COP')).toBeNull();
        expect(depositPreview(form({ deposit_type: 'fixed', deposit_fixed: '80000' }), '80000', 'COP')).toBeNull();
        expect(depositTooHigh(form({ deposit_type: 'fixed', deposit_fixed: '80000' }), '80000')).toBe(true);
        expect(depositTooHigh(form({ deposit_type: 'fixed', deposit_fixed: '79000' }), '80000')).toBe(false);
    });

    it('el resumen dice cuánto paga, cuánto queda y qué se devuelve', () => {
        const part = form({ deposit_type: 'percent', deposit_percent: '30' });
        expect(plain(rulesSummary(part, '80000', ws, t))).toBe(
            'Lo puede agendar cualquiera, por la página y el chat. Paga $24.000 (30 %) para reservar y tiene 30 minutos para hacerlo. Los $56.000 que faltan se pagan después. Si cancela con 24 horas o más, se le devuelve lo que pagó.',
        );
        expect(plain(rulesSummary({ ...part, refund: false }, '80000', ws, t))).toContain('Si cancela, no se le devuelve.');
    });

    it('volver a «Todo» sí se guarda', () => {
        const s = service({ deposit: percent });
        expect(rulesPayload(initialRules(s), s)).toMatchObject({ deposit_type: 'percent', deposit_value: '30' });
        expect(rulesPayload({ ...initialRules(s), deposit_type: 'full' }, s)).toMatchObject({ deposit_type: 'full', deposit_value: null });
    });

    it('la prueba con una persona dice cuánto paga ahora y cuánto queda', () => {
        const row = { service: { id: 'svc_1', name: 'x', duration_min: 60, location: 'online' as const, color: null }, last_at: null };
        const decision = { allowed: true, reason: null, payment: 'before' as const, amount: '24000.00', total: '80000.00', balance: '56000.00', currency: 'COP', hold_minutes: 30, because: null };
        expect(plain(decisionText({ ...row, decision }, ws, t))).toContain('$24.000');
        expect(plain(decisionText({ ...row, decision }, ws, t))).toContain('$56.000');
        expect(plain(decisionText({ ...row, decision: { ...decision, amount: '80000.00', total: null, balance: '0.00' } }, ws, t))).toBe('Paga $80.000 para agendarlo.');
    });
});

describe('en la lista y el editor', () => {
    it('la lista dice el anticipo y avisa si ya no es menor que el precio', () => {
        mount([
            service({ deposit: percent }),
            service({ id: 'svc_2', name: 'Asesoría', price: '15000.00', deposit: { type: 'fixed', value: '20000', amount: null, balance: null, above_price: true } }),
            service({ id: 'svc_3', name: 'Valoración' }),
        ]);
        const row = (name: string) => within(screen.getByRole('button', { name }).closest('li') as HTMLElement);
        expect(row('Clase por horas').getByText('Anticipo de $24.000')).toBeTruthy();
        expect(row('Clase por horas').queryByText('Se paga antes')).toBeNull();
        expect(row('Asesoría').getByText(/anticipo.*precio/i)).toBeTruthy();
        expect(row('Valoración').getByText('Se paga antes')).toBeTruthy();
        expect(row('Valoración').queryByText(/anticipo/i)).toBeNull();
    });

    it('muestra la cuenta mientras se escribe, va antes de «Tiempo para pagar» y guarda el porcentaje', async () => {
        const user = userEvent.setup();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(service({ deposit: percent }));
        mount([service()]);
        await user.click(screen.getByRole('button', { name: 'Clase por horas' }));
        const how = await screen.findByRole('radiogroup', { name: 'Cuánto paga para reservar' });
        expect(within(how).getByRole('radio', { name: 'Todo' })).toHaveAttribute('aria-checked', 'true');
        expect(screen.queryByTestId('deposit-preview')).toBeNull();
        expect(how.compareDocumentPosition(screen.getByLabelText('Tiempo para pagar')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

        await user.click(within(how).getByRole('radio', { name: 'Un porcentaje' }));
        await user.type(screen.getByRole('textbox', { name: /porcentaje/i }), '30');
        expect(plain(screen.getByTestId('deposit-preview').textContent)).toMatch(/\$24\.000.*\$56\.000/);
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patch).toHaveBeenCalled());
        expect(patch.mock.calls[0]?.[1]).toMatchObject({ payment_mode: 'before', deposit_type: 'percent', deposit_value: '30' });
    });

    it('el error del servidor queda junto al campo, con el foco ahí', async () => {
        const user = userEvent.setup();
        const message = 'El anticipo tiene que ser menor que el precio del servicio.';
        vi.spyOn(api, 'patch').mockRejectedValue(new ApiError(422, 'validation', message, { deposit_value: message }));
        mount([service()]);
        await user.click(screen.getByRole('button', { name: 'Clase por horas' }));
        await user.click(within(await screen.findByRole('radiogroup', { name: 'Cuánto paga para reservar' })).getByRole('radio', { name: 'Un valor fijo' }));
        const field = screen.getByRole('textbox', { name: /valor|cuánto/i });
        await user.type(field, '90000');
        expect(screen.queryByTestId('deposit-preview')?.textContent ?? '').not.toMatch(/quedan/i);
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(await screen.findByText(message)).toBeInTheDocument();
        expect(field).toHaveFocus();
        expect(field).toHaveAttribute('aria-invalid', 'true');
        await user.type(field, '{Backspace}');
        expect(screen.queryByText(message)).toBeNull();
    });
});
