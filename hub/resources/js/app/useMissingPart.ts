import { useEffect } from 'react';
import { whenConnected } from '@/lib/connection';
import { recoverMissingPart } from '@/lib/deployRecovery';
import { useStatus } from '@/stores/status';

/**
 * Una parte suelta (un diálogo, una gráfica) no llegó y se llevó la pantalla con ella: la página de error dice si es la conexión
 * y se recarga sola cuando vuelve (0.84.0). Recargar sin conexión dejaba el error del navegador. Con conexión, es otra versión.
 */
export function useMissingPart(missing: boolean): { offline: boolean } {
    const offline = useStatus((s) => s.offline);
    useEffect(() => {
        if (!missing) return;
        const gone = new AbortController();
        void (async () => {
            if ((await recoverMissingPart()) !== 'offline') return;
            await whenConnected();
            if (!gone.signal.aborted) window.location.reload();
        })();
        return () => gone.abort();
    }, [missing]);
    return { offline: missing && offline };
}
