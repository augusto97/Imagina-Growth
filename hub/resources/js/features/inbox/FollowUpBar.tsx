import { Repeat } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { followUpLine, useNextFollowUp, useSetFollowUp } from './followUp';
import type { ConversationDetail } from './types';

/**
 * El seguimiento automático sobre el editor (0.73.0): «Seguimiento 1 de 3: mañana a las 9:00», con «No hacer
 * seguimiento». Si tocaba y no hay por dónde, dice por qué; si se detuvo, «Retomar».
 */
export function FollowUpBar({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useNextFollowUp(workspace.id, c);
    const save = useSetFollowUp(workspace.id, c.id);
    const next = query.data;
    if (!next) return null;
    const line = followUpLine(next, c.channel);
    const text = t(line.key, {
        ...line.values,
        when: line.when ? formatDateTime(line.when, workspace.locale, workspace.timezone) : '',
        channel: line.channel ? t(`inbox.channel.${line.channel}`, { defaultValue: line.channel }) : '',
        reason: line.reason ? t(line.reason) : '',
    });
    const stop = next.state !== 'stopped';

    return (
        <div className="igr:flex igr:items-center igr:gap-2 igr:border-t igr:bg-muted/30 igr:px-3 igr:py-1 igr:text-support igr:md:px-4" aria-label={t('inbox.followUp.barLabel')} role="group">
            <Repeat className={cn('igr:size-3.5 igr:shrink-0', next.state === 'next' ? 'igr:text-ai-icon' : 'igr:text-muted-foreground')} aria-hidden />
            <span className="igr:min-w-0 igr:flex-1">
                <span className={next.state === 'next' ? 'igr:font-medium' : 'igr:text-muted-foreground'}>{text}</span>
                {next.paid ? <span className="igr:text-muted-foreground"> · {t('inbox.followUp.paid')}</span> : null}
            </span>
            <Button
                size="sm"
                variant="ghost"
                className="igr:h-7 igr:shrink-0 igr:px-2 igr:pointer-coarse:h-10"
                disabled={save.isPending}
                onClick={() =>
                    save.mutate(!stop, {
                        onSuccess: () => toast.success(t(stop ? 'inbox.followUp.stoppedToast' : 'inbox.followUp.resumedToast')),
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            >
                {t(stop ? 'inbox.followUp.stop' : 'inbox.followUp.resume')}
            </Button>
        </div>
    );
}
