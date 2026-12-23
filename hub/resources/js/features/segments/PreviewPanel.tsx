import { Clock, Mail, MessageCircle, TriangleAlert, UserMinus, Users } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TOUCH_LINE } from '@/components/ui/touch';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatRelative } from '@/lib/format';
import type { Preview, SegmentContact } from './types';

/** Conteo en vivo, alcance por canal, valor y muestra de 20 contactos. */
export function PreviewPanel({
    data,
    error,
    loading,
    stale,
    empty,
    emptyContent,
    commerce = true,
}: {
    data: Preview | undefined;
    error: unknown;
    loading: boolean;
    stale: boolean;
    empty: boolean;
    /** Lo que va en lugar del aviso cuando todavía no hay condiciones (las ideas para empezar, 0.61.0). */
    emptyContent?: ReactNode;
    /** Con tienda: valor histórico y futuro; sin ella, solo el alcance por canal. */
    commerce?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();

    if (empty && emptyContent) {
        return emptyContent;
    }
    if (empty) {
        return (
            <Card>
                <CardContent className="igr:py-8 igr:text-center igr:text-support igr:text-muted-foreground">
                    <Users className="igr:mx-auto igr:mb-2 igr:size-5" />
                    {t('segments.preview.empty')}
                </CardContent>
            </Card>
        );
    }

    const timeout = isApiError(error, 'segment_timeout');
    const invalid = isApiError(error, 'validation');

    return (
        <Card aria-live="polite" aria-busy={loading || stale}>
            <CardHeader className="igr:flex-row igr:items-start igr:justify-between">
                <div>
                    <CardTitle>{t('segments.preview.title')}</CardTitle>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('segments.preview.subtitle')}</p>
                </div>
                {data ? (
                    <span className="igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                        <Clock className="igr:size-3" />
                        {t('segments.preview.took', { ms: formatNumber(data.took_ms, workspace.locale) })}
                    </span>
                ) : null}
            </CardHeader>
            <CardContent className="igr:space-y-4">
                {timeout || (error && !invalid) ? (
                    <div role="alert" className="igr:flex igr:items-start igr:gap-2 igr:rounded-md igr:bg-warning-soft igr:p-3 igr:text-support">
                        <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" />
                        <span>{timeout ? t('segments.preview.timeout') : isApiError(error) && error.message !== '' ? error.message : t('errors.generic')}</span>
                    </div>
                ) : null}
                {invalid && isApiError(error) ? (
                    <div role="alert" className="igr:rounded-md igr:bg-destructive-soft igr:p-3 igr:text-support igr:text-destructive">
                        <p className="igr:font-medium">{t('segments.preview.invalid')}</p>
                        <ul className="igr:mt-1 igr:list-disc igr:pl-4 igr:text-caption">
                            {[...new Set(Object.values(error.fieldErrors))].map((m) => (
                                <li key={m}>{m}</li>
                            ))}
                        </ul>
                    </div>
                ) : null}

                {data === undefined && loading ? (
                    <div className="igr:space-y-2">
                        <Skeleton className="igr:h-10 igr:w-32" />
                        <Skeleton className="igr:h-4 igr:w-48" />
                        <Skeleton className="igr:h-40" />
                    </div>
                ) : null}

                {data ? (
                    <div className={cn('igr:space-y-4 igr:transition-opacity', (loading || stale) && 'igr:opacity-60')}>
                        <div>
                            <p className="igr:text-figure igr:font-semibold igr:tabular-nums igr:tracking-tight">{formatNumber(data.count, workspace.locale)}</p>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('segments.preview.contacts', { count: data.count })}</p>
                        </div>
                        <div className="igr:grid igr:grid-cols-2 igr:gap-2 igr:text-support">
                            <Stat icon={MessageCircle} label={t('segments.preview.whatsapp')} value={formatNumber(data.channels.whatsapp, workspace.locale)} />
                            <Stat icon={Mail} label={t('segments.preview.email')} value={formatNumber(data.channels.email, workspace.locale)} />
                            {commerce ? <Stat label={t('segments.preview.revenue')} value={formatMoney(data.value.revenue_ws, workspace.currency, workspace.locale)} /> : null}
                            {commerce ? (
                                <Stat
                                    label={t('segments.preview.clv')}
                                    value={data.value.predicted_clv_ws === null ? t('segments.preview.clvLater') : formatMoney(data.value.predicted_clv_ws, workspace.currency, workspace.locale)}
                                />
                            ) : null}
                        </div>
                        <SampleTable rows={data.sample} commerce={commerce} />
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}

function Stat({ icon: Icon, label, value }: { icon?: typeof Mail; label: string; value: string }) {
    return (
        <div className="igr:rounded-md igr:border igr:px-2.5 igr:py-2">
            <p className="igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                {Icon ? <Icon className="igr:size-3" /> : null}
                {label}
            </p>
            <p className="igr:mt-0.5 igr:font-medium igr:tabular-nums">{value}</p>
        </div>
    );
}

/**
 * La muestra de personas: con tienda, sus compras y su valor; sin tienda, solo quién es y dónde está. En el celular cada persona es
 * una fila con lo mismo, sin columnas que haya que arrastrar. `onRemove` (grupo fijo, 0.33.0, K15) agrega al final «Quitar del grupo».
 */
export function SampleTable({
    rows,
    dense = true,
    commerce = true,
    onRemove,
    removing,
}: {
    rows: SegmentContact[];
    dense?: boolean;
    commerce?: boolean;
    onRemove?: (row: SegmentContact) => void;
    /** La persona que se está quitando (su botón queda deshabilitado). */
    removing?: string | null;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    if (rows.length === 0) {
        return <p className="igr:py-4 igr:text-center igr:text-caption igr:text-muted-foreground">{t('segments.preview.noSample')}</p>;
    }
    const removeButton = (c: SegmentContact) =>
        onRemove ? (
            <Button
                variant="ghost"
                size="icon"
                aria-label={t('segments.members.remove', { name: c.name })}
                title={t('segments.members.removeShort')}
                disabled={removing === c.id}
                onClick={() => onRemove(c)}
            >
                <UserMinus />
            </Button>
        ) : null;
    const reach = (c: SegmentContact) => [c.email, c.phone].filter(Boolean).join(' · ') || '—';
    if (phone) {
        return (
            <ul className="igr:divide-y">
                {rows.map((c) => (
                    <li key={c.id} className="igr:flex igr:min-w-0 igr:items-center igr:gap-3 igr:py-2.5">
                        <Avatar name={c.name} seed={c.id} size="md" />
                        <div className="igr:min-w-0 igr:flex-1">
                            <Link to={`/w/${workspace.id}/contactos/${c.id}`} className={cn(TOUCH_LINE, 'igr:block igr:truncate igr:font-medium igr:hover:underline')}>
                                {c.name}
                            </Link>
                            <p className="igr:truncate igr:text-caption igr:text-muted-foreground">
                                {[c.city, dense || !c.last_seen_at ? null : formatRelative(c.last_seen_at, workspace.locale)].filter(Boolean).join(' · ') || reach(c)}
                            </p>
                        </div>
                        {commerce ? (
                            <div className="igr:shrink-0 igr:text-right igr:tabular-nums">
                                <p className="igr:text-support igr:font-medium">{formatMoney(c.revenue_total_ws, workspace.currency, workspace.locale)}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {t('segments.members.ordersOf', { count: c.orders_count, formatted: formatNumber(c.orders_count, workspace.locale) })}
                                </p>
                            </div>
                        ) : null}
                        {removeButton(c)}
                    </li>
                ))}
            </ul>
        );
    }
    return (
        <Table>
            <THead>
                <TR>
                    <TH>{t('segments.members.contact')}</TH>
                    {dense && commerce ? null : <TH>{t('segments.members.city')}</TH>}
                    {commerce ? <TH className="igr:text-right">{t('segments.members.orders')}</TH> : null}
                    {commerce ? <TH className="igr:text-right">{t('segments.members.revenue')}</TH> : null}
                    {dense ? null : <TH>{t('segments.members.lastSeen')}</TH>}
                    {onRemove ? <TH className="igr:w-0"><span className="igr:sr-only">{t('segments.members.actions')}</span></TH> : null}
                </TR>
            </THead>
            <TBody>
                {rows.map((c) => (
                    <TR key={c.id}>
                        <TD className={dense ? 'igr:max-w-56' : 'igr:max-w-72'}>
                            <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                                {dense ? null : <Avatar name={c.name} seed={c.id} size="sm" />}
                                <div className="igr:min-w-0">
                                    <Link to={`/w/${workspace.id}/contactos/${c.id}`} className="igr:block igr:truncate igr:font-medium igr:hover:underline">
                                        {c.name}
                                    </Link>
                                    <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{reach(c)}</span>
                                </div>
                            </div>
                        </TD>
                        {dense && commerce ? null : <TD>{c.city ?? '—'}</TD>}
                        {commerce ? <TD className="igr:text-right igr:tabular-nums">{formatNumber(c.orders_count, workspace.locale)}</TD> : null}
                        {commerce ? <TD className="igr:text-right igr:tabular-nums">{formatMoney(c.revenue_total_ws, workspace.currency, workspace.locale)}</TD> : null}
                        {dense ? null : <TD className="igr:text-caption igr:text-muted-foreground">{formatRelative(c.last_seen_at, workspace.locale)}</TD>}
                        {onRemove ? <TD className="igr:text-right">{removeButton(c)}</TD> : null}
                    </TR>
                ))}
            </TBody>
        </Table>
    );
}
