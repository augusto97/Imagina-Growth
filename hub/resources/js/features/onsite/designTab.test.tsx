import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { brandTheme, hasBackdrop, lookBase, lookOf, lookOldSites, withLook, withStyle } from './design';
import { daysWords, hoursMode, hoursProblem, hoursRule, overnight, toggleDay, withHoursMode } from './hours';
import { describeTargeting, rulesSentence } from './rules';
import type { OnsiteOptions, Targeting, WidgetDesign, WidgetDetail, WidgetDraft } from './types';
import { WidgetEditorPage } from './WidgetEditorPage';

/* Diseño en su pestaña con ajustes finos, y días y horas en las reglas (0.59.0). */

const t = i18n.t.bind(i18n);
const THEME = { background: '#FFFFFF', text: '#111827', accent: '#4F46E5', accent_text: '#FFFFFF' };
const design = (patch: Partial<WidgetDesign> = {}): WidgetDesign => ({ position: 'center', theme: THEME, ...patch });

const targeting = (patch: Partial<Targeting> = {}): Targeting => ({
    trigger: { type: 'exit_intent', value: null },
    pages: { include: [], exclude: [] },
    page_types: [],
    devices: [],
    new_visitors: null,
    utm: {},
    referral: false,
    countries: [],
    segments: [],
    cart_value_min: null,
    hide_for_subscribers: true,
    frequency: { max_views: 2, cooldown_days: 7 },
    ...patch,
});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

describe('ajustes finos del diseño', () => {
    it('parten del estilo y solo se guarda lo que cambia', () => {
        expect(lookBase('rounded')).toMatchObject({ corners: 24, button: 'pill', shadow: 'normal', stripe: false, caps: false, width: 'normal', backdrop: 'normal', font: 'site', align: 'start' });
        expect(lookBase('square')).toMatchObject({ corners: 0, button: 'square', shadow: 'none' });
        expect(lookBase('bold')).toMatchObject({ stripe: true, caps: true });

        let d = withLook(design(), 'corners', 20);
        d = withLook(d, 'width', 'wide');
        expect(d.look).toEqual({ corners: 20, width: 'wide' });
        expect(lookOf(d)).toMatchObject({ corners: 20, width: 'wide', button: 'match' });
        // Volver al valor del estilo lo quita; sin nada, no queda la llave.
        d = withLook(withLook(d, 'corners', 14), 'width', 'normal');
        expect(d.look).toBeUndefined();
        // La sombra normal es la de siempre: no se guarda.
        expect(withLook(design({ style: 'square' }), 'shadow', 'normal').look).toBeUndefined();
        // Las esquinas fuera de rango se ven dentro de 0 a 32.
        expect(lookOf(design({ look: { corners: 90 } })).corners).toBe(32);
    });

    it('cambiar de estilo quita los ajustes de forma y conserva tamaño, fondo y letra', () => {
        const d = withStyle(design({ look: { corners: 4, shadow: 'strong', width: 'narrow', font: 'serif' } }), 'rounded');
        expect(d.style).toBe('rounded');
        expect(d.look).toEqual({ width: 'narrow', font: 'serif' });
        expect(withStyle(design({ look: { caps: true } }), 'classic').look).toBeUndefined();
    });

    it('avisa del plugin 0.1.21 solo con un ajuste nuevo y un sitio con un plugin anterior', () => {
        const options = { design_styles: { styles: [], kinds: [], image_kinds: [], plugin: '0.1.12', old_sites: [], look_new: ['width', 'backdrop', 'font', 'align'], look_plugin: '0.1.21', look_old_sites: [{ id: 'st_1', name: 'Tienda', plugin_version: '0.1.20' }] } } as unknown as OnsiteOptions;
        expect(lookOldSites(options, null, design({ look: { corners: 4 } }))).toBeNull();
        expect(lookOldSites(options, null, design({ look: { width: 'wide' } }))).toEqual({ plugin: '0.1.21', sites: [{ id: 'st_1', name: 'Tienda', plugin_version: '0.1.20' }] });
        expect(lookOldSites(options, 'st_2', design({ look: { width: 'wide' } }))).toBeNull();
    });

    it('el fondo de la página solo existe en los diálogos del centro o a pantalla completa', () => {
        expect(hasBackdrop('popup', design())).toBe(true);
        expect(hasBackdrop('popup', design({ position: 'corner' }))).toBe(false);
        expect(hasBackdrop('quiz', design({ display: 'embedded' }))).toBe(false);
        expect(hasBackdrop('bar', design({ position: 'top' }))).toBe(false);
        expect(hasBackdrop('embedded_form', design())).toBe(false);
    });

    it('el color de la marca va al botón con su texto legible', () => {
        expect(brandTheme(THEME, '#facc15')).toEqual({ ...THEME, accent: '#FACC15', accent_text: '#111827' });
        expect(brandTheme(THEME, '#1e3a8a')).toEqual({ ...THEME, accent: '#1E3A8A', accent_text: '#FFFFFF' });
        expect(brandTheme(THEME, 'rojo')).toBe(THEME);
    });
});

