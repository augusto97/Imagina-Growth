import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { postMultipart } from '@/features/contacts/api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { KnowledgeTab } from './KnowledgeTab';
import { emptyProfile, type KnowledgeResponse, type KnowledgeSource } from './knowledge';
import { canBeSent, isPhotoFile, sentAs } from './sending';
import { FilesLine } from './SendingFields';

/* Marcar en la biblioteca los archivos que el agente le puede mandar a un cliente (0.87.0). */

vi.mock('@/features/contacts/api', async (original) => ({ ...(await original<typeof import('@/features/contacts/api')>()), postMultipart: vi.fn() }));

const workspace = {
    id: 'ws_1',
    name: 'La Montaña',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'duena@lamontana.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

function file(patch: Partial<KnowledgeSource>): KnowledgeSource {
    return {
        id: 'kns_1',
        kind: 'file',
        title: 'Tarifas',
        status: 'ready',
        error: null,
        error_message: null,
        url: null,
        file_name: 'v3_final.pdf',
        bytes: 340 * 1024,
        question: null,
        body: null,
        chunks: 4,
        words: 600,
        synced_at: '2026-11-29T15:00:00Z',
        updated_at: '2026-11-29T15:00:00Z',
        can_resync: true,
        photo: false,
        can_send: true,
        sendable: false,
        send_when: null,
        send_name: null,
        sent_as: 'Tarifas.pdf',
        sent_url: null,
        ...patch,
    };
}

const MARKED = file({
    id: 'kns_2',
    title: 'Carta',
    file_name: 'carta.pdf',
    sendable: true,
    send_when: 'Cuando pregunten por la carta',
    send_name: 'Carta de temporada',
    sent_as: 'Carta de temporada.pdf',
    sent_url: 'https://growth.test/m/archivo/kns_2/Carta%20de%20temporada.pdf?signature=x',
});

function show(sources: KnowledgeSource[], patch: Partial<KnowledgeResponse> = {}) {
    vi.spyOn(api, 'get').mockResolvedValue({
        profile: { scope: null, sections: emptyProfile(), words: 0, max_words: 3000 },
        sources,
        usage: { sources: sources.length, words: 600, max_sources: 200, max_words: 300000 },
        gaps_open: 0,
        limits: { file_mb: 10, file_types: ['pdf', 'docx', 'txt', 'md', 'jpg', 'jpeg', 'png', 'webp'], web_import_pages: 30, profile_words: 3000, sendable: 30 },
        site_url: null,
        can_manage: true,
        ...patch,
    } satisfies KnowledgeResponse);
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <KnowledgeTab store={false} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return userEvent.setup({ pointerEventsCheck: 0, applyAccept: false });
}

const upload = (name: string, type: string) => new File(['contenido'], name, { type });
const posted = (call = 0) => Object.fromEntries((vi.mocked(postMultipart).mock.calls[call]?.[1] as FormData).entries());
const toasts = () => useToasts.getState().toasts.map((x) => x.title);

async function addFile(user: ReturnType<typeof userEvent.setup>, chosen: File) {
    await user.click(await screen.findByRole('button', { name: 'Agregar' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Archivo o foto' }));
    const dialog = await screen.findByRole('dialog', { name: 'Subir un archivo o una foto' });
    await user.upload(within(dialog).getByLabelText('Archivo', { selector: 'input' }), chosen);
    return dialog;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    vi.mocked(postMultipart).mockReset().mockResolvedValue({ source: {} });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('qué se puede mandar y con qué nombre llega', () => {
    it('un PDF o una foto; Word y texto no', () => {
        expect(['Lista.PDF', 'carta.jpg', 'plano.jpeg', 'menu.png', 'foto.webp'].map(canBeSent)).toEqual([true, true, true, true, true]);
        expect(['tarifas.docx', 'notas.txt', 'LEEME.md', 'sinextension'].map(canBeSent)).toEqual([false, false, false, false]);
        expect(isPhotoFile('carta.JPG')).toBe(true);
        expect(isPhotoFile('carta.pdf')).toBe(false);
    });

    it('el nombre que escribió el negocio, si no el título y si no el del archivo, siempre con la extensión de verdad', () => {
        const pdf = { name: '', title: '', about: '', fileName: 'v3_final.pdf' };
        expect(sentAs({ ...pdf, name: 'Lista de precios 2027', title: 'Tarifas' })).toBe('Lista de precios 2027.pdf');
        expect(sentAs({ ...pdf, name: 'Lista de precios 2027.pdf' })).toBe('Lista de precios 2027.pdf');
        expect(sentAs({ ...pdf, title: 'Tarifas' })).toBe('Tarifas.pdf');
        expect(sentAs(pdf)).toBe('v3_final.pdf');
        expect(sentAs({ ...pdf, name: ' ¿Precios? 1/2 ' })).toBe('¿Precios 1 2.pdf');
        expect(sentAs({ ...pdf, fileName: '' })).toBe('');
    });

    it('una foto sin nombre toma el comienzo de «Qué trae», no «IMG_2041»', () => {
        const photo = { name: '', title: '', about: 'La carta de postres: tres leches $12.000 y flan $9.000', fileName: 'IMG_2041.webp' };
        expect(sentAs(photo)).toBe('La carta de postres');
        expect(sentAs({ ...photo, saved: 'La carta de postres.jpg' })).toBe('La carta de postres.jpg');
    });
});

describe('los archivos de una respuesta', () => {
    it('en «Pruébalo» dice qué mandaría; en el detalle, qué mandó y qué no salió', () => {
        const { rerender } = render(<FilesLine files={[{ name: 'Lista de precios 2027.pdf' }, { name: 'Carta.jpg' }]} />);
        expect(screen.getByText('Mandaría: Lista de precios 2027.pdf, Carta.jpg')).toBeInTheDocument();
        rerender(<FilesLine files={[{ name: 'Lista.pdf', status: 'sent' }, { name: 'Plano.pdf', status: 'skipped' }, { name: 'Carta.jpg', status: 'failed' }]} />);
        expect(screen.getByText('Mandó: Lista.pdf')).toBeInTheDocument();
        expect(screen.getByText('No salió: Plano.pdf, Carta.jpg')).toBeInTheDocument();
        expect(screen.queryByText(/Mandaría/)).toBeNull();
    });
});

describe('la lista de la biblioteca', () => {
    it('se ve de un vistazo cuáles puede mandar el agente, con qué nombre llegan y cuándo', async () => {
        show([file({}), MARKED]);
        const [plain, marked] = within(await screen.findByRole('list', { name: 'Biblioteca' })).getAllByRole('listitem') as [HTMLElement, HTMLElement];
        expect(within(plain).queryByText('Se puede mandar')).toBeNull();
        expect(within(plain).getByText('v3_final.pdf · 340 KB')).toBeInTheDocument();
        expect(within(marked).getByText('Se puede mandar')).toBeInTheDocument();
        expect(within(marked).getByText('Carta de temporada.pdf · 340 KB')).toBeInTheDocument();
        expect(within(marked).getByText('«Cuando pregunten por la carta»')).toBeInTheDocument();
        expect(screen.getByText(/· 1 para mandar/)).toBeInTheDocument();
    });

    it('el menú deja ver lo que le llega al cliente y dejar de mandarlo, sin abrir nada', async () => {
        const user = show([file({}), MARKED]);
        await user.click(await screen.findByRole('button', { name: 'Opciones de Carta' }));
        const menu = await screen.findByRole('menu');
        expect(within(menu).getByRole('menuitem', { name: 'Ver lo que le llega al cliente' })).toHaveAttribute('href', MARKED.sent_url);
        await user.click(within(menu).getByRole('menuitem', { name: 'Dejar de mandarlo' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(vi.mocked(postMultipart).mock.calls[0]?.[0]).toBe('/api/w/ws_1/agent/knowledge/sources/kns_2');
        expect(posted()).toEqual({ kind: 'file', sendable: '0' });
        await waitFor(() => expect(toasts()).toContain('Listo: el agente ya no lo manda.'));
    });

    it('un Word no ofrece mandarlo, y borrar uno que se manda avisa que sus enlaces dejan de abrir', async () => {
        const user = show([file({ id: 'kns_3', title: 'Procesos', file_name: 'procesos.docx', can_send: false, sent_as: null }), MARKED]);
        await user.click(await screen.findByRole('button', { name: 'Opciones de Procesos' }));
        expect(within(await screen.findByRole('menu')).queryByRole('menuitem', { name: /mande|mandarlo/ })).toBeNull();
        await user.keyboard('{Escape}');
        await user.click(screen.getByRole('button', { name: 'Opciones de Carta' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Borrar' }));
        expect(await screen.findByText(/los enlaces que ya compartió dejan de abrir/)).toBeInTheDocument();
    });

    it('quien solo mira ve cuáles se mandan, sin poder cambiarlo', async () => {
        const user = show([MARKED], { can_manage: false });
        expect(await screen.findByText('Se puede mandar')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Opciones de Carta' }));
        expect(within(await screen.findByRole('menu')).getAllByRole('menuitem').map((x) => x.textContent)).toEqual(['Ver lo que leyó', 'Ver lo que le llega al cliente']);
    });
});

describe('la ficha del archivo', () => {
    it('nace apagado; al prenderlo pide cuándo, con ejemplos para cualquier negocio, y muestra con qué nombre llega', async () => {
        const user = show([]);
        const dialog = await addFile(user, upload('v3_final.pdf', 'application/pdf'));
        const toggle = within(dialog).getByRole('switch', { name: 'El agente puede mandarlo a los clientes' });
        expect(toggle).not.toBeChecked();
        expect(within(dialog).getByText(/^Cualquier cliente podrá recibirlo\./)).toBeInTheDocument();
        expect(within(dialog).queryByLabelText('Cuándo')).toBeNull();

        await user.click(toggle);
        const examples = within(dialog).getByRole('group', { name: 'Ejemplos de cuándo mandarlo' });
        expect(within(examples).getAllByRole('button').map((x) => x.textContent)).toEqual([
            'Cuando pidan la lista de precios',
            'Cuando pregunten por la carta',
            'Cuando pregunten cómo prepararse para su cita',
            'Cuando quieran ver los planos',
        ]);
        await user.click(within(examples).getByRole('button', { name: 'Cuando pidan la lista de precios' }));
        // El ejemplo queda escrito y se sigue en el campo, para ajustarlo.
        const when = within(dialog).getByLabelText('Cuándo');
        expect(when).toHaveValue('Cuando pidan la lista de precios');
        expect(when).toHaveFocus();
        expect(within(dialog).queryByRole('group', { name: 'Ejemplos de cuándo mandarlo' })).toBeNull();

        expect(within(dialog).getByText('Le llega como «v3_final.pdf».')).toBeInTheDocument();
        await user.type(within(dialog).getByLabelText('Con qué nombre le llega (opcional)'), 'Lista de precios 2027');
        expect(within(dialog).getByText('Le llega como «Lista de precios 2027.pdf».')).toBeInTheDocument();

        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(posted()).toEqual({
            kind: 'file',
            title: '',
            file: expect.any(File) as File,
            sendable: '1',
            send_when: 'Cuando pidan la lista de precios',
            send_name: 'Lista de precios 2027',
        });
    });

    it('subir un archivo sin marcarlo dice que no se manda', async () => {
        const user = show([]);
        const dialog = await addFile(user, upload('interno.pdf', 'application/pdf'));
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(posted()).toMatchObject({ kind: 'file', sendable: '0' });
    });

    it('un Word no se puede marcar y dice cómo hacerlo', async () => {
        const user = show([]);
        const dialog = await addFile(user, upload('tarifas.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
        expect(within(dialog).queryByRole('switch')).toBeNull();
        expect(within(dialog).getByText('El agente puede mandar un PDF o una foto. Si quieres que mande este, guárdalo como PDF y súbelo así.')).toBeInTheDocument();
    });

    it('de una foto pide «Qué trae» y lo explica', async () => {
        const user = show([]);
        const dialog = await addFile(user, upload('IMG_2041.jpg', 'image/jpeg'));
        const about = within(dialog).getByLabelText('Qué trae');
        expect(about).toBeRequired();
        expect(within(dialog).getByText(/Una foto no se lee sola/)).toBeInTheDocument();
        await user.type(about, 'La carta de postres. Tres leches $12.000');
        await user.click(within(dialog).getByRole('switch', { name: 'El agente puede mandarlo a los clientes' }));
        expect(within(dialog).getByText('Le llega como «La carta de postres».')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(posted()).toMatchObject({ kind: 'file', body: 'La carta de postres. Tres leches $12.000', sendable: '1' });
    });

    it('«Dejar que el agente lo mande» abre la ficha con el interruptor prendido, y guardar eso no lo vuelve a leer', async () => {
        const user = show([file({})]);
        await user.click(await screen.findByRole('button', { name: 'Opciones de Tarifas' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Dejar que el agente lo mande' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('switch', { name: 'El agente puede mandarlo a los clientes' })).toBeChecked();
        await user.click(within(dialog).getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(posted()).toMatchObject({ kind: 'file', sendable: '1' });
        await waitFor(() => expect(toasts()).toContain('Listo: el agente ya lo puede mandar.'));
    });

    it('cambiarle el nombre sí lo vuelve a leer, y reemplazarlo por un Word avisa que deja de mandarse', async () => {
        const user = show([MARKED]);
        await user.click(await screen.findByRole('button', { name: 'Opciones de Carta' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Editar' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('button', { name: 'Guardar cambios' })).toBeInTheDocument();
        await user.type(within(dialog).getByLabelText('Nombre (opcional)'), ' de diciembre');
        expect(within(dialog).getByRole('button', { name: 'Guardar y volver a leer' })).toBeInTheDocument();
        await user.upload(within(dialog).getByLabelText('Reemplazar el archivo (opcional)', { selector: 'input' }), upload('carta.docx', 'application/msword'));
        expect(within(dialog).getByText(/el agente dejará de hacerlo/)).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Guardar y volver a leer' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(posted()).toMatchObject({ sendable: '0' });
    });

    it('lo que rechaza el hub se dice junto a su campo', async () => {
        const message = 'Ya tienes 30 archivos para mandar.';
        vi.mocked(postMultipart).mockRejectedValue(new ApiError(422, 'validation', message, { sendable: message }, null));
        const user = show([file({})]);
        await user.click(await screen.findByRole('button', { name: 'Opciones de Tarifas' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Dejar que el agente lo mande' }));
        await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Guardar cambios' }));
        expect(await within(screen.getByRole('dialog')).findByText(message)).toBeInTheDocument();
        expect(screen.getByRole('switch', { name: 'El agente puede mandarlo a los clientes' })).toBeInTheDocument();
    });
});
