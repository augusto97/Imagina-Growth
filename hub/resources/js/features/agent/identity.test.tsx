import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { aiPageData, pageAccount } from '@/features/comments/fixtures';
import { AgentPage } from './AgentPage';
import { defaultReview } from './reviewer';
import type { AgentSettings, AgentSettingsResponse } from './types';

/*
 * Lo de arriba del agente (0.84.0): quién es, qué está haciendo, cómo trabaja y si está prendido, una vez y en una sola pieza; en el
 * celular, en una línea. Los avisos van de a uno: el primero que haya que resolver.
 */

const SETTINGS = {
    enabled: true,
    default_mode: 'auto',
    scope: null,
    tone: null,
    persona_name: 'Sofía',
    policies: { shipping: '', returns: '', payment_methods: '', hours: '', other: '' },
    handoff_rules: { keywords: [], intents: [], on_sale: true, on_booking: true, notify_sale: true, unreadable_media: 'ask' },
    attention: { when: 'always', wait_minutes: 5, instant_out_of_hours: true, who: 'everyone', resume_hours: null },
    personality: { style: 'warm', address: 'tu', emojis: 'few', length: 'short', greeting: null },
    avatar: null,
    instructions: null,
    instruction_sections: [],
    skills: { products: true, cart: true, orders: true, loyalty: true, booking: true, qualification: true, quotes: true, knowledge: true, files: true, reviews: true, actions: true },
    follow_up: { enabled: false, steps: [4], team: true, best_hour: true, ask_permission: false, other_channels: true, paid_templates: false },
    learning: { mode: 'auto', memory: true, ask: true, organize: true },
    discount_rules: { enabled: false, coupon_code: null, min_subtotal: null, description: null },
    max_steps: 6,
    review: defaultReview('Déjame revisarlo con el equipo y ya te respondo.'),
    updated_at: null,
} as unknown as AgentSettings;

