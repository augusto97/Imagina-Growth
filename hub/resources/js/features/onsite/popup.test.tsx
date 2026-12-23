import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ContentEditor } from './editors/ContentEditor';
import { CouponEditor } from './editors/OfferEditors';
import { claimOf, claimState, givesCoupon, hasDecline, pluginNotice } from './popup';
import { StatsPanel } from './StatsPanel';
import type { CouponConfig, OnsiteOptions, WidgetContent, WidgetDetail, WidgetDraft, WidgetKind, WidgetStatsDetail, WidgetStatsRow, WidgetVariant } from './types';

/* Popup al nivel de Privy (0.30.0, W3 y W4): «No, gracias», «Recíbelo por WhatsApp» y el aviso del plugin 0.1.10. */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', currency: 'COP', locale: 'es-CO', abilities: ['manageMarketing'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña' }, workspaces: [workspace], require_two_factor: false } as never;

const gift: CouponConfig = { enabled: true, kind: 'percent', amount: '10', expires_in_days: 7, prefix: 'BIENVENIDA', minimum_amount: null };
const noGift: CouponConfig = { ...gift, enabled: false };
const prizes = (withCoupon: boolean): CouponConfig => ({ prizes: [{ key: 'p10', label: '10%', weight: 1, coupon: withCoupon ? { kind: 'percent', amount: '10', expires_in_days: 3, prefix: 'RULETA', minimum_amount: null } : null }] });

function variant(content: Partial<WidgetContent> = {}): WidgetVariant {
    return {
        key: 'a',
        weight: 100,
        design: { position: 'center', layout: 'image_left', theme: { background: '#FFFFFF', text: '#111827', accent: '#4F46E5', accent_text: '#FFFFFF' } },
        content: { title: 'Bienvenido', body: '', fields: [{ key: 'email', required: true, label: 'Correo' }], cta: 'Quiero mi cupón', success: 'Tu cupón es {{codigo}}', footer: '', ...content },
    };
}

function draftWith(content: Partial<WidgetContent>, coupon: CouponConfig = gift): WidgetDraft {
    return { variants: [variant(content)], coupon_config: coupon } as unknown as WidgetDraft;
}

/** El editor con su propio estado, como en la página: los cambios se ven en pantalla. */
function Harness({ kind, initial, hasWhatsapp, onDraft }: { kind: WidgetKind; initial: WidgetDraft; hasWhatsapp?: boolean; onDraft?: (d: WidgetDraft) => void }) {
    const [draft, setDraft] = useState(initial);
    return (
        <ContentEditor
            kind={kind}
            draft={draft}
            variant={0}
            onVariant={() => undefined}
            hasWhatsapp={hasWhatsapp}
            onChange={(d) => {
                setDraft(d);
                onDraft?.(d);
            }}
        />
    );
}

function renderEditor(kind: WidgetKind, initial: WidgetDraft, hasWhatsapp?: boolean) {
    const seen: WidgetDraft[] = [];
    render(
        <MemoryRouter>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <Harness kind={kind} initial={initial} hasWhatsapp={hasWhatsapp} onDraft={(d) => seen.push(d)} />
            </WorkspaceContext.Provider>
        </MemoryRouter>,
    );
    return seen;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica del popup', () => {
    it('«No, gracias» va en los diálogos y no en la barra, el formulario incrustado ni el quiz', () => {
        expect(hasDecline('popup')).toBe(true);
        expect(hasDecline('spin_wheel')).toBe(true);
        expect(hasDecline('teaser')).toBe(true);
        expect(hasDecline('bar')).toBe(false);
        expect(hasDecline('embedded_form')).toBe(false);
        expect(hasDecline('quiz')).toBe(false);
    });

    it('da cupón como el hub: el regalo encendido o un premio con cupón', () => {
        expect(givesCoupon(gift)).toBe(true);
        expect(givesCoupon(noGift)).toBe(false);
        expect(givesCoupon(prizes(true))).toBe(true);
        expect(givesCoupon(prizes(false))).toBe(false);
    });

    it('«Recíbelo por WhatsApp» solo en popup, teaser y ruleta, con cupón y con un WhatsApp conectado', () => {
        expect(claimState('two_step', gift, true)).toBe('hidden');
        expect(claimState('popup', noGift, true)).toBe('no_coupon');
        expect(claimState('spin_wheel', prizes(false), true)).toBe('no_coupon');
        expect(claimState('teaser', gift, false)).toBe('no_whatsapp');
        expect(claimState('teaser', gift, undefined)).toBe('no_whatsapp');
        expect(claimState('popup', gift, true)).toBe('ready');
    });

    it('un widget de antes no lo trae: apagado', () => {
        expect(claimOf(variant().content)).toEqual({ enabled: false, label: '', text: '' });
        expect(claimOf(variant({ whatsapp_claim: { enabled: true, label: 'Pídelo', text: 'Hola' } }).content)).toEqual({ enabled: true, label: 'Pídelo', text: 'Hola' });
    });

    it('avisa del plugin 0.1.10 en los diálogos y del 0.1.9 en lo demás', () => {
        const old = (id: string, v: string) => ({ id, name: `Sitio ${id}`, plugin_version: v });
        const options = {
            store_widgets: { plugin: '0.1.9', old_sites: [old('s1', '0.1.8')] },
            popup_widgets: { plugin: '0.1.10', old_sites: [old('s1', '0.1.8'), old('s2', '0.1.9')] },
        } as unknown as OnsiteOptions;
        expect(pluginNotice('popup', options, null)).toEqual({ popup: true, plugin: '0.1.10', sites: [old('s1', '0.1.8'), old('s2', '0.1.9')] });
        expect(pluginNotice('popup', options, 's2')?.sites).toEqual([old('s2', '0.1.9')]);
        expect(pluginNotice('bar', options, null)).toEqual({ popup: false, plugin: '0.1.9', sites: [old('s1', '0.1.8')] });
        expect(pluginNotice('bar', options, 's2')).toBeNull();
        expect(pluginNotice('popup', undefined, null)).toBeNull();
    });
});

