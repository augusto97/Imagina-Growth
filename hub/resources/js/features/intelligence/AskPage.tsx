import { useIsMutating } from '@tanstack/react-query';
import { Pin, RefreshCw, Send, TriangleAlert, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardFooter } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_TALL } from '@/components/ui/touch';
import { resultsAudience } from '@/features/analytics/results';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type AskAnswer, useAiUsage, useAsk, useAskHistory, useQuickAsk, useSaveAnswer } from './api';
import { AnswerResult, SourceBadge } from './components';
import { askOffNotice, examplesFor } from './logic';
import { QuickQuestions } from './QuickQuestions';

type OffNotice = NonNullable<ReturnType<typeof askOffNotice>>;

/** Si la IA no responde ahora, el motivo y su arreglo (0.59.0); `pending` mientras no se sabe. */
export function useAskOff(): { off: OffNotice | null; pending: boolean } {
    const { workspace, me } = useWorkspace();
    const usage = useAiUsage(workspace.id);
    return { off: askOffNotice(usage.data, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace')), pending: usage.isPending };
}

/** Sin IA se dice antes de escribir: qué falta, el botón que lo arregla (o a quién pedírselo) y qué sí se puede mientras tanto. */
export function AskOff({ notice }: { notice: OffNotice }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Callout
            tone="warning"
            title={t(`intelligence.ask.off.title_${notice.reason}`)}
            action={
                notice.action ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/${notice.action.to}`}>{t(notice.action.label)}</Link>
                    </Button>
                ) : undefined
            }
        >
            {t(notice.body)} {notice.ask ? `${t(notice.ask)} ` : null}
            {t('intelligence.ask.off.meanwhile')}
        </Callout>
    );
}

/**
 * La caja de «Pregúntale a tus datos» con ejemplos según el negocio (tienda: ventas y pedidos; sin tienda: visitas de la
 * web). La usan esta pantalla y la entrada de Tus datos con IA (`goToAnswers` lleva a la respuesta; `examples`, cuántos muestra).
 */
export function AskBox({ goToAnswers = false, examples: count }: { goToAnswers?: boolean; examples?: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const ask = useAsk(workspace.id);
    const navigate = useNavigate();
    const [question, setQuestion] = useState('');
    const examples = examplesFor(resultsAudience(workspace));

    const submit = (e?: { preventDefault: () => void }, text?: string) => {
        e?.preventDefault();
        const q = (text ?? question).trim();
        if (q.length < 3 || ask.isPending) return;
        ask.mutate(q, {
            onSuccess: () => {
                setQuestion('');
                if (goToAnswers) void navigate(`/w/${workspace.id}/inteligencia/preguntale`);
            },
            onError: (err) => toast.error(isApiError(err) ? err.message : t('intelligence.ask.failed')),
        });
    };

    return (
        <div className="igr:grid igr:gap-4">
            <form onSubmit={submit} className="igr:flex igr:flex-col igr:gap-2 igr:sm:flex-row">
                <label htmlFor="ai-question" className="igr:sr-only">
                    {t('intelligence.ask.label')}
                </label>
                <Input
                    id="ai-question"
                    value={question}
                    onChange={(e) => setQuestion(e.target.value)}
                    maxLength={500}
                    placeholder={t(`intelligence.ask.placeholder_${examples.kind}`)}
                    className="igr:min-w-0 igr:flex-1"
                />
                <Button type="submit" loading={ask.isPending} disabled={question.trim().length < 3}>
                    <Send aria-hidden />
                    {t('intelligence.ask.submit')}
                </Button>
            </form>
            <div role="group" aria-labelledby="ask-examples" className="igr:grid igr:gap-2">
                <p id="ask-examples" className="igr:text-caption igr:text-muted-foreground">
                    {t('intelligence.ask.examples')}
                </p>
                <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                    {examples.keys.slice(0, count).map((key) => {
                        const ex = t(`intelligence.ask.examplesBy.${examples.kind}.${key}`);
                        return (
                            <button
                                key={key}
                                type="button"
                                disabled={ask.isPending}
                                onClick={() => submit(undefined, ex)}
                                className={cn(
                                    'igr:rounded-full igr:border igr:bg-card igr:px-3 igr:py-1.5 igr:text-left igr:text-support igr:transition-colors igr:hover:border-border-strong igr:hover:bg-accent igr:focus-visible:ring-3 igr:focus-visible:ring-ring/30 igr:focus-visible:outline-none igr:disabled:opacity-50',
                                    TOUCH_TALL,
                                )}
                            >
                                {ex}
                            </button>
                        );
                    })}
                </div>
            </div>
            <p className="igr:text-caption igr:text-muted-foreground" role={ask.isPending && goToAnswers ? 'status' : undefined}>
                {t(ask.isPending && goToAnswers ? 'intelligence.ask.thinking' : 'intelligence.ask.privacy')}
            </p>
        </div>
    );
}

/* «Pregúntale a tus datos» (inteligencia.md §6.3): el modelo arma la consulta, el hub la corre y la tabla sale de los datos. */
export function AskPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const history = useAskHistory(workspace.id);
    // La pregunta en curso (la hace AskBox): la respuesta que viene ocupa su lugar con un esqueleto.
    const asking = useIsMutating({ mutationKey: ['ws', workspace.id, 'ai', 'ask'] }) > 0;
    const canUse = workspace.abilities.includes('useAi');
    const { off, pending } = useAskOff();

    return (
        <>
            <PageHeader title={t('intelligence.ask.title')} description={t('intelligence.ask.description')} />
            <div className="igr:grid igr:gap-4">
                {!canUse ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('intelligence.ask.noPermission')}</p>
                ) : pending ? (
                    <Skeleton className="igr:h-44 igr:rounded-xl" />
                ) : off ? (
                    <AskOff notice={off} />
                ) : (
                    <Card className="igr:p-4 igr:sm:p-5">
                        <AskBox />
                    </Card>
                )}
                {canUse ? <QuickQuestions /> : null}
            </div>
            <section aria-labelledby="respuestas" className="igr:mt-8 igr:grid igr:gap-3">
                <h2 id="respuestas" className="igr:text-section igr:font-semibold">
                    {t('intelligence.ask.answers')}
                </h2>
                <StaleLine query={history} />
                {asking ? <Skeleton className="igr:h-40 igr:rounded-xl" /> : null}
                {blockedByError(history) ? (
                    <ErrorState error={history.error} onRetry={() => void history.refetch()} />
                ) : history.isPending ? (
                    <Skeleton className="igr:h-40 igr:rounded-xl" />
                ) : history.data.length === 0 ? (
                    asking ? null : <p className="igr:max-w-prose igr:text-support igr:text-muted-foreground">{t(off ? 'intelligence.ask.emptyOff' : 'intelligence.ask.emptyHelp')}</p>
                ) : (
                    history.data.map((a) => <AnswerCard key={a.id} answer={a} />)
                )}
            </section>
        </>
    );
}

export function AnswerCard({ answer }: { answer: AskAnswer }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAnswer(workspace.id);
    const ask = useAsk(workspace.id);
    const quick = useQuickAsk(workspace.id);
    const canUse = workspace.abilities.includes('useAi');
    const canSegment = canUse && workspace.abilities.includes('manageMarketing') && answer.result?.segment_available === true && !answer.segment_saved;
    const canPin = canUse && answer.result !== null && !answer.pinned;
    const failed = answer.status === 'failed';
    const again = () => {
        const onError = (err: Error) => toast.error(isApiError(err) ? err.message : t('intelligence.ask.failed'));
        // La pregunta rápida se repite como lo que es, sin IA.
        if (answer.quick) quick.mutate(answer.quick, { onError });
        else ask.mutate(answer.question, { onError });
    };

    const doSave = (as: 'segment' | 'dashboard') =>
        save.mutate(
            { id: answer.id, as },
            {
                onSuccess: () => toast.success(as === 'segment' ? t('intelligence.ask.savedSegment') : t('intelligence.ask.pinned')),
                onError: (err) => toast.error(isApiError(err) ? err.message : t('intelligence.ask.failed')),
            },
        );

    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:gap-4 igr:p-4 igr:sm:p-5">
                <div className="igr:grid igr:gap-1">
                    <h3 className="igr:text-support igr:text-muted-foreground">{answer.question}</h3>
                    {answer.answer ? (
                        <p className={cn('igr:max-w-prose igr:text-body', failed && 'igr:flex igr:items-start igr:gap-2 igr:text-muted-foreground')}>
                            {failed ? <TriangleAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden /> : null}
                            {answer.answer}
                        </p>
                    ) : null}
                </div>
                {answer.retryable && canUse ? (
                    <Button variant="outline" size="sm" className="igr:justify-self-start" loading={ask.isPending || quick.isPending} onClick={again}>
                        <RefreshCw aria-hidden />
                        {t('intelligence.ask.retry')}
                    </Button>
                ) : null}
                {answer.result ? <AnswerResult result={answer.result} granularity={answer.query?.granularity} /> : null}
            </div>
            {failed ? null : (
                <CardFooter className="igr:justify-between igr:py-2">
                    <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-caption igr:text-muted-foreground">
                        <SourceBadge source={answer.source} reason={answer.source === 'fallback' ? 'quick' : undefined} />
                        {answer.created_at ? <span className="igr:tabular-nums">{formatDateTime(answer.created_at, workspace.locale, workspace.timezone)}</span> : null}
                    </span>
                    {canPin || canSegment ? (
                        <span className="igr:flex igr:flex-wrap igr:gap-1 igr:max-sm:-ml-2.5">
                            {canPin ? (
                                <Button variant="ghost" size="sm" onClick={() => doSave('dashboard')} loading={save.isPending && save.variables.as === 'dashboard'}>
                                    <Pin aria-hidden />
                                    {t('intelligence.ask.pin')}
                                </Button>
                            ) : null}
                            {canSegment ? (
                                <Button variant="ghost" size="sm" onClick={() => doSave('segment')} loading={save.isPending && save.variables.as === 'segment'}>
                                    <Users aria-hidden />
                                    {t('intelligence.ask.saveSegment')}
                                </Button>
                            ) : null}
                        </span>
                    ) : null}
                </CardFooter>
            )}
        </Card>
    );
}
