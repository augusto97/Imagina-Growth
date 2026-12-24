import { ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useFormatters } from '@/features/analytics/format';
import { useLostReport, useSaveLostReasons } from './api';
import { lostChange } from './lost';
import { LostGroupsDialog } from './LostGroupsDialog';
import type { LostReasonRow, LostReport, LostText } from './types';

const AGENT_FOLLOW_UP = 'bandeja/agente?seccion=atiende&parte=seguimiento';
const REVIVAL_FLOW = 'flujos?biblioteca=lost_lead_revival';

/**
 * Por qué se pierden (0.92.0, docs/diseno/venta-en-el-chat.md §4): cuántos y cuánto dinero por cada motivo, de qué etapa salen y el cambio frente al
 * periodo anterior, con una sugerencia si hay con qué. Cada motivo abre sus leads. Con la lista apagada, invita a prenderla.
 */
export function LostReportCard({ days, pipeline }: { days: number; pipeline: string }) {
    const { workspace } = useWorkspace();
    const report = useLostReport(workspace.id, days, pipeline);
    return (
        <Card className="igr:mt-3 igr:p-4" id="por-que-se-pierden">
            <StaleLine query={report} className="igr:mb-3" />
            {blockedByError(report) ? (
                <ErrorState error={report.error} onRetry={() => void report.refetch()} />
            ) : report.data === undefined ? (
                <Skeleton className="igr:h-48" />
            ) : (
                <Report report={report.data} pipeline={pipeline} />
            )}
        </Card>
    );
}