describe('editor del popup', () => {
    it('cambia el texto de «No, gracias» y lo puede dejar vacío', () => {
        const seen = renderEditor('popup', draftWith({ decline: 'No, gracias' }), true);
        const input = screen.getByLabelText('Texto para no aceptar');
        expect(input).toHaveValue('No, gracias');
        fireEvent.change(input, { target: { value: '' } });
        expect(seen.at(-1)?.variants[0]?.content.decline).toBe('');
    });

    it('la barra no tiene «No, gracias» ni «Recíbelo por WhatsApp»', () => {
        renderEditor('bar', draftWith({}), true);
        expect(screen.queryByLabelText('Texto para no aceptar')).toBeNull();
        expect(screen.queryByText('Ofrecer recibirlo por WhatsApp')).toBeNull();
    });

    it('enciende «Recíbelo por WhatsApp» con los textos de fábrica y los deja cambiar', () => {
        const seen = renderEditor('popup', draftWith({}), true);
        fireEvent.click(screen.getByLabelText(/Ofrecer recibirlo por WhatsApp/));
        expect(seen.at(-1)?.variants[0]?.content.whatsapp_claim).toEqual({ enabled: true, label: 'Recíbelo por WhatsApp', text: 'Hola, quiero mi cupón' });
        fireEvent.change(screen.getByLabelText('Texto del botón de WhatsApp'), { target: { value: 'Pídelo por WhatsApp' } });
        expect(seen.at(-1)?.variants[0]?.content.whatsapp_claim?.label).toBe('Pídelo por WhatsApp');
        fireEvent.click(screen.getByLabelText(/Ofrecer recibirlo por WhatsApp/));
        expect(seen.at(-1)?.variants[0]?.content.whatsapp_claim).toEqual({ enabled: false, label: 'Pídelo por WhatsApp', text: 'Hola, quiero mi cupón' });
        expect(screen.queryByLabelText('Texto del botón de WhatsApp')).toBeNull();
    });

    it('la ruleta habla del premio', () => {
        const seen = renderEditor('spin_wheel', draftWith({}, prizes(true)), true);
        fireEvent.click(screen.getByLabelText(/Ofrecer recibirlo por WhatsApp/));
        expect(seen.at(-1)?.variants[0]?.content.whatsapp_claim?.label).toBe('Recibe tu premio por WhatsApp');
    });

    it('sin WhatsApp conectado dice cómo conectarlo', () => {
        renderEditor('popup', draftWith({}), false);
        expect(screen.getByText('Conecta tu WhatsApp para ofrecerlo')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Conectar WhatsApp' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=whatsapp');
        expect(screen.queryByText('Ofrecer recibirlo por WhatsApp')).toBeNull();
    });

    it('sin cupón dice dónde activarlo', () => {
        renderEditor('popup', draftWith({}, noGift), true);
        expect(screen.getByText(/Activa el cupón en la pestaña «Regalo»/)).toBeInTheDocument();
    });
});

