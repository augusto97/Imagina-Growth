import { Download, DoorClosed, RotateCcw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Me, Workspace } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { FieldError } from '@/components/ui/misc';
import { isApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { closedDownloads, isClosed, useReopenWorkspace } from './closure';

// Aparte de CloseBusiness.tsx: la carga el marco de la app (guards.tsx) y solo usa textos de `workspace.*`, que ya
// vienen en el arranque; así los textos de Tu negocio (`business.*`) siguen cargándose con su pantalla.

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
                    <p className="igr:text-body">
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
