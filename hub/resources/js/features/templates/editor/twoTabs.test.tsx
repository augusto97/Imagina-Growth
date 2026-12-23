import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, Link, Outlet, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Ability, Me, Workspace } from '@/api/types';
import { UnsavedHost } from '@/components/layout/UnsavedHost';
import { MessageEditor } from '@/features/campaigns/MessageEditor';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import type { TemplateDetail, TemplateInput } from '../api';
import { TemplateEditorPage } from '../TemplateEditorPage';

/* Dos pestañas con la misma plantilla, y el cambio de una de WhatsApp aprobada (0.78.0). */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas del Eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'marketing',
    abilities: ['viewWorkspace', 'manageMarketing'] as Ability[],
    connections: { channels: ['whatsapp'] },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Laura', email: 'l@pinturas.co', locale: 'es-CO' }, workspaces: [workspace] } as unknown as Me;

const sms = {
    id: 'tpl_1', channel: 'sms', name: 'Aviso', category: 'utility', subject: null, excerpt: 'Hola', status: 'ready', library_key: null, wa_template_name: null, wa_status: null,
    wa_rejected_reason: null, created_at: null, updated_at: null, revision: 'r1', preheader: null, body_mjml: null, body_html: null, body_text: 'Tu pedido salió.',
    sms_allow_multipart: false, sms_limits: null, editor_state: null, wa_template_id: null, variables: {}, wa_compose: null, wa_numbers: null, checks: [],
} as unknown as TemplateDetail;

/** El hub: guarda la plantilla y, con una huella vieja, responde que cambió. */
let stored: TemplateDetail;
let patches: TemplateInput[];

beforeEach(() => {
    patches = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string | Request, init?: RequestInit) => {
            const path = typeof url === 'string' ? url : url.url;
            const json = (body: unknown, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
            if (init?.method === 'PATCH') {
                const data = JSON.parse(init.body as string) as TemplateInput;
                patches.push(data);
                if (data.base_revision !== undefined && data.base_revision !== stored.revision) {
                    return json({ error: 'validation', message: 'Cambió.', details: { revision: ['Alguien guardó otros cambios aquí.'] }, errors: { revision: ['Alguien guardó otros cambios aquí.'] } }, 422);
                }
                stored = { ...stored, ...data, revision: `${stored.revision ?? ''}+` };
                return json(stored);
            }
            if (/\/templates\/tpl_1$/.test(path)) return json(stored);
            if (path.endsWith('/templates/variables')) return json({ groups: [] });
            return json({ data: [] });
        }),
    );
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

function mount(element: 'page' | 'campaign') {
    const router = createMemoryRouter(
        [
            {
                path: '/w/:ws',
                element: (
                    <>
                        <Link to="/w/ws_1/clientes">Clientes</Link>
                        <Outlet />
                        <UnsavedHost />
                    </>
                ),
                children: [
                    { path: 'clientes', element: <p>Lista de clientes</p> },
                    { path: 'plantillas/:templateId', element: element === 'page' ? <TemplateEditorPage /> : <MessageEditor templateId="tpl_1" canManage onDirtyChange={() => undefined} /> },
                ],
            },
        ],
        { initialEntries: ['/w/ws_1/plantillas/tpl_1'] },
    );
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}
const text = () => screen.findByDisplayValue('Tu pedido salió.');