describe('días y horas', () => {
    it('siempre no se guarda; elegir días trae lunes a viernes de 8 a 18', () => {
        const base = targeting();
        expect(hoursMode(base)).toBe('always');
        const custom = withHoursMode(base, 'custom');
        expect(custom.hours).toEqual({ mode: 'custom', days: [1, 2, 3, 4, 5], from: '08:00', to: '18:00' });
        expect(withHoursMode(custom, 'business').hours).toEqual({ mode: 'business' });
        expect('hours' in withHoursMode(custom, 'always')).toBe(false);
        // Volver a «elegir» conserva lo que ya estaba.
        const mine = targeting({ hours: { mode: 'custom', days: [6], from: '10:00', to: '14:00' } });
        expect(withHoursMode(mine, 'custom').hours).toEqual(mine.hours);
    });

    it('los días quedan en orden y se avisa lo que el hub rechazaría', () => {
        expect(toggleDay([1, 5], 3)).toEqual([1, 3, 5]);
        expect(toggleDay([1, 3, 5], 3)).toEqual([1, 5]);
        expect(hoursProblem(undefined)).toBeNull();
        expect(hoursProblem({ mode: 'business' })).toBeNull();
        expect(hoursProblem({ mode: 'custom', days: [], from: '08:00', to: '18:00' })).toBe('days');
        expect(hoursProblem({ mode: 'custom', days: [1], from: '08:00', to: '08:00' })).toBe('time');
        expect(hoursProblem({ mode: 'custom', days: [1], from: '', to: '18:00' })).toBe('time');
        expect(overnight({ from: '20:00', to: '02:00' })).toBe(true);
        expect(overnight({ from: '08:00', to: '18:00' })).toBe(false);
    });

    it('en palabras: los días seguidos juntos y en el resumen de las reglas', () => {
        expect(daysWords([1, 2, 3, 4, 5], t)).toBe('Lun a Vie');
        expect(daysWords([1, 3, 5], t)).toBe('Lun, Mié y Vie');
        expect(daysWords([6, 7], t)).toBe('Sáb y Dom');
        expect(daysWords([1, 2, 3, 4, 5, 6, 7], t)).toBe('todos los días');
        expect(hoursRule(undefined, t)).toBeNull();
        expect(hoursRule({ mode: 'business' }, t)).toBe('en tu horario de atención');
        const rules = describeTargeting('popup', targeting({ hours: { mode: 'custom', days: [1, 2, 3, 4, 5], from: '08:00', to: '18:00' } }), t);
        expect(rulesSentence(rules)).toContain('Lun a Vie de 08:00 a 18:00');
        // El botón de WhatsApp y el chat tienen su propio horario.
        expect(rulesSentence(describeTargeting('wa_widget', targeting({ hours: { mode: 'business' } }), t))).not.toContain('horario de atención');
    });
});

const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andinas',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    country: 'CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'manageMarketing'],
    capabilities: { store: true, services: false },
    business_type: 'store',
    brand_kit: { color: '#0F766E' },
} as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace], require_two_factor: false } as unknown as Me;

const popup: WidgetDetail = {
    id: 'wg_popup',
    name: 'Bienvenida',
    kind: 'popup',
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
    targeting: targeting(),
    variants: [{ key: 'a', weight: 100, design: design(), content: { title: 'Bienvenido', body: 'Déjanos tu correo', fields: [{ key: 'email', required: true, label: 'Correo' }], cta: 'Quiero', success: 'Listo', footer: '' } }],
    consent_config: { channels: ['email'], double_opt_in: false, template_id: null },
    coupon_config: { enabled: false, kind: 'percent', amount: '0', expires_in_days: 0, prefix: '', minimum_amount: null },
    quiz: null,
    ab: { auto_winner: false, winner: null },
};

