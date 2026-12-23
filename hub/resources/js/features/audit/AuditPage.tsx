import { ArrowRight, Cog, Download, LifeBuoy, Plug, SlidersHorizontal, Sparkles, UserRoundCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { CARD_ROWS, Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_LINE } from '@/components/ui/touch';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { blockedByError } from '@/lib/staleQuery';
import { type AuditEntry, type AuditMeta, type AuditSubject, auditExportUrl, useAuditLog } from './api';
import { type AuditFilters, EMPTY_FILTERS, actorTone, changeText, datesInvalid, dayGroups, filtersFromSearch, filtersToSearch, flatEntries, hasFilters, hiddenFilters } from './logic';

/**
 * Registro de actividad (0.31.0, A8): quién hizo qué, a qué (0.84.0) y cuándo, en palabras, con lo que cambió antes → después
 * (los datos personales llegan ocultos del hub), filtros por persona, tipo y fechas en la URL, «Cargar más» por cursor y la
 * descarga en CSV para el dueño y el administrador.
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
                {isApiError(log.error, 'forbidden') ? null : <AuditFiltersBar filters={filters} meta={meta} badDates={badDates} onChange={setFilters} />}
                <StaleLine query={log} />
                {blockedByError(log) ? (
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
                                    <Card className="igr:overflow-hidden">
                                        <ol className={cn(CARD_ROWS, 'igr:border-t-0')}>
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
                                <Button variant="outline" onClick={() => void log.fetchNextPage()} loading={log.isFetchingNextPage}>
                                    {t('activity.more')}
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

/**
 * Los tipos a la vista, en una fila; quién y las fechas, al lado en el computador y detrás de «Filtros» en el celular (0.84.0): ahí
 * ocupaban media pantalla antes de la primera acción.
 */
function AuditFiltersBar({ filters, meta, badDates, onChange }: { filters: AuditFilters; meta: AuditMeta | undefined; badDates: boolean; onChange: (f: AuditFilters) => void }) {
    const { t } = useTranslation();
    const phone = useMedia(PHONE_QUERY);
    const [open, setOpen] = useState(false);
    const types = meta?.types ?? [];
    const hidden = hiddenFilters(filters);
    const fields = <AuditFilterFields filters={filters} meta={meta} badDates={badDates} onChange={onChange} />;
    const chips =
        types.length > 0 ? (
            <ChipGroup label={t('activity.filters.type')} scroll className="igr:min-w-0 igr:flex-1">
                <Chip pressed={filters.type === ''} onClick={() => onChange({ ...filters, type: '' })}>
                    {t('activity.filters.anyType')}
                </Chip>
                {types.map((g) => (
                    <Chip key={g.key} pressed={filters.type === g.key} onClick={() => onChange({ ...filters, type: filters.type === g.key ? '' : g.key })}>
                        {g.label}
                    </Chip>
                ))}
            </ChipGroup>
        ) : null;
    if (phone) {
        return (
            <div className="igr:flex igr:items-center igr:gap-2">
                <Button variant="outline" size="sm" aria-haspopup="dialog" aria-label={hidden > 0 ? t('activity.filters.openCount', { count: hidden }) : undefined} onClick={() => setOpen(true)}>
                    <SlidersHorizontal aria-hidden />
                    {t('activity.filters.open')}
                    {hidden > 0 ? (
                        <Badge variant="brand" className="igr:tabular-nums">
                            {hidden}
                        </Badge>
                    ) : null}
                </Button>
                {chips}
                <Sheet open={open} onOpenChange={setOpen}>
                    <SheetContent side="bottom" dirty={false} aria-describedby={undefined}>
                        <SheetHeader>
                            <SheetTitle>{t('activity.filters.open')}</SheetTitle>
                        </SheetHeader>
                        <SheetBody className="igr:space-y-4">{fields}</SheetBody>
                        <SheetFooter>
                            {hasFilters(filters) ? (
                                <Button variant="ghost" onClick={() => onChange(EMPTY_FILTERS)}>
                                    {t('activity.filters.clear')}
                                </Button>
                            ) : null}
                            <Button onClick={() => setOpen(false)}>{t('activity.filters.done')}</Button>
                        </SheetFooter>
                    </SheetContent>
                </Sheet>
            </div>
        );
    }
    return (
        <div className="igr:space-y-3">
            {chips}
            <fieldset className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-[minmax(0,18rem)_10rem_10rem_auto] igr:lg:items-end">
                <legend className="igr:sr-only">{t('activity.filters.label')}</legend>
                {fields}
                {hasFilters(filters) ? (
                    <Button variant="ghost" className="igr:justify-self-start" onClick={() => onChange(EMPTY_FILTERS)}>
                        {t('activity.filters.clear')}
                    </Button>
                ) : null}
            </fieldset>
        </div>
    );
}

/** Quién, desde y hasta. */
function AuditFilterFields({ filters, meta, badDates, onChange }: { filters: AuditFilters; meta: AuditMeta | undefined; badDates: boolean; onChange: (f: AuditFilters) => void }) {
    const { t } = useTranslation();
    // 0.44.0: quien entró como soporte de la plataforma va en su propio grupo.
    const groups = [
        { label: t('activity.filters.team'), people: meta?.people.filter((p) => p.kind === 'user') ?? [] },
        { label: t('activity.filters.support'), people: meta?.people.filter((p) => p.kind === 'agency_support') ?? [] },
        { label: t('activity.filters.platformSupport'), people: meta?.people.filter((p) => p.kind === 'platform_support') ?? [] },
        { label: t('activity.filters.machines'), people: meta?.machines ?? [] },
    ].filter((group) => group.people.length > 0);
    return (
        <>
            <Field label={t('activity.filters.person')}>
                {(field) => (
                    <Select {...field} value={filters.user} onChange={(e) => onChange({ ...filters, user: e.target.value })}>
                        <option value="">{t('activity.filters.anyone')}</option>
                        {groups.map((group) => (
                            <optgroup key={group.label} label={group.label}>
                                {group.people.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </Select>
                )}
            </Field>
            <Field label={t('activity.filters.from')}>
                {(field) => <Input {...field} type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => onChange({ ...filters, from: e.target.value })} />}
            </Field>
            <Field label={t('activity.filters.to')} error={badDates ? t('activity.filters.badDates') : undefined}>
                {(field) => <Input {...field} type="date" value={filters.to} min={filters.from || undefined} onChange={(e) => onChange({ ...filters, to: e.target.value })} />}
            </Field>
        </>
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

/** Una acción: quién, qué hizo y a qué, con lo que cambió como texto de apoyo (sin caja: 0.84.0). */
function AuditRow({ entry }: { entry: AuditEntry }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tone = actorTone(entry.actor.kind);
    const Icon = ACTOR_ICONS[entry.actor.kind];
    return (
        <li className="igr:grid igr:grid-cols-[1.75rem_minmax(0,1fr)_auto] igr:gap-x-3 igr:px-4 igr:py-3 igr:sm:px-5">
            {tone === 'person' || Icon === undefined ? (
                <Avatar name={entry.actor.name} seed={entry.actor.id ?? entry.actor.name} size="sm" />
            ) : (
                <span
                    aria-hidden
                    className={cn(
                        'igr:grid igr:size-7 igr:place-items-center igr:rounded-full',
                        tone === 'brand' ? 'igr:bg-brand-soft igr:text-brand-soft-foreground' : tone === 'warning' ? 'igr:bg-warning-soft igr:text-warning' : 'igr:bg-muted igr:text-muted-foreground',
                    )}
                >
                    <Icon className="igr:size-3.5" />
                </span>
            )}
            <div className="igr:min-w-0 igr:space-y-0.5 igr:pt-1">
                <p className="igr:text-support igr:break-words">
                    <span className="igr:font-medium igr:text-foreground">{entry.actor.name}</span>
                    <span className="igr:text-muted-foreground"> · </span>
                    <span>{entry.label}</span>
                    {entry.subject ? <SubjectLink subject={entry.subject} base={`/w/${workspace.id}`} /> : null}
                </p>
                {entry.changes.length > 0 ? (
                    <ul className="igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-0.5 igr:text-caption igr:text-muted-foreground">
                        {entry.changes.map((c) => (
                            <li key={c.field} className="igr:min-w-0 igr:break-words" aria-label={changeText(c)}>
                                {c.label}: <span className="igr:line-through igr:decoration-muted-foreground/40">{c.before}</span>
                                <ArrowRight aria-hidden className="igr:mx-1 igr:inline igr:size-3" />
                                <span className="igr:text-foreground">{c.after}</span>
                            </li>
                        ))}
                        {entry.more_changes > 0 ? <li>{t('activity.moreChanges', { count: entry.more_changes })}</li> : null}
                    </ul>
                ) : null}
                {entry.details.length > 0 ? (
                    <p className="igr:text-caption igr:break-words igr:text-muted-foreground">{entry.details.map((d) => `${d.label}: ${d.value}`).join(' · ')}</p>
                ) : null}
            </div>
            <time dateTime={entry.created_at ?? undefined} className="igr:pt-1.5 igr:text-caption igr:whitespace-nowrap igr:text-muted-foreground igr:tabular-nums">
                {entry.created_at ? dateTimeFormat(workspace.locale, { hour: 'numeric', minute: '2-digit', timeZone: workspace.timezone }).format(new Date(entry.created_at)) : '—'}
            </time>
        </li>
    );
}

/** «: Carrito abandonado» con su enlace, o « · Ver la ficha» si es de un cliente (su nombre no sale en el registro). */
function SubjectLink({ subject, base }: { subject: AuditSubject; base: string }) {
    const { t } = useTranslation();
    const text = subject.name ?? (subject.kind === 'chat' ? t('activity.open.chat') : subject.kind === 'client' ? t('activity.open.client') : null);
    if (text === null) return null;
    return (
        <>
            <span className={cn(subject.name === null && 'igr:text-muted-foreground')}>{subject.name === null ? ' · ' : ': '}</span>
            {subject.path !== null ? (
                <Link
                    to={`${base}/${subject.path}`}
                    className={cn('igr:rounded-sm igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none', TOUCH_LINE)}
                >
                    {text}
                </Link>
            ) : (
                <span className="igr:font-medium">{text}</span>
            )}
        </>
    );
}
