import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { KnowledgeResponse } from '@/features/agent/knowledge';
import { KnowledgeTab } from '@/features/agent/KnowledgeTab';
import { postMultipart } from '@/features/contacts/api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { EMAIL, ITEMS, knowledge, me, page, PAGE_URL, workspace } from './fixtures';
import type { HelpPage } from './types';

vi.mock('@/features/contacts/api', async (original) => ({ ...(await original<typeof import('@/features/contacts/api')>()), postMultipart: vi.fn() }));

/*
 * La página de ayuda desde la ficha y la biblioteca (0.91.0): cada respuesta dice si está ahí, y un solo «Guardar» sirve para las dos cosas.
 */

const base = '/api/w/ws_1/agent/help-page';
const posted = (call = 0) => [...(vi.mocked(postMultipart).mock.calls[call]?.[1] as FormData).entries()].filter(([key]) => key.startsWith('help')).map(([key, value]) => [key, value]);
const toasts = () => useToasts.getState().toasts.map((t) => t.title);

function show(data: KnowledgeResponse = knowledge(), help: HelpPage = page()) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        const one = /help-page\/items\/(.+)$/.exec(path)?.[1];
        if (one) return Promise.resolve({ item: { ...ITEMS.find((i) => i.id === one), body: 'Un año. Escribe a laura@pinturas.test' } });
        if (path.endsWith('/help-page')) return Promise.resolve(help);
        return Promise.resolve(data);
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/w/ws_1/bandeja/agente?seccion=conocimiento']}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <KnowledgeTab store />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const menu = async (user: ReturnType<typeof userEvent.setup>, title: string) => user.click(await screen.findByRole('button', { name: `Opciones de ${title}` }));

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    vi.mocked(postMultipart).mockReset().mockResolvedValue({ source: {} });
    vi.spyOn(api, 'post').mockResolvedValue({ conflicts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('en la biblioteca', () => {
    it('cada respuesta dice si está en la página, si falta leerla o si la página no está publicada', async () => {
        show();
        const row = async (title: string) => within((await screen.findByText(title)).closest('li') as HTMLElement);
        expect((await row('¿Puedo pagar con Nequi?')).getByText('En la página de ayuda')).toBeTruthy();
        expect((await row('¿Qué garantía tienen?')).getByText('Página de ayuda: por leer')).toBeTruthy();
        expect((await row('Precio al por mayor')).queryByText(/ágina de ayuda/)).toBeNull();
        cleanup();

        const data = knowledge();
        const sources = data.sources.map((source) => ({ ...source, help: source.help ? { ...source.help, url: null } : null }));
        show({ ...data, sources });
        expect((await row('¿Puedo pagar con Nequi?')).getByText('En la página de ayuda, sin publicar')).toBeTruthy();
    });

    it('desde su menú se ve, se quita con «Deshacer» o se muestra', async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(api, 'put').mockResolvedValue({ pending: [], items: [], counts: { on: 1, held: 1, off: 3 } });
        show();
        await menu(user, '¿Puedo pagar con Nequi?');
        expect((await screen.findByRole('menuitem', { name: 'Ver en la página de ayuda' })).getAttribute('href')).toBe(`${PAGE_URL}/puedo-pagar-con-nequi`);
        await user.click(screen.getByRole('menuitem', { name: 'Quitar de la página de ayuda' }));
        await waitFor(() => expect(put).toHaveBeenCalledWith(`${base}/items`, { items: [{ id: 'kns_nequi', show: false }] }));
        await waitFor(() => expect(toasts()).toContain('Ya no se ve en la página de ayuda. Tu agente la sigue sabiendo.'));
        useToasts.getState().toasts.find((x) => x.action)?.action?.onClick();
        await waitFor(() => expect(put).toHaveBeenLastCalledWith(`${base}/items`, { items: [{ id: 'kns_nequi', show: true }] }));

        await menu(user, 'Precio al por mayor');
        expect(screen.queryByRole('menuitem', { name: 'Ver en la página de ayuda' })).toBeNull();
        await user.click(await screen.findByRole('menuitem', { name: 'Mostrar en la página de ayuda' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByRole('switch', { name: 'Mostrar en la página de ayuda' }).getAttribute('aria-checked')).toBe('true');
    });

    it('un archivo o una página web no se ofrecen para la página', async () => {
        const user = userEvent.setup();
        const data = knowledge();
        show({ ...data, sources: [{ ...(data.sources[0] as KnowledgeResponse['sources'][number]), id: 'kns_pdf', kind: 'file', title: 'Tarifas', file_name: 'tarifas.pdf', question: null, body: null, help: null }] });
        await menu(user, 'Tarifas');
        expect(await screen.findByRole('menuitem', { name: 'Editar' })).toBeTruthy();
        expect(screen.queryByRole('menuitem', { name: /ágina de ayuda/ })).toBeNull();
    });

    it('borrar una que se muestra dice que también sale de la página', async () => {
        const user = userEvent.setup();
        show();
        await menu(user, '¿Puedo pagar con Nequi?');
        await user.click(await screen.findByRole('menuitem', { name: 'Borrar' }));
        expect(within(await screen.findByRole('alertdialog')).getByText(/También sale de la página de ayuda\./)).toBeTruthy();
        await user.keyboard('{Escape}');
        await menu(user, 'Precio al por mayor');
        await user.click(await screen.findByRole('menuitem', { name: 'Borrar' }));
        expect(within(await screen.findByRole('alertdialog')).queryByText(/ágina de ayuda/)).toBeNull();
    });
});

describe('al escribir una respuesta', () => {
    const write = async (user: ReturnType<typeof userEvent.setup>) => {
        await user.click(await screen.findByRole('button', { name: 'Agregar' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Pregunta y respuesta' }));
        const dialog = await screen.findByRole('dialog');
        await user.type(within(dialog).getByRole('textbox', { name: 'Pregunta' }), '¿Qué garantía tiene?');
        await user.type(within(dialog).getByRole('textbox', { name: 'Respuesta' }), 'Un año.');
        return dialog;
    };

    it('nace sin mostrarse, y sin tocar el interruptor no se manda nada de la página', async () => {
        const user = userEvent.setup();
        show();
        const dialog = await write(user);
        expect(within(dialog).getByRole('switch', { name: 'Mostrar en la página de ayuda' }).getAttribute('aria-checked')).toBe('false');
        expect(within(dialog).queryByRole('combobox', { name: 'Tema' })).toBeNull();
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(posted()).toEqual([]);
    });

    it('se muestra con el mismo «Guardar»: el tema lo pone el hub o la persona', async () => {
        const user = userEvent.setup();
        show();
        const dialog = await write(user);
        await user.click(within(dialog).getByRole('switch', { name: 'Mostrar en la página de ayuda' }));
        const topic = within(dialog).getByRole('combobox', { name: 'Tema' });
        expect(topic).toHaveProperty('value', '');
        await user.selectOptions(topic, 'Cambios y devoluciones');
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(postMultipart).toHaveBeenCalledTimes(1));
        expect(posted()).toEqual([['help[show]', '1'], ['help[topic]', 'cambios']]);
    });

    it('lo que parece interno se dice antes de guardar nada; se corrige o se acepta', async () => {
        const user = userEvent.setup();
        show();
        const dialog = await write(user);
        await user.click(within(dialog).getByRole('switch', { name: 'Mostrar en la página de ayuda' }));
        vi.mocked(postMultipart).mockRejectedValueOnce(new ApiError(422, 'validation', 'Lee lo que encontramos antes de mostrarla.', { help: 'Lee lo que encontramos antes de mostrarla.' }, { findings: [EMAIL] }));
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        expect(await within(dialog).findByText(EMAIL.why)).toBeTruthy();
        // El foco va a lo que hay que mirar: en el celular queda debajo de lo que se ve.
        await waitFor(() => expect(document.activeElement).toBe(within(dialog).getByRole('group', { name: 'Antes de mostrarla, mira esto:' })));
        await user.click(within(dialog).getByRole('checkbox', { name: 'Ya lo leí: se puede mostrar así' }));
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(posted(1)).toEqual([['help[show]', '1'], ['help[reviewed][]', EMAIL.mark]]);
    });

    it('una que dejó de verse dice por qué desde que se abre', async () => {
        const user = userEvent.setup();
        show();
        await menu(user, '¿Qué garantía tienen?');
        await user.click(await screen.findByRole('menuitem', { name: 'Editar' }));
        const dialog = await screen.findByRole('dialog');
        expect(await within(dialog).findByText(EMAIL.why)).toBeTruthy();
        expect(document.activeElement).not.toBe(within(dialog).getByRole('group', { name: 'Antes de mostrarla, mira esto:' }));
        expect(within(dialog).getByText('Dejó de verse en la página de ayuda hasta que alguien la lea.')).toBeTruthy();
        expect(within(dialog).getByRole('combobox', { name: 'Tema' })).toHaveProperty('value', 'cambios');
    });

    it('si reemplaza a una que se mostraba, dice que tomó su lugar', async () => {
        const user = userEvent.setup();
        show();
        const dialog = await write(user);
        vi.mocked(postMultipart).mockResolvedValueOnce({ source: { help: { state: 'on', topic: 'pagos', url: `${PAGE_URL}/puedo-pagar-con-nequi` } } });
        await user.click(within(dialog).getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(toasts()).toContain('Tomó el lugar de la que mostrabas en la página de ayuda.'));
    });
});

describe('en la ficha', () => {
    it('una política que se muestra lo dice y, al cambiarla, cuándo cambia allá; una que falta leer lleva a leerla', async () => {
        const user = userEvent.setup();
        show(knowledge({ help_profile: { shipping: { state: 'on', topic: 'envios', url: `${PAGE_URL}/envios` }, returns: { state: 'held', topic: 'cambios', url: null } } }));
        const shipping = await screen.findByRole('textbox', { name: /envío/i });
        const line = document.getElementById(shipping.getAttribute('aria-describedby') ?? '');
        expect(line?.textContent).toBe('En la página de ayuda. Verla');
        expect(within(line as HTMLElement).getByRole('link', { name: 'Verla' }).getAttribute('href')).toBe(`${PAGE_URL}/envios`);
        await user.type(shipping, ' y a San Andrés');
        expect(line?.textContent).toBe('Está en la página de ayuda: este cambio sale ahí cuando publiques los cambios del agente. Verla');
        expect(screen.getByText(/falta leerla/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Leerla' }).getAttribute('href')).toBe('/w/ws_1/bandeja/agente?seccion=conocimiento&parte=ayuda');
    });

    it('sin políticas en la página, la ficha no dice nada', async () => {
        show(knowledge({ help_profile: [] }));
        await screen.findByRole('textbox', { name: /envío/i });
        expect(screen.queryByText(/^En la página de ayuda\./)).toBeNull();
    });
});
