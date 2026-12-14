import { ArrowRight, Download } from 'lucide-react';
import { Fragment } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { type AuditEntry, type AuditMeta, auditExportUrl, useAuditLog } from './api';
import { type AuditFilters, actorTone, changeText, datesInvalid, dayOf, filtersFromSearch, filtersToSearch, flatEntries, hasFilters } from './logic';

/**
 * Registro de actividad (0.31.0, A8): quién hizo qué y cuándo, en palabras, con lo que cambió antes → después (los
 * datos personales llegan ocultos del hub), filtros por persona, tipo y fechas en la URL, «Cargar más» por cursor y
 * la descarga en CSV para el dueño y el administrador.
 */
export function AuditPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const filters = filtersFromSearch(params);
    const badDates = datesInvalid(filters);
    const log = useAuditLog(workspace.id, badDates ? { ...filters, to: '' } : filters);
    const meta = log.data?.pages[0]?.meta;
    const rows = flatEntries(log.data?.pages);
    const setFilters = (next: AuditFilters) => setParams(filtersToSearch(next, params), { replace: true });

    return (
        <>
            <PageHeader
                title={t('audit.title')}
                description={t('audit.description')}
                actions={
                    meta?.can_export ? (
                        <Button asChild variant="outline" title={t('activity.exportHelp', { max: meta.export_max.toLocaleString(workspace.locale) })}>
                            <a href={auditExportUrl(workspace.id, filters)} download>
                                <Download />
                                {t('activity.export')}
                            </a>
                        </Button>
                    ) : null
                }
            />
            <div className="igr:space-y-4">
                <AuditFiltersBar filters={filters} meta={meta} badDates={badDates} onChange={setFilters} />
                {log.isError ? (
                    <ErrorState error={log.error} onRetry={() => void log.refetch()} />
                ) : log.isPending ? (
                    <Skeleton className="igr:h-64" />
                ) : rows.length === 0 ? (
                    hasFilters(filters) ? (
                        <EmptyState illustration="search" title={t('activity.noMatches')} description={t('activity.noMatchesHelp')} />
                    ) : (
                        <EmptyState illustration="search" title={t('audit.empty')} description={t('activity.emptyHelp')} />
                    )
                ) : (
                    <>
                        <Card>
                            <Table>
                                <THead>
                                    <TR className="igr:hover:bg-transparent">
                                        <TH className="igr:w-20">{t('activity.time')}</TH>
                                        <TH>{t('audit.who')}</TH>
                                        <TH>{t('audit.action')}</TH>
                                        <TH>{t('activity.changed')}</TH>
                                    </TR>
                                </THead>
                                <TBody>
                                    {rows.map((entry, i) => {
                                        const day = dayOf(entry.created_at, workspace.timezone);
                                        const newDay = i === 0 || day !== dayOf(rows[i - 1]?.created_at ?? null, workspace.timezone);
                                        return (
                                            <Fragment key={entry.id}>
                                                {newDay ? (
                                                    <TR className="igr:bg-muted/40 igr:hover:bg-muted/40">
                                                        <TD colSpan={4} className="igr:py-1.5 igr:text-caption igr:font-semibold igr:text-muted-foreground">
                                                            {formatDate(entry.created_at, workspace.locale, workspace.timezone)}
                                                        </TD>
                                                    </TR>
                                                ) : null}
                                                <AuditRow entry={entry} />
                                            </Fragment>
                                        );
                                    })}
                                </TBody>
                            </Table>
                        </Card>
                        <div className="igr:flex igr:justify-center">
                            {log.hasNextPage ? (
                                <Button variant="outline" onClick={() => void log.fetchNextPage()} disabled={log.isFetchingNextPage}>
                                    {log.isFetchingNextPage ? t('activity.loadingMore') : t('activity.more')}
                                </Button>
                            ) : (
                                <p className="igr:text-caption igr:text-muted-foreground">{t('activity.end')}</p>
                            )}
                        </div>
                    </>
                )}
            </div>
        </>
    );
}

