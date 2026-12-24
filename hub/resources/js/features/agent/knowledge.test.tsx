import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { createMemoryRouter, Link, MemoryRouter, Outlet, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { UnsavedHost } from '@/components/layout/UnsavedHost';
import { TooltipProvider } from '@/components/ui/tooltip';
import { page as helpPage } from '@/features/help-page/fixtures';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { GapsCard, KnowledgeTab } from './KnowledgeTab';
import {
    countWords,
    emptyProfile,
    fileProblem,
    formatBytes,
    hasProcessing,
    type KnowledgeResponse,
    type KnowledgeSource,
    profileMeter,
    profileWords,
    sourceTitles,
    togglePage,
} from './knowledge';

const workspace = {
    id: 'ws_1',
    name: 'Clínica Sonrisa',
    slug: 'sonrisa',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@sonrisa.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function source(patch: Partial<KnowledgeSource>): KnowledgeSource {
    return {
        id: 'kns_1',
        kind: 'faq',
        title: '¿Tienen parqueadero?',
        status: 'ready',
        error: null,
        error_message: null,
        url: null,
        file_name: null,
        bytes: 40,
        question: '¿Tienen parqueadero?',
        body: 'Sí, gratis.',
        chunks: 1,
        words: 6,
        synced_at: '2026-11-29T15:00:00Z',
        updated_at: '2026-11-29T15:00:00Z',
        can_resync: false,
        ...patch,
    };
}

function response(patch: Partial<KnowledgeResponse> = {}): KnowledgeResponse {
    return {
        profile: { scope: 'odontología general', sections: { ...emptyProfile(), about: 'Clínica dental en Manizales.' }, words: 4, max_words: 3000 },
        sources: [
            source({}),
            source({ id: 'kns_2', kind: 'file', title: 'tarifas', file_name: 'tarifas.pdf', bytes: 2_400_000, chunks: 12, can_resync: true }),
            source({ id: 'kns_3', kind: 'web', title: 'https://sonrisa.co/x', url: 'https://sonrisa.co/x', status: 'failed', error: 'http_error', error_message: 'La página no respondió bien.', chunks: 0, synced_at: null, can_resync: true }),
        ],
        usage: { sources: 3, words: 2000, max_sources: 200, max_words: 300000 },
        gaps_open: 1,
        limits: { file_mb: 10, file_types: ['pdf', 'docx', 'txt', 'md'], web_import_pages: 30, profile_words: 3000 },
        site_url: 'https://sonrisa.co',
        can_manage: true,
        ...patch,
    };
}

function wrap(node: ReactNode, at = '/') {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[at]}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

function mockGet(data: KnowledgeResponse) {
    return vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.includes('/agent/knowledge/gaps')) {
            return Promise.resolve({ data: [{ id: 'kng_1', question: '¿Aceptan mascotas?', times: 3, last_asked_at: '2026-11-29T15:00:00Z', status: 'open', source_id: null }] });
        }
        if (path.endsWith('/agent/help-page')) return Promise.resolve(helpPage({}, { on: false }));
        return Promise.resolve(data);
    });
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lo que sabe el agente: lógica', () => {
    it('cuenta palabras como el hub y mide la ficha', () => {
        expect(countWords('¿Hacen envíos a Medellín? Sí, en 2 días.')).toBe(8);
        expect(countWords('')).toBe(0);
        expect(profileWords({ ...emptyProfile(), about: 'Spa en Manizales', offer: 'Limpieza desde $80.000' })).toBe(6);
        expect(profileMeter(300, 3000)).toEqual({ pct: 10, tone: 'ok' });
        expect(profileMeter(2600, 3000).tone).toBe('warning');
        expect(profileMeter(3200, 3000)).toEqual({ pct: 100, tone: 'over' });
    });

    it('revisa el archivo antes de subirlo y muestra su tamaño corto', () => {
        const types = ['pdf', 'docx', 'txt', 'md'];
        expect(fileProblem({ name: 'Tarifas.PDF', size: 1000 }, 10, types)).toBeNull();
        expect(fileProblem({ name: 'hoja.xlsx', size: 1000 }, 10, types)).toBe('type');
        expect(fileProblem({ name: 'sinextension', size: 1000 }, 10, types)).toBe('type');
        expect(fileProblem({ name: 'grande.pdf', size: 11 * 1024 * 1024 }, 10, types)).toBe('size');
        expect(formatBytes(340 * 1024)).toBe('340 KB');
        expect(formatBytes(2_400_000)).toBe('2,3 MB');
    });

    it('fuentes sin repetir, páginas con tope y lista que se pone al día sola', () => {
        expect(sourceTitles([{ id: 'a', title: 'FAQ' }, { id: 'a', title: 'FAQ' }, { id: 'b', title: 'Tarifas' }])).toEqual(['FAQ', 'Tarifas']);
        expect(sourceTitles(undefined)).toEqual([]);
        expect(togglePage(['a'], 'b', 2)).toEqual(['a', 'b']);
        expect(togglePage(['a', 'b'], 'c', 2)).toEqual(['a', 'b']);
        expect(togglePage(['a', 'b'], 'a', 2)).toEqual(['b']);
        expect(hasProcessing([source({ status: 'processing' })])).toBe(true);
        expect(hasProcessing([source({})])).toBe(false);
    });
});

