import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect } from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { supportOrigin } from '@/features/agency/support';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { client, detail, part, rollout, row, table } from './fixtures';
import { RolloutPage } from './RolloutPage';
import type { ClientDetail, Rollout, RolloutRow, RolloutTableData } from './types';

/* «Llevar a mis clientes» de punta a punta en la pantalla (0.94.0, docs/diseno/para-la-agencia.md §2). */

const workspace = { id: 'ws_agency', name: 'Agencia', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['viewAgency'] } as unknown as Workspace;

const equal = client('ws_gym', 'Gimnasio Central');
const changed = client('ws_dental', 'Dental Norte', [{ state: 'changed', changed: true }]);
const alsoChanged = client('ws_spa', 'Spa Azul', [{ state: 'changed', changed: true }]);
const never = client('ws_cafe', 'Café La Montaña', [{ state: 'missing', version: null, piece: null }]);
const cannot = client('ws_store', 'Ferretería El Roble', [{ state: 'blocked', version: null, piece: null, why: 'No tiene WhatsApp conectado' }]);
const upToDate = client('ws_sonrisa', 'Consultorio Sonrisa', [{ state: 'current', version: 2 }], { origin: true });

interface World {
    table?: Partial<RolloutTableData>;
    clients?: RolloutTableData['clients'];
    details?: Record<string, Partial<ClientDetail>>;
    improvement?: unknown;
    rollouts?: Rollout[];
}

let where = '';
function Where() {
    const { pathname, search } = useLocation();
    useEffect(() => {
        where = pathname + search;
    }, [pathname, search]);
    return null;
}

/** Monta la página; `post` contesta lo que se envía. */
function show(world: World = {}, search = '', post: (path: string, body: unknown) => unknown = () => ({})) {
    const clients = world.clients ?? [equal, changed, never, cannot, upToDate];
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const one = /rollouts\/(\w+)$/.exec(path);
        if (one) return Promise.resolve({ rollout: world.rollouts?.find((r) => r.id === one[1]) ?? rollout() });
        if (path.endsWith('/improvement')) return Promise.resolve({ improvement: world.improvement ?? null });
        const of = /clients\/(\w+)\?unit=(\w+)$/.exec(path);
        if (of) return Promise.resolve(detail(world.details?.[of[1] ?? ''] ?? {}));
        return Promise.resolve(table(clients, world.table));
    });
    const posted = vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => Promise.resolve(post(path, body)));
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <MemoryRouter initialEntries={[`/w/ws_agency/agencia/plantillas/atp_1${search}`]}>
                    <Where />
                    <Routes>
                        <Route path="/w/:ws/agencia/plantillas/:templateId" element={<RolloutPage />} />
                        <Route path="*" element={null} />
                    </Routes>
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return posted;
}

