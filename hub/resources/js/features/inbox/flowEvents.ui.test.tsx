import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ChatMessages } from './ChatMessages';
import type { ChatEvent, ConversationDetail } from './types';

/* Lo que una automatización le hizo al chat queda en su historia, dicho en palabras y con cuál fue (0.93.0, docs/diseno/reglas-y-ritmo.md §2.3). */

const LATE = 'La automatización «Nadie contesta»';
const event = (id: number, over: Partial<ChatEvent>): ChatEvent => ({ id, kind: 'label', at: `2026-12-07T15:0${id}:00Z`, actor: { kind: 'user', name: LATE, flow: 'fl_1' }, data: {}, ...over });

function history(events: ChatEvent[], abilities: Ability[] = ['useInbox', 'viewDashboards']) {
    const workspace = { id: 'ws_1', name: 'Negocio', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities, capabilities: { store: false, services: true } } as unknown as Workspace;
    const chat = { id: 'cv_1', contact: { id: 'ct_1', name: 'Ana Ríos', relationship: null }, channel: 'whatsapp', window_state: 'open', status: 'open', assignee: null, labels: [], ai_mode: 'auto', ai_hold: null, unread_count: 0,
        last_message_at: null, window_open: true, has_more: false, notes: [], events, messages: [] } as unknown as ConversationDetail;
    render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1', name: 'Laura' }, workspaces: [workspace] } } as never}>
                    <ChatMessages c={chat} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    // Varias seguidas van recogidas: se abren para leerlas.
    const folded = screen.queryByRole('button', { name: /eventos del sistema/ });
    if (folded) fireEvent.click(folded);
    return document.body.textContent;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve({ data: [] }));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

it('dice qué hizo y su nombre la abre', () => {
    const said = history([
        event(1, { kind: 'assigned', data: { user: 'Ana', via: 'least_busy' } }),
        event(2, { kind: 'team', data: { team: 'Ventas' } }),
        event(3, { data: { labels: 'Demorado' } }),
        event(4, { data: { labels_removed: 'VIP' } }),
        event(5, { data: { labels: 'Demorado', labels_removed: 'VIP' } }),
        event(6, { kind: 'ai_mode', data: { mode: 'off' } }),
        event(7, { kind: 'status', data: { to: 'closed' } }),
    ]);
    for (const line of ['le pasó el chat a Ana', 'pasó el chat a Ventas', 'puso las etiquetas: Demorado', 'quitó las etiquetas: VIP', 'puso las etiquetas: Demorado; y quitó: VIP', 'apagó la IA en este chat', 'cerró el chat']) {
        expect(said, line).toContain(`${LATE} ${line}`);
    }
    const links = screen.getAllByRole('link', { name: LATE });
    expect(links).toHaveLength(7);
    expect(links[0]?.getAttribute('href')).toBe('/w/ws_1/flujos/fl_1');
});

it('quien no ve las automatizaciones, o una que ya no existe, no lleva a ninguna parte', () => {
    expect(history([event(1, { kind: 'status', data: { to: 'closed' } })], ['useInbox'])).toContain(`${LATE} cerró el chat`);
    expect(screen.queryByRole('link', { name: LATE })).toBeNull();
    cleanup();
    expect(history([event(1, { kind: 'status', actor: { kind: 'user', name: 'Una automatización' }, data: { to: 'closed' } })])).toContain('Una automatización cerró el chat');
    expect(screen.queryByRole('link')).toBeNull();
});

it('lo que hace la IA se sigue diciendo igual', () => {
    expect(history([event(1, { actor: { kind: 'ai', name: null }, data: { labels: 'Mayorista' } })])).toContain('La IA puso las etiquetas: Mayorista');
});
