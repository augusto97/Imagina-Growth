import { BellOff, ChevronRight, ExternalLink, FileSpreadsheet, FileUp, History, ShieldCheck, Undo2, Upload } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardFooter, CardHeading } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Stepper } from '@/components/ui/checklist';
import { Field } from '@/components/ui/field';
import { FileField } from '@/components/ui/file-field';
import { EmptyState, ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { type ImportSource, type ImportSummary, SOURCES, useLeadImports, useUploadLeads } from './api';
import { ImportStatus } from './ImportStatus';
import { brought, GUIDES, STEPS } from './logic';

const ACCEPT = '.csv,.xlsx,.xls,.zip,.txt,.tsv,text/csv,text/plain,application/zip,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
const MAX_BYTES = 20 * 1024 * 1024;

/** «Traer mi embudo» (0.92.0): de dónde viene, cómo bajar el archivo de ese programa y subirlo. Lo demás se decide con el archivo ya leído. */
export function ImportStartPage() {
    const { t } = useTranslation();
    const can = useCan('manageServices');

    if (!can) return <EmptyState illustration="customers" title={t('leadsImport.noAccess')} description={t('leadsImport.noAccessHelp')} />;

    return (
        <>
            <PageHeader title={t('leadsImport.title')} description={t('leadsImport.description')} />
            <Start />
        </>
    );
}

function Start() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Se espera la lista: el aviso de lo que quedó sin terminar va arriba, y si llegara después correría todo bajo el dedo.
    const waiting = useLeadImports(workspace.id).isPending;
    const [source, setSource] = useState<ImportSource | null>(null);
    const sourceId = useId();

    if (waiting) return <Skeleton className="igr:h-96" />;

    return (
        <>
            <Unfinished />
            <Stepper className="igr:mb-6" steps={(['file', ...STEPS] as const).map((key, i) => ({ key, title: t(`leadsImport.steps.${key}`), status: i === 0 ? 'current' : 'todo' }))} />
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <fieldset>
                        <legend className="igr:text-heading igr:font-semibold">{t('leadsImport.start.source')}</legend>
                        <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('leadsImport.start.sourceHelp')}</p>
                        <div className="igr:mt-3 igr:grid igr:grid-cols-2 igr:gap-2 igr:xl:grid-cols-4">
                            {SOURCES.map((key) => (
                                <ChoiceCard key={key} name={sourceId} value={key} size="sm" checked={source === key} onChange={() => setSource(key)} title={GUIDES[key].name ?? t(`leadsImport.sources.${key as 'sheet' | 'other'}`)} />
                            ))}
                        </div>
                    </fieldset>
                    {source ? <Guide source={source} /> : null}
                    <UploadCard source={source} />
                </div>
                <Silence />
            </div>
            <RecentImports />
        </>
    );
}

/** Quien salió a la mitad (a invitar a alguien, a bajar los contactos) sigue donde iba, sin subirlo otra vez. */
function Unfinished() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const last = (useLeadImports(workspace.id).data ?? []).find((item) => ['reading', 'draft', 'checking', 'ready'].includes(item.status) || item.can_resume);
    if (last === undefined) return null;
    return (
        <Callout
            className="igr:mb-6"
            title={t('leadsImport.recent.left', { name: last.filename })}
            action={
                <Button size="sm" asChild>
                    <Link to={`/w/${workspace.id}/leads/importar/${last.id}`}>{t('leadsImport.recent.continue')}</Link>
                </Button>
            }
        />
    );
}