describe('lo que sabe el agente: pantalla', () => {
    it('muestra la ficha con su medidor y la biblioteca con sus estados', async () => {
        mockGet(response());
        render(wrap(<KnowledgeTab store={false} />));

        expect(await screen.findByText('Ocupa ~4 de 3.000 palabras')).toBeInTheDocument();
        // Por qué la ficha va corta es una ayuda «?», no un aviso antes de empezar.
        expect(screen.getByRole('button', { name: 'Así sale barato' })).toBeInTheDocument();
        expect(screen.queryByRole('status')).toBeNull();
        expect(screen.getByLabelText('Servicios principales: desde cuánto, qué incluyen y cuánto duran')).toBeInTheDocument();
        expect(screen.getByLabelText('Qué hace tu negocio')).toHaveValue('Clínica dental en Manizales.');

        const library = screen.getByRole('list', { name: 'Biblioteca' });
        expect(within(library).getAllByRole('listitem')).toHaveLength(3);
        expect(within(library).getByText('tarifas.pdf · 2,3 MB')).toBeInTheDocument();
        expect(within(library).getByText('No se pudo leer')).toBeInTheDocument();
        expect(within(library).getByText('La página no respondió bien.')).toBeInTheDocument();
        // Lo normal no lleva marca: «Lista» en cada fila no decía nada.
        expect(within(library).queryByText('Lista')).toBeNull();
        // Las preguntas sin responder viven en «Por revisar» desde la 0.14.0, no en la biblioteca.
        expect(screen.queryByText('«¿Aceptan mascotas?»')).not.toBeInTheDocument();
    });

    it('una fuente que intenta darle órdenes lo dice y lleva a revisarla; `?fuente=` abre lo que leyó (0.87.0)', async () => {
        const data = response();
        const web = data.sources[2] as KnowledgeSource;
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.endsWith('/sources/kns_3') ? { source: web, chunks: [{ position: 0, heading: 'Envíos', text: 'Llega en 2 días.', tokens: 5 }] } : { ...data, sources: data.sources.map((s) => ({ ...s, hidden_order: s.id === 'kns_3' })) }),
        );
        render(wrap(<KnowledgeTab store={false} />, '/?seccion=conocimiento&fuente=kns_3'));

        const dialog = await screen.findByRole('dialog');
        expect(await within(dialog).findByText('Llega en 2 días.')).toBeInTheDocument();
        await userEvent.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(screen.getAllByText(/Trae un texto que intenta darle órdenes/)).toHaveLength(1);
        expect(screen.getByRole('link', { name: 'Revisarlo' })).toHaveAttribute('href', '/?seccion=revisar&parte=orden');
    });

    it('el medidor sube al escribir, avisa al pasarse y guarda la ficha', async () => {
        mockGet(response({ profile: { scope: null, sections: emptyProfile(), words: 0, max_words: 10 } }));
        const put = vi.spyOn(api, 'put').mockResolvedValue({ profile: { scope: null, sections: { ...emptyProfile(), offer: 'Pinturas desde $45.000' }, words: 3, max_words: 10 } });
        render(wrap(<KnowledgeTab store />));

        const offer = await screen.findByLabelText('Productos o líneas principales');
        const button = () => screen.queryByRole('button', { name: 'Guardar la ficha' });
        expect(button()).toBeNull();
        fireEvent.change(offer, { target: { value: 'Pinturas desde $45.000 el galón' } });
        expect(screen.getByText('Ocupa ~5 de 10 palabras')).toBeInTheDocument();
        const save = screen.getByRole('button', { name: 'Guardar la ficha' });
        expect(save).toBeEnabled();

        fireEvent.change(offer, { target: { value: 'uno dos tres cuatro cinco seis siete ocho nueve diez once' } });
        expect(screen.getByText('Pasa del máximo')).toBeInTheDocument();
        expect(save).toBeDisabled();

        fireEvent.change(offer, { target: { value: 'Pinturas desde $45.000' } });
        await userEvent.click(save);
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[0]).toBe('/api/w/ws_1/agent/knowledge/profile');
        // Solo la parte que cambió, con cómo estaba (0.77.0): lo que otra persona escribió en las demás se queda.
        expect(put.mock.calls[0]?.[1]).toEqual({ draft: true, profile: { offer: 'Pinturas desde $45.000' }, base: { profile: { offer: '' } } });
        await waitFor(() => expect(button()).toBeNull());
    });

    it('«Agregar» junta en un menú lo que se le puede dar, y cada fuente lleva sus opciones en el suyo', async () => {
        mockGet(response());
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        render(wrap(<KnowledgeTab store={false} />));
        await user.click(await screen.findByRole('button', { name: 'Agregar' }));
        const add = await screen.findByRole('menu');
        expect(within(add).getAllByRole('menuitem').map((i) => i.textContent)).toEqual(['Pregunta y respuesta', 'Texto', 'Archivo o foto', 'Página web', 'Traer páginas de mi web']);
        await user.click(within(add).getByRole('menuitem', { name: 'Pregunta y respuesta' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByLabelText('Pregunta')).toHaveValue('');
        await user.click(within(dialog).getByRole('button', { name: 'Cancelar' }));

        const post = vi.spyOn(api, 'post').mockResolvedValue({ source: source({}) });
        await user.click(screen.getByRole('button', { name: 'Opciones de tarifas' }));
        const options = await screen.findByRole('menu');
        expect(within(options).getAllByRole('menuitem').map((i) => i.textContent)).toEqual(['Ver lo que leyó', 'Editar', 'Volver a leer', 'Borrar']);
        await user.click(within(options).getByRole('menuitem', { name: 'Volver a leer' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/knowledge/sources/kns_2/resync'));
    });

    it('una página que un firewall no deja leer dice cómo permitirla, y sin web conectada también se pueden traer', async () => {
        const blocked = source({ id: 'kns_4', kind: 'web', title: 'Precios', url: 'https://sonrisa.co/precios', status: 'failed', error: 'blocked', error_message: 'Tu web no nos dejó leer esta página.' });
        mockGet(response({ sources: [blocked], seen_from: '203.0.113.24', site_url: null }));
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        render(wrap(<KnowledgeTab store={false} />));
        expect(await screen.findByText('Cómo permitir nuestras visitas')).toBeInTheDocument();
        expect(screen.getByLabelText('Nuestra IP')).toHaveValue('203.0.113.24');
        await user.click(screen.getByRole('button', { name: 'Agregar' }));
        await user.click(await screen.findByRole('menuitem', { name: 'Traer páginas de mi web' }));
        expect(within(await screen.findByRole('dialog')).getByLabelText('Dirección de tu web')).toHaveFocus();
        cleanup();
        // Quien solo mira no la puede arreglar: ve el motivo, no los pasos.
        mockGet(response({ sources: [blocked], can_manage: false }));
        render(wrap(<KnowledgeTab store={false} />));
        expect(await screen.findByText('Tu web no nos dejó leer esta página.')).toBeInTheDocument();
        expect(screen.queryByText('Cómo permitir nuestras visitas')).not.toBeInTheDocument();
    });

    it('irse con la ficha a medio escribir pregunta antes: no se pierde', async () => {
        mockGet(response());
        const router = createMemoryRouter(
            [
                {
                    element: (
                        <>
                            <Link to="/?parte=reglas">Reglas</Link>
                            <Outlet />
                            <UnsavedHost />
                        </>
                    ),
                    children: [{ path: '/', element: <KnowledgeTab store={false} /> }],
                },
            ],
            { initialEntries: ['/'] },
        );
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <TooltipProvider>
                        <RouterProvider router={router} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </QueryClientProvider>,
        );
        fireEvent.change(await screen.findByLabelText('Qué hace tu negocio'), { target: { value: 'Clínica dental y ortodoncia en Manizales.' } });
        await userEvent.click(screen.getByRole('link', { name: 'Reglas' }));
        expect(await screen.findByRole('alertdialog', { name: 'Tienes cambios sin guardar' })).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Seguir editando' }));
        expect(screen.getByLabelText('Qué hace tu negocio')).toHaveValue('Clínica dental y ortodoncia en Manizales.');
        expect(router.state.location.search).toBe('');
    });

    it('las preguntas sin responder: cuántas veces y responder una la deja como pregunta y respuesta (revisando que no choque)', async () => {
        mockGet(response());
        const post = vi
            .spyOn(api, 'post')
            .mockImplementation((path: string) => Promise.resolve(path.endsWith('/agent/knowledge/check') ? { conflicts: [] } : { gap: {}, source: {} }));
        render(wrap(<GapsCard open={1} canManage />));

        expect(await screen.findByText('«¿Aceptan mascotas?»')).toBeInTheDocument();
        expect(screen.getByText(/3 veces/)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Responder' }));
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByLabelText('Pregunta')).toHaveValue('¿Aceptan mascotas?');
        await userEvent.type(within(dialog).getByLabelText('Respuesta'), 'Sí, pequeñas y con correa.');
        await userEvent.click(within(dialog).getByRole('button', { name: 'Guardar la respuesta' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/knowledge/check', { text: 'Sí, pequeñas y con correa.', question: '¿Aceptan mascotas?', ref: null }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/knowledge/gaps/kng_1/answer', { question: '¿Aceptan mascotas?', answer: 'Sí, pequeñas y con correa.' }));
    });

    it('quien no administra la bandeja solo mira', async () => {
        mockGet(response({ can_manage: false }));
        render(wrap(<KnowledgeTab store={false} />));
        expect(await screen.findByText('Ocupa ~4 de 3.000 palabras')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Guardar la ficha' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Agregar' })).not.toBeInTheDocument();
        expect(screen.getByLabelText('Qué hace tu negocio')).toBeDisabled();
    });
});
