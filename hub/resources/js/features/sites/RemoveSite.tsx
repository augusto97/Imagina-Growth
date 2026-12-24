import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { keys, wsPath } from '@/api/queries';
import type { Site } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useSiteSales, type SalesChoice } from './api';
import { SiteSalesChoice, suggestedSales } from './SiteSalesChoice';

type Props = { workspaceId: string; site: Pick<Site, 'id' | 'host' | 'install'>; onRemoved?: () => void; locale?: string };

/**
 * Confirmar antes de eliminar un sitio (0.79.0): sale de las listas y sus datos se quedan. Si tiene pedidos, pregunta qué pasa
 * con sus ventas (0.84.0): las de una copia o las repetidas de un cambio de dominio inflaban los resultados para siempre.
 */
export function RemoveSiteDialog({ workspaceId, site, onRemoved, open, onOpenChange, locale = 'es-CO' }: Props & { open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const [picked, setPicked] = useState<SalesChoice | null>(null);
    const query = useSiteSales(workspaceId, site.id, open);
    const sales = query.data;
    const choice = picked ?? (sales ? suggestedSales(sales) : 'keep');
    const remove = useMutation({
        mutationFn: () => api.delete(`${wsPath(workspaceId)}/sites/${site.id}?sales=${choice}`),
        onSuccess: () => {
            toast.success(t('sites.actions.removed'), t(choice === 'keep' ? 'sites.actions.removedHelp' : 'sites.actions.removedSales'));
            onOpenChange(false);
            onRemoved?.();
            void qc.invalidateQueries({ queryKey: keys.sites(workspaceId) });
        },
        onError: (e) => toast.error(t('sites.actions.failed'), isApiError(e) && e.message !== '' ? e.message : t('errors.generic')),
    });
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('sites.actions.removeTitle', { host: site.host })}</DialogTitle>
                    {/* Con la línea de código (0.95.0) no hay plugin que se dé cuenta: el código se queda en su web sin hacer nada. */}
                    <DialogDescription>{t(site.install === 'script' ? 'sites.actions.removeDescriptionLine' : 'sites.actions.removeDescription')}</DialogDescription>
                </DialogHeader>
                {query.isPending ? <Skeleton className="igr:h-32" /> : sales && sales.orders > 0 ? <SiteSalesChoice sales={sales} value={choice} onChange={setPicked} locale={locale} /> : null}
                <DialogFooter>
                    <Button variant="ghost" onClick={() => onOpenChange(false)}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant="destructive" loading={remove.isPending} disabled={query.isPending} onClick={() => remove.mutate()}>
                        {t('sites.actions.remove')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function RemoveSiteButton(props: Props) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                <Trash2 aria-hidden />
                {t('sites.actions.remove')}
            </Button>
            <RemoveSiteDialog {...props} open={open} onOpenChange={setOpen} />
        </>
    );
}
