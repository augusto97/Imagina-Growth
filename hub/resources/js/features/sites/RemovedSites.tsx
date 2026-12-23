import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { isApiError } from '@/lib/api';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useRemovedSites, useSaveSales, type RemovedSite, type SalesChoice } from './api';
import { SiteSalesChoice } from './SiteSalesChoice';

/** Los sitios que alguien quitó y si sus ventas siguen contando (0.84.0, S36), para corregirlo sin escribir a soporte. */
export function RemovedSites({ workspaceId, locale }: { workspaceId: string; locale: string }) {
    const { t } = useTranslation();
    const removed = useRemovedSites(workspaceId);
    const [editing, setEditing] = useState<RemovedSite | null>(null);
    const list = removed.data ?? [];
    if (list.length === 0) {
        return null;
    }
    return (
        <section className="igr:space-y-3 igr:border-t igr:py-5">
            <h3 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('sites.removed.title')}</h3>
            <ul aria-label={t('sites.removed.title')} className="igr:divide-y igr:rounded-lg igr:border">
                {list.map((site) => (
                    <li key={site.id} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:truncate igr:text-support igr:font-medium">{site.host}</p>
                            <p className="igr:text-caption igr:text-muted-foreground">
                                {site.removed_at ? `${t('sites.removed.on', { date: formatDate(site.removed_at, locale) })} · ` : ''}
                                <SalesState site={site} locale={locale} />
                            </p>
                        </div>
                        {site.sales.orders > 0 ? (
                            <Button size="sm" variant="ghost" aria-label={t('sites.removed.changeOf', { host: site.host })} onClick={() => setEditing(site)}>
                                {t('sites.removed.change')}
                            </Button>
                        ) : null}
                    </li>
                ))}
            </ul>
            {editing ? <SalesDialog key={editing.id} workspaceId={workspaceId} site={editing} locale={locale} onClose={() => setEditing(null)} /> : null}
        </section>
    );
}

function SalesState({ site, locale }: { site: RemovedSite; locale: string }) {
    const { t } = useTranslation();
    const { orders, repeated, repeated_in, excluded, excluded_orders } = site.sales;
    if (orders === 0) {
        return t('sites.removed.empty');
    }
    if (excluded === 'all') {
        return t('sites.removed.none');
    }
    if (excluded === 'repeated') {
        return t('sites.removed.partial', { count: excluded_orders, n: formatNumber(excluded_orders, locale), site: repeated_in ?? '' });
    }
    if (repeated > 0) {
        // Hoy se suman dos veces: es lo único de esta lista que pide algo.
        return <span className="igr:font-medium igr:text-warning">{t('sites.removed.repeated', { repeated: formatNumber(repeated, locale), orders: formatNumber(orders, locale), site: repeated_in ?? '' })}</span>;
    }
    return t('sites.removed.counting', { count: orders, n: formatNumber(orders, locale) });
}

function SalesDialog({ workspaceId, site, locale, onClose }: { workspaceId: string; site: RemovedSite; locale: string; onClose: () => void }) {
    const { t } = useTranslation();
    const now: SalesChoice = site.sales.excluded ?? 'keep';
    const [choice, setChoice] = useState<SalesChoice>(now);
    const save = useSaveSales(workspaceId);
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('sites.removed.dialogTitle', { host: site.host })}</DialogTitle>
                    <DialogDescription>{t('sites.removed.dialogHelp')}</DialogDescription>
                </DialogHeader>
                <SiteSalesChoice sales={site.sales} value={choice} onChange={setChoice} locale={locale} />
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        disabled={choice === now}
                        loading={save.isPending}
                        onClick={() =>
                            save.mutate(
                                { site: site.id, sales: choice },
                                {
                                    onSuccess: () => {
                                        toast.success(t('sites.removed.saved'));
                                        onClose();
                                    },
                                    onError: (e) => toast.error(t('sites.actions.failed'), isApiError(e) && e.message !== '' ? e.message : t('errors.generic')),
                                },
                            )
                        }
                    >
                        {t('common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
