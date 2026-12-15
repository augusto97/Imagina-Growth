import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { OnsitePage } from './OnsitePage';
import { describeTargeting } from './rules';
import {
    citiesFromText,
    cleanCities,
    conversionOldSites,
    countdownText,
    fillStoreText,
    hasFrequency,
    isConversion,
    popularityMin,
    storeBarButton,
    storeBarProblem,
    suggestLimit,
    switchPopularityMetric,
    switchStoreBarMode,
    toggleShipDay,
    type StoreBarTexts,
} from './store';
import { templatesFor } from './templates';
import type { OnsiteOptions, Targeting, WidgetContent, WidgetDetail, WidgetDraft, WidgetKind, WidgetTemplate } from './types';
import { WidgetEditorPage } from './WidgetEditorPage';

/* Conversión en la tienda (0.55.0): barra de envío gratis / sale hoy / cuenta regresiva, botón fijo, sugeridos y popularidad. */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andinas',
    slug: 'andinas',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'],
    capabilities: { store: true, services: false },
    business_type: 'store',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andinas.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const BAR_TEXTS: StoreBarTexts = {
    free_shipping: { text: 'Te faltan {faltan} para el envío gratis', done_text: '¡Tu pedido ya tiene envío gratis!' },
    ships_today: { text: 'Pide en las próximas {tiempo} y sale hoy', done_text: 'Pide hoy y sale {dia}' },
    countdown: { text: 'La promo termina en {tiempo}', done_text: '' },
};
const POPULARITY_TEXTS = { sold_30d: 'Se vendieron {n} en los últimos 30 días', sold_7d: 'Se vendieron {n} en los últimos 7 días', views_30d: '{n} visitas en los últimos 30 días' };

// Como los deja el hub: disparador inmediato, sin «ya suscrito» ni frecuencia y con la lista de ciudades vacía.
const targeting = (patch: Partial<Targeting> = {}): Targeting => ({
    trigger: { type: 'immediate', value: null },
    pages: { include: [], exclude: [] },
    page_types: [],
    devices: [],
    new_visitors: null,
    utm: {},
    referral: false,
    countries: [],
    segments: [],
    cart_value_min: null,
    hide_for_subscribers: false,
    frequency: { max_views: 0, cooldown_days: 0 },
    cities: [],
    ...patch,
});

const THEME = { background: '#111827', text: '#FFFFFF', accent: '#FACC15', accent_text: '#111827' };

const CONTENT: Record<'store_bar' | 'sticky_buy' | 'cart_suggest' | 'popularity', WidgetContent> = {
    store_bar: { mode: 'free_shipping', ...BAR_TEXTS.free_shipping, amount: null, cutoff: '14:00', ship_days: [1, 2, 3, 4, 5], cta: '', url: '' } as unknown as WidgetContent,
    sticky_buy: { cta: 'Agregar al carrito', show_price: true } as unknown as WidgetContent,
    cart_suggest: { title: 'Combínalo con', cta: 'Agregar', limit: 3 } as unknown as WidgetContent,
    popularity: { metric: 'sold_30d', min: 5, text: POPULARITY_TEXTS.sold_30d } as unknown as WidgetContent,
};

function widgetOf(kind: keyof typeof CONTENT, patch: Partial<WidgetDetail> = {}): WidgetDetail {
    const product = kind === 'sticky_buy' || kind === 'popularity';
    return {
        id: `wg_${kind.replace('_', '')}`,
        name: 'Conversión',
        kind,
        status: 'draft',
        live: false,
        priority: 0,
        site_id: null,
        variants_count: 1,
        gives_coupon: false,
        starts_at: null,
        ends_at: null,
        updated_at: null,
        created_at: null,
        targeting: targeting(product ? { page_types: ['product'], devices: kind === 'sticky_buy' ? ['mobile'] : [] } : {}),
        variants: [{ key: 'a', weight: 100, design: { ...(kind === 'store_bar' ? { position: 'top' } : {}), theme: THEME }, content: CONTENT[kind] }],
        consent_config: { channels: [], double_opt_in: false, template_id: null },
        coupon_config: { enabled: false, kind: 'percent', amount: '0', expires_in_days: 0, prefix: '', minimum_amount: null },
        quiz: null,
        ab: { auto_winner: false, winner: null },
        ...patch,
    };
}

