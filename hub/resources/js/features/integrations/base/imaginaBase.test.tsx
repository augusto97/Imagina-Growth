import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { BaseOverview, BaseSyncRow, CatalogField } from './api';
import { ImaginaBasePage } from './ImaginaBasePage';
import {
    accepts,
    addableFields,
    baseUrlProblem,
    draftBody,
    draftFrom,
    draftProblem,
    fieldChoices,
    missingGrowthId,
    newDraft,
    optionsProblem,
    rowError,
    rowsFromSuggestions,
    rowsProblem,
    stepOfError,
    syncProgress,
    syncState,
    tokenProblem,
    visibleSources,
    webhookState,
} from './logic';

/* Imagina Base (0.64.0, modulos.md M19): la lógica del asistente y la pantalla. */

const cat = (key: string, kind: string, both = false, match = false): CatalogField => ({ key, kind, label: key, both, match, suggest: [] });

const contactsCatalog: CatalogField[] = [
    cat('growth_id', 'text', false, true),
    cat('name', 'text', true),
    cat('email', 'email', true, true),
    cat('phone', 'phone', true, true),
    cat('city', 'text', true),
    cat('lifecycle', 'select'),
    cat('orders_count', 'number'),
    cat('revenue', 'money'),
    cat('last_order_at', 'date'),
    cat('url', 'url'),
    cat('birthday', 'date', true),
];

const ordersCatalog: CatalogField[] = [cat('growth_id', 'text', false, true), cat('number', 'text', false, true), cat('contact', 'relation'), cat('total', 'money'), cat('status', 'select')];

const sync = (over: Partial<BaseSyncRow> = {}): BaseSyncRow => ({
    id: 'bsy_1',
    source: 'contacts',
    list: { id: 7, name: 'Clientes', url: 'https://base.imagina.cloud/lists/clientes/records' },
    fields: [
        { growth: 'growth_id', field_id: 1, direction: 'out', label: 'ID' },
        { growth: 'name', field_id: 2, direction: 'both', label: 'Nombre' },
        { growth: 'email', field_id: 3, direction: 'out', label: 'Correo' },
    ],
    options: { segment_id: null, segment_name: null, pipeline_id: null, pipeline_name: null, only_paid: false },
    create_from_base: false,
    enabled: true,
    status: 'ok',
    last_error: null,
    paused_until: null,
    caught_up: true,
    last_synced_at: '2027-07-12T15:00:00Z',
    counts: { total: 120, linked: 90, from_base: 0, failed: 0, retrying: 0, deleted: 0 },
    ...over,
});

