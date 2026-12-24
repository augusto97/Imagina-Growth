import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { eventLine } from './lib';
import { RoutingCard, TeamsCard } from './Routing';
import {
    cleanRule,
    conditionDefault,
    type InboxTeam,
    isGone,
    moveRule,
    newRule,
    nextCondition,
    parseMaxOpen,
    parseTarget,
    routingBody,
    ruleProblem,
    targetValue,
    teamAvailability,
    teamDraft,
    teamProblem,
    toggleMember,
    usedConditions,
    withoutCondition,
} from './routing';
import type { ChatEvent, InboxSettings } from './types';

/* Equipos y reglas de reparto en Ajustes de la bandeja (0.39.0, modulos.md M11). */

const ventas: InboxTeam = {
    id: 'itm_1',
    name: 'Ventas',
    method: 'round_robin',
    mine: true,
    waiting: 2,
    members: [
        { id: 'usr_1', name: 'Dueña', status: 'available', back_at: null, online: true, open: 3 },
        { id: 'usr_2', name: 'Camilo', status: 'meeting', back_at: null, online: false, open: 0 },
    ],
};

describe('la lógica del reparto', () => {
    it('una regla necesita al menos una condición y a quién le llega', () => {
        expect(ruleProblem(newRule({ team: 'itm_1' }))).toBeNull();
        expect(ruleProblem({ when: {}, to: { user: 'usr_1' } })).toBe('no_condition');
        expect(ruleProblem({ when: { label: '   ' }, to: { user: 'usr_1' } })).toBe('no_condition');
        expect(ruleProblem({ when: { from_ad: false }, to: { user: 'usr_1' } })).toBe('no_condition');
        expect(ruleProblem({ when: { channel: 'web' }, to: { user: '' } })).toBe('no_target');
    });

    it('guarda la regla sin condiciones vacías y con la etiqueta sin espacios', () => {
        expect(cleanRule({ when: { channel: 'whatsapp', label: '  mayorista ', from_ad: false, intent: undefined }, to: { team: 'itm_1' } })).toEqual({
            when: { channel: 'whatsapp', label: 'mayorista' },
            to: { team: 'itm_1' },
        });
        expect(
            routingBody({ auto_assign: true, rules: [{ when: { hours: 'out', label: '' }, to: { user: 'usr_2' } }], routing: { method: 'least_busy', max_open: 5, sticky: true, reopen_offline: false } }),
        ).toEqual({ auto_assign: true, rules: [{ when: { hours: 'out' }, to: { user: 'usr_2' } }], routing: { method: 'least_busy', max_open: 5, sticky: true, reopen_offline: false } });
    });

    it('agrega y quita condiciones en orden', () => {
        expect(usedConditions({ intent: 'complaint', channel: 'web', from_ad: true })).toEqual(['channel', 'intent', 'from_ad']);
        expect(nextCondition({ channel: 'web' })).toBe('account');
        expect(nextCondition({ channel: 'web', account: 'cha_1', intent: 'purchase', says: 'pide una cotización', label: 'x', from_ad: true, hours: 'in' })).toBeNull();
        expect(conditionDefault('account', [{ id: 'cha_9', name: 'Tienda', channel: 'whatsapp' }])).toEqual({ account: 'cha_9' });
        expect(conditionDefault('account', [])).toEqual({});
        expect(conditionDefault('hours', [])).toEqual({ hours: 'out' });
        expect(withoutCondition({ channel: 'web', intent: 'support' }, 'channel')).toEqual({ intent: 'support' });
    });

    it('el orden manda: sube y baja sin salirse de la lista', () => {
        const a = newRule({ user: 'usr_1' });
        const b = newRule({ team: 'itm_1' });
        expect(moveRule([a, b], 1, -1)).toEqual([b, a]);
        expect(moveRule([a, b], 0, -1)).toEqual([a, b]);
        expect(moveRule([a, b], 1, 1)).toEqual([a, b]);
    });

    it('el destino viaja como texto en el selector', () => {
        expect(targetValue({ team: 'itm_1' })).toBe('team:itm_1');
        expect(targetValue({ user: 'usr_1' })).toBe('user:usr_1');
        expect(parseTarget('team:itm_1')).toEqual({ team: 'itm_1' });
        expect(parseTarget('user:usr_1')).toEqual({ user: 'usr_1' });
    });

    it('el tope de chats abiertos: vacío es sin tope, fuera de rango no se guarda', () => {
        expect(parseMaxOpen('', 200)).toBeNull();
        expect(parseMaxOpen(' 8 ', 200)).toBe(8);
        expect(parseMaxOpen('0', 200)).toBe('invalid');
        expect(parseMaxOpen('201', 200)).toBe('invalid');
        expect(parseMaxOpen('3,5', 200)).toBe('invalid');
    });

    it('los equipos: disponibles, miembros y nombre repetido', () => {
        expect(teamAvailability(ventas)).toEqual({ online: 1, total: 2 });
        expect(teamDraft(ventas)).toEqual({ name: 'Ventas', members: ['usr_1', 'usr_2'], method: 'round_robin' });
        expect(teamDraft()).toEqual({ name: '', members: [], method: 'round_robin' });
        expect(toggleMember(['usr_1'], 'usr_2')).toEqual(['usr_1', 'usr_2']);
        expect(toggleMember(['usr_1', 'usr_2'], 'usr_1')).toEqual(['usr_2']);
        expect(teamProblem({ name: ' ', members: [], method: 'round_robin' }, [ventas])).toBe('name');
        expect(teamProblem({ name: 'ventas ', members: [], method: 'round_robin' }, [ventas])).toBe('taken');
        expect(teamProblem({ name: 'Ventas', members: [], method: 'round_robin' }, [ventas], 'itm_1')).toBeNull();
        expect(isGone({ id: 'cnv_1', gone: true })).toBe(true);
    });
});

