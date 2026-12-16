import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { Sparkles } from 'lucide-react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import * as lib from '@/lib/api';
import { api } from '@/lib/api';
import '@/lib/i18n';
import { IMAGE_MAX_BYTES, STYLES, imageProblem, styleOf, styleOldSites, usesImage, usesStyle, withStyle } from './design';
import { ImageField, StylePicker } from './editors/DesignStyle';
import { TemplateThumb } from './TemplateThumb';
import type { OnsiteOptions, WidgetDesign } from './types';

/* Galería y editor de los widgets (0.34.0, revisión de módulos W11): estilos de diseño, imagen subida y miniatura real. */

const workspace = { id: 'ws_1', name: 'Pinturas', abilities: ['manageMarketing', 'viewDashboards'] } as unknown as Workspace;
const me = { user: { id: 'usr_1' }, workspaces: [workspace] } as unknown as Me;

function wrapper({ children }: { children: ReactNode }) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
        </QueryClientProvider>
    );
}

const design = (style?: WidgetDesign['style']): WidgetDesign => ({ position: 'center', style, theme: { background: '#ffffff', text: '#111827', accent: '#4F46E5', accent_text: '#ffffff' } });

const oldSites = [{ id: 'st_1', name: 'Tienda', plugin_version: '0.1.11' }];
const options = {
    design_styles: {
        styles: ['classic', 'rounded', 'square', 'bold'],
        kinds: ['popup', 'quiz'],
        image_kinds: ['popup'],
        plugin: '0.1.12',
        old_sites: oldSites,
    },
} as unknown as OnsiteOptions;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('estilos e imagen: lógica', () => {
    it('el clásico no se guarda y un estilo desconocido se lee como clásico', () => {
        expect(STYLES).toEqual(['classic', 'rounded', 'square', 'bold']);
        expect(withStyle(design('bold'), 'classic')).not.toHaveProperty('style');
        expect(withStyle(design(), 'rounded').style).toBe('rounded');
        expect(styleOf(design('neon' as WidgetDesign['style']))).toBe('classic');
        expect(styleOf(design('square'))).toBe('square');
    });

    it('qué tipos llevan estilo e imagen, con lo que dice el hub o lo de fábrica', () => {
        expect(usesStyle('quiz', options)).toBe(true);
        expect(usesStyle('embedded_form', options)).toBe(false);
        expect(usesStyle('embedded_form')).toBe(true);
        expect(usesStyle('bar')).toBe(false);
        expect(usesImage('popup', options)).toBe(true);
        expect(usesImage('two_step', options)).toBe(false);
        expect(usesImage('spin_wheel')).toBe(false);
    });

    it('avisa de los sitios con un plugin viejo solo si se eligió un estilo y el sitio aplica', () => {
        expect(styleOldSites(options, null, 'classic')).toBeNull();
        expect(styleOldSites(options, null, 'bold')).toEqual({ plugin: '0.1.12', sites: oldSites });
        expect(styleOldSites(options, 'st_1', 'bold')?.sites).toHaveLength(1);
        expect(styleOldSites(options, 'st_9', 'bold')).toBeNull();
        expect(styleOldSites(undefined, null, 'bold')).toBeNull();
    });

    it('solo JPG, PNG o WebP de hasta 5 MB', () => {
        expect(imageProblem({ type: 'image/png', size: 1000 })).toBeNull();
        expect(imageProblem({ type: 'image/gif', size: 1000 })).toBe('type');
        expect(imageProblem({ type: 'application/pdf', size: 1000 })).toBe('type');
        expect(imageProblem({ type: 'image/jpeg', size: IMAGE_MAX_BYTES + 1 })).toBe('size');
    });
});

describe('selector de estilo', () => {
    it('marca el elegido, cambia al tocar otro y avisa de los sitios que aún muestran el clásico', () => {
        const onChange = vi.fn();
        const { rerender } = render(<StylePicker design={design()} onChange={onChange} options={options} />, { wrapper });
        const radios = screen.getAllByRole('radio');
        expect(radios).toHaveLength(4);
        expect(screen.getByRole('radio', { name: /Clásico/ })).toHaveAttribute('aria-checked', 'true');
        expect(screen.queryByText(/0\.1\.12/)).toBeNull();

        fireEvent.click(screen.getByRole('radio', { name: /Llamativo/ }));
        expect(onChange).toHaveBeenCalledWith('bold');

        rerender(<StylePicker design={design('bold')} onChange={onChange} options={options} />);
        expect(screen.getByRole('radio', { name: /Llamativo/ })).toHaveAttribute('aria-checked', 'true');
        expect(screen.getAllByText(/0\.1\.12/).length).toBeGreaterThan(0);
        expect(screen.getByText(/Tienda/)).toBeInTheDocument();
    });
});

