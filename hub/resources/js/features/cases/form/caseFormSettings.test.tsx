import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/i18n';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { CaseSettingsPage } from '../CaseSettingsPage';
import type { CaseFormInfo, CaseFormValues, CaseNews } from './types';

/*
 * Lo que el dueño prende y ajusta de la página donde un cliente deja su caso (0.91.0): nada se guarda sin tocar «Guardar cambios», la vista previa muestra
 * lo que está sin guardar, y cada cosa que falta trae su botón.
 */

const news = (wa: Partial<CaseNews['whatsapp']> = {}, email: Partial<CaseNews['email']> = {}): CaseNews => ({
    whatsapp: { status: 'missing', number: '+57 300 0000000', template: null, reason: null, advice: null, ...wa },
    email: { status: 'own', from: 'hola@tienda.co', ...email },
});
const off: CaseFormValues = { on: false, title: null, intro: null, index: false, chat: false };
const page = (over: Partial<CaseFormInfo> = {}): CaseFormInfo => ({
    settings: off, default_title: 'Peticiones, quejas y reclamos', limits: { title: 80, intro: 500 }, kinds: [{ value: 'claim', label: 'Reclamo', help: '' }], url: 'https://go.test/p/pk_1/pqr',
    lost_url: 'https://go.test/p/pk_1/pqr/mi-caso', qr: 'data:image/svg+xml;base64,AA==', authority: { name: 'Superintendencia de Industria y Comercio', url: 'https://www.sic.gov.co/' },
    chat: { live: true, plugin: '0.1.32', old_sites: [] }, site: null, news: news(), ...over,
});

let info: CaseFormInfo;

