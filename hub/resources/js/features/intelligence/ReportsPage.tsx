import { ChevronRight, Mail, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { CARD_ROW, CARD_ROW_LINK, CARD_ROWS } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Select } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useFormatters } from '@/features/analytics/format';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { daySpan } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type AiReport, useAiReport, useAiReports, useGenerateReport, useSendReport } from './api';
import { Change, Markdown, SourceBadge } from './components';
import { chartUnit } from './logic';
import { AiNote } from './MonthlyDocument';
import { ReportSheet, SentStatus } from './ReportFrame';
import { WeeklyEmpty } from './WeeklyEmpty';

/*
 * El informe de la semana (inteligencia.md §6.2): las cifras de esa semana, lo que escribió la IA y qué hacer. Va dentro de Resultados →
 * Informes (pestaña «Semanal», InformesPage). Sin IA no lleva texto: el de siempre repite las cifras y las recomendaciones (0.84.0).
 */

/** La semana que se ve: la de la URL o la última. */
function useWeek() {
    const { workspace } = useWorkspace();
    const reports = useAiReports(workspace.id);
    const [search, setSearch] = useSearchParams();
    const select = (id: string) => {
        const next = new URLSearchParams(search);
        next.set('informe', id);
        setSearch(next, { replace: true });
    };
    return { reports, select, selectedId: search.get('informe') ?? reports.data?.data[0]?.id ?? null };
}

/** Escribir el de la última semana, o volver a escribirlo si ya está. */
function WriteLastWeek({ again = false, variant }: { again?: boolean; variant: 'default' | 'outline' | 'ghost' }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { select } = useWeek();
    const generate = useGenerateReport(workspace.id);
    return (
        <Button
            variant={variant}
            className={again ? 'igr:max-sm:order-last' : undefined}
            loading={generate.isPending}
            onClick={() =>
                generate.mutate(undefined, {
                    onSuccess: (r) => {
                        select(r.id);
                        toast.success(t('intelligence.reports.generated'));
                    },
                    onError: (err) => toast.error(isApiError(err) ? err.message : t('intelligence.reports.failed')),
                })
            }
        >
            <Sparkles aria-hidden />
            {t(again ? 'intelligence.reports.rewrite' : 'intelligence.reports.generate')}
        </Button>
    );
}

function useWeekTitle() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (r: AiReport) => t('intelligence.reports.week', daySpan(r.period_start, r.period_end, workspace.locale));
}

/** Al lado de las pestañas: elegir la semana y, si la última no se ha escrito, escribirla. */
export function WeeklyToolbar() {
    const { t } = useTranslation();
    const { reports, select, selectedId } = useWeek();
    const canWrite = useCan('useAi');
    const title = useWeekTitle();
    const list = reports.data?.data ?? [];
    if (list.length === 0) {
        return null;
    }
    return (
        <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-2 igr:max-sm:w-full">
            {canWrite && list[0]?.period_start !== reports.data?.last_week ? <WriteLastWeek variant="outline" /> : null}
            {list.length > 1 ? (
                <Select aria-label={t('intelligence.reports.weeks')} value={selectedId ?? ''} onChange={(e) => select(e.target.value)} className="igr:w-auto igr:min-w-0 igr:max-sm:w-full">
                    {list.map((r) => (
                        <option key={r.id} value={r.id}>
                            {title(r)}
                        </option>
                    ))}
                </Select>
            ) : null}
        </div>
    );
}

export function WeeklyReports() {
    const { reports, selectedId } = useWeek();
    const canWrite = useCan('useAi');
    const top = useStepFocus(selectedId ?? '');
    if (blockedByError(reports)) {
        return <ErrorState error={reports.error} onRetry={() => void reports.refetch()} />;
    }
    if (reports.isPending) {
        return <Skeleton className="igr:h-96 igr:rounded-xl" />;
    }
    if (selectedId === null) {
        return <WeeklyEmpty canGenerate={canWrite} action={canWrite ? <WriteLastWeek variant="default" /> : null} />;
    }
    return (
        <div ref={top} className="igr:space-y-3">
            <StaleLine query={reports} />
            <WeekReport id={selectedId} lastWeek={reports.data.last_week} />
        </div>
    );
}

