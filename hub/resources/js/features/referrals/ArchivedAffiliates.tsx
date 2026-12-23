import type { TFunction } from 'i18next';
import { Archive, ArchiveRestore } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useAffiliateActions, useArchivedAffiliates } from './api';
import type { Affiliate } from './types';

/** Los afiliados archivados (0.81.0): cuáles son, lo que vendieron y volver a encenderlos. */
export function ArchivedAffiliates() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const archived = useArchivedAffiliates(workspace.id);
    const [open, setOpen] = useState(false);
    const list = archived.data ?? [];
    if (list.length === 0) return null;
    return (
        <div className="igr:space-y-2">
            <Button variant="ghost" size="sm" className="igr:-ml-2 igr:text-muted-foreground" aria-expanded={open} onClick={() => setOpen(!open)}>
                <Archive />
                {t('referrals.affiliates.archivedCount', { count: list.length })}
            </Button>
            {open ? (
                <ul className="igr:divide-y igr:rounded-xl igr:border igr:bg-card">
                    {list.map((a) => (
                        <li key={a.id} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:px-4 igr:py-2.5">
                            <div className="igr:min-w-0">
                                <Link to={`afiliados/${a.id}`} className="igr:block igr:truncate igr:text-support igr:font-medium igr:hover:underline igr:focus-visible:underline">
                                    {a.name}
                                </Link>
                                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                    {t('referrals.affiliates.archivedSales', { amount: formatMoney(a.stats?.revenue ?? 0, workspace.currency, workspace.locale) })}
                                </p>
                            </div>
                            {canManage ? <RestoreAffiliate affiliate={a} /> : null}
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

/** Restaurar un afiliado; si uno de sus cupones ya es de otro, lo dice. */
export function RestoreAffiliate({ affiliate }: { affiliate: Pick<Affiliate, 'id' | 'name'> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { restore } = useAffiliateActions(workspace.id);
    return (
        <Button
            variant="outline"
            size="sm"
            aria-label={t('referrals.affiliates.restoreNamed', { name: affiliate.name })}
            loading={restore.isPending}
            onClick={() =>
                restore.mutate(affiliate.id, {
                    onSuccess: (a) => toast.success(t('referrals.affiliates.restored', { name: a.name }), droppedText(t, a.dropped_coupons)),
                    onError: (e) => toast.error(t('referrals.affiliates.restoreFailed'), isApiError(e) ? e.message : undefined),
                })
            }
        >
            <ArchiveRestore />
            {t('referrals.affiliates.restore')}
        </Button>
    );
}

function droppedText(t: TFunction, codes: string[]): string | undefined {
    return codes.length > 0 ? t('referrals.affiliates.restoredWithout', { count: codes.length, codes: codes.join(', ') }) : undefined;
}