describe('el asistente', () => {
    it('acepta los mismos tipos de campo que el servidor', () => {
        expect(accepts('email', 'email')).toBe(true);
        expect(accepts('email', 'text')).toBe(true);
        expect(accepts('email', 'number')).toBe(false);
        expect(accepts('money', 'currency')).toBe(true);
        expect(accepts('relation', 'text')).toBe(false);
    });

    it('una lista nueva trae los datos de siempre, todos «Crear en Base», y la relación solo con los clientes ya en Base', () => {
        const d = newDraft('contacts', contactsCatalog, 'Clientes', false);
        expect(d.list).toEqual({ mode: 'create', name: 'Clientes' });
        expect(d.rows.map((r) => r.growth)).toEqual(['growth_id', 'name', 'email', 'phone', 'city', 'lifecycle', 'orders_count', 'revenue', 'last_order_at', 'url']);
        expect(d.rows.every((r) => r.target === 'create')).toBe(true);
        expect(d.rows.find((r) => r.growth === 'name')?.direction).toBe('both');
        expect(d.rows.find((r) => r.growth === 'growth_id')?.direction).toBe('out');
        expect(newDraft('orders', ordersCatalog, 'Pedidos', false).rows.map((r) => r.growth)).not.toContain('contact');
        expect(newDraft('orders', ordersCatalog, 'Pedidos', true).rows.map((r) => r.growth)).toContain('contact');
    });

    it('con una lista que ya existe usa lo emparejado y agrega el ID de Growth si falta', () => {
        const rows = rowsFromSuggestions(contactsCatalog, [
            { growth: 'email', field_id: 11, direction: 'both' },
            { growth: 'lifecycle', field_id: 12, direction: 'both' },
        ]);
        expect(rows).toEqual([
            { growth: 'growth_id', target: 'create', direction: 'out' },
            { growth: 'email', target: 11, direction: 'both' },
            { growth: 'lifecycle', target: 12, direction: 'out' },
        ]);
    });

    it('ofrece solo los campos que sirven, sin repetir, y la relación hacia la lista de clientes', () => {
        const fields = [
            { id: 1, label: 'Correo', slug: 'correo', type: 'email', is_unique: false, is_primary: false, target_list_id: null },
            { id: 2, label: 'Notas', slug: 'notas', type: 'long_text', is_unique: false, is_primary: false, target_list_id: null },
            { id: 3, label: 'Total', slug: 'total', type: 'currency', is_unique: false, is_primary: false, target_list_id: null },
            { id: 4, label: 'Cliente', slug: 'cliente', type: 'relation', is_unique: false, is_primary: false, target_list_id: 7 },
            { id: 5, label: 'Proveedor', slug: 'proveedor', type: 'relation', is_unique: false, is_primary: false, target_list_id: 9 },
        ];
        const rows = [
            { growth: 'email', target: null, direction: 'out' as const },
            { growth: 'total', target: 3, direction: 'out' as const },
        ];
        expect(fieldChoices(cat('email', 'email'), fields, rows, 0, 7).map((f) => f.id)).toEqual([1]);
        expect(fieldChoices(cat('revenue', 'money'), fields, rows, 5, 7).map((f) => f.id)).toEqual([]);
        expect(fieldChoices(cat('contact', 'relation'), fields, rows, 5, 7).map((f) => f.id)).toEqual([4]);
        expect(fieldChoices(cat('contact', 'relation'), fields, rows, 5, null)).toEqual([]);
        expect(addableFields(ordersCatalog, [{ growth: 'growth_id', target: 'create', direction: 'out' }], false).map((f) => f.key)).toEqual(['number', 'total', 'status']);
    });

    it('dice qué falta en cada paso, igual que el servidor', () => {
        const d = newDraft('contacts', contactsCatalog, 'Clientes', false);
        expect(draftProblem(d)).toBeNull();
        expect(draftProblem({ ...d, list: { mode: 'create', name: '  ' } })).toBe('listName');
        expect(draftProblem({ ...d, list: { mode: 'existing', id: null } })).toBe('listPick');
        expect(rowsProblem({ ...d, rows: [] })).toBe('empty');
        expect(rowsProblem({ ...d, rows: [{ growth: 'email', target: null, direction: 'out' }] })).toBe('unpicked');
        expect(rowsProblem({ ...d, rows: [{ growth: 'city', target: 'create', direction: 'out' }] })).toBe('noKey');
        // Toda fuente lleva el ID de Growth: el correo o el número de pedido no bastan (un alta cortada duplicaría).
        expect(rowsProblem({ ...d, rows: [{ growth: 'email', target: 'create', direction: 'out' }] })).toBe('noKey');
        expect(rowsProblem({ source: 'orders', rows: [{ growth: 'number', target: 'create', direction: 'out' }] })).toBe('noKey');
        expect(rowsProblem({ source: 'leads', rows: [{ growth: 'growth_id', target: 4, direction: 'out' }] })).toBeNull();
        // Una sincronización guardada antes sin el ID de Growth: la tarjeta pide editarla.
        expect(missingGrowthId([{ growth: 'email' }, { growth: 'name' }])).toBe(true);
        expect(missingGrowthId([{ growth: 'growth_id' }, { growth: 'email' }])).toBe(false);
        const onlyName = { ...d, createFromBase: true, rows: [{ growth: 'growth_id', target: 'create' as const, direction: 'out' as const }, { growth: 'name', target: 'create' as const, direction: 'both' as const }] };
        expect(optionsProblem(onlyName)).toBe('fromBaseWho');
        expect(optionsProblem({ ...onlyName, rows: [{ growth: 'email', target: 'create', direction: 'out' }] })).toBe('fromBaseId');
        expect(optionsProblem({ ...onlyName, source: 'orders' })).toBeNull();
    });

    it('arma el cuerpo de guardar con la lista, los campos y las opciones de cada fuente', () => {
        const d = { ...newDraft('contacts', contactsCatalog, ' Clientes ', false), segmentId: 'sg_1', createFromBase: true };
        const body = draftBody({ ...d, rows: [{ growth: 'growth_id', target: 'create', direction: 'out' }, { growth: 'email', target: 3, direction: 'both' }] });
        expect(body).toEqual({
            list: { create: { name: 'Clientes' } },
            fields: [
                { growth: 'growth_id', create: true, direction: 'out' },
                { growth: 'email', field_id: 3, direction: 'both' },
            ],
            options: { segment_id: 'sg_1' },
            create_from_base: true,
        });
        const orders = { ...newDraft('orders', ordersCatalog, 'Pedidos', false), list: { mode: 'existing' as const, id: 9 }, onlyPaid: true, createFromBase: true };
        expect(draftBody(orders)).toMatchObject({ list: { id: 9 }, options: { only_paid: true }, create_from_base: false });
        expect(draftFrom(sync()).rows).toEqual([
            { growth: 'growth_id', target: 1, direction: 'out' },
            { growth: 'name', target: 2, direction: 'both' },
            { growth: 'email', target: 3, direction: 'out' },
        ]);
    });

    it('lleva cada error del servidor a su paso y a su fila', () => {
        expect(stepOfError({ list: 'x' })).toBe(0);
        expect(stepOfError({ 'fields.2.field_id': 'x' })).toBe(1);
        expect(stepOfError({ create_from_base: 'x' })).toBe(2);
        expect(stepOfError({})).toBeNull();
        expect(rowError({ 'fields.2.field_id': 'No sirve' }, 2)).toBe('No sirve');
        expect(rowError({ 'fields.2.field_id': 'No sirve' }, 1)).toBeUndefined();
    });
});

