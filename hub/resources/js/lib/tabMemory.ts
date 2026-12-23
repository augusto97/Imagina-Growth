/*
 * Lo que una pestaña recuerda de quien la usa (0.84.0): lo que se estaba escribiendo sigue ahí después de una recarga, de que
 * el celular cierre la app para liberar memoria o de que venza la sesión. Vive solo en esa pestaña (`sessionStorage`), se borra
 * al cerrarla o al cerrar sesión, y si entra otra persona no lo ve: puede tener datos de clientes.
 */
const PREFIX = 'igr:memo:';
const OWNER = 'igr:memo-owner';
/** Por si el navegador no deja guardar: al menos dura mientras no se recargue. */
const memory = new Map<string, unknown>();

function storage(): Storage | null {
    try {
        return window.sessionStorage;
    } catch {
        return null;
    }
}

export function recall(key: string): unknown {
    if (!memory.has(key)) {
        let value: unknown = null;
        try {
            value = JSON.parse(storage()?.getItem(PREFIX + key) ?? 'null');
        } catch {
            // Guardado a medias o por otra versión: como si no hubiera nada.
        }
        memory.set(key, value);
    }
    return memory.get(key) ?? null;
}

export function remember(key: string, value: unknown): void {
    memory.set(key, value);
    try {
        if (value === null) storage()?.removeItem(PREFIX + key);
        else storage()?.setItem(PREFIX + key, JSON.stringify(value));
    } catch {
        // Lleno o sin permiso: queda en memoria.
    }
}

/** Al cerrar sesión. */
export function forgetTab(): void {
    memory.clear();
    try {
        const store = storage();
        const mine = Array.from({ length: store?.length ?? 0 }, (_, i) => store?.key(i) ?? '').filter((k) => k.startsWith(PREFIX) || k === OWNER);
        mine.forEach((k) => store?.removeItem(k));
    } catch {
        // nada
    }
}

/** Quién está usando la pestaña: lo que dejó otra persona se borra. */
export function claimTab(userId: string): void {
    try {
        const store = storage();
        if (store?.getItem(OWNER) !== userId) {
            forgetTab();
            store?.setItem(OWNER, userId);
        }
    } catch {
        // nada
    }
}
