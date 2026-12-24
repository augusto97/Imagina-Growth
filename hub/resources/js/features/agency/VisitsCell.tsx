import { useTranslation } from 'react-i18next';
import { TD } from '@/components/ui/table';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import type { AgencyClient, ClientVisits } from './api';

/** ¿Algún cliente agendó citas este mes? Sin ninguna, el panel sigue como estaba. */
export const anyVisits = (clients: readonly AgencyClient[]): boolean => clients.some((c) => (c.visits?.visits ?? 0) > 0);

/** «11 personas» y, debajo, «de 16 citas · $51.396 cada una»: lo que costó en anuncios, si se sabe. */
function useVisitsText(): (visits: ClientVisits) => { arrived: string; detail: string } {
    const { t, i18n } = useTranslation();
    const n = (value: number) => formatNumber(value, i18n.language);
    return (v) => ({
        arrived: v.arrived > 0 ? t('agencyVisits.arrived', { count: v.arrived, n: n(v.arrived) }) : t('agencyVisits.none'),
        detail: [t('agencyVisits.of', { count: v.visits, n: n(v.visits) }), v.cost_per_arrival !== null ? t('agencyVisits.each', { amount: formatMoney(v.cost_per_arrival, v.currency, i18n.language) }) : null].filter(Boolean).join(' · '),
    });
}

/** Las citas de un cliente en la tabla (0.94.0): «personas que llegaron», para mostrárselo sin entrar a su negocio. */
export function VisitsCell({ visits }: { visits: ClientVisits | null | undefined }) {
    const text = useVisitsText();
    if (!visits || visits.visits === 0) {
        return <TD className="igr:text-right igr:text-muted-foreground">—</TD>;
    }
    const { arrived, detail } = text(visits);
    return (
        <TD className="igr:text-right igr:tabular-nums">
            <div className={cn('igr:whitespace-nowrap', visits.arrived > 0 ? 'igr:font-medium igr:text-foreground' : 'igr:text-muted-foreground')}>{arrived}</div>
            <div className="igr:text-caption igr:text-muted-foreground">{detail}</div>
        </TD>
    );
}

/** Lo mismo en el bloque del celular; nada si no agendaron citas. */
export function VisitsFigure({ visits }: { visits: ClientVisits | null | undefined }) {
    const { t } = useTranslation();
    const text = useVisitsText();
    if (!visits || visits.visits === 0) return null;
    const { arrived, detail } = text(visits);
    return (
        <div className="igr:col-span-2 igr:min-w-0">
            <dt>{t('agencyVisits.column')}</dt>
            <dd className="igr:mt-0.5 igr:text-body igr:font-semibold igr:text-foreground igr:tabular-nums">{arrived}</dd>
            <dd>{detail}</dd>
        </div>
    );
}
