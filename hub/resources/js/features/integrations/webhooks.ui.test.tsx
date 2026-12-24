import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import texts from '@/locales/es-CO/integrations.json';
import type { IntegrationsOverview, WebhookRow } from './api';
import { replaySince, webhookNotice, webhookProblem } from './webhookHealth';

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

    it('«Probar» que falla se queda en la tarjeta con el código y abre la guía en su problema (0.81.0)', async () => {
        post.mockResolvedValue({ data: { id: 'whd_2', event: 'ping', event_id: 'e2', attempt: 1, kind: 'ping', state: 'failed', status_code: 404, duration_ms: 80, error: 'HTTP 404', next_attempt_at: null, created_at: '2026-12-15T15:00:00Z' } });
        show();
        const { webhooks } = texts.integrations;
        fireEvent.click(await screen.findByRole('button', { name: webhooks.ping }));
        expect(await screen.findByText(webhooks.pingFailed)).toBeInTheDocument();
        expect(screen.getByText('Tu sistema respondió con el código 404.')).toBeInTheDocument();
        // El mismo código no se repite como detalle técnico.
        expect(screen.queryByText('HTTP 404')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Ver cómo se arregla' }));
        expect(document.querySelector('[data-focused]')).toHaveTextContent('La prueba falla con código 404');
    });

    it('una prueba sin respuesta lo dice en palabras y deja el detalle técnico aparte', async () => {
        const delivery = { id: 'whd_3', event: 'ping', event_id: 'e3', attempt: 1, kind: 'ping', state: 'failed', status_code: null, duration_ms: 10000, error: 'ConnectionException: cURL error 28', next_attempt_at: null, created_at: '2026-12-15T15:00:00Z' };
        post.mockResolvedValue({ data: delivery });
        show();
        fireEvent.click(await screen.findByRole('button', { name: 'Probar' }));
        expect(await screen.findByText('Tu sistema no respondió a tiempo o no dejó conectar.')).toBeInTheDocument();
        expect(screen.getByText('ConnectionException: cURL error 28')).toBeInTheDocument();
        post.mockResolvedValue({ data: { ...delivery, error: 'dns_unresolved' } });
        fireEvent.click(screen.getByRole('button', { name: 'Probar' }));
        expect(await screen.findByText(texts.integrations.webhooks.errors.dns_unresolved)).toBeInTheDocument();
        expect(screen.queryByText('dns_unresolved')).toBeNull();
    });

    it('cada código abre el problema que lo explica', () => {
        const of = (status_code: number | null, error: string | null = null) => webhookProblem({ status_code, error });
        expect([of(401), of(403), of(404), of(410), of(301), of(422), of(500), of(null, 'timeout'), of(null, 'url_not_public')]).toEqual([
            'http_401', 'http_401', 'http_404', 'http_404', 'http_redirect', 'http_4xx', 'http_500', 'http_500', 'url_not_public',
        ]);
    });

    it('confirma antes de cambiar el secreto y dice hasta cuándo sirve el anterior (0.81.0)', async () => {
        post.mockResolvedValue({ secret: 'whsec_nuevo', previous_secret_until: '2026-12-16T14:00:00Z' });
        show();
        // «Probar» y las entregas, a la vista; lo demás, en «Más opciones».
        await userEvent.click(await screen.findByRole('button', { name: 'Más opciones de Make' }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Cambiar secreto' }));
        expect(await screen.findByText(/El de ahora sigue sirviendo 24 horas/)).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Cambiar secreto' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/webhooks/whk_1/rotate-secret'));
        expect(await screen.findByText(/^El secreto anterior sirve hasta el/)).toBeInTheDocument();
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
        for (const s of ['conversations_read', 'conversations_write', 'appointments_read', 'appointments_write', 'payments_read', 'payments_write', 'cases_read', 'cases_write'] as const) {
            expect(texts.integrations.scope[s]).toBeTruthy();
        }
        expect(texts.integrations.groups.chats).toBe('Chats');
        expect(texts.integrations.groups.payments).toBe('Cobros por enlace');
        expect(texts.integrations.groups.packages).toBe('Paquetes de sesiones');
        expect(texts.integrations.groups.cases).toBe('Casos y reclamos');
    });
});