describe('la historia del chat dice por qué le llegó', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });

    const line = (e: Partial<ChatEvent>) => {
        const l = eventLine({ id: 1, kind: 'assigned', at: '2027-02-08T10:00:00Z', actor: { kind: 'system', name: null }, data: {}, ...e });
        return l ? i18n.t(l.key, l.values) : null;
    };

    it('por un equipo, por una regla, al mismo asesor y por turnos', () => {
        expect(line({ data: { user: 'Dueña', team: 'Ventas', via: 'team' } })).toBe('Ventas se lo pasó a Dueña');
        expect(line({ data: { user: 'Dueña', via: 'rule' } })).toBe('Asignado a Dueña por una regla');
        expect(line({ data: { user: 'Dueña', via: 'sticky' } })).toBe('Asignado a Dueña, que ya lo había atendido');
        expect(line({ data: { user: 'Dueña', via: 'turns' } })).toBe('Asignado a Dueña por turnos');
        expect(line({ data: { user: 'Dueña' } })).toBe('Asignado a Dueña');
        expect(line({ kind: 'team', data: { team: 'Soporte' } })).toBe('El chat llegó a Soporte');
        // «Si el cliente dice…» (0.93.0): con la idea del negocio, nunca con lo que escribió la persona.
        expect(line({ data: { user: 'Dueña', via: 'rule', says: 'pide una cotización' } })).toBe('Asignado a Dueña: el cliente pide una cotización');
        expect(line({ kind: 'team', data: { team: 'Soporte', says: 'pide una cotización' } })).toBe('El chat llegó a Soporte: el cliente pide una cotización');
        expect(line({ kind: 'team', data: { team: 'Soporte', says: 'garantía' } })).toBe('El chat llegó a Soporte: el cliente dijo «garantía»');
        expect(line({ kind: 'team', actor: { kind: 'user', name: 'Camilo' }, data: { team: 'Soporte' } })).toBe('Camilo pasó el chat a Soporte');
        expect(line({ kind: 'team', actor: { kind: 'user', name: 'Camilo' }, data: {} })).toBe('El chat salió del equipo');
    });
});

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['useInbox', 'manageInbox'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const settings = {
    auto_assign: true,
    rules: [{ when: { from_ad: true }, to: { team: 'itm_1' } }],
    routing: { method: 'round_robin', max_open: null, sticky: false, reopen_offline: false },
    routing_limits: { rules: 30, label: 32, max_open: 200, sticky_days: 90 },
    accounts: [{ id: 'cha_1', name: 'Tienda Centro', channel: 'whatsapp' }],
    push_public_key: null,
} as unknown as InboxSettings;

/** 0.88.0: cada persona llega con su estado. */
const people = [
    { id: 'usr_1', name: 'Dueña', status: 'available', back_at: null, online: true, version: 'v1' },
    { id: 'usr_2', name: 'Camilo', status: 'meeting', back_at: null, online: false, version: 'v1' },
];

function mockGets() {
    return vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/inbox/teams')) return Promise.resolve({ data: [ventas], max: 20 });
        if (url.endsWith('/inbox/agents')) return Promise.resolve({ data: people });
        return Promise.resolve(settings);
    });
}

