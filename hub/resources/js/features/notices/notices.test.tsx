import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { NoticeSetupCard } from '@/features/agenda/NoticeSetupCard';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import texts from '@/locales/es-CO/notices.json';
import type { BookingNoticeSetup, NoticeLogRow, NoticePreferencesData } from './api';
import { NoticeBell, NoticeHost } from './NoticeBell';
import { NoticePreferencesForm } from './NoticeCenter';
import { NoticeLogList } from './NoticeLogList';
import { customerReached, noticeTone, reasonFix, reminderHours, splitByAudience, unreadBadge, useNoticeCenter } from './model';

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
    abilities: ['viewWorkspace', 'useLeads'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@clinica.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode, platformAdmin = false, patch: Partial<Workspace> = {}, at = '/w/ws_1/agenda') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const who = { ...me, user: { ...me.user, is_platform_admin: platformAdmin } };
    return (
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[at]}>
                    <WorkspaceContext.Provider value={{ workspace: { ...workspace, ...patch }, me: who }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>
    );
}

function json(body: unknown, status = 200) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function row(patch: Partial<NoticeLogRow>): NoticeLogRow {
    return {
        id: 'nlg_1',
        audience: 'customer',
        event: 'confirmation',
        channel: 'email',
        recipient: 'a**@c*****.co',
        status: 'sent',
        reason: null,
        detail: null,
        message_status: 'sent',
        created_at: '2026-11-27T15:00:00Z',
        ...patch,
    };
}

