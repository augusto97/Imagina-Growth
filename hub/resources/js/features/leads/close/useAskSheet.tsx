import { useState, type ReactNode } from 'react';
import { AskSheet, type AskRequest } from './AskSheet';

/** Preguntar lo que falta de una venta (0.92.0): lo usan el tablero, la ficha, la lista y el lado del chat. */
export function useAskSheet(): { ask: (request: AskRequest) => void; sheet: ReactNode } {
    const [request, setRequest] = useState<(AskRequest & { at: number }) | null>(null);
    return {
        ask: (next) => setRequest({ ...next, at: Date.now() }),
        sheet: request ? <AskSheet key={request.at} request={request} onClose={() => setRequest(null)} /> : null,
    };
}
