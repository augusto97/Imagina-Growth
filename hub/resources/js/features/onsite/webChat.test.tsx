import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { chatColor, chatTextColor, payload } from './model';
import { describeTargeting } from './rules';
import { templatesFor } from './templates';
import type { OnsiteOptions, Targeting, WidgetContent, WidgetDesign, WidgetDetail, WidgetDraft, WidgetTemplate } from './types';
import { WidgetEditorPage } from './WidgetEditorPage';

/* El chat con tu agente en «Popups y formularios» (0.21.0, docs/diseno/chat-web.md §3.5 y §6 «SPA»). */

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
    abilities: ['viewWorkspace', 'manageMarketing'],
    capabilities: { store: true, services: false },
    business_type: 'store',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andinas.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const targeting: Targeting = {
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
    hide_for_subscribers: true,
    frequency: { max_views: 2, cooldown_days: 7 },
};

// Como lo manda el hub: sin `theme` en el diseño ni campos en el contenido.
const design = { color: '#4f46e5', position: 'right' } as WidgetDesign;
const content = {
    title: 'Chatea con nosotros',
    subtitle: 'Respondemos al instante',
    greeting: '¡Hola! ¿En qué te ayudo?',
    placeholder: 'Escribe tu mensaje…',
    whatsapp: true,
    proactive: { enabled: true, delay: 30, page_types: ['product', 'cart'], text: '¿Te ayudo a elegir?' },
} as WidgetContent;

const widget: WidgetDetail = {
    id: 'wg_chat',
    name: 'Chat con tu agente',
    kind: 'web_chat',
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
    targeting,
    variants: [{ key: 'a', weight: 100, design, content }],
    consent_config: { channels: [], double_opt_in: false, template_id: null },
    coupon_config: { enabled: false, kind: 'percent', amount: '0', expires_in_days: 0, prefix: '', minimum_amount: null },
    quiz: null,
    ab: { auto_winner: false, winner: null },
};

