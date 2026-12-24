import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadTexts } from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { CampaignWizardPage } from '../CampaignWizardPage';
import { messageKeyFrom, wizardParams } from '../message';
import type { CampaignDetail, CampaignOptions, ComplianceCheck, CostEstimate } from '../types';
import { type CouponSplit, needReasons, type NeedReport, type NeedRule, type NeedVerdict, ruleSentence } from './need';
import { NeedReportCard } from './NeedReportCard';
import { NeedWaiting } from './NeedWaiting';

/*
 * El cupón, solo para quien lo necesita (0.94.0): lo que se lee en la revisión, la regla que se cambia con lo que pasaría a la vista, el
 * mensaje sin cupón como una pestaña más, quienes esperan a Meta y lo que dice el informe. Las cifras son del hub: aquí se comprueba que se digan bien.
 */

const now = new Date('2026-11-24T14:00:00Z');
const t = i18n.t.bind(i18n);
const rule: NeedRule = { share: 50, min_orders: 2, days: 180 };
const split: CouponSplit = {
    rule,
    plain: 640,
    coupon: 560,
    people: 1200,
    reasons: { never: 300, leaving: 160, discount: 100, unknown: 0 },
    offer: true,
    saving: 4_800_000,
    on: false,
    currency: 'COP',
    estimated: false,
};

const workspace = { id: 'ws_1', name: 'Tienda', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', country: 'CO', abilities: ['viewWorkspace', 'manageMarketing'] as Ability[] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;

const compliance: ComplianceCheck = {
    checked_at: '2026-11-24T14:00:00Z',
    checked: 1200,
    estimated: false,
    channel_available: true,
    will_receive: 1200,
    will_send: 1200,
    deferred: [],
    excluded: [],
    excluded_total: 0,
    first_send_at: null,
    last_send_at: null,
    holdout: 0,
    audience: 1200,
    template_issues: [],
    coupon_issues: [],
    message_issues: [],
    coupon_split: split,
};
const cost: CostEstimate = { channel: 'whatsapp', recipients: 1200, by_country: [], total_usd: 15, currency: 'COP', total_local: 60_000, rates_effective_from: '2026-10-01', rates_stale: false, missing_rates: false, note: 'Lo cobra Meta.' };

const campaign: CampaignDetail = {
    id: 'cmp_1',
    name: 'Promo de noviembre',
    channel: 'whatsapp',
    status: 'draft',
    send_mode: 'now',
    send_at: null,
    started_at: null,
    finished_at: null,
    holdout_pct: 0,
    is_ab: false,
    winner_variant: null,
    recipients_estimate: 1200,
    cost_estimate_usd: 15,
    created_at: null,
    updated_at: null,
    audience: { all_contacts: true, segments_include: [], segments_exclude: [], rules_include: [], rules_exclude: [] },
    template_id: 'tpl_1',
    variants: [],
    messages: [{ variant: 'A', id: 'tpl_1', owned: true, name: 'Vuelve con 10%', channel: 'whatsapp', updated_at: null }],
    ab_config: null,
    cost_estimate: cost,
    compliance_check: compliance,
    editable: true,
    coupon: { kind: 'percent', amount: '10.00', expires_in_days: 7, minimum_amount: null, prefix: 'CMP' },
    coupon_need: null,
};
/** La misma con el cupón solo para quien lo necesita. */
const shared: Partial<CampaignDetail> = {
    coupon_need: { ...rule, later: false, waiting: null },
    messages: [...(campaign.messages ?? []), { variant: 'plain', id: 'tpl_2', owned: true, name: 'Vuelve con 10% · sin cupón', channel: 'whatsapp', updated_at: null }],
    compliance_check: { ...compliance, coupon_split: { ...split, on: true } },
};

const options = {
    segments: [],
    templates: [],
    active_channels: ['whatsapp'],
    rules: [],
    workspace: { timezone: 'America/Bogota', country: 'CO', currency: 'COP' },
    coupons: { available: true, max_days: 90, prefix_max: 12 },
    wa_rates: { effective_from: null, stale: false, source_url: '' },
} as unknown as CampaignOptions;

const pending = () => new Promise<never>(() => undefined);

function shell(node: React.ReactNode, abilities: Ability[] = workspace.abilities, at = '/') {
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: { ...workspace, abilities }, me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={[at]}>{node}</MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

/** El asistente en un paso, con un hub de mentira. */
function wizard(step: string, over: Partial<CampaignDetail> = {}, abilities?: Ability[]) {
    let saved: CampaignDetail = { ...campaign, ...over };
    const keep = (next: Partial<CampaignDetail>) => {
        saved = { ...saved, ...next };
        return Promise.resolve(saved);
    };
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.endsWith('/campaigns/cmp_1')) return Promise.resolve(saved);
        if (path.endsWith('/campaigns/options')) return Promise.resolve(options);
        return pending();
    });
    const post = vi.spyOn(api, 'post').mockImplementation(() => pending());
    const put = vi.spyOn(api, 'put').mockImplementation(() => keep(shared));
    const remove = vi.spyOn(api, 'delete').mockImplementation(() => keep({ coupon_need: null, compliance_check: { ...compliance } }));
    shell(
        <Routes>
            <Route path="/w/:ws/campanas/:campaignId/editar" element={<CampaignWizardPage />} />
            <Route path="/w/:ws/campanas/:campaignId" element={<p>La campaña</p>} />
        </Routes>,
        abilities,
        `/w/ws_1/campanas/cmp_1/editar?paso=${step}`,
    );
    return { post, put, remove };
}

