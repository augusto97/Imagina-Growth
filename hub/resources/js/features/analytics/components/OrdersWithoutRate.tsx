import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';

/** Las ventas en otra moneda sin tasa de cambio todavía no suman: se dice cuántas son en lugar de contarlas en cero (0.75.0). */
export function OrdersWithoutRate({ count = 0, className }: { count?: number; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (count === 0) {
        return null;
    }
    return (
        <Callout tone="warning" className={className}>
            {t('analytics.withoutRate', { count, n: formatNumber(count, workspace.locale), currency: workspace.currency })}
        </Callout>
    );
}
