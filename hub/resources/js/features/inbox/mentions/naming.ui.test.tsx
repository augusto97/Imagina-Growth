import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { sendToComposer } from '../chatBus';
import { Composer } from '../Composer';
import { LaterDialog } from '../Later';
import type { LaterScheduled } from '../later';
import { keepDraft } from '../lib';
import type { ConversationDetail } from '../types';
import { AGENTS, chat, GUEST, TEAMS } from './mentions.fixtures';

/*
 * Nombrar a un compañero desde el editor (0.88.0, docs/diseno/equipo-en-orden.md §3): «@» en una nota abre la lista del equipo, y un
 * nombre del equipo nunca le llega al cliente.
 */

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    slug: 'clinica',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewAllContacts', 'useInbox', 'manageInbox', 'manageMarketing'],
    capabilities: { store: false, services: true },
    business_type: 'services',
    requires_two_factor: false,
    connections: { payments: true },
} as unknown as Workspace;

const me = {
    user: { id: 'usr_ana', name: 'Ana Ruiz', email: 'ana@clinica.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const BASE = '/api/w/ws_1/inbox';
let agents = AGENTS;
let teams = TEAMS;
let asked: string[] = [];
let posted: { path: string; body: unknown }[] = [];
let note: (body: { body: string }) => unknown = () => ({});

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    agents = AGENTS;
    teams = TEAMS;
    asked = [];
    posted = [];
    note = () => ({ id: 'cnn_9', told: [], which: [] });
    // Lo que quedó escrito en la prueba anterior no vuelve como borrador.
    keepDraft('cnv_1', '', 'customer');
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        asked.push(path);
        if (path === '/api/me') return Promise.resolve(me);
        if (path === `${BASE}/agents`) return Promise.resolve({ data: agents });
        if (path === `${BASE}/teams`) return Promise.resolve({ data: teams, max: 20 });
        if (path === `${BASE}/quick-replies` || path === `${BASE}/library-files`) return Promise.resolve({ data: [] });
        if (path.endsWith('/later')) return Promise.resolve({ reminders: [], scheduled: [], presets: [] });
        return Promise.resolve({});
    });
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posted.push({ path, body });
        if (path.endsWith('/notes')) return Promise.resolve(note(body as { body: string }));
        return Promise.resolve({ status: 'queued', message_id: 'msg_9', until: null, reason: null });
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function mount(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

async function editor(patch: Partial<ConversationDetail> = {}, agentOn = false) {
    const c = chat(patch);
    mount(<Composer c={c} agentOn={agentOn} />);
    await waitFor(() => expect(asked).toContain(`${BASE}/agents`));
    return { user: userEvent.setup(), box: screen.getByRole('textbox'), c };
}

const toNote = (user: ReturnType<typeof userEvent.setup>) => user.click(screen.getByRole('tab', { name: 'Nota interna' }));
const toReply = (user: ReturnType<typeof userEvent.setup>) => user.click(screen.getByRole('tab', { name: 'Responder' }));
const notes = () => posted.filter((p) => p.path.endsWith('/notes')).map((p) => p.body);
const messages = () => posted.filter((p) => p.path.endsWith('/messages')).map((p) => p.body as { type: string; text?: string });
const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description]);

