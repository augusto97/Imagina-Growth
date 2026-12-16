import { ChevronLeft, ChevronRight, MessageCircle, PenLine, Send, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Textarea } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatMoney, formatNumber, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { LastMessage } from '@/features/today/LastMessage';
import { chatLink } from '@/features/today/logic';
import { ROW_STATES, canSendRow, countByState, maxLength, rowState, useOneByOne, useOneByOneSuggestion, useSendOneByOne, whyKey, type OneByOneItem, type OneByOneLost, type RowState } from './oneByOne';

/**
 * «Escribirles uno por uno» (0.27.0, K4): la lista de una fuente (un grupo o una lista de la tienda de «Hoy») por
 * páginas de 25, con lo último que escribió cada persona, si se le puede escribir ahora y por qué no. El mensaje
 * sugerido se pide solo de la persona que se abre; se edita y se envía a una persona a la vez.
 */
export function OneByOneList({ source, emptyTitle, emptyHelp, emptyExample }: { source: string; emptyTitle?: string; emptyHelp?: string; emptyExample?: OneByOneExample }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [page, setPage] = useState(1);
    const [filter, setFilter] = useState<RowState | 'all'>('all');
    const list = useOneByOne(workspace.id, source, page);

    if (list.isPending) {
        return (
            <div className="igr:space-y-3">
                {[0, 1, 2].map((i) => (
                    <Skeleton key={i} className="igr:h-28 igr:rounded-xl" />
                ))}
            </div>
        );
    }
    if (list.isError) {
        return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    }
    const data = list.data;
    if (data.total === 0) {
        const empty = <EmptyState illustration="customers" title={emptyTitle ?? t('segments.oneByOne.emptyTitle')} description={emptyHelp ?? t('segments.oneByOne.emptyHelp')} />;
        if (!emptyExample) {
            return empty;
        }
        // Vacío, pero con lo que va a aparecer (0.61.0): una persona de ejemplo tal como se verá, marcada «Ejemplo».
        return (
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-2">
                {empty}
                <ExampleCard example={emptyExample} />
            </div>
        );
    }
    const counts = countByState(data.items);
    const shown = filter === 'all' ? data.items : data.items.filter((item) => rowState(item) === filter);
    const go = (next: number) => {
        setPage(next);
        setFilter('all');
    };

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <ChipGroup label={t('segments.oneByOne.filter')} scroll>
                    <Chip pressed={filter === 'all'} onClick={() => setFilter('all')} count={formatNumber(data.items.length, workspace.locale)}>
                        {t('segments.oneByOne.states.all')}
                    </Chip>
                    {ROW_STATES.filter((s) => counts[s] > 0).map((s) => (
                        <Chip key={s} pressed={filter === s} onClick={() => setFilter(s)} count={formatNumber(counts[s], workspace.locale)}>
                            {t(`segments.oneByOne.states.${s}`)}
                        </Chip>
                    ))}
                </ChipGroup>
                <p className="igr:text-support igr:text-muted-foreground">
                    {t('segments.oneByOne.range', {
                        from: formatNumber((data.page - 1) * data.per_page + 1, workspace.locale),
                        to: formatNumber(Math.min(data.page * data.per_page, data.total), workspace.locale),
                        total: formatNumber(data.total, workspace.locale),
                    })}
                </p>
            </div>

            <div className="igr:space-y-3">
                {shown.map((item) => (
                    <PersonCard key={item.contact.id} item={item} source={source} />
                ))}
                {shown.length === 0 ? <p className="igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('segments.oneByOne.noneInFilter')}</p> : null}
            </div>

            {data.pages > 1 ? (
                <nav className="igr:flex igr:items-center igr:justify-between igr:gap-2" aria-label={t('segments.oneByOne.pages')}>
                    <Button variant="outline" size="sm" disabled={data.page <= 1 || list.isFetching} onClick={() => go(data.page - 1)}>
                        <ChevronLeft aria-hidden />
                        {t('segments.oneByOne.previous')}
                    </Button>
                    <span className="igr:text-support igr:text-muted-foreground">{t('segments.oneByOne.pageOf', { page: data.page, pages: data.pages })}</span>
                    <Button variant="outline" size="sm" disabled={data.page >= data.pages || list.isFetching} onClick={() => go(data.page + 1)}>
                        {t('segments.oneByOne.next')}
                        <ChevronRight aria-hidden />
                    </Button>
                </nav>
            ) : null}
        </div>
    );
}

/** Una persona de ejemplo para el estado vacío: los textos ya traducidos. */
export interface OneByOneExample {
    name: string;
    facts: string;
    badge?: string;
    message: string;
}