function Report({ report: r, pipeline }: { report: LostReport; pipeline: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters(r.currency);
    const save = useSaveLostReasons(workspace.id);
    const [grouping, setGrouping] = useState(false);
    const base = `/w/${workspace.id}`;
    const n = (count: number) => ({ count, formatted: fmt.number(count) });
    // Sin ningún valor anotado, el tamaño de cada barra es cuántos fueron.
    const byMoney = Number(r.total.value) > 0;
    const size = (row: LostReasonRow) => (byMoney ? Number(row.value) : row.count);
    const top = Math.max(1, ...r.reasons.map(size));
    const compare = r.before.count > 0;
    const change = (now: number, before: number) => {
        const c = lostChange(now, before, compare);
        return c === null ? null : t(`leadClose.lost.report.${c.key}`, n(c.count));
    };
    // Con la lista apagada no hay nada que separar: se ve lo que escribieron.
    const known = r.on || r.reasons.some((x) => x.key !== null);
    const written = known ? [] : r.reasons.flatMap((x) => x.texts);
    const to = (key: string | null) => {
        const p = new URLSearchParams({ tab: 'lista', status: 'lost', reason: key ?? 'none', closed: String(r.days) });
        if (pipeline) p.set('pipeline', pipeline);
        return `${base}/leads?${p.toString()}`;
    };
    return (
        <>
            <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-3 igr:gap-y-1">
                <h3 className="igr:text-support igr:font-medium">{t('leadClose.lost.report.title')}</h3>
                {r.can_manage && r.on ? (
                    <Link to={`${base}/leads?tab=ajustes#motivos`} className="igr:text-caption igr:text-muted-foreground igr:underline-offset-2 igr:hover:text-foreground igr:hover:underline">
                        {t('leadClose.lost.report.change')}
                    </Link>
                ) : null}
            </div>
            {r.total.count === 0 ? (
                <p className="igr:mt-2 igr:text-support igr:text-muted-foreground">{t('leadClose.lost.report.none')}</p>
            ) : (
                <>
                    <p className="igr:mt-1 igr:text-heading igr:font-semibold igr:tabular-nums">
                        {byMoney ? t('leadClose.lost.report.money', { ...n(r.total.count), value: fmt.money(r.total.value) }) : t('leadClose.lost.report.total', n(r.total.count))}
                    </p>
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {[change(r.total.count, r.before.count), r.no_value > 0 && byMoney ? t('leadClose.lost.report.noValue', n(r.no_value)) : null].filter(Boolean).join(' · ')}
                    </p>
                </>
            )}
            {known && r.total.count > 0 ? (
                <ul className="igr:mt-3 igr:space-y-1" aria-label={t('leadClose.lost.report.title')}>
                    {r.reasons.map((row) => (
                        <li key={row.key ?? 'none'}>
                            <Link
                                to={to(row.key)}
                                className="igr:group igr:-mx-2 igr:block igr:rounded-md igr:px-2 igr:py-2 igr:text-support igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none"
                            >
                                <span className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                                    <span className="igr:min-w-0 igr:font-medium igr:break-words">{row.label}</span>
                                    <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-1 igr:font-medium igr:tabular-nums">
                                        {byMoney ? fmt.money(row.value) : fmt.number(row.count)}
                                        <ChevronRight className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                                    </span>
                                </span>
                                <span className="igr:mt-1 igr:block igr:h-1.5 igr:rounded-full igr:bg-muted" aria-hidden>
                                    <span className={row.key === null ? 'igr:block igr:h-1.5 igr:rounded-full igr:bg-muted-foreground/40' : 'igr:block igr:h-1.5 igr:rounded-full igr:bg-primary'} style={{ width: `${size(row) > 0 ? Math.max(1, (size(row) / top) * 100) : 0}%` }} />
                                </span>
                                <span className="igr:mt-1 igr:block igr:text-caption igr:text-muted-foreground">
                                    {[
                                        t('leadClose.lost.report.total', n(row.count)),
                                        row.stage ? t(row.stage.count === row.count ? 'leadClose.lost.report.allFrom' : 'leadClose.lost.report.mostFrom', { stage: row.stage.label, count: row.count }) : null,
                                        change(row.count, row.before.count),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                                {row.texts.length > 0 ? <Texts texts={row.texts} /> : null}
                            </Link>
                        </li>
                    ))}
                </ul>
            ) : null}
            {written.length > 0 ? <Texts texts={written} /> : null}
            {r.tip ? (
                <Callout
                    tone="brand"
                    className="igr:mt-3"
                    action={
                        r.can_manage ? (
                            <Button size="sm" variant="outline" asChild>
                                <Link to={`${base}/${r.tip.kind === 'follow_up' ? AGENT_FOLLOW_UP : REVIVAL_FLOW}`}>{t(`leadClose.lost.report.tip.${r.tip.kind}_action`)}</Link>
                            </Button>
                        ) : undefined
                    }
                >
                    {t(`leadClose.lost.report.tip.${r.tip.kind}`, { ...n(r.tip.count), share: fmt.percent(r.tip.share, 0) })}
                </Callout>
            ) : null}
            {!r.on && r.can_manage ? (
                <Callout
                    tone="brand"
                    className="igr:mt-3"
                    title={t('leadClose.lost.report.offTitle')}
                    action={
                        <Button
                            size="sm"
                            loading={save.isPending}
                            onClick={() => save.mutate({ on: true }, { onSuccess: () => toast.success(t('leadClose.lost.report.onDone')), onError: (e) => toast.error(errorMessage(e, t)) })}
                        >
                            {t('leadClose.lost.report.turnOn')}
                        </Button>
                    }
                >
                    {t('leadClose.lost.report.offHelp')}
                </Callout>
            ) : null}
            {r.on && r.can_manage && r.to_group > 0 ? (
                <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">
                    {t('leadClose.lost.report.toGroup', n(r.to_group))}{' '}
                    <button
                        type="button"
                        aria-haspopup="dialog"
                        className="igr:rounded igr:font-medium igr:text-foreground igr:underline igr:underline-offset-2 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:pointer-coarse:min-h-10"
                        onClick={() => setGrouping(true)}
                    >
                        {t('leadClose.lost.report.group')}
                    </button>
                </p>
            ) : null}
            {grouping ? <LostGroupsDialog onClose={() => setGrouping(false)} /> : null}
        </>
    );
}

/** Lo que se escribió, con cuántas veces si se repite. */
function Texts({ texts }: { texts: LostText[] }) {
    const { t } = useTranslation();
    const line = texts
        .slice(0, 3)
        .map((x) => `«${x.text}»${x.count > 1 ? ` (${x.count})` : ''}`)
        .join(', ');
    return <span className="igr:mt-0.5 igr:block igr:text-caption igr:break-words igr:text-muted-foreground">{t('leadClose.lost.report.texts', { list: line })}</span>;
}
