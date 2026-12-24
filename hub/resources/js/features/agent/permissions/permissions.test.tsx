import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { OwnPermissionLine } from './OwnPermissionLine';
import { OwnThings } from './OwnThings';
import { blocked, modesFor, needLink, type OwnThing, type PermissionsResponse, shownMode, whatItDoes } from './permissions';

/* El permiso de cada cosa que hace el agente (0.90.0, docs/diseno/conexiones-abiertas.md §5), con la API simulada. */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas La 14',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox', 'manageWorkspace'],
    capabilities: { store: true, services: true },
} as unknown as Workspace;

const COUPON: OwnThing = { key: 'coupon', name: 'Dar un cupón', permission: 'alone', mode: 'alone', next: null, needs: null, given_by: [], detail: { offers: [{ coupon: 'HOLA10', offer: '10 % en tu primera compra', min: '80000.00' }] } };
const CHARGE: OwnThing = {
    key: 'charge',
    name: 'Mandar un cobro',
    permission: 'alone',
    mode: 'off',
    next: null,
    needs: 'setup',
    given_by: [],
    detail: { items: [], more: 0, currency: null, packages: [] },
};
const CANCEL: OwnThing = { key: 'cancel_appointment', name: 'Cancelar una cita', permission: 'customer', mode: 'customer', next: null, needs: null, given_by: [], detail: {} };
const MOVE: OwnThing = { ...CANCEL, key: 'reschedule_appointment', name: 'Mover una cita' };
const USUAL = 'Cuando reclama por algo que no se puede resolver en el chat: algo dañado, un cobro equivocado o un servicio mal hecho.';
const CASE: OwnThing = {
    key: 'open_case',
    name: 'Abrir un caso',
    permission: 'customer',
    mode: 'off',
    next: null,
    needs: null,
    given_by: [],
    detail: { when: USUAL, default: USUAL, custom: false, kinds: ['complaint', 'claim'], to: null, complaints_pass: false },
};
const QUOTE: OwnThing = { key: 'quote', name: 'Cotizar', permission: 'team', mode: 'off', next: null, needs: null, given_by: [], detail: { limit: null, currency: 'COP' } };

const list = (items: OwnThing[], extra: Partial<PermissionsResponse> = {}): PermissionsResponse => ({ items, alone_understood: false, can_manage: true, ...extra });

const newClient = () => new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });

