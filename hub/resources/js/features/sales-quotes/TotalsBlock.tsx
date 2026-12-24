import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { shown } from './numbers';
import type { QuoteTotals } from './totals';

/** De dónde sale el total, con las mismas palabras de la página y del PDF. Sale solo si hay algo que explicar. */
export function TotalsBlock({ totals, taxes, currency, className }: { totals: QuoteTotals; taxes: 'none' | 'included' | 'added'; currency: string; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (value: string) => formatMoney(value, currency, workspace.locale);
    const some = (value: string) => Number(value) > 0;
    const added = taxes === 'added' && some(totals.tax);
    const notes = [
        ...(taxes === 'included' && some(totals.tax) ? [t('salesQuotes.totals.included', { amount: money(totals.tax) })] : []),
        ...(some(totals.saved) ? [t('salesQuotes.totals.saved', { amount: money(totals.saved) })] : []),
    ];
    const deposit = some(totals.deposit);
    if (!added && notes.length === 0 && !deposit) return null;
    const row = (label: string, value: string, strong = false) => (
        <div key={label} className={cn('igr:flex igr:items-baseline igr:justify-between igr:gap-4', strong && 'igr:text-body igr:font-semibold')}>
            <dt className={strong ? undefined : 'igr:text-muted-foreground'}>{label}</dt>
            <dd className="igr:tabular-nums">{money(value)}</dd>
        </div>
    );
    return (
        <div className={cn('igr:space-y-1.5 igr:text-support', className)}>
            <dl className="igr:space-y-1.5">
                {added ? row(t('salesQuotes.totals.subtotal'), totals.subtotal) : null}
                {added ? totals.taxes.map((tax) => row(t('salesQuotes.totals.tax', { rate: shown(tax.rate, workspace.locale, 2) }), tax.amount)) : null}
                {row(t('salesQuotes.totals.total'), totals.total, true)}
                {deposit ? row(t('salesQuotes.totals.deposit'), totals.deposit) : null}
                {deposit ? row(t('salesQuotes.totals.balance'), totals.balance) : null}
            </dl>
            {notes.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{notes.join(' ')}</p> : null}
        </div>
    );
}
