import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import '@/lib/i18n';

/*
 * La ventana de Google para elegir una hoja (0.90.0). Se prueba con un programa de mentira que hace lo que dice la documentación de
 * Google (https://developers.google.com/workspace/drive/picker/reference) y con un diálogo de los nuestros abierto debajo.
 */

type Callback = (data: Record<string, unknown>) => void;
/** Los nombres de los campos no los dice la documentación: se leen siempre de las constantes. */
const NAMES = {
    ViewId: { SPREADSHEETS: 'v-hojas' },
    Response: { ACTION: 'r-accion', DOCUMENTS: 'r-archivos' },
    Action: { PICKED: 'a-elegida', CANCEL: 'a-cerrada', LOADED: 'a-lista' },
    Document: { ID: 'd-id', NAME: 'd-nombre' },
};
const said = new Map<string, unknown>();
let answer: Callback = () => undefined;

class PickerBuilder {
    private readonly set = (key: string) => (value: unknown) => {
        said.set(key, value);
        return this;
    };
    addView = this.set('view');
    setOAuthToken = this.set('token');
    setDeveloperKey = this.set('key');
    setAppId = this.set('app');
    setOrigin = this.set('origin');
    setLocale = this.set('locale');
    setTitle = this.set('title');
    setCallback = (callback: Callback) => {
        answer = callback;
        return this;
    };
    build = () => ({
        setVisible: () => {
            const box = document.createElement('div');
            box.innerHTML = '<input aria-label="Buscar en Google Drive" />';
            document.body.appendChild(box);
        },
    });
}

type Globals = { gapi?: unknown; google?: unknown };
const globals = window as unknown as Globals;

/** El navegador pide el programa: aquí llega (o no). */
function whenAsked(then: (script: HTMLScriptElement) => void): void {
    const append = document.head.appendChild.bind(document.head);
    vi.spyOn(document.head, 'appendChild').mockImplementation((node) => {
        if (node instanceof HTMLScriptElement) {
            queueMicrotask(() => then(node));
            return node;
        }
        return append(node);
    });
}

const arrives = (script: HTMLScriptElement) => {
    globals.gapi = {
        load: (what: string, { callback }: { callback: () => void }) => {
            said.set('loaded', what);
            globals.google = { picker: { ...NAMES, PickerBuilder } };
            callback();
        },
    };
    script.onload?.(new Event('load'));
};

const access = { token: 'ya29.de-un-rato', key: 'AIza-publica', app_id: '123456789012' };

describe('la ventana de Google', () => {
    beforeEach(() => {
        vi.resetModules();
        said.clear();
    });
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
        delete globals.gapi;
        delete globals.google;
        document.body.replaceChildren();
    });

    it('se abre con la ficha del momento, la clave, el número del proyecto y solo hojas', async () => {
        const asked: string[] = [];
        whenAsked((script) => {
            asked.push(script.src);
            arrives(script);
        });
        const { openPicker, PICKER_SCRIPT } = await import('./picker');
        const picked = openPicker(access, 'Elige una hoja');
        await waitFor(() => expect(said.get('title')).toBe('Elige una hoja'));
        expect(Object.fromEntries(said)).toMatchObject({ loaded: 'picker', view: 'v-hojas', token: access.token, key: access.key, app: access.app_id, origin: window.location.origin });
        // Google también avisa cuando termina de abrir: eso no es una elección.
        answer({ 'r-accion': 'a-lista' });
        answer({ 'r-accion': 'a-elegida', 'r-archivos': [{ 'd-id': 'hoja_precios', 'd-nombre': 'Precios' }] });
        await expect(picked).resolves.toEqual({ id: 'hoja_precios', name: 'Precios' });
        // La segunda vez no se vuelve a traer el programa.
        const again = openPicker(access, 'Elige una hoja');
        await waitFor(() => expect(document.querySelectorAll('[aria-label="Buscar en Google Drive"]')).toHaveLength(2));
        answer({ 'r-accion': 'a-cerrada' });
        await expect(again).resolves.toBeNull();
        expect(asked).toEqual([PICKER_SCRIPT]);
    });

    it('se puede usar encima de un diálogo: el foco y los clics son suyos, y el diálogo no se cierra', async () => {
        whenAsked(arrives);
        const { openPicker } = await import('./picker');
        const close = vi.fn();
        render(
            <Dialog open onOpenChange={close}>
                <DialogContent>
                    <DialogTitle>Guardar en una hoja</DialogTitle>
                    <DialogDescription>Elige</DialogDescription>
                    <button type="button">Elegir</button>
                </DialogContent>
            </Dialog>,
        );
        expect(document.body.style.pointerEvents).toBe('none');
        const picked = openPicker(access, 'Elige una hoja');
        const search = await screen.findByLabelText<HTMLInputElement>('Buscar en Google Drive', undefined, { timeout: 2000 });
        await waitFor(() => expect(search.parentElement?.style.pointerEvents).toBe('auto'));
        search.focus();
        expect(document.activeElement).toBe(search);
        fireEvent.pointerDown(search);
        fireEvent.mouseDown(search);
        await new Promise((r) => setTimeout(r, 20));
        expect(document.activeElement).toBe(search);
        expect(close).not.toHaveBeenCalled();
        answer({ 'r-accion': 'a-cerrada' });
        await expect(picked).resolves.toBeNull();
        // Al terminar, el diálogo vuelve a cuidar su foco.
        const outside = document.createElement('input');
        document.body.appendChild(outside);
        outside.focus();
        expect(document.activeElement).not.toBe(outside);
    });

    it('si no se puede traer el programa lo dice, y la próxima vez lo intenta de nuevo', async () => {
        const failing = vi.fn((script: HTMLScriptElement) => void script.onerror?.(new Event('error')));
        whenAsked(failing);
        const { loadPicker, PickerBlocked } = await import('./picker');
        await expect(loadPicker()).rejects.toBeInstanceOf(PickerBlocked);
        await expect(loadPicker()).rejects.toBeInstanceOf(PickerBlocked);
        expect(failing).toHaveBeenCalledTimes(2);
    });
});