function wrap(node: ReactNode, client = newClient()) {
    const me = { user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false };
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me } as never}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const rowOf = async (name: string): Promise<HTMLElement> => (await screen.findByRole('heading', { name })).closest('li') as HTMLElement;
const titles = () => useToasts.getState().toasts.map((x) => x.title);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo que dice cada fila', () => {
    const says = (row: OwnThing) => whatItDoes(i18n.t.bind(i18n), row, 'es-CO', 'COP').replace(/\s/g, ' ');

    it('el cupón, con lo que ofrece y desde cuánto', () => {
        expect(says(COUPON)).toBe('Da el cupón HOLA10 (10 % en tu primera compra) en compras desde $80.000.');
        expect(says({ ...COUPON, detail: { offers: [{ coupon: 'HOLA10', offer: '10 % en tu primera compra.', min: null }] } })).toBe('Da el cupón HOLA10 (10 % en tu primera compra).');
        expect(says({ ...COUPON, detail: { offers: [{ coupon: 'HOLA10', offer: null, min: null }] } })).toBe('Da el cupón HOLA10.');
        expect(says({ ...COUPON, detail: { offers: [{ coupon: 'HOLA10', offer: 'uno', min: null }, { coupon: 'VIP', offer: null, min: '5000' }] } })).toBe('Da estos cupones: HOLA10 (uno) y VIP.');
        expect(says({ ...COUPON, detail: { offers: [] } })).toBe('Da un cupón de tu tienda a quien está por comprar.');
    });

    it('el cobro, con sus valores en su moneda, los que no caben y los paquetes', () => {
        const items = [
            { concept: 'Consulta inicial', amount: '80000.00', kind: 'fixed' },
            { concept: 'Domicilio', amount: '12000.00', kind: 'fixed' },
        ];
        expect(says({ ...CHARGE, detail: { items, more: 0, currency: 'COP', packages: [] } })).toBe('Manda un enlace para pagar Consulta inicial ($80.000) y Domicilio ($12.000).');
        expect(says({ ...CHARGE, detail: { items: items.slice(0, 1), more: 2, currency: 'USD', packages: ['Diez sesiones'] } })).toBe('Manda un enlace para pagar Consulta inicial (US$80.000,00) y 2 más. También el paquete Diez sesiones.');
        expect(says({ ...CHARGE, detail: { items: [], more: 0, currency: null, packages: ['Uno', 'Dos'] } })).toBe('Manda el enlace para pagar los paquetes Uno y Dos.');
        expect(says(CHARGE)).toBe('Manda un enlace de pago con los valores que tú escribas.');
    });

    it('las citas, con las reglas de la agenda', () => {
        expect(says(CANCEL)).toBe('Cancela la cita del cliente que lo pide, con las reglas de tu agenda.');
        expect(says(MOVE)).toBe('Pasa la cita a otro horario libre, con las reglas de tu agenda.');
    });

    it('lo que se puede elegir, lo que se ve elegido y dónde se arregla lo que falta', () => {
        expect(modesFor('write')).toEqual(['alone', 'customer', 'team', 'off']);
        expect(modesFor('read')).toEqual(['alone', 'team', 'off']);
        expect(modesFor('read', 'customer')).toEqual(['alone', 'customer', 'team', 'off']);
        expect(shownMode({ mode: 'off', next: 'alone' })).toBe('alone');
        expect(shownMode({ mode: 'team', next: null })).toBe('team');
        expect([blocked({ needs: 'skill' }), blocked({ needs: 'setup' }), blocked({ needs: 'account' }), blocked({ needs: null })]).toEqual([true, true, false, false]);
        expect(needLink({ key: 'charge', needs: 'setup' }, 'ws_1')?.to).toBe('/w/ws_1/bandeja/agente?seccion=atiende&parte=cobros');
        expect(needLink({ key: 'coupon', needs: 'setup' }, 'ws_1')?.to).toBe('/w/ws_1/bandeja/agente?seccion=atiende&parte=habilidades');
        expect(needLink({ key: 'charge', needs: 'account' }, 'ws_1')?.to).toBe('/w/ws_1/conexiones?tarjeta=payments');
        expect(needLink({ key: 'charge', needs: 'publish' }, 'ws_1')).toBeNull();
    });
});

