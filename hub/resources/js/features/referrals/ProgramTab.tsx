import { Coins, Gift, Info, Percent, Plus, Ticket, Truck, Wallet } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useProgram, useSaveProgram } from './api';
import { shareHasLink, shareMessage } from './preview';
import { ReferralPreviewAside, useRewardTexts } from './ReferralPreview';
import type { DiscountKind, Program, ProgramInput, ProgramStatus, ReferrerRewardType } from './types';

type Form = {
    status: ProgramStatus;
    friendKind: DiscountKind;
    friendAmount: string;
    friendDays: string;
    friendMinimum: string;
    rewardType: ReferrerRewardType;
    rewardPoints: string;
    rewardAmount: string;
    rewardCouponKind: DiscountKind;
    rewardDays: string;
    minOrder: string;
    monthlyLimit: string;
    returnDays: string;
    qualifyOn: 'completed' | 'paid';
    reviewSuspicious: boolean;
    inviteOnThanks: boolean;
    shareText: string;
};

function toForm(p: Program): Form {
    return {
        status: p.status,
        friendKind: p.friend_reward.kind,
        friendAmount: String(Number(p.friend_reward.amount)),
        friendDays: String(p.friend_reward.expires_days),
        friendMinimum: p.friend_reward.minimum_amount ? String(Number(p.friend_reward.minimum_amount)) : '',
        rewardType: p.referrer_reward.type,
        rewardPoints: p.referrer_reward.points ? String(p.referrer_reward.points) : '500',
        rewardAmount: p.referrer_reward.amount ? String(Number(p.referrer_reward.amount)) : '',
        rewardCouponKind: p.referrer_reward.coupon_kind ?? 'percent',
        rewardDays: String(p.referrer_reward.expires_days ?? 60),
        minOrder: p.rules.min_order ? String(Number(p.rules.min_order)) : '',
        monthlyLimit: p.rules.monthly_limit ? String(p.rules.monthly_limit) : '',
        returnDays: String(p.rules.return_days),
        qualifyOn: p.rules.qualify_on,
        reviewSuspicious: p.rules.review_suspicious,
        inviteOnThanks: p.rules.invite_on_thanks ?? true,
        shareText: p.share_text ?? '',
    };
}

const num = (v: string): number | null => (v.trim() === '' ? null : Number(v));

function toInput(f: Form): ProgramInput {
    return {
        status: f.status,
        friend_reward: { kind: f.friendKind, amount: f.friendKind === 'free_shipping' ? null : num(f.friendAmount), expires_days: Number(f.friendDays), minimum_amount: num(f.friendMinimum) },
        referrer_reward: {
            type: f.rewardType,
            points: f.rewardType === 'points' ? num(f.rewardPoints) : null,
            amount: f.rewardType === 'points' || (f.rewardType === 'coupon' && f.rewardCouponKind === 'free_shipping') ? null : num(f.rewardAmount),
            coupon_kind: f.rewardType === 'coupon' ? f.rewardCouponKind : null,
            expires_days: f.rewardType === 'coupon' ? num(f.rewardDays) : null,
        },
        rules: { min_order: num(f.minOrder), monthly_limit: num(f.monthlyLimit), return_days: Number(f.returnDays), qualify_on: f.qualifyOn, review_suspicious: f.reviewSuspicious, signal_window_days: 30, invite_on_thanks: f.inviteOnThanks },
        share_text: f.shareText.trim() === '' ? null : f.shareText.trim(),
    };
}

function Field({ id, label, help, error, children }: { id: string; label: string; help?: string; error?: string | undefined; children: ReactNode }) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {help ? <p className="igr:text-xs igr:text-muted-foreground">{help}</p> : null}
            <FieldError message={error} />
        </div>
    );
}

/** Una sección del formulario: título en versalitas y su ayuda, separada de la siguiente por una línea. */
function Group({ title, help, children }: { title: string; help?: string; children: ReactNode }) {
    return (
        <section className="igr:space-y-3 igr:border-b igr:px-4 igr:py-5 igr:last:border-b-0 igr:sm:px-5">
            <div>
                <h3 className="igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{title}</h3>
                {help ? <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{help}</p> : null}
            </div>
            {children}
        </section>
    );
}