describe.each(['page', 'campaign'] as const)('dos pestañas con el mismo mensaje (%s)', (where) => {
    it('no guarda encima en silencio: deja ver lo de ahora', async () => {
        stored = sms;
        mount(where);
        fireEvent.change(await text(), { target: { value: 'Lo mío.' } });
        stored = { ...sms, body_text: 'Lo de la otra pestaña.', revision: 'r2' };
        fireEvent.click(screen.getByRole('button', { name: /^Guardar/ }));
        expect(await screen.findByRole('alertdialog')).toBeTruthy();
        expect(patches[0]?.base_revision).toBe('r1');
        expect(stored.body_text).toBe('Lo de la otra pestaña.');

        fireEvent.click(screen.getByRole('button', { name: 'Ver lo que hay ahora' }));
        expect(await screen.findByDisplayValue('Lo de la otra pestaña.')).toBeTruthy();
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    });

    it('o guarda lo mío encima si lo elijo, y lo siguiente ya no pregunta', async () => {
        stored = sms;
        mount(where);
        fireEvent.change(await text(), { target: { value: 'Lo mío.' } });
        stored = { ...sms, body_text: 'Lo de la otra pestaña.', revision: 'r2' };
        fireEvent.click(screen.getByRole('button', { name: /^Guardar/ }));
        await screen.findByRole('alertdialog');
        fireEvent.click(screen.getByRole('button', { name: 'Guardar lo mío encima' }));
        await waitFor(() => expect(stored.body_text).toBe('Lo mío.'));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());

        fireEvent.change(screen.getByDisplayValue('Lo mío.'), { target: { value: 'Lo mío, dos.' } });
        fireEvent.click(screen.getByRole('button', { name: /^Guardar/ }));
        await waitFor(() => expect(stored.body_text).toBe('Lo mío, dos.'));
        expect(patches.at(-1)?.base_revision).toBe('r2+');
    });
});

describe('salir de la plantilla con cambios sin guardar', () => {
    it('ofrece guardar antes de salir (0.84.0)', async () => {
        stored = sms;
        mount('page');
        fireEvent.change(await text(), { target: { value: 'Tu pedido va en camino.' } });
        fireEvent.click(screen.getByRole('link', { name: 'Clientes' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Guardar y salir' }));
        expect(await screen.findByText('Lista de clientes')).toBeTruthy();
        expect(stored.body_text).toBe('Tu pedido va en camino.');
    });

    it('si no se pudo guardar, se queda y pregunta qué hacer con lo de la otra pestaña', async () => {
        stored = sms;
        mount('page');
        fireEvent.change(await text(), { target: { value: 'Lo mío.' } });
        stored = { ...sms, body_text: 'Lo de la otra pestaña.', revision: 'r2' };
        fireEvent.click(screen.getByRole('link', { name: 'Clientes' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Guardar y salir' }));
        expect(await screen.findByRole('button', { name: 'Ver lo que hay ahora' })).toBeTruthy();
        expect(screen.queryByText('Lista de clientes')).toBeNull();
    });
});

describe('cambiar una de WhatsApp aprobada', () => {
    const wa = { ...sms, channel: 'whatsapp', body_text: 'Hola, vuelve.', wa_template_id: 'WA1', wa_status: 'APPROVED', variables: { body: { 1: 'x' } }, wa_compose: { footer: null, buttons: [] }, wa_numbers: { official: true, text_only: false } } as TemplateDetail;

    it('mientras Meta revisa el cambio dice que sigue saliendo el de antes y no deja mandar otro', async () => {
        stored = { ...wa, wa_change: { status: 'PENDING', rejected_reason: null, rejected_text: null, rejected_advice: null } };
        mount('page');
        expect(await screen.findByText('Meta está revisando el cambio')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Enviar a Meta' })).toBeNull();
    });

    it('si lo rechazó lo dice, y al guardar no toca lo que está enlazado en Meta', async () => {
        stored = { ...wa, wa_change: { status: 'REJECTED', rejected_reason: 'INVALID_FORMAT', rejected_text: 'El formato no es válido.', rejected_advice: 'Cambia el formato.' } };
        mount('page');
        expect(await screen.findByText('Meta no aprobó el cambio: sigue saliendo el mensaje de antes')).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Enviar a Meta' }).disabled).toBe(false);
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Regreso' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(patches).toHaveLength(1));
        expect(patches[0]).not.toHaveProperty('wa_template_id');
        expect(patches[0]).not.toHaveProperty('variables');
    });
});