describe('«Lo que ya sabe hacer»', () => {
    it('cada una dice qué hace hoy; al elegir, cambia en el momento y se ve lo que contestó el hub', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([COUPON, CHARGE, CANCEL, MOVE]));
        const put = vi.spyOn(api, 'put').mockResolvedValue(list([{ ...COUPON, permission: 'team', mode: 'team' }, CHARGE, CANCEL, MOVE]));
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        const row = await rowOf('Dar un cupón');
        const select = within(row).getByRole('button', { name: 'Dar un cupón La usa sola' });
        expect(within(row).getByText('Lo hace en el momento, sin preguntarle a nadie.')).toBeTruthy();
        expect(within(await rowOf('Cancelar una cita')).getByRole('button', { name: 'Cancelar una cita Le pide confirmación al cliente' })).toBeTruthy();

        await user.click(select);
        const options = await screen.findAllByRole('menuitemradio');
        expect(options.map((o) => o.getAttribute('aria-checked'))).toEqual(['true', 'false', 'false', 'false']);
        expect(options.map((o) => o.textContent)).toEqual([
            'La usa solaLo hace en el momento, sin preguntarle a nadie.',
            'Le pide confirmación al clienteLe muestra al cliente lo que va a hacer, con un botón para confirmar, y lo hace cuando dice que sí.',
            'Le pregunta a tu equipoTe avisa con lo que quiere hacer y alguien de tu equipo decide. Mientras tanto, el cliente lee que lo están confirmando.',
            'ApagadaNo lo ofrece ni lo hace.',
        ]);
        await user.click(options[2] as HTMLElement);
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/agent/permissions/coupon', { mode: 'team' }));
        expect(await within(row).findByRole('button', { name: 'Dar un cupón Le pregunta a tu equipo' })).toBeTruthy();
        expect(titles()).toEqual(['«Dar un cupón»: Le pregunta a tu equipo']);
    });

    it('con las flechas se leen las cuatro y nada cambia hasta elegir; cerrar deja todo igual', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([CANCEL]));
        const put = vi.spyOn(api, 'put');
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        const select = within(await rowOf('Cancelar una cita')).getByRole('button');
        select.focus();
        await user.keyboard('{Enter}');
        await screen.findAllByRole('menuitemradio');
        await user.keyboard('{ArrowDown}{ArrowDown}{ArrowDown}{Escape}');
        await waitFor(() => expect(screen.queryByRole('menuitemradio')).toBeNull());
        expect(put).not.toHaveBeenCalled();
        // Elegir la que ya está tampoco manda nada.
        await user.keyboard('{Enter}');
        await user.click((await screen.findAllByRole('menuitemradio'))[1] as HTMLElement);
        expect(put).not.toHaveBeenCalled();
    });

    it('«La usa sola» en algo que compromete explica lo que significa la primera vez', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([CANCEL]));
        const put = vi
            .spyOn(api, 'put')
            .mockRejectedValueOnce(new ApiError(422, 'alone_needs_ok', 'Confirma que lo quieres así.'))
            .mockResolvedValueOnce(list([{ ...CANCEL, permission: 'alone', mode: 'alone' }], { alone_understood: true }));
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        const row = await rowOf('Cancelar una cita');
        await user.click(within(row).getByRole('button'));
        await user.click((await screen.findAllByRole('menuitemradio'))[0] as HTMLElement);
        const dialog = await screen.findByRole('alertdialog', { name: '¿Que la use sola?' });
        expect(dialog.textContent).toContain('«Cancelar una cita»: tu agente lo hará en el momento en que haga falta, sin preguntarle a nadie.');
        expect(within(dialog).getAllByRole('listitem').map((l) => l.textContent)).toEqual([
            'Nadie lo revisa antes: ni el cliente ni tu equipo.',
            'Lo que haga no siempre se puede deshacer.',
            'Queda en el historial y puedes cambiarlo cuando quieras.',
        ]);
        // Todavía no cambió nada.
        expect(within(row).getByText('Le pide confirmación al cliente')).toBeTruthy();
        await user.click(within(dialog).getByRole('button', { name: 'Sí, que la use sola' }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith('/api/w/ws_1/agent/permissions/cancel_appointment', { mode: 'alone', understood: true }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
        expect(await within(row).findByText('La usa sola')).toBeTruthy();
        expect(titles()).toEqual(['«Cancelar una cita»: La usa sola']);
    });

    it('lo que le falta va primero: sin con qué cobrar, el botón lleva a escribirlo y no hay nada que elegir', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([{ ...COUPON, mode: 'off', needs: 'skill' }, CHARGE]));
        render(wrap(<OwnThings />));
        const coupon = await rowOf('Dar un cupón');
        expect(within(coupon).getByText('Tu agente no arma carritos, así que no da cupones.')).toBeTruthy();
        expect(within(coupon).getByRole('link', { name: 'Ir a Habilidades' }).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=atiende&parte=habilidades');
        expect(within(coupon).queryByRole('button')).toBeNull();
        const charge = await rowOf('Mandar un cobro');
        expect(within(charge).getByRole('link', { name: 'Decir qué puede cobrar' }).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=atiende&parte=cobros');
    });

    it('con algo sin publicar se ve cómo queda y qué hace hoy; sin cuenta de pagos, dónde conectarla', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(
            list([{ ...COUPON, mode: 'alone', next: 'off', given_by: ['Principal', 'Ventas'] }, { ...CHARGE, mode: 'team', permission: 'team', needs: 'account', detail: { items: [{ concept: 'Consulta', amount: '80000', kind: 'fixed' }], more: 0, currency: 'COP', packages: [] } }]),
        );
        render(wrap(<OwnThings />));
        const coupon = await rowOf('Dar un cupón');
        expect(within(coupon).getByRole('button', { name: 'Dar un cupón Apagada' })).toBeTruthy();
        expect(within(coupon).getByText('Hoy: La usa sola. Cambia cuando publiques.')).toBeTruthy();
        expect(within(coupon).getByText('Agentes que lo hacen: Principal y Ventas.')).toBeTruthy();
        const charge = await rowOf('Mandar un cobro');
        expect(within(charge).getByText('Falta conectar la cuenta donde recibes los pagos.')).toBeTruthy();
        expect(within(charge).getByRole('link', { name: 'Conectar mi cuenta' })).toBeTruthy();
        expect(within(charge).getByRole('button', { name: 'Mandar un cobro Le pregunta a tu equipo' })).toBeTruthy();
    });

    it('quien no administra lo ve y no lo cambia; si el agente solo sugiere, lo dice', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([CANCEL], { can_manage: false }));
        render(wrap(<OwnThings assist />));
        expect(within(await rowOf('Cancelar una cita')).getByRole<HTMLButtonElement>('button').disabled).toBe(true);
        expect(screen.getByText(/Ahora tu agente sugiere respuestas y no hace nada de esto por su cuenta/)).toBeTruthy();
    });
});

