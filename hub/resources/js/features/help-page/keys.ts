import type { QueryClient } from '@tanstack/react-query';
import { agentKeys } from '@/features/agent/api';

/* Aparte de `api.ts` para que la biblioteca del agente la ponga al día sin cargar esta pantalla. */

export const helpKeys = {
    /** Cuelga de `agent`: lo que cambia lo que sabe el agente también la vuelve a pedir. */
    all: (ws: string) => [...agentKeys.all(ws), 'help'] as const,
    page: (ws: string) => [...helpKeys.all(ws), 'page'] as const,
    items: (ws: string) => [...helpKeys.all(ws), 'items'] as const,
    item: (ws: string, id: string) => [...helpKeys.all(ws), 'item', id] as const,
    searches: (ws: string) => [...helpKeys.all(ws), 'searches'] as const,
    /** Fuera de `all`: se pinta de nuevo cuando cambia lo que se ve en ella (`sign`), no cada vez que se pide la lista. */
    preview: (ws: string, sign: string) => ['ws', ws, 'help-preview', sign] as const,
};

/** Cambió algo que la página muestra o puede mostrar. */
export const helpChanged = (qc: QueryClient, ws: string) => void qc.invalidateQueries({ queryKey: helpKeys.all(ws) });
