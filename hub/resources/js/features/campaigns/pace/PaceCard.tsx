import { FastForward, Gauge, Hourglass, Inbox, type LucideIcon, Pause, Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { whenLabel } from '../sendWindow';
import type { CampaignDetail, CampaignProgress } from '../types';
import { usePace, usePaceActions, usePacePreview } from './api';
import { hoursProblem, type Pace, paceSummary, type PaceStatus, type PaceView } from './pace';
import { PaceField } from './PaceField';

/*
 * En qué va una campaña por tandas y por qué (0.93.0): cuánto lleva, qué la tiene quieta, cuándo sigue y cuándo termina, con «Seguir ya» y
 * «Cambiar el ritmo». Toma el lugar de la barra de avance de las demás campañas.
 */

const ICONS: Partial<Record<PaceStatus['state'], LucideIcon>> = { sending: Send, chats: Inbox, paused: Pause };

export function PaceCard({ campaign, progress }: { campaign: CampaignDetail; progress: CampaignProgress | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const live = campaign.status === 'sending';
    const query = usePace(workspace.id, campaign.id, { live });
    const actions = usePaceActions(workspace.id, campaign.id);
    const [editing, setEditing] = useState(false);
    const view = query.data;
    const pace = view?.pace ?? campaign.pace ?? null;
    const status = view?.status ?? null;
    if (pace === null) return null;
    if (view === undefined || status === null) return blockedByError(query) ? null : <Skeleton className="igr:h-36 igr:rounded-xl" />;
    if (status.state === 'done') return status.left_out > 0 ? <LeftOut people={status.left_out} /> : null;

    const n = (v: number) => formatNumber(v, workspace.locale);
    const when = (iso: string) => whenLabel(t, iso, workspace.locale, workspace.timezone);
    const total = progress?.total ?? 0;
    const label = progress && total > 0 ? t('campaigns.progress.label', { sent: n(progress.sent), total: n(total) }) : null;
    const started = (progress?.sent ?? 0) > 0;
    const Icon = ICONS[status.state] ?? Hourglass;
    const ends = status.forecast?.ends_at ?? null;
    const chats = status.chats ?? 0;
    const resume = n(pace.resume_at ?? 0);
    /** Lo que la tiene quieta (o que está saliendo), en una frase. */
    const reason = (): string | null => {
        switch (status.state) {
            case 'chats':
                return t('campaignPace.page.chatsHelp', { resume });
            case 'plain':
                return t('campaigns.progress.nextPlain');
            case 'sending':
                return started ? t('campaignPace.page.sending') : null;
            case 'paused':
                return status.waiting !== null && !status.ignoring
                    ? t('campaignPace.page.alsoChats', { count: chats, n: n(chats), resume })
                    : t(campaign.hold?.auto ? 'campaigns.progress.held' : 'campaigns.progress.paused');
            case 'not_started':
            case 'done':
                return null;
            default:
                return started && status.next_at !== null ? t(`campaignPace.page.${status.state}`, { when: when(status.next_at) }) : null;
        }
    };
    const why = reason();
    const title =
        status.state === 'chats'
            ? t('campaignPace.page.chats', { count: chats, n: n(chats) })
            : !started && status.next_at !== null && status.state !== 'paused'
              ? t('campaignPace.page.starts', { when: when(status.next_at) })
              : (label ?? paceSummary(t, pace, workspace.locale));
    const toggleChats = (ignore: boolean) =>
        actions.chats.mutate(ignore, { onSuccess: () => toast.success(t(ignore ? 'campaignPace.page.goNowToast' : 'campaignPace.page.watchToast')) });

    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:space-y-3 igr:p-4 igr:sm:p-5">
                <div className="igr:flex igr:items-start igr:gap-3" aria-live="polite">
                    <span
                        className={cn(
                            'igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-lg',
                            status.state === 'chats' || status.state === 'paused' ? 'igr:bg-warning-soft igr:text-warning-icon' : 'igr:bg-brand-soft igr:text-primary',
                        )}
                    >
                        <Icon className="igr:size-[18px]" aria-hidden />
                    </span>
                    <div className="igr:min-w-0 igr:flex-1">
                        <h2 className="igr:text-heading igr:font-semibold igr:tabular-nums">{title}</h2>
                        {why ? <p className="igr:text-support igr:text-muted-foreground">{why}</p> : null}
                        {ends !== null && status.state !== 'paused' ? (
                            <p className="igr:text-support igr:text-muted-foreground">
                                {t(status.state === 'chats' ? 'campaignPace.page.endsNow' : pace.pause_at !== null && !status.ignoring ? 'campaignPace.page.ends' : 'campaignPace.page.endsFixed', { when: when(ends) })}
                            </p>
                        ) : null}
                    </div>
                </div>
                {label && progress ? (
                    <div className="igr:space-y-1.5">
                        <Progress value={progress.sent / total} label={label} tone={status.state === 'chats' || status.state === 'paused' ? 'warning' : 'brand'} />
                        <p className="igr:flex igr:flex-wrap igr:justify-between igr:gap-x-4 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                            {title === label ? null : <span>{label}</span>}
                            {status.batch && status.state !== 'paused' ? <span>{t('campaignPace.page.batch', { n: n(status.batch.n), sent: n(status.batch.sent), size: n(pace.size) })}</span> : null}
                            {status.pauses.count > 0 ? <span>{t('campaignPace.page.paused', { count: status.pauses.count })}</span> : null}
                        </p>
                    </div>
                ) : null}
                {status.left_out > 0 ? <p className="igr:text-support igr:text-warning">{t('campaignPace.leftOut', { count: status.left_out, n: n(status.left_out) })}</p> : null}
                {status.ignoring ? <p className="igr:text-support igr:text-muted-foreground">{t('campaignPace.page.ignoring')}</p> : null}
                <FieldError message={actions.chats.isError ? errorMessage(actions.chats.error, t) : undefined} />
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:bg-muted/30 igr:px-4 igr:py-2.5 igr:sm:px-5">
                <p className="igr:mr-auto igr:min-w-0 igr:text-caption igr:text-muted-foreground">{paceSummary(t, pace, workspace.locale)}</p>
                {status.state === 'chats' ? (
                    <Button asChild size="sm" variant="ghost">
                        <Link to={`/w/${workspace.id}/bandeja?vista=por-atender`}>{t('campaignPace.page.seeChats')}</Link>
                    </Button>
                ) : null}
                {canManage && status.ignoring ? (
                    <Button size="sm" variant="outline" loading={actions.chats.isPending} onClick={() => toggleChats(false)}>
                        {t('campaignPace.page.watch')}
                    </Button>
                ) : canManage && status.waiting !== null && status.state !== 'paused' && status.state !== 'plain' ? (
                    <Button size="sm" variant="outline" loading={actions.chats.isPending} onClick={() => toggleChats(true)}>
                        <FastForward />
                        {t('campaignPace.page.goNow')}
                    </Button>
                ) : null}
                {canManage ? (
                    <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
                        <Gauge />
                        {t('campaignPace.page.change')}
                    </Button>
                ) : null}
            </div>
            {editing ? <PaceDialog campaign={campaign} view={view} current={pace} left={Math.max(0, total - (progress?.sent ?? 0))} onClose={() => setEditing(false)} /> : null}
        </Card>
    );
}

/** Terminó y a algunas personas no les alcanzó el tiempo: se dice cuántas. */
function LeftOut({ people }: { people: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card className="igr:flex igr:items-center igr:gap-3 igr:p-4 igr:sm:p-5">
            <Hourglass className="igr:size-[18px] igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <p className="igr:text-support">{t('campaignPace.page.leftOutDone', { count: people, n: formatNumber(people, workspace.locale) })}</p>
        </Card>
    );
}

/** «Cambiar el ritmo» de una que ya está aprobada o saliendo: la misma cuenta y el mismo control de «¿Cuándo?». */
function PaceDialog({ campaign, view, current, left, onClose }: { campaign: CampaignDetail; view: PaceView; current: Pace; left: number; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [pace, setPace] = useState<Pace>(current);
    const [dropping, setDropping] = useState(false);
    const preview = usePacePreview(workspace.id, campaign.id, hoursProblem(pace.hours) ? null : { pace });
    const { change } = usePaceActions(workspace.id, campaign.id);
    // Ya la aprobaron y todavía no sale (0.94.0): el ritmo es parte de lo que se aprobó.
    const approved = campaign.started_at === null && campaign.approval?.status === 'approved' ? campaign.approval : null;
    const save = (next: Pace | null) =>
        change.mutate(next, {
            onSuccess: ({ campaign: saved }) => {
                if (saved.status === 'draft') toast.info(t('approvals.notice.paceBack'));
                else toast.success(t(next === null ? 'campaignPace.edit.dropped' : 'campaignPace.edit.saved'));
                onClose();
            },
        });
    if (dropping) {
        return (
            <ConfirmDialog
                open
                onOpenChange={setDropping}
                title={t('campaignPace.edit.dropTitle')}
                description={t('campaignPace.edit.dropHelp', { count: left, n: formatNumber(left, workspace.locale) })}
                confirmLabel={t('campaignPace.edit.drop')}
                loading={change.isPending}
                onConfirm={() => save(null)}
            />
        );
    }
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('campaignPace.edit.title')}</DialogTitle>
                    <DialogDescription>{t('campaignPace.edit.help')}</DialogDescription>
                </DialogHeader>
                {approved ? <Callout tone="info" className="igr:mb-4">{t('approvals.notice.paceApproved', { who: approved.who })}</Callout> : null}
                <PaceField
                    value={pace}
                    onChange={setPace}
                    forecast={preview.forecast}
                    counting={preview.counting}
                    proposal={view.proposal}
                    chats={view.chats}
                    teamHours={view.team_hours}
                    channel={campaign.channel}
                    locale={workspace.locale}
                    timezone={workspace.timezone}
                    running={campaign.started_at !== null}
                />
                <FieldError message={change.isError ? errorMessage(change.error, t) : undefined} />
                <DialogFooter>
                    {left > 0 ? (
                        <Button variant="ghost" className="igr:sm:mr-auto" onClick={() => setDropping(true)}>
                            {t('campaignPace.edit.drop')}
                        </Button>
                    ) : null}
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button loading={change.isPending} disabled={hoursProblem(pace.hours)} onClick={() => save(pace)}>
                        {t('campaignPace.edit.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
