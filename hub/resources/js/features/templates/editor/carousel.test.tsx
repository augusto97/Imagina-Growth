import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import type { EmailCatalog } from '../api';
import { type BlockContext, EMAIL_BLOCKS, blocksFor } from './blocks';
import { CAROUSEL_BLOCK_ID, CAROUSEL_LIMIT, canPlaceCarousel, carouselContent, carouselList, catalogParam, categoryId, escapeText, sourceCount } from './carousel';
import { CarouselSourceDialog } from './CarouselSourceDialog';
import { liquidChip, normalizeMjml, wrapLiquid } from './liquid';

/*
 * Carrusel de productos del correo (modulos.md M08, 0.34.0, revisión de módulos M13): el bloque es Liquid que el hub
 * llena con el catálogo al enviar; al soltarlo se elige de dónde salen los productos. Textos reales de es-CO.
 */

const t = (key: string, opts?: Record<string, unknown>): string => (opts ? i18n.t(key, opts) : i18n.t(key));
const ctx: BlockContext = { brand: '#4f46e5', onBrand: '#ffffff', origin: 'https://growth.test', t };

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la lista del carrusel', () => {
    it('cada fuente es una lista de Liquid del hub', () => {
        expect(carouselList({ source: 'novedades' })).toBe('catalogo.novedades');
        expect(carouselList({ source: 'en_oferta' })).toBe('catalogo.en_oferta');
        expect(carouselList({ source: 'mas_vendidos' })).toBe('recomendaciones.mas_vendidos');
        expect(carouselList({ source: 'para_ti' })).toBe('recomendaciones.para_ti');
        expect(carouselList({ source: 'categoria', category: '42' })).toBe('catalogo.categoria_42');
        expect(catalogParam({ source: 'categoria', category: 'abc9' })).toBe('categoria_abc9');
        expect(catalogParam({ source: 'en_oferta' })).toBe('en_oferta');
    });

    it('una categoría necesita un ID de letras y números: nada que rompa el Liquid', () => {
        expect(categoryId(' 15 ')).toBe('15');
        expect(categoryId('15 %}{{ contacto.email }}')).toBeNull();
        expect(categoryId('')).toBeNull();
        expect(categoryId('x'.repeat(41))).toBeNull();
        expect(carouselList({ source: 'categoria' })).toBeNull();
        expect(canPlaceCarousel({ source: 'categoria', category: null })).toBe(false);
        expect(canPlaceCarousel({ source: 'categoria', category: '7' })).toBe(true);
        expect(canPlaceCarousel({ source: 'novedades' })).toBe(true);
    });

    it('cuenta lo que tiene hoy cada lista (sin tienda, nada)', () => {
        const catalog: EmailCatalog = {
            available: true,
            lists: { novedades: 12, en_oferta: 3 },
            categories: [{ id: '5', name: 'Pinturas', count: 9 }],
            list: 'novedades',
            products: [],
        };
        expect(sourceCount(catalog, 'novedades')).toBe(12);
        expect(sourceCount(catalog, 'en_oferta')).toBe(3);
        expect(sourceCount(catalog, 'categoria')).toBe(1);
        expect(sourceCount(catalog, 'mas_vendidos')).toBeNull();
        expect(sourceCount({ ...catalog, available: false }, 'novedades')).toBeNull();
        expect(sourceCount(undefined, 'novedades')).toBeNull();
    });
});

describe('el bloque', () => {
    it('es de «Tu tienda» y solo se ofrece a negocios con tienda', () => {
        const block = EMAIL_BLOCKS.find((b) => b.id === CAROUSEL_BLOCK_ID);
        expect(block?.category).toBe('store');
        expect(blocksFor({ store: true, services: false }).some((b) => b.id === CAROUSEL_BLOCK_ID)).toBe(true);
        expect(blocksFor({ store: false, services: true }).some((b) => b.id === CAROUSEL_BLOCK_ID)).toBe(false);
        expect(i18n.t(`templates.blocks.items.${CAROUSEL_BLOCK_ID}`)).toBe('Carrusel de productos');
        // Sin elegir, las novedades.
        expect(block?.content(ctx)).toBe(carouselContent(ctx));
        expect(carouselContent(ctx)).toContain(`{% for p in catalogo.novedades limit: ${CAROUSEL_LIMIT} %}`);
    });

    it('el bucle va dentro de un <div> que se desliza, con el precio de oferta y el normal tachado', () => {
        const mjml = carouselContent(ctx, { source: 'en_oferta' });
        expect(mjml).toMatch(/<div style="overflow-x:auto[^"]*white-space:nowrap[^"]*">\{% for p in catalogo\.en_oferta limit: 8 %\}/);
        expect(mjml).toContain('{% endfor %}</div>');
        expect(mjml).toContain('{% if p.en_oferta %}<s style="color:#6b7280">{{ p.precio_normal | moneda }}</s> {% endif %}');
        expect(mjml).toContain('{{ p.precio | moneda }}');
        expect(mjml).toContain('<img src="{{ p.imagen }}"');
        expect(mjml).toContain('href="{{ tienda.url }}"');
        expect(mjml).toContain('background-color="#4f46e5"');
        // Nunca entre etiquetas de tabla: el parser del navegador lo sacaría.
        expect(mjml).not.toMatch(/<(table|tr|td)\b/);
        expect(mjml).toContain('>En oferta</mj-text>');
        expect(mjml).toContain('Desliza para ver más');
        expect(mjml).toContain('Ver toda la tienda');
    });

    it('con una categoría lleva su nombre de título, sin Liquid ni etiquetas', () => {
        const mjml = carouselContent(ctx, { source: 'categoria', category: '15' }, 'Baños & <cocinas> {{ contacto.email }}');
        expect(mjml).toContain('{% for p in catalogo.categoria_15 limit: 8 %}');
        expect(mjml).toContain('>Baños &amp; &lt;cocinas&gt;  contacto.email </mj-text>');
        expect(mjml).not.toContain('{{ contacto.email }}');
        expect(escapeText('{% if x %}')).toBe('% if x %');
        // Una categoría sin ID no se pone: quedan las novedades.
        expect(carouselContent(ctx, { source: 'categoria', category: '' })).toContain('catalogo.novedades');
    });

    it('en el lienzo se lee en palabras', () => {
        const canvas = wrapLiquid(normalizeMjml(carouselContent(ctx, { source: 'categoria', category: '15' })));
        expect(canvas).not.toContain('>{% for');
        expect(liquidChip('{% for p in catalogo.novedades limit: 8 %}', t).label).toBe('Por cada novedad de la tienda (hasta 8)');
        expect(liquidChip('{% for p in catalogo.en_oferta limit: 8 %}', t).label).toBe('Por cada producto en oferta (hasta 8)');
        expect(liquidChip('{% for p in catalogo.categoria_15 limit: 8 %}', t).label).toBe('Por cada producto de la categoría (hasta 8)');
        expect(liquidChip('{% if p.en_oferta %}', t).label).toBe('Si hay precio rebajado');
        expect(liquidChip('{{ p.precio_normal | moneda }}', t)).toEqual({ kind: 'var', label: 'Precio normal' });
    });
});