/** Cómo se verá una persona en la lista, con datos de ejemplo y sin acciones reales (marcada «Ejemplo»). */
function ExampleCard({ example }: { example: OneByOneExample }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('segments.oneByOne.example.title')}</p>
            <Card className="igr:p-4" aria-label={t('segments.oneByOne.example.label')}>
                <div className="igr:flex igr:items-start igr:gap-3">
                    <Avatar name={example.name} seed="ejemplo" />
                    <div className="igr:min-w-0 igr:flex-1 igr:space-y-3">
                        <div>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                                <span className="igr:font-semibold">{example.name}</span>
                                <Badge variant="success">{t('segments.oneByOne.states.ready')}</Badge>
                                {example.badge ? <Badge variant="warning">{example.badge}</Badge> : null}
                                <Badge variant="outline" className="igr:ml-auto">
                                    {t('segments.oneByOne.example.badge')}
                                </Badge>
                            </div>
                            <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{example.facts}</p>
                        </div>
                        <div className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/50 igr:p-2.5">
                            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                                <Sparkles className="igr:size-3" aria-hidden />
                                {t('segments.oneByOne.example.suggested')}
                            </p>
                            <p className="igr:rounded-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:text-support">{example.message}</p>
                        </div>
                        <div className="igr:flex igr:flex-wrap igr:gap-2" aria-hidden>
                            <Button size="sm" disabled tabIndex={-1}>
                                <Send />
                                {t('segments.oneByOne.example.send')}
                            </Button>
                            <Button size="sm" variant="outline" disabled tabIndex={-1}>
                                <MessageCircle />
                                {t('segments.oneByOne.example.chat')}
                            </Button>
                        </div>
                    </div>
                </div>
            </Card>
        </div>
    );
}

const STATE_TONE: Record<RowState, 'success' | 'warning' | 'outline' | 'info'> = { ready: 'success', later: 'warning', blocked: 'outline', sent: 'info' };

