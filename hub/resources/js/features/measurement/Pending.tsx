import { Fragment } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import type { VisitCounts } from './adVisitsApi';

/** «3 por venir · 1 no llegó · 2 sin marcar», solo lo que hay. */
export function Pending({ counts, missed = true }: { counts: Pick<VisitCounts, 'upcoming' | 'missed' | 'unmarked'>; missed?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const parts = (['upcoming', 'missed', 'unmarked'] as const).filter((k) => counts[k] > 0 && (missed || k !== 'missed'));
    return parts.map((k, i) => (
        <Fragment key={k}>
            {i > 0 ? ' · ' : null}
            <span className="igr:whitespace-nowrap">{t(`adVisits.count.${k}`, { count: counts[k], n: formatNumber(counts[k], workspace.locale) })}</span>
        </Fragment>
    ));
}