const phone = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width: 767px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
const line = async (name: string) => (await screen.findByRole('button', { name })).closest('tr') as HTMLElement;
const carryButton = (count: number) => screen.findByRole('button', { name: count === 1 ? 'Llevar a 1 cliente' : `Llevar a ${count} clientes` });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('antes de tocar nada', () => {
    it('dice qué cambia una sola vez y cómo está cada cliente, con lo que no le quita nada a nadie ya elegido', async () => {
        show();
        expect(await screen.findByRole('heading', { level: 1, name: 'Llevar «Recordatorio de cita» a tus clientes' })).toBeInTheDocument();
        // Una vez en la lista y otra al abrir «Ver el antes y el después»: nunca repetida en cada cliente.
        expect(screen.getAllByText('Cambia el mensaje 1')).toHaveLength(2);
        const rows = { equal: await line('Gimnasio Central'), changed: await line('Dental Norte'), never: await line('Café La Montaña'), cannot: await line('Ferretería El Roble'), now: await line('Consultorio Sonrisa') };
        expect(within(rows.equal).getByText('Se actualiza')).toBeInTheDocument();
        expect(within(rows.equal).getByRole('checkbox')).toBeChecked();
        expect(within(rows.changed).getByText('El cliente la cambió')).toBeInTheDocument();
        expect(within(rows.changed).getByText('Se suma lo nuevo y lo suyo se queda')).toBeInTheDocument();
        expect(within(rows.changed).getByRole('checkbox')).toBeChecked();
        // A quien no la tiene no se le agrega si nadie lo pide; donde no se puede, se dice por qué y no hay casilla.
        expect(within(rows.never).getByRole('checkbox')).not.toBeChecked();
        expect(within(rows.cannot).getByText('No tiene WhatsApp conectado')).toBeInTheDocument();
        expect(within(rows.cannot).queryByRole('checkbox')).toBeNull();
        expect(within(rows.now).getByText('De aquí salió')).toBeInTheDocument();
        expect(await carryButton(2)).toBeInTheDocument();
        expect(screen.getByText('1 queda al día · 1 suma lo nuevo a lo suyo')).toBeInTheDocument();
    });

    it('se filtra por cómo está cada uno y se busca por el nombre, sin tildes', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show({ clients: [equal, changed, never, cannot, upToDate, client('ws_1', 'Uno'), client('ws_2', 'Dos'), client('ws_3', 'Óptica Visión'), client('ws_4', 'Cuatro')] });
        await user.type(await screen.findByRole('searchbox', { name: 'Buscar cliente' }), 'optica');
        expect(screen.getByRole('button', { name: 'Óptica Visión' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Uno' })).toBeNull();
        await user.clear(screen.getByRole('searchbox', { name: 'Buscar cliente' }));
        await user.selectOptions(screen.getByRole('combobox', { name: 'Mostrar' }), 'El cliente la cambió (1)');
        expect(screen.getAllByRole('row')).toHaveLength(2);
        expect(await line('Dental Norte')).toBeInTheDocument();
    });

    it('con el teclado se llega a «Llevar» sin pasar por cada cliente', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show({ clients: Array.from({ length: 12 }, (_, i) => client(`ws_${i}`, `Cliente ${i}`)) });
        await user.click(await screen.findByRole('button', { name: 'Ir a lo que elegiste' }));
        expect(screen.getByRole('region', { name: 'Lo que elegiste' })).toHaveFocus();
        await user.tab();
        expect(await carryButton(12)).toHaveFocus();
    });

    it('en el celular cada cliente va en su bloque, con las mismas opciones', async () => {
        phone();
        show();
        const item = (await screen.findByRole('button', { name: 'Dental Norte' })).closest('li') as HTMLElement;
        expect(screen.queryByRole('table')).toBeNull();
        expect(within(item).getByRole('checkbox', { name: 'Llevarla a Dental Norte' })).toBeChecked();
        expect(within(item).getByRole('button', { name: 'Revisar Dental Norte' })).toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: 'Elegir todos los que se pueden' })).toBeInTheDocument();
    });

    it('sin acceso de agencia no se ve', async () => {
        const abilities = workspace.abilities;
        workspace.abilities = [];
        show();
        await waitFor(() => expect(where).not.toContain('plantillas/atp_1'));
        expect(screen.queryByText('Tus clientes')).toBeNull();
        workspace.abilities = abilities;
    });
});

