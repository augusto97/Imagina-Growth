import { FileUp, RotateCcw, SquareKanban, Undo2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Progress } from '@/components/ui/progress';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { isWorking, type LeadImport, type UndoResult, useImportStep } from './api';
import { entering, progressOf } from './logic';
import { ImportFigures } from './ReviewStep';
import { RowsBreakdown } from './RowsBreakdown';

/** En qué va lo que está entrando, cómo quedó y, durante siete días, deshacerlo. */
export function ImportResult({ job }: { job: LeadImport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const run = useImportStep(workspace.id, job.id);
    const [asking, setAsking] = useState(false);
    const base = `/w/${workspace.id}/leads`;
    const fail = (error: unknown) => toast.error(errorMessage(error, t));

    if (isWorking(job.status)) {
        const done = formatNumber(job.done, workspace.locale);
        return (
            <Card role="status">
                <CardHeading title={job.status === 'undoing' ? t('leadsImport.undo.running') : t(job.status === 'queued' ? 'leadsImport.result.queued' : 'leadsImport.result.running')} description={t('leadsImport.result.runningHelp')} />
                <div className="igr:space-y-2 igr:px-4 igr:pb-5 igr:sm:px-5">
                    <Progress value={progressOf(job)} label={job.status === 'undoing' ? t('leadsImport.undo.running') : t('leadsImport.result.running')} />
                    {job.status === 'running' ? <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('leadsImport.result.progress', { done, total: formatNumber(job.rows, workspace.locale) })}</p> : null}
                </div>
            </Card>
        );
    }
    // El archivo no se pudo leer: no entró nada, se sube otro.
    if (job.status === 'failed' && job.started_at === null) {
        return (
            <Callout
                tone="danger"
                title={t('leadsImport.reading.failed')}
                action={
                    <Button size="sm" asChild>
                        <Link to={`${base}/importar`}>
                            <FileUp aria-hidden />
                            {t('leadsImport.reading.again')}
                        </Link>
                    </Button>
                }
            >
                {job.issues[0]?.message}
            </Callout>
        );
    }

    const undoing = job.undo !== null;
    const entered = entering(job.totals);
    const undoButton = (label: string, variant: 'outline' | 'default' = 'outline') => (
        <Button variant={variant} loading={run.isPending && run.variables === 'undo'} onClick={() => setAsking(true)} aria-haspopup="dialog">
            <Undo2 aria-hidden />
            {label}
        </Button>
    );
    return (
        <div className="igr:space-y-4">
            {job.status === 'failed' ? (
                <Callout
                    tone="warning"
                    title={t(undoing ? 'leadsImport.undo.failed' : 'leadsImport.result.failed')}
                    action={
                        undoing ? (
                            undoButton(t('leadsImport.undo.resume'), 'default')
                        ) : (
                            <>
                                {job.undo_until !== null ? undoButton(t('leadsImport.undo.open')) : null}
                                {job.can_resume ? (
                                    <Button loading={run.isPending && run.variables === 'start'} onClick={() => run.mutate('start', { onError: fail })}>
                                        <RotateCcw aria-hidden />
                                        {t('leadsImport.result.resume')}
                                    </Button>
                                ) : null}
                            </>
                        )
                    }
                >
                    {t(undoing ? 'leadsImport.undo.failedHelp' : 'leadsImport.result.failedHelp')}
                </Callout>
            ) : null}
            {job.undo !== null ? <Undone undo={job.undo} /> : null}
            {job.status !== 'undone' ? (
                <>
                    <Card className="igr:overflow-hidden">
                        <CardHeading title={job.status === 'failed' ? t('leadsImport.result.figures') : t(entered > 0 ? 'leadsImport.result.completed' : 'leadsImport.result.nothing')} description={job.totals.won + job.totals.lost > 0 ? t('leadsImport.result.closedWhere') : undefined} />
                        <ImportFigures totals={job.totals} label={t('leadsImport.result.figures')} />
                        {job.status === 'completed' ? (
                            <Actions note={job.undo_until !== null ? t('leadsImport.result.undoUntil', { date: formatDate(job.undo_until, workspace.locale, workspace.timezone) }) : null}>
                                {job.undo_until !== null ? undoButton(t('leadsImport.undo.open')) : null}
                                <Button asChild>
                                    <Link to={job.board === null ? base : `${base}?pipeline=${encodeURIComponent(job.board)}`}>
                                        <SquareKanban aria-hidden />
                                        {t('leadsImport.result.see')}
                                    </Link>
                                </Button>
                            </Actions>
                        ) : null}
                    </Card>
                    <RowsBreakdown id={job.id} totals={job.totals} issues={job.issues} download={job.issues_file} />
                </>
            ) : (
                <Button variant="outline" asChild>
                    <Link to={`${base}/importar`}>
                        <FileUp aria-hidden />
                        {t('leadsImport.result.another')}
                    </Link>
                </Button>
            )}
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('leadsImport.undo.title')}
                description={t('leadsImport.undo.help')}
                confirmLabel={t('leadsImport.undo.open')}
                tone="danger"
                loading={run.isPending}
                onConfirm={() => run.mutate('undo', { onSuccess: () => setAsking(false), onError: (error) => (setAsking(false), fail(error)) })}
            />
        </div>
    );
}

