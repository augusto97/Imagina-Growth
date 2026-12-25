import { ArrowDownRight, ArrowUpRight, MessageSquareText, Minus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import type { PreviewDevice } from '@/components/ui/device-frame';
import { HelpTip } from '@/components/ui/help-tip';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatPoints, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { CategoryBars, Legend, LineTrend } from '@/features/analytics/components/charts';
import { useFormatters } from '@/features/analytics/format';
import { useChartTheme, type ChartTheme } from '@/features/analytics/theme';
import { useAudience } from '@/features/onsite/audience';
import { blockedByError } from '@/lib/staleQuery';
import { leaveFor } from '@/lib/unsaved';
import { useReviewSettings, useSaveSurvey, useSurvey, useSurveyReport } from './api';
import { CATEGORY_ORDER, CHANNELS, parseEmails, surveyCategory, surveyDraft, surveyMoments, surveyProblems, toggleChannel, type SurveyDraft } from './logic';
import { categoryShares, categoryTone, filterRecent, recentCounts, scoreDelta, scoreText, type CommentFilter } from './overview';
import { PreviewShell, SurveyPagePreview, type SurveyView } from './StorePreview';
import type { SurveyAfter, SurveyCategory, SurveyKind, SurveyReport, SurveySettings } from './types';

const PERIODS = [30, 90, 365] as const;

/** Color por categoría (sigue a la categoría, nunca a su posición): promotor azul, detractor naranja, pasivo gris. */
function categoryColor(theme: ChartTheme, cat: SurveyCategory): string {
    if (cat === 'promoter' || cat === 'satisfied') return theme.series[0] ?? '#2a78d6';
    if (cat === 'detractor' || cat === 'unsatisfied') return theme.series[1] ?? '#eb6834';
    return theme.muted;
}

/** NPS y CSAT (M15, flujo 17): tablero y ajustes de cada encuesta. Rediseño 0.61.0: la nota con su comparación, el reparto, los comentarios filtrables y la página de la encuesta en vivo. */
export function SurveysTab() {
    const { t } = useTranslation();
    const [kind, setKind] = useState<SurveyKind>('nps');
    const [days, setDays] = useState<number>(90);
    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                <SegmentedControl<SurveyKind>
                    label={t('reviews.surveys.kind')}
                    value={kind}
                    onChange={(next) => leaveFor(() => setKind(next))}
                    options={(['nps', 'csat'] as const).map((k) => ({ value: k, label: t(`reviews.surveys.kinds.${k}`) }))}
                />
                <SegmentedControl<string>
                    label={t('reviews.surveys.period')}
                    value={String(days)}
                    onChange={(v) => setDays(Number(v))}
                    options={PERIODS.map((d) => ({ value: String(d), label: t(`reviews.surveys.periods.${d}`) }))}
                />
            </div>
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_380px]">
                <Report kind={kind} days={days} />
                <SurveyForm key={kind} kind={kind} />
            </div>
        </div>
    );
}

