import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/i18n';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { CalendarPage } from './CalendarPage';
import type { CalendarMoment, CalendarResponse, DateWhatsApp } from './types';

/*
 * Preparar desde el calendario el WhatsApp que nombra cada fecha (0.85.0, M22): nada va a Meta sin que alguien vea qué se manda y lo
 * confirme; los de todas las fechas van uno por uno y, si Meta no los está recibiendo, se detiene y dice por qué.
 */

const own = (slug: string, name: string, over: Partial<DateWhatsApp> = {}): DateWhatsApp => ({
    status: 'missing', template_key: `wa_date_${slug}`, template_id: null, name, mention_of: name.startsWith('Día') ? `del ${name}` : `de ${name}`, reason: null,
    message: { text: `Hola {{ contacto.nombre }}, llega ${name} a {{ tienda.nombre }}. ¿Te contamos?`, footer: 'Responde BAJA si no quieres recibir más mensajes.', buttons: [{ type: 'QUICK_REPLY', text: 'Quiero saber más' }] },
    ...over,
});

const moment = (key: CalendarMoment['key'], name: string, date: string, whatsapp: DateWhatsApp | null, over: Partial<CalendarMoment> = {}): CalendarMoment => ({
    key, year: Number(date.slice(0, 4)), name, date, ends: date, send_on: date, notice_from: date, days_left: 20, ideas: [], overridden: false,
    campaign: { for: 'store', channel: 'whatsapp', template_key: 'wa_gal_promotion', template_name: 'Promoción', subject: null, segment_key: null, segment_name: null }, campaign_id: null, whatsapp, ...over,
});

const vacations = moment('vacaciones_fin_ano', 'Vacaciones de fin de año', '2098-12-15', null);
const navidad = moment('navidad', 'Navidad', '2098-12-24', own('navidad', 'Navidad'));
const madre = moment('dia_madre', 'Día de la Madre', '2099-05-10', own('dia_madre', 'Día de la Madre'));
const halloween = moment('halloween', 'Halloween', '2099-10-31', own('halloween', 'Halloween'));
const done = { status: 'review', message: null, template_id: 'tpl_9' } as const;

let data: CalendarMoment[] = [];

function Where() {
    return <p data-testid="where">{useLocation().pathname}</p>;
}

