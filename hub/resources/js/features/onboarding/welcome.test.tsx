import { cleanup, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { open, workspace } from '@/features/any-web/testing';
import { loadTexts } from '@/lib/i18n';

/* La primera pantalla (0.95.0): a una tienda cuyos pedidos no llegan aquí no se le habla de carritos ni de puntos. */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { WelcomeContent } = await import('./WelcomePage');

beforeEach(async () => {
    await loadTexts(['onboarding']);
    Object.values(api).forEach((fn) => fn.mockReset().mockReturnValue(new Promise(() => {})));
});
afterEach(cleanup);

const store = (capabilities: Workspace['capabilities']): Workspace => ({ ...workspace(), business_type: 'store', capabilities });

it('con la tienda en Shopify cuenta lo que sí va a pasar', () => {
    open('/', <WelcomeContent base="/w/ws_1" />, store({ store: true, services: null, can: ['widgets', 'visits', 'product_feed'], orders: false }));
    expect(screen.getByRole('heading', { level: 1 })).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/carrito|puntos|stock/);
});

it('sin una web todavía, o con WooCommerce, lo de siempre', () => {
    open('/', <WelcomeContent base="/w/ws_1" />, store({ store: true, services: null, can: null, orders: null }));
    expect(document.body.textContent).toMatch(/qué dejó en el carrito/);
});
