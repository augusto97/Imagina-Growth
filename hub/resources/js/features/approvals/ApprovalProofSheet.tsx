import type { TFunction } from 'i18next';
import { CheckCheck, ChevronRight, CircleSlash, Clock, MessageSquareText, RefreshCw, TimerOff, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useApprovalCopy, useApprovalHistory } from './api';
import { SeenCampaign } from './SeenCampaign';
import type { ApprovalEntry, ApprovalStatus } from './types';

const LOOK: Record<ApprovalStatus, { Icon: LucideIcon; tone: string }> = {
    approved: { Icon: CheckCheck, tone: 'igr:text-success-icon' },
    changes: { Icon: MessageSquareText, tone: 'igr:text-warning-icon' },
    waiting: { Icon: Clock, tone: 'igr:text-info-icon' },
    outdated: { Icon: RefreshCw, tone: 'igr:text-warning-icon' },
    expired: { Icon: TimerOff, tone: 'igr:text-warning-icon' },
    cancelled: { Icon: CircleSlash, tone: 'igr:text-muted-foreground' },
};

/**
 * La prueba de una aprobación (0.94.0): quién respondió, cuándo, desde dónde y exactamente qué vio, aunque la campaña haya cambiado después. Con
 * las veces que se pidió antes, cada una con lo suyo.
 */
export function ApprovalProofSheet({ campaign, onClose }: { campaign: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const history = useApprovalHistory(workspace.id, campaign);
    const entries = history.data?.data ?? [];
    const [picked, setPicked] = useState<string | null>(null);
    // La que vale hoy; si se anuló, la última.
    const current = entries.find((e) => e.id === picked) ?? entries.find((e) => e.live) ?? entries[0];
    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent className="igr:max-w-xl" dirty={false}>
                <SheetHeader>
                    <SheetTitle>{t('approvals.proof.title')}</SheetTitle>
                    <SheetDescription>{t('approvals.proof.help')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-6">
                    <StaleLine query={history} />
                    {blockedByError(history) ? (
                        <ErrorState error={history.error} onRetry={() => void history.refetch()} />
                    ) : history.isPending ? (
                        <Skeleton className="igr:h-64 igr:rounded-xl" />
                    ) : current ? (
                        <>
                            <Entry entry={current} />
                            <Seen entry={current} />
                            {entries.length > 1 ? (
                                <section>
                                    <h3 className="igr:mb-2 igr:text-support igr:font-semibold">{t('approvals.proof.others')}</h3>
                                    <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border">
                                        {entries
                                            .filter((e) => e.id !== current.id)
                                            .map((e) => (
                                                <li key={e.id}>
                                                    <button
                                                        type="button"
                                                        onClick={() => setPicked(e.id)}
                                                        className="igr:flex igr:w-full igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:text-left igr:text-support igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset"
                                                    >
                                                        <span className="igr:min-w-0 igr:flex-1">
                                                            <span className="igr:block igr:font-medium">{said(t, e)}</span>
                                                            <span className="igr:block igr:text-muted-foreground">{formatDateTime(e.answered_at ?? e.asked_at, workspace.locale, workspace.timezone)}</span>
                                                        </span>
                                                        <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                                    </button>
                                                </li>
                                            ))}
                                    </ul>
                                </section>
                            ) : null}
                        </>
                    ) : (
                        <p className="igr:text-support igr:text-muted-foreground">{t('approvals.proof.empty')}</p>
                    )}
                </SheetBody>
            </SheetContent>
        </Sheet>
    );
}

/** «Laura Gómez la aprobó»; si después cambió, también se dice: lo que respondió sigue siendo la prueba. */
const said = (t: TFunction, e: ApprovalEntry): string => t(`approvals.proof.status.${e.status === 'outdated' && e.answered_at !== null ? 'outdatedAfter' : e.status}`, { name: e.answered_name ?? e.person ?? '' });

/** Quién respondió, cuándo, desde dónde y quién la pidió. */
export function Entry({ entry: e }: { entry: ApprovalEntry }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { Icon, tone } = LOOK[e.status];
    const when = (iso: string | null) => formatDateTime(iso, workspace.locale, workspace.timezone);
    const rows = [
        e.answered_at ? { label: t('approvals.proof.when'), value: when(e.answered_at) } : e.closed_at && e.status !== 'waiting' ? { label: t('approvals.proof.closed'), value: when(e.closed_at) } : null,
        e.answered_from ? { label: t('approvals.proof.from'), value: e.answered_from } : null,
        // Si la aprobó al programarla nadie se la pidió.
        e.channel === 'panel' ? { label: t('approvals.proof.how'), value: t('approvals.proof.panel') } : null,
        e.channel !== 'panel' ? { label: t('approvals.proof.asked'), value: e.asked_by ? t('approvals.proof.askedBy', { name: e.asked_by, when: when(e.asked_at) }) : when(e.asked_at) } : null,
        e.channel !== 'panel' && e.answered_name !== null && e.person !== null && e.answered_name !== e.person ? { label: t('approvals.proof.askedTo'), value: e.person } : null,
        e.changed && e.status === 'outdated' ? { label: t('approvals.proof.changed'), value: e.changed } : null,
    ].filter((r) => r !== null);
    return (
        <section>
            <h3 className="igr:flex igr:items-start igr:gap-2 igr:text-heading igr:font-semibold">
                <Icon className={cn('igr:mt-1 igr:size-4 igr:shrink-0', tone)} strokeWidth={2.4} aria-hidden />
                {said(t, e)}
            </h3>
            {e.comment ? <p className="igr:mt-2 igr:rounded-xl igr:bg-warning-soft igr:px-3.5 igr:py-3 igr:text-support igr:break-words igr:whitespace-pre-line">«{e.comment}»</p> : null}
            <dl className="igr:mt-3 igr:space-y-1.5 igr:text-support">
                {rows.map((r) => (
                    <div key={r.label} className="igr:flex igr:gap-3">
                        <dt className="igr:w-28 igr:shrink-0 igr:text-muted-foreground">{r.label}</dt>
                        <dd className="igr:min-w-0 igr:break-words igr:first-letter:uppercase">{r.value}</dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}

function Seen({ entry: e }: { entry: ApprovalEntry }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const copy = useApprovalCopy(workspace.id, e.id);
    return (
        <section className="igr:border-t igr:pt-5">
            <h3 className="igr:mb-3 igr:text-support igr:font-semibold">{t(`approvals.proof.${e.answered_at !== null ? 'saw' : e.status === 'waiting' ? 'sees' : 'sent'}`)}</h3>
            {blockedByError(copy) ? <ErrorState error={copy.error} onRetry={() => void copy.refetch()} /> : copy.data ? <SeenCampaign copy={copy.data} business={workspace.name} /> : <Skeleton className="igr:h-72 igr:rounded-xl" />}
        </section>
    );
}