function show(abilities = ['viewDashboards', 'manageMarketing']) {
    const workspace = { id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/w/ws_1/campanas/calendario']}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <Routes>
                            <Route path="/w/ws_1/campanas/calendario" element={<CalendarPage />} />
                            <Route path="*" element={<Where />} />
                        </Routes>
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const row = (name: string) => within(screen.getByRole('heading', { name }).closest('li') as HTMLElement);
/** Meta lo recibe: queda en revisión. */
const received = (path: string) => {
    const key = path.split('/').at(-2) ?? '';
    const found = data.find((m) => m.key === key);
    return Promise.resolve({ key, sent: true, whatsapp: { ...found?.whatsapp, ...done } });
};
const refused = () => Promise.reject(new ApiError(422, 'validation', 'No se pudo', { whatsapp: 'Meta no aceptó la plantilla: Demasiadas plantillas' }));

describe('Preparar el WhatsApp de cada fecha', () => {
    let post: MockInstance<typeof api.post>;
    const sent = () => post.mock.calls.map(([path]) => path.split('/').at(-2));

    beforeEach(() => {
        data = [vacations, navidad, madre, halloween];
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(
                path.includes('/calendar?')
                    ? ({ country: 'CO', business_type: 'store', vertical: 'store', sending: { channel: 'whatsapp', notice: null, people: 316 }, holidays: [], data } satisfies CalendarResponse)
                    : { groups: [{ items: [{ expr: '{{ contacto.nombre }}', example: 'Laura' }] }] },
            ),
        );
        post = vi.spyOn(api, 'post').mockImplementation(received);
        useToasts.setState({ toasts: [] });
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('cada fecha dice en qué va su WhatsApp, y solo se ofrece preparar el que falta', async () => {
        data = [
            vacations,
            navidad,
            moment('san_valentin', 'San Valentín', '2099-02-14', own('san_valentin', 'San Valentín', { ...done })),
            moment('dia_madre', 'Día de la Madre', '2099-05-10', own('dia_madre', 'Día de la Madre', { status: 'approved', message: null, template_id: 'tpl_3' }), {
                campaign: { ...madre.campaign, template_key: 'wa_date_dia_madre', template_name: 'Día de la Madre' },
            }),
            moment('halloween', 'Halloween', '2099-10-31', own('halloween', 'Halloween', { status: 'rejected', message: null, template_id: 'tpl_4', reason: 'el contenido no cumple las políticas' })),
            moment('black_friday', 'Black Friday', '2099-11-27', own('black_friday', 'Black Friday'), { campaign_id: 'cmp_1' }),
        ];
        show();
        await screen.findByRole('heading', { name: 'Navidad' });
        expect(row('Navidad').getByRole('button', { name: 'Preparar el de Navidad' })).toBeTruthy();
        expect(row('San Valentín').getByText('Meta está revisando su WhatsApp.')).toBeTruthy();
        expect(row('Día de la Madre').getByText('Su WhatsApp ya está listo.')).toBeTruthy();
        expect(row('Halloween').getByText(/Meta rechazó su WhatsApp: el contenido no cumple las políticas\./)).toBeTruthy();
        expect(row('Halloween').getByRole('link', { name: 'Corregir el texto del WhatsApp de Halloween' }).getAttribute('href')).toBe('/w/ws_1/plantillas/tpl_4');
        expect(row('Black Friday').queryByText(/WhatsApp/)).toBeNull();
        expect(screen.getAllByRole('button', { name: /^Preparar el/ })).toHaveLength(1);
        expect(screen.getByText('A una fecha le falta su propio mensaje de WhatsApp')).toBeTruthy();
    });

    it('la próxima fecha dice con qué mensaje saldría hoy y ofrece preparar el suyo, sin quitarle el puesto a crear la campaña', async () => {
        const user = userEvent.setup();
        data = [navidad, madre];
        show();
        expect(await screen.findByText('Su WhatsApp todavía no nombra la fecha. Si creas la campaña ahora, sale con «Promoción».')).toBeTruthy();
        const button = screen.getByRole('button', { name: 'Preparar el de Navidad' });
        expect(button.className).toContain('igr:border');
        expect(button.className).not.toContain('igr:bg-primary');
        await user.click(button);
        expect(await screen.findByRole('dialog', { name: 'Preparar el WhatsApp de Navidad' })).toBeTruthy();
    });

    it('sin permiso se ve en qué va, pero no se ofrece preparar nada', async () => {
        show(['viewDashboards']);
        await screen.findByRole('heading', { name: 'Navidad' });
        expect(row('Navidad').getByText('Su WhatsApp todavía no nombra la fecha.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Preparar/ })).toBeNull();
    });

    it('con todo enviado dice una vez qué pasa mientras Meta los revisa', async () => {
        data = [vacations, { ...navidad, whatsapp: own('navidad', 'Navidad', { ...done }) }, { ...madre, whatsapp: own('dia_madre', 'Día de la Madre', { ...done }) }];
        show();
        await screen.findByRole('heading', { name: 'Navidad' });
        expect(screen.getByText(/Meta está revisando los WhatsApp de 2 fechas/).textContent).toContain('sale con un mensaje general');
        expect(screen.queryByRole('button', { name: /Preparar/ })).toBeNull();
    });

    it('uno: muestra el mensaje que va a Meta y solo lo manda al confirmar', async () => {
        const user = userEvent.setup();
        show();
        await screen.findByRole('heading', { name: 'Navidad' });
        await user.click(row('Navidad').getByRole('button', { name: 'Preparar el de Navidad' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Preparar el WhatsApp de Navidad' }));
        expect(await dialog.findByText('Hola Laura, llega Navidad a Tienda Café. ¿Te contamos?')).toBeTruthy();
        expect(dialog.getByText('Responde BAJA si no quieres recibir más mensajes.')).toBeTruthy();
        expect(dialog.getByText('Quiero saber más')).toBeTruthy();
        expect(dialog.getByText(/una sola vez y te sirve todos los años/)).toBeTruthy();
        expect(dialog.getByText(/a tus clientes no les llega nada/)).toBeTruthy();
        expect(dialog.getByText(/sale con «Promoción»/)).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        const reads = vi.mocked(api.get).mock.calls.length;
        await user.click(dialog.getByRole('button', { name: 'Enviar a Meta' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(post.mock.calls.map(([path]) => path)).toEqual(['/api/w/ws_1/calendar/navidad/whatsapp']);
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('El WhatsApp de Navidad está en revisión de Meta');
        // El calendario se lee otra vez: la fecha ya dice en qué va.
        await waitFor(() => expect(vi.mocked(api.get).mock.calls.length).toBeGreaterThan(reads));
    });

    it('si Meta no lo recibe, lo dice ahí mismo y se puede intentar otra vez', async () => {
        const user = userEvent.setup();
        post.mockImplementationOnce(refused);
        show();
        await screen.findByRole('heading', { name: 'Navidad' });
        await user.click(row('Navidad').getByRole('button', { name: 'Preparar el de Navidad' }));
        const dialog = within(await screen.findByRole('dialog'));
        await user.click(dialog.getByRole('button', { name: 'Enviar a Meta' }));
        expect((await dialog.findByRole('alert')).textContent).toContain('Meta no aceptó la plantilla: Demasiadas plantillas');
        await user.click(dialog.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(sent()).toEqual(['navidad', 'navidad']);
    });

    it('se puede cambiar el texto antes: lo deja en Plantillas sin mandarlo a Meta y lo abre', async () => {
        const user = userEvent.setup();
        post.mockImplementation((() => Promise.resolve({ id: 'tpl_7', whatsapp_submission: null })));
        show();
        await screen.findByRole('heading', { name: 'Navidad' });
        await user.click(row('Navidad').getByRole('button', { name: 'Preparar el de Navidad' }));
        await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Cambiar el texto antes' }));
        expect((await screen.findByTestId('where')).textContent).toBe('/w/ws_1/plantillas/tpl_7');
        expect(post.mock.calls).toEqual([['/api/w/ws_1/templates/library/wa_date_navidad', { submit: false }]]);
    });

    it('todos: muestra cuáles van, deja quitar alguno y los manda uno por uno', async () => {
        const user = userEvent.setup();
        let release: (() => void) | null = null;
        post.mockImplementationOnce(((path: string) => new Promise((resolve) => (release = () => resolve(received(path))))));
        show();
        await user.click(await screen.findByRole('button', { name: 'Preparar los que faltan' }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Preparar el WhatsApp de tus fechas' }));
        expect(dialog.getAllByRole('checkbox').map((c) => (c as HTMLInputElement).checked)).toEqual([true, true, true]);
        // Cada uno se puede leer antes de mandarlo.
        const read = dialog.getByRole('button', { name: 'Ver el mensaje del Día de la Madre' });
        const text = dialog.getByText('Hola Laura, llega Día de la Madre a Tienda Café. ¿Te contamos?');
        expect([read.getAttribute('aria-expanded'), text.hidden]).toEqual(['false', true]);
        await user.click(read);
        expect([read.getAttribute('aria-expanded'), text.hidden]).toEqual(['true', false]);
        await user.click(dialog.getByRole('checkbox', { name: /Halloween/ }));
        await user.click(dialog.getByRole('button', { name: 'Enviar 2 a Meta' }));
        expect(sent()).toEqual(['navidad']);
        expect((await dialog.findByRole('progressbar')).getAttribute('aria-valuenow')).toBe('0');
        (release as unknown as () => void)();
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(sent()).toEqual(['navidad', 'dia_madre']);
        expect(useToasts.getState().toasts.at(-1)?.title).toBe('2 WhatsApp quedaron en revisión de Meta');
    });

    it('si fallan dos seguidos se detiene, dice por qué y deja reintentar solo los que faltan', async () => {
        const user = userEvent.setup();
        data = [vacations, navidad, madre, halloween, moment('black_friday', 'Black Friday', '2099-11-27', own('black_friday', 'Black Friday'))];
        post.mockImplementationOnce(received).mockImplementationOnce(refused).mockImplementationOnce(refused);
        show();
        await user.click(await screen.findByRole('button', { name: 'Preparar los que faltan' }));
        const dialog = within(await screen.findByRole('dialog'));
        await user.click(dialog.getByRole('button', { name: 'Enviar 4 a Meta' }));
        expect((await dialog.findByText(/Enviamos 1 de 4/)).textContent).toContain('nos detuvimos porque Meta no recibió dos seguidos');
        expect(dialog.getAllByText('Meta no aceptó la plantilla: Demasiadas plantillas')).toHaveLength(2);
        expect(sent()).toEqual(['navidad', 'dia_madre', 'halloween']);

        await user.click(dialog.getByRole('button', { name: 'Reintentar los 3 que faltan' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(sent()).toEqual(['navidad', 'dia_madre', 'halloween', 'dia_madre', 'halloween', 'black_friday']);
    });

    it('cerrar a la mitad no manda los demás y dice cuántos alcanzaron a salir', async () => {
        const user = userEvent.setup();
        let release: (() => void) | null = null;
        post.mockImplementationOnce(((path: string) => new Promise((resolve) => (release = () => resolve(received(path))))));
        show();
        await user.click(await screen.findByRole('button', { name: 'Preparar los que faltan' }));
        const dialog = within(await screen.findByRole('dialog'));
        await user.click(dialog.getByRole('button', { name: 'Enviar 3 a Meta' }));
        await user.click(dialog.getByRole('button', { name: 'Detener' }));
        (release as unknown as () => void)();
        await waitFor(() => expect(useToasts.getState().toasts.at(-1)?.title).toBe('Enviamos 1 de 3 a Meta'));
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(sent()).toEqual(['navidad']);
    });
});