describe('el estado de una sincronización', () => {
    const now = new Date('2027-07-12T15:00:00Z');
    it('pausa, problema, espera, en camino y al día', () => {
        expect(syncState(sync({ enabled: false }), now)).toBe('paused');
        expect(syncState(sync({ status: 'error' }), now)).toBe('error');
        expect(syncState(sync({ paused_until: '2027-07-12T15:05:00Z' }), now)).toBe('waiting');
        expect(syncState(sync({ paused_until: '2027-07-12T14:55:00Z' }), now)).toBe('ok');
        expect(syncState(sync({ caught_up: false }), now)).toBe('syncing');
        expect(syncState(sync(), now)).toBe('ok');
        expect(syncProgress({ linked: 90, total: 120 })).toBe(75);
        expect(syncProgress({ linked: 0, total: 0 })).toBe(0);
        expect(syncProgress({ linked: 130, total: 120 })).toBe(100);
    });

    it('los avisos de Base solo importan si algo va de ida y vuelta', () => {
        const hook = (status: 'active' | 'unavailable' | 'failed' | null) => ({ webhook: { status, url: '', last_event_at: null } });
        const outOnly = sync({ fields: [{ growth: 'email', field_id: 3, direction: 'out', label: 'Correo' }] });
        expect(webhookState(hook('unavailable'), [outOnly, null])).toBe('off');
        expect(webhookState(hook('unavailable'), [sync()])).toBe('unavailable');
        expect(webhookState(hook(null), [sync()])).toBe('failed');
        expect(webhookState(hook('active'), [sync()])).toBe('active');
        expect(webhookState(hook('failed'), [sync({ enabled: false })])).toBe('off');
    });

    it('revisa la llave y la dirección antes de mandarlas', () => {
        expect(tokenProblem('')).toBe('empty');
        expect(tokenProblem('abc')).toBe('prefix');
        expect(tokenProblem(' ib_pat_ABCDEFGHIJKLMNOP1234 ')).toBeNull();
        expect(baseUrlProblem('')).toBeNull();
        expect(baseUrlProblem('http://base.miempresa.com')).toBe('https');
        expect(baseUrlProblem('https://base.miempresa.com/api/v1')).toBe('path');
        expect(baseUrlProblem('https://base.miempresa.com')).toBeNull();
    });

    it('sin tienda no ofrece «Pedidos», salvo que ya se esté llevando', () => {
        const rows = (orders: unknown) => [
            { source: 'contacts' as const, sync: null },
            { source: 'leads' as const, sync: null },
            { source: 'orders' as const, sync: orders },
        ];
        expect(visibleSources(true, rows(null))).toEqual(['contacts', 'leads', 'orders']);
        expect(visibleSources(false, rows(null))).toEqual(['contacts', 'leads']);
        expect(visibleSources(false, rows(sync()))).toEqual(['contacts', 'leads', 'orders']);
    });
});

