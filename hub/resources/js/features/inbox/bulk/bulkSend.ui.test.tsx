import { act, cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent, { PointerEventsCheckLevel } from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { QuickReply, ReplyDoes } from '../types';
import { me, showList, workspace } from './list.fixtures';
import type { BulkSend, SendPreview } from './sends';

/* Una respuesta rápida a varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.3): elegirla, verla antes, seguirla, pararla y saber a quién no le llegó. */

const reply = (over: Partial<QuickReply>): QuickReply => ({ id: 'qkr_1', shortcut: 'demora', title: 'Se demora', body: 'Hola {{ contacto.nombre }}: hoy salimos más tarde.', attachment: null, location: null, steps: [], does: [], ...over });
const does = (text: string, problem: string | null = null): ReplyDoes => ({ type: 'labels', text, problem });
const late = reply({ steps: [{ type: 'labels', add: ['Demorado'], remove: [] }], does: [does('etiqueta Demorado'), does('pasa a Logística')] });
const pass = reply({ id: 'qkr_2', shortcut: 'logistica', title: 'Pasar a Logística', body: '', steps: [{ type: 'assign', team: 'itm_1' }], does: [does('pasa a Logística')] });
const broken = reply({ id: 'qkr_3', shortcut: 'laura', title: 'Pasar a Laura', body: '', steps: [{ type: 'assign', user: 'usr_9' }], does: [does('pasa a Laura', 'Laura ya no está')] });

const preview = (over: Partial<SendPreview> = {}): SendPreview => ({
    to: 2,
    total: 3,
    seconds: 2,
    skipped: [{ reason: 'window', text: 'pasaron más de 24 horas desde que escribió', count: 1, people: [{ id: 'cnv_c', name: 'Carla Paz' }] }],
    first: { name: 'Ana Ruiz', text: 'Hola Ana: hoy salimos más tarde.', file: null, location: null, messages: 1 },
    gaps: [{ field: 'contacto.nombre', count: 1 }],
    does: late.does ?? [],
    version: 'v1',
    ...over,
});
const send = (over: Partial<BulkSend> = {}): BulkSend => ({ id: 'ibs_1', status: 'running', title: 'Se demora', total: 3, to: 2, sent: 0, waiting: 2, not: [], missing: [], created_at: new Date().toISOString(), finished_at: null, ...over });
const over = (more: Partial<BulkSend> = {}) => send({ status: 'done', sent: 2, waiting: 0, finished_at: new Date().toISOString(), ...more });

let replies: QuickReply[];
/** Lo que contesta el hub: el último envío y cómo va. */
let last: BulkSend | null;
let sees: SendPreview | ApiError;
let starts: () => Promise<unknown>;
let post: ReturnType<typeof listen>;
const listen = () =>
    vi.spyOn(api, 'post').mockImplementation((path: string) => {
        if (path.endsWith('/bulk-sends/preview')) return sees instanceof ApiError ? Promise.reject(sees) : Promise.resolve(sees);
        if (path.endsWith('/bulk-sends')) return starts();
        if (path.endsWith('/stop')) {
            last = send({ ...last, status: 'stopped', waiting: 1 });
            return Promise.resolve({ send: last });
        }
        return Promise.resolve({ done: 2, skipped: [], missing: [], undo: 'tok_1', queued: 0 });
    });
const posted = (end: string) => post.mock.calls.filter(([path]) => path.endsWith(end)).map(([, body]) => body as Record<string, unknown>);
const refused = (reason: string, message: string, status = 409) => new ApiError(status, 'server', message, {}, { message, reason });

// Sin mirar `pointer-events`: un diálogo recién abierto lo pone un instante después, y con el equipo ocupado la prueba llegaba antes.
const user = userEvent.setup({ advanceTimers: (ms) => vi.advanceTimersByTime(ms), pointerEventsCheck: PointerEventsCheckLevel.Never });
const box = (name: string) => screen.getByRole('checkbox', { name: `Elegir el chat de ${name}` });
const bar = () => screen.queryByRole('region', { name: 'Hacer algo con los chats elegidos' });
const strip = () => screen.queryByRole('region', { name: 'Respuesta rápida a varios chats' });
const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description].filter(Boolean).join(' | '));
const tick = (ms: number) =>
    act(async () => {
        await vi.advanceTimersByTimeAsync(ms);
    });
