import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { MonthView } from '@/features/calendar/MonthView';
import { CampaignsPage } from '@/features/campaigns/CampaignsPage';
import type { Pace, PaceStatus, PaceView } from '@/features/campaigns/pace/pace';
import { PaceCard } from '@/features/campaigns/pace/PaceCard';
import { ReviewStep } from '@/features/campaigns/ReviewStep';
import type { CampaignDetail, CampaignListRow, CampaignOptions, CampaignSummary, ComplianceCheck, CostEstimate, SendWindow } from '@/features/campaigns/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ApprovalCard } from './ApprovalCard';
import { ApprovalNotice } from './ApprovalNotice';
import { copy, options as askOptions, request } from './testing';
import type { CampaignApproval } from './types';

/* La aprobación dentro de las pantallas de campañas (0.94.0): los botones de la revisión, el aviso, la lista, el calendario y la prueba. */

const workspace = { id: 'ws_1', name: 'Café La Montaña', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing', 'manageWorkspace'] as Ability[], business_type: 'store' } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Camila Rojas' }, workspaces: [workspace] } as unknown as Me;
const compliance = { checked_at: '2027-01-04T15:00:00Z', checked: 40, estimated: false, channel_available: true, will_receive: 40, will_send: 40, deferred: [], deferred_total: 0, excluded: [], excluded_total: 0, first_send_at: null, last_send_at: null, holdout: 0, audience: 40 } as unknown as ComplianceCheck;
const cost = { channel: 'email', recipients: 40, by_country: [], total_usd: 0.01, currency: 'COP', total_local: 40, fx: null, rates_effective_from: null, rates_stale: false, missing_rates: false, note: null } as unknown as CostEstimate;
const approval = (over: Partial<CampaignApproval> = {}): CampaignApproval => ({ id: 'aqi_1', request: 'apq_1', status: 'waiting', who: 'Laura', channel: 'email', on_approve: 'send', asked_at: '2027-01-04T15:00:00Z', due_at: '2027-01-07T15:00:00Z', answered_at: null, comment: null, message: 'Falta que Laura la apruebe.', outcome: null, outcome_note: null, ...over });
const campaign = (over: Partial<CampaignDetail> = {}): CampaignDetail =>
    ({
        id: 'cmp_1', name: 'Rebajas de enero', channel: 'email', status: 'draft', send_mode: 'scheduled', send_at: '2027-01-07T15:00:00Z', started_at: null, finished_at: null, holdout_pct: 0, is_ab: false, winner_variant: null, recipients_estimate: 40, cost_estimate_usd: 0.01, created_at: null, updated_at: null,
        audience: { all_contacts: true, segments_include: [], segments_exclude: [], rules_include: [], rules_exclude: [] }, template_id: 'tpl_1', variants: [], messages: [{ variant: 'A', id: 'tpl_1', owned: true, name: 'Rebajas', channel: 'email', updated_at: null }], ab_config: null, cost_estimate: cost, compliance_check: compliance, editable: true, coupon: null, approval: null, approval_need: null, ...over,
    }) as CampaignDetail;
const campaignOptions = { segments: [], templates: [], active_channels: ['email'], rules: [], workspace: { timezone: 'America/Bogota', country: 'CO', currency: 'COP' }, coupons: { available: false, max_days: 90, prefix_max: 12 }, wa_rates: { effective_from: null, stale: false, source_url: '' } } as unknown as CampaignOptions;
const sendWindow = { country: 'CO', timezone: 'America/Bogota', requested_at: '2027-01-07T15:00:00Z', sends_at: '2027-01-07T15:00:00Z', moved: false, reason: null, requested_window: null, skipped: [], holiday: null, per_contact: false, windows: {} } as unknown as SendWindow;

let answers: (path: string) => unknown = () => undefined;
let post: MockInstance<typeof api.post>;

function open(element: ReactNode, at = '/') {
    const router = createMemoryRouter([{ path: '*', element }], { initialEntries: [at] });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <TooltipProvider>
                    <RouterProvider router={router} />
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}
const review = (over: Partial<CampaignDetail> = {}, at = '/') => open(<ReviewStep campaign={campaign(over)} options={campaignOptions} canManage onEdit={vi.fn()} />, at);
const button = (name: string | RegExp) => screen.queryByRole<HTMLButtonElement>('button', { name });

