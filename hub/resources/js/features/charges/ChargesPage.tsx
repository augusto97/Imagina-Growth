import { Ban, BellRing, CalendarClock, Check, CreditCard, Download, MessageCircle, Search, Target, Ticket } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { Input, Select } from '@/components/ui/input';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, ErrorState, PageHeader, StaleNotice } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type Charge,
    CHARGE_PERIODS,
    type ChargeFilters,
    chargesExportUrl,
    DEFAULT_PERIOD,
    parsePeriod,
    parseState,
    payable,
    totalText,
    useChargeAction,
    useCharges,
    visibleStates,
} from './charges';
import { conceptOf, linkTone } from '@/features/payments/payments';

/**
 * «Cobros» (0.81.0, modulos.md M11): `cobros?estado=&dias=&q=`. Todos los enlaces de pago que puede ver la persona, los del
 * chat, los de un lead, los de las citas, los del agente con IA y los de otro sistema: cuánto falta por cobrar, qué hay que
 * revisar, quién lo mandó, ir al chat o a la cita, recordarlo y descargar la lista.
 */
export function ChargesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const allowed = useCan('useInbox');
    const canExport = useCan('exportContacts');
    const canSeeConnections = useCan('viewWorkspace');
    const [text, setText] = useState(params.get('q') ?? '');
    const q = useDebounced(text.trim(), 350);
    const filters: ChargeFilters = { state: parseState(params.get('estado')), days: parsePeriod(params.get('dias')), q };
    const list = useCharges(workspace.id, filters, allowed);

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
    const totals = list.data?.pages[0]?.totals;
    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    const never = totals !== undefined && q === '' && Object.values(totals).every((x) => x.count === 0);
    const isTodo = filters.state === 'pending' || filters.state === 'review';

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('chargeList.title')}
                description={t('chargeList.description')}
                actions={
                    canExport && rows.length > 0 ? (
                        <Button asChild variant="outline">
                            <a href={chargesExportUrl(workspace.id, filters)} download onClick={() => toast.success(t('chargeList.exporting'))}>
                                <Download aria-hidden />
                                {t('chargeList.export')}
                            </a>
                        </Button>
                    ) : null
                }
            />
            {showingStale(list) ? <StaleNotice className="igr:rounded-lg" /> : null}
            {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {!blockedByError(list) ? (
                <div className="igr:space-y-3">
                    <div className="igr:flex igr:flex-col igr:gap-2 igr:sm:flex-row">
                        <div className="igr:relative igr:flex-1">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input type="search" className="igr:pl-9" aria-label={t('chargeList.search')} placeholder={t('chargeList.search')} maxLength={120} value={text} onChange={(e) => setText(e.target.value)} />
                        </div>
                        {isTodo ? null : (
                            <Select aria-label={t('chargeList.period')} className="igr:sm:w-48" value={String(filters.days)} onChange={(e) => set({ days: parsePeriod(e.target.value) })}>
                                {CHARGE_PERIODS.map((d) => (
                                    <option key={d} value={d}>
                                        {t(`chargeList.periods.${d}`)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </div>
                    <ChipGroup label={t('chargeList.stateLabel')} scroll>
                        {visibleStates(totals, filters.state).map((s) => (
                            <Chip key={s} pressed={filters.state === s} count={totals ? formatNumber(totals[s].count, workspace.locale) : undefined} onClick={() => set({ state: s })}>
                                {t(`chargeList.states.${s}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                    {totals && filters.state !== 'all' && totals[filters.state].count > 0 ? (
                        <p className="igr:text-support igr:text-muted-foreground" data-testid="charges-total">
                            {t(`chargeList.totals.${filters.state}`)}{' '}
                            <span className="igr:font-semibold igr:text-foreground igr:tabular-nums">{totalText(totals[filters.state], workspace.currency, workspace.locale)}</span>
                        </p>
                    ) : null}
                </div>
            ) : null}
            {list.isPending ? (
                <div className="igr:space-y-3">
                    <Skeleton className="igr:h-28" />
                    <Skeleton className="igr:h-28" />
                </div>
            ) : null}
            {totals && rows.length === 0 ? (
                never ? (
                    <EmptyState
                        icon={CreditCard}
                        title={t('chargeList.never.title')}
                        description={t('chargeList.never.description')}
                        action={
                            workspace.connections?.payments || !canSeeConnections ? undefined : (
                                <Button asChild>
                                    <Link to={`/w/${workspace.id}/conexiones?tarjeta=cobros`}>{t('chargeList.never.connect')}</Link>
                                </Button>
                            )
                        }
                    />
                ) : (
                    <EmptyState size="compact" icon={Check} title={q !== '' ? t('chargeList.noResults') : t(`chargeList.empty.${filters.state}`)} />
                )
            ) : null}
            <ul className="igr:space-y-3" data-testid="charges-list">
                {rows.map((c) => (
                    <li key={c.id}>
                        <ChargeRow charge={c} />
                    </li>
                ))}
            </ul>
            {list.hasNextPage ? (
                <div className="igr:flex igr:justify-center">
                    <Button variant="outline" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                        {t('chargeList.more')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

function ChargeRow({ charge: c }: { charge: Charge }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const base = `/w/${workspace.id}`;
    const money = (v: string) => formatMoney(v, c.currency, workspace.locale);
    const when = (v: string) => formatDateTime(v, workspace.locale);
    const remind = useChargeAction(workspace.id, 'remind');
    const reviewed = useChargeAction(workspace.id, 'reviewed');
    const cancel = useChargeAction(workspace.id, 'cancel');
    const [cancelling, setCancelling] = useState(false);
    const [now] = useState(() => Date.now());
    const canPay = payable(c, now);
    const name = c.contact?.name ?? c.contact?.phone ?? t('chargeList.noContact');
    const author = c.sent_by.kind === 'user' && c.sent_by.name === null ? 'team' : c.sent_by.kind;
    const failed = (e: unknown) => toast.error(errorMessage(e, t));

    return (
        <Card className="igr:space-y-3 igr:p-4" data-testid={`charge-${c.id}`}>
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <p className="igr:truncate igr:font-semibold">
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
                <div className="igr:shrink-0 igr:text-right">
                    <p className="igr:font-semibold igr:tabular-nums">{money(c.status === 'paid' ? (c.paid_amount ?? c.amount) : c.amount)}</p>
                    <Badge variant={linkTone(c.status)}>{c.processing ? t('chargeList.processing') : t(`payments.status.${c.status}`)}</Badge>
                </div>
            </div>
            {c.review === 'short' && c.received_amount !== null ? (
                <Callout tone="warning">{t('chargeList.review.short', { paid: money(c.received_amount), amount: money(c.amount), missing: money(c.missing_amount ?? '0'), provider: c.provider_label })}</Callout>
            ) : null}
            {c.review === 'duplicate' ? (
                <Callout tone="warning">
                    {c.extra_amount
                        ? t(c.manual ? 'chargeList.review.extraHere' : 'chargeList.review.extra', { extra: money(c.extra_amount), provider: c.provider_label })
                        : t('chargeList.review.duplicate', { provider: c.provider_label })}
                </Callout>
            ) : null}
            {c.kind === 'balance' && c.status === 'refunded' ? <p className="igr:text-support igr:text-muted-foreground">{t('chargeList.balanceRefunded')}</p> : null}
            <p className="igr:text-caption igr:text-muted-foreground">
                {[
                    t(c.manual ? `chargeList.recordedBy.${author === 'user' ? 'user' : 'team'}` : c.package && (author === 'booking' || author === 'chat_booking') ? `chargeList.packageBy.${author}` : `chargeList.sentBy.${author}`, { name: c.sent_by.name ?? '', when: c.created_at ? when(c.created_at) : '' }),
                    c.booking ? t('chargeList.booking', { when: when(c.booking.starts_at) }) : null,
                    c.manual ? t(c.payment_method ? 'chargeList.paidHereWith' : 'chargeList.paidHere', { method: c.payment_method ?? '' }) : c.status === 'paid' && c.paid_at ? (c.payment_method ? t('chargeList.paidWith', { when: when(c.paid_at), method: c.payment_method }) : t('chargeList.paid', { when: when(c.paid_at) })) : null,
                    c.status === 'pending' && c.expires_at ? t(canPay ? 'chargeList.until' : 'chargeList.expiredOn', { when: when(c.expires_at) }) : null,
                    c.review === null && c.received_amount !== null ? t('chargeList.received', { amount: money(c.received_amount) }) : null,
                    c.reminded_at ? t('chargeList.reminded', { when: when(c.reminded_at) }) : null,
                ]
                    .filter((x) => x !== null)
                    .join(' · ')}
            </p>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                {c.review !== null ? (
                    <Button size="sm" loading={reviewed.isPending} onClick={() => reviewed.mutate(c.id, { onSuccess: () => toast.success(t('chargeList.reviewedDone')), onError: failed })}>
                        <Check aria-hidden />
                        {t('chargeList.reviewed')}
                    </Button>
                ) : null}
                {canPay && c.remind_blocked === null ? (
                    <Button
                        size="sm"
                        loading={remind.isPending}
                        onClick={() => remind.mutate(c.id, { onSuccess: () => toast.success(t('chargeList.remindDone', { name })), onError: failed })}
                    >
                        <BellRing aria-hidden />
                        {t('chargeList.remind')}
                    </Button>
                ) : null}
                {c.conversation_id ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`${base}/bandeja/${c.conversation_id}`}>
                            <MessageCircle aria-hidden />
                            {t('chargeList.openChat')}
                        </Link>
                    </Button>
                ) : null}
                {c.booking ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`${base}/agenda?fecha=${c.booking.date}${c.booking.appointment_id ? `&cita=${c.booking.appointment_id}` : ''}`}>
                            <CalendarClock aria-hidden />
                            {t('chargeList.openBooking')}
                        </Link>
                    </Button>
                ) : null}
                {c.package ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`${base}/agenda?paquete=${c.package.purchase_id}`}>
                            <Ticket aria-hidden />
                            {t('chargeList.openPackage')}
                        </Link>
                    </Button>
                ) : null}
                {c.lead_id ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`${base}/leads?lead=${c.lead_id}`}>
                            <Target aria-hidden />
                            {t('chargeList.openLead')}
                        </Link>
                    </Button>
                ) : null}
                {canPay && c.url ? <CopyButton value={c.url} size="sm" label={t('payments.charge.copy')} /> : null}
                {c.can_cancel ? (
                    <Button size="sm" variant="ghost" onClick={() => setCancelling(true)}>
                        <Ban aria-hidden />
                        {t('payments.card.cancel')}
                    </Button>
                ) : null}
            </div>
            {canPay && c.remind_blocked !== null && c.remind_blocked !== 'not_pending' ? <p className="igr:text-caption igr:text-muted-foreground">{t(`chargeList.remindBlocked.${c.remind_blocked}`)}</p> : null}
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
                        onSuccess: () => {
                            setCancelling(false);
                            toast.success(t('payments.card.cancelled'));
                        },
                        onError: failed,
                    })
                }
            />
        </Card>
    );
}
