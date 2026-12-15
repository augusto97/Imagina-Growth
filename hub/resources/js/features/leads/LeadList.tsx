import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatRelative } from '@/lib/format';
import { useLeadList } from './api';
import { temperatureTone } from './logic';
import type { LeadFilters } from './types';

/** Lista de leads con estado, orden y páginas. */
export function LeadList({ filters, onOpen, onChange }: { filters: LeadFilters; onOpen: (id: string) => void; onChange: (key: string, value: string | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useLeadList(workspace.id, filters);
    const stageLabel = (key: string) => list.data?.pipeline.stages.find((s) => s.key === key)?.label ?? key;

    return (
        <div className="igr:space-y-3">
            {list.isError ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <Skeleton className="igr:h-72" />
            ) : list.data.data.length === 0 ? (
                (filters.q ?? '') !== '' ? (
                    <EmptyState illustration="search" size="compact" title={t('leads.search.emptyTitle', { q: filters.q })} description={t('leads.search.emptyHelp')} />
                ) : (
                    <EmptyState illustration="search" size="compact" title={t('leads.list.emptyTitle')} description={t('leads.list.emptyDescription')} />
                )
            ) : (
                <Card className="igr:overflow-x-auto">
                    <ul className="igr:divide-y igr:md:hidden">
                        {list.data.data.map((l) => (
                            <li key={l.id}>
                                <button type="button" className="igr:flex igr:w-full igr:items-center igr:gap-3 igr:px-3.5 igr:py-2.5 igr:text-left igr:hover:bg-muted/40" onClick={() => onOpen(l.id)}>
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:truncate igr:font-medium">{l.contact?.name ?? t('leads.noName')}</span>
                                        <span className="igr:block igr:truncate igr:text-xs igr:text-muted-foreground">
                                            {[stageLabel(l.stage), l.service ?? t('leads.noService'), l.value !== null ? formatMoney(l.value, l.currency, workspace.locale) : null].filter(Boolean).join(' · ')}
                                        </span>
                                    </span>
                                    <Badge variant={temperatureTone(l.temperature)} title={t('leads.card.score', { score: l.score })}>
                                        {t(`leads.temperature.${l.temperature}`)}
                                    </Badge>
                                </button>
                            </li>
                        ))}
                    </ul>
                    <Table className="igr:hidden igr:md:table">
                        <THead>
                            <TR>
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
                                <TR key={l.id} className="igr:cursor-pointer igr:hover:bg-muted/40" onClick={() => onOpen(l.id)}>
                                    <TD>
                                        <button type="button" className="igr:text-left igr:font-medium igr:hover:underline" onClick={() => onOpen(l.id)}>
                                            {l.contact?.name ?? t('leads.noName')}
                                        </button>
                                        <p className="igr:text-xs igr:text-muted-foreground">{l.service ?? t('leads.noService')}</p>
                                    </TD>
                                    <TD>{stageLabel(l.stage)}</TD>
                                    <TD>
                                        <Badge variant={temperatureTone(l.temperature)} title={t('leads.card.score', { score: l.score })}>
                                            {t(`leads.temperature.${l.temperature}`)}
                                        </Badge>
                                    </TD>
                                    <TD className="igr:text-[13px]">{t(`leads.originsShort.${l.origin}`, { defaultValue: t(`leads.origins.${l.origin}`) })}</TD>
                                    <TD className="igr:text-[13px]">{l.owner?.name ?? t('leads.unassigned')}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{l.value !== null ? formatMoney(l.value, l.currency, workspace.locale) : '—'}</TD>
                                    <TD className="igr:text-[13px] igr:text-muted-foreground">{formatRelative(l.last_activity_at ?? l.created_at, workspace.locale)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </Card>
            )}
            {list.data && list.data.meta.last_page > 1 ? (
                <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-[13px]">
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
            <span className={stacked ? 'igr:text-sm igr:font-medium' : 'igr:sr-only'}>{label}</span>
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