const clean = (text: string | null | undefined) => (text ?? '').replace(/\s/g, ' ');

beforeAll(async () => {
    await loadTexts(['campaigns', 'campaigns-pace', 'templates']);
});
beforeEach(() => {
    vi.useFakeTimers({ now, toFake: ['Date'] });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('la regla, en palabras', () => {
    it('se lee completa y cambia con cada opción', () => {
        expect(ruleSentence(t, rule)).toBe('Compra sin descuento quien te ha comprado 2 veces o más, pagó sin descuento más de la mitad de las veces y compró en los últimos 6 meses.');
        expect(ruleSentence(t, { share: 100, min_orders: 1, days: 30 })).toBe('Compra sin descuento quien te ha comprado al menos una vez, nunca usó un descuento y compró en los últimos 30 días.');
    });

    it('dice por qué llevan el cupón las demás, sin los motivos en cero', () => {
        expect(needReasons(t, split).map((r) => `${r.label}: ${String(r.count)}`)).toEqual([
            'Nunca te han comprado: 300',
            'Se están yendo: no han comprado en los últimos 6 meses: 160',
            'Compran con descuento la mitad de las veces o más: 100',
        ]);
        expect(needReasons(t, { rule: { ...rule, share: 100 }, reasons: { never: 0, leaving: 0, discount: 2, unknown: 1 } }).map((r) => r.label)).toEqual(['Alguna vez compraron con descuento', 'Todavía no se sabe: tienen pocas compras']);
    });

    it('el mensaje sin cupón tiene su propia dirección, y solo si la campaña lo tiene', () => {
        expect(wizardParams('message', 'plain')).toEqual({ paso: 'message', variante: 'sin-cupon' });
        expect(messageKeyFrom('sin-cupon', { ...campaign, ...shared })).toBe('plain');
        expect(messageKeyFrom('plain', { ...campaign, ...shared })).toBe('plain');
        expect(messageKeyFrom('sin-cupon', campaign)).toBe('A');
    });
});

describe('en la revisión', () => {
    it('dice cuántas compran sin descuento, cuánto se deja de regalar y lo hace con un botón', async () => {
        const { put } = wizard('review');
        expect(await screen.findByRole('heading', { name: '640 de estas 1.200 personas compran sin descuento' })).toBeTruthy();
        expect(clean(screen.getByText(/Con el cupón solo para las otras 560/).textContent)).toContain('dejas de regalar hasta $4.800.000.');
        expect(screen.getByText(/te ha comprado 2 veces o más/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Mandarles el mensaje sin cupón' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/coupon-need', rule));
        // Queda prendido: a cuántas les toca cada uno.
        expect(await screen.findByRole('heading', { name: 'El cupón, solo para quien lo necesita' })).toBeTruthy();
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('Listo: revisa el mensaje sin cupón antes de aprobar');
    });

    it('con pocos datos no hay cifra, y si casi nadie compra sin descuento no aparece', async () => {
        wizard('review', { compliance_check: { ...compliance, coupon_split: { ...split, saving: null } } });
        expect(await screen.findByText(/Todavía no hay compras suficientes para decirte cuánto dejas de regalar/)).toBeTruthy();
        expect(screen.queryByText(/dejas de regalar hasta/)).toBeNull();
        cleanup();
        wizard('review', { compliance_check: { ...compliance, coupon_split: { ...split, plain: 2, coupon: 1198, offer: false, saving: null } } });
        expect(await screen.findByRole('button', { name: 'Aprobar y enviar' })).toBeTruthy();
        expect(screen.queryByText(/sin descuento/)).toBeNull();
    });

    it('prendido, dice a cuántas les toca cada mensaje, por qué, y avisa si el texto todavía habla del descuento', async () => {
        const { remove } = wizard('review', { ...shared, compliance_check: { ...compliance, coupon_split: { ...split, on: true, still_talks: true } } });
        const strip = await screen.findByLabelText('El cupón, solo para quien lo necesita');
        expect(within(strip).getByText('560')).toBeTruthy();
        expect(within(strip).getByText('640')).toBeTruthy();
        expect(screen.getByText('Nunca te han comprado')).toBeTruthy();
        expect(screen.getByText('Solo para 560 personas: las que lo necesitan.')).toBeTruthy();
        expect(screen.getByText('El mensaje sin cupón todavía habla del descuento')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Darles el cupón a todas' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/coupon-need'));
        expect(await screen.findByRole('button', { name: 'Mandarles el mensaje sin cupón' })).toBeTruthy();
    });

    it('la regla se cambia viendo qué pasaría', async () => {
        const { post, put } = wizard('review', shared);
        fireEvent.click(await screen.findByRole('button', { name: 'Cambiar la regla' }));
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByRole('button', { name: 'Guardar la regla' })).toBeDisabled();
        expect(dialog.getByText('Con esta regla, 640 personas reciben el mensaje sin cupón y 560 el que lo lleva.')).toBeTruthy();
        post.mockResolvedValueOnce({ split: { ...split, rule: { ...rule, share: 80 }, plain: 410, coupon: 790, saving: 3_000_000 } });
        fireEvent.change(dialog.getByLabelText('Cuántas de esas veces pagó sin descuento'), { target: { value: '80' } });
        expect(await dialog.findByText('Con esta regla, 410 personas reciben el mensaje sin cupón y 790 el que lo lleva.')).toBeTruthy();
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/coupon-need/preview', { ...rule, share: 80 });
        fireEvent.click(dialog.getByRole('button', { name: 'Guardar la regla' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/coupon-need', { ...rule, share: 80 }));
    });

    it('si solo falta que Meta apruebe el mensaje sin cupón, los del cupón pueden salir ya', async () => {
        const issue = { variant: 'plain', code: 'pending' as const, message: 'Meta la está revisando.', name: 'promo_sin_cupon' };
        const { post } = wizard('review', { ...shared, compliance_check: { ...compliance, template_issues: [issue], coupon_split: { ...split, on: true } } });
        expect(await screen.findByText('Meta está revisando el mensaje sin cupón')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Esperar y enviar todo junto' })).toBeEnabled();
        fireEvent.click(screen.getByRole('button', { name: 'Enviar ya a los del cupón' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/schedule', { plain_later: true }));
    });

    it('si Meta lo rechazó, no se aprueba y dice cuál es', async () => {
        const issue = { variant: 'plain', code: 'rejected' as const, message: 'Meta la rechazó.', name: 'promo_sin_cupon' };
        wizard('review', { ...shared, compliance_check: { ...compliance, template_issues: [issue], coupon_split: { ...split, on: true } } });
        expect(await screen.findByText('Sin cupón:')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Aprobar y enviar' })).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Enviar ya a los del cupón' })).toBeNull();
    });

    it('quien solo mira ve las cifras, sin botones', async () => {
        wizard('review', {}, ['viewWorkspace']);
        expect(await screen.findByRole('heading', { name: '640 de estas 1.200 personas compran sin descuento' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Mandarles el mensaje sin cupón' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Cambiar la regla' })).toBeNull();
    });
});

describe('el mensaje sin cupón', () => {
    it('es una pestaña más de «Tu mensaje», sin el cupón ni la prueba A/B', async () => {
        // Con el mensaje en Plantillas se ve sin abrir el editor.
        const { put } = wizard('message&variante=sin-cupon', { ...shared, messages: (shared.messages ?? []).map((m) => ({ ...m, owned: false })) });
        const tabs = within(await screen.findByRole('radiogroup', { name: 'Mensajes de la campaña' }));
        expect(tabs.getAllByRole('radio').map((tab) => tab.textContent)).toEqual(['Con cupón', 'Sin cupón']);
        expect(tabs.getByRole('radio', { name: 'Sin cupón' })).toHaveAttribute('aria-checked', 'true');
        expect(screen.getByText(/Les llega a quienes compran sin descuento/)).toBeTruthy();
        expect(screen.queryByText('Cupón y opciones')).toBeNull();
        fireEvent.click(tabs.getByRole('radio', { name: 'Con cupón' }));
        expect(await screen.findByText('Cupón y opciones')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();
    });

    it('sin la opción no hay pestañas', async () => {
        wizard('message');
        expect(await screen.findByText('Cupón y opciones')).toBeTruthy();
        expect(screen.queryByRole('radiogroup', { name: 'Mensajes de la campaña' })).toBeNull();
    });
});

describe('quienes esperan a Meta', () => {
    const waiting = { people: 640, blocked: false, message: null, since: '2026-11-24T14:00:00Z', until: '2026-11-27T14:00:00Z' };
    const sending = (over: Partial<Omit<typeof waiting, 'message'> & { message: string | null }> = {}): CampaignDetail => ({ ...campaign, ...shared, status: 'sending', editable: false, coupon_need: { ...rule, later: true, waiting: { ...waiting, ...over } } });

    it('dice cuántas son, hasta cuándo y deja decidir sin salir', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(campaign);
        shell(<NeedWaiting campaign={sending()} />);
        expect(screen.getByText('640 personas esperan el mensaje sin cupón')).toBeTruthy();
        expect(clean(screen.getByText(/Meta lo está revisando/).textContent)).toBe('Meta lo está revisando y les sale apenas lo apruebe. Esperan hasta el viernes, 27 de noviembre a las 9:00 a. m.; después quedan por fuera.');
        expect(screen.queryByRole('button', { name: 'Probar otra vez' })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Mandarles el que lleva cupón' }));
        const dialog = within(await screen.findByRole('alertdialog'));
        expect(dialog.getByText('Las 640 personas que esperan reciben el mismo mensaje que las demás, con su cupón.')).toBeTruthy();
        fireEvent.click(dialog.getByRole('button', { name: 'Mandarles el que lleva cupón' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/coupon-need/waiting', { do: 'coupon' }));
    });

    it('si Meta no lo deja enviar, dice por qué y se puede probar otra vez', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(campaign);
        shell(<NeedWaiting campaign={sending({ blocked: true, message: 'Meta la rechazó: parece una promoción engañosa.' })} />);
        expect(screen.getByText(/parece una promoción engañosa/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Probar otra vez' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/campaigns/cmp_1/coupon-need/waiting', { do: 'retry' }));
    });

    it('no aparece si nadie espera o si ya terminó', () => {
        const { container } = shell(<NeedWaiting campaign={{ ...sending(), status: 'sent' }} />);
        expect(container.textContent).toBe('');
    });
});

describe('el informe', () => {
    const half = (recipients: number, converted: number, revenue: number) => ({ recipients, converted, rate: converted / recipients, revenue_per_recipient: revenue });
    const report = (verdict: NeedVerdict, over: Partial<NeedReport> = {}): NeedReport => ({
        groups: [
            { key: 'plain', treatment: half(576, 60, 21_000), control: half(64, 6, 19_000) },
            { key: 'coupon', treatment: half(504, 70, 18_000), control: half(56, 5, 11_000) },
        ],
        saved: 1_200_000,
        bought: 60,
        given: 900_000,
        verdict,
        lost: null,
        window_days: 7,
        until: '2026-12-01T14:00:00Z',
        complete: true,
        ...over,
    });
    const said = (need: NeedReport) => clean(shell(<NeedReportCard need={need} currency="COP" />).container.textContent);

    it('compara cada grupo con su control y dice si convino', () => {
        const text = said(report('paid_off'));
        expect(text).toContain('Convino: no se nota que compraran menos por no llevar cupón, y dejaste de regalar $1.200.000.');
        expect(text).toContain('Compraron 60 personas sin cupón');
        expect(screen.getAllByText('60 de 576').length).toBeGreaterThan(0);
        expect(screen.getByRole('columnheader', { name: 'Compraron sin el mensaje' })).toBeTruthy();
    });

    it('si les fue peor de lo que se ahorró, lo dice igual de claro', () => {
        expect(said(report('worse', { lost: 3_400_000 }))).toContain('Esta vez no convino: a quienes la recibieron sin cupón la campaña los movió menos. Se vendieron cerca de $3.400.000 de menos y dejaste de regalar $1.200.000.');
    });

    it('sin grupo de control o con pocos casos no saca conclusiones', () => {
        const alone = said(report('no_control', { groups: report('wait').groups.map((g) => ({ ...g, control: null })) }));
        expect(alone).toContain('esta campaña no dejó un grupo de control');
        expect(alone).not.toContain('Compraron sin el mensaje');
        cleanup();
        expect(said(report('few'))).toContain('Son pocas personas o pocas compras');
        cleanup();
        expect(said(report('wait', { complete: false }))).toMatch(/las compras se cuentan hasta el 1 de dic/);
    });
});
