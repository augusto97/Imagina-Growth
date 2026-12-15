import { QueryClient, QueryClientProvider, type UseQueryResult } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ConversationListPane, DEFAULT_FILTERS } from '@/features/inbox/ConversationListPane';
import type { ConversationList, ConversationSummary } from '@/features/inbox/types';
import { ChatLeadReviewNotice } from './ChatLeadReview';
import type { LeadReview } from './types';

const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'useLeads', 'viewAllContacts'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const review: LeadReview = {
    suggested: [
        { conversation_id: 'cv_1', contact: { id: 'ct_1', name: 'Andrea Ruiz' }, channel: 'whatsapp', confidence: 0.9, preview: '¿Cuánto cuesta pintar un apartamento?', suggested_at: null },
    ],
    weak: [
        { lead_id: 'ld_1', contact: { id: 'ct_2', name: 'Tía Marta' }, origin: 'whatsapp', reasons: ['personal_chat'], created_at: null },
        { lead_id: 'ld_2', contact: { id: 'ct_3', name: 'Don Jorge' }, origin: 'whatsapp', reasons: ['no_purchase_intent', 'from_phonebook'], created_at: null },
    ],
};

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('leads que salen de los chats', () => {
    it('avisa qué revisar y desde la revisión confirma un chat y saca del embudo a la familia en lote', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(review);
        const post = vi.spyOn(api, 'post').mockResolvedValue({ lead_id: 'ld_9', contacts: 2, dismissed_leads: 2 });
        render(wrap(<ChatLeadReviewNotice />));

        expect(await screen.findByText('Revisa 2 leads que salieron de chats y podrían no serlo')).toBeInTheDocument();
        expect(screen.getByText('Además, 1 chat espera que confirmes si es un lead.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Revisar' }));

        const sheet = screen.getByRole('dialog', { name: 'Revisar lo que salió de los chats' });
        expect(within(sheet).getByText('«¿Cuánto cuesta pintar un apartamento?»')).toBeInTheDocument();
        expect(within(sheet).getByText('· La conversación parece personal (familia o amigos).')).toBeInTheDocument();
        expect(within(sheet).getByText('· Viene de la libreta del celular (WhatsApp Business) y nunca ha comprado.')).toBeInTheDocument();

        await user.click(within(sheet).getByRole('button', { name: 'Es lead' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/review/confirm', { conversation_id: 'cv_1' });

        await user.click(within(sheet).getByRole('checkbox', { name: 'Elegir todos' }));
        expect(within(sheet).getByText('2 elegidos')).toBeInTheDocument();
        await user.click(within(sheet).getByRole('button', { name: 'No son leads' }));
        await user.click(screen.getByRole('menuitem', { name: 'Es personal: familia o amigo' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/leads/review/dismiss', { relationship: 'personal', lead_ids: ['ld_1', 'ld_2'] });
    });

    it('sin nada que revisar no se pinta', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ suggested: [], weak: [] });
        const { container } = render(wrap(<ChatLeadReviewNotice />));
        await vi.waitFor(() => expect(get).toHaveBeenCalled());
        expect(container).toBeEmptyDOMElement();
    });
});

function conversation(patch: Partial<ConversationSummary>): ConversationSummary {
    return {
        id: 'cv_1',
        contact: { id: 'ct_1', name: 'Andrea Ruiz', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        handoff_reason: null,
        unread_count: 0,
        last_message_at: null,
        awaiting_since: null,
        window_expires_at: null,
        window_open: true,
        first_response_seconds: null,
        preview: null,
        ...patch,
    };
}

describe('bandeja: chats personales', () => {
    it('la vista «No son clientes» lleva su conteo y cada chat dice quién es o si parece personal', async () => {
        const user = userEvent.setup();
        const data: ConversationList = {
            data: [
                conversation({ id: 'cv_1', contact: { id: 'ct_1', name: 'Mamá', relationship: 'personal' }, intent: 'personal', ai_mode: 'auto' }),
                conversation({ id: 'cv_2', contact: { id: 'ct_2', name: 'Pedro', relationship: null }, labels: ['posible_personal'] }),
            ],
            next_before: null,
            counts: { mine: 0, unassigned: 0, unread: 0, personal: 3 },
        };
        const list = { data, isError: false, isPending: false } as unknown as UseQueryResult<ConversationList>;
        const change = vi.fn();
        render(wrap(<ConversationListPane selected={undefined} onSelect={() => undefined} list={list} filters={DEFAULT_FILTERS} onFiltersChange={change} />));

        // Desde la 0.59.0 «No son clientes» va en «Más vistas», con su conteo.
        await user.click(screen.getByRole('button', { name: 'Más vistas' }));
        const personal = await screen.findByRole('menuitem', { name: /No son clientes/ });
        expect(personal).toHaveTextContent('3');
        await user.click(personal);
        const update = change.mock.calls.at(-1)?.[0] as (prev: typeof DEFAULT_FILTERS) => typeof DEFAULT_FILTERS;
        expect(update(DEFAULT_FILTERS).view).toBe('personal');

        const mom = screen.getByRole('button', { name: /Mamá/ });
        expect(within(mom).getByText('Familia o amigo')).toBeInTheDocument();
        // Ni la intención repetida ni el ícono de la IA: la IA no responde a un chat personal.
        expect(within(mom).queryByText('Personal')).not.toBeInTheDocument();
        expect(within(mom).queryByRole('img', { name: /IA/ })).not.toBeInTheDocument();
        expect(within(screen.getByRole('button', { name: /Pedro/ })).getByText('¿Personal?')).toBeInTheDocument();
    });
});
