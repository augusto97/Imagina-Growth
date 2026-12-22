import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AccountCard } from './AccountCard';
import type { ChannelAccount } from './api';

/* La tarjeta del número en pausa o reconectándose con Meta dice qué pasa (0.75.0). */

const workspace = { id: 'ws_1', name: 'Moda Andina', locale: 'es-CO', role: 'owner', abilities: ['viewWorkspace', 'manageWorkspace', 'manageMarketing'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const number = (status: ChannelAccount['status']) =>
    ({
        id: 'cha_1', channel: 'whatsapp', provider: 'meta_cloud', display_name: 'WhatsApp de la tienda', identity: '+57 300 000 0000', status, is_default: true, quality_rating: 'GREEN',
        messaging_limit_tier: null, last_error: null, risk_accepted_at: null, from_email: null, from_name: null, reply_to: null, domain: null, warmup: null, caps: null,
        capabilities: { official: true, marketing: true, templates: true, free_text: true, media: true, buttons: true, rate_per_second: 80 }, webhook_url: null, created_at: null,
    }) as unknown as ChannelAccount;

function show(status: ChannelAccount['status']) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <AccountCard account={number(status)} onTest={vi.fn()} onDns={vi.fn()} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('El estado del número en su tarjeta', () => {
    it('en pausa: dice que se reciben los mensajes y se puede reanudar', async () => {
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: number('active') });
        show('paused');
        expect(screen.getByText('Pausado: recibes los mensajes, pero no se envía nada ni contesta la IA.')).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Más acciones' }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Reanudar' }));
        await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1', { status: 'active' }));
    });

    it('reconectándose con Meta: no dice que se desconectó, y se puede pausar', async () => {
        show('reconnecting');
        expect(screen.getByText('Reconectando con Meta')).toBeTruthy();
        expect(screen.getByText(/Sigues recibiendo, y los envíos salen solos cuando vuelva/)).toBeTruthy();
        await userEvent.click(screen.getByRole('button', { name: 'Más acciones' }));
        expect(await screen.findByRole('menuitem', { name: 'Pausar' })).toBeTruthy();
    });

    it('activo no lleva ningún aviso', () => {
        show('active');
        expect(screen.queryByText(/recibes los mensajes/)).toBeNull();
    });
});
