import { CloudUpload, Eye, History, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { changeText, type ConfigChange, type DraftSummary } from './procedures';
import { useAgentConfig, useDiscardConfig, usePublishConfig } from './proceduresApi';

/*
 * Borrador y publicar (0.17.0, #32): lo que se cambia en el estudio (secciones, procedimientos, ficha y «Cómo atiende»)
 * queda en el borrador; el agente sigue con lo publicado hasta «Publicar». Sin cambios pendientes, esta barra no aparece.
 */

/** La barra de lo que falta publicar: ver los cambios (antes y después), descartarlos o publicarlos. */
export function PublishBar({ draft, dirty }: { draft: DraftSummary | undefined; dirty: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const publish = usePublishConfig(workspace.id);
    const discard = useDiscardConfig(workspace.id);
    const [changes, setChanges] = useState(false);
    const [confirm, setConfirm] = useState(false);
    if (!draft || draft.pending === 0) return null;

    const doPublish = () =>
        publish.mutate(undefined, {
            onSuccess: (r) => {
                setChanges(false);
                toast.success(t('agent.publish.published', { number: r.version.number }));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    return (
        <section
            aria-label={t('agent.publish.label')}
            className="igr:flex igr:flex-wrap igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:border-warning/40 igr:bg-warning/5 igr:px-4 igr:py-3"
        >
            <span className="igr:relative igr:flex igr:size-2.5" aria-hidden>
                <span className="igr:absolute igr:inline-flex igr:size-full igr:animate-ping igr:rounded-full igr:bg-warning/60 igr:motion-reduce:animate-none" />
                <span className="igr:relative igr:inline-flex igr:size-2.5 igr:rounded-full igr:bg-warning" />
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium">{t('agent.publish.pending', { count: draft.pending })}</p>
                <p className="igr:text-xs igr:text-muted-foreground">
                    {dirty ? t('agent.publish.saveFirst') : t('agent.publish.help')}
                    {draft.version !== null && draft.published_at ? ` ${t('agent.publish.lastVersion', { number: draft.version, date: formatDateTime(draft.published_at, workspace.locale) })}` : ''}
                </p>
            </div>
            <div className="igr:flex igr:w-full igr:flex-wrap igr:gap-2 igr:sm:w-auto">
                <Button type="button" size="sm" variant="ghost" onClick={() => setChanges(true)}>
                    <Eye aria-hidden />
                    {t('agent.publish.see')}
                </Button>
                <Button type="button" size="sm" variant="outline" onClick={() => setConfirm(true)} disabled={discard.isPending}>
                    <RotateCcw aria-hidden />
                    {t('agent.publish.discard')}
                </Button>
                <Button type="button" size="sm" onClick={doPublish} loading={publish.isPending} disabled={dirty || publish.isPending}>
                    <CloudUpload aria-hidden />
                    {t('agent.publish.publish')}
                </Button>
            </div>
            <ChangesDialog open={changes} onOpenChange={setChanges} onPublish={doPublish} publishing={publish.isPending} dirty={dirty} />
            <ConfirmDialog
                open={confirm}
                onOpenChange={setConfirm}
                tone="danger"
                title={t('agent.publish.discardTitle')}
                description={t('agent.publish.discardBody', { count: draft.pending })}
                confirmLabel={t('agent.publish.discard')}
                loading={discard.isPending}
                onConfirm={() =>
                    discard.mutate(undefined, {
                        onSuccess: () => {
                            setConfirm(false);
                            toast.success(t('agent.publish.discarded'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </section>
    );
}

/** El nombre de un cambio: el de la sección o el procedimiento, o el de la parte de «Cómo atiende» o la ficha. */
function changeName(t: ReturnType<typeof useTranslation>['t'], c: ConfigChange): string {
    if (c.name) return c.name;
    if (c.kind === 'setting') return t(`agent.publish.fields.${c.key}`, { defaultValue: c.key });
    if (c.kind === 'profile') return t(`agent.knowledge.profile.labels.store.${c.key}`, { defaultValue: c.key });
    return c.key;
}

/** «Ver cambios»: lo publicado y lo del borrador lado a lado, y las últimas versiones con quién las publicó. */
export function ChangesDialog({ open, onOpenChange, onPublish, publishing, dirty }: { open: boolean; onOpenChange: (o: boolean) => void; onPublish: () => void; publishing: boolean; dirty: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const config = useAgentConfig(workspace.id, open);
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{t('agent.publish.changesTitle')}</DialogTitle>
                    <DialogDescription>{t('agent.publish.changesHelp')}</DialogDescription>
                </DialogHeader>
                {config.isPending ? <Skeleton className="igr:h-48 igr:rounded-xl" /> : null}
                {config.isError ? <ErrorState error={config.error} onRetry={() => void config.refetch()} /> : null}
                {config.data ? (
                    <div className="igr:max-h-[60vh] igr:space-y-3 igr:overflow-y-auto igr:pr-1">
                        {config.data.changes.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('agent.publish.none')}</p> : null}
                        {config.data.changes.map((c) => (
                            <article key={`${c.kind}-${c.key}`} className="igr:rounded-lg igr:border igr:p-3">
                                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                    <Badge variant="secondary">{t(`agent.publish.kind.${c.kind}`)}</Badge>
                                    {changeName(t, c)}
                                    <Badge variant={c.change === 'removed' ? 'destructive' : c.change === 'added' ? 'success' : 'warning'}>{t(`agent.publish.change.${c.change}`)}</Badge>
                                </p>
                                <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                    <ChangeSide label={t('agent.publish.before')} text={changeText(c.before, c.fields)} />
                                    <ChangeSide label={t('agent.publish.after')} text={changeText(c.after, c.fields)} highlight />
                                </div>
                            </article>
                        ))}
                        {config.data.versions.length > 0 ? (
                            <div className="igr:border-t igr:pt-3">
                                <p className="igr:mb-1.5 igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:font-medium igr:text-muted-foreground">
                                    <History className="igr:size-3.5" aria-hidden />
                                    {t('agent.publish.versions')}
                                </p>
                                <ul className="igr:space-y-1 igr:text-xs igr:text-muted-foreground">
                                    {config.data.versions.map((v) => (
                                        <li key={v.id}>
                                            {t(v.published_by ? 'agent.publish.versionBy' : 'agent.publish.versionLine', {
                                                number: v.number,
                                                date: formatDateTime(v.published_at, workspace.locale),
                                                name: v.published_by ?? '',
                                                count: v.changes,
                                            })}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                    </div>
                ) : null}
                {config.data && config.data.can_manage && config.data.changes.length > 0 ? (
                    <div className="igr:flex igr:justify-end">
                        <Button type="button" onClick={onPublish} loading={publishing} disabled={dirty || publishing}>
                            <CloudUpload aria-hidden />
                            {t('agent.publish.publish')}
                        </Button>
                    </div>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

function ChangeSide({ label, text, highlight }: { label: string; text: string; highlight?: boolean }) {
    const { t } = useTranslation();
    return (
        <div className={highlight ? 'igr:rounded-md igr:bg-success/5 igr:p-2' : 'igr:rounded-md igr:bg-muted/40 igr:p-2'}>
            <p className="igr:text-[11px] igr:font-medium igr:uppercase igr:tracking-wide igr:text-muted-foreground">{label}</p>
            <p className="igr:mt-1 igr:line-clamp-[12] igr:whitespace-pre-wrap igr:break-words igr:text-xs">
                {text !== '' ? text : <span className="igr:italic igr:text-muted-foreground">{t('agent.publish.empty')}</span>}
            </p>
        </div>
    );
}
