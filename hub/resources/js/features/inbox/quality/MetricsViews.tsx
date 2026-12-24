import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { SegmentedControl } from '@/components/ui/segmented';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { MetricsTab } from '../MetricsTab';
import { useMetricsPeriod } from '../PeriodPicker';
import { useTeamQuality } from './api';
import { TEAM_VIEW, withView } from './quality';
import { QualityTab } from './QualityTab';

/** Lo que reciba el resumen, si recibe algo: pasa derecho. */
type SummaryProps = Parameters<typeof MetricsTab> extends [infer P] ? P : object;

/**
 * «Métricas» (0.88.0): el resumen de siempre y «Calidad», cómo atiende cada persona. Quien no administra la bandeja encuentra la segunda si
 * el dueño lo prendió, si le dejaron un comentario o si llega a ella por un aviso.
 */
export function MetricsViews(props: SummaryProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const manages = useCan('manageInbox');
    const [params, setParams] = useSearchParams();
    const [period] = useMetricsPeriod();
    const asked = params.get('ver') === 'calidad';
    const mine = useTeamQuality(workspace.id, period, !manages).data;
    const both = manages || asked || mine?.people_see === true || (mine?.comments.total ?? 0) > 0;
    const show = (view: 'summary' | 'quality') =>
        setParams(
            (now) => {
                const next = withView(now, TEAM_VIEW);
                if (view === 'quality') next.set('ver', 'calidad');
                else next.delete('ver');
                return next;
            },
            { replace: true },
        );
    return (
        <div className="igr:space-y-5">
            {both ? (
                <SegmentedControl
                    label={t('inboxQuality.views.label')}
                    value={asked ? 'quality' : 'summary'}
                    onChange={show}
                    options={[
                        { value: 'summary', label: t('inboxQuality.views.summary') },
                        { value: 'quality', label: t('inboxQuality.views.quality') },
                    ]}
                />
            ) : null}
            {asked ? <QualityTab /> : <MetricsTab {...props} />}
        </div>
    );
}
