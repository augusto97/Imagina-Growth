import { RefreshCw, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { resultsAudience } from '@/features/analytics/results';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type ActionItem, predictionActions } from './actions';
import { ActionRows } from './ActionRows';
import { hasModelCharts, MAIN_MODELS, nothingYet, pendingNotice, type PredictionsOverview, usePredictions, useRunPredictions } from './api';
import { ModelCharts } from './ModelCharts';
import { ModelList } from './ModelList';
import { AtRiskCard, NextOrderCard, NothingYet, PredictionFigures, ServicesPredictions } from './PredictionParts';

/**
 * Predicciones (0.84.0): primero las cifras, después la gente y qué hacer con ella (una fila por cosa, cada una una sola vez), y
 * al final, plegado, cómo va cada cálculo. Lo técnico (volver a aprender, el servicio completo) vive solo ahí.
 */
export function PredictionsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    // Las predicciones salen de las compras: un negocio sin tienda no tiene con qué calcularlas.
    const store = resultsAudience(workspace).store;
    const query = usePredictions(workspace.id);
    const run = useRunPredictions(workspace.id);
    const busy = Boolean(query.data?.running);
    const start = (train: boolean) =>
        run.mutate(train, {
            onSuccess: (res) => (res.queued ? toast.success(t(train ? 'predictions.queuedTrain' : 'predictions.queued')) : toast.info(t('predictions.alreadyRunning'))),
            onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
        });
    const calculating = run.isPending && !run.variables;

    return (
        <div>
            <PageHeader
                title={t('predictions.title')}
                description={t(store ? 'predictions.description' : 'predictions.descriptionServices')}
                actions={
                    // Sin nada calculado, el botón va en el bloque que lo explica: no se repite aquí.
                    canManage && store && query.data && !nothingYet(query.data) ? (
                        <Button variant="outline" size="sm" disabled={busy} loading={calculating} onClick={() => start(false)}>
                            <RefreshCw aria-hidden />
                            {t('predictions.recalculate')}
                        </Button>
                    ) : null
                }
            />
            <StaleLine query={query} />
            {!store ? (
                <ServicesPredictions />
            ) : blockedByError(query) ? (
                <ErrorState error={query.error} onRetry={() => void query.refetch()} />
            ) : query.isPending ? (
                <PredictionsSkeleton />
            ) : (
                <Overview data={query.data} onRun={() => start(false)} running={busy || calculating} onLearn={() => start(true)} learning={run.isPending && run.variables} />
            )}
        </div>
    );
}

function PredictionsSkeleton() {
    return (
        <div className="igr:space-y-4" aria-busy>
            <Skeleton className="igr:h-24 igr:rounded-xl" />
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
                <Skeleton className="igr:h-96 igr:rounded-xl" />
                <Skeleton className="igr:h-96 igr:rounded-xl" />
            </div>
        </div>
    );
}

function Overview({ data, onRun, running, onLearn, learning }: { data: PredictionsOverview; onRun: () => void; running: boolean; onLearn: () => void; learning: boolean }) {
    const { t } = useTranslation();
    const manage = useCan('manageMarketing');
    const seesPeople = useCan('viewAllContacts');
    const writes = useCan('useInbox');
    const { risk, soon, more } = predictionActions(data, { manage, write: seesPeople && writes });
    const empty = nothingYet(data);

    return (
        <div className="igr:space-y-4">
            <PendingNotice data={data} />
            <NotUpdated data={data} />
            {empty ? (
                <>
                    <NothingYet data={data} onRun={onRun} running={running} canRun={manage} />
                    <Actions title={t('predictions.meanwhile.title')} help={t('predictions.meanwhile.help')} items={[...risk, ...soon, ...more].filter(possible)} />
                </>
            ) : (
                <>
                    <PredictionFigures data={data} />
                    <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
                        <AtRiskCard data={data} actions={risk} />
                        <div className="igr:space-y-4">
                            <NextOrderCard data={data} actions={soon} />
                            <Actions title={t('predictions.more.title')} help={t('predictions.more.help')} items={more} />
                        </div>
                    </div>
                    {/* Las gráficas salen del modelo completo: sin él no se muestran dos cuadros vacíos (0.61.0). */}
                    {hasModelCharts(data) ? <ModelCharts data={data} /> : null}
                </>
            )}
            <ModelList data={data} open={empty} learn={manage && data.ml_configured ? { run: onLearn, busy: running || Boolean(data.running), loading: learning } : undefined} />
        </div>
    );
}

/** Sin predicciones todavía, un grupo que no se puede crear no se ofrece: el bloque de arriba ya dice qué falta. */
const possible = (item: ActionItem) => item.kind !== 'group' || item.ready || item.segment !== null;

function Actions({ title, help, items }: { title: string; help: string; items: ActionItem[] }) {
    return items.length === 0 ? null : (
        <Card className="igr:overflow-hidden">
            <CardHeading title={title} description={help} />
            <ActionRows items={items} />
        </Card>
    );
}

/** R12: importando la historia o calculando justo después; la pantalla se pone al día sola (usePredictions). */
function PendingNotice({ data }: { data: PredictionsOverview }) {
    const { t } = useTranslation();
    const notice = pendingNotice(data);
    if (notice === null) return null;
    return (
        <Callout tone="info" title={t(`predictions.pending.${notice}Title`)}>
            {t(`predictions.pending.${notice}`)}
        </Callout>
    );
}

/** La última vez no se pudo calcular alguna de las principales: siguen las de antes. Se dice una sola vez y no pide nada. */
function NotUpdated({ data }: { data: PredictionsOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const failed = data.models.flatMap((m) => (MAIN_MODELS.includes(m.key) && m.failed_at ? [m.failed_at] : [])).sort();
    const last = failed.at(-1);
    if (last === undefined) return null;
    return (
        <p className="igr:flex igr:gap-2 igr:text-support igr:text-muted-foreground">
            <TriangleAlert aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" />
            <span>{t('predictions.failedAt', { date: formatDate(last, workspace.locale, workspace.timezone) })}</span>
        </p>
    );
}
