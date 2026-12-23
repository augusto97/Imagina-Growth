import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { unitOf } from './pointsName';
import { type ProgramDraft, pointsFor } from './program';

/** Lo que suma una compra con la regla que se está escribiendo: una línea por ejemplo, para comparar de un vistazo. */
export function EarnExamples({ amounts, draft, currency }: { amounts: readonly number[]; draft: ProgramDraft; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <ul className="igr:divide-y igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:text-support" aria-label={t('loyalty.wizard.examples')}>
            {amounts.map((amount) => {
                const points = pointsFor(amount, draft);
                return (
                    <li key={amount} className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:py-2">
                        <span className="igr:text-muted-foreground">{t('loyalty.wizard.purchaseOf', { amount: formatMoney(amount, currency, workspace.locale) })}</span>
                        <span className="igr:font-medium igr:tabular-nums">
                            {formatNumber(points, workspace.locale)} {unitOf(draft, points)}
                        </span>
                    </li>
                );
            })}
        </ul>
    );
}
