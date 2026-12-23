import { CircleAlert, Phone, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import type { ChannelAccount } from '@/features/channels/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type Connection, useWabaPhones, useWhatsAppSignupApi, type WabaPhone } from './api';
import { canAdd, otherAppNames, phoneLabel, phoneTone, warnsDoubleReply } from './wabaPhones';

const BADGE = { success: 'success', warning: 'warning', neutral: 'secondary', danger: 'destructive' } as const;

/**
 * «Agregar otro número» (0.69.0): todos los números de la cuenta de WhatsApp conectada, también los que la ventana de
 * Meta no muestra, con lo que se puede hacer con cada uno y «Conectar» para los que se pueden agregar. También se abre
 * al volver de la ventana de Meta cuando el hub no conectó un número solo (0.69.2); ahí `onAdded` recibe el número
 * conectado.
 */
export function WabaPhonesDialog({
    connection,
    onClose,
    onAdded,
}: {
    connection: Connection | null;
    onClose: () => void;
    onAdded?: (account: ChannelAccount) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phones = useWabaPhones(workspace.id, connection?.id ?? null);
    const attach = useWhatsAppSignupApi(workspace.id).chooseNumber;
    const [busy, setBusy] = useState<string | null>(null);
    const others = otherAppNames(phones.data);

    const add = (phone: WabaPhone) => {
        if (!connection) return;
        setBusy(phone.id);
        attach.mutate(
            { id: connection.id, phone_number_id: phone.id },
            {
                onSuccess: (r) => {
                    void phones.refetch();
                    if (r.data.status !== 'active') toast.error(t('connections.toast.retryError'), r.data.last_error ?? undefined);
                    else if (onAdded) onAdded(r.data);
                    else toast.success(t('connections.toast.whatsapp', { number: r.data.identity ?? r.data.display_name }));
                },
                onError: (e) => toast.error(t('connections.wabaPhones.addError'), isApiError(e) ? e.message : undefined),
                onSettled: () => setBusy(null),
            },
        );
    };

    return (
        <Dialog open={connection !== null} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('connections.wabaPhones.title')}</DialogTitle>
                    <DialogDescription>{t('connections.wabaPhones.description', { id: connection?.whatsapp?.waba_id ?? '' })}</DialogDescription>
                </DialogHeader>
                {phones.isPending ? (
                    <div className="igr:space-y-2" aria-busy="true">
                        <Skeleton className="igr:h-14" />
                        <Skeleton className="igr:h-14" />
                    </div>
                ) : blockedByError(phones) ? (
                    <p role="alert" className="igr:flex igr:items-start igr:gap-1.5 igr:rounded-md igr:bg-destructive-soft igr:p-2 igr:text-caption igr:text-destructive">
                        <CircleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden="true" />
                        {isApiError(phones.error) && phones.error.message !== '' ? phones.error.message : t('connections.wabaPhones.loadError')}
                    </p>
                ) : phones.data.data.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('connections.wabaPhones.empty')}</p>
                ) : (
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {phones.data.data.map((phone) => (
                            <li key={phone.id} className="igr:flex igr:items-start igr:gap-3 igr:p-3">
                                <Phone className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden="true" />
                                <div className="igr:min-w-0 igr:flex-1 igr:space-y-1">
                                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                        <span className="igr:text-support igr:font-medium igr:tabular-nums">{phoneLabel(phone)}</span>
                                        <Badge variant={BADGE[phoneTone(phone)]}>{t(`connections.wabaPhones.state.${phone.state}`)}</Badge>
                                    </div>
                                    {phone.verified_name ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{phone.verified_name}</p> : null}
                                    <p className="igr:text-caption igr:text-muted-foreground">
                                        {phone.state === 'connected' && (phone.account_status === 'paused' || phone.account_status === 'reconnecting')
                                            ? t(`channels.statusHelp.${phone.account_status}`)
                                            : phone.state === 'connected' && phone.account_status !== 'active'
                                              ? t('connections.wabaPhones.help.connectedError')
                                              : t(`connections.wabaPhones.help.${phone.state}`)}
                                    </p>
                                </div>
                                {canAdd(phone) ? (
                                    <Button size="sm" variant="outline" loading={busy === phone.id} disabled={busy !== null && busy !== phone.id} onClick={() => add(phone)}>
                                        <Plus aria-hidden />
                                        {t('connections.wabaPhones.add')}
                                    </Button>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}
                {warnsDoubleReply(phones.data) ? (
                    <Callout tone="warning" title={t('connections.wabaPhones.otherAppsTitle')}>
                        {t('connections.wabaPhones.otherApps', { apps: others.join(', ') })}
                    </Callout>
                ) : null}
                <p className="igr:text-caption igr:text-muted-foreground">{t('connections.wabaPhones.otherAccount')}</p>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
