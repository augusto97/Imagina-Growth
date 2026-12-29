import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { FollowUpBar } from './FollowUpBar';
import { followUpLine, mayFollowUp, type NextFollowUp } from './followUp';
import { eventLine } from './lib';
import type { ChatEvent, ConversationDetail } from './types';

/* El seguimiento automático dentro del chat (0.73.0, modulos.md M11). */

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const NEXT: NextFollowUp = { state: 'next', step: 1, total: 3, at: '2026-12-22T20:00:00+00:00', channel: 'whatsapp', via: 'text', paid: false, reason: null };

const chat = (direction: 'in' | 'out', status = 'open') =>
    ({ id: 'cnv_1', status, channel: 'whatsapp', ai_mode: 'auto', messages: [{ id: 'msg_1', direction }], events: [] }) as unknown as ConversationDetail;

const event = (kind: ChatEvent['kind'], actor: ChatEvent['actor'], data: ChatEvent['data'] = {}): ChatEvent => ({ id: 1, kind, at: '2026-12-22T10:00:00Z', actor, data });

describe('la barra del seguimiento', () => {
    it('solo pregunta si lo último lo escribimos nosotros y el chat sigue abierto', () => {
        expect(mayFollowUp(chat('out'))).toBe(true);
        expect(mayFollowUp(chat('in'))).toBe(false);
        expect(mayFollowUp(chat('out', 'closed'))).toBe(false);
        expect(mayFollowUp({ status: 'open', messages: [] })).toBe(false);
    });

    it('dice cuándo sale, por dónde o por qué no', () => {
        expect(followUpLine(NEXT, 'whatsapp')).toMatchObject({ key: 'inbox.followUp.next', channel: null, when: NEXT.at });
        expect(followUpLine({ ...NEXT, channel: 'email', via: 'email' }, 'web')).toMatchObject({ key: 'inbox.followUp.nextVia', channel: 'email' });
        expect(followUpLine({ ...NEXT, state: 'blocked', reason: 'no_consent' }, 'whatsapp').reason).toBe('inbox.followUp.reasons.no_consent');
        expect(followUpLine({ ...NEXT, state: 'blocked', reason: 'algo_nuevo' }, 'whatsapp').reason).toBe('inbox.followUp.reasons.other');
        expect(followUpLine({ ...NEXT, state: 'stopped', reason: 'finished' }, 'whatsapp').key).toBe('inbox.followUp.stopped.finished');
        expect(followUpLine({ ...NEXT, state: 'stopped', reason: 'unverified' }, 'whatsapp').key).toBe('inbox.followUp.stopped.other');
    });

    it('la historia del chat cuenta cuál salió y quién lo detuvo', () => {
        const ai = { kind: 'ai', name: null } as const;
        const laura = { kind: 'user', name: 'Laura' } as const;
        expect(eventLine(event('follow_up', ai, { step: 2, total: 3 }))).toEqual({ key: 'inbox.timeline.followUp', values: { n: '2', total: '3', channel: '' } });
        expect(eventLine(event('follow_up', ai, { step: 3, total: 3, channel: 'email' }))?.key).toBe('inbox.timeline.followUpVia');
        expect(eventLine(event('follow_up_off', laura, { reason: 'cancelled' }))).toEqual({ key: 'inbox.timeline.followUpOff', values: { name: 'Laura' } });
        expect(eventLine(event('follow_up_off', ai, { reason: 'finished' }))?.key).toBe('inbox.timeline.followUpFinished');
        expect(eventLine(event('follow_up_off', ai, { reason: 'unsent' }))?.key).toBe('inbox.timeline.followUpStopped');
        // Saber cuándo parar (0.96.2).
        expect(eventLine(event('ai_quiet', ai, { reason: 'chat_over' }))?.key).toBe('inbox.timeline.aiQuiet');
        expect(eventLine(event('ai_quiet', ai, { reason: 'auto_message' }))?.key).toBe('inbox.timeline.aiQuietAuto');
        expect(eventLine(event('ai_quiet', { kind: 'system', name: null }, { reason: 'settled' }))?.key).toBe('inbox.timeline.aiQuietSettled');
        expect(eventLine(event('follow_up_on', laura))).toEqual({ key: 'inbox.timeline.followUpOn', values: { name: 'Laura' } });
    });

    const workspace = { id: 'ws_1', name: 'Café', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota', abilities: ['useInbox'] } as unknown as Workspace;
    const wrap = (c: ConversationDetail) =>
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <WorkspaceContext.Provider value={{ workspace, me: {} as Me }}>
                    <FollowUpBar c={c} />
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );

    it('«No hacer seguimiento» lo detiene en este chat y «Retomar» lo devuelve', async () => {
        let state: NextFollowUp = { ...NEXT, paid: true };
        const bodies: unknown[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((_url: string, init?: RequestInit) => {
                if (init?.method === 'PUT') {
                    const body = JSON.parse(init.body as string) as { active: boolean };
                    bodies.push(body);
                    state = body.active ? NEXT : { ...NEXT, state: 'stopped', at: null, channel: null, via: null, reason: 'cancelled' };
                }
                return Promise.resolve(new Response(JSON.stringify({ data: state }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
            }),
        );
        wrap(chat('out'));
        expect(await screen.findByText(/^Seguimiento 1 de 3:/)).toBeTruthy();
        expect(screen.getByText(/Meta cobra la plantilla/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'No hacer seguimiento' }));
        expect(await screen.findByText('El seguimiento automático está detenido en este chat')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Retomar' }));
        await waitFor(() => expect(screen.getByText(/^Seguimiento 1 de 3:/)).toBeTruthy());
        expect(bodies).toEqual([{ active: false }, { active: true }]);
    });

    it('si el chat espera nuestra respuesta no consulta nada', () => {
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);
        wrap(chat('in'));
        expect(fetch).not.toHaveBeenCalled();
        expect(screen.queryByRole('group')).toBeNull();
    });
});
