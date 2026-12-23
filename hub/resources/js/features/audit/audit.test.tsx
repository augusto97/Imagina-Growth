import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ApiError, api } from '@/lib/api';
import { type AuditEntry, type AuditPage, auditExportUrl } from './api';
import { AuditPage as AuditScreen } from './AuditPage';
import { EMPTY_FILTERS, actorTone, auditQuery, changeText, datesInvalid, dayGroups, dayOf, filtersFromSearch, filtersToSearch, flatEntries, hasFilters } from './logic';

/*
 * Registro de actividad legible (0.31.0, A8): los filtros viven en la URL en español, la API recibe sus nombres, las
 * páginas se juntan sin repetir y la pantalla dice quién, qué y antes → después, con «Cargar más» y la descarga solo
 * para quien puede.
 */

describe('lógica del registro', () => {
    it('lee y escribe los filtros en la URL sin tocar lo demás', () => {
        const f = filtersFromSearch(new URLSearchParams('persona=usr_1&tipo=team&desde=2026-12-01&hasta=mal&x=1'));
        expect(f).toEqual({ user: 'usr_1', type: 'team', from: '2026-12-01', to: '' });
        const back = filtersToSearch({ ...f, type: '' }, new URLSearchParams('x=1&tipo=team'));
        expect(back.toString()).toBe('x=1&persona=usr_1&desde=2026-12-01');
        expect(filtersFromSearch(new URLSearchParams())).toEqual(EMPTY_FILTERS);
    });

    it('arma los parámetros de la API sin los vacíos y con el cursor', () => {
        expect(auditQuery(EMPTY_FILTERS, null)).toBe('');
        expect(auditQuery({ user: 'ai', type: '', from: '2026-12-01', to: '' }, '120')).toBe('user=ai&from=2026-12-01&cursor=120');
        expect(auditExportUrl('ws_1', { user: '', type: 'team', from: '', to: '' })).toBe('/api/w/ws_1/audit-logs/export?type=team');
        expect(auditExportUrl('ws_1', EMPTY_FILTERS)).toBe('/api/w/ws_1/audit-logs/export');
    });

    it('sabe si hay filtros y si las fechas no tienen sentido', () => {
        expect(hasFilters(EMPTY_FILTERS)).toBe(false);
        expect(hasFilters({ ...EMPTY_FILTERS, to: '2026-12-01' })).toBe(true);
        expect(datesInvalid({ ...EMPTY_FILTERS, from: '2026-12-05', to: '2026-12-01' })).toBe(true);
        expect(datesInvalid({ ...EMPTY_FILTERS, from: '2026-12-01', to: '2026-12-01' })).toBe(false);
        expect(datesInvalid({ ...EMPTY_FILTERS, to: '2026-12-01' })).toBe(false);
    });

    it('junta las páginas sin repetir entradas', () => {
        expect(flatEntries([{ data: [{ id: 3 }, { id: 2 }] }, { data: [{ id: 2 }, { id: 1 }] }]).map((e) => e.id)).toEqual([3, 2, 1]);
        expect(flatEntries(undefined)).toEqual([]);
    });

    it('pinta a la IA, al soporte y a lo automático con insignia; a una persona, no', () => {
        expect(actorTone('user')).toBe('person');
        expect(actorTone('ai')).toBe('brand');
        expect(actorTone('agency_support')).toBe('warning');
        expect(actorTone('system')).toBe('outline');
        expect(actorTone('api')).toBe('outline');
        expect(changeText({ label: 'Moneda', before: 'COP', after: 'USD' })).toBe('Moneda: COP → USD');
        expect(dayOf('2026-11-18T04:30:00Z', 'America/Bogota')).toBe('2026-11-17');
    });
});

function ws(abilities: Ability[]): Workspace {
    return {
        id: 'ws_1',
        name: 'Café del Eje',
        slug: 'cafe',
        account_id: 'acc_1',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        role: 'owner',
        abilities,
        status: 'active',
        settings: {},
    } as unknown as Workspace;
}

const me = { user: { id: 'usr_1', name: 'Laura Gómez' }, workspaces: [], require_two_factor: false } as unknown as Me;

function entry(over: Partial<AuditEntry>): AuditEntry {
    return {
        id: 1,
        action: 'workspace.updated',
        label: 'Cambió los datos del negocio',
        group: 'settings',
        group_label: 'Configuración',
        actor: { kind: 'user', id: 'usr_1', name: 'Laura Gómez' },
        changes: [],
        subject: null,
        more_changes: 0,
        details: [],
        created_at: '2026-12-10T15:00:00Z',
        ...over,
    };
}

