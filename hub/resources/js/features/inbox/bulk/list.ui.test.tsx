import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { LONG_PRESS_MS } from '../gestures';
import { five, listNow, me, row, showList as show, workspace } from './list.fixtures';

/* Varios chats a la vez (0.88.0): elegir en la lista con el mouse, el teclado y el dedo, y la barra con lo que se les hace. */

/** Cuántas filas se pintaron (el ícono del canal va una vez por fila). */
const painted = vi.hoisted(() => ({ rows: 0 }));
vi.mock('../ChannelIcon', () => ({
    ChannelIcon: () => null,
    ChannelBadge: () => {
        painted.rows++;
        return null;
    },
}));

const SOLD = { key: 'sold', name: 'Vendido', color: 'green' };
const RESOLVED = { key: 'resolved', name: 'Resuelto', color: 'teal' };

let agentOn = true;
/** Si el negocio pregunta cómo terminó cada chat; `null`, los ajustes no llegan. */
let asks: 'ask' | 'skip' | 'required' | null = 'skip';
let media: (query: string) => boolean = () => false;

const rowOf = (name: string) => screen.getByRole('button', { name: new RegExp(`^${name}`) });
const boxOf = (name: string) => screen.getByRole('checkbox', { name: `Elegir el chat de ${name}` });
const chosen = () => screen.queryAllByRole('checkbox', { checked: true }).map((el) => el.getAttribute('aria-label')?.replace('Elegir el chat de ', '') ?? el.textContent);
const bar = () => screen.queryByRole('region', { name: 'Hacer algo con los chats elegidos' });
const action = (name: string) => within(bar() as HTMLElement).getByRole('button', { name });
const toasts = () => useToasts.getState().toasts.map((x) => [x.title, x.description].filter(Boolean).join(' | '));
/** Todo sale bien, con todos los elegidos. */
const answers = () =>
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) =>
        Promise.resolve(path.endsWith('/undo') ? { undone: 2, kept: 0 } : { done: (body as { conversations: string[] }).conversations.length, skipped: [], missing: [], undo: 'tok_1', queued: 0 }),
    );
