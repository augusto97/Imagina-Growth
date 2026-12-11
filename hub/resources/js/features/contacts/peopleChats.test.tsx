import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import contactTexts from '@/locales/es-CO/contacts.json';
import inboxTexts from '@/locales/es-CO/inbox.json';
import { useToasts } from '@/stores/toast';
import { eventLine } from '@/features/inbox/lib';
import { DEFAULT_FILTERS, clearFilter, groupFromFilters, readFilters, writeFilters } from './filters';
import { filtersToParams } from './api';
import { canEnroll, ENROLL_MAX, enrollableFlows, type EnrollFlow } from './enroll';
import EnrollFlowDialog from './EnrollFlowDialog';
import { lastMessageSummary } from './list/lastMessage';
import { OptInAsk } from './OptInAsk';
import { OPTIN_STATES, optInView } from './optin';

/* Personas según los chats (0.33.0): filtros, último mensaje y guardar como grupo (K13), agregar a una automatización
 * (K11) y pedir permiso de promociones (K12). */

type Tree = { [k: string]: string | Tree };
function has(texts: Tree, path: string): boolean {
    let node: string | Tree = texts;
    for (const part of path.split('.')) {
        if (typeof node !== 'object' || !(part in node)) return false;
        node = node[part] as string | Tree;
    }
    return typeof node === 'string';
}

const workspace = {
    id: 'ws_1',
    name: 'Tienda Café',
    slug: 'cafe',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'marketing',
    abilities: ['viewWorkspace', 'manageMarketing', 'useInbox'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Luisa', email: 'luisa@cafe.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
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

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('filtros de Personas según los chats (K13)', () => {
    it('lee de la URL solo valores válidos y escribe lo que difiere', () => {
        const f = readFilters(new URLSearchParams('relationship=c_abc123def4&field=talla&field_value=M&wrote_days=7'));
        expect(f).toMatchObject({ relationship: 'c_abc123def4', field: 'talla', field_value: 'M', wrote_days: '7' });
        expect(writeFilters(f).toString()).toBe('relationship=c_abc123def4&field=talla&field_value=M&wrote_days=7');
        const bad = readFilters(new URLSearchParams('relationship=amigo&field=Talla&field_value=M&wrote_days=900'));
        expect(bad).toMatchObject({ relationship: '', field: '', field_value: '', wrote_days: '' });
        expect(filtersToParams({ ...DEFAULT_FILTERS, wrote_days: '30', relationship: 'customer' }).toString()).toBe('page=1&relationship=customer&wrote_days=30');
    });

    it('quitar el campo quita su valor; guardar como grupo pide al menos un filtro y avisa de la búsqueda', () => {
        expect(clearFilter('field')).toEqual({ field: '', field_value: '' });
        expect(clearFilter('wrote_days')).toEqual({ wrote_days: '' });
        expect(groupFromFilters({ ...DEFAULT_FILTERS, q: 'ana' })).toEqual({ ok: false, search: true });
        expect(groupFromFilters({ ...DEFAULT_FILTERS, wrote_days: '7' })).toEqual({ ok: true, search: false });
    });

    it('el último mensaje: el texto, qué mandó o solo cuándo', () => {
        expect(lastMessageSummary(null)).toBeNull();
        expect(lastMessageSummary({ text: 'Hola', type: 'text', at: '2026-12-10T10:00:00Z', channel: 'whatsapp' })).toEqual({ at: '2026-12-10T10:00:00Z', text: 'Hola' });
        expect(lastMessageSummary({ text: null, type: 'text', at: '2026-12-10T10:00:00Z', channel: 'whatsapp' })).toEqual({ at: '2026-12-10T10:00:00Z' });
        expect(lastMessageSummary({ text: null, type: 'voice', at: '2026-12-10T10:00:00Z', channel: 'whatsapp' })?.media).toBe('audio');
        expect(lastMessageSummary({ text: null, type: 'reaction', at: '2026-12-10T10:00:00Z', channel: 'whatsapp' })?.media).toBe('file');
    });
});

describe('agregar a una automatización (K11)', () => {
    const flows: EnrollFlow[] = [
        { id: 'flw_b', name: 'Bienvenida', status: 'active', trigger: { type: 'event' } },
        { id: 'flw_p', name: 'Pausada', status: 'paused', trigger: { type: 'manual' } },
        { id: 'flw_m', name: 'Seguimiento VIP', status: 'active', trigger: { type: 'manual' } },
    ];

    it('solo las activas, primero las de entrada manual; hasta 1.000 elegidas una por una', () => {
        expect(enrollableFlows(flows).map((f) => f.id)).toEqual(['flw_m', 'flw_b']);
        expect(canEnroll(['ct_1'], false)).toBe(true);
        expect(canEnroll([], false)).toBe(false);
        expect(canEnroll(['ct_1'], true)).toBe(false);
        expect(canEnroll(Array.from({ length: ENROLL_MAX + 1 }, (_, i) => `ct_${i}`), false)).toBe(false);
    });

    it('inscribe a las elegidas en la automatización y lo dice', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: flows });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ entered: 2 });
        const done = vi.fn();
        render(wrap(<EnrollFlowDialog open onOpenChange={() => undefined} contactIds={['ct_1', 'ct_2']} onDone={done} />));
        const select = await screen.findByRole('combobox', { name: 'Automatización' });
        expect([...select.querySelectorAll('option')].map((o) => o.textContent)).toEqual(['Seguimiento VIP (se agrega a mano)', 'Bienvenida']);
        await userEvent.click(screen.getByRole('button', { name: 'Agregar 2 personas' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/flows/flw_m/enroll', { contact_ids: ['ct_1', 'ct_2'] }));
        await waitFor(() => expect(done).toHaveBeenCalled());
        expect(useToasts.getState().toasts[0]?.title).toBe('2 personas entraron a «Seguimiento VIP».');
    });
});

