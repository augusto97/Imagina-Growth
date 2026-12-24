import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useMoveLead, useUndoMove, type MoveExtra } from './api';
import { backToCard } from './cardFocus';
import { asksFrom } from './close/asks';
import type { Asks } from './close/types';
import { useAskSheet } from './close/useAskSheet';
import { LazyLeadPayment } from './LazyLeadPayment';
import { moveAsks } from './logic';
import { MoveDialog } from './MoveDialog';
import type { LeadRow, Stage } from './types';

export type Movable = Pick<LeadRow, 'id' | 'stage' | 'value' | 'won_at' | 'won_order' | 'previous_order' | 'paid' | 'won_by_payment'> & Partial<Pick<LeadRow, 'contact' | 'lost_hint'>>;

/**
 * Mover un lead de etapa, igual en el tablero, en su ficha y al lado del chat (0.84.0): pregunta lo que hace falta antes (`MoveDialog`), lo mueve y
 * ofrece «Deshacer». Si mientras tanto lo ganó un pago, no lo saca de ahí sin avisar. `pay` abre «Anotar un pago» (0.85.0), que también lo
 * deja ganado: es a donde lleva «Solo pagó una parte».
 *
 * Si la etapa pide datos que faltan (0.92.0), el servidor lo dice y la tarjeta vuelve a su lugar mientras se completan (`AskSheet`); al confirmar se
 * mueve con ellos.
 *
 * `optimistic` pinta el cambio al instante y devuelve cómo deshacerlo si el servidor lo rechaza. Es del tablero: ahí, lo que se pregunta le devuelve el
 * foco a la tarjeta (0.92.0).
 */
export function useStageMove(stages: Stage[], optimistic?: (lead: Movable, stage: Stage) => (() => void) | undefined): {
    request: (lead: Movable, stage: Stage) => void;
    /** «Completar» lo que le falta en la etapa donde ya está (0.92.0). */
    complete: (lead: Movable, asks: Asks) => void;
    pay: (lead: Movable) => void;
    busy: boolean;
    dialog: ReactNode;
} {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const move = useMoveLead(workspace.id);
    const undo = useUndoMove(workspace.id);
    const { ask, sheet } = useAskSheet();
    const [pending, setPending] = useState<{ lead: Movable; stage: Stage; justNow?: boolean; extra?: MoveExtra } | null>(null);
    const [paying, setPaying] = useState<{ lead: Movable; value?: string; open: boolean } | null>(null);
    const labelOf = (key: string) => stages.find((s) => s.key === key)?.label ?? key;
    const wonLabel = stages.find((s) => s.kind === 'won')?.label ?? '';

    const commit = (lead: Movable, stage: Stage, extra: MoveExtra = {}) => {
        const rollback = optimistic?.(lead, stage);
        // Con las promesas y no con los avisos de `mutate`: se dice en qué quedó aunque ya se haya pasado a otra pantalla o a otro chat.
        const back = () =>
            void undo.mutateAsync(lead.id).then(
                (now) => toast.success(t('leads.move.undone', { stage: labelOf(now.stage) })),
                (e: unknown) => toast.error(errorMessage(e, t)),
            );
        const moved = () => toast.undo(t('leads.move.done', { stage: stage.label }), t('leads.move.undo'), back);
        const justWon = (e: unknown, sent: MoveExtra) => {
            if (!isApiError(e) || !e.fieldErrors.leave_won) return false;
            setPending({ lead, stage, justNow: true, extra: sent });
            return true;
        };
        void move.mutateAsync({ id: lead.id, stage: stage.key, ...extra }).then(moved, (e: unknown) => {
            rollback?.();
            const asks = asksFrom(e);
            if (asks !== null) {
                ask({
                    asks,
                    name: lead.contact?.name ?? null,
                    mode: 'move',
                    back: optimistic ? backToCard(lead.id) : undefined,
                    send: (answer) => move.mutateAsync({ id: lead.id, stage: stage.key, ...extra, ...answer }),
                    done: () => {
                        optimistic?.(lead, stage);
                        moved();
                    },
                    elsewhere: (error, answer) => justWon(error, { ...extra, ...answer }),
                });
            } else if (!justWon(e, extra)) {
                toast.error(errorMessage(e, t));
            }
        });
    };

    return {
        busy: move.isPending,
        request: (lead, stage) => {
            if (lead.stage === stage.key) return;
            if (moveAsks(lead, stage)) setPending({ lead, stage });
            else commit(lead, stage);
        },
        complete: (lead, asks) =>
            ask({
                asks,
                name: lead.contact?.name ?? null,
                mode: 'complete',
                send: ({ fill }) => move.mutateAsync({ id: lead.id, stage: lead.stage, fill }),
                done: () => toast.success(t('leadClose.ask.saved')),
            }),
        pay: (lead) => setPaying({ lead, open: true }),
        dialog: (
            <>
                {pending ? (
                    <MoveDialog
                        key={pending.lead.id + pending.stage.key + String(pending.justNow)}
                        stage={pending.stage}
                        initialValue={pending.lead.value}
                        previousOrder={pending.lead.previous_order}
                        lostHint={pending.lead.lost_hint}
                        back={optimistic ? backToCard(pending.lead.id) : undefined}
                        leaving={
                            pending.stage.kind !== 'won' && (pending.justNow || pending.lead.won_at !== null)
                                ? { ...pending.lead, stage: pending.justNow ? wonLabel : labelOf(pending.lead.stage), order: pending.lead.won_order === true, justNow: pending.justNow }
                                : null
                        }
                        onCancel={() => setPending(null)}
                        onConfirm={(extra) => {
                            commit(pending.lead, pending.stage, { ...pending.extra, ...extra });
                            setPending(null);
                        }}
                        onPart={(value) => {
                            setPaying({ lead: pending.lead, value, open: true });
                            setPending(null);
                        }}
                    />
                ) : null}
                {sheet}
                {paying ? (
                    <LazyLeadPayment
                        key={paying.lead.id}
                        open={paying.open}
                        lead={paying.lead}
                        value={paying.value}
                        wonLabel={wonLabel}
                        onClose={() => setPaying((now) => (now ? { ...now, open: false } : null))}
                    />
                ) : null}
            </>
        ),
    };
}
