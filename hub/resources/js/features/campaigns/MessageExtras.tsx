import { Plus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { CouponFields } from './CampaignCoupon';
import type { CouponDraft, CouponHint } from './coupon';
import { DisclosureRow } from './WizardParts';
import type { AbConfig, CampaignOptions, Variant } from './types';

/*
 * «Cupón y opciones», debajo del mensaje: el cupón de cada persona y, plegadas, la prueba A/B y el grupo de control, como
 * filas de una sola tarjeta (0.84.0). Lo que tienen puesto se lee sin abrirlas.
 */
export function MessageExtras({
    options,
    canManage,
    variants,
    hints,
    currency,
    workspaceId,
    coupon,
    onCoupon,
    ab,
    onAb,
    holdout,
    onHoldout,
    adding,
    onAddVariant,
}: {
    options: CampaignOptions;
    canManage: boolean;
    variants: Variant[];
    hints: readonly CouponHint[];
    currency: string;
    workspaceId: string;
    coupon: CouponDraft;
    onCoupon: (draft: CouponDraft) => void;
    ab: AbConfig;
    onAb: (ab: AbConfig) => void;
    holdout: number;
    onHoldout: (pct: number) => void;
    adding: boolean;
    /** Crea la siguiente variante; sin ella, ya están las cuatro o falta el mensaje. */
    onAddVariant?: (() => void) | undefined;
}) {
    const { t } = useTranslation();
    const isAb = variants.length > 1;

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:grid-cols-1" title={t('campaigns.message.extrasTitle')} description={t('campaigns.message.extrasHelp')} />
            <div className={CARD_ROWS}>
                <CouponFields draft={coupon} onChange={onCoupon} options={options} variants={variants} hints={hints} currency={currency} workspaceId={workspaceId} canManage={canManage} />
                <DisclosureRow
                    title={t('campaigns.message.abTitle')}
                    summary={isAb ? t('campaigns.message.abOn', { keys: variants.map((v) => v.key).join(', '), pct: ab.sample_pct }) : t('campaigns.message.abOff')}
                    defaultOpen={isAb}
                >
                    <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:sm:px-5">
                        {isAb ? (
                            <>
                                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
                                    <div>
                                        <Label htmlFor="ab-sample">{t('campaigns.content.samplePct')}</Label>
                                        <Input
                                            id="ab-sample"
                                            type="number"
                                            min={5}
                                            max={50}
                                            className="igr:mt-1"
                                            value={ab.sample_pct}
                                            onChange={(e) => onAb({ ...ab, sample_pct: Number(e.target.value) || 20 })}
                                            disabled={!canManage}
                                        />
                                    </div>
                                    <div>
                                        <Label htmlFor="ab-metric">{t('campaigns.content.metric')}</Label>
                                        <Select id="ab-metric" className="igr:mt-1" value={ab.metric} onChange={(e) => onAb({ ...ab, metric: e.target.value === 'revenue' ? 'revenue' : 'clicks' })} disabled={!canManage}>
                                            <option value="clicks">{t('campaigns.content.metricClicks')}</option>
                                            <option value="revenue">{t('campaigns.content.metricRevenue')}</option>
                                        </Select>
                                    </div>
                                    <div>
                                        <Label htmlFor="ab-wait">{t('campaigns.content.waitHours')}</Label>
                                        <Input
                                            id="ab-wait"
                                            type="number"
                                            min={1}
                                            max={72}
                                            className="igr:mt-1"
                                            value={ab.wait_hours}
                                            onChange={(e) => onAb({ ...ab, wait_hours: Number(e.target.value) || 4 })}
                                            disabled={!canManage}
                                        />
                                    </div>
                                </div>
                                <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.content.abHelp', { pct: ab.sample_pct, hours: ab.wait_hours })}</p>
                            </>
                        ) : (
                            <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.content.abIntro')}</p>
                        )}
                        {canManage && onAddVariant ? (
                            <Button type="button" size="sm" variant="outline" onClick={onAddVariant} loading={adding}>
                                <Plus />
                                {t('campaigns.message.addVariant')}
                            </Button>
                        ) : null}
                    </div>
                </DisclosureRow>
                <DisclosureRow title={t('campaigns.message.holdoutTitle')} summary={holdout > 0 ? t('campaigns.message.holdoutOn', { pct: holdout }) : t('campaigns.message.holdoutOff')} defaultOpen={holdout > 0}>
                    <div className="igr:px-4 igr:pb-4 igr:sm:px-5">
                        <Label htmlFor="holdout">{t('campaigns.content.holdout')}</Label>
                        <Input
                            id="holdout"
                            type="number"
                            min={0}
                            max={50}
                            className="igr:mt-1 igr:w-24"
                            value={holdout}
                            onChange={(e) => onHoldout(Math.max(0, Math.min(50, Number(e.target.value) || 0)))}
                            disabled={!canManage}
                            aria-describedby="holdout-help"
                        />
                        <p id="holdout-help" className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                            {t('campaigns.content.holdoutHelp')}
                        </p>
                    </div>
                </DisclosureRow>
            </div>
        </Card>
    );
}