const workspace = { id: 'ws_1', name: 'Ferretería El Tornillo', currency: 'COP', locale: 'es-CO', abilities: ['viewDashboards'], capabilities: { store: true, services: false } } as unknown as Workspace;

function mount(catalog: (list: string) => EmailCatalog, onPick = vi.fn()) {
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        const list = new URL(url, 'https://x.test').searchParams.get('list') ?? 'novedades';
        return Promise.resolve(catalog(list));
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1', name: 'Dueño', email: 'd@t.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [workspace], require_two_factor: false } }}>
                <CarouselSourceDialog open onOpenChange={() => undefined} onPick={onPick} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { get, onPick };
}

const store = (list: string): EmailCatalog => ({
    available: true,
    lists: { novedades: 2, en_oferta: 1 },
    categories: [
        { id: '7', name: 'Pinturas', count: 5 },
        { id: '9', name: 'Herramientas', count: 2 },
    ],
    list,
    products:
        list === 'en_oferta'
            ? [{ id: 'p3', name: 'Rodillo profesional', image: null, url: 'https://t.co/r', price: '25000', regular_price: '30000', on_sale: true, currency: 'COP' }]
            : [
                  { id: 'p1', name: 'Pintura Azul Cielo', image: 'https://t.co/a.jpg', url: 'https://t.co/a', price: '89900', regular_price: '89900', on_sale: false, currency: 'COP' },
                  { id: 'p2', name: 'Brocha 3"', image: null, url: 'https://t.co/b', price: '12000', regular_price: null, on_sale: false, currency: 'COP' },
              ],
});

describe('el diálogo al soltar el carrusel', () => {
    it('muestra cuántos hay hoy y los productos de la lista elegida', async () => {
        const { get } = mount(store);
        const sample = await screen.findByTestId('carousel-sample');
        expect(within(sample).getByText('Pintura Azul Cielo')).toBeTruthy();
        expect(screen.getByText(/Hoy: 2 productos\./)).toBeTruthy();
        expect(screen.getByText(/2 categorías con productos\./)).toBeTruthy();
        fireEvent.click(screen.getByLabelText(/En oferta/));
        await waitFor(() => expect(within(screen.getByTestId('carousel-sample')).getByText('Rodillo profesional')).toBeTruthy());
        // El precio normal tachado junto al de oferta.
        expect(within(screen.getByTestId('carousel-sample')).getByText(/30\.000/).tagName).toBe('S');
        expect(get).toHaveBeenCalledWith(expect.stringContaining('/templates/catalog?list=en_oferta'), expect.anything());
    });

    it('con una categoría pide sus productos y la pone con su nombre', async () => {
        const { get, onPick } = mount(store);
        await screen.findByTestId('carousel-sample');
        fireEvent.click(screen.getByLabelText(/Una categoría/));
        const select = await screen.findByLabelText('Categoría');
        fireEvent.change(select, { target: { value: '9' } });
        await waitFor(() => expect(get).toHaveBeenCalledWith(expect.stringContaining('list=categoria_9'), expect.anything()));
        fireEvent.click(screen.getByRole('button', { name: 'Poner en el correo' }));
        expect(onPick).toHaveBeenCalledWith({ source: 'categoria', category: '9' }, 'Herramientas');
    });

    it('sin tienda conectada lo dice y no ofrece categorías', async () => {
        mount((list) => ({ available: false, lists: { novedades: 0, en_oferta: 0 }, categories: [], list, products: [] }));
        expect(await screen.findByText('Conecta tu tienda')).toBeTruthy();
        expect(screen.getByText('Sin tienda conectada no hay productos que mostrar.')).toBeTruthy();
        expect(screen.queryByLabelText(/Una categoría/)).toBeNull();
    });
});
