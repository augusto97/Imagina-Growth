import { ArrowLeft, ArrowRight, Check, Gift, Pencil } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { Switch } from '@/components/ui/switch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useLoyaltyMutations } from './api';
import { singularOf, unitOf } from './pointsName';
import { previewProgram } from './preview';
import { type ProgramDraft, pointsFor, presetTiers, programProblems, type RewardDraft, rewardReturn, toProgramDraft, toProgramPayload, toRewardPayload, toTiersPayload } from './program';
import { earnPresets, returnBand, suggestedRewardName, WIZARD_REWARD_KINDS } from './wizard';
import { FIXED_REASONS, type LoyaltyOverview, type RewardKind } from './types';
import { FIXED_ICON, REWARD_ICON, TierMedal } from './visuals';
import { LoyaltyWidgetPreview, PreviewAside, type WidgetView } from './WidgetPreview';

const STEPS = ['basics', 'extras', 'reward', 'tiers', 'review'] as const;
type Step = (typeof STEPS)[number];

/**
 * Asistente para crear el programa (la primera vez que se entra a Fidelización), en dos columnas (0.61.0): a la
 * izquierda los cinco pasos; a la derecha, en vivo, lo que verá el cliente en la tienda (el panel «Mis recompensas» y
 * el «Gana N puntos» de la ficha del producto).
 */
