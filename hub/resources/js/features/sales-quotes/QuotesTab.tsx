import { Check, FileText, Files, Plus, Search, Settings2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { type QuoteListFilters, useQuoteList } from './api';
import { dayName, daysTo } from './dates';
import { DEFAULT_PERIOD, DEFAULT_STATE, monthName, parsePeriod, parseState, sumText, TODO_STATES, visibleStates } from './list';
import { useQuoteSheet } from './open';
import { QuickActions, QuoteLink } from './QuoteLine';
import { isWaiting } from './state';
import { StateBadge } from './StateText';
import { TemplatesDialog } from './TemplatesDialog';
import { LIST_PERIODS, type QuoteRow } from './types';

/** Los filtros en la dirección. No chocan con los del tablero y la lista de leads, que están en la misma pantalla. */
const PARAMS = { state: 'estado', period: 'periodo', owner: 'asesor', q: 'buscar' } as const;

/**
 * Embudo → Cotizaciones (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): cuántas esperan respuesta y por cuánto, cuáles se vencen ya, cuánto se
 * aceptó en el mes, y todas por estado. Cada cifra lleva a las filas que suma. Tocar una la abre encima, sin perder la lista.
 */
export function QuotesTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageServices');
    const sheet = useQuoteSheet();
    const [params, setParams] = useSearchParams();
    const [text, setText] = useState(params.get(PARAMS.q) ?? '');
    const [templates, setTemplates] = useState(false);
    const q = useDebounced(text.trim(), 350);
    const filters: QuoteListFilters = { state: parseState(params.get(PARAMS.state)), period: parsePeriod(params.get(PARAMS.period)), owner: params.get(PARAMS.owner), q };
    const list = useQuoteList(workspace.id, filters);

    /** La misma pantalla con otro filtro; `state: null` vuelve al de siempre. */
    const withParams = (next: Partial<Record<keyof typeof PARAMS, string | null>>): URLSearchParams => {
        const p = new URLSearchParams(params);
        for (const [key, value] of Object.entries(next)) {
            const name = PARAMS[key as keyof typeof PARAMS];
            if (value === null || value === '' || (key === 'state' && value === DEFAULT_STATE) || (key === 'period' && value === DEFAULT_PERIOD)) p.delete(name);
            else p.set(name, value);
        }
        return p;
    };
    const set = (next: Parameters<typeof withParams>[0]) => setParams(withParams(next), { replace: true });
    // Lo buscado queda en la dirección: volver del chat deja la lista como estaba.
    useEffect(() => {
        if ((params.get(PARAMS.q) ?? '') === q) return;
        const p = new URLSearchParams(params);
        if (q !== '') p.set(PARAMS.q, q);
        else p.delete(PARAMS.q);
        setParams(p, { replace: true });
    }, [q, params, setParams]);

    const { locale } = workspace;
    const first = list.data?.pages[0];
    const totals = first?.totals;
    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    const people = first?.people ?? [];
    // Nunca ha cotizado: no hay nada que buscar ni que filtrar.
    const never = first !== undefined && !first.any && q === '';
    const to = (next: Parameters<typeof withParams>[0]) => `?${withParams(next).toString()}`;
    const count = (n: number) => t('quoteList.count', { count: n });

    const buttons = (
        <>
            <Button variant="outline" onClick={() => setTemplates(true)}>
                <Files aria-hidden />
                {t('quoteList.templates.open')}
            </Button>
            {canManage ? (
                <Button variant="outline" size="icon" asChild>
                    <Link to="?tab=ajustes&ver=cotizaciones" aria-label={t('quoteList.settings.open')} title={t('quoteList.settings.open')}>
                        <Settings2 aria-hidden />
                    </Link>
                </Button>
            ) : null}
        </>
    );

    return (
        <div className="igr:space-y-4">
            <StaleLine query={list} />
            {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {list.isPending ? <Loading /> : null}
            {first !== undefined && never ? (
                <EmptyState
                    icon={FileText}
                    title={t('quoteList.never.title')}
                    description={t('quoteList.never.help')}
                    action={
                        <Button onClick={sheet.pick}>
                            <Plus aria-hidden />
                            {t('quoteList.new')}
                        </Button>
                    }
                    secondary={buttons}
                />
            ) : null}
            {first !== undefined && !never && totals ? (
                <>
                    <Card className="igr:overflow-hidden">
                        <FigureStrip label={t('quoteList.figures.label')} bleed className="igr:border-t-0">
                            <FigureItem size="lg" label={t('quoteList.figures.waiting')} value={sumText(totals.waiting, first.currency, locale)} hint={count(totals.waiting.count)} to={to({ state: 'waiting' })} />
                            <FigureItem
                                size="lg"
                                label={t('quoteList.figures.expiring')}
                                value={sumText(totals.expiring, first.currency, locale)}
                                hint={count(totals.expiring.count)}
                                tone={totals.expiring.count > 0 ? 'warning' : undefined}
                                to={to({ state: 'expiring' })}
                            />
                            <FigureItem
                                size="lg"
                                label={t('quoteList.figures.month', { month: monthName(locale, workspace.timezone) })}
                                value={sumText(first.month, first.currency, locale)}
                                hint={count(first.month.count)}
                                tone={first.month.count > 0 ? 'success' : undefined}
                                to={to({ state: 'accepted', period: 'month' })}
                            />
                        </FigureStrip>
                    </Card>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <div className="igr:relative igr:min-w-0 igr:flex-1 igr:basis-full igr:sm:max-w-sm igr:sm:basis-60">
                            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                            <Input type="search" className="igr:pl-9" aria-label={t('quoteList.search')} placeholder={t('quoteList.searchShort')} maxLength={120} value={text} onChange={(e) => setText(e.target.value)} />
                        </div>
                        {people.length > 1 || filters.owner !== null ? (
                            <Select aria-label={t('quoteList.owner')} className="igr:w-auto igr:max-w-full" value={filters.owner ?? ''} onChange={(e) => set({ owner: e.target.value })}>
                                <option value="">{t('quoteList.everyone')}</option>
                                {people.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </Select>
                        ) : null}
                        {TODO_STATES.includes(filters.state) ? null : (
                            <Select aria-label={t('quoteList.period')} className="igr:w-auto" value={filters.period} onChange={(e) => set({ period: e.target.value })}>
                                {LIST_PERIODS.map((p) => (
                                    <option key={p} value={p}>
                                        {t(`quoteList.periods.${p}`)}
                                    </option>
                                ))}
                            </Select>
                        )}
                        <div className="igr:flex igr:w-full igr:flex-wrap igr:justify-end igr:gap-2 igr:sm:w-auto igr:sm:flex-1">
                            {buttons}
                            <Button onClick={sheet.pick}>
                                <Plus aria-hidden />
                                {t('quoteList.new')}
                            </Button>
                        </div>
                    </div>
                    <ChipGroup label={t('quoteList.stateLabel')} scroll>
                        {visibleStates(totals, filters.state).map((s) => (
                            <Chip key={s} pressed={filters.state === s} count={formatNumber(totals[s].count, locale)} onClick={() => set({ state: s })}>
                                {t(`quoteList.states.${s}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                    {rows.length === 0 ? (
                        <EmptyState size="compact" icon={Check} title={q !== '' ? t('quoteList.noResults') : t(`quoteList.empty.${filters.state}`)} />
                    ) : (
                        <Card className={cn('igr:overflow-hidden igr:transition-opacity', list.isPlaceholderData && 'igr:opacity-60')} aria-busy={list.isPlaceholderData}>
                            <ul className="igr:divide-y" data-testid="quotes-list">
                                {rows.map((row) => (
                                    <Row key={row.id} quote={row} team={people.length > 1 && filters.owner === null} />
                                ))}
                            </ul>
                        </Card>
                    )}
                    {list.hasNextPage ? (
                        <div className="igr:flex igr:justify-center">
                            <Button variant="ghost" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                                {t('quoteList.more')}
                            </Button>
                        </div>
                    ) : null}
                </>
            ) : null}
            {templates ? <TemplatesDialog onClose={() => setTemplates(false)} /> : null}
        </div>
    );
}

function Loading() {
    const { t } = useTranslation();
    return (
        <div role="status" aria-label={t('common.loading')} className="igr:space-y-4">
            <Skeleton className="igr:h-24 igr:rounded-xl" />
            <Skeleton className="igr:h-9 igr:max-w-lg" />
            <Card className="igr:divide-y">
                {[0, 1, 2, 3].map((i) => (
                    <div key={i} className="igr:space-y-2 igr:px-4 igr:py-3.5 igr:sm:px-5">
                        <Skeleton className="igr:h-4 igr:w-44" />
                        <Skeleton className="igr:h-4 igr:w-64 igr:max-w-full" />
                    </div>
                ))}
            </Card>
        </div>
    );
}

/** Una cotización: de quién es, en qué va, cuánto vale y lo que sigue. Toda la fila la abre. */
function Row({ quote: q, team }: { quote: QuoteRow; team: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const left = isWaiting(q) && q.valid_until !== null ? daysTo(q.valid_until, workspace.timezone) : null;
    const until = left === null || q.valid_until === null ? null : left <= 0 ? t('quoteList.until.today') : left === 1 ? t('quoteList.until.tomorrow') : t('quoteList.until.day', { day: dayName(q.valid_until, workspace.locale) });
    return (
        <li className="igr:relative igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-1 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-muted/40 igr:sm:px-5 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,17rem)_8.5rem_17.5rem]">
            <div className="igr:min-w-0">
                <QuoteLink quote={q} className="igr:block igr:truncate igr:text-body igr:font-medium igr:after:absolute igr:after:inset-0">
                    {q.contact?.name ?? q.contact?.phone ?? t('quoteList.noName')}
                </QuoteLink>
                <p className="igr:truncate igr:text-support igr:text-muted-foreground">
                    {[q.name, q.title !== null && q.number !== null ? t('quoteList.number', { number: q.number }) : null, team ? q.owner?.name : null].filter(Boolean).join(' · ')}
                </p>
            </div>
            <p className="igr:text-right igr:text-body igr:font-semibold igr:tabular-nums igr:lg:order-3">{formatMoney(q.total, q.currency, workspace.locale)}</p>
            <div className="igr:col-span-2 igr:text-caption igr:text-muted-foreground igr:lg:order-2 igr:lg:col-span-1">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <StateBadge quote={q} />
                </p>
                {until !== null ? <p className={cn('igr:mt-1', left !== null && left <= 1 && 'igr:font-medium igr:text-warning')}>{until}</p> : null}
            </div>
            <div className="igr:relative igr:col-span-2 igr:mt-1 igr:flex igr:flex-wrap igr:gap-1.5 igr:empty:hidden igr:lg:order-4 igr:lg:col-span-1 igr:lg:mt-0 igr:lg:justify-end">
                <QuickActions quote={q} />
            </div>
        </li>
    );
}
