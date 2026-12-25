import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { draft, inUse, look, open, sample, state, web, workspace } from './testing';
import type { ProductFeedState } from './types';

/* «Tus productos» (0.95.0): se ve lo que trae el archivo antes de usarlo, y después cómo va, sin una palabra técnica. */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { ProductsCard } = await import('./ProductsCard');
const { ProductsStep } = await import('./ProductsStep');

const URL = '/api/w/ws_1/sites/st_1/product-feed';
const user = userEvent.setup();

async function card(first: ProductFeedState, ws = workspace()) {
    api.get.mockResolvedValue(first);
    const router = open(<ProductsCard site={web()} />, ws);
    await waitFor(() => expect(api.get).toHaveBeenCalledWith(URL));
    await screen.findByText(/productos/i, { selector: 'h2, summary *' });
    return router;
}
const press = (name: string | RegExp) => user.click(screen.getByRole('button', { name }));

beforeEach(async () => {
    await loadTexts(['product-feed']);
    Object.values(api).forEach((fn) => fn.mockReset());
});
afterEach(cleanup);

describe('de dónde salen', () => {
    it('en Shopify propone la lista de la tienda y la muestra antes de usarla', async () => {
        await card(state({ platform: 'shopify', suggested_url: 'https://mitienda.com/collections/all.atom' }));
        api.post.mockResolvedValueOnce(state({ platform: 'shopify', draft: draft({ task: 'reading' }) }));
        api.get.mockResolvedValue(state({ platform: 'shopify', draft: draft({ look: look() }) }));
        await press('Ver mis productos');
        expect(api.post).toHaveBeenCalledWith(URL, { url: 'https://mitienda.com/collections/all.atom' });
        expect(await screen.findByText('Leyendo tus productos…')).toBeInTheDocument();
        expect(await screen.findByRole('heading', { name: '842 productos. ¿Son estos?' }, { timeout: 4000 })).toBeInTheDocument();
    });

    it('en Tiendanube dice dónde está y que ese archivo trae el precio sin descuentos', async () => {
        await card(state({ platform: 'tiendanube' }));
        expect(screen.getByText('Canales de venta')).toBeInTheDocument();
        expect(screen.getByText('Google Shopping')).toBeInTheDocument();
        expect(screen.getByText(/precio normal, sin tus descuentos/)).toBeInTheDocument();
    });

    it('un enlace que no sirve se dice en el campo, sin perder lo escrito', async () => {
        await card(state());
        api.post.mockRejectedValueOnce(new ApiError(422, 'validation', 'Revisa', { url: 'Ese enlace no es válido. Cópialo completo: empieza por https://.' }, null));
        const field = screen.getByLabelText('Enlace del archivo de tus productos');
        await user.type(field, 'mitienda');
        await press('Ver mis productos');
        expect(await screen.findByText(/Ese enlace no es válido/)).toBeInTheDocument();
        expect(field).toHaveValue('mitienda');
        expect(field).toBeInvalid();
    });

    it('sin enlace, se sube el archivo y se avisa que no se actualiza solo', async () => {
        await card(state());
        await press('Subir un archivo');
        expect(screen.getByText(/los precios no se actualizan solos/)).toBeInTheDocument();
        api.post.mockResolvedValueOnce(state({ draft: draft({ source: 'file', task: 'reading' }) }));
        const file = new File(['id,title,price'], 'productos.csv', { type: 'text/csv' });
        await user.upload(screen.getByLabelText('Archivo de tus productos'), file);
        await press('Ver mis productos');
        const [url, body] = api.post.mock.calls[0] as [string, FormData];
        expect(url).toBe(URL);
        expect((body.get('file') as File).name).toBe('productos.csv');
    });

    it('si no se pudo leer dice por qué y qué hacer', async () => {
        await card(state({ draft: draft({ problem: { reason: 'page', at: '', title: 'Ese enlace abre una página, no el archivo', help: 'Copia el del archivo de productos.' } }) }));
        expect(screen.getByText('Ese enlace abre una página, no el archivo')).toBeInTheDocument();
        expect(screen.getByLabelText('Enlace del archivo de tus productos')).toBeInTheDocument();
    });

    it('a un negocio de servicios solo le queda una línea, cerrada', async () => {
        await card(state({ shop: false }));
        expect(screen.getByText('¿También vendes productos?')).toBeInTheDocument();
        expect(screen.queryByRole('heading')).not.toBeInTheDocument();
    });
});

