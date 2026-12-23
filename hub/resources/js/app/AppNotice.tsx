import { useQuery } from '@tanstack/react-query';
import { RefreshCw, WifiOff, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { meQuery } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { checkConnection } from '@/lib/connection';
import { loadNewVersion } from '@/lib/deployRecovery';
import { useStatus } from '@/stores/status';

/** La versión con la que se abrió esta pestaña: la del HTML o, si se abrió sin sesión, la primera que dijo el servidor. */
let opened: string | null = null;

/** Se publicó otra versión con esta pestaña abierta. Lo dice `/api/me`, que se vuelve a pedir al regresar a la pestaña. */
function useNewVersion(): string | null {
    const { data: me } = useQuery({ ...meQuery, enabled: false });
    const now = me?.version ?? null;
    opened ??= window.igrRuntime?.version ?? now;
    return now !== null && opened !== null && now !== opened ? now : null;
}

/**
 * Los avisos de la app misma (0.84.0), arriba y sin tapar lo que se está haciendo: «Sin conexión» mientras dure, y «Hay una
 * versión nueva» para actualizar cuando le quede bien a la persona, en vez de recargarle la página mientras escribe.
 */
export function AppNotice() {
    const { t } = useTranslation();
    const { offline, outdated } = useStatus();
    const version = useNewVersion();
    const [later, setLater] = useState<string | null>(null);
    const [trying, setTrying] = useState(false);
    // Aunque la persona haya dicho «después», si ya falta algo de la versión anterior se vuelve a decir.
    const update = outdated || (version !== null && version !== later);

    if (offline) {
        return (
            <Pill icon={<WifiOff className="igr:text-warning-icon" aria-hidden />} text={t('errors.offline.notice')}>
                <Button
                    size="sm"
                    variant="outline"
                    className="igr:rounded-full igr:max-lg:h-10"
                    loading={trying}
                    onClick={() => {
                        setTrying(true);
                        void checkConnection().finally(() => setTrying(false));
                    }}
                >
                    {t('common.retry')}
                </Button>
            </Pill>
        );
    }
    if (!update) return null;
    return (
        <Pill icon={<RefreshCw className="igr:text-primary" aria-hidden />} text={t('errors.update.notice')}>
            <Button size="sm" variant="soft" className="igr:rounded-full igr:max-lg:h-10" onClick={loadNewVersion}>
                {t('errors.update.now')}
            </Button>
            <Button
                size="icon"
                variant="ghost"
                className="igr:size-8 igr:rounded-full igr:max-lg:size-10"
                aria-label={t('errors.update.later')}
                onClick={() => {
                    setLater(version);
                    useStatus.setState({ outdated: false });
                }}
            >
                <X aria-hidden />
            </Button>
        </Pill>
    );
}

function Pill({ icon, text, children }: { icon: ReactNode; text: string; children: ReactNode }) {
    return (
        <div className="igr:pointer-events-none igr:fixed igr:inset-x-0 igr:top-[calc(env(safe-area-inset-top)+var(--igr-top-bar,0px)+0.75rem)] igr:z-[60] igr:flex igr:justify-center igr:px-4 igr:max-lg:top-[calc(env(safe-area-inset-top)+var(--igr-top-bar,0px)+3.75rem)]">
            <div
                role="status"
                className="igr-enter igr:pointer-events-auto igr:flex igr:max-w-full igr:items-center igr:gap-2 igr:rounded-full igr:border igr:bg-popover igr:py-1 igr:pr-1.5 igr:pl-3.5 igr:text-support igr:text-popover-foreground igr:shadow-lg igr:[&>svg]:size-4 igr:[&>svg]:shrink-0"
            >
                {icon}
                <p className="igr:min-w-0 igr:font-medium">{text}</p>
                {children}
            </div>
        </div>
    );
}
