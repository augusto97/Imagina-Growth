import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { chargesKey } from '@/features/charges/charges';
import { cardFromParam, GROUPS } from '@/features/connections/hub';
import { ConnectionGuide } from '@/features/guides/ConnectionGuide';
import { GuideHelpContext, useGuideHelp } from '@/features/guides/help';
import { GUIDE_LINKS } from '@/features/guides/model';
import { inboxKeys } from '@/features/inbox/api';
import { eventLine } from '@/features/inbox/lib';
import type { ChatEvent } from '@/features/inbox/types';
import { leadKeys } from '@/features/leads/api';
import { highlightKeys } from '@/features/contacts/highlightsApi';
import { quoteKeys } from '@/features/sales-quotes/api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { parseAmount } from '@/lib/money';
import { useToasts } from '@/stores/toast';
import { type Charges, type PaymentAccount, type PaymentLink, type PaymentsData, refreshKeys, salesKeys } from './api';
import { ChargeDialog } from './ChargeDialog';
import { ChargesCard } from './ChargesCard';
import { chargeProblem, chargeTotals, linkTone, unsentLink } from './payments';
import { PaymentsSheet } from './PaymentsSheet';
import { paymentsStatus } from './status';

/*
 * Cobros (0.51.0): la lógica pura (monto escrito a mano, estado de la tarjeta, enlace que no salió), la línea de la
 * historia del chat, «Cobros» en el perfil, el diálogo «Cobrar» y la hoja de Conexiones con los pasos de cada pasarela.
 */

