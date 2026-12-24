import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Field } from '@/components/ui/field';
import { BoxFold } from '@/components/ui/fold';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { addDays, dayName, today } from './dates';
import { type FormAction, MAX_TERMS, MAX_TITLE, type Problems, type QuoteForm, VALID_DAYS } from './form';
import { NumberCell } from './NumberCell';
import { editable, isNumber, readPercent, readPrice, shown, shownPrice } from './numbers';
import type { QuoteTotals } from './totals';
import type { ServerProblems } from './useQuoteDraft';

/** Lo que más se usa. Otro día se elige en el calendario. */
const DAYS = [3, 8, 15, 30] as const;

interface Props {
    form: QuoteForm;
    edit: (action: FormAction) => void;
    totals: QuoteTotals;
    wrong: Problems;
    server: ServerProblems;
    currency: string;
    /** El cliente ya la tiene: la fecha es una fecha y no unos días desde que se mande. */
    sent: boolean;
}

/** Hasta cuándo vale, el anticipo y las condiciones: se recuerdan de la cotización anterior. */
export function TermsFields({ form, edit, totals, wrong, server, currency, sent }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { locale, timezone } = workspace;
    const now = today(timezone);
    const set = (patch: Partial<Omit<QuoteForm, 'lines'>>) => edit({ type: 'set', patch });
    const problem = (field: string, own: string | null) => (own !== null ? t(`salesQuotes.errors.${own}`) : server.fields[field]);
    const days = form.valid_until === null ? (form.valid_days ?? VALID_DAYS) : null;
    const until = form.valid_until ?? addDays(now, days ?? VALID_DAYS);
    const depositId = useId();
    return (
        <div className="igr:grid igr:gap-x-6 igr:gap-y-4 igr:lg:grid-cols-[11rem_15rem_minmax(0,1fr)]">
            <Field
                label={t('salesQuotes.terms.valid')}
                error={problem('valid_until', null) ?? problem('valid_days', null)}
                hint={form.valid_until !== null ? undefined : t(sent ? 'salesQuotes.terms.untilDay' : 'salesQuotes.terms.fromSending', { day: dayName(until, locale) })}
            >
                {(field) => (
                    <div className="igr:space-y-2">
                        <Select
                            {...field}
                            value={days === null ? 'date' : String(days)}
                            onChange={(e) => set(e.target.value === 'date' ? { valid_until: until, valid_days: null } : { valid_days: Number(e.target.value), valid_until: null })}
                        >
                            {[...new Set<number>([...DAYS, ...(days === null ? [] : [days])])]
                                .sort((a, b) => a - b)
                                .map((d) => (
                                    <option key={d} value={d}>
                                        {t('salesQuotes.terms.days', { count: d })}
                                    </option>
                                ))}
                            <option value="date">{t('salesQuotes.terms.otherDay')}</option>
                        </Select>
                        {form.valid_until !== null ? (
                            <Input type="date" aria-label={t('salesQuotes.terms.day')} min={now} max={addDays(now, 365)} value={form.valid_until} onChange={(e) => e.target.value !== '' && set({ valid_until: e.target.value, valid_days: null })} />
                        ) : null}
                    </div>
                )}
            </Field>
            <div className="igr:min-w-0 igr:space-y-1.5">
                <p id={`${depositId}-label`} className="igr:text-support igr:leading-4.5 igr:font-medium">
                    {t('salesQuotes.terms.deposit')}
                </p>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    <SegmentedControl
                        label={t('salesQuotes.terms.deposit')}
                        value={form.deposit_type}
                        // Un porcentaje no se vuelve pesos ni al revés: se escribe de nuevo.
                        onChange={(deposit_type) => set({ deposit_type, deposit: deposit_type === form.deposit_type ? form.deposit : '' })}
                        options={[
                            { value: 'none', label: t('salesQuotes.terms.depositNone') },
                            { value: 'percent', label: '%' },
                            { value: 'amount', label: t('salesQuotes.terms.depositAmount') },
                        ]}
                    />
                    {form.deposit_type === 'none' ? null : (
                        <NumberCell
                            id={depositId}
                            aria-label={t(form.deposit_type === 'percent' ? 'salesQuotes.terms.depositPercentLabel' : 'salesQuotes.terms.depositAmountLabel')}
                            aria-invalid={problem('deposit', wrong.deposit) !== undefined || undefined}
                            aria-describedby={`${depositId}-note`}
                            placeholder={form.deposit_type === 'percent' ? '50' : '0'}
                            value={form.deposit}
                            onText={(raw) => set({ deposit: raw.trim() === '' ? '' : ((form.deposit_type === 'percent' ? readPercent(raw) : readPrice(raw)) ?? raw) })}
                            show={(v) => (form.deposit_type === 'percent' ? shown(v, locale, 2) : shownPrice(v, locale))}
                            edit={(v) => editable(v, locale)}
                            className={form.deposit_type === 'percent' ? 'igr:w-16' : 'igr:w-28'}
                        />
                    )}
                </div>
                <div id={`${depositId}-note`}>
                    {problem('deposit', wrong.deposit) !== undefined && form.deposit !== '' ? (
                        <FieldError htmlFor={depositId} message={problem('deposit', wrong.deposit)} />
                    ) : form.deposit_type !== 'none' ? (
                        <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                            {form.deposit === '' ? t('salesQuotes.errors.depositNeeded') : Number(totals.deposit) > 0 ? t('salesQuotes.terms.depositIs', { amount: formatMoney(totals.deposit, currency, locale) }) : null}
                        </p>
                    ) : null}
                </div>
            </div>
            <Field label={t('salesQuotes.terms.terms')} optional error={server.fields.terms}>
                {(field) => (
                    <Textarea
                        {...field}
                        rows={2}
                        maxLength={MAX_TERMS}
                        autoCapitalize="sentences"
                        value={form.terms}
                        placeholder={t('salesQuotes.terms.termsPlaceholder')}
                        onChange={(e) => set({ terms: e.target.value })}
                        className="igr:field-sizing-content igr:max-h-52 igr:min-h-15"
                    />
                )}
            </Field>
        </div>
    );
}

