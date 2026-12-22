import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';

/** Lo que el filtro de dispositivo o de ciudad no alcanza a ver: se dice junto a las cifras (0.76.0). */
export function FilterNotes({ city, ordersWithoutDevice = 0, className }: { city: string; ordersWithoutDevice?: number; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (city === '' && ordersWithoutDevice === 0) {
        return null;
    }
    return (
        <Callout className={cn('igr:space-y-1', className)}>
            {ordersWithoutDevice > 0 ? <p>{t('analytics.withoutDevice', { count: ordersWithoutDevice, n: formatNumber(ordersWithoutDevice, workspace.locale) })}</p> : null}
            {city !== '' ? <p>{t('analytics.cityApproximate', { city })}</p> : null}
        </Callout>
    );
}