function show() {
    const workspace = { id: 'ws_1', name: 'Tienda Café', country: 'CO', timezone: 'America/Bogota', locale: 'es-CO', settings: {}, role: 'owner', abilities: ['manageInbox'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/w/ws_1/casos/formulario']}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <CaseSettingsPage />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const frame = () => document.querySelector('iframe');
const toasts = () => useToasts.getState().toasts.map((x) => x.title);

describe('La página para recibir casos', () => {
    let patch: MockInstance<typeof api.patch>;
    let post: MockInstance<typeof api.post>;
    const previews = () => post.mock.calls.filter(([path]) => path.endsWith('/preview')).map(([, values]) => values as CaseFormValues);

    beforeEach(() => {
        info = page();
        vi.spyOn(api, 'get').mockImplementation(() => Promise.resolve(info));
        patch = vi.spyOn(api, 'patch').mockImplementation((_, values) => Promise.resolve({ ...info, settings: values as CaseFormValues }));
        post = vi.spyOn(api, 'post').mockImplementation((path) =>
            Promise.resolve(path.endsWith('/preview') ? { url: 'https://hub.test/p/pk_1/pqr?vista=abc', sample_url: 'https://hub.test/p/pk_1/pqr/ejemplo?vista=abc' } : { news: news({ status: 'pending' }) }),
        );
        useToasts.setState({ toasts: [] });
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('se prende al guardar, y desde ahí el enlace se puede abrir', async () => {
        const user = userEvent.setup();
        show();
        const on = await screen.findByRole('switch', { name: 'Recibir casos en esta página' });
        expect(on.getAttribute('aria-checked')).toBe('false');
        expect(screen.getByText('El enlace abre cuando la prendas y guardes.')).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'Abrir la página' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();

        await user.click(on);
        expect(patch).not.toHaveBeenCalled();
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(patch.mock.calls).toEqual([['/api/w/ws_1/cases/form', { ...off, on: true }]]);
        expect((await screen.findByRole('link', { name: 'Abrir la página' })).getAttribute('href')).toBe('https://go.test/p/pk_1/pqr');
        expect(toasts()).toEqual(['La página ya recibe casos']);
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
    });

    it('la vista previa muestra lo que está sin guardar y un caso de ejemplo, y no deja enviar nada', async () => {
        const user = userEvent.setup();
        show();
        await waitFor(() => expect(frame()?.getAttribute('src')).toBe('https://hub.test/p/pk_1/pqr?vista=abc'));
        expect(frame()?.getAttribute('sandbox')).toBe('');
        await user.type(screen.getByRole('textbox', { name: /^Título/ }), '  Cuéntanos qué pasó ');
        await waitFor(() => expect(previews().at(-1)).toEqual({ ...off, title: 'Cuéntanos qué pasó' }), { timeout: 3000 });
        await user.click(screen.getByRole('radio', { name: 'Un caso' }));
        expect(frame()?.getAttribute('src')).toBe('https://hub.test/p/pk_1/pqr/ejemplo?vista=abc');
        expect(patch).not.toHaveBeenCalled();

        await user.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(screen.getByRole<HTMLInputElement>('textbox', { name: /^Título/ }).value).toBe('');
    });

    it('si no se pudo guardar lo dice y lo escrito sigue ahí', async () => {
        const user = userEvent.setup();
        patch.mockRejectedValue(new ApiError(422, 'validation', 'No', { title: 'El título es muy largo.' }));
        show();
        const title = await screen.findByRole<HTMLInputElement>('textbox', { name: /^Título/ });
        await user.type(title, 'Otro');
        await user.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(toasts()).toEqual(['El título es muy largo.']));
        expect(title.value).toBe('Otro');
        expect(screen.getByRole('button', { name: 'Guardar cambios' })).toBeTruthy();
    });

    it('pide la aprobación del mensaje de WhatsApp ahí mismo, y si Meta no lo recibe dice por qué', async () => {
        const user = userEvent.setup();
        post.mockImplementationOnce(() => Promise.resolve({ url: 'https://hub.test/a', sample_url: 'https://hub.test/b' }));
        post.mockImplementationOnce(() => Promise.reject(new ApiError(422, 'validation', 'No', { template: 'Meta no aceptó la plantilla: Ya existe' })));
        show();
        const ask = await screen.findByRole('button', { name: 'Pedir la aprobación' });
        await waitFor(() => expect(frame()).toBeTruthy());
        await user.click(ask);
        expect((await screen.findByRole('alert')).textContent).toBe('Meta no aceptó la plantilla: Ya existe');
        await user.click(ask);
        expect(await screen.findByText('Meta está revisando el mensaje de WhatsApp. Suele tardar unos minutos.')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Pedir la aprobación' })).toBeNull();
        expect(toasts()).toEqual(['Lo enviamos a Meta para que lo apruebe']);
    });

    it.each([
        ['none', 'none', 'No tienes un WhatsApp conectado.', 'Conectar WhatsApp', '/w/ws_1/conexiones?tarjeta=whatsapp', true],
        ['rejected', 'own', /^Meta no aprobó el mensaje de WhatsApp: el formato no es válido\./, 'Corregir el mensaje', '/w/ws_1/plantillas/tpl_1', false],
        ['paused', 'own', /^Meta pausó el mensaje/, 'Abrirlo en Plantillas', '/w/ws_1/plantillas/tpl_1', false],
        ['approved', 'own', 'Le llega un WhatsApp desde +57 300 0000000 con el mensaje «Novedad de tu caso».', null, null, false],
        ['unofficial', 'own', 'Le llega un WhatsApp desde +57 300 0000000.', null, null, false],
    ] as const)('con el WhatsApp en «%s» y el correo en «%s» dice qué pasa y qué sigue', async (status, email, text, action, to, nothing) => {
        const template = status === 'none' || status === 'unofficial' ? null : { id: 'tpl_1', name: 'Novedad de tu caso' };
        info = page({ news: news({ status, template, reason: status === 'rejected' ? 'el formato no es válido' : null }, { status: email }) });
        show();
        const line = within((await screen.findByText(text)).closest('li') as HTMLElement);
        expect(line.queryByRole('link')?.textContent ?? null).toBe(action);
        expect(line.queryByRole('link')?.getAttribute('href') ?? null).toBe(to);
        expect(screen.queryByText(/^Hoy tu cliente no se entera/) !== null).toBe(nothing);
    });

    it('dice qué falta para que el enlace salga en el chat de la web, y recuerda el de la autoridad solo donde aplica', async () => {
        info = page({ settings: { ...off, on: true, chat: true }, chat: { live: true, plugin: '0.1.32', old_sites: ['Mi tienda'] } });
        show();
        expect(await screen.findByText('Para que salga, actualiza el plugin a la 0.1.32 en Mi tienda.')).toBeTruthy();
        expect(screen.getByText(/enlace a la Superintendencia de Industria y Comercio/)).toBeTruthy();
        cleanup();

        info = page({ settings: { ...off, chat: true }, chat: { live: false, plugin: '0.1.32', old_sites: [] }, authority: null });
        show();
        expect((await screen.findByRole('link', { name: 'Prender el chat' })).getAttribute('href')).toBe('/w/ws_1/en-el-sitio');
        expect(screen.queryByText(/Superintendencia/)).toBeNull();
        cleanup();

        info = page({ kinds: [] });
        show();
        expect(await screen.findByText(/^No tienes prendido ningún tipo de caso\./)).toBeTruthy();
    });

    it('explica cómo ponerlo en la web: el código si el plugin ya lo trae, la versión que falta si no, y nada sin una web', async () => {
        const site = { url: 'https://tienda.test', plugin: '0.1.32', ready: true, needs: '0.1.32' };
        info = page({ settings: { ...off, on: true }, site });
        show();
        expect(await screen.findByRole('textbox', { name: 'Código para pegar en tu web' })).toHaveProperty('value', '[igr_pqr]');
        expect(screen.getByText('Si no aparece, vacía la caché de tu web.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Abrir el plugin' }).getAttribute('href')).toContain('https://tienda.test/wp-admin/');
        cleanup();

        // Sin nuestro plugin (0.95.0): un enlace para su menú.
        info = page({ site: { ...site, plugin: null, plugin_site: false } });
        show();
        expect(await screen.findByRole('textbox', { name: 'Enlace para tu menú' })).toHaveProperty('value', info.url);
        expect(screen.queryByRole('link', { name: 'Abrir el plugin' })).toBeNull();
        cleanup();

        info = page({ site: { ...site, plugin: '0.1.31', ready: false } });
        show();
        expect(await screen.findByText('Actualiza el plugin de tu web a la 0.1.32 para poner ahí el formulario. Tienes la 0.1.31.')).toBeTruthy();
        expect(screen.queryByRole('textbox', { name: 'Código para pegar en tu web' })).toBeNull();
        cleanup();

        info = page();
        show();
        expect(await screen.findByText('Que salga en Google')).toBeTruthy();
        expect(screen.queryByText('En tu web')).toBeNull();
    });
});
