import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { toast } from '@/stores/toast';
import { QuickRepliesCard, useQuickReplyPicker } from './QuickReplies';
import { blockedKey, canSaveReply, insertVariable, namedBody, needsServer, parseMapsLink, placeBody, placeLabel, placeReplyText, previewBody, usesVariables } from './quickReplies';
import type { ConversationDetail, QuickReply } from './types';

/* Respuestas rápidas completas (0.32.0, C6): datos de la persona, archivo y ubicación del local. */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['useInbox', 'manageInbox'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const plain: QuickReply = { id: 'qr_1', shortcut: 'gracias', title: 'Gracias', body: '¡Gracias por tu compra!', attachment: null, location: null };
const named: QuickReply = { id: 'qr_2', shortcut: 'hola', title: 'Saludo', body: 'Hola {{ contacto.nombre }}', attachment: null, location: null };
const catalog: QuickReply = { id: 'qr_3', shortcut: 'catalogo', title: 'Catálogo', body: '', attachment: { name: 'catalogo.pdf', kind: 'document', size: 2048 }, location: null };
const local: QuickReply = { id: 'qr_4', shortcut: 'local', title: 'Dónde estamos', body: 'Aquí estamos', attachment: null, location: { lat: 5.0689, lng: -75.5174, name: 'Pinturas Andinas' } };

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function wrapper({ children }: { children: ReactNode }) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{children}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

describe('lógica de las respuestas rápidas', () => {
    it('solo le pide al hub las que llevan datos de la persona, archivo o ubicación', () => {
        expect(needsServer(plain)).toBe(false);
        expect(needsServer(named)).toBe(true);
        expect(needsServer(catalog)).toBe(true);
        expect(needsServer(local)).toBe(true);
    });

    it('reemplaza el /atajo final o agrega el texto después de lo escrito', () => {
        expect(placeReplyText('/hol', 'Hola Ana')).toBe('Hola Ana');
        expect(placeReplyText('Listo, /cat', 'Te mando el catálogo')).toBe('Listo, Te mando el catálogo');
        expect(placeReplyText('', 'Hola')).toBe('Hola');
        expect(placeReplyText('Claro ', 'Hola')).toBe('Claro Hola');
        expect(placeReplyText('Claro', '')).toBe('Claro');
        expect(placeReplyText('/catalogo', '')).toBe('');
    });

    it('pone la variable donde está el cursor, con un espacio si hace falta', () => {
        expect(insertVariable('Hola', 'contacto.nombre', null, null)).toEqual({ text: 'Hola {{ contacto.nombre }}', caret: 26 });
        expect(insertVariable('Hola , bienvenida', 'contacto.nombre', 5, 5).text).toBe('Hola {{ contacto.nombre }}, bienvenida');
        expect(insertVariable('', 'tienda.nombre', 0, 0)).toEqual({ text: '{{ tienda.nombre }}', caret: 19 });
    });

    it('muestra la vista previa con datos de ejemplo y el respaldo del filtro', () => {
        expect(previewBody('Hola {{ contacto.nombre }}, te esperamos en {{tienda.direccion}}')).toBe('Hola Laura, te esperamos en Cra. 23 # 45-10');
        expect(previewBody("Hola {{ contacto.nombre | default: 'amigo' }}", {})).toBe('Hola amigo');
        expect(previewBody('Hola {{ contacto.raro }}')).toBe('Hola ');
        // Para leerlo en una lista: cada dato con su nombre.
        expect(namedBody("Hola {{ contacto.nombre | default: 'amigo' }}, te esperamos en {{tienda.direccion}} {{ contacto.raro }}", i18n.t)).toBe('Hola [Nombre], te esperamos en [Tu dirección] [raro]');
        expect(usesVariables('Hola {{ contacto.nombre }}')).toBe(true);
        expect(usesVariables('Hola')).toBe(false);
    });

    it('lee el punto de los enlaces de Google Maps y de las coordenadas escritas', () => {
        expect(parseMapsLink('https://www.google.com/maps/@5.0689,-75.5174,17z')).toEqual({ lat: 5.0689, lng: -75.5174 });
        expect(parseMapsLink('https://www.google.com/maps/place/Pinturas/@5.06,-75.51,17z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d5.0689123!4d-75.5174456')).toEqual({ lat: 5.0689123, lng: -75.5174456 });
        expect(parseMapsLink('https://maps.google.com/?q=4.6097,-74.0817')).toEqual({ lat: 4.6097, lng: -74.0817 });
        expect(parseMapsLink('https://www.google.com/maps/search/?api=1&query=6.2442%2C-75.5812')).toEqual({ lat: 6.2442, lng: -75.5812 });
        expect(parseMapsLink(' 5.0689, -75.5174 ')).toEqual({ lat: 5.0689, lng: -75.5174 });
        expect(parseMapsLink('https://maps.app.goo.gl/AbCdEf')).toBeNull();
        expect(parseMapsLink('95, 10')).toBeNull();
        expect(parseMapsLink('')).toBeNull();
    });

    it('guarda la ubicación sin campos vacíos y la nombra por lo que tenga', () => {
        expect(placeBody({ lat: 1, lng: 2, name: '  ', address: 'Cra 1' })).toEqual({ lat: 1, lng: 2, address: 'Cra 1' });
        expect(placeBody(null)).toBeNull();
        expect(placeLabel({ lat: 1, lng: 2, name: 'Local' })).toBe('Local');
        expect(placeLabel({ lat: 1, lng: 2, address: 'Cra 1' })).toBe('Cra 1');
        expect(placeLabel({ lat: 1, lng: 2 })).toBe('1, 2');
    });

    it('pide un atajo y algo que mandar, y dice por qué no salió el archivo', () => {
        expect(canSaveReply({ shortcut: 'qr', body: '' }, true, false)).toBe(true);
        expect(canSaveReply({ shortcut: 'qr', body: '' }, false, true)).toBe(true);
        expect(canSaveReply({ shortcut: 'qr', body: ' ' }, false, false)).toBe(false);
        expect(canSaveReply({ shortcut: '', body: 'Hola' }, false, false)).toBe(false);
        expect(blockedKey({ attachment_blocked: 'channel' })).toBe('inbox.quickReplies.blocked.channel');
        expect(blockedKey({ attachment_blocked: null })).toBeNull();
        expect(i18n.t('inbox.quickReplies.blocked.channel')).not.toBe('inbox.quickReplies.blocked.channel');
    });
});

describe('respuestas rápidas en Ajustes de la bandeja', () => {
    it('pone los datos de la persona con un toque, muestra cómo se ve y guarda la ubicación del enlace de Maps', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [catalog], meta: { variables: ['contacto.nombre', 'tienda.nombre'], max_bytes: 16 * 1024 * 1024 } });
        const post = vi.spyOn(api, 'post').mockResolvedValue(local);
        render(<QuickRepliesCard />, { wrapper });

        expect(await screen.findByText('catalogo.pdf')).toBeTruthy();
        // El formulario sale al agregar o editar una (0.84.0).
        expect(screen.queryByLabelText('Atajo')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Agregar respuesta' }));
        fireEvent.change(screen.getByLabelText('Atajo'), { target: { value: 'local' } });
        fireEvent.change(screen.getByLabelText('Texto'), { target: { value: 'Hola' } });
        fireEvent.click(screen.getByRole('button', { name: 'Nombre' }));
        expect(screen.getByLabelText<HTMLTextAreaElement>('Texto').value).toBe('Hola {{ contacto.nombre }}');
        expect(screen.getByTestId('qr-preview').textContent).toContain('Hola Laura');

        fireEvent.click(screen.getByRole('switch', { name: /ubicación del local/ }));
        const save = screen.getByRole('button', { name: 'Guardar respuesta' });
        expect(save.hasAttribute('disabled')).toBe(true);
        fireEvent.change(screen.getByLabelText('Enlace de Google Maps o coordenadas'), { target: { value: 'https://maps.app.goo.gl/x' } });
        expect(screen.getByText(/No encontramos el punto/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Enlace de Google Maps o coordenadas'), { target: { value: 'https://www.google.com/maps/@5.0689,-75.5174,17z' } });
        fireEvent.change(screen.getByLabelText('Nombre del lugar'), { target: { value: 'Pinturas Andinas' } });
        expect(screen.getByText('Punto: 5.0689, -75.5174')).toBeTruthy();

        fireEvent.click(save);
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/quick-replies');
        expect(post.mock.calls[0]?.[1]).toEqual({ shortcut: 'local', title: 'local', body: 'Hola {{ contacto.nombre }}', location: { lat: 5.0689, lng: -75.5174, name: 'Pinturas Andinas' } });
    });

    it('una respuesta nueva con solo un archivo se manda en una sola petición', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [], meta: { variables: ['contacto.nombre'], max_bytes: 16 * 1024 * 1024 } });
        const post = vi.spyOn(api, 'post').mockResolvedValue(catalog);
        render(<QuickRepliesCard />, { wrapper });
        await screen.findByText(/Guarda una vez lo que respondes todos los días/);
        fireEvent.click(screen.getByRole('button', { name: 'Agregar respuesta' }));

        fireEvent.change(screen.getByLabelText('Atajo'), { target: { value: 'catalogo' } });
        const html = new File(['<html></html>'], 'x.html', { type: 'text/html' });
        fireEvent.change(screen.getByTestId('qr-file'), { target: { files: [html] } });
        expect(screen.queryByText('x.html')).toBeNull();
        const pdf = new File(['%PDF-1.4'], 'catalogo.pdf', { type: 'application/pdf' });
        fireEvent.change(screen.getByTestId('qr-file'), { target: { files: [pdf] } });
        expect(screen.getByText('catalogo.pdf')).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Guardar respuesta' }));
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        const form = post.mock.calls[0]?.[1] as FormData;
        expect(form).toBeInstanceOf(FormData);
        expect(form.get('shortcut')).toBe('catalogo');
        expect(form.get('body')).toBe('');
        expect((form.get('file') as File).name).toBe('catalogo.pdf');
    });
});

