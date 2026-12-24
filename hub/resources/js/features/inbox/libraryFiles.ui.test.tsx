import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { AiReviewCard } from './AiReview';
import { Composer } from './Composer';
import type { ConversationAccount, ConversationDetail, LibraryFile, LibraryFileUse } from './types';

/* «@» en el editor (0.87.0): sacar un archivo de la biblioteca, y los que lleva una respuesta de la IA. */

const workspace = {
    id: 'ws_1',
    name: 'Óptica Ver',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: false, services: true },
    business_type: 'services',
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueño' }, workspaces: [], require_two_factor: false } as never;
const account = (media_types: string[]) =>
    ({ name: 'WhatsApp', provider: 'meta_cloud', official: true, status: 'active', templates: true, buttons: true, media: true, media_types, options_as: 'buttons' }) as unknown as ConversationAccount;

let chat = 0;
function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    chat += 1; // Cada prueba en su chat: los borradores se guardan por chat.
    return {
        id: `cnv_l${chat}`,
        contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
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
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: null,
        account: account(['image', 'document']),
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    } as unknown as ConversationDetail;
}

const prices: LibraryFile = { id: 'kns_precios', label: 'Lista de precios 2027', name: 'Lista de precios 2027.pdf', kind: 'document', size: 245_000, when: 'cuando pidan precios' };
const menu: LibraryFile = { id: 'kns_carta', label: 'Carta', name: 'Carta.jpg', kind: 'image', size: 90_000, when: null };
let library: LibraryFile[] = [];
let posted: { path: string; body: Record<string, unknown> }[] = [];
let use: (id: string, body: Record<string, unknown>) => Promise<LibraryFileUse>;
let sendFails: ((body: Record<string, unknown>) => Error | null) | null = null;

const attached = (id: string): LibraryFileUse => {
    const f = [prices, menu].find((x) => x.id === id) ?? prices;
    return { text: '', upload: { id: `up_${id}`, name: f.name, kind: f.kind, mime: 'application/pdf', size: f.size } };
};

async function mount(c = detail()) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <AiReviewCard c={c} />
                        <Composer c={c} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    await act(async () => Promise.resolve());
}

