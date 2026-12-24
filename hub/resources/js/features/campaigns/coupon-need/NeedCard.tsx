import { SlidersHorizontal, Ticket, TicketX } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { HelpTip } from '@/components/ui/help-tip';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import type { CampaignDetail } from '../types';
import { type useNeedActions, useNeedPreview } from './api';
import { type CouponSplit, needReasons, type NeedRule, ruleSentence, sameRule } from './need';
import { RuleFields } from './RuleFields';

/*
 * En la revisión de una campaña con cupón (0.94.0): cuántas de esas personas compran sin descuento, cuánto se deja de regalar si a ellas les va
 * otro mensaje y un botón que lo hace. Ya prendido: a cuántas les toca cada mensaje y por qué. La regla siempre está escrita y se puede cambiar.
 * Si nadie (o casi nadie) compra sin descuento, no aparece.
 */

type Actions = ReturnType<typeof useNeedActions>;

export function NeedCard({ campaign, split, canManage, actions, onSeeMessage }: { campaign: CampaignDetail; split: CouponSplit; canManage: boolean; actions: Actions; /** Abre el mensaje sin cupón para revisarlo. */ onSeeMessage: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [editing, setEditing] = useState(false);
    if (!split.on && !split.offer) return null;
    const n = (v: number) => formatNumber(v, workspace.locale);
    const saving = split.saving === null ? null : formatMoney(split.saving, split.currency, workspace.locale);
    // Los avisos van en la llamada de la página: al guardar se revisa todo de nuevo y esta tarjeta sale un momento.
    const save = (rule: NeedRule) => {
        actions.save.mutate(rule, { onSuccess: () => toast.success(t(split.on ? 'couponNeed.toast.rule' : 'couponNeed.toast.on')) });
    };
    const failed = actions.save.error ?? actions.off.error;
    const rule = (
        <p className="igr:text-support igr:text-muted-foreground">
            {ruleSentence(t, split.rule)} {t('couponNeed.rule.rest')}
        </p>
    );
    const change = (
        <Button type="button" size="sm" variant="ghost" onClick={() => setEditing(true)}>
            <SlidersHorizontal />
            {t('couponNeed.rule.change')}
        </Button>
    );
    const dialog = editing ? <RuleDialog campaign={campaign} split={split} saving={actions.save.isPending} error={actions.save.error} onSave={save} onClose={() => setEditing(false)} /> : null;

    if (!split.on) {
        return (
            <Card className="igr:overflow-hidden">
                <div className="igr:flex igr:items-start igr:gap-3 igr:p-4 igr:sm:p-5">
                    <span className="igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-lg igr:bg-brand-soft igr:text-primary">
                        <Ticket className="igr:size-[18px]" aria-hidden />
                    </span>
                    <div className="igr:min-w-0 igr:flex-1 igr:space-y-1.5">
                        <h2 className="igr:text-heading igr:font-semibold igr:text-balance">
                            {split.coupon === 0 ? t('couponNeed.offer.all', { count: split.plain, n: n(split.plain) }) : t('couponNeed.offer.title', { count: split.plain, n: n(split.plain), total: n(split.people) })}
                        </h2>
                        <p className="igr:text-body">
                            {saving !== null
                                ? split.coupon === 0
                                    ? t('couponNeed.offer.savingAll', { saving })
                                    : t('couponNeed.offer.saving', { count: split.coupon, rest: n(split.coupon), saving })
                                : split.coupon === 0
                                  ? t('couponNeed.offer.noSavingAll')
                                  : t('couponNeed.offer.noSaving', { count: split.coupon, rest: n(split.coupon) })}
                            {saving !== null ? <HelpTip className="igr:ml-1 igr:align-[-2px]" content={t('couponNeed.savingHelp')} label={t('couponNeed.savingLabel')} /> : null}
                        </p>
                        {rule}
                        <FieldError message={failed ? errorMessage(failed, t) : undefined} />
                    </div>
                </div>
                {canManage ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-muted/30 igr:px-4 igr:py-2.5 igr:sm:px-5">
                        {change}
                        <Button type="button" size="sm" loading={actions.save.isPending && !editing} onClick={() => save(split.rule)}>
                            <TicketX />
                            {t('couponNeed.offer.do')}
                        </Button>
                    </div>
                ) : null}
                {dialog}
            </Card>
        );
    }

    const reasons = needReasons(t, split);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('couponNeed.on.title')} description={t('couponNeed.on.help')} />
            <FigureStrip bleed label={t('couponNeed.on.title')}>
                <FigureItem label={t('couponNeed.on.coupon')} value={n(split.coupon)} />
                <FigureItem label={t('couponNeed.on.plain')} value={n(split.plain)} />
                {saving !== null ? <FigureItem label={t('couponNeed.on.saving')} value={saving} help={t('couponNeed.savingHelp')} /> : null}
            </FigureStrip>
            <div className={CARD_ROWS}>
                {split.still_talks ? (
                    <div className="igr:p-3 igr:sm:px-5">
                        <Callout
                            tone="warning"
                            title={t('couponNeed.on.talks')}
                            action={
                                canManage ? (
                                    <Button type="button" size="sm" variant="outline" onClick={onSeeMessage}>
                                        {t('couponNeed.on.talksDo')}
                                    </Button>
                                ) : undefined
                            }
                        >
                            {t('couponNeed.on.talksHelp')}
                        </Callout>
                    </div>
                ) : null}
                {split.plain === 0 ? <p className="igr:px-4 igr:py-3 igr:text-support igr:text-warning igr:sm:px-5">{t('couponNeed.on.nobody')}</p> : null}
                {reasons.length > 0 ? (
                    <div className="igr:px-4 igr:py-3 igr:sm:px-5">
                        <h3 className="igr:text-support igr:font-medium">{t('couponNeed.on.why')}</h3>
                        <ul className="igr:mt-1.5 igr:space-y-1 igr:text-support igr:text-muted-foreground">
                            {reasons.map((r) => (
                                <li key={r.reason} className="igr:flex igr:items-baseline igr:justify-between igr:gap-4">
                                    <span className="igr:min-w-0">{r.label}</span>
                                    <span className="igr:shrink-0 igr:text-foreground igr:tabular-nums">{n(r.count)}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                <div className="igr:space-y-1 igr:px-4 igr:py-3 igr:sm:px-5">
                    <h3 className="igr:text-support igr:font-medium">{t('couponNeed.rule.title')}</h3>
                    {rule}
                    <FieldError message={failed ? errorMessage(failed, t) : undefined} />
                </div>
            </div>
            {canManage ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-muted/30 igr:px-4 igr:py-2.5 igr:sm:px-5">
                    <Button type="button" size="sm" variant="ghost" className="igr:mr-auto igr:-ml-2.5 igr:text-muted-foreground" loading={actions.off.isPending} onClick={() => actions.off.mutate(undefined, { onSuccess: () => toast.success(t('couponNeed.toast.off')) })}>
                        {t('couponNeed.on.off')}
                    </Button>
                    {change}
                    <Button type="button" size="sm" variant="outline" onClick={onSeeMessage}>
                        {t('couponNeed.on.see')}
                    </Button>
                </div>
            ) : null}
            {dialog}
        </Card>
    );
}

/** Cambiar la regla con lo que pasaría a la vista: a cuántas les tocaría cada mensaje y cuánto se dejaría de regalar. */
function RuleDialog({ campaign, split, saving, error, onSave, onClose }: { campaign: CampaignDetail; split: CouponSplit; saving: boolean; error: unknown; onSave: (rule: NeedRule) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [rule, setRule] = useState<NeedRule>(split.rule);
    const same = sameRule(rule, split.rule);
    const preview = useNeedPreview(workspace.id, campaign.id, same ? null : rule);
    const seen = same ? split : (preview.data?.split ?? null);
    const n = (v: number) => formatNumber(v, workspace.locale);
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('couponNeed.rule.title')}</DialogTitle>
                    <DialogDescription>{t('couponNeed.rule.help')}</DialogDescription>
                </DialogHeader>
                <RuleFields rule={rule} onChange={setRule} disabled={saving} />
                <div aria-live="polite" className={cn('igr:mt-4 igr:rounded-lg igr:bg-muted/60 igr:px-3.5 igr:py-3 igr:text-support igr:transition-opacity', preview.isFetching && 'igr:opacity-60')}>
                    {seen === null ? (
                        <p className="igr:text-muted-foreground">{preview.error ? errorMessage(preview.error, t) : t('couponNeed.rule.counting')}</p>
                    ) : seen.plain === 0 ? (
                        <p>{t('couponNeed.rule.nobody')}</p>
                    ) : (
                        <>
                            <p className="igr:font-medium">{t('couponNeed.rule.result', { count: seen.plain, plain: n(seen.plain), coupon: n(seen.coupon) })}</p>
                            {seen.saving !== null ? <p className="igr:text-muted-foreground">{t('couponNeed.rule.resultSaving', { saving: formatMoney(seen.saving, seen.currency, workspace.locale) })}</p> : null}
                        </>
                    )}
                </div>
                <FieldError message={error ? errorMessage(error, t) : undefined} />
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" loading={saving} disabled={split.on && same} onClick={() => onSave(rule)}>
                        {t(split.on ? 'couponNeed.rule.save' : 'couponNeed.offer.do')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
