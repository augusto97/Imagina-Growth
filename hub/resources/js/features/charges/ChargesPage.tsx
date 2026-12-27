import { Ban, BellRing, CalendarClock, Check, Copy, CreditCard, Download, FileText, type LucideIcon, MessageCircle, Plus, Search, Share2, Target, Ticket, TriangleAlert, Undo2 } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { copyText } from '@/components/ui/copy-field';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input, Select } from '@/components/ui/input';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { BankWaiting } from '@/features/bank-notices/BankHint';
import { errorMessage } from '@/features/contacts/errors';
import { NewChargeDialog } from '@/features/payments/NewChargeDialog';
import { conceptOf, linkTone, paidInAll } from '@/features/payments/payments';
import { share, useShareText } from '@/features/payments/ShareLink';
import { UndoRecordedDialog } from '@/features/payments/UndoRecordedDialog';
import { useSaveToSheet } from '@/features/sheets/useSaveToSheet';
import { useDebounced } from '@/hooks/useDebounced';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useNow } from '@/hooks/useNow';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type Charge,
    CHARGE_PERIODS,
    type ChargeFilters,
    type ChargeState,
    chargesExportUrl,
    chargeStage,
    chargeWhen,
    DEFAULT_PERIOD,
    parsePeriod,
    parseState,
    payable,
    TODO_STATES,
    totalText,
    useChargeAction,
    useCharges,
    visibleStates,
} from './charges';

/**
 * «Cobros» (0.81.0, modulos.md M11): `cobros?estado=&dias=&q=`. Todos los enlaces de pago que puede ver la persona, los del
 * chat, los de un lead, los de las citas, los del agente con IA y los de otro sistema: cuánto falta por cobrar, qué hay que
 * revisar o devolver, quién lo mandó, ir al chat o a la cita, recordarlo y descargar la lista. «Nuevo cobro» (0.84.0) le cobra a
 * cualquiera sin pasar antes por su chat.
 */