const FRIEND_ICON: Record<DiscountKind, typeof Gift> = { percent: Percent, fixed_cart: Ticket, free_shipping: Truck };
const REWARD_ICON: Record<ReferrerRewardType, typeof Gift> = { wallet: Wallet, points: Coins, coupon: Ticket };
const VARIABLES = ['{regalo}', '{negocio}', '{enlace}', '{codigo}'] as const;

/** Configuración del programa de referidos: regalo del amigo, recompensa, reglas antifraude y texto para compartir, con lo que ve el amigo al lado. */
export function ProgramTab({ onShowHeld }: { onShowHeld?: (tab: 'referidos' | 'comisiones') => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const program = useProgram(workspace.id);

    if (program.isPending) {
        return (
            <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
                <Skeleton className="igr:h-[640px] igr:rounded-xl" />
                <Skeleton className="igr:h-[420px] igr:rounded-xl" />
            </div>
        );
    }
    if (program.isError) {
        return <ErrorState error={program.error} onRetry={() => void program.refetch()} />;
    }

    const { referrals = 0, conversions = 0 } = program.data.held ?? {};
    const waiting = [referrals > 0 ? t('referrals.held.referrals', { count: referrals }) : null, conversions > 0 ? t('referrals.held.conversions', { count: conversions }) : null].filter((x) => x !== null);

    return (
        <div className="igr:space-y-4">
            {waiting.length > 0 ? (
                <Callout
                    tone="warning"
                    title={t('referrals.held.title', { what: waiting.join(t('referrals.held.and')) })}
                    action={
                        <>
                            {referrals > 0 ? (
                                <Button size="sm" variant="outline" onClick={() => onShowHeld?.('referidos')}>
                                    {t('referrals.held.seeReferrals')}
                                </Button>
                            ) : null}
                            {conversions > 0 ? (
                                <Button size="sm" variant="outline" onClick={() => onShowHeld?.('comisiones')}>
                                    {t('referrals.held.seeConversions')}
                                </Button>
                            ) : null}
                        </>
                    }
                >
                    {t('referrals.held.body')}
                </Callout>
            ) : null}
            <ProgramForm program={program.data} />
        </div>
    );
}

function ProgramForm({ program: p }: { program: Program }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const save = useSaveProgram(workspace.id);
    const [initial, setInitial] = useState<Form>(() => toForm(p));
    const [form, setForm] = useState<Form>(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const dirty = JSON.stringify(form) !== JSON.stringify(initial);

    const set = <K extends keyof Form>(key: K, value: Form[K]) => setForm({ ...form, [key]: value });
    const money = t('referrals.program.inCurrency', { currency: p.currency });
    const reward = { type: form.rewardType, points: form.rewardPoints, amount: form.rewardAmount, couponKind: form.rewardCouponKind };
    const texts = useRewardTexts({ friendKind: form.friendKind, friendAmount: form.friendAmount, referrer: reward });
    const template = form.shareText.trim() || p.default_share_text;
    const preview = shareMessage(template, {
        gift: form.friendKind === 'free_shipping' ? t('referrals.program.freeShipping') : form.friendKind === 'percent' ? `${form.friendAmount}%` : formatMoney(form.friendAmount || 0, p.currency, workspace.locale),
        store: workspace.name,
        link: p.labels.example_link,
        code: 'ANA7K2',
    });
    const missingLink = !shareHasLink(form.shareText);

    const submit = () => {
        setErrors({});
        save.mutate(toInput(form), {
            onSuccess: (saved) => {
                const next = toForm(saved);
                setForm(next);
                setInitial(next);
                toast.success(t('referrals.program.saved'));
            },
            onError: (error) => {
                if (isApiError(error)) {
                    setErrors(error.fieldErrors);
                }
                toast.error(t('referrals.program.saveFailed'), isApiError(error) ? error.message : undefined);
            },
        });
    };
    const addVariable = (v: string) => set('shareText', `${form.shareText.trim() === '' ? p.default_share_text : form.shareText}${form.shareText.endsWith(' ') || form.shareText === '' ? '' : ' '}${v}`.trim());

    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
            <form
                className="igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs"
                onSubmit={(e) => {
                    e.preventDefault();
                    submit();
                }}
            >
                <fieldset disabled={!canManage} className="igr:min-w-0">
                    <header className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-3 igr:border-b igr:px-4 igr:py-4 igr:sm:px-5">
                        <div className="igr:min-w-0 igr:max-w-2xl">
                            <h2 className="igr:text-[15px] igr:font-semibold">{t('referrals.program.statusTitle')}</h2>
                            <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('referrals.program.statusDescription')}</p>
                        </div>
                        <SegmentedControl
                            size="sm"
                            label={t('referrals.program.status')}
                            value={form.status}
                            onChange={(v) => set('status', v)}
                            options={(['draft', 'active', 'paused'] as const).map((s) => ({ value: s, label: t(`referrals.program.statuses.${s}`) }))}
                        />
                        <FieldError message={errors.status} />
                    </header>
                    <div className="igr:border-b igr:bg-muted/40 igr:px-4 igr:py-3 igr:sm:px-5">
                        <p className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                            <Gift className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                            <span>
                                <span className="igr:font-medium">{t('referrals.program.offer')}</span> {t('referrals.preview.inviteText', { friend: texts.friend, referrer: texts.referrer })}
                            </span>
                        </p>
                    </div>

                    <Group title={t('referrals.program.friendTitle')} help={t('referrals.program.friendDescription')}>
                        <div className="igr:grid igr:gap-2 igr:sm:grid-cols-3" role="radiogroup" aria-label={t('referrals.program.discountKind')}>
                            {(['percent', 'fixed_cart', 'free_shipping'] as const).map((k) => (
                                <ChoiceCard key={k} name="rp-friend-kind" value={k} size="sm" checked={form.friendKind === k} onChange={() => set('friendKind', k)} icon={FRIEND_ICON[k]} title={t(`referrals.program.kinds.${k}`)} />
                            ))}
                        </div>
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-3">
                            {form.friendKind !== 'free_shipping' ? (
                                <Field id="rp-friend-amount" label={form.friendKind === 'percent' ? t('referrals.program.percent') : money} error={errors['friend_reward.amount']}>
                                    <MoneyInput id="rp-friend-amount" currency={p.currency} locale={workspace.locale} percent={form.friendKind === 'percent'} value={form.friendAmount} onValueChange={(v) => set('friendAmount', v)} />
                                </Field>
                            ) : null}
                            <Field id="rp-friend-days" label={t('referrals.program.expiresDays')} error={errors['friend_reward.expires_days']}>
                                <Input id="rp-friend-days" type="number" min={1} max={365} value={form.friendDays} onChange={(e) => set('friendDays', e.target.value)} />
                            </Field>
                            <Field id="rp-friend-min" label={t('referrals.program.couponMinimum')} help={t('referrals.program.couponMinimumHelp')} error={errors['friend_reward.minimum_amount']}>
                                <MoneyInput id="rp-friend-min" currency={p.currency} locale={workspace.locale} value={form.friendMinimum} onValueChange={(v) => set('friendMinimum', v)} />
                            </Field>
                        </div>
                    </Group>

                    <Group title={t('referrals.program.referrerTitle')} help={t('referrals.program.referrerDescription')}>
                        <div className="igr:grid igr:gap-2 igr:sm:grid-cols-3" role="radiogroup" aria-label={t('referrals.program.rewardType')}>
                            {(['wallet', 'points', 'coupon'] as const).map((k) => (
                                <ChoiceCard
                                    key={k}
                                    name="rp-reward-type"
                                    value={k}
                                    size="sm"
                                    checked={form.rewardType === k}
                                    onChange={() => set('rewardType', k)}
                                    icon={REWARD_ICON[k]}
                                    tone={k === 'points' ? 'amber' : k === 'wallet' ? 'emerald' : 'violet'}
                                    title={t(`referrals.program.rewardTypes.${k}`)}
                                />
                            ))}
                        </div>
                        <FieldError message={errors['referrer_reward.type']} />
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-3">
                            {form.rewardType === 'points' ? (
                                <Field id="rp-reward-points" label={t('referrals.program.points')} error={errors['referrer_reward.points']}>
                                    <Input id="rp-reward-points" type="number" min={1} value={form.rewardPoints} onChange={(e) => set('rewardPoints', e.target.value)} />
                                </Field>
                            ) : null}
                            {form.rewardType === 'coupon' ? (
                                <Field id="rp-reward-ckind" label={t('referrals.program.discountKind')}>
                                    <Select id="rp-reward-ckind" value={form.rewardCouponKind} onChange={(e) => set('rewardCouponKind', e.target.value as DiscountKind)}>
                                        {(['percent', 'fixed_cart', 'free_shipping'] as const).map((k) => (
                                            <option key={k} value={k}>
                                                {t(`referrals.program.kinds.${k}`)}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                            ) : null}
                            {form.rewardType === 'wallet' || (form.rewardType === 'coupon' && form.rewardCouponKind !== 'free_shipping') ? (
                                <Field id="rp-reward-amount" label={form.rewardType === 'coupon' && form.rewardCouponKind === 'percent' ? t('referrals.program.percent') : money} error={errors['referrer_reward.amount']}>
                                    <MoneyInput id="rp-reward-amount" currency={p.currency} locale={workspace.locale} percent={form.rewardType === 'coupon' && form.rewardCouponKind === 'percent'} value={form.rewardAmount} onValueChange={(v) => set('rewardAmount', v)} />
                                </Field>
                            ) : null}
                            {form.rewardType === 'coupon' ? (
                                <Field id="rp-reward-days" label={t('referrals.program.expiresDays')}>
                                    <Input id="rp-reward-days" type="number" min={1} max={365} value={form.rewardDays} onChange={(e) => set('rewardDays', e.target.value)} />
                                </Field>
                            ) : null}
                        </div>
                        {form.rewardType === 'points' && !p.loyalty_active ? (
                            <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                                <Info className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                                {t('referrals.program.loyaltyInactive')}
                            </p>
                        ) : null}
                    </Group>

                    <Group title={t('referrals.program.shareTitle')} help={t('referrals.program.shareDescription')}>
                        <Field id="rp-share" label={t('referrals.program.shareText')} error={errors.share_text}>
                            <Textarea id="rp-share" rows={3} maxLength={500} placeholder={p.default_share_text} value={form.shareText} onChange={(e) => set('shareText', e.target.value)} />
                        </Field>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                            <span className="igr:text-caption igr:text-muted-foreground">{t('referrals.program.insert')}</span>
                            {VARIABLES.map((v) => (
                                <button
                                    key={v}
                                    type="button"
                                    onClick={() => addVariable(v)}
                                    className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:border igr:bg-background igr:px-1.5 igr:py-0.5 igr:font-mono igr:text-[11.5px] igr:hover:bg-muted igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                    aria-label={t('referrals.program.insertVariable', { variable: v })}
                                >
                                    <Plus className="igr:size-3" aria-hidden />
                                    {v}
                                </button>
                            ))}
                        </div>
                        {missingLink ? <Callout tone="warning">{t('referrals.program.shareNeedsLink')}</Callout> : null}
                        <label className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                            <input type="checkbox" className="igr:mt-0.5" checked={form.inviteOnThanks} onChange={(e) => set('inviteOnThanks', e.target.checked)} />
                            <span>
                                {t('referrals.program.inviteOnThanks')}
                                <span className="igr:block igr:text-xs igr:text-muted-foreground">{t('referrals.program.inviteOnThanksHelp')}</span>
                            </span>
                        </label>
                        {form.inviteOnThanks && (p.plugin?.old_sites.length ?? 0) > 0 ? (
                            <Callout tone="warning">{t('referrals.program.inviteOldPlugin', { version: p.plugin?.version, sites: p.plugin?.old_sites.map((s) => s.name).join(', ') })}</Callout>
                        ) : null}
                    </Group>

                    <Group title={t('referrals.program.rulesTitle')} help={t('referrals.program.rulesDescription')}>
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:2xl:grid-cols-4">
                            <Field id="rp-min-order" label={t('referrals.program.minOrder')} help={money} error={errors['rules.min_order']}>
                                <MoneyInput id="rp-min-order" currency={p.currency} locale={workspace.locale} value={form.minOrder} onValueChange={(v) => set('minOrder', v)} />
                            </Field>
                            <Field id="rp-limit" label={t('referrals.program.monthlyLimit')} help={t('referrals.program.monthlyLimitHelp')} error={errors['rules.monthly_limit']}>
                                <Input id="rp-limit" type="number" min={1} max={1000} value={form.monthlyLimit} onChange={(e) => set('monthlyLimit', e.target.value)} />
                            </Field>
                            <Field id="rp-qualify" label={t('referrals.program.qualifyOn')}>
                                <Select id="rp-qualify" value={form.qualifyOn} onChange={(e) => set('qualifyOn', e.target.value as 'completed' | 'paid')}>
                                    <option value="completed">{t('referrals.program.qualify.completed')}</option>
                                    <option value="paid">{t('referrals.program.qualify.paid')}</option>
                                </Select>
                            </Field>
                            <Field id="rp-return" label={t('referrals.program.returnDays')} help={t('referrals.program.returnDaysHelp')} error={errors['rules.return_days']}>
                                <Input id="rp-return" type="number" min={0} max={90} value={form.returnDays} onChange={(e) => set('returnDays', e.target.value)} />
                            </Field>
                        </div>
                        {form.qualifyOn === 'completed' && p.rarely_completes ? <Callout tone="warning">{t('referrals.program.rarelyCompletes', { count: 30 + (Number(form.returnDays) || 0) })}</Callout> : null}
                        <label className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                            <input type="checkbox" className="igr:mt-0.5" checked={form.reviewSuspicious} onChange={(e) => set('reviewSuspicious', e.target.checked)} />
                            <span>
                                {t('referrals.program.reviewSuspicious')}
                                <span className="igr:block igr:text-xs igr:text-muted-foreground">{t('referrals.program.reviewSuspiciousHelp')}</span>
                            </span>
                        </label>
                    </Group>
                </fieldset>
                {canManage ? (
                    <div className="igr:sticky igr:bottom-0 igr:z-10 igr:flex igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-card/95 igr:px-4 igr:py-3 igr:backdrop-blur igr:sm:px-5">
                        {dirty ? <span className="igr:mr-auto igr:text-caption igr:text-muted-foreground">{t('referrals.program.unsaved')}</span> : null}
                        {dirty ? (
                            <Button type="button" variant="ghost" onClick={() => setForm(initial)} disabled={save.isPending}>
                                {t('referrals.program.discard')}
                            </Button>
                        ) : null}
                        <Button type="submit" loading={save.isPending} disabled={!dirty}>
                            {t('referrals.program.save')}
                        </Button>
                    </div>
                ) : (
                    <p className="igr:border-t igr:px-4 igr:py-3 igr:text-xs igr:text-muted-foreground igr:sm:px-5">{t('referrals.program.readOnly')}</p>
                )}
            </form>
            <ReferralPreviewAside
                title={t('referrals.preview.title')}
                description={t('referrals.program.previewHelp')}
                inviteOnThanks={form.inviteOnThanks}
                data={{ message: preview, friendKind: form.friendKind, friendAmount: form.friendAmount, referrer: reward, link: p.labels.example_link }}
            />
        </div>
    );
}
