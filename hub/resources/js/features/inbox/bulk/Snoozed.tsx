import { AlarmClock } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { isGuest } from '../mentions/guest';
import { useStatusClock } from '../statusClock';
import { clockText } from '../teamStatus';
import type { ConversationDetail, ConversationSummary } from '../types';
import { useUndoableActions } from '../undo';

/*
 * Un chat pospuesto (0.88.0, docs/diseno/equipo-en-orden.md §2.2) está en espera con una hora: la lista y el chat dicen cuándo vuelve. Si ya
 * lo abrieron o lo cerraron, esa hora no cuenta.
 */

const backAt = (c: Pick<ConversationSummary, 'status' | 'snoozed_until'>) => (c.status === 'pending' ? (c.snoozed_until ?? null) : null);

/** En la fila: «Vuelve mañana a las 9:00 a. m.». */
export function SnoozedMark({ c }: { c: Pick<ConversationSummary, 'status' | 'snoozed_until'> }) {
    const { t } = useTranslation();
    const clock = useStatusClock();
    const at = backAt(c);
    if (at === null) return null;
    return (
        <span className="igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-muted-foreground">
            <AlarmClock className="igr:size-3.5 igr:shrink-0" aria-hidden />
            <span className="igr:truncate">{t('inboxBulk.snoozed.row', { when: clockText(at, clock) })}</span>
        </span>
    );
}

/** Sobre el editor, con la forma de abrirlo antes (quien lo lleva). */
export function SnoozedBar({ c }: { c: ConversationDetail }) {
    const at = backAt(c);
    return at === null ? null : <Until c={c} at={at} />;
}

function Until({ c, at }: { c: ConversationDetail; at: string }) {
    const { t } = useTranslation();
    const clock = useStatusClock();
    const actions = useUndoableActions(c, useMe().data?.user.id);
    return (
        <div role="group" aria-label={t('inboxBulk.snoozed.barLabel')} className="igr:flex igr:items-center igr:gap-2 igr:border-t igr:bg-muted/30 igr:px-3 igr:py-1 igr:text-support igr:md:px-4">
            <AlarmClock className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <span className="igr:min-w-0 igr:flex-1">{t('inboxBulk.snoozed.bar', { when: clockText(at, clock) })}</span>
            {isGuest(c) ? null : (
                <Button size="sm" variant="ghost" className="igr:h-7 igr:shrink-0 igr:px-2 igr:pointer-coarse:h-10" disabled={actions.busy} onClick={() => actions.setStatus('open')}>
                    {t('inboxBulk.snoozed.open')}
                </Button>
            )}
        </div>
    );
}