const workspace = {
    id: 'ws_1', name: 'Clínica Sonrisa', slug: 'sonrisa', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'], capabilities: { store: true, services: true }, requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@example.com', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function open({ settings = {}, response = {}, today = {}, query = '' }: { settings?: object; response?: object; today?: object; query?: string } = {}) {
    const body = {
        settings: { ...SETTINGS, ...settings }, live: { attention: SETTINGS.attention }, can_manage: true, ai_available: true, store_connected: true, whatsapp: { connected: true, name: 'Clínica' },
        channels: ['whatsapp', 'web'], services: { qualification: { sets: 1, active: 1 }, booking: { module: true, services: 2 } }, draft: { pending: 0, updated_at: null, published_at: null, version: 3 }, ...response,
    } as unknown as AgentSettingsResponse;
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/agent/settings')) return Promise.resolve(body);
        if (path.includes('/agent/today')) return Promise.resolve({ since: '2026-12-23T00:00:00-05:00', attending: 7, waiting: 2, sold: { revenue: '185000.00', orders: 2, currency: 'COP' }, first_time: false, ...today });
        if (path.includes('/agent/proposals')) return Promise.resolve({ data: [], counts: { pending: 0 }, last_review_at: null, reviewing: false, changed_since_review: false, organize: true });
        if (path.includes('/agent/agents')) return Promise.resolve({ agents: [], routing: [] });
        return new Promise(() => undefined);
    });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter initialEntries={[`/w/ws_1/bandeja/agente${query}`]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <AgentPage />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

/** En el celular (una sola columna) o en el escritorio. */
const onPhone = (phone: boolean) =>
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: phone && query.includes('767px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));

const identity = () => screen.findByRole('region', { name: 'Tu agente' });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    window.scrollTo = vi.fn();
    onPhone(false);
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('«Pruébalo»', () => {
    it('con IA deja escribirle; sin IA lo dice en una línea, sin ejemplos ni caja apagados', async () => {
        open({ query: '?seccion=probar' });
        expect(await screen.findByLabelText('Mensaje de prueba')).toBeEnabled();
        cleanup();
        open({ query: '?seccion=probar', response: { ai_available: false, ai_unavailable: 'own_key' } });
        expect(await screen.findByText('Aquí podrás escribirle como un cliente cuando la IA esté conectada.')).toBeInTheDocument();
        expect(screen.queryByLabelText('Mensaje de prueba')).toBeNull();
        expect(screen.queryAllByRole('button').filter((b) => (b as HTMLButtonElement).disabled)).toEqual([]);
    });
});

describe('quién es el agente y cómo está', () => {
    it('en cualquier sección: su nombre, qué hace, por dónde responde, cómo trabaja y el interruptor', async () => {
        open({ query: '?seccion=probar' });
        const box = await identity();
        expect(within(box).getByText('Sofía')).toBeInTheDocument();
        expect(within(box).getByText('Responde al instante, a cualquier hora.')).toBeInTheDocument();
        expect(within(box).getByRole('img', { name: 'WhatsApp' })).toBeInTheDocument();
        expect(within(box).getByRole('radio', { name: 'Responde solo' })).toBeChecked();
        expect(within(box).getByRole('switch', { name: 'Prender el agente' })).toBeChecked();
        // Lo de hoy es del resumen.
        expect(within(box).queryByText('Esperan a una persona')).toBeNull();
    });

    it('en el resumen lleva lo de hoy, y cada cifra abre sus chats', async () => {
        open();
        const box = await identity();
        expect(await within(box).findByRole('link', { name: 'Esperan a una persona: 2' })).toHaveAttribute('href', '/w/ws_1/bandeja?vista=por-atender');
        expect(within(box).getByRole('link', { name: /Vendido hoy · 2 pedidos/ })).toHaveTextContent('185.000');
    });

    it('la primera vez explica qué hace y deja elegir cómo trabaja, con lo que significa cada opción', async () => {
        open({ settings: { enabled: false, default_mode: 'off' }, today: { first_time: true } });
        const box = await identity();
        expect(await within(box).findByText(/Consulta precios y stock en vivo/)).toBeInTheDocument();
        await userEvent.click(within(box).getByRole('radio', { name: /Te sugiere respuestas/ }));
        expect(within(box).getByRole('switch', { name: 'Prender el agente' })).not.toBeChecked();
        // Prenderlo respeta lo que ya se eligió.
        await userEvent.click(within(box).getByRole('switch', { name: 'Prender el agente' }));
        expect(within(box).getByRole('radio', { name: /Te sugiere respuestas/ })).toBeChecked();
        expect(within(box).getByRole('switch', { name: 'Prender el agente' })).toBeChecked();
    });

    it('en el celular, en una línea: el nombre, cómo trabaja (se cambia tocándolo) y el interruptor', async () => {
        onPhone(true);
        open({ query: '?seccion=conocimiento' });
        const box = await identity();
        expect(within(box).queryByRole('radio')).toBeNull();
        expect(within(box).queryByText('Responde al instante, a cualquier hora.')).toBeNull();
        await userEvent.click(within(box).getByRole('button', { name: 'Cómo trabaja: Responde solo' }));
        const menu = await screen.findByRole('menu');
        expect(within(menu).getByRole('menuitemradio', { name: /Responde solo/ })).toHaveAttribute('aria-checked', 'true');
        await userEvent.click(within(menu).getByRole('menuitemradio', { name: /Te sugiere respuestas/ }));
        expect(within(box).getByRole('button', { name: 'Cómo trabaja: Te sugiere respuestas' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeInTheDocument();
    });

    it('apagado lo dice una sola vez y no ofrece cómo trabajar hasta prenderlo', async () => {
        open({ settings: { enabled: false } });
        const box = await identity();
        expect(within(box).getByText('Está apagado: tu equipo responde todos los chats.')).toBeInTheDocument();
        expect(within(box).queryByRole('radio')).toBeNull();
        expect(screen.queryByRole('status')).toBeNull();
    });
});

describe('los avisos, de a uno', () => {
    it('sin IA es lo primero: sale ese y nada más', async () => {
        open({ response: { ai_available: false, ai_unavailable: 'own_key', channels: [], store_connected: false } });
        const notice = await screen.findByRole('status');
        expect(notice).toHaveTextContent('El agente no puede responder todavía');
        expect(within(notice).getByRole('link', { name: 'Conectar mi clave de IA' })).toHaveAttribute('href', '/w/ws_1/ia');
        expect(within(await identity()).getByText('Está prendido, pero no puede responder')).toBeInTheDocument();
    });

    it('sin un canal por donde responder, dónde conectarlo; y sin tienda, lo mismo', async () => {
        open({ response: { channels: [] } });
        expect(await screen.findByRole('status')).toHaveTextContent('Conecta WhatsApp, Messenger, Instagram o el chat de tu web');
        expect(screen.getByRole('link', { name: 'Conectar un canal' })).toHaveAttribute('href', '/w/ws_1/conexiones');
        cleanup();
        open({ response: { store_connected: false } });
        expect(await screen.findByRole('status')).toHaveTextContent('Conecta tu tienda para que venda');
        expect(screen.getByRole('link', { name: 'Conectar mi tienda' })).toHaveAttribute('href', '/w/ws_1/conexiones');
    });
});

describe('«Lo que sabe»', () => {
    it('tiene una sola ayuda para empezar y un solo «Ordenar lo que sabe»', async () => {
        open({ query: '?seccion=conocimiento', response: { ai_available: false, ai_unavailable: 'own_key' } });
        expect(await screen.findByRole('link', { name: 'Hazme preguntas' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=entrenar&empezar=preguntas');
        expect(await screen.findAllByRole('button', { name: 'Ordenar lo que sabe' })).toHaveLength(1);
        // Lo único con caja y color antes del contenido es lo que impide que responda.
        expect(screen.getAllByRole('status').map((el) => el.textContent)).toEqual([expect.stringContaining('El agente no puede responder todavía')]);
        expect(screen.queryByText('¿No sabes qué poner en cada lugar?')).toBeNull();
    });
});

describe('«Comentarios en redes» (0.86.0)', () => {
    /** El hub de mentira de la pantalla y, además, cómo responde la IA en los comentarios. */
    const withComments = (data: ReturnType<typeof aiPageData>) => {
        open({ query: '?seccion=atiende' });
        const rest = vi.mocked(api.get).getMockImplementation();
        vi.mocked(api.get).mockImplementation(((path: string) => (path.endsWith('/inbox/comments/ai') ? Promise.resolve({ data }) : rest?.(path))) as typeof api.get);
    };

    it('está en «Cómo atiende»: por qué ahí habla distinto, qué hace en cada cuenta y dónde se cambia', async () => {
        withComments(aiPageData({ accounts: [pageAccount({ id: 'cha_1', name: 'Pinturas La 14', settings: { enabled: true, public: 'review' } })] }));
        await userEvent.click(await screen.findByRole('button', { name: 'Comentarios en redes' }));
        expect(await screen.findByRole('heading', { name: 'En los comentarios habla distinto' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Configurar' })).toHaveAttribute('href', '/w/ws_1/comentarios/ia');
        expect(await screen.findByText('Pinturas La 14')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Configurar la IA de Pinturas La 14' })).toHaveAttribute('href', '/w/ws_1/comentarios/ia?cuenta=cha_1');
    });

    it('sin redes conectadas, lleva a conectarlas y deja preparar cómo habla', async () => {
        withComments(aiPageData({ accounts: [] }));
        await userEvent.click(await screen.findByRole('button', { name: 'Comentarios en redes' }));
        expect(await screen.findByRole('link', { name: 'Ir a Conexiones' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=meta');
        expect(screen.getByRole('link', { name: 'Configurar' })).toHaveAttribute('href', '/w/ws_1/comentarios/ia');
    });
});

describe('quien no administra la bandeja', () => {
    it('lo ve sin controles, y dice quién lo configura', async () => {
        open({ response: { can_manage: false } });
        const box = await identity();
        expect(within(box).getByText('Sofía')).toBeInTheDocument();
        expect(within(box).getByText(/Lo configura quien administra la bandeja/)).toBeInTheDocument();
        expect(within(box).queryByRole('switch')).toBeNull();
        expect(within(box).queryByRole('radio')).toBeNull();
        expect(await within(box).findByRole('link', { name: 'Esperan a una persona: 2' })).toBeInTheDocument();
    });
});
