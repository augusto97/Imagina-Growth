import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { wsPath } from '@/api/queries';
import { SIDE_LINK } from '@/components/ui/side-section';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { agendaKeys } from './api';

/**
 * En Tu negocio, junto al horario de atención (0.84.0): si las citas usan otro, cuál es y dónde se cambia. Sin servicios que
 * agendar, o con el mismo horario, no dice nada.
 */
export function AgendaHoursNote() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const can = useCan('useLeads');
    const { data } = useQuery({
        queryKey: agendaKeys.hours(workspace.id),
        queryFn: ({ signal }) => api.get<{ own: boolean; differs: boolean; text: string | null; in_use: boolean }>(`${wsPath(workspace.id)}/bookings/hours`, signal),
        enabled: can,
    });
    if (!data?.differs || !data.in_use || data.text === null) return null;
    return (
        <p className="igr:text-support igr:text-muted-foreground">
            {t('agenda.hours.elsewhere', { hours: data.text.charAt(0).toLowerCase() + data.text.slice(1) })}{' '}
            <Link to={`/w/${workspace.id}/agenda?pestana=personas`} className={SIDE_LINK}>
                {t('agenda.hours.seeAgenda')}
            </Link>
        </p>
    );
}
