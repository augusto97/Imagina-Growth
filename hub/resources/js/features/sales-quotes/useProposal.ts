import { useCallback, useEffect, useEffectEvent, useState } from 'react';
import { proposeQuote } from './api';
import { filled, fromProposal, type LineDraft, MAX_TITLE } from './form';
import type { QuoteFor, QuoteProposal } from './types';
import type { QuoteDraft } from './useQuoteDraft';

export type ProposalState =
    | { kind: 'none' }
    /** Está leyendo el chat. El editor ya se puede usar. */
    | { kind: 'reading' }
    /** Entraron solos porque todavía no se había escrito nada. `missing`: a cuántos les falta el precio. */
    | { kind: 'added'; from: NonNullable<QuoteProposal['from']>; count: number; missing: number }
    /** Llegaron cuando ya se estaba escribiendo: se ofrecen y no se meten. */
    | { kind: 'offered'; from: NonNullable<QuoteProposal['from']>; count: number };

/**
 * Los renglones que se proponen con lo que pidió la persona (0.92.0). Nunca se esperan: el editor abre de una vez y, cuando llegan, entran si no
 * se ha tocado nada; si ya se escribió algo, se ofrecen aparte. Si la IA no está o falla, no pasa nada.
 */
export function useProposal(ws: string, target: QuoteFor | null, currency: string, draft: QuoteDraft): { state: ProposalState; take: () => void; dismiss: () => void } {
    const [state, setState] = useState<ProposalState>(target === null ? { kind: 'none' } : { kind: 'reading' });
    const [waiting, setWaiting] = useState<LineDraft[]>([]);
    const arrived = useEffectEvent((proposal: QuoteProposal) => {
        const lines = fromProposal(proposal.lines);
        if (lines.length === 0 || proposal.from === null) return setState({ kind: 'none' });
        if (draft.touched && filled(draft.form).length > 0) {
            setWaiting(lines);
            return setState({ kind: 'offered', from: proposal.from, count: lines.length });
        }
        if (draft.form.title === '' && proposal.title !== null) draft.offer({ type: 'set', patch: { title: proposal.title.slice(0, MAX_TITLE) } });
        draft.offer({ type: 'add', lines });
        setState({ kind: 'added', from: proposal.from, count: lines.length, missing: lines.filter((l) => l.price === '').length });
    });
    useEffect(() => {
        if (target === null) return undefined;
        const stop = new AbortController();
        proposeQuote(ws, target, currency, stop.signal).then(
            (proposal) => arrived(proposal),
            () => (stop.signal.aborted ? undefined : setState({ kind: 'none' })),
        );
        return () => stop.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- una vez al abrir: para quién es no cambia mientras está abierta
    }, []);
    const { edit } = draft;
    return {
        state,
        take: useCallback(() => {
            edit({ type: 'add', lines: waiting });
            setState({ kind: 'none' });
        }, [edit, waiting]),
        dismiss: useCallback(() => setState({ kind: 'none' }), []),
    };
}
