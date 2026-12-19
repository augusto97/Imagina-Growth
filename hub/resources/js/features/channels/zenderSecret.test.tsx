import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import channels from '@/locales/es-CO/channels.json';
import type { ChannelAccount } from './api';
import { ZenderWebhook } from './ZenderWebhook';
import { zenderSecretOk, zenderWebhookMissing } from './zenderSecret';

/*
 * El aviso de mensajes entrantes de Zender (revisión 2026-12): Zender genera el secreto del webhook y no deja escribir
 * uno propio, así que el dueño lo crea allá con la URL de la cuenta, marca solo WhatsApp y pega aquí el secreto.
 */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace', 'manageMarketing'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const account = { id: 'cha_1', provider: 'zender', webhook_url: 'https://go.test/webhooks/zender/cha_1' } as unknown as ChannelAccount;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const renderPanel = (onSaved = vi.fn()) => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <ZenderWebhook account={account} onSaved={onSaved} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return onSaved;
};

describe('El webhook de Zender', () => {
    it('muestra la URL y los pasos, y guarda el secreto que genera Zender', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { ...account, webhook_ready: true } });
        const onSaved = renderPanel();

        expect(screen.getByDisplayValue('https://go.test/webhooks/zender/cha_1')).toBeTruthy();
        expect(screen.getByText(/Tools → Webhooks/)).toBeTruthy();
        expect(screen.getByText(/marca solo WhatsApp/)).toBeTruthy();
        expect(screen.getByText(/Copy webhook secret to clipboard/)).toBeTruthy();
        const save = screen.getByRole<HTMLButtonElement>('button', { name: 'Guardar secreto' });
        expect(save.disabled).toBe(true);

        // Con espacios en medio no se deja guardar.
        fireEvent.change(screen.getByLabelText('Secreto del webhook'), { target: { value: 'abc def ghi' } });
        expect(save.disabled).toBe(true);

        fireEvent.change(screen.getByLabelText('Secreto del webhook'), { target: { value: '  zsec_123456 ' } });
        expect(save.disabled).toBe(false);
        fireEvent.click(save);
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/zender-webhook', { secret: 'zsec_123456' }));
        await waitFor(() => expect(onSaved).toHaveBeenCalled());
    });

    it('la tarjeta lo pide solo a un Zender conectado sin el secreto', () => {
        const base = { provider: 'zender', status: 'active', webhook_ready: false } as const;
        expect(zenderWebhookMissing(base)).toBe(true);
        expect(zenderWebhookMissing({ ...base, webhook_ready: true })).toBe(false);
        expect(zenderWebhookMissing({ ...base, status: 'disconnected' })).toBe(false);
        expect(zenderWebhookMissing({ ...base, provider: 'imagina_whats' })).toBe(false);
        expect(zenderWebhookMissing({ ...base, webhook_ready: null })).toBe(false);
    });

    it('el secreto lleva el largo mínimo y no tiene espacios', () => {
        expect(zenderSecretOk('1234567')).toBe(false);
        expect(zenderSecretOk(' 12345678 ')).toBe(true);
        expect(zenderSecretOk('1234 5678')).toBe(false);
        expect(zenderSecretOk('x'.repeat(256))).toBe(false);
    });

    it('la conexión avisa que solo sirve con la API anterior de Zender', () => {
        const zender = channels.channels.zender as Record<string, unknown>;
        expect(zender.legacyOnly as string).toContain('/api/send/whatsapp');
        expect(zender.legacyOnly as string).toContain('Imagina Whats');
        expect(zender).not.toHaveProperty('webhookTitle');
        const webhook = zender.webhook as Record<string, string>;
        for (const key of ['title', 'step1', 'url', 'step3', 'step4', 'secret', 'secretHelp', 'save', 'saved', 'later', 'missing', 'open']) {
            expect(webhook[key], key).toBeTypeOf('string');
        }
    });
});
