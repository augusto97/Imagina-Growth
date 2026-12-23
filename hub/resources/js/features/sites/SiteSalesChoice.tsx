import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { ChoiceCard } from '@/components/ui/choice-card';
import { formatNumber } from '@/lib/format';
import type { SalesChoice, SiteSales } from './api';

/** Lo que conviene: si sus pedidos también están en otro sitio, que no cuenten dos veces. */
export function suggestedSales(sales: SiteSales): SalesChoice {
    return sales.repeated > 0 ? 'repeated' : 'keep';
}

/** Qué pasa con las ventas de un sitio que se quita (0.84.0, S36): al eliminarlo y, después, en «Sitios que quitaste». */
export function SiteSalesChoice({ sales, value, onChange, locale }: { sales: SiteSales; value: SalesChoice; onChange: (value: SalesChoice) => void; locale: string }) {
    const { t } = useTranslation();
    const name = useId();
    const options: SalesChoice[] = sales.repeated > 0 ? ['repeated', 'keep', 'all'] : ['keep', 'all'];
    const figures = { count: sales.orders, orders: formatNumber(sales.orders, locale), repeated: formatNumber(sales.repeated, locale), site: sales.repeated_in ?? '' };
    return (
        <fieldset className="igr:space-y-2.5">
            <legend className="igr:mb-2 igr:text-body igr:font-medium">{t('sites.sales.question')}</legend>
            {options.map((option) => (
                <ChoiceCard
                    key={option}
                    name={name}
                    value={option}
                    size="sm"
                    checked={value === option}
                    onChange={() => onChange(option)}
                    title={t(`sites.sales.${option}.title`)}
                    description={t(`sites.sales.${option}.help`, figures)}
                    badge={option === 'repeated' ? <Badge variant="brand">{t('sites.sales.recommended')}</Badge> : null}
                />
            ))}
        </fieldset>
    );
}
