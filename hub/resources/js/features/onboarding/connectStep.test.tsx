import { cleanup, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Site, Workspace } from '@/api/types';
import { look, open, site, webLine, workspace, working } from '@/features/any-web/testing';
import { loadTexts } from '@/lib/i18n';
import type { Onboarding } from './types';

/*
 * «Tu web» en la bienvenida (0.95.0): el mismo recorrido de Conexiones, para una tienda en Shopify o un consultorio en Wix. Quien no tiene una web
 * se lleva su página de contacto, y con la línea de código no se promete un historial que no va a llegar.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { ConnectStep } = await import('./steps/ConnectStep');

const step = (extra: Partial<Extract<Onboarding['steps'][number], { key: 'connect' }>> = {}): Onboarding =>
    ({
        business_type: null,
        current_step: 'connect',
        steps: [
            { key: 'business', done: true },
            { key: 'connect', done: false, site_id: null, pending: false, history: { done: false, status: null, progress: null, site_id: null }, learned: null, ...extra },
            { key: 'done', done: false },
        ],
    }) as unknown as Onboarding;

function show(state: Onboarding, sites: Partial<Site>[] = [], ws: Workspace = workspace()) {
    api.get.mockImplementation((url: string) =>
        url.endsWith('/sites')
            ? Promise.resolve({ sites })
            : url.includes('/sites/')
              ? Promise.resolve({ site: sites[0], reconciliation: null, rejections: [], events_24h: [] })
              : url.includes('/landing-pages')
                ? Promise.resolve({ data: [] })
                : new Promise(() => {}),
    );
    const onNext = vi.fn();
    open('/', <ConnectStep state={state} base="/w/ws_1" onBack={vi.fn()} onNext={onNext} busy={false} />, ws);
    return onNext;
}

beforeEach(async () => {
    await loadTexts(['onboarding', 'any-web', 'connect', 'connections', 'sites', 'allow-visits']);
    Object.values(api).forEach((fn) => fn.mockReset());
});
afterEach(cleanup);

it('empieza por la dirección, y en una tienda de Shopify dice qué va a funcionar', async () => {
    api.post.mockResolvedValue({ web: look() });
    show(step());
    expect(screen.getByRole('heading', { level: 1, name: 'Conecta tu tienda' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Lo hago después' })).toBeInTheDocument();
    await userEvent.type(await screen.findByRole('textbox', { name: 'Dirección de tu web' }), 'mitienda.com');
    await userEvent.click(within(screen.getByRole('region', { name: 'Conecta tu tienda' })).getByRole('button', { name: 'Continuar' }));
    expect(await screen.findByRole('heading', { level: 2, name: 'Tu tienda está en Shopify' })).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/WordPress/);
});

it('quien no tiene una web crea su página de contacto y sigue; y puede volver', async () => {
    const onNext = show(step(), [], workspace({ business_type: 'services' }));
    expect(screen.getByRole('heading', { level: 1, name: 'Conecta tu web' })).toBeInTheDocument();
    await userEvent.click(await screen.findByRole('button', { name: 'No tengo una web' }));
    expect(screen.getByText('Tu página de contacto, lista en un clic')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
    expect(onNext).toHaveBeenCalledOnce();
    await userEvent.click(screen.getByRole('button', { name: 'Sí tengo una web' }));
    expect(screen.getByRole('textbox', { name: 'Dirección de tu web' })).toBeInTheDocument();
});

it('una a medias se abre en sus pasos', async () => {
    show(step({ site_id: 'st_1', pending: true }), [site({ platform: 'wix', web: webLine() })]);
    expect(await screen.findByRole('heading', { level: 2, name: 'Pon este código en mitienda.com' })).toBeInTheDocument();
    expect(screen.queryByText(/termina en el plugin/)).toBeNull();
});

it('conectada con el código no promete el historial de pedidos; con el plugin sí', async () => {
    show(step({ done: true, site_id: 'st_1' }), [working()]);
    expect(await screen.findByText('¡Tu tienda está conectada!')).toBeInTheDocument();
    expect(screen.getByText('Ahí ya puedes encender el chat con tu agente y poner tus formularios.')).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/historial|carritos/);
    cleanup();
    show(step({ done: true, site_id: 'st_1' }), [working({ install: 'plugin', platform: 'woocommerce' })]);
    expect(await screen.findByText('Traemos tu historial de pedidos y clientes, sin enviar ningún mensaje.')).toBeInTheDocument();
});

it('quien no puede conectar la web sabe a quién pedírselo', async () => {
    show(step(), [], workspace({ abilities: ['manageInbox'] as never }));
    expect(await screen.findByText('Pídele a quien administra el negocio que conecte la web.')).toBeInTheDocument();
    expect(screen.queryByRole('textbox')).toBeNull();
});