const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Mensaje' });
const options = () => screen.queryAllByRole('option').map((o) => o.textContent);
const sent = () => posted.filter((p) => p.path.endsWith('/messages')).map((p) => p.body);
const sendButton = () => screen.getByRole('button', { name: 'Enviar' });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    library = [menu, prices];
    posted = [];
    sendFails = null;
    use = (id) => Promise.resolve(attached(id));
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(
            path === '/api/me' ? me : path.endsWith('/inbox/library-files') ? { data: library } : path.endsWith('/inbox/quick-replies') ? { data: [] } : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : {},
        ),
    );
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        const data = (body ?? {}) as Record<string, unknown>;
        posted.push({ path, body: data });
        const file = /library-files\/([^/]+)\/use$/.exec(path)?.[1];
        if (file) return use(file, data).then((r) => ({ data: r }));
        const error = path.endsWith('/messages') ? sendFails?.(data) : null;
        return error ? Promise.reject(error) : Promise.resolve({ status: 'queued', message_id: `msg_${posted.length}`, until: null, reason: null, text: null });
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('sacar un archivo con «@»', () => {
    it('abre, filtra al escribir y con Enter queda adjunto en vez de enviar', async () => {
        const user = userEvent.setup();
        await mount();
        await user.type(box(), 'Aquí va @');
        expect(await screen.findByRole('listbox', { name: 'Archivos de tu biblioteca' })).toBeTruthy();
        expect(options()).toEqual(['CartaImagen · 88 KB', 'Lista de precios 2027PDF · 239 KBcuando pidan precios']);

        await user.type(box(), 'prec');
        expect(options()).toHaveLength(1);
        expect(box().getAttribute('aria-activedescendant')).toBe(screen.getByRole('option').id);
        await user.keyboard('{Enter}');
        expect(sent()).toEqual([]);
        expect(await screen.findByText('Lista de precios 2027.pdf')).toBeTruthy();
        expect(box().value).toBe('Aquí va ');
        expect(screen.queryByRole('listbox')).toBeNull();

        await waitFor(() => expect(sendButton()).toHaveProperty('disabled', false));
        await user.click(sendButton());
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).toMatchObject({ type: 'media', upload_id: 'up_kns_precios', text: 'Aquí va' });
    });

    it('se maneja con las flechas y con el dedo, y Escape la cierra hasta el próximo «@»', async () => {
        const user = userEvent.setup();
        await mount();
        await user.type(box(), '@');
        await screen.findByRole('listbox');
        const selected = () => screen.getAllByRole('option').findIndex((o) => o.getAttribute('aria-selected') === 'true');
        expect(selected()).toBe(0);
        await user.keyboard('{ArrowDown}');
        expect(selected()).toBe(1);
        await user.keyboard('{ArrowDown}');
        expect(selected()).toBe(0);

        await user.keyboard('{Escape}');
        expect(screen.queryByRole('listbox')).toBeNull();
        expect(document.activeElement).toBe(box());
        await user.type(box(), 'car');
        expect(screen.queryByRole('listbox')).toBeNull();
        await user.clear(box());
        await user.type(box(), '@');
        await user.click(await screen.findByRole('button', { name: /Lista de precios 2027/ }));
        expect(await screen.findByText('Lista de precios 2027.pdf')).toBeTruthy();
        expect(box().value).toBe('');
    });

    it('no estorba: un correo, un «@usuario» y una nota interna se escriben como siempre', async () => {
        const user = userEvent.setup();
        await mount();
        await user.type(box(), 'Escríbeme a ana@carta.com o búscanos como @opticaver');
        expect(screen.queryByRole('listbox')).toBeNull();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).toMatchObject({ type: 'text', text: 'Escríbeme a ana@carta.com o búscanos como @opticaver' });

        await user.click(screen.getByRole('tab', { name: 'Nota interna' }));
        await user.type(screen.getByRole('textbox', { name: 'Agregar nota' }), '@');
        expect(screen.queryByRole('listbox')).toBeNull();
    });

    it('sin archivos marcados «@» no hace nada y el editor no lo ofrece', async () => {
        library = [];
        const user = userEvent.setup();
        await mount();
        expect(box().placeholder).not.toContain('@');
        await user.type(box(), '@');
        expect(screen.queryByRole('listbox')).toBeNull();
    });

    it('se suma a los que ya había, y el mismo no se adjunta dos veces', async () => {
        const user = userEvent.setup();
        await mount();
        for (const query of ['@carta', '@lista', '@carta']) {
            await user.type(box(), query);
            await screen.findByRole('listbox');
            await user.keyboard('{Enter}');
        }
        const list = await screen.findByRole('list', { name: '2 archivos por enviar' });
        expect(within(list).getAllByRole('listitem').map((li) => li.querySelector('p')?.textContent)).toEqual(['Carta.jpg', 'Lista de precios 2027.pdf']);
        expect(posted.filter((p) => p.path.includes('/library-files/'))).toHaveLength(2);
    });

    it('mientras se prepara ya se ve; si no se puede, se quita y dice por qué', async () => {
        let fail: (e: Error) => void = () => undefined;
        use = () => new Promise((_ok, reject) => (fail = reject));
        const user = userEvent.setup();
        await mount();
        await user.type(box(), 'Va @lista');
        await screen.findByRole('listbox');
        await user.keyboard('{Enter}');
        expect(await screen.findByText('Subiendo…')).toBeTruthy();
        expect(sendButton()).toHaveProperty('disabled', true);

        await act(() => Promise.resolve(fail(new ApiError(422, 'invalid', 'Ese archivo ya no está para mandar. Elige otro o márcalo en la biblioteca del agente.', {}, null))));
        await waitFor(() => expect(screen.queryByText('Lista de precios 2027.pdf')).toBeNull());
        expect(useToasts.getState().toasts[0]?.title).toBe('Ese archivo ya no está para mandar. Elige otro o márcalo en la biblioteca del agente.');
        expect(box().value).toBe('Va ');
    });

    it('donde no se puede adjuntar, el nombre y el enlace quedan en el texto', async () => {
        use = (_id, body) => Promise.resolve(body.link === true ? { text: 'Lista de precios 2027: https://x.test/m/1', upload: null } : attached('kns_precios'));
        const user = userEvent.setup();
        await mount(detail({ account: account([]) }));
        await user.type(box(), 'Míralos aquí: @lista');
        await screen.findByRole('listbox');
        await user.keyboard('{Enter}');
        await waitFor(() => expect(box().value).toBe('Míralos aquí: Lista de precios 2027: https://x.test/m/1'));
    });

    it('si el canal no recibe ese tipo de archivo, el hub devuelve el enlace y queda en el texto', async () => {
        use = () => Promise.resolve({ text: 'Lista de precios 2027: https://x.test/m/1', upload: null });
        const user = userEvent.setup();
        await mount();
        await user.type(box(), '@lista');
        await screen.findByRole('listbox');
        await user.keyboard('{Enter}');
        await waitFor(() => expect(box().value).toBe('Lista de precios 2027: https://x.test/m/1'));
        expect(screen.queryByText('Lista de precios 2027.pdf')).toBeNull();
    });
});