beforeAll(async () => {
    await loadTexts(['approvals', 'campaigns', 'campaigns-pace', 'templates', 'copilot', 'ui']);
});
beforeEach(() => {
    answers = () => undefined;
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const answer = answers(path) ?? (path.includes('/send-window') ? sendWindow : path.includes('/approvals/options') ? askOptions() : undefined);
        return answer === undefined ? new Promise<never>(() => undefined) : Promise.resolve(answer);
    });
    post = vi.spyOn(api, 'post');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('los botones de la revisión', () => {
    it('sin la regla se programa como siempre, y pedir la aprobación es otra opción', async () => {
        review();
        expect(await screen.findByRole('button', { name: 'Aprobar y programar' })).toBeTruthy();
        expect(button('Pedir aprobación')).toBeTruthy();
    });

    it('si la necesita, pedirla es lo que sigue y no se ofrece programar', async () => {
        review({ approval_need: 'ask' });
        expect(await screen.findByRole('button', { name: 'Pedir aprobación' })).toBeTruthy();
        expect(button(/programar/i)).toBeNull();
    });

    it('esperando respuesta no hay cómo programarla; aprobada, se programa; si cambió, se pide otra vez', async () => {
        review({ approval: approval(), approval_need: 'ask' });
        await screen.findByRole('button', { name: 'Revisar de nuevo' });
        expect(button(/aprobación/i)).toBeNull();
        expect(button(/programar/i)).toBeNull();
        cleanup();
        review({ approval: approval({ status: 'approved' }) });
        expect(await screen.findByRole('button', { name: 'Programar' })).toBeTruthy();
        cleanup();
        review({ approval: approval({ status: 'outdated' }), approval_need: 'ask' });
        expect(await screen.findByRole('button', { name: 'Pedirla otra vez' })).toBeTruthy();
    });

    it('quien aprueba en el negocio la programa ahí mismo y sabe que con eso queda aprobada', async () => {
        review({ approval_need: 'sign' });
        expect(await screen.findByRole('button', { name: 'Aprobar y programar' })).toBeTruthy();
        expect(screen.getByText(/Al programarla queda aprobada por ti\./)).toBeTruthy();
    });

    it('un enlace con «pedir» abre la ventana, y al pedirla la ventana no se cierra con el cambio de estado', async () => {
        const user = userEvent.setup();
        post.mockResolvedValue(request());
        const router = review({ approval_need: 'ask' }, '/?paso=review&pedir=1');
        const dialog = within(await screen.findByRole('dialog'));
        await user.click(await dialog.findByRole('button', { name: 'Pedir aprobación' }));
        await user.click(await screen.findByRole('button', { name: 'Listo' }));
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(router.state.location.search).toBe('?paso=review');
    });
});

describe('el ritmo de una que ya se aprobó', () => {
    const pace: Pace = { size: 50, every: 10, hours: 'legal', pause_at: 30, resume_at: 20 };
    const paced = (over: Partial<CampaignDetail>) => {
        const status = { state: 'not_started', next_at: null, chats: 0, waiting: null, ignoring: false, batch: null, pauses: { count: 0, last: null }, left_out: 0, forecast: null } as PaceStatus;
        answers = (path) => (path.endsWith('/pace') ? ({ pace, status, proposal: { pace, basis: { campaigns: 0, sent: 0, replied: 0, reply_rate: null, per_hour: null, hours: 0, to_people: null, chats_per_hour: null }, forecast: null }, chats: 0, team_hours: null } satisfies PaceView) : undefined);
        post.mockResolvedValue({ forecast: null });
        open(<PaceCard campaign={campaign({ status: 'scheduled', pace, approval: approval({ status: 'approved' }), ...over })} progress={null} />);
    };

    it('avisa antes de cambiarlo que hay que pedirla otra vez, y al guardarlo no dice que la campaña sigue', async () => {
        const user = userEvent.setup();
        useToasts.setState({ toasts: [] });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ campaign: campaign({ pace, approval: approval({ status: 'outdated' }) }), status: null });
        paced({});
        await user.click(await screen.findByRole('button', { name: 'Cambiar el ritmo' }));
        expect(within(screen.getByRole('dialog')).getByText(/^Laura ya la aprobó\. Si cambias cuántas personas por tanda, cada cuánto o el horario, vuelve a borrador/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Guardar el ritmo' }));
        await waitFor(() => expect(patch).toHaveBeenCalled());
        await waitFor(() => expect(useToasts.getState().toasts.map((toast) => toast.title)).toEqual(['La campaña volvió a borrador: pide la aprobación otra vez']));
    });

    it('cuando ya va saliendo, el ritmo lo lleva el equipo: no hay aviso', async () => {
        const user = userEvent.setup();
        paced({ status: 'sending', started_at: '2027-01-07T15:00:00Z' });
        await user.click(await screen.findByRole('button', { name: 'Cambiar el ritmo' }));
        expect(screen.getByRole('dialog')).toBeTruthy();
        expect(screen.queryByText(/ya la aprobó/)).toBeNull();
    });
});