function WeekReport({ id, lastWeek }: { id: string; lastWeek: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const report = useAiReport(workspace.id, id);
    const title = useWeekTitle();
    const canWrite = useCan('useAi');
    const canSend = useCan('manageWorkspace');
    if (blockedByError(report)) return <ErrorState error={report.error} onRetry={() => void report.refetch()} />;
    if (report.isPending) return <Skeleton className="igr:h-96 igr:rounded-xl" />;
    const r = report.data;

    return (
        <>
            <StaleLine query={report} />
            <ReportSheet
                id="weekly-report"
                title={title(r)}
                status={
                    <>
                        <SentStatus at={r.delivered_at} />
                        <SourceBadge source={r.source} reason={r.validation?.fallback_reason} />
                    </>
                }
                actions={
                    <>
                        {canWrite && r.period_start === lastWeek ? <WriteLastWeek again variant="ghost" /> : null}
                        {canSend ? <SendWeek report={r} /> : null}
                    </>
                }
            >
                <WeekFigures report={r} />
                {r.source === 'ai' || !r.facts?.indicadores?.length ? (
                    <div className="igr:border-t igr:p-4 igr:sm:p-5">
                        <Markdown body={r.body} />
                        {r.source === 'ai' ? <AiNote checked={r.validation?.attempts?.at(-1)?.checked} /> : null}
                    </div>
                ) : null}
                <section aria-labelledby="weekly-actions" className="igr:border-t">
                    <h3 id="weekly-actions" className="igr:px-4 igr:pt-4 igr:pb-3 igr:text-support igr:font-semibold igr:sm:px-5">
                        {t('intelligence.reports.actions')}
                    </h3>
                    <ol className={CARD_ROWS}>
                        {r.actions.map((a, i) => (
                            <li key={`${a.ruta}-${i}`}>
                                <Link to={`/w/${workspace.id}/${a.ruta}`} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:items-start')}>
                                    <span className="igr:w-4 igr:shrink-0 igr:text-body igr:text-muted-foreground igr:tabular-nums" aria-hidden>
                                        {i + 1}
                                    </span>
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:text-body igr:font-medium">{a.titulo}</span>
                                        <span className="igr:mt-0.5 igr:block igr:text-support igr:text-muted-foreground">{a.detalle}</span>
                                    </span>
                                    <ChevronRight className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                </Link>
                            </li>
                        ))}
                    </ol>
                </section>
            </ReportSheet>
        </>
    );
}

/** Las cifras de la semana frente a la anterior; lo vendido por los chats va primero, que es la que guía. */
function WeekFigures({ report }: { report: AiReport }) {
    const { t } = useTranslation();
    const fmt = useFormatters();
    const chats = report.facts?.conversaciones;
    const figures = [
        ...(chats ? [{ metrica: 'chats', nombre: t('intelligence.reports.chatSales'), unidad: 'money' as const, semana: chats.semana.vendido, semana_anterior: chats.semana_anterior.vendido }] : []),
        ...(report.facts?.indicadores ?? []),
    ];
    if (figures.length === 0) {
        return null;
    }
    return (
        <section aria-labelledby="weekly-figures" className="igr:border-t">
            <h3 id="weekly-figures" className="igr:px-4 igr:pt-4 igr:pb-3 igr:text-support igr:font-semibold igr:sm:px-5">
                <span>{t('intelligence.reports.figures')}</span> <span className="igr:font-normal igr:text-muted-foreground">{t('intelligence.reports.vsPrevious')}</span>
            </h3>
            <FigureStrip bleed>
                {figures.map((f) => (
                    <FigureItem
                        key={f.metrica}
                        label={f.nombre}
                        value={f.unidad === 'percent' ? fmt.percent(f.semana, 2) : fmt.byUnit(chartUnit(f.unidad), f.semana)}
                        hint={<Change value={f.semana} previous={f.semana_anterior || null} unit={chartUnit(f.unidad)} fmt={fmt} versus={null} />}
                    />
                ))}
            </FigureStrip>
        </section>
    );
}

/** El correo de esa semana a los dueños: «Enviar» si no ha salido, «Reenviar» si ya salió. */
function SendWeek({ report }: { report: AiReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const send = useSendReport(workspace.id);
    return (
        <Button
            variant="outline"
            loading={send.isPending}
            onClick={() =>
                send.mutate(report.id, {
                    onSuccess: (res) => {
                        if (res.recipients > 0) toast.success(t('intelligence.reports.sent', { count: res.recipients }));
                        else toast.error(t('intelligence.reports.sentNobody'));
                    },
                    onError: (err) => toast.error(isApiError(err) ? err.message : t('intelligence.reports.failed')),
                })
            }
        >
            <Mail aria-hidden />
            {t(report.delivered_at ? 'intelligence.reports.resend' : 'intelligence.reports.send')}
        </Button>
    );
}