const options = {
    kinds: ['popup'],
    templates: [],
    page_types: ['home', 'product'],
    devices: ['desktop', 'mobile', 'tablet'],
    triggers: ['exit_intent', 'time', 'scroll', 'immediate', 'click'],
    sites: [{ id: 'site_1', name: 'Tienda', url: 'https://tienda.co', status: 'connected' }],
    segments: [],
    consent_texts: [],
    email_templates: [],
    categories: [],
    brands: [],
    workspace: { currency: 'COP', country: 'CO', timezone: 'America/Bogota' },
    business_hours: 'Lunes a viernes de 8:00 a 18:00.',
    design_styles: { styles: ['classic', 'rounded', 'square', 'bold'], kinds: ['popup'], image_kinds: ['popup'], plugin: '0.1.12', old_sites: [], look_new: ['width', 'backdrop', 'font', 'align'], look_plugin: '0.1.21', look_old_sites: [] },
} as unknown as OnsiteOptions;

function renderEditor() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/en-el-sitio/wg_popup']}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Routes>
                        <Route path="/w/:ws/en-el-sitio/:widgetId" element={<WidgetEditorPage />} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

async function saved(patch: { mock: { calls: unknown[][] } }): Promise<WidgetDraft> {
    fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
    await waitFor(() => expect(patch).toHaveBeenCalled());
    return patch.mock.calls.at(-1)?.[1] as WidgetDraft;
}

describe('el editor de un popup', () => {
    beforeEach(() => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/options') ? options : path.endsWith('/widgets/wg_popup') ? popup : { data: [] }));
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('tiene Diseño en su pestaña, la prueba A/B al final y las fechas dentro de Reglas', async () => {
        renderEditor();
        const tabs = await screen.findAllByRole('tab');
        expect(tabs.map((tab) => tab.textContent)).toEqual(['Contenido', 'Diseño', 'Reglas', 'Consentimiento', 'Regalo', 'Resultados']);
        expect(screen.getByRole('button', { name: 'Probar otra versión' })).toBeTruthy();
        expect(screen.queryByText('Prueba A/B')).toBeNull();
        expect(screen.queryByText('Estilo')).toBeNull();
    });

    it('los ajustes finos y el color de la marca se guardan en el diseño', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(popup);
        renderEditor();
        fireEvent.mouseDown(await screen.findByRole('tab', { name: 'Diseño' }), { button: 0 });
        fireEvent.click(screen.getByRole('tab', { name: 'Diseño' }));
        fireEvent.change(await screen.findByLabelText('Esquinas: 14 px'), { target: { value: '20' } });
        fireEvent.click(within(screen.getByRole('radiogroup', { name: 'Sombra' })).getByRole('radio', { name: 'Fuerte' }));
        fireEvent.click(within(screen.getByRole('radiogroup', { name: 'Tamaño del cuadro' })).getByRole('radio', { name: 'Grande' }));
        fireEvent.click(within(screen.getByRole('radiogroup', { name: 'Fondo de la página' })).getByRole('radio', { name: 'Oscuro' }));
        fireEvent.click(screen.getByRole('button', { name: 'Usar el color de mi marca' }));
        const body = await saved(patch);
        expect(body.variants[0]?.design.look).toEqual({ corners: 20, shadow: 'strong', width: 'wide', backdrop: 'dark' });
        expect(body.variants[0]?.design.theme.accent).toBe('#0F766E');
    });

    it('días y horas: en tu horario o los días que elijas, y se ven en el resumen', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(popup);
        renderEditor();
        fireEvent.mouseDown(await screen.findByRole('tab', { name: 'Reglas' }), { button: 0 });
        fireEvent.click(screen.getByRole('tab', { name: 'Reglas' }));
        const group = await screen.findByRole('radiogroup', { name: 'Días y horas' });
        fireEvent.click(within(group).getByRole('radio', { name: 'Horario de atención' }));
        expect(screen.getByText(/Lunes a viernes de 8:00 a 18:00\./)).toBeTruthy();
        fireEvent.click(within(group).getByRole('radio', { name: 'Elegir días y horas' }));
        fireEvent.click(screen.getByRole('button', { name: 'sábado' }));
        fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '20:00' } });
        expect(screen.getAllByText(/Lun a Sáb de 08:00 a 20:00/).length).toBeGreaterThan(0);
        const body = await saved(patch);
        expect(body.targeting.hours).toEqual({ mode: 'custom', days: [1, 2, 3, 4, 5, 6], from: '08:00', to: '20:00' });
    });
});