export function ChargesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const allowed = useCan('useInbox');
    const canExport = useCan('exportContacts');
    const canSeeConnections = useCan('viewWorkspace');
    const phone = useMedia(PHONE_QUERY);
    const [creating, setCreating] = useState(false);
    const [text, setText] = useState(params.get('q') ?? '');
    const q = useDebounced(text.trim(), 350);
    const filters: ChargeFilters = { state: parseState(params.get('estado')), days: parsePeriod(params.get('dias')), q };
    const list = useCharges(workspace.id, filters, allowed);
    // 0.90.0: solo quien administra el negocio.
    const sheet = useSaveToSheet({ subject: 'charges' }, 'md');

    const set = (next: Partial<ChargeFilters>) => {
        const merged = { ...filters, ...next };
        const p = new URLSearchParams(params);
        if (merged.state !== 'pending') p.set('estado', merged.state);
        else p.delete('estado');
        if (merged.days !== DEFAULT_PERIOD) p.set('dias', String(merged.days));
        else p.delete('dias');
        setParams(p, { replace: true });
    };
    // Lo buscado queda en la dirección: volver del chat deja la lista como estaba.
    useEffect(() => {
        if ((params.get('q') ?? '') === q) return;
        const p = new URLSearchParams(params);
        if (q !== '') p.set('q', q);
        else p.delete('q');
        setParams(p, { replace: true });
    }, [q, params, setParams]);

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                <PageHeader title={t('chargeList.title')} description={t('chargeList.description')} />
                <LockedState title={t('chargeList.forbiddenTitle')} description={t('chargeList.forbidden')} />
            </div>
        );
    }
    const first = list.data?.pages[0];
    const totals = first?.totals;
    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    // Nunca ha cobrado, en ninguna fecha: ahí no hay nada que buscar ni que filtrar.
    const never = first !== undefined && q === '' && !(first.any ?? Object.values(first.totals).some((x) => x.count > 0));
    const total = totals && filters.state !== 'all' && totals[filters.state].count > 0 ? totalText(totals[filters.state], workspace.currency, workspace.locale) : null;
    const download = (
        <a href={chargesExportUrl(workspace.id, filters)} download onClick={() => toast.success(t('chargeList.exporting'))}>
            <Download aria-hidden />
            {t('chargeList.export')}
        </a>
    );
    // Cobrar, si ya hay con qué; si no, conectarlo.
    const start = (variant: 'default' | 'outline') =>
        workspace.connections?.payments ? (
            <Button onClick={() => setCreating(true)}>
                <Plus aria-hidden />
                {t('payments.charge.new')}
            </Button>
        ) : canSeeConnections ? (
            <Button asChild variant={variant}>
                <Link to={`/w/${workspace.id}/conexiones?tarjeta=cobros`}>{t('chargeList.never.connect')}</Link>
            </Button>
        ) : null;

    return (
        <div>
            <PageHeader
                title={t('chargeList.title')}
                description={t('chargeList.description')}
                actions={
                    first !== undefined && !never ? (
                        <>
                            {canExport && rows.length > 0 && !phone ? (
                                <Button asChild variant="outline">
                                    {download}
                                </Button>
                            ) : null}
                            {phone ? null : sheet.button}
                            {start('outline')}
                            {phone && ((canExport && rows.length > 0) || sheet.item) ? (
                                <MoreMenu label={t('chargeList.actions')}>
                                    {canExport && rows.length > 0 ? <DropdownMenuItem asChild>{download}</DropdownMenuItem> : null}
                                    {sheet.item}
                                </MoreMenu>
                            ) : null}
                        </>
                    ) : null
                }
            />
            {sheet.dialog}
            <BankWaiting />
            <StaleLine query={list} />
            {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {!blockedByError(list) && !never ? (
                <div className="igr:mb-3 igr:space-y-3">
                    <ChipGroup label={t('chargeList.stateLabel')} scroll>
                        {visibleStates(totals, filters.state).map((s) => (
                            <Chip key={s} pressed={filters.state === s} count={totals ? formatNumber(totals[s].count, workspace.locale) : undefined} onClick={() => set({ state: s })}>
                                {t(`chargeList.states.${s}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-2">
                        <div className="igr:relative igr:basis-full igr:sm:order-2 igr:sm:basis-72">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input type="search" className="igr:pl-9" aria-label={t('chargeList.search')} placeholder={t('chargeList.searchShort')} maxLength={120} value={text} onChange={(e) => setText(e.target.value)} />
                        </div>
                        <p className="igr:min-w-0 igr:flex-1 igr:text-support igr:text-muted-foreground igr:sm:order-1" data-testid="charges-total">
                            {total !== null ? (
                                <>
                                    {t(`chargeList.totals.${filters.state}`)} <span className="igr:font-semibold igr:text-foreground igr:tabular-nums">{total}</span>
                                </>
                            ) : null}
                        </p>
                        {TODO_STATES.includes(filters.state) ? null : (
                            <Select aria-label={t('chargeList.period')} className="igr:w-auto igr:sm:order-3" value={String(filters.days)} onChange={(e) => set({ days: parsePeriod(e.target.value) })}>
                                {CHARGE_PERIODS.map((d) => (
                                    <option key={d} value={d}>
                                        {t(`chargeList.periods.${d}`)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </div>
                </div>
            ) : null}
            {list.isPending ? (
                <Card className="igr:divide-y">
                    {[0, 1, 2].map((i) => (
                        <div key={i} className="igr:space-y-2 igr:px-4 igr:py-3.5 igr:sm:px-5">
                            <Skeleton className="igr:h-4 igr:w-40" />
                            <Skeleton className="igr:h-4 igr:w-64 igr:max-w-full" />
                        </div>
                    ))}
                </Card>
            ) : null}
            {first !== undefined && rows.length === 0 ? (
                never ? (
                    <EmptyState icon={CreditCard} title={t('chargeList.never.title')} description={t(workspace.connections?.payments ? 'chargeList.never.description' : 'chargeList.never.descriptionOff')} action={start('default')} secondary={
                            <Button asChild variant="ghost">
                                <Link to={`/w/${workspace.id}/cobros/banco`}>{t('bankNotices.charges.ask')}</Link>
                            </Button>
                        } />
                ) : (
                    <EmptyState size="compact" icon={Check} title={q !== '' ? t('chargeList.noResults') : t(`chargeList.empty.${filters.state}`)} />
                )
            ) : null}
            {rows.length > 0 ? (
                <Card className="igr:overflow-hidden">
                    <ul className="igr:divide-y" data-testid="charges-list">
                        {rows.map((c) => (
                            <ChargeRow key={c.id} charge={c} filter={filters.state} />
                        ))}
                    </ul>
                </Card>
            ) : null}
            {list.hasNextPage ? (
                <div className="igr:mt-3 igr:flex igr:justify-center">
                    <Button variant="ghost" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                        {t('chargeList.more')}
                    </Button>
                </div>
            ) : null}
            {creating ? <NewChargeDialog onClose={() => setCreating(false)} /> : null}
        </div>
    );
}

interface RowAction {
    key: string;
    icon: LucideIcon;
    label: string;
    /** Va a otra pantalla. */
    to?: string;
    run?: () => void;
    busy?: boolean;
    /** Es lo que hay que hacer con este cobro. */
    main?: boolean;
}

function ChargeRow({ charge: c, filter }: { charge: Charge; filter: ChargeState }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const base = `/w/${workspace.id}`;
    const money = (v: string) => formatMoney(v, c.currency, workspace.locale);
    const now = useNow();
    const when = (v: string) => chargeWhen(v, workspace.locale, workspace.timezone, now);
    const remind = useChargeAction(workspace.id, 'remind');
    const reviewed = useChargeAction(workspace.id, 'reviewed');
    const cancel = useChargeAction(workspace.id, 'cancel');
    const [cancelling, setCancelling] = useState(false);
    const [undoing, setUndoing] = useState(false);
    const shareText = useShareText();
    const canPay = payable(c, now.getTime());
    const name = c.contact?.name ?? c.contact?.phone ?? t('chargeList.noContact');
    const author = c.sent_by.kind === 'user' && c.sent_by.name === null ? 'team' : c.sent_by.kind;
    const failed = (e: unknown) => toast.error(errorMessage(e, t));
    const stage = chargeStage(c);
    const link = canPay ? c.url : null;
    // Lo que queda cobrado y, si se canceló su cita, lo que hay que devolver: al cancelarla se pudo acordar solo una parte (0.85.0).
    const paid = c.paid_amount ?? c.amount;
    const back = c.refund_amount ?? paid;
    const partBack = Number(back) < Number(paid);
    const someBack = Number(c.refunded_amount ?? 0) > 0;
    const quote = c.quote ? t('chargeList.quote', { number: c.quote.number }) : null;

    // De lo que hay que hacer a lo de a veces: las dos primeras quedan a la vista y las demás van en «…».
    const all: (RowAction | null)[] = [
        // Sin un chat por dónde mandarlo, se comparte.
        link !== null && c.remind_blocked === 'no_chat' ? { key: 'share', icon: Share2, label: t('common.share'), main: true, run: () => share(shareText(c), link) } : null,
        c.review !== null ? { key: 'reviewed', icon: Check, label: t('chargeList.reviewed'), main: true, busy: reviewed.isPending, run: () => reviewed.mutate(c.id, { onSuccess: () => toast.success(t('chargeList.reviewedDone')), onError: failed }) } : null,
        canPay && c.remind_blocked === null ? { key: 'remind', icon: BellRing, label: t('chargeList.remind'), main: true, busy: remind.isPending, run: () => remind.mutate(c.id, { onSuccess: () => toast.success(t('chargeList.remindDone', { name })), onError: failed }) } : null,
        c.conversation_id ? { key: 'chat', icon: MessageCircle, label: t('chargeList.openChat'), to: `${base}/bandeja/${c.conversation_id}` } : null,
        c.booking ? { key: 'booking', icon: CalendarClock, label: t('chargeList.openBooking'), main: c.refund_due, to: `${base}/agenda?fecha=${c.booking.date}${c.booking.appointment_id ? `&cita=${c.booking.appointment_id}` : ''}` } : null,
        c.package ? { key: 'package', icon: Ticket, label: t('chargeList.openPackage'), to: `${base}/agenda?paquete=${c.package.purchase_id}` } : null,
        c.quote ? { key: 'quote', icon: FileText, label: t('chargeList.openQuote'), to: `${base}/${c.quote.path}` } : null,
        c.lead_id ? { key: 'lead', icon: Target, label: t('chargeList.openLead'), to: `${base}/leads?lead=${c.lead_id}` } : null,
        link !== null ? { key: 'copy', icon: Copy, label: t('payments.charge.copy'), run: () => void copyText(link).then((ok) => (ok ? toast.success(t('ui.copy.copied')) : undefined)) } : null,
        c.can_cancel ? { key: 'cancel', icon: Ban, label: t('payments.card.cancel'), run: () => setCancelling(true) } : null,
        // Un pago que se anotó en un lead (0.85.0).
        c.can_undo ? { key: 'undo', icon: Undo2, label: t('payments.undo.open'), run: () => setUndoing(true) } : null,
    ];
    const actions = all.filter((a) => a !== null).sort((a, b) => Number(b.main ?? false) - Number(a.main ?? false));
    const [shown, rest] = [actions.slice(0, 2), actions.slice(2)];

    return (
        <li
            data-testid={`charge-${c.id}`}
            className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-start igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3.5 igr:sm:px-5 igr:lg:grid-cols-[minmax(0,1fr)_8rem_19rem] igr:lg:gap-y-1"
        >
            <div className="igr:min-w-0">
                <p className="igr:truncate igr:text-body igr:font-medium">
                    {c.contact?.can_open ? (
                        <Link className="igr:hover:underline" to={`${base}/contactos/${c.contact.id}`}>
                            {name}
                        </Link>
                    ) : (
                        name
                    )}
                </p>
                <p className="igr:text-support igr:break-words igr:text-muted-foreground">
                    {c.kind !== 'payment' ? `${t(`payments.kinds.${c.kind}`)} · ` : ''}
                    {c.package ? t('chargeList.package', { name: c.concept.replace(/^Paquete: /, '') }) : conceptOf(c.kind, c.concept)}
                </p>
            </div>
            <div className="igr:space-y-0.5 igr:text-right igr:lg:row-span-2 igr:lg:self-center">
                <p className="igr:text-body igr:font-semibold igr:tabular-nums">{money(c.status !== 'paid' ? c.amount : filter === 'refund_due' ? back : paid)}</p>
                {/* El filtro ya dice en qué van: aquí solo lo que es distinto. */}
                {stage !== filter ? <Badge variant={stage === 'review' || stage === 'refund_due' ? 'warning' : c.processing ? 'info' : linkTone(c.status)}>{t(stage === 'processing' ? 'chargeList.processing' : `chargeList.stage.${stage}`)}</Badge> : null}
            </div>
            <div className="igr:col-span-2 igr:space-y-1 igr:lg:col-span-1">
                {c.review === 'short' && c.received_amount !== null ? (
                    <Attention>{t('chargeList.review.short', { paid: money(c.received_amount), amount: money(c.amount), missing: money(c.missing_amount ?? '0'), provider: c.provider_label })}</Attention>
                ) : null}
                {c.review === 'duplicate' ? (
                    <Attention>
                        {c.extra_amount
                            ? t(c.manual ? 'chargeList.review.extraHere' : 'chargeList.review.extra', { extra: money(c.extra_amount), provider: c.provider_label })
                            : t('chargeList.review.duplicate', { provider: c.provider_label })}
                    </Attention>
                ) : null}
                {c.refund_due ? (
                    <Attention>
                        {t(`chargeList.refundDue.${someBack && !partBack ? 'rest' : c.manual ? 'here' : c.payment_id ? 'numbered' : 'gateway'}`, {
                            amount: partBack ? t(someBack ? 'chargeList.refundDue.more' : 'chargeList.refundDue.of', { amount: money(back), total: money(paid) }) : money(paid),
                            provider: c.provider_label,
                            number: c.payment_id ?? '',
                        })}
                    </Attention>
                ) : null}
                {c.status === 'paid' && someBack ? (
                    <p className="igr:text-support">{t('chargeList.refundedPart', { amount: money(c.refunded_amount ?? '0'), total: money(paidInAll(c.paid_amount, c.refunded_amount)) })}</p>
                ) : null}
                {c.kind === 'balance' && c.status === 'refunded' ? <p className="igr:text-support igr:text-muted-foreground">{t('chargeList.balanceRefunded')}</p> : null}
                <p className="igr:text-caption igr:text-muted-foreground">
                    {[
                        t(c.manual ? `chargeList.recordedBy.${author === 'user' ? 'user' : 'team'}` : c.package && (author === 'booking' || author === 'chat_booking') ? `chargeList.packageBy.${author}` : `chargeList.sentBy.${author}`, { name: c.sent_by.name ?? '', when: c.created_at ? when(c.created_at) : '' }),
                        c.booking ? t('chargeList.booking', { when: when(c.booking.starts_at) }) : null,
                        // Sin un nombre propio, el concepto ya dice el número.
                        quote !== null && !c.concept.endsWith(quote) ? quote : null,
                        c.manual ? t(c.payment_method ? 'chargeList.paidHereWith' : 'chargeList.paidHere', { method: c.payment_method ?? '' }) : c.status === 'paid' && c.paid_at ? (c.payment_method ? t('chargeList.paidWith', { when: when(c.paid_at), method: c.payment_method }) : t('chargeList.paid', { when: when(c.paid_at) })) : null,
                        c.status === 'pending' && c.expires_at ? t(canPay ? 'chargeList.until' : 'chargeList.expiredOn', { when: when(c.expires_at) }) : null,
                        c.review === null && c.received_amount !== null ? t('chargeList.received', { amount: money(c.received_amount) }) : null,
                        c.reminded_at ? t('chargeList.reminded', { when: when(c.reminded_at) }) : null,
                    ]
                        .filter((x) => x !== null)
                        .join(' · ')}
                </p>
                {c.note ? <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{t('payments.record.noted', { note: c.note })}</p> : null}
                {canPay && c.remind_blocked !== null && c.remind_blocked !== 'not_pending' ? <p className="igr:text-caption igr:text-muted-foreground">{t(`chargeList.remindBlocked.${c.remind_blocked}`)}</p> : null}
            </div>
            {actions.length > 0 ? (
                <div className="igr:col-span-2 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:lg:col-span-1 igr:lg:col-start-3 igr:lg:row-span-2 igr:lg:row-start-1 igr:lg:justify-end igr:lg:self-center">
                    {shown.map((a) => (
                        <ActionButton key={a.key} action={a} />
                    ))}
                    {rest.length > 0 ? (
                        <MoreMenu label={t('chargeList.actions')} size="sm" className="igr:border-transparent igr:bg-transparent igr:shadow-none">
                            {rest.map((a) => (
                                <DropdownMenuItem key={a.key} asChild={a.to !== undefined} onSelect={a.run}>
                                    {a.to !== undefined ? (
                                        <Link to={a.to}>
                                            <a.icon aria-hidden />
                                            {a.label}
                                        </Link>
                                    ) : (
                                        <>
                                            <a.icon aria-hidden />
                                            {a.label}
                                        </>
                                    )}
                                </DropdownMenuItem>
                            ))}
                        </MoreMenu>
                    ) : null}
                </div>
            ) : null}
            {c.can_undo ? <UndoRecordedDialog open={undoing} link={c} onClose={() => setUndoing(false)} /> : null}
            <ConfirmDialog
                open={cancelling}
                onOpenChange={setCancelling}
                title={t('chargeList.cancelTitle')}
                description={t(c.booking ? 'chargeList.cancelBooking' : 'chargeList.cancelBody', { concept: c.concept, name })}
                confirmLabel={t('payments.card.cancel')}
                tone="danger"
                loading={cancel.isPending}
                onConfirm={() =>
                    cancel.mutate(c.id, {
                        onSuccess: (r) => {
                            setCancelling(false);
                            // Si lo pagan mientras tanto, gana el pago: no se dice «anulado».
                            if (r.link?.status === 'paid') toast.info(t('payments.card.paidMeanwhile'));
                            else toast.success(t('payments.card.cancelled'));
                        },
                        onError: failed,
                    })
                }
            />
        </li>
    );
}

function ActionButton({ action: a }: { action: RowAction }) {
    const variant = a.main ? 'soft' : 'ghost';
    return a.to !== undefined ? (
        <Button asChild size="sm" variant={variant}>
            <Link to={a.to}>
                <a.icon aria-hidden />
                {a.label}
            </Link>
        </Button>
    ) : (
        <Button size="sm" variant={variant} loading={a.busy} onClick={a.run}>
            <a.icon aria-hidden />
            {a.label}
        </Button>
    );
}

/** Lo que hay que hacer con un cobro: una línea con su signo, sin caja, porque puede repetirse en varias filas. */
function Attention({ children }: { children: ReactNode }) {
    return (
        <p className="igr:flex igr:max-w-prose igr:gap-2 igr:text-support">
            <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:min-w-0">{children}</span>
        </p>
    );
}
