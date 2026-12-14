import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import channels from '@/locales/es-CO/channels.json';
import type { ChannelAccount } from './api';
import { IwManualWebhook } from './IwManualWebhook';
import { abilityGroups, webhookSeen } from './iwWebhook';

/*
 * El webhook de Imagina Whats a mano (0.43.1): si el hub no puede crearlo solo, el dueño lo crea allá con la URL y los
 * eventos que le mostramos y pega aquí el secreto; la tarjeta dice cuándo llegó el último aviso.
 */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace', 'manageMarketing'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const account = {
    id: 'cha_1',
    provider: 'imagina_whats',
    webhook_url: 'https://go.test/webhooks/imagina-whats/cha_1',
    webhook_events: ['wa.message.received', 'wa.message.sent'],
} as unknown as ChannelAccount;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const renderPanel = (onSaved = vi.fn()) => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <IwManualWebhook account={account} onSaved={onSaved} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return onSaved;
};

describe('El webhook de Imagina Whats a mano', () => {
    it('muestra la URL y los eventos, y guarda el secreto pegado', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { ...account, webhook_ready: true, webhook_manual: true } });
        const onSaved = renderPanel();

        expect(screen.getByDisplayValue('https://go.test/webhooks/imagina-whats/cha_1')).toBeTruthy();
        expect(screen.getByText('wa.message.received')).toBeTruthy();
        expect(screen.getByText('wa.message.sent')).toBeTruthy();
        // Los pasos dicen qué poner en cada campo de Imagina Whats.
        expect(screen.getByText(/Nombre: Imagina Growth/)).toBeTruthy();
        expect(screen.getByText(/marca estos 2/)).toBeTruthy();
        expect(screen.getByText(/secreto una sola vez/)).toBeTruthy();
        const save = screen.getByRole<HTMLButtonElement>('button', { name: 'Guardar el secreto' });
        expect(save.disabled).toBe(true);

        fireEvent.change(screen.getByLabelText('Secreto del webhook'), { target: { value: '  whsec_123456 ' } });
        fireEvent.click(save);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/imagina-whats-webhook', { secret: 'whsec_123456' }));
        await waitFor(() => expect(onSaved).toHaveBeenCalled());
    });

    it('dice cuándo llegó el último aviso, o que falta la prueba si se conectó a mano', () => {
        const base = { provider: 'imagina_whats', status: 'active', webhook_ready: true, webhook_manual: false, webhook_seen_at: null } as const;
        expect(webhookSeen(base)).toBeNull();
        expect(webhookSeen({ ...base, webhook_seen_at: '2026-12-14T10:00:00Z' })).toBe('seen');
        expect(webhookSeen({ ...base, webhook_manual: true })).toBe('waiting');
        expect(webhookSeen({ ...base, webhook_ready: false, webhook_manual: true })).toBeNull();
        expect(webhookSeen({ ...base, status: 'disconnected', webhook_seen_at: '2026-12-14T10:00:00Z' })).toBeNull();
        expect(webhookSeen({ ...base, provider: 'zender', webhook_seen_at: '2026-12-14T10:00:00Z' })).toBeNull();
    });

    it('separa los permisos de enviar de los del webhook', () => {
        expect(abilityGroups(['account.view', 'wa.send', 'wa.read', 'wa.accounts.view', 'webhooks.view', 'webhooks.manage'])).toEqual({
            send: ['account.view', 'wa.send', 'wa.read', 'wa.accounts.view'],
            receive: ['webhooks.view', 'webhooks.manage'],
        });
        expect(abilityGroups([])).toEqual({ send: [], receive: [] });
    });

    it('la conexión explica el webhook y cómo crearlo a mano', () => {
        const iw = channels.channels.imaginaWhats as Record<string, unknown>;
        expect(iw.webhookStep as string).toContain('permisos de webhook');
        expect(iw.webhookStep as string).toContain('a mano');
        expect(iw.abilitiesSend as string).toBeTypeOf('string');
        expect(iw.abilitiesReceive as string).toContain('webhook');
        expect(iw.seen as string).toContain('{{when}}');
        const manual = iw.manual as Record<string, string>;
        for (const key of ['open', 'title', 'step1', 'url', 'events', 'step4', 'secret', 'secretHelp', 'save', 'saved', 'waiting']) {
            expect(manual[key], key).toBeTypeOf('string');
        }
    });
});