function AuditFiltersBar({ filters, meta, badDates, onChange }: { filters: AuditFilters; meta: AuditMeta | undefined; badDates: boolean; onChange: (f: AuditFilters) => void }) {
    const { t } = useTranslation();
    const team = meta?.people.filter((p) => p.kind === 'user') ?? [];
    const support = meta?.people.filter((p) => p.kind === 'agency_support') ?? [];
    // 0.44.0: quien entró como soporte de la plataforma, en su propio grupo.
    const platformSupport = meta?.people.filter((p) => p.kind === 'platform_support') ?? [];
    return (
        <div className="igr:space-y-2">
            <fieldset className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_10rem_10rem_auto] igr:lg:items-end">
                <legend className="igr:sr-only">{t('activity.filters.label')}</legend>
                <label className="igr:space-y-1">
                    <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('activity.filters.person')}</span>
                    <Select value={filters.user} onChange={(e) => onChange({ ...filters, user: e.target.value })}>
                        <option value="">{t('activity.filters.anyone')}</option>
                        {team.length > 0 ? (
                            <optgroup label={t('activity.filters.team')}>
                                {team.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </optgroup>
                        ) : null}
                        {support.length > 0 ? (
                            <optgroup label={t('activity.filters.support')}>
                                {support.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </optgroup>
                        ) : null}
                        {platformSupport.length > 0 ? (
                            <optgroup label={t('activity.filters.platformSupport')}>
                                {platformSupport.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </optgroup>
                        ) : null}
                        <optgroup label={t('activity.filters.machines')}>
                            {(meta?.machines ?? []).map((m) => (
                                <option key={m.id} value={m.id}>
                                    {m.name}
                                </option>
                            ))}
                        </optgroup>
                    </Select>
                </label>
                <label className="igr:space-y-1">
                    <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('activity.filters.type')}</span>
                    <Select value={filters.type} onChange={(e) => onChange({ ...filters, type: e.target.value })}>
                        <option value="">{t('activity.filters.anyType')}</option>
                        {(meta?.types ?? []).map((g) => (
                            <option key={g.key} value={g.key}>
                                {g.label}
                            </option>
                        ))}
                    </Select>
                </label>
                <label className="igr:space-y-1">
                    <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('activity.filters.from')}</span>
                    <Input type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => onChange({ ...filters, from: e.target.value })} />
                </label>
                <label className="igr:space-y-1">
                    <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('activity.filters.to')}</span>
                    <Input type="date" value={filters.to} min={filters.from || undefined} aria-invalid={badDates} onChange={(e) => onChange({ ...filters, to: e.target.value })} />
                </label>
                {hasFilters(filters) ? (
                    <Button variant="ghost" onClick={() => onChange({ user: '', type: '', from: '', to: '' })}>
                        {t('activity.filters.clear')}
                    </Button>
                ) : null}
            </fieldset>
            {badDates ? (
                <p role="alert" className="igr:text-caption igr:text-destructive">
                    {t('activity.filters.badDates')}
                </p>
            ) : null}
        </div>
    );
}

function AuditRow({ entry }: { entry: AuditEntry }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tone = actorTone(entry.actor.kind);
    return (
        <TR>
            <TD className="igr:whitespace-nowrap igr:align-top igr:text-muted-foreground igr:tabular-nums">
                {entry.created_at ? new Date(entry.created_at).toLocaleTimeString(workspace.locale, { hour: 'numeric', minute: '2-digit', timeZone: workspace.timezone }) : '—'}
            </TD>
            <TD className="igr:align-top">
                {tone === 'person' ? <span className="igr:whitespace-nowrap">{entry.actor.name}</span> : <Badge variant={tone}>{entry.actor.name}</Badge>}
            </TD>
            <TD className="igr:align-top">
                <div className="igr:font-medium">{entry.label}</div>
                <div className="igr:text-caption igr:text-muted-foreground">{entry.group_label}</div>
            </TD>
            <TD className="igr:max-w-md igr:align-top igr:text-xs">
                {entry.changes.length === 0 && entry.details.length === 0 ? <span className="igr:text-muted-foreground">—</span> : null}
                {entry.changes.length > 0 ? (
                    <ul className="igr:space-y-0.5">
                        {entry.changes.map((c) => (
                            <li key={c.field} className="igr:break-words" aria-label={changeText(c)}>
                                <span className="igr:text-muted-foreground">{c.label}: </span>
                                <span className="igr:text-muted-foreground igr:line-through igr:decoration-muted-foreground/40">{c.before}</span>
                                <ArrowRight aria-hidden className="igr:mx-1 igr:inline igr:size-3 igr:text-muted-foreground" />
                                <span className="igr:font-medium">{c.after}</span>
                            </li>
                        ))}
                        {entry.more_changes > 0 ? <li className="igr:text-muted-foreground">{t('activity.moreChanges', { count: entry.more_changes })}</li> : null}
                    </ul>
                ) : null}
                {entry.details.length > 0 ? (
                    <p className="igr:mt-0.5 igr:break-words igr:text-muted-foreground">{entry.details.map((d) => `${d.label}: ${d.value}`).join(' · ')}</p>
                ) : null}
            </TD>
        </TR>
    );
}