const workspace = { id: 'ws_1', name: 'Tienda La 14', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['manageApi'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const overview = (over: Partial<BaseOverview> = {}): BaseOverview => ({
    connection: null,
    default_url: 'https://base.imagina.cloud',
    sources: [
        { source: 'contacts', available: true, sync: null },
        { source: 'leads', available: false, sync: null },
        { source: 'orders', available: true, sync: null },
    ],
    catalog: { contacts: contactsCatalog, leads: [], orders: ordersCatalog },
    choices: { segments: [{ id: 'sg_1', name: 'Clientes VIP', members: 48 }], pipelines: [] },
    ...over,
});

const connection = {
    id: 'ibc_1',
    base_url: 'https://base.imagina.cloud',
    tenant_name: 'Imagina La Web',
    connected_as: 'Laura',
    token_hint: '••••CDEF',
    status: 'active' as const,
    last_error: null,
    webhook: { status: 'active' as const, url: 'https://growth.test/webhooks/imagina-base/ibc_1', last_event_at: null },
    connected_at: '2027-07-01T10:00:00Z',
};

describe('la pantalla de Imagina Base', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('sin conexión pide la llave en tres pasos y no la manda si no es de Base', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(overview());
        const post = vi.spyOn(api, 'post').mockResolvedValue({ connection });
        render(wrap(<ImaginaBasePage />));
        expect(await screen.findByText('Conecta tu Imagina Base')).toBeInTheDocument();
        expect(screen.getByText('Crea una llave con permiso «Leer y escribir».')).toBeInTheDocument();
        expect(screen.getByText(/su rol en Base \(Ajustes → Roles\) necesita «Usar la API»/)).toBeInTheDocument();
        await user.type(screen.getByLabelText('Llave de Imagina Base'), 'mi-llave');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        expect(await screen.findByText('Esa no parece una llave de Imagina Base: empieza por ib_pat_.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        await user.clear(screen.getByLabelText('Llave de Imagina Base'));
        await user.type(screen.getByLabelText('Llave de Imagina Base'), 'ib_pat_ABCDEFGHIJKLMNOPQRSTUV');
        await user.click(screen.getByRole('button', { name: 'Conectar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/integrations/imagina-base/connection', { token: 'ib_pat_ABCDEFGHIJKLMNOPQRSTUV', base_url: null }));
    });

    it('conectado muestra cada fuente: en qué va, cuántos están en Base y lo que no se pudo enviar', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(
            overview({
                connection,
                sources: [
                    { source: 'contacts', available: true, sync: sync({ counts: { total: 120, linked: 90, from_base: 0, failed: 3, retrying: 0, deleted: 0 } }) },
                    { source: 'leads', available: false, sync: null },
                    { source: 'orders', available: true, sync: null },
                ],
            }),
        );
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sync: sync() });
        render(wrap(<ImaginaBasePage />));
        const contacts = await screen.findByTestId('base-source-contacts');
        expect(within(contacts).getByText('Al día')).toBeInTheDocument();
        expect(within(contacts).getAllByText('90 de 120 en Base').length).toBeGreaterThan(0);
        expect(within(contacts).getByText(/3 no se pudieron enviar/)).toBeInTheDocument();
        expect(within(contacts).getByText(/1 de ida y vuelta/)).toBeInTheDocument();
        expect(screen.getByText('Imagina La Web')).toBeInTheDocument();
        expect(screen.getByText('Los cambios de Base llegan al instante')).toBeInTheDocument();
        expect(within(screen.getByTestId('base-source-leads')).getByText(/vienen con los planes/)).toBeInTheDocument();
        expect(within(screen.getByTestId('base-source-orders')).queryByText(/sincroniza primero los clientes/i)).toBeNull();
        await user.click(within(contacts).getByRole('button', { name: 'Volver a enviar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/integrations/imagina-base/syncs/contacts/retry', {}));
    });

    it('el asistente crea una lista nueva con sus datos y lleva el error del servidor a su fila', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(overview({ connection }));
        const put = vi
            .spyOn(api, 'put')
            .mockRejectedValueOnce(new ApiError(422, 'validation', 'No válido', { 'fields.1.field_id': 'Ese campo ya no está en la lista.' }))
            .mockResolvedValueOnce({ sync: sync() });
        render(wrap(<ImaginaBasePage />));
        const contacts = await screen.findByTestId('base-source-contacts');
        await user.click(within(contacts).getByRole('button', { name: 'Sincronizar con una lista' }));
        expect(await screen.findByText('Clientes en Imagina Base')).toBeInTheDocument();
        expect(screen.getByLabelText('Nombre de la lista')).toHaveValue('Clientes');
        await user.click(screen.getByRole('button', { name: /Siguiente/ }));
        expect(screen.getAllByText('Se crea en Base')).toHaveLength(10);
        const [firstToggle] = screen.getAllByRole('button', { name: 'Ida y vuelta: lo que cambies en Base vuelve a Growth' });
        if (!firstToggle) throw new Error('falta el botón de ida y vuelta');
        await user.click(firstToggle);
        await user.click(screen.getByRole('button', { name: /Siguiente/ }));
        await user.selectOptions(screen.getByLabelText('¿Quiénes van?'), 'sg_1');
        await user.click(screen.getByRole('button', { name: /Guardar y sincronizar/ }));
        expect(await screen.findByText('Ese campo ya no está en la lista.')).toBeInTheDocument();
        const body = put.mock.calls[0]?.[1] as { list: unknown; fields: { growth: string; direction: string }[]; options: unknown };
        expect(body.list).toEqual({ create: { name: 'Clientes' } });
        expect(body.options).toEqual({ segment_id: 'sg_1' });
        expect(body.fields.find((f) => f.growth === 'name')?.direction).toBe('out');
        expect(body.fields).toHaveLength(10);
    });
});
