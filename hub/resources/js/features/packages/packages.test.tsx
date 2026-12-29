import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { Service } from '@/features/agenda/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { ContactPackagesCard } from './ContactPackagesCard';
import { leftText, movementText, parsePurchaseState, purchaseBadge, visibleStates } from './logic';
import { bought, detail, yoga } from './packages.fixtures';
import { PackagesTab } from './PackagesTab';
import { PurchasePanel } from './PurchasePanel';
import { SellDialogs } from './SellDialogs';
import type { PurchaseDetail, SessionPackage } from './types';

/* Los paquetes de sesiones para el equipo (0.83.0, docs/diseno/paquetes-sesiones.md §5). */

const OWNER = ['viewWorkspace', 'useInbox', 'useLeads', 'viewAllContacts', 'manageServices', 'exportContacts'];
const AGENT = ['viewWorkspace', 'useInbox', 'useLeads'];
const VIEWER = ['viewWorkspace', 'useLeads'];
const BASE = '/api/w/ws_1/bookings';
const t = i18n.t.bind(i18n);
const services = [{ id: 'bs_1', name: 'Clase de yoga', active: true, price: '50000.00' }, { id: 'bs_2', name: 'Masaje', active: false, price: null }] as unknown as Service[];
const link = { id: 'pyl_1', amount: '450000.00', currency: 'COP', url: 'https://pagos.example.com/yoga', expires_at: '2026-12-27T13:00:00Z', status: 'pending' };

/** Dónde quedó la dirección, a la vista de la prueba. */
function Where() {
    const l = useLocation();
    return <output data-testid="address">{l.pathname + l.search}</output>;
}
const address = () => screen.getByTestId('address').textContent;

function show(node: ReactNode, { path = '/w/ws_1/agenda?pestana=paquetes', abilities = OWNER, modules = null }: { path?: string; abilities?: string[]; modules?: string[] | null } = {}) {
    const workspace = { id: 'ws_1', name: 'Estudio', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities, modules } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <TooltipProvider>{node}</TooltipProvider>
                    <Where />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const counts = { all: 1, active: 1, expiring: 0, unused: 0, finished: 0, pending: 0, refunded: 0 };
function mockApi({ packages = [yoga], canManage = true, purchase = detail, mine = [bought], hasPackages = true, sold = { data: [bought], next_cursor: null as string | null, counts } }: { packages?: SessionPackage[]; canManage?: boolean; purchase?: PurchaseDetail; mine?: (typeof bought)[]; hasPackages?: boolean; sold?: { data: (typeof bought)[]; next_cursor: string | null; counts: typeof counts } } = {}) {
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url === `${BASE}/packages`) return Promise.resolve({ data: packages, currency: 'COP', can_manage: canManage });
        if (url.startsWith(`${BASE}/packages/for/`)) return Promise.resolve({ data: mine, can_manage: canManage, has_packages: hasPackages });
        if (url.startsWith(`${BASE}/package-purchases?`)) return Promise.resolve(sold);
        if (url.startsWith(`${BASE}/package-purchases/`)) return Promise.resolve({ data: purchase });
        return Promise.resolve({ data: [] });
    });
    return { get, post: vi.spyOn(api, 'post').mockResolvedValue({ per_session: '45000.00', savings: '5000.00', currency: 'COP' }) };
}

beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-23T13:00:00Z') });
    window.localStorage.clear();
    window.sessionStorage.clear();
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('en palabras', () => {
    it('lo que queda, el estado y cada movimiento, con las cifras del servidor', () => {
        const ws = { locale: 'es-CO', timezone: 'America/Bogota' };
        expect(leftText(bought, t)).toBe('Le quedan 6 de 10');
        expect(leftText({ ...bought, status: 'used', available: 0 }, t)).toBe('Usó las 10 sesiones');
        expect(purchaseBadge(bought).key).toBe('active');
        expect(purchaseBadge({ status: 'active', expires_in_days: 15 }).key).toBe('expiring');
        expect(purchaseBadge({ status: 'active', expires_in_days: null }).key).toBe('active');
        expect(detail.movements.map((m) => movementText(m, ws, t))).toEqual(['Se quitó 1 sesión', expect.stringMatching(/^Usó una sesión.*4/) as string, expect.stringMatching(/10 sesiones/) as string]);
    });

    it('un filtro que no existe vuelve a los vigentes, y los que casi siempre están vacíos solo salen con algo', () => {
        expect(parsePurchaseState('nada')).toBe('active');
        expect(parsePurchaseState('unused')).toBe('unused');
        expect(visibleStates(counts, 'active')).toEqual(['all', 'active', 'expiring', 'unused', 'finished']);
        expect(visibleStates({ ...counts, pending: 2 }, 'active')).toContain('pending');
    });
});