const STORE_TEMPLATES: WidgetTemplate[] = [
    { key: 'free_shipping_progress', kind: 'store_bar', objective: 'sell', audience: 'store', gives_coupon: false },
    { key: 'ships_today', kind: 'store_bar', objective: 'sell', audience: 'store', gives_coupon: false },
    { key: 'countdown_bar', kind: 'store_bar', objective: 'sell', audience: 'store', gives_coupon: false },
    { key: 'sticky_buy', kind: 'sticky_buy', objective: 'sell', audience: 'store', gives_coupon: false },
    { key: 'cart_suggest', kind: 'cart_suggest', objective: 'sell', audience: 'store', gives_coupon: false },
    { key: 'popularity', kind: 'popularity', objective: 'sell', audience: 'store', gives_coupon: false },
];

const options = (patch: Partial<OnsiteOptions> = {}): OnsiteOptions => ({
    kinds: ['popup', 'store_bar', 'sticky_buy', 'cart_suggest', 'popularity'],
    templates: [{ key: 'whatsapp_coupon', kind: 'popup', objective: 'capture', audience: 'store', gives_coupon: true }, ...STORE_TEMPLATES, { key: 'contact_form', kind: 'embedded_form', objective: 'contact', audience: 'services', gives_coupon: false }],
    page_types: ['home', 'product', 'category', 'cart'],
    devices: ['desktop', 'mobile', 'tablet'],
    triggers: ['exit_intent', 'time', 'scroll', 'immediate', 'click'],
    sites: [
        { id: 'site_1', name: 'Tienda nueva', url: 'https://tienda.co', status: 'connected' },
        { id: 'site_2', name: 'Tienda vieja', url: 'https://vieja.co', status: 'connected' },
    ],
    segments: [],
    consent_texts: [],
    email_templates: [],
    categories: [],
    brands: [],
    workspace: { currency: 'COP', country: 'CO', timezone: 'America/Bogota' },
    conversion_widgets: { plugin: '0.1.18', old_sites: [] },
    ...patch,
});

let currentWidget: WidgetDetail = widgetOf('store_bar');
let currentOptions: OnsiteOptions = options();

