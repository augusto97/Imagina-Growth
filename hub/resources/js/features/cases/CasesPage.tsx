import { Check, Download, FileText, LifeBuoy, Plus, Search, Settings2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Input, Select } from '@/components/ui/input';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useDebounced } from '@/hooks/useDebounced';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatPercent } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { caseRecordUrl, useCaseList, useLiveCases } from './api';
import { caseDay, dayOf, DEFAULT_CASE_PERIOD, parsePeriod, parseState } from './cases';
import { CaseHost, useCaseDoor } from './door';
import { LazyNewCaseDialog } from './lazy';
import { CASE_PERIODS, CASE_STATES, type CaseFigures, type CaseFilters, type CasePeriod, type CaseRow } from './types';
import { aboutText, CaseDeadline, CaseStatusBadge, useCaseClock } from './words';

/**
 * «Conversaciones → Casos» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.5): `casos?estado=&dias=&q=&caso=`. Primero lo que se venció y lo que se
 * vence antes; las cuatro cifras del periodo; y cada caso se abre a un lado, sin perder la lista.
 */
export function CasesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const allowed = useCan('useInbox');
    const canExport = useCan('exportContacts');
    const canManage = useCan('manageInbox');
    const phone = useMedia(PHONE_QUERY);
    const [text, setText] = useState(params.get('q') ?? '');
    const [creating, setCreating] = useState(false);
    const q = useDebounced(text.trim(), 350);
    const filters: CaseFilters = { state: parseState(params.get('estado'), q), days: parsePeriod(params.get('dias')), q };
    const list = useCaseList(workspace.id, filters, allowed);
    const [open, look] = useCaseDoor();
    useLiveCases(workspace.id, open);

    const set = (next: Partial<Pick<CaseFilters, 'state' | 'days'>>) => {
        const p = new URLSearchParams(params);
        const { state, days } = { ...filters, ...next };
        // Sin decirlo, los abiertos; o todos, si se está buscando.
        if (state === parseState(null, q)) p.delete('estado');
        else p.set('estado', state);
        if (days === DEFAULT_CASE_PERIOD) p.delete('dias');
        else p.set('dias', String(days));
        setParams(p, { replace: true });
    };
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
                <PageHeader title={t('cases.title')} description={t('cases.description')} />
                <LockedState title={t('cases.forbiddenTitle')} description={t('cases.forbidden')} />
            </div>
        );
    }

    const first = list.data?.pages[0];
    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    const blocked = blockedByError(list);
    // Nunca ha tenido uno: ahí no hay nada que buscar ni que contar.
    const never = first !== undefined && !first.any && q === '';
    const base = `/w/${workspace.id}`;
    const start = (
        <Button onClick={() => setCreating(true)}>
            <Plus aria-hidden />
            {t('cases.new.open')}
        </Button>
    );
    const record = (
        <a href={caseRecordUrl(workspace.id, filters.days)} download onClick={() => toast.success(t('cases.record.going'))}>
            <Download aria-hidden />
            {t('cases.record.download')}
        </a>
    );
    const settings = (
        <Link to={`${base}/casos/ajustes`}>
            <Settings2 aria-hidden />
            {t('cases.settings.open')}
        </Link>
    );
    const exports = canExport && first !== undefined && !never;

    return (
        <div>
            <PageHeader
                title={t('cases.title')}
                description={t('cases.description')}
                actions={
                    <>
                        {phone ? null : (
                            <>
                                {canManage ? (
                                    <Button asChild variant="ghost">
                                        {settings}
                                    </Button>
                                ) : null}
                                {exports ? (
                                    <Button asChild variant="outline">
                                        {record}
                                    </Button>
                                ) : null}
                            </>
                        )}
                        {never ? null : start}
                        {phone && (exports || canManage) ? (
                            <MoreMenu label={t('cases.more')}>
                                {exports ? <DropdownMenuItem asChild>{record}</DropdownMenuItem> : null}
                                {canManage ? <DropdownMenuItem asChild>{settings}</DropdownMenuItem> : null}
                            </MoreMenu>
                        ) : null}
                    </>
                }
            />
            <StaleLine query={list} />
            {blocked ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {!blocked && !never ? (
                <div className="igr:mb-3 igr:space-y-3">
                    {first ? <Figures figures={first.figures} days={filters.days} base={base} /> : <Skeleton className="igr:h-21 igr:rounded-xl" />}
                    <ChipGroup label={t('cases.states.label')} scroll>
                        {CASE_STATES.map((s) => (
                            <Chip key={s} pressed={filters.state === s} count={first ? formatNumber(first.totals[s], workspace.locale) : undefined} onClick={() => set({ state: s })}>
                                {t(`cases.states.${s}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <div className="igr:relative igr:min-w-0 igr:flex-1 igr:sm:max-w-sm">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input type="search" className="igr:pl-9" aria-label={t('cases.search')} placeholder={t(phone ? 'cases.searchPhone' : 'cases.searchShort')} maxLength={120} value={text} onChange={(e) => setText(e.target.value)} />
                        </div>
                        <Select aria-label={t('cases.periods.label')} className="igr:w-auto igr:shrink-0" value={String(filters.days)} onChange={(e) => set({ days: parsePeriod(e.target.value) })}>
                            {CASE_PERIODS.map((d) => (
                                <option key={d} value={d}>
                                    {t(`cases.periods.${phone ? 'short.' : ''}${d}`)}
                                </option>
                            ))}
                        </Select>
                    </div>
                </div>
            ) : null}
            {list.isPending && !blocked ? <Loading /> : null}
            {first !== undefined && rows.length === 0 ? (
                never ? (
                    <EmptyState
                        icon={LifeBuoy}
                        title={t('cases.never.title')}
                        description={t('cases.never.description')}
                        action={start}
                        secondary={
                            canManage ? (
                                <Button asChild variant="outline">
                                    <Link to={`${base}/casos/formulario`}>
                                        <FileText aria-hidden />
                                        {t('cases.never.page')}
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <EmptyState size="compact" icon={q !== '' ? Search : Check} title={q !== '' ? t('cases.noResults', { q }) : t(`cases.empty.${filters.state}`)} />
                )
            ) : null}
            {rows.length > 0 ? (
                <Card className={cn('igr:overflow-hidden igr:transition-opacity', list.isPlaceholderData && 'igr:opacity-60')} aria-busy={list.isPlaceholderData || undefined}>
                    {phone ? <Cards rows={rows} onOpen={look} /> : <Rows rows={rows} open={open} onOpen={look} />}
                </Card>
            ) : null}
            {list.hasNextPage ? (
                <div className="igr:mt-3 igr:flex igr:justify-center">
                    <Button variant="ghost" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                        {t('cases.showMore')}
                    </Button>
                </div>
            ) : null}
            <CaseHost rows={rows} />
            <LazyNewCaseDialog open={creating} onOpenChange={setCreating} onOpened={(c) => look(c.id)} onSee={look} />
        </div>
    );
}

/** Cuántos siguen abiertos, cuántos se resolvieron, cuántos a tiempo y cuánto tardan. Cada una lleva a sus casos. */
function Figures({ figures: f, days, base }: { figures: CaseFigures; days: CasePeriod; base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const number = (n: number) => formatNumber(n, workspace.locale);
    const period = days === DEFAULT_CASE_PERIOD ? '' : `&dias=${days}`;
    return (
        <FigureStrip label={t('cases.figures.label')} className="igr:rounded-xl igr:shadow-xs">
            <FigureItem
                size="lg"
                label={t('cases.figures.open')}
                value={number(f.open)}
                hint={f.late > 0 ? <span className="igr:font-medium igr:text-destructive">{t('cases.figures.late', { count: f.late })}</span> : f.open > 0 ? t('cases.figures.noneLate') : undefined}
                to={`${base}/casos?estado=${f.late > 0 ? 'late' : 'open'}${period}`}
            />
            <FigureItem size="lg" label={t('cases.figures.resolved')} value={number(f.resolved)} hint={t(`cases.figures.period.${days}`)} to={`${base}/casos?estado=resolved${period}`} />
            <FigureItem
                size="lg"
                label={t('cases.figures.onTime')}
                help={t('cases.figures.onTimeHelp')}
                value={f.resolved > 0 ? formatPercent(f.on_time / f.resolved, workspace.locale) : '—'}
                hint={f.resolved > 0 ? t('cases.figures.onTimeOf', { count: f.on_time, total: number(f.resolved) }) : t('cases.figures.noneYet')}
            />
            <FigureItem
                size="lg"
                label={t('cases.figures.took')}
                value={f.days === null ? '—' : f.days === 0 ? t('cases.figures.sameDay') : formatNumber(f.days, workspace.locale)}
                hint={f.days === null ? t('cases.figures.noneYet') : f.days === 0 ? undefined : t('cases.figures.days', { count: f.days })}
            />
        </FigureStrip>
    );
}

/** Quién lo tiene: la persona, su equipo, o nadie. Uno que ya no atiende se señala para que alguien lo tome. */
function Owner({ c, compact = false }: { c: CaseRow; compact?: boolean }) {
    const { t } = useTranslation();
    if (c.owner === null) {
        return <span className="igr:truncate igr:text-muted-foreground">{c.team?.name ?? t('cases.unassigned')}</span>;
    }
    return (
        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-2">
            <Avatar name={c.owner.name} seed={c.owner.id} size="xs" />
            <span className="igr:min-w-0">
                <span className="igr:block igr:truncate">{c.owner.name ?? t('cases.someone')}</span>
                {!c.owner.here ? <span className="igr:block igr:text-caption igr:font-medium igr:text-warning">{t('cases.ownerGone')}</span> : c.team && !compact ? <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{c.team.name}</span> : null}
            </span>
        </span>
    );
}

/** Los abiertos dicen cuánto falta; los cerrados, cómo terminaron. */
function Due({ c }: { c: CaseRow }) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    return (
        <>
            {c.status !== 'cancelled' ? <span className="igr:block igr:whitespace-nowrap">{c.resolved_at !== null ? t('cases.resolvedOn', { day: caseDay(dayOf(c.resolved_at, clock.timeZone), clock) }) : caseDay(c.due_on, clock)}</span> : null}
            <CaseDeadline c={c} className="igr:block igr:text-caption" />
        </>
    );
}

function Rows({ rows, open, onOpen }: { rows: CaseRow[]; open: string | null; onOpen: (id: string) => void }) {
    const { t } = useTranslation();
    return (
        <Table aria-label={t('cases.title')}>
            <THead>
                <TR>
                    <TH>{t('cases.cols.case')}</TH>
                    <TH>{t('cases.cols.customer')}</TH>
                    <TH>{t('cases.cols.status')}</TH>
                    <TH>{t('cases.cols.owner')}</TH>
                    <TH>{t('cases.cols.due')}</TH>
                </TR>
            </THead>
            <TBody>
                {rows.map((c) => (
                    <TR key={c.id} className={cn('igr:cursor-pointer', open === c.id && 'igr:bg-brand-soft/50 igr:hover:bg-brand-soft/70')} onClick={() => onOpen(c.id)}>
                        <TD className="igr:w-[42%] igr:max-w-80">
                            <button
                                type="button"
                                className="igr:block igr:max-w-full igr:truncate igr:text-left igr:font-medium igr:outline-none igr:hover:underline igr:focus-visible:underline"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    onOpen(c.id);
                                }}
                            >
                                {c.title}
                            </button>
                            <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                                <span className="igr:truncate">
                                    <span className="igr:tabular-nums">{c.number}</span> · {t(`cases.kinds.${c.kind}`)}
                                    {aboutText(c, t)}
                                </span>
                                {c.news !== null ? (
                                    <Badge variant="info" className="igr:shrink-0">
                                        {t(`cases.news.${c.news}`)}
                                    </Badge>
                                ) : null}
                            </p>
                        </TD>
                        <TD className="igr:max-w-48">
                            <span className="igr:block igr:truncate">{c.contact?.name ?? c.contact?.phone ?? t('cases.erased')}</span>
                            {c.contact?.name && c.contact.phone ? <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{c.contact.phone}</span> : null}
                        </TD>
                        <TD>
                            <CaseStatusBadge c={c} />
                            {c.steps && c.status !== 'cancelled' ? <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{t('cases.stepsOf', c.steps)}</span> : null}
                        </TD>
                        <TD className="igr:max-w-44">
                            <Owner c={c} />
                        </TD>
                        <TD>
                            <Due c={c} />
                        </TD>
                    </TR>
                ))}
            </TBody>
        </Table>
    );
}

/** En el celular, una tarjeta por caso: qué pasó, de quién es y cuánto falta. */
function Cards({ rows, onOpen }: { rows: CaseRow[]; onOpen: (id: string) => void }) {
    const { t } = useTranslation();
    return (
        <ul className="igr:divide-y">
            {rows.map((c) => (
                <li key={c.id}>
                    <button type="button" className="igr:block igr:w-full igr:space-y-1 igr:px-4 igr:py-3 igr:text-left igr:hover:bg-muted/40 igr:active:bg-muted/60" onClick={() => onOpen(c.id)}>
                        <span className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            <span className="igr:min-w-0 igr:truncate">
                                <span className="igr:tabular-nums">{c.number}</span> · {t(`cases.kinds.${c.kind}`)}
                                {aboutText(c, t)}
                            </span>
                            <CaseStatusBadge c={c} className="igr:shrink-0" />
                        </span>
                        <span className="igr:line-clamp-2 igr:text-body igr:font-medium">{c.title}</span>
                        <span className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:text-support">
                            <span className="igr:min-w-0">
                                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                                    <span className="igr:truncate igr:text-muted-foreground">{c.contact?.name ?? c.contact?.phone ?? t('cases.erased')}</span>
                                    {c.news !== null ? (
                                        <Badge variant="info" className="igr:shrink-0">
                                            {t(`cases.news.${c.news}`)}
                                        </Badge>
                                    ) : null}
                                </span>
                                <CaseDeadline c={c} className="igr:block" />
                            </span>
                            {c.owner ? <Avatar name={c.owner.name} seed={c.owner.id} size="sm" className={c.owner.here ? undefined : 'igr:opacity-50'} /> : <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{c.team?.name ?? t('cases.unassigned')}</span>}
                            {c.owner ? <span className="igr:sr-only">{c.owner.here ? t('cases.ownerIs', { name: c.owner.name ?? t('cases.someone') }) : t('cases.ownerGone')}</span> : null}
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}

function Loading() {
    return (
        <Card className="igr:divide-y" aria-busy>
            {[0, 1, 2, 3].map((i) => (
                <div key={i} className="igr:flex igr:items-center igr:justify-between igr:gap-4 igr:px-4 igr:py-3 igr:sm:px-5">
                    <div className="igr:min-w-0 igr:flex-1 igr:space-y-2">
                        <Skeleton className="igr:h-4 igr:w-64 igr:max-w-full" />
                        <Skeleton className="igr:h-3 igr:w-32" />
                    </div>
                    <Skeleton className="igr:h-5 igr:w-24" />
                </div>
            ))}
        </Card>
    );
}
