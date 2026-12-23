import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { SIDE_LINK } from '@/components/ui/side-section';
import { describeHours } from '@/features/settings/hours';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { AgendaHours } from './types';

/**
 * El horario de Tu negocio visto desde la agenda (0.84.0): el que usan las citas, con el enlace para cambiarlo, o el otro
 * cuando las citas tienen uno aparte y no coinciden. Sin horario en ningún lado, dice que nadie puede reservar y dónde ponerlo.
 */
export function GeneralHours({ hours, own }: { hours: AgendaHours; own: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const to = `/w/${workspace.id}/ajustes#horario`;
    const words = hours.general ? describeHours(hours.general, t, { holidays: true }) : null;

    if (own) {
        if (!hours.own || !hours.differs || words === null) return null;
        return (
            <p className="igr:text-support igr:text-muted-foreground">
                {t('agenda.hours.otherNote', { hours: words })}{' '}
                <Link to={to} className={SIDE_LINK}>
                    {t('agenda.hours.seeGeneral')}
                </Link>
            </p>
        );
    }
    if (words === null) {
        return (
            <Callout
                tone="warning"
                title={t('agenda.hours.missing.title')}
                action={
                    <Button size="sm" asChild>
                        <Link to={to}>{t('agenda.hours.missing.action')}</Link>
                    </Button>
                }
            >
                {t('agenda.hours.missing.body')}
            </Callout>
        );
    }
    return (
        <div className="igr:space-y-1">
            <p className="igr:text-body igr:first-letter:uppercase">{words}</p>
            <p className="igr:text-support igr:text-muted-foreground">
                {t('agenda.hours.generalNote')}{' '}
                <Link to={to} className={SIDE_LINK}>
                    {t('agenda.hours.changeGeneral')}
                </Link>
            </p>
        </div>
    );
}
