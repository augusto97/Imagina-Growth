import { ChevronRight, Pin, PinOff, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { AskBox, AskOff, useAskOff } from './AskPage';
import { type AskAnswer, useAiUsage, useRunSaved, useSaveAnswer, useSavedQueries, useUnsave } from './api';
import { AnswerResult } from './components';
import { QuickQuestions } from './QuickQuestions';
import { usageParts } from './logic';

/*
 * Tus datos con IA (M17; antes «Analista con IA», 0.33.0 R13): la caja para preguntar con tres ejemplos, las consultas fijadas con
 * las cifras al día y, si ya hubo uso, cuánto va del mes. Todas las preguntas y las respuestas están en «Pregúntale a tus datos»
 * (0.84.0: las dos pantallas decían casi lo mismo). Informes y Recomendaciones no se repiten: están en el menú de al lado.
 */
const EXAMPLES = 3;

export function IntelligencePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canUse = workspace.abilities.includes('useAi');
    const { off, pending } = useAskOff();
    const history = (
        <div className="igr:border-t igr:px-4 igr:py-1.5 igr:sm:px-5">
            <Button asChild variant="link" size="sm" className="igr:px-0">
                <Link to={`/w/${workspace.id}/inteligencia/preguntale`}>
                    {t('intelligence.ask.history')}
                    <ChevronRight aria-hidden />
                </Link>
            </Button>
        </div>
    );

    return (
        <>
            <PageHeader title={t('intelligence.title')} description={t('intelligence.description')} icon={Sparkles} tone="indigo" />
            <div className="igr:grid igr:gap-4">
                {canUse && pending ? (
                    <Skeleton className="igr:h-44 igr:rounded-xl" />
                ) : canUse && off ? (
                    // Sin IA: el motivo y su arreglo, y debajo lo que se responde sin ella.
                    <>
                        <AskOff notice={off} />
                        <QuickQuestions goToAnswers limit={EXAMPLES} footer={history} />
                    </>
                ) : (
                    <Card>
                        <div className="igr:p-4 igr:sm:p-5">
                            {canUse ? <AskBox goToAnswers examples={EXAMPLES} /> : <p className="igr:text-support igr:text-muted-foreground">{t('intelligence.ask.noPermission')}</p>}
                        </div>
                        {history}
                    </Card>
                )}
            </div>
            <SavedQueries />
            <UsageLine />
        </>
    );
}

/**
 * Lo que va del mes en IA, en una línea y solo si hay algo: el detalle está en Consumo. Lo del plan frente a su tope y lo de la clave
 * del negocio aparte, porque lo paga otro (0.84.0, R25). Por qué no hay IA lo dice el aviso de arriba.
 */
export function UsageLine() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const usage = useAiUsage(workspace.id);
    if (usage.data === undefined) {
        return null;
    }
    const { total, plan, own } = usageParts(usage.data);
    if (total <= 0) {
        return null;
    }
    const usd = (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', maximumFractionDigits: 2 }).format(v);
    const parts = [
        plan ? t('intelligence.usage.ofPlan', { spent: usd(plan.spent), budget: usd(plan.limit) }) : null,
        own ? (own.limit ? t('intelligence.usage.ofOwn', { spent: usd(own.spent), budget: usd(own.limit) }) : t('intelligence.usage.own', { spent: usd(own.spent) })) : null,
    ].filter((p) => p !== null);

    return (
        <p className="igr:mt-6 igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-3 igr:gap-y-1 igr:text-support igr:text-muted-foreground igr:tabular-nums">
            <span>
                {t('intelligence.usage.title')}: {parts.length > 0 ? parts.join(' · ') : usd(total)}
            </span>
            <Link to={`/w/${workspace.id}/consumo`} className="igr:font-medium igr:text-primary igr:hover:underline">
                {t('intelligence.usage.details')}
            </Link>
        </p>
    );
}

function SavedQueries() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const saved = useSavedQueries(workspace.id);

    if (saved.data?.length === 0) {
        return (
            <p className="igr:mt-6 igr:flex igr:items-start igr:gap-2 igr:text-support igr:text-muted-foreground">
                <Pin className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                {t('intelligence.saved.empty')}
            </p>
        );
    }

    return (
        <section aria-labelledby="fijadas" className="igr:mt-8 igr:grid igr:gap-3">
            <div>
                <h2 id="fijadas" className="igr:text-section igr:font-semibold">
                    {t('intelligence.saved.title')}
                </h2>
                <p className="igr:text-support igr:text-muted-foreground">{t('intelligence.saved.description')}</p>
            </div>
            <StaleLine query={saved} />
            {blockedByError(saved) ? (
                <ErrorState error={saved.error} onRetry={() => void saved.refetch()} />
            ) : saved.isPending ? (
                <Skeleton className="igr:h-40 igr:rounded-xl" />
            ) : (
                <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-2">
                    {saved.data.map((q) => (
                        <SavedQuery key={q.id} query={q} />
                    ))}
                </div>
            )}
        </section>
    );
}

export function SavedQuery({ query }: { query: AskAnswer }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const run = useRunSaved(workspace.id, query.id);
    const unsave = useUnsave(workspace.id);
    const save = useSaveAnswer(workspace.id);
    const canUse = workspace.abilities.includes('useAi');
    const onError = (err: Error) => toast.error(isApiError(err) ? err.message : t('intelligence.ask.failed'));
    const unpin = () =>
        unsave.mutate(query.id, {
            onSuccess: () => toast.undo(t('intelligence.saved.unpinned'), t('common.undo'), () => save.mutate({ id: query.id, as: 'dashboard' })),
            onError,
        });

    return (
        <Card role="region" aria-label={query.question}>
            <CardHeading
                as="h3"
                title={query.question}
                // Siempre con sus fechas (0.78.0): «este mes» es el mes de hoy, no el del día en que se fijó.
                description={run.data?.period?.label}
                action={
                    canUse ? (
                        <Button variant="ghost" size="icon" loading={unsave.isPending} onClick={unpin} aria-label={t('intelligence.saved.unpin')} title={t('intelligence.saved.unpin')}>
                            <PinOff aria-hidden />
                        </Button>
                    ) : undefined
                }
            />
            <div className="igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <StaleLine query={run} />
                {blockedByError(run) ? (
                    <ErrorState error={run.error} onRetry={() => void run.refetch()} />
                ) : run.isPending ? (
                    <Skeleton className="igr:h-28" />
                ) : (
                    <AnswerResult result={run.data} granularity={query.query?.granularity} compact />
                )}
            </div>
        </Card>
    );
}
