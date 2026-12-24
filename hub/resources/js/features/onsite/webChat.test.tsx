import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { LAUNCHER_ICONS } from './launcher';
import { chatAvatar, chatColor, chatInitial, chatOffset, chatSettings, chatShade, chatTextColor, cleanSuggestions, payload } from './model';
import { describeTargeting } from './rules';
import { templatesFor } from './templates';
import { StatsPanel } from './StatsPanel';
import type { OnsiteOptions, Targeting, WebChatStatsDetail, WidgetContent, WidgetDesign, WidgetDetail, WidgetDraft, WidgetTemplate } from './types';
import { WidgetEditorPage } from './WidgetEditorPage';

/* El chat con tu agente en «Popups y formularios» (0.21.0, rediseñado en la 0.26.0; docs/diseno/chat-web.md §3.5, §6 «SPA» y §7). */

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
    web_chat: { min_plugin: '0.1.6', outdated_sites: [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.5' }], agent_name: 'Sofía', has_whatsapp: true },
};

function answer(w: WidgetDetail, o: OnsiteOptions) {
    return (path: string) => Promise.resolve(path.endsWith('/options') ? o : path.endsWith(`/widgets/${w.id}`) ? w : path.endsWith('/me') ? me : { data: [] });
}

function renderEditor(ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/en-el-sitio/${widget.id}`]}>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>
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

    it('guardar no rompe sin campos y deja las preguntas sugeridas sin vacías ni repetidas', () => {
        const draft = { variants: [{ key: 'a', weight: 100, design, content }] } as unknown as WidgetDraft;
        expect(payload(draft).variants[0]?.content).toEqual(content);
        const withQs = { variants: [{ key: 'a', weight: 100, design, content: { ...content, suggestions: [' ¿Envían? ', '', '¿envían?', 'Precios'] } }] } as unknown as WidgetDraft;
        expect(payload(withQs).variants[0]?.content.suggestions).toEqual(['¿Envían?', 'Precios']);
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
        // El segundo tono del degradado, igual que `shade()` del navegador.
        expect(chatShade('#4f46e5', -0.25)).toBe('#3b35ac');
        expect(chatShade('#facc15', 0.25)).toBe('#fbd950');
    });

    it('un chat guardado antes de la 0.26.0 sale con los valores de fábrica', () => {
        const s = chatSettings(content, design, { launcherText: '¿Te ayudamos?', suggestions: ['A', 'B'] });
        expect(s).toMatchObject({
            mode: 'light',
            launcher: 'icon',
            launcherText: '¿Te ayudamos?',
            avatar: null,
            offsetBottom: 20,
            offsetSide: 20,
            suggestions: ['A', 'B'],
            contact: 'handoff',
            rating: true,
            sound: true,
            whatsapp: true,
            fg: '#ffffff',
        });
        // Una lista vacía guardada a propósito se respeta.
        expect(chatSettings({ ...content, suggestions: [] }, design, { launcherText: '', suggestions: ['A'] }).suggestions).toEqual([]);
    });

    it('la separación va de 8 a 160 px (vacía, 20) y la foto solo con https', () => {
        expect(chatOffset(undefined)).toBe(20);
        expect(chatOffset(0)).toBe(20);
        expect(chatOffset('abc')).toBe(20);
        expect(chatOffset(4)).toBe(8);
        expect(chatOffset(500)).toBe(160);
        expect(chatOffset(33.6)).toBe(34);
        expect(chatAvatar('http://cdn.co/sofia.png')).toBeNull();
        expect(chatAvatar('javascript:alert(1)')).toBeNull();
        expect(chatAvatar(' https://cdn.co/sofia.png ')).toBe('https://cdn.co/sofia.png');
        expect(chatInitial(' sofía')).toBe('S');
    });

    it('las preguntas sugeridas: sin vacías ni repetidas, recortadas a 60 y hasta 4', () => {
        expect(cleanSuggestions(['  a ', 'A', '', 'b', 'c', 'd', 'e'])).toEqual(['a', 'b', 'c', 'd']);
        expect(cleanSuggestions(['x'.repeat(80)])[0]).toHaveLength(60);
    });
});

/** El editor ya cargó (la barra con sus partes) y abre la parte pedida. */
async function part(name?: 'Apariencia' | 'Botón' | 'Ventana' | 'Textos' | 'Comportamiento') {
    const bar = await screen.findByRole('radiogroup', { name: 'Parte que editas' });
    if (name) fireEvent.click(within(bar).getByRole('radio', { name }));
    return bar;
}

describe('el editor del chat con tu agente', () => {
    it('trae la bienvenida, WhatsApp dentro y la apertura cuando duda; sin consentimiento ni regalo', async () => {
        renderEditor();
        const bar = await part();
        expect(within(bar).getAllByRole('radio').map((r) => r.textContent)).toEqual(['Apariencia', 'Botón', 'Ventana', 'Textos', 'Comportamiento', 'Comprobar quién es']);
        expect(screen.getByRole('radio', { name: 'Claro' }).getAttribute('aria-checked')).toBe('true');

        await part('Textos');
        expect(screen.getByLabelText('Título')).toHaveProperty('value', 'Chatea con nosotros');
        expect(screen.getByLabelText('Subtítulo')).toHaveProperty('value', 'Respondemos al instante');
        expect(screen.getByLabelText('Saludo')).toHaveProperty('value', '¡Hola! ¿En qué te ayudo?');
        expect(screen.getByLabelText('Texto de la caja')).toHaveProperty('value', 'Escribe tu mensaje…');

        await part('Botón');
        expect(screen.getByLabelText('Texto del globo')).toHaveProperty('value', '¿Te ayudo a elegir?');
        expect(screen.getByLabelText('Después de (segundos)')).toHaveProperty('value', '30');
        expect(screen.getByRole('checkbox', { name: 'Producto' })).toHaveProperty('checked', true);
        expect(screen.getByRole('checkbox', { name: 'Inicio' })).toHaveProperty('checked', false);
        // Nunca en el pago.
        expect(screen.queryByRole('checkbox', { name: /checkout|pago/i })).toBeNull();

        await part('Comportamiento');
        expect(screen.getByRole('checkbox', { name: /Seguir por WhatsApp/ })).toHaveProperty('checked', true);
        expect(screen.getAllByRole('radio', { name: 'Derecha' })[0]?.getAttribute('aria-checked')).toBe('true');
        expect(screen.getByRole('radio', { name: /Al pasar a tu equipo/ })).toHaveProperty('checked', true);
        expect(screen.getByRole('checkbox', { name: /Pedir una calificación/ })).toHaveProperty('checked', true);
        expect(screen.getByRole('checkbox', { name: /Sonido al llegar/ })).toHaveProperty('checked', true);

        expect(screen.queryByRole('tab', { name: 'Consentimiento' })).toBeNull();
        expect(screen.queryByRole('tab', { name: 'Regalo' })).toBeNull();
        // Ni variantes A/B ni campos del formulario.
        expect(screen.queryByText('Datos que pide')).toBeNull();
        fireEvent.mouseDown(screen.getByRole('tab', { name: 'Reglas' }), { button: 0 });
        fireEvent.click(screen.getByRole('tab', { name: 'Reglas' }));
        expect(await screen.findByText(/Siempre visible en la esquina de la página/)).toBeTruthy();
    });

    it('las preguntas sugeridas: las de fábrica, editar, quitar, sumar ideas y hasta 4', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        await part('Textos');
        const chips = () => Array.from(preview.querySelectorAll('[data-chat-suggestions] button')).map((b) => b.textContent);
        expect(screen.getByLabelText('Pregunta sugerida 1')).toHaveProperty('value', '¿Qué medios de pago aceptan?');
        expect(chips()).toEqual(['¿Qué medios de pago aceptan?', '¿Cuáles son sus horarios?', 'Quiero hablar con una persona']);
        // Las ideas no repiten las que ya están.
        const ideas = () => screen.getByText('Ideas para empezar').closest('div') as HTMLElement;
        expect(within(ideas()).queryByRole('button', { name: '¿Qué medios de pago aceptan?' })).toBeNull();

        fireEvent.change(screen.getByLabelText('Pregunta sugerida 2'), { target: { value: '¿Abren los domingos?' } });
        expect(chips()).toContain('¿Abren los domingos?');
        fireEvent.click(screen.getByRole('button', { name: 'Quitar «Quiero hablar con una persona»' }));
        expect(chips()).toHaveLength(2);

        fireEvent.click(within(ideas()).getByRole('button', { name: '¿Hacen envíos a mi ciudad?' }));
        fireEvent.click(within(ideas()).getByRole('button', { name: '¿Cuánto tarda el envío?' }));
        expect(chips()).toEqual(['¿Qué medios de pago aceptan?', '¿Abren los domingos?', '¿Hacen envíos a mi ciudad?', '¿Cuánto tarda el envío?']);
        expect(screen.getByRole('button', { name: 'Agregar una pregunta' })).toHaveProperty('disabled', true);
        expect(within(ideas()).getByRole('button', { name: '¿Cómo hago un cambio?' })).toHaveProperty('disabled', true);
    });

    it('la vista previa pasa por cada momento del chat', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        const panel = () => preview.querySelector('[data-chat-panel]');
        const state = within(preview).getByRole('combobox', { name: 'Momento de la vista previa' });
        expect(
            within(state)
                .getAllByRole('option')
                .map((o) => o.textContent),
        ).toEqual(['Inicio', 'Conversación', 'Con tu equipo', 'Al terminar', 'Solo la burbuja']);

        // Inicio: el título en grande, el saludo, las preguntas y la tarjeta de WhatsApp.
        expect(within(preview).getByText('Chatea con nosotros')).toBeTruthy();
        expect(within(preview).getByText('¡Hola! ¿En qué te ayudo?')).toBeTruthy();
        expect(preview.querySelector('[data-chat-whatsapp]')).not.toBeNull();
        await part('Textos');
        fireEvent.change(screen.getByLabelText('Título'), { target: { value: 'Habla con Sofía' } });
        expect(within(preview).getByText('Habla con Sofía')).toBeTruthy();

        // Cada parte muestra su momento: Comportamiento, solo la burbuja.
        await part('Comportamiento');
        expect((state as HTMLSelectElement).value).toBe('chat_closed');
        fireEvent.click(screen.getByRole('checkbox', { name: /Seguir por WhatsApp/ }));
        fireEvent.change(state, { target: { value: 'chat_home' } });
        expect(preview.querySelector('[data-chat-whatsapp]')).toBeNull();

        // Conversación de una tienda: tarjetas de producto y opciones; el contacto todavía no.
        fireEvent.change(state, { target: { value: 'chat_conversation' } });
        expect(preview.querySelectorAll('[data-chat-cards] .cd')).toHaveLength(2);
        expect(within(preview).getAllByText('Ver producto')).toHaveLength(2);
        expect(Array.from(preview.querySelectorAll('[data-chat-options] button')).map((b) => b.textContent)).toEqual(['Sí, agrégalos', 'Ver otra talla', 'Hablar con una persona']);
        expect(within(preview).queryByText('¿Seguimos por WhatsApp o correo?')).toBeNull();

        // Con tu equipo: la persona toma el chat y se pide el contacto (modo de fábrica).
        fireEvent.change(state, { target: { value: 'chat_person' } });
        expect(within(preview).getByText(/Hola, soy Carlos/)).toBeTruthy();
        expect(within(preview).getByText('¿Seguimos por WhatsApp o correo?')).toBeTruthy();

        // «Al empezar»: la tarjeta pasa a la conversación.
        fireEvent.click(screen.getByRole('radio', { name: /Al empezar/ }));
        expect(within(preview).queryByText('¿Seguimos por WhatsApp o correo?')).toBeNull();
        fireEvent.change(state, { target: { value: 'chat_conversation' } });
        expect(within(preview).getByText('¿Seguimos por WhatsApp o correo?')).toBeTruthy();

        // Al terminar: las 5 caras, o la nota si la calificación está apagada.
        fireEvent.change(state, { target: { value: 'chat_rating' } });
        expect(preview.querySelectorAll('[data-chat-rating] .rt span')).toHaveLength(5);
        fireEvent.click(screen.getByRole('checkbox', { name: /Pedir una calificación/ }));
        expect(preview.querySelector('[data-chat-rating]')).toBeNull();
        expect(within(preview).getByText(/La calificación está apagada/)).toBeTruthy();

        // Solo la burbuja (la parte Botón): la apertura cuando duda; sin ella, la burbuja sola.
        await part('Botón');
        expect((state as HTMLSelectElement).value).toBe('chat_closed');
        expect(panel()).toBeNull();
        expect(preview.querySelector('[data-chat-teaser] p')?.textContent).toBe('¿Te ayudo a elegir?');
        fireEvent.click(screen.getByRole('checkbox', { name: 'Mostrar el globo' }));
        expect(preview.querySelector('[data-chat-teaser]')).toBeNull();
        expect(screen.queryByLabelText('Texto del globo')).toBeNull();
    });

    it('la apariencia: color, tema, lado, botón con texto, foto y separación', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        const root = () => preview.querySelector('[data-chat-root]') as HTMLElement;
        expect(root().style.getPropertyValue('--c')).toBe('#4f46e5');

        fireEvent.click(screen.getByRole('button', { name: 'Usar el color #0D9488' }));
        expect(root().style.getPropertyValue('--c')).toBe('#0d9488');
        fireEvent.change(screen.getByLabelText('Color de la marca'), { target: { value: '#facc15' } });
        // Amarillo: el texto va oscuro.
        expect(root().style.getPropertyValue('--f')).toBe('#111827');
        fireEvent.click(screen.getByRole('button', { name: 'Volver al de siempre' }));
        expect(root().style.getPropertyValue('--c')).toBe('#4f46e5');

        fireEvent.click(screen.getByRole('radio', { name: 'Oscuro' }));
        expect(root().className).toContain('dk');
        fireEvent.click(screen.getByRole('radio', { name: 'Automático' }));
        expect(root().className).toContain('au');

        await part('Comportamiento');
        fireEvent.click(screen.getAllByRole('radio', { name: 'Izquierda' })[0] as HTMLElement);
        expect(root().className.split(' ')).toContain('l');
        fireEvent.change(screen.getByLabelText('Separación de abajo (px)'), { target: { value: '100' } });
        expect(root().style.getPropertyValue('--ob')).toBe('75px');
        fireEvent.change(screen.getByLabelText('Separación del lado (px)'), { target: { value: '900' } });
        expect(screen.getByLabelText('Separación del lado (px)')).toHaveProperty('value', '160');

        await part('Botón');
        expect(screen.queryByLabelText('Texto del botón')).toBeNull();
        fireEvent.click(screen.getByRole('radio', { name: 'Con texto' }));
        expect(screen.getByLabelText('Texto del botón')).toHaveProperty('value', '¿Te ayudamos?');
        expect(preview.querySelector('[data-chat-bubble]')?.textContent).toBe('¿Te ayudamos?');

        await part('Ventana');
        const photo = screen.getByLabelText('Foto de tu agente');
        fireEvent.change(photo, { target: { value: 'http://cdn.co/sofia.png' } });
        expect(photo.getAttribute('aria-invalid')).toBe('true');
        expect(screen.getByText('Tiene que ser un enlace que empiece por https://.')).toBeTruthy();
        fireEvent.change(photo, { target: { value: 'https://cdn.co/sofia.png' } });
        expect(photo.getAttribute('aria-invalid')).toBeNull();
        expect(preview.querySelector('img[src="https://cdn.co/sofia.png"]')).not.toBeNull();
    });

    it('0.59.0: el botón a la medida (ícono, imagen, forma, tamaño, colores, sombra y animación) se ve en la vista previa', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        const root = () => preview.querySelector('[data-chat-root]') as HTMLElement;
        const bubble = () => preview.querySelector('[data-chat-bubble]') as HTMLElement;
        await part('Botón');
        // El ícono de siempre es el mismo trazo que pinta el navegador.
        expect(bubble().querySelector('path')?.getAttribute('d')).toBe(LAUNCHER_ICONS.chat);
        fireEvent.click(screen.getByRole('button', { name: 'Ayuda' }));
        expect(screen.getByRole('button', { name: 'Ayuda' }).getAttribute('aria-pressed')).toBe('true');
        expect(bubble().querySelector('path')?.getAttribute('d')).toBe(LAUNCHER_ICONS.help);

        fireEvent.click(screen.getByRole('radio', { name: 'Redondeado' }));
        expect(root().style.getPropertyValue('--br')).toBe('17px');
        fireEvent.change(screen.getByLabelText('Tamaño'), { target: { value: '72' } });
        expect(root().style.getPropertyValue('--bs')).toBe('67px');
        fireEvent.change(screen.getByLabelText('Fondo del botón'), { target: { value: '#facc15' } });
        expect(root().style.getPropertyValue('--lb')).toBe('#FACC15');
        expect(root().style.getPropertyValue('--lf')).toBe('#111827');
        fireEvent.click(screen.getByRole('radio', { name: 'Marcada' }));
        expect(root().style.getPropertyValue('--sh')).toContain('rgba(0,0,0,.32)');
        fireEvent.click(screen.getByRole('radio', { name: 'Latido' }));
        expect(screen.getByLabelText('A los (segundos)')).toHaveProperty('value', '5');

        const image = screen.getByLabelText('O una imagen tuya');
        fireEvent.change(image, { target: { value: 'http://cdn.co/logo.png' } });
        expect(screen.getByText('Usa un enlace que empiece por https://.')).toBeTruthy();
        fireEvent.change(image, { target: { value: 'https://cdn.co/logo.png' } });
        expect(bubble().querySelector('img')?.getAttribute('src')).toBe('https://cdn.co/logo.png');
    });

    it('0.59.0: la ventana (tamaño, cabecera, burbujas, nombre) y los textos de las tarjetas', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        const root = () => preview.querySelector('[data-chat-root]') as HTMLElement;
        const state = within(preview).getByRole('combobox', { name: 'Momento de la vista previa' });
        await part('Ventana');
        expect((state as HTMLSelectElement).value).toBe('chat_conversation');
        fireEvent.change(screen.getByLabelText('Ancho (px)'), { target: { value: '420' } });
        // A escala del marco: 420 de 384 → 372 de 340.
        expect(root().style.getPropertyValue('--pw')).toBe('372px');
        fireEvent.change(screen.getByLabelText('Esquinas (px)'), { target: { value: '8' } });
        expect(root().style.getPropertyValue('--pr')).toBe('8px');
        fireEvent.click(screen.getByRole('radio', { name: 'Un color' }));
        expect(root().style.getPropertyValue('--hb')).toBe('#4F46E5');
        fireEvent.click(screen.getByRole('checkbox', { name: /Mantener la cabecera de color/ }));
        expect(root().className.split(' ')).toContain('ha');
        fireEvent.change(screen.getByLabelText('Del visitante'), { target: { value: '#111827' } });
        expect(root().style.getPropertyValue('--vb')).toBe('#111827');
        expect(root().style.getPropertyValue('--vf')).toBe('#FFFFFF');
        fireEvent.change(screen.getByLabelText('Nombre del agente'), { target: { value: 'Valentina' } });
        expect(within(preview).getAllByText('Valentina').length).toBeGreaterThan(0);

        await part('Textos');
        fireEvent.change(screen.getByLabelText('Título de WhatsApp'), { target: { value: '¿Hablamos por WhatsApp?' } });
        expect(within(preview).getByText('¿Hablamos por WhatsApp?')).toBeTruthy();
        expect(screen.getByLabelText('Título de la calificación').getAttribute('placeholder')).toBe('¿Cómo te atendimos?');
    });

    it('0.59.0: «en línea» según el horario suma el momento fuera de horario', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        const state = within(preview).getByRole('combobox', { name: 'Momento de la vista previa' });
        await part('Ventana');
        fireEvent.click(screen.getByRole('checkbox', { name: /Estado «en línea» según tu horario/ }));
        expect(screen.getByText(/Aún no guardas tu horario/)).toBeTruthy();
        fireEvent.change(state, { target: { value: 'chat_away' } });
        expect(within(preview).getByText('Te respondemos mañana a las 8:00')).toBeTruthy();
        expect(preview.querySelector('[data-chat-panel] .hd .dz')).not.toBeNull();
        await part('Textos');
        fireEvent.change(screen.getByLabelText('Mensaje fuera de horario'), { target: { value: 'Volvemos {cuando}' } });
        fireEvent.change(state, { target: { value: 'chat_away' } });
        expect(within(preview).getByText('Volvemos mañana a las 8:00')).toBeTruthy();
    });

    it('0.59.0: cuándo aparece, abrir solo y en qué dispositivos', async () => {
        renderEditor();
        await part('Comportamiento');
        expect(screen.queryByLabelText('Segundos')).toBeNull();
        fireEvent.click(screen.getByRole('radio', { name: 'Al cargar' }));
        const appear = screen.getAllByRole('radiogroup', { name: 'Cuándo aparece el botón' })[0] as HTMLElement;
        fireEvent.click(within(appear).getByRole('radio', { name: 'Al bajar' }));
        expect(screen.getByLabelText('Porcentaje de la página (%)')).toHaveProperty('value', '30');
        const open = screen.getByRole('radiogroup', { name: 'Abrir el chat solo' });
        fireEvent.click(within(open).getByRole('radio', { name: 'A los segundos' }));
        expect(screen.getByLabelText('Abrir a los (segundos)')).toHaveProperty('value', '10');
        const devices = screen.getByRole('radiogroup', { name: 'Dispositivos' });
        expect(within(devices).getByRole('radio', { name: 'Los dos' }).getAttribute('aria-checked')).toBe('true');
        fireEvent.click(within(devices).getByRole('radio', { name: 'Solo celular' }));
        expect(within(devices).getByRole('radio', { name: 'Solo celular' }).getAttribute('aria-checked')).toBe('true');
        fireEvent.change(screen.getByLabelText('Abajo en el celular (px)'), { target: { value: '' } });
        expect(screen.getByLabelText('Abajo en el celular (px)').getAttribute('placeholder')).toBe('20');
    });

    it('0.59.0: avisa del plugin anterior al 0.1.21 solo si se usa algo nuevo', async () => {
        const web_chat = { ...(options.web_chat as NonNullable<OnsiteOptions['web_chat']>), outdated_sites: [], style_plugin: '0.1.21', old_style_sites: [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.20' }] };
        vi.mocked(api.get).mockImplementation(answer(widget, { ...options, web_chat }));
        renderEditor();
        await part('Botón');
        expect(screen.queryByText(/para ver todas estas opciones/)).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Soporte' }));
        const title = await screen.findByText('Actualiza el plugin a la 0.1.21 para ver todas estas opciones');
        const callout = title.closest('[role="status"]') as HTMLElement;
        expect(within(callout).getByText(/Tienda vieja \(plugin 0\.1\.20\)/)).toBeTruthy();
    });

    it('avisa si «Seguir por WhatsApp» está prendido sin un WhatsApp conectado', async () => {
        vi.mocked(api.get).mockImplementation(answer(widget, { ...options, web_chat: { min_plugin: '0.1.6', outdated_sites: [], has_whatsapp: false } }));
        renderEditor();
        await part('Comportamiento');
        expect(await screen.findByText(/No tienes un número de WhatsApp conectado/)).toBeTruthy();
        fireEvent.click(screen.getByRole('checkbox', { name: /Seguir por WhatsApp/ }));
        expect(screen.queryByText(/No tienes un número de WhatsApp conectado/)).toBeNull();
    });

    it('sin permiso de la bandeja, la vista previa no deja escribir', async () => {
        renderEditor();
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        expect(within(preview).getByRole('textbox', { name: 'Escribe un mensaje de prueba' })).toHaveProperty('disabled', true);
        expect(screen.getByText(/Los mensajes son de ejemplo/)).toBeTruthy();
    });

    it('con permiso, se escribe en la vista previa y responde el agente por el canal web', async () => {
        const post = vi
            .spyOn(api, 'post')
            .mockResolvedValue({ id: 'turn_1', status: 'answered', reply: '¡Hola! Aceptamos *Nequi* y tarjeta.', handoff_reason: null, flagged: false, tool_calls: [] });
        renderEditor({ ...workspace, abilities: [...workspace.abilities, 'manageInbox'] });
        const preview = await screen.findByRole('complementary', { name: 'Vista previa' });
        expect(screen.getByText(/te responde tu agente de verdad/)).toBeTruthy();

        fireEvent.click(within(preview).getByRole('button', { name: '¿Qué medios de pago aceptan?' }));
        expect(await within(preview).findByText('Nequi')).toBeTruthy();
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/sandbox', {
            messages: [{ role: 'user', content: '¿Qué medios de pago aceptan?' }],
            config: 'draft',
            situation: { channel: 'web' },
        });
        // Ya conversando, las preguntas sugeridas se van.
        expect(preview.querySelector('[data-chat-suggestions]')).toBeNull();

        const box = within(preview).getByRole('textbox', { name: 'Escribe un mensaje de prueba' });
        fireEvent.change(box, { target: { value: '¿Y contraentrega?' } });
        fireEvent.keyDown(box, { key: 'Enter' });
        await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(2));
        expect((post.mock.calls[1]?.[1] as { messages: unknown[] }).messages).toEqual([
            { role: 'user', content: '¿Qué medios de pago aceptan?' },
            { role: 'assistant', content: '¡Hola! Aceptamos *Nequi* y tarjeta.' },
            { role: 'user', content: '¿Y contraentrega?' },
        ]);

        fireEvent.click(await within(preview).findByRole('button', { name: 'Empezar de nuevo' }));
        expect(preview.querySelector('[data-chat-suggestions]')).not.toBeNull();
    });

    it('la segmentación no ofrece disparador, frecuencia ni «ya suscrito»', async () => {
        const user = userEvent.setup();
        renderEditor();
        await user.click(await screen.findByRole('tab', { name: 'Reglas' }));
        expect(await screen.findByText('Dispositivos')).toBeTruthy();
        expect(screen.queryByText('Cuándo aparece')).toBeNull();
        expect(screen.queryByText('Frecuencia')).toBeNull();
        expect(screen.queryByText('No mostrar a quien ya está suscrito')).toBeNull();
    });
});

describe('los resultados del chat', () => {
    const stats = (totals: Partial<WebChatStatsDetail['chat']['totals']>): WebChatStatsDetail => ({
        chat: {
            range: { from: '2026-11-10T00:00:00-05:00', to: '2026-12-10T23:59:59-05:00' },
            totals: {
                chats: 40,
                ai_only: 30,
                with_team: 8,
                handoffs: 6,
                contacts: 12,
                ai_rate: 0.75,
                contact_rate: 0.3,
                ratings: 10,
                rating_avg: 4.6,
                rating_happy: 0.9,
                orders: 3,
                revenue: '540000.00',
                ...totals,
            },
            daily: [
                { date: '2026-12-09', chats: 15 },
                { date: '2026-12-10', chats: 25 },
            ],
        },
        currency: 'COP',
    });

    function renderStats(detail: WebChatStatsDetail) {
        vi.mocked(api.get).mockImplementation((path: string) => Promise.resolve(path.includes('/stats') ? detail : { data: [] }));
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        return render(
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

    it('muestra chats, lo que resolvió la IA, el equipo, los datos, la calificación y las ventas', async () => {
        renderStats(stats({}));
        expect(await screen.findByText('Los resolvió la IA')).toBeTruthy();
        expect(screen.getByText(/30 de 40 chats sin tu equipo/)).toBeTruthy();
        expect(screen.getByText('6 pasaron a una persona')).toBeTruthy();
        expect(screen.getByText('Dejaron sus datos')).toBeTruthy();
        expect(screen.getByText('4,6 de 5')).toBeTruthy();
        expect(screen.getByText(/10 calificaciones · 90\s?% contentos/)).toBeTruthy();
        expect(screen.getByText('Ventas desde el chat')).toBeTruthy();
        expect(screen.getByText('3 pedidos')).toBeTruthy();
        expect(screen.getByText('Chats por día')).toBeTruthy();
        // Sin las cifras de un popup.
        expect(screen.queryByText('Vistas')).toBeNull();
        expect(screen.queryByText('Por variante')).toBeNull();
        expect(api.get).toHaveBeenCalledWith('/api/w/ws_1/onsite/widgets/wg_chat/stats?days=30', expect.anything());
    });

    it('sin chats, explica qué va a ver y lleva a la bandeja', async () => {
        renderStats(
            stats({
                chats: 0,
                ai_only: 0,
                with_team: 0,
                handoffs: 0,
                contacts: 0,
                ai_rate: null,
                contact_rate: null,
                ratings: 0,
                rating_avg: null,
                rating_happy: null,
                orders: 0,
                revenue: '0.00',
            }),
        );
        expect(await screen.findByText('Todavía no hay chats en este periodo')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Abrir la bandeja' }).getAttribute('href')).toBe('/w/ws_1/bandeja');
    });
});

describe('el aviso del plugin desactualizado', () => {
    it('lista los sitios con un plugin anterior a la 0.1.6 con el botón para descargarlo', async () => {
        renderEditor();
        const title = await screen.findByText('Actualiza el plugin del sitio a la 0.1.6');
        const callout = title.closest('[role="status"]') as HTMLElement;
        expect(within(callout).getByText(/Tienda vieja \(plugin 0\.1\.5\)/)).toBeTruthy();
        expect(within(callout).getByRole('link', { name: /Descargar plugin/ })).toBeTruthy();
    });

    it('no sale si todos los sitios están al día', async () => {
        vi.mocked(api.get).mockImplementation(answer(widget, { ...options, web_chat: { min_plugin: '0.1.6', outdated_sites: [] } }));
        renderEditor();
        await part();
        expect(screen.queryByText(/Actualiza el plugin del sitio/)).toBeNull();
        expect(screen.queryByText(/para ver el chat nuevo/)).toBeNull();
    });

    it('con el plugin 0.1.6 o 0.1.7 dice que el sitio muestra el chat de antes', async () => {
        const web_chat = { min_plugin: '0.1.6', outdated_sites: [], redesign_plugin: '0.1.8', old_chat_sites: [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.7' }] };
        vi.mocked(api.get).mockImplementation(answer(widget, { ...options, web_chat }));
        renderEditor();
        const title = await screen.findByText('Actualiza el plugin a la 0.1.8 para ver el chat nuevo');
        const callout = title.closest('[role="status"]') as HTMLElement;
        expect(within(callout).getByText(/sigue mostrando el chat de antes/)).toBeTruthy();
        expect(within(callout).getByText(/Tienda vieja \(plugin 0\.1\.7\)/)).toBeTruthy();
        expect(within(callout).getByRole('link', { name: /Descargar plugin/ })).toBeTruthy();
    });

    it('0.32.0: con el chat nuevo pero un plugin anterior a la 0.1.11 dice que las fotos y los PDF llegan como enlace', async () => {
        const web_chat = {
            min_plugin: '0.1.6',
            outdated_sites: [],
            redesign_plugin: '0.1.8',
            old_chat_sites: [],
            media_plugin: '0.1.11',
            no_media_sites: [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.10' }],
        };
        vi.mocked(api.get).mockImplementation(answer(widget, { ...options, web_chat }));
        renderEditor();
        const title = await screen.findByText('Actualiza el plugin a la 0.1.11 para que el chat muestre fotos y PDF');
        const callout = title.closest('[role="status"]') as HTMLElement;
        expect(within(callout).getByText(/llegan como un enlace dentro del mensaje/)).toBeTruthy();
        expect(within(callout).getByText(/Tienda vieja \(plugin 0\.1\.10\)/)).toBeTruthy();
        expect(within(callout).getByRole('link', { name: /Descargar plugin/ })).toBeTruthy();
        expect(screen.queryByText(/para ver el chat nuevo/)).toBeNull();
    });

    it('0.26.1: un widget de la tienda avisa los sitios con un plugin anterior a la 0.1.9; el chat no', async () => {
        const store_widgets = { plugin: '0.1.9', old_sites: [{ id: 'site_2', name: 'Tienda vieja', plugin_version: '0.1.8' }] };
        const bar: WidgetDetail = {
            ...widget,
            kind: 'bar',
            name: 'Barra de envío gratis',
            variants: [
                {
                    key: 'a',
                    weight: 100,
                    design: { position: 'top', theme: { background: '#111827', text: '#FFFFFF', accent: '#FACC15', accent_text: '#111827' } },
                    content: { title: 'Envío gratis', body: '', fields: [], cta: 'Ver tienda', url: 'https://tienda.co/tienda/', success: '', footer: '' },
                },
            ],
        };
        vi.mocked(api.get).mockImplementation(answer(bar, { ...options, store_widgets }));
        renderEditor();
        const title = await screen.findByText('Actualiza el plugin a la 0.1.9 para que se vea como lo dejas aquí');
        const callout = title.closest('[role="status"]') as HTMLElement;
        expect(within(callout).getByText(/el clic en un elemento no lo abre/)).toBeTruthy();
        expect(within(callout).getByText(/Tienda vieja \(plugin 0\.1\.8\)/)).toBeTruthy();
        expect(within(callout).getByRole('link', { name: /Descargar plugin/ })).toBeTruthy();
        expect(screen.queryByText(/Actualiza el plugin del sitio/)).toBeNull();

        cleanup();
        vi.mocked(api.get).mockImplementation(answer(widget, { ...options, store_widgets }));
        renderEditor();
        await screen.findByText('Actualiza el plugin del sitio a la 0.1.6');
        expect(screen.queryByText(/para que se vea como lo dejas aquí/)).toBeNull();
    });

    it('con un sitio elegido solo cuenta ese', async () => {
        vi.mocked(api.get).mockImplementation(answer({ ...widget, site_id: 'site_1' }, options));
        renderEditor();
        await part();
        expect(screen.queryByText(/Actualiza el plugin del sitio/)).toBeNull();
    });

    it('con un hub que todavía no manda `web_chat` en las opciones, no sale', async () => {
        const older: OnsiteOptions = { ...options };
        delete older.web_chat;
        vi.mocked(api.get).mockImplementation(answer(widget, older));
        renderEditor();
        await part();
        expect(screen.queryByText(/Actualiza el plugin del sitio/)).toBeNull();
    });
});
