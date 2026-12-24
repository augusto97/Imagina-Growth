import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { PhoneRow } from '@/components/layout/PhoneRow';
import { TooltipProvider } from '@/components/ui/tooltip';
import { useNoticeCenter } from '@/features/notices/model';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { pushRemembered, rememberPush } from '@/lib/browserPush';
import i18n from '@/lib/i18n';
import { watchInstall } from '@/lib/installApp';
import { fakeDevice } from '@/lib/testDevice';
import { useToasts } from '@/stores/toast';
import { PhonePage } from './PhonePage';
import { PhoneStrip } from './PhoneStrip';

/* «App en el celular» (0.85.0): instalarla y activar las notificaciones, cada uno con su botón, en cualquier dispositivo. */

const KEY = 'QUJD'; // «ABC»
const workspace = (abilities: string[] = ['useInbox', 'viewWorkspace']) => ({ id: 'ws_a', name: 'Pinturas del Valle', abilities, settings: {} }) as unknown as Workspace;
const person = (patch: object = {}, workspaces: object[] = [{ id: 'ws_a' }]) => ({ user: { id: 'usr_1', name: 'Ana', is_platform_admin: false }, workspaces, require_two_factor: false, ...patch }) as unknown as Me;

let subscribed: { endpoint: string } | null = null;
let active = false;
let key: string | null = KEY;
let permission: NotificationPermission = 'default';
let answer: NotificationPermission = 'granted';
let test = { sent: true, active: true };
let posted: [string, unknown][] = [];

function mount(node = <PhonePage />, ws = workspace(), me = person()) {
    cleanup();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                <TooltipProvider>
                    <MemoryRouter>{node}</MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

/** Cuántos pasos hay y cuáles están listos. */
const steps = () => screen.getAllByRole('heading', { level: 3 }).map((h) => h.textContent);
const button = (name: string | RegExp) => screen.findByRole('button', { name });
const toasts = () => useToasts.getState().toasts.map((toast) => toast.title);

function withPush() {
    const sub = (endpoint: string) => ({ endpoint, options: {}, unsubscribe: () => Promise.resolve(true), toJSON: () => ({ endpoint, keys: { p256dh: 'p', auth: 'a' } }) });
    const registration = { pushManager: { getSubscription: () => Promise.resolve(subscribed), subscribe: () => Promise.resolve((subscribed = sub('https://push.test/nueva'))) } };
    Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistration: () => Promise.resolve(registration), ready: Promise.resolve(registration), addEventListener: vi.fn(), removeEventListener: vi.fn() } });
    vi.stubGlobal('PushManager', vi.fn());
    vi.stubGlobal('isSecureContext', true);
}

const offer = () =>
    act(() => {
        window.dispatchEvent(Object.assign(new Event('beforeinstallprompt', { cancelable: true }), { prompt: () => Promise.resolve(), userChoice: Promise.resolve({ outcome: 'accepted' }) }));
    });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    useToasts.setState({ toasts: [] });
    [subscribed, active, key, permission, answer, test, posted] = [null, false, KEY, 'default', 'granted', { sent: true, active: true }, []];
    vi.stubGlobal('Notification', {
        get permission() {
            return permission;
        },
        requestPermission: () => Promise.resolve((permission = permission === 'default' ? answer : permission)),
    });
    vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve({ push_public_key: key }));
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posted.push([path, body]);
        if (path.endsWith('/check')) return Promise.resolve({ active, key });
        if (path.endsWith('/test')) return Promise.resolve(test);
        active = true;
        return Promise.resolve({ id: 'psh_1' });
    });
    fakeDevice('android');
    withPush();
    watchInstall();
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    Reflect.deleteProperty(navigator, 'serviceWorker');
    Reflect.deleteProperty(navigator, 'maxTouchPoints');
});

