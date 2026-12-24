import { Download } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { type ImportIssue, type ImportTotals, leadIssuesUrl } from './api';
import { ROW_KINDS } from './logic';

/** Lo que entra distinto o se queda por fuera: cuántas de cada clase, por qué y, al abrirla, cada fila con lo que pasó. */
export function RowsBreakdown({ id, totals, issues, download }: { id: string; totals: ImportTotals; issues: ImportIssue[]; download: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const kinds = ROW_KINDS.filter((kind) => totals[kind] > 0);
    if (kinds.length === 0) return null;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('leadsImport.rows.title')} description={t('leadsImport.rows.help')} />
            <div className={CARD_ROWS}>
                {kinds.map((kind) => {
                    const rows = issues.filter((issue) => issue.kind === kind);
                    const label = (
                        <span className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-3">
                            <span className={kind === 'rejected' ? 'igr:text-destructive' : undefined}>{t(`leadsImport.rows.kinds.${kind}`)}</span>
                            <span className="igr:font-semibold igr:tabular-nums">{formatNumber(totals[kind], workspace.locale)}</span>
                        </span>
                    );
                    const hint = t(`leadsImport.rows.kinds.${kind}Help`);
                    if (rows.length === 0) {
                        return (
                            <div key={kind} className={cn(CARD_ROW, 'igr:text-support')}>
                                <div className="igr:min-w-0 igr:flex-1 igr:pr-7">
                                    <div className="igr:font-medium">{label}</div>
                                    <p className="igr:text-muted-foreground">{hint}</p>
                                </div>
                            </div>
                        );
                    }
                    return (
                        <Fold key={kind} label={label} hint={hint}>
                            <div className="igr:border-t">
                                <Table aria-label={t(`leadsImport.rows.kinds.${kind}`)}>
                                    <THead>
                                        <TR>
                                            <TH className="igr:w-24">{t('leadsImport.rows.row')}</TH>
                                            <TH>{t('leadsImport.rows.what')}</TH>
                                        </TR>
                                    </THead>
                                    <TBody>
                                        {rows.map((issue, i) => (
                                            <TR key={`${issue.row}-${i}`}>
                                                <TD className="igr:text-muted-foreground igr:tabular-nums">{issue.row}</TD>
                                                <TD className="igr:min-w-56">{issue.message}</TD>
                                            </TR>
                                        ))}
                                    </TBody>
                                </Table>
                                {rows.length < totals[kind] ? (
                                    <p className="igr:border-t igr:px-4 igr:py-2.5 igr:text-caption igr:text-muted-foreground igr:sm:px-5">{t('leadsImport.rows.first', { shown: formatNumber(rows.length, workspace.locale) })}</p>
                                ) : null}
                            </div>
                        </Fold>
                    );
                })}
                {download ? (
                    <div className={cn(CARD_ROW, 'igr:flex-wrap igr:justify-between')}>
                        <p className="igr:min-w-0 igr:flex-1 igr:basis-64 igr:text-support igr:text-muted-foreground">{t('leadsImport.rows.downloadHelp')}</p>
                        <Button variant="outline" size="sm" asChild>
                            <a href={leadIssuesUrl(workspace.id, id)} download>
                                <Download aria-hidden />
                                {t('leadsImport.rows.download')}
                            </a>
                        </Button>
                    </div>
                ) : null}
            </div>
        </Card>
    );
}