const options: OnsiteOptions = {
    kinds: ['popup', 'wa_widget', 'web_chat'],
    templates: [],
    page_types: ['home', 'product', 'category', 'cart', 'checkout'],
    devices: ['desktop', 'mobile', 'tablet'],
    triggers: ['immediate'],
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
    web_chat: { min_plugin: '0.1.6', outdated_sites: [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.5' }] },
};

function answer(w: WidgetDetail, o: OnsiteOptions) {
    return (path: string) => Promise.resolve(path.endsWith('/options') ? o : path.endsWith(`/widgets/${w.id}`) ? w : path.endsWith('/me') ? me : { data: [] });
}

function renderEditor() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/en-el-sitio/${widget.id}`]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <Routes>
                        <Route path="/w/:ws/en-el-sitio/:widgetId" element={<WidgetEditorPage />} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation(answer(widget, options));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la lógica del chat con tu agente', () => {
    it('las reglas dicen que está siempre, sin disparador, límite de veces ni «ya suscrito»', () => {
        const summary = describeTargeting('web_chat', targeting, i18n.getFixedT('es-CO'));
        expect(summary.when).toBe('Siempre visible en la esquina de la página; se abre al tocar la burbuja');
        expect(summary.frequency).toBeNull();
        expect(summary.conditions).not.toContain('no a quien ya te dejó sus datos');
        expect(summary.conditions).toContain('en todas las páginas');
    });

    it('guardar no rompe sin campos (el chat no tiene formulario)', () => {
        const draft = { variants: [{ key: 'a', weight: 100, design, content }] } as unknown as WidgetDraft;
        expect(payload(draft).variants[0]?.content).toEqual(content);
    });

    it('la galería lo ofrece después del cupón por WhatsApp en una tienda y del formulario de contacto sin tienda', () => {
        const tpl = (key: string, kind: WidgetTemplate['kind'], audience: WidgetTemplate['audience'], gives_coupon = false): WidgetTemplate => ({ key, kind, objective: 'contact', audience, gives_coupon });
        const all = [tpl('wa_button', 'wa_widget', 'both'), tpl('web_chat', 'web_chat', 'both'), tpl('exit_coupon', 'popup', 'store', true), tpl('whatsapp_coupon', 'popup', 'store', true), tpl('contact_form', 'embedded_form', 'services')];
        expect(templatesFor(all, { store: true, services: false }).map((t) => t.key)).toEqual(['whatsapp_coupon', 'web_chat', 'exit_coupon', 'wa_button']);
        expect(templatesFor(all, { store: false, services: true }).map((t) => t.key)).toEqual(['contact_form', 'web_chat', 'wa_button']);
    });

    it('el color: uno no válido vuelve al índigo y el texto va blanco u oscuro según el contraste', () => {
        expect(chatColor({ color: '#0f766e' })).toBe('#0f766e');
        expect(chatColor({ color: 'red' })).toBe('#4F46E5');
        expect(chatColor({})).toBe('#4F46E5');
        expect(chatTextColor('#4f46e5')).toBe('#ffffff');
        expect(chatTextColor('#facc15')).toBe('#111827');
        expect(chatTextColor('#ffffff')).toBe('#111827');
    });
});

describe('el editor del chat con tu agente', () => {
    it('trae sus textos, WhatsApp dentro y la apertura cuando duda; sin consentimiento ni regalo', async () => {
        renderEditor();
        expect(await screen.findByLabelText('Título')).toHaveProperty('value', 'Chatea con nosotros');
        expect(screen.getByLabelText('Subtítulo')).toHaveProperty('value', 'Respondemos al instante');
        expect(screen.getByLabelText('Saludo')).toHaveProperty('value', '¡Hola! ¿En qué te ayudo?');
        expect(screen.getByLabelText('Texto de la caja')).toHaveProperty('value', 'Escribe tu mensaje…');
        expect(screen.getByRole('checkbox', { name: /Seguir por WhatsApp/ })).toHaveProperty('checked', true);
        expect(screen.getByLabelText('Texto del globo')).toHaveProperty('value', '¿Te ayudo a elegir?');
        expect(screen.getByLabelText('Después de (segundos)')).toHaveProperty('value', '30');
        expect(screen.getByRole('checkbox', { name: 'Producto' })).toHaveProperty('checked', true);
        expect(screen.getByRole('checkbox', { name: 'Inicio' })).toHaveProperty('checked', false);
        // Nunca en el pago.
        expect(screen.queryByRole('checkbox', { name: /checkout|pago/i })).toBeNull();
        expect(screen.getByLabelText('Posición')).toHaveProperty('value', 'right');

        expect(screen.queryByRole('tab', { name: 'Consentimiento' })).toBeNull();
        expect(screen.queryByRole('tab', { name: 'Regalo' })).toBeNull();
        // Ni variantes A/B ni campos del formulario.
        expect(screen.queryByText('Datos que pide')).toBeNull();
        expect(screen.getByText(/Siempre visible en la esquina de la página/)).toBeTruthy();
    });

    it('la vista previa muestra el chat abierto o solo la burbuja con el globo, y sigue lo que se escribe', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        const panel = () => preview.querySelector('[data-chat-panel]');
        expect(panel()).not.toBeNull();
        expect(within(preview).getByText('¡Hola! ¿En qué te ayudo?')).toBeTruthy();
        expect(within(preview).getByText('WhatsApp')).toBeTruthy();
        expect(preview.querySelector('[data-chat-bubble]')?.getAttribute('style')).toContain('background: rgb(79, 70, 229)');

        fireEvent.change(screen.getByLabelText('Título'), { target: { value: 'Habla con Sofía' } });
        expect(within(preview).getByText('Habla con Sofía')).toBeTruthy();
        fireEvent.click(screen.getByRole('checkbox', { name: /Seguir por WhatsApp/ }));
        expect(within(preview).queryByText('WhatsApp')).toBeNull();

        const state = within(preview).getByRole('combobox', { name: 'Momento de la vista previa' });
        expect(within(state).getAllByRole('option').map((o) => o.textContent)).toEqual(['Chat abierto', 'Solo la burbuja']);
        fireEvent.change(state, { target: { value: 'chat_closed' } });
        expect(panel()).toBeNull();
        expect(preview.querySelector('[data-chat-teaser]')?.textContent).toBe('¿Te ayudo a elegir?');

        // Sin la apertura cuando duda, la burbuja sola.
        fireEvent.click(screen.getByRole('checkbox', { name: 'Mostrar el globo' }));
        expect(preview.querySelector('[data-chat-teaser]')).toBeNull();
        expect(screen.queryByLabelText('Texto del globo')).toBeNull();
    });

    it('el color y la posición cambian la burbuja', async () => {
        renderEditor();
        const color = await screen.findByLabelText('Color de la marca');
        fireEvent.change(color, { target: { value: '#facc15' } });
        const preview = screen.getByRole('complementary', { name: 'Vista previa' });
        const bubble = () => preview.querySelector('[data-chat-bubble]');
        // Amarillo: el texto va oscuro.
        expect(bubble()?.getAttribute('style')).toContain('color: rgb(17, 24, 39)');
        expect(screen.getByRole('button', { name: 'Volver al de siempre' })).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Posición'), { target: { value: 'left' } });
        expect(bubble()?.className).toContain('igr:left-3');
    });

    it('la segmentación no ofrece disparador, frecuencia ni «ya suscrito»', async () => {
        const user = userEvent.setup();
        renderEditor();
        await user.click(await screen.findByRole('tab', { name: 'Segmentación' }));
        expect(await screen.findByText('Dispositivos')).toBeTruthy();
        expect(screen.queryByText('Cuándo aparece')).toBeNull();
        expect(screen.queryByText('Frecuencia')).toBeNull();
        expect(screen.queryByText('No mostrar a quien ya está suscrito')).toBeNull();
    });
});

describe('el aviso del plugin desactualizado', () => {
    it('lista los sitios con un plugin anterior a la 0.1.6 con el botón para descargarlo', async () => {
        renderEditor();
        const title = await screen.findByText('Actualiza el plugin del sitio a la 0.1.6');
        const callout = title.closest('[role="status"]') as HTMLElement;
        expect(within(callout).getByText('Tienda vieja (plugin 0.1.5)')).toBeTruthy();
        expect(within(callout).getByRole('link', { name: /Descargar plugin/ })).toBeTruthy();
    });

    it('no sale si todos los sitios están al día', async () => {
        vi.mocked(api.get).mockImplementation(answer(widget, { ...options, web_chat: { min_plugin: '0.1.6', outdated_sites: [] } }));
        renderEditor();
        await screen.findByLabelText('Título');
        expect(screen.queryByText(/Actualiza el plugin del sitio/)).toBeNull();
    });

    it('con un sitio elegido solo cuenta ese', async () => {
        vi.mocked(api.get).mockImplementation(answer({ ...widget, site_id: 'site_1' }, options));
        renderEditor();
        await screen.findByLabelText('Título');
        expect(screen.queryByText(/Actualiza el plugin del sitio/)).toBeNull();
    });

    it('con un hub que todavía no manda `web_chat` en las opciones, no sale', async () => {
        const older: OnsiteOptions = { ...options };
        delete older.web_chat;
        vi.mocked(api.get).mockImplementation(answer(widget, older));
        renderEditor();
        await screen.findByLabelText('Título');
        expect(screen.queryByText(/Actualiza el plugin del sitio/)).toBeNull();
    });
});
