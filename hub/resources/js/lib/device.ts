/*
 * En qué se está viendo la app (0.85.0): instalarla y permitir las notificaciones se hace en un lugar distinto en cada uno. Solo elige los
 * pasos que se muestran; lo que se puede o no hacer se le pregunta siempre al navegador.
 */

/** iPhone o iPad (que se presenta como un Mac; lo delata la pantalla táctil). */
export const isApplePhone = (): boolean => /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.userAgent.includes('Macintosh') && navigator.maxTouchPoints > 1);

export type Device = 'iphone' | 'android' | 'computer';

export function deviceKind(): Device {
    if (typeof navigator === 'undefined') return 'computer';
    if (isApplePhone()) return 'iphone';
    return /Android/i.test(navigator.userAgent) ? 'android' : 'computer';
}

/**
 * ¿Es el navegador que nombran los pasos? En el iPhone, Safari; en Android, Chrome; en el computador, Chrome o Edge. Los demás y la ventana
 * que abre otra app (Instagram, Facebook) se presentan con su nombre o, en Android, con `; wv`.
 */
export function guidedBrowser(): boolean {
    const ua = navigator.userAgent;
    switch (deviceKind()) {
        case 'iphone':
            return /Safari\//.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|OPT\/|GSA\/|DuckDuckGo|YaBrowser/.test(ua);
        case 'android':
            return /Chrome\//.test(ua) && !/; wv\)|FBAN|FBAV|Instagram|SamsungBrowser|OPR\/|EdgA\/|DuckDuckGo|YaBrowser/.test(ua);
        default:
            return /Chrome\//.test(ua) && !/OPR\/|YaBrowser/.test(ua);
    }
}
