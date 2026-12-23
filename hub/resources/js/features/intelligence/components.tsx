import { ArrowDownRight, ArrowUpRight, Minus, Sparkles, Table2 } from 'lucide-react';
import { useState } from 'react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { changeTone } from '@/components/ui/stat-card';
import { TBody, TD, TH, THead, TR, Table } from '@/components/ui/table';
import { Tooltip } from '@/components/ui/tooltip';
import { BarList, TrendChart } from '@/features/analytics/components/charts';
import { delta, useFormatters } from '@/features/analytics/format';
import type { Formatters } from '@/features/analytics/format';
import { cn } from '@/lib/cn';
import type { AiSource, AskColumn, AskResult } from './api';
import { chartUnit, dimensionValue, parseMarkdown } from './logic';

/** «Escrito con IA», en el violeta de lo que hace la IA, o «Sin IA» en texto: todo texto generado se marca (inteligencia.md §6.1). */
export function SourceBadge({ source, reason }: { source: AiSource | null | undefined; reason?: string | undefined }) {
    const { t } = useTranslation();
    if (source === 'ai') {
        return (
            <Tooltip content={t('intelligence.source.aiHelp')}>
                <Badge className="igr:border-ai-line igr:bg-ai-soft igr:text-ai" tabIndex={0}>
                    <Sparkles className="igr:size-3 igr:text-ai-icon" aria-hidden />
                    {t('intelligence.source.ai')}
                </Badge>
            </Tooltip>
        );
    }
    return (
        <Tooltip content={reason ? t(`intelligence.fallback.${reason}`, { defaultValue: t('intelligence.source.fallbackHelp') }) : t('intelligence.source.fallbackHelp')}>
            <span
                tabIndex={0}
                className="igr:cursor-help igr:rounded-sm igr:text-caption igr:text-muted-foreground igr:underline igr:decoration-dotted igr:underline-offset-2 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none"
            >
                {t('intelligence.source.fallback')}
            </span>
        </Tooltip>
    );
}

