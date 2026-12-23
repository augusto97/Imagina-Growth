import { ChevronRight, Download, FileChartColumn, RefreshCw, Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK } from '@/components/ui/card';
import { DraftReportBadge, SendDraftDialog } from '@/components/ui/draft-report';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { type ReportSummary, clientReportPdfUrl, useGenerateClientReport, useResendClientReport } from '@/features/agency/api';
import { useFormatters } from '@/features/analytics/format';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatPeriod } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { Change } from './components';
import { MonthlyDocument } from './MonthlyDocument';
import { ReportDelivery, SentStatus } from './ReportFrame';
import { WeeklyReports, WeeklyToolbar } from './ReportsPage';
import { type MonthlyReportsIndex, useMonthlyPreview, useMonthlyReport, useMonthlyReports } from './reportsApi';

/*
 * Resultados → Informes: lo que le llega al dueño sin entrar al panel. El mensual con marca (el dinero que generó la
 * plataforma, para compartir: vista previa, PDF y a quién llega) y el semanal del analista (sus cifras y qué hacer).
 * `?tipo=semanal` abre el semanal, `?informe=` uno anterior y `#correo` el interruptor de cada persona; `inteligencia/informes` es la
 * misma página. En la v5 (0.84.0) el informe va primero y cada cifra, una vez.
 */
const KINDS = ['mensual', 'semanal'] as const;
type Kind = (typeof KINDS)[number];

export function InformesPage({ defaultKind = 'mensual' }: { defaultKind?: Kind }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [search, setSearch] = useSearchParams();
    const raw = search.get('tipo');
    const kind: Kind = (KINDS as readonly string[]).includes(raw ?? '') ? (raw as Kind) : defaultKind;
    const index = useMonthlyReports(workspace.id);
    const setKind = (next: string) => {
        const p = new URLSearchParams();
        p.set('tipo', next);
        setSearch(p, { replace: true });
    };

    return (
        <>
            <PageHeader title={t('intelligence.hub.title')} description={t('intelligence.hub.description')} icon={FileChartColumn} tone="emerald" />
            <Tabs value={kind} onValueChange={setKind}>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-3">
                    <TabsList>
                        <TabsTrigger value="mensual">{t('intelligence.hub.monthly')}</TabsTrigger>
                        <TabsTrigger value="semanal">{t('intelligence.hub.weekly')}</TabsTrigger>
                    </TabsList>
                    {kind === 'semanal' ? <WeeklyToolbar /> : <GenerateLastMonth />}
                </div>
                <TabsContent value="mensual" className="igr:mt-4 igr:space-y-6">
                    <StaleLine query={index} />
                    {blockedByError(index) ? (
                        <ErrorState error={index.error} onRetry={() => void index.refetch()} />
                    ) : index.data ? (
                        <MonthlyTab index={index.data} />
                    ) : (
                        <Skeleton className="igr:h-96 igr:rounded-xl" />
                    )}
                </TabsContent>
                <TabsContent value="semanal" className="igr:mt-4 igr:space-y-6">
                    <WeeklyReports />
                    {index.data ? <ReportDelivery kind="weekly" index={index.data} /> : null}
                </TabsContent>
            </Tabs>
        </>
    );
}

/** `inteligencia/informes` (la URL de siempre de los informes del analista): la misma pantalla en la pestaña semanal. */
export function WeeklyInformesPage() {
    return <InformesPage defaultKind="semanal" />;
}

/** Genera (o vuelve a armar) el informe del último mes completo y lo abre. */
function useGenerateLast(lastMonth: string) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [search, setSearch] = useSearchParams();
    const generate = useGenerateClientReport(workspace.id);
    const run = () =>
        generate.mutate(
            { month: lastMonth, send: false },
            {
                onSuccess: (res) => {
                    toast.success(t('intelligence.hub.generatedOk'));
                    const next = new URLSearchParams(search);
                    next.set('informe', res.report.id);
                    setSearch(next, { replace: true });
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );
    return { run, busy: generate.isPending };
}

/** El del último mes no está (el servidor no lo armó): se puede generar, al lado de las pestañas. */
function GenerateLastMonth() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const index = useMonthlyReports(workspace.id).data;
    const last = useGenerateLast(index?.last_month ?? '');
    if (!index?.can_manage || index.reports.length === 0 || index.reports.some((r) => r.period === index.last_month)) {
        return null;
    }
    return (
        <Button variant="outline" loading={last.busy} onClick={last.run}>
            <RefreshCw aria-hidden />
            {t('intelligence.hub.generate', { month: formatPeriod(index.last_month, workspace.locale) })}
        </Button>
    );
}

