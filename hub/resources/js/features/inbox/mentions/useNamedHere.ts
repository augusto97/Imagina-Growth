import { useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router';
import type { ConversationDetail } from '../types';
import { showNote } from './noteBus';

/** La nota que abre el aviso: `bandeja/cnv_…?mencion=cnn_…` (`MentionInNote` del hub). */
const PARAM = 'mencion';

/**
 * A quien nombraron en este chat (0.88.0): al abrirlo lo lleva a la nota —la del aviso o la que todavía no ha visto— y, con el chat a la
 * vista, deja de contar en «Te nombraron» (`onSeen`). Si lo nombran con el chat ya abierto, no lo mueve de donde está.
 *
 * `fresh`: el chat ya se pidió desde que se abrió. Lo que estaba guardado puede no traer todavía la nota del aviso: se vuelve a pedir.
 */
export function useNamedHere(
    c: ConversationDetail | undefined,
    { fresh, refetch, visible, onSeen }: { fresh: boolean; refetch: () => unknown; visible: boolean; onSeen: () => void },
): void {
    const [params, setParams] = useSearchParams();
    const asked = params.get(PARAM);
    const unseen = c?.mention && !c.mention.seen ? c.mention.note : null;
    const settled = useRef(false);

    useEffect(() => {
        if (c === undefined) return;
        const note = asked ?? (settled.current ? null : unseen);
        if (note === null) {
            settled.current ||= fresh;
            return;
        }
        if (!fresh && !c.notes.some((n) => n.id === note)) {
            if (asked !== null) void refetch();
            return;
        }
        settled.current = true;
        showNote(c.id, note, true);
        if (asked === null) return;
        setParams(
            (now) => {
                const rest = new URLSearchParams(now);
                rest.delete(PARAM);
                return rest;
            },
            { replace: true },
        );
    }, [c, asked, unseen, fresh, refetch, setParams]);

    useEffect(() => {
        if (unseen !== null && visible) onSeen();
    }, [unseen, visible, onSeen]);
}