beforeEach(() => {
    void i18n.changeLanguage('es-CO');
    document.cookie = 'XSRF-TOKEN=prueba';
    useNoticeCenter.setState({ open: false });
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('Avisos: lógica', () => {
    it('el globo de la campana dice el número hasta 9 y «9+» después', () => {
        expect(unreadBadge(0)).toBeNull();
        expect(unreadBadge(undefined)).toBeNull();
        expect(unreadBadge(3)).toBe('3');
        expect(unreadBadge(12)).toBe('9+');
    });

    it('cada estado tiene su color y cada motivo su arreglo', () => {
        // Cada negocio elige sus horas (0.78.0): el aviso dice cuáles.
        expect(reminderHours('reminder_48')).toBe(48);
        expect(reminderHours('confirmation')).toBeNull();
        expect(i18n.t('notices.log.event.reminder', { hours: 48 })).toBe('Recordatorio (48 h antes)');
        expect(noticeTone('sent')).toBe('success');
        expect(noticeTone('queued')).toBe('info');
        expect(noticeTone('skipped')).toBe('warning');
        expect(noticeTone('failed')).toBe('destructive');
        expect(reasonFix('no_whatsapp_channel', 'whatsapp', false)).toBe('conexiones?tarjeta=whatsapp');
        expect(reasonFix('channel_unavailable', 'email', false)).toBe('conexiones?tarjeta=email');
        expect(reasonFix('no_email', 'email', false)).toBe('agenda?pestana=pagina');
        // El correo de la plataforma solo lo arregla quien la administra.
        expect(reasonFix('platform_mail_off', 'email', false)).toBeNull();
        expect(reasonFix('platform_mail_off', 'email', true)).toBe('plataforma?pestana=ajustes&seccion=mail');
        expect(reasonFix('no_phone', 'whatsapp', true)).toBeNull();
    });

    it('separa lo del cliente de lo del equipo y sabe si al cliente le llegó algo', () => {
        const rows = [row({ status: 'skipped', reason: 'no_email' }), row({ id: 'nlg_2', audience: 'team', channel: 'in_app' })];
        expect(splitByAudience(rows).customer).toHaveLength(1);
        expect(customerReached(rows)).toBe(false);
        expect(customerReached([row({})])).toBe(true);
        expect(customerReached([row({ channel: 'whatsapp', reason: 'in_chat' })])).toBe(true);
    });

    it('tiene texto para cada motivo que manda el hub', () => {
        const reasons = texts.notices.log.reason as Record<string, string>;
        for (const key of [
            'in_chat',
            'no_phone',
            'no_whatsapp_channel',
            'no_whatsapp_template',
            'whatsapp_not_sent',
            'no_email',
            'not_sent',
            'channel_unavailable',
            'plan_no_platform_email',
            'platform_mail_off',
            'platform_mail',
            'no_channel',
            'default',
        ]) {
            expect(reasons[key]).toBeTypeOf('string');
        }
    });
});

describe('Avisos: pantallas', () => {
    it('la sección «Avisos» dice qué no salió, por qué y dónde se arregla', () => {
        render(
            wrap(
                <NoticeLogList
                    rows={[
                        row({ channel: 'whatsapp', status: 'skipped', reason: 'no_whatsapp_channel', recipient: '+57*****567' }),
                        row({ id: 'nlg_2', status: 'skipped', reason: 'no_email', recipient: null }),
                        row({ id: 'nlg_3', audience: 'team', channel: 'in_app', recipient: 'Dueña', event: 'booked' }),
                    ]}
                />,
            ),
        );
        expect(screen.getByText('Tu cliente no recibió ningún aviso de esta cita.')).toBeTruthy();
        expect(screen.getByText('A tu cliente')).toBeTruthy();
        expect(screen.getByText('A tu equipo')).toBeTruthy();
        expect(screen.getByText('No hay un WhatsApp conectado.')).toBeTruthy();
        expect(screen.getByText('El cliente no dejó su correo.')).toBeTruthy();
        const fixes = screen.getAllByRole('link', { name: /Arreglarlo/ }).map((a) => a.getAttribute('href'));
        expect(fixes).toEqual(['/w/ws_1/conexiones?tarjeta=whatsapp', '/w/ws_1/agenda?pestana=pagina']);
        expect(screen.getByText(/Nueva cita/)).toBeTruthy();
    });

    it('la campana muestra los no leídos y abre el centro de avisos', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(json({ unread: 3 })));
        render(wrap(<NoticeBell variant="mobile" />));
        const bell = await screen.findByRole('button', { name: 'Avisos, 3 sin leer' });
        expect(bell.textContent).toContain('3');
        fireEvent.click(bell);
        expect(useNoticeCenter.getState().open).toBe(true);
    });

    it('«Cambiar la hora o apagarlo», en el resumen de la mañana, abre «Mis avisos» en el resumen y limpia la dirección (0.89.0)', async () => {
        vi.stubGlobal('fetch', vi.fn(() => new Promise(() => undefined)));
        const Where = () => <output data-testid="where">{useLocation().pathname + useLocation().search}</output>;
        const arrive = (abilities: Ability[]) =>
            render(
                wrap(
                    <>
                        <NoticeHost />
                        <Where />
                    </>,
                    false,
                    { abilities },
                    '/w/ws_1/?avisos=resumen&punto=a',
                ),
            );
        // Quien ya no ve el Inicio no recibe el resumen: el Inicio lo lleva a su primera sección, sin nada en medio.
        arrive(['viewWorkspace', 'useInbox']);
        expect(screen.getByTestId('where')).toHaveTextContent('/w/ws_1/?avisos=resumen&punto=a');
        expect(useNoticeCenter.getState().open).toBe(false);
        cleanup();

        arrive(['viewWorkspace', 'viewDashboards']);
        await waitFor(() => expect(screen.getByTestId('where')).toHaveTextContent('/w/ws_1/?punto=a'));
        expect(useNoticeCenter.getState()).toMatchObject({ open: true, tab: 'preferences', at: 'daily_summary' });
        // Al cerrar se olvida: la próxima vez se abre desde el principio.
        useNoticeCenter.getState().setOpen(false);
        expect(useNoticeCenter.getState()).toMatchObject({ open: false, tab: 'inbox', at: null });
    });

    it('«Mis avisos»: sin permiso de elegir no ofrece «de todo el negocio» y guarda los canales', async () => {
        const prefs: NoticePreferencesData = {
            settings: {
                appointments: { in_app: true, email: true, push: true, whatsapp: false, scope: 'mine' },
                leads: { in_app: true, push: false, scope: 'mine' },
                conversations: { in_app: true },
                cases: {},
                campaigns: {},
                connections: { in_app: false },
                daily_summary: { email: false, whatsapp: false },
            },
            channels: {
                appointments: ['in_app', 'email', 'push', 'whatsapp'],
                leads: ['in_app', 'push'],
                conversations: ['in_app'],
                cases: [],
                campaigns: [],
                connections: ['in_app'],
                daily_summary: ['email', 'push', 'whatsapp'],
            },
            hours: [6, 7, 8, 9, 10, 11],
            can_choose_scope: false,
            phone: null,
            phone_hint: '+57*****233',
            manager: false,
        };
        const fetchMock = vi.fn().mockResolvedValueOnce(json(prefs)).mockResolvedValueOnce(json(prefs));
        vi.stubGlobal('fetch', fetchMock);
        render(wrap(<NoticePreferencesForm />));

        await screen.findByText('Citas');
        expect(screen.queryByText('De todo el negocio')).toBeNull();
        expect(screen.queryByText('Conexiones')).toBeNull();
        // El resumen de cada mañana es de dueños y administradores (0.15.0).
        expect(screen.queryByText('Resumen de cada mañana')).toBeNull();
        fireEvent.click(screen.getAllByRole('switch', { name: 'WhatsApp' })[0] as HTMLElement);
        expect(screen.getByText(/Si lo dejas vacío usamos el de tu ficha de vendedor/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar mis avisos' }));
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        const body = JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string) as { settings: NoticePreferencesData['settings']; phone: string | null };
        expect(body.settings.appointments.whatsapp).toBe(true);
        expect(body.phone).toBeNull();
    });

    it('«Mis avisos» → Casos sale solo en un negocio que los usa, y quien administra elige si son los suyos o los de todos (0.91.0)', async () => {
        const prefs: NoticePreferencesData = {
            settings: {
                appointments: { in_app: true, scope: 'all' },
                leads: { in_app: true, scope: 'all' },
                conversations: { in_app: true, scope: 'all' },
                cases: { in_app: true, email: true, push: true, whatsapp: false, scope: 'all' },
                campaigns: {},
                connections: { in_app: true },
                daily_summary: {},
            },
            channels: { appointments: ['in_app'], leads: ['in_app'], conversations: ['in_app'], cases: ['in_app', 'email', 'push', 'whatsapp'], campaigns: ['in_app', 'email', 'push', 'whatsapp'], connections: ['in_app'], daily_summary: ['email'] },
            hours: [7],
            can_choose_scope: true,
            phone: null,
            phone_hint: null,
            manager: true,
        };
        const fetchMock = vi.fn().mockImplementation(() => Promise.resolve(json(prefs)));
        vi.stubGlobal('fetch', fetchMock);
        render(wrap(<NoticePreferencesForm />));
        await screen.findByText('Conversaciones');
        expect(screen.queryByText('Casos')).toBeNull();
        cleanup();
        render(wrap(<NoticePreferencesForm />, false, { connections: { site: 'none', channels: [], cases: true } }));
        const group = (await screen.findByText('Casos')).closest('fieldset') as HTMLElement;
        // Las campañas por aprobar son de cualquiera del equipo (0.94.0): se le pueden pedir a quien sea.
        expect(screen.getByText('Campañas por aprobar')).toBeTruthy();
        fireEvent.click(within(group).getByRole('radio', { name: 'Solo lo mío' }));
        fireEvent.click(within(group).getByRole('switch', { name: 'Correo' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar mis avisos' }));
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3));
        const body = JSON.parse((fetchMock.mock.calls[2]?.[1] as RequestInit).body as string) as { settings: NoticePreferencesData['settings'] };
        expect(body.settings.cases).toEqual({ in_app: true, email: false, push: true, whatsapp: false, scope: 'mine' });
    });

    it('«Mis avisos»: dueños y administradores eligen el resumen de cada mañana: por dónde, a qué hora y si es solo en días hábiles (0.15.0, 0.89.0)', async () => {
        const prefs: NoticePreferencesData = {
            settings: {
                appointments: { in_app: true, scope: 'all' },
                leads: { in_app: true, scope: 'all' },
                conversations: { in_app: true, scope: 'all' },
                cases: {},
                campaigns: {},
                connections: { in_app: true },
                daily_summary: { email: true, push: false, whatsapp: false, hour: 7, business_days: false },
            },
            channels: { appointments: ['in_app'], leads: ['in_app'], conversations: ['in_app'], cases: [], campaigns: [], connections: ['in_app'], daily_summary: ['email', 'push', 'whatsapp'] },
            hours: [6, 7, 8, 9, 10, 11],
            can_choose_scope: true,
            phone: null,
            phone_hint: null,
            manager: true,
        };
        const fetchMock = vi.fn().mockResolvedValueOnce(json(prefs)).mockResolvedValueOnce(json(prefs));
        vi.stubGlobal('fetch', fetchMock);
        const scrolled = vi.fn();
        Element.prototype.scrollIntoView = function (this: Element) {
            scrolled(this.textContent);
        };
        useNoticeCenter.getState().openSummary();
        render(wrap(<NoticePreferencesForm />));

        const legend = await screen.findByText('Resumen de cada mañana');
        const group = legend.closest('fieldset') as HTMLElement;
        // Quien viene de «Cambiar la hora o apagarlo» llega a lo suyo, no al principio de la lista.
        await waitFor(() => expect(scrolled).toHaveBeenCalledWith(expect.stringContaining('Resumen de cada mañana')));
        const mail = within(group).getByRole('switch', { name: 'Correo' });
        expect(mail).toBeChecked();
        const hour = within(group).getByRole<HTMLSelectElement>('combobox', { name: 'Hora' });
        expect(hour.selectedOptions[0]?.textContent).toMatch(/^7:00/);
        expect(within(hour).getAllByRole('option')).toHaveLength(6);
        // Sin ningún canal no hay hora que elegir.
        fireEvent.click(mail);
        expect(within(group).queryByRole('combobox')).toBeNull();
        expect(within(group).queryByRole('switch', { name: 'Solo días hábiles' })).toBeNull();
        fireEvent.click(within(group).getByRole('switch', { name: 'WhatsApp' }));
        fireEvent.change(within(group).getByRole('combobox', { name: 'Hora' }), { target: { value: '9' } });
        fireEvent.click(within(group).getByRole('switch', { name: 'Solo días hábiles' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar mis avisos' }));
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        const body = JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string) as { settings: NoticePreferencesData['settings'] };
        expect(body.settings.daily_summary).toEqual({ email: false, push: false, whatsapp: true, hour: 9, business_days: true });
    });

    it('«Mis avisos»: el mensaje se ve en el aviso de entrada y se puede apagar (0.77.0)', async () => {
        const prefs: NoticePreferencesData = {
            settings: {
                appointments: { in_app: true, push: true, scope: 'mine' },
                leads: { in_app: true, scope: 'mine' },
                conversations: { in_app: true, push: true, scope: 'mine', preview: true },
                cases: {},
                campaigns: {},
                connections: { in_app: false },
                daily_summary: { email: false },
            },
            channels: { appointments: ['in_app', 'push'], leads: ['in_app'], conversations: ['in_app', 'push'], cases: [], campaigns: [], connections: ['in_app'], daily_summary: ['email'] },
            hours: [6, 7, 8, 9, 10, 11],
            can_choose_scope: false,
            phone: null,
            phone_hint: null,
            manager: false,
        };
        const fetchMock = vi.fn().mockResolvedValueOnce(json(prefs)).mockResolvedValueOnce(json(prefs));
        vi.stubGlobal('fetch', fetchMock);
        render(wrap(<NoticePreferencesForm />));

        const show = await screen.findByRole('switch', { name: 'Mostrar el mensaje en el aviso' });
        expect(show).toBeChecked();
        // Solo tiene sentido con los avisos del celular encendidos.
        const push = within(show.closest('fieldset') as HTMLElement).getByRole('switch', { name: 'Celular o navegador' });
        fireEvent.click(push);
        expect(screen.queryByRole('switch', { name: 'Mostrar el mensaje en el aviso' })).toBeNull();
        fireEvent.click(push);
        fireEvent.click(screen.getByRole('switch', { name: 'Mostrar el mensaje en el aviso' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar mis avisos' }));
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        const body = JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string) as { settings: NoticePreferencesData['settings'] };
        expect(body.settings.conversations).toMatchObject({ push: true, preview: false });
    });

    it('«Mis avisos»: quien es de una agencia elige cómo le llega lo que se les cae a sus clientes (0.87.0)', async () => {
        const base = {
            settings: { appointments: {}, leads: {}, conversations: {}, cases: {}, campaigns: {}, connections: {}, daily_summary: {} },
            channels: { appointments: ['in_app'], leads: ['in_app'], conversations: ['in_app'], cases: [], campaigns: [], connections: ['in_app'], daily_summary: ['email'] },
            hours: [6, 7, 8, 9, 10, 11],
            can_choose_scope: false,
            phone: null,
            phone_hint: null,
            manager: false,
        } satisfies NoticePreferencesData;
        const agency: NoticePreferencesData = {
            ...base,
            settings: { ...base.settings, agency: { in_app: true, email: true, push: true } },
            channels: { ...base.channels, agency: ['in_app', 'email', 'push'] },
        };
        const fetchMock = vi.fn().mockResolvedValueOnce(json(agency)).mockResolvedValueOnce(json(agency)).mockResolvedValueOnce(json(base));
        vi.stubGlobal('fetch', fetchMock);
        render(wrap(<NoticePreferencesForm />));

        // Es de la persona en su agencia: la ve aunque en este negocio no sea dueña ni administradora.
        const group = (await screen.findByText('Clientes de tu agencia')).closest('fieldset') as HTMLElement;
        expect(within(group).getByText(/Vale para todos/)).toBeTruthy();
        expect(within(group).queryByRole('switch', { name: 'WhatsApp' })).toBeNull();
        fireEvent.click(within(group).getByRole('switch', { name: 'Correo' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar mis avisos' }));
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        const body = JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string) as { settings: NoticePreferencesData['settings'] };
        expect(body.settings.agency).toEqual({ in_app: true, email: false, push: true });

        // Quien no es de una agencia no la ve.
        cleanup();
        render(wrap(<NoticePreferencesForm />));
        await screen.findByText('Citas');
        expect(screen.queryByText('Clientes de tu agencia')).toBeNull();
    });

    it('«Mis avisos»: el dueño de la agencia apaga el aviso de a quién le toca cobrarle, también desde el negocio de un cliente (0.94.0)', async () => {
        const off = { appointments: {}, leads: {}, conversations: {}, cases: {}, campaigns: {}, connections: {}, daily_summary: {} };
        const none = { appointments: [], leads: [], conversations: [], cases: [], campaigns: [], connections: [], daily_summary: [] };
        const prefs: NoticePreferencesData = {
            settings: { ...off, agency: { in_app: true }, agency_charges: { in_app: true, email: true } },
            channels: { ...none, agency: ['in_app'], agency_charges: ['in_app', 'email'] },
            hours: [],
            can_choose_scope: false,
            phone: null,
            phone_hint: null,
            manager: true,
        };
        for (const visiting of [{}, { support: true, support_via: 'agency' as const, abilities: [] }]) {
            const fetchMock = vi.fn().mockImplementation(() => Promise.resolve(json(prefs)));
            vi.stubGlobal('fetch', fetchMock);
            render(wrap(<NoticePreferencesForm />, false, visiting));
            const group = (await screen.findByText('Cobros a tus clientes')).closest('fieldset') as HTMLElement;
            expect(within(group).getAllByRole('switch')).toHaveLength(2);
            fireEvent.click(within(group).getByRole('switch', { name: 'Correo' }));
            fireEvent.click(screen.getByRole('button', { name: 'Guardar mis avisos' }));
            await waitFor(() => expect(fetchMock.mock.calls.length).toBeGreaterThan(1));
            const body = JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string) as { settings: NoticePreferencesData['settings'] };
            expect(body.settings).toMatchObject({ agency: { in_app: true }, agency_charges: { in_app: true, email: false } });
            cleanup();
        }
    });

    it('«Mis avisos» de quien entra a un cliente por su agencia: solo lo que sí le llega, con el porqué (0.87.0)', async () => {
        const prefs: NoticePreferencesData = {
            settings: {
                appointments: { in_app: true, email: true, whatsapp: true, scope: 'all' },
                leads: { in_app: true },
                conversations: { in_app: true, push: true, preview: true },
                cases: {},
                campaigns: {},
                connections: { in_app: true },
                daily_summary: { email: true },
                agency: { in_app: true, email: true, push: true },
            },
            channels: {
                appointments: ['in_app', 'email', 'push', 'whatsapp'],
                leads: ['in_app'],
                conversations: ['in_app', 'push'],
                cases: [],
                campaigns: [],
                connections: ['in_app'],
                daily_summary: ['email'],
                agency: ['in_app', 'email', 'push'],
            },
            can_choose_scope: true,
            phone: null,
            phone_hint: null,
            manager: true,
            hours: [6, 7, 8, 9, 10, 11],
        };
        const fetchMock = vi.fn().mockResolvedValueOnce(json(prefs)).mockResolvedValueOnce(json(prefs));
        vi.stubGlobal('fetch', fetchMock);
        render(wrap(<NoticePreferencesForm />, false, { support: true, support_via: 'agency', abilities: ['viewWorkspace', 'manageMembers'] }));

        await screen.findByText('Los avisos de Clínica Sonrisa le llegan a su equipo');
        expect(screen.getByText(/Lo tuyo es «Clientes de tu agencia»/)).toBeTruthy();
        // Si quiere también los de este negocio, sabe cómo.
        expect(screen.getByRole('link', { name: 'Equipo' })).toHaveAttribute('href', '/w/ws_1/equipo?invitar=1');
        for (const other of ['Citas', 'Leads', 'Conversaciones', 'Conexiones', 'Resumen de cada mañana', 'Tu WhatsApp para los avisos']) {
            expect(screen.queryByText(other), other).toBeNull();
        }
        fireEvent.click(screen.getByRole('switch', { name: 'Correo' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar mis avisos' }));
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        expect(JSON.parse((fetchMock.mock.calls[1]?.[1] as RequestInit).body as string)).toEqual({ settings: { agency: { in_app: true, email: false, push: true } } });
    });

    it('«Mis avisos» de quien entra como soporte de la plataforma: lo explica y no ofrece nada que no sirva', async () => {
        const prefs = {
            settings: { appointments: {}, leads: {}, conversations: {}, cases: {}, campaigns: {}, connections: {}, daily_summary: {} },
            channels: { appointments: ['in_app'], leads: ['in_app'], conversations: ['in_app'], cases: [], campaigns: [], connections: ['in_app'], daily_summary: ['email'] },
            can_choose_scope: true,
            phone: null,
            phone_hint: null,
            manager: true,
            hours: [6, 7, 8, 9, 10, 11],
        } satisfies NoticePreferencesData;
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(json(prefs)));
        render(wrap(<NoticePreferencesForm />, true, { support: true, support_via: 'platform', abilities: ['viewWorkspace', 'manageMembers'] }));

        await screen.findByText('Los avisos de Clínica Sonrisa le llegan a su equipo');
        expect(screen.getByText(/soporte de la plataforma/)).toBeTruthy();
        expect(screen.queryByRole('switch')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Guardar mis avisos' })).toBeNull();
        expect(screen.queryByRole('link', { name: 'Equipo' })).toBeNull();
    });

    it('«Así avisamos» avisa si al cliente no le llega nada y ofrece arreglarlo', async () => {
        const setup: BookingNoticeSetup = {
            customer: {
                whatsapp: 'none',
                whatsapp_number: null,
                email: 'platform',
                email_from: 'Clínica <no-responder@imagina.test>',
                reply_to: 'duena@clinica.co',
                ask_email: true,
                require_email: false,
                reminders: [24, 2],
            },
            team: { platform_mail: true, push: false, people: [{ name: 'Dueña', scope: 'all', channels: ['in_app', 'email'] }] },
            fixes: ['connect_whatsapp', 'require_email'],
        };
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(json(setup)));
        const requireEmail = vi.fn();
        render(wrap(<NoticeSetupCard onRequireEmail={requireEmail} onChooseTemplate={vi.fn()} saving={false} />));

        await screen.findByText('Así avisamos');
        expect(screen.getByText(/las respuestas|si el cliente responde, llega a duena@clinica.co/)).toBeTruthy();
        expect(screen.getByText('WhatsApp: no hay un número conectado.')).toBeTruthy();
        expect(screen.getByText(/24 y 2 horas antes/)).toBeTruthy();
        expect(screen.getByText('Dueña')).toBeTruthy();
        expect(screen.getByRole('link', { name: /Conectar WhatsApp/ }).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
        fireEvent.click(screen.getByRole('button', { name: 'Pedir el correo siempre' }));
        expect(requireEmail).toHaveBeenCalled();
        expect(screen.queryByText(/Hoy tus clientes no reciben/)).toBeNull();
    });

    it('«Así avisamos» dice en rojo cuando no hay por dónde avisar', async () => {
        const setup: BookingNoticeSetup = {
            customer: { whatsapp: 'none', whatsapp_number: null, email: 'platform_off', email_from: null, reply_to: null, ask_email: true, require_email: false, reminders: [] },
            team: { platform_mail: false, push: false, people: [] },
            fixes: ['nothing_reaches', 'connect_whatsapp', 'platform_mail'],
        };
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(json(setup)));
        render(wrap(<NoticeSetupCard onRequireEmail={vi.fn()} onChooseTemplate={vi.fn()} saving={false} />));

        await screen.findByText(/Hoy tus clientes no reciben ninguna confirmación/);
        expect(screen.getByText(/Nadie del equipo recibe avisos/)).toBeTruthy();
        // Configurar el correo de la plataforma solo se le ofrece a quien la administra.
        expect(screen.queryByRole('link', { name: /Configurar el correo de la plataforma/ })).toBeNull();
    });
});