describe('cotizar (0.92.0): para que salga sin que el equipo la vea hay que decir hasta cuánto', () => {
    const PUT = '/api/w/ws_1/agent/permissions/quote';
    const pick = async (user: ReturnType<typeof userEvent.setup>, n: number) => {
        await user.click(within(await rowOf('Cotizar')).getByRole('button', { name: /^Cotizar/ }));
        await user.click((await screen.findAllByRole('menuitemradio'))[n] as HTMLElement);
    };

    it('con el equipo no pregunta nada; sola pide el valor y explica lo que significa en la misma ventana', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([QUOTE]));
        const put = vi
            .spyOn(api, 'put')
            .mockResolvedValueOnce(list([{ ...QUOTE, permission: 'team', mode: 'team' }]))
            .mockResolvedValueOnce(list([{ ...QUOTE, permission: 'alone', mode: 'alone', detail: { limit: '500000.00', currency: 'COP' } }], { alone_understood: true }));
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        expect(within(await rowOf('Cotizar')).getByText(/arma la cotización con los precios de tu catálogo y de tu agenda/)).toBeTruthy();
        await pick(user, 2);
        await waitFor(() => expect(put).toHaveBeenCalledWith(PUT, { mode: 'team' }));
        await pick(user, 0);
        const dialog = await screen.findByRole('dialog', { name: '¿Hasta cuánto puede cotizar tu agente?' });
        expect(within(dialog).getAllByRole('listitem').map((l) => l.textContent)).toEqual([
            'Nadie la revisa antes: ni tu equipo ni el cliente.',
            'Los precios son los de tu catálogo y tu agenda. No da descuentos.',
            'Queda en el historial y puedes cambiarlo cuando quieras.',
        ]);
        await user.click(within(dialog).getByRole('button', { name: 'Sí, que la mande sola' }));
        expect(within(dialog).getByText('Escribe un valor mayor que cero.')).toBeTruthy();
        expect(put).toHaveBeenCalledTimes(1);
        await user.type(within(dialog).getByRole('textbox', { name: 'Hasta' }), '500.000{Enter}');
        await waitFor(() => expect(put).toHaveBeenLastCalledWith(PUT, { mode: 'alone', understood: true, limit: '500000' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        const row = await rowOf('Cotizar');
        expect(row.textContent.replace(/\s/g, ' ')).toContain('Hasta $500.000. Cambiar el valor');
    });

    it('con un valor ya puesto cambia sin preguntar, y el valor se cambia ahí mismo', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([{ ...QUOTE, permission: 'alone', mode: 'alone', detail: { limit: '500000.00', currency: 'COP' } }], { alone_understood: true }));
        const put = vi.spyOn(api, 'put').mockResolvedValue(list([{ ...QUOTE, permission: 'customer', mode: 'customer', detail: { limit: '500000.00', currency: 'COP' } }], { alone_understood: true }));
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        await pick(user, 1);
        await waitFor(() => expect(put).toHaveBeenCalledWith(PUT, { mode: 'customer' }));
        await user.click(await within(await rowOf('Cotizar')).findByRole('button', { name: 'Cambiar el valor' }));
        const dialog = await screen.findByRole('dialog', { name: '¿Hasta cuánto puede cotizar tu agente?' });
        expect(within(dialog).queryByRole('list')).toBeNull();
        const field = within(dialog).getByRole<HTMLInputElement>('textbox', { name: 'Hasta' });
        await user.clear(field);
        await user.type(field, '800000');
        await user.click(within(dialog).getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith(PUT, { mode: 'customer', limit: '800000' }));
    });

    it('si el valor ya no sirve o el agente no cotiza, lo dice', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(list([{ ...QUOTE, permission: 'alone', mode: 'alone', needs: 'limit' }]));
        const view = render(wrap(<OwnThings />));
        const row = await rowOf('Cotizar');
        expect(within(row).getByText('Falta decir hasta cuánto. Mientras tanto, todas las revisa tu equipo.')).toBeTruthy();
        expect(within(row).getByRole('button', { name: 'Decir hasta cuánto' })).toBeTruthy();
        view.unmount();
        get.mockResolvedValue(list([{ ...QUOTE, needs: 'skill' }]));
        render(wrap(<OwnThings />));
        expect(within(await rowOf('Cotizar')).getByText('Tu agente no cotiza.')).toBeTruthy();
        expect(within(await rowOf('Cotizar')).getByRole('link', { name: 'Ir a Habilidades' })).toBeTruthy();
    });
});

