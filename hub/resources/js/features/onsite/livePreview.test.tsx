import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import '@/lib/i18n';
import { LIVE_PREVIEW_SANDBOX, LivePreview } from './LivePreview';
import { previewAddress, previewBody, previewHeight, previewPage, previewWidth } from './livePreview';
import type { OnsiteOptions, WidgetDraft } from './types';

/* Vista previa fiel de los widgets (W1, 0.30.0): el borrador sin guardar pintado por el hub con el paquete del plugin. */

const workspace = { id: 'ws_1', name: 'Pinturas', abilities: ['manageMarketing'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;

const draft = (title = 'Llévate 10%'): WidgetDraft =>
    ({
        name: 'Bienvenida',
        site_id: 'st_2',
        priority: 3,
        targeting: { trigger: { type: 'exit_intent' } },
        starts_at: null,
        ends_at: null,
        ab_auto_winner: false,
        consent_config: { channels: ['email'], double_opt_in_email: false },
        coupon_config: { enabled: true },
        quiz: null,
        variants: [
            {
                key: 'a',
                weight: 50,
                design: { position: 'center', theme: { background: '#ffffff', text: '#111827', accent: '#4F46E5', accent_text: '#ffffff' } },
                content: { title, body: '', fields: [{ key: 'email', required: true, label: 'Correo', type: 'email' }], cta: 'Quiero mi cupón', success: '' },
            },
            {
                key: 'b',
                weight: 50,
                design: { position: 'center', theme: { background: '#ffffff', text: '#111827', accent: '#4F46E5', accent_text: '#ffffff' } },
                content: { title: 'Variante B', body: '', fields: [], cta: 'Ver', success: '' },
            },
        ],
    }) as unknown as WidgetDraft;

const options = { sites: [{ id: 'st_1', name: 'Tienda', url: 'https://tienda.co/', status: 'connected' }, { id: 'st_2', name: 'Blog', url: 'https://blog.tienda.co', status: 'connected' }] } as unknown as OnsiteOptions;

function wrapper({ children }: { children: ReactNode }) {
    const client = new QueryClient({ defaultOptions: { mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
        </QueryClientProvider>
    );
}

describe('vista previa fiel: lógica', () => {
    it('manda lo mismo que guardar, sin nombre, reglas ni fechas, y la variante dentro del rango', () => {
        const body = previewBody(draft(), 1);
        expect(Object.keys(body).sort()).toEqual(['consent_config', 'coupon_config', 'page', 'quiz', 'site_id', 'variant', 'variants']);
        expect(body.page).toBe('product');
        expect(previewBody(draft(), 0, 'service').page).toBe('service');
        expect(body.site_id).toBe('st_2');
        expect(body.variant).toBe(1);
        // Los campos van como al guardar: solo clave, obligatorio y etiqueta.
        expect(body.variants[0]?.content.fields).toEqual([{ key: 'email', required: true, label: 'Correo' }]);
        expect(previewBody(draft(), 7).variant).toBe(1);
        expect(previewBody(draft(), -2).variant).toBe(0);
    });

    it('muestra la dirección del sitio del widget y pinta el celular a 390 y el escritorio a 1024', () => {
        expect(previewAddress(options, 'st_2')).toBe('blog.tienda.co/producto/');
        expect(previewAddress(options, null)).toBe('tienda.co/producto/');
        expect(previewAddress(undefined, null)).toBe('');
        // Sin tienda (0.61.0): la portada de servicios, no la ficha de un producto.
        expect(previewAddress(options, null, 'service')).toBe('tienda.co/servicios/');
        expect(previewPage({ store: false })).toBe('service');
        expect(previewPage({ store: true })).toBe('product');
        expect(previewWidth('mobile')).toBe(390);
        expect(previewWidth('desktop')).toBe(1024);
        expect(previewHeight('mobile')).toBeGreaterThan(previewHeight('desktop'));
    });
});

describe('vista previa fiel: pantalla', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => {
        cleanup();
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    const flush = async (ms = 0) => {
        await act(async () => {
            await vi.advanceTimersByTimeAsync(ms);
        });
    };

    it('pide el borrador al hub y lo pinta en un iframe aislado; vuelve a pedirlo al cambiar y lo vuelve a empezar', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ html: '<!doctype html><p>uno</p>', reason: null });
        const { rerender } = render(<LivePreview widgetId="wg_1" kind="popup" draft={draft()} variant={0} device="desktop" options={options} />, { wrapper });
        await flush();
        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/onsite/widgets/wg_1/preview');
        const frame = () => document.querySelector('iframe') as HTMLIFrameElement;
        expect(frame().getAttribute('srcdoc')).toContain('uno');
        expect(frame().getAttribute('sandbox')).toBe(LIVE_PREVIEW_SANDBOX);
        // Sin el origen del panel: nunca allow-same-origin ni ventanas nuevas.
        expect(LIVE_PREVIEW_SANDBOX).not.toContain('allow-same-origin');
        expect(LIVE_PREVIEW_SANDBOX).not.toContain('allow-popups');

        post.mockResolvedValue({ html: '<!doctype html><p>dos</p>', reason: null });
        rerender(<LivePreview widgetId="wg_1" kind="popup" draft={draft('Otro título')} variant={0} device="desktop" options={options} />);
        await flush(200);
        expect(post).toHaveBeenCalledTimes(1);
        await flush(300);
        expect(post).toHaveBeenCalledTimes(2);
        expect(frame().getAttribute('srcdoc')).toContain('dos');

        const before = frame();
        fireEvent.click(screen.getByRole('button', { name: 'Volver a empezar' }));
        expect(frame()).not.toBe(before);
        expect(frame().getAttribute('srcdoc')).toContain('dos');
    });

    it('con un borrador que no se puede guardar deja la última vista buena y dice por qué', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ html: '<!doctype html><p>bien</p>', reason: null });
        const { rerender } = render(<LivePreview widgetId="wg_1" kind="popup" draft={draft()} variant={0} device="mobile" options={options} />, { wrapper });
        await flush();
        post.mockRejectedValue(new ApiError(422, 'validation', 'Revisa los campos', { 'variants.0.content.title': 'El título es muy largo.' }));
        rerender(<LivePreview widgetId="wg_1" kind="popup" draft={draft('x'.repeat(300))} variant={0} device="mobile" options={options} />);
        await flush(500);
        expect(screen.getByText('La vista previa muestra lo último que se podía guardar')).toBeTruthy();
        expect(screen.getByText('El título es muy largo.')).toBeTruthy();
        expect(document.querySelector('iframe')?.getAttribute('srcdoc')).toContain('bien');
    });

    it('sin los archivos de los widgets en el servidor lo dice en lugar de la vista previa', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ html: null, reason: 'bundles_missing' });
        render(<LivePreview widgetId="wg_1" kind="bar" draft={draft()} variant={0} device="desktop" options={options} />, { wrapper });
        await flush();
        expect(screen.getByText('La vista previa no está disponible en este servidor')).toBeTruthy();
        expect(document.querySelector('iframe')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Volver a empezar' })).toBeNull();
    });
});
