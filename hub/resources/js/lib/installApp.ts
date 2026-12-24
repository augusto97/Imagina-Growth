import { useSyncExternalStore } from 'react';
import { create } from 'zustand';
import { runningInstalled } from './systemBars';

/*
 * Instalar la app con un botón (0.85.0). Chrome, Edge y los navegadores de su familia avisan que se puede (`beforeinstallprompt`) al cargar
 * la página: se guarda desde el arranque (`main.tsx`) y lo usa «App en el celular». Safari y Firefox no lo hacen: ahí se instala a mano,
 * con los pasos. En el iPhone tampoco se puede saber desde Safari si ya está instalada.
 */

interface InstallOffer extends Event {
    prompt(): Promise<unknown>;
    readonly userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

const MEMORY = 'igr-app-installed';

function remembered(): boolean {
    try {
        return localStorage.getItem(MEMORY) !== null;
    } catch {
        return false;
    }
}

function remember(installed: boolean): void {
    try {
        if (installed) localStorage.setItem(MEMORY, '1');
        else localStorage.removeItem(MEMORY);
    } catch {
        // Sin espacio o sin permiso: se vuelve a ofrecer, nada más.
    }
}

const useInstall = create<{ offer: InstallOffer | null; installed: boolean }>(() => ({ offer: null, installed: false }));

export function watchInstall(): void {
    // La app instalada y Chrome comparten el almacenamiento: abrirla una vez basta para que el navegador lo sepa.
    if (runningInstalled()) remember(true);
    useInstall.setState({ offer: null, installed: remembered() });
    window.addEventListener('beforeinstallprompt', (e) => {
        // Sin esto Chrome pone en Android su propia franja encima de la app; el botón de aquí hace lo mismo. Y si la ofrece, no está.
        e.preventDefault();
        remember(false);
        useInstall.setState({ offer: e as InstallOffer, installed: false });
    });
    window.addEventListener('appinstalled', () => {
        remember(true);
        useInstall.setState({ offer: null, installed: true });
    });
}

const standalone = '(display-mode: standalone)';
const onStandalone = (changed: () => void) => {
    const list = typeof window.matchMedia === 'function' ? window.matchMedia(standalone) : null;
    list?.addEventListener('change', changed);
    return () => list?.removeEventListener('change', changed);
};

/**
 * `inside`, esta es la app instalada; `installed`, está en este dispositivo pero esto es el navegador; `ready`, se instala con un botón
 * (`installApp`); `manual`, con los pasos del navegador.
 */
export type InstallState = 'inside' | 'installed' | 'ready' | 'manual';

export function useInstallState(): InstallState {
    // En el computador, al instalarla la pestaña pasa a ser la ventana de la app.
    const inside = useSyncExternalStore(onStandalone, runningInstalled, () => false);
    const { offer, installed } = useInstall();
    if (inside) return 'inside';
    if (installed) return 'installed';
    return offer !== null ? 'ready' : 'manual';
}

/** Abre la ventana del navegador para instalarla. Falso si la persona dijo que no (o si ya no se puede así). */
export async function installApp(): Promise<boolean> {
    const { offer } = useInstall.getState();
    if (offer === null) return false;
    // Sirve una sola vez: si dice que no, el navegador manda otra cuando se pueda; mientras tanto quedan los pasos a mano.
    useInstall.setState({ offer: null });
    await offer.prompt();
    const accepted = (await offer.userChoice).outcome === 'accepted';
    if (accepted) {
        remember(true);
        useInstall.setState({ installed: true });
    }
    return accepted;
}
