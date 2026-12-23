import { X } from 'lucide-react';
import { useEffect, useId, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ListInput } from '@/components/ui/list-input';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { usePayments } from '@/features/payments/api';
import { useSegments } from '@/features/segments/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { money } from './model';
import {
    DEPOSIT_PERCENT,
    DEPOSIT_TYPES,
    depositPreview,
    depositTooHigh,
    HOLD_OPTIONS,
    holdLabel,
    MAX_DAYS,
    MAX_OPTIONS,
    RULE_MAX,
    rulesSummary,
    withAudience,
    type Audience,
    type RulesForm,
} from './rules';
import type { ContactRule } from './types';

const AUDIENCES: Audience[] = ['anyone', 'some', 'team'];

/** El valor guardado siempre sale en la lista, aunque no sea uno de los de fábrica. */
const withCurrent = (options: readonly number[], current: number | null): number[] => (current === null || options.includes(current) ? [...options] : [...options, current].sort((a, b) => a - b));

/**
 * «Para quién es y si se paga» (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.1): quién puede agendar el servicio,
 * dónde se ofrece, cuántas veces y si se paga antes (todo o un anticipo, 0.82.0), con un resumen que se escribe solo.
 * `depositError` es lo que respondió el servidor sobre el anticipo: sale junto a su campo.
 */