let post: ReturnType<typeof answers>;
const sent = () => post.mock.calls.map(([path, body]) => [path, body as Record<string, unknown>] as const);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    agentOn = true;
    asks = 'skip';
    media = () => false;
    painted.rows = 0;
    useToasts.setState({ toasts: [] });
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: media(query), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path === '/api/me') return Promise.resolve(me);
        if (path.endsWith('/agent/settings')) return Promise.resolve({ settings: { enabled: agentOn, default_mode: 'auto' } });
        if (path.endsWith('/inbox/agents')) return Promise.resolve({ data: [{ id: 'usr_1', name: 'Laura', status: 'available', back_at: null, online: true }, { id: 'usr_2', name: 'Mateo', status: 'lunch', back_at: null, online: false }] });
        if (path.endsWith('/inbox/teams')) return Promise.resolve({ data: [{ id: 'itm_1', name: 'Logística', members: [], method: 'round_robin' }], max: 10 });
        if (path.endsWith('/inbox/labels')) return Promise.resolve({ data: ['VIP', 'Demorado', 'Mayorista'] });
        if (path.endsWith('/inbox/settings')) return asks === null ? new Promise(() => undefined) : Promise.resolve({ close: { mode: asks, outcomes: [SOLD, RESOLVED], archived: [] } });
        if (path.endsWith('/later')) return Promise.resolve({ data: { presets: [{ key: 'in_1h', at: '2026-12-10T16:00:00Z', local: '2026-12-10T11:00' }, { key: 'tomorrow_9', at: '2026-12-11T14:00:00Z', local: '2026-12-11T09:00' }], max_days: 30, timezone: 'America/Bogota', reminders: [], scheduled: [] } });
        return Promise.resolve({ data: [] });
    });
    post = answers();
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('elegir en el computador', () => {
    it('la casilla elige y la barra aparece; tocar la fila sigue abriendo el chat', async () => {
        const onSelect = show();
        expect(bar()).toBeNull();
        await userEvent.click(boxOf('Beto Díaz'));
        expect(onSelect).not.toHaveBeenCalled();
        expect(chosen()).toEqual(['Beto Díaz']);
        expect(within(bar() as HTMLElement).getByText('1 chat elegido')).toBeInTheDocument();
        await userEvent.click(rowOf('Carla Paz'));
        expect(onSelect).toHaveBeenCalledWith('cnv_c');
        expect(chosen()).toEqual(['Beto Díaz']);
        await userEvent.click(boxOf('Beto Díaz'));
        expect(bar()).toBeNull();
    });

    it('con Mayús se elige el tramo, en la casilla o en la fila, y no se abre ningún chat', async () => {
        const onSelect = show();
        const user = userEvent.setup();
        await user.click(boxOf('Beto Díaz'));
        await user.keyboard('{Shift>}');
        await user.click(rowOf('Dora Gil'));
        expect(chosen()).toEqual(['Beto Díaz', 'Carla Paz', 'Dora Gil']);
        await user.click(boxOf('Ana Ruiz'));
        await user.keyboard('{/Shift}');
        expect(chosen()).toEqual(['Ana Ruiz', 'Beto Díaz', 'Carla Paz', 'Dora Gil']);
        expect(onSelect).not.toHaveBeenCalled();
    });

    it('la X elige el chat señalado o, si no señala ninguno, el abierto; Mayús y X, hasta ese; Escape termina', async () => {
        show({ selected: 'cnv_a' });
        const user = userEvent.setup();
        await user.keyboard('x');
        expect(chosen()).toEqual(['Ana Ruiz']);
        await user.hover(rowOf('Carla Paz'));
        await user.keyboard('{Shift>}X{/Shift}');
        expect(chosen()).toEqual(['Ana Ruiz', 'Beto Díaz', 'Carla Paz']);
        await user.keyboard('x');
        expect(chosen()).toEqual(['Ana Ruiz', 'Beto Díaz']);
        await user.keyboard('{Escape}');
        expect(chosen()).toEqual([]);
        expect(bar()).toBeNull();
    });

    it('escribir una x en el buscador no elige nada', async () => {
        show({ selected: 'cnv_a' });
        await userEvent.type(screen.getByRole('textbox', { name: /Buscar/ }), 'x');
        expect(bar()).toBeNull();
    });

    it('un mensaje nuevo reordena la lista sin perder la selección, y los que salen de la vista se cuentan', async () => {
        show();
        await userEvent.click(boxOf('Beto Díaz'));
        await userEvent.click(boxOf('Dora Gil'));
        act(() => listNow.setRows([row('cnv_d', { last_message_at: '2026-12-10T16:00:00Z', unread_count: 1 }), row('cnv_a'), row('cnv_c'), row('cnv_e')]));
        expect(chosen()).toEqual(['Dora Gil']);
        expect(within(bar() as HTMLElement).getByText('2 chats elegidos')).toBeInTheDocument();
        expect(within(bar() as HTMLElement).getByText('1 no se ve en esta lista')).toBeInTheDocument();
        act(() => listNow.setRows(five()));
        expect(chosen()).toEqual(['Beto Díaz', 'Dora Gil']);
    });

    it('elegir uno más no vuelve a pintar las demás filas', async () => {
        const rows = Array.from({ length: 30 }, (_, i) => row(`cnv_${i}`));
        show({ rows });
        await userEvent.click(boxOf('Cliente cnv_3'));
        painted.rows = 0;
        await userEvent.click(boxOf('Cliente cnv_9'));
        expect(painted.rows).toBe(1);
    });

    it('«Elegir todos» pide las páginas que falten y llega a 50', async () => {
        const all = Array.from({ length: 80 }, (_, i) => row(`cnv_${i}`));
        show({ rows: all.slice(0, 30), more: [all.slice(30, 60), all.slice(60)] });
        await userEvent.click(boxOf('Cliente cnv_3'));
        await userEvent.click(action('Elegir todos'));
        expect(await screen.findByText('50 chats elegidos')).toBeInTheDocument();
        expect(within(bar() as HTMLElement).getByText('Es lo más que se puede a la vez')).toBeInTheDocument();
        expect(within(bar() as HTMLElement).queryByRole('button', { name: 'Elegir todos' })).toBeNull();
        // Uno más no entra, y se dice.
        await userEvent.click(boxOf('Cliente cnv_55'));
        expect(screen.getByText('50 chats elegidos')).toBeInTheDocument();
        expect(toasts()[0]).toMatch(/hasta 50 chats/);
    });
});

