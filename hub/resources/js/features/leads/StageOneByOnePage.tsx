import { ArrowLeft, ArrowRight, Hourglass } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { LockedState } from '@/components/ui/locked-state';
import { Select } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { OneByOneList } from '@/features/segments/OneByOneList';
import { useBoard, useLeadSettings } from './api';
import { oneByOneStages, parseStageParams, stageSource } from './stageRules';

/**
 * «Escribirles uno por uno» desde una etapa del embudo (0.46.0, modulos.md M18): `leads/uno-por-uno?embudo=&etapa=`.
 * La misma lista, sugerencia y envío de los grupos (`OneByOneSource` con la fuente `stage:{embudo}:{etapa}`), con las
 * personas de leads abiertos en esa etapa.
 */
export function StageOneByOnePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const allowed = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const settings = useLeadSettings(workspace.id);
    const target = parseStageParams(params);
    const pipeline = settings.data?.pipelines.find((p) => p.id === target?.pipeline);
    const stage = pipeline?.stages.find((s) => s.key === target?.stage);
    const back = `/w/${workspace.id}/leads${target ? `?pipeline=${target.pipeline}` : ''}`;
    const groups = oneByOneStages(settings.data?.pipelines ?? []);
    // Cambiar de etapa aquí mismo; sin etapa en el enlace, elegir una (antes era un callejón sin salida).
    const picker =
        groups.length > 0 ? (
            <label className="igr:min-w-0">
                <span className="igr:sr-only">{t('leads.oneByOne.stage')}</span>
                <Select
                    className="igr:h-8 igr:w-full igr:sm:w-64"
                    value={stage && pipeline ? `${pipeline.id}|${stage.key}` : ''}
                    onChange={(e) => {
                        const [embudo = '', etapa = ''] = e.target.value.split('|');
                        if (embudo !== '' && etapa !== '') setParams({ embudo, etapa }, { replace: true });
                    }}
                >
                    {!stage ? <option value="">{t('leads.oneByOne.pickStage')}</option> : null}
                    {groups.map((g) =>
                        groups.length > 1 ? (
                            <optgroup key={g.id} label={g.name}>
                                {g.stages.map((s) => (
                                    <option key={s.key} value={`${g.id}|${s.key}`}>
                                        {s.label}
                                    </option>
                                ))}
                            </optgroup>
                        ) : (
                            g.stages.map((s) => (
                                <option key={s.key} value={`${g.id}|${s.key}`}>
                                    {s.label}
                                </option>
                            ))
                        ),
                    )}
                </Select>
            </label>
        ) : null;

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('leads.oneByOne.title')}
                description={stage ? t('leads.oneByOne.description', { stage: stage.label, pipeline: pipeline?.name ?? '' }) : t('leads.oneByOne.descriptionShort')}
                actions={
                    <>
                        {picker}
                        <Button asChild variant="outline" size="sm">
                            <Link to={back}>
                                <ArrowLeft aria-hidden />
                                {t('leads.oneByOne.back')}
                            </Link>
                        </Button>
                    </>
                }
            />
            {!(allowed && usesInbox) ? (
                <LockedState title={t('segments.oneByOne.forbiddenTitle')} description={t('segments.oneByOne.forbidden')} />
            ) : target === null ? (
                // Sin etapa en el enlace (0.61.0): las etapas abiertas con cuántas personas tiene cada una, para elegir.
                groups.length > 0 ? (
                    <div className="igr:space-y-6">
                        {groups.map((g) => (
                            <StagePicker
                                key={g.id}
                                pipeline={g}
                                titled={groups.length > 1}
                                onPick={(etapa) => setParams({ embudo: g.id, etapa }, { replace: true })}
                            />
                        ))}
                    </div>
                ) : settings.isPending ? (
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                        {[0, 1, 2, 3].map((i) => (
                            <Skeleton key={i} className="igr:h-28 igr:rounded-xl" />
                        ))}
                    </div>
                ) : (
                    <Callout tone="info" title={t('leads.oneByOne.badLinkTitle')}>
                        {t('leads.oneByOne.badLink')}
                    </Callout>
                )
            ) : (
                <>
                    <Callout tone="info">{t('segments.oneByOne.howItWorks')}</Callout>
                    <OneByOneList source={stageSource(target.pipeline, target.stage)} emptyTitle={t('leads.oneByOne.emptyTitle')} emptyHelp={t('leads.oneByOne.emptyHelp')} />
                </>
            )}
        </div>
    );
}

/** Las etapas abiertas de un embudo como tarjetas con cuántos leads y cuánto suman (del tablero), para escoger una. */
function StagePicker({ pipeline, titled, onPick }: { pipeline: { id: string; name: string; stages: { key: string; label: string }[] }; titled: boolean; onPick: (stage: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const board = useBoard(workspace.id, { pipeline: pipeline.id });
    const column = (key: string) => board.data?.columns.find((c) => c.key === key);
    return (
        <section aria-label={pipeline.name} className="igr:space-y-3">
            <div>
                <h2 className="igr:text-body igr:font-semibold">{titled ? pipeline.name : t('leads.oneByOne.pickTitle')}</h2>
                <p className="igr:text-support igr:text-muted-foreground">{t('leads.oneByOne.pickHelp')}</p>
            </div>
            <ul className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                {pipeline.stages.map((s) => {
                    const col = column(s.key);
                    const empty = col !== undefined && col.count === 0;
                    return (
                        <li key={s.key}>
                            <Card className="igr:h-full">
                                <button
                                    type="button"
                                    onClick={() => onPick(s.key)}
                                    disabled={empty}
                                    className="igr:flex igr:h-full igr:w-full igr:flex-col igr:gap-2 igr:rounded-xl igr:p-4 igr:text-left igr:outline-none igr:transition-colors igr:hover:bg-accent/50 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:cursor-default igr:disabled:opacity-60 igr:disabled:hover:bg-transparent"
                                >
                                    <span className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                        <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                            <span aria-hidden className="igr:size-2 igr:shrink-0 igr:rounded-full igr:bg-primary" />
                                            <span className="igr:truncate">{s.label}</span>
                                        </span>
                                        {!empty ? <ArrowRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden /> : null}
                                    </span>
                                    {col ? (
                                        <>
                                            <span className="igr:flex igr:items-baseline igr:gap-1.5">
                                                <span className="igr:text-figure igr:leading-none igr:font-semibold igr:tabular-nums">{formatNumber(col.count, workspace.locale)}</span>
                                                <span className="igr:text-support igr:text-muted-foreground">{t('leads.oneByOne.people', { count: col.count })}</span>
                                            </span>
                                            <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                                {formatMoney(col.value, board.data?.currency ?? workspace.currency, workspace.locale)}
                                                {(col.stale ?? 0) > 0 ? (
                                                    <span className="igr:inline-flex igr:items-center igr:gap-0.5 igr:text-warning">
                                                        <Hourglass className="igr:size-3" aria-hidden />
                                                        {t('leads.stageMenu.stale', { count: col.stale ?? 0 })}
                                                    </span>
                                                ) : null}
                                            </span>
                                        </>
                                    ) : (
                                        <Skeleton className="igr:h-8 igr:w-16" />
                                    )}
                                </button>
                            </Card>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
