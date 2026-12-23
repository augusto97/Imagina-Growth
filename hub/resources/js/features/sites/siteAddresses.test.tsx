import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { SiteAddress, SiteDetail } from '@/api/types';
import { loadTexts } from '@/lib/i18n';
import { SiteHealthPanel } from './SiteHealth';

/*
 * Una copia de prueba o un cambio de dirección (0.84.0, S36 y S37): la pregunta en el detalle del sitio, la respuesta que se
 * puede cambiar y qué pasa con las ventas del sitio que se quita.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { SiteAddressQuestion, SiteAddressList, SiteMovedCard } = await import('./SiteAddresses');
const { RemoveSiteButton } = await import('./RemoveSite');
const { RemovedSites } = await import('./RemovedSites');

const address = (extra: Partial<SiteAddress> = {}): SiteAddress => ({
    id: 'sad_1',
    address: 'staging.tienda.co',
    url: 'https://staging.tienda.co',
    status: 'pending',
    first_seen_at: '2026-12-20T10:00:00Z',
    last_seen_at: '2026-12-23T10:00:00Z',
    former_at: null,
    decided_at: null,
    held_events: 128,
    held_days: 30,
    moves_alone: false,
    suggestion: 'copy',
    reason: 'test_address',
    ...extra,
});
const site = (addresses: SiteAddress[], extra: Partial<SiteDetail> = {}) =>
    ({ id: 'st_1', host: 'tienda.co', url: 'https://tienda.co', name: 'Pinturas La 14', status: 'connected', platform: 'woocommerce', addresses, ...extra }) as unknown as SiteDetail;

function show(ui: ReactNode) {
    return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{ui}</QueryClientProvider>);
}

beforeEach(async () => {
    await loadTexts(['sites']);
    Object.values(api).forEach((fn) => fn.mockReset());
});
afterEach(cleanup);

it('otra dirección con las claves del sitio: pregunta qué es, dice lo más probable y espera la respuesta', async () => {
    api.put.mockResolvedValue({ site: site([]) });
    show(<SiteAddressQuestion workspaceId="ws_1" site={site([address()])} canManage />);
    const card = screen.getByRole('region', { name: '¿Qué es staging.tienda.co?' });
    expect(card).toHaveTextContent('128 datos');
    expect(card).toHaveTextContent('30 días');
    const options = within(card).getAllByRole('radio');
    expect(options).toHaveLength(3);
    expect(options.every((o) => !(o as HTMLInputElement).checked)).toBe(true);
    const copy = within(card).getByRole('radio', { name: /Es una copia de prueba/ });
    expect(copy.closest('label')).toHaveTextContent('Lo más probable');
    const save = within(card).getByRole('button', { name: 'Guardar respuesta' });
    expect(save).toBeDisabled();

    fireEvent.click(within(card).getByRole('radio', { name: /Cambié de dirección/ }));
    fireEvent.click(save);
    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1/addresses/sad_1', { answer: 'moved' }));
});

it('quien no administra los sitios ve qué pasa y a quién pedirle la respuesta', () => {
    show(<SiteAddressQuestion workspaceId="ws_1" site={site([address()])} canManage={false} />);
    expect(screen.queryByRole('radio')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Guardar respuesta' })).toBeNull();
    expect(screen.getByRole('region')).toHaveTextContent('Pídele al dueño o a un administrador');
});

it('sin direcciones por responder no hay pregunta, y la salud no repite lo que ya se pregunta', () => {
    const { container } = show(<SiteAddressQuestion workspaceId="ws_1" site={site([address({ status: 'copy' })])} canManage />);
    expect(container).toBeEmptyDOMElement();
    cleanup();
    const troubled = site([address()], { health_status: { state: 'lagging', checked_at: '2026-12-23T10:00:00Z', causes: [{ key: 'address_pending', severity: 'warning', params: { address: 'staging.tienda.co' } }] } });
    show(<SiteHealthPanel site={troubled} asked />);
    expect(screen.queryByRole('region', { name: 'Salud del sitio' })).toBeNull();
    cleanup();
    show(<SiteHealthPanel site={troubled} />);
    expect(screen.getByRole('region', { name: 'Salud del sitio' })).toHaveTextContent('Llegan datos desde otra dirección: staging.tienda.co');
});

it('las direcciones ya respondidas se ven y la respuesta se puede cambiar', async () => {
    api.put.mockResolvedValue({ site: site([]) });
    show(<SiteAddressList workspaceId="ws_1" site={site([address({ status: 'copy', decided_at: '2026-12-21T10:00:00Z', suggestion: null, reason: null })])} canManage locale="es-CO" />);
    const list = screen.getByRole('list');
    expect(list).toHaveTextContent('tienda.co');
    expect(list).toHaveTextContent('Copia de prueba');
    fireEvent.click(within(list).getByRole('button', { name: 'Cambiar qué es staging.tienda.co' }));
    const dialog = await screen.findByRole('dialog', { name: '¿Qué es staging.tienda.co?' });
    expect(within(dialog).getByRole('radio', { name: /Es una copia de prueba/ })).toBeChecked();
    fireEvent.click(within(dialog).getByRole('radio', { name: /Las dos son mi sitio/ }));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar respuesta' }));
    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1/addresses/sad_1', { answer: 'both' }));
});

it('eliminar un sitio con ventas repetidas pregunta qué hacer con ellas y recomienda no contarlas dos veces', async () => {
    api.get.mockResolvedValue({ sales: { orders: 320, repeated: 312, repeated_in: 'nueva.co', excluded: null, excluded_orders: 0 } });
    api.delete.mockResolvedValue({ ok: true });
    const onRemoved = vi.fn();
    show(<RemoveSiteButton workspaceId="ws_1" site={site([])} onRemoved={onRemoved} />);
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar sitio' }));
    const dialog = await screen.findByRole('dialog', { name: '¿Eliminar tienda.co?' });
    const repeated = await within(dialog).findByRole('radio', { name: /Que no cuenten las repetidas/ });
    expect(repeated).toBeChecked();
    expect(repeated.closest('label')).toHaveTextContent('312 de sus 320 pedidos también están en nueva.co');
    fireEvent.click(within(dialog).getByRole('button', { name: 'Eliminar sitio' }));
    await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1?sales=repeated'));
    await waitFor(() => expect(onRemoved).toHaveBeenCalled());
});

it('sin ventas repetidas se quedan contando, y sin pedidos no hay nada que preguntar', async () => {
    api.get.mockResolvedValue({ sales: { orders: 40, repeated: 0, repeated_in: null, excluded: null, excluded_orders: 0 } });
    api.delete.mockResolvedValue({ ok: true });
    show(<RemoveSiteButton workspaceId="ws_1" site={site([])} />);
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar sitio' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByRole('radio', { name: /Que sigan contando/ })).toBeChecked();
    expect(within(dialog).queryByRole('radio', { name: /repetidas/ })).toBeNull();
    fireEvent.click(within(dialog).getByRole('radio', { name: /Que no cuente ninguna/ }));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Eliminar sitio' }));
    await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1?sales=all'));
    cleanup();

    api.get.mockResolvedValue({ sales: { orders: 0, repeated: 0, repeated_in: null, excluded: null, excluded_orders: 0 } });
    show(<RemoveSiteButton workspaceId="ws_1" site={site([])} />);
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar sitio' }));
    const empty = await screen.findByRole('dialog');
    await waitFor(() => expect(within(empty).getByRole('button', { name: 'Eliminar sitio' })).toBeEnabled());
    expect(within(empty).queryByRole('radio')).toBeNull();
    fireEvent.click(within(empty).getByRole('button', { name: 'Eliminar sitio' }));
    await waitFor(() => expect(api.delete).toHaveBeenLastCalledWith('/api/w/ws_1/sites/st_1?sales=keep'));
});

it('los sitios que se quitaron dicen si sus ventas cuentan y se puede corregir', async () => {
    api.get.mockResolvedValue({
        sites: [{ id: 'st_9', host: 'vieja.co', name: 'Tienda vieja', removed_at: '2026-12-03T10:00:00Z', sales: { orders: 320, repeated: 312, repeated_in: 'nueva.co', excluded: null, excluded_orders: 0 } }],
    });
    api.put.mockResolvedValue({ sales: { orders: 320, repeated: 312, repeated_in: 'nueva.co', excluded: 'repeated', excluded_orders: 312 } });
    show(<RemovedSites workspaceId="ws_1" locale="es-CO" />);
    const list = await screen.findByRole('list', { name: 'Sitios que quitaste' });
    expect(list).toHaveTextContent('vieja.co');
    expect(list).toHaveTextContent('312 de sus 320 pedidos están repetidos en nueva.co');
    fireEvent.click(within(list).getByRole('button', { name: 'Cambiar qué pasa con las ventas de vieja.co' }));
    const dialog = await screen.findByRole('dialog', { name: 'Ventas de vieja.co' });
    expect(within(dialog).getByRole('radio', { name: /Que sigan contando/ })).toBeChecked();
    fireEvent.click(within(dialog).getByRole('radio', { name: /Que no cuenten las repetidas/ }));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Guardar cambios' }));
    await waitFor(() => expect(api.put).toHaveBeenCalledWith('/api/w/ws_1/sites/st_9/sales', { sales: 'repeated' }));
});

const moved = { id: 'sad_9', address: 'nuevatienda.co', from: 'tienda.co', reason: 'redirect' as const, at: '2026-12-23T15:00:00Z' };

it('dice qué pasa si nadie responde, solo cuando podría cambiarse sola', () => {
    show(<SiteAddressQuestion workspaceId="ws_1" site={site([address({ address: 'nuevatienda.co', moves_alone: true })])} canManage />);
    expect(screen.getByRole('region')).toHaveTextContent('desde tienda.co no llega nada en un día, seguimos en la nueva y te avisamos');
    cleanup();
    show(<SiteAddressQuestion workspaceId="ws_1" site={site([address()])} canManage />);
    expect(screen.getByRole('region')).not.toHaveTextContent('seguimos en la nueva');
});

it('el cambio que se hizo solo dice qué pasó y por qué, y se confirma con un clic', async () => {
    api.put.mockResolvedValue({ site: site([]) });
    show(<SiteMovedCard workspaceId="ws_1" site={site([], { host: 'nuevatienda.co', moved })} canManage />);
    const card = screen.getByRole('region', { name: 'Tu sitio ahora está en nuevatienda.co' });
    expect(card).toHaveTextContent('Quien abre tienda.co llega a la dirección nueva.');
    expect(card).toHaveTextContent(/desde el 23 (de )?dic/);
    fireEvent.click(within(card).getByRole('button', { name: 'Sí, me cambié' }));
    await waitFor(() => expect(api.put).toHaveBeenCalledWith(expect.stringContaining('/sites/st_1/addresses/sad_9'), { answer: 'moved' }));
});

it('si era una copia, explica qué hace antes de volver', async () => {
    api.put.mockResolvedValue({ site: site([]) });
    show(<SiteMovedCard workspaceId="ws_1" site={site([], { host: 'nuevatienda.co', moved })} canManage />);
    fireEvent.click(screen.getByRole('button', { name: 'No, era una copia de prueba' }));
    const dialog = await screen.findByRole('dialog', { name: '¿Volver a tienda.co?' });
    expect(dialog).toHaveTextContent('le pedimos otra vez a tienda.co sus pedidos y productos');
    expect(api.put).not.toHaveBeenCalled();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Volver a tienda.co' }));
    await waitFor(() => expect(api.put).toHaveBeenCalledWith(expect.stringContaining('/addresses/sad_9'), { answer: 'copy' }));
});

it('quien no administra los sitios solo lo ve', () => {
    show(<SiteMovedCard workspaceId="ws_1" site={site([], { host: 'nuevatienda.co', moved })} canManage={false} />);
    expect(screen.getByRole('region')).toHaveTextContent('Tu sitio ahora está en nuevatienda.co');
    expect(screen.queryByRole('button')).toBeNull();
});
