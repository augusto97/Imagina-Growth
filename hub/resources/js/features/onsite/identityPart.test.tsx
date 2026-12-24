import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { CheckSetup, OnsiteOptions, WidgetContent, WidgetDetail } from './types';
import { WidgetEditorPage } from './WidgetEditorPage';

/* «Comprobar quién es» en la configuración del chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6 y chat-web.md §12). */

const workspace = {
    id: 'ws_1',
    name: 'Casa Lila',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'manageMarketing', 'manageWorkspace'],
    capabilities: { store: true, services: false },
    business_type: 'store',
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Laura', email: 'laura@casalila.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const widget = {
    id: 'wg_chat',
    name: 'Chat',
    kind: 'web_chat',
    status: 'active',
    live: true,
    priority: 0,
    site_id: null,
    variants_count: 1,
    gives_coupon: false,
    starts_at: null,
    ends_at: null,
    updated_at: null,
    created_at: null,
    targeting: { trigger: { type: 'immediate', value: null }, pages: { include: [], exclude: [] }, page_types: [], devices: [], utm: {}, countries: [], segments: [], frequency: { max_views: 2, cooldown_days: 7 } },
    variants: [{ key: 'a', weight: 100, design: { color: '#4f46e5' }, content: { title: 'Chatea con nosotros', whatsapp: false, verify: false, verify_actions: [] } }],
    consent_config: { channels: [], double_opt_in: false, template_id: null },
    coupon_config: { enabled: false, kind: 'percent', amount: '0', expires_in_days: 0, prefix: '', minimum_amount: null },
    quiz: null,
    ab: { auto_winner: false, winner: null },
} as unknown as WidgetDetail;

const cost = { usd: 0.002, local: 8.2, currency: 'COP', country: 'CO' };
const noNumber: CheckSetup['whatsapp'] = { state: 'none', account: null, number: null, reason: null, cost: null };
const number = (state: CheckSetup['whatsapp']['state'], more: Partial<CheckSetup['whatsapp']> = {}): CheckSetup['whatsapp'] => ({ state, account: 'cha_1', number: '+57 300 0000000', reason: null, cost, ...more });
const setup = (more: Partial<CheckSetup> = {}): CheckSetup => ({
    email: { ready: true, from: 'Casa Lila <avisos@imagina.co>' },
    whatsapp: noNumber,
    actions: [],
    minutes: 10,
    hours: 24,
    plugin: '0.1.31',
    old_sites: [],
    ...more,
});

interface Opts {
    check?: Partial<CheckSetup>;
    content?: Partial<WidgetContent>;
    ws?: Partial<Workspace>;
    url?: string;
    webChat?: Partial<NonNullable<OnsiteOptions['web_chat']>>;
}

/** Abre la configuración del chat por el enlace que lleva a esta parte. */
async function open({ check = {}, content = {}, ws = {}, url = '?parte=quien', webChat = {} }: Opts = {}) {
    const w = { ...widget, variants: [{ ...widget.variants[0], content: { ...widget.variants[0]?.content, ...content } }] } as WidgetDetail;
    const options = {
        kinds: ['web_chat'],
        templates: [],
        page_types: [],
        devices: [],
        triggers: [],
        sites: [{ id: 'site_1', name: 'Casa Lila', url: 'https://casalila.co', status: 'connected' }],
        segments: [],
        consent_texts: [],
        email_templates: [],
        categories: [],
        brands: [],
        workspace: { currency: 'COP', country: 'CO', timezone: 'America/Bogota' },
        web_chat: { min_plugin: '0.1.6', outdated_sites: [], agent_name: 'Sofía', has_whatsapp: false, check: setup(check), ...webChat },
    } as unknown as OnsiteOptions;
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.endsWith('/options') ? options : path.endsWith('/widgets/wg_chat') ? w : path.endsWith('/me') ? me : { data: [] }));
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[`/w/ws_1/en-el-sitio/wg_chat${url}`]}>
                <WorkspaceContext.Provider value={{ workspace: { ...workspace, ...ws }, me }}>
                    <TooltipProvider>
                        <Routes>
                            <Route path="/w/:ws/en-el-sitio/:widgetId" element={<WidgetEditorPage />} />
                        </Routes>
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await screen.findByText('Por dónde le llega el código');
    return screen.getByRole('switch', { name: 'Pedir un código antes de dar los datos de un cliente' });
}

