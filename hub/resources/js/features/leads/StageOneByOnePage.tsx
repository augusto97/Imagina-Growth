import { ArrowLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { LockedState } from '@/components/ui/locked-state';
import { Select } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/misc';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { OneByOneList } from '@/features/segments/OneByOneList';
import { useLeadSettings } from './api';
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
                <Callout tone="info" title={t('leads.oneByOne.badLinkTitle')}>
                    {t('leads.oneByOne.badLink')}
                </Callout>
            ) : (
                <>
                    <Callout tone="info">{t('segments.oneByOne.howItWorks')}</Callout>
                    <OneByOneList source={stageSource(target.pipeline, target.stage)} emptyTitle={t('leads.oneByOne.emptyTitle')} emptyHelp={t('leads.oneByOne.emptyHelp')} />
                </>
            )}
        </div>
    );
}