describe('«Elegir todos» si la lista no llega completa', () => {
    it('dice que faltan, deja elegidos los que hay y al tocarlo otra vez sigue', async () => {
        const all = Array.from({ length: 45 }, (_, i) => row(`cnv_${i}`));
        show({ rows: all.slice(0, 30), more: [null, all.slice(30)] });
        await userEvent.click(boxOf('Cliente cnv_3'));
        await userEvent.click(action('Elegir todos'));
        await waitFor(() => expect(toasts()).toEqual(['No pudimos traer los demás chats | Quedaron 30 elegidos. Toca «Elegir todos» para intentar otra vez.']));
        expect(screen.getByText('30 chats elegidos')).toBeInTheDocument();
        await userEvent.click(action('Elegir todos'));
        expect(await screen.findByText('45 chats elegidos')).toBeInTheDocument();
        expect(toasts()).toHaveLength(1);
        expect(within(bar() as HTMLElement).queryByRole('button', { name: 'Elegir todos' })).toBeNull();
    });
});

describe('elegir con el dedo', () => {
    const touch = { pointerType: 'touch', pointerId: 1 };
    const down = (el: Element, x = 100, y = 100) => fireEvent.pointerDown(el, { ...touch, clientX: x, clientY: y });
    const wait = () => {
        act(() => {
            vi.advanceTimersByTime(LONG_PRESS_MS + 10);
        });
    };
    const hold = (el: Element) => {
        down(el);
        wait();
        fireEvent.pointerUp(el, { ...touch, clientX: 100, clientY: 100 });
        fireEvent.click(el);
    };
    const tap = (el: Element) => {
        down(el);
        fireEvent.pointerUp(el, { ...touch, clientX: 100, clientY: 100 });
        fireEvent.click(el);
    };
    const chatRow = (name: string) => screen.getByText(name).closest('[data-conversation]') as HTMLElement;

    beforeEach(() => {
        vi.useFakeTimers();
        media = (query) => query.includes('767') || query.includes('coarse');
    });

    it('mantener presionado elige sin abrir el chat, tocar otra la elige, y al soltar la última se vuelve a lo de siempre', () => {
        const onSelect = show();
        hold(chatRow('Beto Díaz'));
        expect(onSelect).not.toHaveBeenCalled();
        expect(chatRow('Beto Díaz')).toHaveAttribute('aria-checked', 'true');
        tap(chatRow('Dora Gil'));
        expect(chatRow('Dora Gil')).toHaveAttribute('aria-checked', 'true');
        expect(chatRow('Ana Ruiz')).toHaveAttribute('aria-checked', 'false');
        tap(chatRow('Dora Gil'));
        tap(chatRow('Beto Díaz'));
        expect(onSelect).not.toHaveBeenCalled();
        expect(bar()).toBeNull();
        tap(chatRow('Ana Ruiz'));
        expect(onSelect).toHaveBeenCalledWith('cnv_a');
    });

    it('deslizar sigue siendo cerrar y asignar, y no elige; bajar la lista tampoco', () => {
        const onSwipe = vi.fn();
        show({ extras: { onSwipe } });
        const el = chatRow('Beto Díaz');
        down(el, 50, 100);
        fireEvent.pointerMove(el, { ...touch, clientX: 80, clientY: 101 });
        wait();
        fireEvent.pointerMove(el, { ...touch, clientX: 160, clientY: 102 });
        fireEvent.pointerUp(el, { ...touch, clientX: 160, clientY: 102 });
        expect(onSwipe).toHaveBeenCalledTimes(1);
        expect(onSwipe.mock.calls[0]?.[1]).toBe('close');
        expect(bar()).toBeNull();
        down(el, 100, 100);
        fireEvent.pointerMove(el, { ...touch, clientX: 101, clientY: 130 });
        wait();
        expect(bar()).toBeNull();
    });

    it('mientras se elige, deslizar no cierra ni asigna', () => {
        const onSwipe = vi.fn();
        show({ extras: { onSwipe } });
        hold(chatRow('Beto Díaz'));
        const el = chatRow('Carla Paz');
        down(el, 50, 100);
        fireEvent.pointerMove(el, { ...touch, clientX: 160, clientY: 101 });
        fireEvent.pointerUp(el, { ...touch, clientX: 160, clientY: 101 });
        expect(onSwipe).not.toHaveBeenCalled();
    });

    it('el menú del celular no se abre encima al mantener presionado', () => {
        show();
        const el = chatRow('Beto Díaz');
        down(el);
        expect(fireEvent.contextMenu(el)).toBe(false);
    });
});

