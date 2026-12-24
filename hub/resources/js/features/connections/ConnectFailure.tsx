import { LogIn, Settings2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { GuideLinks } from '@/features/guides/GuideParts';
import { useWorkspace } from '@/hooks/useWorkspace';
import { companyOf, failureHelp, returnReason } from './returnReason';

export interface Failure {
    provider: string;
    motivo: string | null;
    detalle: string | null;
}

/**
 * Por qué no se pudo conectar una cuenta (0.81.0): se queda en pantalla con lo que falta, quién lo arregla y el botón al
 * lugar donde se hace. Antes era un aviso que se iba en segundos. `onRetry` vuelve a abrir la página de la empresa.
 */
export function ConnectFailure({
    failure,
    name,
    onRetry,
    retrying = false,
    onDismiss,
    className,
    children,
}: {
    failure: Failure;
    name: string;
    onRetry?: (() => void) | undefined;
    retrying?: boolean;
    onDismiss: () => void;
    className?: string;
    children?: ReactNode;
}) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const { provider, motivo, detalle } = failure;
    const help = failureHelp(provider, motivo, detalle);
    const reason = returnReason(t, motivo, detalle, provider);
    const admin = me.user.is_platform_admin;
    const platform = help.who === 'platform';
    const title = t('connections.failure.title', { provider: name });
    // El mensaje se copia para mandarlo a quien lo puede arreglar: solo si no es la misma persona.
    const forward = help.who === 'company' || (platform && !admin);

    return (
        <Callout tone="danger" title={title} onDismiss={onDismiss} className={className ?? ''}>
            <p>{reason}</p>
            <p className="igr:mt-1.5 igr:font-medium igr:text-foreground">{t(`connections.failure.who.${platform && admin ? 'platformSelf' : help.who}`)}</p>
            {children}
            <div className="igr:mt-3 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                {onRetry && help.who === 'you' ? (
                    <Button type="button" size="sm" onClick={onRetry} loading={retrying}>
                        <LogIn aria-hidden />
                        {t('connections.actions.reconnect')}
                    </Button>
                ) : null}
                {platform && admin ? (
                    <Button asChild size="sm">
                        <Link to={`/w/${workspace.id}/plataforma?pestana=ajustes&seccion=${companyOf(provider)}`}>
                            <Settings2 aria-hidden />
                            {t('connections.failure.settings', { provider: name })}
                        </Link>
                    </Button>
                ) : null}
                {forward ? (
                    <CopyButton value={`${title}. ${reason}`} variant="outline" size="sm" label={t('connections.failure.copy')}>
                        {t('connections.failure.copy')}
                    </CopyButton>
                ) : null}
                <GuideHelpButton problem={help.problems} />
            </div>
            {platform && !admin ? null : (
                <div className="igr:mt-2">
                    <GuideLinks links={help.links} />
                </div>
            )}
        </Callout>
    );
}