describe('Tus paquetes', () => {
    it('sin ninguno, dice para qué sirve y ofrece un solo botón', async () => {
        mockApi({ packages: [] });
        show(<PackagesTab services={services} onOpen={vi.fn()} />);
        expect(await screen.findByText('Vende varias sesiones juntas')).toBeInTheDocument();
        expect(screen.getAllByRole('button').map((b) => b.textContent)).toEqual(['Nuevo paquete']);
    });

    it('sin ninguno, quien no administra solo lee quién lo crea', async () => {
        mockApi({ packages: [], canManage: false });
        show(<PackagesTab services={services} onOpen={vi.fn()} />, { abilities: AGENT });
        expect(await screen.findByText(/Quien administra la agenda puede crear el primero/)).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('cada uno con su precio, lo que sale la sesión, cuántos van y por qué no se puede vender', async () => {
        mockApi({ packages: [{ ...yoga, sold: 3, in_use: 2, issue: 'account' }] });
        show(<PackagesTab services={services} onOpen={vi.fn()} />);
        expect(await screen.findByText(/10 sesiones · \$450\.000 · \$45\.000 (por|cada) sesión/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: '3 vendidos · 2 en uso' })).toBeInTheDocument();
        expect(screen.getByText(/conecta Mercado Pago o Wompi/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir a Conexiones' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=cobros');
    });

    it('se pausa desde el menú; uno vendido no ofrece borrar', async () => {
        const user = userEvent.setup();
        const { post } = mockApi({ packages: [{ ...yoga, sold: 3, in_use: 2 }] });
        show(<PackagesTab services={services} onOpen={vi.fn()} />);
        await user.click(await screen.findByRole('button', { name: 'Más opciones de 10 clases de yoga' }));
        expect(screen.queryByRole('menuitem', { name: 'Borrar' })).toBeNull();
        await user.click(screen.getByRole('menuitem', { name: 'Dejar de vender' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/packages/pkg_1/state`, { state: 'pause' });
    });

    it('un asesor vende y registra, pero no crea, edita ni archiva', async () => {
        const user = userEvent.setup();
        mockApi({ canManage: false });
        show(<PackagesTab services={services} onOpen={vi.fn()} />, { abilities: AGENT });
        expect(await screen.findByRole('button', { name: 'Vender un paquete' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Registrar una compra' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Nuevo paquete' })).toBeNull();
        expect(screen.queryByRole('button', { name: '10 clases de yoga' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Más opciones de 10 clases de yoga' }));
        expect(screen.getAllByRole('menuitem').map((i) => i.textContent)).toEqual(['Vender un paquete', 'Registrar una compra']);
    });

    it('quien solo mira no ve ningún botón', async () => {
        mockApi({ canManage: false });
        show(<PackagesTab services={services} onOpen={vi.fn()} />, { abilities: VIEWER });
        expect(await screen.findByText('10 clases de yoga')).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
    });
});

describe('el editor', () => {
    it('muestra la cuenta del servidor mientras se escribe y guarda lo que se llenó', async () => {
        const user = userEvent.setup();
        const { post } = mockApi({ packages: [] });
        show(<PackagesTab services={services} onOpen={vi.fn()} />);
        await user.click(await screen.findByRole('button', { name: 'Nuevo paquete' }));
        const sheet = within(await screen.findByRole('dialog', { name: 'Nuevo paquete' }));
        // El único servicio activo ya viene marcado y el apagado no se ofrece.
        expect(sheet.getByRole('checkbox', { name: /Clase de yoga/ })).toBeChecked();
        expect(sheet.queryByRole('checkbox', { name: /Masaje/ })).toBeNull();
        expect(sheet.getByRole('button', { name: 'Crear paquete' })).toBeDisabled();
        await user.type(sheet.getByLabelText('Nombre'), '10 clases de yoga');
        await user.type(sheet.getByLabelText('Precio del paquete (COP)'), '450000');
        expect(await sheet.findByText('Cada sesión sale a $45.000')).toBeInTheDocument();
        expect(sheet.getByText(/ahorra \$5\.000 en cada una/)).toBeInTheDocument();
        expect(post).toHaveBeenCalledWith(`${BASE}/packages/preview`, { service_ids: ['bs_1'], sessions: 10, price: '450000' });
        post.mockResolvedValue({ data: yoga });
        await user.click(sheet.getByRole('button', { name: 'Crear paquete' }));
        expect(post).toHaveBeenLastCalledWith(`${BASE}/packages`, {
            name: '10 clases de yoga', service_ids: ['bs_1'], sessions: 10, price: '450000', plus_tax: false, valid_days: 90, return_hours: 24, book_after_expiry: false, on_page: true, on_chat: true, offer_when: null,
        });
    });

    it('al editar uno vendido avisa que lo vendido no cambia, y uno que no vence no pregunta por citas después', async () => {
        const user = userEvent.setup();
        mockApi({ packages: [{ ...yoga, sold: 3, in_use: 2 }] });
        const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: yoga });
        show(<PackagesTab services={services} onOpen={vi.fn()} />);
        await user.click(await screen.findByRole('button', { name: '10 clases de yoga' }));
        const sheet = within(await screen.findByRole('dialog', { name: 'Editar paquete' }));
        expect(sheet.getByText(/Lo que ya vendiste no cambia/)).toBeInTheDocument();
        expect(sheet.getByRole('switch', { name: 'Dejar agendar citas para después de que vence' })).toBeInTheDocument();
        await user.selectOptions(sheet.getByLabelText('Vence'), 'No vence');
        expect(sheet.queryByRole('switch', { name: 'Dejar agendar citas para después de que vence' })).toBeNull();
        await user.click(sheet.getByRole('switch', { name: 'Recupera la sesión si cancela a tiempo' }));
        await user.click(sheet.getByRole('button', { name: 'Guardar' }));
        expect(patch).toHaveBeenCalledWith(`${BASE}/packages/pkg_1`, expect.objectContaining({ valid_days: null, return_hours: null, book_after_expiry: false }));
    });
});

describe('Vendidos', () => {
    const path = '/w/ws_1/agenda?pestana=paquetes&ver=vendidos';

    it('dice quién, cuánto le queda y cuándo vence, filtra y descarga con esos filtros', async () => {
        const user = userEvent.setup();
        const onOpen = vi.fn();
        const { get } = mockApi();
        show(<PackagesTab services={services} onOpen={onOpen} />, { path });
        const row = await screen.findByRole('button', { name: /Laura Ríos/ });
        expect(row).toHaveTextContent('Le quedan 6 de 10');
        expect(row).toHaveTextContent(/Vence el 21 de mar\.? de 2027|Vence el 21 mar 2027|Vence el/);
        await user.click(row);
        expect(onOpen).toHaveBeenCalledWith('pku_1');
        await user.click(screen.getByRole('button', { name: /Por vencer/ }));
        await waitFor(() => expect(get).toHaveBeenCalledWith(`${BASE}/package-purchases?state=expiring`, expect.anything()));
        expect(address()).toContain('estado=expiring');
        await user.type(screen.getByRole('searchbox'), 'laura');
        await waitFor(() => expect(get).toHaveBeenCalledWith(`${BASE}/package-purchases?state=expiring&q=laura`, expect.anything()));
        expect(await screen.findByRole('link', { name: 'Descargar' })).toHaveAttribute('href', `${BASE}/package-purchases/export?state=expiring&q=laura`);
    });

    it('trae más de a poco', async () => {
        const user = userEvent.setup();
        const { get } = mockApi({ sold: { data: [bought], next_cursor: 'sig', counts } });
        show(<PackagesTab services={services} onOpen={vi.fn()} />, { path });
        await user.click(await screen.findByRole('button', { name: 'Ver más' }));
        await waitFor(() => expect(get).toHaveBeenCalledWith(`${BASE}/package-purchases?state=active&cursor=sig`, expect.anything()));
    });

    it('quien no exporta contactos no ve la descarga', async () => {
        mockApi({ canManage: false });
        show(<PackagesTab services={services} onOpen={vi.fn()} />, { path, abilities: AGENT });
        expect(await screen.findByRole('button', { name: /Laura Ríos/ })).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Descargar' })).toBeNull();
    });

    it('sin ventas, dice por dónde empezar', async () => {
        mockApi({ sold: { data: [], next_cursor: null, counts: { ...counts, all: 0, active: 0 } } });
        show(<PackagesTab services={services} onOpen={vi.fn()} />, { path });
        expect(await screen.findByText('Todavía no has vendido paquetes')).toBeInTheDocument();
    });
});

describe('el detalle de una compra', () => {
    const open = (over: Partial<PurchaseDetail> = {}, abilities = OWNER) => {
        const mocks = mockApi({ purchase: { ...detail, ...over } });
        mocks.post.mockResolvedValue({ data: detail });
        show(<PurchasePanel id="pku_1" onClose={vi.fn()} />, { abilities });
        return mocks;
    };
    const sheet = async () => within(await screen.findByRole('dialog', { name: '10 clases de yoga' }));

    it('muestra las cifras, sus citas y la historia', async () => {
        open();
        const s = await sheet();
        expect(within(s.getByTestId('purchase-figures')).getAllByRole('definition').map((d) => d.textContent)).toEqual(['10', '4', '6']);
        expect(within(s.getByRole('region', { name: 'Sus citas' })).getAllByRole('link')[0]).toHaveAttribute('href', '/w/ws_1/agenda?fecha=2026-12-28&cita=ap_2');
        expect(s.getByText('Vino sin cita')).toBeInTheDocument();
        expect(s.getByRole('link', { name: 'Laura Ríos' })).toHaveAttribute('href', '/w/ws_1/contactos/ct_1');
    });

    it('ajusta con el motivo y las que se veían', async () => {
        const user = userEvent.setup();
        const { post } = open();
        await user.click((await sheet()).getByRole('button', { name: 'Ajustar sesiones' }));
        const ask = within(await screen.findByRole('alertdialog', { name: 'Ajustar sesiones' }));
        await user.click(ask.getByRole('radio', { name: 'Quitar' }));
        await user.clear(ask.getByLabelText('Cuántas'));
        await user.type(ask.getByLabelText('Cuántas'), '2');
        expect(ask.getByRole('button', { name: 'Guardar' })).toBeDisabled();
        await user.type(ask.getByLabelText('Por qué'), 'Vino sin cita');
        await user.click(ask.getByRole('button', { name: 'Guardar' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/package-purchases/pku_1/adjust`, { amount: -2, reason: 'Vino sin cita', expected: 6 });
    });

    it('cambia el vencimiento o lo quita', async () => {
        const user = userEvent.setup();
        const { post } = open();
        await user.click((await sheet()).getByRole('button', { name: 'Cambiar vencimiento' }));
        const ask = within(await screen.findByRole('alertdialog', { name: 'Cambiar vencimiento' }));
        expect(ask.getByLabelText('Nueva fecha')).toHaveValue('2027-03-21');
        await user.click(ask.getByRole('switch', { name: 'Que no venza' }));
        await user.type(ask.getByLabelText('Por qué'), 'Estuvo de viaje');
        await user.click(ask.getByRole('button', { name: 'Guardar' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/package-purchases/pku_1/expiry`, { until: null, reason: 'Estuvo de viaje' });
    });

    it('lo devuelve con el valor sugerido y avisa de las citas que siguen', async () => {
        const user = userEvent.setup();
        const { post } = open();
        await user.click((await sheet()).getByRole('button', { name: 'Devolver el paquete' }));
        const ask = within(await screen.findByRole('alertdialog', { name: 'Devolver el paquete' }));
        expect(ask.getByText(/Tiene 1 cita agendada con este paquete/)).toBeInTheDocument();
        expect(ask.getByText(/Lo que no usó vale \$270\.000/)).toBeInTheDocument();
        await user.click(ask.getByRole('button', { name: 'Sí, devolverlo' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/package-purchases/pku_1/refund`, { amount: '270000', reason: null });
    });

    it('si ya le devolvieron una parte, propone solo lo que falta (0.84.0)', async () => {
        const user = userEvent.setup();
        open({ refund: { suggested: '225000.00', max: '405000.00', returned: '45000.00', currency: 'COP', scheduled: 0 } });
        await user.click((await sheet()).getByRole('button', { name: 'Devolver el paquete' }));
        const ask = within(await screen.findByRole('alertdialog', { name: 'Devolver el paquete' }));
        expect(ask.getByText('Ya se le devolvieron $45.000. De lo que no usó faltan $225.000. Lo más que puedes anotar es $405.000.')).toBeInTheDocument();
    });

    it('devuelve la sesión de la cita a la que no asistió', async () => {
        const user = userEvent.setup();
        const { post } = open();
        await user.click((await sheet()).getByRole('button', { name: 'Devolver la sesión' }));
        const ask = within(await screen.findByRole('alertdialog', { name: '¿Devolver esta sesión?' }));
        await user.type(ask.getByLabelText('Por qué'), 'Avisó tarde');
        await user.click(ask.getByRole('button', { name: 'Sí, devolverla' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/appointments/ap_1/package-return`, { reason: 'Avisó tarde' });
    });

    it('un asesor lo ve completo, pero no lo cambia', async () => {
        open({ can_manage: false, refund: null }, AGENT);
        const s = await sheet();
        for (const name of ['Ajustar sesiones', 'Cambiar vencimiento', 'Devolver el paquete', 'Devolver la sesión']) expect(s.queryByRole('button', { name })).toBeNull();
        expect(s.getByRole('link', { name: 'Agendar' })).toHaveAttribute('href', '/w/ws_1/agenda?nueva=ct_1&servicio=bs_1');
    });

    it('uno sin pagar muestra su enlace y ninguna cifra; uno vencido solo cambia de fecha', async () => {
        open({ status: 'pending', link: link as never, movements: [], appointments: [], refund: null });
        const s = await sheet();
        expect(s.getByDisplayValue('https://pagos.example.com/yoga')).toBeInTheDocument();
        expect(s.queryByTestId('purchase-figures')).toBeNull();
        expect(s.queryByRole('button', { name: 'Ajustar sesiones' })).toBeNull();
        cleanup();
        vi.restoreAllMocks();
        open({ status: 'expired', available: 0, lost: 6, expires_at: '2026-12-10T04:59:59Z', expires_in_days: null });
        const e = await sheet();
        expect(e.queryByRole('button', { name: 'Ajustar sesiones' })).toBeNull();
        expect(e.getByRole('button', { name: 'Cambiar vencimiento' })).toBeInTheDocument();
        expect(e.getByText('Perdidas')).toBeInTheDocument();
    });
});

describe('vender y registrar', () => {
    const contact = { id: 'ct_1', name: 'Laura Ríos', email: null, phone: null };
    const dialogs = (mode: 'sell' | 'register', abilities = OWNER, onSold = vi.fn()) => {
        show(<SellDialogs mode={mode} open onOpenChange={vi.fn()} contact={contact} packageId={null} onSold={onSold} />, { abilities });
        return onSold;
    };

    it('crea el enlace para copiarlo', async () => {
        const user = userEvent.setup();
        const { post } = mockApi({ packages: [{ ...yoga, id: 'pkg_9', name: 'En pausa', state: 'paused' }, yoga] });
        post.mockResolvedValue({ data: { ...bought, status: 'pending' }, link });
        dialogs('sell');
        const d = within(await screen.findByRole('dialog', { name: 'Vender un paquete' }));
        expect((await d.findAllByRole('option')).map((o) => o.textContent)).toEqual(['10 clases de yoga']);
        await user.click(d.getByRole('button', { name: 'Solo crear el enlace' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/packages/pkg_1/sell`, { contact: 'ct_1' });
        expect(await d.findByDisplayValue('https://pagos.example.com/yoga')).toBeInTheDocument();
        // O se comparte, con el mensaje ya escrito (0.84.0).
        expect(decodeURIComponent(d.getByRole('link', { name: 'Compartir' }).getAttribute('href') ?? '')).toMatch(/^https:\/\/wa\.me\/\?text=10 clases de yoga: .+\. Puedes pagarlo aquí: https:\/\/pagos\.example\.com\/yoga$/);
    });

    it('lo manda por el chat y, si no hay chat, deja el enlace a la mano', async () => {
        const user = userEvent.setup();
        const { post } = mockApi();
        post.mockRejectedValue(new ApiError(422, 'no_chat', 'No tiene un chat abierto. Copia el enlace y mándaselo tú.', {}, { reason: 'no_chat', link }));
        dialogs('sell');
        const d = within(await screen.findByRole('dialog', { name: 'Vender un paquete' }));
        await user.click(await d.findByRole('button', { name: 'Mandar por el chat' }));
        expect(post).toHaveBeenCalledWith(`${BASE}/packages/pkg_1/sell`, { contact: 'ct_1', send: true, client_id: expect.stringMatching(/^[0-9a-f-]{36}$/) as string });
        expect(await d.findByDisplayValue('https://pagos.example.com/yoga')).toBeInTheDocument();
        expect(d.queryByRole('button', { name: 'Mandar por el chat' })).toBeNull();
    });

    it('con la cuenta sin conectar no deja crear el enlace y dice por qué', async () => {
        mockApi({ packages: [{ ...yoga, issue: 'account' }] });
        dialogs('sell');
        expect(await screen.findByText(/conecta Mercado Pago o Wompi/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Solo crear el enlace' })).toBeDisabled();
    });

    it('registra lo que ya se pagó; una fecha anterior marca «No contar esta venta»', async () => {
        const user = userEvent.setup();
        const { post } = mockApi();
        post.mockResolvedValue({ data: bought });
        const onSold = dialogs('register');
        const d = within(await screen.findByRole('dialog', { name: 'Registrar una compra' }));
        const skip = await d.findByRole('switch', { name: 'No contar esta venta' });
        expect(skip).not.toBeChecked();
        await user.clear(d.getByLabelText('Cuándo pagó'));
        await user.type(d.getByLabelText('Cuándo pagó'), '2026-11-10');
        expect(skip).toBeChecked();
        expect(d.getByText(/Se marcó porque es una compra de antes/)).toBeInTheDocument();
        await user.click(d.getByRole('radio', { name: 'Transferencia' }));
        await user.type(d.getByLabelText('Ya había usado'), '3');
        await user.click(d.getByRole('button', { name: 'Registrar' }));
        await waitFor(() => expect(onSold).toHaveBeenCalledWith(bought));
        expect(post).toHaveBeenCalledWith(`${BASE}/packages/pkg_1/register`, {
            contact: 'ct_1', amount: '450000', method: 'transfer', paid_on: '2026-11-10', already_used: 3, counts: false, expires_on: null, note: null, client_id: expect.any(String) as string,
        });
    });

    it('un asesor no decide si cuenta como venta, y lo que rechaza el servidor sale junto a su campo', async () => {
        const user = userEvent.setup();
        const { post } = mockApi({ canManage: false });
        post.mockRejectedValue(new ApiError(422, 'validation', 'Revisa los datos', { already_used: 'Tiene que quedarle al menos una sesión.' }, {}));
        dialogs('register', AGENT);
        const d = within(await screen.findByRole('dialog', { name: 'Registrar una compra' }));
        await user.click(await d.findByRole('button', { name: 'Registrar' }));
        expect(d.queryByRole('switch', { name: 'No contar esta venta' })).toBeNull();
        expect(post.mock.calls[0]?.[1]).not.toHaveProperty('counts');
        expect(await d.findByText('Tiene que quedarle al menos una sesión.')).toBeInTheDocument();
        expect(d.getByLabelText('Ya había usado')).toHaveAttribute('aria-invalid', 'true');
    });
});

describe('la tarjeta de una persona', () => {
    const card = (abilities = OWNER, modules: string[] | null = null) => show(<ContactPackagesCard contact={{ id: 'ct_1', name: 'Laura Ríos' }} />, { abilities, modules });

    it('no aparece si ni el negocio ni la persona tienen paquetes', async () => {
        const { get } = mockApi({ mine: [], hasPackages: false });
        card();
        await waitFor(() => expect(get).toHaveBeenCalled());
        await Promise.resolve();
        expect(screen.queryByTestId('packages-card')).toBeNull();
    });

    it('ni pregunta sin el permiso o sin la agenda en el plan', () => {
        const { get } = mockApi();
        card(['viewWorkspace', 'useInbox']);
        card(OWNER, ['inbox']);
        expect(get).not.toHaveBeenCalled();
    });

    it('muestra lo que le queda, guarda los anteriores y ofrece vender', async () => {
        const user = userEvent.setup();
        mockApi({ mine: [{ ...bought, id: 'pku_0', name: '4 masajes', status: 'used', available: 0, used: 4, total: 4 }, bought] });
        card();
        const c = within(await screen.findByTestId('packages-card'));
        const line = c.getByRole('button', { name: /10 clases de yoga/ });
        expect(line).toHaveTextContent('Le quedan 6 de 10');
        expect(line).toHaveClass('igr:min-h-11');
        expect(c.queryByText('4 masajes')).toBeNull();
        await user.click(c.getByRole('button', { name: 'Ver 1 anterior' }));
        expect(c.getByText('4 masajes')).toBeInTheDocument();
        await user.click(c.getByRole('button', { name: 'Vender un paquete' }));
        expect(await screen.findByRole('dialog', { name: 'Vender un paquete' })).toBeInTheDocument();
    });

    it('abre la compra ahí mismo; quien solo mira no vende', async () => {
        const user = userEvent.setup();
        mockApi();
        card(VIEWER);
        const c = within(await screen.findByTestId('packages-card'));
        expect(c.queryByRole('button', { name: 'Vender un paquete' })).toBeNull();
        await user.click(c.getByRole('button', { name: /10 clases de yoga/ }));
        expect(await screen.findByRole('dialog', { name: '10 clases de yoga' })).toBeInTheDocument();
    });
});
