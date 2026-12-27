import { QueryClient, QueryClientProvider, type UseQueryResult } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { Composer } from './Composer';
import { ContactPanel, WebVisitorSection } from './ContactPanel';
import { ConversationListPane, DEFAULT_FILTERS } from './ConversationListPane';
import { composerMode, eventLine, INBOX_CHANNELS, visitorPresence } from './lib';
import type { ChatEvent, ContactPanelData, ConversationDetail, ConversationList, ConversationSummary } from './types';

/* El chat de la web en la bandeja (0.21.0, docs/diseno/chat-web.md §2 y §6 «SPA»). */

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
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: false, services: true },
    business_type: 'services',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andinas.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const NOW = new Date('2026-12-06T15:00:00Z');

const summary: ConversationSummary = {
    id: 'cnv_01JWEB0000000000000000000A',
    contact: { id: 'cnt_1', name: 'Visitante de la web' },
    channel: 'web',
    window_state: 'open',
    human_agent_until: null,
    status: 'open',
    assignee: null,
    labels: [],
    intent: null,
    ai_mode: 'auto',
    handoff_reason: null,
    unread_count: 1,
    last_message_at: '2026-12-06T14:59:00Z',
    awaiting_since: null,
    window_expires_at: null,
    window_open: true,
    first_response_seconds: null,
    preview: { direction: 'in', text: '¿Tienen envío a Cali?', at: '2026-12-06T14:59:00Z' },
    visitor: { online: true, last_seen_at: '2026-12-06T14:59:50Z', page: { url: 'https://tienda.co/producto/vinilo-blanco', title: 'Vinilo blanco 1 galón' }, source: 'Google orgánico' },
};

const detail: ConversationDetail = { ...summary, messages: [], has_more: false, notes: [], account: null };

const panel: ContactPanelData = {
    contact: { id: 'cnt_1', name: 'Visitante de la web', phone: null, city: 'Cali', lifecycle_stage: null, orders_count: 0, revenue_total: '0', rfm_segment: null, points: 0, tier: null, wallet: '0' },
    orders: [],
    cart: null,
    segments: [],
    last_product_viewed: null,
    origin: { ad: false, source: null, first_source: null },
    lead: null,
    ai_memory: null,
};

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

/** Lo que responde la API en estas pruebas (el chat, su perfil, los destacados y el resumen del contacto). */
function answer(conversation: ConversationDetail) {
    return (path: string) =>
        Promise.resolve(
            path.endsWith('/panel')
                ? panel
                : /\/inbox\/conversations\/cnv_[0-9A-Z]+$/.test(path)
                  ? conversation
                  : path.endsWith('/me')
                    ? me
                    : path.endsWith('/highlights')
                      ? { kind: 'services', items: [] }
                      : path.endsWith('recap')
                        ? { lines: [], source: 'fallback', generated_at: null, kind: 'services' }
                        : { data: [] },
        );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockImplementation(answer(detail));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el canal «Web» en la lógica de la bandeja', () => {
    it('se escribe libre siempre: sin plantillas ni ventana de 24 h', () => {
        expect(composerMode({ channel: 'web', window_state: 'closed', window_expires_at: null }, NOW)).toBe('free');
        expect(composerMode({ channel: 'web', window_state: 'open', window_expires_at: '2026-12-05T15:00:00Z' }, NOW)).toBe('free');
        // Los demás canales no cambian.
        expect(composerMode({ channel: 'whatsapp', window_state: 'closed', window_expires_at: null }, NOW)).toBe('template');
    });

    it('el filtro de canal lo ofrece al final', () => {
        expect(INBOX_CHANNELS).toEqual(['whatsapp', 'messenger', 'instagram', 'web', 'email']);
    });

    it('«En la web ahora», «Salió hace 12 min» o sin datos', () => {
        expect(visitorPresence({ online: true, last_seen_at: '2026-12-06T14:59:50Z' }, NOW)).toEqual({ state: 'online' });
        expect(visitorPresence({ online: false, last_seen_at: '2026-12-06T14:48:00Z' }, NOW)).toEqual({ state: 'left', minutes: 12, hours: 0, days: 0 });
        expect(visitorPresence({ online: false, last_seen_at: '2026-12-06 12:00:00' }, NOW)).toMatchObject({ state: 'left', hours: 3 });
        expect(visitorPresence({ online: false, last_seen_at: null }, NOW)).toEqual({ state: 'unknown' });
        expect(visitorPresence(null, NOW)).toEqual({ state: 'unknown' });
    });

    it('la calificación del visitante sale en la historia del chat con su cara (0.26.0)', () => {
        const rating = (score: unknown): ChatEvent => ({
            id: 9,
            kind: 'visitor_rating',
            at: '2026-12-06T15:00:00Z',
            actor: { kind: 'contact', name: null },
            data: { score } as ChatEvent['data'],
        });
        expect(eventLine(rating(5))).toEqual({ key: 'inbox.timeline.visitorRating', values: { score: '5', face: '😍' } });
        expect(eventLine(rating(1))).toEqual({ key: 'inbox.timeline.visitorRating', values: { score: '1', face: '😞' } });
        expect(i18n.t('inbox.timeline.visitorRating', { score: '4', face: '🙂' })).toBe('Calificó la atención: 🙂 4 de 5');
        expect(eventLine(rating(0))).toBeNull();
        expect(eventLine(rating(null))).toBeNull();
    });
});