function Actions({ note, children }: { note: string | null; children: ReactNode }) {
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:border-t igr:bg-muted/40 igr:px-4 igr:py-3 igr:sm:px-5">
            <p className="igr:text-support igr:text-muted-foreground">{note}</p>
            <div className="igr:flex igr:flex-wrap igr:gap-2">{children}</div>
        </div>
    );
}

const NOTE = 'igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5';

/** Lo que se quitó y lo que se dejó: de quién es cada venta que se queda y por qué. */
function Undone({ undo }: { undo: UndoResult }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (value: number) => formatNumber(value, workspace.locale);
    const figures = (['leads', 'people', 'restored', 'stages', 'kept_leads', 'kept_people'] as const).filter((key) => ['leads', 'people'].includes(key) || undo[key] > 0);
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t(undo.kept_leads + undo.kept_people > 0 ? 'leadsImport.undo.doneSome' : 'leadsImport.undo.done')} />
            <FigureStrip bleed label={t('leadsImport.undo.figures')}>
                {figures.map((key) => (
                    <FigureItem key={key} label={t(`leadsImport.undo.${key}`)} value={n(undo[key])} />
                ))}
            </FigureStrip>
            {undo.kept_stages.length > 0 ? <p className={NOTE}>{t('leadsImport.undo.keptStages', { names: undo.kept_stages.map((name) => `«${name}»`).join(', ') })}</p> : null}
            {undo.left.length > 0 ? (
                <ul className={CARD_ROWS} aria-label={t('leadsImport.undo.left')}>
                    {undo.left.map((item) => (
                        <li key={item.lead} className="igr:relative igr:flex igr:min-h-10 igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-4 igr:px-4 igr:py-2.5 igr:text-support igr:hover:bg-muted/40 igr:sm:px-5">
                            <Link
                                to={`/w/${workspace.id}/leads?lead=${item.lead}`}
                                className="igr:font-medium igr:outline-none igr:after:absolute igr:after:inset-0 igr:hover:underline igr:focus-visible:after:ring-3 igr:focus-visible:after:ring-ring/30 igr:focus-visible:after:ring-inset"
                            >
                                {item.name ?? t('leads.noName')}
                            </Link>
                            <span className="igr:text-muted-foreground">{[item.about, t(`leadsImport.undo.${item.why}`)].filter(Boolean).join(' · ')}</span>
                        </li>
                    ))}
                </ul>
            ) : null}
            {undo.kept_leads > undo.left.length ? <p className={NOTE}>{t('leadsImport.undo.leftFirst', { shown: n(undo.left.length) })}</p> : null}
        </Card>
    );
}
