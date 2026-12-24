import { Check } from 'lucide-react';
import { type ReactNode, useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ImportPreview, type ImportTotals, type LeadImport, type Match, type PreviewLead, type PreviewPipeline, useChangeImport, useImportStep } from './api';
import { Silence } from './ImportStartPage';
import { entering, stepOfGap, type Step } from './logic';
import { RowsBreakdown } from './RowsBreakdown';
import { WizardBar } from './WizardBar';

/** Cómo queda, antes de traer nada: el embudo con lo que entra en cada etapa, las primeras ventas y lo que se queda por fuera. */
export function ReviewStep({ job, onBack, onFix }: { job: LeadImport; onBack: () => void; onFix: (step: Step) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const run = useImportStep(workspace.id, job.id);
    const change = useChangeImport(workspace.id, job.id);
    const asked = useRef(false);
    const failed = job.issues.find((issue) => issue.kind === 'check');
    const blocked = job.missing.length > 0;
    const { mutate } = run;
    useEffect(() => {
        if (asked.current || job.status !== 'draft' || blocked || failed !== undefined) return;
        asked.current = true;
        mutate('check');
    }, [blocked, failed, job.status, mutate]);

    // «Volver» está en todos los estados: revisar puede fallar o tardar.
    const framed = (content: ReactNode) => (
        <>
            {content}
            <WizardBar onBack={onBack} />
        </>
    );
    if (blocked) {
        return framed(
            <Callout
                tone="warning"
                title={t('leadsImport.gaps.fix')}
                action={
                    <Button size="sm" variant="outline" onClick={() => onFix(stepOfGap(job.missing[0]?.what ?? ''))}>
                        {t(stepOfGap(job.missing[0]?.what ?? '') === 'columnas' ? 'leadsImport.gaps.goColumns' : 'leadsImport.gaps.goStages')}
                    </Button>
                }
            >
                {job.missing.map((gap) => (
                    <p key={gap.message}>{gap.message}</p>
                ))}
            </Callout>,
        );
    }
    const problem = run.isError && job.status === 'draft' ? errorMessage(run.error, t) : job.status === 'draft' && !run.isPending ? failed?.message : undefined;
    if (problem !== undefined) {
        return framed(
            <Callout
                tone="danger"
                title={problem}
                action={
                    <Button size="sm" variant="outline" onClick={() => run.mutate('check')}>
                        {t('leadsImport.review.retry')}
                    </Button>
                }
            />,
        );
    }
    const preview = job.preview;
    if (job.status !== 'ready' || preview === null || job.match === null) {
        return framed(
            <Card role="status">
                <CardHeading title={t('leadsImport.review.checking')} description={t('leadsImport.review.checkingHelp')} />
                <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5" aria-hidden>
                    <Skeleton className="igr:h-16" />
                    <Skeleton className="igr:h-40" />
                </div>
            </Card>,
        );
    }

    // Se perdió antes de empezar: sigue lista, con todo lo que se había decidido.
    const lost = job.issues.find((issue) => issue.kind === 'start');
    const count = entering(preview.totals);
    const already = preview.totals.completed + preview.totals.kept;
    const newStages = preview.pipelines.some((pipeline) => pipeline.id === null || pipeline.stages.some((stage) => stage.new));
    const decide = (existing: Match['existing']) => void change.mutateAsync({ existing }).then(() => run.mutate('check'), (error: unknown) => toast.error(errorMessage(error, t)));
    return (
        <>
            {lost !== undefined && !run.isPending ? <Callout className="igr:mb-4" tone="danger" title={lost.message} /> : null}
            {/* En el celular, primero cómo queda y qué no va a pasar; el detalle, después. */}
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <Card className="igr:overflow-hidden">
                        <CardHeading title={count > 0 ? t('leadsImport.review.title') : t('leadsImport.review.nothing')} description={count > 0 ? undefined : t('leadsImport.review.nothingHelp')} />
                        <ImportFigures totals={preview.totals} label={t('leadsImport.review.figures')} />
                        {count > 0 ? preview.pipelines.map((pipeline) => <BoardPreview key={pipeline.id ?? pipeline.name} pipeline={pipeline} currency={preview.currency} />) : null}
                        <Remarks preview={preview} newStages={count > 0 && newStages} />
                    </Card>
                    {already > 0 ? <AlreadyHere count={already} value={job.match.existing} busy={change.isPending || run.isPending} onChange={decide} /> : null}
                </div>
                <Silence className="igr:lg:sticky igr:lg:top-4 igr:lg:row-span-2" />
                <div className="igr:min-w-0 igr:space-y-4 igr:empty:hidden">
                    {preview.sample.length > 0 ? <SampleCard preview={preview} /> : null}
                    <RowsBreakdown id={job.id} totals={preview.totals} issues={preview.issues} download={job.issues_file} />
                </div>
            </div>
            <WizardBar onBack={onBack}>
                {count > 0 ? (
                    <Button loading={run.isPending} onClick={() => run.mutate('start', { onError: (error) => toast.error(errorMessage(error, t)) })}>
                        <Check aria-hidden />
                        {t('leadsImport.review.start')}
                    </Button>
                ) : null}
            </WizardBar>
        </>
    );
}

/** Lo que conviene saber de todo el archivo: qué se leyó distinto y quiénes se quedan por fuera. */
function Remarks({ preview, newStages }: { preview: ImportPreview; newStages: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (preview.notices.length === 0 && preview.unused_people === 0 && !newStages) return null;
    return (
        <div className="igr:space-y-1.5 igr:border-t igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground igr:sm:px-5">
            {newStages ? <p>{t('leadsImport.review.newStages')}</p> : null}
            {preview.notices.map((notice) => (
                <p key={notice}>{notice}</p>
            ))}
            {preview.unused_people > 0 ? (
                <p>
                    {t('leadsImport.review.unused', { count: preview.unused_people, formatted: formatNumber(preview.unused_people, workspace.locale) })}{' '}
                    <Link to={`/w/${workspace.id}/contactos/importar`} className="igr:font-medium igr:text-primary igr:hover:underline">
                        {t('leadsImport.review.unusedGo')}
                    </Link>
                </p>
            ) : null}
        </div>
    );
}

/** Abiertas, ganadas y perdidas, y de cuántas personas: las mismas cifras antes y después de traer. */
export function ImportFigures({ totals, label }: { totals: ImportTotals; label: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (value: number) => formatNumber(value, workspace.locale);
    return (
        <FigureStrip bleed label={label}>
            <FigureItem label={t('leadsImport.figures.open')} value={n(totals.open)} />
            <FigureItem label={t('leadsImport.figures.won')} value={n(totals.won)} />
            <FigureItem label={t('leadsImport.figures.lost')} value={n(totals.lost)} />
            <FigureItem label={t('leadsImport.figures.new_people')} value={n(totals.new_people)} />
            {totals.known_people > 0 ? <FigureItem label={t('leadsImport.figures.known_people')} value={n(totals.known_people)} /> : null}
        </FigureStrip>
    );
}

function BoardPreview({ pipeline, currency }: { pipeline: PreviewPipeline; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <section aria-label={pipeline.name} className="igr:border-t">
            <h3 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:px-4 igr:pt-4 igr:pb-2 igr:text-support igr:font-semibold igr:sm:px-5">
                {pipeline.name}
                {pipeline.id === null ? <Badge variant="brand">{t('leadsImport.board.newPipeline')}</Badge> : null}
            </h3>
            <Table aria-label={pipeline.name}>
                <THead>
                    <TR>
                        <TH>{t('leadsImport.board.stage')}</TH>
                        <TH className="igr:text-right">{t('leadsImport.board.deals')}</TH>
                        <TH className="igr:text-right">{t('leadsImport.board.value')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {pipeline.stages.map((stage) => (
                        <TR key={stage.key} className={stage.count === 0 ? 'igr:text-muted-foreground' : undefined}>
                            <TD>
                                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                                    {stage.label}
                                    {stage.new && pipeline.id !== null ? <Badge variant="brand">{t('leadsImport.board.newStage')}</Badge> : null}
                                </span>
                            </TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatNumber(stage.count, workspace.locale)}</TD>
                            <TD className="igr:text-right igr:whitespace-nowrap igr:tabular-nums">{stage.count === 0 ? '—' : formatMoney(stage.value, currency, workspace.locale)}</TD>
                        </TR>
                    ))}
                </TBody>
            </Table>
        </section>
    );
}

/** Quien ya tiene una venta abierta aquí: cada persona lleva una sola, así que se completa o no se toca. */
function AlreadyHere({ count, value, busy, onChange }: { count: number; value: Match['existing']; busy: boolean; onChange: (value: Match['existing']) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <fieldset disabled={busy}>
            <legend className="igr:text-heading igr:font-semibold">{t('leadsImport.review.existing', { count, formatted: formatNumber(count, workspace.locale) })}</legend>
            <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2">
                <ChoiceCard name="igr-import-existing" value="complete" size="sm" checked={value === 'complete'} onChange={() => onChange('complete')} title={t('leadsImport.review.existingComplete')} description={t('leadsImport.review.existingCompleteHelp')} />
                <ChoiceCard name="igr-import-existing" value="keep" size="sm" checked={value === 'keep'} onChange={() => onChange('keep')} title={t('leadsImport.review.existingKeep')} description={t('leadsImport.review.existingKeepHelp')} />
            </div>
        </fieldset>
    );
}

function SampleCard({ preview }: { preview: ImportPreview }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('leadsImport.review.sample')} description={t('leadsImport.review.sampleHelp')} />
            <ul className={CARD_ROWS}>
                {preview.sample.map((lead) => (
                    <SampleLead key={lead.row} lead={lead} currency={preview.currency} />
                ))}
            </ul>
        </Card>
    );
}

function SampleLead({ lead, currency }: { lead: PreviewLead; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const day = (iso: string) => formatDate(iso, workspace.locale, workspace.timezone);
    const facts = [
        lead.title,
        lead.owner ?? t('leadsImport.match.nobody'),
        lead.closed_at !== null ? t('leadsImport.review.closedAt', { date: day(lead.closed_at) }) : t('leadsImport.review.since', { date: day(lead.created_at) }),
        lead.next_step_at !== null ? t('leadsImport.review.next', { date: day(lead.next_step_at) }) : null,
    ];
    return (
        <li className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-start igr:gap-x-4 igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
            <div className="igr:min-w-0">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <span className="igr:min-w-0 igr:break-words igr:font-medium">{lead.name ?? t('leads.noName')}</span>
                    {lead.known ? <Badge variant="outline">{t('leadsImport.review.knownPerson')}</Badge> : null}
                </p>
                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{facts.filter(Boolean).join(' · ')}</p>
            </div>
            <div className="igr:text-right">
                <Badge variant={lead.state === 'won' ? 'success' : lead.state === 'lost' ? 'outline' : 'secondary'}>{lead.stage}</Badge>
                <p className={cn('igr:mt-1 igr:tabular-nums', lead.value === null && 'igr:text-muted-foreground')}>{lead.value === null ? '—' : formatMoney(lead.value, currency, workspace.locale)}</p>
            </div>
        </li>
    );
}