const preview = () => screen.getByRole('complementary', { name: 'Vista previa' });
/** El renglón de un canal: su nombre, cómo va y el botón que lo arregla. */
const channel = (name: 'Correo' | 'WhatsApp') => screen.getByText(name, { selector: 'p' }).closest('li') as HTMLElement;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Comprobar quién es', () => {
    it('el enlace de la bandeja abre esta parte y su vista previa, también con el chat ya encendido', async () => {
        await open();
        expect(screen.getByRole('radio', { name: 'Comprobar quién es' }).getAttribute('aria-checked')).toBe('true');
        expect(within(preview()).getByText('Comprueba que eres tú')).toBeTruthy();
    });

    it('nace apagado, dice qué cambia y qué sigue igual, y se guarda con el chat', async () => {
        const toggle = await open();
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widget);
        expect(toggle.getAttribute('aria-checked')).toBe('false');
        expect(screen.getByText(/El número del pedido y el correo ya no bastan/)).toBeTruthy();
        expect(screen.getByText(/siguen igual, sin pedir nada/)).toBeTruthy();
        fireEvent.click(toggle);
        fireEvent.click(await screen.findByRole('button', { name: 'Guardar cambios' }));
        await vi.waitFor(() => expect(patch).toHaveBeenCalled());
        expect((patch.mock.calls[0]?.[1] as { variants: { content: WidgetContent }[] }).variants[0]?.content.verify).toBe(true);
    });

    it('un negocio de servicios lee de sus citas, no de pedidos', async () => {
        await open({ ws: { business_type: 'services', capabilities: { store: false, services: true } } as unknown as Partial<Workspace> });
        expect(screen.queryByText(/pedido/)).toBeNull();
        expect(screen.getByText(/ver o cambiar sus citas/)).toBeTruthy();
        expect(within(preview()).getByText('Hola, ¿a qué hora es mi cita?')).toBeTruthy();
    });

    it('con el correo listo y sin un número oficial, ofrece lo que ya sirve y lo otro como opcional', async () => {
        const toggle = await open();
        fireEvent.click(toggle);
        expect(within(channel('Correo')).getByText('Listo')).toBeTruthy();
        expect(within(channel('Correo')).getByText('Sale desde Casa Lila <avisos@imagina.co>.')).toBeTruthy();
        expect(within(channel('WhatsApp')).getByText('Opcional')).toBeTruthy();
        expect(within(channel('WhatsApp')).getByRole('link', { name: 'Conectar WhatsApp' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
        expect(screen.queryByText('Todavía no hay por dónde mandar el código')).toBeNull();
    });

    it('sin ningún camino, al encenderlo dice qué pasa mientras tanto y cómo arreglarlo', async () => {
        const toggle = await open({ check: { email: { ready: false, from: null } } });
        expect(screen.queryByText('Todavía no hay por dónde mandar el código')).toBeNull();
        fireEvent.click(toggle);
        expect(screen.getByText('Todavía no hay por dónde mandar el código')).toBeTruthy();
        expect(within(channel('Correo')).getByRole('link', { name: 'Conectar el correo' }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=email');
    });

    it('quien no administra las conexiones no ve un botón que no puede usar', async () => {
        await open({ check: { email: { ready: false, from: null } }, ws: { abilities: ['viewWorkspace', 'manageMarketing'] } as unknown as Partial<Workspace> });
        expect(screen.queryByRole('link', { name: 'Conectar el correo' })).toBeNull();
        expect(within(channel('Correo')).getByText(/Pídele a quien administra el negocio que lo conecte/)).toBeTruthy();
    });

    it('con un número oficial, crea el mensaje con un clic, dice cuánto cuesta cada código y queda en revisión', async () => {
        await open({ check: { whatsapp: number('missing') } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: number('pending') });
        expect(within(channel('WhatsApp')).getByText(/Meta te cobra unos \$8 por cada código/)).toBeTruthy();
        fireEvent.click(within(channel('WhatsApp')).getByRole('button', { name: 'Crear el mensaje' }));
        expect(await within(channel('WhatsApp')).findByText('En revisión')).toBeTruthy();
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/wa-templates/check-code', { account: 'cha_1' });
        expect(within(channel('WhatsApp')).queryByRole('button')).toBeNull();
    });

    it('si Meta la rechazó o la pausó, dice por qué y se manda otra vez; si no la recibe, dice qué respondió', async () => {
        await open({ check: { whatsapp: number('rejected', { reason: 'el formato no es válido' }) } });
        expect(within(channel('WhatsApp')).getByText('Rechazado')).toBeTruthy();
        expect(within(channel('WhatsApp')).getByText(/el formato no es válido/)).toBeTruthy();
        vi.spyOn(api, 'post').mockRejectedValue(new Error('Meta no recibió el mensaje: falta el método de pago.'));
        fireEvent.click(within(channel('WhatsApp')).getByRole('button', { name: 'Volver a mandarlo' }));
        expect(await within(channel('WhatsApp')).findByRole('alert')).toBeTruthy();
    });

    it('con el mensaje aprobado dice desde qué número sale y sigue diciendo cuánto cuesta', async () => {
        await open({ check: { whatsapp: number('ready') } });
        expect(within(channel('WhatsApp')).getByText('Listo')).toBeTruthy();
        expect(within(channel('WhatsApp')).getByText(/Sale desde \+57 300 0000000/)).toBeTruthy();
        expect(within(channel('WhatsApp')).getByText(/unos \$8 por cada código/)).toBeTruthy();
        // La tarjeta de la vista previa ofrece los dos.
        expect(within(preview()).getByText('Escribe el correo o el WhatsApp que usas con nosotros y te mandamos un código.')).toBeTruthy();
    });

    it('sin la tasa de cambio, el costo va en dólares con sus decimales', async () => {
        await open({ check: { whatsapp: number('ready', { cost: { ...cost, local: null } }) } });
        expect(within(channel('WhatsApp')).getByText(/0,002/)).toBeTruthy();
    });

    it('las acciones propias: las que siempre esperan el código van marcadas y las demás las elige el negocio', async () => {
        const actions = [
            { key: 'cancelar', name: 'Cancelar el plan', kind: 'write', always: false },
            { key: 'mi_plan', name: 'Consultar el plan', kind: 'read', always: true },
        ];
        await open({ check: { actions }, content: { verify: true, verify_actions: ['borrada'] } });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(widget);
        const always = screen.getByRole('checkbox', { name: /Consultar el plan/ });
        expect(always).toHaveProperty('checked', true);
        expect(always).toHaveProperty('disabled', true);
        const cancel = screen.getByRole('checkbox', { name: /Cancelar el plan/ });
        expect(cancel).toHaveProperty('checked', false);
        fireEvent.click(cancel);
        fireEvent.click(await screen.findByRole('button', { name: 'Guardar cambios' }));
        await vi.waitFor(() => expect(patch).toHaveBeenCalled());
        expect((patch.mock.calls[0]?.[1] as { variants: { content: WidgetContent }[] }).variants[0]?.content.verify_actions).toEqual(['borrada', 'cancelar']);
    });

    it('apagado no pregunta por las acciones, y sin acciones no hay nada que elegir', async () => {
        const toggle = await open({ check: { actions: [{ key: 'cancelar', name: 'Cancelar el plan', kind: 'write', always: false }] } });
        expect(screen.queryByRole('checkbox', { name: /Cancelar el plan/ })).toBeNull();
        fireEvent.click(toggle);
        expect(screen.getByRole('checkbox', { name: /Cancelar el plan/ })).toBeTruthy();
    });

    it('la vista previa recorre los tres pasos con el teclado, y vuelve a empezar', async () => {
        await open();
        const p = within(preview());
        expect(p.getByText('Hola, ¿dónde va mi pedido 1045?')).toBeTruthy();
        fireEvent.click(p.getByRole('button', { name: 'Mandarme el código' }));
        expect(p.getByText('Escribe el código')).toBeTruthy();
        expect(p.getByText('Si tenemos tu correo a•••@correo.co, te llegó un código de seis números. Vence en 10 minutos.')).toBeTruthy();
        // El cursor sigue en la tarjeta: con Tab se llega al botón del paso nuevo.
        expect(document.activeElement).toBe(p.getByRole('button', { name: 'Comprobar' }));
        fireEvent.click(p.getByRole('button', { name: 'Comprobar' }));
        expect(p.getByText('Listo, ya comprobamos que eres tú.')).toBeTruthy();
        expect(p.getByText(/Tu pedido 1045/)).toBeTruthy();
        fireEvent.click(p.getByRole('button', { name: 'Empezar de nuevo' }));
        expect(p.getByText('Comprueba que eres tú')).toBeTruthy();
    });

    it('dice lo mismo que la tarjeta de verdad', () => {
        const card = readFileSync(resolve(process.cwd(), '../tracker/widgets/verify.ts'), 'utf8');
        const t = i18n.getFixedT('es-CO');
        for (const key of ['to.title', 'to.submit', 'to.later', 'code.title', 'code.submit', 'code.again', 'code.other', 'done']) {
            expect(card, key).toContain(`'${t(`chatVerify.card.${key}`)}'`);
        }
        // Las que la tarjeta arma por pedazos según sea correo o WhatsApp.
        const pieces: [string, string[]][] = [
            ['to.email', ['Escribe el ', 'correo', ' que usas con nosotros y te mandamos un código.']],
            ['to.both', ['Escribe el ', 'correo o el WhatsApp', ' que usas con nosotros y te mandamos un código.']],
            ['code.email', ['Si tenemos tu ', 'correo', ' ', 'a•••@correo.co', ', te llegó un código de seis números. Vence en ', '10', ' minutos.']],
            ['code.missingEmail', ['¿No te llegó? ', 'Revisa el correo no deseado.']],
            ['code.missingWhatsapp', ['¿No te llegó? ', 'Revisa que el número esté bien.']],
            ['code.changeEmail', ['Cambiar el ', 'correo']],
        ];
        for (const [key, parts] of pieces) {
            expect(t(`chatVerify.card.${key}`, { to: 'a•••@correo.co', minutes: 10 })).toBe(parts.join(''));
            for (const part of parts.filter((p) => p.length > 8 && !p.includes('•') && !p.includes(' o el '))) expect(card, key).toContain(part);
        }
    });

    it('con el plugin de antes, avisa que la tarjeta no sale: solo con esto encendido y nunca junto a otro aviso', async () => {
        const old = [{ id: 'site_1', name: 'Casa Lila', plugin_version: '0.1.30' }];
        const toggle = await open({ check: { old_sites: old } });
        expect(screen.queryByText(/para que salga la tarjeta/)).toBeNull();
        fireEvent.click(toggle);
        expect(screen.getByText('Actualiza el plugin a la 0.1.31 para que salga la tarjeta')).toBeTruthy();
        cleanup();
        await open({ check: { old_sites: old }, content: { verify: true }, webChat: { outdated_sites: old } });
        expect(screen.queryByText(/para que salga la tarjeta/)).toBeNull();
        expect(screen.getByText(/Actualiza el plugin del sitio a la 0.1.6/)).toBeTruthy();
    });

    it('fuera de esta parte, la vista previa ofrece ese momento solo si está encendido', async () => {
        const names = () => within(within(preview()).getByRole('combobox', { name: 'Momento de la vista previa' })).getAllByRole('option').map((o) => o.textContent);
        const toggle = await open();
        fireEvent.click(screen.getByRole('radio', { name: 'Textos' }));
        expect(names()).not.toContain('Comprobar quién es');
        fireEvent.click(screen.getByRole('radio', { name: 'Comprobar quién es' }));
        expect(names()).toContain('Comprobar quién es');
        expect(toggle).toBeTruthy();
        fireEvent.click(screen.getByRole('switch', { name: 'Pedir un código antes de dar los datos de un cliente' }));
        fireEvent.click(screen.getByRole('radio', { name: 'Textos' }));
        expect(names()).toContain('Comprobar quién es');
    });

    it('quien solo mira no puede cambiar nada, pero lee cómo está', async () => {
        const toggle = await open({ content: { verify: true }, ws: { abilities: ['viewWorkspace'] } as unknown as Partial<Workspace> });
        expect(toggle.closest('fieldset')).toHaveProperty('disabled', true);
        expect(within(channel('Correo')).getByText('Listo')).toBeTruthy();
    });
});