describe('un cliente que la cambió', () => {
    it('muestra qué cambió él, qué trae la mejora y lo que los dos cambiaron, y se elige qué hacer', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show({ details: { ws_dental: { kept: [part()] } } });
        await user.click(await screen.findByRole('button', { name: 'Revisar Dental Norte' }));
        const sheet = await screen.findByRole('dialog', { name: 'Dental Norte' });
        expect(await within(sheet).findByText('Tiene la versión 1 y el cliente le hizo 1 cambio.')).toBeInTheDocument();
        expect(within(sheet).getByRole('heading', { name: 'Lo que cambió Dental Norte' })).toBeInTheDocument();
        expect(within(sheet).getByRole('heading', { name: 'Lo que trae la mejora' })).toBeInTheDocument();
        expect(within(sheet).getByText('Los dos cambiaron lo mismo')).toBeInTheDocument();
        expect(within(sheet).getByRole('radio', { name: /Dejar lo suyo y sumar lo nuevo/ })).toBeChecked();
        await user.click(within(sheet).getByRole('radio', { name: /Poner la nueva/ }));
        // Al poner la nueva ya no se queda lo suyo.
        expect(within(sheet).queryByText('Los dos cambiaron lo mismo')).toBeNull();
        await user.click(within(sheet).getByRole('button', { name: 'Listo' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(within(await line('Dental Norte')).getByText('Se pone la nueva; la de antes se guarda')).toBeInTheDocument();
        expect(screen.getByText('1 queda al día · 1 cambia a la nueva')).toBeInTheDocument();
    });

    it('si al sumar no se podría publicar, no se ofrece: se deja como está y se dice por qué', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show({ details: { ws_dental: { merge: { ok: false, why: 'Quedaría un paso sin salida.', notes: [], changes: [] } } } });
        await user.click(await screen.findByRole('button', { name: 'Revisar Dental Norte' }));
        const sheet = await screen.findByRole('dialog', { name: 'Dental Norte' });
        expect(await within(sheet).findByText('Quedaría un paso sin salida.')).toBeInTheDocument();
        expect(within(sheet).getByRole('radio', { name: /Dejar lo suyo y sumar lo nuevo/ })).toBeDisabled();
        await waitFor(() => expect(within(sheet).getByRole('radio', { name: /Dejarla como está/ })).toBeChecked());
        await user.click(within(sheet).getByRole('button', { name: 'Listo' }));
        expect(await carryButton(1)).toBeInTheDocument();
    });

    it('«Hacer lo mismo en los que quedan» lleva la misma decisión a los demás que la cambiaron', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show({ clients: [equal, changed, alsoChanged, client('ws_law', 'Abogados Ríos', [{ state: 'changed' }])] });
        await user.click(await screen.findByRole('button', { name: 'Revisar Dental Norte' }));
        const sheet = await screen.findByRole('dialog', { name: 'Dental Norte' });
        await user.click(await within(sheet).findByRole('radio', { name: /Dejarla como está/ }));
        await user.click(within(sheet).getByRole('button', { name: 'Hacer lo mismo en los 2 que quedan' }));
        expect(await carryButton(1)).toBeInTheDocument();
        expect(useToasts.getState().toasts[0]?.title).toBe('2 clientes más: Dejarla como está');
    });

    it('«Que siga por su lado» se guarda al momento, y se puede unir de nuevo', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const posted = show({ clients: [changed, client('ws_far', 'Hotel Mirador', [{ state: 'detached' }])] });
        await user.click(await screen.findByRole('button', { name: 'Revisar Dental Norte' }));
        await user.click(await screen.findByRole('button', { name: 'Que siga por su lado' }));
        await waitFor(() => expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/templates/atp_1/clients/ws_dental/detach', { unit: 'main' }));
        await user.keyboard('{Escape}');
        await user.click(await screen.findByRole('button', { name: 'Unir de nuevo a Hotel Mirador' }));
        await waitFor(() => expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/templates/atp_1/clients/ws_far/attach', {}));
    });
});

describe('las copias de antes y la mejora por guardar', () => {
    it('propone unir las iguales y manda cuáles', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const same = (id: string, name: string) => client(id, name, [{ state: 'lookalike', piece: null, maybe: { id: `fl_${id}`, name: 'Recordatorio' } }]);
        const posted = show({ clients: [equal, same('ws_a', 'Óptica Visión'), same('ws_b', 'Hotel Mirador')] }, '', () => ({ joined: 2, left: 0, failed: [] }));
        expect(await screen.findByText('Estas 2 son iguales a la plantilla. ¿Las unimos?')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Unirlas' }));
        await waitFor(() =>
            expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/templates/atp_1/join', {
                clients: [
                    { id: 'ws_a', unit: 'main', piece: 'fl_ws_a' },
                    { id: 'ws_b', unit: 'main', piece: 'fl_ws_b' },
                ],
            }),
        );
    });

    it('si es igual a una versión de antes, lo dice', async () => {
        show({ clients: [client('ws_a', 'Óptica Visión', [{ state: 'lookalike', version: 1, piece: null, maybe: { id: 'fl_9', name: '' } }])] });
        expect(await screen.findByText('La de Óptica Visión es igual a la versión 1 de la plantilla. ¿La unimos?')).toBeInTheDocument();
    });

    it('«Guardar esta mejora» aparece cuando el cliente de donde salió la cambió', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const posted = show({ improvement: { client: { id: 'ws_spa', name: 'Spa Azul' }, rows: [part(), part({ key: 'b' })] } }, '', () => ({ template: { id: 'atp_1', version: 3 } }));
        expect(await screen.findByText('En Spa Azul hay 2 cambios que esta plantilla todavía no tiene')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Guardar esta mejora' }));
        await waitFor(() => expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/templates/atp_1/versions', {}));
        expect(useToasts.getState().toasts[0]?.title).toBe('Guardada como la versión 3. Ya la puedes llevar.');
    });
});

