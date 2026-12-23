import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { createMemoryRouter, Outlet, RouterProvider, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { UnsavedHost } from '@/components/layout/UnsavedHost';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import type { TemplateDetail, TemplateInput } from '../api';
import { NewTemplateRoute } from '../NewTemplateRoute';
import { TemplateEditorPage } from '../TemplateEditorPage';

/* La cabecera del editor en el celular y «en blanco» sin crear nada hasta guardar (0.84.0). */

const workspace = {
    id: 'ws_1', name: 'Pinturas del Eje', account_id: 'acc_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'marketing',
    abilities: ['viewWorkspace', 'manageMarketing'] as Ability[], connections: { channels: ['whatsapp'] },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', email: 'l@pinturas.co', locale: 'es-CO' }, workspaces: [workspace] } as unknown as Me;

const wa = {
    id: 'tpl_1', channel: 'whatsapp', name: 'Carrito abandonado · recordatorio por WhatsApp', category: 'marketing', subject: null, excerpt: 'Hola', status: 'draft', library_key: null, wa_template_name: null,
    wa_status: null, wa_rejected_reason: null, wa_change: null, created_at: null, updated_at: null, revision: 'r1', preheader: null, body_mjml: null, body_html: null, body_text: 'Hola, tu pedido salió.',
    sms_allow_multipart: false, sms_limits: null, editor_state: null, wa_template_id: null, variables: {}, wa_compose: { footer: null, buttons: [] }, wa_numbers: { official: false, text_only: true }, checks: [],
} as unknown as TemplateDetail;

let stored: TemplateDetail;
let created: TemplateInput[];
let patches: TemplateInput[];
let submits: string[];
let failSubmit: boolean;

beforeEach(() => {
    stored = wa;
    created = [];
    patches = [];
    submits = [];
    failSubmit = false;
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string | Request, init?: RequestInit) => {
            const path = typeof url === 'string' ? url : url.url;
            const json = (body: unknown, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
            const data = typeof init?.body === 'string' ? (JSON.parse(init.body) as TemplateInput) : {};
            if (path.endsWith('/templates') && init?.method === 'POST') {
                created.push(data);
                stored = { ...wa, ...data, id: 'tpl_9', revision: 'n1' };
                return json(stored, 201);
            }
            if (init?.method === 'PATCH') {
                patches.push(data);
                stored = { ...stored, ...data, revision: `${stored.revision ?? ''}+` };
                return json(stored);
            }
            if (path.endsWith('/whatsapp/submit')) {
                submits.push(path);
                if (failSubmit) return json({ error: 'server_error', message: 'Meta no respondió. Intenta otra vez.' }, 502);
                stored = { ...stored, status: 'ready' };
                return json({ ...stored, whatsapp_submission: { status: 'text_only', message: 'Lista.' } });
            }
            if (path.includes('/templates/blank')) return json({ ...wa, id: '', name: '', body_text: null, excerpt: null, revision: null });
            if (/\/templates\/tpl_\d$/.test(path)) return json(stored);
            if (path.endsWith('/templates/variables')) return json({ groups: [] });
            return json({ data: [] });
        }),
    );
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const onPhone = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('max-width'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));

function Where() {
    return <p data-testid="where">{useLocation().pathname}</p>;
}

function mount(path: string) {
    const router = createMemoryRouter(
        [
            {
                path: '/w/:ws',
                element: (
                    <>
                        <Where />
                        <Outlet />
                        <UnsavedHost />
                    </>
                ),
                children: [
                    { path: 'plantillas/nueva', element: <NewTemplateRoute /> },
                    { path: 'plantillas/:templateId', element: <TemplateEditorPage /> },
                    { path: 'flujos/:id', element: <p>La automatización</p> },
                ],
            },
        ],
        { initialEntries: [`/w/ws_1/${path}`] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

const body = () => screen.findByLabelText<HTMLTextAreaElement>('Texto del mensaje');
const where = () => screen.getByTestId('where').textContent;

describe('la cabecera del editor en el celular', () => {
    it('deja a la vista solo la acción principal y lo demás en «Más acciones»', async () => {
        onPhone();
        mount('plantillas/tpl_1');
        fireEvent.change(await body(), { target: { value: 'Hola, tu pedido va en camino.' } });
        const actions = screen.getByRole('group', { name: 'Acciones de la plantilla' });
        expect(within(actions).getAllByRole('button').map((b) => b.textContent || b.getAttribute('aria-label'))).toEqual(['Guardar y dejar lista', 'Más acciones']);
        fireEvent.keyDown(within(actions).getByRole('button', { name: 'Más acciones' }), { key: 'Enter' });
        expect(screen.getAllByRole('menuitem').map((m) => m.textContent)).toEqual(['Guardar cambios', 'Enviarme una prueba']);
        fireEvent.click(screen.getByRole('menuitem', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patches.at(-1)?.body_text).toBe('Hola, tu pedido va en camino.'));
    });

    it('el nombre se lee completo: ocupa las líneas que necesite', async () => {
        onPhone();
        mount('plantillas/tpl_1');
        const name = await screen.findByLabelText<HTMLTextAreaElement>('Nombre');
        expect(name.tagName).toBe('TEXTAREA');
        fireEvent.change(name, { target: { value: 'Recordatorio\nde pago' } });
        expect(name.value).toBe('Recordatorio de pago');
    });
});

describe('lo que no hace nada no sale', () => {
    it('sin cambios no hay «Guardar», y una que ya quedó lista no pide dejarla lista otra vez', async () => {
        stored = { ...wa, status: 'ready' };
        mount('plantillas/tpl_1');
        await body();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Guardar y dejar lista' })).toBeNull();
        fireEvent.change(await body(), { target: { value: 'Hola, tu pedido va en camino.' } });
        expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeTruthy();
    });
});

describe('una plantilla en blanco', () => {
    it('no se crea al abrirla: nace con el primer guardado y con su nombre', async () => {
        mount('plantillas/nueva?canal=whatsapp');
        fireEvent.change(await body(), { target: { value: 'Hola, ¡llegó lo nuevo!' } });
        expect(created).toEqual([]);

        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(await screen.findByText('Ponle un nombre para reconocerla después.')).toBeTruthy();
        expect(created).toEqual([]);

        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Lo nuevo' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(where()).toBe('/w/ws_1/plantillas/tpl_9'));
        expect(created).toHaveLength(1);
        expect(created[0]).toMatchObject({ channel: 'whatsapp', name: 'Lo nuevo', body_text: 'Hola, ¡llegó lo nuevo!' });
        expect((await body()).value).toBe('Hola, ¡llegó lo nuevo!');
    });

    it('al guardarla vuelve a donde se vino', async () => {
        mount(`plantillas/nueva?canal=whatsapp&nombre=Bienvenida&volver=${encodeURIComponent('/w/ws_1/flujos/fl_1')}`);
        expect((await screen.findByLabelText<HTMLTextAreaElement>('Nombre')).value).toBe('Bienvenida');
        expect(screen.getByRole('link', { name: 'Volver a la automatización' }).getAttribute('href')).toBe('/w/ws_1/flujos/fl_1');
        fireEvent.change(await body(), { target: { value: 'Hola, ¡bienvenida!' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar y dejar lista' }));
        expect(await screen.findByText('La automatización')).toBeTruthy();
        expect(created).toHaveLength(1);
        expect(submits).toEqual(['/api/w/ws_1/templates/tpl_9/whatsapp/submit']);
    });

    it('si falla al dejarla lista, el segundo intento no crea otra', async () => {
        failSubmit = true;
        mount('plantillas/nueva?canal=whatsapp&nombre=Bienvenida');
        fireEvent.change(await body(), { target: { value: 'Hola, ¡bienvenida!' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar y dejar lista' }));
        await waitFor(() => expect(submits).toHaveLength(1));
        failSubmit = false;
        await waitFor(() => expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Guardar y dejar lista' }).disabled).toBe(false));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar y dejar lista' }));
        await waitFor(() => expect(submits).toHaveLength(2));
        expect(created).toHaveLength(1);
    });
});
