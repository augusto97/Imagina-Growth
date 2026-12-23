import { useTranslation } from 'react-i18next';
import { SegmentedControl } from '@/components/ui/segmented';

export type Days = '7' | '30' | '90';

/** El encabezado de las cifras: qué son y de cuántos días. */
export function ResultsHeader({ days, onDays }: { days: Days; onDays: (days: Days) => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:px-4 igr:py-3 igr:sm:px-5">
            <h2 className="igr:min-w-0 igr:text-heading igr:font-semibold">{t('onsite.stats.title')}</h2>
            <SegmentedControl
                size="sm"
                label={t('onsite.stats.range')}
                value={days}
                onChange={onDays}
                options={(['7', '30', '90'] as const).map((d) => ({ value: d, label: t('onsite.stats.days', { count: Number(d) }) }))}
            />
        </div>
    );
}
