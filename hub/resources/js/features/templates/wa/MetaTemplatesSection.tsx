import { Plus, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/cn';
import { type WaTemplate, useChannels, useDeleteWaTemplate, useSyncChannel, useWaTemplates } from '@/features/channels/api';
import { WaTemplateEditor } from '@/features/channels/WaTemplateEditor';
import { asksCallPermission, talksToMeta, templateNumbers } from '@/features/channels/templates';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useCreateTemplate } from '../api';
import { WaBubble } from '../editor/MessageMock';
import { WA_THUMB_BG } from '../Thumbs';
import { metaParts } from './metaParts';

function statusVariant(status: string): 'success' | 'warning' | 'destructive' | 'outline' {
    if (status === 'APPROVED') return 'success';
    if (status === 'PENDING' || status === 'IN_APPEAL') return 'warning';
    if (status === 'REJECTED' || status === 'DISABLED' || status === 'PAUSED') return 'destructive';
    return 'outline';
}

/** `igr_aviso_de_envio` → «Aviso de envio»: el nombre de Meta, legible. */
export function readableMetaName(name: string): string {
    const words = name.replace(/^igr_/, '').replace(/_/g, ' ').trim();
    return words === '' ? name : words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * Las plantillas que ya están en Meta, por número oficial (antes en Canales → Plantillas de WhatsApp, 0.28.0 M2):
 * traerlas de Meta, usarlas en una plantilla (elegir qué dato va en cada parámetro) y, para lo avanzado (encabezado con
 * imagen, botón de copiar código), el editor de Meta de siempre.
 */
export function MetaTemplatesSection() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canManage = useCan('manageMarketing');
    const channels = useChannels(workspace.id);
    const numbers = templateNumbers(channels.data?.data ?? []);
    const [params, setParams] = useSearchParams();
    const account = params.get('numero') ?? numbers.find((n) => n.is_default)?.id ?? numbers[0]?.id ?? null;
    const templates = useWaTemplates(workspace.id, account);
    const current = numbers.find((n) => n.id === account);
    const editable = canManage && talksToMeta(current);
    // Llamadas de WhatsApp (0.36.0): el botón «Llamar por WhatsApp» y el permiso para llamar, solo con las llamadas activas.
    const calls = workspace.calls?.enabled === true && current?.calling?.enabled === true;
    const sync = useSyncChannel(workspace.id);
    const remove = useDeleteWaTemplate(workspace.id);
    const create = useCreateTemplate(workspace.id);
    const [editing, setEditing] = useState<{ template: WaTemplate | null } | null>(null);
    const [deleting, setDeleting] = useState<WaTemplate | null>(null);
    const linksBase = (() => {
        const url = current?.webhook_url;
        return url ? url.replace(/\/webhooks\/meta$/, '') : window.location.origin;
    })();

    if (channels.isPending || account === null) return null;

    const use = (tpl: WaTemplate) =>
        create.mutate(
            { channel: 'whatsapp', name: readableMetaName(tpl.name), category: tpl.category === 'UTILITY' ? 'utility' : 'marketing', wa_template_id: tpl.id, variables: {} },
            {
                onSuccess: (created) => void navigate(`/w/${workspace.id}/plantillas/${created.id}`),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    return (
        <Card>
            <CardHeader className="igr:flex igr:flex-row igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0 igr:space-y-1">
                    <CardTitle>{t('templates.wa.meta.title')}</CardTitle>
                    <CardDescription>{t('templates.wa.meta.help')}</CardDescription>
                </div>
                {editable ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button
                            variant="outline"
                            size="sm"
                            loading={sync.isPending}
                            onClick={() =>
                                sync.mutate(account, {
                                    onSuccess: (r) => toast.success(t('channels.toast.synced', { count: r.templates })),
                                    onError: (e) => toast.error(t('channels.templates.sync'), isApiError(e) ? e.message : undefined),
                                })
                            }
                        >
                            <RefreshCw />
                            {t('templates.wa.meta.sync')}
                        </Button>
                        <Button variant="outline" size="sm" onClick={() => setEditing({ template: null })}>
                            <Plus />
                            {t('templates.wa.meta.advanced')}
                        </Button>
                    </div>
                ) : null}
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {numbers.length > 1 && (
                    <div className="igr:max-w-xs">
                        <Select aria-label={t('channels.templates.account')} value={account} onChange={(e) => setParams((p) => ({ ...Object.fromEntries(p), numero: e.target.value }), { replace: true })}>
                            {numbers.map((n) => (
                                <option key={n.id} value={n.id}>
                                    {n.display_name} {n.identity ? `· ${n.identity}` : ''}
                                </option>
                            ))}
                        </Select>
                    </div>
                )}
                {current?.provider === 'demo' ? (
                    <Callout tone="info" title={t('channels.templates.demoTitle')}>
                        {t('channels.templates.demoHelp')}
                    </Callout>
                ) : null}
                {templates.isError ? (
                    <ErrorState error={templates.error} onRetry={() => void templates.refetch()} />
                ) : templates.isPending ? (
                    <Skeleton className="igr:h-64 igr:rounded-xl" />
                ) : templates.data.data.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('templates.wa.meta.empty')}</p>
                ) : (
                    <ul className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:lg:grid-cols-3 igr:2xl:grid-cols-4">
                        {templates.data.data.map((tpl) => {
                            const parts = metaParts(tpl);
                            return (
                                <li key={tpl.id}>
                                    <Card className="igr:flex igr:h-full igr:flex-col igr:overflow-hidden">
                                        <div className={cn('igr:relative igr:h-44 igr:overflow-hidden igr:border-b igr:p-3', WA_THUMB_BG)} aria-hidden>
                                            <div className="igr:flex igr:flex-col">
                                                <WaBubble header={parts.header} body={parts.body} footer={parts.footer} buttons={parts.buttons.slice(0, 2)} />
                                            </div>
                                            <div className="igr:pointer-events-none igr:absolute igr:inset-x-0 igr:bottom-0 igr:h-10 igr:bg-gradient-to-t igr:from-[#efeae2]" />
                                        </div>
                                        <div className="igr:flex igr:flex-1 igr:flex-col igr:gap-1 igr:p-3">
                                            <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                                                <span className="igr:min-w-0 igr:font-medium">{readableMetaName(tpl.name)}</span>
                                                <Badge variant={statusVariant(tpl.status)} className="igr:shrink-0">
                                                    {t(`channels.templates.statuses.${tpl.status}`, { defaultValue: tpl.status })}
                                                </Badge>
                                            </div>
                                            <span className="igr:truncate igr:text-caption igr:text-muted-foreground">
                                                {t(`channels.templates.categories.${tpl.category}`)} · {tpl.language} · {tpl.name}
                                            </span>
                                            {asksCallPermission(tpl) && <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('templates.wa.meta.asksCallPermission')}</span>}
                                            {tpl.rejected_reason && <p className="igr:mt-0.5 igr:text-xs igr:text-destructive">{t('channels.templates.rejected', { reason: tpl.rejected_reason })}</p>}
                                            <div className="igr:mt-auto igr:flex igr:flex-wrap igr:gap-1 igr:pt-2">
                                                {canManage && tpl.status === 'APPROVED' ? (
                                                    <Button variant="soft" size="sm" loading={create.isPending && create.variables.wa_template_id === tpl.id} onClick={() => use(tpl)}>
                                                        {t('templates.wa.meta.use')}
                                                    </Button>
                                                ) : null}
                                                {editable && (
                                                    <>
                                                        {tpl.status !== 'DELETED' ? (
                                                            <Button variant="ghost" size="sm" onClick={() => setEditing({ template: tpl })}>
                                                                {t('channels.templates.edit')}
                                                            </Button>
                                                        ) : null}
                                                        <Button variant="ghost" size="sm" className="igr:text-destructive" onClick={() => setDeleting(tpl)}>
                                                            {t('channels.templates.delete')}
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                        </div>
                                    </Card>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </CardContent>
            {editing && <WaTemplateEditor open account={account} template={editing.template} linksBase={linksBase} calls={calls} onClose={() => setEditing(null)} />}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(o) => {
                    if (o) return;
                    setDeleting(null);
                    remove.reset();
                }}
                title={t('channels.templates.delete')}
                description={deleting ? [t(deleting.status === 'DELETED' ? 'channels.templates.deleteGone' : 'channels.templates.deleteConfirm', { name: deleting.name }), (deleting.usage?.flows ?? 0) > 0 ? t('channels.templates.deleteInUse', { count: deleting.usage?.flows ?? 0 }) : null].filter(Boolean).join(' ') : null}
                confirmLabel={t('channels.templates.delete')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    deleting &&
                    remove.mutate(deleting.id, {
                        onSuccess: (r) => {
                            if (r.meta) toast.success(t('channels.templates.deleted'));
                            else toast.info(t('channels.templates.deletedHere'), t('channels.templates.deletedHereHelp'));
                            setDeleting(null);
                        },
                    })
                }
            >
                {remove.isError ? <FieldError message={errorMessage(remove.error, t)} /> : null}
            </ConfirmDialog>
        </Card>
    );
}
