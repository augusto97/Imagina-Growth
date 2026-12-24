import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { customRange, isLocalDateTime, offeredPresets, useLater } from '../later';
import { useStatusClock } from '../statusClock';
import { clockText } from '../teamStatus';
import type { ConversationDetail } from '../types';
import { useBulkChats } from './api';
import { NO_PICKS, togglePick } from './picks';
import { type BulkRequest, bulkText, shortTime } from './results';
import { useUndoLast } from './useUndoLast';

/** «Posponer» el chat abierto (0.88.0): `open()` y el diálogo para montar al lado del menú. */
export function useSnoozeDialog(c: ConversationDetail) {
    const [open, setOpen] = useState(false);
    return { open: () => setOpen(true), dialog: open ? <SnoozeDialog c={c} onClose={() => setOpen(false)} /> : null };
}

/**
 * Hasta cuándo se pospone el chat: las horas las pone el hub, y tocar una ya lo pospone. Es lo mismo que posponerlo desde la lista
 * (`SnoozeMenu` de la barra), con «Deshacer»; si ya tenía una hora, la cambia.
 */
function SnoozeDialog({ c, onClose }: { c: ConversationDetail; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clock = useStatusClock();
    const later = useLater(workspace.id, c.id).data;
    const bulk = useBulkChats(workspace.id);
    const undoLast = useUndoLast();
    const [custom, setCustom] = useState(false);
    const [at, setAt] = useState('');
    const range = customRange(new Date(), later?.timezone ?? workspace.timezone, later?.max_days ?? 30);
    const snooze = (request: BulkRequest) => {
        if (bulk.isPending) return;
        void bulk.mutateAsync({ picks: togglePick(NO_PICKS, c), request }).then(
            (result) => {
                const said = result.done > 0 && result.until ? { title: t('inboxBulk.snooze.done', { when: clockText(result.until, clock) }), detail: undefined } : bulkText(request, result, {}, clock);
                const { undo: token } = result;
                if (token !== null) toast.undo(said.title, t('common.undo'), () => undoLast(token), said.detail);
                else toast.info(said.title, said.detail);
                onClose();
            },
            (e: unknown) => void toast.error(errorMessage(e, t)),
        );
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent dirty={false} className="igr:max-w-sm">
                <DialogHeader>
                    <DialogTitle>{t('inboxBulk.snooze.one')}</DialogTitle>
                    <DialogDescription>{t('inboxBulk.snooze.help', { count: 1 })}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-1.5" aria-busy={bulk.isPending}>
                    {offeredPresets(later).map((key) => {
                        const when = later?.presets.find((p) => p.key === key)?.at;
                        return (
                            <Button key={key} type="button" variant="outline" className={CHOICE} onClick={() => snooze({ action: 'snooze', preset: key })}>
                                <span className="igr:min-w-0 igr:flex-1 igr:text-left">{t(`inbox.later.presets.${key}`)}</span>
                                {when ? <span className="igr:shrink-0 igr:text-caption igr:font-normal igr:text-muted-foreground igr:tabular-nums">{shortTime(when, clock)}</span> : null}
                            </Button>
                        );
                    })}
                    <Button type="button" variant="outline" className={CHOICE} aria-expanded={custom} onClick={() => setCustom((shown) => !shown)}>
                        {t('inbox.later.presets.custom')}
                    </Button>
                </div>
                {custom ? (
                    <form
                        className="igr:mt-4 igr:space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (isLocalDateTime(at)) snooze({ action: 'snooze', at });
                        }}
                    >
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={`snooze-at-${c.id}`}>{t('inboxBulk.snooze.field')}</Label>
                            <Input id={`snooze-at-${c.id}`} type="datetime-local" autoFocus value={at} min={range.min} max={range.max} onChange={(e) => setAt(e.target.value)} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={onClose}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" disabled={!isLocalDateTime(at)} loading={bulk.isPending}>
                                {t('inboxBulk.snooze.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

const CHOICE = 'igr:h-10 igr:w-full igr:justify-start igr:gap-2 igr:px-3 igr:font-medium igr:pointer-coarse:h-12';
