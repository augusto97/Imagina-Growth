import { ArrowRight, Check, ChevronLeft, ChevronRight, Hourglass, ShieldAlert, Users, X } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type ReferralFilter, useReferrals, useReviewReferral } from './api';
import { ApproveHeldButton } from './ApproveHeldButton';
import { isHeld, ReferralStatusBadge, SignalBadges } from './labels';
import type { PersonRef, Referral, ReferralStatus } from './types';

const STATUSES: ReferralStatus[] = ['signed_up', 'ordered', 'qualified', 'rewarded', 'rejected'];

/** Referidos con su estado, señales de fraude y la decisión en un clic para los que esperan revisión. */
export function ReferralsTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const [params] = useSearchParams();
    const [filter, setFilter] = useState<ReferralFilter>(() => ({ status: '', review: params.get('revision') === '1', held: params.get('revision') === 'anteriores', page: 1 }));
    const list = useReferrals(workspace.id, filter);
    const review = useReviewReferral(workspace.id);
    const counts = list.data?.counts ?? {};
    const total = Object.values(counts).reduce((a, n) => a + n, 0);
    const n = (v: number) => formatNumber(v, workspace.locale);

    const decide = (r: Referral, decision: 'approve' | 'reject') =>
        review.mutate(
            { id: r.id, decision },
            {
                onSuccess: (updated) => toast.success(decision === 'approve' ? (updated.status === 'rewarded' ? t('referrals.review.approvedRewarded') : t('referrals.review.approved')) : t('referrals.review.rejected')),
                onError: (error) => toast.error(t('referrals.review.failed'), isApiError(error) ? error.message : undefined),
            },
        );
    const needsDecision = (r: Referral) => r.review_status === 'pending_review' || isHeld(r);
    const showDecision = canManage && (filter.review || (list.data?.data.some(needsDecision) ?? false));
    const held = list.data?.held ?? 0;

    return (
        <div className="igr:space-y-3">
            <ChipGroup label={t('referrals.list.statusFilter')} scroll>
                <Chip pressed={!filter.review && !filter.held && filter.status === ''} onClick={() => setFilter({ status: '', review: false, page: 1 })} count={total > 0 ? n(total) : undefined}>
                    {t('referrals.list.all')}
                </Chip>
                <Chip pressed={filter.review} onClick={() => setFilter({ status: '', review: true, page: 1 })} count={n(list.data?.pending_review ?? 0)}>
                    <ShieldAlert className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
                    {t('referrals.list.toReview')}
                </Chip>
                {held > 0 || filter.held ? (
                    <Chip pressed={filter.held === true} onClick={() => setFilter({ status: '', review: false, held: true, page: 1 })} count={n(held)}>
                        <Hourglass className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
                        {t('referrals.held.filter')}
                    </Chip>
                ) : null}
                {STATUSES.map((s) => (
                    <Chip key={s} pressed={!filter.review && !filter.held && filter.status === s} onClick={() => setFilter({ status: s, review: false, page: 1 })} count={n(counts[s] ?? 0)}>
                        {t(`referrals.status.${s}`)}
                    </Chip>
                ))}
            </ChipGroup>
            {filter.review ? <Callout tone="info">{t('referrals.review.explainer')}</Callout> : null}
            {filter.held && held > 0 ? (
                <Callout tone="info" action={canManage ? <ApproveHeldButton kind="referrals" count={held} /> : undefined}>
                    {t('referrals.held.referralsHelp')}
                </Callout>
            ) : null}
            <StaleLine query={list} />
            {list.isPending ? (
                <Card className="igr:divide-y igr:overflow-hidden">
                    {[0, 1, 2, 3, 4, 5].map((i) => (
                        <div key={i} className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3">
                            <Skeleton className="igr:h-3 igr:w-16" />
                            <Skeleton className="igr:size-7 igr:rounded-full" />
                            <Skeleton className="igr:h-3 igr:w-40" />
                            <Skeleton className="igr:ml-auto igr:h-5 igr:w-20 igr:rounded-full" />
                        </div>
                    ))}
                </Card>
            ) : blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.data.data.length === 0 ? (
                <EmptyState
                    icon={filter.review ? ShieldAlert : Users}
                    title={filter.held ? t('referrals.held.empty') : filter.review ? t('referrals.list.emptyReview') : filter.status !== '' ? t('referrals.list.emptyStatus') : t('referrals.list.emptyTitle')}
                    description={filter.held ? undefined : filter.review ? t('referrals.list.emptyReviewHelp') : filter.status !== '' ? undefined : t('referrals.list.emptyDescription')}
                />
            ) : (
                <Card className="igr:overflow-hidden">
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('referrals.list.date')}</TH>
                                <TH>{t('referrals.list.pair')}</TH>
                                <TH>{t('referrals.list.status')}</TH>
                                <TH>{t('referrals.list.signals')}</TH>
                                <TH className="igr:text-right">{t('referrals.list.order')}</TH>
                                <TH>{t('referrals.list.reward')}</TH>
                                {showDecision ? <TH className="igr:text-right">{t('referrals.list.decision')}</TH> : null}
                            </TR>
                        </THead>
                        <TBody>
                            {list.data.data.map((r) => (
                                <TR key={r.id} className={needsDecision(r) ? 'igr:bg-warning-soft' : undefined}>
                                    <TD className="igr:whitespace-nowrap igr:text-muted-foreground">{formatDate(r.created_at, workspace.locale, workspace.timezone)}</TD>
                                    <TD>
                                        <span className="igr:flex igr:items-center igr:gap-2">
                                            <Person person={r.referrer} sub={<span className="igr:font-mono">{r.code}</span>} />
                                            <ArrowRight className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-label={t('referrals.list.brought')} />
                                            {r.friend ? <Person person={r.friend} sub={t('referrals.list.friend')} /> : <span className="igr:text-caption igr:text-muted-foreground">{t('referrals.list.noFriendYet')}</span>}
                                        </span>
                                    </TD>
                                    <TD>
                                        <ReferralStatusBadge referral={r} />
                                        {r.rejected_reason ? <span className="igr:mt-1 igr:block igr:text-caption igr:text-muted-foreground">{t(`referrals.rejectedReason.${r.rejected_reason}`)}</span> : null}
                                        {r.status === 'ordered' && r.qualifies_at && !isHeld(r) ? (
                                            <span className="igr:mt-1 igr:block igr:text-caption igr:text-muted-foreground">{t('referrals.list.qualifiesOn', { date: formatDate(r.qualifies_at, workspace.locale, workspace.timezone) })}</span>
                                        ) : null}
                                    </TD>
                                    <TD>
                                        <SignalBadges signals={r.signals} />
                                    </TD>
                                    <TD className="igr:text-right igr:tabular-nums">
                                        {r.order ? (
                                            <>
                                                <span className="igr:block igr:font-medium">{formatMoney(r.order_amount_ws ?? 0, workspace.currency, workspace.locale)}</span>
                                                <span className="igr:text-caption igr:text-muted-foreground">#{r.order.number}</span>
                                            </>
                                        ) : (
                                            <span className="igr:text-muted-foreground">{r.friend_coupon ? t('referrals.list.couponSent') : '—'}</span>
                                        )}
                                    </TD>
                                    <TD className="igr:text-caption">
                                        {r.reward?.state === 'done' ? (
                                            <span className="igr:first-letter:uppercase">{r.reward.label}</span>
                                        ) : r.reward?.state === 'failed' ? (
                                            <span className="igr:text-destructive">{t(`referrals.rewardError.${r.reward.error ?? 'unknown'}`)}</span>
                                        ) : (
                                            <span className="igr:text-muted-foreground">—</span>
                                        )}
                                    </TD>
                                    {showDecision ? (
                                        <TD className="igr:text-right">
                                            {needsDecision(r) ? (
                                                <div className="igr:inline-flex igr:gap-1.5">
                                                    <Button
                                                        size="icon"
                                                        variant="outline"
                                                        onClick={() => decide(r, 'reject')}
                                                        disabled={review.isPending}
                                                        aria-label={t('referrals.review.rejectOne', { name: r.friend?.name ?? r.code })}
                                                        title={t('referrals.review.reject')}
                                                    >
                                                        <X />
                                                    </Button>
                                                    <Button size="icon" onClick={() => decide(r, 'approve')} disabled={review.isPending} aria-label={t('referrals.review.approveOne', { name: r.friend?.name ?? r.code })} title={t('referrals.review.approve')}>
                                                        <Check />
                                                    </Button>
                                                </div>
                                            ) : null}
                                        </TD>
                                    ) : null}
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </Card>
            )}
            {list.data && list.data.data.length > 0 ? (
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                    <span>{t('referrals.list.total', { count: list.data.meta.total, n: n(list.data.meta.total) })}</span>
                    {list.data.meta.last_page > 1 ? (
                        <span className="igr:flex igr:items-center igr:gap-2">
                            {t('referrals.list.page', { page: list.data.meta.page, last: list.data.meta.last_page })}
                            <Button size="icon" variant="outline" aria-label={t('referrals.list.prev')} disabled={filter.page <= 1} onClick={() => setFilter({ ...filter, page: filter.page - 1 })}>
                                <ChevronLeft />
                            </Button>
                            <Button size="icon" variant="outline" aria-label={t('referrals.list.next')} disabled={filter.page >= list.data.meta.last_page} onClick={() => setFilter({ ...filter, page: filter.page + 1 })}>
                                <ChevronRight />
                            </Button>
                        </span>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

function Person({ person, sub }: { person: PersonRef | null; sub: ReactNode }) {
    const { t } = useTranslation();
    return (
        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
            <Avatar name={person?.name ?? '?'} seed={person?.id} size="sm" />
            <span className="igr:min-w-0">
                <span className="igr:block igr:max-w-40 igr:truncate igr:font-medium">{person?.name ?? t('referrals.hiddenPerson')}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">{sub}</span>
            </span>
        </span>
    );
}
