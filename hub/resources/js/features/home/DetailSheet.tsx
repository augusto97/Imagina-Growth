import { ArrowRight, Hand, MessageCircleQuestion } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { websCan } from '@/lib/webs';
import { formatDate, formatDateTime, formatMoney, formatNumber, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { chatLink, useHomeDetail } from './api';
import type { DetailChatRow, DetailMetric, DetailPeriod, DetailRange, DetailSalePart, DetailSaleRow, HomeCan } from './types';

/*
 * «Abrir cada número» (0.15.0, investigación de competencia #2): la hoja lateral con los chats o las ventas que forman
 * una cifra del Inicio (`GET home/detail`, hasta 100 filas, las más recientes primero). Cada chat se abre en la bandeja;
 * cada venta, en el chat que la explica o en el perfil de la persona. Resultados (0.33.0, R6) abre la misma hoja con sus
 * fechas (`period: 'range'`).
 */

function ChatRow({ row, base, canOpen }: { row: DetailChatRow; base: string; canOpen: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const body = (
        <>
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:flex igr:items-center igr:gap-2">
                    <span className="igr:truncate igr:text-support igr:font-medium igr:text-foreground">{row.name}</span>
                    {row.asks ? (
                        <Badge variant="warning" className="igr:shrink-0">
                            <MessageCircleQuestion className="igr:size-3" aria-hidden />
                            {t('home.conv.asks')}
                        </Badge>
                    ) : row.handoff ? (
                        <Badge variant="warning" className="igr:shrink-0">
                            <Hand className="igr:size-3" aria-hidden />
                            {t('home.conv.handoff')}
                        </Badge>
                    ) : null}
                </span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                    {row.channel ? `${t(`home.channels.${row.channel}`, { defaultValue: row.channel })} · ` : null}
                    {row.waiting_since ? t('home.conv.since', { when: formatRelative(row.waiting_since, workspace.locale) }) : formatRelative(row.at, workspace.locale)}
                </span>
            </span>
            {canOpen ? <ArrowRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden /> : null}
        </>
    );
    return (
        <li>
            {canOpen ? (
                <Link
                    to={`${base}/${chatLink(row)}`}
                    className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    {body}
                </Link>
            ) : (
                <div className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3">{body}</div>
            )}
        </li>
    );
}

function SaleRow({ row, base, currency, can }: { row: DetailSaleRow; base: string; currency: string; can: HomeCan }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const to = row.conversation_id && can.open_chats ? `${base}/bandeja/${row.conversation_id}` : row.contact && can.see_names ? `${base}/contactos/${row.contact.id}` : null;
    const body = (
        <>
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:flex igr:items-center igr:gap-2">
                    <span className="igr:truncate igr:text-support igr:font-medium igr:text-foreground">
                        {row.contact?.name ?? (row.kind === 'lead' ? t('home.detail.lead') : row.kind === 'charge' ? t('home.detail.charge') : t('home.detail.order', { number: row.number ?? '' }))}
                    </span>
                    <Badge variant={row.by === 'ai' ? 'brand' : 'secondary'} className="igr:shrink-0">
                        {t(`home.detail.by.${row.by}`, { defaultValue: t('home.detail.by.other') })}
                    </Badge>
                </span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                    {row.kind === 'order' && row.number ? `${t('home.detail.order', { number: row.number })} · ` : null}
                    {formatDateTime(row.at, workspace.locale, workspace.timezone)}
                </span>
            </span>
            <span className="igr:shrink-0 igr:text-support igr:font-semibold igr:text-foreground igr:tabular-nums">{formatMoney(row.amount, currency, workspace.locale)}</span>
        </>
    );
    return (
        <li>
            {to ? (
                <Link
                    to={to}
                    className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    {body}
                </Link>
            ) : (
                <div className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3">{body}</div>
            )}
        </li>
    );
}

/** De qué está hecha la cifra «Ventas» (0.76.0): pedidos, cobros y clientes marcados como ganados, cada uno con su total. */
function SaleParts({ parts, currency }: { parts: DetailSalePart[]; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <dl className="igr:space-y-1.5 igr:border-b igr:bg-muted/40 igr:px-4 igr:py-3">
            {parts.map((p) => (
                <div key={p.kind} className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-support">
                    <dt className="igr:text-muted-foreground">{t(`home.detail.parts.${p.kind}`, { count: p.count, formatted: formatNumber(p.count, workspace.locale) })}</dt>
                    <dd className="igr:font-semibold igr:text-foreground igr:tabular-nums">{formatMoney(p.total, currency, workspace.locale)}</dd>
                </div>
            ))}
        </dl>
    );
}

function fromLabel(from: string | undefined, locale: string): string {
    return from ? formatRelative(from, locale) : '';
}

export function DetailSheet({
    ws,
    base,
    metric,
    period,
    range,
    strategy,
    title,
    can,
    onClose,
}: {
    ws: string;
    base: string;
    metric: DetailMetric | null;
    period: DetailPeriod;
    range?: DetailRange | null;
    /** Con `strategy_sales` (0.34.0, A7): la estrategia y el título con su nombre. */
    strategy?: string | null;
    title?: string;
    can: HomeCan;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const detail = useHomeDetail(ws, metric, period, range, strategy);
    const when =
        period === 'range' && range
            ? t('home.detail.period.range', { from: formatDate(range.from, workspace.locale, 'UTC'), to: formatDate(range.to, workspace.locale, 'UTC') })
            : period === 'night'
              ? t('home.detail.period.night', {
                    from: formatDateTime(detail.data?.from, workspace.locale, workspace.timezone),
                    to: formatDateTime(detail.data?.to, workspace.locale, workspace.timezone),
                })
              : t(`home.detail.period.${period}`, { from: fromLabel(detail.data?.from, workspace.locale) });
    const data = detail.data;
    return (
        <Sheet open={metric !== null} onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <SheetContent side="right" className="igr:w-full igr:sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>{title ?? (metric ? t(`home.detail.title.${metric}`, { context: websCan(workspace, 'orders') ? undefined : 'link' }) : '')}</SheetTitle>
                    <SheetDescription>
                        {when}
                        {data ? ` · ${t('home.detail.count', { count: data.total, total: formatNumber(data.total, workspace.locale) })}` : null}
                    </SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:p-0">
                    {data?.kind === 'sales' && data.parts && data.parts.length > 0 ? <SaleParts parts={data.parts} currency={data.currency} /> : null}
                    {blockedByError(detail) ? (
                        <div className="igr:p-4">
                            <ErrorState error={detail.error} onRetry={() => void detail.refetch()} />
                        </div>
                    ) : !data ? (
                        <div aria-busy className="igr:space-y-3 igr:p-4">
                            {Array.from({ length: 5 }, (_, i) => (
                                <Skeleton key={i} className="igr:h-11" />
                            ))}
                        </div>
                    ) : data.rows.length === 0 ? (
                        <p className="igr:p-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('home.detail.empty')}</p>
                    ) : (
                        <ul className="igr:divide-y">
                            {data.kind === 'conversations'
                                ? data.rows.map((row) => <ChatRow key={row.id} row={row} base={base} canOpen={can.open_chats} />)
                                : data.rows.map((row) => <SaleRow key={row.id} row={row} base={base} currency={data.currency} can={can} />)}
                        </ul>
                    )}
                    {data && data.total > data.rows.length ? (
                        <p className="igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground">{t('home.detail.limited', { count: data.rows.length })}</p>
                    ) : null}
                </SheetBody>
            </SheetContent>
        </Sheet>
    );
}
