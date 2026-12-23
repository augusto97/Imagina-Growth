import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAffiliateActions } from './api';
import type { Affiliate, UniqueCodeKind } from './types';
import { UNIQUE_CODE_KINDS } from './uniqueCodes';

/** Lo máximo que acepta la tienda (`AffiliateController::MAX_COUPON_USES`). */
export const MAX_COUPON_USES = 1000;

/** Crear el cupón del creador en la tienda, con su descuento y para cuántas compras sirve (0.81.0). */
export function StoreCouponDialog({ affiliate, onClose }: { affiliate: Affiliate; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { storeCoupon } = useAffiliateActions(workspace.id);
    const [code, setCode] = useState('');
    const [kind, setKind] = useState<UniqueCodeKind>('percent');
    const [amount, setAmount] = useState('10');
    const [uses, setUses] = useState(String(MAX_COUPON_USES));
    const errors = isApiError(storeCoupon.error) ? storeCoupon.error.fieldErrors : {};
    const max = formatNumber(MAX_COUPON_USES, workspace.locale);
    const badUses = Number(uses) < 1 || Number(uses) > MAX_COUPON_USES;
    const submit = () =>
        storeCoupon.mutate(
            { id: affiliate.id, code: code.trim(), kind, amount: kind === 'free_shipping' ? null : Number(amount), usage_limit: Number(uses) },
            {
                onSuccess: () => {
                    toast.success(t('referrals.storeCoupon.created', { code: code.trim().toUpperCase(), count: Number(uses), n: formatNumber(Number(uses), workspace.locale) }));
                    onClose();
                },
            },
        );

    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('referrals.storeCoupon.title', { name: affiliate.name })}</DialogTitle>
                    <DialogDescription>{t('referrals.storeCoupon.description')}</DialogDescription>
                </DialogHeader>
                <form
                    id="store-coupon-form"
                    className="igr:grid igr:gap-4 igr:sm:grid-cols-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="sc-code">{t('referrals.storeCoupon.code')}</Label>
                        <Input id="sc-code" required value={code} minLength={3} maxLength={40} placeholder="LAURA15" onChange={(e) => setCode(e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, ''))} />
                        <FieldError message={errors.code ?? errors.coupon_codes} />
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="sc-uses">{t('referrals.storeCoupon.uses')}</Label>
                        <Input id="sc-uses" inputMode="numeric" value={uses} onChange={(e) => setUses(e.target.value.replace(/\D/g, ''))} />
                        <p className="igr:text-caption igr:text-muted-foreground">{t('referrals.storeCoupon.usesHelp', { max })}</p>
                        <FieldError message={errors.usage_limit ?? (badUses ? t('referrals.storeCoupon.usesRange', { max }) : undefined)} />
                    </div>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="sc-kind">{t('referrals.affiliates.unique.kind')}</Label>
                        <Select id="sc-kind" value={kind} onChange={(e) => setKind(e.target.value as UniqueCodeKind)}>
                            {UNIQUE_CODE_KINDS.map((k) => (
                                <option key={k} value={k}>
                                    {t(`referrals.affiliates.unique.kinds.${k}`, { currency: workspace.currency })}
                                </option>
                            ))}
                        </Select>
                    </div>
                    {kind !== 'free_shipping' ? (
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="sc-amount">{kind === 'percent' ? t('referrals.affiliates.unique.percent') : t('referrals.affiliates.unique.amount', { currency: workspace.currency })}</Label>
                            <MoneyInput id="sc-amount" currency={workspace.currency} locale={workspace.locale} percent={kind === 'percent'} value={amount} onValueChange={setAmount} />
                            <FieldError message={errors.amount} />
                        </div>
                    ) : null}
                </form>
                {storeCoupon.isError && Object.keys(errors).length === 0 ? <FieldError message={isApiError(storeCoupon.error) ? storeCoupon.error.message : t('referrals.storeCoupon.failed')} /> : null}
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('referrals.cancel')}
                    </Button>
                    <Button type="submit" form="store-coupon-form" loading={storeCoupon.isPending} disabled={code.length < 3 || badUses}>
                        {t('referrals.storeCoupon.create')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
