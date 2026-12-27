import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { COST, EMAIL, item, ITEMS, knowledge, me, page, PAGE_URL, SEARCHES, workspace } from './fixtures';
import { HelpPagePart } from './HelpPagePart';
import type { HelpItem, HelpPage, HelpSearch } from './types';

/*
 * «Página de ayuda» en el agente (0.91.0): publicarla, elegir qué se ve, leer lo que parece interno, los temas y lo que buscaron.
 */

const base = '/api/w/ws_1/agent/help-page';
let state: { page: HelpPage; items: HelpItem[]; searches: HelpSearch[] };

function Where() {
    const at = useLocation();
    return <output data-testid="where">{at.pathname + at.search + at.hash}</output>;
}

function show() {
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const one = /help-page\/items\/(.+)$/.exec(path)?.[1];
        if (one) {
            const found = state.items.find((i) => i.id === decodeURIComponent(one));
            return found ? Promise.resolve({ item: { ...found, body: found.id === 'kns_mayor' ? 'Se vende en 90.000.\nNuestro costo\nes 40.000 y no se dice.' : found.lead } }) : Promise.reject(new Error('404'));
        }
        if (path.endsWith('/help-page/items')) return Promise.resolve({ items: state.items, counts: state.page.counts });
        if (path.endsWith('/help-page/searches')) return Promise.resolve({ data: state.searches });
        if (path.endsWith('/help-page')) return Promise.resolve(state.page);
        if (path.includes('/agent/knowledge')) return Promise.resolve(knowledge());
        return Promise.reject(new Error(path));
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/bandeja/agente?seccion=conocimiento&parte=ayuda']}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <HelpPagePart />
                        <Where />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

/** El hub responde al `PUT` de respuestas con lo que quedó. */
function mockChoose(pending: string[] = []) {
    return vi.spyOn(api, 'put').mockImplementation((path: string, body?: unknown) => {
        if (path !== `${base}/items`) return Promise.reject(new Error(path));
        const { items } = body as { items: { id: string; show?: boolean; topic?: string }[] };
        const changed = items.flatMap((change) => {
            const now = state.items.find((i) => i.id === change.id);
            if (!now || pending.includes(change.id)) return now ? [now] : [];
            return [{ ...now, ...(change.show === undefined ? {} : { state: change.show ? ('on' as const) : ('off' as const) }), ...(change.topic === undefined ? {} : { topic: change.topic }) }];
        });
        state.items = state.items.map((i) => changed.find((c) => c.id === i.id) ?? i);
        return Promise.resolve({ pending: state.items.filter((i) => pending.includes(i.id)), items: changed, counts: state.page.counts });
    });
}

const mockSettings = () =>
    vi.spyOn(api, 'put').mockImplementation((_: string, body?: unknown) => {
        const sent = body as Partial<HelpPage['settings']>;
        state.page = { ...state.page, settings: { ...state.page.settings, ...sent, ...(sent.topics ? { topics: sent.topics.map((t) => ({ ...t, key: t.key || 'nuevo' })) } : {}) } };
        return Promise.resolve(state.page);
    });

const toasts = () => useToasts.getState().toasts.map((t) => t.title);

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    state = { page: page(), items: ITEMS, searches: [] };
    vi.spyOn(api, 'post').mockImplementation((path: string) => (path === `${base}/preview` ? Promise.resolve({ url: `${PAGE_URL}?vista=tok` }) : Promise.reject(new Error(path))));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la primera vez', () => {
    beforeEach(() => {
        state = { page: page({ counts: { on: 0, held: 0, off: 2 } }, { on: false }), items: [item({}), item({ id: 'kns_mayor', title: 'Precio al por mayor', findings: [COST] })], searches: [] };
    });

    it('dice para qué sirve y empieza por elegir; nada se publica ni se pinta todavía', async () => {
        show();
        expect(await screen.findByText('Que tus clientes encuentren la respuesta sin escribirte')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Elegir qué mostrar' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Publicar' })).toBeNull();
        expect(screen.queryByTitle('Así se ve')).toBeNull();
        expect(api.post).not.toHaveBeenCalled();
    });

    it('sin nada escrito, lleva a escribir', async () => {
        state.items = [];
        show();
        expect(await screen.findByText(/Tu agente todavía no tiene respuestas para mostrar/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Ir a la ficha y la biblioteca' }).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=conocimiento');
        expect(screen.queryByRole('button', { name: 'Elegir qué mostrar' })).toBeNull();
    });

    it('elige las listas de una vez y deja aparte, con el motivo, las que hay que leer', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('button', { name: 'Elegir qué mostrar' }));
        const dialog = await screen.findByRole('dialog', { name: 'Elegir qué mostrar' });
        expect(within(dialog).getByRole('checkbox', { name: /¿Cuánto tarda un envío\?/ })).toBeTruthy();
        expect(within(dialog).queryByText('Precio al por mayor')).toBeNull();
        expect(within(dialog).getByRole('button', { name: 'Mostrar' })).toHaveProperty('disabled', true);

        await user.click(within(dialog).getByRole('button', { name: /Por leer antes/ }));
        expect(within(dialog).getByText('Precio al por mayor')).toBeTruthy();
        expect(within(dialog).getByText(COST.why)).toBeTruthy();
        expect(within(dialog).queryByRole('checkbox')).toBeNull();

        const put = mockChoose();
        await user.click(within(dialog).getByRole('button', { name: /Listas para mostrar/ }));
        await user.click(within(dialog).getByRole('button', { name: 'Elegir esta' }));
        await user.click(within(dialog).getByRole('button', { name: 'Mostrar 1 respuesta' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(put).toHaveBeenCalledWith(`${base}/items`, { items: [{ id: 'kns_envio', show: true }] });
        expect(toasts()).toContain('Listo: 1 respuesta se verá cuando publiques la página.');
    });
});

