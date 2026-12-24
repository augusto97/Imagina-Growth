import { useSyncExternalStore } from 'react';
import { useWorkspace } from '@/hooks/useWorkspace';
import { pushRemembered } from '@/lib/browserPush';
import { deviceKind } from '@/lib/device';
import { useInstallState } from '@/lib/installApp';

/*
 * Lo que usan la pantalla, la fila del menú y la franja. Lo importan el marco de la app y el Inicio: sin peticiones ni textos de un módulo.
 */

/** La dirección corta, para abrirla en el celular o mandarla al equipo. */
export const shortAddress = (): string => `${window.location.origin}/celular`;

const onReturn = (changed: () => void) => {
    window.addEventListener('focus', changed);
    document.addEventListener('visibilitychange', changed);
    return () => {
        window.removeEventListener('focus', changed);
        document.removeEventListener('visibilitychange', changed);
    };
};

/** La persona o el celular bloquearon las notificaciones. Se cambia fuera de la app, así que se lee de nuevo al volver. */
export function usePushDenied(): boolean {
    return useSyncExternalStore(
        onReturn,
        () => typeof Notification !== 'undefined' && Notification.permission === 'denied',
        () => false,
    );
}

/**
 * Lo que falta en este celular: la app, las notificaciones (las de este negocio, y solo a quien atiende la bandeja) o las dos. Null si no
 * falta nada, en el computador y cuando soporte está en la cuenta de otra persona.
 */
export function usePhoneMissing(): 'both' | 'app' | 'push' | null {
    const { me, workspace } = useWorkspace();
    const install = useInstallState();
    if (deviceKind() === 'computer' || me.impersonation) return null;
    const app = install !== 'inside' && install !== 'installed';
    const push = workspace.abilities.includes('useInbox') && !pushRemembered(me.user.id, workspace.id);
    if (app) return push ? 'both' : 'app';
    return push ? 'push' : null;
}

const closedKey = (user: string) => `igr-phone-strip:${user}`;

export function stripClosed(user: string): boolean {
    try {
        return localStorage.getItem(closedKey(user)) !== null;
    } catch {
        return false;
    }
}

export function closeStrip(user: string): void {
    try {
        localStorage.setItem(closedKey(user), '1');
    } catch {
        // Sin espacio o sin permiso: vuelve a salir al abrir la app.
    }
}
