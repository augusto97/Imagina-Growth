import { CircleAlert, X } from 'lucide-react';
import { useQueryClient } from '@tanstack/react-query';
import { type ComponentProps, startTransition, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { lazyDialog } from '../lazyDialog';
import { chatsChanged } from './api';
import type { SendDetail } from './SendDetail';
import { type BulkSend, endedWell, endText, markSeen, progressOf, readSeen, stripOf, useLastSend, useStopSend } from './sends';

const LazySendDetail = lazyDialog<ComponentProps<typeof SendDetail>>(() => import('./SendDetail').then((m) => m.SendDetail));

/**
 * La respuesta rápida que va saliendo a varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.3), al pie de la lista: donde se mandó. Mientras
 * sale, cuántos van y «Parar»; si algo no salió, a cuántos les llegó y «Ver» con los nombres, hasta que se vea o se quite. Si a todos les
 * salió, un aviso y ya. Al volver a la bandeja sigue ahí. `bandeja?envio=ibs_…` (el enlace de un aviso) abre ese envío.
 */
export function BulkSends({ onOpenChat }: { onOpenChat: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const send = useLastSend(workspace.id);
    const [seen, setSeen] = useState(() => readSeen(workspace.id));
    const [detail, setDetail] = useState<string | null>(null);
    const see = (id: string) => {
        markSeen(workspace.id, id);
        setSeen(id);
    };

    const [params, setParams] = useSearchParams();
    const linked = params.get('envio');
    useEffect(() => {
        if (linked === null) return;
        startTransition(() => setDetail(linked));
        const p = new URLSearchParams(params);
        p.delete('envio');
        setParams(p, { replace: true });
    }, [linked, params, setParams]);

    // Terminó uno que se estaba viendo salir: los chats quedaron distintos.
    const watched = useRef<string | null>(null);
    useEffect(() => {
        if (!send) return;
        if (send.finished_at === null) {
            watched.current = send.id;
            return;
        }
        if (watched.current !== send.id) return;
        watched.current = null;
        chatsChanged(qc, workspace.id);
        if (endedWell(send)) toast.success(endText(send, t).title);
    }, [send, qc, workspace.id, t]);

    const state = stripOf(send, seen);
    return (
        <>
            {send && state === 'missed' ? (
                <Missed
                    send={send}
                    onSee={() => setDetail(send.id)}
                    onDismiss={() => see(send.id)}
                />
            ) : send && state !== null ? (
                <Going send={send} stopping={state === 'stopping'} />
            ) : null}
            <LazySendDetail
                open={detail !== null}
                id={detail}
                onClose={() => {
                    if (detail !== null && detail === send?.id && send.finished_at !== null) see(detail);
                    setDetail(null);
                }}
                onOpenChat={onOpenChat}
            />
        </>
    );
}

const STRIP = 'igr:shrink-0 igr:border-t igr:bg-card igr:py-1.5 igr:pr-1.5 igr:pl-3 igr:text-support';

function Going({ send, stopping }: { send: BulkSend; stopping: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const stop = useStopSend(workspace.id);
    const { done, to } = progressOf(send);
    return (
        <div role="region" aria-label={t('inboxBulk.send.label')} className={STRIP}>
            <div className="igr:flex igr:min-h-9 igr:items-center igr:gap-2">
                <p className="igr:min-w-0 igr:flex-1 igr:truncate igr:font-medium">{stopping ? t('inboxBulk.send.stopping') : t('inboxBulk.send.running', { title: send.title })}</p>
                {stopping ? null : (
                    <Button size="sm" variant="ghost" className="igr:shrink-0" loading={stop.isPending} onClick={() => stop.mutate(send.id, { onError: (e) => toast.error(errorMessage(e, t)) })}>
                        {t('inboxBulk.send.stop')}
                    </Button>
                )}
            </div>
            <div className="igr:flex igr:items-center igr:gap-2 igr:pr-1.5 igr:pb-1.5">
                <Progress value={to === 0 ? 0 : done / to} label={t('inboxBulk.send.running', { title: send.title })} className="igr:flex-1" />
                <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('inboxBulk.send.progress', { done, to })}</span>
            </div>
        </div>
    );
}

function Missed({ send, onSee, onDismiss }: { send: BulkSend; onSee: () => void; onDismiss: () => void }) {
    const { t } = useTranslation();
    return (
        <div role="region" aria-label={t('inboxBulk.send.label')} className={STRIP}>
            <div className="igr:flex igr:min-h-9 igr:items-center igr:gap-1">
                <CircleAlert className="igr:mr-1 igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                <p role="status" className="igr:min-w-0 igr:flex-1 igr:py-1">
                    {endText(send, t).title}
                </p>
                <Button size="sm" variant="ghost" className="igr:shrink-0 igr:px-2 igr:text-primary igr:hover:text-primary" onClick={onSee}>
                    {t('inboxBulk.send.see')}
                </Button>
                <Button size="icon" variant="ghost" className="igr:size-8 igr:shrink-0 igr:text-muted-foreground" aria-label={t('inboxBulk.send.dismiss')} title={t('inboxBulk.send.dismiss')} onClick={onDismiss}>
                    <X aria-hidden />
                </Button>
            </div>
        </div>
    );
}
