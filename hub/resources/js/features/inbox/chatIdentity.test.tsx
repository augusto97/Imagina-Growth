import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ChatActionDialogs, ChatActionsMenu, type OpenAction } from './ChatActionsMenu';
import { ChatIdentityLine } from './ChatIdentityLine';
import { ChatMessages } from './ChatMessages';
import { identityLine } from './chatIdentity';
import { eventLine } from './lib';
import type { ChatActionBlock, ChatActions, ChatEvent, ChatIdentity, ConversationDetail } from './types';

/* «Comprobar quién es» en la bandeja (0.90.0, docs/diseno/conexiones-abiertas.md §6): la cabecera, la conversación y «Acciones». */

const workspace = {
    id: 'ws_1',
    name: 'Casa Lila',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageMarketing'],
    capabilities: { store: true, services: false },
    connections: {},
} as unknown as Workspace;

const NOW = new Date('2027-11-23T20:00:00Z');
const proven: ChatIdentity = { state: 'proven', channel: 'email', to: 'a•••@correo.co', at: '2027-11-23T15:42:00+00:00', until: '2027-11-24T15:42:00+00:00', problem: null };
const asked: ChatIdentity = { state: 'asked', channel: null, to: null, at: '2027-11-23T15:42:00+00:00', until: null, problem: null };
const detail = { id: 'cnv_1', contact: { id: 'cnt_1', name: 'Visitante de la web' }, channel: 'web', status: 'open', task: null, account: null } as unknown as ConversationDetail;

const says = (identity: ChatIdentity, now = NOW) => {
    const line = identityLine(identity, 'es-CO', 'America/Bogota', now);
    return [i18n.t(line.key, line.values), i18n.t(line.help, line.helpValues)].map((s) => s.replace(/\s/g, ' '));
};
const event = (data: ChatEvent['data'], actor: ChatEvent['actor'] = { kind: 'contact', name: null }) => {
    const line = eventLine({ id: 1, kind: 'identity_check', at: '2027-11-23T15:42:00Z', actor, data });
    return line === null ? null : i18n.t(line.key, line.values);
};

const Where = () => <p data-testid="donde">{useLocation().pathname + useLocation().search}</p>;

function wrap(node: ReactNode, abilities = workspace.abilities) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: { ...workspace, abilities }, me: { user: { id: 'usr_1' } } as never }}>
                    <TooltipProvider>
                        {node}
                        <Where />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const actions = (reason: ChatActionBlock | null): ChatActions => ({
    actions: [{ key: 'identity', available: reason === null, reason }],
    ai: false,
    services: [],
    pick_preview: null,
    question_sets: [],
    identity: { preview: 'Llena la tarjeta de aquí abajo con tu correo.', widget: 'wg_1' },
});
const get = (body: ChatActions) => vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(body as never));