describe('pedir permiso de promociones (K12)', () => {
    it('solo se ofrece con la ventana abierta y sin respuesta; en la bandeja calla lo que no aporta', () => {
        expect(optInView('available', 'inbox')).toBe('ask');
        expect(optInView('window_closed', 'inbox')).toBe('info');
        expect(optInView('granted', 'inbox')).toBe('hide');
        expect(optInView('granted', 'profile')).toBe('info');
        expect(optInView(undefined, 'profile')).toBe('hide');
        const missing = OPTIN_STATES.filter((s) => !has(contactTexts as Tree, `contacts.optin.state.${s}`));
        expect(missing).toEqual([]);
    });

    it('pregunta desde el chat y la historia dice quién preguntó y qué respondió', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ state: 'available', asked_at: null, conversation: 'cnv_1' });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ state: 'asked_recently', asked_at: '2026-12-11T10:00:00Z', conversation: 'cnv_1', status: 'queued', message_id: 'msg_1' });
        render(wrap(<OptInAsk source={{ kind: 'conversation', id: 'cnv_1' }} where="inbox" />));
        await userEvent.click(await screen.findByRole('button', { name: 'Pedir permiso' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/whatsapp-optin', {}));

        const base = { id: 1, at: '2026-12-11T10:00:00Z', data: {} } as const;
        expect(eventLine({ ...base, kind: 'optin_asked', actor: { kind: 'user', name: 'Luisa' } })).toEqual({ key: 'inbox.timeline.optinAsked', values: { name: 'Luisa' } });
        expect(eventLine({ ...base, kind: 'optin_answered', actor: { kind: 'contact', name: null }, data: { answer: 'yes' } })?.key).toBe('inbox.timeline.optinYes');
        for (const key of ['optinAsked', 'optinYes', 'optinNo']) expect(has(inboxTexts as Tree, `inbox.timeline.${key}`)).toBe(true);
    });

    it('en el perfil explica por qué no se puede', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ state: 'window_closed', asked_at: null, conversation: 'cnv_1' });
        render(wrap(<OptInAsk source={{ kind: 'contact', id: 'ct_1' }} where="profile" />));
        expect(await screen.findByText(/Su chat está cerrado/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Pedir permiso' })).toBeNull();
    });
});