describe('el aviso', () => {
    const notice = (over: Partial<CampaignDetail>, step?: 'message' | 'review' | 'schedule') => open(<ApprovalNotice campaign={campaign(over)} canManage {...(step ? { step } : {})} />);

    it('esperando: hasta cuándo puede responder, qué pasa después, y anular con lo que eso significa', async () => {
        const user = userEvent.setup();
        notice({ approval: approval(), approval_need: 'ask' }, 'review');
        expect(screen.getByText('Esperando que Laura la apruebe')).toBeTruthy();
        expect(screen.getByText(/Puede responder hasta el jueves, 7 de enero a las 10:00/)).toBeTruthy();
        expect(screen.getByText('Apenas la apruebe queda programada.')).toBeTruthy();
        post.mockResolvedValue({ ok: true });
        await user.click(screen.getByRole('button', { name: 'Más opciones de la aprobación' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anular el pedido' }));
        const dialog = within(await screen.findByRole('alertdialog'));
        expect(dialog.getByText(/Laura ya no puede ver ni aprobar esta campaña/)).toBeTruthy();
        await user.click(dialog.getByRole('button', { name: 'Anular el pedido' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/approvals/apq_1/cancel', { campaign: 'cmp_1' });
    });

    it('volver a mandar deja el correo otra vez y el enlace para copiar', async () => {
        const user = userEvent.setup();
        answers = (path) => (path.endsWith('/approvals/apq_1') ? request() : undefined);
        post.mockResolvedValue(request());
        notice({ approval: approval(), approval_need: 'ask' });
        await user.click(screen.getByRole('button', { name: 'Volver a mandar' }));
        expect(await screen.findByRole('button', { name: /Copiar enlace/ })).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Mandarle el correo otra vez' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/approvals/apq_1/resend');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('al cambiar el mensaje de una aprobada avisa antes que hay que pedirla otra vez', () => {
        notice({ approval: approval({ status: 'approved', answered_at: '2027-01-05T15:00:00Z' }) }, 'message');
        expect(screen.getByText('Laura ya la aprobó. Si cambias el mensaje, a quién va o cuándo sale, hay que pedirla otra vez.')).toBeTruthy();
    });

    it('un cambio pedido se lee completo donde se arregla', () => {
        notice({ approval: approval({ status: 'changes', comment: 'Que diga 20 %' }), approval_need: 'ask' }, 'message');
        expect(screen.getByText('«Que diga 20 %»')).toBeTruthy();
    });

    it('sin respuesta: lo dice con el nombre y lleva a poner otra fecha', () => {
        notice({ approval: approval({ status: 'expired' }), approval_need: 'ask' });
        expect(screen.getByText('No salió: Laura no alcanzó a aprobarla')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Elegir otra fecha' }).getAttribute('href')).toBe('/w/ws_1/campanas/cmp_1/editar?paso=schedule');
    });

    it('la regla del negocio dice a quién pedírsela; una campaña ya programada no lleva aviso', () => {
        notice({ approval_need: 'ask', approval_why: 'En este negocio toda campaña necesita aprobación antes de salir. Pídesela a Camila Rojas.' }, 'review');
        expect(screen.getByText(/Pídesela a Camila Rojas/)).toBeTruthy();
        cleanup();
        notice({ status: 'scheduled', approval: approval({ status: 'approved', answered_at: '2027-01-05T15:00:00Z' }) });
        expect(screen.queryByText(/aprob/i)).toBeNull();
    });

    it('a quien se la pidieron le deja verla y responder', () => {
        notice({ approval: approval({ channel: 'app' }), approval_need: 'sign' }, 'review');
        expect(screen.getByRole('link', { name: 'Verla y responder' }).getAttribute('href')).toBe('/w/ws_1/aprobar/apq_1');
    });
});

describe('la lista y el calendario', () => {
    const row = (over: Partial<CampaignListRow> = {}) => ({ ...campaign(), recipients: null, sent: null, money: null, delivery: null, progress: null, audience: { all: true, segments: [], more: 0, excluded: 0 }, message: null, ...over }) as unknown as CampaignListRow;
    const list = (rows: CampaignListRow[]) => ({
        data: rows,
        meta: { total: rows.length, page: 1, per_page: 20, counts: { all: rows.length, active: 0, draft: rows.length, sent: 0, cancelled: 0, archived: 0 }, channels: ['email'], currency: 'COP', window_days: 5, month: { from: '', to: '', revenue: '0.00', orders: 0, replied: 0, chat_sales: { revenue: '0.00', orders: 0 } }, previous: null, sent: { month: 0, previous: 0 } },
    });

    it('la lista dice quién falta por aprobarla', async () => {
        answers = (path) => (path.includes('/calendar') ? { country: 'CO', data: [], holidays: [], sending: { channel: 'whatsapp', notice: null } } : path.includes('/campaigns?') || path.endsWith('/campaigns') ? list([row({ approval: approval() })]) : undefined);
        open(<CampaignsPage />, '/w/ws_1/campanas');
        expect(await screen.findByText('Esperando que Laura la apruebe')).toBeTruthy();
    });

    it('el calendario también, junto al nombre de la campaña', () => {
        const summary = campaign({ approval: approval({ status: 'changes' }) }) as unknown as CampaignSummary;
        open(<MonthView month="2027-01" today="2027-01-04" bounds={{ min: '2026-01', max: '2027-12' }} moments={[]} campaigns={[summary]} onMonth={vi.fn()} holidays={[]} />);
        const grid = within(screen.getByTestId('month-grid'));
        expect(grid.getByRole('link', { name: /Rebajas de enero.*Laura pidió un cambio/ })).toBeTruthy();
    });

    it('desde el menú se piden varias de una vez: se eligen por mes, se revisan y las que no se pueden dicen por qué', async () => {
        const user = userEvent.setup();
        const drafts = [campaign(), campaign({ id: 'cmp_2', name: 'Correo del 12', send_at: '2027-01-12T15:00:00Z' }), campaign({ id: 'cmp_3', name: 'Sin mensaje', send_at: '2027-01-20T15:00:00Z' }), campaign({ id: 'cmp_4', name: 'De febrero', send_at: '2027-02-02T15:00:00Z', approval: approval({ who: 'Rosa' }) })];
        answers = (path) => {
            if (path.includes('/calendar')) return { country: 'CO', data: [], holidays: [], sending: { channel: 'whatsapp', notice: null } };
            if (path.includes('basic=1')) return { data: drafts, meta: { total: 4, page: 1, per_page: 100 } };
            if (path.includes('/approvals/options')) {
                const ids = [...path.matchAll(/campaigns\[\]=(cmp_\d)/g)].map((m) => m[1]);
                return askOptions({ campaigns: drafts.filter((d) => ids.includes(d.id)).map((d) => ({ id: d.id, name: d.name, problem: d.id === 'cmp_3' ? 'Escribe el mensaje.' : null, closes_at: d.send_at, dated: true, reminder: true, waits_meta: false })) });
            }
            return path.includes('/campaigns') ? list([row()]) : undefined;
        };
        post.mockImplementation((path: string) => Promise.resolve(path.endsWith('/review') ? { campaign: campaign() } : request({ items: [copy(), copy({ id: 'aqi_2' })] })));
        open(<CampaignsPage />, '/w/ws_1/campanas');
        await user.click(await screen.findByRole('button', { name: 'Más acciones' }));
        await user.click(await screen.findByRole('menuitem', { name: /Pedir la aprobación de varias/ }));
        const dialog = within(await screen.findByRole('dialog'));
        await user.click(await dialog.findByRole('checkbox', { name: 'Las 3 de enero de 2027' }));
        // La que ya espera a alguien no se elige sola, y se ve con quién está.
        expect(dialog.getByRole<HTMLInputElement>('checkbox', { name: /De febrero/ }).checked).toBe(false);
        expect(dialog.getByText('Esperando que Rosa la apruebe')).toBeTruthy();
        await user.click(dialog.getByRole('button', { name: 'Seguir con 3' }));

        expect(await dialog.findByText(/Escribe el mensaje\./)).toBeTruthy();
        await user.click(await dialog.findByRole('button', { name: 'Pedir aprobación' }));
        const asked = post.mock.calls.find(([path]) => path === '/api/w/ws_1/approvals');
        expect(asked?.[1]).toMatchObject({ campaigns: ['cmp_1', 'cmp_2'] });
        // A la que le falta algo ni se la revisa.
        expect(post.mock.calls.filter(([path]) => path.endsWith('/review')).map(([path]) => path)).toEqual(['/api/w/ws_1/campaigns/cmp_1/review', '/api/w/ws_1/campaigns/cmp_2/review']);
        expect(await dialog.findByText('Falta que Laura las apruebe')).toBeTruthy();
    });
});

describe('la prueba, en la ficha', () => {
    it('dice quién la aprobó y cuándo, y abre lo que vio', async () => {
        const user = userEvent.setup();
        answers = (path) => {
            if (path.endsWith('/campaigns/cmp_1/approvals')) {
                return {
                    data: [
                        { id: 'aqi_1', request: 'apq_1', live: true, channel: 'whatsapp', person: 'Laura Gómez', asked_by: 'Camila Rojas', asked_at: '2027-01-04T15:00:00Z', status: 'approved', due_at: null, answered_at: '2027-01-05T21:12:00Z', answered_name: 'Laura Gómez', answered_from: 'Celular · Android · Chrome · red 190.24.x.x', comment: null, outcome: 'scheduled', outcome_note: null, changed: null, closed_at: null },
                        { id: 'aqi_0', request: 'apq_0', live: false, channel: 'whatsapp', person: 'Laura Gómez', asked_by: 'Camila Rojas', asked_at: '2027-01-03T15:00:00Z', status: 'changes', due_at: null, answered_at: '2027-01-03T21:12:00Z', answered_name: 'Laura Gómez', answered_from: null, comment: 'Que diga 20 %', outcome: null, outcome_note: null, changed: null, closed_at: null },
                    ],
                };
            }
            return path.includes('/approvals/copies/') ? { ...copy({ status: 'approved', versions: [{ key: 'A', weight: 1, name: null, message: { kind: 'sms', text: path.endsWith('aqi_0') ? 'El de antes' : 'Lo que vio' } }] }), person: 'Laura Gómez', who: 'Laura', asked_at: null } : undefined;
        };
        open(<ApprovalCard campaign={campaign({ status: 'sent', approval: approval({ status: 'approved', answered_at: '2027-01-05T21:12:00Z' }) })} />);
        expect(screen.getByText(/Laura la aprobó el martes, 5 de enero a las 4:12/)).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Ver lo que aprobó' }));
        const sheet = within(await screen.findByRole('dialog'));
        expect(await sheet.findByText('Celular · Android · Chrome · red 190.24.x.x')).toBeTruthy();
        expect(await sheet.findByText('Lo que vio')).toBeTruthy();
        await user.click(sheet.getByRole('button', { name: /Laura Gómez pidió un cambio/ }));
        expect(await sheet.findByText('El de antes')).toBeTruthy();
        expect(sheet.getByText('«Que diga 20 %»')).toBeTruthy();
    });
});
