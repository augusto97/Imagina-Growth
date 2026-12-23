import { ArrowRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Allows, SheetSection } from '@/features/connections/Sheets';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type CompletedMeans, useSaveShipping, useShipping } from './api';
import { shippingFigures } from './shipping';

/**
 * La hoja «Envíos» de Conexiones (0.49.0): la automatización que avisa al cliente, los plugins de seguimiento de la tienda
 * y qué significa «Completado» cuando el pedido no tiene guía.
 */
export function ShippingSheet() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const query = useShipping(workspace.id);
    const save = useSaveShipping(workspace.id);
    const data = query.data;
    const figures = shippingFigures(data?.stats);

    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (!data) return <Skeleton className="igr:h-40 igr:w-full" />;

    const means: CompletedMeans[] = data.options.completed_means;
    return (
        <>
            <SheetSection title={t('connections.hub.sheet.allows')}>
                <Allows card="shipping" />
            </SheetSection>
            <SheetSection title={t('shipping.sheet.notify.title')}>
                {data.flow?.status === 'active' ? (
                    <p className="igr:text-support" data-testid="shipping-flow-on">
                        {t('shipping.sheet.notify.on')}
                    </p>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t(data.flow ? 'shipping.sheet.notify.off' : 'shipping.sheet.notify.none')}</p>
                )}
                <Button asChild size="sm" variant="outline">
                    <Link to={data.flow ? `/w/${workspace.id}/flujos/${data.flow.id}` : `/w/${workspace.id}/flujos?tab=biblioteca`}>
                        {t(data.flow ? 'shipping.sheet.notify.open' : 'shipping.sheet.notify.install')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
                {figures ? (
                    <p className="igr:text-caption igr:text-muted-foreground" data-testid="shipping-figures">
                        {t('shipping.sheet.figures', { days: data.stats.days, count: figures.total, delivered: figures.delivered, notified: figures.notified })}
                        {figures.issues > 0 ? ` ${t('shipping.sheet.figuresIssues', { count: figures.issues })}` : ''}
                    </p>
                ) : null}
            </SheetSection>
            <SheetSection title={t('shipping.sheet.store.title')}>
                <p className="igr:text-support igr:text-muted-foreground">{t('shipping.sheet.store.body')}</p>
                {data.plugin.old_sites.length > 0 ? (
                    <Callout tone="info" title={t('shipping.sheet.store.old', { version: data.plugin.version })} action={<PluginDownloadButton size="sm" />}>
                        {data.plugin.old_sites.map((s) => s.name).join(', ')}
                    </Callout>
                ) : null}
            </SheetSection>
            <SheetSection title={t('shipping.sheet.completed.title')}>
                <p className="igr:text-support igr:text-muted-foreground">{t('shipping.sheet.completed.body')}</p>
                <SegmentedControl<CompletedMeans>
                    label={t('shipping.sheet.completed.title')}
                    value={data.settings.completed_means}
                    options={means.map((m) => ({ value: m, label: t(`shipping.sheet.completed.options.${m}`) }))}
                    onChange={(value) => {
                        if (!canManage || save.isPending) return;
                        save.mutate({ completed_means: value }, { onSuccess: () => toast.success(t('shipping.sheet.completed.saved')), onError: () => toast.error(t('shipping.sheet.saveError')) });
                    }}
                />
                <p className="igr:text-caption igr:text-muted-foreground">{t(`shipping.sheet.completed.hints.${data.settings.completed_means}`)}</p>
            </SheetSection>
        </>
    );
}
