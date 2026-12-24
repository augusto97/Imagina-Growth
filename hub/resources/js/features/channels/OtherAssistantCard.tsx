import { Bot } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ChannelAccount, useOtherAssistantAlerts } from './api';
import { RecoverButton } from './OtherAssistant';

/**
 * Otro asistente en la tarjeta de un número de WhatsApp (0.87.0). Con todos sus chats en otro asistente es un aviso; cuando ya llegan
 * algunos, una nota tranquila. «No avisarme más» es para quien reparte los chats a propósito: apaga los avisos y el correo, y la
 * tarjeta lo sigue diciendo.
 */
export function OtherAssistantCard({ account }: { account: ChannelAccount }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const alerts = useOtherAssistantAlerts(workspace.id);
    const titleId = useId();
    const now = account.other_assistant ?? null;
    if (now === null || account.status === 'disconnected') return null;
    const all = now.level === 'all';
    const setQuiet = (quiet: boolean) =>
        alerts.mutate(
            { id: account.id, quiet },
            {
                onSuccess: () => toast.success(t(quiet ? 'otherAssistant.card.mutedToast' : 'otherAssistant.card.unmutedToast')),
                onError: (e) => toast.error(t('channels.toast.failed'), isApiError(e) ? e.message : undefined),
            },
        );
    return (
        <div role="status" aria-labelledby={titleId} className={cn('igr:space-y-2 igr:rounded-md igr:p-2.5 igr:text-caption', all ? 'igr:bg-warning-soft igr:text-warning' : 'igr:bg-muted igr:text-muted-foreground')}>
            <p id={titleId} className="igr:flex igr:items-start igr:gap-1.5 igr:text-support igr:font-medium igr:text-foreground">
                <Bot className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', all ? 'igr:text-warning-icon' : 'igr:text-muted-foreground')} aria-hidden />
                {t(`otherAssistant.card.${all ? 'all' : 'some'}`)}
            </p>
            <p className="igr:text-pretty">
                {t(`otherAssistant.card.${!all ? 'someHelp' : now.visible ? 'visible' : 'hidden'}`)} {t('otherAssistant.card.since', { when: formatDateTime(now.since, workspace.locale, workspace.timezone) })}
            </p>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                <RecoverButton />
                {canManage ? (
                    <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2">
                        {t(now.quiet ? 'otherAssistant.card.muted' : 'otherAssistant.card.muteHelp')}
                        <Button size="sm" variant="link" className="igr:h-auto igr:px-0 igr:text-caption" loading={alerts.isPending} onClick={() => setQuiet(!now.quiet)}>
                            {t(now.quiet ? 'otherAssistant.card.unmute' : 'otherAssistant.card.mute')}
                        </Button>
                    </span>
                ) : null}
            </div>
        </div>
    );
}