function PersonCard({ item, source }: { item: OneByOneItem; source: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [composer, setComposer] = useState<'closed' | 'suggest' | 'own'>('closed');
    const [draft, setDraft] = useState<string | null>(null);
    const [clientId] = useState(() => crypto.randomUUID());
    const suggestion = useOneByOneSuggestion(workspace.id, source, item.contact.id, composer === 'suggest');
    const send = useSendOneByOne(workspace.id, source);
    const state = rowState(item);
    const why = whyKey(item);
    const mode = suggestion.data?.reach.mode ?? item.reach.mode;
    const channel = suggestion.data?.reach.channel ?? item.reach.channel;
    const text = draft ?? (composer === 'suggest' ? (suggestion.data?.text ?? '') : '');
    const name = item.contact.name ?? t('segments.oneByOne.noName');
    const messageId = `one-by-one-${item.contact.id}`;
    const channelName = t(`segments.oneByOne.channels.${channel ?? 'none'}`, { defaultValue: channel ?? '' });

    return (
        <Card className="igr:p-4">
            <div className="igr:flex igr:items-start igr:gap-3">
                <Avatar name={name} seed={item.contact.id} className="igr:max-sm:hidden" />
                <div className="igr:min-w-0 igr:flex-1 igr:space-y-3">
                    <div>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                            <span className="igr:font-semibold">{name}</span>
                            <Badge variant={STATE_TONE[state]}>{t(`segments.oneByOne.states.${state}`)}</Badge>
                            {item.facts.rfm_segment ? <Badge variant="outline">{t(`contacts.rfm.${item.facts.rfm_segment}`, { defaultValue: item.facts.rfm_segment })}</Badge> : null}
                            {item.facts.churn_band === 'high' ? <Badge variant="warning">{t('segments.oneByOne.facts.churnHigh')}</Badge> : null}
                        </div>
                        {item.lost ? <LostLine lost={item.lost} /> : <Facts item={item} />}
                        <p className={cn('igr:mt-1.5 igr:text-support', why ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                            {state === 'sent'
                                ? t('segments.oneByOne.sentAt', { when: formatRelative(item.sent?.at ?? null, workspace.locale), channel: t(`segments.oneByOne.channels.${item.sent?.channel ?? 'none'}`, { defaultValue: '' }) })
                                : why
                                  ? `${t(why)}${item.policy.until && state === 'later' ? ` ${t('segments.oneByOne.until', { when: formatDateTime(item.policy.until, workspace.locale, workspace.timezone) })}` : ''}`
                                  : t(`segments.oneByOne.route.${item.reach.mode}`, { channel: channelName })}
                        </p>
                        <LastMessage message={item.last_message} />
                    </div>

                    {composer !== 'closed' ? (
                        composer === 'suggest' && suggestion.isPending ? (
                            <Skeleton className="igr:h-24 igr:rounded-lg" />
                        ) : (
                            <div className="igr:space-y-2 igr:rounded-lg igr:bg-muted/50 igr:p-3">
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                    <label htmlFor={messageId} className="igr:text-caption igr:font-medium igr:text-muted-foreground">
                                        {t('segments.oneByOne.message', { name })}
                                    </label>
                                    {composer === 'suggest' && suggestion.data?.text ? (
                                        <Badge variant={suggestion.data.source === 'ai' && draft === null ? 'brand' : 'outline'}>
                                            {suggestion.data.source === 'ai' && draft === null ? <Sparkles className="igr:size-3" aria-hidden /> : null}
                                            {t(draft !== null ? 'segments.oneByOne.edited' : suggestion.data.source === 'ai' ? 'segments.oneByOne.byAi' : 'segments.oneByOne.noAi')}
                                        </Badge>
                                    ) : null}
                                </div>
                                <Textarea id={messageId} rows={3} maxLength={maxLength(mode)} value={text} onChange={(e) => setDraft(e.target.value)} className="igr:bg-card" />
                                <p className={cn('igr:text-caption', suggestion.isError ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                                    {suggestion.isError ? errorMessage(suggestion.error, t) : mode === 'template' ? t('segments.oneByOne.templateHint') : t('segments.oneByOne.reviewHint')}
                                </p>
                            </div>
                        )
                    ) : null}

                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        {composer === 'closed' && state !== 'sent' && item.reach.mode !== 'none' ? (
                            <>
                                <Button size="sm" variant={state === 'ready' ? 'default' : 'outline'} onClick={() => setComposer('suggest')}>
                                    <Sparkles aria-hidden />
                                    {t('segments.oneByOne.suggest')}
                                </Button>
                                <Button size="sm" variant="outline" onClick={() => setComposer('own')}>
                                    <PenLine aria-hidden />
                                    {t('segments.oneByOne.write')}
                                </Button>
                            </>
                        ) : null}
                        {composer !== 'closed' ? (
                            <Button
                                className="igr:max-sm:w-full"
                                disabled={!canSendRow(item, text, mode) || send.isPending}
                                loading={send.isPending}
                                onClick={() =>
                                    send.mutate(
                                        { contact: item.contact.id, text, client_id: clientId },
                                        {
                                            onSuccess: (r) => {
                                                toast.success(t(r.status === 'duplicate' ? 'segments.oneByOne.sentAlready' : 'segments.oneByOne.sent', { name, channel: channelName }));
                                                setComposer('closed');
                                                setDraft(null);
                                            },
                                            onError: (e) => toast.error(errorMessage(e, t)),
                                        },
                                    )
                                }
                            >
                                <Send aria-hidden />
                                {channel ? t('segments.oneByOne.sendBy', { channel: channelName }) : t('segments.oneByOne.send')}
                            </Button>
                        ) : null}
                        <Button asChild size="sm" variant="ghost">
                            <Link to={chatLink(workspace.id, item.contact.id)}>
                                <MessageCircle aria-hidden />
                                {t('segments.oneByOne.openChat')}
                            </Link>
                        </Button>
                    </div>
                </div>
            </div>
        </Card>
    );
}

/** Lo que se quedó (0.50.0): la causa, el valor (y si es estimado), el pedido sin pagar y cuándo pasó. */
function LostLine({ lost }: { lost: OneByOneLost }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const parts = [t(`segments.oneByOne.lost.causes.${lost.cause}`)];
    if (lost.value !== null) {
        const value = formatMoney(lost.value, workspace.currency, workspace.locale);
        parts.push(lost.value_source === 'average' ? t('segments.oneByOne.lost.estimated', { value }) : t(`segments.oneByOne.lost.value.${lost.value_source ?? 'order'}`, { value }));
    }
    if (lost.order_number) {
        parts.push(t(lost.pay_url ? 'segments.oneByOne.lost.orderWithLink' : 'segments.oneByOne.lost.order', { number: lost.order_number }));
    }
    parts.push(formatRelative(lost.signal_at, workspace.locale));
    return <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground" data-testid="lost-line">{parts.join(' · ')}</p>;
}

/** Lo que ayuda a escribirle: compras, la última y la próxima que se esperaba. */
function Facts({ item }: { item: OneByOneItem }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const parts: string[] = [];
    if (item.facts.orders_count > 0) {
        parts.push(t('segments.oneByOne.facts.orders', { count: item.facts.orders_count }));
    }
    if (item.facts.last_order_at) {
        parts.push(t('segments.oneByOne.facts.lastOrder', { when: formatRelative(item.facts.last_order_at, workspace.locale) }));
    }
    if (item.facts.expected_next_order_at) {
        parts.push(t('segments.oneByOne.facts.nextOrder', { date: formatDate(item.facts.expected_next_order_at, workspace.locale, workspace.timezone) }));
    }
    if (parts.length === 0) return null;
    return <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{parts.join(' · ')}</p>;
}