function MonthlyTab({ index }: { index: MonthlyReportsIndex }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [search] = useSearchParams();
    const { reports, can_manage: canManage, last_month: lastMonth } = index;
    const selectedId = search.get('informe') ?? reports[0]?.id ?? null;
    const detail = useMonthlyReport(workspace.id, selectedId);
    const preview = useMonthlyPreview(workspace.id, selectedId === null);
    const last = useGenerateLast(lastMonth);
    const top = useStepFocus(selectedId ?? '');
    const query = selectedId === null ? preview : detail;
    const report = selectedId === null ? undefined : detail.data;
    const facts = report ? report.facts : preview.data?.facts;

    return (
        <div ref={top} className="igr:space-y-6">
            <StaleLine query={query} />
            {blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : facts === undefined ? (
                <Skeleton className="igr:h-96 igr:rounded-xl" />
            ) : (
                <MonthlyDocument
                    facts={facts}
                    summary={report?.summary ?? null}
                    source={report?.summary_source ?? null}
                    status={
                        report ? (
                            <ReportStatus report={report} />
                        ) : (
                            <>
                                <Badge variant="brand">{t('intelligence.hub.draft')}</Badge>
                                {t('intelligence.hub.previewHelp')}
                            </>
                        )
                    }
                    actions={
                        report ? (
                            <>
                                {canManage && report.period === lastMonth ? (
                                    <Button variant="ghost" loading={last.busy} onClick={last.run} className="igr:max-sm:order-last">
                                        <RefreshCw aria-hidden />
                                        {t('intelligence.hub.refresh')}
                                    </Button>
                                ) : null}
                                {canManage ? <SendReport report={report} /> : null}
                                {report.has_pdf ? (
                                    <Button asChild>
                                        <a href={clientReportPdfUrl(workspace.id, report.id)} target="_blank" rel="noreferrer">
                                            <Download aria-hidden />
                                            {t('intelligence.hub.download')}
                                        </a>
                                    </Button>
                                ) : null}
                            </>
                        ) : canManage ? (
                            <Button loading={last.busy} onClick={last.run}>
                                <RefreshCw aria-hidden />
                                {t('intelligence.hub.generate', { month: facts.mes })}
                            </Button>
                        ) : null
                    }
                />
            )}
            {reports.length > 1 ? <History reports={reports} selectedId={selectedId} /> : null}
            <ReportDelivery kind="monthly" index={index} />
        </div>
    );
}

/** En qué va un informe: borrador (se armó antes de terminar el mes), enviado o sin enviar. */
function ReportStatus({ report }: { report: ReportSummary }) {
    const { workspace } = useWorkspace();
    return report.data_until ? <DraftReportBadge until={report.data_until} locale={workspace.locale} /> : <SentStatus at={report.sent_at} />;
}

/** «Enviar a los dueños»; un mes sin terminar pide confirmar que es un avance. */
function SendReport({ report }: { report: ReportSummary }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const resend = useResendClientReport(workspace.id);
    const [draftOpen, setDraftOpen] = useState(false);
    const send = (draft: boolean) =>
        resend.mutate(
            { report: report.id, draft },
            {
                onSuccess: (res) => {
                    setDraftOpen(false);
                    if (res.sent.count > 0) toast.success(t('intelligence.hub.sentOk', { count: res.sent.count }));
                    else toast.error(t('intelligence.reports.sentNobody'));
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );
    return (
        <>
            <Button variant="outline" loading={resend.isPending} onClick={() => (report.in_progress ? setDraftOpen(true) : send(false))}>
                <Send aria-hidden />
                {report.sent_at && !report.data_until ? t('intelligence.hub.resend') : t('intelligence.hub.send')}
            </Button>
            {draftOpen ? <SendDraftDialog month={report.month} loading={resend.isPending} onCancel={() => setDraftOpen(false)} onConfirm={() => send(true)} /> : null}
        </>
    );
}

/** Los informes guardados: cada fila abre el suyo arriba y deja bajar el PDF. */
function History({ reports, selectedId }: { reports: ReportSummary[]; selectedId: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fmt = useFormatters();
    return (
        <section aria-labelledby="past-reports">
            <h2 id="past-reports" className="igr:mb-3 igr:text-section igr:font-semibold">
                {t('intelligence.hub.history')}
            </h2>
            <Card className="igr:overflow-hidden">
                <ul aria-labelledby="past-reports" className="igr:divide-y">
                    {reports.map((r) => {
                        const month = r.month || formatPeriod(r.period, workspace.locale);
                        const open = r.id === selectedId;
                        return (
                            <li key={r.id} className={cn('igr:flex igr:items-center', open && 'igr:bg-accent/60')}>
                                <Link to={`/w/${workspace.id}/reportes?informe=${r.id}`} replace aria-current={open ? 'true' : undefined} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:min-w-0 igr:flex-1')}>
                                    <span className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                                        <span className="igr:text-body igr:font-medium igr:first-letter:uppercase">{month}</span>
                                        {/* Enviado es lo normal: solo se marca lo que falta. */}
                                        {r.data_until || r.sent_at === null ? <ReportStatus report={r} /> : null}
                                    </span>
                                    <span className="igr:flex igr:shrink-0 igr:flex-col-reverse igr:items-end igr:gap-x-3 igr:text-right igr:sm:flex-row igr:sm:items-baseline">
                                        <span className="igr:text-caption igr:text-muted-foreground igr:empty:hidden">
                                            {r.change_pct === null ? null : <Change value={100 + r.change_pct} previous={100} unit="money" fmt={fmt} versus={null} />}
                                        </span>
                                        <span className="igr:min-w-24 igr:text-body igr:font-medium igr:tabular-nums">{fmt.money(r.generated)}</span>
                                    </span>
                                    <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                </Link>
                                {r.has_pdf ? (
                                    <Button asChild size="icon" variant="ghost" className="igr:mr-2 igr:shrink-0">
                                        <a href={clientReportPdfUrl(workspace.id, r.id)} target="_blank" rel="noreferrer" aria-label={t('intelligence.hub.downloadMonth', { month })} title={t('intelligence.hub.download')}>
                                            <Download aria-hidden />
                                        </a>
                                    </Button>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            </Card>
        </section>
    );
}