/** Los pasos para bajar el archivo, tal como los da la ayuda de ese programa. */
function Guide({ source }: { source: ImportSource }) {
    const { t } = useTranslation();
    const guide = GUIDES[source];
    const title = guide.name !== null ? t('leadsImport.start.how', { name: guide.name }) : t(source === 'sheet' ? 'leadsImport.start.howSheet' : 'leadsImport.start.howOther');
    return (
        <Card role="status">
            <CardHeading title={title} />
            <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:text-support igr:sm:px-5 igr:sm:pb-5">
                <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:marker:font-medium igr:marker:text-muted-foreground">
                    {Array.from({ length: guide.steps }, (_, i) => (
                        <li key={i}>{t(`leadsImport.how.${source}.s${i + 1}`)}</li>
                    ))}
                </ol>
                {guide.note ? <p className="igr:text-muted-foreground">{t(`leadsImport.how.${source}.note`)}</p> : null}
                {source !== 'sheet' ? <p className="igr:text-muted-foreground">{t('leadsImport.start.closed')}</p> : null}
                {guide.help && guide.name !== null ? (
                    <p className="igr:text-muted-foreground">
                        <a href={guide.help} target="_blank" rel="noreferrer" className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:hover:underline">
                            {t('leadsImport.start.help', { name: guide.name })}
                            <ExternalLink className="igr:size-3.5" aria-hidden />
                        </a>
                        {guide.english ? <span className="igr:mt-1 igr:block igr:text-caption">{t('leadsImport.start.english')}</span> : null}
                    </p>
                ) : null}
            </div>
        </Card>
    );
}

