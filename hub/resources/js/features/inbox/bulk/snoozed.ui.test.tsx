import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventLine } from '../lib';
import { GUEST } from '../mentions/mentions.fixtures';
import type { ChatEvent, ConversationDetail } from '../types';
import { SnoozedBar, SnoozedMark } from './Snoozed';

/* Un chat pospuesto (0.88.0) dice cuándo vuelve: en la lista, dentro del chat y en su historia. */

const workspace = { id: 'ws_1', name: 'Envíos La 14', timezone: 'America/Bogota', locale: 'es-CO', settings: {}, abilities: [], capabilities: {} } as unknown as Workspace;
const chat = (over: Partial<ConversationDetail>) => ({ id: 'cnv_1', status: 'pending', snoozed_until: '2026-11-18T14:00:00+00:00', ...over }) as ConversationDetail;
const show = (node: React.ReactNode) =>
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>{node}</WorkspaceContext.Provider>
        </QueryClientProvider>,
    );

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.useFakeTimers({ now: new Date('2026-11-17T20:00:00Z'), shouldAdvanceTime: true });
    vi.spyOn(api, 'get').mockResolvedValue({ user: { id: 'usr_1' } });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.useRealTimers();
});

describe('un chat pospuesto', () => {
    it('en la lista dice cuándo vuelve; en espera sin hora, no', () => {
        show(<SnoozedMark c={chat({})} />);
        expect(screen.getByText('Vuelve mañana a las 9:00 a. m.')).toBeInTheDocument();
        cleanup();
        const { container } = show(<SnoozedMark c={chat({ snoozed_until: null })} />);
        expect(container).toBeEmptyDOMElement();
    });

    it('en el chat también, y se puede abrir de una vez', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue(chat({ status: 'open', snoozed_until: null }));
        show(<SnoozedBar c={chat({})} />);
        expect(screen.getByRole('group', { name: 'Chat pospuesto' })).toHaveTextContent('Pospuesto: vuelve mañana a las 9:00 a. m., o antes si el cliente escribe');
        await userEvent.setup({ advanceTimers: vi.advanceTimersByTime }).click(screen.getByRole('button', { name: 'Abrirlo ya' }));
        expect(patch.mock.calls[0]?.slice(0, 2)).toEqual(['/api/w/ws_1/inbox/conversations/cnv_1', { status: 'open' }]);
    });

    it('a quien solo nombraron se lo dice, sin poder abrirlo: eso es de quien lo lleva', () => {
        show(<SnoozedBar c={chat({ mention: GUEST })} />);
        expect(screen.getByRole('group', { name: 'Chat pospuesto' })).toHaveTextContent('Pospuesto: vuelve mañana a las 9:00 a. m.');
        expect(screen.queryByRole('button', { name: 'Abrirlo ya' })).toBeNull();
    });

    it('ya abierto o cerrado, no dice nada aunque el dato siga ahí', () => {
        const { container } = show(<SnoozedBar c={chat({ status: 'open' })} />);
        expect(container).toBeEmptyDOMElement();
    });

    it('la historia dice quién lo pospuso y hasta cuándo; «En espera» a mano sigue igual', () => {
        const event = (data: ChatEvent['data']): ChatEvent => ({ id: 1, kind: 'status', at: '2026-11-17T20:00:00Z', actor: { kind: 'user', name: 'Laura' }, data });
        expect(eventLine(event({ from: 'open', to: 'pending', until: '2026-11-18T14:00:00+00:00' }))).toEqual({ key: 'inboxBulk.event.snoozed', values: { name: 'Laura', when: '2026-11-18T14:00:00+00:00' } });
        // Ya estaba en espera y se le cambió la hora.
        expect(eventLine(event({ from: 'pending', to: 'pending', until: '2026-11-18T14:00:00+00:00' }))?.key).toBe('inboxBulk.event.snoozed');
        expect(eventLine(event({ from: 'open', to: 'pending' }))?.key).toBe('inbox.timeline.pending');
    });
});