describe('Nombrar a alguien en una nota', () => {
    it('«@» muestra a los demás que atienden y a los equipos con alguien más, y en qué anda cada quien', async () => {
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, 'Mira @');
        const list = await screen.findByRole('listbox', { name: 'Avisarle a' });
        await waitFor(() => expect(within(list).getAllByRole('option')).toHaveLength(3));
        for (const name of [/^Laura Gómez ?Disponible$/, /^Pedro Ruiz ?Almuerzo$/, /^Ventas ?2 personas$/]) expect(within(list).getByRole('option', { name })).toBeInTheDocument();
        // Ni quien escribe ni un equipo donde no hay nadie más.
        expect(list).not.toHaveTextContent('Ana Ruiz');
        expect(list).not.toHaveTextContent('Gerencia');
        expect(box).toHaveAttribute('aria-controls', list.id);
    });

    it('con el teclado: se escribe parte del nombre, Enter lo pone, otro Enter guarda la nota con a quién', async () => {
        note = () => ({ id: 'cnn_9', told: ['Laura Gómez'], which: [] });
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, '@lau');
        await screen.findByRole('option', { name: /Laura Gómez/ });
        await user.keyboard('{Enter}');
        expect(box).toHaveValue('@Laura Gómez ');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        await user.type(box, '¿le damos el 10 %?');
        expect(screen.getByText('Le llegará el aviso a Laura Gómez.')).toBeInTheDocument();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(notes()).toEqual([{ body: '@Laura Gómez ¿le damos el 10 %?', mentions: ['usr_laura'] }]));
        await waitFor(() => expect(toasts()).toEqual([['Nota guardada', 'Le avisamos a Laura Gómez.']]));
        expect(box).toHaveValue('');
        expect(messages()).toEqual([]);
    });

    it('un equipo se nombra igual, con las flechas, y Escape cierra la lista sin borrar lo escrito', async () => {
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, '@');
        await screen.findByRole('option', { name: /Ventas/ });
        await user.keyboard('{ArrowUp}{Enter}');
        expect(box).toHaveValue('@Ventas ');
        await user.type(box, 'y @');
        expect(screen.getByRole('listbox')).toBeInTheDocument();
        await user.keyboard('{Escape}');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        expect(box).toHaveValue('@Ventas y @');
        expect(box).toHaveFocus();
    });

    it('pasar el cursor por un nombre que ya está puesto no abre la lista: Enter guarda', async () => {
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, '@lau');
        await screen.findByRole('option', { name: /Laura Gómez/ });
        await user.keyboard('{Enter}');
        await user.type(box, 'mira');
        (box as HTMLTextAreaElement).setSelectionRange(3, 3);
        await user.keyboard('{ArrowRight}');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(notes()).toEqual([{ body: '@Laura Gómez mira', mentions: ['usr_laura'] }]));
    });

    it('lo que se escribe apenas se elige queda después del nombre, aunque el navegador vaya lento', async () => {
        vi.spyOn(window, 'requestAnimationFrame').mockImplementation((done) => window.setTimeout(() => done(0), 40));
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, 'el descuento');
        (box as HTMLTextAreaElement).setSelectionRange(0, 0);
        await user.keyboard('@lau');
        await screen.findByRole('option', { name: /Laura Gómez/ });
        await user.keyboard('{Enter}mi');
        await new Promise((done) => setTimeout(done, 60));
        await user.keyboard('ra ');
        expect(box).toHaveValue('@Laura Gómez mira el descuento');
    });

    it('el botón pone la «@» y abre la lista, también para tocarla con el dedo', async () => {
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, 'Mira');
        await user.click(await screen.findByRole('button', { name: 'Nombrar a alguien de tu equipo' }));
        expect(box).toHaveValue('Mira @');
        await user.click(within(await screen.findByRole('listbox')).getByText('Pedro Ruiz'));
        expect(box).toHaveValue('Mira @Pedro Ruiz ');
        await waitFor(() => expect(box).toHaveFocus());
    });

    it('quien está solo en su negocio no ve nada de esto, y «@» en su nota no abre nada', async () => {
        agents = AGENTS.filter((a) => a.id === 'usr_ana');
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, 'Llamar @laura');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Nombrar/ })).not.toBeInTheDocument();
        expect(asked).not.toContain(`${BASE}/teams`);
        await user.keyboard('{Enter}');
        await waitFor(() => expect(notes()).toEqual([{ body: 'Llamar @laura' }]));
        expect(toasts()).toEqual([['Nota guardada. Solo la ve tu equipo.', undefined]]);
    });

    it('con dos que se llaman igual, la elegida en la lista es la que vale; escrita a mano, dice que falta elegirla', async () => {
        agents = AGENTS.flatMap((a) => (a.id === 'usr_laura' ? [a, { ...a, id: 'usr_laura2' }] : [a]));
        note = () => ({ id: 'cnn_9', told: [], which: ['Laura Gómez'] });
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, '@Laura Gómez');
        await user.keyboard('{Escape}');
        expect(await screen.findByText('Hay más de una persona que se llama «Laura Gómez»: elígela en la lista.')).toBeInTheDocument();
        await user.clear(box);
        await user.type(box, '@laura');
        await user.keyboard('{ArrowDown}{Enter}');
        expect(screen.getByText('Le llegará el aviso a Laura Gómez.')).toBeInTheDocument();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(notes()).toEqual([{ body: '@Laura Gómez', mentions: ['usr_laura2'] }]));
        await waitFor(() => expect(toasts()).toContainEqual(['No le avisamos a «Laura Gómez»', 'Hay más de una persona con ese nombre: nómbrala en otra nota y elígela en la lista.']));
    });

    it('en «Para la IA» no se nombra a nadie, y lo dice si quedó un nombre', async () => {
        const { user, box } = await editor({}, true);
        await toNote(user);
        await user.click(screen.getByRole('button', { name: 'Para la IA' }));
        await user.type(box, 'Dile que @Laura');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Nombrar/ })).not.toBeInTheDocument();
        expect(await screen.findByText('Lo que le dices a la IA no le avisa a nadie de tu equipo.')).toBeInTheDocument();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(notes()).toEqual([{ body: 'Dile que @Laura', for_ai: true }]));
    });
});

