import { LogOut, Monitor, Smartphone, Tablet } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { IconTile } from '@/components/ui/icon-tile';
import { Skeleton } from '@/components/ui/skeleton';
import { formatDateTime, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { deviceName, othersOf, sortSessions, useCloseOtherSessions, useCloseSession, useSessions, type UserSessionRow } from './sessions';

/**
 * «Sesiones abiertas» de Seguridad (0.34.0, A14, modulos.md M01): dónde está abierta la cuenta, con cerrar una o todas
 * las demás. Las dos piden confirmación; la de este equipo no se cierra aquí (para eso está «Cerrar sesión»).
 */
export function SessionsCard() {
    const { t, i18n } = useTranslation();
    const sessions = useSessions();
    const closeOne = useCloseSession();
    const closeOthers = useCloseOtherSessions();
    const [closing, setClosing] = useState<UserSessionRow | 'others' | null>(null);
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

    return (
        <Card className="igr:mt-4">
            <CardHeader>
                <div className="igr:flex igr:items-start igr:gap-3">
                    <IconTile icon={Monitor} tone="slate" size="sm" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <CardTitle className="igr:text-base">{t('security.sessions.title')}</CardTitle>
                        <CardDescription className="igr:mt-1">{t('security.sessions.description')}</CardDescription>
                    </div>
                </div>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {sessions.isPending ? (
                    <Skeleton className="igr:h-16 igr:w-full" />
                ) : sessions.isError ? (
                    <p className="igr:text-[13px] igr:text-muted-foreground">{t('errors.generic')}</p>
                ) : (
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {rows.map((s) => (
                            <li key={s.id} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                                <DeviceIcon type={s.device_type} />
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-[13px] igr:font-medium">
                                        {deviceName(t, s)}
                                        {s.current ? <Badge variant="success">{t('security.sessions.thisDevice')}</Badge> : null}
                                    </p>
                                    <p className="igr:text-xs igr:text-muted-foreground">
                                        {s.current
                                            ? t('security.sessions.activeNow')
                                            : t('security.sessions.lastSeen', { when: formatRelative(s.last_seen_at, i18n.language) })}
                                        {' · '}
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
                {others.length > 1 ? (
                    <Button variant="outline" onClick={() => setClosing('others')}>
                        {t('security.sessions.closeOthers')}
                    </Button>
                ) : null}
                <p className="igr:text-xs igr:text-muted-foreground">{t('security.sessions.hint')}</p>
            </CardContent>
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
