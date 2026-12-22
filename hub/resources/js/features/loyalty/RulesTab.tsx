import { Plus, Trash2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { IconTile } from '@/components/ui/icon-tile';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { Switch } from '@/components/ui/switch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useLoyaltyMutations } from './api';
import { POINTS_NAME_MAX, singularOf, suggestSingular, unitOf } from './pointsName';
import { previewProgram } from './preview';
import { type ProgramDraft, pointsFor, programProblems, toProgramDraft, toProgramPayload, toTierDrafts } from './program';
import { FIXED_REASONS, type LoyaltyOverview } from './types';
import { FIXED_ICON } from './visuals';
import { LoyaltyWidgetPreview, PreviewAside } from './WidgetPreview';

const digits = (v: string) => v.replace(/[^0-9.,]/g, '');

function NumberField({
    id,
    label,
    value,
    onChange,
    readOnly,
    suffix,
    help,
    error,
    width = 'igr:w-28',
    currency = null,
    percent = false,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (v: string) => void;
    readOnly: boolean;
    suffix?: string;
    help?: ReactNode;
    error?: string;
    width?: string;
    currency?: string | null;
    percent?: boolean;
}) {
    const { workspace } = useWorkspace();
    return (
        <div className="igr:space-y-1">
            <Label htmlFor={id}>{label}</Label>
            <div className="igr:flex igr:items-center igr:gap-2">
                <MoneyInput id={id} className={width} currency={currency} locale={workspace.locale} percent={percent} value={value} readOnly={readOnly} aria-invalid={error ? true : undefined} onValueChange={onChange} />
                {suffix ? <span className="igr:text-[13px] igr:text-muted-foreground">{suffix}</span> : null}
            </div>
            {help ? <p className="igr:text-xs igr:text-muted-foreground">{help}</p> : null}
            <FieldError message={error} />
        </div>
    );
}

/**
 * Reglas del programa: cómo se gana, campañas de puntos extra, canje, vencimiento, devolución y cashback. Una sola
 * tarjeta por bloques con la barra de guardar abajo, y a la derecha lo que ve el cliente en la tienda (0.61.0).
 */
export function RulesTab({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canEdit = useCan('manageMarketing');
    const { saveProgram } = useLoyaltyMutations(workspace.id);
    const [initial, setInitial] = useState<ProgramDraft>(() => toProgramDraft(data.program));
    const [draft, setDraft] = useState<ProgramDraft>(initial);
    const [showErrors, setShowErrors] = useState(false);
    const problems = programProblems(draft);
    const server = isApiError(saveProgram.error) ? saveProgram.error.fieldErrors : {};
    const set = (patch: Partial<ProgramDraft>) => setDraft({ ...draft, ...patch });
    const readOnly = !canEdit;
    const money = (v: number) => formatMoney(v, data.currency, workspace.locale);
    const err = (key: string, local?: string) => (showErrors && local ? local : server[key]);

    const save = () => {
        if (problems.length > 0) {
            setShowErrors(true);
            return;
        }
        saveProgram.mutate(toProgramPayload(draft), {
            onSuccess: (saved) => {
                const next = toProgramDraft(saved.program);
                setInitial(next);
                setDraft(next);
                setShowErrors(false);
                toast.success(t('loyalty.rules.saved'));
            },
            onError: (error) => toast.error(errorMessage(error, t)),
        });
    };

    const dirty = JSON.stringify(draft) !== JSON.stringify(initial);
    const preview = previewProgram({ ...draft, rewards: data.rewards.filter((r) => r.status === 'active'), tiers: toTierDrafts(data.tiers) });
    const sample = [50, 100, 250].map((k) => k * (Number(initial.amount_per) || 1000));

    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
            <div className="igr:min-w-0 igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
                <Group title={t('loyalty.rules.earnTitle')} help={t('loyalty.rules.earnHelp')}>
                    <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:sm:max-w-2xl">
                        <div className="igr:space-y-1">
                            <Label htmlFor="lr-name">{t('loyalty.rules.currencyName')}</Label>
                            <Input id="lr-name" maxLength={POINTS_NAME_MAX} value={draft.currency_name} readOnly={readOnly} onChange={(e) => set({ currency_name: e.target.value })} />
                            <FieldError message={err('currency_name', problems.includes('currency_name') ? t('loyalty.rules.errors.currencyName') : undefined)} />
                        </div>
                        <div className="igr:space-y-1">
                            <Label htmlFor="lr-singular">{t('loyalty.rules.currencySingular')}</Label>
                            <Input
                                id="lr-singular"
                                maxLength={POINTS_NAME_MAX}
                                value={draft.currency_singular}
                                placeholder={suggestSingular(draft.currency_name)}
                                readOnly={readOnly}
                                aria-describedby="lr-singular-help"
                                onChange={(e) => set({ currency_singular: e.target.value })}
                            />
                            <p id="lr-singular-help" className="igr:text-xs igr:text-muted-foreground">
                                {t('loyalty.rules.currencySingularHelp', { example: `1 ${unitOf(draft, 1)}` })}
                            </p>
                            <FieldError message={err('currency_singular')} />
                        </div>
                    </div>
                    <div className="igr:flex igr:flex-wrap igr:items-start igr:gap-4">
                        <NumberField
                            id="lr-points"
                            label={t('loyalty.rules.points')}
                            value={draft.points_per}
                            readOnly={readOnly}
                            onChange={(v) => set({ points_per: v })}
                            width="igr:w-24"
                            error={err('earn_rules.per_amount.points')}
                        />
                        <NumberField
                            id="lr-amount"
                            label={t('loyalty.rules.perAmount', { currency: data.currency })}
                            currency={data.currency}
                            value={draft.amount_per}
                            readOnly={readOnly}
                            onChange={(v) => set({ amount_per: v })}
                            width="igr:w-36"
                            error={err('earn_rules.per_amount.amount', problems.includes('amount_per') ? t('loyalty.rules.errors.amount') : undefined)}
                        />
                        <div className="igr:space-y-1">
                            <Label htmlFor="lr-basis">{t('loyalty.rules.basis')}</Label>
                            <Select id="lr-basis" value={draft.basis} disabled={readOnly} onChange={(e) => set({ basis: e.target.value === 'total' ? 'total' : 'without_shipping' })}>
                                <option value="without_shipping">{t('loyalty.rules.basisWithoutShipping')}</option>
                                <option value="total">{t('loyalty.rules.basisTotal')}</option>
                            </Select>
                        </div>
                    </div>
                    <ul className="igr:grid igr:gap-2 igr:sm:grid-cols-3" aria-label={t('loyalty.wizard.examples')}>
                        {sample.map((amount) => {
                            const pts = pointsFor(amount, draft);
                            return (
                                <li key={amount} className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2">
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('loyalty.wizard.purchaseOf', { amount: money(amount) })}</p>
                                    <p className="igr:text-[14px] igr:font-semibold igr:tabular-nums">
                                        {formatNumber(pts, workspace.locale)} <span className="igr:text-[12px] igr:font-normal igr:text-muted-foreground">{unitOf(draft, pts)}</span>
                                    </p>
                                </li>
                            );
                        })}
                    </ul>
                </Group>

                <Group title={t('loyalty.rules.fixedTitle')} help={t('loyalty.rules.fixedHelp')}>
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {FIXED_REASONS.map((r) => (
                            <li key={r} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2">
                                <IconTile icon={FIXED_ICON[r].icon} tone={FIXED_ICON[r].tone} size="sm" />
                                <Label htmlFor={`lr-${r}`} className="igr:min-w-0 igr:flex-1 igr:font-normal">
                                    {t(`loyalty.rules.fixed.${r}`)}
                                </Label>
                                <MoneyInput
                                    id={`lr-${r}`}
                                    className="igr:h-8 igr:w-20 igr:text-right igr:tabular-nums"
                                    currency={null}
                                    locale={workspace.locale}
                                    value={draft.fixed[r]}
                                    readOnly={readOnly}
                                    onValueChange={(v) => set({ fixed: { ...draft.fixed, [r]: v } })}
                                />
                                <span className="igr:hidden igr:w-28 igr:truncate igr:text-caption igr:text-muted-foreground igr:sm:block">{unitOf(draft, Number(draft.fixed[r]))}</span>
                            </li>
                        ))}
                    </ul>
                    <p className="igr:text-xs igr:text-muted-foreground">
                        {t('loyalty.rules.referralElsewhere')}{' '}
                        <Link to={`/w/${workspace.id}/referidos`} className="igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline">
                            {t('loyalty.rules.referralLink')}
                        </Link>
                    </p>
                </Group>
                <Group title={t('loyalty.rules.multipliersTitle')} help={t('loyalty.rules.multipliersHelp')}>
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:text-[13px] igr:font-medium">{t('loyalty.rules.categories')}</legend>
                        {draft.category_multipliers.map((m, i) => (
                            <div key={i} className="igr:flex igr:items-center igr:gap-2">
                                <Select
                                    aria-label={t('loyalty.rules.category')}
                                    value={m.category_id}
                                    disabled={readOnly}
                                    onChange={(e) => set({ category_multipliers: draft.category_multipliers.map((x, j) => (j === i ? { ...x, category_id: e.target.value } : x)) })}
                                >
                                    <option value="">{t('loyalty.rules.pickCategory')}</option>
                                    {data.categories.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name}
                                        </option>
                                    ))}
                                </Select>
                                <span className="igr:text-[13px] igr:text-muted-foreground">×</span>
                                <Input
                                    aria-label={t('loyalty.rules.multiplier')}
                                    className="igr:w-20"
                                    inputMode="decimal"
                                    value={m.multiplier}
                                    readOnly={readOnly}
                                    onChange={(e) => set({ category_multipliers: draft.category_multipliers.map((x, j) => (j === i ? { ...x, multiplier: digits(e.target.value) } : x)) })}
                                />
                                {!readOnly ? (
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('loyalty.rules.remove')}
                                        onClick={() => set({ category_multipliers: draft.category_multipliers.filter((_, j) => j !== i) })}
                                    >
                                        <Trash2 />
                                    </Button>
                                ) : null}
                            </div>
                        ))}
                        {!readOnly ? (
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={data.categories.length === 0}
                                onClick={() => set({ category_multipliers: [...draft.category_multipliers, { category_id: '', multiplier: '2' }] })}
                            >
                                <Plus />
                                {t('loyalty.rules.addCategory')}
                            </Button>
                        ) : null}
                        {data.categories.length === 0 ? <p className="igr:text-xs igr:text-muted-foreground">{t('loyalty.rules.noCategories')}</p> : null}
                    </fieldset>
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:text-[13px] igr:font-medium">{t('loyalty.rules.campaigns')}</legend>
                        {draft.campaigns.map((c, i) => (
                            <div key={i} className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                <Input
                                    aria-label={t('loyalty.rules.campaignName')}
                                    placeholder={t('loyalty.rules.campaignName')}
                                    className="igr:w-48"
                                    maxLength={80}
                                    value={c.name}
                                    readOnly={readOnly}
                                    onChange={(e) => set({ campaigns: draft.campaigns.map((x, j) => (j === i ? { ...x, name: e.target.value } : x)) })}
                                />
                                <span className="igr:text-[13px] igr:text-muted-foreground">×</span>
                                <Input
                                    aria-label={t('loyalty.rules.multiplier')}
                                    className="igr:w-16"
                                    inputMode="decimal"
                                    value={c.multiplier}
                                    readOnly={readOnly}
                                    onChange={(e) => set({ campaigns: draft.campaigns.map((x, j) => (j === i ? { ...x, multiplier: digits(e.target.value) } : x)) })}
                                />
                                <Input
                                    aria-label={t('loyalty.rules.from')}
                                    type="date"
                                    className="igr:w-40"
                                    value={c.starts_on}
                                    readOnly={readOnly}
                                    onChange={(e) => set({ campaigns: draft.campaigns.map((x, j) => (j === i ? { ...x, starts_on: e.target.value } : x)) })}
                                />
                                <Input
                                    aria-label={t('loyalty.rules.to')}
                                    type="date"
                                    className="igr:w-40"
                                    value={c.ends_on}
                                    readOnly={readOnly}
                                    onChange={(e) => set({ campaigns: draft.campaigns.map((x, j) => (j === i ? { ...x, ends_on: e.target.value } : x)) })}
                                />
                                {!readOnly ? (
                                    <Button variant="ghost" size="icon" aria-label={t('loyalty.rules.remove')} onClick={() => set({ campaigns: draft.campaigns.filter((_, j) => j !== i) })}>
                                        <Trash2 />
                                    </Button>
                                ) : null}
                                <FieldError message={err(`earn_rules.campaigns.${i}.ends_on`, problems.includes(`campaigns.${i}`) ? t('loyalty.rules.errors.campaign') : undefined)} />
                            </div>
                        ))}
                        {!readOnly ? (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => set({ campaigns: [...draft.campaigns, { name: t('loyalty.rules.doublePoints'), multiplier: '2', starts_on: '', ends_on: '' }] })}
                            >
                                <Plus />
                                {t('loyalty.rules.addCampaign')}
                            </Button>
                        ) : null}
                    </fieldset>
                </Group>
                <Group title={t('loyalty.rules.conditionsTitle')} help={t('loyalty.rules.conditionsHelp')}>
                    <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:2xl:grid-cols-3">
                        <NumberField
                            id="lr-pending"
                            label={t('loyalty.rules.pendingDays')}
                            value={draft.pending_days}
                            readOnly={readOnly}
                            suffix={t('loyalty.rules.days')}
                            onChange={(v) => set({ pending_days: v })}
                            help={t('loyalty.rules.pendingHelp')}
                            error={err('pending_days')}
                        />
                        <NumberField
                            id="lr-expiry"
                            label={t('loyalty.rules.expiryMonths')}
                            value={draft.expiry_months}
                            readOnly={readOnly}
                            suffix={t('loyalty.rules.months')}
                            onChange={(v) => set({ expiry_months: v })}
                            help={t('loyalty.rules.expiryHelp')}
                            error={err('expiry_policy.months')}
                        />
                        <NumberField
                            id="lr-warning"
                            label={t('loyalty.rules.warningDays')}
                            value={draft.warning_days}
                            readOnly={readOnly}
                            suffix={t('loyalty.rules.days')}
                            onChange={(v) => set({ warning_days: v })}
                            help={t('loyalty.rules.warningHelp')}
                            error={err('expiry_policy.warning_days')}
                        />
                        <NumberField
                            id="lr-min"
                            label={t('loyalty.rules.minPoints')}
                            value={draft.min_points}
                            readOnly={readOnly}
                            suffix={unitOf(draft, Number(draft.min_points))}
                            onChange={(v) => set({ min_points: v })}
                            help={t('loyalty.rules.minPointsHelp')}
                            error={err('redeem_rules.min_points')}
                        />
                        <NumberField
                            id="lr-coupon"
                            label={t('loyalty.rules.couponDays')}
                            value={draft.coupon_expiry_days}
                            readOnly={readOnly}
                            suffix={t('loyalty.rules.days')}
                            onChange={(v) => set({ coupon_expiry_days: v })}
                            help={t('loyalty.rules.couponDaysHelp')}
                            error={err('redeem_rules.coupon_expiry_days')}
                        />
                        <NumberField
                            id="lr-cashback"
                            label={t('loyalty.rules.cashback')}
                            percent
                            value={draft.cashback_pct}
                            readOnly={readOnly}
                            suffix="%"
                            onChange={(v) => set({ cashback_pct: v })}
                            help={t('loyalty.rules.cashbackHelp')}
                            error={err('wallet_rules.cashback_pct')}
                        />
                    </div>
                </Group>
                <Group title={t('loyalty.rules.inStore.title')} help={t('loyalty.rules.inStore.help')}>
                    <Switch
                        checked={draft.in_store_enabled}
                        disabled={readOnly}
                        onCheckedChange={(enabled) => set({ in_store_enabled: enabled })}
                        label={t('loyalty.rules.inStore.enabled')}
                        description={t('loyalty.rules.inStore.enabledHelp')}
                    />
                    {draft.in_store_enabled ? (
                        <NumberField
                            id="lr-in-store-max"
                            label={t('loyalty.rules.inStore.max', { currency: data.currency })}
                            currency={data.currency}
                            value={draft.in_store_max}
                            readOnly={readOnly}
                            width="igr:w-40"
                            onChange={(v) => set({ in_store_max: v })}
                            help={t('loyalty.rules.inStore.maxHelp')}
                            error={err('earn_rules.in_store.max_amount', problems.includes('in_store_max') ? t('loyalty.rules.errors.inStoreMax') : undefined)}
                        />
                    ) : null}
                </Group>
                {canEdit ? (
                    <div className="igr:sticky igr:bottom-0 igr:z-10 igr:flex igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-card/95 igr:px-4 igr:py-3 igr:backdrop-blur igr:sm:px-5">
                        {dirty ? <span className="igr:mr-auto igr:text-caption igr:text-muted-foreground">{t('loyalty.rules.unsaved')}</span> : null}
                        {dirty ? (
                            <Button variant="ghost" onClick={() => setDraft(initial)} disabled={saveProgram.isPending}>
                                {t('loyalty.rules.discard')}
                            </Button>
                        ) : null}
                        <Button onClick={save} loading={saveProgram.isPending} disabled={!dirty && !showErrors}>
                            {t('loyalty.rules.save')}
                        </Button>
                    </div>
                ) : null}
            </div>
            <PreviewAside title={t('loyalty.preview.title')} description={t('loyalty.preview.help')}>
                {({ view, device }) => (
                    <LoyaltyWidgetPreview
                        program={preview}
                        names={{ plural: draft.currency_name || data.program.currency_name, singular: singularOf(draft) }}
                        position={data.storefront.position}
                        view={view}
                        device={device}
                    />
                )}
            </PreviewAside>
        </div>
    );
}

/** Un bloque de la tarjeta de reglas: título en mayúsculas pequeñas, su ayuda y el contenido. */
function Group({ title, help, children }: { title: string; help?: string; children: ReactNode }) {
    return (
        <section className="igr:space-y-3 igr:border-b igr:px-4 igr:py-5 igr:last:border-b-0 igr:sm:px-5">
            <div>
                <h3 className="igr:text-caption igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">{title}</h3>
                {help ? <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{help}</p> : null}
            </div>
            {children}
        </section>
    );
}
