/*
 * La suscripción de avisos push de este navegador (0.78.0). Es una sola para todos los negocios y personas que lo usen: en
 * qué negocio está activa lo dice el hub (`usePush`).
 */

import { runningInstalled } from './systemBars';

/** La suscripción de este navegador, o null si no hay o no se puede. */
export async function currentPush(): Promise<PushSubscription | null> {
    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return null;
    const registration = await navigator.serviceWorker.getRegistration('/');
    return (await registration?.pushManager.getSubscription()) ?? null;
}

/**
 * Por qué este navegador no puede recibir avisos con la app cerrada: `install`, un iPhone o iPad donde la app no está en la pantalla
 * de inicio (Safari solo los da ahí); `update`, instalada con un iOS de antes del 16.4; `browser`, los demás.
 */
export type PushBlock = 'install' | 'update' | 'browser';

/** iPhone o iPad (que se presenta como un Mac; lo delata la pantalla táctil). */
const isApplePhone = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.userAgent.includes('Macintosh') && navigator.maxTouchPoints > 1);

/** Lo que impide activarlos aquí, o null si se puede. */
export function pushBlock(): PushBlock | null {
    if (typeof navigator === 'undefined') return 'browser';
    if ('serviceWorker' in navigator && 'PushManager' in window && window.isSecureContext) return null;
    if (!isApplePhone()) return 'browser';
    return runningInstalled() ? 'update' : 'install';
}

/*
 * Dónde los tenía activos cada persona en este navegador (0.84.0): sirve para encenderlos otra vez cuando se pierden (al cerrar
 * sesión o si el navegador vence la suscripción). Se olvida al desactivarlos.
 */
const memoryKey = (user: string, ws: string) => `igr-push:${user}:${ws}`;

export function pushRemembered(user: string, ws: string): boolean {
    try {
        return localStorage.getItem(memoryKey(user, ws)) !== null;
    } catch {
        return false;
    }
}

export function rememberPush(user: string, ws: string, on: boolean): void {
    try {
        if (on) localStorage.setItem(memoryKey(user, ws), '1');
        else localStorage.removeItem(memoryKey(user, ws));
    } catch {
        // Sin espacio o sin permiso: solo se pierde que se enciendan solos.
    }
}

/**
 * Al cerrar sesión: este navegador deja de recibir los avisos de quien sale, de todos sus negocios (el servicio de push
 * rechaza la dirección y el hub la borra en el siguiente envío). Nunca impide salir ni lo demora. Al volver a entrar se encienden
 * solos donde estaban (`usePushKeeper`).
 */
export async function dropBrowserPush(maxMs = 1_500): Promise<void> {
    const drop = async () => {
        await (await currentPush())?.unsubscribe();
    };
    await Promise.race([drop().catch(() => undefined), new Promise((done) => setTimeout(done, maxMs))]);
}