describe('elegir una respuesta rápida en el chat', () => {
    const chat = { id: 'cnv_1' } as ConversationDetail;

    it('una sin datos ni archivos va tal cual, sin preguntarle al hub', () => {
        const post = vi.spyOn(api, 'post');
        const setText = vi.fn();
        const { result } = renderHook(() => useQuickReplyPicker(chat, { getText: () => '/gra', setText, setUpload: vi.fn(), focus: vi.fn() }), { wrapper });
        act(() => result.current.pick(plain));
        expect(setText).toHaveBeenCalledWith('¡Gracias por tu compra!');
        expect(post).not.toHaveBeenCalled();
    });

    it('con datos, archivo y ubicación usa lo que preparó el hub para esta persona y avisa si el archivo no sale', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({
            data: { text: 'Hola Ana', upload: { id: 'up_1', name: 'catalogo.pdf', kind: 'document', mime: 'application/pdf', size: 2048 }, attachment_blocked: null, location: { lat: 5.0689, lng: -75.5174, name: 'Local' } },
        });
        const info = vi.spyOn(toast, 'info');
        const setText = vi.fn();
        const setUpload = vi.fn();
        const { result } = renderHook(() => useQuickReplyPicker(chat, { getText: () => 'Buenas /ho', setText, setUpload, focus: vi.fn() }), { wrapper });
        act(() => result.current.pick(named));
        await waitFor(() => expect(setText).toHaveBeenCalledWith('Buenas Hola Ana'));
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/inbox/conversations/cnv_1/quick-replies/qr_2/use');
        expect(setUpload).toHaveBeenCalledWith(expect.objectContaining({ id: 'up_1' }));
        await waitFor(() => expect(result.current.place).toEqual({ lat: 5.0689, lng: -75.5174, name: 'Local' }));
        expect(info).not.toHaveBeenCalled();

        post.mockResolvedValue({ data: { text: '', upload: null, attachment_blocked: 'channel', location: null } });
        act(() => result.current.pick(catalog));
        await waitFor(() => expect(info).toHaveBeenCalledWith(i18n.t('inbox.quickReplies.blocked.channel')));
        act(() => result.current.clearPlace());
        expect(result.current.place).toBeNull();
    });
});
