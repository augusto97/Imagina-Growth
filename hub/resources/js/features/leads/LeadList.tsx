import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useLeadList } from './api';
import { BulkBar } from './BulkBar';
import { CLOSED_PERIODS, filtersQuery, partlyPaid } from './logic';
import { TemperatureTag } from './TemperatureTag';
import type { ClosedPeriod, LeadFilters, LeadRow } from './types';

/** Lista de leads con estado, orden y páginas. Desde la 0.78.0 se eligen varios para cambiarlos de etapa o de vendedor. */
export function LeadList({ filters, onOpen, onChange }: { filters: LeadFilters; onOpen: (id: string) => void; onChange: (key: string, value: string | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useLeadList(workspace.id, filters);
    const stageLabel = (key: string) => list.data?.pipeline.stages.find((s) => s.key === key)?.label ?? key;

    // Los elegidos (0.78.0) valen para la vista actual: cambiar un filtro o de página los suelta, como en Personas.
    const viewKey = filtersQuery(filters);
    const [selection, setSelection] = useState<{ key: string; ids: Set<string>; all: boolean }>({ key: viewKey, ids: new Set(), all: false });
    const chosen = selection.key === viewKey ? selection : { key: viewKey, ids: new Set<string>(), all: false };
    const pageIds = (list.data?.data ?? []).map((l) => l.id);
    const pageChosen = pageIds.length > 0 && pageIds.every((id) => chosen.ids.has(id));
    const total = list.data?.meta.total ?? 0;
    const toggle = (id: string) => {
        const ids = new Set(chosen.ids);
        if (!ids.delete(id)) ids.add(id);
        setSelection({ key: viewKey, ids, all: false });
    };
    // Lo que va pagado de un negocio que se paga por partes (0.85.0).
    const paidPart = (l: LeadRow): string | null => {
        const part = partlyPaid(l);
        return part ? t('leads.payment.part', { paid: formatMoney(part.paid, l.currency, workspace.locale) }) : null;
    };
    const rowCheckbox = (l: LeadRow) => (
        <Checkbox aria-label={t('leads.bulk.selectRow', { name: l.contact?.name ?? t('leads.noName') })} checked={chosen.ids.has(l.id)} onChange={() => toggle(l.id)} />
    );

    return (
        <div className="igr:space-y-3">
            <StaleLine query={list} />
            {blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <Card className="igr:divide-y" aria-busy>
                    {[0, 1, 2, 3, 4, 5].map((i) => (
                        <div key={i} className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3">
                            <Skeleton className="igr:size-8 igr:rounded-full" />
                            <div className="igr:flex-1 igr:space-y-1.5">
                                <Skeleton className="igr:h-3.5 igr:w-40" />
                                <Skeleton className="igr:h-3 igr:w-24" />
                            </div>
                            <Skeleton className="igr:h-5 igr:w-20" />
                            <Skeleton className="igr:hidden igr:h-4 igr:w-24 igr:md:block" />
                        </div>
                    ))}
                </Card>
            ) : list.data.data.length === 0 ? (
                (filters.q ?? '') !== '' ? (
                    <EmptyState illustration="search" size="compact" title={t('leads.search.emptyTitle', { q: filters.q })} description={t('leads.search.emptyHelp')} />
                ) : (
                    <EmptyState illustration="search" size="compact" title={t('leads.list.emptyTitle')} description={t('leads.list.emptyDescription')} />
                )
            ) : (
                <Card className="igr:overflow-hidden">
                    <ul className="igr:divide-y igr:md:hidden">
                        {list.data.data.map((l) => (
                            <li key={l.id} className={cn('igr:flex igr:items-center igr:pl-3.5', chosen.ids.has(l.id) && 'igr:bg-brand-soft/50')}>
                                {rowCheckbox(l)}
                                <button type="button" className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-3 igr:px-3 igr:py-2.5 igr:text-left igr:hover:bg-muted/40" onClick={() => onOpen(l.id)}>
                                    <Avatar name={l.contact?.name ?? '?'} seed={l.contact?.id ?? l.id} size="sm" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:truncate igr:font-medium">{l.contact?.name ?? t('leads.noName')}</span>
                                        <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">
                                            {[stageLabel(l.stage), paidPart(l), l.service ?? l.need ?? t('leads.noService')].filter(Boolean).join(' · ')}
                                        </span>
                                    </span>
                                    {/* El valor va aparte (0.85.0): al final de la línea salía cortado. */}
                                    <span className="igr:flex igr:shrink-0 igr:flex-col igr:items-end">
                                        {l.value !== null ? <span className="igr:font-medium igr:tabular-nums">{formatMoney(l.value, l.currency, workspace.locale)}</span> : null}
                                        <TemperatureTag value={l.temperature} title={t('leads.card.score', { score: l.score })}>
                                            {t(`leads.temperature.${l.temperature}`)}
                                        </TemperatureTag>
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                    <Table className="igr:hidden igr:md:table">
                        <THead>
                            <TR>
                                <TH className="igr:w-10 igr:pr-0">
                                    <Checkbox
                                        aria-label={t('leads.bulk.selectPage')}
                                        checked={pageChosen}
                                        indeterminate={!pageChosen && chosen.ids.size > 0}
                                        onChange={() => setSelection({ key: viewKey, ids: new Set(pageChosen ? [] : pageIds), all: false })}
                                    />
                                </TH>
                                <TH>{t('leads.list.cols.lead')}</TH>
                                <TH>{t('leads.list.cols.stage')}</TH>
                                <TH>{t('leads.list.cols.score')}</TH>
                                <TH>{t('leads.list.cols.source')}</TH>
                                <TH>{t('leads.list.cols.owner')}</TH>
                                <TH className="igr:text-right">{t('leads.list.cols.value')}</TH>
                                <TH>{t('leads.list.cols.activity')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {list.data.data.map((l) => (
                                <TR key={l.id} className={cn('igr:cursor-pointer igr:hover:bg-muted/40', chosen.ids.has(l.id) && 'igr:bg-brand-soft/50 igr:hover:bg-brand-soft/70')} onClick={() => onOpen(l.id)}>
                                    <TD className="igr:w-10 igr:pr-0" onClick={(e) => e.stopPropagation()}>
                                        {rowCheckbox(l)}
                                    </TD>
                                    <TD className="igr:max-w-72">
                                        <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
                                            <Avatar name={l.contact?.name ?? '?'} seed={l.contact?.id ?? l.id} size="sm" />
                                            <div className="igr:min-w-0">
                                                <button
                                                    type="button"
                                                    className="igr:block igr:max-w-full igr:truncate igr:text-left igr:font-medium igr:outline-none igr:hover:underline igr:focus-visible:underline"
                                                    onClick={(e) => {
                                                        e.stopPropagation();
                                                        onOpen(l.id);
                                                    }}
                                                >
                                                    {l.contact?.name ?? t('leads.noName')}
                                                </button>
                                                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">
                                                    {[l.service ?? l.need ?? t('leads.noService'), l.contact?.city].filter(Boolean).join(' · ')}
                                                </p>
                                            </div>
                                        </div>
                                    </TD>
                                    <TD className="igr:whitespace-nowrap">
                                        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                            <span aria-hidden className={cn('igr:size-2 igr:rounded-full', l.won_at ? 'igr:bg-success-icon' : l.lost_at ? 'igr:bg-muted-foreground/50' : 'igr:bg-primary')} />
                                            {stageLabel(l.stage)}
                                        </span>
                                    </TD>
                                    <TD className="igr:whitespace-nowrap">
                                        <span className="igr:inline-flex igr:items-center igr:gap-2">
                                            <TemperatureTag value={l.temperature}>{t(`leads.temperature.${l.temperature}`)}</TemperatureTag>
                                            <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums" title={t('leads.card.score', { score: l.score })}>
                                                {l.score}
                                            </span>
                                        </span>
                                    </TD>
                                    <TD className="igr:text-support">
                                        <span className="igr:block igr:whitespace-nowrap">{t(`leads.originsShort.${l.origin}`, { defaultValue: t(`leads.origins.${l.origin}`) })}</span>
                                        {/* La que vino de otro programa (0.92.0) diría lo mismo dos veces. */}
                                        {l.channel && l.channel !== 'import' ? (
                                            <span className="igr:block igr:text-caption igr:whitespace-nowrap igr:text-muted-foreground">
                                                {t(`leads.channels.${l.channel}`, { defaultValue: l.channel_label ?? l.channel })}
                                            </span>
                                        ) : null}
                                    </TD>
                                    <TD className="igr:text-support igr:whitespace-nowrap">
                                        {l.owner ? (
                                            <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                                <Avatar name={l.owner.name} seed={l.owner.id} size="xs" />
                                                {l.owner.name}
                                            </span>
                                        ) : (
                                            <span className="igr:text-muted-foreground">{t('leads.unassigned')}</span>
                                        )}
                                    </TD>
                                    <TD className="igr:text-right igr:font-medium igr:whitespace-nowrap igr:tabular-nums">
                                        {l.value !== null ? formatMoney(l.value, l.currency, workspace.locale) : '—'}
                                        {paidPart(l) ? <span className="igr:block igr:text-caption igr:font-normal igr:text-muted-foreground">{paidPart(l)}</span> : null}
                                    </TD>
                                    <TD className="igr:text-support igr:whitespace-nowrap igr:text-muted-foreground">{formatRelative(l.last_activity_at ?? l.created_at, workspace.locale)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </Card>
            )}
            {list.data && chosen.ids.size > 0 ? (
                <BulkBar
                    selection={chosen.all ? { all: true, filters } : { ids: [...chosen.ids], pipeline: filters.pipeline }}
                    count={chosen.all ? total : chosen.ids.size}
                    total={total}
                    canSelectAll={!chosen.all && pageChosen && total > pageIds.length}
                    stages={list.data.pipeline.stages}
                    onSelectAll={() => setSelection({ ...chosen, all: true })}
                    onClear={() => setSelection({ key: viewKey, ids: new Set(), all: false })}
                />
            ) : null}
            {list.data && list.data.meta.last_page > 1 ? (
                <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-support">
                    <Button variant="outline" size="sm" disabled={list.data.meta.page <= 1} onClick={() => onChange('page', String(list.data.meta.page - 1))}>
                        {t('leads.list.prev')}
                    </Button>
                    <span className="igr:text-muted-foreground">{t('leads.list.page', { page: list.data.meta.page, last: list.data.meta.last_page })}</span>
                    <Button variant="outline" size="sm" disabled={list.data.meta.page >= list.data.meta.last_page} onClick={() => onChange('page', String(list.data.meta.page + 1))}>
                        {t('leads.list.next')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

/** De qué periodo son los ganados y perdidos (0.81.0). */
export function ClosedPeriodSelect({ value, onChange, className }: { value: ClosedPeriod; onChange: (v: ClosedPeriod) => void; className?: string }) {
    const { t } = useTranslation();
    return (
        <Select className={className} aria-label={t('leads.closed.label')} value={value} onChange={(e) => onChange(e.target.value as ClosedPeriod)}>
            {CLOSED_PERIODS.map((p) => (
                <option key={p} value={p}>
                    {t(`leads.closed.periods.${p}`)}
                </option>
            ))}
        </Select>
    );
}

/**
 * Etapa, estado y orden de la lista (0.59.0): en el escritorio van en la misma fila que la búsqueda, no en una segunda
 * fila; en el celular (`stacked`), dentro de la hoja «Filtros», uno debajo del otro. Usa la misma consulta que la lista
 * (las etapas del embudo elegido).
 */
export function ListFilters({ filters, onChange, stacked = false }: { filters: LeadFilters; onChange: (key: string, value: string | null) => void; stacked?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useLeadList(workspace.id, filters);
    const field = (label: string, width: string, select: (className: string) => ReactNode) => (
        <label className={stacked ? 'igr:block igr:space-y-1' : undefined}>
            <span className={stacked ? 'igr:text-body igr:font-medium' : 'igr:sr-only'}>{label}</span>
            {select(stacked ? 'igr:w-full' : `igr:h-8 ${width}`)}
        </label>
    );
    return (
        <>
            {field(t('leads.list.stage'), 'igr:w-40', (className) => (
                <Select className={className} value={filters.stage ?? ''} onChange={(e) => onChange('stage', e.target.value)}>
                    <option value="">{t('leads.list.anyStage')}</option>
                    {(list.data?.pipeline.stages ?? []).map((s) => (
                        <option key={s.key} value={s.key}>
                            {s.label}
                        </option>
                    ))}
                </Select>
            ))}
            {field(t('leads.list.status'), 'igr:w-32', (className) => (
                <Select className={className} value={filters.status ?? ''} onChange={(e) => onChange('status', e.target.value)}>
                    {(['', 'open', 'won', 'lost'] as const).map((s) => (
                        <option key={s} value={s}>
                            {t(`leads.list.statuses.${s || 'all'}`)}
                        </option>
                    ))}
                </Select>
            ))}
            {filters.closed ? (
                field(t('leads.closed.label'), 'igr:w-44', (className) => <ClosedPeriodSelect className={className} value={filters.closed || 'all'} onChange={(v) => onChange('closed', v === 'all' ? null : v)} />)
            ) : null}
            {field(t('leads.list.sort'), 'igr:w-44', (className) => (
                <Select className={className} value={filters.sort ?? 'recent'} onChange={(e) => onChange('sort', e.target.value === 'recent' ? null : e.target.value)}>
                    {(['recent', 'score', 'value', 'activity'] as const).map((s) => (
                        <option key={s} value={s}>
                            {t(`leads.list.sorts.${s}`)}
                        </option>
                    ))}
                </Select>
            ))}
        </>
    );
}
