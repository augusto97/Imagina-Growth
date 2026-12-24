import { type SyntheticEvent, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Field } from '@/components/ui/field';
import { FxNote } from '@/components/ui/fx-note';
import { Select } from '@/components/ui/input';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { SIDE_ACTION, SideFacts, SideSection } from '@/components/ui/side-section';
import { Switch } from '@/components/ui/switch';
import { CURRENCIES } from '@/features/onboarding/workspaceOptions';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { parseMoney } from '@/lib/money';
import { toast } from '@/stores/toast';
import type { AgencyEarningsAccount, ClientEarnings } from './api';
import { useSavePrice, useStopPrice } from './api';
import { chargeMonths, EVERY_OPTIONS, nextMonth, passedCharge, sameTerms, startTerms, wouldLeave } from './model';
import { useEarningsText } from './text';
import type { ClientMoney } from './useClientEarnings';

/**
 * «Lo que le cobras» en la ficha de un cliente (0.94.0): cuánto, cada cuánto y qué día, con lo que te cuesta y lo que te queda. No sale nada si quien
 * mira no es dueño de la agencia, ni en el negocio propio de la agencia. `onDirty` le dice a la ficha si hay algo escrito sin guardar.
 */
export function ClientPrice({ client: id, money, editing, onEditing, onDirty }: { client: string; money: ClientMoney; editing: boolean; onEditing: (editing: boolean) => void; onDirty: (dirty: boolean) => void }) {
    const { t } = useTranslation();
    const client = money.of(id);
    const account = money.accountOf(id);
    if (!client || !account) return null;
    const { queue } = money;
    const done = () => {
        onEditing(false);
        money.next();
    };
    return (
        <SideSection
            title={t('agencyEarnings.section')}
            titleId="client-price"
            meta={queue && queue.total > 1 ? <span className="igr:text-caption igr:text-muted-foreground">{t('agencyEarnings.form.step', { n: queue.n, total: queue.total })}</span> : undefined}
            action={
                editing || client.state === 'none' ? undefined : (
                    <Button variant="ghost" size="sm" className={SIDE_ACTION} onClick={() => onEditing(true)}>
                        {client.state === 'paused' ? t('agencyEarnings.again') : t('agencyEarnings.change')}
                    </Button>
                )
            }
        >
            {editing ? (
                <PriceForm account={account} client={client} chain={queue !== null && queue.n < queue.total} onDirty={onDirty} onDone={done} />
            ) : (
                <PriceFacts account={account} client={client} onPut={() => onEditing(true)} />
            )}
        </SideSection>
    );
}

/** Lo que cobra, lo que le cuesta y lo que le queda. */
function PriceFacts({ account, client, onPut }: { account: AgencyEarningsAccount; client: ClientEarnings; onPut: () => void }) {
    const { t, i18n } = useTranslation();
    const say = useEarningsText();
    const costs = useCostFact(client, account);
    const { price, left, state } = client;
    if (!price) {
        return (
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                <p className="igr:min-w-0 igr:text-support igr:text-muted-foreground">{t('agencyEarnings.none')}</p>
                <Button size="sm" variant="soft" onClick={onPut}>
                    {t('agencyEarnings.put')}
                </Button>
            </div>
        );
    }
    if (state === 'paused') {
        return <p className="igr:text-support igr:text-muted-foreground">{t('agencyEarnings.pausedSince', { date: say.day(price.until ?? account.today, account.today) })}</p>;
    }
    const free = Number(price.amount) === 0;
    const parts = [
        price.next_charge ? t('agencyEarnings.nextCharge', { date: say.day(price.next_charge, account.today) }) : null,
        client.counted ? t('agencyEarnings.counted', { month: say.month(account.month), amount: say.money(client.counted) }) : null,
    ].filter((p) => p !== null);
    return (
        <div className="igr:space-y-2 igr:text-support">
            <SideFacts
                items={[
                    { label: t('agencyEarnings.charges'), value: free ? t('agencyEarnings.nothing') : t(`agencyEarnings.per.${price.every}`, { amount: say.money(price) }) },
                    costs,
                    { label: t('agencyEarnings.leftMonth'), value: <span className={left && Number(left.amount) < 0 ? 'igr:text-warning' : undefined}>{left ? say.money(left) : '—'}</span> },
                ]}
            />
            {parts.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{parts.join(' ')}</p> : null}
            <FxNote meta={left?.fx} locale={i18n.language} />
        </div>
    );
}

