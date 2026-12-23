import { useTranslation } from 'react-i18next';
import { useParams } from 'react-router';
import { Callout } from '@/components/ui/callout';
import { LockedState } from '@/components/ui/locked-state';
import { PageHeader } from '@/components/ui/misc';
import { useAutoCrumbs } from '@/components/ui/page-header';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useSegment } from './api';
import { OneByOneList } from './OneByOneList';

/** «Escribirles uno por uno» desde un grupo (0.27.0, K4): `segmentos/:segmentId/uno-por-uno`. */
export function OneByOnePage() {
    const { t } = useTranslation();
    const { segmentId = '' } = useParams();
    const { workspace } = useWorkspace();
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const allowed = seesAll && usesInbox;
    const segment = useSegment(workspace.id, allowed ? segmentId : undefined);
    const back = `/w/${workspace.id}/segmentos/${segmentId}`;
    const crumbs = useAutoCrumbs();

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('segments.oneByOne.title')}
                description={segment.data ? t('segments.oneByOne.description', { name: segment.data.name }) : t('segments.oneByOne.descriptionShort')}
                // Para volver al grupo está la miga: un botón al lado decía lo mismo (0.84.0).
                breadcrumb={segment.data ? [...crumbs, { label: segment.data.name, to: back }] : crumbs}
            />
            {allowed ? (
                <>
                    <Callout tone="info">{t('segments.oneByOne.howItWorks')}</Callout>
                    <OneByOneList source={segmentId} />
                </>
            ) : (
                <LockedState title={t('segments.oneByOne.forbiddenTitle')} description={t('segments.oneByOne.forbidden')} />
            )}
        </div>
    );
}