export function ServiceRules({ form, price, depositError = null, onChange }: { form: RulesForm; price: string; depositError?: string | null; onChange: (form: RulesForm) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const set = (patch: Partial<RulesForm>) => onChange({ ...form, ...patch });

    return (
        <div className="igr:space-y-5">
            <fieldset className="igr:space-y-2">
                <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.rules.who.label')}</legend>
                {AUDIENCES.map((a) => (
                    <ChoiceCard
                        key={a}
                        name={`${id}-who`}
                        value={a}
                        size="sm"
                        checked={form.audience === a}
                        onChange={() => onChange(withAudience(form, a))}
                        title={t(`agenda.rules.who.${a}`)}
                        description={t(`agenda.rules.who.${a}Help`)}
                    />
                ))}
            </fieldset>
            {form.audience === 'some' ? (
                <RuleFields value={form.access_rule} onChange={(access_rule) => set({ access_rule })} label={t('agenda.rules.who.tags')} groupsLabel={t('agenda.rules.who.groups')} />
            ) : null}

            {form.audience !== 'team' ? (
                <fieldset className="igr:space-y-1.5">
                    <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.rules.where.label')}</legend>
                    {form.audience === 'anyone' ? (
                        <CheckRow checked={form.on_page} onChange={(on_page) => set({ on_page })}>
                            {t('agenda.rules.where.page')}
                        </CheckRow>
                    ) : null}
                    <CheckRow checked={form.on_chat} onChange={(on_chat) => set({ on_chat })}>
                        {t('agenda.rules.where.chat')}
                    </CheckRow>
                    {form.audience === 'some' ? <Hint>{t('agenda.rules.where.someHelp')}</Hint> : null}
                </fieldset>
            ) : null}

            {form.audience !== 'team' && form.on_chat ? (
                <div className="igr:space-y-1.5">
                    <Label htmlFor={`${id}-when`}>{t('agenda.rules.offerWhen.label')}</Label>
                    <Textarea
                        id={`${id}-when`}
                        rows={2}
                        maxLength={300}
                        value={form.offer_when}
                        placeholder={t('agenda.rules.offerWhen.placeholder')}
                        aria-describedby={`${id}-when-help`}
                        onChange={(e) => set({ offer_when: e.target.value })}
                    />
                    <Hint id={`${id}-when-help`}>{t('agenda.rules.offerWhen.help')}</Hint>
                </div>
            ) : null}

            <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                <div className="igr:space-y-1.5">
                    <Label htmlFor={`${id}-max`}>{t('agenda.rules.max.label')}</Label>
                    <Select id={`${id}-max`} value={form.max_per_contact ?? ''} onChange={(e) => set({ max_per_contact: e.target.value === '' ? null : Number(e.target.value) })}>
                        <option value="">{t('agenda.rules.max.none')}</option>
                        {withCurrent(MAX_OPTIONS, form.max_per_contact).map((n) => (
                            <option key={n} value={n}>
                                {t('agenda.rules.max.times', { count: n })}
                            </option>
                        ))}
                    </Select>
                </div>
                {form.max_per_contact !== null ? (
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${id}-days`}>{t('agenda.rules.max.every')}</Label>
                        <Select id={`${id}-days`} value={form.max_per_contact_days ?? ''} onChange={(e) => set({ max_per_contact_days: e.target.value === '' ? null : Number(e.target.value) })}>
                            <option value="">{t('agenda.rules.max.total')}</option>
                            {withCurrent(MAX_DAYS, form.max_per_contact_days).map((n) => (
                                <option key={n} value={n}>
                                    {t('agenda.rules.max.days', { n })}
                                </option>
                            ))}
                        </Select>
                    </div>
                ) : null}
            </div>

            <Switch checked={form.paid} onCheckedChange={(paid) => set({ paid })} label={t('agenda.rules.pay.label')} description={t(form.paid ? 'agenda.rules.pay.on' : 'agenda.rules.pay.off')} />
            {form.paid ? <PaymentFields form={form} price={price} depositError={depositError} set={set} /> : null}

            <p className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5 igr:text-support" aria-live="polite" data-testid="rules-summary">
                {rulesSummary(form, price, workspace, t)}
            </p>
        </div>
    );
}

function PaymentFields({ form, price, depositError, set }: { form: RulesForm; price: string; depositError: string | null; set: (patch: Partial<RulesForm>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const payments = usePayments(workspace.id);
    const accounts = (payments.data?.accounts ?? []).filter((a) => a.status === 'active');
    const preferred = accounts.find((a) => a.is_default) ?? accounts[0];
    const chosen = form.payment_account_id === null ? preferred : accounts.find((a) => a.id === form.payment_account_id);
    const gone = payments.isSuccess && form.payment_account_id !== null && chosen === undefined;
    return (
        <div className="igr:space-y-4 igr:border-l-2 igr:pl-4">
            {Number(price) > 0 ? null : <Callout tone="warning">{t('agenda.rules.pay.needsPrice')}</Callout>}
            {payments.isSuccess && accounts.length === 0 ? (
                <Callout
                    tone="warning"
                    action={
                        <Link className="igr:font-medium igr:underline" to={`/w/${workspace.id}/conexiones?tarjeta=payments`}>
                            {t('agenda.rules.pay.connect')}
                        </Link>
                    }
                >
                    {t('agenda.rules.pay.needsAccount')}
                </Callout>
            ) : null}
            {chosen !== undefined && chosen.currency !== workspace.currency ? (
                <Callout tone="warning">{t('agenda.rules.pay.otherCurrency', { provider: chosen.provider_label, theirs: chosen.currency, yours: workspace.currency })}</Callout>
            ) : null}
            <DepositFields form={form} price={price} error={depositError} set={set} />
            <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                <div className="igr:space-y-1.5">
                    <Label htmlFor={`${id}-hold`}>{t('agenda.rules.pay.hold')}</Label>
                    <Select id={`${id}-hold`} value={form.hold_minutes} onChange={(e) => set({ hold_minutes: Number(e.target.value) })}>
                        {withCurrent(HOLD_OPTIONS, form.hold_minutes).map((n) => (
                            <option key={n} value={n}>
                                {holdLabel(n, t)}
                            </option>
                        ))}
                    </Select>
                </div>
                {accounts.length > 0 ? (
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${id}-account`}>{t('agenda.rules.pay.account')}</Label>
                        <Select id={`${id}-account`} value={form.payment_account_id ?? ''} onChange={(e) => set({ payment_account_id: e.target.value === '' ? null : e.target.value })}>
                            <option value="">{t('agenda.rules.pay.preferred', { name: preferred?.provider_label ?? '' })}</option>
                            {gone ? <option value={form.payment_account_id ?? ''}>{t('agenda.rules.pay.accountGone')}</option> : null}
                            {accounts.map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.name ? `${a.provider_label} · ${a.name}` : a.provider_label}
                                </option>
                            ))}
                        </Select>
                    </div>
                ) : null}
            </div>
            <Hint>{t('agenda.rules.pay.holdHelp')}</Hint>
            <fieldset className="igr:space-y-3">
                <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.rules.pay.free')}</legend>
                <RuleFields value={form.free_rule} onChange={(free_rule) => set({ free_rule })} label={t('agenda.rules.who.tags')} groupsLabel={t('agenda.rules.who.groups')} />
                <Hint>{t('agenda.rules.pay.freeHelp')}</Hint>
            </fieldset>
            <fieldset className="igr:space-y-2">
                <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.rules.pay.cancel')}</legend>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1.5 igr:text-support">
                    <label className="igr:flex igr:items-center igr:gap-2">
                        <input type="radio" name={`${id}-refund`} className="igr:accent-primary" checked={form.refund} onChange={() => set({ refund: true })} />
                        {t('agenda.rules.pay.refundYes')}
                    </label>
                    <Input
                        type="number"
                        min={0}
                        max={720}
                        className="igr:h-8 igr:w-20"
                        aria-label={t('agenda.rules.pay.refundHours')}
                        value={form.refund_hours}
                        disabled={!form.refund}
                        onChange={(e) => set({ refund_hours: Math.min(720, Math.max(0, Math.round(Number(e.target.value)) || 0)) })}
                    />
                    <span>{t('agenda.rules.pay.hoursBefore')}</span>
                </div>
                <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                    <input type="radio" name={`${id}-refund`} className="igr:accent-primary" checked={!form.refund} onChange={() => set({ refund: false })} />
                    {t('agenda.rules.pay.refundNo')}
                </label>
                <Hint>{t('agenda.rules.pay.cancelHelp')}</Hint>
            </fieldset>
        </div>
    );
}