describe('resultados del popup', () => {
    const row = (whatsapp: number): WidgetStatsRow => ({
        views: 400,
        visitors: 300,
        submissions: 30,
        new_contacts: 20,
        known_contacts: 10,
        orders: 4,
        buyers: 4,
        revenue: '480000.00',
        submit_rate: 0.1,
        conversion_rate: 0.13,
        whatsapp,
    });
    const detail = (whatsapp: number): WidgetStatsDetail => ({
        range: { from: '2026-11-11', to: '2026-12-10' },
        totals: row(whatsapp),
        variants: [],
        daily: [],
        ab: null,
        currency: 'COP',
        winner: null,
    });

    function renderStats(stats: WidgetStatsDetail, status = 'active') {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/stats') ? stats : { data: [] }));
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const widget = { id: 'wg_1', kind: 'popup', status, variants: [variant()] } as unknown as WidgetDetail;
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <TooltipProvider>
                            <StatsPanel widget={widget} />
                        </TooltipProvider>
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
    }

    it('dice cuántos envíos llegaron por WhatsApp', async () => {
        renderStats(detail(7));
        expect(await screen.findByText('20 contactos nuevos · 7 por WhatsApp')).toBeInTheDocument();
    });

    it('sin envíos por WhatsApp, como antes', async () => {
        renderStats(detail(0));
        expect(await screen.findByText('20 contactos nuevos')).toBeInTheDocument();
    });

    it('los datos capturados siguen con «Ver más» y se exportan con el permiso (0.81.0)', async () => {
        const capture = (id: string, name: string) => ({ contact: { id, name, email: null }, variant: 'a', was_known: false, coupon: null, prize: null, answers: null, captured_at: '2026-12-10T15:00:00Z' });
        const show = (abilities: string[]) => {
            const get = vi.spyOn(api, 'get').mockImplementation((path: string) =>
                Promise.resolve(path.includes('/stats') ? detail(0) : path.includes('cursor=c2') ? { data: [capture('ct_2', 'Marta Díaz')], next_cursor: null } : { data: [capture('ct_1', 'Ana Ruiz')], next_cursor: 'c2' }),
            );
            const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
            render(
                <QueryClientProvider client={client}>
                    <MemoryRouter>
                        <WorkspaceContext.Provider value={{ workspace: { ...workspace, abilities } as Workspace, me }}>
                            <TooltipProvider>
                                <StatsPanel widget={{ id: 'wg_1', kind: 'popup', status: 'active', variants: [variant()] } as unknown as WidgetDetail} />
                            </TooltipProvider>
                        </WorkspaceContext.Provider>
                    </MemoryRouter>
                </QueryClientProvider>,
            );
            return get;
        };
        // La tabla de las tabletas en adelante; en el celular, las mismas personas en filas.
        const people = () => within(screen.getByRole('list', { name: 'Quiénes dejaron sus datos' }));
        show(['viewDashboards', 'exportContacts']);
        expect(await screen.findAllByText('Ana Ruiz')).toHaveLength(2);
        expect(screen.getByRole('link', { name: 'Exportar' })).toHaveAttribute('href', '/api/w/ws_1/onsite/widgets/wg_1/captures/export');
        fireEvent.click(screen.getByRole('button', { name: 'Ver más' }));
        expect(await screen.findAllByText('Marta Díaz')).toHaveLength(2);
        expect(people().getByText('Ana Ruiz')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Ver más' })).toBeNull();
        cleanup();
        show(['viewDashboards']);
        expect(await screen.findAllByText('Ana Ruiz')).toHaveLength(2);
        expect(screen.queryByRole('link', { name: 'Exportar' })).toBeNull();
    });

    it('sin vistas ni envíos dice qué revisar en lugar de cifras en cero (0.61.0)', async () => {
        const zero = { ...detail(0), totals: { ...row(0), views: 0, visitors: 0, submissions: 0, new_contacts: 0, known_contacts: 0, orders: 0, buyers: 0, revenue: '0', submit_rate: null, conversion_rate: null } } as unknown as WidgetStatsDetail;
        renderStats(zero);
        expect(await screen.findByText('Nadie lo ha visto en los últimos 30 días')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Revisar mi sitio' })).toBeInTheDocument();
        expect(screen.queryByText('Quienes dejaron sus datos, por día')).toBeNull();
        cleanup();
        renderStats(zero, 'paused');
        expect(await screen.findByText(/No está activo, así que no se muestra en tu web/)).toBeInTheDocument();
    });
});

describe('cupón solo para la primera compra (0.78.0)', () => {
    it('la casilla sale con el cupón encendido, marcada si el widget la trae, y guarda el cambio', () => {
        const seen: CouponConfig[] = [];
        const editor = (coupon: CouponConfig) => (
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <CouponEditor kind="popup" coupon={coupon} onChange={(c) => seen.push(c)} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        );
        const { rerender } = render(editor({ ...gift, first_purchase_only: true }));
        const box = screen.getByRole<HTMLInputElement>('checkbox', { name: /Solo para quien no ha comprado/ });
        expect(box.checked).toBe(true);
        fireEvent.click(box);
        expect(seen.at(-1)).toMatchObject({ enabled: true, first_purchase_only: false, amount: '10' });
        rerender(editor(noGift));
        expect(screen.queryByRole('checkbox', { name: /Solo para quien no ha comprado/ })).toBeNull();
    });
});