describe('lo que se les hace', () => {
    const pickTwo = async () => {
        await userEvent.click(boxOf('Ana Ruiz'));
        await userEvent.click(boxOf('Beto Díaz'));
    };

    it('asignar: a mí, a otra persona con su estado, a un equipo o sin asignar; va con quien se veía asignado', async () => {
        show({ rows: [row('cnv_a'), row('cnv_b', { assignee: { id: 'usr_2', name: 'Mateo' } }), row('cnv_c')] });
        await pickTwo();
        await userEvent.click(action('Asignar'));
        const menu = await screen.findByRole('menu');
        expect(await within(menu).findByRole('menuitem', { name: /Mateo.*Almuerzo/ })).toBeInTheDocument();
        expect(await within(menu).findByRole('menuitem', { name: /Logística/ })).toBeInTheDocument();
        await userEvent.click(within(menu).getByRole('menuitem', { name: 'Asignármelos' }));
        await waitFor(() => expect(sent()).toHaveLength(1));
        const [path, body] = sent()[0] ?? [];
        expect(path).toBe('/api/w/ws_1/inbox/bulk');
        expect(body).toMatchObject({ action: 'assign', user_id: 'usr_1', conversations: ['cnv_a', 'cnv_b'], seen: { cnv_a: null, cnv_b: 'usr_2' } });
        expect(body?.key).toMatch(/^[0-9a-f-]{36}$/);
        await waitFor(() => expect(toasts()).toEqual(['Te asignaste 2 chats']));
        expect(bar()).toBeNull();
    });

    it('«Deshacer» los devuelve a como estaban y dice cuántos', async () => {
        show();
        await pickTwo();
        await userEvent.click(action('Asignar'));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Asignármelos' }));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        const [done] = useToasts.getState().toasts;
        expect(done?.action?.label).toBe('Deshacer');
        act(() => done?.action?.onClick());
        await waitFor(() => expect(sent()[1]).toEqual(['/api/w/ws_1/inbox/bulk/undo', { token: 'tok_1' }]));
        await waitFor(() => expect(toasts()).toContain('2 chats volvieron a como estaban'));
    });

    it('quien no ve todos los chats no puede dárselos a otra persona', async () => {
        show({ ws: { ...workspace, abilities: ['viewWorkspace', 'useInbox'] } as unknown as Workspace });
        await userEvent.click(boxOf('Ana Ruiz'));
        await userEvent.click(action('Asignar'));
        const menu = await screen.findByRole('menu');
        expect(await within(menu).findByRole('menuitem', { name: /Logística/ })).toBeInTheDocument();
        expect(within(menu).getByRole('menuitem', { name: 'Asignármelo' })).toBeInTheDocument();
        expect(within(menu).queryByRole('menuitem', { name: /Mateo/ })).toBeNull();
    });

    it('cerrar dice antes que a nadie le llega un mensaje, y dice cuántos siguen igual', async () => {
        post.mockResolvedValueOnce({ done: 1, skipped: [{ reason: 'closed', count: 1 }], missing: [], undo: 'tok_1', queued: 0 });
        show();
        await pickTwo();
        await userEvent.click(action('Cerrar'));
        const dialog = await screen.findByRole('alertdialog', { name: '¿Cerrar 2 chats?' });
        expect(dialog).toHaveTextContent('A ningún cliente le llega un mensaje');
        expect(dialog).toHaveTextContent('¿Cómo te atendimos?');
        expect(sent()).toHaveLength(0);
        await userEvent.click(within(dialog).getByRole('button', { name: 'Cerrar 2 chats' }));
        await waitFor(() => expect(sent()[0]?.[1]).toMatchObject({ action: 'close', conversations: ['cnv_a', 'cnv_b'] }));
        await waitFor(() => expect(toasts()).toEqual(['1 chat cerrado | 1 sigue igual: ya estaba cerrado.']));
    });

    it('al cerrar varios se puede decir cómo terminaron, uno para todos, o cerrarlos sin decirlo', async () => {
        asks = 'ask';
        show();
        await pickTwo();
        await userEvent.click(action('Cerrar'));
        const dialog = await screen.findByRole('alertdialog', { name: '¿Cerrar 2 chats?' });
        const group = await within(dialog).findByRole('group', { name: '¿Cómo terminaron?' });
        expect(group).toHaveAccessibleDescription('El que elijas queda en todos. Si no eliges, quedan sin resultado.');
        const sold = within(group).getByRole('button', { name: 'Vendido' });
        await userEvent.click(sold);
        expect(sold).toHaveAttribute('aria-pressed', 'true');
        await userEvent.click(sold); // tocarlo otra vez lo suelta
        expect(sold).toHaveAttribute('aria-pressed', 'false');
        await userEvent.click(within(group).getByRole('button', { name: 'Resuelto' }));
        await userEvent.click(within(dialog).getByRole('button', { name: 'Cerrar 2 chats' }));
        await waitFor(() => expect(sent()[0]?.[1]).toMatchObject({ action: 'close', outcome: 'resolved', conversations: ['cnv_a', 'cnv_b'] }));
        await waitFor(() => expect(toasts()).toEqual(['2 chats cerrados: Resuelto']));

        // La próxima vez empieza sin ninguno elegido.
        await userEvent.click(boxOf('Carla Paz'));
        await userEvent.click(action('Cerrar'));
        const again = await screen.findByRole('alertdialog', { name: '¿Cerrar 1 chat?' });
        expect(within(await within(again).findByRole('group', { name: '¿Cómo terminó?' })).queryByRole('button', { pressed: true })).toBeNull();
        await userEvent.click(within(again).getByRole('button', { name: 'Cerrar 1 chat' }));
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(sent()[1]?.[1]).not.toHaveProperty('outcome');
    });

    it('si el negocio lo pide, no se cierran sin decirlo; los de la familia no preguntan', async () => {
        asks = 'required';
        show({ rows: [row('cnv_a', { contact: { id: 'cnt_a', name: 'Ana Ruiz', relationship: 'personal' } }), row('cnv_b')] });
        await userEvent.click(boxOf('Ana Ruiz'));
        await userEvent.click(action('Cerrar'));
        const family = await screen.findByRole('alertdialog', { name: '¿Cerrar 1 chat?' });
        expect(within(family).queryByRole('group')).toBeNull();
        expect(within(family).getByRole('button', { name: 'Cerrar 1 chat' })).toBeEnabled();
        await userEvent.click(within(family).getByRole('button', { name: 'Cancelar' }));
        await userEvent.click(boxOf('Beto Díaz'));
        await userEvent.click(action('Cerrar'));
        const both = await screen.findByRole('alertdialog', { name: '¿Cerrar 2 chats?' });
        const go = within(both).getByRole('button', { name: 'Cerrar 2 chats' });
        expect(go).toBeDisabled();
        expect(within(both).getByRole('group', { name: '¿Cómo terminaron?' })).toHaveAccessibleDescription('Elige uno para poder cerrarlos: queda en todos.');
        await userEvent.click(within(both).getByRole('button', { name: 'Vendido' }));
        expect(go).toBeEnabled();
    });

    it('el que lleva otra persona, donde solo la nombraron, no tiene casilla ni se elige con la X', async () => {
        const named = { note: 'cnn_1', by: 'Laura', at: '2026-12-10T15:00:00Z', seen: true, guest: true, until: '2027-01-09T15:00:00Z' };
        show({ rows: [row('cnv_a'), row('cnv_b', { mention: named })], selected: 'cnv_b' });
        expect(screen.queryByRole('checkbox', { name: 'Elegir el chat de Beto Díaz' })).toBeNull();
        // Tampoco se le dibuja al pasar el mouse: la foto se queda.
        expect(rowOf('Ana Ruiz').innerHTML).toContain('group-hover/row');
        expect(rowOf('Beto Díaz').innerHTML).not.toContain('group-hover/row');
        const user = userEvent.setup();
        await user.keyboard('x');
        expect(bar()).toBeNull();
        expect(toasts()).toEqual(['Ese chat lo lleva otra persona: solo te nombraron en una nota.']);
        await user.click(boxOf('Ana Ruiz'));
        expect(within(bar() as HTMLElement).queryByRole('button', { name: 'Elegir todos' })).toBeNull();
    });

    it('etiquetar: se ve cuál tienen todos, cuál algunos y cuál ninguno, se cambian varias y la selección sigue', async () => {
        show({ rows: [row('cnv_a', { labels: ['VIP', 'Demorado'] }), row('cnv_b', { labels: ['VIP'] }), row('cnv_c')] });
        await pickTwo();
        await userEvent.click(action('Etiquetar'));
        const box = await screen.findByRole('dialog', { name: 'Etiquetas de 2 chats' });
        const label = (name: RegExp) => within(box).getByRole('checkbox', { name });
        await waitFor(() => expect(label(/Mayorista/)).toHaveAttribute('aria-checked', 'false'));
        expect(label(/VIP/)).toHaveAttribute('aria-checked', 'true');
        expect(label(/Demorado/)).toHaveAttribute('aria-checked', 'mixed');
        expect(label(/Demorado/)).toHaveTextContent('La tiene 1 de 2');
        expect(within(box).getByRole('button', { name: 'Guardar' })).toBeDisabled();
        await userEvent.click(label(/VIP/));
        await userEvent.click(label(/Demorado/));
        expect(label(/Demorado/)).toHaveAttribute('aria-checked', 'true');
        await userEvent.type(within(box).getByRole('textbox'), 'Urgente');
        await userEvent.click(within(box).getByRole('button', { name: /Urgente/ }));
        await userEvent.click(within(box).getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(sent()[0]?.[1]).toMatchObject({ action: 'labels', labels_add: ['Demorado', 'Urgente'], labels_remove: ['VIP'] }));
        await waitFor(() => expect(toasts()).toEqual(['Cambiaste las etiquetas de 2 chats']));
        expect(chosen()).toEqual(['Ana Ruiz', 'Beto Díaz']);
    });

    it('posponer ofrece las horas del negocio y dice cuándo vuelven', async () => {
        post.mockResolvedValueOnce({ done: 2, skipped: [], missing: [], undo: 'tok_1', queued: 0, until: '2026-12-11T14:00:00+00:00' });
        show();
        await pickTwo();
        await userEvent.click(action('Posponer'));
        const menu = await screen.findByRole('menu');
        await waitFor(() => expect(within(menu).getByRole('menuitem', { name: /Mañana a las 9/ })).toHaveTextContent(/9:00/));
        // «Esta tarde» no sale si el hub ya no la ofrece.
        expect(within(menu).queryByRole('menuitem', { name: /Esta tarde/ })).toBeNull();
        await userEvent.click(within(menu).getByRole('menuitem', { name: /Mañana a las 9/ }));
        await waitFor(() => expect(sent()[0]?.[1]).toMatchObject({ action: 'snooze', preset: 'tomorrow_9' }));
        await waitFor(() => expect(toasts()[0]).toMatch(/^2 chats pospuestos: vuelven /));
    });

    it('«Más»: devolver a la IA solo si el agente está prendido, y marcar como leídos', async () => {
        show();
        await pickTwo();
        await userEvent.click(action('Más'));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Devolver a la IA' }));
        await waitFor(() => expect(sent()[0]?.[1]).toMatchObject({ action: 'give_back' }));
        cleanup();
        agentOn = false;
        show();
        await userEvent.click(boxOf('Ana Ruiz'));
        await userEvent.click(action('Más'));
        expect(await screen.findByRole('menuitem', { name: 'Marcar como leídos' })).toBeInTheDocument();
        expect(screen.queryByRole('menuitem', { name: 'Devolver a la IA' })).toBeNull();
    });

    it('con chats elegidos, los atajos son de los elegidos y no del chat abierto', async () => {
        show({ selected: 'cnv_e' });
        const user = userEvent.setup();
        await user.click(boxOf('Ana Ruiz'));
        await user.keyboard('e');
        expect(await screen.findByRole('alertdialog', { name: '¿Cerrar 1 chat?' })).toBeInTheDocument();
        await user.keyboard('{Escape}');
        // Escape cerró la pregunta, no la selección.
        expect(chosen()).toEqual(['Ana Ruiz']);
        await user.keyboard('a');
        await waitFor(() => expect(sent()[0]?.[1]).toMatchObject({ action: 'assign', user_id: 'usr_1', conversations: ['cnv_a'] }));
    });

    it('si falla se dice, la selección sigue y repetirlo usa la misma clave', async () => {
        post.mockRejectedValueOnce(new TypeError('Failed to fetch'));
        show();
        await pickTwo();
        await userEvent.click(action('Asignar'));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Asignármelos' }));
        await waitFor(() => expect(useToasts.getState().toasts[0]?.tone).toBe('error'));
        expect(chosen()).toHaveLength(2);
        await userEvent.click(action('Asignar'));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Asignármelos' }));
        await waitFor(() => expect(sent()).toHaveLength(2));
        expect(sent()[1]?.[1].key).toBe(sent()[0]?.[1].key);
    });

    it('al cambiar el filtro la selección sigue', async () => {
        show();
        await pickTwo();
        act(() => listNow.setFilters({ view: 'mine' }));
        expect(within(bar() as HTMLElement).getByText('2 chats elegidos')).toBeInTheDocument();
    });
});
