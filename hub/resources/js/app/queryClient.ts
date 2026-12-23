import { MutationCache, QueryCache, QueryClient } from '@tanstack/react-query';
import { keys } from '@/api/queries';
import { isApiError } from '@/lib/api';
import { checkConnection, isUnreachable } from '@/lib/connection';
import { useStatus } from '@/stores/status';

function redirectToSecurity(): void {
    if (window.location.pathname === '/seguridad') {
        return;
    }
    const next = `${window.location.pathname}${window.location.search}`;
    window.location.assign(`/seguridad?requerido=1&next=${encodeURIComponent(next)}`);
}

function onError(error: unknown): void {
    // Sesión vencida: el guard de auth manda a /login.
    if (isApiError(error, 'unauthenticated')) {
        queryClient.setQueryData(keys.me, null);
    }
    if (isApiError(error, 'two_factor_required')) {
        redirectToSecurity();
    }
    // No llegó a la app: se pregunta si hay conexión y, si no, lo dice el aviso de arriba (0.84.0).
    if (isUnreachable(error)) {
        void checkConnection();
    }
}

export const queryClient: QueryClient = new QueryClient({
    queryCache: new QueryCache({ onError }),
    mutationCache: new MutationCache({ onError }),
    defaultOptions: {
        queries: {
            // Un minuto fresco (docs/rendimiento.md §4): volver a una pantalla o a la pestaña dentro de ese minuto pinta lo
            // que ya está en memoria sin repetir sus 3 a 7 consultas (el servidor pequeño atiende con 2 hilos de PHP). Lo
            // que tiene que estar al día lo dice su consulta (refetchInterval de la bandeja, staleTime propio) y cada
            // mutación invalida lo que cambia.
            staleTime: 60_000,
            // Diez minutos en memoria: al volver a una pantalla se ve lo último mientras se actualiza, sin skeleton.
            gcTime: 10 * 60_000,
            refetchOnWindowFocus: true,
            retry: (count, error) => !(isApiError(error) && error.status >= 400 && error.status < 500) && count < 2,
        },
    },
});

// Al volver la conexión, lo que está a la vista y no llegó se pide otra vez, sin que nadie toque «Reintentar» (0.84.0).
useStatus.subscribe((now, before) => {
    if (before.offline && !now.offline) {
        void queryClient.refetchQueries({ type: 'active', predicate: (query) => query.state.error !== null });
    }
});