function renderCards() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RoutingCard />
                    <TeamsCard />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('equipos y reparto en Ajustes de la bandeja', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
        mockGets();
    });

    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('muestra el equipo con su cola y disponibles, y crea uno nuevo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ id: 'itm_2' });
        renderCards();
        expect(await screen.findByText('2 en cola')).toBeTruthy();
        expect(screen.getByText('Estás aquí')).toBeTruthy();
        expect(screen.getByText(/1 de 2 disponibles · Por turnos/)).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Nuevo equipo' }));
        const dialog = await screen.findByRole('dialog');
        fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: 'ventas' } });
        fireEvent.blur(within(dialog).getByLabelText('Nombre'));
        expect(within(dialog).getByText('Ya hay un equipo con ese nombre.')).toBeTruthy();
        fireEvent.change(within(dialog).getByLabelText('Nombre'), { target: { value: '  Soporte ' } });
        // Se ve en qué anda cada quien; igual se puede poner en el equipo.
        expect(within(dialog).getByRole('checkbox', { name: /Dueña\s*Disponible/ })).toBeTruthy();
        fireEvent.click(within(dialog).getByRole('checkbox', { name: /Camilo\s*En reunión/ }));
        fireEvent.change(within(dialog).getByLabelText('Cómo se reparten'), { target: { value: 'least_busy' } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar equipo' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/teams');
        expect(post.mock.calls[0]?.[1]).toEqual({ name: 'Soporte', members: ['usr_2'], method: 'least_busy' });
    });

    it('edita las reglas en orden, no guarda una sin condición y guarda el reparto', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue(settings);
        renderCards();
        expect(await screen.findByText('Regla 1')).toBeTruthy();
        expect(screen.getByText('Viene de un anuncio')).toBeTruthy();
        // Sin cambios no sale «Guardar»; un tope mal escrito también es un cambio sin guardar (0.84.0).
        expect(screen.queryByRole('button', { name: 'Guardar el reparto' })).toBeNull();
        fireEvent.change(screen.getByLabelText('Tope de chats abiertos por persona'), { target: { value: 'x' } });
        fireEvent.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(screen.getByLabelText('Tope de chats abiertos por persona')).toHaveProperty('value', '');
        expect(screen.queryByText('Cambios sin guardar')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Agregar regla' }));
        expect(screen.getByText('Regla 2')).toBeTruthy();
        // La regla nueva nace con «Llega por WhatsApp»; sin condiciones no se puede guardar.
        const removeButtons = screen.getAllByRole('button', { name: 'Quitar condición' });
        fireEvent.click(removeButtons[removeButtons.length - 1] as HTMLElement);
        expect(screen.getByText('Agrega al menos una condición.')).toBeTruthy();
        const save = screen.getByRole('button', { name: 'Guardar el reparto' });
        expect(save.hasAttribute('disabled')).toBe(true);

        const adders = screen.getAllByLabelText('Agregar condición');
        fireEvent.change(adders[adders.length - 1] as HTMLElement, { target: { value: 'hours' } });
        const targets = screen.getAllByLabelText('va a');
        fireEvent.change(targets[1] as HTMLElement, { target: { value: 'user:usr_2' } });
        // La regla de fuera de horario va primero.
        const ups = screen.getAllByRole('button', { name: 'Subir' });
        fireEvent.click(ups[1] as HTMLElement);

        fireEvent.change(screen.getByLabelText('Cómo se reparten'), { target: { value: 'least_busy' } });
        fireEvent.change(screen.getByLabelText('Tope de chats abiertos por persona'), { target: { value: '0' } });
        expect(screen.getByText('Escribe un número de 1 a 200, o déjalo vacío.')).toBeTruthy();
        expect(save.hasAttribute('disabled')).toBe(true);
        fireEvent.change(screen.getByLabelText('Tope de chats abiertos por persona'), { target: { value: '8' } });
        fireEvent.click(screen.getByRole('switch', { name: /Al mismo asesor de antes/ }));

        fireEvent.click(save);
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/settings');
        expect(put.mock.calls[0]?.[1]).toEqual({
            auto_assign: true,
            rules: [
                { when: { hours: 'out' }, to: { user: 'usr_2' } },
                { when: { from_ad: true }, to: { team: 'itm_1' } },
            ],
            routing: { method: 'least_busy', max_open: 8, sticky: true, reopen_offline: false },
        });
    });

    it('una regla con lo que dice el cliente, y una con la etiqueta, se pueden escribir (0.93.0)', async () => {
        const put = vi.spyOn(api, 'put').mockRejectedValueOnce(new ApiError(422, 'validation', 'no', { 'rules.0.when.says': 'Escribe una idea completa.' })).mockResolvedValue(settings);
        renderCards();
        await screen.findByText('Regla 1');
        const add = (value: string) => fireEvent.change(screen.getByLabelText('Agregar condición'), { target: { value } });
        add('says');
        const field = await screen.findByLabelText('Qué dice el cliente');
        expect(screen.getByText('Escribe qué tendría que decir el cliente.')).toBeTruthy();
        add('label');
        fireEvent.change(screen.getByLabelText('Tiene la etiqueta'), { target: { value: 'mayorista' } });
        expect(screen.getByRole('button', { name: 'Guardar el reparto' })).toBeDisabled();
        fireEvent.change(field, { target: { value: ' pide una cotización ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar el reparto' }));
        // Lo que dice el hub de la idea sale en su campo.
        expect(await screen.findByText('Escribe una idea completa.')).toBeTruthy();
        expect(put.mock.calls[0]?.[1]).toMatchObject({ rules: [{ when: { from_ad: true, says: 'pide una cotización', label: 'mayorista' }, to: { team: 'itm_1' } }] });
        fireEvent.change(field, { target: { value: 'pide una cotización con envío' } });
        expect(screen.queryByText('Escribe una idea completa.')).toBeNull();
        fireEvent.click(screen.getAllByRole('button', { name: 'Quitar condición' }).at(-1) as HTMLElement);
        expect(screen.queryByLabelText('Qué dice el cliente')).toBeNull();
    });

    it('con el reparto apagado, lo que depende de él se apaga con el motivo y no pierde lo elegido (0.85.0)', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue(settings);
        renderCards();
        const option = (name: string) => screen.getByRole('switch', { name });
        await screen.findByText('Regla 1');
        const again = option('Repartir otra vez si su asesor no está');
        expect(again).toBeEnabled();
        expect(again).toHaveAccessibleDescription(/el chat pasa a alguien que sí\. Si no hay nadie, sigue a su nombre\.$/);
        fireEvent.click(again);

        fireEvent.click(option('Repartir los chats solos'));
        for (const name of ['Repartir otra vez si su asesor no está', 'Al mismo asesor de antes']) {
            expect(option(name)).toBeDisabled();
            expect(option(name)).toHaveAccessibleDescription('Prende «Repartir los chats solos» para usar esta opción.');
        }
        expect(again).toBeChecked();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar el reparto' }));
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[1]).toMatchObject({ auto_assign: false, routing: { sticky: false, reopen_offline: true } });

        fireEvent.click(option('Repartir los chats solos'));
        expect(again).toBeEnabled();
    });
});