function renderEditor(w: WidgetDetail, o: OnsiteOptions = options()) {
    currentWidget = w;
    currentOptions = o;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/en-el-sitio/${w.id}`]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Routes>
                        <Route path="/w/:ws/en-el-sitio/:widgetId" element={<WidgetEditorPage />} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

/** Lo que manda «Guardar cambios» (el último PATCH). */
async function saved(patch: { mock: { calls: unknown[][] } }): Promise<WidgetDraft> {
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
    await waitFor(() => expect(patch).toHaveBeenCalled());
    return patch.mock.calls.at(-1)?.[1] as WidgetDraft;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path.endsWith('/options') ? currentOptions : path.endsWith(`/widgets/${currentWidget.id}`) ? currentWidget : path.endsWith('/me') ? me : { data: [] }),
    );
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('conversión en la tienda: lógica', () => {
    it('los cuatro tipos son de conversión; el botón fijo y la popularidad, sin límite de veces', () => {
        expect((['store_bar', 'sticky_buy', 'cart_suggest', 'popularity'] as WidgetKind[]).every(isConversion)).toBe(true);
        expect(isConversion('popup')).toBe(false);
        expect(hasFrequency('store_bar')).toBe(true);
        expect(hasFrequency('cart_suggest')).toBe(true);
        expect(hasFrequency('sticky_buy')).toBe(false);
        expect(hasFrequency('popularity')).toBe(false);
        expect(hasFrequency('popup')).toBe(true);
    });

    it('cambiar el modo pone los textos de fábrica del nuevo, salvo los que la persona escribió', () => {
        const base = CONTENT.store_bar;
        expect(switchStoreBarMode(base, 'ships_today', BAR_TEXTS)).toMatchObject({ mode: 'ships_today', ...BAR_TEXTS.ships_today, cutoff: '14:00', ship_days: [1, 2, 3, 4, 5] });
        // La cuenta regresiva no tiene texto de «después».
        expect(switchStoreBarMode(base, 'countdown', BAR_TEXTS)).toMatchObject({ text: BAR_TEXTS.countdown.text, done_text: '' });
        // Lo escrito se queda; lo vacío o de fábrica de otro modo pasa al nuevo (ida y vuelta).
        const mine = { ...base, text: 'Envío gratis desde {minimo}', done_text: '' } as WidgetContent;
        expect(switchStoreBarMode(mine, 'ships_today', BAR_TEXTS)).toMatchObject({ text: 'Envío gratis desde {minimo}', done_text: BAR_TEXTS.ships_today.done_text });
        const back = { ...base, ...switchStoreBarMode(base, 'countdown', BAR_TEXTS) };
        expect(switchStoreBarMode(back, 'free_shipping', BAR_TEXTS)).toMatchObject(BAR_TEXTS.free_shipping);
        // Sin hora ni días guardados, los de fábrica.
        expect(switchStoreBarMode({ ...base, cutoff: '', ship_days: undefined }, 'ships_today', BAR_TEXTS)).toMatchObject({ cutoff: '14:00', ship_days: [1, 2, 3, 4, 5] });
    });

    it('la popularidad: el texto sigue a la cifra si no se cambió y el mínimo va de 3 a 1000', () => {
        expect(switchPopularityMetric(CONTENT.popularity, 'views_30d', POPULARITY_TEXTS)).toEqual({ metric: 'views_30d', text: POPULARITY_TEXTS.views_30d });
        const mine = { ...CONTENT.popularity, text: '¡{n} ya lo tienen!' } as WidgetContent;
        expect(switchPopularityMetric(mine, 'sold_7d', POPULARITY_TEXTS)).toEqual({ metric: 'sold_7d', text: '¡{n} ya lo tienen!' });
        expect(popularityMin(1)).toBe(3);
        expect(popularityMin('12')).toBe(12);
        expect(popularityMin(5000)).toBe(1000);
        expect(popularityMin('')).toBe(5);
        expect(suggestLimit('2')).toBe(2);
        expect(suggestLimit(9)).toBe(4);
        expect(suggestLimit(undefined)).toBe(3);
    });

    it('días de despacho en orden y lo que falta para activar la barra', () => {
        expect(toggleShipDay([1, 2, 3, 4, 5], 6, true)).toEqual([1, 2, 3, 4, 5, 6]);
        expect(toggleShipDay([5, 1, 3], 3, false)).toEqual([1, 5]);
        expect(toggleShipDay(undefined, 7, true)).toEqual([1, 2, 3, 4, 5, 7]);
        const now = Date.parse('2026-12-15T12:00:00Z');
        expect(storeBarProblem(CONTENT.store_bar, null, now)).toBe('amount');
        expect(storeBarProblem({ ...CONTENT.store_bar, amount: '150000' }, null, now)).toBeNull();
        expect(storeBarProblem({ ...CONTENT.store_bar, mode: 'ships_today', ship_days: [] }, null, now)).toBe('days');
        expect(storeBarProblem({ ...CONTENT.store_bar, mode: 'ships_today', cutoff: '25:00' }, null, now)).toBe('cutoff');
        expect(storeBarProblem({ ...CONTENT.store_bar, mode: 'countdown' }, null, now)).toBe('ends');
        expect(storeBarProblem({ ...CONTENT.store_bar, mode: 'countdown' }, '2026-12-01T05:00:00Z', now)).toBe('ended');
        expect(storeBarProblem({ ...CONTENT.store_bar, mode: 'countdown' }, '2026-12-20T05:00:00Z', now)).toBeNull();
    });

    it('las ciudades: recortadas, sin repetidas sin importar mayúsculas ni tildes y hasta 30', () => {
        expect(citiesFromText(' Medellín \nmedellin\n\nEnvigado, Bogotá; BOGOTA')).toEqual(['Medellín', 'Envigado', 'Bogotá']);
        expect(cleanCities(['x'.repeat(100)])[0]).toHaveLength(80);
        const many = Array.from({ length: 40 }, (_, i) => `Ciudad ${i}`);
        expect(cleanCities(many)).toHaveLength(30);
        expect(citiesFromText(many.join('\n'), Infinity)).toHaveLength(40);
    });

    it('la cuenta regresiva, los textos de ejemplo y el botón de la barra se escriben como en el navegador', () => {
        expect(countdownText(((2 * 24 + 3) * 3600 + 15 * 60 + 20) * 1000)).toBe('2 d 03:15:20');
        expect(countdownText((3 * 3600 + 5) * 1000)).toBe('03:00:05');
        expect(countdownText(-5)).toBe('00:00:00');
        expect(fillStoreText('Te faltan {faltan} de {minimo} {otra}', { faltan: '$60.000', minimo: '$150.000' })).toBe('Te faltan $60.000 de $150.000 {otra}');
        expect(storeBarButton({ cta: 'Ver ofertas', url: '/ofertas' })).toBe('Ver ofertas');
        expect(storeBarButton({ cta: 'Ver ofertas', url: 'http://inseguro.co' })).toBeNull();
        expect(storeBarButton({ cta: '', url: 'https://t.co' })).toBeNull();
    });

    it('avisa solo de los sitios del widget con un plugin anterior al 0.1.18', () => {
        const old = [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.17' }];
        expect(conversionOldSites(options({ conversion_widgets: { plugin: '0.1.18', old_sites: old } }), null)).toEqual({ plugin: '0.1.18', sites: old });
        expect(conversionOldSites(options({ conversion_widgets: { plugin: '0.1.18', old_sites: old } }), 'site_1')).toBeNull();
        expect(conversionOldSites(options(), null)).toBeNull();
        expect(conversionOldSites(undefined, null)).toBeNull();
    });

    it('las reglas en palabras: su momento, sin «ya suscrito» y con las ciudades', () => {
        const t = i18n.getFixedT('es-CO');
        const sticky = describeTargeting('sticky_buy', targeting({ page_types: ['product'], devices: ['mobile'], hide_for_subscribers: true }), t);
        expect(sticky.when).toBe('En la ficha del producto, cuando el botón de compra queda fuera de la pantalla');
        // El «dónde» ya va en el «cuándo»: ni «en producto» ni «en todas las páginas».
        expect(sticky.conditions).toEqual(['en celular']);
        expect(sticky.frequency).toBeNull();
        const bar = describeTargeting('store_bar', targeting({ cities: ['Medellín', 'Envigado'] }), t);
        expect(bar.when).toBe('Apenas abre la página, en una barra fija');
        expect(bar.conditions).toEqual(['en todas las páginas', 'solo a visitantes de Medellín y Envigado']);
        expect(bar.frequency).toBe('Sin límite de veces');
        expect(describeTargeting('cart_suggest', targeting(), t).when).toBe('Cuando agrega un producto al carrito (nunca en la página del carrito)');
        expect(describeTargeting('popularity', targeting({ page_types: ['product'] }), t).frequency).toBeNull();
        // Las ciudades también en los demás widgets.
        expect(describeTargeting('popup', targeting({ cities: ['Cali'] }), t).conditions).toContain('solo a visitantes de Cali');
    });

    it('la galería de una tienda los ofrece después de recuperar a quien se va; sin tienda, no', () => {
        const all = options().templates;
        expect(templatesFor(all, { store: true, services: false }).map((x) => x.key)).toEqual([
            'whatsapp_coupon',
            'free_shipping_progress',
            'cart_suggest',
            'sticky_buy',
            'popularity',
            'ships_today',
            'countdown_bar',
        ]);
        expect(templatesFor(all, { store: false, services: true }).map((x) => x.key)).toEqual(['contact_form']);
    });
});

describe('conversión en la tienda: editor', () => {
    it('la barra de envío gratis pide el monto, sin consentimiento, regalo ni variantes, y avisa del plugin viejo', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widgetOf('store_bar'));
        renderEditor(widgetOf('store_bar'), options({ conversion_widgets: { plugin: '0.1.18', old_sites: [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.17' }] } }));
        expect(await screen.findByText('Necesita el plugin 0.1.18 o más nuevo')).toBeTruthy();
        expect(screen.getByText('Tienda vieja (plugin 0.1.17)')).toBeTruthy();
        expect(screen.queryByRole('tab', { name: 'Consentimiento' })).toBeNull();
        expect(screen.queryByRole('tab', { name: 'Regalo' })).toBeNull();
        expect(screen.queryByText('Variantes A/B')).toBeNull();
        expect(screen.queryByText('Datos que pide')).toBeNull();

        expect(screen.getByRole('radio', { name: /Envío gratis con progreso/ })).toHaveProperty('checked', true);
        expect(screen.getByText(/Escribe desde qué valor del carrito el envío es gratis/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Monto para el envío gratis (COP)'), { target: { value: '150000' } });
        expect(screen.queryByText(/Escribe desde qué valor del carrito el envío es gratis/)).toBeNull();

        // La vista previa de ejemplo: lo que falta con el carrito de ejemplo (60 %) y el texto de «ya lo tiene».
        const preview = screen.getByRole('complementary', { name: 'Vista previa' });
        expect(within(preview).getByText('Te faltan $60.000 para el envío gratis')).toBeTruthy();
        expect(within(preview).getByText('Con el carrito completo: «¡Tu pedido ya tiene envío gratis!»')).toBeTruthy();
        expect(preview.querySelector('[data-store-progress]')).not.toBeNull();

        fireEvent.change(screen.getByLabelText('Texto del botón (opcional)'), { target: { value: 'Ver ofertas' } });
        fireEvent.change(screen.getByLabelText('Enlace del botón'), { target: { value: '/ofertas' } });
        expect(within(preview).getByText('Ver ofertas')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Posición'), { target: { value: 'bottom' } });

        const body = await saved(patch);
        expect(body.variants[0]?.content).toEqual({ ...CONTENT.store_bar, amount: '150000', cta: 'Ver ofertas', url: '/ofertas' });
        expect(body.variants[0]?.design).toEqual({ position: 'bottom', theme: THEME });
        expect(body.consent_config.channels).toEqual([]);
    });

    it('al pasar a «sale hoy» carga sus textos, la hora de corte y los días, y lo escrito se queda', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widgetOf('store_bar'));
        renderEditor(widgetOf('store_bar'));
        fireEvent.click(await screen.findByRole('radio', { name: /Pide antes de la hora de corte y sale hoy/ }));
        expect(screen.getByLabelText('Texto de la barra')).toHaveProperty('value', 'Pide en las próximas {tiempo} y sale hoy');
        expect(screen.getByLabelText('Texto después de la hora de corte')).toHaveProperty('value', 'Pide hoy y sale {dia}');
        expect(screen.getByText(/Los festivos de tu país se saltan solos/)).toBeTruthy();
        expect(screen.queryByLabelText('Monto para el envío gratis (COP)')).toBeNull();

        fireEvent.change(screen.getByLabelText('Hora de corte'), { target: { value: '16:30' } });
        fireEvent.click(screen.getByRole('checkbox', { name: 'Sábado' }));
        fireEvent.click(screen.getByRole('checkbox', { name: 'Lunes' }));
        fireEvent.change(screen.getByLabelText('Texto de la barra'), { target: { value: 'Despachamos hoy si pides en {tiempo}' } });
        const preview = screen.getByRole('complementary', { name: 'Vista previa' });
        expect(within(preview).getByText('Despachamos hoy si pides en 2 h 15 min')).toBeTruthy();
        expect(within(preview).getByText('Después de las 16:30 o en un día sin despacho: «Pide hoy y sale mañana»')).toBeTruthy();

        // Cuenta regresiva y de vuelta: el texto escrito no se pierde.
        fireEvent.click(screen.getByRole('radio', { name: /Cuenta regresiva hasta el fin de la promo/ }));
        expect(screen.getByLabelText('Texto de la barra')).toHaveProperty('value', 'Despachamos hoy si pides en {tiempo}');
        fireEvent.click(screen.getByRole('radio', { name: /Pide antes de la hora de corte y sale hoy/ }));

        const body = await saved(patch);
        expect(body.variants[0]?.content).toMatchObject({
            mode: 'ships_today',
            text: 'Despachamos hoy si pides en {tiempo}',
            done_text: 'Pide hoy y sale {dia}',
            cutoff: '16:30',
            ship_days: [2, 3, 4, 5, 6],
            amount: null,
        });
    });

    it('la cuenta regresiva necesita la fecha de fin y lleva a Programación para ponerla', async () => {
        const user = userEvent.setup();
        renderEditor(widgetOf('store_bar', { variants: [{ key: 'a', weight: 100, design: { position: 'top', theme: THEME }, content: { ...CONTENT.store_bar, mode: 'countdown', ...BAR_TEXTS.countdown } }] }));
        expect(await screen.findByText(/nunca se reinicia para cada visitante/)).toBeTruthy();
        expect(screen.getByText('Sin fecha de fin no se puede activar.')).toBeTruthy();
        expect(screen.queryByLabelText('Texto después de la hora de corte')).toBeNull();
        const preview = screen.getByRole('complementary', { name: 'Vista previa' });
        expect(within(preview).getByText('La promo termina en 2 d 03:15:20')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Poner la fecha de fin' }));
        expect(screen.getByRole('tab', { name: 'Programación' }).getAttribute('aria-selected')).toBe('true');
        expect(screen.getByLabelText('Termina')).toBeTruthy();
    });

    it('con la fecha de fin dice cuándo termina', async () => {
        renderEditor(
            widgetOf('store_bar', {
                ends_at: '2099-12-20T23:59:00-05:00',
                variants: [{ key: 'a', weight: 100, design: { position: 'top', theme: THEME }, content: { ...CONTENT.store_bar, mode: 'countdown', ...BAR_TEXTS.countdown } }],
            }),
        );
        expect(await screen.findByText('Termina el 20 de dic de 2099, 11:59 p. m.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Poner la fecha de fin' })).toBeNull();
    });

    it('el botón fijo: texto y precio; en la segmentación, solo la ficha y sin disparador ni frecuencia', async () => {
        const user = userEvent.setup();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widgetOf('sticky_buy'));
        renderEditor(widgetOf('sticky_buy'));
        fireEvent.change(await screen.findByLabelText('Texto del botón de compra'), { target: { value: 'Lo quiero' } });
        fireEvent.click(screen.getByRole('checkbox', { name: /Mostrar el precio/ }));
        const preview = screen.getByRole('complementary', { name: 'Vista previa' });
        const bar = preview.querySelector('[data-store-sticky]') as HTMLElement;
        expect(within(bar).getByText('Lo quiero')).toBeTruthy();
        expect(within(bar).queryByText('$89.900')).toBeNull();

        await user.click(screen.getByRole('tab', { name: 'Segmentación' }));
        expect(await screen.findByText('Solo en la ficha del producto')).toBeTruthy();
        expect(screen.queryByText('Cuándo aparece')).toBeNull();
        expect(screen.queryByLabelText('Disparador')).toBeNull();
        expect(screen.queryByText('Frecuencia')).toBeNull();
        expect(screen.queryByText('No mostrar a quien ya está suscrito')).toBeNull();
        expect(screen.queryByRole('checkbox', { name: 'Producto' })).toBeNull();

        const body = await saved(patch);
        expect(body.variants[0]?.content).toEqual({ cta: 'Lo quiero', show_price: false });
        expect(body.targeting.page_types).toEqual(['product']);
    });

    it('los sugeridos: título, botón y cuántos productos; nunca en el carrito', async () => {
        const user = userEvent.setup();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widgetOf('cart_suggest'));
        renderEditor(widgetOf('cart_suggest'));
        expect(await screen.findByText(/Comprados juntos frecuentemente/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Título'), { target: { value: 'Completa tu look' } });
        fireEvent.change(screen.getByLabelText('Texto del botón de cada producto'), { target: { value: 'Sumar' } });
        fireEvent.change(screen.getByLabelText('Productos que sugiere'), { target: { value: '2' } });
        const preview = screen.getByRole('complementary', { name: 'Vista previa' });
        const card = preview.querySelector('[data-store-suggest]') as HTMLElement;
        expect(within(card).getByText('Completa tu look')).toBeTruthy();
        expect(within(card).getAllByText('Sumar')).toHaveLength(2);

        await user.click(screen.getByRole('tab', { name: 'Segmentación' }));
        expect(await screen.findByText(/Nunca en la página del carrito ni en el pago/)).toBeTruthy();
        expect(screen.queryByRole('checkbox', { name: 'Carrito' })).toBeNull();
        expect(screen.getByRole('checkbox', { name: 'Producto' })).toBeTruthy();
        expect(screen.queryByLabelText('Disparador')).toBeNull();
        expect(screen.getByText('Frecuencia')).toBeTruthy();

        const body = await saved(patch);
        expect(body.variants[0]?.content).toEqual({ title: 'Completa tu look', cta: 'Sumar', limit: 2 });
    });

    it('la popularidad: la cifra cambia el texto de fábrica, el mínimo no baja de 3 y avisa si falta {n}', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widgetOf('popularity'));
        renderEditor(widgetOf('popularity'));
        expect(await screen.findByText(/No dice «personas»/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Qué cifra mostrar'), { target: { value: 'views_30d' } });
        expect(screen.getByLabelText('Frase')).toHaveProperty('value', '{n} visitas en los últimos 30 días');
        const min = screen.getByLabelText('Cifra mínima para mostrarse');
        fireEvent.change(min, { target: { value: '2' } });
        fireEvent.blur(min);
        expect(min).toHaveProperty('value', '3');
        fireEvent.change(min, { target: { value: '40' } });
        const preview = screen.getByRole('complementary', { name: 'Vista previa' });
        expect(within(preview).getByText('40 visitas en los últimos 30 días')).toBeTruthy();

        fireEvent.change(screen.getByLabelText('Frase'), { target: { value: 'Muy visto' } });
        expect(screen.getByText('Falta {n}: sin él no se ve la cifra.')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Frase'), { target: { value: '{n} visitas este mes' } });

        const body = await saved(patch);
        expect(body.variants[0]?.content).toEqual({ metric: 'views_30d', min: 40, text: '{n} visitas este mes' });
    });

    it('las ciudades se escriben una por línea, se limpian al salir y van en la segmentación', async () => {
        const user = userEvent.setup();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widgetOf('store_bar'));
        renderEditor(widgetOf('store_bar'));
        await user.click(await screen.findByRole('tab', { name: 'Segmentación' }));
        const field = await screen.findByLabelText('Ciudades');
        expect(screen.getByText(/Add visitor location headers/)).toBeTruthy();
        fireEvent.change(field, { target: { value: 'Medellín\nmedellin\n Envigado ' } });
        fireEvent.blur(field);
        expect(field).toHaveProperty('value', 'Medellín\nEnvigado');
        expect(screen.getByText('2 de 30 ciudades')).toBeTruthy();
        expect(screen.getAllByText(/solo a visitantes de Medellín y Envigado/).length).toBeGreaterThan(0);

        const body = await saved(patch);
        expect(body.targeting.cities).toEqual(['Medellín', 'Envigado']);
        // Lo demás de la segmentación va como llegó.
        expect(body.targeting.trigger).toEqual({ type: 'immediate', value: null });
    });

    it('avisa cuando se escriben más de 30 ciudades', async () => {
        const user = userEvent.setup();
        renderEditor(widgetOf('popularity'));
        await user.click(await screen.findByRole('tab', { name: 'Segmentación' }));
        const field = await screen.findByLabelText('Ciudades');
        fireEvent.change(field, { target: { value: Array.from({ length: 32 }, (_, i) => `Ciudad ${i}`).join('\n') } });
        expect(screen.getByText('Escribiste 32: se guardan solo las primeras 30.')).toBeTruthy();
    });
});

describe('conversión en la tienda: galería', () => {
    it('una tienda ve las seis plantillas con «Vender más» y su miniatura propia', async () => {
        currentOptions = options();
        currentWidget = widgetOf('store_bar');
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        render(
            <QueryClientProvider client={client}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={['/w/ws_1/en-el-sitio']}>
                        <WorkspaceContext.Provider value={{ workspace, me }}>
                            <OnsitePage />
                        </WorkspaceContext.Provider>
                    </MemoryRouter>
                </TooltipProvider>
            </QueryClientProvider>,
        );
        expect(await screen.findByText('Cuánto falta para el envío gratis')).toBeTruthy();
        for (const name of ['Pide hoy y sale hoy', 'Cuenta regresiva de tu promo', 'Botón de compra siempre a la vista', 'Combínalo con', 'Lo más vendido, con cifras reales']) {
            expect(screen.getByRole('heading', { name })).toBeTruthy();
        }
        // Sin tienda no se ofrece el formulario de contacto de servicios; las de conversión no piden la miniatura al hub.
        expect(screen.queryByText('Formulario de contacto')).toBeNull();
        expect(document.querySelectorAll('[data-thumb="store"]')).toHaveLength(6);
        const asked = vi.mocked(api.get).mock.calls.map((c) => c[0]);
        expect(asked.some((p) => p.includes('/templates/free_shipping_progress/preview'))).toBe(false);

        fireEvent.click(screen.getByRole('radio', { name: 'Vender más' }));
        const cards = () => screen.getAllByRole('heading', { level: 3 }).filter((h) => h.closest('li') !== null);
        expect(cards()).toHaveLength(6);
        expect(screen.getAllByText('Vender más').length).toBeGreaterThan(1);
    });
});