describe('llevarla', () => {
    it('llega como borrador si nadie pide publicarla, y dice qué pasa con lo apagado', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const sent = rollout({ id: 'aro_9', busy: true, publishable: 0, counts: { total: 2, doing: 2, draft: 0, waiting: 0, live: 0, failed: 0, skipped: 0, undone: 0 }, clients: [{ id: 'ws_gym', name: 'Gimnasio Central', pieces: [row({ status: 'pending', doing: 'apply' })] }] });
        const posted = show({ rollouts: [sent] }, '', () => ({ rollout: sent }));
        await user.click(await carryButton(2));
        const dialog = await screen.findByRole('dialog', { name: 'Llevar «Recordatorio de cita» a 2 clientes' });
        expect(within(dialog).getByRole('radio', { name: /Como borrador/ })).toBeChecked();
        expect(within(dialog).getByText('Lo que está apagado sigue apagado. Puedes deshacerlo durante 7 días.')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Llevar a 2 clientes' }));
        await waitFor(() =>
            expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/templates/atp_1/rollouts', {
                publish: false,
                clients: [
                    { id: 'ws_gym', unit: 'main', action: 'update' },
                    { id: 'ws_dental', unit: 'main', action: 'merge' },
                ],
            }),
        );
        // Queda a la vista el avance, y se puede salir.
        expect(await screen.findByText('Llevando la mejora')).toBeInTheDocument();
        expect(screen.getByRole('progressbar', { name: 'Avance' })).toBeInTheDocument();
        expect(screen.getByText('Puedes salir de aquí: sigue por su cuenta.')).toBeInTheDocument();
        expect(where).toContain('envio=aro_9');
    });

    it('«Publicarla en los que están igual» se puede elegir solo si alguno está igual', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const posted = show({}, '', () => ({ rollout: rollout() }));
        await user.click(await carryButton(2));
        await user.click(await screen.findByRole('radio', { name: /Publicarla en los que están igual/ }));
        await user.click(screen.getByRole('button', { name: 'Llevar y publicar' }));
        await waitFor(() => expect(posted).toHaveBeenCalledWith(expect.stringContaining('/rollouts'), expect.objectContaining({ publish: true })));
        cleanup();
        show({ clients: [changed] });
        await user.click(await carryButton(1));
        expect(await screen.findByRole('radio', { name: /Publicarla en los que están igual/ })).toBeDisabled();
        expect(screen.getByText('Ninguno de los que elegiste está igual.')).toBeInTheDocument();
    });

    it('un grupo en uso dice en qué y a cuántas personas pasa', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const group = client('ws_gym', 'Gimnasio Central', [{ kind: 'segment', name: 'Compradores fieles', uses: '2 campañas programadas y 1 automatización' }]);
        show({ clients: [group], table: { template: { id: 'atp_1', name: 'Compradores fieles', kind: 'segment', version: 2, saved_at: null, source: null } }, details: { ws_gym: { kind: 'segment', uses: '2 campañas programadas y 1 automatización', used_in: [{ kind: 'campaign', name: 'Navidad' }], people: { now: 120, merge: 95, replace: 95 } } } });
        expect(within(await line('Gimnasio Central')).getByText('En uso en 2 campañas programadas y 1 automatización')).toBeInTheDocument();
        await user.click(await carryButton(1));
        await user.click(await screen.findByRole('radio', { name: /Publicarla en los que están igual/ }));
        const dialog = screen.getByRole('dialog');
        expect(await within(dialog).findByText('Este grupo ya se usa: cambia a quién le llega')).toBeInTheDocument();
        expect(await within(dialog).findByText(/Pasa de 120 a 95 personas/)).toBeInTheDocument();
    });
});

