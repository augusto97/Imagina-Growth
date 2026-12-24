import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { aDetail, anEvent } from './cases.fixtures';
import { CaseSheet } from './CaseSheet';
import type { CaseDetail } from './types';

/*
 * El caso a un lado (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): se entiende de una mirada y nadie le escribe al cliente creyendo que era una
 * nota, ni al revés; lo que pasa mientras se escribe se lee antes de mandar, y cada ventana dice qué le va a llegar al cliente.
 */

let now: CaseDetail;
let sent: { path: string; body: Record<string, unknown> }[] = [];
let answer: (path: string) => unknown;
let client: QueryClient;

const agents = [
    { id: 'usr_1', name: 'Luisa Ortiz', version: '1', status: null, online: true, until: null },
    { id: 'usr_2', name: 'Pedro Gil', version: '1', status: 'lunch', online: false, until: null },
];

function Host({ chat }: { chat?: string }) {
    const [id, setId] = useState<string | null>('case_1');
    return <CaseSheet open={id !== null} id={id} onOpenChange={(open) => setId(open ? id : null)} onGo={setId} chat={chat} />;
}

function show({ abilities = ['useInbox', 'manageInbox', 'manageWorkspace', 'viewAllContacts', 'exportContacts'], chat }: { abilities?: string[]; chat?: string } = {}) {
    const workspace = { id: 'ws_1', name: 'Bolsos Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities, connections: { cases: true } } as unknown as Workspace;
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['me'], { user: { id: 'usr_1', name: 'Luisa Ortiz' }, workspaces: [workspace] });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/casos?caso=case_1']}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <Host chat={chat} />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    now = aDetail();
    sent = [];
    localStorage.clear();
    sessionStorage.clear();
    useToasts.setState({ toasts: [] });
    Element.prototype.scrollIntoView = () => undefined;
    answer = () => ({ data: now });
    vi.spyOn(api, 'get').mockImplementation((path) => {
        if (path.includes('/inbox/agents')) return Promise.resolve({ data: agents });
        if (path.includes('/inbox/teams')) return Promise.resolve({ data: [{ id: 'itm_1', name: 'Soporte', members: [{ id: 'usr_2', online: true }] }], max: 10 });
        if (path.includes('/cases/new')) return Promise.resolve({ data: { kinds: [{ key: 'claim' }, { key: 'return' }], orders: [now.about], appointments: [], open: [], solved: [], files: [] } });
        return Promise.resolve({ data: now });
    });
    vi.spyOn(api, 'post').mockImplementation((path, body) => {
        const values = body instanceof FormData ? Object.fromEntries(body.entries()) : ((body ?? {}) as Record<string, unknown>);
        if (!path.endsWith('/seen')) sent.push({ path: path.replace('/api/w/ws_1/cases/case_1/', ''), body: values });
        return Promise.resolve(path.endsWith('/seen') ? { read: 0 } : answer(path)).then((x) => (x instanceof Error ? Promise.reject(x) : x));
    });
    vi.spyOn(api, 'patch').mockImplementation((_path, body) => {
        sent.push({ path: 'patch', body: body as Record<string, unknown> });
        return Promise.resolve({ data: now });
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const toasts = () => useToasts.getState().toasts.map((x) => x.title);
const sheet = () => screen.findByRole('dialog', { name: 'El bolso llegó con la correa rota' });

describe('Un caso a un lado', () => {
    it('de una mirada: qué pasó, para cuándo, quién lo tiene y qué falta', async () => {
        now = aDetail({ checklist: [{ key: 'a', label: 'Recibimos el producto', done_at: '2026-12-22T15:00:00+00:00', by: 'Luisa Ortiz' }, { key: 'b', label: 'Lo revisamos', done_at: null, by: null }] as CaseDetail['checklist'] });
        show();
        const box = await sheet();
        expect(within(box).getByText(/Caso 1042 · Reclamo/)).toBeTruthy();
        expect(within(box).getByText(/Responder hasta el/)).toBeTruthy();
        expect(within(box).getByText('Quedan 13 días hábiles')).toBeTruthy();
        expect(within(box).getByRole('button', { name: 'En qué va: En revisión' })).toBeTruthy();
        expect(within(box).getByRole('button', { name: 'Responsable: Tú' })).toBeTruthy();
        expect(within(box).getByText(/Compré el bolso negro el 15/)).toBeTruthy();
        expect(within(box).getByRole('link', { name: /Pedido 2210/ })).toHaveAttribute('href', '/w/ws_1/contactos/ct_1?tab=pedidos');
        expect(within(box).getByText('1 de 2')).toBeTruthy();
        expect(within(box).getByRole('link', { name: 'Ver el chat' })).toHaveAttribute('href', '/w/ws_1/bandeja/conv_1');
        // Un solo botón principal: lo que cierra el caso.
        expect(within(box).getByRole('button', { name: 'Resolver' })).toBeTruthy();
    });

    it('sobre el chat no ofrece ir al mismo chat', async () => {
        show({ chat: 'conv_1' });
        await sheet();
        expect(screen.queryByRole('link', { name: 'Ver el chat' })).toBeNull();
    });

    it('el que ya no se puede ver lo dice, y no muestra nada suyo', async () => {
        vi.mocked(api.get).mockImplementation(() => Promise.reject(new ApiError(404, 'not_found', 'No existe')));
        show();
        expect(await screen.findByText('Este caso ya no está a tu cargo')).toBeTruthy();
        expect(screen.queryByText(/correa/)).toBeNull();
    });

    it('lo que agregó el cliente y nadie había visto va de primero, y sigue ahí después de marcarlo como visto', async () => {
        now = aDetail({ news: 'added', news_at: '2026-12-23T15:00:00+00:00', history: [anEvent({ kind: 'opened' }), anEvent({ id: 'cev_2', kind: 'added', actor: 'customer', by: null, at: '2026-12-23T15:00:00+00:00', body: 'También se dañó el cierre' })], version: 'cev_2' });
        show();
        const box = await sheet();
        const news = await within(box).findByText('Ana agregó algo');
        expect(news.compareDocumentPosition(within(box).getByText(/Compré el bolso negro/)) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(vi.mocked(api.post).mock.calls.filter(([p]) => p.endsWith('/seen'))).toHaveLength(1);
        now = { ...now, news: null, news_at: null };
        await act(() => client.invalidateQueries());
        expect(within(box).getByText('Ana agregó algo')).toBeTruthy();
    });

    it('lo que agregó hablando con el agente también va de primero', async () => {
        now = aDetail({ news: 'added', news_at: '2026-12-23T15:00:00+00:00', history: [anEvent({ kind: 'opened' }), anEvent({ id: 'cev_2', kind: 'added', actor: 'agent', by: null, at: '2026-12-23T15:00:00+00:00', body: 'La factura es la 88' })], version: 'cev_2' });
        show();
        const box = await sheet();
        const news = (await within(box).findByText('Ana agregó algo')).closest('[role]') ?? box;
        expect(within(news as HTMLElement).getAllByText('La factura es la 88').length).toBeGreaterThan(0);
        expect(within(box).getByText('Nuevo')).toBeTruthy(); // y en la historia
    });

    it('lo que escribió el agente dice si el cliente lo confirmó antes de abrirlo (0.93.0)', async () => {
        now = aDetail({ via: 'agent', reads: true });
        show();
        expect(await screen.findByText('Lo escribió el agente con IA y el cliente lo confirmó ·')).toBeTruthy();
        cleanup();
        now = aDetail({ via: 'agent' });
        show();
        expect(await screen.findByText('Lo escribió el agente con IA ·')).toBeTruthy();
        cleanup();
        // Corregir otra cosa no cambia de quién es el texto; corregir el texto, sí: ya no es lo que confirmó.
        now = aDetail({ via: 'agent', reads: true, history: [anEvent({ kind: 'opened' }), anEvent({ id: 'cev_2', kind: 'edited', fields: ['subject'], kinds: null })] });
        show();
        expect(await screen.findByText('Lo escribió el agente con IA y el cliente lo confirmó ·')).toBeTruthy();
        cleanup();
        now = aDetail({ via: 'agent', reads: true, history: [anEvent({ kind: 'opened' }), anEvent({ id: 'cev_2', kind: 'edited', fields: ['what'], kinds: null })] });
        show();
        expect(await screen.findByText('Lo escribió el agente con IA y tu equipo lo corrigió ·')).toBeTruthy();
    });

    it('los datos que escribió en la página pública y nadie comprobó se dicen como lo que son', async () => {
        now = aDetail({ known: false, via: 'form', sender: { name: 'Ana R.', email: 'otra@example.com', phone: null } });
        show();
        await sheet();
        expect(screen.getByText('Datos sin comprobar')).toBeTruthy();
        expect(screen.getByText('Ana R. · otra@example.com')).toBeTruthy();
    });

    it('si quien lo tenía ya no atiende, se dice donde se cambia; y se le pasa a otra persona o a un equipo', async () => {
        now = aDetail({ owner: { id: 'usr_9', name: 'Marta Díaz', here: false } });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        expect(screen.getByText('Marta Díaz ya no atiende en este negocio. Pásaselo a alguien.')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Responsable: Marta Díaz' }));
        await user.click(await screen.findByRole('menuitem', { name: /Pedro Gil/ }));
        await waitFor(() => expect(sent).toEqual([{ path: 'assign', body: { owner: 'usr_2', team: null, since: 'cev_1' } }]));
        await waitFor(() => expect(toasts()).toContain('Ahora lo tiene Pedro Gil'));
    });

    it('sin nadie a cargo se toma de un toque, y sigue en la cola de su equipo', async () => {
        now = aDetail({ owner: null, team: { id: 'itm_1', name: 'Soporte' } });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Tomarlo yo' }));
        await waitFor(() => expect(sent).toEqual([{ path: 'assign', body: { owner: 'usr_1', team: 'itm_1', since: 'cev_1' } }]));
        await waitFor(() => expect(toasts()).toContain('Ahora lo tienes tú'));
    });

    it('si al pasarlo la persona deja de verlo, la hoja se cierra y se dice por qué', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        answer = () => ({ data: null });
        await user.click(screen.getByRole('button', { name: 'Responsable: Tú' }));
        await user.click(await screen.findByRole('menuitem', { name: /Soporte/ }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(useToasts.getState().toasts.at(-1)).toMatchObject({ title: 'Ahora lo tiene Soporte', description: 'Ya no te sale: lo atiende otra persona.' });
    });

    it('quien no ve los chats de los demás solo puede tomarlo o soltarlo', async () => {
        now = aDetail({ owner: null });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show({ abilities: ['useInbox'] });
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Responsable: Sin responsable' }));
        expect(await screen.findByRole('menuitem', { name: 'Tomarlo yo' })).toBeTruthy();
        expect(screen.queryByRole('menuitem', { name: /Pedro Gil/ })).toBeNull();
    });
});

describe('Escribir en un caso', () => {
    it('al equipo y al cliente se les escribe por puertas distintas, y cada una dice a quién va', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Nota para el equipo' }));
        expect(screen.getByText('Solo lo ve tu equipo')).toBeTruthy();
        const note = screen.getByRole('textbox', { name: 'Nota para el equipo' });
        expect(note).toHaveFocus();
        await user.type(note, 'Es del lote que ya cambiamos');
        // Con la nota abierta no hay cómo mandarle nada al cliente sin cerrarla.
        expect(screen.queryByRole('button', { name: /Enviarle|Escribirle/ })).toBeNull();
        // Escape sale de la caja, no del caso, y lo escrito queda.
        await user.keyboard('{Escape}');
        expect(screen.getByRole('dialog')).toBeTruthy();
        await waitFor(() => expect(screen.getByRole('button', { name: /Nota para el equipo/ })).toHaveFocus());
        expect(screen.getByRole('button', { name: /Nota para el equipo.*Borrador/ })).toBeTruthy();
        // Lo de la nota nunca aparece en lo del cliente.
        await user.click(screen.getByRole('button', { name: 'Escribirle a Ana' }));
        const tell = screen.getByRole('textbox', { name: 'Escribirle a Ana' });
        expect(tell).toHaveValue('');
        expect(screen.getByText('Le llega al chat de WhatsApp.')).toBeTruthy();
        await user.type(tell, 'Ya pedimos el repuesto');
        await user.click(screen.getByRole('checkbox', { name: 'Queda esperando su respuesta' }));
        await user.click(screen.getByRole('button', { name: 'Enviarle a Ana' }));
        await waitFor(() => expect(sent).toHaveLength(1));
        expect(sent[0]).toMatchObject({ path: 'tell', body: { body: 'Ya pedimos el repuesto', wait: true, since: 'cev_1' } });
        await waitFor(() => expect(toasts()).toContain('Le escribiste a Ana'));
        // La nota sigue a medias donde estaba.
        await user.click(await screen.findByRole('button', { name: /Nota para el equipo/ }));
        await user.click(screen.getByRole('button', { name: 'Guardar la nota' }));
        await waitFor(() => expect(sent.at(-1)).toMatchObject({ path: 'note', body: { body: 'Es del lote que ya cambiamos' } }));
        await waitFor(() => expect(toasts()).toContain('Nota guardada'));
    });

    it('sin chat, correo ni teléfono, dice qué falta y deja darle el enlace; el botón no promete que le llega', async () => {
        now = aDetail({ route: { via: 'page', channel: null, account: null, away: false, missing: ['address'], to: null }, email: null, conversation_id: null });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Escribirle a Ana' }));
        expect(screen.getByText(/No dejó un teléfono ni un correo\./)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Agregar su teléfono o su correo' })).toHaveAttribute('href', '/w/ws_1/contactos/ct_1');
        expect(screen.getByRole('button', { name: 'Copiar el enlace para dárselo' })).toBeTruthy();
        await user.type(screen.getByRole('textbox', { name: 'Escribirle a Ana' }), 'Ven por tu cambio');
        await user.click(screen.getByRole('button', { name: 'Dejarlo en su página' }));
        await waitFor(() => expect(toasts()).toContain('Quedó en la página de su caso'));
    });

    it('si el cliente escribió algo mientras tanto, se lee antes de mandar y lo escrito sigue ahí', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Escribirle a Ana' }));
        await user.type(screen.getByRole('textbox', { name: 'Escribirle a Ana' }), 'Te mandamos otra correa');
        const later = aDetail({ history: [anEvent({ kind: 'opened' }), anEvent({ id: 'cev_2', kind: 'added', actor: 'customer', by: null, at: '2026-12-23T15:00:00+00:00', body: 'Mejor devuélvanme el dinero' })], version: 'cev_2' });
        answer = () => new ApiError(409, 'conflict', 'Este caso cambió', {}, { message: 'Este caso cambió', reason: 'changed', data: later });
        await user.click(screen.getByRole('button', { name: 'Enviarle a Ana' }));
        expect(await screen.findByText('Antes de seguir, mira lo que pasó mientras escribías')).toBeTruthy();
        expect(screen.getAllByText(/Mejor devuélvanme el dinero/).length).toBeGreaterThan(0);
        expect(screen.getByRole('textbox', { name: 'Escribirle a Ana' })).toHaveValue('Te mandamos otra correa');
        now = later;
        answer = () => ({ data: later });
        await user.click(screen.getByRole('button', { name: 'Enviar de todas formas' }));
        await waitFor(() => expect(sent).toHaveLength(2));
        // Ahora dice lo último que se leyó.
        expect(sent.map((s) => s.body.since)).toEqual(['cev_1', 'cev_2']);
    });

    it('una red que se cae no lo manda dos veces: el segundo intento es el mismo', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Escribirle a Ana' }));
        await user.type(screen.getByRole('textbox', { name: 'Escribirle a Ana' }), 'Hola');
        answer = () => new ApiError(0, 'network', 'Sin conexión');
        await user.click(screen.getByRole('button', { name: 'Enviarle a Ana' }));
        expect(await screen.findByRole('alert')).toBeTruthy();
        answer = () => ({ data: now });
        await user.click(screen.getByRole('button', { name: 'Enviarle a Ana' }));
        await waitFor(() => expect(sent).toHaveLength(2));
        expect(sent[0]?.body.client_id).toBeTruthy();
        expect(sent[1]?.body.client_id).toBe(sent[0]?.body.client_id);
    });

    it('de quien pidió borrar sus datos no hay cómo escribir ni a quién', async () => {
        now = aDetail({ contact: null, link: null, conversation_id: null, email: null });
        show();
        await sheet();
        expect(screen.getByText(/pidió borrar sus datos: el caso queda como registro/)).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Escribirle|Nota para el equipo|Resolver/ })).toBeNull();
    });
});

describe('Los pasos de un caso', () => {
    it('los pasos de una garantía se marcan de un toque; si no se pudo, vuelve a como estaba y se dice', async () => {
        now = aDetail({ kind: 'warranty', checklist: [{ key: 'a', label: 'Recibimos el producto', done_at: null, by: null }] as CaseDetail['checklist'] });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        answer = () => new ApiError(422, 'validation', 'Ese paso ya no está.');
        await user.click(screen.getByRole('checkbox', { name: /Recibimos el producto/ }));
        await waitFor(() => expect(toasts()).toContain('Ese paso ya no está.'));
        expect(screen.getByRole('checkbox', { name: /Recibimos el producto/ })).not.toBeChecked();
        expect(sent[0]).toEqual({ path: 'step', body: { key: 'a', done: true, since: 'cev_1' } });
    });

    it('esperar a otra empresa pide cuándo volver a mirarlo; el plazo sigue corriendo y se dice', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'En qué va: En revisión' }));
        expect(await screen.findByText('Esperar no detiene el plazo para responder.')).toBeTruthy();
        await user.click(screen.getByRole('menuitemradio', { name: 'Esperando a otra empresa…' }));
        const box = await screen.findByRole('dialog', { name: 'Queda esperando a otra empresa' });
        await user.type(within(box).getByLabelText(/Volver a mirarlo el/), '2030-01-15');
        await user.click(within(box).getByRole('button', { name: 'Dejarlo esperando' }));
        await waitFor(() => expect(sent).toEqual([{ path: 'wait', body: { on: 'other', check_on: '2030-01-15', since: 'cev_1' } }]));
    });

    it('dar más tiempo propone una fecha y no deja hacerlo sin decir por qué', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Dar más tiempo' }));
        const box = await screen.findByRole('dialog', { name: 'Dar más tiempo' });
        const go = within(box).getByRole('button', { name: 'Cambiar la fecha y contárselo' });
        expect(go).toBeDisabled();
        expect(within(box).getByLabelText<HTMLInputElement>('Nueva fecha para responder').value > '2027-01-14').toBe(true);
        await user.type(within(box).getByLabelText('Por qué'), 'El fabricante lo está revisando');
        await user.click(go);
        await waitFor(() => expect(sent[0]).toMatchObject({ path: 'extend', body: { reason: 'El fabricante lo está revisando' } }));
        expect(sent[0]?.body.client_id).toBeTruthy();
    });

    it('anularlo pide por qué, y corregir los datos solo manda lo que cambió', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Más opciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Corregir los datos' }));
        const edit = await screen.findByRole('dialog', { name: 'Corregir los datos' });
        expect(within(edit).getByRole('button', { name: 'Guardar cambios' })).toBeDisabled();
        await waitFor(() => expect(within(within(edit).getByLabelText('De qué es')).getAllByRole('option')).toHaveLength(2));
        await user.selectOptions(within(edit).getByLabelText('De qué es'), 'return');
        expect(within(edit).getByText('El plazo para responder sigue siendo el mismo.')).toBeTruthy();
        await user.click(within(edit).getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(sent).toEqual([{ path: 'patch', body: { kind: 'return', since: 'cev_1' } }]));

        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Corregir los datos' })).toBeNull());
        await user.click(screen.getByRole('button', { name: 'Más opciones' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Anular el caso' }));
        const cancel = await screen.findByRole('dialog', { name: 'Anular el caso 1042' });
        expect(within(cancel).getByRole('button', { name: 'Anular el caso' })).toBeDisabled();
        await user.type(within(cancel).getByLabelText('Por qué'), 'Se abrió dos veces');
        await user.click(within(cancel).getByRole('button', { name: 'Anular el caso' }));
        // Al cliente nunca se le contó que se abrió: tampoco se le escribe para esto sin que alguien lo pida.
        await waitFor(() => expect(sent[1]).toMatchObject({ path: 'cancel', body: { reason: 'Se abrió dos veces', tell: false } }));
    });
});