describe('imagen del widget', () => {
    it('sin permiso o sin widget guardado solo deja pegar el enlace', () => {
        render(<ImageField value={null} onChange={vi.fn()} canUpload={false} widgetId="wg_1" />, { wrapper });
        expect(screen.queryByRole('button', { name: /Subir/ })).toBeNull();
        cleanup();
        render(<ImageField value={null} onChange={vi.fn()} canUpload />, { wrapper });
        expect(screen.queryByRole('button', { name: /Subir/ })).toBeNull();
    });

    it('sube el archivo y pone la URL que devuelve el hub; un archivo que no es imagen no sale', async () => {
        const onChange = vi.fn();
        const csrf = vi.spyOn(lib, 'ensureCsrf').mockResolvedValue(undefined);
        const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({ url: 'https://hub.co/p/wi/wg_1/a.jpg' }), { status: 201, headers: { 'Content-Type': 'application/json' } }));
        render(<ImageField value={null} onChange={onChange} canUpload widgetId="wg_1" />, { wrapper });
        const input = screen.getByLabelText('Subir imagen', { selector: 'input' });

        fireEvent.change(input, { target: { files: [new File(['%PDF'], 'nota.pdf', { type: 'application/pdf' })] } });
        expect(fetchMock).not.toHaveBeenCalled();

        fireEvent.change(input, { target: { files: [new File(['x'], 'foto.jpg', { type: 'image/jpeg' })] } });
        await waitFor(() => expect(onChange).toHaveBeenCalledWith('https://hub.co/p/wi/wg_1/a.jpg'));
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/w/ws_1/onsite/widgets/wg_1/images');
        expect(fetchMock.mock.calls[0]?.[1]?.body).toBeInstanceOf(FormData);
        expect(csrf).toHaveBeenCalled();
    });

    it('quita la imagen y muestra la miniatura de la elegida', () => {
        const onChange = vi.fn();
        const { container } = render(<ImageField value="https://cdn.co/foto.jpg" onChange={onChange} canUpload={false} />, { wrapper });
        expect(container.querySelector('img')?.getAttribute('src')).toBe('https://cdn.co/foto.jpg');
        fireEvent.click(screen.getByRole('button', { name: /Quitar/ }));
        expect(onChange).toHaveBeenCalledWith(null);
    });
});

describe('miniatura de la plantilla', () => {
    it('pinta el widget de verdad en un marco que no se puede tocar', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ html: '<!doctype html><p>popup</p>', reason: null });
        const { container } = render(<TemplateThumb templateKey="exit_coupon" name="Cupón al salir" icon={Sparkles} />, { wrapper });
        await waitFor(() => expect(container.querySelector('iframe')).not.toBeNull());
        expect(get.mock.calls[0]?.[0]).toBe('/api/w/ws_1/onsite/templates/exit_coupon/preview');
        const frame = container.querySelector('iframe');
        expect(frame?.getAttribute('sandbox')).toBe('allow-scripts allow-forms');
        expect(frame?.getAttribute('srcdoc')).toContain('popup');
        const shell = screen.getByRole('img', { name: 'Así se ve «Cupón al salir» en tu tienda' });
        expect(shell).toHaveAttribute('inert');
    });

    it('sin paquetes queda el ícono; el chat de la web se pinta aquí (0.61.0)', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue({ html: null, reason: 'not_available' });
        const { container } = render(<TemplateThumb templateKey="contact_form" name="Contacto" icon={Sparkles} />, { wrapper });
        await waitFor(() => expect(container.querySelector('[data-thumb="icon"]')).not.toBeNull());
        expect(container.querySelector('iframe')).toBeNull();
        get.mockClear();
        const chat = render(<TemplateThumb templateKey="web_chat" name="Chat" icon={Sparkles} />, { wrapper });
        expect(chat.container.querySelector('[data-thumb="chat"]')).not.toBeNull();
        expect(get).not.toHaveBeenCalled();
    });
});