/** «Te cuesta al mes», con de qué sale. */
function useCostFact({ cost }: ClientEarnings, { cost: agency }: AgencyEarningsAccount) {
    const { t } = useTranslation();
    const say = useEarningsText();
    const from = [
        t('agencyEarnings.share', { count: agency.clients, n: say.number(agency.clients) }),
        Number(cost.ai) > 0 ? t('agencyEarnings.shareAi', { amount: say.money({ currency: cost.currency, amount: cost.ai }), month: say.month(agency.ai_month) }) : null,
    ];
    return {
        label: (
            <>
                {t('agencyEarnings.costMonth')}
                {Number(cost.total) > 0 ? <span className="igr:block igr:text-caption">{from.filter(Boolean).join(' ')}</span> : null}
            </>
        ),
        value: say.money({ currency: cost.currency, amount: cost.total }),
    };
}

interface PriceFormProps {
    account: AgencyEarningsAccount;
    client: ClientEarnings;
    /** Falta otro después de este. */
    chain: boolean;
    onDirty: (dirty: boolean) => void;
    onDone: () => void;
}

function PriceForm({ account, client, chain, onDirty, onDone }: PriceFormProps) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const say = useEarningsText();
    const save = useSavePrice(workspace.id);
    const stop = useStopPrice(workspace.id);
    const [start] = useState(() => startTerms(account, client));
    const [terms, setTerms] = useState(start);
    const [thisMonth, setThisMonth] = useState(false);
    const [stopping, setStopping] = useState(false);
    const locale = i18n.language;
    const set = (patch: Partial<typeof terms>) => setTerms({ ...terms, ...patch });
    const { name, price } = client;
    const costs = useCostFact(client, account);
    const changed = !sameTerms(terms, start);
    const passed = passedCharge(account, client);
    const left = wouldLeave(account, client, terms);
    const errors = isApiError(save.error) ? save.error.fieldErrors : {};
    const month = terms.month ?? nextMonth(terms.day, account.today);
    const monthName = (n: number) => dateTimeFormat(locale, { timeZone: 'UTC', month: 'long' }).format(new Date(Date.UTC(2026, n - 1, 15)));
    const months = (first: number) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(chargeMonths(terms.every, first).map(monthName));
    const amount = parseMoney(terms.amount);

    const submit = () => {
        // Sin un valor que se entienda no se envía: el campo ya lo dice.
        if (amount === null) return;
        // Lo que ya estaba guardado no se vuelve a guardar; en pausa sí: es volver a cobrarle.
        if (!changed && client.state === 'priced') return onDone();
        save.mutate(
            { client: client.id, ...terms, month: terms.every === 'month' ? null : month, this_month: passed !== null && thisMonth },
            {
                onSuccess: () => {
                    toast.success(t('agencyEarnings.form.saved', { name }));
                    onDone();
                },
                onError: (error) => (isApiError(error) && Object.keys(error.fieldErrors).length > 0 ? undefined : toast.error(t('errors.title'), isApiError(error) ? error.message : undefined)),
            },
        );
    };
    useUnsaved(changed, submit);
    useEffect(() => {
        onDirty(changed);
        return () => onDirty(false);
    }, [changed, onDirty]);

    return (
        <form
            className="igr:space-y-4"
            onSubmit={(e: SyntheticEvent) => {
                e.preventDefault();
                submit();
            }}
        >
            <p className="igr:text-support igr:text-muted-foreground">{t('agencyEarnings.form.help')}</p>
            <div className="igr:grid igr:grid-cols-[minmax(0,1fr)_6.5rem] igr:items-start igr:gap-3">
                <Field label={t('agencyEarnings.form.amount')} error={errors.amount} hint={amount === 0 ? t('agencyEarnings.form.zero') : undefined}>
                    {(field) => <MoneyInput {...field} required autoFocus value={terms.amount} onValueChange={(v) => set({ amount: v })} currency={terms.currency} locale={locale} />}
                </Field>
                <Field label={t('agencyEarnings.form.currency')} error={errors.currency}>
                    {(field) => (
                        <Select {...field} value={terms.currency} onChange={(e) => set({ currency: e.target.value })}>
                            {CURRENCIES.map((c) => (
                                <option key={c} value={c}>
                                    {c}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            </div>
            <div className="igr:space-y-1.5">
                {/* El grupo ya lleva ese nombre. */}
                <p aria-hidden className="igr:text-support igr:leading-4.5 igr:font-medium">
                    {t('agencyEarnings.form.every')}
                </p>
                <SegmentedControl
                    label={t('agencyEarnings.form.every')}
                    value={terms.every}
                    onChange={(every) => set({ every, month: every === 'month' ? null : month })}
                    options={EVERY_OPTIONS.map((value) => ({ value, label: t(`agencyEarnings.form.everyOptions.${value}`) }))}
                />
            </div>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[7rem_minmax(0,1fr)]">
                <Field label={t('agencyEarnings.form.day')} error={errors.day} hint={terms.day > 28 ? t('agencyEarnings.form.dayHelp') : undefined}>
                    {(field) => (
                        <Select {...field} value={terms.day} onChange={(e) => set({ day: Number(e.target.value) })}>
                            {Array.from({ length: 31 }, (_, i) => i + 1).map((d) => (
                                <option key={d} value={d}>
                                    {t('agencyEarnings.form.dayOption', { day: d })}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
                {terms.every === 'month' ? null : (
                    <Field label={t(`agencyEarnings.form.months.${terms.every}`)} error={errors.month}>
                        {(field) => (
                            <Select {...field} value={chargeMonths(terms.every, month)[0]} onChange={(e) => set({ month: Number(e.target.value) })}>
                                {Array.from({ length: terms.every === 'quarter' ? 3 : 12 }, (_, i) => i + 1).map((m) => (
                                    <option key={m} value={m}>
                                        {months(m)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                )}
            </div>
            <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:text-support">
                <SideFacts
                    items={[
                        costs,
                        {
                            label: t('agencyEarnings.leftMonth'),
                            value: <span className={left !== null && left < 0 ? 'igr:text-warning' : undefined}>{left !== null ? formatMoney(left, terms.currency, locale) : amount === null ? '—' : t('agencyEarnings.form.noRate')}</span>,
                        },
                    ]}
                />
            </div>
            {changed && passed !== null && price ? (
                <Switch
                    checked={thisMonth}
                    onCheckedChange={setThisMonth}
                    label={t('agencyEarnings.form.thisMonth')}
                    description={t('agencyEarnings.form.thisMonthHelp', { date: say.day(passed, account.today), month: say.month(account.month), amount: say.money(client.counted ?? price) })}
                />
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button type="submit" loading={save.isPending}>
                    {chain ? t('agencyEarnings.form.saveNext') : t('agencyEarnings.form.save')}
                </Button>
                <Button type="button" variant="ghost" onClick={onDone}>
                    {chain ? t('agencyEarnings.form.skip') : t('common.cancel')}
                </Button>
                {client.state === 'priced' ? (
                    <Button type="button" variant="ghost" className="igr:ml-auto igr:text-destructive" onClick={() => setStopping(true)}>
                        {t('agencyEarnings.form.stop')}
                    </Button>
                ) : null}
            </div>
            <ConfirmDialog
                open={stopping}
                onOpenChange={setStopping}
                title={t('agencyEarnings.form.stopTitle', { name })}
                description={t('agencyEarnings.form.stopHelp')}
                confirmLabel={t('agencyEarnings.form.stop')}
                tone="danger"
                loading={stop.isPending}
                onConfirm={() =>
                    stop.mutate(client.id, {
                        onSuccess: () => {
                            toast.success(t('agencyEarnings.form.stopped', { name }));
                            onDone();
                        },
                        onError: (error) => toast.error(t('errors.title'), isApiError(error) ? error.message : undefined),
                    })
                }
            />
        </form>
    );
}
