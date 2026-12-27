import { Landmark } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { useBankPayments, useBankSettings } from './api';

/** Arriba de «Cobros» (0.96.0): los pagos del banco que esperan que alguien los confirme. Sin ninguno no sale nada. */
export function BankWaiting() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useBankSettings(workspace.id);
    const used = (settings.data?.boxes.length ?? 0) > 0;
    const open = useBankPayments(workspace.id, 'open', used);
    const n = open.data?.pages[0]?.data.length ?? 0;
    if (n === 0) return null;
    return (
        <Callout
            tone="info"
            icon={Landmark}
            className="igr:mb-4"
            title={t('bankNotices.charges.waiting', { count: n, formattedCount: formatNumber(n, workspace.locale) })}
            action={
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspace.id}/cobros/banco`}>{t('bankNotices.charges.see')}</Link>
                </Button>
            }
        />
    );
}
