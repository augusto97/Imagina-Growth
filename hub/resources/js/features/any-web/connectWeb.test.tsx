import { cleanup, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { SiteDetail } from '@/api/types';
import { ApiError } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import { look, open, site, webLine, working } from './testing';
import type { WebLook } from './types';

/*
 * Conectar una web (0.95.0): su dirección, con qué está hecha y los pasos de esa plataforma, hasta que la vemos funcionar. El dueño no tiene que
 * saber qué plataforma usa ni leer una palabra técnica, y quien no maneja su web le manda los pasos a quien sí.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { ConnectWeb } = await import('./ConnectWeb');

const WEB = '/api/w/ws_1/sites/web';
const SITE = '/api/w/ws_1/sites/st_1';
let saved: SiteDetail;

/** Lo que contesta el servidor; `saved` es la web tal como quedó. */
function server(seen: WebLook, what: 'added' | 'known' | 'restored' = 'added', check?: SiteDetail) {
    api.get.mockImplementation((url: string) =>
        url === SITE
            ? Promise.resolve({ site: saved, reconciliation: null, rejections: [], events_24h: [] })
            : url.endsWith('/sites')
              ? Promise.resolve({ sites: [] })
              : url.endsWith('/strategies')
                ? Promise.resolve({ data: [{ key: 'web_chat', status: 'available', requires: [], missing: [], abilities: [] }] })
                : new Promise(() => {}),
    );
    api.post.mockImplementation((url: string) => {
        if (url === `${WEB}/look`) return Promise.resolve({ web: seen });
        if (url === WEB) return Promise.resolve({ site: saved, what });
        if (url === `${SITE}/web/check`) {
            saved = check ?? saved;
            return Promise.resolve({ check: saved.web?.line.check, site: saved });
        }
        if (url === `${SITE}/web/link`) {
            saved = { ...saved, web: webLine({ link: { url: 'https://growth.test/instalar-web/abc?t=1', expires_at: '2027-01-23T10:00:00Z' } }) };
            return Promise.resolve({ site: saved });
        }
        return new Promise(() => {});
    });
}

async function type(address: string) {
    await userEvent.type(screen.getByRole('textbox', { name: 'Dirección de tu web' }), address);
    await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
}

const show = (props: Partial<Parameters<typeof ConnectWeb>[0]> = {}) => open('/', <ConnectWeb workspaceId="ws_1" {...props} />);

beforeEach(async () => {
    await loadTexts(['any-web', 'connect', 'connections', 'sites', 'allow-visits']);
    Object.values(api).forEach((fn) => fn.mockReset());
    saved = site();
});
afterEach(cleanup);

describe('la dirección', () => {
    it('su página en una red social: por qué no y qué sí', async () => {
        server(look({ url: null, address: null, problem: 'social', where: 'Instagram', platform: null }));
        const none = vi.fn();
        show({ onNone: none });
        await type('instagram.com/mitienda');
        expect(await screen.findByText('Es tu página de Instagram, no una web tuya')).toBeInTheDocument();
        // No es un campo mal escrito: no sale en rojo.
        expect(screen.getByRole('textbox', { name: 'Dirección de tu web' })).not.toHaveAttribute('aria-invalid', 'true');
        await userEvent.click(screen.getByRole('button', { name: 'Crear mi página' }));
        expect(none).toHaveBeenCalledOnce();
    });

    it('el panel de su tienda no es su web, y si se puede adivinar cuál es, se ofrece', async () => {
        server(look({ url: null, address: null, problem: 'editor', where: 'Shopify', suggestion: 'mitienda.myshopify.com', platform: null }));
        show();
        await type('admin.shopify.com/store/mitienda');
        expect(await screen.findByText('Ese es el panel de Shopify. Escribe la dirección que ven tus clientes.')).toBeInTheDocument();
        server(look({ address: 'mitienda.myshopify.com' }));
        await userEvent.click(screen.getByRole('button', { name: 'Sí, es mitienda.myshopify.com' }));
        expect(api.post).toHaveBeenLastCalledWith(`${WEB}/look`, { address: 'mitienda.myshopify.com' });
        expect(await screen.findByRole('heading', { name: 'Tu tienda está en Shopify' })).toBeInTheDocument();
    });

    it('lo que dice el servidor sale en el campo', async () => {
        api.post.mockRejectedValue(new ApiError(422, 'validation', 'Revisa los datos.', { address: 'Escribe la dirección de tu web.' }));
        show();
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(await screen.findByText('Escribe la dirección de tu web.')).toBeInTheDocument();
        expect(screen.getByRole('textbox', { name: 'Dirección de tu web' })).toHaveAttribute('aria-invalid', 'true');
    });
});

describe('con qué está hecha', () => {
    it('reconoce una tienda y dice qué va a funcionar y qué no antes de empezar', async () => {
        server(look());
        show();
        await type('mitienda.com');
        const title = await screen.findByRole('heading', { name: 'Tu tienda está en Shopify' });
        await waitFor(() => expect(title).toHaveFocus());
        expect(within(screen.getByRole('list', { name: 'Qué va a funcionar' })).getAllByRole('listitem')).toHaveLength(3);
        const missing = screen.getByRole('list', { name: 'Qué no' });
        // Corta: lo que va junto, en un renglón.
        expect(within(missing).getAllByRole('listitem').map((li) => li.textContent)).toEqual([
            'Ver tus pedidos, recuperar carritos y consultar las existencias',
            'Cupones, puntos, saldo y referidos en tu tienda',
            'Reseñas, preguntas y «Avísame cuando llegue» en cada producto',
            'Avisos en el navegador',
            'Recibir lo que llenan en los formularios que tu web ya tiene',
        ]);
        // Lo que se cobra en el chat sí cuenta: es lo que más duda deja a una tienda.
        expect(screen.getByText(/Lo que cobras en el chat con un enlace de pago sí cuenta/)).toBeInTheDocument();
    });

    it('siempre se puede cambiar lo reconocido', async () => {
        server(look());
        show();
        await type('mitienda.com');
        await userEvent.click(await screen.findByRole('button', { name: 'No es esa' }));
        // El botón que tenía el foco ya no está: el foco sigue en el título, no se pierde.
        expect(screen.getByRole('heading', { name: '¿Con qué está hecha tu web?' })).toHaveFocus();
        await userEvent.click(screen.getByRole('radio', { name: 'Wix' }));
        expect(screen.getByRole('list', { name: 'Qué no' })).not.toHaveTextContent('pedidos');
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(api.post).toHaveBeenLastCalledWith(WEB, { address: 'https://mitienda.com', platform: 'wix' });
    });

    it('si no se pudo mirar, dice por qué y se elige', async () => {
        server(look({ platform: null, reading: 'blocked', firewall: { name: 'Cloudflare', ip: '203.0.113.7' } }));
        show();
        await type('mitienda.com');
        expect(await screen.findByRole('heading', { name: '¿Con qué está hecha tu web?' })).toBeInTheDocument();
        expect(screen.getByText(/Un firewall no nos dejó mirar mitienda\.com\. El chat funciona igual\. Elige con qué está hecha y sigue\./)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(screen.getByText('Elige con qué está hecha tu web. Si no sabes, elige «Otra».')).toBeInTheDocument();
        expect(api.post).toHaveBeenCalledTimes(1);
        await userEvent.click(screen.getByRole('radio', { name: 'Otra o hecha a la medida' }));
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(api.post).toHaveBeenLastCalledWith(WEB, { address: 'https://mitienda.com', platform: 'other' });
    });

    it('en Wix sin dominio propio lo dice antes de empezar', async () => {
        server(look({ platform: 'wix', address: 'minegocio.wixsite.com', needs_domain: true }));
        show();
        await type('minegocio.wixsite.com');
        expect(await screen.findByText('En Wix hace falta un dominio propio')).toBeInTheDocument();
    });

    it('donde no se puede leer el aviso de cookies, lo dice', async () => {
        server(look({ platform: 'tiendanube' }));
        show();
        await type('mitienda.com');
        expect(await screen.findByText('No podemos leer la respuesta del aviso de cookies de tu web')).toBeInTheDocument();
    });

    it('una que ya está conectada no se conecta otra vez', async () => {
        server(look({ known: { id: 'st_9', name: 'Mi tienda', address: 'mitienda.com', install: 'plugin', platform: 'woocommerce', status: 'connected', removed: false, can_switch: false } }));
        show();
        await type('mitienda.com');
        expect(await screen.findByRole('heading', { name: 'Esta web ya está conectada' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver esta web' })).toHaveAttribute('href', '/w/ws_1/sitios/st_9');
        expect(screen.queryByRole('button', { name: 'Continuar' })).toBeNull();
    });

    it('una que se quitó vuelve con su historial y se mira sola, porque puede tener el código puesto', async () => {
        server(
            look({ known: { id: 'st_1', name: 'Mi tienda', address: 'mitienda.com', install: 'script', platform: 'shopify', status: 'disconnected', removed: true, can_switch: false } }),
            'restored',
            working(),
        );
        show();
        await type('mitienda.com');
        expect(await screen.findByText('Esta web ya estuvo aquí. Al conectarla vuelve con todo su historial.')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Continuar' }));
        expect(await screen.findByRole('heading', { name: '¡Tu web ya está conectada!' })).toBeInTheDocument();
        expect(api.post.mock.calls.filter(([url]) => url === `${SITE}/web/check`)).toHaveLength(1);
    });
});

describe('los pasos', () => {
    const toSteps = async () => {
        show();
        await type('mitienda.com');
        await userEvent.click(await screen.findByRole('button', { name: 'Continuar' }));
        await screen.findByRole('heading', { name: 'Pon este código en mitienda.com' });
    };

    it('empiezan por copiar el código y terminan comprobándolo; «Ya lo pegué» dice qué pasó', async () => {
        const says = { tone: 'error' as const, title: 'El código no está en tu página', text: 'Revisa que hayas tocado **Guardar**.', copy: [] };
        server(look(), 'added', site({ web: webLine({ line: { state: 'pending', check: { result: 'absent', says } } }) }));
        await toSteps();
        const steps = within(screen.getByRole('list', { name: 'Los pasos' })).getAllByRole('listitem');
        expect(steps).toHaveLength(4);
        expect(steps[0]).toHaveTextContent('Copia el código.');
        expect(within(steps[0] as HTMLElement).getByTestId('web-code')).toHaveTextContent('<script async src="https://growth.test/web/pk_1.js"></script>');
        expect(steps[1]).toHaveTextContent('En Shopify, abre Ajustes.');
        expect(screen.getByRole('link', { name: /Ver la ayuda de Shopify/ })).toHaveAttribute('href', 'https://ayuda.ejemplo.com/shopify');
        expect(screen.getByText(/Esperando a tu web/)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Ya lo pegué' }));
        expect(await screen.findByText('El código no está en tu página')).toBeInTheDocument();
        expect(screen.getByText('Guardar').tagName).toBe('STRONG');
        expect(screen.getByRole('button', { name: 'Comprobar otra vez' })).toBeInTheDocument();
    });

    it('cuando queda, celebra y dice lo que sigue sin prender nada solo', async () => {
        server(look(), 'added', working());
        await toSteps();
        await userEvent.click(screen.getByRole('button', { name: 'Ya lo pegué' }));
        const done = await screen.findByRole('heading', { name: '¡Tu web ya está conectada!' });
        await waitFor(() => expect(done).toHaveFocus());
        expect(await screen.findByRole('button', { name: 'Encender el chat' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Crear un formulario' })).toHaveAttribute('href', '/w/ws_1/en-el-sitio');
        expect(screen.getByRole('link', { name: 'Traer páginas de mi web' })).toBeInTheDocument();
        expect(api.post.mock.calls.some(([url]) => String(url).includes('activate'))).toBe(false);
    });

    it('en la bienvenida no saca de sus pasos', async () => {
        server(look(), 'added', working());
        show({ next: false, title: 'h2' });
        await type('mitienda.com');
        await userEvent.click(await screen.findByRole('button', { name: 'Continuar' }));
        await userEvent.click(await screen.findByRole('button', { name: 'Ya lo pegué' }));
        expect(await screen.findByRole('heading', { level: 2, name: '¡Tu web ya está conectada!' })).toBeInTheDocument();
        expect(screen.queryByText('Crear un formulario')).toBeNull();
    });

    it('con Google Tag Manager cambian los pasos y se guarda', async () => {
        server(look());
        api.put.mockImplementation(() => {
            saved = site({ web: webLine({ via: 'tag_manager' }) });
            return Promise.resolve({ site: saved });
        });
        await toSteps();
        await userEvent.click(screen.getByRole('radio', { name: 'En Google Tag Manager' }));
        expect(await screen.findByText('HTML personalizado')).toBeInTheDocument();
        expect(api.put).toHaveBeenCalledWith(`${SITE}/web`, { via: 'tag_manager' });
        expect(screen.queryByText('En Shopify, abre')).toBeNull();
    });

    it('en Tiendanube siempre va con Google Tag Manager: no se pregunta dónde y salen sus pasos', async () => {
        saved = site({ platform: 'tiendanube', web: webLine({ via: 'tag_manager' }) });
        server(look({ platform: 'tiendanube' }));
        await toSteps();
        expect(screen.getByText('Google GTM ID')).toBeInTheDocument();
        expect(screen.queryByRole('radio', { name: 'En Google Tag Manager' })).toBeNull();
        expect(screen.queryByText('HTML personalizado')).toBeNull();
    });

    it('quien no la maneja manda un enlace: se copia, por WhatsApp o por correo, y se puede anular', async () => {
        server(look());
        api.delete.mockImplementation(() => {
            saved = site();
            return Promise.resolve({ site: saved });
        });
        await toSteps();
        await userEvent.click(screen.getByRole('radio', { name: /Otra persona/ }));
        expect(screen.queryByTestId('web-code')).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Crear el enlace' }));
        expect(await screen.findByRole('textbox', { name: 'Enlace para quien maneja tu web' })).toHaveValue('https://growth.test/instalar-web/abc?t=1');
        expect(screen.getByText(/^Sirve hasta el 23 .*ene/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Comprobar si ya está' })).toBeInTheDocument();
        const whatsapp = decodeURIComponent(screen.getByRole('link', { name: 'Mandar por WhatsApp' }).getAttribute('href') ?? '');
        expect(whatsapp).toContain('https://wa.me/?text=Hola. Para poner el chat en mitienda.com');
        expect(whatsapp).toContain('https://growth.test/instalar-web/abc?t=1');
        expect(screen.getByRole('link', { name: 'Mandar por correo' }).getAttribute('href')).toMatch(/^mailto:\?subject=/);
        await userEvent.click(screen.getByRole('button', { name: 'Anular el enlace' }));
        await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Anular el enlace' }));
        expect(await screen.findByRole('button', { name: 'Crear el enlace' })).toBeInTheDocument();
        expect(api.delete).toHaveBeenCalledWith(`${SITE}/web/link`);
    });

    it('una que quedó a medias abre en sus pasos', async () => {
        server(look({ known: { id: 'st_1', name: 'Mi tienda', address: 'mitienda.com', install: 'script', platform: 'shopify', status: 'pending', removed: false, can_switch: false } }));
        show();
        await type('mitienda.com');
        const title = await screen.findByRole('heading', { name: 'Pon este código en mitienda.com' });
        await waitFor(() => expect(title).toHaveFocus());
        cleanup();
        show({ resume: 'st_1' });
        expect(await screen.findByRole('heading', { name: 'Pon este código en mitienda.com' })).toBeInTheDocument();
        expect(screen.queryByRole('textbox', { name: 'Dirección de tu web' })).toBeNull();
    });
});

describe('WordPress', () => {
    it('va con su plugin; quien no puede instalarlo ve qué se pierde y sigue con el código', async () => {
        server(look({ platform: 'wordpress' }));
        show();
        await type('miclinica.com');
        await userEvent.click(await screen.findByRole('button', { name: 'Continuar' }));
        expect(await screen.findByRole('heading', { name: 'Conéctala con el plugin' })).toBeInTheDocument();
        // Todavía no se creó ninguna web: la crea el plugin.
        expect(api.post.mock.calls.some(([url]) => url === WEB)).toBe(false);
        await userEvent.click(screen.getByRole('button', { name: 'No puedo instalar plugins' }));
        expect(screen.getByRole('list', { name: 'Qué te pierdes sin el plugin' })).toHaveTextContent('Avisos en el navegador');
        await userEvent.click(screen.getByRole('button', { name: 'Seguir sin el plugin' }));
        expect(api.post).toHaveBeenLastCalledWith(WEB, { address: 'https://mitienda.com', platform: 'wordpress' });
    });
});

it('ningún texto del recorrido usa palabras técnicas', async () => {
    const { default: texts } = await import('@/locales/es-CO/any-web.json');
    const words = JSON.stringify(Object.values(texts.anyWeb).flatMap((v) => (typeof v === 'string' ? [v] : [JSON.stringify(v)])));
    expect(words).not.toMatch(/\bscript\b|snippet|\bHTML\b|WP-Cron|<head>/i);
});
