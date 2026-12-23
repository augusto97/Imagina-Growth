import { CircleAlert, Download, FileUp, ShieldAlert, ShieldCheck, Users } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatDateTime, formatNumber } from '@/lib/format';
import { isApiError } from '@/lib/api';
import { type ContactImport, importIssuesUrl, useImport } from '../api';
import { ImportStatusBadge } from './StatusBadge';
import { Breadcrumbs, useAutoCrumbs } from '@/components/ui/page-header';
import { blockedByError } from '@/lib/staleQuery';

/** Avance y resultado de una importación CSV (se consulta cada 1,5 s hasta terminar). */
export function ImportStatusPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { importId = '' } = useParams();
    const job = useImport(workspace.id, importId);
    const crumbs = useAutoCrumbs();
    const trail = [...crumbs, { label: t('contacts.import.title'), to: `/w/${workspace.id}/contactos/importar` }];
    const back = <Breadcrumbs className="igr:mb-3" items={trail} />;

    if (blockedByError(job)) {
        return (
            <>
                {back}
                {isApiError(job.error, 'not_found') ? (
                    <EmptyState icon={FileUp} title={t('contacts.import.status.notFound')} />
                ) : (
                    <ErrorState error={job.error} onRetry={() => void job.refetch()} />
                )}
            </>
        );
    }
    if (job.isPending) {
        return (
            <>
                {back}
                <Skeleton className="igr:h-64" />
            </>
        );
    }
    const imp = job.data;
    const finished = imp.status === 'completed' || imp.status === 'failed';
    const totals = imp.totals;
    const done = totals.created + totals.updated + totals.skipped + totals.invalid;
    const progress = finished ? 1 : totals.rows > 0 ? Math.min(0.99, done / totals.rows) : null;
    const n = (v: number | undefined) => formatNumber(v ?? 0, workspace.locale);

    return (
        <>
            <PageHeader
                breadcrumb={trail}
                title={imp.filename}
                description={t('contacts.import.status.started', { date: formatDateTime(imp.created_at, workspace.locale, workspace.timezone) })}
                actions={<ImportStatusBadge status={imp.status} />}
            />
            <StaleLine query={job} />
            <Card className="igr:mb-4">
                <CardContent className="igr:space-y-4 igr:p-4">
                    {!finished && (
                        <div className="igr:space-y-1.5">
                            <p className="igr:text-support igr:font-medium">{imp.status === 'queued' ? t('contacts.import.status.queued') : t('contacts.import.status.running')}</p>
                            <Progress value={progress} label={t('contacts.import.status.progress')} />
                        </div>
                    )}
                    {imp.status === 'failed' && (
                        <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:text-destructive">
                            <CircleAlert className="igr:size-4" />
                            {imp.errors.find((e) => e.kind === 'stopped')?.message ?? t('contacts.import.status.failed')}
                        </p>
                    )}
                    {/* Las filas y las personas siempre; lo demás, solo si pasó (0.84.0). */}
                    <FigureStrip label={t('contacts.import.status.figures')}>
                        {(
                            [
                                ['rows', totals.rows],
                                ['created', totals.created],
                                ['updated', totals.updated],
                                ['skipped', totals.skipped],
                                ['invalid', totals.invalid],
                                ['incomplete', totals.incomplete],
                                ['consents', totals.consents],
                            ] as const
                        )
                            .filter(([key, value]) => ['rows', 'created', 'updated'].includes(key) || (value ?? 0) > 0)
                            .map(([key, value]) => (
                                <FigureItem key={key} label={t(`contacts.import.totals.${key}`)} value={n(value)} />
                            ))}
                    </FigureStrip>
                    <p className="igr:flex igr:items-start igr:gap-2 igr:text-support igr:text-muted-foreground">
                        {imp.consent ? (
                            <>
                                <ShieldCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" />
                                {t('contacts.import.status.consentDeclared', {
                                    channels: imp.consent.channels.map((c) => t(`contacts.consentChannels.${c}`)).join(', '),
                                    date: formatDate(imp.consent.date, workspace.locale, workspace.timezone),
                                    source: imp.consent.source,
                                })}
                            </>
                        ) : (
                            <>
                                <ShieldAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" />
                                {t('contacts.import.status.consentNone')}
                            </>
                        )}
                    </p>
                    {finished && (
                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                            <Button asChild>
                                <Link to={`/w/${workspace.id}/contactos`}>
                                    <Users />
                                    {t('contacts.import.status.viewContacts')}
                                </Link>
                            </Button>
                            <Button variant="outline" asChild>
                                <Link to={`/w/${workspace.id}/contactos/importar`}>
                                    <FileUp />
                                    {t('contacts.import.status.another')}
                                </Link>
                            </Button>
                        </div>
                    )}
                </CardContent>
            </Card>

            {finished && imp.issues_file ? (
                <Card className="igr:mb-4">
                    <CardContent className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:p-4">
                        <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                            <p className="igr:text-support igr:font-medium">{t('contacts.import.status.fixTitle')}</p>
                            <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('contacts.import.status.fixHelp')}</p>
                        </div>
                        <Button variant="outline" asChild>
                            <a href={importIssuesUrl(workspace.id, imp.id)} download>
                                <Download />
                                {t('contacts.import.status.fixDownload')}
                            </a>
                        </Button>
                    </CardContent>
                </Card>
            ) : null}
            <ProblemRows kind="rejected" rows={imp.errors.filter((e) => e.kind === undefined || e.kind === 'rejected')} total={totals.invalid} />
            <ProblemRows kind="incomplete" rows={imp.errors.filter((e) => e.kind === 'incomplete')} total={totals.incomplete ?? 0} />
        </>
    );
}

/** Las filas de una clase (no entraron o entraron incompletas), con su total: la lista muestra solo las primeras. */
function ProblemRows({ kind, rows, total }: { kind: 'rejected' | 'incomplete'; rows: ContactImport['errors']; total: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (rows.length === 0) {
        return null;
    }
    const count = Math.max(total, rows.length);
    return (
        <Card className="igr:mb-4">
            <CardHeader>
                <CardTitle>{t(`contacts.import.status.${kind}`, { count, formatted: formatNumber(count, workspace.locale) })}</CardTitle>
                <CardDescription>
                    {t(`contacts.import.status.${kind}Help`)}
                    {count > rows.length ? ` ${t('contacts.import.status.firstRows', { shown: formatNumber(rows.length, workspace.locale) })}` : null}
                </CardDescription>
            </CardHeader>
            <Table>
                <THead>
                    <TR className="igr:hover:bg-transparent">
                        <TH className="igr:w-24">{t('contacts.import.status.row')}</TH>
                        <TH>{t('contacts.import.status.problem')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {rows.map((e, i) => (
                        <TR key={`${e.row}-${i}`}>
                            <TD className="igr:tabular-nums igr:text-muted-foreground">{e.row}</TD>
                            <TD>{e.message}</TD>
                        </TR>
                    ))}
                </TBody>
            </Table>
        </Card>
    );
}
