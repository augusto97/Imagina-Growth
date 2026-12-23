import { ArrowDown, ArrowRight, ArrowUp, CheckCircle2, EllipsisVertical, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { SaveBar } from '@/components/SaveBar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardHeading, CardTitle } from '@/components/ui/card';
import { DeviceFrame } from '@/components/ui/device-frame';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate, formatNumber, formatPercent } from '@/lib/format';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { resultsAudience } from '@/features/analytics/results';
import { useSites } from '@/api/queries';
import { StaleLine } from '@/components/StaleLine';
import { SitesHealthNotice, trackerMissing } from '@/features/sites/SiteHealth';
import { useRadioGroup } from '@/hooks/useRadioGroup';
import { blockedByError } from '@/lib/staleQuery';
import { OTHER_KEY, type HdyhauSurvey, answerLabel, useHdyhauSurvey, useUpdateHdyhauSurvey } from './api';
import { LABEL_MAX, MAX_OPTIONS, MIN_OPTIONS, type SurveyDraft, addOption, breakdown, draftProblems, exampleBreakdown, moveOption, removeOption, toDraft, toPayload } from './options';

/** Encuesta «¿Cómo nos conociste?»: se muestra en la página de gracias y alimenta la atribución declarada. */
export function SurveyPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Vive en la página de gracias de WooCommerce: un negocio sin tienda no tiene dónde mostrarla.
    const store = resultsAudience(workspace).store;
    const survey = useHdyhauSurvey(workspace.id, store);
    // La encuesta la muestra el seguimiento de la web en la página de gracias: sin él no aparece (0.33.0, R13).
    const canViewSites = useCan('viewSites');
    const sites = useSites(workspace.id, canViewSites && store);
    const noTracker = (sites.data ?? []).filter((s) => trackerMissing(s.health_status));

    return (
        <>
            <PageHeader title={t('survey.title')} description={t('survey.description')} />
            <StaleLine query={survey} />
            {!store ? (
                <EmptyState
                    illustration="reviews"
                    title={t('survey.services.title')}
                    description={t('survey.services.description')}
                    action={
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/resultados`}>
                                {t('survey.services.action')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    }
                />
            ) : blockedByError(survey) ? (
                <ErrorState error={survey.error} onRetry={() => void survey.refetch()} />
            ) : survey.isPending ? (
                <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_360px]">
                    <Skeleton className="igr:h-[28rem]" />
                    <Skeleton className="igr:h-72" />
                </div>
            ) : (
                <div className="igr:space-y-4">
                    <SitesHealthNotice sites={noTracker} base={`/w/${workspace.id}`} trackerKey="survey.trackerMissing" />
                    <Breakdown survey={survey.data} />
                    <Editor key={survey.data.id} survey={survey.data} />
                </div>
            )}
        </>
    );
}

function Editor({ survey }: { survey: HdyhauSurvey }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canEdit = useCan('manageMarketing');
    const phone = useMedia(PHONE_QUERY);
    const update = useUpdateHdyhauSurvey(workspace.id);
    const saved = toDraft(survey.status, survey.questions);
    const [draft, setDraft] = useState<SurveyDraft>(saved);
    const [showErrors, setShowErrors] = useState(false);
    const problems = draftProblems(draft);
    const serverErrors = isApiError(update.error) ? update.error.fieldErrors : {};
    const set = (patch: Partial<SurveyDraft>) => setDraft({ ...draft, ...patch });

    const save = () => {
        if (problems.length > 0) {
            setShowErrors(true);
            return;
        }
        update.mutate(toPayload(draft), {
            onSuccess: (next) => {
                setDraft(toDraft(next.status, next.questions));
                setShowErrors(false);
                toast.success(t('survey.saved'));
            },
            onError: (error) => toast.error(errorMessage(error, t)),
        });
    };
    // Se compara lo que se envía: cada borrador le pone a sus opciones un identificador propio.
    const dirty = JSON.stringify(toPayload(draft)) !== JSON.stringify(toPayload(saved));
    useUnsaved(canEdit && dirty, save);

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_360px]">
            <div className="igr:space-y-4">
                <Card>
                    <CardHeading
                        title={t('survey.editor.title')}
                        description={t('survey.editor.description')}
                        action={<StatusToggle status={draft.status} disabled={!canEdit} onChange={(status) => set({ status })} />}
                    />
                    <CardContent className="igr:space-y-4">
                        <TextField
                            id="survey-title"
                            label={t('survey.editor.surveyTitle')}
                            value={draft.title}
                            max={120}
                            readOnly={!canEdit}
                            onChange={(title) => set({ title })}
                            error={showErrors && problems.includes('title') ? t('survey.errors.title') : serverErrors.title}
                        />
                        <TextField
                            id="survey-question"
                            label={t('survey.editor.question')}
                            value={draft.question}
                            max={200}
                            readOnly={!canEdit}
                            onChange={(question) => set({ question })}
                            error={showErrors && problems.includes('question') ? t('survey.errors.question') : serverErrors.question}
                        />

                        <fieldset className="igr:space-y-2">
                            <legend className="igr:text-support igr:font-medium">{t('survey.editor.options')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('survey.editor.optionsHelp', { max: MAX_OPTIONS })}</p>
                            <ol className="igr:space-y-1.5">
                                {draft.options.map((o, i) => (
                                    <li key={o.uid} className="igr:flex igr:items-center igr:gap-1.5">
                                        <span className="igr:w-5 igr:text-right igr:text-caption igr:tabular-nums igr:text-muted-foreground">{i + 1}</span>
                                        <Input
                                            aria-label={t('survey.editor.optionLabel', { n: i + 1 })}
                                            value={o.label}
                                            maxLength={LABEL_MAX}
                                            readOnly={!canEdit}
                                            aria-invalid={showErrors && o.label.trim() === '' ? true : undefined}
                                            onChange={(e) => set({ options: draft.options.map((x, j) => (j === i ? { ...x, label: e.target.value } : x)) })}
                                            onKeyDown={(e) => {
                                                if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
                                                    e.preventDefault();
                                                    set({ options: moveOption(draft.options, i, e.key === 'ArrowUp' ? -1 : 1) });
                                                }
                                            }}
                                        />
                                        {o.key ? null : (
                                            <span className="igr:hidden igr:shrink-0 igr:sm:block">
                                                <Badge variant="brand">{t('survey.editor.new')}</Badge>
                                            </span>
                                        )}
                                        {canEdit && phone ? (
                                            // En el celular, tres botones por fila cortaban la opción («Buscando en Goog»): van en un menú.
                                            <DropdownMenu>
                                                <DropdownMenuTrigger asChild>
                                                    <Button type="button" variant="ghost" size="icon" aria-label={t('survey.editor.optionMenu', { label: o.label })}>
                                                        <EllipsisVertical />
                                                    </Button>
                                                </DropdownMenuTrigger>
                                                <DropdownMenuContent align="end">
                                                    <DropdownMenuItem disabled={i === 0} onSelect={() => set({ options: moveOption(draft.options, i, -1) })}>
                                                        <ArrowUp aria-hidden /> {t('survey.editor.up')}
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem disabled={i === draft.options.length - 1} onSelect={() => set({ options: moveOption(draft.options, i, 1) })}>
                                                        <ArrowDown aria-hidden /> {t('survey.editor.down')}
                                                    </DropdownMenuItem>
                                                    <DropdownMenuItem disabled={draft.options.length <= MIN_OPTIONS} onSelect={() => set({ options: removeOption(draft.options, i) })}>
                                                        <Trash2 aria-hidden /> {t('survey.editor.take')}
                                                    </DropdownMenuItem>
                                                </DropdownMenuContent>
                                            </DropdownMenu>
                                        ) : canEdit ? (
                                            <>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={i === 0}
                                                    aria-label={t('survey.editor.moveUp', { label: o.label })}
                                                    onClick={() => set({ options: moveOption(draft.options, i, -1) })}
                                                >
                                                    <ArrowUp />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={i === draft.options.length - 1}
                                                    aria-label={t('survey.editor.moveDown', { label: o.label })}
                                                    onClick={() => set({ options: moveOption(draft.options, i, 1) })}
                                                >
                                                    <ArrowDown />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={draft.options.length <= MIN_OPTIONS}
                                                    aria-label={t('survey.editor.remove', { label: o.label })}
                                                    onClick={() => set({ options: removeOption(draft.options, i) })}
                                                >
                                                    <Trash2 />
                                                </Button>
                                            </>
                                        ) : null}
                                    </li>
                                ))}
                            </ol>
                            {showErrors && problems.includes('emptyOption') && <FieldError message={t('survey.errors.emptyOption')} />}
                            {showErrors && problems.includes('duplicateOption') && <FieldError message={t('survey.errors.duplicateOption')} />}
                            <FieldError message={serverErrors.options} />
                            {canEdit && (
                                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                    <Button type="button" variant="ghost" size="sm" disabled={draft.options.length >= MAX_OPTIONS} onClick={() => set({ options: addOption(draft.options) })}>
                                        <Plus />
                                        {t('survey.editor.addOption')}
                                    </Button>
                                    <span className="igr:text-caption igr:text-muted-foreground igr:max-md:hidden">{t('survey.editor.reorderHint')}</span>
                                </div>
                            )}
                        </fieldset>

                        <div className="igr:space-y-2 igr:rounded-lg igr:border igr:p-3">
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                                <input
                                    type="checkbox"
                                    className="igr:size-4 igr:accent-[var(--primary)]"
                                    checked={draft.allow_other}
                                    disabled={!canEdit}
                                    onChange={(e) => set({ allow_other: e.target.checked })}
                                />
                                {t('survey.editor.allowOther')}
                            </label>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('survey.editor.allowOtherHelp')}</p>
                            {draft.allow_other && (
                                <TextField id="survey-other" label={t('survey.editor.otherLabel')} value={draft.other_label} max={40} readOnly={!canEdit} onChange={(other_label) => set({ other_label })} />
                            )}
                        </div>

                        <TextField
                            id="survey-thanks"
                            label={t('survey.editor.thanks')}
                            value={draft.thanks}
                            max={160}
                            readOnly={!canEdit}
                            onChange={(thanks) => set({ thanks })}
                            error={showErrors && problems.includes('thanks') ? t('survey.errors.thanks') : serverErrors.thanks}
                        />
                    </CardContent>
                    {canEdit ? null : (
                        <CardFooter>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('survey.readOnly')}</p>
                        </CardFooter>
                    )}
                </Card>
                {canEdit ? (
                    <SaveBar
                        dirty={dirty}
                        saving={update.isPending}
                        onSave={save}
                        onDiscard={() => {
                            setDraft(saved);
                            setShowErrors(false);
                        }}
                    />
                ) : null}
            </div>
            <aside className="igr:space-y-4 igr:lg:sticky igr:lg:top-4">
                <Preview draft={draft} />
            </aside>
        </div>
    );
}

function TextField({
    id,
    label,
    value,
    max,
    readOnly,
    onChange,
    error,
}: {
    id: string;
    label: string;
    value: string;
    max: number;
    readOnly: boolean;
    onChange: (value: string) => void;
    error?: string | undefined;
}) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input id={id} value={value} maxLength={max} readOnly={readOnly} aria-invalid={error ? true : undefined} onChange={(e) => onChange(e.target.value)} />
            <FieldError message={error} />
        </div>
    );
}

function StatusToggle({ status, disabled, onChange }: { status: 'active' | 'paused'; disabled: boolean; onChange: (status: 'active' | 'paused') => void }) {
    const { t } = useTranslation();
    const states = useRadioGroup({ value: status, options: ['active', 'paused'], onChange, disabled });
    return (
        <div {...states.group} aria-label={t('survey.status.label')} className="igr:flex igr:shrink-0 igr:rounded-md igr:border igr:p-0.5 igr:text-caption">
            {(['active', 'paused'] as const).map((s) => (
                <button
                    key={s}
                    {...states.option(s)}
                    className={cn(
                        'igr:flex igr:items-center igr:gap-1.5 igr:rounded igr:px-2 igr:py-1 igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                        status === s ? 'igr:bg-muted igr:font-medium igr:text-foreground' : 'igr:text-muted-foreground igr:enabled:hover:text-foreground',
                    )}
                >
                    <span aria-hidden="true" className={cn('igr:size-1.5 igr:rounded-full', s === 'active' ? 'igr:bg-success-icon' : 'igr:bg-muted-foreground')} />
                    {t(`survey.status.${s}`)}
                </button>
            ))}
        </div>
    );
}

/** Vista previa del widget tal como se verá en la página de gracias. */
function Preview({ draft }: { draft: SurveyDraft }) {
    const { t } = useTranslation();
    const [selected, setSelected] = useState<string | null>(null);
    const [thanks, setThanks] = useState(false);

    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-center igr:justify-between">
                <CardTitle>{t('survey.preview.title')}</CardTitle>
                <Button variant="ghost" size="sm" onClick={() => setThanks(!thanks)}>
                    {thanks ? t('survey.preview.showQuestion') : t('survey.preview.showThanks')}
                </Button>
            </CardHeader>
            <CardContent>
                {/* En su lugar (0.61.0): la página de gracias de la tienda en un celular, con la encuesta debajo del pedido. */}
                <DeviceFrame device="mobile" label={t('survey.preview.frame')} height={460}>
                    <div className="igr:space-y-3 igr:bg-background igr:p-3">
                        <div className="igr:flex igr:items-center igr:gap-2">
                            <CheckCircle2 aria-hidden className="igr:size-5 igr:shrink-0 igr:text-success" />
                            <div className="igr:min-w-0">
                                <p className="igr:text-support igr:font-semibold">{t('survey.preview.thanksPage')}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">{t('survey.preview.order')}</p>
                            </div>
                        </div>
                        <div className="igr:space-y-1.5" aria-hidden>
                            <div className="igr:h-2 igr:w-4/5 igr:rounded igr:bg-muted" />
                            <div className="igr:h-2 igr:w-3/5 igr:rounded igr:bg-muted" />
                        </div>
                        <div className={cn('igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-sm', draft.status === 'paused' && 'igr:opacity-60')} aria-live="polite">
                            {thanks ? (
                                <p className="igr:py-6 igr:text-center igr:text-body igr:font-medium">{draft.thanks || '—'}</p>
                            ) : (
                                <>
                                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{draft.title || '—'}</p>
                                    <p className="igr:mt-1 igr:text-body igr:font-semibold">{draft.question || '—'}</p>
                                    <div className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-1.5">
                                        {draft.options.map((o) => (
                                            <button
                                                key={o.uid}
                                                type="button"
                                                aria-pressed={selected === o.uid}
                                                onClick={() => setSelected(o.uid)}
                                                className={cn(
                                                    'igr:rounded-full igr:border igr:px-3 igr:py-1 igr:text-caption igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                                    selected === o.uid ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:hover:bg-accent',
                                                )}
                                            >
                                                {o.label || '…'}
                                            </button>
                                        ))}
                                        {draft.allow_other && (
                                            <button
                                                type="button"
                                                aria-pressed={selected === '__other'}
                                                onClick={() => setSelected('__other')}
                                                className={cn(
                                                    'igr:rounded-full igr:border igr:border-dashed igr:px-3 igr:py-1 igr:text-caption igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                                    selected === '__other' ? 'igr:border-primary igr:text-primary' : 'igr:hover:bg-accent',
                                                )}
                                            >
                                                {draft.other_label || t('survey.preview.other')}
                                            </button>
                                        )}
                                    </div>
                                    {selected === '__other' && <Input className="igr:mt-2" placeholder={t('survey.preview.otherPlaceholder')} aria-label={t('survey.preview.otherPlaceholder')} />}
                                </>
                            )}
                        </div>
                    </div>
                </DeviceFrame>
                {draft.status === 'paused' && <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t('survey.preview.paused')}</p>}
            </CardContent>
        </Card>
    );
}

/**
 * Lo que responden tus clientes, arriba de todo: la conclusión (la respuesta más común), el reparto en barras de un solo
 * tono y el enlace al tablero que lo cruza con lo que mide la web.
 */
function Breakdown({ survey }: { survey: HdyhauSurvey }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = breakdown(survey.responses.by_answer, survey.responses.total);
    const max = Math.max(1, ...rows.map((r) => r.count));
    const top = rows[0];

    return (
        <Card>
            <CardHeader className="igr:flex igr:flex-row igr:flex-wrap igr:items-start igr:justify-between igr:gap-2 igr:space-y-0">
                <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">
                        {t('survey.breakdown.title')} · {t('survey.breakdown.total', { count: survey.responses.total, formatted: formatNumber(survey.responses.total, workspace.locale) })}
                    </p>
                    <CardTitle className="igr:mt-0.5">
                        {top ? t('survey.breakdown.top', { answer: answerLabel(survey, top.answer), share: formatPercent(top.share, workspace.locale) }) : t('survey.breakdown.empty')}
                    </CardTitle>
                    <CardDescription className="igr:mt-0.5">{top ? t('survey.breakdown.help') : t('survey.breakdown.emptyHelp')}</CardDescription>
                </div>
                {top ? (
                    <Button asChild variant="outline" size="sm">
                        <Link to={`/w/${workspace.id}/analitica/como-nos-conociste`}>
                            {t('survey.breakdown.compare')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                ) : null}
            </CardHeader>
            {rows.length === 0 ? <ExampleBreakdown survey={survey} /> : null}
            {rows.length > 0 ? (
                <CardContent>
                    <ul className="igr:grid igr:gap-x-8 igr:gap-y-2.5 igr:md:grid-cols-2">
                        {rows.map((r) => (
                            <li key={r.answer}>
                                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-support">
                                    <span className="igr:truncate">{answerLabel(survey, r.answer)}</span>
                                    <span className="igr:shrink-0 igr:text-caption igr:tabular-nums igr:text-muted-foreground">
                                        {formatNumber(r.count, workspace.locale)} · {formatPercent(r.share, workspace.locale)}
                                    </span>
                                </div>
                                <div className="igr:mt-1 igr:h-1.5 igr:rounded-full igr:bg-muted" aria-hidden="true">
                                    <div className="igr:h-1.5 igr:rounded-full igr:bg-primary" style={{ width: `${Math.max(2, (r.count / max) * 100)}%` }} />
                                </div>
                            </li>
                        ))}
                    </ul>
                    <OtherAnswers survey={survey} />
                </CardContent>
            ) : null}
        </Card>
    );
}

/** Cuántas respuestas libres se ven antes de «Ver las N». */
const OTHERS_SHOWN = 5;

/** Lo que la gente escribió en «Otro» (0.84.0), lo más repetido primero: ahí aparecen los canales que la encuesta no tiene. */
function OtherAnswers({ survey }: { survey: HdyhauSurvey }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [all, setAll] = useState(false);
    const others = survey.responses.others ?? [];
    if (others.length === 0) return null;
    const label = answerLabel(survey, OTHER_KEY);
    return (
        <section aria-labelledby="survey-others" className="igr:mt-5 igr:border-t igr:border-border/70 igr:pt-4">
            <h3 id="survey-others" className="igr:text-support igr:font-medium">
                {t('survey.others.title', { label })}
            </h3>
            <p className="igr:text-support igr:text-muted-foreground">{t('survey.others.help')}</p>
            <ul className="igr:mt-1 igr:divide-y igr:divide-border/70">
                {others.slice(0, all ? undefined : OTHERS_SHOWN).map((o) => (
                    <li key={o.text} className="igr:flex igr:items-baseline igr:justify-between igr:gap-4 igr:py-2.5 igr:text-support">
                        <span className="igr:min-w-0 igr:break-words">«{o.text}»</span>
                        <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                            {o.count > 1 ? t('survey.others.people', { count: o.count, formatted: formatNumber(o.count, workspace.locale) }) : formatDate(o.last_at, workspace.locale, workspace.timezone)}
                        </span>
                    </li>
                ))}
            </ul>
            {others.length > OTHERS_SHOWN && !all ? (
                <Button variant="ghost" size="sm" className="igr:mt-1" onClick={() => setAll(true)}>
                    {t('survey.others.all', { count: others.length })}
                </Button>
            ) : null}
        </section>
    );
}

/**
 * Antes de la primera respuesta (0.61.0): cómo se verá el reparto con las opciones de tu encuesta, en barras tenues y
 * marcado «Ejemplo», para que se entienda qué vas a aprender.
 */
function ExampleBreakdown({ survey }: { survey: HdyhauSurvey }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = exampleBreakdown(survey.questions.options);
    if (rows.length === 0) return null;
    const max = rows[0]?.share ?? 1;
    return (
        <CardContent>
            <div className="igr:rounded-lg igr:border igr:border-dashed igr:p-4" role="group" aria-label={t('survey.breakdown.exampleLabel')}>
                <div className="igr:mb-3 igr:flex igr:items-center igr:justify-between igr:gap-2">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('survey.breakdown.exampleTitle')}</p>
                    <span className="igr:rounded-full igr:bg-muted igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('survey.breakdown.example')}</span>
                </div>
                <ul className="igr:grid igr:gap-x-8 igr:gap-y-2.5 igr:md:grid-cols-2">
                    {rows.map((r) => (
                        <li key={r.label}>
                            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-support igr:text-muted-foreground">
                                <span className="igr:truncate">{r.label}</span>
                                <span className="igr:shrink-0 igr:text-caption igr:tabular-nums">{formatPercent(r.share, workspace.locale)}</span>
                            </div>
                            <div className="igr:mt-1 igr:h-1.5 igr:rounded-full igr:bg-muted" aria-hidden="true">
                                <div className="igr:h-1.5 igr:rounded-full igr:bg-primary/35" style={{ width: `${(r.share / max) * 100}%` }} />
                            </div>
                        </li>
                    ))}
                </ul>
            </div>
        </CardContent>
    );
}
