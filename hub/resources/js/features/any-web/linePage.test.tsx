import { cleanup, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { SiteDetail } from '@/api/types';
import { loadTexts } from '@/lib/i18n';
import { open, SEEN, site, webLine, workspace, working } from './testing';

/*
 * La página de una web con la línea de código (0.95.0): cómo está y qué hacer, sin hablar de plugins, importaciones ni claves.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { SiteDetailPage } = await import('@/features/sites/SiteDetailPage');

const SITE = '/api/w/ws_1/sites/st_1';
let saved: SiteDetail;

async function show(data: SiteDetail, { chat = 'active', abilities }: { chat?: string; abilities?: string[] } = {}) {
    saved = data;
    api.get.mockImplementation((url: string) =>
        url === SITE
            ? Promise.resolve({ site: saved, reconciliation: null, rejections: [], events_24h: [] })
            : url.endsWith('/strategies')
              ? Promise.resolve({ data: [{ key: 'web_chat', status: chat, requires: [], missing: [], abilities: [] }] })
              : url.endsWith('/administrators')
                ? Promise.resolve({ administrators: [] })
                : new Promise(() => {}),
    );
    const router = open('/w/:workspaceId/sitios/:siteId', <SiteDetailPage />, workspace(abilities ? ({ abilities } as never) : {}), '/w/ws_1/sitios/st_1');
    await screen.findByRole('heading', { level: 1, name: data.name ?? '' });
    return router;
}

beforeEach(async () => {
    await loadTexts(['any-web', 'sites', 'connect', 'connections', 'allow-visits']);
    Object.values(api).forEach((fn) => fn.mockReset());
});
afterEach(cleanup);

it('funcionando: lo dice una vez, con la última visita, y nada del plugin', async () => {
    await show(working());
    expect(screen.getAllByText('Funciona')).toHaveLength(1);
    expect(screen.getByRole('heading', { name: /^La última visita fue/ })).toBeInTheDocument();
    expect(screen.queryByRole('tab')).toBeNull();
    const page = document.body.textContent;
    expect(page).not.toMatch(/plugin|WP-Cron|importaci|historial de pedidos|clave|WooCommerce/i);
    // Los pasos siguen a la mano, plegados.
    expect(screen.getByTestId('web-code')).not.toBeVisible();
    await userEvent.click(screen.getByText('Ver el código y los pasos'));
    expect(screen.getByTestId('web-code')).toBeVisible();
    expect(screen.getAllByRole('button', { name: 'Comprobar otra vez' })).toHaveLength(1);
    expect(screen.queryByText('Lo que sigue')).toBeNull();
});

it('con el chat apagado ofrece encenderlo', async () => {
    await show(working(), { chat: 'available' });
    expect(await screen.findByText('Lo que sigue')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Encender el chat' })).toBeInTheDocument();
});

it('falta pegarlo: los pasos, abiertos', async () => {
    await show(site());
    expect(screen.getByText('Falta pegar el código')).toBeInTheDocument();
    expect(screen.getByTestId('web-code')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Ya lo pegué' })).toBeInTheDocument();
});

it('ya no está: por qué suele pasar en su plataforma y los pasos', async () => {
    await show(site({ status: 'connected', health_status: { state: 'no_data', causes: [{ key: 'line_gone', severity: 'error', params: {} }], checked_at: '' }, web: webLine({ line: { state: 'gone' } }) }));
    expect(screen.getByRole('heading', { name: 'El código ya no está en tu web' })).toBeInTheDocument();
    expect(screen.getByText(/Suele pasar al cambiar de tema en Shopify/)).toBeInTheDocument();
    expect(screen.getByTestId('web-code')).toBeInTheDocument();
});

it('una regla de seguridad la detiene: qué copiar y comprobar otra vez', async () => {
    const check = { result: 'csp' as const, says: { tone: 'warning' as const, title: 'Tu web bloquea el chat', text: 'Mándale esto a quien la maneja.', copy: [{ label: 'script-src', value: 'https://growth.test' }] } };
    await show(site({ status: 'connected', health_status: { state: 'no_data', causes: [{ key: 'line_blocked', severity: 'error', params: {} }], checked_at: '' }, web: webLine({ line: { state: 'blocked', check } }) }));
    expect(screen.getByText('No deja cargar el chat')).toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: 'script-src' })).toHaveValue('https://growth.test');
    expect(screen.getByRole('button', { name: 'Comprobar otra vez' })).toBeInTheDocument();
});

it('desconectada: se vuelve a conectar con un botón y se mira sola por si el código sigue puesto', async () => {
    await show(site({ status: 'disconnected', web: webLine({ line: { state: 'off' } }) }));
    api.post.mockImplementation((url: string) => {
        saved = url.endsWith('/check') ? working() : site();
        return Promise.resolve(url.endsWith('/check') ? { check: null, site: saved } : { site: saved, what: 'restored' });
    });
    await userEvent.click(screen.getByRole('button', { name: 'Volver a conectar' }));
    expect(api.post).toHaveBeenNthCalledWith(1, '/api/w/ws_1/sites/web', { address: 'https://mitienda.com', platform: 'shopify' });
    expect(await screen.findByText('¡Tu web ya está conectada!')).toBeInTheDocument();
    expect(api.post).toHaveBeenLastCalledWith(`${SITE}/web/check`);
});

it('pregunta por la dirección desde donde la abrieron, una a la vez, y se contesta ahí', async () => {
    const pending = (id: string, address: string) => ({ id, address, status: 'pending' as const, first_seen_at: null, last_seen_at: null });
    const web = (rows: ReturnType<typeof pending>[]) => working({ web: webLine({ addresses: rows, line: SEEN }) });
    await show(web([pending('wa_1', 'mitienda.mx'), pending('wa_2', 'otra.com')]));
    expect(screen.getByText('Alguien abrió tu web desde mitienda.mx. ¿Es tuya?')).toBeInTheDocument();
    expect(screen.queryByText(/otra\.com/)).toBeNull();
    api.put.mockImplementation(() => {
        saved = web([pending('wa_2', 'otra.com')]);
        return Promise.resolve({ site: saved });
    });
    await userEvent.click(screen.getByRole('button', { name: 'Sí, es otra dirección mía' }));
    expect(api.put).toHaveBeenCalledWith(`${SITE}/web/addresses/wa_1`, { answer: 'yes' });
    expect(await screen.findByText('Alguien abrió tu web desde otra.com. ¿Es tuya?')).toBeInTheDocument();
});

it('suma otra dirección, dice por qué no se puede y quitar una se deshace', async () => {
    const row = { id: 'wa_1', address: 'mitienda.mx', status: 'allowed' as const, first_seen_at: '2026-12-01T10:00:00Z', last_seen_at: null };
    const web = (rows: (typeof row)[]) => working({ web: webLine({ addresses: rows, line: SEEN }) });
    await show(web([]));
    await userEvent.click(screen.getByRole('button', { name: 'Sumar otra dirección' }));
    const field = screen.getByRole('textbox', { name: 'Otra dirección de esta web' });
    await waitFor(() => expect(field).toHaveFocus());
    api.post.mockImplementation(() => {
        saved = web([row]);
        return Promise.resolve({ site: saved });
    });
    await userEvent.type(field, 'mitienda.mx');
    await userEvent.click(screen.getByRole('button', { name: 'Sumar' }));
    expect(api.post).toHaveBeenCalledWith(`${SITE}/web/addresses`, { address: 'mitienda.mx' });
    expect(await screen.findByText(/^Desde el 1 .*dic/)).toBeInTheDocument();
    api.delete.mockImplementation(() => {
        saved = web([]);
        return Promise.resolve({ site: saved });
    });
    await userEvent.click(screen.getByRole('button', { name: 'Opciones de mitienda.mx' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Quitar' }));
    await waitFor(() => expect(screen.queryByText(/^Desde el 1 .*dic/)).toBeNull());
    expect(api.delete).toHaveBeenCalledWith(`${SITE}/web/addresses/wa_1`);
});

it('se puede cambiar con qué está hecha', async () => {
    await show(working());
    api.put.mockImplementation(() => {
        saved = { ...working(), platform: 'wix' };
        return Promise.resolve({ site: saved });
    });
    await userEvent.click(screen.getByRole('button', { name: /Con qué está hecha/ }));
    await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Wix' }));
    expect(api.put).toHaveBeenCalledWith(`${SITE}/web`, { platform: 'wix' });
});

it('en un WordPress con el código, el paso al plugin está a la mano', async () => {
    await show(working({ platform: 'wordpress' }));
    await userEvent.click(screen.getByRole('button', { name: 'Pasar al plugin' }));
    expect(await screen.findByRole('dialog', { name: 'Pasar al plugin' })).toHaveTextContent('Es la misma web, con todo su historial');
});

it('al quitarla pide borrar también el código de la web', async () => {
    await show(working());
    await userEvent.click(screen.getByRole('button', { name: 'Acciones' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Quitar esta web' }));
    expect(await screen.findByRole('dialog')).toHaveTextContent('Borra también el código de tu web.');
});

it('quien no conecta la web la ve, sin botones, y sabe a quién pedírselo', async () => {
    await show(site(), { abilities: ['viewAnalytics'] });
    expect(screen.queryByTestId('web-code')).toBeNull();
    expect(screen.queryByRole('button', { name: /Acciones|Sumar otra dirección|Ya lo pegué/ })).toBeNull();
    expect(screen.getByRole('heading', { name: 'Falta pegar el código en tu web' })).toBeInTheDocument();
    expect(screen.getByText('Pídele a quien administra el negocio que conecte la web.')).toBeInTheDocument();
});