/** Markdown mínimo de los informes (párrafos, listas y negritas), siempre como texto. */
export function Markdown({ body }: { body: string }) {
    return (
        <div className="igr:max-w-prose igr:space-y-3 igr:text-body">
            {parseMarkdown(body).map((block, i) =>
                block.kind === 'list' ? (
                    <ul key={i} className="igr:list-disc igr:space-y-1 igr:pl-5">
                        {block.lines.map((line, j) => (
                            <li key={j}>
                                {line.map((part, k) => (part.bold ? <strong key={k}>{part.text}</strong> : <span key={k}>{part.text}</span>))}
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p key={i}>
                        {block.lines.map((line, j) => (
                            <span key={j} className="igr:block">
                                {line.map((part, k) => (part.bold ? <strong key={k}>{part.text}</strong> : <span key={k}>{part.text}</span>))}
                            </span>
                        ))}
                    </p>
                ),
            )}
        </div>
    );
}

function cell(fmt: Formatters, t: TFunction, column: AskColumn, value: string | number | null | undefined): string {
    if (column.kind === 'dimension') {
        if (column.key === 'date' && typeof value === 'string') return fmt.date(value);
        const shown = dimensionValue(column.key, value);
        return 'text' in shown ? shown.text : t(shown.key, { defaultValue: shown.fallback || t('intelligence.ask.noValue') });
    }
    return fmt.byUnit(chartUnit(column.unit), value === null || value === undefined ? null : Number(value));
}

/** El cambio frente al periodo anterior, con flecha y texto (nunca el color solo). `versus`: contra qué, o null si ya lo dice el título de la franja. */
export function Change({ value, previous, unit, fmt, versus }: { value: number | null; previous: number | null; unit: ReturnType<typeof chartUnit>; fmt: Formatters; versus?: string | null }) {
    const { t } = useTranslation();
    const change = delta(value, previous, unit);
    const tone = changeTone(change, 'up', unit === 'ratio' ? 0.0005 : 0.005);
    if (change === null || tone === null) {
        return null;
    }
    const Arrow = tone === 'flat' ? Minus : change > 0 ? ArrowUpRight : ArrowDownRight;
    return (
        <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-x-1.5">
            <span className={cn('igr:inline-flex igr:items-center igr:gap-0.5 igr:font-medium igr:tabular-nums', tone === 'good' && 'igr:text-success', tone === 'bad' && 'igr:text-destructive')}>
                <Arrow className="igr:size-3.5" aria-hidden />
                {unit === 'ratio' ? t('common.changePoints', { points: fmt.points(change * 100) }) : fmt.change(change, 1)}
            </span>
            {versus === undefined ? t('analytics.tile.vs.previous') : versus}
        </span>
    );
}

/** Las filas de una tabla antes de «Ver las N filas»: noventa días seguidos no son una respuesta. En una tarjeta de dos por fila, menos. */
const ROWS = { full: 12, compact: 6 };

/** Las cifras, el gráfico y la tabla de una respuesta: salen de los datos, nunca del modelo. */
export function AnswerResult({ result, granularity = 'day', compact = false }: { result: AskResult; granularity?: string | undefined; compact?: boolean }) {
    const { t } = useTranslation();
    const fmt = useFormatters();
    const [showTable, setShowTable] = useState(result.visual === 'table');
    const [all, setAll] = useState(false);
    const metrics = result.columns.filter((c) => c.kind === 'metric');
    const dims = result.columns.filter((c) => c.kind === 'dimension');
    const first = metrics[0];
    const dim = dims[0];
    const chart = first !== undefined && !showTable ? (result.visual === 'line' ? 'line' : result.visual === 'bar' && dim !== undefined ? 'bar' : null) : null;
    const max = ROWS[compact ? 'compact' : 'full'];
    const rows = all ? result.rows : result.rows.slice(0, max);
    const change = (m: AskColumn) => (result.compare_totals ? <Change value={result.totals[m.key] ?? null} previous={result.compare_totals[m.key] ?? null} unit={chartUnit(m.unit)} fmt={fmt} /> : null);
    const figure = (m: AskColumn) => fmt.byUnit(chartUnit(m.unit), result.totals[m.key] ?? null);

    return (
        <div className="igr:grid igr:min-w-0 igr:gap-4">
            {first !== undefined && metrics.length === 1 ? (
                <div className="igr:grid igr:gap-0.5">
                    <p className="igr:text-caption igr:text-muted-foreground">{first.label}</p>
                    <p className="igr:text-figure igr:font-semibold igr:tabular-nums">{figure(first)}</p>
                    <p className="igr:text-caption igr:text-muted-foreground igr:empty:hidden">{change(first)}</p>
                </div>
            ) : metrics.length > 1 ? (
                <FigureStrip>
                    {metrics.map((m) => (
                        <FigureItem key={m.key} label={m.label} value={figure(m)} hint={change(m)} />
                    ))}
                </FigureStrip>
            ) : null}
            {result.rows.length > 0 && result.visual !== 'kpi' ? (
                <div className="igr:grid igr:min-w-0 igr:gap-2">
                    {result.visual !== 'table' ? (
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{(result.visual === 'line' ? [first?.label] : [first?.label, dim?.label]).filter(Boolean).join(' · ')}</p>
                            <Button variant="ghost" size="sm" className="igr:-mr-2.5" onClick={() => setShowTable((v) => !v)} aria-pressed={showTable}>
                                <Table2 aria-hidden />
                                {showTable ? t('intelligence.ask.showChart') : t('intelligence.ask.showTable')}
                            </Button>
                        </div>
                    ) : null}
                    {chart === 'line' && first ? (
                        <TrendChart
                            data={result.rows.map((r): Record<string, string | number | null> & { date: string } => ({ ...r, date: String(r.date ?? '') }))}
                            metric={first.key}
                            label={first.label}
                            unit={chartUnit(first.unit)}
                            granularity={granularity === 'week' || granularity === 'month' ? granularity : 'day'}
                            fmt={fmt}
                            height={220}
                        />
                    ) : chart === 'bar' && first && dim ? (
                        <BarList rows={result.rows} label={(r) => cell(fmt, t, dim, r[dim.key])} value={(r) => Number(r[first.key] ?? 0)} format={(v) => fmt.byUnit(chartUnit(first.unit), v)} max={max} />
                    ) : (
                        <div className="igr:overflow-hidden igr:rounded-lg igr:border">
                            <Table>
                                <THead>
                                    <TR>
                                        {result.columns.map((c) => (
                                            <TH key={c.key} className={c.kind === 'metric' ? 'igr:text-right' : undefined}>
                                                {c.label}
                                            </TH>
                                        ))}
                                    </TR>
                                </THead>
                                <TBody>
                                    {rows.map((r, i) => (
                                        <TR key={i}>
                                            {result.columns.map((c) => (
                                                <TD key={c.key} className={c.kind === 'metric' ? 'igr:text-right igr:tabular-nums' : undefined}>
                                                    {cell(fmt, t, c, r[c.key])}
                                                </TD>
                                            ))}
                                        </TR>
                                    ))}
                                </TBody>
                            </Table>
                            {result.rows.length > max ? (
                                <div className="igr:border-t igr:px-1.5 igr:py-1">
                                    <Button variant="ghost" size="sm" onClick={() => setAll((v) => !v)} aria-expanded={all}>
                                        {all ? t('intelligence.ask.fewerRows') : t('intelligence.ask.allRows', { count: result.rows.length })}
                                    </Button>
                                </div>
                            ) : null}
                        </div>
                    )}
                </div>
            ) : null}
        </div>
    );
}