describe('antes de usarlos', () => {
    it('muestra seis con precio y si hay, y lo que no entendió, contado y con ejemplos', async () => {
        await card(
            state({
                draft: draft({
                    look: look({
                        sample: [
                            sample('Tenis urbanos', { regular_price: '229900.00', options: 4 }),
                            sample('Bolso', { stock: null }),
                            sample('Bufanda', { price: null, stock: 'outofstock' }),
                            sample('Reloj', { price: '25.00', currency: 'USD' }),
                        ],
                        notes: [
                            { key: 'no_price', count: 12, examples: ['Bufanda', 'Gorra'] },
                            { key: 'repeated', count: 1, examples: ['Medias'] },
                        ],
                        other_host: 'otra.com',
                    }),
                }),
            }),
        );
        const list = within(screen.getByRole('list', { name: 'Tus productos' }));
        const [tenis, bolso, bufanda, reloj] = list.getAllByRole('listitem');
        expect(tenis).toHaveTextContent(/\$189\.900.*Antes.*\$229\.900.*Hay · 4 opciones/);
        expect(bolso).toHaveTextContent('No dice si hay');
        expect(bufanda).toHaveTextContent(/Sin precio.*Agotado/);
        expect(reloj).toHaveTextContent('US$25,00');
        expect(screen.getByText('12 no tienen precio: tu agente lo dice y no lo inventa. Por ejemplo, «Bufanda» y «Gorra».')).toBeInTheDocument();
        expect(screen.getByText('1 está repetido: queda uno solo. Por ejemplo, «Medias».')).toBeInTheDocument();
        expect(screen.getByText(/Los enlaces llevan a otra.com, no a mitienda.com/)).toBeInTheDocument();
    });

    it('al decir que sí se guardan, y cuando están lo cuenta', async () => {
        await card(state({ draft: draft({ look: look() }) }));
        api.post.mockResolvedValueOnce(state({ draft: draft({ task: 'saving', look: look() }) }));
        api.get.mockResolvedValue(state({ feed: inUse() }));
        await press('Usar estos productos');
        expect(api.post).toHaveBeenCalledWith(`${URL}/use`);
        expect(await screen.findByText('Guardando tus productos…')).toBeInTheDocument();
        expect(await screen.findByText('Tus productos ya están listos', undefined, { timeout: 4000 })).toBeInTheDocument();
        expect(screen.getByText('842 productos · Actualizados hace 3 horas')).toBeInTheDocument();
    });

    it('un precio que se puede leer de dos formas se pregunta con un producto suyo', async () => {
        const options = [
            { value: '.' as const, price: '1.50', currency: 'USD' },
            { value: ',' as const, price: '1500.00', currency: 'USD' },
        ];
        await card(state({ draft: draft({ look: look({ question: { kind: 'decimal', name: 'Llavero', raw: '1.500', options } }) }) }));
        expect(screen.queryByRole('button', { name: 'Usar estos productos' })).not.toBeInTheDocument();
        api.put.mockResolvedValueOnce(state({ draft: draft({ task: 'reading' }) }));
        await press('US$1.500,00');
        expect(api.put).toHaveBeenCalledWith(`${URL}/answers`, { of: 'draft', currency: undefined, decimal: ',' });
    });

    it('si el archivo no dice la moneda, se pregunta', async () => {
        await card(state({ draft: draft({ look: look({ sample: [sample('Llavero', { price: null })], question: { kind: 'currency', name: 'Llavero', raw: '25' } }) }) }));
        // El precio está: falta saber cómo leerlo.
        expect(screen.getByRole('listitem')).toHaveTextContent('Precio sin confirmar');
        expect(screen.queryByText('Sin precio')).not.toBeInTheDocument();
        await user.selectOptions(screen.getByLabelText('¿En qué moneda están los precios?'), 'USD');
        api.put.mockResolvedValueOnce(state({ draft: draft({ task: 'reading' }) }));
        await press('Es en USD');
        expect(api.put).toHaveBeenCalledWith(`${URL}/answers`, { of: 'draft', currency: 'USD', decimal: undefined });
    });
});