function Report({ kind, days }: { kind: SurveyKind; days: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const report = useSurveyReport(workspace.id, kind, days);
    if (blockedByError(report)) return <ErrorState error={report.error} onRetry={() => void report.refetch()} />;
    if (report.isPending) {
        return (
            <div className="igr:space-y-4" aria-hidden>
                <Card className="igr:grid igr:gap-6 igr:p-5 igr:md:grid-cols-[14rem_minmax(0,1fr)]">
                    <div className="igr:space-y-2">
                        <Skeleton className="igr:h-3.5 igr:w-16" />
                        <Skeleton className="igr:h-11 igr:w-24" />
                        <Skeleton className="igr:h-4 igr:w-40" />
                    </div>
                    <div className="igr:space-y-3">
                        <Skeleton className="igr:h-4 igr:w-40" />
                        <Skeleton className="igr:h-3 igr:w-full igr:rounded-full" />
                        <Skeleton className="igr:h-4 igr:w-64" />
                    </div>
                </Card>
                <Skeleton className="igr:h-72 igr:rounded-xl" />
            </div>
        );
    }
    const r = report.data;
    return (
        <div className="igr:space-y-4">
            <StaleLine query={report} />
            {r.responses > 0 ? <ScoreHero report={r} /> : null}
            {r.responses === 0 ? (
                <EmptyState
                    icon={MessageSquareText}
                    title={t('reviews.surveys.emptyTitle')}
                    description={
                        r.previous && r.previous.responses > 0
                            ? t('reviews.surveys.emptyPrevious', { count: r.previous.responses, days: r.days })
                            : r.sent > 0
                              ? t('reviews.surveys.emptySent', { count: r.sent })
                              : t('reviews.surveys.emptyDescription')
                    }
                />
            ) : (
                <>
                    <div className="igr:@container">
                        <div className="igr:grid igr:gap-4 igr:@5xl:grid-cols-2">
                            <Card className="igr:min-w-0">
                                <CardHeader>
                                    <CardTitle>{t('reviews.surveys.distribution')}</CardTitle>
                                    <CardDescription>{t(`reviews.surveys.distributionHelp.${kind}`)}</CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <Distribution report={r} />
                                </CardContent>
                            </Card>
                            <Card className="igr:min-w-0">
                                <CardHeader>
                                    <CardTitle>{t(`reviews.surveys.trend.${kind}`)}</CardTitle>
                                    <CardDescription>{t('reviews.surveys.trendHelp')}</CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <Trend report={r} />
                                </CardContent>
                            </Card>
                        </div>
                    </div>
                    <Comments report={r} />
                </>
            )}
        </div>
    );
}

/** La nota grande con su cambio contra el periodo anterior, el reparto por categoría y las respuestas sobre las enviadas. */
function ScoreHero({ report: r }: { report: SurveyReport }) {
    const { t } = useTranslation();
    const theme = useChartTheme();
    const fmt = useFormatters();
    // Se compara lo que se lee: las dos notas redondeadas como se muestran («+47» frente a «+49» son 2 puntos).
    const round = (n: number | null | undefined) => (n === null || n === undefined ? null : Math.round(n));
    const delta = scoreDelta(round(r.score), round(r.previous?.score));
    const shares = categoryShares(r);
    const text = (n: number | null) => scoreText(r.kind, n === null ? null : Math.round(n), (v) => fmt.number(v));
    return (
        <Card className="igr:@container igr:overflow-hidden">
            <div className="igr:grid igr:divide-y igr:@2xl:grid-cols-[minmax(0,15rem)_minmax(0,1fr)] igr:@2xl:divide-x igr:@2xl:divide-y-0">
                <div className="igr:p-5">
                    <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium igr:text-muted-foreground">
                        {t(`reviews.surveys.score.${r.kind}`)}
                        <HelpTip content={t(`reviews.surveys.scoreHelp.${r.kind}`)} label={t(`reviews.surveys.score.${r.kind}`)} />
                    </p>
                    <p className="igr:mt-2 igr:text-hero igr:leading-none igr:font-semibold igr:tracking-tight igr:tabular-nums">{text(r.score)}</p>
                    <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">{t(`reviews.surveys.scoreHint.${r.kind}`)}</p>
                    <p className="igr:mt-3 igr:text-caption">
                        {delta === null ? (
                            <span className="igr:text-muted-foreground">{r.previous && r.previous.responses === 0 ? t('reviews.surveys.noPrevious', { count: r.days }) : '\u00a0'}</span>
                        ) : (
                            <span
                                className={cn(
                                    'igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:px-2 igr:py-0.5 igr:font-medium',
                                    delta > 0 ? 'igr:bg-success-soft igr:text-success' : delta < 0 ? 'igr:bg-destructive-soft igr:text-destructive' : 'igr:bg-muted igr:text-muted-foreground',
                                )}
                            >
                                {delta > 0 ? (
                                    <ArrowUpRight className="igr:size-3.5" aria-hidden />
                                ) : delta < 0 ? (
                                    <ArrowDownRight className="igr:size-3.5" aria-hidden />
                                ) : (
                                    <Minus className="igr:size-3.5" aria-hidden />
                                )}
                                {delta === 0 ? t('reviews.surveys.noChange') : t('reviews.surveys.delta', { count: Math.abs(delta), n: fmt.number(Math.abs(delta)) })}
                            </span>
                        )}
                        {delta !== null ? (
                            <span className="igr:ml-1.5 igr:text-muted-foreground">{t('reviews.surveys.vsPrevious', { count: r.days, score: text(r.previous?.score ?? null) })}</span>
                        ) : null}
                    </p>
                </div>
                <div className="igr:flex igr:flex-col igr:justify-between igr:gap-4 igr:p-5">
                    <div>
                        <p className="igr:text-support igr:font-medium igr:text-muted-foreground">{t('reviews.surveys.breakdown')}</p>
                        <div
                            className="igr:mt-3 igr:flex igr:h-3 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted"
                            role="img"
                            aria-label={shares.map((c) => `${t(`reviews.surveys.categories.${c.category}`)} ${fmt.percent(c.share, 0)}`).join(', ')}
                        >
                            {shares.map((c) =>
                                c.share > 0 ? <span key={c.category} className="igr:h-full" style={{ width: `${c.share * 100}%`, background: categoryColor(theme, c.category) }} /> : null,
                            )}
                        </div>
                        <ul className="igr:mt-3 igr:grid igr:gap-2 igr:@md:grid-cols-3">
                            {shares.map((c) => (
                                <li key={c.category} className="igr:flex igr:items-start igr:gap-2">
                                    <span className="igr:mt-1 igr:size-2.5 igr:shrink-0 igr:rounded-full" style={{ background: categoryColor(theme, c.category) }} aria-hidden />
                                    <span className="igr:min-w-0">
                                        <span className="igr:block igr:text-support igr:font-medium">{t(`reviews.surveys.categories.${c.category}`)}</span>
                                        <span className="igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                            {fmt.percent(c.share, 0)} · {t('reviews.surveys.people', { count: c.count, n: fmt.number(c.count) })}
                                        </span>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                    <div className="igr:flex igr:flex-wrap igr:gap-x-8 igr:gap-y-2 igr:border-t igr:pt-3 igr:text-support">
                        <span>
                            <span className="igr:font-semibold igr:tabular-nums">{fmt.number(r.responses)}</span>{' '}
                            <span className="igr:text-muted-foreground">{t('reviews.surveys.responsesLabel', { count: r.responses })}</span>
                        </span>
                        <span>
                            <span className="igr:font-semibold igr:tabular-nums">{fmt.percent(r.response_rate, 0)}</span>{' '}
                            <span className="igr:text-muted-foreground">{t('reviews.surveys.rateLabel')}</span>
                            <span className="igr:ml-1 igr:text-caption igr:text-muted-foreground">({t('reviews.surveys.sent', { count: r.sent })})</span>
                        </span>
                    </div>
                </div>
            </div>
        </Card>
    );
}

/** Las respuestas recientes con su comentario, filtradas por categoría con un clic. */
function Comments({ report }: { report: SurveyReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [category, setCategory] = useState<CommentFilter>('all');
    const [onlyComments, setOnlyComments] = useState(true);
    const counts = recentCounts(report.recent, onlyComments);
    const rows = filterRecent(report.recent, category, onlyComments);
    return (
        <Card>
            <CardHeader className="igr:flex igr:flex-row igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div>
                    <CardTitle>{t('reviews.surveys.recent')}</CardTitle>
                    <CardDescription>{t('reviews.surveys.recentHelp')}</CardDescription>
                </div>
                <label className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:whitespace-nowrap">
                    <input type="checkbox" className="igr:size-4" checked={onlyComments} onChange={(e) => setOnlyComments(e.target.checked)} />
                    {t('reviews.surveys.onlyComments')}
                </label>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                <ChipGroup label={t('reviews.surveys.filterComments')} scroll>
                    <Chip pressed={category === 'all'} count={counts.all ?? 0} onClick={() => setCategory('all')}>
                        {t('reviews.surveys.allCategories')}
                    </Chip>
                    {CATEGORY_ORDER[report.kind].map((c) => (
                        <Chip key={c} pressed={category === c} count={counts[c] ?? 0} onClick={() => setCategory(category === c ? 'all' : c)}>
                            {t(`reviews.surveys.categories.${c}`)}
                        </Chip>
                    ))}
                </ChipGroup>
                {rows.length === 0 ? (
                    <p className="igr:rounded-lg igr:border igr:border-dashed igr:px-4 igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('reviews.surveys.noComments')}</p>
                ) : (
                    <ul className="igr:divide-y">
                        {rows.map((row) => {
                            const tone = categoryTone(row.category);
                            return (
                                <li key={row.id} className="igr:flex igr:gap-3 igr:py-3">
                                    <span
                                        className={cn(
                                            'igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:text-heading igr:font-semibold igr:tabular-nums',
                                            tone === 'good' ? 'igr:bg-success-soft igr:text-success' : tone === 'bad' ? 'igr:bg-warning-soft igr:text-warning' : 'igr:bg-muted igr:text-muted-foreground',
                                        )}
                                        aria-label={t('reviews.surveys.scoreTitle', { score: row.score })}
                                    >
                                        {row.score}
                                    </span>
                                    <div className="igr:min-w-0 igr:flex-1 igr:text-support">
                                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                                            <span className="igr:font-medium">{t(`reviews.surveys.category.${row.category}`)}</span>
                                            <span className="igr:text-caption igr:text-muted-foreground" title={formatDateTime(row.created_at, workspace.locale, workspace.timezone)}>
                                                {formatRelative(row.created_at, workspace.locale)}
                                            </span>
                                            {row.order ? <span className="igr:text-caption igr:text-muted-foreground">{t('reviews.card.order', { number: row.order })}</span> : null}
                                            {row.service ? <span className="igr:text-caption igr:text-muted-foreground">{row.service}</span> : null}
                                            {row.contact_id ? (
                                                <Link className="igr:ml-auto igr:text-caption igr:text-primary igr:hover:underline" to={`/w/${workspace.id}/contactos/${row.contact_id}`}>
                                                    {t('reviews.card.profile')}
                                                </Link>
                                            ) : null}
                                        </div>
                                        {row.comment ? (
                                            <p className="igr:mt-1 igr:whitespace-pre-line igr:leading-relaxed">{row.comment}</p>
                                        ) : (
                                            <p className="igr:mt-1 igr:text-caption igr:italic igr:text-muted-foreground">{t('reviews.surveys.noComment')}</p>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

/** Respuestas por nota, coloreadas por categoría, con leyenda y vista de tabla. */
function Distribution({ report }: { report: SurveyReport }) {
    const { t } = useTranslation();
    const theme = useChartTheme();
    const fmt = useFormatters();
    const [table, setTable] = useState(false);
    // Una columna por categoría (apiladas): cada nota llena solo la de su categoría, así el color sigue a la categoría.
    const data = Object.entries(report.distribution)
        .map(([score, count]) => {
            const category = surveyCategory(report.kind, Number(score));
            return { score: Number(score), count, category, [category]: count };
        })
        .sort((a, b) => a.score - b.score);
    const total = Math.max(1, report.responses);
    return (
        <div>
            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                <Legend
                    items={CATEGORY_ORDER[report.kind].map((c) => ({
                        label: `${t(`reviews.surveys.categories.${c}`)} · ${fmt.percent((report.categories[c] ?? 0) / total, 0)}`,
                        color: categoryColor(theme, c),
                    }))}
                />
                <Button size="sm" variant="ghost" onClick={() => setTable(!table)} aria-pressed={table}>
                    {table ? t('reviews.surveys.showChart') : t('reviews.surveys.showTable')}
                </Button>
            </div>
            {table ? (
                <Table>
                    <THead>
                        <TR>
                            <TH>{t('reviews.surveys.scoreCol')}</TH>
                            <TH>{t('reviews.surveys.categoryCol')}</TH>
                            <TH className="igr:text-right">{t('reviews.surveys.responses')}</TH>
                        </TR>
                    </THead>
                    <TBody>
                        {data.map((d) => (
                            <TR key={d.score}>
                                <TD className="igr:tabular-nums">{d.score}</TD>
                                <TD>{t(`reviews.surveys.categories.${d.category}`)}</TD>
                                <TD className="igr:text-right igr:tabular-nums">{fmt.number(d.count)}</TD>
                            </TR>
                        ))}
                    </TBody>
                </Table>
            ) : (
                <CategoryBars
                    data={data}
                    x="score"
                    stacked
                    legend={false}
                    height={220}
                    series={CATEGORY_ORDER[report.kind].map((c) => ({ key: c, label: t(`reviews.surveys.categories.${c}`), color: categoryColor(theme, c) }))}
                    ariaLabel={t('reviews.surveys.distribution')}
                    tooltip={(row) => ({
                        title: t('reviews.surveys.scoreTitle', { score: row.score }),
                        rows: [{ label: t(`reviews.surveys.categories.${row.category}`), value: `${fmt.number(row.count)} · ${fmt.percent(row.count / total, 0)}`, color: categoryColor(theme, row.category) }],
                    })}
                />
            )}
        </div>
    );
}

/** Nota por semana: una sola serie (línea de 2px, puntos de 8px y cruz al pasar el mouse). */
function Trend({ report }: { report: SurveyReport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const theme = useChartTheme();
    const fmt = useFormatters();
    const color = theme.series[0] ?? '#2a78d6';
    const domain: [number, number] = report.kind === 'nps' ? [-100, 100] : [0, 100];
    const label = (v: number) => (report.kind === 'nps' ? formatPoints(v, workspace.locale, 0) : `${fmt.decimal(v, 0)} %`);
    return (
        <LineTrend
            data={report.trend}
            x="week"
            y="score"
            color={color}
            height={220}
            domain={domain}
            referenceY={report.kind === 'nps' ? 0 : undefined}
            xTick={(v) => formatDate(v, workspace.locale, 'UTC')}
            yTick={label}
            ariaLabel={t(`reviews.surveys.trend.${report.kind}`)}
            tooltip={(row) => ({
                title: t('reviews.surveys.weekOf', { date: formatDate(row.week, workspace.locale, 'UTC') }),
                rows: [
                    { label: t(`reviews.surveys.score.${report.kind}`), value: label(row.score), color },
                    { label: t('reviews.surveys.responses'), value: fmt.number(row.responses) },
                ],
            })}
        />
    );
}

function SurveyForm({ kind }: { kind: SurveyKind }) {
    const { workspace } = useWorkspace();
    const survey = useSurvey(workspace.id, kind);
    if (blockedByError(survey)) return <ErrorState error={survey.error} onRetry={() => void survey.refetch()} />;
    if (survey.isPending) return <Skeleton className="igr:h-[32rem]" />;
    return (
        <>
            <StaleLine query={survey} />
            <SurveyEditor key={survey.data.id} kind={kind} survey={survey.data} />
        </>
    );
}

function SurveyEditor({ kind, survey }: { kind: SurveyKind; survey: SurveySettings }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canEdit = useCan('manageMarketing');
    const settings = useReviewSettings(workspace.id);
    const save = useSaveSurvey(workspace.id, kind);
    const [draft, setDraft] = useState<SurveyDraft>(() => surveyDraft(survey));
    const [emails, setEmails] = useState(survey.alert_emails.join(', '));
    const [showErrors, setShowErrors] = useState(false);
    const problems = surveyProblems({ ...draft, alert_emails: parseEmails(emails) }, kind);
    const set = (patch: Partial<SurveyDraft>) => setDraft({ ...draft, ...patch });
    const templates = settings.data?.options.templates;
    const { orders, services } = useAudience();
    const needsOrders = draft.after === 'completed' || draft.after === 'paid';
    const initial = surveyDraft(survey);
    const dirty = JSON.stringify({ ...draft, alert_emails: parseEmails(emails) }) !== JSON.stringify(initial);
    const discard = () => {
        setDraft(initial);
        setEmails(survey.alert_emails.join(', '));
        setShowErrors(false);
    };

    const submit = () => {
        if (problems.length > 0) {
            setShowErrors(true);
            return;
        }
        save.mutate(
            { ...draft, alert_emails: parseEmails(emails) },
            {
                onSuccess: (fresh) => {
                    // Como quedó en el servidor (sin espacios de más): si no, seguiría «sin guardar».
                    setDraft(surveyDraft(fresh));
                    setEmails(fresh.alert_emails.join(', '));
                    setShowErrors(false);
                    toast.success(t('reviews.surveys.saved'));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };
    useUnsaved(dirty, submit, { within: ['tab'] });

    return (
        <div className="igr:space-y-4">
            <SurveyPreviewAside kind={kind} question={draft.question} commentLabel={draft.comment_label} thanks={draft.thanks} />
            <Card>
                <CardHeader>
                    <CardTitle>{t(`reviews.surveys.settingsTitle.${kind}`)}</CardTitle>
                    <CardDescription>{t(`reviews.surveys.settingsDescription.${kind}`)}</CardDescription>
                </CardHeader>
                <CardContent className="igr:space-y-4">
                    <fieldset disabled={!canEdit} className="igr:space-y-4">
                        <Switch checked={draft.status === 'active'} onCheckedChange={(on) => set({ status: on ? 'active' : 'paused' })} label={t('reviews.surveys.active')} />
                        <div>
                            <Label htmlFor={`sv-q-${kind}`}>{t('reviews.surveys.question')}</Label>
                            <Textarea id={`sv-q-${kind}`} className="igr:mt-1.5" rows={2} maxLength={240} value={draft.question} onChange={(e) => set({ question: e.target.value })} />
                            {showErrors && problems.includes('question') ? <FieldError message={t('reviews.surveys.problems.question')} /> : null}
                        </div>
                        <div>
                            <Label htmlFor={`sv-c-${kind}`}>{t('reviews.surveys.commentLabel')}</Label>
                            <Input id={`sv-c-${kind}`} className="igr:mt-1.5" maxLength={160} value={draft.comment_label} onChange={(e) => set({ comment_label: e.target.value })} />
                        </div>
                        <div>
                            <Label htmlFor={`sv-t-${kind}`}>{t('reviews.surveys.thanks')}</Label>
                            <Input id={`sv-t-${kind}`} className="igr:mt-1.5" maxLength={200} value={draft.thanks} onChange={(e) => set({ thanks: e.target.value })} />
                            {showErrors && problems.includes('thanks') ? <FieldError message={t('reviews.surveys.problems.thanks')} /> : null}
                        </div>
                        <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                            <div>
                                <Label htmlFor={`sv-a-${kind}`}>{t('reviews.surveys.after')}</Label>
                                <Select id={`sv-a-${kind}`} className="igr:mt-1.5" value={draft.after} onChange={(e) => set({ after: e.target.value as SurveyAfter })}>
                                    {surveyMoments({ store: orders, services: services || !orders }, survey.after).map((a) => (
                                        <option key={a} value={a}>
                                            {t(`reviews.surveys.moments.${a}`)}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                            <div>
                                <Label htmlFor={`sv-d-${kind}`}>{t('reviews.surveys.days')}</Label>
                                <Input id={`sv-d-${kind}`} className="igr:mt-1.5" type="number" min={0} max={120} value={draft.days} onChange={(e) => set({ days: Number(e.target.value) })} />
                            </div>
                        </div>
                        {needsOrders && !orders ? (
                            <p className="igr:text-caption igr:text-warning">{t('reviews.surveys.noOrders')}</p>
                        ) : needsOrders ? null : (
                            <p className="igr:text-caption igr:text-muted-foreground">{t(`reviews.surveys.momentHelp.${draft.after === 'appointment' ? 'appointment' : 'lead_won'}`)}</p>
                        )}
                        <fieldset>
                            <legend className="igr:text-support igr:font-medium">{t('reviews.surveys.channels')}</legend>
                            <div className="igr:mt-1.5 igr:space-y-2">
                                {CHANNELS.map((c) => (
                                    <div key={c} className="igr:space-y-1.5">
                                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                            <input type="checkbox" className="igr:size-4" checked={draft.channels.includes(c)} onChange={() => set({ channels: toggleChannel(draft.channels, c) })} />
                                            {t(`reviews.channels.${c}`)}
                                            {draft.channels.includes(c) ? (
                                                <span className="igr:text-caption igr:text-muted-foreground">{t('reviews.settings.order', { n: draft.channels.indexOf(c) + 1 })}</span>
                                            ) : null}
                                        </label>
                                        {draft.channels.includes(c) ? (
                                            <Select
                                                aria-label={t('reviews.settings.templateFor', { channel: t(`reviews.channels.${c}`) })}
                                                value={draft[`${c}_template_id`] ?? ''}
                                                onChange={(e) => set({ [`${c}_template_id`]: e.target.value === '' ? null : e.target.value })}
                                            >
                                                <option value="">{c === 'email' && kind === 'nps' ? t('reviews.surveys.libraryTemplate') : t('reviews.settings.chooseTemplate')}</option>
                                                {(templates?.[c] ?? []).map((tpl) => (
                                                    <option key={tpl.id} value={tpl.id}>
                                                        {tpl.name}
                                                    </option>
                                                ))}
                                            </Select>
                                        ) : null}
                                    </div>
                                ))}
                            </div>
                            {showErrors && problems.includes('noChannel') ? <FieldError message={t('reviews.settings.problems.noChannel')} /> : null}
                            {showErrors && problems.includes('whatsappTemplate') ? <FieldError message={t('reviews.settings.problems.whatsappTemplate')} /> : null}
                            {showErrors && problems.includes('csatTemplate') ? <FieldError message={t('reviews.surveys.problems.csatTemplate')} /> : null}
                        </fieldset>
                        <div>
                            <Label htmlFor={`sv-th-${kind}`}>{t(`reviews.surveys.threshold.${kind}`)}</Label>
                            <Input
                                id={`sv-th-${kind}`}
                                className="igr:mt-1.5"
                                type="number"
                                min={-1}
                                max={survey.scale.max}
                                value={draft.alert_threshold}
                                onChange={(e) => set({ alert_threshold: Number(e.target.value) })}
                            />
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('reviews.surveys.thresholdHelp')}</p>
                        </div>
                        <div>
                            <Label htmlFor={`sv-e-${kind}`}>{t('reviews.surveys.alertEmails')}</Label>
                            <Input id={`sv-e-${kind}`} className="igr:mt-1.5" value={emails} onChange={(e) => setEmails(e.target.value)} placeholder={t('reviews.surveys.alertEmailsPlaceholder')} />
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('reviews.surveys.alertEmailsHelp')}</p>
                            {showErrors && problems.includes('alertEmails') ? <FieldError message={t('reviews.surveys.problems.alertEmails')} /> : null}
                        </div>
                    </fieldset>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('reviews.surveys.noGating')}</p>
                    {canEdit ? (
                        // La columna es angosta: como en el celular, bastan los dos botones.
                        <SaveBar dirty={dirty} saving={save.isPending} onSave={submit} onDiscard={discard} className="igr:[&>button]:flex-1 igr:[&>p]:sr-only" />
                    ) : (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('reviews.settings.readOnly')}</p>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}

/** La página de la encuesta en vivo (0.61.0): la pregunta o las gracias, en computador o celular. */
function SurveyPreviewAside({ kind, question, commentLabel, thanks }: { kind: SurveyKind; question: string; commentLabel: string; thanks: string }) {
    const { t } = useTranslation();
    const [device, setDevice] = useState<PreviewDevice>('mobile');
    const [view, setView] = useState<SurveyView>('question');
    return (
        <PreviewShell
            title={t('reviews.preview.surveyTitle')}
            description={t('reviews.preview.surveyHelp')}
            device={device}
            onDevice={setDevice}
            toolbar={
                <SegmentedControl<SurveyView>
                    size="sm"
                    label={t('reviews.preview.surveyView')}
                    value={view}
                    onChange={setView}
                    options={[
                        { value: 'question', label: t('reviews.preview.viewQuestion') },
                        { value: 'thanks', label: t('reviews.preview.viewThanks') },
                    ]}
                />
            }
        >
            <SurveyPagePreview kind={kind} question={question} commentLabel={commentLabel} thanks={thanks} view={view} device={device} />
        </PreviewShell>
    );
}
