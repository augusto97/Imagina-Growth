import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { Composer } from './Composer';
import type { ConversationAccount, ConversationDetail } from './types';

/* El editor compacto en el celular (0.37.1): la barra va en una sola línea. «Enviar» (y «Agregar nota» o «Guardar
 * instrucción») y «La IA sigue» se ven solo con su ícono por debajo de `sm`, sin perder su nombre para el lector de
 * pantalla; las herramientas se deslizan de lado y las acciones quedan fijas a la derecha. jsdom no aplica el CSS: se
 * revisan las clases que lo hacen. */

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
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageMarketing'],
    capabilities: { store: true, services: false },
    business_type: 'store',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const official: ConversationAccount = {
    name: 'WhatsApp',
    provider: 'meta_cloud',
    official: true,
    templates: true,
    buttons: true,
    media: true,
    media_types: ['image', 'video', 'document', 'audio'],
    options_as: 'buttons',
};

function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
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
        ai_mode: 'off',
        handoff_reason: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: { direction: 'in', text: '¿Tienen la talla M?', at: new Date().toISOString() },
        account: official,
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** Las clases de un elemento, para leerlas sin depender del orden. */
function classes(el: Element | null): string[] {
    return (el?.getAttribute('class') ?? '').split(/\s+/);
}

/** El texto del botón que en el celular no se ve (se queda para el lector de pantalla). */
function compactLabel(button: HTMLElement, text: string): HTMLElement {
    const span = Array.from(button.querySelectorAll('span')).find((s) => s.textContent === text);
    if (!span) throw new Error(`Sin el texto «${text}» en el botón`);
    return span;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path.endsWith('/inbox/quick-replies') ? { data: [] } : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : {}),
    );
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Editor compacto en el celular', () => {
    it('«Enviar» se ve solo con su ícono en el celular y con su texto desde sm', () => {
        render(wrap(<Composer c={detail()} />));
        const send = screen.getByRole('button', { name: 'Enviar' });
        // Cuadrado de 32 px en el celular; ancho normal desde sm.
        expect(classes(send)).toEqual(expect.arrayContaining(['igr:w-8', 'igr:px-0', 'igr:sm:w-auto', 'igr:sm:px-3']));
        expect(classes(compactLabel(send, 'Enviar'))).toEqual(expect.arrayContaining(['igr:sr-only', 'igr:sm:not-sr-only']));
        expect(send).toHaveAttribute('title', 'Enviar');
    });

    it('la barra no se parte en dos líneas: herramientas que se deslizan y acciones fijas a la derecha', () => {
        render(wrap(<Composer c={detail()} />));
        const send = screen.getByRole('button', { name: 'Enviar' });
        const actions = send.parentElement;
        const toolbar = actions?.parentElement ?? null;
        const tools = screen.getByRole('button', { name: 'Adjuntar' }).parentElement;

        // Las acciones (el reloj, el micrófono y «Enviar») van juntas y no se encogen.
        expect(classes(actions)).toContain('igr:shrink-0');
        expect(actions).toContainElement(screen.getByRole('button', { name: 'Enviar más tarde' }));
        expect(actions).toContainElement(screen.getByRole('button', { name: 'Grabar nota de voz' }));

        // La barra nunca envuelve y las herramientas tampoco (0.59.0, también en el escritorio): son íconos que se
        // deslizan de lado si no caben.
        expect(classes(toolbar)).not.toContain('igr:flex-wrap');
        expect(toolbar).toContainElement(tools);
        expect(classes(tools)).toEqual(expect.arrayContaining(['igr:min-w-0', 'igr:flex-1', 'igr:overflow-x-auto', 'igr:scrollbar-none']));
        expect(classes(tools)).not.toContain('igr:flex-wrap');
        expect(classes(tools)).not.toContain('igr:sm:flex-wrap');
        expect(tools).not.toContainElement(send);
    });

    it('«Cerrar» va al final de las pestañas, y en una nota le deja el sitio a «Para la IA»', async () => {
        const { unmount } = render(wrap(<Composer c={detail()} agentOn />));
        expect(classes(screen.getByRole('button', { name: 'Cerrar el chat' }))).toContain('igr:md:hidden');
        await userEvent.click(screen.getByRole('tab', { name: 'Nota interna' }));
        expect(screen.getByRole('button', { name: 'Para la IA' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Cerrar el chat' })).toBeNull();
        unmount();
        // Sin la IA cabe también en la nota.
        render(wrap(<Composer c={detail()} />));
        await userEvent.click(screen.getByRole('tab', { name: 'Nota interna' }));
        expect(screen.getByRole('button', { name: 'Cerrar el chat' })).toBeInTheDocument();
    });

    it('«La IA sigue» se ve solo con su ícono en el celular', () => {
        render(wrap(<Composer c={detail({ ai_mode: 'auto' })} agentOn />));
        const keep = screen.getByRole('button', { name: 'La IA sigue' });
        expect(keep).toHaveAttribute('aria-pressed');
        expect(classes(compactLabel(keep, 'La IA sigue'))).toEqual(expect.arrayContaining(['igr:sr-only', 'igr:sm:not-sr-only']));
        expect(classes(keep.parentElement)).toContain('igr:shrink-0');
    });

    it('en «Nota interna» el botón también queda compacto', async () => {
        render(wrap(<Composer c={detail()} />));
        await userEvent.click(screen.getByRole('tab', { name: 'Nota interna' }));
        const add = screen.getByRole('button', { name: 'Agregar nota' });
        expect(classes(add)).toEqual(expect.arrayContaining(['igr:w-8', 'igr:sm:w-auto']));
        expect(classes(compactLabel(add, 'Agregar nota'))).toEqual(expect.arrayContaining(['igr:sr-only', 'igr:sm:not-sr-only']));
    });
});
