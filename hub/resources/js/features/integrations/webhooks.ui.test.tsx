import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import texts from '@/locales/es-CO/integrations.json';
import type { IntegrationsOverview, WebhookRow } from './api';
import { replaySince, webhookNotice } from './webhookHealth';

const get = vi.hoisted(() => vi.fn());
const post = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api: { get, post } }));

const { WebhooksTab } = await import('./WebhooksTab');

/* Webhooks que no se pierden por un corte (0.80.0): qué está pasando y «Reenviar los que fallaron». */

const hook: WebhookRow = {
    id: 'whk_1',
    name: 'Make',
    url: 'https://hook.make.test/x',
    events: ['order.paid'],
    include_pii: false,
    preset: null,
    status: 'active',
    consecutive_failures: 0,
    last_success_at: '2026-12-15T14:00:00Z',
    failing_since: null,
    holding: false,
    waiting: 0,
    next_probe_at: null,
    paused_reason: null,
    created_at: '2026-12-01T14:00:00Z',
};
const overview = { events: { chats: ['chat.message_received', 'chat.closed'], payments: ['payment_link.paid'] } } as unknown as IntegrationsOverview;

function show(over: Partial<WebhookRow> = {}) {
    get.mockImplementation((url: string) =>
        Promise.resolve(
            url.includes('/deliveries')
                ? {
                      data: [
                          { id: 'whd_1', event: 'order.paid', event_id: 'e1', attempt: 1, kind: 'event', state: 'held', status_code: null, duration_ms: null, error: null, next_attempt_at: null, created_at: '2026-12-15T15:00:00Z' },
                      ],
                      next_before: null,
                  }
                : { data: [{ ...hook, ...over }] },
        ),
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WebhooksTab ws="ws_1" overview={overview} />
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
});

describe('webhooks', () => {
    it('dice que el sistema no responde, cuántos avisos esperan y deja reenviar los que fallaron', async () => {
        post.mockResolvedValue({ queued: 3, more: false, data: hook });
        show({ status: 'failing', holding: true, waiting: 12, failing_since: '2026-12-15T14:00:00Z', next_probe_at: '2026-12-15T16:00:00Z' });
        expect(await screen.findByText('Tu sistema no está respondiendo')).toBeInTheDocument();
        expect(screen.getByText(/Guardamos 12 avisos y los enviamos solos cuando vuelva/)).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Ver entregas' }));
        expect(await screen.findByText('Esperando')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Reenviar los que fallaron' }));
        const since = screen.getByLabelText('Desde');
        fireEvent.change(since, { target: { value: '' } });
        expect(screen.getByRole('button', { name: 'Reenviar' })).toBeDisabled();
        fireEvent.change(since, { target: { value: '2026-12-15T08:30' } });
        fireEvent.click(screen.getByRole('button', { name: 'Reenviar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/webhooks/whk_1/replay-failed', { since: new Date('2026-12-15T08:30').toISOString() }));
        await waitFor(() => expect(screen.queryByLabelText('Desde')).not.toBeInTheDocument());
    });

    it('explica por qué se pausó solo y no ofrece reenviar hasta reactivarlo', async () => {
        show({ status: 'paused', paused_reason: 'failing' });
        expect(await screen.findByText('Lo pausamos porque estuvo varios días sin responder')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Ver entregas' }));
        await screen.findByText('Esperando');
        expect(screen.queryByRole('button', { name: 'Reenviar los que fallaron' })).not.toBeInTheDocument();
    });

    it('elige qué avisar y desde cuándo reenviar', () => {
        expect(webhookNotice(hook)).toBeNull();
        expect(webhookNotice({ ...hook, waiting: 4 })).toBe('sending');
        expect(webhookNotice({ ...hook, status: 'paused', paused_reason: null, waiting: 4 })).toBeNull();
        const now = new Date('2026-12-15T15:00:00Z');
        const at = (local: string) => new Date(local).toISOString();
        expect(at(replaySince(hook, now))).toBe('2026-12-14T15:00:00.000Z');
        expect(at(replaySince({ failing_since: '2026-12-12T10:00:00Z', last_success_at: '2026-12-12T09:59:00Z' }, now))).toBe('2026-12-12T09:59:00.000Z');
        expect(at(replaySince({ failing_since: null, last_success_at: '2026-01-01T00:00:00Z' }, now))).toBe('2026-11-15T15:00:00.000Z'); // solo se guardan 30 días
    });

    it('los permisos y los eventos nuevos tienen su texto', () => {
        for (const s of ['conversations_read', 'conversations_write', 'appointments_read', 'appointments_write', 'payments_read', 'payments_write'] as const) {
            expect(texts.integrations.scope[s]).toBeTruthy();
        }
        expect(texts.integrations.groups.chats).toBe('Chats');
        expect(texts.integrations.groups.payments).toBe('Cobros por enlace');
    });
});
