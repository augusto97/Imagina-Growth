import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { whenLabel } from '../sendWindow';
import type { CampaignDetail } from '../types';
import { useNeedActions } from './api';

/**
 * Los del cupón ya salieron y otras personas esperan el mensaje sin cupón (0.94.0): Meta lo está revisando, o no lo deja enviar y hay que
 * decidir. Dice hasta cuándo esperan, y se puede resolver aquí mismo: mandarles el que lleva cupón, dejarlas por fuera o preguntarle otra vez a Meta.
 */
export function NeedWaiting({ campaign }: { campaign: CampaignDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { decide } = useNeedActions(workspace.id, campaign.id);
    const [asking, setAsking] = useState<'coupon' | 'skip' | null>(null);
    const wait = campaign.coupon_need?.waiting ?? null;
    if (wait === null || wait.people === 0 || (campaign.status !== 'sending' && campaign.status !== 'paused')) return null;
    const people = { count: wait.people, n: formatNumber(wait.people, workspace.locale) };
    const until = t('couponNeed.waiting.until', { until: whenLabel(t, wait.until, workspace.locale, workspace.timezone) });
    const run = (what: 'coupon' | 'skip' | 'retry') =>
        decide.mutate(what, {
            onSuccess: () => {
                setAsking(null);
                toast.success(t(`couponNeed.waiting.toast.${what}`));
            },
        });
    return (
        <>
            <Callout
                tone={wait.blocked ? 'warning' : 'info'}
                title={t('couponNeed.waiting.title', people)}
                action={
                    canManage ? (
                        <>
                            <Button type="button" size="sm" variant="outline" onClick={() => setAsking('coupon')}>
                                {t('couponNeed.waiting.coupon')}
                            </Button>
                            <Button type="button" size="sm" variant="ghost" onClick={() => setAsking('skip')}>
                                {t('couponNeed.waiting.skip')}
                            </Button>
                            {wait.blocked ? (
                                <Button type="button" size="sm" variant="ghost" loading={decide.isPending && decide.variables === 'retry'} onClick={() => run('retry')}>
                                    {t('couponNeed.waiting.retry')}
                                </Button>
                            ) : null}
                        </>
                    ) : undefined
                }
            >
                {`${wait.blocked ? (wait.message ?? t('couponNeed.waiting.blocked')) : t('couponNeed.waiting.review')} ${until}`}
                {asking === null && decide.isError ? <FieldError message={errorMessage(decide.error, t)} /> : null}
            </Callout>
            {asking !== null ? (
                <ConfirmDialog
                    open
                    onOpenChange={(open) => (open ? undefined : setAsking(null))}
                    tone={asking === 'skip' ? 'danger' : 'default'}
                    title={t(`couponNeed.waiting.confirm.${asking}`)}
                    description={t(`couponNeed.waiting.confirm.${asking}Help`, people)}
                    confirmLabel={t(`couponNeed.waiting.${asking}`)}
                    loading={decide.isPending}
                    onConfirm={() => run(asking)}
                >
                    <FieldError message={decide.isError ? errorMessage(decide.error, t) : undefined} />
                </ConfirmDialog>
            ) : null}
        </>
    );
}