describe('lo que ya se llevó', () => {
    const failed = { id: 'ws_spa', name: 'Spa Azul', pieces: [row({ status: 'failed', error: 'Se interrumpió. Inténtalo otra vez.', can_undo: false, can_publish: false })] };
    const drafted = { id: 'ws_gym', name: 'Gimnasio Central', pieces: [row()] };
    const kept = { id: 'ws_dental', name: 'Dental Norte', pieces: [row({ action: 'merge', status: 'live', can_publish: false, kept: ['Cambia el mensaje 1'], notes: ['Está apagada en este negocio, y así sigue.'] })] };
    const sent = rollout({ counts: { total: 3, doing: 0, draft: 1, waiting: 0, live: 1, failed: 1, skipped: 0, undone: 0 }, clients: [drafted, kept, failed] });
    const heads = [{ id: sent.id, version: 2, busy: false, created_at: sent.created_at, counts: sent.counts }] as unknown as RolloutTableData['rollouts'];

    it('al entrar muestra el que dejó algo pendiente: qué falló, qué falta por publicar y qué se quedó como lo tenía el cliente', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const posted = show({ table: { rollouts: heads }, rollouts: [sent] }, '', () => ({ queued: 1, rollout: sent }));
        expect(await screen.findByText('1 listo · 1 por publicar · 1 falló')).toBeInTheDocument();
        expect(screen.getByText('Se interrumpió. Inténtalo otra vez.')).toBeInTheDocument();
        expect(screen.getByText('No entró, porque el cliente también lo cambió: cambia el mensaje 1.')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Intentar otra vez: Spa Azul' }));
        await waitFor(() => expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/rollouts/aro_1/retry', { clients: ['ws_spa'] }));
        // Publicar pide confirmación y dice qué pasa con quien va a la mitad.
        await user.click(screen.getByRole('button', { name: 'Publicarla en el que está igual' }));
        expect(await screen.findByText(/quien va a la mitad termina la que empezó/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Publicar' }));
        await waitFor(() => expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/rollouts/aro_1/publish', {}));
    });

    it('lo que se arregla en la cuenta del cliente tiene un enlace a esa pieza, y desde allá se vuelve a este panel', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const told = 'Falta completar 1 enlace con lo de este negocio. Ya se está usando, así que sigue como estaba: haz el cambio desde su cuenta.';
        const other = (id: string, over: Partial<RolloutRow>) => ({ id, name: id.slice(3), pieces: [row({ status: 'live', can_publish: false, ...over })] });
        const world = rollout({
            clients: [
                { id: 'ws_dental', name: 'Dental Norte', pieces: [row({ kind: 'template', piece: 'tpl_1', error: told })] },
                // La que quedó lista y sin nada que decir, la que falló antes de existir y la que se deshizo no llevan a ninguna parte.
                other('ws_uno', {}),
                other('ws_dos', { status: 'failed', piece: null, error: 'La borraron en su cuenta.' }),
                other('ws_tres', { status: 'undone', notes: ['Su equipo la descartó.'] }),
                other('ws_cuatro', { kind: 'agent', piece: 'agent', notes: ['Está apagada en este negocio, y así sigue.'] }),
                other('ws_cinco', {}),
                other('ws_seis', {}),
                other('ws_siete', {}),
                other('ws_ocho', {}),
            ],
        });
        show({ rollouts: [world] }, '?envio=aro_1');
        // Con muchos clientes, el que no se pudo publicar queda a la vista: los que están bien van plegados.
        expect((await screen.findByText(told)).closest('details')).toBeNull();
        expect(screen.getByText('cinco').closest('details')).not.toBeNull();
        const links = screen.getAllByRole('link', { name: /^Abrir en su cuenta/, hidden: true });
        expect(links.map((a) => [a.getAttribute('aria-label'), a.getAttribute('href')])).toEqual([
            ['Abrir en su cuenta: Dental Norte', '/w/ws_dental/plantillas/tpl_1'],
            ['Abrir en su cuenta: cuatro', '/w/ws_cuatro/bandeja/agente'],
        ]);
        await user.click(screen.getByRole('link', { name: 'Abrir en su cuenta: Dental Norte' }));
        expect(where).toBe('/w/ws_dental/plantillas/tpl_1');
        expect(supportOrigin()).toBe('ws_agency');
    });

    it('sigue a la vista al terminar, aunque ya no quede nada pendiente', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const world: World = { table: { rollouts: heads }, rollouts: [sent] };
        const done = { ...sent, publishable: 0, counts: { ...sent.counts, draft: 0, failed: 0, live: 3 } };
        show(world, '', () => {
            world.table = { rollouts: heads?.map((h) => ({ ...h, counts: done.counts })) };
            world.rollouts = [done];
            return { queued: 1, rollout: done };
        });
        await user.click(await screen.findByRole('button', { name: 'Publicarla en el que está igual' }));
        await user.click(await screen.findByRole('button', { name: 'Publicar' }));
        expect(await screen.findByText('3 listos')).toBeInTheDocument();
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(screen.getByText('3 listos')).toBeInTheDocument();
    });

    it('deshacer pregunta donde la volvieron a cambiar, y ahí se decide solo en ese', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const asks = rollout({ publishable: 0, counts: { total: 1, doing: 0, draft: 0, waiting: 0, live: 1, failed: 0, skipped: 0, undone: 0 }, clients: [{ id: 'ws_gym', name: 'Gimnasio Central', pieces: [row({ status: 'live', can_publish: false, ask: 'changed_since', ask_text: 'La volvieron a cambiar después de llevarla.' })] }] });
        const posted = show({ rollouts: [asks] }, '?envio=aro_1', () => ({ queued: 1, rollout: asks }));
        expect(await screen.findByText('La volvieron a cambiar después de llevarla.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Deshacer en todos' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Deshacer de todas formas: Gimnasio Central' }));
        await waitFor(() => expect(posted).toHaveBeenCalledWith('/api/w/ws_agency/agency/rollouts/aro_1/undo', { clients: ['ws_gym'], force: true }));
    });

    it('un envío de antes se vuelve a abrir desde el historial', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const done = { ...sent, id: 'aro_7', publishable: 0, counts: { total: 3, doing: 0, draft: 0, waiting: 0, live: 3, failed: 0, skipped: 0, undone: 0 } };
        show({ table: { rollouts: [{ id: 'aro_7', version: 1, busy: false, created_at: sent.created_at, counts: done.counts }] as unknown as RolloutTableData['rollouts'] }, rollouts: [done] });
        await user.click(await screen.findByText('Lo que ya llevaste: 1 vez'));
        await user.click(screen.getByRole('button', { name: 'Ver' }));
        expect(await screen.findByRole('button', { name: 'Deshacer en todos' })).toBeInTheDocument();
        expect(where).toContain('envio=aro_7');
    });
});
