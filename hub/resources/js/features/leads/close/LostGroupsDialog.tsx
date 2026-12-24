import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { InlineFold } from '@/components/ui/fold';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { PickMenu } from '@/components/ui/pick-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useGroupLost, useLostGroups, useLostReasons } from './api';
import { lostAccepted, type LostTargets, lostTargets } from './lost';
import type { LostGroups, LostReason, LostText } from './types';

/** Cuántos textos de cada grupo se ven de entrada. */
const SHOWN = 5;

/**
 * Los motivos escritos a mano, agrupados (0.92.0): es una propuesta, y cada texto se puede pasar a otro motivo o dejar como está. Lo escrito no se pierde:
 * queda de detalle. Cada vez que se agrupa se puede deshacer, también días después.
 */
export function LostGroupsDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const groups = useLostGroups(workspace.id);
    const list = useLostReasons(workspace.id);
    const failed = blockedByError(groups) ? groups : list;
    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent className="igr:sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('leadClose.lost.groups.title')}</DialogTitle>
                    <DialogDescription>{t(groups.data?.total === 0 ? 'leadClose.lost.groups.none' : 'leadClose.lost.groups.help')}</DialogDescription>
                </DialogHeader>
                {blockedByError(failed) ? (
                    <ErrorState error={failed.error} onRetry={() => void failed.refetch()} />
                ) : groups.data === undefined || list.data === undefined ? (
                    <Skeleton className="igr:h-48" />
                ) : (
                    <Groups key={groups.data.batches[0]?.id ?? 'none'} groups={groups.data} reasons={list.data.reasons.filter((r) => !r.off)} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function Groups({ groups, reasons, onClose }: { groups: LostGroups; reasons: LostReason[]; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { accept, undo } = useGroupLost(workspace.id);
    const [to, setTo] = useState<LostTargets>(() => lostTargets(groups));
    const n = (count: number) => ({ count, formatted: formatNumber(count, workspace.locale) });
    const chosen = lostAccepted(groups, to);
    const undoBatch = (id: string) => undo.mutate(id, { onSuccess: (r) => toast.success(t('leadClose.lost.groups.undone', n(r.changed))), onError: (e) => toast.error(errorMessage(e, t)) });
    const line = (x: LostText) => (
        <li key={x.text} className="igr:grid igr:items-center igr:gap-x-3 igr:gap-y-1 igr:py-2 igr:sm:grid-cols-[minmax(0,1fr)_13rem]">
            <span className="igr:min-w-0 igr:text-support igr:break-words">
                «{x.text}»{x.count > 1 ? <span className="igr:text-muted-foreground"> · {t('leadClose.lost.report.total', n(x.count))}</span> : null}
            </span>
            <Target text={x.text} value={to[x.text] ?? ''} reasons={reasons} onPick={(key) => setTo({ ...to, [x.text]: key })} />
        </li>
    );
    const lines = (texts: LostText[]) => (
        <>
            <ul className="igr:divide-y">{texts.slice(0, SHOWN).map(line)}</ul>
            {texts.length > SHOWN ? (
                <InlineFold label={t('leadClose.lost.groups.more', n(texts.length - SHOWN))} className="igr:text-muted-foreground">
                    <ul className="igr:divide-y igr:text-foreground">{texts.slice(SHOWN).map(line)}</ul>
                </InlineFold>
            ) : null}
        </>
    );
    return (
        <>
            <div className="igr:space-y-5">
                {groups.groups.map((g) => (
                    <section key={g.key}>
                        <h3 className="igr:text-support igr:font-semibold">
                            {g.label} <span className="igr:font-normal igr:text-muted-foreground">· {t('leadClose.lost.report.total', n(g.count))}</span>
                        </h3>
                        {lines(g.texts)}
                    </section>
                ))}
                {groups.rest.length > 0 ? (
                    <section>
                        <h3 className="igr:text-support igr:font-semibold">{t('leadClose.lost.groups.rest')}</h3>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('leadClose.lost.groups.restHelp')}</p>
                        {lines(groups.rest)}
                        {groups.rest_more > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('leadClose.lost.groups.restMore', n(groups.rest_more))}</p> : null}
                    </section>
                ) : null}
                {groups.batches.length > 0 ? (
                    <section>
                        <h3 className="igr:text-support igr:font-semibold">{t('leadClose.lost.groups.batches')}</h3>
                        <ul className="igr:divide-y">
                            {groups.batches.map((b) => {
                                const said = t('leadClose.lost.groups.batch', { ...n(b.count), at: formatDateTime(b.at, workspace.locale, workspace.timezone) });
                                return (
                                    <li key={b.id} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:py-1 igr:text-support">
                                        <span className="igr:min-w-0">{said}</span>
                                        <Button type="button" variant="ghost" size="sm" disabled={undo.isPending} aria-label={`${t('leadClose.lost.groups.undo')}: ${said}`} onClick={() => undoBatch(b.id)}>
                                            {t('leadClose.lost.groups.undo')}
                                        </Button>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                ) : null}
                <FieldError message={accept.isError ? errorMessage(accept.error, t) : undefined} />
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.close')}
                </Button>
                {groups.total > 0 ? (
                    <Button
                        type="button"
                        disabled={chosen.count === 0}
                        loading={accept.isPending}
                        onClick={() =>
                            accept.mutate(chosen.groups, {
                                onSuccess: (r) => {
                                    const batch = r.batches[0]?.id;
                                    const done = t('leadClose.lost.groups.done', n(r.changed));
                                    if (batch && r.changed > 0) toast.undo(done, t('leadClose.lost.groups.undo'), () => undoBatch(batch));
                                    else toast.success(done);
                                    if (r.total === 0) onClose();
                                },
                            })
                        }
                    >
                        {t('leadClose.lost.groups.accept', n(chosen.count))}
                    </Button>
                ) : null}
            </DialogFooter>
        </>
    );
}

function Target({ text, value, reasons, onPick }: { text: string; value: string; reasons: LostReason[]; onPick: (key: string) => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:[&>div>span]:sr-only">
            <PickMenu
                label={t('leadClose.lost.groups.into', { text })}
                value={value}
                quiet={value === ''}
                options={[...reasons.map((r) => ({ value: r.key, label: r.label })), { value: '', label: t('leadClose.lost.groups.leave'), apart: true }]}
                onPick={onPick}
            />
        </div>
    );
}
