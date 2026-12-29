import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { plusTax } from '@/lib/plusTax';

/**
 * «Lleva IVA» debajo de un precio (0.98.0), con cómo lo van a ver los clientes. No cambia lo que se cobra. Con `price`, solo sale si hay
 * un precio que mostrar; sin él (una calculadora), dice la regla.
 */
export function PlusTaxCheck({ price, currency, checked, disabled, onChange }: { price?: string | number; currency?: string; checked: boolean; disabled?: boolean; onChange: (next: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const value = Number(price ?? 0);
    if (price !== undefined && !(value > 0)) return null;
    return (
        <div className="igr:mt-2">
            <label className="igr:flex igr:w-fit igr:items-center igr:gap-2 igr:text-support">
                <input type="checkbox" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
                {t('ui.plusTaxMark')}
            </label>
            {checked ? (
                <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                    {value > 0 ? t('ui.plusTaxShown', { price: plusTax(formatMoney(value, currency ?? workspace.currency, workspace.locale), true) }) : t('ui.plusTaxRule')}
                </p>
            ) : null}
        </div>
    );
}
