import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { segmentUsePath } from '@/features/segments/api';
import { decisionText, initialRules, onPublicPage, ruleBadges, rulesPayload, rulesSummary, usesPersonalLinks, withAudience } from './rules';
import { ServicesTab } from './ServicesTab';
import type { BookingOverview, Service, ServiceForContact } from './types';

/* Reglas de los servicios (0.79.0): quién lo agenda, si se paga y qué le ofrece la agenda a una persona. */

const workspace = {
    id: 'ws_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['useLeads', 'manageServices'],
} as unknown as Workspace;
const ws = { timezone: 'America/Bogota', locale: 'es-CO', currency: 'COP' };
const t = i18n.getFixedT('es-CO');

const service = (patch: Partial<Service> = {}): Service => ({
    id: 'svc_1', name: 'Soporte por horas', slug: 'horas', description: null, duration_min: 60, buffer_min: 0, buffer_before_min: 0, price: '80000.00', location: 'online',
    location_detail: null, meeting_provider: null, color: null, staff_ids: [], min_notice_hours: 2, max_days_ahead: 60, slot_interval_min: null, max_per_day: null, questions: [],
    active: true, access: 'public', access_rule: null, on_page: true, on_chat: true, offer_when: null, max_per_contact: null, max_per_contact_days: null, payment_mode: 'none',
    hold_minutes: 30, free_rule: null, payment_account_id: null, refund_hours: 24, issue: null, ...patch,
});
const plan = { tags: ['Plan de soporte'], segments: [] };

function mount(services: Service[], get: (url: string) => unknown = () => ({ data: [] })) {
    vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(get(url)));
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

describe('las reglas de un servicio', () => {
    it('un servicio de siempre sigue abierto y gratis, y guardarlo no cambia nada', () => {
        // Lo que manda un hub anterior: sin ningún dato de reglas.
        const old = { ...service(), access: undefined, on_page: undefined, on_chat: undefined, payment_mode: undefined, refund_hours: undefined } as unknown as Service;
        expect(ruleBadges(old, ws, t)).toEqual([]);
        expect(onPublicPage(old)).toBe(true);
        expect(rulesPayload(initialRules(service()), service())).toEqual({
            access: 'public', access_rule: null, on_page: true, on_chat: true, offer_when: null, max_per_contact: null, max_per_contact_days: null,
            payment_mode: 'none', hold_minutes: 30, free_rule: null, refund_hours: 24,
        });
        expect(rulesSummary(initialRules(old), '', ws, t)).toBe('Lo puede agendar cualquiera, por la página y el chat.');
    });

    it('«Solo tu equipo» lo quita de la página y del chat, y al volver a abrirlo se ofrece otra vez', () => {
        const team = withAudience(initialRules(service()), 'team');
        const saved = rulesPayload(team, service());
        expect(saved).toMatchObject({ access: 'public', on_page: false, on_chat: false });
        const again = initialRules(service({ on_page: false, on_chat: false }));
        expect(again.audience).toBe('team');
        expect(rulesPayload(withAudience(again, 'anyone'), null)).toMatchObject({ on_page: true, on_chat: true });
    });

    it('lo que ya no aplica no se guarda, y la cuenta de cobros solo va si cambió', () => {
        const s = service({ access: 'restricted', access_rule: plan, payment_mode: 'before', free_rule: plan, payment_account_id: 'pya_1', max_per_contact: 1, max_per_contact_days: 30 });
        const form = initialRules(s);
        expect(rulesPayload(form, s)).not.toHaveProperty('payment_account_id');
        expect(rulesPayload({ ...form, payment_account_id: null }, s)).toMatchObject({ payment_account_id: null });
        expect(rulesPayload({ ...form, audience: 'anyone', paid: false, max_per_contact: null }, s)).toMatchObject({ access_rule: null, free_rule: null, max_per_contact_days: null });
        expect(initialRules(service({ refund_hours: null })).refund).toBe(false);
    });

    it('el resumen dice lo mismo que va a pasar', () => {
        const paid = initialRules(service({ payment_mode: 'before', free_rule: plan, max_per_contact: 1 }));
        expect(rulesSummary(paid, '80000', ws, t).replace(/\s/g, ' ')).toBe(
            'Lo puede agendar cualquiera, por la página y el chat. Una sola vez por persona. Paga $80.000 antes de confirmar y tiene 30 minutos para hacerlo. Quienes elegiste no pagan. Si cancela con 24 horas o más, se le devuelve.',
        );
        expect(rulesSummary({ ...paid, refund: false, hold_minutes: 1440, on_page: false, max_per_contact: 2, max_per_contact_days: 90, free_rule: { tags: [], segments: [] } }, '', ws, t)).toBe(
            'Lo puede agendar cualquiera, por el chat. Máximo 2 veces por persona cada 90 días. Paga antes de confirmar y tiene 24 horas para hacerlo. Si cancela, no se le devuelve.',
        );
        expect(rulesSummary({ ...paid, paid: false, max_per_contact: null, on_page: false, on_chat: false }, '', ws, t)).toBe('Solo lo agenda tu equipo.');
    });

    it('sabe cuándo la página ofrece pedir el enlace, y un grupo en uso lleva a los servicios', () => {
        expect(usesPersonalLinks([service(), service({ payment_mode: 'before' })])).toBe(false);
        expect(usesPersonalLinks([service({ access: 'restricted', access_rule: plan, active: false })])).toBe(false);
        expect(usesPersonalLinks([service({ access: 'restricted', access_rule: plan })])).toBe(true);
        expect(usesPersonalLinks([service({ payment_mode: 'before', free_rule: plan })])).toBe(true);
        expect(segmentUsePath('ws_1', { kind: 'booking_service', id: 'svc_1', name: 'Soporte' })).toBe('/w/ws_1/agenda?pestana=servicios');
    });

    it('dice qué le toca a una persona y por qué', () => {
        const row = (decision: Partial<ServiceForContact['decision']>, last_at: string | null = null) =>
            decisionText({ service: { id: 'svc_1', name: 'x', duration_min: 60, location: 'online', color: null }, last_at,
                decision: { allowed: false, reason: null, payment: 'none', amount: null, currency: null, hold_minutes: 30, because: null, ...decision } }, ws, t).replace(/\s/g, ' ');
        expect(row({ allowed: true, because: 'Plan de soporte' })).toBe('Lo puede agendar: Plan de soporte.');
        expect(row({ allowed: true, payment: 'before', amount: '80000.00', currency: 'COP' })).toBe('Paga $80.000 para agendarlo.');
        expect(row({ allowed: true, payment: 'free', because: 'Plan de soporte' })).toBe('No lo paga: Plan de soporte.');
        expect(row({ reason: 'max_reached' }, '2026-12-12T15:00:00Z')).toMatch(/^No: ya lo usó el 12 (de )?dic/);
        expect(row({ reason: 'restricted' })).toBe('No: no es de las personas que elegiste.');
    });
});

