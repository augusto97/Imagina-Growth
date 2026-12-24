import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { alertBody, alertTitle, isUrgent } from '@/features/connections/alerts';
import { ConnectionAlertsNotice } from '@/features/connections/AlertsNotice';
import type { ConnectionAlert } from '@/features/connections/api';
import { channelStatus, guideMode } from '@/features/connections/hub';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { AccountCard } from './AccountCard';
import type { ChannelAccount } from './api';

/* Otro asistente contesta un número de WhatsApp (0.87.0), por ejemplo el agente de IA de Meta: la tarjeta del número, Inicio y
 * Conexiones dicen qué pasa, qué deja de llegar y los pasos para recuperarlo. */

const space = (abilities: string[]) => ({ id: 'ws_1', name: 'Moda Andina', locale: 'es-CO', timezone: 'America/Bogota', role: 'owner', abilities, settings: {} }) as unknown as Workspace;
const ALL = ['viewWorkspace', 'manageWorkspace', 'manageMarketing'];

const base = {
    id: 'cha_1', channel: 'whatsapp', provider: 'meta_cloud', display_name: 'WhatsApp de la tienda', identity: '+57 300 000 0000', status: 'active', is_default: true, quality_rating: 'GREEN',
    messaging_limit_tier: null, last_error: null, risk_accepted_at: null, from_email: null, from_name: null, reply_to: null, domain: null, warmup: null, caps: null, can_change_token: true,
    capabilities: { official: true, marketing: true, templates: true, free_text: true, media: true, buttons: true, rate_per_second: 80 }, webhook_url: null, created_at: null,
};
const taken = (over: object = {}) => ({ ...base, other_assistant: { level: 'all', since: '2026-12-23T15:20:00Z', visible: true, quiet: false, ...over } }) as unknown as ChannelAccount;

function mount(node: ReactNode, abilities = ALL) {
    const workspace = space(abilities);
    const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}
const card = (account: ChannelAccount, abilities = ALL) => mount(<AccountCard account={account} onTest={vi.fn()} onDns={vi.fn()} onReconnect={vi.fn()} />, abilities);

const alert: ConnectionAlert = {
    kind: 'channel', id: 'cha_1', provider: 'meta_whatsapp', subject: 'whatsapp', state: 'other_assistant', name: '+57 300 000 0000', expires_at: null,
    message: 'Otro asistente, por ejemplo el agente de IA de Meta, está contestando chats de este número.',
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la tarjeta de un número que contesta otro asistente', () => {
    it('dice qué pasa, qué deja de hacer y desde cuándo, y abre los pasos para recuperarlo', async () => {
        const user = userEvent.setup();
        card(taken());
        const notice = screen.getByRole('status', { name: 'Otro asistente está contestando en este número' });
        expect(notice).toHaveTextContent('Los chats que atiende se ven en tu bandeja, pero tu agente y tus automatizaciones no los responden.');
        expect(notice).toHaveTextContent('Desde el 23 de dic de 2026, 10:20');
        await user.click(within(notice).getByRole('button', { name: 'Cómo recuperarlo' }));
        const dialog = await screen.findByRole('dialog', { name: 'Cómo hacer que los chats vuelvan' });
        const steps = within(dialog).getAllByRole('listitem');
        expect(steps).toHaveLength(4);
        expect(steps[1]).toHaveTextContent('Cuentas de WhatsApp');
        expect(steps[2]).toHaveTextContent('Enrutamiento de conversaciones');
        // La app que hay que elegir lleva el nombre de la plataforma.
        expect(steps[3]).toHaveTextContent('Imagina Growth');
        expect(dialog).toHaveTextContent('hasta que pasen 24 horas sin que el cliente escriba');
        expect(dialog).toHaveTextContent('este aviso se quita solo');
        const link = within(dialog).getByRole('link', { name: 'Abrir Meta Business Suite' });
        expect(link).toHaveAttribute('href', 'https://business.facebook.com/');
        expect(link).toHaveAttribute('target', '_blank');
        await user.click(within(dialog).getByRole('button', { name: 'Listo' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('si esos chats no se ven, dice que pueden no llegar a la bandeja', () => {
        card(taken({ visible: false }));
        expect(screen.getByRole('status', { name: /Otro asistente/ })).toHaveTextContent('puede que lo que escriben esos clientes no llegue a tu bandeja');
    });

    it('cuando ya llegan algunos, lo dice tranquilo y con los mismos pasos', () => {
        card(taken({ level: 'some' }));
        const notice = screen.getByRole('status', { name: 'Otro asistente contesta algunos chats de este número' });
        expect(notice).toHaveTextContent('Los demás llegan aquí');
        expect(within(notice).getByRole('button', { name: 'Cómo recuperarlo' })).toBeTruthy();
    });

    it('«No avisarme más» para quien reparte los chats a propósito, y se puede volver atrás', async () => {
        const user = userEvent.setup();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: taken({ quiet: true }) });
        card(taken());
        await user.click(screen.getByRole('button', { name: 'No avisarme más' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/other-assistant', { quiet: true }));
        cleanup();
        card(taken({ quiet: true }));
        // Lo sigue diciendo en la tarjeta: lo que se apaga son los avisos.
        expect(screen.getByRole('status', { name: 'Otro asistente está contestando en este número' })).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Volver a avisarme' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/channels/cha_1/other-assistant', { quiet: false }));
    });

    it('quien no administra ve qué pasa y los pasos, sin apagar el aviso; un número que llega aquí no dice nada', () => {
        card(taken(), ['viewWorkspace']);
        expect(screen.getByRole('button', { name: 'Cómo recuperarlo' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'No avisarme más' })).toBeNull();
        cleanup();
        card({ ...base, other_assistant: null } as unknown as ChannelAccount);
        expect(screen.queryByText(/Otro asistente/)).toBeNull();
        cleanup();
        card(base as unknown as ChannelAccount);
        expect(screen.queryByText(/Otro asistente/)).toBeNull();
    });
});

describe('Conexiones e Inicio', () => {
    it('la tarjeta de WhatsApp pide revisar, sin abrir la lista de problemas; con «No avisarme más», no', () => {
        const status = channelStatus([taken()], 'whatsapp');
        expect(status).toEqual({ tone: 'attention', label: 'otherAssistant', detail: '+57 300 000 0000' });
        expect(i18n.t(`connections.hub.status.${status.label}`)).toBe('Contesta otro asistente');
        expect(guideMode(status, false)).toBe('closed');
        expect(channelStatus([taken({ quiet: true })], 'whatsapp').tone).toBe('on');
        expect(channelStatus([taken({ level: 'some' })], 'whatsapp').tone).toBe('on');
        // Lo que no deja enviar pesa más.
        expect(channelStatus([{ ...taken(), problem: { code: 'auth', since: null, message: 'x', action: 'token' } }], 'whatsapp').label).toBe('problem');
    });

    it('el aviso dice en qué número y abre los pasos ahí mismo', async () => {
        const user = userEvent.setup();
        expect(alertTitle(i18n.t.bind(i18n), alert)).toBe('Otro asistente está contestando en tu WhatsApp +57 300 000 0000');
        expect(alertBody(i18n.t.bind(i18n), alert)).toBe(alert.message);
        expect(isUrgent(alert)).toBe(false);
        vi.spyOn(api, 'get').mockResolvedValue({ data: [alert] });
        mount(<ConnectionAlertsNotice />);
        await user.click(await screen.findByRole('button', { name: 'Cómo recuperarlo' }));
        expect(await screen.findByRole('dialog', { name: 'Cómo hacer que los chats vuelvan' })).toBeTruthy();
    });
});
