import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AiBar } from './ChatPane';
import { ProductThumb } from './SellDialogs';
import type { ConversationDetail } from './types';

/* La barra de la IA en una sola línea (0.25.1): qué pasa en pocas palabras, la acción que toca a la vista, lo demás en
 * «Más» y el porqué y el resumen al tocar la línea. */

const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    slug: 'envios',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: true, services: false },
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function chat(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    return {
        id: 'cnv_1',
        contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'auto',
        ai_hold: null,
        handoff_reason: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: null,
        ai_agent: null,
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    };
}

function renderBar(c: ConversationDetail, agentOn = true) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(['me'], me);
    const wrap = (node: ReactNode) => (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
    return render(wrap(<AiBar c={c} agentOn={agentOn} />));
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === '/api/me' ? me : {}));
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('barra de la IA en una línea', () => {
    it('la IA caída (0.77.0): dice que no está respondiendo y que vuelve sola, no que sigue respondiendo', async () => {
        renderBar(chat({ ai_mode: 'auto', ai_hold: 'handoff', handoff_reason: 'ai_unavailable' }));
        const bar = screen.getByRole('status');
        expect(within(bar).getByText('La IA no está respondiendo ahora')).toBeTruthy();
        await userEvent.click(within(bar).getByRole('button', { name: /^La IA no está respondiendo/ }));
        expect(screen.getAllByText(/Cuando vuelva, contesta este chat/).length).toBeGreaterThan(0);
        expect(screen.queryByText(/sigue respondiendo/)).toBeNull();
    });

    it('traspaso: la frase corta, «Tomar el chat» a la vista y el resumen solo al desplegar', async () => {
        const user = userEvent.setup();
        renderBar(chat({ ai_mode: 'off', ai_hold: 'handoff', handoff_reason: 'asked_for_person', handoff_summary: 'Quiere cambiar la talla del pedido 1043.' }));
        const bar = screen.getByRole('status');
        expect(within(bar).getByText('La IA te pasó este chat')).toBeTruthy();
        expect(within(bar).getByRole('button', { name: 'Tomar el chat' })).toBeTruthy();
        expect(screen.queryByText('Quiere cambiar la talla del pedido 1043.')).toBeNull();

        const line = within(bar).getByRole('button', { name: /^La IA te pasó este chat/ });
        expect(line).toHaveAttribute('aria-expanded', 'false');
        await user.click(line);
        expect(line).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByText('Quiere cambiar la talla del pedido 1043.')).toBeTruthy();
        // El motivo, como frase.
        expect(screen.getByText('El cliente pidió hablar con alguien')).toBeTruthy();
        expect(document.getElementById(line.getAttribute('aria-controls') ?? '')).not.toBeNull();
    });

    it('pausa por el equipo: «Devolver a la IA» como acción y «Más» sin repetirla', async () => {
        const user = userEvent.setup();
        renderBar(chat({ ai_mode: 'off', ai_hold: 'team', ai_resume_at: null }));
        const bar = screen.getByRole('status');
        expect(within(bar).getByText('IA en pausa hasta que cierres el chat')).toBeTruthy();
        expect(within(bar).getByRole('button', { name: 'Devolver a la IA' })).toBeTruthy();
        expect(within(bar).queryByRole('button', { name: 'Tomar el chat' })).toBeNull();

        await user.click(within(bar).getByRole('button', { name: 'Más opciones de la IA en este chat' }));
        const items = screen.getAllByRole('menuitem').map((i) => i.textContent);
        expect(items.some((x) => x.startsWith('Devolver a la IA'))).toBe(true);
        expect(items.some((x) => x.startsWith('Solo sugerir respuestas'))).toBe(true);
        expect(items.some((x) => x.startsWith('Configurar'))).toBe(true);
    });

    it('la IA atiende: una línea con «Tomar» discreto y sin «Devolver»', () => {
        renderBar(chat());
        const bar = screen.getByRole('status');
        expect(within(bar).getByText('La IA atiende este chat')).toBeTruthy();
        expect(within(bar).getByRole('button', { name: 'Tomar el chat' })).toBeTruthy();
        expect(within(bar).queryByRole('button', { name: 'Devolver a la IA' })).toBeNull();
    });

    it('con el agente apagado, una sola línea para prenderlo', () => {
        renderBar(chat({ ai_mode: 'off' }), false);
        expect(screen.queryByRole('status')).toBeNull();
        expect(screen.getByRole('link')).toHaveAttribute('href', '/w/ws_1/bandeja/agente');
    });
});

describe('miniatura de «Vender desde el chat»', () => {
    it('una imagen que no carga pasa al ícono del producto (nada de imágenes rotas)', async () => {
        const { container, rerender } = render(<ProductThumb src="https://tienda.test/brocha.jpg" />);
        const img = container.querySelector('img');
        expect(img).not.toBeNull();
        expect(img).toHaveAttribute('referrerpolicy', 'no-referrer');
        if (img) fireEvent.error(img);
        await vi.waitFor(() => expect(container.querySelector('img')).toBeNull());
        expect(container.querySelector('svg')).not.toBeNull();
        // Otra imagen sí se intenta.
        rerender(<ProductThumb src="https://tienda.test/rodillo.jpg" />);
        expect(container.querySelector('img')).not.toBeNull();
        rerender(<ProductThumb src={null} />);
        expect(container.querySelector('img')).toBeNull();
    });
});
