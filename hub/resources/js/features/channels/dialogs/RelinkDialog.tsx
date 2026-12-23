import { CheckCircle2, ExternalLink, Loader2 } from 'lucide-react';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { type ChannelAccount, useRelink, useStartRelink } from '../api';

/**
 * Volver a vincular el celular de un número de Imagina Whats (0.77.0): con el QR o, si estás en ese mismo celular, con un código de
 * ocho letras. Pregunta cada tres segundos y se cierra solo cuando queda conectado. Si la clave no tiene el permiso, dice
 * qué hacer en Imagina Whats.
 */
export default function RelinkDialog({ account, onClose }: { account: Pick<ChannelAccount, 'id' | 'display_name' | 'identity'>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const start = useStartRelink(workspace.id);
    const [method, setMethod] = useState<'qr' | 'code' | null>(null);
    const started = start.data?.data ?? null;
    const relink = useRelink(workspace.id, account.id, method !== null && started?.state === 'waiting');
    const live = relink.data?.data ?? null;
    const connected = live?.state === 'connected';
    const waiting = live?.state === 'waiting' ? live : null;
    const error = start.error ?? relink.error;

    // Quedó conectado: la tarjeta, el aviso de arriba y la bandeja se ponen al día.
    useEffect(() => {
        if (connected) void qc.invalidateQueries({ queryKey: ['ws', workspace.id] });
    }, [connected, qc, workspace.id]);

    const begin = (next: 'qr' | 'code') => {
        setMethod(next);
        qc.removeQueries({ queryKey: ['channels', workspace.id, 'relink', account.id] });
        start.mutate({ id: account.id, method: next }, { onError: () => setMethod(null) });
    };

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('channels.relink.title', { name: account.identity ?? account.display_name })}</DialogTitle>
                    <DialogDescription>{t('channels.relink.description')}</DialogDescription>
                </DialogHeader>
                {connected ? (
                    <p role="status" className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                        <CheckCircle2 className="igr:size-5 igr:shrink-0 igr:text-success-icon" aria-hidden />
                        {t('channels.relink.done')}
                    </p>
                ) : started?.state === 'no_permission' ? (
                    <Callout
                        tone="warning"
                        title={t('channels.relink.noPermissionTitle')}
                        action={
                            <Button asChild size="sm" variant="outline">
                                <a href={started.url} target="_blank" rel="noreferrer">
                                    <ExternalLink aria-hidden />
                                    {t('channels.imaginaWhats.open')}
                                </a>
                            </Button>
                        }
                    >
                        {t('channels.relink.noPermission')}
                    </Callout>
                ) : method === null ? (
                    <div className="igr:grid igr:gap-2">
                        <Button onClick={() => begin('qr')}>{t('channels.relink.withQr')}</Button>
                        {account.identity ? (
                            <Button variant="outline" onClick={() => begin('code')}>
                                {t('channels.relink.withCode')}
                            </Button>
                        ) : null}
                        <p className="igr:text-caption igr:text-muted-foreground">{t('channels.relink.choose')}</p>
                    </div>
                ) : (
                    <div className="igr:space-y-3" aria-live="polite">
                        <ol className="igr:list-decimal igr:space-y-1 igr:pl-5 igr:text-support igr:text-muted-foreground">
                            <li>{t('channels.relink.step1')}</li>
                            <li>{t('channels.relink.step2')}</li>
                            <li>{t(method === 'qr' ? 'channels.relink.step3Qr' : 'channels.relink.step3Code')}</li>
                        </ol>
                        {method === 'qr' && waiting?.qr ? (
                            <img src={waiting.qr} alt={t('channels.relink.qrAlt')} className="igr:mx-auto igr:size-60 igr:rounded-lg igr:border igr:bg-white igr:p-2" />
                        ) : method === 'code' && waiting?.code ? (
                            <p className="igr:text-center igr:font-mono igr:text-2xl igr:font-semibold igr:tracking-widest">{waiting.code}</p>
                        ) : waiting?.failed ? null : (
                            <p className="igr:flex igr:items-center igr:justify-center igr:gap-2 igr:py-8 igr:text-support igr:text-muted-foreground">
                                <Loader2 className="igr:size-4 igr:animate-spin" aria-hidden />
                                {t('channels.relink.loading')}
                            </p>
                        )}
                        {waiting?.failed ? <p className="igr:text-support igr:text-destructive">{t('channels.relink.failed')}</p> : null}
                        <Button size="sm" variant="ghost" onClick={() => begin(method)} loading={start.isPending}>
                            {t(method === 'qr' ? 'channels.relink.newQr' : 'channels.relink.newCode')}
                        </Button>
                    </div>
                )}
                <FieldError message={error ? (isApiError(error) ? error.message : t('errors.title')) : undefined} />
                <DialogFooter>
                    <Button variant={connected ? 'default' : 'outline'} onClick={onClose}>
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