beforeEach(() => {
    vi.useRealTimers();
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la cabecera del chat', () => {
    it('dice que comprobó su correo, a qué hora y hasta cuándo vale', () => {
        expect(says(proven)).toEqual([
            'Comprobó su correo a las 10:42 a. m.',
            'Escribió el código que le llegó a a•••@correo.co. Ya puedes darle los datos de sus pedidos, citas y sesiones. Vale hasta mañana a las 10:42 a. m. en ese navegador.',
        ]);
        expect(says({ ...proven, channel: 'whatsapp', to: '•••567' }, new Date('2027-11-24T14:00:00Z'))[0]).toBe('Comprobó su WhatsApp ayer a las 10:42 a. m.');
    });

    it('dice si falta que termine y por qué no le llegó el código', () => {
        expect(says(asked)[0]).toBe('Está comprobando quién es');
        expect(says({ ...asked, channel: 'email', to: 'a•••@correo.co' })[1]).toContain('Le mandamos un código a a•••@correo.co');
        expect(says({ ...asked, channel: 'email', to: 'n•••@correo.co', problem: 'nobody' })).toEqual(['Ese correo no es de nadie', expect.stringContaining('No se le mandó nada ni se le dijo')]);
        expect(says({ ...asked, channel: 'whatsapp', to: '•••567', problem: 'failed' })).toEqual(['No le llegó el código', expect.stringContaining('revisa tu número en Conexiones')]);
    });

    it('en el celular cabe en dos palabras (lo demás está en la conversación); el lector de pantalla oye la frase completa', () => {
        wrap(<ChatIdentityLine identity={{ ...proven, at: new Date().toISOString(), until: new Date(Date.now() + 86_400_000).toISOString() }} />);
        expect(screen.getByText('Ya comprobó')).toHaveAttribute('aria-hidden', 'true');
        expect(screen.getByText(/^Comprobó su correo a las/)).not.toHaveAttribute('aria-hidden');
        cleanup();
        // Lo que ya es corto va una vez.
        wrap(<ChatIdentityLine identity={asked} />);
        expect(screen.getAllByText('Está comprobando quién es')).toHaveLength(1);
    });

    it('la ayuda se puede leer sin puntero', () => {
        wrap(<ChatIdentityLine identity={{ ...proven, at: new Date().toISOString(), until: new Date(Date.now() + 86_400_000).toISOString() }} />);
        expect(screen.getByTestId('chat-identity')).toHaveTextContent('Comprobó su correo a las');
        expect(screen.getByRole('button', { name: 'Qué significa' })).toHaveAccessibleDescription(expect.stringContaining('Ya puedes darle los datos'));
    });
});

describe('la conversación', () => {
    it('cada paso en una línea, con el dato tapado y de quién es', () => {
        expect(event({ state: 'asked' }, { kind: 'ai', name: null })).toBe('La IA le pidió comprobar quién es');
        expect(event({ state: 'asked' }, { kind: 'user', name: 'Laura Pérez' })).toBe('Laura Pérez le pidió comprobar quién es');
        expect(event({ state: 'verified', channel: 'email', to: 'a•••@correo.co', name: 'Ana Ruiz' })).toBe('Comprobó su correo (a•••@correo.co): es Ana Ruiz');
        expect(event({ state: 'verified', channel: 'whatsapp', to: '•••567' })).toBe('Comprobó su WhatsApp (•••567)');
        expect(event({ state: 'moved', name: 'Ana Ruiz' })).toBe('Comprobó quién es: la conversación siguió en el chat de Ana Ruiz');
        expect(event({ state: 'unsent', to: 'n•••@correo.co', reason: 'nobody' }, { kind: 'system', name: null })).toContain('ningún contacto tiene ese dato');
        expect(event({ state: 'unsent', to: 'a•••@correo.co', reason: 'suppressed' }, { kind: 'system', name: null })).toBe('El código no salió a a•••@correo.co');
        expect(event({ state: 'account', name: 'Ana Ruiz' }, { kind: 'system', name: null })).toContain('Entró en la tienda con la cuenta de Ana Ruiz');
        expect(event({ state: 'declined' })).toBe('Prefirió no comprobar quién es por ahora');
        expect(event({ state: 'algo_nuevo' })).toBeNull();
    });

    it('que ya comprobó quién es no se queda escondido entre los eventos plegados', () => {
        Element.prototype.scrollIntoView = vi.fn();
        const line = (id: number, kind: ChatEvent['kind'], data: ChatEvent['data'] = {}): ChatEvent => ({ id, kind, at: `2027-11-23T15:4${id}:00Z`, actor: { kind: 'user', name: 'Laura Pérez' }, data });
        const chat = (events: ChatEvent[]) => <ChatMessages c={{ ...detail, messages: [], notes: [], has_more: false, events }} aiAgents={[]} />;
        const checked = line(4, 'identity_check', { state: 'verified', channel: 'email', to: 'a•••@correo.co', name: 'Ana Ruiz' });
        vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
        const steps = [line(1, 'ai_mode', { mode: 'auto' }), line(2, 'ai_mode', { mode: 'paused', reason: 'team' }), line(3, 'identity_check', { state: 'asked' })];
        wrap(chat([...steps, checked]));
        expect(screen.getByRole('button', { name: /3 eventos del sistema/ })).toBeInTheDocument();
        expect(screen.getByText('Comprobó su correo (a•••@correo.co): es Ana Ruiz')).toBeInTheDocument();
        cleanup();
        // Con dos antes no llega a plegarse nada.
        wrap(chat([...steps.slice(1), checked]));
        expect(screen.queryByRole('button', { name: /eventos del sistema/ })).toBeNull();
        expect(screen.getByText('Laura Pérez le pidió comprobar quién es')).toBeInTheDocument();
    });
});

