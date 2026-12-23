import { checkConnection, whenConnected } from '@/lib/connection';
import { useStatus } from '@/stores/status';

/*
 * Una pantalla (o una parte que se baja aparte) que no llega (docs/despliegue.md §5). Hay dos motivos y no se arreglan igual:
 *
 * - Sin conexión: no se toca nada. La pantalla que se estaba viendo se queda, el aviso «Sin conexión» lo dice y, cuando
 *   vuelve, se baja sola. Antes se recargaba la página y salía el error del navegador (0.84.0).
 * - Se publicó otra versión y esta pestaña es tan vieja que sus archivos ya no están: se recarga sola una vez, yendo a donde la
 *   persona iba. Si tiene algo sin guardar, no: el aviso «Hay una versión nueva» y ella decide cuándo.
 */

const KEY = 'igr:deploy-reload';
/** Si al recargar sigue faltando, no es por la versión: no se insiste (nada de bucles). */
const RELOAD_AGAIN_AFTER_MS = 10_000;

/** ¿Falló la descarga de una pantalla, una parte o sus estilos? Cada navegador lo dice a su manera. */
export function isMissingPart(error: unknown): boolean {
    const message = error instanceof Error ? `${error.name} ${error.message}` : String(error);
    return /dynamically imported module|Importing a module script failed|Unable to preload CSS|ChunkLoadError|Loading chunk [\w-]+ failed/i.test(message);
}

/** Hay algo escrito y sin guardar: las pantallas ya lo dicen al cerrar la pestaña (`beforeunload`). */
export function somethingUnsaved(): boolean {
    return !window.dispatchEvent(new Event('beforeunload', { cancelable: true }));
}

let destination: () => string | null = () => null;
/** A dónde iba la persona cuando la pantalla no llegó (la navegación a medias del enrutador). */
export function setDestination(pending: () => string | null): void {
    destination = pending;
}

/** Trae la versión publicada, en la pantalla a la que se iba. */
export function loadNewVersion(): void {
    const to = destination();
    const here = `${window.location.pathname}${window.location.search}`;
    if (to !== null && to.split('#')[0] !== here) window.location.assign(to);
    else window.location.reload();
}

function reloadedJustNow(): boolean {
    try {
        const last = Number(window.sessionStorage.getItem(KEY));
        if (last > 0 && Date.now() - last < RELOAD_AGAIN_AFTER_MS) return true;
        window.sessionStorage.setItem(KEY, String(Date.now()));
        return false;
    } catch {
        return true; // sin sessionStorage no se puede evitar un bucle: mejor no recargar
    }
}

let deciding: Promise<MissingPart> | null = null;
export type MissingPart = 'offline' | 'reloading' | 'asked' | 'broken';

/** Qué hacer con un archivo que no llegó. La pantalla y sus textos fallan a la vez: se decide una sola vez. */
export function recoverMissingPart(): Promise<MissingPart> {
    deciding ??= (async (): Promise<MissingPart> => {
        if (!(await checkConnection())) return 'offline';
        if (somethingUnsaved()) {
            useStatus.setState({ outdated: true });
            return 'asked';
        }
        if (reloadedJustNow()) return 'broken';
        loadNewVersion();
        return 'reloading';
    })().finally(() => {
        deciding = null;
    });
    return deciding;
}

/**
 * Baja una parte de la app. Sin conexión espera a que vuelva y la pide otra vez: mientras tanto React Router deja la pantalla
 * anterior. Lo usan todas las rutas (`app/modules.ts`); una parte suelta se envuelve igual: `lazy(() => loadPart(() => import(…)))`.
 */
export async function loadPart<T>(load: () => Promise<T>): Promise<T> {
    for (;;) {
        try {
            return await load();
        } catch (error) {
            if (!isMissingPart(error)) throw error;
            const what = await recoverMissingPart();
            if (what === 'broken') throw error;
            // Se está recargando, o la persona decide cuándo: la pantalla de ahora se queda como está.
            if (what !== 'offline') return new Promise<T>(() => undefined);
            await whenConnected();
        }
    }
}
