import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatNumber } from '@/lib/format';
import { type ModelRun, type PredictionsOverview, type Readiness, readinessText, type RunStatus } from './api';
import { HowReliable } from './HowReliable';
import { hourName, lastRun, localValues, sharedReady, shownModels, summaryValues } from './summary';

const TONE: Record<RunStatus, 'success' | 'info' | 'warning' | 'muted'> = { completed: 'success', heuristic: 'info', insufficient_data: 'muted', failed: 'warning', never: 'muted' };

/**
 * Todo lo que se calcula de cada cliente, en una lista que se abre: para qué sirve cada cosa, cómo va y cuándo estará. Antes eran
 * nueve tarjetas con la fecha repetida en cada una. Abierta mientras no hay nada calculado, que es cuando interesa. `learn` es
 * «aprender otra vez de todas tus compras», solo con el servicio completo: se hace solo cada domingo.
 */
export function ModelList({ data, open, learn }: { data: PredictionsOverview; open: boolean; learn?: { run: () => void; busy: boolean; loading: boolean } }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { with_churn, customers } = data.coverage;
    const models = shownModels(data.models);
    const last = lastRun(data.models);
    const shared = sharedReady(models);
    const next = readinessText(shared);
    // Todas igual de vacías: el estado no se repite en cada fila.
    const allPending = models.every((m) => m.status === 'never');
    const hint = [
        with_churn > 0 ? t('predictions.list.covered', { with: formatNumber(with_churn, workspace.locale), total: formatNumber(customers, workspace.locale) }) : null,
        last !== null ? t('predictions.list.last', { date: formatDateTime(last, workspace.locale, workspace.timezone) }) : null,
        next ? t(next.key, localValues(next.values, workspace)) : last === null ? t('predictions.list.never') : null,
    ];
    return (
        <Card className="igr:overflow-hidden">
            <Fold label={t('predictions.list.title')} hint={hint.filter(Boolean).join(' · ')} defaultOpen={open}>
                <ul className={CARD_ROWS}>
                    {models.map((run) => (
                        <ModelRow key={run.key} run={run} shared={shared} hideStatus={allPending} />
                    ))}
                    {learn ? (
                        <li className={cn(CARD_ROW, 'igr:bg-muted/40')}>
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:text-support igr:font-medium">{t('predictions.learn.title')}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('predictions.learn.help')}</span>
                            </span>
                            <Button size="sm" variant="outline" disabled={learn.busy} loading={learn.loading} onClick={learn.run} aria-label={t('predictions.learn.label')}>
                                {t('predictions.learn.run')}
                            </Button>
                        </li>
                    ) : null}
                </ul>
            </Fold>
        </Card>
    );
}

function ModelRow({ run, shared, hideStatus }: { run: ModelRun; shared: Readiness | null; hideStatus: boolean }) {
    const { t } = useTranslation();
    // Sin el servicio completo el valor futuro no se calcula: no es una falla, es algo que falta encender.
    const needsService = run.ready?.when === 'service';
    return (
        <li className={cn(CARD_ROW, 'igr:flex-wrap igr:items-start igr:gap-y-1')}>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium">{t(`predictions.models.${run.key}.title`)}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t(`predictions.models.${run.key}.meaning`)}</p>
                <Detail run={run} shared={shared} />
            </div>
            {hideStatus ? null : (
                <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                    <StatusDot tone={needsService ? 'muted' : run.failed_at ? 'warning' : TONE[run.status]} />
                    {t(`predictions.status.${needsService ? 'never' : run.status}`)}
                </span>
            )}
        </li>
    );
}

/** Lo que hay que saber de esa predicción ahora: cuándo estará, por qué no está o qué salió. */
function Detail({ run, shared }: { run: ModelRun; shared: Readiness | null }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const line = 'igr:mt-1 igr:text-support';
    const day = (iso: string) => formatDate(iso, workspace.locale, workspace.timezone);
    const ready = readinessText(run.ready);
    if (run.status === 'failed' && (!run.ready || run.ready.when === 'at')) return <p className={line}>{t('predictions.list.failed')}</p>;
    if (shared && run.ready?.when === shared.when && run.ready.at === shared.at) return null;
    // Si cuándo estará lista ya se dice con cifras, el motivo que dejó la corrida sobra.
    if (ready) {
        return (
            <p className={line}>
                {t(ready.key, localValues(ready.values, workspace))}
                {run.ready?.when === 'service' && me.user.is_platform_admin ? (
                    <>
                        {' '}
                        <Link to={`/w/${workspace.id}/plataforma?pestana=doctor`} className="igr:font-medium igr:text-brand-soft-foreground igr:underline igr:underline-offset-2">
                            {t('predictions.needsServiceLink')}
                        </Link>
                    </>
                ) : null}
            </p>
        );
    }
    if (run.failed_at) return <p className={line}>{t('predictions.list.stale', { failed: day(run.failed_at), trained: run.trained_at ? day(run.trained_at) : '—' })}</p>;
    if (run.status === 'insufficient_data' && run.reason !== null) return <p className={line}>{run.reason}</p>;
    if (run.key === 'clv') return <HowReliable run={run} className="igr:mt-1.5" />;
    if (run.status !== 'completed' || run.key === 'churn' || run.key === 'edno') return null;
    const hour = (h: number | string | null) => (h === null ? t('predictions.models.best_hour.noHour') : hourName(h, workspace.locale));
    return <p className={line}>{t(`predictions.models.${run.key}.done`, localValues(summaryValues(run, hour), workspace))}</p>;
}