function page(data: AuditEntry[], next: string | null, canExport = true): AuditPage {
    return {
        data,
        next_cursor: next,
        meta: {
            people: [
                { id: 'usr_1', name: 'Laura Gómez', kind: 'user' },
                { id: 'usr_9', name: 'Beto Agencia', kind: 'agency_support' },
            ],
            machines: [
                { id: 'ai', name: 'La IA' },
                { id: 'system', name: 'Automático' },
            ],
            types: [
                { key: 'team', label: 'Equipo' },
                { key: 'settings', label: 'Configuración' },
            ],
            can_export: canExport,
            export_max: 10000,
        },
    };
}

function renderPage(path = '/w/ws_1/auditoria') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace: ws(['viewAuditLog', 'manageWorkspace']), me }}>
                <MemoryRouter initialEntries={[path]}>
                    <AuditScreen />
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

/** Un celular: por debajo de 768 px. */
function onPhone() {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('767'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
}

describe('línea de tiempo del registro (0.61.0)', () => {
    it('agrupa por día en la zona del negocio sin cambiar el orden', () => {
        const rows = [
            { id: 3, created_at: '2026-12-15T14:00:00Z' },
            { id: 2, created_at: '2026-12-15T13:00:00Z' },
            // 01:00 UTC del 15 todavía es el 14 en Bogotá.
            { id: 1, created_at: '2026-12-15T01:00:00Z' },
        ];
        expect(dayGroups(rows, 'America/Bogota').map((g) => [g.day, g.entries.map((e) => e.id)])).toEqual([
            ['2026-12-15', [3, 2]],
            ['2026-12-14', [1]],
        ]);
        expect(dayGroups([], 'America/Bogota')).toEqual([]);
    });
});

describe('pantalla del registro', () => {
    it('dice quién, qué y antes → después, y carga más con el cursor', async () => {
        const get = vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(
                url.includes('cursor=1')
                    ? page([entry({ id: 0, label: 'Invitó a alguien al equipo', group_label: 'Equipo', actor: { kind: 'system', id: null, name: 'Automático' } })], null)
                    : page(
                          [
                              entry({ id: 2, changes: [{ field: 'currency', label: 'Moneda', before: 'COP', after: 'USD' }], more_changes: 2 }),
                              entry({ id: 1, label: 'Creó un procedimiento del agente', group_label: 'Agente con IA y chats', actor: { kind: 'ai', id: null, name: 'La IA' }, details: [{ label: 'Nombre', value: 'D*******' }] }),
                          ],
                          '1',
                      ),
            ),
        );
        renderPage();

        expect(await screen.findByText('Cambió los datos del negocio')).toBeTruthy();
        expect(screen.getByLabelText('Moneda: COP → USD')).toBeTruthy();
        expect(screen.getByText('y 2 cambios más')).toBeTruthy();
        expect(screen.getAllByText('La IA').some((el) => el.tagName === 'SPAN')).toBe(true);
        expect(screen.getByText('Nombre: D*******')).toBeTruthy();
        expect(get.mock.calls[0]?.[0]).toBe('/api/w/ws_1/audit-logs');

        await userEvent.click(screen.getByRole('button', { name: 'Cargar más' }));
        expect(await screen.findByText('Invitó a alguien al equipo')).toBeTruthy();
        expect(get.mock.calls.at(-1)?.[0]).toBe('/api/w/ws_1/audit-logs?cursor=1');
        expect(screen.getByText('Eso es todo.')).toBeTruthy();
    });

    it('filtra por persona y por tipo desde la URL y la descarga lleva los mismos filtros', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(page([entry({})], null));
        renderPage('/w/ws_1/auditoria?tipo=settings');
        await screen.findByText('Cambió los datos del negocio');
        expect(get.mock.calls[0]?.[0]).toBe('/api/w/ws_1/audit-logs?type=settings');

        const person = screen.getByRole('combobox', { name: 'Quién' });
        expect(within(person).getByRole('group', { name: 'Soporte de la agencia' })).toBeTruthy();
        await userEvent.selectOptions(person, 'ai');
        expect(get.mock.calls.at(-1)?.[0]).toBe('/api/w/ws_1/audit-logs?user=ai&type=settings');

        const link = screen.getByRole('link', { name: /Descargar CSV/ });
        expect(link.getAttribute('href')).toBe('/api/w/ws_1/audit-logs/export?user=ai&type=settings');

        await userEvent.click(screen.getByRole('button', { name: 'Quitar filtros' }));
        expect(get.mock.calls.at(-1)?.[0]).toBe('/api/w/ws_1/audit-logs');
    });

    it('sin permiso para descargar no ofrece el CSV y avisa si las fechas no tienen sentido', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(page([], null, false));
        renderPage('/w/ws_1/auditoria?desde=2026-12-05&hasta=2026-12-01');
        expect(await screen.findByText('Nada coincide con los filtros.')).toBeTruthy();
        expect(screen.queryByRole('link', { name: /Descargar CSV/ })).toBeNull();
        expect(screen.getByRole('alert').textContent).toContain('«Hasta»');
    });

    it('dice qué se tocó, con su enlace; de un cliente, solo dónde verlo (0.84.0, P19)', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            page(
                [
                    entry({ id: 5, label: 'Publicó una automatización', subject: { name: 'Carrito abandonado', path: 'flujos/flw_1', kind: 'thing' } }),
                    entry({ id: 4, label: 'Eliminó un grupo de clientes', subject: { name: 'Compraron en mayo', path: null, kind: 'thing' } }),
                    entry({ id: 3, label: 'Cambió los datos de un contacto', subject: { name: null, path: 'contactos/ct_1', kind: 'client' } }),
                    entry({ id: 2, label: 'Pasó un chat a otra persona', subject: { name: null, path: 'bandeja/cnv_1', kind: 'chat' } }),
                    entry({ id: 1, label: 'Cambió el rol de alguien', subject: { name: 'Andrés Asesor', path: 'equipo', kind: 'team' } }),
                ],
                null,
            ),
        );
        renderPage();

        expect((await screen.findByRole('link', { name: 'Carrito abandonado' })).getAttribute('href')).toBe('/w/ws_1/flujos/flw_1');
        // Lo que ya se borró dice cómo se llamaba, sin un enlace que no lleva a nada.
        expect(screen.getByText('Compraron en mayo').closest('a')).toBeNull();
        expect(screen.getByRole('link', { name: 'Ver la ficha' }).getAttribute('href')).toBe('/w/ws_1/contactos/ct_1');
        expect(screen.getByRole('link', { name: 'Ver el chat' }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_1');
        expect(screen.getByRole('link', { name: 'Andrés Asesor' }).getAttribute('href')).toBe('/w/ws_1/equipo');
    });

    it('en el celular lo primero son las acciones: los tipos en una fila y lo demás detrás de «Filtros»', async () => {
        onPhone();
        const get = vi.spyOn(api, 'get').mockResolvedValue(page([entry({})], null));
        renderPage('/w/ws_1/auditoria?persona=ai&desde=2026-12-01');
        await screen.findByText('Cambió los datos del negocio');

        expect(screen.getByRole('button', { name: 'Equipo' })).toBeTruthy();
        expect(screen.queryByRole('combobox', { name: 'Quién' })).toBeNull();
        // Cuántos hay puestos, sin abrirlos.
        const open = screen.getByRole('button', { name: 'Filtros: 2 puestos' });
        await userEvent.click(open);
        const sheet = await screen.findByRole('dialog', { name: 'Filtros' });
        await userEvent.selectOptions(within(sheet).getByRole('combobox', { name: 'Quién' }), 'system');
        expect(get.mock.calls.at(-1)?.[0]).toBe('/api/w/ws_1/audit-logs?user=system&from=2026-12-01');
        await userEvent.click(within(sheet).getByRole('button', { name: 'Quitar filtros' }));
        expect(get.mock.calls.at(-1)?.[0]).toBe('/api/w/ws_1/audit-logs');
        await userEvent.click(within(sheet).getByRole('button', { name: 'Listo' }));
        expect(screen.getByRole('button', { name: 'Filtros' })).toBeTruthy();
    });

    it('a quien no puede verlo no le deja filtros de algo que no hay', async () => {
        vi.spyOn(api, 'get').mockRejectedValue(new ApiError(403, 'forbidden', 'No tienes permiso para hacer esto.', {}, {}));
        renderPage();
        expect(await screen.findByText('Tu rol no ve esto')).toBeTruthy();
        expect(screen.queryByRole('combobox', { name: 'Quién' })).toBeNull();
        expect(screen.queryByLabelText('Desde')).toBeNull();
    });
});