describe('el canal «Web» en la pantalla', () => {
    it('la lista muestra el ícono del canal y el filtro lo ofrece', () => {
        const onFiltersChange = vi.fn();
        const list = { data: { data: [summary], next_before: null, counts: { mine: 0, unassigned: 1, unread: 1 } }, isPending: false, isError: false } as unknown as UseQueryResult<ConversationList>;
        const { container } = render(wrap(<ConversationListPane selected={undefined} onSelect={() => undefined} list={list} filters={DEFAULT_FILTERS} onFiltersChange={onFiltersChange} />));
        expect(container.querySelector('[data-conversation] [aria-label="Chat de la web"]')).not.toBeNull();

        const channel = screen.getByRole('combobox', { name: 'Canal' });
        const option = within(channel).getByRole('option', { name: 'Chat de la web' });
        expect(option).toHaveProperty('value', 'web');
        fireEvent.change(channel, { target: { value: 'web' } });
        type Filters = typeof DEFAULT_FILTERS;
        const patch = onFiltersChange.mock.calls.map((c): Filters => {
            const arg = c[0] as Filters | ((p: Filters) => Filters);
            return typeof arg === 'function' ? arg(DEFAULT_FILTERS) : arg;
        });
        expect(patch.some((f) => f.channel === 'web')).toBe(true);
    });

    it('el editor escribe libre y sin el botón de plantilla, aunque la ventana diga cerrada', async () => {
        render(wrap(<Composer c={{ ...detail, window_state: 'closed', window_open: false }} />));
        const box = await screen.findByPlaceholderText(/Escribe tu respuesta/);
        expect(box).not.toHaveProperty('disabled', true);
        expect(screen.queryByTitle('Plantilla')).toBeNull();
        expect(screen.queryByText(/Pasaron más de 24 horas/)).toBeNull();
    });

    it('el perfil del chat dice «En la web ahora», la página que mira y de dónde llegó', async () => {
        render(wrap(<ContactPanel id={summary.id} />));
        const section = await screen.findByRole('region', { name: 'Visitante de la web' });
        expect(within(section).getByText('En la web ahora')).toBeTruthy();
        const link = within(section).getByRole('link', { name: 'Vinilo blanco 1 galón' });
        expect(link.getAttribute('href')).toBe('https://tienda.co/producto/vinilo-blanco');
        expect(link.getAttribute('target')).toBe('_blank');
        expect(link.getAttribute('rel')).toContain('noopener');
        expect(within(section).getByText('Llegó desde Google orgánico')).toBeTruthy();
        // Sin WhatsApp no hay a dónde seguir.
        expect(within(section).queryByRole('link', { name: 'Seguir por WhatsApp' })).toBeNull();
    });

    it('si se fue: «Salió hace 12 min», la última página y «Seguir por WhatsApp» con su chat de WhatsApp', () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(NOW);
        try {
            render(
                wrap(
                    <WebVisitorSection
                        visitor={{ online: false, last_seen_at: '2026-12-06T14:48:00Z', page: { url: 'https://tienda.co/carrito', title: 'Carrito' }, source: null, whatsapp_conversation_id: 'cnv_01JWA00000000000000000000B' }}
                        phone="+57 300 *** 4567"
                    />,
                ),
            );
        } finally {
            vi.useRealTimers();
        }
        expect(screen.getByText('Salió hace 12 min')).toBeTruthy();
        expect(screen.getByText(/Última página/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Carrito' }).getAttribute('href')).toBe('https://tienda.co/carrito');
        expect(screen.getByRole('link', { name: 'Seguir por WhatsApp' }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_01JWA00000000000000000000B');
    });

    it('una página que no es http(s) no se vuelve enlace', () => {
        render(wrap(<WebVisitorSection visitor={{ online: true, last_seen_at: null, page: { url: 'javascript:alert(1)', title: 'Truco' }, source: null }} phone="+57 300 *** 4567" />));
        expect(screen.queryByRole('link', { name: 'Truco' })).toBeNull();
        expect(screen.getByText('Truco')).toBeTruthy();
        // Dejó su WhatsApp pero todavía no hay chat por ahí.
        expect(screen.getByText(/Tiene WhatsApp en su ficha/)).toBeTruthy();
    });

    it('en otros canales el perfil no muestra el bloque del visitante', async () => {
        vi.mocked(api.get).mockImplementation(answer({ ...detail, channel: 'whatsapp', visitor: null }));
        render(wrap(<ContactPanel id={summary.id} />));
        await screen.findByText('Visitante de la web', { selector: 'span' });
        await waitFor(() => expect(vi.mocked(api.get).mock.calls.some((c) => /\/conversations\/cnv_[0-9A-Z]+$/.test(c[0]))).toBe(true));
        expect(screen.queryByRole('region', { name: 'Visitante de la web' })).toBeNull();
    });
});