describe('elegir entre muchas', () => {
    it('busca sin tildes, pinta de a pocas y «Elegir las…» vale para todas las que encontró', async () => {
        const user = userEvent.setup();
        state.items = Array.from({ length: 120 }, (_, i) => item({ id: `kns_${i}`, title: i % 2 === 0 ? `Envío número ${i}` : `Color número ${i}` }));
        show();
        await user.click(await screen.findByRole('button', { name: 'Elegir qué mostrar' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getAllByRole('checkbox')).toHaveLength(50);
        // Sin nada que leer antes, no hay otra lista que ofrecer.
        expect(within(dialog).queryByRole('button', { name: /Por leer antes/ })).toBeNull();
        await user.click(within(dialog).getByRole('button', { name: 'Ver más' }));
        expect(within(dialog).getAllByRole('checkbox')).toHaveLength(100);

        await user.type(within(dialog).getByRole('searchbox', { name: 'Buscar una respuesta' }), 'envios');
        await user.click(within(dialog).getByRole('button', { name: 'Elegir las 60' }));
        expect(within(dialog).getByText('60 elegidas')).toBeTruthy();
        await user.click(within(dialog).getAllByRole('checkbox')[0] as HTMLElement);
        expect(within(dialog).getByRole('button', { name: 'Mostrar 59 respuestas' })).toBeTruthy();
        await user.type(within(dialog).getByRole('searchbox'), ' zzz');
        expect(within(dialog).getByText('No hay nada con «envios zzz».')).toBeTruthy();
    });

    it('cerrar con algo elegido pregunta antes de perderlo', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('button', { name: 'Elegir qué mostrar' }));
        const dialog = await screen.findByRole('dialog');
        await user.click(within(dialog).getByRole('checkbox', { name: /¿Cuánto tarda un envío\?/ }));
        await user.keyboard('{Escape}');
        expect(await screen.findByRole('alertdialog')).toBeTruthy();
    });
});

