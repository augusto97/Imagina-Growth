import { LifeBuoy, LogOut } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { useLeaveSupport } from '@/features/platform/supportAccess';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { isPlatformSupport, supportOrigin, supportReturnPath } from './support';

/**
 * «Estás como soporte en X · Volver a la agencia» arriba de cada pantalla de un cliente al que se entró por la agencia
 * (0.34.0, A14). En el propio panel de agencia no se repite. Como soporte de la plataforma (0.44.0) dice eso y ofrece
 * «Salir del soporte», que cierra la entrada y vuelve a Plataforma.
 */
export function SupportBanner() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const { pathname } = useLocation();
    const back = supportReturnPath(me, workspace, supportOrigin());
    if (back === null || pathname.endsWith('/agencia')) {
        return null;
    }
    const platform = isPlatformSupport(workspace);

    return (
        <div role="status" className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:rounded-md igr:border igr:border-info-line igr:bg-info-soft igr:px-3 igr:py-2 igr:text-body">
            <LifeBuoy aria-hidden className="igr:size-4 igr:shrink-0 igr:text-info-icon" />
            <p className="igr:min-w-0 igr:flex-1">
                <span className="igr:font-medium">{t(platform ? 'workspace.support.platformTitle' : 'workspace.support.title', { name: workspace.name })}</span>
                <span className="igr:text-muted-foreground"> · {t(platform ? 'workspace.support.platformHint' : 'workspace.support.hint')}</span>
            </p>
            {platform ? (
                <LeaveButton workspaceId={workspace.id} name={workspace.name} back={back} />
            ) : (
                <Link to={back} className="igr:shrink-0 igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                    {t('workspace.support.back')}
                </Link>
            )}
        </div>
    );
}

function LeaveButton({ workspaceId, name, back }: { workspaceId: string; name: string; back: string }) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const leave = useLeaveSupport();
    return (
        <Button
            size="sm"
            variant="outline"
            loading={leave.isPending}
            onClick={() => {
                // Primero sale de la pantalla del negocio: al cerrar la entrada, el negocio deja de estar en la lista. La
                // promesa sigue aunque la franja ya no esté en pantalla.
                void Promise.resolve(navigate(back))
                    .then(() => leave.mutateAsync(workspaceId))
                    .then(() => toast.success(t('workspace.support.left', { name })))
                    .catch((e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined));
            }}
        >
            <LogOut aria-hidden />
            {t('workspace.support.leave')}
        </Button>
    );
}
