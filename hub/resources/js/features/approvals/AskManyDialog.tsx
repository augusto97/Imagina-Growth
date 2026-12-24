import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { useBasicCampaigns } from '@/features/campaigns/api';
import type { CampaignSummary } from '@/features/campaigns/types';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { ApprovalTag } from './ApprovalTag';
import { AskedView } from './AskedView';
import { AskForm } from './AskForm';
import { byMonth, type MonthGroup } from './status';
import type { ApprovalRequest } from './types';
import { type Checked, useCheckMany } from './useCheckMany';

/** Las que caben en un enlace; lo mismo que admite el servidor. */
const MAX = 20;
/** Los borradores que se traen para elegir. */
const DRAFTS = 100;

/** Pedir varias a la vez (0.94.0): «las 4 de enero» en un solo enlace. Se eligen, se revisan una por una y se piden juntas. */
export function AskManyDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const [checked, setChecked] = useState<Checked | null>(null);
    const [asked, setAsked] = useState<ApprovalRequest | null>(null);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent dirty={asked === null && checked !== null ? undefined : false} className="igr:max-w-lg" aria-describedby={undefined}>
                {asked !== null ? (
                    <AskedView request={asked} title={t('approvals.sent.title', { count: asked.items.length, who: asked.who })} onClose={onClose} />
                ) : checked !== null ? (
                    <AskForm campaigns={checked.ready} left={checked.left} onAsked={setAsked} onCancel={onClose} />
                ) : (
                    <Pick onChecked={setChecked} onClose={onClose} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function Pick({ onChecked, onClose }: { onChecked: (checked: Checked) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const drafts = useBasicCampaigns(workspace.id, { group: 'draft', perPage: DRAFTS });
    const { progress, check } = useCheckMany();
    const [picked, setPicked] = useState<ReadonlySet<string>>(new Set());
    // Las que alguien ya aprobó no se piden otra vez.
    const rows = (drafts.data?.data ?? []).filter((c) => c.approval?.status !== 'approved');
    const pick = (ids: string[], on: boolean) => setPicked((all) => new Set(on ? [...all, ...ids] : [...all].filter((id) => !ids.includes(id))));
    const chosen = rows.filter((c) => picked.has(c.id));

    const go = () =>
        void check(chosen.map((c) => c.id)).then(
            (out) => out !== null && onChecked(out),
            (e: unknown) => toast.error(errorMessage(e, t)),
        );

    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('approvals.many.title')}</DialogTitle>
                <DialogDescription>{t('approvals.many.help')}</DialogDescription>
            </DialogHeader>
            {blockedByError(drafts) ? (
                <ErrorState error={drafts.error} onRetry={() => void drafts.refetch()} />
            ) : drafts.isPending ? (
                <div className="igr:space-y-2" aria-busy>
                    <Skeleton className="igr:h-10" />
                    <Skeleton className="igr:h-10" />
                    <Skeleton className="igr:h-10" />
                </div>
            ) : rows.length === 0 ? (
                <p className="igr:text-body igr:text-muted-foreground">{t('approvals.many.empty')}</p>
            ) : (
                <div className="igr:space-y-4">
                    {byMonth(rows, workspace.locale, workspace.timezone).map((g) => (
                        <Month key={g.key} group={g} picked={picked} disabled={progress !== null} onPick={pick} />
                    ))}
                </div>
            )}
            <DialogFooter>
                {progress ? (
                    <div className="igr:w-full igr:space-y-1.5 igr:pb-2" role="status">
                        <p className="igr:text-support igr:text-muted-foreground">{t('approvals.many.checking', { n: Math.min(progress.done + 1, progress.total), total: progress.total })}</p>
                        <Progress value={progress.done / progress.total} label={t('approvals.many.progress')} />
                    </div>
                ) : chosen.length > MAX ? (
                    <p className="igr:w-full igr:pb-2 igr:text-support igr:text-warning" role="status">
                        {t('approvals.many.max', { count: MAX })}
                    </p>
                ) : null}
                <Button type="button" variant="ghost" onClick={onClose}>
                    {rows.length === 0 && !drafts.isPending ? t('common.close') : t('common.cancel')}
                </Button>
                {rows.length > 0 ? (
                    <Button type="button" loading={progress !== null} disabled={chosen.length === 0 || chosen.length > MAX} onClick={go}>
                        {chosen.length === 0 ? t('approvals.many.next') : t('approvals.many.nextCount', { count: chosen.length })}
                    </Button>
                ) : null}
            </DialogFooter>
        </>
    );
}

/** Un mes: todas de una vez, o cada una. */
function Month({ group: g, picked, disabled, onPick }: { group: MonthGroup<CampaignSummary>; picked: ReadonlySet<string>; disabled: boolean; onPick: (ids: string[], on: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const base = useId();
    const ids = g.rows.map((c) => c.id);
    const on = ids.filter((id) => picked.has(id)).length;
    const label = g.label === null ? t('approvals.many.undated') : g.rows.length > 1 ? t('approvals.many.month', { count: g.rows.length, month: g.label }) : g.label;
    return (
        <fieldset disabled={disabled}>
            {g.rows.length > 1 ? (
                <div className="igr:flex igr:items-center igr:gap-3 igr:pb-1">
                    <Checkbox id={`${base}-all`} checked={on === ids.length} onChange={(e) => onPick(ids, e.target.checked)} />
                    <label htmlFor={`${base}-all`} className="igr:cursor-pointer igr:py-1 igr:text-support igr:font-semibold igr:pointer-coarse:py-2">
                        {label}
                    </label>
                </div>
            ) : (
                <legend className="igr:pb-1 igr:text-support igr:font-semibold igr:first-letter:uppercase">{label}</legend>
            )}
            <ul className="igr:divide-y igr:border-y">
                {g.rows.map((c) => (
                    <li key={c.id} className="igr:flex igr:items-start igr:gap-3">
                        <Checkbox id={`${base}-${c.id}`} className="igr:mt-3" checked={picked.has(c.id)} onChange={(e) => onPick([c.id], e.target.checked)} />
                        <label htmlFor={`${base}-${c.id}`} className="igr:min-w-0 igr:flex-1 igr:cursor-pointer igr:py-2.5 igr:text-support">
                            <span className="igr:block igr:font-medium igr:break-words">{c.name}</span>
                            <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-muted-foreground">
                                {c.send_at ? formatDateTime(c.send_at, workspace.locale, workspace.timezone) : t('approvals.many.onceApproved')}
                                <ApprovalTag campaign={c} />
                            </span>
                        </label>
                    </li>
                ))}
            </ul>
        </fieldset>
    );
}