/**
 * «Cuánto paga para reservar» (0.82.0, docs/diseno/anticipos-citas.md §2): todo, un porcentaje o un valor fijo, con la cuenta del
 * precio de este servicio debajo mientras se escribe.
 */
function DepositFields({ form, price, error, set }: { form: RulesForm; price: string; error: string | null; set: (patch: Partial<RulesForm>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const preview = depositPreview(form, price, workspace.currency);
    const show = (amount: number | string) => money(amount, workspace.currency, workspace.locale);
    const percent = form.deposit_type === 'percent';
    // El servidor no dejó guardar: el campo puede estar fuera de la vista.
    useEffect(() => {
        if (error !== null) document.getElementById(`${id}-value`)?.focus();
    }, [error, id]);
    const common = {
        id: `${id}-value`,
        locale: workspace.locale,
        currency: workspace.currency,
        'aria-describedby': error !== null ? `${id}-error ${id}-help` : `${id}-help`,
        'aria-invalid': error !== null,
    };
    return (
        <div className="igr:space-y-3">
            <div>
                <p className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.rules.pay.deposit.label')}</p>
                <SegmentedControl
                    label={t('agenda.rules.pay.deposit.label')}
                    value={form.deposit_type}
                    onChange={(deposit_type) => set({ deposit_type })}
                    options={DEPOSIT_TYPES.map((value) => ({ value, label: t(`agenda.rules.pay.deposit.${value}`) }))}
                />
            </div>
            {form.deposit_type !== 'full' ? (
                <div className="igr:space-y-1.5">
                    <Label htmlFor={`${id}-value`}>{t(percent ? 'agenda.rules.pay.deposit.percentLabel' : 'agenda.rules.pay.deposit.fixedLabel', { currency: workspace.currency })}</Label>
                    {percent ? (
                        <div className="igr:flex igr:items-start igr:gap-2">
                            <MoneyInput {...common} key="percent" percent placeholder="30" wrapperClassName="igr:w-24" value={form.deposit_percent} onValueChange={(deposit_percent) => set({ deposit_percent })} />
                            <span className="igr:pt-2 igr:text-support igr:text-muted-foreground" aria-hidden>
                                %
                            </span>
                        </div>
                    ) : (
                        <MoneyInput {...common} key="fixed" wrapperClassName="igr:sm:max-w-56" value={form.deposit_fixed} onValueChange={(deposit_fixed) => set({ deposit_fixed })} />
                    )}
                    {error !== null ? (
                        <p id={`${id}-error`} role="alert" className="igr:text-caption igr:text-destructive">
                            {error}
                        </p>
                    ) : null}
                    <Hint id={`${id}-help`}>{t(percent ? 'agenda.rules.pay.deposit.percentHelp' : 'agenda.rules.pay.deposit.fixedHelp', { min: DEPOSIT_PERCENT[0], max: DEPOSIT_PERCENT[1] })}</Hint>
                    {preview !== null ? (
                        <p className="igr:text-support igr:tabular-nums" aria-live="polite" data-testid="deposit-preview">
                            {t('agenda.rules.pay.deposit.preview', { amount: show(preview.amount), balance: show(preview.balance) })}
                        </p>
                    ) : error !== null ? null : depositTooHigh(form, price) ? (
                        <p className="igr:text-support igr:text-warning">{t('agenda.rules.pay.deposit.tooHigh', { price: show(price) })}</p>
                    ) : Number(price) > 0 ? null : (
                        <p className="igr:text-support igr:text-muted-foreground">{t('agenda.rules.pay.deposit.needsPrice')}</p>
                    )}
                </div>
            ) : null}
        </div>
    );
}

/** Etiquetas y grupos: basta con cumplir una de cualquiera de los dos. */
function RuleFields({ value, onChange, label, groupsLabel }: { value: ContactRule; onChange: (rule: ContactRule) => void; label: string; groupsLabel: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const segments = useSegments(workspace.id);
    const all = segments.data ?? [];
    // Mientras carga no se dice que un grupo no existe.
    const nameOf = (sg: string) => all.find((s) => s.id === sg)?.name ?? (segments.isSuccess ? null : '…');
    const free = all.filter((s) => !value.segments.includes(s.id));
    return (
        <div className="igr:space-y-3">
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-tags`}>{label}</Label>
                <ListInput
                    id={`${id}-tags`}
                    value={value.tags}
                    placeholder={t('agenda.rules.who.tagsPlaceholder')}
                    aria-describedby={`${id}-tags-help`}
                    onValueChange={(tags) => onChange({ ...value, tags: tags.slice(0, RULE_MAX) })}
                />
                <Hint id={`${id}-tags-help`}>{t('agenda.rules.who.tagsHelp')}</Hint>
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-groups`}>{groupsLabel}</Label>
                {value.segments.length > 0 ? (
                    <ul className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {value.segments.map((sg) => {
                            const name = nameOf(sg) ?? t('agenda.rules.who.groupGone');
                            return (
                                <li key={sg} className="igr:inline-flex igr:max-w-full igr:items-center igr:gap-1 igr:rounded-full igr:bg-secondary igr:py-0.5 igr:pr-1 igr:pl-2.5 igr:text-caption">
                                    <span className="igr:truncate">{name}</span>
                                    <button
                                        type="button"
                                        className={cn('igr:rounded-full igr:p-1 igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring', TOUCH_AROUND)}
                                        aria-label={t('agenda.rules.who.removeGroup', { name })}
                                        onClick={() => onChange({ ...value, segments: value.segments.filter((x) => x !== sg) })}
                                    >
                                        <X className="igr:size-3" aria-hidden />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                ) : null}
                <Select
                    id={`${id}-groups`}
                    value=""
                    disabled={free.length === 0 || value.segments.length >= RULE_MAX}
                    onChange={(e) => {
                        if (e.target.value !== '') onChange({ ...value, segments: [...value.segments, e.target.value] });
                    }}
                >
                    <option value="">{t(segments.isSuccess && all.length === 0 ? 'agenda.rules.who.noGroups' : 'agenda.rules.who.addGroup')}</option>
                    {free.map((s) => (
                        <option key={s.id} value={s.id}>
                            {s.name}
                        </option>
                    ))}
                </Select>
            </div>
        </div>
    );
}

function CheckRow({ checked, onChange, children }: { checked: boolean; onChange: (checked: boolean) => void; children: ReactNode }) {
    return (
        <label className="igr:flex igr:cursor-pointer igr:items-center igr:gap-2.5 igr:text-support">
            <Checkbox checked={checked} onChange={(e) => onChange(e.target.checked)} />
            {children}
        </label>
    );
}

function Hint({ id, children }: { id?: string; children: ReactNode }) {
    return (
        <p id={id} className="igr:text-caption igr:text-muted-foreground">
            {children}
        </p>
    );
}