/** Una parte que se abrió porque algo faltaba no se cierra sola al arreglarlo: la persona todavía está escribiendo ahí. */
function useOnce(now: boolean): boolean {
    const [once, setOnce] = useState(now);
    if (now && !once) setOnce(true);
    return once || now;
}

/** En el celular, lo mismo plegado detrás de lo que dice hoy: los renglones quedan arriba. */
export function TermsFold(props: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { form, wrong, server, currency, sent } = props;
    const until = form.valid_until ?? addDays(today(workspace.timezone), form.valid_days ?? VALID_DAYS);
    const failed = wrong.deposit !== null || Object.keys(server.fields).length > 0;
    const open = useOnce(failed);
    return (
        <BoxFold
            defaultOpen={open}
            label={form.valid_until === null && !sent ? t('salesQuotes.terms.summaryDays', { count: form.valid_days ?? VALID_DAYS }) : t('salesQuotes.terms.summaryUntil', { day: dayName(until, workspace.locale) })}
            hint={
                <span className={cn(failed && 'igr:text-destructive')}>
                    {[
                        form.deposit_type === 'none' ? t('salesQuotes.terms.noDeposit')
                        : wrong.deposit !== null ? t(`salesQuotes.errors.${wrong.deposit}`)
                        : form.deposit_type === 'percent' ? t('salesQuotes.terms.withDepositPercent', { rate: shown(form.deposit, workspace.locale, 2) })
                        : t('salesQuotes.terms.withDeposit', { amount: formatMoney(form.deposit, currency, workspace.locale) }),
                        t(form.terms.trim() === '' ? 'salesQuotes.terms.noTerms' : 'salesQuotes.terms.withTerms'),
                    ].join(' · ')}
                </span>
            }
        >
            <TermsFields {...props} />
        </BoxFold>
    );
}

