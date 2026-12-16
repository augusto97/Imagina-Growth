import { Ticket } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { formatDateTime, formatNumber } from '@/lib/format';
import { COUPON_KINDS, COUPON_MAX_DAYS, COUPON_PREFIX_MAX, codeExample, type CouponDraft, type CouponHint, couponPause, couponProblem, variantsWithoutCode } from './coupon';
import type { CampaignDetail, CampaignOptions, CampaignReport, CouponIssue, Variant } from './types';

/*
 * Cupón único por persona en campañas (0.34.0, revisión de módulos M13): el formulario del asistente, lo que impide
 * aprobar, el aviso cuando la tienda no crea los cupones y la línea del informe.
 */

/**
 * «Cupón para cada persona» (en «Tu mensaje» desde la 0.62.0): apagado por defecto. `hints` dice qué mensajes muestran
 * el código; sin ellas, las de las plantillas de las opciones.
 */
export function CouponFields({
    draft,
    onChange,
    options,
    variants,
    hints,
    currency,
    workspaceId,
    canManage,
}: {
    draft: CouponDraft;
    onChange: (draft: CouponDraft) => void;
    options: CampaignOptions;
    variants: Variant[];
    hints?: readonly CouponHint[];
    currency: string;
    workspaceId: string;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    const maxDays = options.coupons?.max_days ?? COUPON_MAX_DAYS;
    const available = options.coupons?.available ?? false;
    const problem = couponProblem(draft, maxDays);
    const missing = draft.enabled ? variantsWithoutCode(variants, hints ?? options.templates) : [];
    const set = (patch: Partial<CouponDraft>) => onChange({ ...draft, ...patch });

    return (
        <section className="igr:space-y-3 igr:rounded-lg igr:border igr:p-3" aria-labelledby="coupon-title">
            <h3 id="coupon-title" className="igr:sr-only">
                {t('campaigns.coupon.title')}
            </h3>
            <Switch
                checked={draft.enabled}
                onCheckedChange={(enabled) => set({ enabled })}
                disabled={!canManage}
                label={t('campaigns.coupon.toggle')}
                description={t('campaigns.coupon.help')}
            />
            {draft.enabled && !available ? (
                <Callout
                    tone="warning"
                    action={
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspaceId}/sitios`}>{t('campaigns.coupon.goStore')}</Link>
                        </Button>
                    }
                >
                    {t('campaigns.coupon.noSite')}
                </Callout>
            ) : null}
            {draft.enabled ? (
                <>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-4">
                        <div>
                            <Label htmlFor="coupon-kind">{t('campaigns.coupon.kind')}</Label>
                            <Select
                                id="coupon-kind"
                                className="igr:mt-1"
                                value={draft.kind}
                                onChange={(e) => set({ kind: COUPON_KINDS.find((k) => k === e.target.value) ?? 'percent' })}
                                disabled={!canManage}
                            >
                                {COUPON_KINDS.map((k) => (
                                    <option key={k} value={k}>
                                        {t(`campaigns.coupon.kinds.${k}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {draft.kind !== 'free_shipping' ? (
                            <div>
                                <Label htmlFor="coupon-amount">
                                    {draft.kind === 'percent' ? t('campaigns.coupon.amountPercent') : t('campaigns.coupon.amountFixed', { currency })}
                                </Label>
                                <Input
                                    id="coupon-amount"
                                    type="number"
                                    inputMode="decimal"
                                    min={draft.kind === 'percent' ? 1 : 0}
                                    max={draft.kind === 'percent' ? 100 : undefined}
                                    className="igr:mt-1"
                                    value={draft.amount}
                                    onChange={(e) => set({ amount: e.target.value })}
                                    disabled={!canManage}
                                />
                            </div>
                        ) : null}
                        <div>
                            <Label htmlFor="coupon-days">{t('campaigns.coupon.days')}</Label>
                            <Input
                                id="coupon-days"
                                type="number"
                                inputMode="numeric"
                                min={1}
                                max={maxDays}
                                className="igr:mt-1"
                                value={draft.days}
                                onChange={(e) => set({ days: e.target.value })}
                                disabled={!canManage}
                            />
                        </div>
                        <div>
                            <Label htmlFor="coupon-minimum">{t('campaigns.coupon.minimum', { currency })}</Label>
                            <Input
                                id="coupon-minimum"
                                type="number"
                                inputMode="decimal"
                                min={0}
                                className="igr:mt-1"
                                value={draft.minimum}
                                onChange={(e) => set({ minimum: e.target.value })}
                                disabled={!canManage}
                            />
                        </div>
                    </div>
                    <div className="igr:max-w-xs">
                        <Label htmlFor="coupon-prefix">{t('campaigns.coupon.prefix')}</Label>
                        <Input
                            id="coupon-prefix"
                            className="igr:mt-1 igr:uppercase"
                            maxLength={COUPON_PREFIX_MAX}
                            value={draft.prefix}
                            onChange={(e) => set({ prefix: e.target.value })}
                            disabled={!canManage}
                            placeholder="CMP"
                        />
                        <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                            {t('campaigns.coupon.prefixHelp', { example: codeExample(draft.prefix) })}
                        </p>
                    </div>
                    <FieldError message={problem ? t(`campaigns.coupon.problems.${problem}`, { max: maxDays }) : undefined} />
                    {missing.length > 0 ? (
                        <Callout tone="warning">{t('campaigns.coupon.noCode')}</Callout>
                    ) : (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('campaigns.coupon.codeHint', { code: '{{ cupon.codigo }}' })}</p>
                    )}
                </>
            ) : null}
        </section>
    );
}

