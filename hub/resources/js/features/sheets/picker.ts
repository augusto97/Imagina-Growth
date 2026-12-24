/*
 * La ventana de Google para elegir una hoja (Google Picker, 0.90.0, docs/diseno/conexiones-abiertas.md §2.1). Su programa se carga solo
 * cuando la persona la pide, y la ficha que la abre llega del hub en ese momento y no se guarda en ningún lado.
 * https://developers.google.com/workspace/drive/picker/guides/web-picker
 */

/** Lo que manda `POST sheets/picker`. */
export interface PickerAccess {
    token: string;
    key: string;
    app_id: string;
}

export interface PickedFile {
    id: string;
    name: string;
}

/** De la librería solo se usa esto. Los nombres de los campos salen de sus constantes, que es como los documenta Google. */
interface PickerBuilder {
    addView: (view: string) => PickerBuilder;
    setOAuthToken: (token: string) => PickerBuilder;
    setDeveloperKey: (key: string) => PickerBuilder;
    setAppId: (id: string) => PickerBuilder;
    setOrigin: (origin: string) => PickerBuilder;
    setLocale: (locale: string) => PickerBuilder;
    setTitle: (title: string) => PickerBuilder;
    setCallback: (callback: (data: Record<string, unknown>) => void) => PickerBuilder;
    build: () => { setVisible: (visible: boolean) => void };
}

export interface PickerLibrary {
    PickerBuilder: new () => PickerBuilder;
    ViewId: { SPREADSHEETS: string };
    Response: { ACTION: string; DOCUMENTS: string };
    Action: { PICKED: string; CANCEL: string };
    Document: { ID: string; NAME: string };
}

type GoogleWindow = Window & {
    gapi?: { load: (what: string, options: { callback: () => void; onerror: () => void }) => void };
    google?: { picker?: PickerLibrary };
};

export const PICKER_SCRIPT = 'https://apis.google.com/js/api.js';

/** No se pudo traer el programa de Google: casi siempre es un bloqueador de anuncios o la red de la empresa. */
export class PickerBlocked extends Error {}

let loading: Promise<PickerLibrary> | null = null;

export function loadPicker(): Promise<PickerLibrary> {
    const w = window as GoogleWindow;
    if (w.google?.picker) return Promise.resolve(w.google.picker);
    loading ??= new Promise<PickerLibrary>((resolve, reject) => {
        const failed = () => {
            loading = null;
            reject(new PickerBlocked());
        };
        const ready = () => (w.google?.picker ? resolve(w.google.picker) : failed());
        const open = () => (w.gapi ? w.gapi.load('picker', { callback: ready, onerror: failed }) : failed());
        if (w.gapi) return open();
        const script = document.createElement('script');
        script.src = PICKER_SCRIPT;
        script.async = true;
        script.onload = open;
        script.onerror = () => {
            script.remove();
            failed();
        };
        document.head.appendChild(script);
    });
    return loading;
}

/**
 * La ventana de Google se agrega al final de la página, por fuera de nuestros diálogos. Uno abierto le quitaría los clics y el foco (no se
 * podría escribir en su buscador) y lo tomaría como un clic afuera: mientras está abierta, sus eventos no llegan a los nuestros.
 */
function letItThrough(): () => void {
    const ours = new Set<Node>(document.body.childNodes);
    const isTheirs = (target: unknown): boolean => {
        for (let up = target instanceof Node ? target : null; up !== null; up = up.parentNode) if (up.parentNode === document.body) return !ours.has(up);
        return false;
    };
    const guard = (event: Event) => {
        if (isTheirs(event.target) || (event instanceof FocusEvent && isTheirs(event.relatedTarget))) event.stopPropagation();
    };
    const events = ['focusin', 'focusout', 'pointerdown', 'mousedown', 'touchstart', 'wheel', 'touchmove'];
    const watch = new MutationObserver(() => {
        for (const node of document.body.children) if (!ours.has(node)) (node as HTMLElement).style.pointerEvents = 'auto';
    });
    watch.observe(document.body, { childList: true });
    events.forEach((name) => window.addEventListener(name, guard, { capture: true, passive: true }));
    return () => {
        watch.disconnect();
        events.forEach((name) => window.removeEventListener(name, guard, { capture: true }));
    };
}

/** Abre la ventana y espera: la hoja elegida, o nada si la cerró. */
export async function openPicker(access: PickerAccess, title: string): Promise<PickedFile | null> {
    const picker = await loadPicker();
    const close = letItThrough();
    try {
        return await new Promise<PickedFile | null>((resolve) => {
            new picker.PickerBuilder()
                .addView(picker.ViewId.SPREADSHEETS)
                .setOAuthToken(access.token)
                .setDeveloperKey(access.key)
                .setAppId(access.app_id)
                .setOrigin(window.location.origin)
                .setLocale('es')
                .setTitle(title)
                .setCallback((data) => {
                    const action = data[picker.Response.ACTION];
                    if (action === picker.Action.CANCEL) resolve(null);
                    if (action !== picker.Action.PICKED) return;
                    const file = (data[picker.Response.DOCUMENTS] as Record<string, unknown>[] | undefined)?.[0];
                    const [id, name] = [file?.[picker.Document.ID], file?.[picker.Document.NAME]];
                    resolve(typeof id === 'string' ? { id, name: typeof name === 'string' ? name : '' } : null);
                })
                .build()
                .setVisible(true);
        });
    } finally {
        close();
    }
}