describe('los archivos de una respuesta de la IA', () => {
    const suggestion = { id: 'agt_1', text: 'Claro, aquí va la lista.', flagged: false, files: [{ id: 'kns_precios', name: 'Lista de precios 2027.pdf' }] };

    it('«Enviar» manda el texto y después el archivo', async () => {
        const user = userEvent.setup();
        await mount(detail({ ai_suggestion: suggestion }));
        expect(within(screen.getByRole('list', { name: 'Archivos que van con la respuesta' })).getByText('Lista de precios 2027.pdf')).toBeTruthy();
        await user.click(screen.getAllByRole('button', { name: 'Enviar' })[0] as HTMLElement);
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(sent()).toMatchObject([
            { type: 'text', text: 'Claro, aquí va la lista.' },
            { type: 'media', upload_id: 'up_kns_precios' },
        ]);
    });

    it('si el archivo no sale, queda adjunto para reintentarlo', async () => {
        sendFails = (body) => (body.type === 'media' ? new ApiError(422, 'invalid', 'El canal está en pausa.', {}, null) : null);
        const user = userEvent.setup();
        await mount(detail({ ai_suggestion: suggestion }));
        await user.click(screen.getAllByRole('button', { name: 'Enviar' })[0] as HTMLElement);
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(await screen.findByText('Lista de precios 2027.pdf')).toBeTruthy();
        expect(screen.queryByRole('list', { name: 'Archivos que van con la respuesta' })).toBeNull();
    });

    it('«Editar» deja el texto en la caja y el archivo adjunto', async () => {
        const user = userEvent.setup();
        await mount(detail({ ai_suggestion: suggestion }));
        await user.click(screen.getByRole('button', { name: 'Editar' }));
        await waitFor(() => expect(box().value).toBe('Claro, aquí va la lista.'));
        await waitFor(() => expect(sendButton()).toHaveProperty('disabled', false));
        await user.click(sendButton());
        await waitFor(() => expect(sent()).toHaveLength(1));
        expect(sent()[0]).toMatchObject({ type: 'media', upload_id: 'up_kns_precios', text: 'Claro, aquí va la lista.' });
    });

    it('la respuesta que espera aprobación también dice qué archivo lleva', async () => {
        await mount(detail({ ai_review: { turn: 'agt_1', topic: 'refund', topic_title: null, due_at: null, stale: false, text: 'Aquí va el formato.', files: suggestion.files } }));
        const card = screen.getByRole('region', { name: /respuesta/i });
        expect(within(card).getByText('Lista de precios 2027.pdf')).toBeTruthy();
    });
});
