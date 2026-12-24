import { type SyntheticEvent, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Field } from '@/components/ui/field';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { FxNote } from '@/components/ui/fx-note';
import { Select } from '@/components/ui/input';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { CURRENCIES } from '@/features/onboarding/workspaceOptions';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney, formatNumber } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { parseMoney } from '@/lib/money';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import type { AgencyEarningsAccount, ClientEarnings } from './api';
import { useSavePrice, useStopPrice } from './api';
import { chargeMonths, EVERY_OPTIONS, nextMonth, passedCharge, sameTerms, startTerms, wouldLeave } from './model';
import { useEarningsText } from './text';

/**
 * «Lo que le cobras» (0.94.0): el valor, cada cuánto y qué día, con lo que cuesta y lo que queda al lado mientras se escribe. Con varios clientes
 * (los que no tienen precio) va uno detrás del otro.
 */
export function PriceSheet({ account, clients, onClose }: { account: AgencyEarningsAccount; clients: string[]; onClose: () => void }) {
    const { t } = useTranslation();
    // El orden queda quieto: el que se guarda deja de faltar y saldría de la lista.
    const [queue] = useState(clients);
    const [at, setAt] = useState(0);
    const [dirty, setDirty] = useState(false);
    const client = account.clients.find((c) => c.id === queue[at]);
    const close = () => {
        dropUnsaved();
        onClose();
    };
    const several = queue.length > 1;
    const last = at === queue.length - 1;
    return (
        <Sheet open={client !== undefined} onOpenChange={(open) => (open ? null : close())}>
            <SheetContent side="right" dirty={dirty} className="igr:max-w-lg">
                {/* Al pasar al siguiente, el lector de pantalla dice de quién es. */}
                <SheetHeader aria-live="polite">
                    <SheetTitle>{t('agencyEarnings.priceOf', { name: client?.name ?? '' })}</SheetTitle>
                    <SheetDescription>
                        {several ? `${t('agencyEarnings.form.step', { n: at + 1, total: queue.length })} · ` : null}
                        {t('agencyEarnings.form.help')}
                    </SheetDescription>
                </SheetHeader>
                {client ? <PriceForm key={client.id} account={account} client={client} chain={several} last={last} onDirty={setDirty} onNext={() => (last ? close() : setAt(at + 1))} onClose={close} /> : null}
            </SheetContent>
        </Sheet>
    );
}

interface PriceFormProps {
    account: AgencyEarningsAccount;
    client: ClientEarnings;
    /** Va con otros, uno detrás del otro. */
    chain: boolean;
    last: boolean;
    onDirty: (dirty: boolean) => void;
    onNext: () => void;
    onClose: () => void;
}

function PriceForm({ account, client, chain, last, onDirty, onNext, onClose }: PriceFormProps) {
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
    const { name, price, cost } = client;
    const amount = parseMoney(terms.amount);
    const changed = !sameTerms(terms, start);
    const passed = passedCharge(account, client);
    const left = wouldLeave(account, client, terms);
    const errors = isApiError(save.error) ? save.error.fieldErrors : {};
    const month = terms.month ?? nextMonth(terms.day, account.today);
    const monthName = (n: number) => dateTimeFormat(locale, { timeZone: 'UTC', month: 'long' }).format(new Date(Date.UTC(2026, n - 1, 15)));
    const months = (first: number) => new Intl.ListFormat(locale, { type: 'conjunction' }).format(chargeMonths(terms.every, first).map(monthName));

    const submit = () => {
        // Lo que ya estaba guardado no se vuelve a guardar; en pausa sí: es volver a cobrarle.
        if (!changed && client.state === 'priced') return onNext();
        save.mutate(
            { client: client.id, ...terms, month: terms.every === 'month' ? null : month, this_month: passed !== null && thisMonth },
            {
                onSuccess: () => {
                    if (last) toast.success(chain ? t('agencyEarnings.form.savedAll') : t('agencyEarnings.form.saved', { name }));
                    onNext();
                },
                onError: (error) => (isApiError(error) && Object.keys(error.fieldErrors).length > 0 ? undefined : toast.error(t('errors.title'), isApiError(error) ? error.message : undefined)),
            },
        );
    };
    const unsaved = changed && !save.isSuccess;
    useUnsaved(unsaved);
    useEffect(() => onDirty(unsaved), [unsaved, onDirty]);

    const costHint = [
        t('agencyEarnings.form.costHint', { count: account.cost.clients, n: formatNumber(account.cost.clients, locale) }),
        Number(cost.ai) > 0 ? t('agencyEarnings.form.costAi', { amount: say.money({ currency: cost.currency, amount: cost.ai }), month: say.month(account.cost.ai_month) }) : null,
    ]
        .filter(Boolean)
        .join(' ');
    return (
        <>
            <SheetBody>
                <form
                    id="client-price"
                    className="igr:space-y-5"
                    onSubmit={(e: SyntheticEvent) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {client.state === 'paused' && price?.until ? <Callout tone="neutral">{t('agencyEarnings.form.paused', { date: say.day(price.until, account.today) })}</Callout> : null}
                    <div className="igr:grid igr:grid-cols-[minmax(0,1fr)_7rem] igr:items-start igr:gap-3">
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
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[8rem_minmax(0,1fr)]">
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
                                            <option key={m} value={m} className="igr:capitalize">
                                                {months(m)}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </Field>
                        )}
                    </div>
                    <div className="igr:space-y-1.5">
                        <FigureStrip label={t('agencyEarnings.form.perMonth')}>
                            <FigureItem label={t('agencyEarnings.form.costs')} value={say.money({ currency: cost.currency, amount: cost.total })} hint={costHint} />
                            <FigureItem
                                label={t('agencyEarnings.form.leaves')}
                                value={left === null ? '—' : formatMoney(left, terms.currency, locale)}
                                hint={left === null && amount !== null ? t('agencyEarnings.form.noRate') : undefined}
                                tone={left !== null && left < 0 ? 'warning' : undefined}
                            />
                        </FigureStrip>
                        {terms.currency !== cost.currency && client.left?.currency === terms.currency ? <FxNote meta={client.left.fx} locale={locale} /> : null}
                    </div>
                    {client.counted ? (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('agencyEarnings.form.counted', { month: say.month(account.month), amount: say.money(client.counted) })}</p>
                    ) : null}
                    {changed && passed !== null && price ? (
                        <Switch
                            checked={thisMonth}
                            onCheckedChange={setThisMonth}
                            label={t('agencyEarnings.form.thisMonth')}
                            description={t('agencyEarnings.form.thisMonthHelp', { date: say.day(passed, account.today), month: say.month(account.month), amount: say.money(client.counted ?? price) })}
                        />
                    ) : null}
                    {client.state === 'priced' ? (
                        <Button type="button" variant="ghost" className="igr:-ml-3.5 igr:text-destructive" onClick={() => setStopping(true)}>
                            {t('agencyEarnings.form.stop')}
                        </Button>
                    ) : null}
                </form>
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
                                onClose();
                            },
                            onError: (error) => toast.error(t('errors.title'), isApiError(error) ? error.message : undefined),
                        })
                    }
                />
            </SheetBody>
            <SheetFooter>
                <Button type="button" variant="ghost" onClick={chain && !last ? onNext : onClose}>
                    {chain && !last ? t('agencyEarnings.form.skip') : t('common.cancel')}
                </Button>
                <Button type="submit" form="client-price" loading={save.isPending}>
                    {chain && !last ? t('agencyEarnings.form.saveNext') : t('agencyEarnings.form.save')}
                </Button>
            </SheetFooter>
        </>
    );
}
