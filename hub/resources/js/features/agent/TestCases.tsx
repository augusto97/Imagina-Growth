import { Check, CircleAlert, FlaskConical, GitCompareArrows, Pencil, Play, Plus, Sparkles, Trash2, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { BoxFold } from '@/components/ui/fold';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { WouldAsk } from '@/features/inbox/WouldAsk';
import { blockedByError } from '@/lib/staleQuery';
import { type RunDetail, type TestCase, type TestCaseInput, type TestResult, type TestRun, caseProblem, casePayload, emptyCase, runActive, runProgress, runTone } from './quality';
import { useAcceptTestCase, useDeleteTestCase, useDismissTestCase, useQualitySettings, useRunTests, useSaveTestCase, useSuggestTestCases, useTestRun, useTests } from './qualityApi';

/*
 * Casos de prueba y simulaciones (0.18.0, #36): lo que escribe el cliente, qué debe y qué no debe hacer el agente y lo
 * exacto (si pasa el chat, qué procedimiento abre, qué herramientas usa). «Correr todos» contra el borrador o lo
 * publicado; «Probar antes de publicar» compara los dos y marca lo que dejó de funcionar.
 */

const RESULT_VARIANT = { pass: 'success', fail: 'destructive', error: 'warning' } as const;

/** La parte «Casos de prueba» de «Pruébalo». */
export function TestCasesPart() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tests = useTests(workspace.id);
    const run = useRunTests(workspace.id);
    const suggest = useSuggestTestCases(workspace.id);
    const settings = useQualitySettings(workspace.id);
    const [editing, setEditing] = useState<{ id?: string; input: TestCaseInput } | null>(null);
    const [openRun, setOpenRun] = useState<string | null>(null);

    if (blockedByError(tests)) return <ErrorState error={tests.error} onRetry={() => void tests.refetch()} />;
    if (tests.isPending) {
        return (
            <div className="igr:space-y-3">
                <Skeleton className="igr:h-24 igr:rounded-xl" />
                <Skeleton className="igr:h-48 igr:rounded-xl" />
            </div>
        );
    }
    const d = tests.data;
    const last = d.last_run;
    const active = d.cases.filter((c) => c.status === 'active');
    const start = (target: 'draft' | 'published' | 'compare') =>
        run.mutate(
            { target },
            {
                onSuccess: (r) => setOpenRun(r.run.id),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const runsLeft = Math.max(0, d.limits.daily_runs - d.limits.runs_today);
    const none = d.cases.length === 0;
    const blocked = active.length === 0 || runActive(last) || run.isPending || runsLeft === 0;
    const add = (
        <Button type="button" size={none ? 'md' : 'sm'} variant={none ? 'default' : 'outline'} onClick={() => setEditing({ input: emptyCase() })} disabled={d.cases.length >= d.limits.max_saved}>
            <Plus aria-hidden />
            {t('agent.tests.new')}
        </Button>
    );
    const propose = d.ai_available ? (
        <Button
            type="button"
            size={none ? 'md' : 'sm'}
            variant={none ? 'outline' : 'ghost'}
            onClick={() => suggest.mutate(undefined, { onSuccess: () => toast.info(t('agent.tests.suggesting')), onError: (e) => toast.error(errorMessage(e, t)) })}
            loading={d.suggesting || suggest.isPending}
        >
            <Sparkles aria-hidden />
            {d.suggesting ? t('agent.tests.suggestingShort') : t('agent.tests.suggest')}
        </Button>
    ) : null;

    return (
        <div className="igr:space-y-4">
            <StaleLine query={tests} />
            {/* Sin casos no hay nada que correr ni que comparar: solo se ofrece crear el primero (0.84.0). */}
            {none || !d.can_manage ? null : d.ai_available ? (
                <div className="igr:space-y-1.5">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <Button type="button" onClick={() => start('draft')} disabled={blocked}>
                            <Play aria-hidden />
                            {active.length > d.limits.max_cases ? t('agent.tests.runSome', { run: d.limits.max_cases, total: active.length }) : t('agent.tests.runAll', { count: active.length })}
                        </Button>
                        <Button type="button" variant="outline" onClick={() => start('compare')} disabled={blocked}>
                            <GitCompareArrows aria-hidden />
                            {t('agent.tests.compare')}
                        </Button>
                        <span className="igr:text-caption igr:text-muted-foreground igr:sm:ml-auto">{t('agent.tests.runsLeft', { count: runsLeft })}</span>
                    </div>
                    {active.length > d.limits.max_cases ? <p className="igr:text-caption igr:text-muted-foreground">{t('agent.tests.runSomeHelp', { run: d.limits.max_cases })}</p> : null}
                </div>
            ) : (
                <p className="igr:text-support igr:text-muted-foreground">{t('agent.tests.aiOff')}</p>
            )}
            {last && !none ? <RunSummary run={last} onOpen={() => setOpenRun(last.id)} /> : null}
            {d.suggestions.length > 0 ? <Suggestions cases={d.suggestions} /> : null}
            {none ? (
                <EmptyState
                    icon={FlaskConical}
                    title={t('agent.tests.emptyTitle')}
                    description={t('agent.tests.emptyBody')}
                    steps={[t('agent.tests.emptyStep1'), t('agent.tests.emptyStep2'), t('agent.tests.emptyStep3')]}
                    action={d.can_manage ? add : undefined}
                    secondary={d.can_manage ? (propose ?? undefined) : undefined}
                />
            ) : (
                <Card className="igr:overflow-hidden">
                    <CardHeading
                        as="h3"
                        title={t('agent.tests.listLabel')}
                        action={
                            d.can_manage ? (
                                <>
                                    {propose}
                                    {add}
                                </>
                            ) : undefined
                        }
                    />
                    <ul className={CARD_ROWS} aria-label={t('agent.tests.listLabel')}>
                        {d.cases.map((c) => (
                            <CaseRow key={c.id} c={c} canManage={d.can_manage} onEdit={() => setEditing({ id: c.id, input: toInput(c) })} />
                        ))}
                    </ul>
                    {d.can_manage ? (
                        <div className="igr:border-t igr:px-4 igr:py-3 igr:sm:px-5">
                            <Switch
                                size="sm"
                                checked={d.settings.test_before_publish}
                                onCheckedChange={(v) => settings.mutate({ test_before_publish: v }, { onError: (e) => toast.error(errorMessage(e, t)) })}
                                label={t('agent.tests.beforePublish')}
                                description={t('agent.tests.beforePublishHelp')}
                            />
                        </div>
                    ) : null}
                </Card>
            )}
            {editing ? (
                <TestCaseDialog
                    open
                    onOpenChange={(o) => (o ? null : setEditing(null))}
                    caseId={editing.id}
                    initial={editing.input}
                    procedures={d.procedures}
                    tools={d.tools}
                />
            ) : null}
            <RunDialog runId={openRun} onOpenChange={(o) => (o ? null : setOpenRun(null))} />
        </div>
    );
}

function toInput(c: TestCase): TestCaseInput {
    return { name: c.name, messages: c.messages.length > 0 ? c.messages : [''], criteria: c.criteria, situation: c.situation, expect: c.expect, status: c.status === 'off' ? 'off' : 'active' };
}

function CaseRow({ c, canManage, onEdit }: { c: TestCase; canManage: boolean; onEdit: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const del = useDeleteTestCase(workspace.id);
    const [confirm, setConfirm] = useState(false);
    return (
        <li className={cn(CARD_ROW, 'igr:flex-wrap')}>
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                    <span className="igr:truncate">{c.name}</span>
                    {c.status === 'off' ? <Badge variant="outline">{t('agent.tests.off')}</Badge> : null}
                    {c.from_chat ? <Badge variant="info">{t('agent.tests.fromChat')}</Badge> : null}
                </p>
                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">
                    «{c.messages[0] ?? ''}»{c.messages.length > 1 ? ` · ${t('agent.tests.moreMessages', { count: c.messages.length - 1 })}` : ''} · {t('agent.tests.checks', { count: c.criteria.length })}
                </p>
            </div>
            {c.last_result ? (
                <Badge variant={RESULT_VARIANT[c.last_result]} title={c.last_run_at ? formatDateTime(c.last_run_at, workspace.locale) : undefined}>
                    {t(`agent.tests.result.${c.last_result}`)}
                </Badge>
            ) : (
                <Badge variant="outline">{t('agent.tests.result.none')}</Badge>
            )}
            {canManage ? (
                <span className="igr:flex igr:gap-1">
                    <Button type="button" size="icon" variant="ghost" onClick={onEdit} aria-label={t('agent.tests.edit', { name: c.name })}>
                        <Pencil aria-hidden />
                    </Button>
                    <Button type="button" size="icon" variant="ghost" onClick={() => setConfirm(true)} aria-label={t('agent.tests.delete', { name: c.name })}>
                        <Trash2 aria-hidden />
                    </Button>
                </span>
            ) : null}
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                tone="danger"
                title={t('agent.tests.deleteTitle')}
                description={c.name}
                confirmLabel={t('agent.tests.deleteConfirm')}
                loading={del.isPending}
                onConfirm={() => del.mutate(c.id, { onSuccess: () => setConfirm(false), onError: (e) => toast.error(errorMessage(e, t)) })}
            />
        </li>
    );
}

function Suggestions({ cases }: { cases: TestCase[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const accept = useAcceptTestCase(workspace.id);
    const dismiss = useDismissTestCase(workspace.id);
    return (
        <section className="igr:space-y-2 igr:rounded-xl igr:border igr:border-ai-line igr:bg-ai-soft igr:p-4" aria-label={t('agent.tests.suggestionsTitle')}>
            <h3 className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-semibold">
                <Sparkles className="igr:size-4 igr:text-ai-icon" aria-hidden />
                {t('agent.tests.suggestionsTitle')}
            </h3>
            <ul className="igr:space-y-2">
                {cases.map((c) => (
                    <li key={c.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-lg igr:bg-card igr:p-3">
                        <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                            <p className="igr:text-support igr:font-medium">{c.name}</p>
                            <p className="igr:text-caption igr:text-muted-foreground">«{c.messages.join(' · ')}»</p>
                            <ul className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                                {c.criteria.map((cr, i) => (
                                    <li key={i}>
                                        {t(`agent.tests.kind.${cr.kind}`)} {cr.text}
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <Button type="button" size="sm" variant="outline" onClick={() => accept.mutate(c.id, { onError: (e) => toast.error(errorMessage(e, t)) })} disabled={accept.isPending}>
                            <Check aria-hidden />
                            {t('agent.tests.accept')}
                        </Button>
                        <Button type="button" size="sm" variant="ghost" onClick={() => dismiss.mutate(c.id)} disabled={dismiss.isPending}>
                            <X aria-hidden />
                            {t('agent.tests.dismiss')}
                        </Button>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** El resumen de una corrida: en marcha con su avance, o cuántos pasaron, fallaron y dejaron de funcionar. */
export function RunSummary({ run, onOpen }: { run: TestRun; onOpen?: () => void }) {
    const { t } = useTranslation();
    const tone = runTone(run);
    const busy = runActive(run);
    return (
        <div
            className={cn(
                'igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:p-3',
                tone === 'success' && 'igr:border-success-line igr:bg-success-soft',
                tone === 'warning' && 'igr:border-warning-line igr:bg-warning-soft',
                tone === 'danger' && 'igr:border-destructive-line igr:bg-destructive-soft',
            )}
            role="status"
        >
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium">
                    {busy ? t('agent.tests.running') : t(`agent.tests.target.${run.target}`)}
                    {!busy ? ` · ${t('agent.tests.summary', { passed: run.passed, failed: run.failed, errors: run.errors })}` : ''}
                </p>
                {busy ? (
                    <div className="igr:mt-2 igr:h-1.5 igr:w-full igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                        <div className="igr:h-full igr:rounded-full igr:bg-primary igr:transition-all" style={{ width: `${Math.round(runProgress(run) * 100)}%` }} />
                    </div>
                ) : run.regressions > 0 ? (
                    <p className="igr:text-caption igr:text-destructive">{t('agent.tests.regressions', { count: run.regressions })}</p>
                ) : null}
            </div>
            {onOpen ? (
                <Button type="button" size="sm" variant="outline" onClick={onOpen}>
                    {t('agent.tests.seeRun')}
                </Button>
            ) : null}
        </div>
    );
}

/** La corrida con lo de cada caso; en «Comparar», lo publicado y el borrador lado a lado. */
export function RunDialog({ runId, onOpenChange, footer }: { runId: string | null; onOpenChange: (o: boolean) => void; footer?: (detail: RunDetail) => React.ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const detail = useTestRun(workspace.id, runId);
    return (
        <Dialog open={runId !== null} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-h-[90dvh] igr:max-w-3xl igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('agent.tests.runTitle')}</DialogTitle>
                    <DialogDescription>{t('agent.tests.runHelp')}</DialogDescription>
                </DialogHeader>
                <StaleLine query={detail} />
                {blockedByError(detail) ? <ErrorState error={detail.error} onRetry={() => void detail.refetch()} /> : null}
                {detail.isPending ? <Skeleton className="igr:h-40" /> : null}
                {detail.data ? (
                    <div className="igr:space-y-3">
                        <RunSummary run={detail.data.run} />
                        {detail.data.cases.map((row, i) => (
                            <BoxFold
                                key={row.case.id ?? i}
                                className="igr:bg-card"
                                defaultOpen={row.regression}
                                label={row.case.name}
                                aside={
                                    <span className="igr:flex igr:shrink-0 igr:flex-wrap igr:justify-end igr:gap-1.5">
                                        {row.regression ? <Badge variant="destructive">{t('agent.tests.regression')}</Badge> : null}
                                    {(['published', 'draft'] as const).map((target) => {
                                        const r = row.results[target];
                                        return r ? (
                                            <Badge key={target} variant={RESULT_VARIANT[r.status]}>
                                                {detail.data.run.target === 'compare' ? `${t(`agent.tests.side.${target}`)}: ` : ''}
                                                {t(`agent.tests.result.${r.status}`)}
                                            </Badge>
                                        ) : null;
                                    })}
                                    </span>
                                }
                                bodyClassName={cn('igr:grid igr:gap-3', detail.data.run.target === 'compare' && 'igr:md:grid-cols-2')}
                            >
                                {(['published', 'draft'] as const).map((target) => {
                                    const r = row.results[target];
                                    return r ? <ResultView key={target} result={r} title={detail.data.run.target === 'compare' ? t(`agent.tests.side.${target}`) : undefined} /> : null;
                                })}
                            </BoxFold>
                        ))}
                        {footer ? footer(detail.data) : null}
                    </div>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

function ResultView({ result, title }: { result: TestResult; title?: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:min-w-0 igr:space-y-3">
            {title ? <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{title}</p> : null}
            {result.error ? <Callout tone="warning">{t(`agent.tests.errors.${result.error}`, { defaultValue: t('agent.tests.errors.generic') })}</Callout> : null}
            <ol className="igr:space-y-1.5" aria-label={t('agent.tests.transcript')}>
                {result.transcript.map((m, i) => (
                    <li key={i} className={cn('igr:max-w-[90%] igr:rounded-lg igr:px-3 igr:py-2 igr:text-support', m.role === 'user' ? 'igr:bg-muted' : 'igr:ml-auto igr:bg-brand-soft')}>
                        <span className="igr:sr-only">{t(`agent.tests.role.${m.role}`)}: </span>
                        {m.content}
                        {/* Lo que no sabe y en un chat real le preguntaría al equipo (0.87.0). */}
                        <WouldAsk asks={m.asks} />
                    </li>
                ))}
            </ol>
            {result.verdicts.length > 0 || result.checks.length > 0 ? (
                <ul className="igr:space-y-1 igr:text-caption">
                    {result.verdicts.map((v, i) => (
                        <li key={`v${i}`} className="igr:flex igr:gap-2">
                            {v.pass ? <Check className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-success-icon" aria-label={t('agent.tests.result.pass')} /> : <CircleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-destructive-icon" aria-label={t('agent.tests.result.fail')} />}
                            <span>
                                <span className="igr:font-medium">
                                    {t(`agent.tests.kind.${v.kind}`)} {v.text}
                                </span>
                                {v.reason ? <span className="igr:block igr:text-muted-foreground">{v.reason}</span> : null}
                            </span>
                        </li>
                    ))}
                    {result.checks.map((c, i) => (
                        <li key={`c${i}`} className="igr:flex igr:gap-2">
                            {c.pass ? <Check className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-success-icon" aria-label={t('agent.tests.result.pass')} /> : <CircleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-destructive-icon" aria-label={t('agent.tests.result.fail')} />}
                            <span>{t(`agent.tests.check.${c.check}`, { expected: expectedText(c.expected, t) })}</span>
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

/** Lo esperado de una revisión exacta en palabras: sí o no, el nombre del procedimiento o la herramienta. */
export function expectedText(value: unknown, t: (key: string) => string): string {
    if (value === true) return t('agent.tests.handoffOpt.yes');
    if (value === false) return t('agent.tests.handoffOpt.no');
    if (typeof value === 'string' || typeof value === 'number') return String(value);
    return '';
}

/** Crear o cambiar un caso (también «Guardar como caso de prueba» desde un chat o «Experiencia»). */
export function TestCaseDialog({
    open,
    onOpenChange,
    caseId,
    initial,
    procedures = [],
    tools = [],
    onSaved,
}: {
    open: boolean;
    onOpenChange: (o: boolean) => void;
    caseId?: string;
    initial: TestCaseInput;
    procedures?: { key: string; name: string }[];
    tools?: string[];
    onSaved?: (c: TestCase) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveTestCase(workspace.id);
    const [input, setInput] = useState<TestCaseInput>(initial);
    const [tried, setTried] = useState(false);
    const problem = caseProblem(input);
    const set = (patch: Partial<TestCaseInput>) => setInput((prev) => ({ ...prev, ...patch }));
    const submit = () => {
        setTried(true);
        if (problem !== null) return;
        save.mutate(
            { id: caseId, input: casePayload(input) },
            {
                onSuccess: (r) => {
                    toast.success(t('agent.tests.saved'));
                    onSaved?.(r.case);
                    onOpenChange(false);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-h-[90dvh] igr:max-w-2xl igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{caseId ? t('agent.tests.editTitle') : t('agent.tests.newTitle')}</DialogTitle>
                    <DialogDescription>{t('agent.tests.editorHelp')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="tc-name">{t('agent.tests.name')}</Label>
                        <Input id="tc-name" value={input.name} maxLength={120} placeholder={t('agent.tests.namePlaceholder')} onChange={(e) => set({ name: e.target.value })} aria-invalid={tried && problem === 'name'} />
                    </div>
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:text-support igr:font-medium">{t('agent.tests.messages')}</legend>
                        {input.messages.map((m, i) => (
                            <div key={i} className="igr:flex igr:gap-2">
                                <Textarea
                                    rows={2}
                                    value={m}
                                    maxLength={1000}
                                    aria-label={t('agent.tests.messageN', { n: i + 1 })}
                                    placeholder={t('agent.tests.messagePlaceholder')}
                                    onChange={(e) => set({ messages: input.messages.map((x, j) => (j === i ? e.target.value : x)) })}
                                />
                                {input.messages.length > 1 ? (
                                    <Button type="button" size="icon" variant="ghost" aria-label={t('agent.tests.removeMessage', { n: i + 1 })} onClick={() => set({ messages: input.messages.filter((_, j) => j !== i) })}>
                                        <X aria-hidden />
                                    </Button>
                                ) : null}
                            </div>
                        ))}
                        {input.messages.length < 6 ? (
                            <Button type="button" size="sm" variant="ghost" onClick={() => set({ messages: [...input.messages, ''] })}>
                                <Plus aria-hidden />
                                {t('agent.tests.addMessage')}
                            </Button>
                        ) : null}
                        {tried && problem === 'messages' ? <p className="igr:text-caption igr:text-destructive">{t('agent.tests.problem.messages')}</p> : null}
                    </fieldset>
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:text-support igr:font-medium">{t('agent.tests.criteria')}</legend>
                        {input.criteria.map((c, i) => (
                            <div key={i} className="igr:flex igr:flex-wrap igr:gap-2 igr:sm:flex-nowrap">
                                <Select
                                    value={c.kind}
                                    aria-label={t('agent.tests.kindLabel')}
                                    className="igr:w-full igr:sm:w-36"
                                    onChange={(e) => set({ criteria: input.criteria.map((x, j) => (j === i ? { ...x, kind: e.target.value as 'must' | 'must_not' } : x)) })}
                                >
                                    <option value="must">{t('agent.tests.kind.must')}</option>
                                    <option value="must_not">{t('agent.tests.kind.must_not')}</option>
                                </Select>
                                <Input
                                    value={c.text}
                                    maxLength={200}
                                    aria-label={t('agent.tests.criterionN', { n: i + 1 })}
                                    className="igr:w-auto igr:min-w-0 igr:flex-1"
                                    placeholder={c.kind === 'must' ? t('agent.tests.mustPlaceholder') : t('agent.tests.mustNotPlaceholder')}
                                    onChange={(e) => set({ criteria: input.criteria.map((x, j) => (j === i ? { ...x, text: e.target.value } : x)) })}
                                />
                                <Button type="button" size="icon" variant="ghost" aria-label={t('agent.tests.removeCriterion', { n: i + 1 })} onClick={() => set({ criteria: input.criteria.filter((_, j) => j !== i) })}>
                                    <X aria-hidden />
                                </Button>
                            </div>
                        ))}
                        {input.criteria.length < 8 ? (
                            <Button type="button" size="sm" variant="ghost" onClick={() => set({ criteria: [...input.criteria, { kind: 'must', text: '' }] })}>
                                <Plus aria-hidden />
                                {t('agent.tests.addCriterion')}
                            </Button>
                        ) : null}
                    </fieldset>
                    <BoxFold className="igr:bg-transparent" label={t('agent.tests.more')}>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <SelectField label={t('agent.tests.situation.hours')} value={input.situation.hours ?? ''} options={['open', 'closed']} prefix="agent.tests.situation.hoursOpt" onChange={(v) => set({ situation: { ...input.situation, hours: (v || undefined) as 'open' | 'closed' | undefined } })} />
                            <SelectField label={t('agent.tests.situation.customer')} value={input.situation.customer ?? ''} options={['new', 'returning']} prefix="agent.tests.situation.customerOpt" onChange={(v) => set({ situation: { ...input.situation, customer: (v || undefined) as 'new' | 'returning' | undefined } })} />
                            <SelectField label={t('agent.tests.situation.source')} value={input.situation.source ?? ''} options={['ad', 'other']} prefix="agent.tests.situation.sourceOpt" onChange={(v) => set({ situation: { ...input.situation, source: (v || undefined) as 'ad' | 'other' | undefined } })} />
                            <SelectField
                                label={t('agent.tests.expectHandoff')}
                                value={input.expect.handoff === null ? '' : input.expect.handoff ? 'yes' : 'no'}
                                options={['yes', 'no']}
                                prefix="agent.tests.handoffOpt"
                                onChange={(v) => set({ expect: { ...input.expect, handoff: v === '' ? null : v === 'yes' } })}
                            />
                            {procedures.length > 0 ? (
                                <div className="igr:space-y-1.5 igr:sm:col-span-2">
                                    <Label htmlFor="tc-proc">{t('agent.tests.expectProcedure')}</Label>
                                    <Select id="tc-proc" value={input.expect.procedure ?? ''} onChange={(e) => set({ expect: { ...input.expect, procedure: e.target.value || null } })}>
                                        <option value="">{t('agent.tests.any')}</option>
                                        {procedures.map((p) => (
                                            <option key={p.key} value={p.key}>
                                                {p.name}
                                            </option>
                                        ))}
                                    </Select>
                                </div>
                            ) : null}
                            {tools.length > 0 ? (
                                <fieldset className="igr:sm:col-span-2">
                                    <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agent.tests.expectTools')}</legend>
                                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                                        {tools.map((tool) => {
                                            const on = input.expect.tools.includes(tool);
                                            return (
                                                <Button
                                                    key={tool}
                                                    type="button"
                                                    size="sm"
                                                    variant={on ? 'secondary' : 'outline'}
                                                    aria-pressed={on}
                                                    onClick={() => set({ expect: { ...input.expect, tools: on ? input.expect.tools.filter((x) => x !== tool) : [...input.expect.tools, tool].slice(0, 6) } })}
                                                >
                                                    {t(`agent.tools.${tool}`, { defaultValue: tool })}
                                                </Button>
                                            );
                                        })}
                                    </div>
                                </fieldset>
                            ) : null}
                        </div>
                    </BoxFold>
                    {caseId ? (
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <Switch checked={input.status !== 'off'} onCheckedChange={(v) => set({ status: v ? 'active' : 'off' })} aria-label={t('agent.tests.activeLabel')} />
                            {t('agent.tests.activeLabel')}
                        </label>
                    ) : null}
                    {tried && problem === 'nothing' ? <Callout tone="warning">{t('agent.tests.problem.nothing')}</Callout> : null}
                    {tried && problem === 'name' ? <p className="igr:text-caption igr:text-destructive">{t('agent.tests.problem.name')}</p> : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                            {t('agent.tests.cancel')}
                        </Button>
                        <Button type="submit" disabled={save.isPending}>
                            {t('agent.tests.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function SelectField({ label, value, options, prefix, onChange }: { label: string; value: string; options: string[]; prefix: string; onChange: (v: string) => void }) {
    const { t } = useTranslation();
    const id = `tc-${prefix.split('.').pop() ?? 'x'}`;
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
                <option value="">{t('agent.tests.any')}</option>
                {options.map((o) => (
                    <option key={o} value={o}>
                        {t(`${prefix}.${o}`)}
                    </option>
                ))}
            </Select>
        </div>
    );
}
