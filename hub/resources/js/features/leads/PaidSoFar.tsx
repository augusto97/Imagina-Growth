import { useTranslation } from 'react-i18next';
import { Progress } from '@/components/ui/progress';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { partlyPaid } from './logic';
import type { LeadRow } from './types';

/** Cuánto va pagado del negocio, cuánto falta y cómo cuenta en las ventas (0.85.0). Sin una parte pagada no dice nada. */
export function PaidSoFar({ lead }: { lead: Pick<LeadRow, 'value' | 'paid' | 'won_at' | 'won_by_payment' | 'currency'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const part = partlyPaid(lead);
    if (part === null) return null;
    const money = (v: string | null) => formatMoney(v, lead.currency, workspace.locale);
    const said = t('leads.payment.progress', { paid: money(part.paid), value: money(lead.value) });
    return (
        <div className="igr:mb-1 igr:space-y-1.5 igr:border-b igr:pb-3" data-testid="lead-paid">
            <p className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-3 igr:tabular-nums">
                <span className="igr:font-medium">{said}</span>
                <span className="igr:text-muted-foreground">{t('leads.payment.missing', { due: money(part.due) })}</span>
            </p>
            <Progress value={part.ratio} label={said} tone="success" />
            <p className="igr:text-caption igr:text-muted-foreground">{t(lead.won_at !== null && !lead.won_by_payment ? 'leads.payment.byTeamShort' : 'leads.payment.counts')}</p>
        </div>
    );
}