describe('la lista de servicios', () => {
    it('muestra las reglas y lo que hay que arreglar, y solo copia el enlace de lo que sale en la página', () => {
        mount([
            service({ id: 'svc_1', payment_mode: 'before', max_per_contact: 1, issue: 'payment_off' }),
            service({ id: 'svc_2', name: 'Soporte de tu plan', access: 'restricted', access_rule: plan, issue: 'missing_rule' }),
            service({ id: 'svc_3', name: 'Asesoría', on_page: false }),
            service({ id: 'svc_4', name: 'Valoración' }),
        ]);
        const row = (name: string) => within(screen.getByRole('button', { name }).closest('li') as HTMLElement);
        expect(row('Soporte por horas').getByText('Se paga antes')).toBeTruthy();
        expect(row('Soporte por horas').getByText('1 por persona')).toBeTruthy();
        expect(row('Soporte por horas').getByText(/conecta o revisa tu cuenta de cobros/)).toBeTruthy();
        expect(row('Soporte de tu plan').getByText('Solo «Plan de soporte»')).toBeTruthy();
        expect(row('Soporte de tu plan').getByText(/un grupo que ya no existe/)).toBeTruthy();
        expect(row('Asesoría').getByText('Solo por el chat')).toBeTruthy();
        expect(screen.getAllByRole('button', { name: 'Copiar enlace del servicio' })).toHaveLength(1);
        expect(row('Valoración').getByRole('button', { name: 'Copiar enlace del servicio' })).toBeTruthy();
    });

    it('el editor restringe por etiqueta y grupo y activa el pago', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(service());
        mount([service()], (url) =>
            url.endsWith('/segments')
                ? { data: [{ id: 'sg_1', name: 'Clientes VIP' }] }
                : url.endsWith('/payments/accounts')
                  ? { data: { accounts: [{ id: 'pya_1', provider: 'wompi', provider_label: 'Wompi', name: null, currency: 'COP', is_default: true, status: 'active' }], currency: 'COP', stats: null } }
                  : { data: [] },
        );
        fireEvent.click(screen.getByRole('button', { name: 'Soporte por horas' }));
        fireEvent.click(await screen.findByRole('radio', { name: /Solo algunas personas/ }));
        expect(screen.queryByRole('checkbox', { name: 'Página de reservas' })).toBeNull();
        fireEvent.change(screen.getByLabelText('Tienen alguna de estas etiquetas'), { target: { value: 'Plan de soporte, VIP' } });
        await screen.findByRole('option', { name: 'Clientes VIP' });
        fireEvent.change(screen.getByLabelText('O están en alguno de estos grupos'), { target: { value: 'sg_1' } });
        expect(screen.getByRole('button', { name: 'Quitar Clientes VIP' })).toBeTruthy();

        fireEvent.click(screen.getByRole('switch', { name: /Se paga antes de confirmar/ }));
        expect(await screen.findByRole('option', { name: 'La preferida (Wompi)' })).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Tiempo para pagar'), { target: { value: '60' } });
        expect(screen.getByTestId('rules-summary').textContent).toContain('tiene 1 hora para hacerlo');

        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patch).toHaveBeenCalled());
        expect(patch.mock.calls[0]?.[1]).toMatchObject({
            access: 'restricted', access_rule: { tags: ['Plan de soporte', 'VIP'], segments: ['sg_1'] }, payment_mode: 'before', hold_minutes: 60, refund_hours: 24,
        });
    });

    it('sin cuenta de cobros ni precio lo dice antes de guardar', async () => {
        mount([service({ price: null, payment_mode: 'before' })], (url) => (url.endsWith('/payments/accounts') ? { data: { accounts: [], currency: 'COP', stats: null } } : { data: [] }));
        fireEvent.click(screen.getByRole('button', { name: 'Soporte por horas' }));
        expect(await screen.findByText(/Pon un precio mayor que cero/)).toBeTruthy();
        expect((await screen.findByRole('link', { name: 'Conectar' })).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=payments');
    });
});