/** Lo que impide aprobar la campaña por su cupón (la revisión del hub). */
export function CouponIssues({ issues, workspaceId, onFix }: { issues: CouponIssue[]; workspaceId: string; onFix?: (variant: string) => void }) {
    const { t } = useTranslation();
    if (issues.length === 0) {
        return null;
    }
    const noSite = issues.some((i) => i.code === 'no_site');

    return (
        <Callout
            tone="danger"
            title={t('campaigns.coupon.issuesTitle')}
            action={
                !noSite && onFix ? (
                    <Button type="button" size="sm" variant="outline" onClick={() => onFix(issues[0]?.variants[0] ?? 'A')}>
                        {t('campaigns.review.fixMessage')}
                    </Button>
                ) : (
                    <Button asChild size="sm" variant="outline">
                        <Link to={noSite ? `/w/${workspaceId}/sitios` : `/w/${workspaceId}/plantillas`}>
                            {noSite ? t('campaigns.coupon.goStore') : t('campaigns.review.goTemplates')}
                        </Link>
                    </Button>
                )
            }
        >
            <ul className="igr:space-y-1">
                {issues.map((issue) => (
                    <li key={issue.code}>{issue.message}</li>
                ))}
            </ul>
        </Callout>
    );
}

/** La tienda no creó los cupones: la campaña espera unos minutos o quedó pausada por las fallas seguidas. */
export function CouponPauseNotice({
    campaign,
    workspaceId,
    locale,
    timezone,
}: {
    campaign: CampaignDetail;
    workspaceId: string;
    locale: string;
    timezone: string;
}) {
    const { t } = useTranslation();
    const pause = couponPause(campaign);
    if (pause === null) {
        return null;
    }
    if (pause.kind === 'waiting') {
        return <Callout tone="info">{t('campaigns.coupon.waiting', { when: formatDateTime(pause.state.paused_until, locale, timezone) })}</Callout>;
    }
    return (
        <Callout
            tone="warning"
            title={t('campaigns.coupon.pausedTitle')}
            action={
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspaceId}/sitios`}>{t('campaigns.coupon.goStore')}</Link>
                </Button>
            }
        >
            {t('campaigns.coupon.paused', { count: pause.state.failures })}
        </Callout>
    );
}

/** «12 cupones creados · 3 usados» en el informe. */
export function CouponResults({ report, locale }: { report: CampaignReport; locale: string }) {
    const { t } = useTranslation();
    const c = report.coupons;
    if (!c) {
        return null;
    }
    return (
        <p className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:text-foreground">
            <Ticket className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
            <span className="igr:tabular-nums">
                {t('campaigns.coupon.report', { count: c.issued, issued: formatNumber(c.issued, locale), redeemed: formatNumber(c.redeemed, locale) })}
            </span>
        </p>
    );
}
