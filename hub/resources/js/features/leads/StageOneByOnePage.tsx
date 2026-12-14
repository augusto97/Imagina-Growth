import { ArrowLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, PageHeader } from '@/components/ui/misc';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { OneByOneList } from '@/features/segments/OneByOneList';
import { useLeadSettings } from './api';
import { parseStageParams, stageSource } from './stageRules';

/**
 * «Escribirles uno por uno» desde una etapa del embudo (0.46.0, modulos.md M18): `leads/uno-por-uno?embudo=&etapa=`.
 * La misma lista, sugerencia y envío de los grupos (`OneByOneSource` con la fuente `stage:{embudo}:{etapa}`), con las
 * personas de leads abiertos en esa etapa.
 */
export function StageOneByOnePage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const allowed = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const settings = useLeadSettings(workspace.id);
    const target = parseStageParams(params);
    const pipeline = settings.data?.pipelines.find((p) => p.id === target?.pipeline);
    const stage = pipeline?.stages.find((s) => s.key === target?.stage);
    const back = `/w/${workspace.id}/leads${target ? `?pipeline=${target.pipeline}` : ''}`;

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('leads.oneByOne.title')}
                description={stage ? t('leads.oneByOne.description', { stage: stage.label, pipeline: pipeline?.name ?? '' }) : t('leads.oneByOne.descriptionShort')}
                actions={
                    <Button asChild variant="outline" size="sm">
                        <Link to={back}>
                            <ArrowLeft aria-hidden />
                            {t('leads.oneByOne.back')}
                        </Link>
                    </Button>
                }
            />
            {!(allowed && usesInbox) ? (
                <LockedState title={t('segments.oneByOne.forbiddenTitle')} description={t('segments.oneByOne.forbidden')} />
            ) : target === null ? (
                <EmptyState illustration="search" size="compact" title={t('leads.oneByOne.badLinkTitle')} description={t('leads.oneByOne.badLink')} />
            ) : (
                <>
                    <Callout tone="info">{t('segments.oneByOne.howItWorks')}</Callout>
                    <OneByOneList source={stageSource(target.pipeline, target.stage)} emptyTitle={t('leads.oneByOne.emptyTitle')} emptyHelp={t('leads.oneByOne.emptyHelp')} />
                </>
            )}
        </div>
    );
}
