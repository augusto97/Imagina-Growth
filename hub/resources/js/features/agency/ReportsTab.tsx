import { Download, Eye, FileText, RefreshCw, Send, SendHorizontal, StickyNote } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DraftReportBadge, SendDraftDialog } from '@/components/ui/draft-report';
import { Input } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import type { AgencyReportRow } from './api';
import { agencyReportPdfUrl, agencyReportPreviewUrl, useAgencyGenerateReport, useAgencyReports, useAgencySendAll, useAgencySendReport } from './api';
import { currentMonth, formatDelta, pendingSends, previousMonth, reviewBadge, sendAllParts } from './model';
import { ReportNoteDialog } from './ReportNoteDialog';

/*
 * Reportes mensuales de todos los clientes (M22), con «Revisar antes de enviar» (0.29.0): la vista previa del PDF de
 * cada cliente, la nota de la agencia para ese mes y «Enviar a todos» con el estado de cada uno. El de un mes sin
 * terminar es un borrador (0.76.0): dice hasta qué día tiene datos y mandarlo pide confirmar.
 */
export function ReportsTab() {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const [month, setMonth] = useState(previousMonth());
    const [noteFor, setNoteFor] = useState<AgencyReportRow | null>(null);
    const [confirmAll, setConfirmAll] = useState(false);
    const [draftFor, setDraftFor] = useState<{ client: string; report: string; month: string } | null>(null);
    const reports = useAgencyReports(workspace.id, month);
    const generate = useAgencyGenerateReport(workspace.id, month);
    const send = useAgencySendReport(workspace.id, month);
    const sendAll = useAgencySendAll(workspace.id, month);
    const locale = i18n.language;
    const phone = useMedia(PHONE_QUERY);
    const onError = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
    const pending = reports.data ? pendingSends(reports.data.clients) : 0;

    const runSend = (client: string, report: string, draft: boolean) =>
        send.mutate(
            { client, report, draft },
            {
                onSuccess: (res) => {
                    setDraftFor(null);
                    toast.success(t('agency.reports.sent_ok', { count: res.sent.count }));
                },
                onError,
            },
        );

    const runSendAll = () =>
        sendAll.mutate(undefined, {
            onSuccess: (res) => {
                setConfirmAll(false);
                const parts = sendAllParts(res.counts).map((p) => t(p.key, { count: p.count }));
                toast.success(t('agency.monthly.sendAll.done'), parts.join(' · ') || undefined);
            },
            onError,
        });

    const badges = (row: AgencyReportRow) => {
        const r = row.report;
        return (
            <div className="igr:flex igr:flex-wrap igr:gap-1">
                {r !== null ? (
                    <Badge variant="secondary">{t(r.summary_source === 'ai' ? 'agency.reports.generated_ai' : 'agency.reports.generated_fallback')}</Badge>
                ) : null}
                {r?.data_until ? <DraftReportBadge until={r.data_until} locale={locale} /> : null}
                {r?.sent_at ? (
                    <Badge variant={r.data_until ? 'outline' : 'success'}>{t('agency.reports.sent', { when: formatRelative(r.sent_at, locale) })}</Badge>
                ) : row.review.status !== 'draft' ? (
                    <Badge variant={reviewBadge(row.review).tone}>{t(reviewBadge(row.review).key)}</Badge>
                ) : null}
                {row.review.note ? <Badge variant="brand">{t('agency.monthly.note.badge')}</Badge> : null}
            </div>
        );
    };
    const actions = (row: AgencyReportRow) => {
        const r = row.report;
        const busy = (generate.isPending && generate.variables.client === row.workspace_id) || (send.isPending && send.variables.client === row.workspace_id);
        return (
            <div className="igr:flex igr:justify-end igr:gap-1.5 igr:max-md:-ml-3 igr:max-md:flex-wrap igr:max-md:justify-start">
                <Button asChild size="sm" variant="ghost">
                    <a href={agencyReportPreviewUrl(workspace.id, row.workspace_id, month)} target="_blank" rel="noreferrer">
                        <Eye aria-hidden />
                        {t('agency.monthly.preview')}
                    </a>
                </Button>
                <Button size="sm" variant="ghost" onClick={() => setNoteFor(row)}>
                    <StickyNote aria-hidden />
                    {t(row.review.note ? 'agency.monthly.note.edit' : 'agency.monthly.note.add')}
                </Button>
                {r?.has_pdf ? (
                    <Button asChild size="sm" variant="ghost">
                        <a href={agencyReportPdfUrl(workspace.id, row.workspace_id, r.id)} target="_blank" rel="noreferrer">
                            <Download aria-hidden />
                            {t('agency.reports.download')}
                        </a>
                    </Button>
                ) : null}
                <Button
                    size="sm"
                    variant="outline"
                    loading={busy && generate.isPending}
                    onClick={() => generate.mutate({ client: row.workspace_id, send: false }, { onSuccess: () => toast.success(t('agency.reports.done')), onError })}
                >
                    <RefreshCw aria-hidden />
                    {t('agency.reports.generate')}
                </Button>
                {r ? (
                    <Button
                        size="sm"
                        variant="soft"
                        disabled={row.owners === 0}
                        loading={busy && send.isPending}
                        onClick={() =>
                            r.in_progress ? setDraftFor({ client: row.workspace_id, report: r.id, month: r.month }) : runSend(row.workspace_id, r.id, false)
                        }
                    >
                        <Send aria-hidden />
                        {r.sent_at && !r.data_until ? t('agency.reports.resend') : t('agency.reports.send')}
                    </Button>
                ) : null}
            </div>
        );
    };

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                <div className="igr:max-w-2xl igr:space-y-1">
                    <p className="igr:text-support igr:text-muted-foreground">{t('agency.reports.intro')}</p>
                    <p className="igr:text-support igr:text-muted-foreground">{t('agency.monthly.intro')}</p>
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                    <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                        {t('agency.reports.month')}
                        <Input type="month" value={month} max={currentMonth()} onChange={(e) => e.target.value && e.target.value <= currentMonth() && setMonth(e.target.value)} className="igr:w-48 igr:md:w-40" />
                    </label>
                    <Button disabled={pending === 0} loading={sendAll.isPending} onClick={() => setConfirmAll(true)}>
                        <SendHorizontal aria-hidden />
                        {t('agency.monthly.sendAll.button')}
                    </Button>
                </div>
            </div>
            {reports.data?.clients.some((c) => c.in_progress) ? <Callout tone="warning">{t('agency.reports.in_progress')}</Callout> : null}
            <StaleLine query={reports} />
            {blockedByError(reports) ? (
                <ErrorState error={reports.error} onRetry={() => void reports.refetch()} />
            ) : reports.isPending ? (
                <Skeleton className="igr:h-40 igr:w-full" />
            ) : reports.data.clients.length === 0 ? (
                <EmptyState icon={FileText} title={t('agency.empty')} />
            ) : phone ? (
                <Card className="igr:overflow-hidden">
                    <ul className="igr:divide-y" aria-label={t('agency.tabs.reports')}>
                        {reports.data.clients.map((row) => (
                            <li key={row.workspace_id} className="igr:space-y-3 igr:p-4">
                                <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                                    <div className="igr:min-w-0">
                                        <p className="igr:text-body igr:font-semibold igr:break-words">{row.workspace}</p>
                                        <p className="igr:text-caption igr:text-muted-foreground">{row.owners > 0 ? t('agency.reports.owners_count', { count: row.owners }) : t('agency.reports.no_owners')}</p>
                                    </div>
                                    {row.report ? (
                                        <p className="igr:shrink-0 igr:text-right">
                                            <span className="igr:block igr:text-body igr:font-semibold igr:tabular-nums">{formatMoney(row.report.generated, row.report.currency, locale)}</span>
                                            <span className="igr:text-caption igr:text-muted-foreground">{t('agency.delta_short', { delta: formatDelta(row.report.change_pct, locale) })}</span>
                                        </p>
                                    ) : null}
                                </div>
                                {badges(row)}
                                {actions(row)}
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : (
                <Card className="igr:overflow-hidden">
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('agency.columns.client')}</TH>
                                <TH className="igr:text-right">{t('agency.reports.generatedColumn')}</TH>
                                <TH>{t(month === currentMonth() ? 'agency.columns.change' : 'agency.reports.changeColumn')}</TH>
                                <TH>{t('agency.reports.status')}</TH>
                                <TH>{t('agency.reports.owners')}</TH>
                                <TH />
                            </TR>
                        </THead>
                        <TBody>
                            {reports.data.clients.map((row) => {
                                const r = row.report;
                                return (
                                    <TR key={row.workspace_id}>
                                        <TD className="igr:font-medium">{row.workspace}</TD>
                                        <TD className="igr:text-right igr:tabular-nums">{r ? formatMoney(r.generated, r.currency, locale) : '—'}</TD>
                                        <TD className="igr:tabular-nums">{r ? formatDelta(r.change_pct, locale) : '—'}</TD>
                                        <TD>
                                            {badges(row)}
                                        </TD>
                                        <TD className="igr:text-muted-foreground">{row.owners > 0 ? row.owners : t('agency.reports.no_owners')}</TD>
                                        <TD>
                                            {actions(row)}
                                        </TD>
                                    </TR>
                                );
                            })}
                        </TBody>
                    </Table>
                </Card>
            )}
            {noteFor ? <ReportNoteDialog ws={workspace.id} month={month} row={noteFor} onClose={() => setNoteFor(null)} /> : null}
            {draftFor ? (
                <SendDraftDialog month={draftFor.month} loading={send.isPending} onCancel={() => setDraftFor(null)} onConfirm={() => runSend(draftFor.client, draftFor.report, true)} />
            ) : null}
            <ConfirmDialog
                open={confirmAll}
                onOpenChange={setConfirmAll}
                title={t('agency.monthly.sendAll.confirmTitle', { count: pending })}
                description={t('agency.monthly.sendAll.confirmBody')}
                confirmLabel={t('agency.monthly.sendAll.confirm', { count: pending })}
                loading={sendAll.isPending}
                onConfirm={runSendAll}
            />
        </div>
    );
}