/** Los impuestos: se eligen una vez en los ajustes y en cada cotización se pueden cambiar. */
export function TaxFold({ form, edit, wrong, server }: Pick<Props, 'form' | 'edit' | 'wrong' | 'server'>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const open = useOnce(wrong.tax_rate !== null);
    const percent = isNumber(form.tax_rate) ? shown(form.tax_rate, workspace.locale, 2) : form.tax_rate;
    return (
        <BoxFold
            defaultOpen={open}
            label={t('salesQuotes.taxes.title')}
            hint={form.taxes === 'none' ? t('salesQuotes.taxes.noneShort') : form.taxes === 'included' ? (form.tax_rate === '' ? t('salesQuotes.taxes.includedShort') : t('salesQuotes.taxes.includedRate', { rate: percent })) : t('salesQuotes.taxes.addedRate', { rate: percent === '' ? '—' : percent })}
        >
            <TaxFields form={form} set={(patch) => edit({ type: 'set', patch })} problem={wrong.tax_rate !== null ? t(`salesQuotes.errors.${wrong.tax_rate}`) : server.fields.tax_rate} />
        </BoxFold>
    );
}

/** Las tres maneras de llevar los impuestos, las mismas en la cotización y en los ajustes. */
export function TaxFields({ form, set, problem, disabled = false }: { form: { taxes: QuoteForm['taxes']; tax_rate: string }; set: (patch: { taxes?: QuoteForm['taxes']; tax_rate?: string }) => void; problem: string | undefined; disabled?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const name = useId();
    return (
        <div className="igr:space-y-3">
            <div role="radiogroup" aria-label={t('salesQuotes.taxes.title')} className="igr:grid igr:gap-2 igr:sm:grid-cols-3">
                {(['included', 'added', 'none'] as const).map((kind) => (
                    <ChoiceCard key={kind} name={name} value={kind} size="sm" disabled={disabled} checked={form.taxes === kind} onChange={() => set({ taxes: kind })} title={t(`salesQuotes.taxes.${kind}`)} description={t(`salesQuotes.taxes.${kind}Help`)} />
                ))}
            </div>
            {form.taxes === 'none' ? null : (
                <Field label={t('salesQuotes.taxes.rate')} optional={form.taxes === 'included'} error={problem} hint={t(form.taxes === 'included' ? 'salesQuotes.taxes.rateIncludedHelp' : 'salesQuotes.taxes.rateHelp')}>
                    {(field) => (
                        <div className="igr:flex igr:items-center igr:gap-2">
                            <NumberCell
                                {...field}
                                disabled={disabled}
                                value={form.tax_rate}
                                placeholder="0"
                                onText={(raw) => set({ tax_rate: raw.trim() === '' ? '' : (readPercent(raw) ?? raw) })}
                                show={(v) => shown(v, workspace.locale, 2)}
                                edit={(v) => editable(v, workspace.locale)}
                                className="igr:w-20"
                            />
                            <span aria-hidden>%</span>
                        </div>
                    )}
                </Field>
            )}
        </div>
    );
}

/** El nombre y el código para aceptarla: lo que casi nunca se cambia. */
export function TitleField({ form, edit, server, template = false }: Pick<Props, 'form' | 'edit' | 'server'> & { template?: boolean }) {
    const { t } = useTranslation();
    return (
        <Field label={t(template ? 'salesQuotes.template.name' : 'salesQuotes.terms.title')} optional={!template} error={server.fields.title}>
            {(field) => (
                <Input {...field} maxLength={MAX_TITLE} autoComplete="off" autoCapitalize="sentences" value={form.title} placeholder={t('salesQuotes.terms.titlePlaceholder')} onChange={(e) => edit({ type: 'set', patch: { title: e.target.value } })} />
            )}
        </Field>
    );
}

export function VerifyField({ form, edit }: Pick<Props, 'form' | 'edit'>) {
    const { t } = useTranslation();
    return (
        <label className="igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:text-support igr:pointer-coarse:py-1.5">
            <Checkbox className="igr:mt-0.5" checked={form.verify} onChange={(e) => edit({ type: 'set', patch: { verify: e.target.checked } })} />
            <span>
                {t('salesQuotes.terms.verify')}
                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('salesQuotes.terms.verifyHelp')}</span>
            </span>
        </label>
    );
}