describe('«Comprobar quién es» en «Acciones»', () => {
    const menu = async (body: ChatActions, abilities?: Workspace['abilities']) => {
        get(body);
        const picked = vi.fn();
        wrap(<ChatActionsMenu c={detail} onPick={picked} />, abilities);
        await userEvent.click(screen.getByRole('button', { name: 'Acciones' }));
        return picked;
    };

    it('se elige y se manda con el mensaje a la vista', async () => {
        const picked = await menu(actions(null));
        await userEvent.click(await screen.findByRole('menuitem', { name: /Comprobar quién es/ }));
        expect(picked).toHaveBeenCalledWith({ key: 'identity' });
        cleanup();

        get(actions(null));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true });
        const change = vi.fn<(a: OpenAction | null) => void>();
        wrap(<ChatActionDialogs c={detail} action={{ key: 'identity' }} onChange={change} />);
        const dialog = await screen.findByRole('dialog', { name: 'Comprobar quién es' });
        expect(await within(dialog).findByText('Llena la tarjeta de aquí abajo con tu correo.')).toBeInTheDocument();
        await userEvent.click(within(dialog).getByRole('button', { name: 'Pedírselo' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(expect.stringContaining('/ws_1/inbox/conversations/cnv_1/identity'), { client_id: expect.any(String) as string }));
        await waitFor(() => expect(change).toHaveBeenCalledWith(null));
        expect(useToasts.getState().toasts[0]?.title).toContain('ya le salió la tarjeta');
    });

    it('si no sale, el diálogo dice por qué', async () => {
        get(actions(null));
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'El chat de la web de este sitio está en pausa.'));
        wrap(<ChatActionDialogs c={detail} action={{ key: 'identity' }} onChange={vi.fn()} />);
        await userEvent.click(await screen.findByRole('button', { name: 'Pedírselo' }));
        expect(await screen.findByText(/está en pausa/)).toBeInTheDocument();
    });

    it('apagado, lleva a encenderlo a quien puede; a los demás no les sale', async () => {
        await menu(actions('identity_off'));
        const row = await screen.findByRole('menuitem', { name: /Comprobar quién es/ });
        expect(row).toHaveTextContent('Encenderlo');
        await userEvent.click(row);
        expect(screen.getByTestId('donde')).toHaveTextContent('/w/ws_1/en-el-sitio/wg_1?parte=quien');
        cleanup();

        await menu(actions('identity_off'), ['viewWorkspace', 'useInbox']);
        await waitFor(() => expect(screen.queryByRole('menuitem', { name: /Agendar/ })).toBeNull());
        expect(screen.queryByRole('menuitem', { name: /Comprobar quién es/ })).toBeNull();
    });

    it('ya comprobado, sale en gris con el porqué', async () => {
        const picked = await menu(actions('identity_done'));
        const row = await screen.findByRole('menuitem', { name: /Comprobar quién es/ });
        expect(row).toHaveTextContent('Ya comprobó quién es.');
        expect(row).toHaveAttribute('aria-disabled', 'true');
        await userEvent.click(row);
        expect(picked).not.toHaveBeenCalled();
    });
});