describe('en el celular', () => {
    it('Android: un botón la instala y otro activa las notificaciones, y se puede mandar una de prueba', async () => {
        offer();
        mount();
        expect(steps()).toEqual(['Instala la app · lo que sigue', 'Activa las notificaciones · lo que sigue']);
        await userEvent.click(await button('Instalar la app'));
        expect(await screen.findByText(/Ya está en este dispositivo/)).toBeInTheDocument();

        await userEvent.click(await button('Activar notificaciones'));
        expect(await screen.findByText('Activas en este dispositivo.')).toBeInTheDocument();
        expect(pushRemembered('usr_1', 'ws_a')).toBe(true);
        expect(steps()).toEqual(['Instala la app · listo', 'Activa las notificaciones · listo']);

        await userEvent.click(await button('Enviar una de prueba'));
        expect(await screen.findByText(/¿No te llegó\?/)).toBeInTheDocument();
        expect(posted.at(-1)).toEqual(['/api/w/ws_a/inbox/push/subscriptions/test', { endpoint: 'https://push.test/nueva' }]);
        expect(toasts()).toContain('Enviada. Te llega en unos segundos.');

        await userEvent.click(await button('Elegir de qué me avisa'));
        expect(useNoticeCenter.getState()).toMatchObject({ open: true, tab: 'preferences' });
    });

    it('sin el aviso del navegador salen los pasos de Chrome; en otro navegador, la dirección para abrirla en Chrome', () => {
        mount();
        expect(screen.getByText(/Instalar y crear acceso directo/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Instalar la app' })).toBeNull();
        fakeDevice('androidInstagram');
        mount();
        expect(screen.getByLabelText('Para instalarla, abre esta dirección en Chrome')).toHaveValue(`${window.location.origin}/celular`);
        expect(screen.queryByText(/Instalar y crear acceso directo/)).toBeNull();
    });

    it('iPhone en Safari: los pasos para instalarla, y las notificaciones se activan dentro de la app', () => {
        fakeDevice('iphone');
        Reflect.deleteProperty(navigator, 'serviceWorker');
        mount();
        expect(steps()).toEqual(['Instala la app · lo que sigue', 'Activa las notificaciones · pendiente']);
        expect(screen.getByText(/Agregar a Inicio/)).toBeInTheDocument();
        expect(screen.getByText(/Abrir como app web/)).toBeInTheDocument();
        expect(screen.getByText(/haz el paso 1, ábrela desde la pantalla de inicio/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Activar notificaciones' })).toBeNull();
    });

    it('iPhone dentro de la app: solo falta activarlas', async () => {
        fakeDevice('iphone', { installed: true });
        mount();
        expect(screen.getByText('Ya la tienes: esta es la app instalada.')).toBeInTheDocument();
        await userEvent.click(await button('Activar notificaciones'));
        expect(await screen.findByText('Activas en este dispositivo.')).toBeInTheDocument();
    });

    it('si el permiso está bloqueado dice dónde se quita, y al volver con el permiso ya no', async () => {
        permission = 'denied';
        mount();
        expect(await screen.findByText('Las notificaciones están bloqueadas')).toBeInTheDocument();
        expect(screen.getByText(/ícono a la izquierda de la dirección/)).toBeInTheDocument();
        permission = 'default';
        act(() => void window.dispatchEvent(new Event('focus')));
        expect(screen.queryByText('Las notificaciones están bloqueadas')).toBeNull();
        expect(screen.getByText(/toca «Permitir»/)).toBeInTheDocument();
        fakeDevice('iphone', { installed: true });
        permission = 'denied';
        mount();
        expect(await screen.findByText(/Abre los Ajustes del iPhone/)).toBeInTheDocument();
    });

    it('una prueba que no sale lo dice, y una suscripción vencida vuelve a pedir activarlas', async () => {
        subscribed = { endpoint: 'https://push.test/abc' };
        active = true;
        test = { sent: false, active: true };
        mount();
        await userEvent.click(await button('Enviar una de prueba'));
        await waitFor(() => expect(toasts()).toContain('No salió. Espera un minuto e inténtalo otra vez.'));
        expect(screen.queryByText(/¿No te llegó\?/)).toBeNull();
        test = { sent: false, active: false };
        await userEvent.click(await button('Enviar una de prueba'));
        expect(await button('Activar notificaciones')).toBeInTheDocument();
        expect(toasts()).toContain('Este dispositivo dejó de recibirlas. Actívalas otra vez.');
    });

    it('la plataforma sin las llaves: a quien la administra, el enlace para encenderlas; a los demás, quién lo hace', async () => {
        key = null;
        mount();
        expect(await screen.findByText(/lo pone quien la administra/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Abrir ese ajuste' })).toBeNull();
        mount(<PhonePage />, workspace(), person({ user: { id: 'usr_1', name: 'Ana', is_platform_admin: true } }));
        expect(await screen.findByRole('link', { name: 'Abrir ese ajuste' })).toHaveAttribute('href', '/w/ws_a/plataforma?pestana=ajustes&seccion=push');
    });

    it('si no se pudo saber si están activas, ofrece activarlas en vez de quedarse cargando', async () => {
        subscribed = { endpoint: 'https://push.test/abc' };
        vi.spyOn(api, 'post').mockRejectedValue(new Error('sin conexión'));
        mount();
        expect(await button('Activar notificaciones')).toBeEnabled();
    });

    it('quien no atiende la bandeja solo la instala; con varios negocios se dice de cuál son', async () => {
        mount(<PhonePage />, workspace(['viewWorkspace']));
        expect(steps()).toEqual(['Instala la app · lo que sigue']);
        mount(<PhonePage />, workspace(), person({}, [{ id: 'ws_a' }, { id: 'ws_b' }]));
        expect(await screen.findByText('Se activan en cada negocio por separado: estas son las de Pinturas del Valle.')).toBeInTheDocument();
    });

    it('la dirección para el equipo se copia o sale por WhatsApp', () => {
        mount();
        expect(screen.getByLabelText('Dirección')).toHaveValue(`${window.location.origin}/celular`);
        const share = new URL(screen.getByRole('link', { name: 'Enviar por WhatsApp' }).getAttribute('href') ?? '');
        expect(share.searchParams.get('text')).toBe(`Instala la app en tu celular y activa las notificaciones: ${window.location.origin}/celular`);
    });
});

it('en el computador va primero el QR del celular, y después lo de ese computador', async () => {
    fakeDevice('windows');
    mount();
    expect(screen.getByRole('img', { name: 'Código QR que abre la app en el celular' })).toHaveAttribute('src', '/marca/app-qr.svg');
    expect(screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent)).toEqual(['En tu celular', 'En este computador']);
    expect(screen.getByLabelText('O abre esta dirección en el celular')).toHaveValue(`${window.location.origin}/celular`);
    expect(screen.getByText(/botón de instalar, al final de la barra de direcciones/)).toBeInTheDocument();
    expect(await button('Activar notificaciones')).toBeInTheDocument();
});

describe('a la vista mientras falte', () => {
    const strip = <PhoneStrip />;
    const both = (
        <>
            <PhoneRow base="/w/ws_a" />
            <PhoneStrip />
        </>
    );

    it('sin instalar, la fila del menú y la franja llevan a la pantalla; con la app, solo faltan las notificaciones', () => {
        mount(both);
        const [row, link] = screen.getAllByRole('link');
        expect(row).toHaveTextContent('App en el celularInstálala y activa las notificaciones');
        expect(link).toHaveTextContent('Instalar');
        for (const a of [row, link]) expect(a).toHaveAttribute('href', '/w/ws_a/celular');
        fakeDevice('android', { installed: true });
        mount(both);
        expect(screen.getAllByRole('link').map((a) => a.textContent)).toEqual(['App en el celularActiva las notificaciones', 'Activar']);
    });

    it('con todo listo, en el computador o con soporte dentro de la cuenta no sale nada', () => {
        const empty = () => expect(screen.queryAllByRole('link')).toHaveLength(0);
        rememberPush('usr_1', 'ws_a', true);
        fakeDevice('android', { installed: true });
        mount(both);
        empty();
        localStorage.clear();
        fakeDevice('windows');
        mount(both);
        empty();
        fakeDevice('android');
        mount(both, workspace(), person({ impersonation: { by: 'Soporte' } }));
        empty();
    });

    it('la franja se cierra para siempre en ese navegador, para esa persona', async () => {
        mount(strip);
        await userEvent.click(screen.getByRole('button', { name: 'No mostrar más' }));
        expect(screen.queryByRole('link')).toBeNull();
        mount(strip);
        expect(screen.queryByRole('link')).toBeNull();
        mount(strip, workspace(), person({ user: { id: 'usr_2', name: 'Luis' } }));
        expect(within(document.body).getByRole('link', { name: 'Instalar' })).toBeInTheDocument();
    });
});