describe('leer antes de mostrar', () => {
    it('la muestra entera, con lo que parece interno marcado, y la acepta tal como la leyó', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('button', { name: 'Elegir qué mostrar' }));
        const dialog = await screen.findByRole('dialog');
        await user.click(within(dialog).getByRole('button', { name: /Por leer antes/ }));
        await user.click(within(dialog).getByRole('button', { name: 'Leer y decidir: Precio al por mayor' }));
        const text = await within(dialog).findByRole('region', { name: 'Lo que dice' });
        expect(text.textContent).toBe('Se vende en 90.000.\nNuestro costo\nes 40.000 y no se dice.');
        expect([...text.querySelectorAll('mark')].map((mark) => mark.textContent)).toEqual(['Nuestro costo\nes 40.000']);
        expect(within(dialog).getByText(COST.why)).toBeTruthy();

        const put = mockChoose();
        await user.click(within(dialog).getByRole('button', { name: 'Mostrarla así' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(`${base}/items`, { items: [{ id: 'kns_mayor', show: true, reviewed: [COST.mark] }] }));
        // Vuelve a la lista, donde queda la que falta.
        expect(await within(dialog).findByText('¿Qué garantía tienen?')).toBeTruthy();
        expect(within(dialog).queryByText('Precio al por mayor')).toBeNull();
    });

    it('si cambió mientras la leía, lo dice y muestra cómo quedó', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('button', { name: 'Leer' }));
        // Una sola: se abre ya para leerla.
        const dialog = await screen.findByRole('dialog', { name: '¿Qué garantía tienen?' });
        mockChoose(['kns_garantia']);
        await user.click(await within(dialog).findByRole('button', { name: 'Mostrarla así' }));
        expect(await within(dialog).findByText('Cambió mientras la leías: mírala otra vez.')).toBeTruthy();
        expect(within(dialog).getByRole('button', { name: 'Mostrarla así' })).toBeTruthy();
    });

    it('lo que dejó de verse se avisa arriba y también se puede quitar', async () => {
        const user = userEvent.setup();
        show();
        expect(await screen.findByText('1 respuesta dejó de verse hasta que la leas')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Leer' }));
        const dialog = await screen.findByRole('dialog');
        const put = mockChoose();
        await user.click(await within(dialog).findByRole('button', { name: 'Quitar de la página' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(`${base}/items`, { items: [{ id: 'kns_garantia', show: false }] }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('con varias esperando, abre la lista de las que hay que leer, primero las que se mostraban', async () => {
        const user = userEvent.setup();
        state.items = [...ITEMS, item({ id: 'kns_domingo', title: '¿Abren los domingos?', topic: 'pagos', state: 'held', findings: [EMAIL] })];
        show();
        expect(await screen.findByText('2 respuestas dejaron de verse hasta que las leas')).toBeTruthy();
        await user.click(screen.getByRole('button', { name: 'Leer' }));
        const dialog = await screen.findByRole('dialog', { name: 'Elegir qué mostrar' });
        expect(within(dialog).getAllByRole('button', { name: /^Leer y decidir/ }).map((b) => b.getAttribute('aria-label'))).toEqual([
            'Leer y decidir: ¿Qué garantía tienen?',
            'Leer y decidir: ¿Abren los domingos?',
            'Leer y decidir: Precio al por mayor',
        ]);
        expect(within(dialog).getAllByText('La mostrabas')).toHaveLength(2);
    });

    it('una política se corrige en la ficha, y el horario donde se define', async () => {
        const user = userEvent.setup();
        state.items = [item({ id: 'profile:returns', kind: 'profile', title: '¿Cómo son los cambios y las devoluciones?', findings: [EMAIL] }), item({ id: 'profile:hours', kind: 'profile', title: '¿En qué horario atienden?', state: 'on', topic: 'envios' })];
        show();
        await user.click(await screen.findByRole('button', { name: 'Elegir qué mostrar' }));
        const dialog = await screen.findByRole('dialog');
        await user.click(within(dialog).getByRole('button', { name: /Por leer antes/ }));
        await user.click(within(dialog).getByRole('button', { name: /Leer y decidir/ }));
        expect((await within(dialog).findByRole('link', { name: 'Corregir' })).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=conocimiento#kb-returns');
        await user.keyboard('{Escape}');
        await user.click(await screen.findByRole('button', { name: 'Opciones de «¿En qué horario atienden?»' }));
        expect((await screen.findByRole('menuitem', { name: 'Corregir' })).getAttribute('href')).toBe('/w/ws_1/ajustes#horario');
    });
});

describe('lo que se muestra', () => {
    it('va por temas, con lo que sirvió y lo que no', async () => {
        show();
        const pagos = await screen.findByRole('button', { name: /^Pagos/ });
        expect(pagos.getAttribute('aria-expanded')).toBe('true');
        expect(screen.getByText('Le sirvió a 8 de 10 personas')).toBeTruthy();
        expect(screen.getByText('Le sirvió a 1 de 4 personas')).toBeTruthy();
        expect(screen.getByText('Buscaban: pagar en cuotas')).toBeTruthy();
        expect(pagos.textContent).toMatch(/^Pagos \d/);
        // Lo que hay que mirar se ve aunque el tema esté cerrado.
        expect(pagos.textContent).toContain('1 sirve poco');
        expect(screen.getByRole('button', { name: /^Envíos/ }).textContent).not.toContain('sirve poco');
        expect(screen.getByRole('button', { name: /^Cambios y devoluciones/ }).textContent).toContain('1 por leer');
        expect(screen.queryByText('Precio al por mayor')).toBeNull();
    });

    it('un tema se mueve con un toque, y se dice dónde quedó', async () => {
        const user = userEvent.setup();
        const put = mockSettings();
        show();
        await user.click(await screen.findByRole('button', { name: 'Subir «Pagos»' }));
        expect(put).toHaveBeenCalledWith(base, { topics: [{ key: 'envios', name: 'Envíos' }, { key: 'pagos', name: 'Pagos' }, { key: 'cambios', name: 'Cambios y devoluciones' }] });
        expect(await screen.findByText('«Pagos» quedó en el lugar 2 de 3.')).toBeTruthy();
        expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Subir «Pagos»' }));
        expect(screen.getByRole('button', { name: 'Subir «Envíos»' })).toHaveProperty('disabled', true);
    });

    it('si el orden no se guarda, lo dice y vuelve a como estaba', async () => {
        const user = userEvent.setup();
        show();
        vi.spyOn(api, 'put').mockRejectedValue(new Error('x'));
        await user.click(await screen.findByRole('button', { name: 'Subir «Pagos»' }));
        await waitFor(() => expect(toasts()).toHaveLength(1));
        await waitFor(() => expect(screen.getAllByRole('button', { name: /^Subir/ }).map((b) => b.getAttribute('aria-label'))).toEqual(['Subir «Envíos»', 'Subir «Cambios y devoluciones»', 'Subir «Pagos»']));
    });

    it('agrega, cambia el nombre y quita un tema diciendo a dónde pasan sus respuestas', async () => {
        const user = userEvent.setup();
        const put = mockSettings();
        show();
        await user.click(await screen.findByRole('button', { name: 'Agregar tema' }));
        await user.type(within(await screen.findByRole('dialog')).getByRole('textbox', { name: 'Nombre' }), 'Garantías{Enter}');
        await waitFor(() => expect(put).toHaveBeenCalledWith(base, { topics: [...page().settings.topics, { key: null, name: 'Garantías' }] }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        await user.click(await screen.findByRole('button', { name: 'Opciones del tema «Envíos»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Cambiar el nombre' }));
        const name = within(await screen.findByRole('dialog')).getByRole('textbox', { name: 'Nombre' });
        await user.clear(name);
        await user.type(name, 'Entregas');
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put.mock.lastCall?.[1]).toMatchObject({ topics: [{ key: 'envios', name: 'Entregas' }, {}, {}, {}] }));

        await user.click(await screen.findByRole('button', { name: 'Opciones del tema «Entregas»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Quitar el tema' }));
        const ask = await screen.findByRole('alertdialog');
        expect(within(ask).getByText(/Su respuesta no se quita: pasa a «Otras preguntas»/)).toBeTruthy();
        await user.click(within(ask).getByRole('button', { name: 'Quitar el tema' }));
        await waitFor(() => expect((put.mock.lastCall?.[1] as { topics: { key: string }[] }).topics.map((t) => t.key)).toEqual(['cambios', 'pagos', 'nuevo']));
    });

    it('una respuesta se quita con «Deshacer», cambia de tema y se abre en la página', async () => {
        const user = userEvent.setup();
        show();
        const put = mockChoose();
        await user.click(await screen.findByRole('button', { name: 'Opciones de «¿Puedo pagar con Nequi?»' }));
        expect((await screen.findByRole('menuitem', { name: 'Verla en la página' })).getAttribute('href')).toBe(`${PAGE_URL}/puedo-pagar-con-nequi`);
        await user.click(screen.getByRole('menuitem', { name: 'Cambiar de tema' }));
        const dialog = await screen.findByRole('dialog', { name: '¿En qué tema va?' });
        await user.selectOptions(within(dialog).getByRole('combobox', { name: 'Tema' }), 'Envíos');
        await user.click(within(dialog).getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(`${base}/items`, { items: [{ id: 'kns_nequi', topic: 'envios' }] }));

        await user.click(await screen.findByRole('button', { name: 'Opciones de «¿Puedo pagar con Nequi?»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Quitar de la página' }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith(`${base}/items`, { items: [{ id: 'kns_nequi', show: false }] }));
        await waitFor(() => expect(screen.queryByText('¿Puedo pagar con Nequi?')).toBeNull());
        const undo = useToasts.getState().toasts.find((x) => x.action)?.action;
        expect(undo?.label).toBe('Deshacer');
        undo?.onClick();
        await waitFor(() => expect(put).toHaveBeenLastCalledWith(`${base}/items`, { items: [{ id: 'kns_nequi', show: true }] }));
    });

    it('«Corregir» abre la misma respuesta de la biblioteca, que dice que está en la página', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('button', { name: 'Opciones de «¿Puedo pagar con Nequi?»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Corregir' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('textbox', { name: 'Respuesta' })).toHaveProperty('value', 'Sí, y con Daviplata.');
        expect(within(dialog).getByRole('switch', { name: 'Mostrar en la página de ayuda' }).getAttribute('aria-checked')).toBe('true');
        expect(within(dialog).getByText(/lo que guardes cambia también ahí/)).toBeTruthy();
    });
});

describe('publicarla', () => {
    it('con respuestas elegidas, un botón la publica; el enlace no se copia hasta entonces', async () => {
        const user = userEvent.setup();
        state.page = page({}, { on: false });
        const put = mockSettings();
        show();
        expect(await screen.findByText('Sin publicar')).toBeTruthy();
        expect(screen.queryByRole('textbox', { name: 'Enlace de la página' })).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Publicar' }));
        expect(put).toHaveBeenCalledWith(base, { on: true });
        expect(await screen.findByText('Publicada')).toBeTruthy();
        expect(screen.getByRole('textbox', { name: 'Enlace de la página' })).toHaveProperty('value', PAGE_URL);
        expect(toasts()).toContain('Tu página de ayuda ya está publicada.');
    });

    it('despublicarla pregunta y dice qué pasa', async () => {
        const user = userEvent.setup();
        const put = mockSettings();
        show();
        await user.click(await screen.findByRole('button', { name: 'Más opciones de la página' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Despublicar' }));
        const ask = await screen.findByRole('alertdialog');
        expect(within(ask).getByText(/tu agente deja de mandarlo/)).toBeTruthy();
        await user.click(within(ask).getByRole('button', { name: 'Despublicar' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(base, { on: false }));
        expect(await screen.findByText('Sin publicar')).toBeTruthy();
    });

    it('salir en Google se prende aparte, y el título y el saludo se cambian con su propio botón', async () => {
        const user = userEvent.setup();
        const put = mockSettings();
        show();
        const google = await screen.findByRole('switch', { name: 'Que salga en Google' });
        expect(google.getAttribute('aria-checked')).toBe('false');
        await user.click(google);
        expect(put).toHaveBeenCalledWith(base, { index: true });

        await user.click(screen.getByRole('button', { name: 'Cambiar el título y el saludo' }));
        const dialog = await screen.findByRole('dialog', { name: 'Título y saludo' });
        expect(within(dialog).getByRole('textbox', { name: 'Título' })).toHaveProperty('placeholder', 'Ayuda de Pinturas Demo');
        await user.type(within(dialog).getByRole('textbox', { name: /Saludo/ }), 'Aquí está lo que más nos preguntan.');
        await user.click(within(dialog).getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(put).toHaveBeenLastCalledWith(base, { title: null, intro: 'Aquí está lo que más nos preguntan.' }));
        expect(await screen.findByText('Aquí está lo que más nos preguntan.')).toBeTruthy();
    });

    it('dice por dónde escriben los que no encontraron, o que no hay por dónde', async () => {
        show();
        expect(await screen.findByText('Quien no encuentre lo que busca te puede escribir por WhatsApp o el chat de tu web.')).toBeTruthy();
        cleanup();
        state.page = page({ ways: [] });
        show();
        expect(await screen.findByText('Quien no encuentre lo que busca no tiene por dónde escribirte.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Conectar un canal' })).toBeTruthy();
    });

    it('la vista previa es la página de verdad, y se vuelve a pedir cuando algo cambia', async () => {
        const user = userEvent.setup();
        show();
        await waitFor(() => expect(screen.getByTitle('Así se ve').getAttribute('src')).toBe(`${PAGE_URL}?vista=tok`));
        expect(screen.getByTitle('Así se ve').getAttribute('sandbox')).not.toContain('allow-scripts');
        const before = vi.mocked(api.post).mock.calls.length;
        mockSettings();
        await user.click(screen.getByRole('button', { name: 'Subir «Pagos»' }));
        await waitFor(() => expect(vi.mocked(api.post).mock.calls.length).toBeGreaterThan(before));
    });
});

describe('lo que buscaron y no encontraron', () => {
    beforeEach(() => {
        state.searches = SEARCHES;
    });

    it('dice cuántas veces; si el agente ya lo sabe, basta con mostrarlo', async () => {
        const user = userEvent.setup();
        show();
        expect(await screen.findByText('«factura electrónica»')).toBeTruthy();
        expect(screen.getByText(/4 veces/)).toBeTruthy();
        expect(screen.getByText('Tu agente ya lo sabe: «¿Cuánto tarda un envío?».')).toBeTruthy();
        const put = mockChoose();
        await user.click(screen.getByRole('button', { name: 'Mostrarla: ¿Cuánto tarda un envío?' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(`${base}/items`, { items: [{ id: 'kns_envio', show: true }] }));
    });

    it('si lo que sabe hay que leerlo antes, lo abre para leer', async () => {
        const user = userEvent.setup();
        state.searches = [{ id: 'ccc', query: 'por mayor', times: 2, last_at: null, known: { id: 'kns_mayor', title: 'Precio al por mayor' } }];
        show();
        await user.click(await screen.findByRole('button', { name: 'Mostrarla: Precio al por mayor' }));
        expect(await screen.findByRole('button', { name: 'Mostrarla así' })).toBeTruthy();
    });

    it('se responde ahí mismo y queda en la página; si trae algo interno, lo dice antes', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('button', { name: 'Responder a «factura electrónica»' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('textbox', { name: 'Pregunta' })).toHaveProperty('value', '¿Factura electrónica?');
        expect(within(dialog).getByRole('switch', { name: 'Mostrar en la página de ayuda' }).getAttribute('aria-checked')).toBe('true');
        await user.type(within(dialog).getByRole('textbox', { name: 'Respuesta' }), 'Sí. Pídela a laura@pinturas.test');

        let internal = true;
        const post = vi.spyOn(api, 'post').mockImplementation((path: string) => {
            if (path.endsWith('/agent/knowledge/check')) return Promise.resolve({ conflicts: [] });
            if (internal && path.endsWith('/answer')) return Promise.reject(new ApiError(422, 'validation', 'Lee lo que encontramos antes de mostrarla.', { help: 'Lee lo que encontramos antes de mostrarla.' }, { findings: [EMAIL] }));
            return Promise.resolve({ source: { id: 'kns_9' }, url: `${PAGE_URL}?vista=tok` });
        });
        await user.click(within(dialog).getByRole('button', { name: 'Guardar la respuesta' }));
        expect(await within(dialog).findByText(EMAIL.why)).toBeTruthy();
        expect(within(dialog).getByText('«laura@pinturas.test»')).toBeTruthy();

        internal = false;
        await user.click(within(dialog).getByRole('checkbox', { name: 'Ya lo leí: se puede mostrar así' }));
        await user.click(within(dialog).getByRole('button', { name: 'Guardar la respuesta' }));
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith(`${base}/searches/aaa/answer`, { question: '¿Factura electrónica?', answer: 'Sí. Pídela a laura@pinturas.test', help: { show: true, reviewed: [EMAIL.mark] } }),
        );
        await waitFor(() => expect(toasts()).toContain('Listo: tu agente ya lo sabe.'));
    });

    it('se descarta', async () => {
        const user = userEvent.setup();
        show();
        const post = vi.spyOn(api, 'post').mockResolvedValue({ ok: true, url: `${PAGE_URL}?vista=tok` });
        await user.click(await screen.findByRole('button', { name: 'Descartar «factura electrónica»' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(`${base}/searches/aaa/dismiss`));
        await waitFor(() => expect(screen.queryByText('«factura electrónica»')).toBeNull());
    });
});

describe('en la web', () => {
    it('da el código y dice dónde se prende el botón de los pedidos', async () => {
        show();
        expect(await screen.findByRole('textbox', { name: 'Código para pegar en tu web' })).toHaveProperty('value', '[igr_ayuda]');
        expect(screen.getByRole('link', { name: 'Abrir el plugin' }).getAttribute('href')).toBe('https://pinturas.test/wp-admin/admin.php?page=imagina-growth&tab=onsite');
    });

    it('en una web sin nuestro plugin, un enlace para su menú', async () => {
        state.page = page({ site: { url: 'https://mitienda.com', plugin: null, plugin_site: false, ready: true, needs: '0.1.32' } });
        show();
        expect(await screen.findByRole('textbox', { name: 'Enlace para tu menú' })).toHaveProperty('value', PAGE_URL);
        expect(screen.queryByRole('link', { name: 'Abrir el plugin' })).toBeNull();
        expect(screen.queryByText(/WordPress|Elementor/)).toBeNull();
    });

    it('con un plugin anterior, dice qué versión falta; sin web conectada, no sale', async () => {
        state.page = page({ site: { url: 'https://pinturas.test', plugin: '0.1.30', ready: false, needs: '0.1.32' } });
        show();
        expect(await screen.findByText(/Actualiza el plugin de tu web a la 0\.1\.32/)).toBeTruthy();
        expect(screen.queryByRole('textbox', { name: 'Código para pegar en tu web' })).toBeNull();
        cleanup();
        state.page = page({ site: null });
        show();
        await screen.findByText('Lo que se muestra');
        expect(screen.queryByText('En tu web')).toBeNull();
    });
});

it('quien no puede cambiarla la ve sin botones que no le van a servir', async () => {
    state.page = page({ can_manage: false });
    state.searches = SEARCHES;
    show();
    await screen.findByText('«factura electrónica»');
    for (const name of ['Elegir qué mostrar', 'Más opciones de la página', 'Agregar tema', 'Leer', /^Responder/, /^Descartar/, /^Subir/, 'Cambiar el título y el saludo']) {
        expect(screen.queryByRole('button', { name })).toBeNull();
    }
    expect(screen.getByRole('switch', { name: 'Que salga en Google' })).toHaveProperty('disabled', true);
});