describe('Resolver un caso', () => {
    const open = async (user: ReturnType<typeof userEvent.setup>) => {
        await sheet();
        await user.click(screen.getByRole('button', { name: 'Resolver' }));
        return screen.findByRole('dialog', { name: 'Responder y resolver el caso 1042' });
    };

    it('llega con una propuesta de la IA que se dice que es suya, y avisa de los pasos que faltan', async () => {
        now = aDetail({ checklist: [{ key: 'a', label: 'Recibimos el producto', done_at: null, by: null }] as CaseDetail['checklist'] });
        answer = (path) => (path.endsWith('/answer') ? { data: { text: 'Hola, Ana. Te cambiamos la correa sin costo.', starter: 'Hola, Ana. Revisamos lo que nos contaste.' } } : { data: now });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        const box = await open(user);
        await waitFor(() => expect(within(box).getByLabelText('Tu respuesta')).toHaveValue('Hola, Ana. Te cambiamos la correa sin costo.'));
        expect(within(box).getByText('Propuesta de la IA: revísala antes de enviarla')).toBeTruthy();
        expect(within(box).getByText('Queda un paso sin marcar')).toBeTruthy();
        expect(within(box).getByRole('switch', { name: 'Avisarle ahora a Ana' })).toBeChecked();
        await user.click(within(box).getByRole('button', { name: 'Responder y resolver' }));
        await waitFor(() => expect(sent.at(-1)).toMatchObject({ path: 'resolve', body: { answer: 'Hola, Ana. Te cambiamos la correa sin costo.', tell: true } }));
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)).toMatchObject({ title: 'Resolviste el caso 1042', description: 'Le mandamos tu respuesta a Ana.' }));
    });

    it('sin IA trae solo el saludo, y con eso todavía no se puede resolver', async () => {
        answer = (path) => (path.endsWith('/answer') ? { data: { text: '', starter: 'Hola, Ana. Revisamos lo que nos contaste.' } } : { data: now });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        const box = await open(user);
        await waitFor(() => expect(within(box).getByLabelText('Tu respuesta')).toHaveValue('Hola, Ana. Revisamos lo que nos contaste.'));
        // Con eso solo no se puede mandar, y dice por qué.
        expect(within(box).getByText('Complétala: todavía no dice qué se decidió ni qué sigue.')).toBeTruthy();
        expect(within(box).getByRole('button', { name: 'Responder y resolver' })).toBeDisabled();
        await user.type(within(box).getByLabelText('Tu respuesta'), ' Te devolvemos el dinero hoy.');
        await user.click(within(box).getByRole('button', { name: 'Responder y resolver' }));
        await waitFor(() => expect(sent.at(-1)?.body.answer).toBe('Hola, Ana. Revisamos lo que nos contaste. Te devolvemos el dinero hoy.'));
    });

    it('lo que ya se había escrito manda: la propuesta no lo pisa y se puede pedir', async () => {
        answer = (path) => (path.endsWith('/answer') ? { data: { text: 'Propuesta', starter: 'Hola.' } } : { data: now });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        const box = await open(user);
        await waitFor(() => expect(within(box).getByLabelText('Tu respuesta')).toHaveValue('Propuesta'));
        await user.clear(within(box).getByLabelText('Tu respuesta'));
        await user.type(within(box).getByLabelText('Tu respuesta'), 'Mi respuesta');
        await user.click(within(box).getByRole('button', { name: 'Cancelar' }));
        await waitFor(() => expect(screen.queryByRole('dialog', { name: /Responder y resolver/ })).toBeNull());
        const asked = () => sent.filter((s) => s.path === 'answer').length;
        expect(asked()).toBe(1);
        const again = await open(user);
        expect(within(again).getByLabelText('Tu respuesta')).toHaveValue('Mi respuesta');
        await user.click(within(again).getByRole('button', { name: /propuesta de la IA|Proponer una respuesta con IA/ }));
        // No se vuelve a cobrar: es la misma de hace un momento.
        await waitFor(() => expect(asked()).toBe(1));
    });

    it('uno resuelto hace poco se puede volver a abrir; pasado el plazo, se abre otro por lo mismo', async () => {
        const solved = { status: 'resolved' as const, answer: 'Te cambiamos la correa.', resolved_at: '2026-12-23T15:00:00+00:00', took: 2, on_time: true, tone: null, left: null };
        now = aDetail({ ...solved, reopen_until: '2027-01-04' });
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show();
        await sheet();
        expect(screen.queryByRole('button', { name: 'Resolver' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Volver a abrirlo' }));
        const box = await screen.findByRole('dialog', { name: 'Volver a abrir el caso 1042' });
        expect(within(box).getByText(/empieza un plazo nuevo de 15 días hábiles/)).toBeTruthy();
        await user.click(within(box).getByRole('button', { name: 'Volver a abrirlo' }));
        await waitFor(() => expect(sent[0]).toMatchObject({ path: 'reopen', body: { body: '', tell: true } }));
        cleanup();
        now = aDetail({ ...solved, reopen_until: null });
        show();
        await sheet();
        expect(screen.getByRole('button', { name: 'Abrir otro caso' })).toBeTruthy();
    });
});
