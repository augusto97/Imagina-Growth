import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { GuideHelpContext } from '@/features/guides/help';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AccountCard } from './AccountCard';
import type { ChannelAccount } from './api';

/* La tarjeta de un canal que no está enviando (0.77.0): el motivo en palabras y el botón que lo arregla. */

const space = (abilities: string[]) => ({ id: 'ws_1', name: 'Moda Andina', locale: 'es-CO', role: 'owner', abilities, settings: {} }) as unknown as Workspace;
const ALL = ['viewWorkspace', 'manageWorkspace', 'manageMarketing'];

const base = {
    id: 'cha_1', channel: 'whatsapp', provider: 'meta_cloud', display_name: 'WhatsApp de la tienda', identity: '+57 300 000 0000', status: 'active', is_default: true, quality_rating: 'GREEN',
    messaging_limit_tier: null, last_error: null, risk_accepted_at: null, from_email: null, from_name: null, reply_to: null, domain: null, warmup: null, caps: null, can_change_token: true,
    capabilities: { official: true, marketing: true, templates: true, free_text: true, media: true, buttons: true, rate_per_second: 80 }, webhook_url: null, created_at: null,
};
const iw = { ...base, provider: 'imagina_whats', can_change_token: false, webhook_ready: true, last_error: 'El número no está conectado en Imagina Whats (logged_out).', problem: { code: 'phone', since: null, message: 'Tu WhatsApp se desconectó de Imagina Whats.', action: 'link' } };

function show(account: object, abilities = ALL, onReconnect = vi.fn()) {
    const workspace = space(abilities);
    const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <AccountCard account={account as ChannelAccount} onTest={vi.fn()} onDns={vi.fn()} onReconnect={onReconnect} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return onReconnect;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Un canal con problemas', () => {
    it('la clave vencida: lo dice, ofrece «Cambiar token» y volver a comprobar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { ...base, problem: null }, templates: 2 });
        show({ ...base, problem: { code: 'auth', since: null, message: 'Meta ya no acepta el token de esta conexión.', action: 'token' } });
        expect(screen.getByText('Con problemas')).toBeTruthy();
        expect(screen.queryByText('Activo')).toBeNull();
        expect(screen.getByText('Meta ya no acepta el token de esta conexión.')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Cambiar token' })).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Comprobar conexión' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/sync'));
    });

    it('«Volver a conectar» lleva a donde se conecta; quien no administra sabe a quién pedirle', async () => {
        const problem = { code: 'auth', since: null, message: 'El permiso que le diste a Meta ya no sirve.', action: 'reconnect' };
        const go = show({ ...base, problem });
        await userEvent.click(screen.getByRole('button', { name: 'Volver a conectar' }));
        expect(go).toHaveBeenCalled();
        cleanup();
        show({ ...base, problem }, ['viewWorkspace']);
        expect(screen.queryByRole('button', { name: 'Volver a conectar' })).toBeNull();
        expect(screen.getByText('Pídele a quien administra el espacio de trabajo que lo revise.')).toBeTruthy();
    });

    it('«Ver cómo se arregla» abre el problema del proveedor si la guía lo tiene, y si no el común (0.81.0)', async () => {
        const seen = vi.fn();
        const inGuide = (account: object, problems: string[]) => {
            const workspace = space(ALL);
            const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
            render(
                <QueryClientProvider client={new QueryClient()}>
                    <TooltipProvider>
                        <WorkspaceContext.Provider value={{ workspace, me }}>
                            <GuideHelpContext.Provider value={{ problems, show: seen }}>
                                <AccountCard account={account as ChannelAccount} onTest={vi.fn()} onDns={vi.fn()} onReconnect={vi.fn()} />
                            </GuideHelpContext.Provider>
                        </WorkspaceContext.Provider>
                    </TooltipProvider>
                </QueryClientProvider>,
            );
        };
        const problem = { code: 'auth', since: null, message: 'Brevo ya no acepta la clave.', action: 'reconnect' };
        inGuide({ ...base, channel: 'email', provider: 'brevo', problem }, ['auth', 'brevo_auth']);
        await userEvent.click(screen.getByRole('button', { name: 'Ver cómo se arregla' }));
        expect(seen).toHaveBeenLastCalledWith('brevo_auth');
        cleanup();
        inGuide({ ...base, channel: 'email', provider: 'resend', problem }, ['auth', 'brevo_auth']);
        await userEvent.click(screen.getByRole('button', { name: 'Ver cómo se arregla' }));
        expect(seen).toHaveBeenLastCalledWith('auth');
    });

    it('la restricción de Meta se muestra y se puede volver a comprobar', () => {
        show({ ...base, restriction: { message: 'Meta no te deja iniciar conversaciones hasta el 18 de noviembre.', start: true, reply: false } });
        expect(screen.getByText(/iniciar conversaciones hasta el 18 de noviembre/)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Comprobar conexión' })).toBeTruthy();
    });

    it('un canal sano no lleva ningún aviso', () => {
        show(base);
        expect(screen.getByText('Activo')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Comprobar conexión' })).toBeNull();
    });
});

describe('Volver a vincular un número de Imagina Whats', () => {
    it('muestra el QR y dice cuando quedó conectado, sin repetir el error de abajo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { state: 'waiting' } });
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { state: 'waiting', qr: 'data:image/png;base64,QUJD', code: null, failed: false } });
        show(iw);
        expect(screen.queryByText(/logged_out/)).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Vincular otra vez' }));
        await userEvent.click(await screen.findByRole('button', { name: 'Mostrar el código QR' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/relink', { method: 'qr' }));
        expect((await screen.findByRole('img', { name: 'Código QR para vincular WhatsApp' })).getAttribute('src')).toBe('data:image/png;base64,QUJD');
        get.mockResolvedValue({ data: { state: 'connected' } });
        expect(await screen.findByText(/tu WhatsApp quedó vinculado/, undefined, { timeout: 5000 })).toBeTruthy();
    }, 10_000);

    it('con el código de 8 letras, para quien está en el mismo celular', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ data: { state: 'waiting' } });
        vi.spyOn(api, 'get').mockResolvedValue({ data: { state: 'waiting', qr: null, code: 'ABCD-1234', failed: false } });
        show(iw);
        await userEvent.click(screen.getByRole('button', { name: 'Vincular otra vez' }));
        await userEvent.click(await screen.findByRole('button', { name: 'Usar un código de 8 letras' }));
        expect(await screen.findByText('ABCD-1234')).toBeTruthy();
        expect(screen.getByText(/Vincular con el número de teléfono/)).toBeTruthy();
    });

    it('sin el permiso en la clave dice qué hacer en Imagina Whats y no se queda preguntando', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ data: { state: 'no_permission', url: 'https://whats.test' } });
        const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { state: 'waiting' } });
        show(iw);
        await userEvent.click(screen.getByRole('button', { name: 'Vincular otra vez' }));
        await userEvent.click(await screen.findByRole('button', { name: 'Mostrar el código QR' }));
        expect(await screen.findByText(/no deja vincular el número desde aquí/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Abrir Imagina Whats' }).getAttribute('href')).toBe('https://whats.test');
        expect(get).not.toHaveBeenCalled();
    });
});
