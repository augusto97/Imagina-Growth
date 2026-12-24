import { useSyncExternalStore } from 'react';

/**
 * Cuánto tapa el teclado del celular por debajo de la página, en píxeles (0.92.0). El navegador no encoge la página al abrirlo: un cajón de abajo
 * quedaba con sus botones detrás del teclado. Con `style={{ bottom: useKeyboardInset() }}` sube con él.
 */
export function useKeyboardInset(): number {
    return useSyncExternalStore(watch, covered, () => 0);
}

function covered(): number {
    const view = typeof window === 'undefined' ? null : window.visualViewport;
    // Con zoom la parte visible también es más chica, pero no por el teclado.
    if (!view || view.scale > 1.05) return 0;
    const hidden = Math.round(window.innerHeight - view.height - view.offsetTop);
    // Menos que esto es la barra del navegador, que se esconde y vuelve.
    return hidden > 80 ? hidden : 0;
}

function watch(tell: () => void): () => void {
    const view = window.visualViewport;
    if (!view) return () => undefined;
    view.addEventListener('resize', tell);
    view.addEventListener('scroll', tell);
    return () => {
        view.removeEventListener('resize', tell);
        view.removeEventListener('scroll', tell);
    };
}
