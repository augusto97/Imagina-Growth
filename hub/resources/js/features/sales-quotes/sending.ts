import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { isApiError } from '@/lib/api';
import { quoteKeys, useSendQuote, useSendRoute } from './api';
import type { QuoteDetail, SendRoute, SendVia, SendWay } from './types';

/** Lo más largo que se puede escribir (`QuoteWords::MAX`): el detalle ya va en la cotización. */
export const MAX_TEXT = 700;

/**
 * Mandarla o recordarla (0.92.0): por dónde se puede hoy, con qué texto, y el envío. Sale por el camino que se eligió o no sale: si cambió
 * mientras tanto (el chat se cerró), `changed` y se elige otra vez. Tocar dos veces con una red lenta la manda una.
 */
export function useSending(ws: string, quote: Pick<QuoteDetail, 'id'>, intent: 'send' | 'remind', onSent: (via: SendVia, quote: QuoteDetail) => void) {
    const qc = useQueryClient();
    const route = useSendRoute(ws, quote.id, intent);
    const send = useSendQuote(ws, quote.id, intent);
    const [key, setKey] = useState<string | null>(null);
    const [typed, setTyped] = useState<string | null>(null);
    const [changed, setChanged] = useState(false);
    const ways = route.data?.ways ?? [];
    const way: SendWay | null = ways.find((w) => w.key === key) ?? ways[0] ?? null;
    const text = typed ?? way?.text ?? '';
    const long = way?.editable === true && text.length > MAX_TEXT;
    return {
        route,
        ways,
        way,
        choose: (next: string) => {
            setKey(next);
            setChanged(false);
            send.reset();
        },
        text,
        write: (next: string) => {
            setTyped(next);
            send.reset();
        },
        long,
        changed,
        // También mientras se cierra: otro toque no la manda dos veces.
        sending: send.isPending || send.isSuccess,
        error: send.isError && !changed ? send.error : null,
        go: () => {
            if (way === null || long || send.isPending || send.isSuccess) return;
            setChanged(false);
            send.mutate(
                { way: way.key, text: way.editable && text.trim() !== '' ? text.trim() : null },
                {
                    onSuccess: (r) => onSent(r.via, r.quote),
                    onError: (e) => {
                        const now = isApiError(e) && e.status === 409 ? (e.body as { route?: SendRoute } | null)?.route : undefined;
                        if (now === undefined) return;
                        qc.setQueryData(quoteKeys.route(ws, quote.id, intent), now);
                        setKey(null);
                        setChanged(true);
                    },
                },
            );
        },
    };
}

export type Sending = ReturnType<typeof useSending>;