describe('«Probar con una persona»', () => {
    it('dice qué puede agendar, crea su enlace y lo anula', async () => {
        let links: unknown[] = [];
        const post = vi.spyOn(api, 'post').mockImplementation((() => {
            links = [{ id: 'bal_1', created_via: 'team', created_at: null, expires_at: '2027-01-20T15:00:00Z', last_used_at: null }];
            return Promise.resolve({ id: 'bal_1', url: 'https://g.test/p/k/reservar/mi/abc', expires_at: '2027-01-20T15:00:00Z', sent_via: null });
        }));
        const remove = vi.spyOn(api, 'delete').mockImplementation((() => {
            links = [];
            return Promise.resolve(null);
        }));
        const decision = { allowed: true, reason: null, payment: 'none', amount: null, currency: null, hold_minutes: 30, because: 'Plan de soporte' };
        mount([service()], (url) =>
            url.includes('/services/for/')
                ? { data: [{ service: { id: 'svc_2', name: 'Soporte de tu plan', duration_min: 60, location: 'online', color: null }, decision, last_at: null }], links }
                : url.includes('/contacts?')
                  ? { data: [{ id: 'ct_1', name: 'Carlos Pérez', email: null, phone: '+57 300 555 4567' }] }
                  : { data: [] },
        );
        fireEvent.click(screen.getByRole('button', { name: 'Probar con una persona' }));
        fireEvent.focus(screen.getByLabelText('Persona'));
        fireEvent.change(screen.getByLabelText('Persona'), { target: { value: 'Carlos' } });
        fireEvent.click(await screen.findByRole('option', { name: /Carlos Pérez/ }));
        expect(await screen.findByText('Lo puede agendar: Plan de soporte.')).toBeTruthy();
        // Sin correo guardado no se ofrece mandarlo por ahí.
        expect(screen.queryByRole('button', { name: 'Mandarlo a su correo' })).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Crear enlace' }));
        expect((await screen.findByLabelText<HTMLInputElement>('Su enlace personal')).value).toBe('https://g.test/p/k/reservar/mi/abc');
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/access-links', { contact: 'ct_1', via: null });

        fireEvent.click(await screen.findByRole('button', { name: 'Anular' }));
        // Un enlace anulado no vuelve: pregunta antes (0.84.0).
        expect(remove).not.toHaveBeenCalled();
        fireEvent.click(await screen.findByRole('button', { name: 'Anular enlace' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/bookings/access-links/bal_1'));
        await waitFor(() => expect(screen.queryByLabelText('Su enlace personal')).toBeNull());
    });
});
