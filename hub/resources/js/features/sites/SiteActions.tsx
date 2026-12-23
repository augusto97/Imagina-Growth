import { useMutation, useQueryClient } from '@tanstack/react-query';
import { History, MoreHorizontal, PackageSearch, RotateCcwKey, Stethoscope, Trash2, Unplug } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { keys, wsPath } from '@/api/queries';
import type { SiteDetail } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Checkbox, Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { DiagnosticsSummary } from './DiagnosticsSummary';
import { RemoveSiteDialog } from './RemoveSite';

type Pending = null | 'diagnostics' | 'backfill' | 'rotate' | 'disconnect' | 'remove';

function errorText(error: unknown, fallback: string): string {
    return isApiError(error) && error.message !== '' ? error.message : fallback;
}

export function SiteActions({ workspaceId, site, canManage, onRemoved }: { workspaceId: string; site: SiteDetail; canManage: boolean; onRemoved?: () => void }) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const [dialog, setDialog] = useState<Pending>(null);
    const [diagnostics, setDiagnostics] = useState<unknown>(null);
    const [noAnswer, setNoAnswer] = useState<string | null>(null);
    const [from, setFrom] = useState('');
    const [restart, setRestart] = useState(false);
    const { workspace } = useWorkspace();
    const hasStore = site.platform === 'woocommerce';
    const base = `${wsPath(workspaceId)}/sites/${site.id}`;
    const refresh = () => {
        void qc.invalidateQueries({ queryKey: keys.site(workspaceId, site.id) });
        void qc.invalidateQueries({ queryKey: keys.sites(workspaceId) });
    };

    const command = useMutation({
        mutationFn: (args: { command: string; body?: Record<string, unknown> }) => api.post<{ data: unknown }>(`${base}/commands/${args.command}`, args.body ?? {}),
    });
    const rotate = useMutation({ mutationFn: () => api.post(`${base}/rotate-secret`) });
    const disconnect = useMutation({ mutationFn: () => api.post(`${base}/disconnect`) });

    const runDiagnostics = () => {
        setDiagnostics(null);
        setNoAnswer(null);
        setDialog('diagnostics');
        command.mutate(
            { command: 'site.diagnostics' },
            {
                onSuccess: (res) => setDiagnostics(res.data),
                onError: (e) => setNoAnswer(errorText(e, t('sites.actions.unreachable'))),
            },
        );
    };

    const resync = () =>
        command.mutate(
            { command: 'catalog.resync' },
            { onSuccess: () => toast.success(t('sites.actions.resyncQueued')), onError: (e) => toast.error(t('sites.actions.failed'), errorText(e, t('sites.actions.unreachable'))) },
        );

    const submitBackfill = (event: SyntheticEvent) => {
        event.preventDefault();
        command.mutate(
            { command: 'backfill.start', body: { ...(from !== '' ? { from } : {}), restart } },
            {
                onSuccess: () => {
                    toast.success(t('sites.actions.backfillQueued'));
                    setDialog(null);
                    refresh();
                },
                onError: (e) => toast.error(t('sites.actions.failed'), errorText(e, t('sites.actions.unreachable'))),
            },
        );
    };

    // 0.67.0: el diagnóstico trae versiones de WordPress, PHP y los errores del plugin; como lo demás del menú, es de quien administra los sitios.
    // Desconectado, ninguna de estas acciones llega al sitio (0.79.0): lo que sigue es volver a conectarlo.
    if (!canManage || site.status === 'disconnected') return null;

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button variant="outline">
                        <MoreHorizontal />
                        {t('sites.actions.title')}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="igr:w-60">
                    <DropdownMenuItem onSelect={runDiagnostics}>
                        <Stethoscope />
                        {t('sites.actions.diagnostics')}
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setDialog('backfill')}>
                        <History />
                        {t('sites.actions.backfill')}
                    </DropdownMenuItem>
                    {hasStore ? (
                        <DropdownMenuItem onSelect={resync}>
                            <PackageSearch />
                            {t('sites.actions.resync')}
                        </DropdownMenuItem>
                    ) : null}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem onSelect={() => setDialog('rotate')}>
                        <RotateCcwKey />
                        {t('sites.actions.rotate')}
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setDialog('disconnect')} className="igr:text-destructive igr:[&_svg]:text-destructive-icon">
                        <Unplug />
                        {t('sites.actions.disconnect')}
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setDialog('remove')} className="igr:text-destructive igr:[&_svg]:text-destructive-icon">
                        <Trash2 />
                        {t('sites.actions.remove')}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>

            <Dialog open={dialog === 'diagnostics'} onOpenChange={(o) => setDialog(o ? 'diagnostics' : null)}>
                <DialogContent className="igr:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{t('sites.actions.diagnosticsTitle', { host: site.host })}</DialogTitle>
                        <DialogDescription>{t('sites.actions.diagnosticsDescription')}</DialogDescription>
                    </DialogHeader>
                    {noAnswer !== null ? (
                        <Callout
                            tone="danger"
                            title={t('sites.actions.noAnswer')}
                            action={
                                <Button variant="outline" size="sm" onClick={runDiagnostics}>
                                    {t('common.retry')}
                                </Button>
                            }
                        >
                            {noAnswer}
                        </Callout>
                    ) : diagnostics === null ? (
                        <div aria-busy className="igr:space-y-3">
                            <span className="igr:sr-only">{t('common.loading')}</span>
                            <Skeleton className="igr:h-16" />
                            <Skeleton className="igr:h-40" />
                        </div>
                    ) : (
                        <DiagnosticsSummary data={diagnostics} locale={workspace.locale} />
                    )}
                </DialogContent>
            </Dialog>

            <Dialog open={dialog === 'backfill'} onOpenChange={(o) => setDialog(o ? 'backfill' : null)}>
                <DialogContent>
                    <form onSubmit={submitBackfill}>
                        <DialogHeader>
                            <DialogTitle>{t('sites.actions.backfillTitle')}</DialogTitle>
                            <DialogDescription>{t('sites.actions.backfillDescription')}</DialogDescription>
                        </DialogHeader>
                        <div className="igr:space-y-3">
                            <Field label={t('sites.actions.backfillFrom')} hint={t('sites.actions.backfillFromHelp')}>
                                {(field) => <Input {...field} type="date" value={from} onChange={(e) => setFrom(e.target.value)} />}
                            </Field>
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                                <Checkbox checked={restart} onChange={(e) => setRestart(e.target.checked)} />
                                {t('sites.actions.backfillRestart')}
                            </label>
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="ghost" onClick={() => setDialog(null)}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" loading={command.isPending}>
                                {t('sites.actions.backfillSubmit')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={dialog === 'rotate'} onOpenChange={(o) => setDialog(o ? 'rotate' : null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('sites.actions.rotateTitle')}</DialogTitle>
                        <DialogDescription>{t('sites.actions.rotateDescription')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            loading={rotate.isPending}
                            onClick={() =>
                                rotate.mutate(undefined, {
                                    onSuccess: () => {
                                        toast.success(t('sites.actions.rotated'));
                                        setDialog(null);
                                        refresh();
                                    },
                                    onError: (e) => toast.error(t('sites.actions.failed'), errorText(e, t('sites.actions.unreachable'))),
                                })
                            }
                        >
                            {t('sites.actions.rotateSubmit')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <RemoveSiteDialog workspaceId={workspaceId} site={site} onRemoved={onRemoved} locale={workspace.locale} open={dialog === 'remove'} onOpenChange={(o) => setDialog(o ? 'remove' : null)} />

            <Dialog open={dialog === 'disconnect'} onOpenChange={(o) => setDialog(o ? 'disconnect' : null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('sites.actions.disconnectTitle', { host: site.host })}</DialogTitle>
                        <DialogDescription>{t('sites.actions.disconnectDescription')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setDialog(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            variant="destructive"
                            loading={disconnect.isPending}
                            onClick={() =>
                                disconnect.mutate(undefined, {
                                    onSuccess: () => {
                                        toast.info(t('sites.actions.disconnected'));
                                        setDialog(null);
                                        refresh();
                                    },
                                    onError: () => toast.error(t('errors.generic')),
                                })
                            }
                        >
                            {t('sites.actions.disconnectSubmit')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