function UploadCard({ source }: { source: ImportSource | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const upload = useUploadLeads(workspace.id);
    const [file, setFile] = useState<File | null>(null);
    const [people, setPeople] = useState<File | null>(null);
    const [asked, setAsked] = useState(false);
    const tooBig = file !== null && file.size > MAX_BYTES ? t('leadsImport.start.tooBig') : file !== null && file.size + (people?.size ?? 0) > MAX_BYTES ? t('leadsImport.start.tooBigTogether') : null;
    const problem = tooBig ?? (asked && file === null ? t('leadsImport.start.missing') : upload.isError ? errorMessage(upload.error, t) : undefined);
    const send = () => {
        setAsked(true);
        if (source === null || file === null || tooBig !== null) return;
        upload.mutate({ source, file, people }, { onSuccess: (created) => void navigate(`/w/${workspace.id}/leads/importar/${created.id}`) });
    };

    return (
        <Card>
            <CardHeading title={t('leadsImport.start.file')} description={t('leadsImport.start.fileHelp')} />
            <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <FileDrop label={t('leadsImport.start.file')} file={file} error={problem ?? undefined} onFile={(picked) => (upload.reset(), setFile(picked))} />
                <Field label={t('leadsImport.start.people')} optional hint={t('leadsImport.start.peopleHelp')}>
                    {(field) => <FileField id={field.id} file={people} accept={ACCEPT} onChange={(picked) => (upload.reset(), setPeople(picked))} />}
                </Field>
            </div>
            <CardFooter className="igr:justify-end">
                {asked && source === null ? <FieldError className="igr:mr-auto" message={t('leadsImport.start.missingSource')} /> : null}
                <Button loading={upload.isPending} onClick={send}>
                    <Upload aria-hidden />
                    {t('leadsImport.start.send')}
                </Button>
            </CardFooter>
        </Card>
    );
}

/** La zona del archivo: se arrastra o se elige. En una pantalla táctil no se habla de arrastrar. */
export function FileDrop({ label, file, error, onFile }: { label: string; file: File | null; error?: string; onFile: (file: File) => void }) {
    const { t } = useTranslation();
    const id = useId();
    const [over, setOver] = useState(false);
    return (
        <div>
            <label htmlFor={id} className="igr:sr-only">
                {label}
            </label>
            <label
                onDragOver={(e) => {
                    e.preventDefault();
                    setOver(true);
                }}
                onDragLeave={() => setOver(false)}
                onDrop={(e) => {
                    e.preventDefault();
                    setOver(false);
                    const dropped = e.dataTransfer.files[0];
                    if (dropped) onFile(dropped);
                }}
                className={cn(
                    'igr:flex igr:min-h-28 igr:cursor-pointer igr:flex-col igr:items-center igr:justify-center igr:gap-1.5 igr:rounded-lg igr:border igr:border-dashed igr:border-border-strong igr:bg-muted/30 igr:px-4 igr:py-5 igr:text-center igr:text-support igr:text-muted-foreground igr:transition-colors igr:hover:bg-accent/50 igr:focus-within:border-primary igr:focus-within:ring-2 igr:focus-within:ring-primary/30',
                    over && 'igr:border-primary igr:bg-primary/5',
                )}
            >
                <FileUp className="igr:size-5" aria-hidden />
                {file ? (
                    <>
                        <span className="igr:max-w-full igr:truncate igr:font-medium igr:text-foreground">{file.name}</span>
                        <span className="igr:text-caption">{t('leadsImport.start.change')}</span>
                    </>
                ) : (
                    <span>
                        <span className="igr:pointer-coarse:hidden">{t('leadsImport.start.drop')} </span>
                        <span className="igr:font-medium igr:text-primary">{t('leadsImport.start.choose')}</span>
                    </span>
                )}
                <input
                    id={id}
                    type="file"
                    accept={ACCEPT}
                    className="igr:sr-only"
                    onChange={(e) => {
                        const picked = e.target.files?.[0];
                        if (picked) onFile(picked);
                        // El mismo archivo, corregido, se puede volver a elegir.
                        e.target.value = '';
                    }}
                />
            </label>
            <FieldError className="igr:mt-1.5" htmlFor={id} message={error} />
        </div>
    );
}

/** Lo que no va a pasar: es lo que más miedo da al traer una base vieja. */
export function Silence({ className }: { className?: string }) {
    const { t } = useTranslation();
    const lines = [
        { icon: BellOff, text: t('leadsImport.safe.messages') },
        { icon: History, text: t('leadsImport.safe.money') },
        { icon: ShieldCheck, text: t('leadsImport.safe.consent') },
        { icon: Undo2, text: t('leadsImport.safe.undo') },
    ];
    return (
        <Card className={className}>
            <CardHeading title={t('leadsImport.safe.title')} />
            <ul className="igr:space-y-2.5 igr:px-4 igr:pb-4 igr:text-support igr:text-muted-foreground igr:sm:px-5 igr:sm:pb-5">
                {lines.map(({ icon: Icon, text }) => (
                    <li key={text} className="igr:flex igr:gap-2.5">
                        <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                        {text}
                    </li>
                ))}
            </ul>
        </Card>
    );
}

/** Lo que ya se trajo y lo que quedó sin terminar: se sigue donde iba. */
function RecentImports() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const imports = useLeadImports(workspace.id);
    if (blockedByError(imports)) return <ErrorState error={imports.error} onRetry={() => void imports.refetch()} />;
    if (!imports.data || imports.data.length === 0) return null;
    return (
        <Card className="igr:mt-4 igr:overflow-hidden">
            <CardHeading title={t('leadsImport.recent.title')} />
            <StaleLine query={imports} />
            <ul aria-label={t('leadsImport.recent.title')} className={CARD_ROWS}>
                {imports.data.map((item) => (
                    <li key={item.id}>
                        <Link to={`/w/${workspace.id}/leads/importar/${item.id}`} className={cn(CARD_ROW, CARD_ROW_LINK)}>
                            <FileSpreadsheet className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{item.filename}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{recentLine(item, t, workspace)}</span>
                            </span>
                            <ImportStatus status={item.status} />
                            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        </Link>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

function recentLine(item: ImportSummary, t: ReturnType<typeof useTranslation>['t'], workspace: { locale: string; timezone: string }): string {
    const count = brought(item.totals);
    return [GUIDES[item.source].name, count > 0 ? t('leadsImport.match.count', { count, formatted: formatNumber(count, workspace.locale) }) : null, formatDate(item.started_at ?? item.created_at, workspace.locale, workspace.timezone)].filter(Boolean).join(' · ');
}