/** Elige a Ana, Beto y Carla y abre «Usar una respuesta rápida». */
const openReplies = async () => {
    for (const name of ['Ana Ruiz', 'Beto Díaz', 'Carla Paz']) await user.click(box(name));
    await user.click(within(bar() as HTMLElement).getByRole('button', { name: 'Más' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Usar una respuesta rápida' }));
    return screen.findByRole('dialog');
};
const pick = async (name: RegExp) => {
    const dialog = await openReplies();
    await user.click(await within(dialog).findByRole('button', { name }));
    return dialog;
};

beforeEach(async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    useToasts.setState({ toasts: [] });
    replies = [late, pass, broken];
    last = null;
    sees = preview();
    starts = () => {
        last = send();
        return Promise.resolve({ send: last });
    };
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: false, media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/inbox/quick-replies')) return Promise.resolve({ data: replies });
        if (path.endsWith('/inbox/bulk-sends')) return Promise.resolve({ send: last });
        if (path.endsWith('/inbox/bulk-sends/ibs_1')) return Promise.resolve({ send: last });
        if (path.includes('/inbox/bulk-sends/')) return Promise.reject(new ApiError(404, 'server', 'No encontrado', {}, {}));
        return Promise.resolve({ data: [] });
    });
    post = listen();
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('usar una respuesta rápida en los elegidos', () => {
    it('sin mensaje: dice qué hace en cada chat y que a nadie le llega nada, y corre como las demás acciones', async () => {
        showList();
        const dialog = await pick(/Pasar a Logística/);
        expect(dialog).toHaveTextContent('En cada chat: pasa a Logística.');
        expect(dialog).toHaveTextContent('A ningún cliente le llega un mensaje.');
        expect(posted('/inbox/bulk')).toHaveLength(0);
        await user.click(within(dialog).getByRole('button', { name: 'Usarla en 3 chats' }));
        await waitFor(() => expect(posted('/inbox/bulk')[0]).toMatchObject({ action: 'quick_reply', quick_reply_id: 'qkr_2', conversations: ['cnv_a', 'cnv_b', 'cnv_c'] }));
        await waitFor(() => expect(toasts()).toEqual(['Usaste «Pasar a Logística» en 2 chats']));
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(bar()).toBeNull();
    });

    it('la que ya no puede hacer nada lo dice y no se puede usar', async () => {
        showList();
        const dialog = await pick(/Pasar a Laura/);
        expect(dialog).toHaveTextContent('Laura ya no está');
        expect(within(dialog).getByRole('button', { name: 'Usarla en 3 chats' })).toBeDisabled();
    });

    it('con mensaje: antes de enviar se ve a quién le llega, a quién no y por qué, y cómo le queda al primero', async () => {
        showList();
        const dialog = await pick(/Se demora/);
        expect(await within(dialog).findByText('Le llega a 2 de los 3 chats que elegiste')).toBeInTheDocument();
        expect(dialog).toHaveTextContent('1 no: pasaron más de 24 horas desde que escribió');
        expect(dialog).toHaveTextContent('Carla Paz');
        expect(dialog).toHaveTextContent('Así le llega a Ana Ruiz');
        expect(dialog).toHaveTextContent('Hola Ana: hoy salimos más tarde.');
        expect(dialog).toHaveTextContent('A 1 le falta el nombre en su perfil: su mensaje sale sin ese dato.');
        expect(dialog).toHaveTextContent('Al salir cada uno: etiqueta Demorado · pasa a Logística.');
        expect(dialog).toHaveTextContent('Salen de a uno: tarda unos segundos.');
        expect(dialog).toHaveTextContent('¿Es una promoción?');
        // Quien no puede enviar campañas no ve el enlace.
        expect(within(dialog).queryByRole('link', { name: 'Ir a Campañas' })).toBeNull();
        expect(posted('/bulk-sends/preview')).toEqual([{ quick_reply_id: 'qkr_1', conversations: ['cnv_a', 'cnv_b', 'cnv_c'], seen: { cnv_a: null, cnv_b: null, cnv_c: null } }]);
        expect(posted('/bulk-sends')).toHaveLength(0);
        // Enviar: suelta la selección y el avance queda al pie de la lista.
        await user.click(within(dialog).getByRole('button', { name: 'Enviar a 2 chats' }));
        await waitFor(() => expect(posted('/bulk-sends')).toHaveLength(1));
        expect(posted('/bulk-sends')[0]).toMatchObject({ quick_reply_id: 'qkr_1', version: 'v1', conversations: ['cnv_a', 'cnv_b', 'cnv_c'] });
        expect(posted('/bulk-sends')[0]?.key).toMatch(/^[0-9a-f-]{36}$/);
        await waitFor(() => expect(strip()).toHaveTextContent('Enviando «Se demora»'));
        expect(strip()).toHaveTextContent('0 de 2');
        expect(bar()).toBeNull();
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('«Volver» deja escoger otra sin enviar nada', async () => {
        showList();
        const dialog = await pick(/Se demora/);
        await user.click(await within(dialog).findByRole('button', { name: 'Volver' }));
        expect(await within(dialog).findByRole('button', { name: /Pasar a Logística/ })).toBeInTheDocument();
        expect(posted('/bulk-sends')).toHaveLength(0);
    });

    it('si no se supo qué pasó, la selección sigue y repetirlo es el mismo envío', async () => {
        starts = () => Promise.reject(new TypeError('Failed to fetch'));
        showList();
        const dialog = await pick(/Se demora/);
        const go = await within(dialog).findByRole('button', { name: 'Enviar a 2 chats' });
        await user.click(go);
        await waitFor(() => expect(within(dialog).getByRole('alert')).toBeInTheDocument());
        starts = () => {
            last = send();
            return Promise.resolve({ send: last });
        };
        await user.click(go);
        await waitFor(() => expect(strip()).not.toBeNull());
        expect(posted('/bulk-sends')).toHaveLength(2);
        expect(posted('/bulk-sends')[1]?.key).toBe(posted('/bulk-sends')[0]?.key);
    });

    it('si alguien cambió la respuesta mientras tanto, se vuelve a ver antes de enviar', async () => {
        starts = () => Promise.reject(refused('changed', 'Alguien cambió esta respuesta. Mira cómo queda y envíala otra vez.'));
        showList();
        const dialog = await pick(/Se demora/);
        const go = await within(dialog).findByRole('button', { name: 'Enviar a 2 chats' });
        sees = preview({ version: 'v2', first: { name: 'Ana Ruiz', text: 'Hola Ana: salimos a las 5.', file: null, location: null, messages: 1 } });
        await user.click(go);
        expect(await within(dialog).findByText('Hola Ana: salimos a las 5.')).toBeInTheDocument();
        expect(within(dialog).getByRole('alert')).toHaveTextContent('Alguien cambió esta respuesta. Mira cómo queda y envíala otra vez.');
        starts = () => {
            last = send();
            return Promise.resolve({ send: last });
        };
        await user.click(go);
        await waitFor(() => expect(posted('/bulk-sends')[1]).toMatchObject({ version: 'v2' }));
        expect(posted('/bulk-sends')[1]?.key).not.toBe(posted('/bulk-sends')[0]?.key);
    });

    it('si no le llega a ninguno, se dice por qué y no se puede enviar', async () => {
        sees = preview({ to: 0, total: 3, seconds: 0, first: null, gaps: [], skipped: [{ reason: 'window', text: 'pasaron más de 24 horas desde que escribieron', count: 3, people: [] }] });
        showList();
        const dialog = await pick(/Se demora/);
        expect(await within(dialog).findByText('No le llega a ninguno de los chats que elegiste')).toBeInTheDocument();
        expect(dialog).toHaveTextContent('3 no: pasaron más de 24 horas desde que escribieron');
        expect(within(dialog).queryByRole('button', { name: /^Enviar a/ })).toBeNull();
    });

    it('con otro envío saliendo, espera a que termine', async () => {
        last = send({ title: 'Horario' });
        showList();
        const dialog = await pick(/Se demora/);
        expect(await within(dialog).findByText('Espera a que termine de salir «Horario» para enviar otra.')).toBeInTheDocument();
        expect(within(dialog).getByRole('button', { name: 'Enviar a 2 chats' })).toBeDisabled();
        last = over({ title: 'Horario' });
        await tick(2100);
        await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Enviar a 2 chats' })).toBeEnabled());
    });

    it('con muchas respuestas hay buscador, y Enter escoge la primera', async () => {
        replies = [late, pass, ...Array.from({ length: 6 }, (_, i) => reply({ id: `qkr_x${i}`, shortcut: `x${i}`, title: `Otra ${i}`, body: `Texto ${i}` }))];
        showList();
        const dialog = await openReplies();
        const search = await within(dialog).findByRole('searchbox', { name: 'Buscar una respuesta' });
        await user.type(search, 'logistica{Enter}');
        expect(await within(dialog).findByText('En cada chat: pasa a Logística.')).toBeInTheDocument();
    });

    it('sin respuestas rápidas dice dónde se crean, a quien puede', async () => {
        replies = [];
        showList({ ws: { ...workspace, abilities: [...workspace.abilities, 'manageInbox'] } as unknown as Workspace });
        const dialog = await openReplies();
        expect(await within(dialog).findByText(/Todavía no hay respuestas rápidas/)).toBeInTheDocument();
        expect(within(dialog).getByRole('link', { name: 'Crear o editar respuestas rápidas' })).toHaveAttribute('href', '/w/ws_1/bandeja?tab=ajustes');
    });
});

describe('cómo va', () => {
    it('se ve cuántos van y, si a todos les salió, lo dice y desaparece', async () => {
        last = send({ sent: 1, waiting: 1 });
        showList();
        await waitFor(() => expect(strip()).toHaveTextContent('1 de 2'));
        expect(within(strip() as HTMLElement).getByRole('progressbar')).toHaveAttribute('aria-valuenow', '50');
        last = over();
        await tick(2100);
        await waitFor(() => expect(strip()).toBeNull());
        expect(toasts()).toEqual(['Listo: el mensaje salió a 2 chats']);
    });

    it('«Parar» lo detiene, dice a cuántos salió y a quién no, y al quitarlo no vuelve', async () => {
        last = send({ sent: 1, waiting: 1 });
        showList();
        await user.click(await screen.findByRole('button', { name: 'Parar' }));
        expect(posted('/bulk-sends/ibs_1/stop')).toHaveLength(1);
        await waitFor(() => expect(strip()).toHaveTextContent('Parando: termina de salir el que iba'));
        last = over({ status: 'stopped', sent: 1, not: [{ reason: 'stopped', text: 'lo paraste antes', count: 1, people: [{ id: 'cnv_b', name: 'Beto Díaz' }] }] });
        await tick(2100);
        await waitFor(() => expect(strip()).toHaveTextContent('Lo paraste: el mensaje salió a 1 de 2 chats'));
        await user.click(within(strip() as HTMLElement).getByRole('button', { name: 'Quitar este aviso' }));
        expect(strip()).toBeNull();
        cleanup();
        showList();
        await tick(100);
        expect(strip()).toBeNull();
    });

    it('al volver más tarde sigue a la vista si algo no salió; «Ver» dice a quién y abre su chat', async () => {
        last = over({ sent: 1, not: [{ reason: 'undelivered', text: 'ese número no tiene WhatsApp', count: 1, people: [{ id: 'cnv_b', name: 'Beto Díaz' }, { id: null, name: 'Rosa' }] }], missing: [{ text: 'Mateo ya no está en el equipo', count: 2 }] });
        const onSelect = showList();
        await waitFor(() => expect(strip()).toHaveTextContent('El mensaje salió a 1 de 2 chats'));
        await user.click(within(strip() as HTMLElement).getByRole('button', { name: 'Ver' }));
        const dialog = await screen.findByRole('dialog', { name: 'El mensaje salió a 1 de 2 chats' });
        expect(dialog).toHaveTextContent('1 no: ese número no tiene WhatsApp');
        expect(dialog).toHaveTextContent('Mateo ya no está en el equipo (2 chats)');
        expect(within(dialog).queryByRole('button', { name: 'Abrir el chat de Rosa' })).toBeNull();
        await user.click(within(dialog).getByRole('button', { name: 'Abrir el chat de Beto Díaz' }));
        expect(onSelect).toHaveBeenCalledWith('cnv_b');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        // Ya se vio: no hace falta quitarlo.
        expect(strip()).toBeNull();
    });

    it('con muchos nombres se ven los primeros y los demás al pedirlos', async () => {
        const people = Array.from({ length: 30 }, (_, i) => ({ id: `cnv_${i}`, name: `Cliente ${i}` }));
        last = over({ to: 40, sent: 10, not: [{ reason: 'late', text: 'el envío se interrumpió antes', count: 30, people }] });
        showList({ at: '/w/ws_1/bandeja?envio=ibs_1' });
        const dialog = await screen.findByRole('dialog');
        const names = () => within(dialog).getAllByRole('button', { name: /^Abrir el chat de/ }).length;
        expect(names()).toBe(12);
        await user.click(within(dialog).getByRole('button', { name: 'Ver los 18 que faltan' }));
        expect(names()).toBe(30);
    });

    it('un aviso abre su envío, y si ya no está lo dice', async () => {
        last = over({ sent: 1, not: [{ reason: 'late', text: 'el envío se interrumpió antes', count: 1, people: [{ id: 'cnv_b', name: 'Beto Díaz' }] }] });
        showList({ at: '/w/ws_1/bandeja?envio=ibs_1' });
        expect(await screen.findByRole('dialog', { name: 'El mensaje salió a 1 de 2 chats' })).toHaveTextContent('el envío se interrumpió antes');
        cleanup();
        showList({ at: '/w/ws_1/bandeja?envio=ibs_9' });
        await waitFor(() => expect(toasts().join()).toContain('Ese envío ya no está'));
        expect(screen.queryByRole('dialog')).toBeNull();
    });
});
