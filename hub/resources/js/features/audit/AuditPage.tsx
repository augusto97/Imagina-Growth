import { ArrowRight, Cog, Download, LifeBuoy, Plug, Sparkles, UserRoundCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { type AuditEntry, type AuditMeta, auditExportUrl, useAuditLog } from './api';
import { type AuditFilters, actorTone, changeText, datesInvalid, dayGroups, filtersFromSearch, filtersToSearch, flatEntries, hasFilters } from './logic';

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
                    <div aria-busy className="igr:space-y-2">
                        <Skeleton className="igr:h-4 igr:w-32" />
                        <Skeleton className="igr:h-72 igr:rounded-xl" />
                    </div>
                ) : rows.length === 0 ? (
                    hasFilters(filters) ? (
                        <EmptyState illustration="search" title={t('activity.noMatches')} description={t('activity.noMatchesHelp')} />
                    ) : (
                        <EmptyState illustration="search" title={t('audit.empty')} description={t('activity.emptyHelp')} />
                    )
                ) : (
                    <>
                        {/* Como Notion y Linear: una línea de tiempo por día, con quién (avatar o ícono), qué hizo y lo que cambió. */}
                        <div className="igr:space-y-6">
                            {dayGroups(rows, workspace.timezone).map((group) => (
                                <section key={group.day} aria-label={formatDate(group.first, workspace.locale, workspace.timezone)}>
                                    <h2 className="igr:sticky igr:top-0 igr:z-10 igr:mb-2 igr:bg-background/95 igr:py-1.5 igr:text-caption igr:font-semibold igr:text-muted-foreground igr:backdrop-blur">
                                        {formatDate(group.first, workspace.locale, workspace.timezone)}
                                        <span className="igr:ml-2 igr:font-normal igr:tabular-nums">· {t('audit.count', { count: group.entries.length })}</span>
                                    </h2>
                                    <Card>
                                        <ol className="igr:divide-y igr:divide-border/70">
                                            {group.entries.map((entry) => (
                                                <AuditRow key={entry.id} entry={entry} />
                                            ))}
                                        </ol>
                                    </Card>
                                </section>
                            ))}
                        </div>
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
        <div className="igr:space-y-3">
            {(meta?.types ?? []).length > 0 ? (
                <ChipGroup label={t('activity.filters.type')} scroll>
                    <Chip pressed={filters.type === ''} onClick={() => onChange({ ...filters, type: '' })}>
                        {t('activity.filters.anyType')}
                    </Chip>
                    {(meta?.types ?? []).map((g) => (
                        <Chip key={g.key} pressed={filters.type === g.key} onClick={() => onChange({ ...filters, type: filters.type === g.key ? '' : g.key })}>
                            {g.label}
                        </Chip>
                    ))}
                </ChipGroup>
            ) : null}
            <fieldset className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-[minmax(0,18rem)_10rem_10rem_auto] igr:lg:items-end">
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
                    <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('activity.filters.from')}</span>
                    <Input type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => onChange({ ...filters, from: e.target.value })} />
                </label>
                <label className="igr:space-y-1">
                    <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('activity.filters.to')}</span>
                    <Input type="date" value={filters.to} min={filters.from || undefined} aria-invalid={badDates} onChange={(e) => onChange({ ...filters, to: e.target.value })} />
                </label>
                {hasFilters(filters) ? (
                    <Button variant="ghost" className="igr:justify-self-start" onClick={() => onChange({ user: '', type: '', from: '', to: '' })}>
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

const ACTOR_ICONS: Partial<Record<AuditEntry['actor']['kind'], typeof Sparkles>> = {
    ai: Sparkles,
    agency_support: LifeBuoy,
    platform_support: LifeBuoy,
    impersonation: UserRoundCheck,
    api: Plug,
    system: Cog,
};

function AuditRow({ entry }: { entry: AuditEntry }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tone = actorTone(entry.actor.kind);
    const Icon = ACTOR_ICONS[entry.actor.kind];
    const hasBody = entry.changes.length > 0 || entry.details.length > 0;
    return (
        <li className="igr:grid igr:grid-cols-[2rem_minmax(0,1fr)_auto] igr:gap-x-3 igr:px-4 igr:py-3 igr:sm:px-5">
            {tone === 'person' || Icon === undefined ? (
                <Avatar name={entry.actor.name} seed={entry.actor.id ?? entry.actor.name} size="sm" className="igr:mt-0.5" />
            ) : (
                <span
                    aria-hidden
                    className={cn(
                        'igr:mt-0.5 igr:grid igr:size-7 igr:place-items-center igr:rounded-full igr:ring-1',
                        tone === 'brand' ? 'igr:bg-brand-soft igr:text-brand-soft-foreground igr:ring-primary/20' : tone === 'warning' ? 'igr:bg-warning/10 igr:text-warning igr:ring-warning/25' : 'igr:bg-muted igr:text-muted-foreground igr:ring-border',
                    )}
                >
                    <Icon className="igr:size-3.5" />
                </span>
            )}
            <div className="igr:min-w-0">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-1 igr:text-support">
                    {tone === 'person' ? <span className="igr:font-medium">{entry.actor.name}</span> : <Badge variant={tone}>{entry.actor.name}</Badge>}
                    <span className="igr:font-medium igr:text-foreground">{entry.label}</span>
                    <span className="igr:rounded-md igr:bg-muted igr:px-1.5 igr:py-px igr:text-[11px] igr:font-medium igr:text-muted-foreground">{entry.group_label}</span>
                </p>
                {hasBody ? (
                    <div className="igr:mt-2 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-caption">
                        {entry.changes.length > 0 ? (
                            <ul className="igr:space-y-1">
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
                            <p className={cn('igr:break-words igr:text-muted-foreground', entry.changes.length > 0 && 'igr:mt-1')}>{entry.details.map((d) => `${d.label}: ${d.value}`).join(' · ')}</p>
                        ) : null}
                    </div>
                ) : null}
            </div>
            <time dateTime={entry.created_at ?? undefined} className="igr:pt-0.5 igr:text-caption igr:whitespace-nowrap igr:text-muted-foreground igr:tabular-nums">
                {entry.created_at ? new Date(entry.created_at).toLocaleTimeString(workspace.locale, { hour: 'numeric', minute: '2-digit', timeZone: workspace.timezone }) : '—'}
            </time>
        </li>
    );
}
