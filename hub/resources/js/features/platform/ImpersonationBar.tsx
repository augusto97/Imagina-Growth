import { useEffect, type CSSProperties, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { LogOut, UserRoundCheck } from 'lucide-react';
import type { Impersonation } from '@/api/types';
import { Button } from '@/components/ui/button';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { clockTime, impersonationEndsAt, takeEndedFlag, useLeaveImpersonation } from './impersonation';

/*
 * La franja de arriba mientras quien administra la plataforma está dentro de la cuenta de otra persona (0.68.0): a quién
 * ve, hasta cuándo y «Volver a mi cuenta». Mide siempre lo mismo (`BAR_HEIGHT`): el armazón del panel le resta ese alto a
 * la pantalla con la variable `--igr-top-bar`, así nada queda debajo.
 */

export const BAR_HEIGHT = '2.75rem';

/** La franja y, debajo, la app tal como la ve la persona. */
export function ImpersonationFrame({ impersonation, children }: { impersonation: Impersonation; children: ReactNode }) {
    return (
        <div style={{ '--igr-top-bar': BAR_HEIGHT } as CSSProperties}>
            <ImpersonationBar impersonation={impersonation} />
            {children}
        </div>
    );
}

export function ImpersonationBar({ impersonation }: { impersonation: Impersonation }) {
    const { t, i18n } = useTranslation();
    const leave = useLeaveImpersonation();
    const ends = impersonationEndsAt(impersonation);
    const twoFactor = impersonation.needs_two_factor ? ` ${t('workspace.impersonation.twoFactor', { name: impersonation.user })}` : '';
    return (
        <div
            role="status"
            style={{ height: BAR_HEIGHT }}
            className="igr:sticky igr:top-0 igr:z-40 igr:flex igr:items-center igr:gap-3 igr:border-b igr:border-warning-line igr:bg-warning-soft igr:px-3 igr:text-body igr:backdrop-blur igr:md:px-4"
        >
            <UserRoundCheck aria-hidden className="igr:size-4 igr:shrink-0 igr:text-warning-icon" />
            <p className="igr:min-w-0 igr:flex-1 igr:truncate" title={`${t('workspace.impersonation.hint', { name: impersonation.user })}${twoFactor}`}>
                <span className="igr:font-semibold">{t('workspace.impersonation.title', { name: impersonation.user })}</span>
                <span className="igr:hidden igr:text-muted-foreground igr:md:inline"> · {t('workspace.impersonation.hint', { name: impersonation.user })}</span>
                {ends && (
                    <span className="igr:hidden igr:text-muted-foreground igr:xl:inline">
                        {' '}
                        · {t('workspace.impersonation.until', { time: clockTime(ends, i18n.language) })}
                    </span>
                )}
            </p>
            {impersonation.needs_two_factor && (
                <span className="igr:hidden igr:shrink-0 igr:rounded-full igr:bg-warning-soft igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-warning igr:lg:inline" title={twoFactor.trim()}>
                    {t('workspace.impersonation.noTwoFactor')}
                </span>
            )}
            <Button
                size="sm"
                variant="outline"
                className="igr:shrink-0 igr:bg-background"
                loading={leave.isPending}
                onClick={() => leave.mutate(undefined, { onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined) })}
            >
                <LogOut aria-hidden />
                <span className="igr:hidden igr:sm:inline">{t('workspace.impersonation.leave')}</span>
                <span className="igr:sm:hidden">{t('workspace.impersonation.leaveShort')}</span>
            </Button>
        </div>
    );
}

/** Después de recargar porque la entrada venció: un aviso, una sola vez. */
export function useImpersonationEndedNotice() {
    const { t } = useTranslation();
    useEffect(() => {
        if (takeEndedFlag()) {
            toast.info(t('workspace.impersonation.ended'), t('workspace.impersonation.endedHint'));
        }
    }, [t]);
}