export function SetupWizard({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { saveProgram, createReward, saveTiers } = useLoyaltyMutations(workspace.id);
    const [step, setStep] = useState<Step>('basics');
    const [visited, setVisited] = useState(0);
    const [draft, setDraft] = useState<ProgramDraft>(() => ({ ...toProgramDraft(data.program), currency_name: t('loyalty.wizard.defaultName') }));
    const money = (v: number) => formatMoney(v, data.currency, workspace.locale);
    const [reward, setReward] = useState<RewardDraft>({
        name: t('loyalty.wizard.defaultReward', { amount: money(20000) }),
        kind: 'coupon_fixed',
        points_cost: '500',
        value: '20000',
        min_order: '',
        expires_in_days: '',
        product_id: '',
    });
    const [nameTouched, setNameTouched] = useState(false);
    const [withTiers, setWithTiers] = useState(true);
    const [saving, setSaving] = useState(false);
    const [view, setView] = useState<WidgetView>('product');
    const problems = programProblems(draft);
    const index = STEPS.indexOf(step);
    const tierNames: [string, string, string] = [t('loyalty.tiers.presetNames.0'), t('loyalty.tiers.presetNames.1'), t('loyalty.tiers.presetNames.2')];
    const [tiers] = useState(() => presetTiers('spend_12m', tierNames));
    const num = (v: number) => formatNumber(v, workspace.locale);
    const unit = (v: number) => unitOf(draft, v);

    if (!canManage) {
        return <EmptyState icon={Gift} title={t('loyalty.wizard.notConfiguredTitle')} description={t('loyalty.wizard.notConfigured')} bordered />;
    }

    const go = (next: Step) => {
        const i = STEPS.indexOf(next);
        setStep(next);
        setVisited((v) => Math.max(v, i));
        // Cada paso muestra la pantalla de la tienda que cambia: la ficha para la regla base; el panel para lo demás.
        setView(next === 'basics' ? 'product' : 'panel');
    };

    const setKind = (kind: RewardKind) => {
        const next = {
            ...reward,
            kind,
            value: kind === 'coupon_percent' ? '10' : kind === 'free_shipping' ? '0' : reward.kind === 'coupon_percent' || reward.kind === 'free_shipping' ? '20000' : reward.value,
        };
        setReward(nameTouched ? next : { ...next, name: suggestedRewardName(t, next, money) });
    };
    const setValue = (value: string) => {
        const next = { ...reward, value };
        setReward(nameTouched ? next : { ...next, name: suggestedRewardName(t, next, money) });
    };

    const finish = async (activate: boolean) => {
        setSaving(true);
        try {
            await saveProgram.mutateAsync(toProgramPayload(draft, 'draft'));
            if (reward.name.trim() !== '') {
                await createReward.mutateAsync(toRewardPayload(reward));
            }
            if (withTiers) {
                await saveTiers.mutateAsync(toTiersPayload(tiers, 'spend_12m'));
            }
            if (activate) {
                await saveProgram.mutateAsync(toProgramPayload(draft, 'active'));
            }
            toast.success(t(activate ? 'loyalty.wizard.activated' : 'loyalty.wizard.savedDraft'));
        } catch (error) {
            toast.error(errorMessage(error, t));
        } finally {
            setSaving(false);
        }
    };

    const preview = previewProgram({
        points_per: draft.points_per,
        amount_per: draft.amount_per,
        fixed: index >= 1 ? draft.fixed : {},
        rewards: index >= 2 ? [reward] : [],
        tiers: index >= 3 && withTiers ? tiers : [],
    });
    const names = { plural: draft.currency_name.trim() || t('loyalty.wizard.defaultName'), singular: singularOf(draft) };
    const giveBack = rewardReturn(draft, reward);
    const band = returnBand(giveBack);
    const presets = earnPresets(toProgramDraft(data.program));
    const sampleAmounts = [50, 100, 250].map((k) => k * Number(toProgramDraft(data.program).amount_per || '1000'));

    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
            <section className="igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs" aria-labelledby="wz-title">
                <nav className="igr:@container igr:border-b igr:px-4 igr:py-3 igr:sm:px-5" aria-label={t('loyalty.wizard.steps')}>
                    <ol className="igr:flex igr:items-center igr:gap-1 igr:overflow-x-auto igr:scrollbar-none">
                        {STEPS.map((s, i) => {
                            const done = i !== index && i < Math.max(visited, index);
                            const reachable = i <= visited;
                            return (
                                <li key={s} className="igr:flex igr:shrink-0 igr:items-center igr:gap-1">
                                    <button
                                        type="button"
                                        onClick={() => reachable && go(s)}
                                        disabled={!reachable}
                                        aria-current={s === step ? 'step' : undefined}
                                        className={cn(
                                            'igr:flex igr:items-center igr:gap-2 igr:rounded-full igr:px-2.5 igr:py-1 igr:text-[13px] igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                            s === step ? 'igr:bg-brand-soft igr:font-medium igr:text-foreground' : reachable ? 'igr:text-foreground igr:hover:bg-muted' : 'igr:text-muted-foreground',
                                        )}
                                    >
                                        <span
                                            className={cn(
                                                'igr:flex igr:size-5 igr:items-center igr:justify-center igr:rounded-full igr:border igr:text-[11px] igr:tabular-nums',
                                                done ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : s === step ? 'igr:border-primary igr:text-primary' : '',
                                            )}
                                        >
                                            {done ? <Check className="igr:size-3" strokeWidth={3} /> : i + 1}
                                        </span>
                                        <span className={cn(s === step ? '' : 'igr:hidden igr:@3xl:inline')}>{t(`loyalty.wizard.step.${s}`)}</span>
                                    </button>
                                    {i < STEPS.length - 1 ? <span className="igr:block igr:h-px igr:w-3 igr:bg-border igr:@3xl:w-4" aria-hidden /> : null}
                                </li>
                            );
                        })}
                    </ol>
                </nav>
                <div className="igr:space-y-5 igr:px-4 igr:py-5 igr:sm:px-6">
                    <header>
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('loyalty.wizard.stepOf', { n: index + 1, total: STEPS.length })}</p>
                        <h2 id="wz-title" className="igr:mt-0.5 igr:text-[17px] igr:font-semibold igr:tracking-tight">
                            {t(`loyalty.wizard.title.${step}`)}
                        </h2>
                        <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t(`loyalty.wizard.help.${step}`)}</p>
                    </header>

                    {step === 'basics' ? (
                        <>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="wz-name">{t('loyalty.rules.currencyName')}</Label>
                                <Input id="wz-name" className="igr:max-w-sm" maxLength={60} value={draft.currency_name} onChange={(e) => setDraft({ ...draft, currency_name: e.target.value })} />
                                <FieldError message={problems.includes('currency_name') ? t('loyalty.rules.errors.currencyName') : undefined} />
                                <p className="igr:text-caption igr:text-muted-foreground">{t('loyalty.wizard.singularHint', { example: `1 ${singularOf(draft)}` })}</p>
                            </div>
                            <div className="igr:space-y-2">
                                <p className="igr:text-[13px] igr:font-medium">{t('loyalty.wizard.ruleLabel')}</p>
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:text-[13px]">
                                    <span>{t('loyalty.wizard.ruleGive')}</span>
                                    <Input
                                        aria-label={t('loyalty.rules.points')}
                                        inputMode="numeric"
                                        className="igr:h-8 igr:w-20 igr:bg-card igr:text-center"
                                        value={draft.points_per}
                                        onChange={(e) => setDraft({ ...draft, points_per: e.target.value.replace(/[^0-9]/g, '') })}
                                    />
                                    <span>{unit(Number(draft.points_per))}</span>
                                    <span>{t('loyalty.wizard.ruleEach')}</span>
                                    <MoneyInput
                                        aria-label={t('loyalty.rules.perAmount', { currency: data.currency })}
                                        className="igr:h-8 igr:w-28 igr:bg-card igr:text-center"
                                        currency={data.currency}
                                        locale={workspace.locale}
                                        value={draft.amount_per}
                                        onValueChange={(amount_per) => setDraft({ ...draft, amount_per })}
                                    />
                                    <span className="igr:text-muted-foreground">{data.currency}</span>
                                </div>
                                <FieldError message={problems.includes('amount_per') ? t('loyalty.rules.errors.amount') : undefined} />
                                <div className="igr:flex igr:flex-wrap igr:gap-1.5" role="group" aria-label={t('loyalty.wizard.presets')}>
                                    {presets.map((p) => {
                                        const active = String(p.points) === draft.points_per && Number(draft.amount_per) === p.amount;
                                        return (
                                            <button
                                                key={p.key}
                                                type="button"
                                                aria-pressed={active}
                                                onClick={() => setDraft({ ...draft, points_per: String(p.points), amount_per: String(p.amount) })}
                                                className={cn(
                                                    'igr:rounded-full igr:border igr:px-2.5 igr:py-1 igr:text-[12px] igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                                    active ? 'igr:border-primary igr:bg-brand-soft igr:text-foreground' : 'igr:text-muted-foreground igr:hover:bg-muted',
                                                )}
                                            >
                                                {t(`loyalty.wizard.preset.${p.key}`, { points: num(p.points), amount: money(p.amount) })}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                            <div>
                                <p className="igr:mb-2 igr:text-caption igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">{t('loyalty.wizard.examples')}</p>
                                <ul className="igr:grid igr:gap-2 igr:sm:grid-cols-3">
                                    {sampleAmounts.map((amount) => {
                                        const pts = pointsFor(amount, draft);
                                        return (
                                            <li key={amount} className="igr:rounded-lg igr:border igr:px-3 igr:py-2.5">
                                                <p className="igr:text-caption igr:text-muted-foreground">{t('loyalty.wizard.purchaseOf', { amount: money(amount) })}</p>
                                                <p className="igr:mt-0.5 igr:text-[15px] igr:font-semibold igr:tabular-nums">
                                                    {num(pts)} <span className="igr:text-[13px] igr:font-normal igr:text-muted-foreground">{unit(pts)}</span>
                                                </p>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        </>
                    ) : null}

                    {step === 'extras' ? (
                        <ul className="igr:divide-y igr:rounded-lg igr:border">
                            {FIXED_REASONS.map((r) => {
                                const on = Number(draft.fixed[r]) > 0;
                                return (
                                    <li key={r} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                                        <IconTile icon={FIXED_ICON[r].icon} tone={FIXED_ICON[r].tone} size="sm" />
                                        <label htmlFor={`wz-${r}`} className="igr:min-w-0 igr:flex-1 igr:text-[13px]">
                                            <span className="igr:block igr:font-medium">{t(`loyalty.rules.fixed.${r}`)}</span>
                                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{on ? t('loyalty.wizard.extraOn') : t('loyalty.wizard.extraOff')}</span>
                                        </label>
                                        <Input
                                            id={`wz-${r}`}
                                            inputMode="numeric"
                                            className="igr:h-8 igr:w-20 igr:text-right igr:tabular-nums"
                                            value={draft.fixed[r]}
                                            onChange={(e) => setDraft({ ...draft, fixed: { ...draft.fixed, [r]: e.target.value.replace(/[^0-9]/g, '') } })}
                                        />
                                        <span className="igr:hidden igr:w-24 igr:truncate igr:text-caption igr:text-muted-foreground igr:sm:block">{unit(Number(draft.fixed[r]))}</span>
                                    </li>
                                );
                            })}
                        </ul>
                    ) : null}

                    {step === 'reward' ? (
                        <>
                            <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2" role="radiogroup" aria-label={t('loyalty.rewards.kind')}>
                                {WIZARD_REWARD_KINDS.map((k) => (
                                    <ChoiceCard
                                        key={k}
                                        size="sm"
                                        name="wz-kind"
                                        value={k}
                                        checked={reward.kind === k}
                                        onChange={() => setKind(k)}
                                        icon={REWARD_ICON[k].icon}
                                        tone={REWARD_ICON[k].tone}
                                        title={t(`loyalty.rewards.kinds.${k}`)}
                                        description={t(`loyalty.wizard.kindHelp.${k}`)}
                                    />
                                ))}
                            </div>
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[minmax(0,1fr)_8rem_9rem]">
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="wz-reward">{t('loyalty.rewards.name')}</Label>
                                    <Input
                                        id="wz-reward"
                                        maxLength={120}
                                        value={reward.name}
                                        onChange={(e) => {
                                            setNameTouched(true);
                                            setReward({ ...reward, name: e.target.value });
                                        }}
                                    />
                                </div>
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="wz-cost">{t('loyalty.rewards.cost')}</Label>
                                    <Input
                                        id="wz-cost"
                                        inputMode="numeric"
                                        className="igr:tabular-nums"
                                        value={reward.points_cost}
                                        onChange={(e) => setReward({ ...reward, points_cost: e.target.value.replace(/[^0-9]/g, '') })}
                                    />
                                </div>
                                {reward.kind !== 'free_shipping' ? (
                                    <div className="igr:space-y-1.5">
                                        <Label htmlFor="wz-value">
                                            {reward.kind === 'coupon_percent' ? t('loyalty.rewards.valuePct') : t('loyalty.rewards.valueFixed', { currency: data.currency })}
                                        </Label>
                                        <MoneyInput
                                            id="wz-value"
                                            className="igr:tabular-nums"
                                            currency={data.currency}
                                            locale={workspace.locale}
                                            percent={reward.kind === 'coupon_percent'}
                                            value={reward.value}
                                            onValueChange={setValue}
                                        />
                                    </div>
                                ) : null}
                            </div>
                            {giveBack > 0 && band !== null ? (
                                <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                                    <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-[13px]">
                                        <span>{t('loyalty.wizard.returnRate', { pct: formatPercent(giveBack, workspace.locale, 1) })}</span>
                                        <span
                                            className={cn(
                                                'igr:shrink-0 igr:text-caption igr:font-semibold',
                                                band === 'balanced' ? 'igr:text-emerald-700 igr:dark:text-emerald-400' : 'igr:text-amber-700 igr:dark:text-amber-400',
                                            )}
                                        >
                                            {t(`loyalty.wizard.band.${band}`)}
                                        </span>
                                    </div>
                                    <ReturnMeter value={giveBack} />
                                    <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('loyalty.wizard.bandHelp')}</p>
                                </div>
                            ) : null}
                        </>
                    ) : null}

                    {step === 'tiers' ? (
                        <>
                            <Switch checked={withTiers} onCheckedChange={setWithTiers} label={t('loyalty.wizard.useTiers')} description={t('loyalty.wizard.tiersLater')} />
                            <ul className={cn('igr:grid igr:gap-3 igr:sm:grid-cols-3', !withTiers && 'igr:opacity-50')}>
                                {tiers.map((tier, i) => (
                                    <li key={tier.uid} className="igr:rounded-xl igr:border igr:p-3.5">
                                        <div className="igr:flex igr:items-center igr:gap-2.5">
                                            <TierMedal index={i} count={tiers.length} />
                                            <div className="igr:min-w-0">
                                                <p className="igr:text-[14px] igr:font-semibold">{tier.name}</p>
                                                <p className="igr:text-caption igr:text-muted-foreground">
                                                    {Number(tier.threshold) > 0 ? t('loyalty.wizard.tierFrom', { amount: money(Number(tier.threshold)) }) : t('loyalty.wizard.tierBase')}
                                                </p>
                                            </div>
                                        </div>
                                        <ul className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-1">
                                            <Perk>{t('loyalty.wizard.tierMultiplier', { m: new Intl.NumberFormat(workspace.locale).format(Number(tier.multiplier)) })}</Perk>
                                            {tier.early_access ? <Perk>{t('loyalty.tiers.earlyAccess')}</Perk> : null}
                                            {tier.free_shipping ? <Perk>{t('loyalty.tiers.freeShipping')}</Perk> : null}
                                        </ul>
                                    </li>
                                ))}
                            </ul>
                        </>
                    ) : null}

                    {step === 'review' ? (
                        <ul className="igr:divide-y igr:rounded-lg igr:border">
                            <ReviewLine label={t('loyalty.wizard.step.basics')} onEdit={() => go('basics')}>
                                {t('loyalty.rules.example', {
                                    amount: money(sampleAmounts[1] ?? 100000),
                                    points: num(pointsFor(sampleAmounts[1] ?? 100000, draft)),
                                    name: unit(pointsFor(sampleAmounts[1] ?? 100000, draft)),
                                })}
                            </ReviewLine>
                            <ReviewLine label={t('loyalty.wizard.step.extras')} onEdit={() => go('extras')}>
                                {FIXED_REASONS.filter((r) => Number(draft.fixed[r]) > 0)
                                    .map((r) => `${t(`loyalty.rules.fixed.${r}`)}: ${num(Number(draft.fixed[r]))}`)
                                    .join(' · ') || t('loyalty.wizard.noExtras')}
                            </ReviewLine>
                            <ReviewLine label={t('loyalty.wizard.step.reward')} onEdit={() => go('reward')}>
                                {t('loyalty.wizard.reviewReward', { reward: reward.name, points: num(Number(reward.points_cost)), name: unit(Number(reward.points_cost)) })}
                            </ReviewLine>
                            <ReviewLine label={t('loyalty.wizard.step.tiers')} onEdit={() => go('tiers')}>
                                {withTiers ? t('loyalty.wizard.reviewTiers') : t('loyalty.wizard.reviewNoTiers')}
                            </ReviewLine>
                            <ReviewLine label={t('loyalty.wizard.conditions')}>
                                {t('loyalty.wizard.reviewPending', { days: draft.pending_days })} {t('loyalty.wizard.reviewExpiry', { months: draft.expiry_months })}
                            </ReviewLine>
                        </ul>
                    ) : null}
                </div>
                <footer className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:border-t igr:bg-muted/30 igr:px-4 igr:py-3 igr:sm:px-6">
                    <Button variant="ghost" disabled={index === 0 || saving} onClick={() => go(STEPS[index - 1] ?? 'basics')}>
                        <ArrowLeft />
                        {t('loyalty.wizard.back')}
                    </Button>
                    {step === 'review' ? (
                        <div className="igr:flex igr:gap-2">
                            <Button variant="outline" disabled={saving} onClick={() => void finish(false)}>
                                {t('loyalty.wizard.saveDraft')}
                            </Button>
                            <Button loading={saving} onClick={() => void finish(true)}>
                                {t('loyalty.wizard.activate')}
                            </Button>
                        </div>
                    ) : (
                        <Button disabled={step === 'basics' && problems.length > 0} onClick={() => go(STEPS[index + 1] ?? 'review')}>
                            {t('loyalty.wizard.next')}
                            <ArrowRight />
                        </Button>
                    )}
                </footer>
            </section>
            <PreviewAside title={t('loyalty.preview.title')} description={t('loyalty.preview.help')} view={view} onView={setView}>
                {({ view: v, device }) => <LoyaltyWidgetPreview program={preview} names={names} view={v} device={device} />}
            </PreviewAside>
        </div>
    );
}

function Perk({ children }: { children: ReactNode }) {
    return <li className="igr:rounded-md igr:bg-muted igr:px-1.5 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-muted-foreground">{children}</li>;
}

function ReviewLine({ label, children, onEdit }: { label: string; children: ReactNode; onEdit?: () => void }) {
    const { t } = useTranslation();
    return (
        <li className="igr:flex igr:items-start igr:gap-3 igr:px-3 igr:py-2.5 igr:text-[13px]">
            <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-emerald-600" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:font-medium">{label}</p>
                <p className="igr:text-muted-foreground">{children}</p>
            </div>
            {onEdit ? (
                <Button variant="ghost" size="sm" onClick={onEdit} aria-label={t('loyalty.wizard.editStep', { step: label })}>
                    <Pencil />
                    {t('loyalty.wizard.edit')}
                </Button>
            ) : null}
        </li>
    );
}

/** Barra de 0 a 20 %: la franja equilibrada (2 a 10 %) se marca, y el punto dice dónde queda la recompensa. */
function ReturnMeter({ value }: { value: number }) {
    const pct = Math.max(0, Math.min(100, (value / 0.2) * 100));
    return (
        <div className="igr:relative igr:mt-2 igr:h-2 igr:rounded-full igr:bg-muted" aria-hidden>
            <span className="igr:absolute igr:inset-y-0 igr:rounded-full igr:bg-emerald-500/25" style={{ left: '10%', width: '40%' }} />
            <span
                className="igr:absolute igr:top-1/2 igr:size-3 igr:-translate-x-1/2 igr:-translate-y-1/2 igr:rounded-full igr:border-2 igr:border-card igr:bg-primary igr:shadow"
                style={{ left: `${pct}%` }}
            />
        </div>
    );
}