describe('Un nombre del equipo no le llega al cliente', () => {
    it('al pasar la nota a «Responder» se quitan los nombres, se dice y se puede volver', async () => {
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, '@Laura Gómez, ¿le damos el 10 %?');
        await user.keyboard('{Escape}');
        await toReply(user);
        expect(box).toHaveValue('¿le damos el 10 %?');
        const [shown] = useToasts.getState().toasts;
        expect([shown?.title, shown?.description, shown?.action?.label]).toEqual(['Quitamos el nombre de tu equipo', 'Lo que escribes en «Responder» le llega al cliente.', 'Volver a la nota']);
        shown?.action?.onClick();
        await waitFor(() => expect(box).toHaveValue('@Laura Gómez, ¿le damos el 10 %?'));
        expect(screen.getByRole('tab', { name: 'Nota interna' })).toHaveAttribute('aria-selected', 'true');
    });

    it('ese aviso se va al volver a la nota o si otro nombre abre la pregunta: ya no aplica y en el celular la tapa', async () => {
        const { user, box } = await editor();
        await toNote(user);
        await user.type(box, '@Laura Gómez, mira');
        await user.keyboard('{Escape}');
        await toReply(user);
        expect(toasts()).toHaveLength(1);
        await toNote(user);
        expect(toasts()).toEqual([]);
        await toReply(user);
        expect(toasts()).toHaveLength(1);
        await user.clear(box);
        await user.type(box, 'Dile a @Ventas');
        await user.click(screen.getByRole('button', { name: 'Enviar' }));
        expect(await screen.findByRole('alertdialog', { name: '¿Esto era para tu equipo?' })).toBeInTheDocument();
        expect(toasts()).toEqual([]);
    });

    it('si vuelve a la nota sin cambiar nada, los nombres siguen ahí; si cambió algo, se queda lo que escribió', async () => {
        const { user, box, c } = await editor();
        await toNote(user);
        await user.type(box, 'Pregúntale a @Ventas');
        await user.keyboard('{Escape}');
        // Con la tecla R pasa lo mismo que con la pestaña.
        expect(sendToComposer(c.id, 'reply')).toBe(true);
        await waitFor(() => expect(box).toHaveValue('Pregúntale a'));
        await toNote(user);
        expect(box).toHaveValue('Pregúntale a @Ventas');
        await toReply(user);
        await user.type(box, ' tu asesor');
        await toNote(user);
        expect(box).toHaveValue('Pregúntale a tu asesor');
    });

    it('escrito en el mensaje: lo avisa al escribir y, al enviar, no sale nada hasta que se decide', async () => {
        note = () => ({ id: 'cnn_9', told: ['Laura Gómez'], which: [] });
        const { user, box } = await editor();
        await user.type(box, '@Laura Gómez ¿le damos el 10 %?');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        expect(screen.getByText('Esto le llega al cliente. ¿Era para tu equipo?')).toBeInTheDocument();
        await user.keyboard('{Enter}');
        const dialog = await screen.findByRole('alertdialog', { name: '¿Esto era para tu equipo?' });
        expect(dialog).toHaveTextContent('Escribiste «@Laura Gómez» en un mensaje para Carlos Pérez.');
        expect(dialog).toHaveTextContent('¿le damos el 10 %?');
        expect(posted).toEqual([]);
        // «Dejarlo como nota», a un toque: el foco ya está ahí.
        expect(within(dialog).getByRole('button', { name: 'Dejarlo como nota' })).toHaveFocus();
        await user.keyboard('{Enter}');
        await waitFor(() => expect(notes()).toEqual([{ body: '@Laura Gómez ¿le damos el 10 %?' }]));
        expect(messages()).toEqual([]);
        await waitFor(() => expect(box).toHaveValue(''));
        expect(toasts()).toEqual([['Nota guardada', 'Le avisamos a Laura Gómez.']]);
        expect(screen.getByRole('tab', { name: 'Responder' })).toHaveAttribute('aria-selected', 'true');
    });

    it('«Enviar sin el nombre» manda lo demás, y con solo el nombre no hay nada que enviar', async () => {
        const { user, box } = await editor();
        await user.type(box, 'Hola, @Ventas te confirma hoy{Enter}');
        await user.click(await screen.findByRole('button', { name: 'Enviar sin el nombre' }));
        await waitFor(() => expect(messages()).toEqual([expect.objectContaining({ type: 'text', text: 'Hola, te confirma hoy' })]));
        expect(notes()).toEqual([]);
        await user.type(box, '@Laura{Enter}');
        const dialog = await screen.findByRole('alertdialog');
        expect(within(dialog).queryByRole('button', { name: 'Enviar sin el nombre' })).not.toBeInTheDocument();
        // «Seguir escribiendo»: no pasó nada.
        await user.click(within(dialog).getByRole('button', { name: 'Seguir escribiendo' }));
        expect(box).toHaveValue('@Laura');
        expect(messages()).toHaveLength(1);
    });

    it('si la nota no se pudo guardar, lo escrito queda como nota y no como respuesta', async () => {
        note = () => Promise.reject(new Error('sin red'));
        const { user, box } = await editor();
        await user.type(box, '@Laura mira{Enter}');
        await user.click(await screen.findByRole('button', { name: 'Dejarlo como nota' }));
        await waitFor(() => expect(screen.getByRole('tab', { name: 'Nota interna' })).toHaveAttribute('aria-selected', 'true'));
        expect(box).toHaveValue('@Laura mira');
        expect(messages()).toEqual([]);
    });

    it('«Pasarlo a nota» deja lo escrito tal cual, ya como nota', async () => {
        const { user, box } = await editor();
        await user.type(box, '@Laura mira');
        await user.click(screen.getByRole('button', { name: 'Pasarlo a nota' }));
        expect(box).toHaveValue('@Laura mira');
        expect(screen.getByRole('tab', { name: 'Nota interna' })).toHaveAttribute('aria-selected', 'true');
        // Escrito a medias, dice el nombre completo de a quién le llega.
        expect(screen.getByText('Le llegará el aviso a Laura Gómez.')).toBeInTheDocument();
        await waitFor(() => expect(box).toHaveFocus());
    });

    it('programarlo para más tarde también pregunta', async () => {
        const { user, box } = await editor();
        await user.type(box, '@Laura te escribo mañana');
        await user.click(screen.getByRole('button', { name: 'Enviar más tarde' }));
        const dialog = await screen.findByRole('alertdialog', { name: '¿Esto era para tu equipo?' });
        await user.click(within(dialog).getByRole('button', { name: 'Programarlo sin el nombre' }));
        await waitFor(() => expect(box).toHaveValue('te escribo mañana'));
        expect(await screen.findByRole('dialog', { name: 'Enviar más tarde' })).toBeInTheDocument();
    });

    it('al corregir uno ya programado, no se guarda con el nombre y se quita con un toque', async () => {
        const editing: LaterScheduled = {
            id: 'sch_1',
            type: 'text',
            at: '2027-01-10T15:00:00Z',
            local: '2027-01-10T10:00',
            status: 'scheduled',
            waiting: null,
            text: 'Te escribo mañana',
            file: null,
            template: null,
            keep_ai: false,
            cancel_on_reply: false,
            by: { id: 'usr_ana', name: 'Ana Ruiz' },
            mine: true,
        };
        mount(<LaterDialog c={chat()} mode="edit" editing={editing} onClose={vi.fn()} />);
        const user = userEvent.setup();
        const box = screen.getByLabelText('Mensaje');
        await user.type(box, ' con @Laura Gómez');
        expect(await screen.findByText(/«@Laura Gómez» es de tu equipo/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeDisabled();
        await user.click(screen.getByRole('button', { name: 'Quitar el nombre' }));
        expect(box).toHaveValue('Te escribo mañana con');
        expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeEnabled();
    });

    it('un correo o el usuario de una red salen como siempre', async () => {
        const { user, box } = await editor();
        await user.type(box, 'Escríbenos a ventas@clinica.co o en @laura.gomez{Enter}');
        await waitFor(() => expect(messages()).toEqual([expect.objectContaining({ text: 'Escríbenos a ventas@clinica.co o en @laura.gomez' })]));
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });
});

describe('El editor de quien solo entra porque lo nombraron', () => {
    it('responde y deja notas, sin lo que es de quien lleva el chat', async () => {
        const { user } = await editor({ mention: GUEST }, true);
        expect(screen.getByRole('button', { name: 'Enviar' })).toBeInTheDocument();
        for (const name of ['Acciones', 'Cobrar', 'Cerrar el chat']) expect(screen.queryByRole('button', { name })).not.toBeInTheDocument();
        await toNote(user);
        expect(screen.queryByRole('button', { name: 'Para la IA' })).not.toBeInTheDocument();
        expect(await screen.findByRole('button', { name: 'Nombrar a alguien de tu equipo' })).toBeInTheDocument();
    });
});
