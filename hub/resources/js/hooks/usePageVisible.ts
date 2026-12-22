import { useSyncExternalStore } from 'react';

const subscribe = (onChange: () => void) => {
    document.addEventListener('visibilitychange', onChange);
    return () => document.removeEventListener('visibilitychange', onChange);
};

/** ¿La pestaña (o la app instalada) está a la vista? Falso en segundo plano o con el celular bloqueado. */
export function usePageVisible(): boolean {
    return useSyncExternalStore(subscribe, () => document.visibilityState === 'visible');
}