const workspace = (abilities: string[]) =>
    ({
        id: 'ws_1',
        name: 'Clínica Dental Sonrisa',
        slug: 'sonrisa',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities,
        requires_two_factor: false,
    }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const link = (over: Partial<PaymentLink> = {}): PaymentLink => ({
    id: 'pyl_01JABCDEFGHJKMNPQRSTVWXYZ0',
    kind: 'payment',
    concept: 'Consulta de valoración',
    amount: '150000.00',
    currency: 'COP',
    provider: 'mercadopago',
    provider_label: 'Mercado Pago',
    status: 'pending',
    url: 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=123',
    expires_at: '2026-12-18T15:00:00-05:00',
    paid_at: null,
    paid_amount: null,
    payment_method: null,
    created_at: '2026-12-15T15:00:00-05:00',
    ...over,
});

const account = (over: Partial<PaymentAccount> = {}): PaymentAccount => ({
    id: 'pya_01JABCDEFGHJKMNPQRSTVWXYZ0',
    provider: 'mercadopago',
    provider_label: 'Mercado Pago',
    name: 'Clínica Sonrisa',
    mode: 'production',
    currency: 'COP',
    is_default: true,
    status: 'active',
    last_error: null,
    last_event_at: null,
    webhook_url: null,
    ...over,
});

const data = (over: Partial<PaymentsData> = {}): PaymentsData => ({ accounts: [], currency: 'COP', providers: ['mercadopago', 'wompi'], stats: { days: 30, paid: 0, paid_total: '0.00', pending: 0 }, ...over });

let calls: { url: string; method: string; body: unknown }[] = [];
let reply: (method: string, url: string, body: unknown) => [number, unknown] = () => [200, { data: data() }];

beforeEach(() => {
    calls = [];
    reply = () => [200, { data: data() }];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const body: unknown = typeof init?.body === 'string' ? JSON.parse(init.body) : null;
            const method = init?.method ?? 'GET';
            calls.push({ url, method, body });
            const [status, json] = reply(method, url, body);
            return Promise.resolve(new Response(JSON.stringify(json), { status, headers: { 'Content-Type': 'application/json' } }));
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function show(node: ReactNode, abilities = ['viewWorkspace', 'manageWorkspace']) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace: workspace(abilities), me }}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('lógica de cobros', () => {
    it('el monto como lo escribe la gente: miles con punto o coma, decimales y nada que no sea un monto', () => {
        expect(parseAmount('150.000')).toBe(150000);
        expect(parseAmount('150000')).toBe(150000);
        expect(parseAmount('$ 1.250.000')).toBe(1250000);
        expect(parseAmount('1.250.000,50')).toBe(1250000.5);
        expect(parseAmount('1,250,000.50')).toBe(1250000.5);
        expect(parseAmount('99.90')).toBe(99.9);
        expect(parseAmount('99,9')).toBe(99.9);
        expect(parseAmount('12,345')).toBe(12345);
        for (const bad of ['', '0', '-5', 'cien', '1.2.3', '1e5']) expect(parseAmount(bad)).toBeNull();
    });

    it('qué falta: el concepto (hasta 120) y un monto mayor que cero', () => {
        expect(chargeProblem('', '100')).toBe('concept');
        expect(chargeProblem('x'.repeat(121), '100')).toBe('concept');
        expect(chargeProblem('Consulta', 'abc')).toBe('amount');
        expect(chargeProblem('Consulta', '80.000')).toBeNull();
    });

    it('la tarjeta de Conexiones: sin conectar, llaves que fallan, prueba o lista con las pasarelas', () => {
        expect(paymentsStatus(undefined)).toBeUndefined();
        expect(paymentsStatus(data())).toEqual({ tone: 'off', label: 'paymentsOff' });
        expect(paymentsStatus(data({ accounts: [account({ status: 'error' })] }))).toEqual({ tone: 'attention', label: 'paymentsError' });
        expect(paymentsStatus(data({ accounts: [account({ mode: 'test' })] }))?.label).toBe('paymentsTest');
        const both = paymentsStatus(data({ accounts: [account(), account({ id: 'pya_2', provider: 'wompi', provider_label: 'Wompi', is_default: false })] }));
        expect(both).toEqual({ tone: 'on', label: 'paymentsOn', detail: 'Mercado Pago · Wompi' });
    });

    it('el enlace que se creó pero no salió por el chat viene en el error; los demás errores no traen enlace', () => {
        const unsent = new ApiError(409, 'conflict', 'fuera de horario', {}, { message: 'fuera de horario', link: link() });
        expect(unsentLink(unsent)?.id).toBe(link().id);
        expect(unsentLink(new ApiError(422, 'validation', 'x', { amount: 'malo' }, { message: 'x', errors: { amount: ['malo'] } }))).toBeNull();
        expect(unsentLink(new Error('red'))).toBeNull();
    });

    it('lo cobrado de la persona y el color de cada estado', () => {
        const links = [link({ status: 'paid', paid_amount: '150000.00' }), link({ status: 'paid', amount: '50000.00', paid_amount: null }), link(), link({ status: 'expired' })];
        expect(chargeTotals(links)).toEqual({ paid: 200000, pending: 1 });
        expect([linkTone('paid'), linkTone('pending'), linkTone('expired'), linkTone('cancelled'), linkTone('refunded')]).toEqual(['success', 'warning', 'secondary', 'secondary', 'secondary']);
        // Un pago devuelto ya no suma a lo cobrado (0.69.9).
        expect(chargeTotals([...links, link({ status: 'refunded', paid_amount: '90000.00' })])).toEqual({ paid: 200000, pending: 1 });
    });

    it('después de cobrar se vuelve a pedir lo mismo que guardan la bandeja, el lead y «Cobros»', () => {
        expect(refreshKeys('ws_1', { kind: 'chat', id: 'cnv_1' })).toEqual([chargesKey('ws_1'), inboxKeys.panel('ws_1', 'cnv_1'), inboxKeys.detail('ws_1', 'cnv_1')]);
        expect(refreshKeys('ws_1', { kind: 'lead', id: 'ld_1' })).toEqual([chargesKey('ws_1'), leadKeys.detail('ws_1', 'ld_1')]);
        expect(refreshKeys('ws_1', { kind: 'contact', id: 'ct_1' })).toEqual([chargesKey('ws_1'), ['ws', 'ws_1', 'payments', 'contact', 'ct_1']]);
    });

    it('un pago anotado en un lead vuelve a pedir los leads, lo que va al lado del chat, los destacados y «Cobros» (0.85.0)', () => {
        const keys = salesKeys('ws_1');
        const covered = (key: readonly unknown[]) => keys.some((k) => k.every((part, i) => part === key[i]));
        for (const key of [
            chargesKey('ws_1'),
            leadKeys.all('ws_1'),
            leadKeys.detail('ws_1', 'ld_1'),
            inboxKeys.panel('ws_1', 'cnv_1'),
            highlightKeys.highlights('ws_1', { kind: 'contact', id: 'ct_1' }),
            ...refreshKeys('ws_1', { kind: 'contact', id: 'ct_1' }),
            quoteKeys.contact('ws_1', 'ct_1'),
            quoteKeys.lists('ws_1'),
        ]) {
            expect(covered(key), key.join('/')).toBe(true);
        }
        // Las conversaciones abiertas no se vuelven a bajar por esto.
        expect(covered(inboxKeys.detail('ws_1', 'cnv_1'))).toBe(false);
    });

    it('Conexiones: «Cobros» va junto a las conversaciones y se abre con ?tarjeta=cobros', () => {
        expect(GROUPS.map((g) => g.key).slice(0, 2)).toEqual(['conversations', 'payments']);
        expect(cardFromParam('cobros')).toBe('payments');
        expect(cardFromParam('wompi')).toBe('payments');
    });
});

describe('la historia del chat', () => {
    const event = (data: ChatEvent['data']): ChatEvent => ({ id: 1, kind: 'payment_link', at: '2026-12-15T21:00:00Z', actor: { kind: 'contact', name: null }, data });

    it('dice qué pagó, con qué pasarela y por qué medio', () => {
        const line = eventLine(event({ status: 'paid', kind: 'payment', amount: '150000.00', currency: 'COP', concept: 'Consulta', provider: 'Mercado Pago', method: 'PSE' }));
        expect(line?.key).toBe('inbox.timeline.charge.paidWith');
        expect(line?.values).toMatchObject({ concept: 'Consulta', provider: 'Mercado Pago', method: 'PSE' });
        expect(line?.values.amount).toMatch(/150\.000/);
        expect(eventLine(event({ status: 'paid', kind: 'deposit', amount: '50000', currency: 'COP', concept: 'Reserva', provider: 'Wompi' }))?.key).toBe('inbox.timeline.charge.deposit');
        expect(eventLine(event({ status: 'pending', amount: '1' }))).toBeNull();
        // El anticipo y el saldo de una cita (0.82.0) no repiten la palabra.
        const rest = eventLine(event({ status: 'paid', kind: 'balance', amount: '56000.00', currency: 'COP', concept: 'Saldo · Clase por horas', provider: 'Wompi', method: 'PSE' }));
        expect(rest).toMatchObject({ key: 'inbox.timeline.charge.balanceWith', values: { concept: 'Clase por horas', method: 'PSE' } });
        expect(eventLine(event({ status: 'paid', kind: 'deposit', amount: '24000', currency: 'COP', concept: 'Anticipo · Clase por horas', provider: 'Wompi' }))?.values.concept).toBe('Clase por horas');
    });

    it('dice cuando la pasarela devolvió el pago (0.69.9)', () => {
        const short = eventLine(event({ status: 'short', kind: 'payment', amount: '100000.00', expected: '150000.00', currency: 'COP', concept: 'Consulta', provider: 'Wompi' }));
        expect(short?.key).toBe('inbox.timeline.charge.short');
        expect(short?.values.amount).toContain('100.000');
        expect(short?.values.expected).toContain('150.000');
        const line = eventLine(event({ status: 'refunded', kind: 'payment', amount: '150000.00', currency: 'COP', concept: 'Consulta', provider: 'Wompi' }));
        expect(line?.key).toBe('inbox.timeline.charge.refunded');
        expect(line?.values).toMatchObject({ concept: 'Consulta', provider: 'Wompi' });
        expect(line?.values.amount).toMatch(/150\.000/);
    });

    it('si devolvieron solo una parte dice cuánto queda (0.84.0)', () => {
        const line = eventLine(event({ status: 'refunded', kind: 'payment', amount: '50000.00', left: '100000.00', currency: 'COP', concept: 'Consulta', provider: 'Mercado Pago' }));
        expect(line?.key).toBe('inbox.timeline.charge.refundedPart');
        expect(line?.values.amount).toMatch(/^\$50\.000/);
        expect(line?.values.left).toMatch(/^\$100\.000/);
        // Lo que se pagó en persona (0.85.0) se lee «en el negocio».
        const here = eventLine(event({ status: 'refunded', kind: 'balance', amount: '4000.00', left: '16000.00', currency: 'COP', concept: 'Saldo · Clase por horas', provider: 'el negocio' }));
        expect(i18n.t(here?.key ?? '', here?.values ?? {})).toBe('Se devolvieron $4.000 de Saldo · Clase por horas en el negocio: quedan cobrados $16.000');
    });
});

describe('«Cobros» en el perfil', () => {
    const charges = (over: Partial<Charges> = {}): Charges => ({ ready: true, provider: 'Mercado Pago', currency: 'COP', links: [], ...over });

    it('no aparece sin pasarela ni enlaces; con enlaces viejos y sin pasarela lleva a Conexiones', () => {
        show(<ChargesCard source={{ kind: 'chat', id: 'cnv_1' }} charges={charges({ ready: false, provider: null })} />);
        expect(screen.queryByTestId('charges-card')).toBeNull();
        cleanup();

        show(<ChargesCard source={{ kind: 'chat', id: 'cnv_1' }} charges={charges({ ready: false, provider: null, links: [link({ status: 'paid', paid_amount: '150000.00', paid_at: '2026-12-15T16:00:00-05:00' })] })} />);
        expect(screen.getByText(/No hay Mercado Pago ni Wompi conectados/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Conectar' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=cobros');
        expect(screen.queryByRole('button', { name: 'Cobrar' })).toBeNull();
    });

    it('lo pendiente se copia o se anula; lo pagado dice el medio', async () => {
        const user = userEvent.setup();
        reply = (method) => [200, method === 'POST' ? { link: link({ status: 'cancelled', url: null }), links: [] } : {}];
        show(
            <ChargesCard
                source={{ kind: 'chat', id: 'cnv_1' }}
                charges={charges({ links: [link(), link({ id: 'pyl_2', status: 'paid', paid_amount: '80000.00', payment_method: 'Nequi', paid_at: '2026-12-14T10:00:00-05:00', url: null })] })}
            />,
        );
        expect(screen.getByText(/Pagó .*80\.000 con Nequi/)).toBeTruthy();
        expect(screen.getAllByText('Pendiente')).toHaveLength(1);
        cleanup();
        show(
            <ChargesCard
                source={{ kind: 'chat', id: 'cnv_1' }}
                charges={charges({ links: [link({ id: 'pyl_3', kind: 'balance', provider: 'manual', provider_label: 'En el negocio', concept: 'Saldo · Clase por horas', status: 'paid', paid_amount: '56000.00', payment_method: 'efectivo', paid_at: '2026-12-14T10:00:00-05:00', url: null })] })}
            />,
        );
        expect(screen.getByText('Saldo · Clase por horas')).toBeTruthy();
        expect(screen.getByText(/· Pagado en el negocio$/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Anular' })).toBeNull();
        cleanup();
        show(<ChargesCard source={{ kind: 'chat', id: 'cnv_1' }} charges={charges({ links: [link()] })} />);
        await user.click(screen.getByRole('button', { name: 'Anular' }));
        // Anular deja sin servir un enlace que la persona ya tiene: se pregunta antes y sin el «sí» no se manda nada (0.84.0).
        const ask = await screen.findByRole('alertdialog');
        expect(within(ask).getByText('¿Anular este cobro?')).toBeTruthy();
        expect(within(ask).getByText(`Ya no se podrá pagar «${link().concept}» con este enlace.`)).toBeTruthy();
        expect(calls.some((c) => c.url.endsWith('/cancel'))).toBe(false);
        await user.click(within(ask).getByRole('button', { name: 'Anular' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.url.endsWith(`/payments/links/${link().id}/cancel`))).toBe(true));
    });

    it('si lo pagan mientras se anula, gana el pago y no se dice «anulado» (0.84.0)', async () => {
        const user = userEvent.setup();
        reply = (method) => [200, method === 'POST' ? { link: link({ status: 'paid', url: null }), links: [] } : {}];
        show(<ChargesCard source={{ kind: 'chat', id: 'cnv_1' }} charges={charges({ links: [link()] })} />);
        await user.click(screen.getByRole('button', { name: 'Anular' }));
        await user.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Anular' }));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('Lo acaban de pagar: no se anuló'));
    });

    it('si el cobro guarda la hora de una cita, al anular se dice que esa hora queda libre (0.84.0)', async () => {
        const user = userEvent.setup();
        show(<ChargesCard source={{ kind: 'chat', id: 'cnv_1' }} charges={charges({ links: [link({ holds_slot: true })] })} />);
        await user.click(screen.getByRole('button', { name: 'Anular' }));
        expect(within(await screen.findByRole('alertdialog')).getByText(/la hora que tenía apartada queda libre/)).toBeTruthy();
    });

    it('las horas van con la hora del negocio, no con la del computador de quien mira (0.84.0)', () => {
        // 03:30 en UTC del 15 = 10:30 p. m. del 14 en Bogotá, la zona del negocio de la prueba.
        show(<ChargesCard source={{ kind: 'chat', id: 'cnv_1' }} charges={charges({ links: [link({ status: 'paid', paid_amount: '80000.00', payment_method: 'Nequi', paid_at: '2026-12-15T03:30:00Z', url: null })] })} />);
        expect(screen.getByText(/Pagó .*con Nequi.*14 de dic/)).toBeTruthy();
    });

    it('si le devolvieron una parte, dice lo que pagó, lo que se le devolvió y lo que queda', () => {
        show(<ChargesCard source={{ kind: 'chat', id: 'cnv_1' }} charges={charges({ links: [link({ amount: '60000.00', status: 'paid', paid_amount: '15000.00', refunded_amount: '45000.00', payment_method: 'PSE', paid_at: '2026-12-15T03:30:00Z', url: null })] })} />);
        expect(screen.getByText(/^Pagó \$60\.000 con PSE el/)).toBeTruthy();
        expect(screen.getByText('Se le devolvieron $45.000: quedan $15.000.')).toBeTruthy();
        expect(screen.queryByText(/Pagó \$15\.000/)).toBeNull();
    });
});

describe('«Cobrar»', () => {
    it('desde el chat: revisa el concepto y el monto, muestra lo que recibe la persona y lo manda', async () => {
        const user = userEvent.setup();
        const onOpenChange = vi.fn();
        reply = () => [201, { status: 'queued', message_id: 'msg_1', link: link(), links: [link()] }];
        show(<ChargeDialog open onOpenChange={onOpenChange} source={{ kind: 'chat', id: 'cnv_1' }} provider="Mercado Pago" currency="COP" hasChat />);
        expect(screen.getByText(/Crea un enlace de Mercado Pago/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Crear y mandar' }));
        expect(screen.getByText('Escribe qué cobras (hasta 120 letras).')).toBeTruthy();
        expect(calls).toHaveLength(0);

        await user.type(screen.getByLabelText('Concepto'), 'Consulta de valoración');
        await user.type(screen.getByLabelText('Monto (COP)'), '150.000');
        expect(screen.getByTestId('charge-preview').textContent).toMatch(/pagar .*150\.000/);
        await user.click(screen.getByRole('button', { name: 'Crear y mandar' }));
        await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false));
        const sent = calls.find((c) => c.method === 'POST');
        expect(sent?.url).toMatch(/\/api\/w\/ws_1\/inbox\/conversations\/cnv_1\/payment-links$/);
        expect(sent?.body).toMatchObject({ kind: 'payment', concept: 'Consulta de valoración', amount: 150000, hours: 72, send: true });
        expect((sent?.body as { client_id: string }).client_id).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('si no pudo salir por el chat, el enlace queda para copiarlo con el motivo', async () => {
        const user = userEvent.setup();
        reply = () => [409, { message: 'Por la hora legal del contacto, el mensaje no se puede enviar ahora.', link: link(), links: [link()] }];
        show(<ChargeDialog open onOpenChange={() => undefined} source={{ kind: 'chat', id: 'cnv_1' }} provider="Mercado Pago" currency="COP" hasChat />);
        await user.type(screen.getByLabelText('Concepto'), 'Consulta');
        await user.type(screen.getByLabelText('Monto (COP)'), '80000');
        await user.click(screen.getByRole('button', { name: 'Crear y mandar' }));
        expect(await screen.findByTestId('charge-created')).toBeTruthy();
        expect(screen.getByText(/hora legal del contacto/)).toBeTruthy();
        expect(screen.getByLabelText<HTMLInputElement>('Enlace de pago').value).toBe(link().url);
    });

    it('desde el lead sin chat: solo crea el enlace y lo deja para copiar', async () => {
        const user = userEvent.setup();
        reply = () => [201, { link: link({ kind: 'deposit' }), links: [link({ kind: 'deposit' })] }];
        show(<ChargeDialog open onOpenChange={() => undefined} source={{ kind: 'lead', id: 'ld_1' }} provider="Wompi" currency="COP" hasChat={false} />);
        expect(screen.queryByLabelText('Mandarlo por el chat')).toBeNull();
        await user.click(screen.getByRole('radio', { name: 'Anticipo' }));
        await user.type(screen.getByLabelText('Concepto'), 'Reserva del tratamiento');
        await user.type(screen.getByLabelText('Monto (COP)'), '50.000');
        await user.selectOptions(screen.getByLabelText('El enlace vence en'), '168');
        await user.click(screen.getByRole('button', { name: 'Crear enlace' }));
        expect(await screen.findByText('El enlace quedó creado. Cópialo y mándalo por donde quieras.')).toBeTruthy();
        const sent = calls.find((c) => c.method === 'POST');
        expect(sent?.url).toMatch(/\/leads\/ld_1\/payment-links$/);
        expect(sent?.body).toEqual({ kind: 'deposit', concept: 'Reserva del tratamiento', amount: 50000, hours: 168, send: false, client_id: expect.any(String) as string });
    });

    it('el enlace creado se comparte con lo que ofrece el celular o, si no hay, por WhatsApp (0.84.0)', async () => {
        const user = userEvent.setup();
        reply = () => [201, { link: link({ kind: 'deposit', concept: 'Tratamiento' }), links: [link()] }];
        const create = async () => {
            show(<ChargeDialog open onOpenChange={() => undefined} source={{ kind: 'lead', id: 'ld_1' }} provider="Wompi" currency="COP" hasChat={false} />);
            await user.type(screen.getByLabelText('Concepto'), 'Tratamiento');
            await user.type(screen.getByLabelText('Monto (COP)'), '150.000');
            await user.click(screen.getByRole('button', { name: 'Crear enlace' }));
            await screen.findByTestId('charge-created');
        };
        const url = link().url ?? '';
        await create();
        const text = 'Tratamiento: $150.000. Puedes pagarlo aquí:';
        expect(screen.getByRole('link', { name: 'Compartir' }).getAttribute('href')).toBe(`https://wa.me/?text=${encodeURIComponent(`${text} ${url}`)}`);
        cleanup();

        const share = vi.fn(() => Promise.reject(new DOMException('cancelado', 'AbortError')));
        Object.defineProperty(navigator, 'share', { value: share, configurable: true });
        await create();
        await user.click(screen.getByRole('button', { name: 'Compartir' }));
        expect(share).toHaveBeenCalledWith({ text, url });
        Reflect.deleteProperty(navigator, 'share');
    });

    it('si la respuesta no llegó, tocar otra vez es el mismo cobro; con otro valor es otro (0.84.0)', async () => {
        const user = userEvent.setup();
        let fails = true;
        reply = (method) => {
            if (fails && method === 'POST') throw new TypeError('Failed to fetch');
            return [201, { link: link(), links: [link()] }];
        };
        show(<ChargeDialog open onOpenChange={() => undefined} source={{ kind: 'lead', id: 'ld_9' }} provider="Wompi" currency="COP" hasChat={false} />);
        await user.type(screen.getByLabelText('Concepto'), 'Logo');
        await user.type(screen.getByLabelText('Monto (COP)'), '90000');
        const create = () => user.click(screen.getByRole('button', { name: 'Crear enlace' }));
        const sent = () => calls.filter((c) => c.method === 'POST').map((c) => (c.body as { client_id: string }).client_id);
        await create();
        await waitFor(() => expect(sent()).toHaveLength(1));
        await user.type(screen.getByLabelText('Monto (COP)'), '0');
        await create();
        await waitFor(() => expect(sent()).toHaveLength(2));
        await user.type(screen.getByLabelText('Monto (COP)'), '{Backspace}');
        fails = false;
        await create();
        expect(await screen.findByTestId('charge-created')).toBeTruthy();
        expect(sent()[1]).not.toBe(sent()[0]);
        expect(sent()[2]).toBe(sent()[0]);
    });
});

describe('la hoja «Cobros» de Conexiones', () => {
    it('sin cuentas: los pasos de Mercado Pago y conectar con solo el Access Token', async () => {
        const user = userEvent.setup();
        reply = (method) => [method === 'POST' ? 201 : 200, { data: data(method === 'POST' ? { accounts: [account()] } : {}) }];
        show(<PaymentsSheet />);
        // 0.81.0: los nombres del panel de hoy y el botón para abrirlo.
        expect(await screen.findByText(/abre «Credenciales» y elige el entorno «Producción»/)).toBeTruthy();
        expect(screen.getByRole('link', { name: /Tus integraciones/ }).getAttribute('href')).toBe(GUIDE_LINKS.mercadopagoApps);
        await user.type(screen.getByLabelText('Access Token'), '  APP_USR-123  ');
        await user.click(screen.getByRole('button', { name: 'Conectar Mercado Pago' }));
        await waitFor(() => expect(calls.find((c) => c.method === 'POST')?.body).toEqual({ provider: 'mercadopago', access_token: 'APP_USR-123' }));
        expect(await screen.findByTestId('payments-account-mercadopago')).toBeTruthy();
    });

    it('las llaves que la pasarela no acepta abren la guía en esa pasarela (0.81.0)', async () => {
        const user = userEvent.setup();
        reply = (method) => (method === 'POST' ? [422, { message: 'x', errors: { access_token: ['Mercado Pago no aceptó el Access Token.'] } }] : [200, { data: data({}) }]);
        const Guided = () => {
            const guide = useGuideHelp('guides.connections.payments');
            return (
                <GuideHelpContext.Provider value={guide.help}>
                    <PaymentsSheet />
                    <ConnectionGuide card="payments" focus={guide.focus} />
                </GuideHelpContext.Provider>
            );
        };
        show(<Guided />);
        await user.type(await screen.findByLabelText('Access Token'), 'APP_USR-123');
        expect(screen.queryByRole('button', { name: 'Ver cómo se arregla' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Conectar Mercado Pago' }));
        expect(await screen.findByText('Mercado Pago no aceptó el Access Token.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Ver cómo se arregla' }));
        expect(document.querySelector('[data-focused]')?.textContent).toContain('Mercado Pago no acepta el Access Token');
    });

    it('solo ofrece las pasarelas que cobran en la moneda del negocio y, si no hay ninguna, lo dice en lugar del formulario (0.81.0)', async () => {
        reply = () => [200, { data: data({ currency: 'MXN', providers: ['mercadopago'] }) }];
        show(<PaymentsSheet />);
        expect(await screen.findByLabelText('Access Token')).toBeTruthy();
        expect(screen.queryByRole('radio', { name: 'Wompi' })).toBeNull();
        cleanup();
        reply = () => [200, { data: data({ currency: 'USD', providers: [] }) }];
        show(<PaymentsSheet />);
        expect(await screen.findByText('Todavía no se puede cobrar en USD')).toBeTruthy();
        expect(screen.queryByLabelText('Access Token')).toBeNull();
        expect(screen.queryByRole('button', { name: /Conectar/ })).toBeNull();
    });

    it('Mercado Pago: «Cambiar llaves» deja pegar la clave secreta de webhooks y la cuenta dice si los avisos van firmados (0.67.0)', async () => {
        const user = userEvent.setup();
        reply = (method) => [200, { data: data({ accounts: [account({ signed_notices: method === 'POST' })] }) }];
        show(<PaymentsSheet />);
        expect(await screen.findByText(/toca «Cambiar llaves» y pega la clave secreta de webhooks/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Cambiar llaves' }));
        expect(screen.getByText('Cambiar las llaves de Mercado Pago')).toBeTruthy();
        await user.type(screen.getByLabelText('Access Token'), 'APP_USR-123');
        await user.type(screen.getByLabelText('Clave secreta de webhooks (opcional)'), ' clave-secreta-0123456789 ');
        await user.click(screen.getByRole('button', { name: 'Conectar Mercado Pago' }));
        await waitFor(() =>
            expect(calls.find((c) => c.method === 'POST')?.body).toEqual({ provider: 'mercadopago', access_token: 'APP_USR-123', webhook_secret: 'clave-secreta-0123456789' }),
        );
        expect(await screen.findByText('Los avisos de Mercado Pago se revisan con tu clave secreta de webhooks.')).toBeTruthy();
    });

    it('Wompi: tres llaves, el aviso del plugin de la tienda y, conectado, la URL de eventos para pegar', async () => {
        const user = userEvent.setup();
        const wompi = account({ provider: 'wompi', provider_label: 'Wompi', webhook_url: 'https://growth.imagina.cloud/webhooks/pagos/wompi/pya_01JABCDEFGHJKMNPQRSTVWXYZ0' });
        reply = (method) => [method === 'POST' ? 201 : 200, { data: data(method === 'POST' ? { accounts: [wompi] } : {}) }];
        show(<PaymentsSheet />);
        await user.click(await screen.findByRole('radio', { name: 'Wompi' }));
        expect(screen.getByText(/Si tu tienda ya usa Wompi, no cambies nada allá/)).toBeTruthy();
        await user.type(screen.getByLabelText('Llave pública'), 'pub_prod_abc12345');
        await user.type(screen.getByLabelText('Llave privada'), 'prv_prod_abc12345');
        await user.type(screen.getByLabelText('Secreto de eventos'), 'prod_events_abc12345');
        await user.click(screen.getByRole('button', { name: 'Conectar Wompi' }));
        await waitFor(() =>
            expect(calls.find((c) => c.method === 'POST')?.body).toEqual({ provider: 'wompi', public_key: 'pub_prod_abc12345', private_key: 'prv_prod_abc12345', events_secret: 'prod_events_abc12345' }),
        );
        expect((await screen.findByTestId('payments-webhook-url')).textContent).toBe(wompi.webhook_url);
        expect(screen.getByText(/revisamos tus enlaces cada 10 minutos/)).toBeTruthy();
    });

    it('una llave que la pasarela no acepta se dice en su campo', async () => {
        const user = userEvent.setup();
        reply = (method) => (method === 'POST' ? [422, { message: 'Mercado Pago no acepta ese Access Token.', errors: { access_token: ['Mercado Pago no acepta ese Access Token.'] } }] : [200, { data: data() }]);
        show(<PaymentsSheet />);
        await user.type(await screen.findByLabelText('Access Token'), 'APP_USR-malo');
        await user.click(screen.getByRole('button', { name: 'Conectar Mercado Pago' }));
        expect(await screen.findByText('Mercado Pago no acepta ese Access Token.')).toBeTruthy();
    });

    it('conectadas: lo cobrado en 30 días, con cuál cobrar y desconectar; quien no administra solo mira', async () => {
        const user = userEvent.setup();
        const two = data({
            accounts: [account(), account({ id: 'pya_01JBBCDEFGHJKMNPQRSTVWXYZ0', provider: 'wompi', provider_label: 'Wompi', is_default: false, mode: 'test' })],
            stats: { days: 30, paid: 3, paid_total: '430000.00', pending: 2 },
        });
        reply = () => [200, { data: two }];
        show(<PaymentsSheet />);
        expect((await screen.findByTestId('payments-stats')).textContent).toMatch(/Últimos 30 días: 3 pagos por .*430\.000\. 2 enlaces pendientes\./);
        expect(screen.getByText(/Con llaves de prueba los pagos no son reales/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Cobrar con esta' }));
        await waitFor(() => expect(calls.find((c) => c.method === 'PATCH')?.body).toEqual({ is_default: true }));
        expect(screen.queryByRole('button', { name: /Conectar/ })).toBeNull();
        cleanup();

        calls = [];
        show(<PaymentsSheet />, ['viewWorkspace']);
        expect(await screen.findByTestId('payments-stats')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Desconectar' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Cobrar con esta' })).toBeNull();
    });
});
