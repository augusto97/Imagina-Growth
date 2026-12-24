import { UserRoundX, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { dismissNotice, noticeDismissed } from './inboxLayout';
import { useImAvailable, useSetMyStatus } from './myStatus';

/**
 * «Nadie está disponible y 3 chats esperan sin asignar · Ponerme disponible» (0.84.0): con el reparto prendido, si nadie
 * enciende «Disponible» lo que llega se queda sin dueño y no se notaba. Lo cuenta el hub (`counts.nobody`), solo para quien
 * puede atender y si atiende más de una persona. La X lo esconde en esta sesión.
 */
export function NobodyAvailable({ count, className }: { count: number; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const available = useImAvailable(workspace.id);
    const change = useSetMyStatus(workspace.id);
    const key = `igr:inbox:nobody:${workspace.id}`;
    const [hidden, setHidden] = useState(() => noticeDismissed(key));
    if (count === 0 || available || hidden) return null;
    return (
        <div role="status" className={cn('igr:flex igr:min-h-9 igr:shrink-0 igr:items-center igr:gap-2 igr:border-b igr:bg-muted/60 igr:py-1 igr:pr-1.5 igr:pl-3 igr:text-caption igr:md:pl-4', className)}>
            <UserRoundX className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <span className="igr:min-w-0 igr:flex-1 igr:text-foreground">{t('inbox.nobody.text', { count })}</span>
            <Button
                size="sm"
                variant="ghost"
                className="igr:h-7 igr:shrink-0 igr:px-2 igr:text-caption igr:font-medium igr:text-primary"
                title={t('inboxNow.mine.available')}
                loading={change.isPending}
                onClick={() => change.mutate({ status: 'available' }, { onSuccess: () => toast.success(t('inbox.nobody.done')) })}
            >
                {t('inbox.nobody.enable')}
            </Button>
            <Button
                size="icon"
                variant="ghost"
                className="igr:size-7 igr:shrink-0 igr:text-muted-foreground"
                onClick={() => {
                    dismissNotice(key);
                    setHidden(true);
                }}
                aria-label={t('inbox.accounts.dismiss')}
                title={t('inbox.accounts.dismiss')}
            >
                <X aria-hidden />
            </Button>
        </div>
    );
}
