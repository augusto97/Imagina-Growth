import { PhoneIncoming, VolumeX } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { usePrivateChannel } from '@/lib/realtime';
import { useChatPrefs } from '../prefs';
import { callKeys, useCalls } from './api';
import { showCallNotice } from './callNotice';
import { callsChannel, incoming } from './calls';
import { startRingtone } from './ring';

/**
 * Una llamada que suena con la persona «Disponible» en otra pantalla de la app (0.78.0): el timbre y una tarjeta que la lleva
 * a la Bandeja, donde `CallsHost` la contesta. Dentro de la Bandeja no se monta.
 */
export default function CallsElsewhere() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const ws = workspace.id;
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const desktop = useChatPrefs((s) => s.desktop);
    const calls = useCalls(ws, true);
    const [silenced, setSilenced] = useState<string | null>(null);
    const refresh = useCallback(() => void queryClient.invalidateQueries({ queryKey: callKeys.list(ws) }), [queryClient, ws]);
    const channel = callsChannel(ws, me.user.id);
    usePrivateChannel(channel, 'call.ringing', refresh);
    usePrivateChannel(channel, 'call.stopped', refresh);
    usePrivateChannel(channel, 'call.ended', refresh);

    const call = incoming(calls.data?.data ?? [])[0] ?? null;
    const id = call?.id ?? null;
    const name = call?.contact.name ?? '';
    const url = `/w/${ws}/bandeja${call?.conversation_id ? `/${call.conversation_id}` : ''}`;
    useEffect(() => (id === null || silenced === id ? undefined : startRingtone()), [id, silenced]);
    useEffect(() => {
        if (id === null || !desktop || typeof Notification === 'undefined' || Notification.permission !== 'granted') return undefined;
        if (document.visibilityState === 'visible' && document.hasFocus()) return undefined;
        return showCallNotice(t('inbox.calls.notifyTitle', { name }), { body: t('inbox.calls.notifyBody'), tag: `igr-call-${id}`, url });
        // Solo cuando cambia la llamada que suena.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [id]);

    if (call === null) return null;
    return (
        <div
            role="alertdialog"
            aria-labelledby={`igr-call-${call.id}`}
            className="igr:fixed igr:inset-x-3 igr:top-[calc(0.75rem+env(safe-area-inset-top))] igr:z-[60] igr:flex igr:items-center igr:gap-3 igr:rounded-2xl igr:border igr:border-success-line igr:bg-popover igr:p-3.5 igr:shadow-xl igr:ring-1 igr:ring-black/5 igr-enter igr:sm:left-auto igr:sm:w-[24rem]"
        >
            <PhoneIncoming className="igr:size-5 igr:shrink-0 igr:text-success-icon igr:motion-safe:animate-pulse" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p id={`igr-call-${call.id}`} className="igr:truncate igr:text-support igr:font-semibold">
                    {name}
                </p>
                <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.calls.incoming')}</p>
            </div>
            <Button size="icon" variant="ghost" onClick={() => setSilenced(call.id)} disabled={silenced === call.id} aria-label={t('inbox.calls.silence')} title={t('inbox.calls.silence')}>
                <VolumeX aria-hidden />
            </Button>
            <Button size="sm" onClick={() => void navigate(url)}>
                {t('inbox.calls.goAnswer')}
            </Button>
        </div>
    );
}
