import { Bot, Copy, Package, Plus, Trash2 } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { CarryLink, Standing } from '@/features/agency-rollout/Library';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { loadPart } from '@/lib/deployRecovery';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type AgencyKit, useAgencyKits, useDeleteKit } from './api';
import { kitParts } from './kits';
import { Warnings } from './Warnings';

// Los diálogos son grandes y se abren poco: se cargan al abrirse (si acaba de salir una versión, `loadPart` trae la nueva).
const CopyStrategyDialog = lazy(() => loadPart(() => import('./CopyStrategyDialog')));
const SaveKitDialog = lazy(() => loadPart(() => import('./SaveKitDialog')));

/* «Kits y estrategias» (M22, 0.31.0, A3): copiar una estrategia prendida a otros clientes y los kits para empezar clientes nuevos. */
export function KitsTab() {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const kits = useAgencyKits(workspace.id);
    const remove = useDeleteKit(workspace.id);
    const [dialog, setDialog] = useState<'copy' | 'save' | null>(null);
    const [deleting, setDeleting] = useState<AgencyKit | null>(null);

    if (blockedByError(kits)) {
        return <ErrorState error={kits.error} onRetry={() => void kits.refetch()} />;
    }
    const list = kits.data?.kits ?? [];

    return (
        <div className="igr:space-y-4">
            <StaleLine query={kits} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:max-w-2xl igr:text-support igr:text-muted-foreground">{t('agency.kits.intro')}</p>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button variant="outline" onClick={() => setDialog('copy')}>
                        <Copy aria-hidden />
                        {t('agency.kits.copy')}
                    </Button>
                    <Button onClick={() => setDialog('save')}>
                        <Plus aria-hidden />
                        {t('agency.kits.save')}
                    </Button>
                </div>
            </div>
            {kits.isPending ? (
                <Skeleton className="igr:h-40 igr:w-full" />
            ) : list.length === 0 ? (
                <EmptyState icon={Package} title={t('agency.kits.empty')} description={t('agency.kits.emptyHelp')} />
            ) : (
                <div className="igr:grid igr:gap-3 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                    {list.map((kit) => {
                        const parts = kitParts(kit);
                        return (
                            <Card key={kit.id} className="igr:flex igr:flex-col igr:p-4">
                                <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                                    <div className="igr:min-w-0">
                                        <h3 className="igr:text-body igr:font-semibold igr:break-words">{kit.name}</h3>
                                        <div className="igr:text-caption igr:text-muted-foreground">
                                            {kit.source_workspace ? t('agency.kits.from', { client: kit.source_workspace }) : null}
                                            {kit.created_at ? ` · ${formatDate(kit.created_at, i18n.language)}` : null}
                                        </div>
                                    </div>
                                    <Badge variant="secondary">{t(`agency.kits.business.${kit.business}`)}</Badge>
                                </div>
                                {kit.description ? <p className="igr:mt-2 igr:text-support igr:text-muted-foreground">{kit.description}</p> : null}
                                <div className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-1.5">
                                    {parts.agent ? (
                                        <Badge variant="brand">
                                            <Bot className="igr:size-3" aria-hidden />
                                            {t('agency.kits.agent')}
                                        </Badge>
                                    ) : null}
                                    {parts.strategies > 0 ? <Badge variant="outline">{t('agency.kits.strategies', { count: parts.strategies })}</Badge> : null}
                                </div>
                                {kit.strategies.length > 0 ? (
                                    <ul className="igr:mt-2 igr:space-y-0.5 igr:text-support">
                                        {kit.strategies.map((name) => (
                                            <li key={name} className="igr:truncate">
                                                {name}
                                            </li>
                                        ))}
                                    </ul>
                                ) : null}
                                <Warnings className="igr:mt-2" label={t('agency.kits.warnings', { count: kit.warnings.length })} items={kit.warnings} />
                                <Standing template={kit} className="igr:mt-2" />
                                <div className="igr:mt-auto igr:flex igr:justify-end igr:gap-2 igr:pt-3">
                                    <Button size="icon" variant="ghost" className="igr:size-8" aria-label={t('agency.kits.delete')} onClick={() => setDeleting(kit)}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                    <CarryLink template={kit} />
                                </div>
                            </Card>
                        );
                    })}
                </div>
            )}
            {dialog === 'copy' ? (
                <Suspense fallback={null}>
                    <CopyStrategyDialog onClose={() => setDialog(null)} />
                </Suspense>
            ) : null}
            {dialog === 'save' ? (
                <Suspense fallback={null}>
                    <SaveKitDialog onClose={() => setDialog(null)} />
                </Suspense>
            ) : null}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => (open ? null : setDeleting(null))}
                title={t('agency.kits.deleteTitle', { name: deleting?.name ?? '' })}
                description={t('agency.kits.deleteHelp')}
                confirmLabel={t('agency.kits.delete')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    deleting &&
                    remove.mutate(deleting.id, {
                        onSuccess: () => (toast.success(t('agency.kits.deleted')), setDeleting(null)),
                        onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                    })
                }
            />
        </div>
    );
}
