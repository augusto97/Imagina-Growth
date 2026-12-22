/*
 * La suscripción de avisos push de este navegador (0.78.0). Es una sola para todos los negocios y personas que lo usen: en
 * qué negocio está activa lo dice el hub (`usePush`).
 */

/** La suscripción de este navegador, o null si no hay o no se puede. */
export async function currentPush(): Promise<PushSubscription | null> {
    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return null;
    const registration = await navigator.serviceWorker.getRegistration('/');
    return (await registration?.pushManager.getSubscription()) ?? null;
}

/**
 * Al cerrar sesión: este navegador deja de recibir los avisos de quien sale, de todos sus negocios (el servicio de push
 * rechaza la dirección y el hub la borra en el siguiente envío). Nunca impide salir ni lo demora.
 */
export async function dropBrowserPush(maxMs = 1_500): Promise<void> {
    const drop = async () => {
        await (await currentPush())?.unsubscribe();
    };
    await Promise.race([drop().catch(() => undefined), new Promise((done) => setTimeout(done, maxMs))]);
}