describe('en uso', () => {
    it('dice qué cambió, las últimas veces y deja actualizar', async () => {
        await card(
            state({
                feed: inUse({
                    history: [
                        { at: '2026-12-23T11:10:00Z', kind: 'same' },
                        { at: '2026-12-22T23:10:00Z', kind: 'updated', prices: 14, new: 3, sold_out: 1 },
                        { at: '2026-12-22T11:10:00Z', kind: 'failed', reason: 'timeout', problem: 'Tu tienda tardó demasiado en mandar el archivo' },
                        { at: '2026-12-21T11:10:00Z', kind: 'started', products: 840 },
                    ],
                }),
            }),
        );
        expect(screen.getByText('Lo último que cambió: 14 precios, 3 nuevos y 1 agotado.')).toBeInTheDocument();
        expect(screen.getByText('Se actualizan solos dos veces al día.')).toBeInTheDocument();
        await user.click(screen.getByText('Últimas actualizaciones'));
        expect(screen.getByText('14 precios, 3 nuevos y 1 agotado')).toBeInTheDocument();
        expect(screen.getByText('No se pudo: Tu tienda tardó demasiado en mandar el archivo')).toBeInTheDocument();
        expect(screen.getByText('Empezaste con 840 productos')).toBeInTheDocument();
        api.post.mockResolvedValueOnce(state({ feed: inUse({ task: 'refreshing' }) }));
        await press('Actualizar ahora');
        expect(api.post).toHaveBeenCalledWith(`${URL}/refresh`);
        expect(await screen.findByRole('button', { name: 'Actualizando…' })).toBeInTheDocument();
    });

    it('si vienen muchos menos, pregunta antes de quitar nada', async () => {
        await card(state({ feed: inUse({ question: { kind: 'fewer', before: 842, after: 210, examples: [], answered: false } }) }));
        expect(screen.getByText('Ahora vienen 210 de 842. ¿Quitamos los demás?')).toBeInTheDocument();
        api.post.mockResolvedValueOnce(state({ feed: inUse({ question: { kind: 'fewer', before: 842, after: 210, examples: [], answered: true } }) }));
        await press('No, dejar los de antes');
        expect(api.post).toHaveBeenCalledWith(`${URL}/decide`, { answer: 'no' });
        expect(await screen.findByText(/Dejaste los 842 de antes/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Ya están bien: usar los nuevos' })).toBeInTheDocument();
    });

    it('si casi todos los precios cambian de golpe, los muestra', async () => {
        const examples = [{ name: 'Tenis urbanos', from: '189900.00', from_currency: 'COP', to: '18990.00', to_currency: 'COP' }];
        await card(state({ feed: inUse({ question: { kind: 'prices', before: 842, after: 800, examples, answered: false } }) }));
        expect(screen.getByText('Tenis urbanos: de $189.900 a $18.990')).toBeInTheDocument();
        api.post.mockResolvedValueOnce(state({ feed: inUse() }));
        await press('Sí, usar los nuevos');
        expect(api.post).toHaveBeenCalledWith(`${URL}/decide`, { answer: 'yes' });
    });

    it('si no se pudieron actualizar dice por qué, y desde el tercer día qué hace el agente', async () => {
        const problem = { reason: 'timeout', at: '', title: 'Tu tienda tardó demasiado en mandar el archivo', help: 'Inténtalo otra vez en unos minutos.' };
        await card(state({ feed: inUse({ problem, stale: true }) }));
        expect(screen.getByText('No pudimos actualizarlos: tu tienda tardó demasiado en mandar el archivo')).toBeInTheDocument();
        expect(screen.getByText(/confirma cada precio con tu equipo/)).toBeInTheDocument();
    });

    it('quitar pregunta antes, y se puede deshacer', async () => {
        await card(state({ feed: inUse() }));
        await press('Quitar los productos');
        api.delete.mockResolvedValueOnce(state({ removed: { products: 842, until: '2026-12-31T10:00:00Z' } }));
        await user.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Quitar los productos' }));
        expect(api.delete).toHaveBeenCalledWith(URL);
        expect(await screen.findByText('Quitaste 842 productos')).toBeInTheDocument();
        api.post.mockResolvedValueOnce(state({ feed: inUse() }));
        await press('Deshacer');
        expect(api.post).toHaveBeenCalledWith(`${URL}/undo`);
        expect(await screen.findByText('842 productos · Actualizados hace 3 horas')).toBeInTheDocument();
    });

    it('cambiar el enlace no pierde los de antes, y se puede volver', async () => {
        await card(state({ feed: inUse() }));
        await press('Cambiar el enlace');
        expect(screen.getByLabelText('Enlace del archivo de tus productos')).toBeInTheDocument();
        await press('Volver');
        expect(screen.getByRole('button', { name: 'Actualizar ahora' })).toBeInTheDocument();
    });

    it('los de un archivo subido dicen que no se actualizan solos', async () => {
        await card(state({ feed: inUse({ source: 'file', filename: 'productos.csv' }) }));
        expect(screen.getByText(/Vienen de productos.csv y no se actualizan solos/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Actualizar ahora' })).not.toBeInTheDocument();
        await press('Subir otro archivo');
        expect(screen.getByLabelText('Archivo de tus productos')).toBeInTheDocument();
    });
});

it('quien no maneja las webs, y una web que ya manda su catálogo, no ven nada ni lo piden', () => {
    open(<ProductsCard site={web()} />, workspace({ abilities: [] }));
    open(<ProductsCard site={web({ can: ['orders'] })} />);
    expect(api.get).not.toHaveBeenCalled();
    expect(screen.queryByText('Tus productos')).not.toBeInTheDocument();
});

it('el paso siguiente lleva a la tarjeta y se quita cuando ya hay productos', async () => {
    api.get.mockResolvedValue(state({ platform: 'shopify' }));
    open(
        <ul>
            <ProductsStep site={web()} />
        </ul>,
    );
    expect(await screen.findByRole('link', { name: 'Traer mis productos' })).toHaveAttribute('href', '/w/ws_1/sitios/st_1#productos');
    cleanup();
    api.get.mockResolvedValue(state({ feed: inUse() }));
    open(
        <ul>
            <ProductsStep site={web()} />
        </ul>,
    );
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    expect(screen.queryByRole('link')).not.toBeInTheDocument();
});