describe('abrir casos (0.93.0): al prenderlo se dice cuándo y a quién le llegan', () => {
    const PUT = '/api/w/ws_1/agent/permissions/open_case';
    const TITLE = 'Que tu agente abra casos';
    const answers = (items: OwnThing[], extra: Partial<PermissionsResponse> = {}) =>
        vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.endsWith('/inbox/agents') ? { data: [{ id: 'usr_2', name: 'Luisa Ortiz' }] } : url.endsWith('/inbox/teams') ? { data: [{ id: 'itm_1', name: 'Soporte', members: [] }] } : list(items, extra)),
        );
    const pick = async (user: ReturnType<typeof userEvent.setup>, n: number) => {
        await user.click(within(await rowOf('Abrir un caso')).getByRole('button', { name: /^Abrir un caso/ }));
        await user.click((await screen.findAllByRole('menuitemradio'))[n] as HTMLElement);
        return screen.findByRole('dialog', { name: TITLE });
    };

    it('viene apagado; prenderlo abre la ventana con lo de siempre, y nada cambia hasta decir que sí', async () => {
        answers([CASE]);
        const on: OwnThing = { ...CASE, mode: 'customer', detail: { ...CASE.detail, when: 'Cuando algo llegó dañado.', custom: true, to: { type: 'team', id: 'itm_1', name: 'Soporte' } } };
        const put = vi.spyOn(api, 'put').mockResolvedValue(list([on]));
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
        const user = userEvent.setup();
        const client = newClient();
        client.setQueryData(['me'], {});
        render(wrap(<OwnThings />, client));
        const row = await rowOf('Abrir un caso');
        expect(within(row).getByText(/Primero intenta ayudar\. Si no alcanza, deja lo que pasó registrado con número y fecha de respuesta/)).toBeTruthy();
        // Apagado no dice cuándo ni a quién: todavía no abre ninguno.
        expect(within(row).queryByText(USUAL)).toBeNull();
        const dialog = await pick(user, 1);
        expect(dialog.textContent).toContain('Le muestra a la persona lo que va a quedar registrado y lo abre cuando dice que sí.');
        expect(put).not.toHaveBeenCalled();
        const when = within(dialog).getByRole<HTMLTextAreaElement>('textbox', { name: '¿Cuándo lo abre?' });
        expect(when.value).toBe(USUAL);
        expect(within(dialog).queryByRole('button', { name: 'Volver al de siempre' })).toBeNull();
        await user.clear(when);
        await user.type(when, 'Cuando algo llegó dañado.');
        expect(within(dialog).getByRole('button', { name: 'Volver al de siempre' })).toBeTruthy();
        const who = within(dialog).getByRole<HTMLSelectElement>('combobox', { name: '¿A quién le llegan?' });
        expect(who.value).toBe('');
        expect(dialog.textContent).toContain('Esperan a que alguien los tome, y le avisamos a quien administra.');
        await user.selectOptions(who, await within(who).findByRole('option', { name: 'Soporte' }));
        await user.click(within(dialog).getByRole('button', { name: 'Prenderlo' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(PUT, { mode: 'customer', when: 'Cuando algo llegó dañado.' }));
        expect(patch).toHaveBeenCalledWith('/api/w/ws_1/cases/settings', { owner: null, team: 'itm_1' });
        // Primero a quién y después se prende.
        expect(patch.mock.invocationCallOrder[0]).toBeLessThan(put.mock.invocationCallOrder[0] as number);
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(within(await rowOf('Abrir un caso')).getByText('Cuando algo llegó dañado.')).toBeTruthy();
        expect(within(await rowOf('Abrir un caso')).getByText('Soporte')).toBeTruthy();
        expect(titles()).toEqual(['«Abrir un caso»: Le pide confirmación al cliente']);
        // Y «Casos» sale en el menú sin recargar.
        expect(client.getQueryState(['me'])?.isInvalidated).toBe(true);
    });

    it('sin tocar nada se guarda el de siempre y no se cambia a quién le llegan; solo, lo explica en la misma ventana', async () => {
        answers([CASE]);
        const put = vi.spyOn(api, 'put').mockResolvedValue(list([{ ...CASE, permission: 'alone', mode: 'alone' }], { alone_understood: true }));
        const patch = vi.spyOn(api, 'patch');
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        const dialog = await pick(user, 0);
        expect(within(dialog).getAllByRole('listitem').map((l) => l.textContent)).toEqual([
            'Nadie lo revisa antes: ni la persona ni tu equipo.',
            'Cada caso le dice a la persona hasta cuándo esperar tu respuesta.',
            'Queda en el historial y puedes cambiarlo cuando quieras.',
        ]);
        await user.click(within(dialog).getByRole('button', { name: 'Sí, que los abra solo' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(PUT, { mode: 'alone', understood: true, when: '' }));
        expect(patch).not.toHaveBeenCalled();
    });

    it('si no se puede guardar a quién le llegan, no se prende nada y se dice ahí', async () => {
        answers([CASE]);
        const put = vi.spyOn(api, 'put');
        vi.spyOn(api, 'patch').mockRejectedValue(new ApiError(422, 'invalid', 'Esa persona ya no atiende en este negocio.'));
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        const dialog = await pick(user, 2);
        const who = within(dialog).getByRole('combobox', { name: '¿A quién le llegan?' });
        await user.selectOptions(who, await within(who).findByRole('option', { name: 'Luisa Ortiz' }));
        await user.click(within(dialog).getByRole('button', { name: 'Prenderlo' }));
        expect(await within(dialog).findByText('Esa persona ya no atiende en este negocio.')).toBeTruthy();
        expect(put).not.toHaveBeenCalled();
    });

    it('prendido dice cuándo y a quién, avisa si las quejas pasan derecho a una persona y se cambia ahí mismo', async () => {
        const on: OwnThing = { ...CASE, mode: 'customer', detail: { ...CASE.detail, to: { type: 'person', id: 'usr_9', name: 'Marta Ruiz' }, complaints_pass: true } };
        answers([on], { alone_understood: true });
        const put = vi.spyOn(api, 'put').mockResolvedValue(list([{ ...on, mode: 'team', permission: 'team' }], { alone_understood: true }));
        const user = userEvent.setup();
        render(wrap(<OwnThings />));
        const row = await rowOf('Abrir un caso');
        expect([...row.querySelectorAll('dl > div')].map((d) => d.textContent)).toEqual([`Lo abre: ${USUAL}`, 'Le llegan a: Marta Ruiz']);
        expect(within(row).getByRole('link', { name: 'Cambiarlo' }).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=atiende&parte=avisos');
        await user.click(within(row).getByRole('button', { name: 'Cambiar cuándo y a quién' }));
        const dialog = await screen.findByRole('dialog', { name: TITLE });
        // Quien ya los recibe sigue elegido aunque no salga en la lista.
        expect(within(dialog).getByRole<HTMLSelectElement>('combobox', { name: '¿A quién le llegan?' }).value).toBe('usr_9');
        await user.click(within(dialog).getByRole('button', { name: 'Cancelar' }));
        expect(put).not.toHaveBeenCalled();
        // Cambiar quién lo autoriza no vuelve a preguntar lo demás, ni apagarlo.
        await user.click(within(row).getByRole('button', { name: /^Abrir un caso/ }));
        await user.click((await screen.findAllByRole('menuitemradio'))[2] as HTMLElement);
        await waitFor(() => expect(put).toHaveBeenCalledWith(PUT, { mode: 'team' }));
        expect(screen.queryByRole('dialog')).toBeNull();
        await user.click(within(await rowOf('Abrir un caso')).getByRole('button', { name: /^Abrir un caso/ }));
        await user.click((await screen.findAllByRole('menuitemradio'))[3] as HTMLElement);
        await waitFor(() => expect(put).toHaveBeenLastCalledWith(PUT, { mode: 'off' }));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('en Habilidades dice cómo está y dónde se prende', async () => {
        const get = answers([CASE]);
        const view = render(wrap(<OwnPermissionLine what="open_case" />));
        expect((await screen.findByRole('link', { name: 'Prenderlo en Acciones' })).closest('p')?.textContent).toBe('Está apagado. Prenderlo en Acciones');
        view.unmount();
        get.mockResolvedValue(list([{ ...CASE, mode: 'customer' }]));
        render(wrap(<OwnPermissionLine what="open_case" />));
        expect((await screen.findByRole('link', { name: 'Cambiar en Acciones' })).closest('p')?.textContent).toBe('Cuando algo no se resuelve en el chat: Le pide confirmación al cliente. Cambiar en Acciones');
    });
});

describe('en Cobros y en Habilidades', () => {
    it('en Habilidades dice si cotiza o si está apagado', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(list([QUOTE]));
        const view = render(wrap(<OwnPermissionLine what="quote" />));
        expect((await screen.findByRole('link', { name: 'Prenderlo en Acciones' })).closest('p')?.textContent).toBe('Mandar cotizaciones por el chat está apagado. Prenderlo en Acciones');
        view.unmount();
        get.mockResolvedValue(list([{ ...QUOTE, permission: 'team', mode: 'team' }]));
        render(wrap(<OwnPermissionLine what="quote" />));
        expect((await screen.findByRole('link', { name: 'Cambiar en Acciones' })).closest('p')?.textContent).toBe('Cuando le piden una cotización: Le pregunta a tu equipo. Cambiar en Acciones');
    });

    it('dice si antes le pregunta a alguien y dónde se cambia', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(list([{ ...CHARGE, permission: 'team', mode: 'off', needs: null }]));
        render(wrap(<OwnPermissionLine what="charge" />));
        const link = await screen.findByRole('link', { name: 'Cambiar en Acciones' });
        expect(link.getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=atiende&parte=acciones');
        expect(link.closest('p')?.textContent).toBe('Cuando manda un cobro: Le pregunta a tu equipo. Cambiar en Acciones');
    });

    it('donde esa cosa no aplica, no dice nada', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(list([CANCEL]));
        const { container } = render(wrap(<OwnPermissionLine what="coupon" />));
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(container.textContent).toBe('');
    });
});
