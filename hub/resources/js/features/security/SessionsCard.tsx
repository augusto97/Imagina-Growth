import { LogOut, Monitor, Smartphone, Tablet } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useNow } from '@/hooks/useNow';
import { formatDateTime, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { deviceName, othersOf, sortSessions, useCloseOtherSessions, useCloseSession, useSessions, type UserSessionRow } from './sessions';

/** Cuántas se ven sin tocar «Ver las 6 sesiones»: la de este equipo y las dos últimas. */
const SHOWN = 3;

/**
 * «Sesiones abiertas» de Seguridad (0.34.0, A14, modulos.md M01): dónde está abierta la cuenta, con cerrar una o todas
 * las demás. Las dos piden confirmación; la de este equipo no se cierra aquí (para eso está «Cerrar sesión»).
 */
export function SessionsCard() {
    const { t, i18n } = useTranslation();
    const now = useNow();
    const sessions = useSessions();
    const closeOne = useCloseSession();
    const closeOthers = useCloseOtherSessions();
    const [closing, setClosing] = useState<UserSessionRow | 'others' | null>(null);
    const [all, setAll] = useState(false);
    const rows = sortSessions(sessions.data?.sessions ?? []);
    const others = othersOf(rows);

    const confirm = async () => {
        try {
            if (closing === 'others') {
                const res = await closeOthers.mutateAsync();
                toast.success(t('security.sessions.closedOthers', { count: res.closed }));
                // 0.67.0 (A19): también se desconectan las aplicaciones conectadas a la cuenta (Claude y otras por OAuth).
                if ((res.apps ?? 0) > 0) {
                    toast.success(t('security.sessions.appsDisconnected', { count: res.apps }));
                }
            } else if (closing !== null) {
                await closeOne.mutateAsync(closing.id);
                toast.success(t('security.sessions.closedOne'));
            }
            setClosing(null);
        } catch {
            toast.error(t('errors.generic'));
        }
    };

    // Las de siempre son pocas: con muchas, las últimas y el resto detrás de «Ver las 6 sesiones» (0.84.0).
    const shown = all || rows.length <= SHOWN + 1 ? rows : rows.slice(0, SHOWN);

    return (
        <Card className="igr:mt-4 igr:overflow-hidden">
            <CardHeading
                title={t('security.sessions.title')}
                description={t('security.sessions.description')}
                action={
                    others.length > 1 ? (
                        <Button variant="outline" size="sm" onClick={() => setClosing('others')}>
                            {t('security.sessions.closeOthers')}
                        </Button>
                    ) : null
                }
            />
            {sessions.isPending ? (
                <div className="igr:border-t igr:p-4 igr:sm:p-5">
                    <Skeleton className="igr:h-16 igr:w-full" />
                </div>
            ) : blockedByError(sessions) ? (
                <p className="igr:border-t igr:px-4 igr:py-4 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('errors.generic')}</p>
            ) : (
                <ul className={CARD_ROWS}>
                    {shown.map((s) => (
                        <li key={s.id} className={CARD_ROW}>
                            <DeviceIcon type={s.device_type} />
                            <div className="igr:min-w-0 igr:flex-1 igr:text-support">
                                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:font-medium">
                                    {deviceName(t, s)}
                                    {s.current ? (
                                        <span className="igr:inline-flex igr:items-center igr:gap-2 igr:font-normal igr:text-muted-foreground">
                                            <StatusDot tone="success" />
                                            <span>{t('security.sessions.thisDevice')}</span>
                                        </span>
                                    ) : null}
                                </p>
                                <p className="igr:text-muted-foreground">
                                    {s.current ? '' : `${t('security.sessions.lastSeen', { when: formatRelative(s.last_seen_at, i18n.language, now) })} · `}
                                    {t('security.sessions.since', { when: formatDateTime(s.created_at, i18n.language) })}
                                    {s.ip_hint ? ` · ${t('security.sessions.ip', { ip: s.ip_hint })}` : ''}
                                </p>
                            </div>
                            {s.current ? null : (
                                <Button variant="ghost" size="sm" onClick={() => setClosing(s)} aria-label={t('security.sessions.closeOneLabel', { device: deviceName(t, s) })}>
                                    <LogOut />
                                    {t('security.sessions.closeOne')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-1 igr:border-t igr:px-4 igr:py-3 igr:sm:px-5">
                <p className="igr:text-caption igr:text-muted-foreground">{t('security.sessions.hint')}</p>
                {shown.length < rows.length ? (
                    <Button variant="ghost" size="sm" onClick={() => setAll(true)}>
                        {t('security.sessions.seeAll', { count: rows.length })}
                    </Button>
                ) : null}
            </div>
            <ConfirmDialog
                open={closing !== null}
                onOpenChange={(open) => (open ? null : setClosing(null))}
                tone="danger"
                loading={closeOne.isPending || closeOthers.isPending}
                title={closing === 'others' ? t('security.sessions.confirmOthersTitle', { count: others.length }) : t('security.sessions.confirmOneTitle')}
                description={
                    closing === 'others'
                        ? t('security.sessions.confirmOthersBody')
                        : closing !== null
                          ? t('security.sessions.confirmOneBody', { device: deviceName(t, closing) })
                          : undefined
                }
                confirmLabel={closing === 'others' ? t('security.sessions.closeOthers') : t('security.sessions.closeOne')}
                onConfirm={() => void confirm()}
            />
        </Card>
    );
}

function DeviceIcon({ type }: { type: UserSessionRow['device_type'] }) {
    const Icon = type === 'mobile' ? Smartphone : type === 'tablet' ? Tablet : Monitor;
    return <Icon className="igr:size-5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />;
}
