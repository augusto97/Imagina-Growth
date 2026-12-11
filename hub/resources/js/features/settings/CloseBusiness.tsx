import { Download, DoorClosed, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Me, Workspace } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { closedDownloads, isClosed, nameMatches, useCloseWorkspace, useReopenWorkspace } from './closure';

/**
 * «Cerrar este negocio» en Tu negocio (0.34.0, revisión de módulos A14, modulos.md M01): solo el dueño
 * (`deleteWorkspace`). Pide escribir el nombre; al cerrarlo, todo lo automático se detiene y el equipo deja de entrar.
 */
export function CloseBusinessCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const [typed, setTyped] = useState('');
    const close = useCloseWorkspace(workspace.id);

    if (!workspace.abilities.includes('deleteWorkspace')) {
        return null;
    }

    const onOpenChange = (next: boolean) => {
        setOpen(next);
        if (!next) {
            setTyped('');
            close.reset();
        }
    };
    const error = isApiError(close.error) ? (close.error.fieldErrors.confirm_name ?? close.error.message) : null;

    return (
        <Card className="igr:border-destructive/40">
            <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                <IconTile icon={DoorClosed} tone="rose" />
                <div className="igr:min-w-0">
                    <CardTitle>{t('business.close.title')}</CardTitle>
                    <CardDescription className="igr:mt-0.5">{t('business.close.description')}</CardDescription>
                </div>
            </CardHeader>
            <CardContent className="igr:pt-3">
                <ul className="igr:list-disc igr:space-y-1 igr:pl-5 igr:text-sm igr:text-muted-foreground">
                    <li>{t('business.close.stops')}</li>
                    <li>{t('business.close.export')}</li>
                    <li>{t('business.close.purge')}</li>
                </ul>
            </CardContent>
            <CardFooter className="igr:justify-end">
                <Button type="button" variant="destructive" onClick={() => setOpen(true)}>
                    {t('business.close.action')}
                </Button>
            </CardFooter>
            <ConfirmDialog
                open={open}
                onOpenChange={onOpenChange}
                tone="danger"
                title={t('business.close.confirmTitle', { name: workspace.name })}
                description={t('business.close.confirmDescription')}
                confirmLabel={t('business.close.confirm')}
                loading={close.isPending}
                confirmDisabled={!nameMatches(typed, workspace.name)}
                onConfirm={() =>
                    close.mutate(typed, {
                        onSuccess: () => toast.success(t('business.close.done')),
                    })
                }
            >
                <div className="igr:space-y-1.5">
                    <Label htmlFor="close-business-name">{t('business.close.typeName', { name: workspace.name })}</Label>
                    <Input id="close-business-name" autoComplete="off" value={typed} onChange={(e) => setTyped(e.target.value)} placeholder={workspace.name} />
                    <FieldError message={error ?? undefined} />
                </div>
            </ConfirmDialog>
        </Card>
    );
}

/**
 * Lo que ve el dueño en un negocio cerrado (en lugar del panel): cuándo lo cerró, hasta cuándo descarga sus datos o lo
 * vuelve a abrir y cuándo se borra. Nada más se puede pedir (`ResolveWorkspace` responde 403 `workspace_closed`).
 */
export function ClosedBusinessScreen({ workspace, me }: { workspace: Workspace; me: Me }) {
    const { t } = useTranslation();
    const reopen = useReopenWorkspace(workspace.id);
    const closure = workspace.closure ?? null;
    const date = (iso: string | null | undefined) => formatDate(iso, workspace.locale, workspace.timezone);
    const downloads = closedDownloads(workspace.id);
    const others = me.workspaces.some((w) => w.id !== workspace.id && !isClosed(w));
    const error = isApiError(reopen.error) ? (reopen.error.fieldErrors.workspace ?? reopen.error.message) : null;

    return (
        <div className="igr:mx-auto igr:flex igr:min-h-dvh igr:max-w-lg igr:items-center igr:p-6">
            <Card className="igr:w-full">
                <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                    <IconTile icon={DoorClosed} tone="slate" />
                    <div className="igr:min-w-0">
                        <CardTitle>{t('workspace.closed.title', { name: workspace.name })}</CardTitle>
                        <CardDescription className="igr:mt-0.5">{t('workspace.closed.when', { date: date(closure?.closed_at) })}</CardDescription>
                    </div>
                </CardHeader>
                <CardContent className="igr:space-y-4 igr:pt-3">
                    <p className="igr:text-sm">
                        {closure?.can_reopen === false ? t('workspace.closed.exportOver') : t('workspace.closed.until', { date: date(closure?.export_until) })}{' '}
                        {t('workspace.closed.purge', { date: date(closure?.purge_at) })}
                    </p>
                    <div className="igr:flex igr:flex-col igr:gap-2 igr:sm:flex-row">
                        <Button asChild variant="outline">
                            <a href={downloads.contacts} download>
                                <Download aria-hidden />
                                {t('workspace.closed.contacts')}
                            </a>
                        </Button>
                        <Button asChild variant="outline">
                            <a href={downloads.activity} download>
                                <Download aria-hidden />
                                {t('workspace.closed.activity')}
                            </a>
                        </Button>
                    </div>
                    <FieldError message={error ?? undefined} />
                </CardContent>
                <CardFooter className="igr:flex-wrap igr:justify-between igr:gap-2">
                    {others ? (
                        <Button asChild variant="ghost">
                            <Link to="/">{t('workspace.closed.others')}</Link>
                        </Button>
                    ) : (
                        <span />
                    )}
                    {closure?.can_reopen ? (
                        <Button
                            type="button"
                            loading={reopen.isPending}
                            onClick={() => reopen.mutate(undefined, { onSuccess: () => toast.success(t('workspace.closed.reopened')) })}
                        >
                            <RotateCcw aria-hidden />
                            {t('workspace.closed.reopen')}
                        </Button>
                    ) : null}
                </CardFooter>
            </Card>
        </div>
    );
}
