import { CheckCheck, Hand, Loader2, MessagesSquare } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/cn';
import type { ListFilters } from './api';
import { centerState } from './calm';
import type { ConversationList, InboxView } from './types';

/**
 * El panel del chat sin conversación elegida (C8, 0.27.0): en lugar de una columna vacía, «N esperan a una persona ·
 * Atender el siguiente» (abre el que lleva más esperando) y, si nadie espera, qué hacer; sin ningún chat todavía, cómo
 * llegan los mensajes. Con `?contacto=`, mientras se abre ese chat.
 */
export function CalmCenter({
    list,
    filters,
    opening,
    onOpen,
    onView,
}: {
    list: ConversationList | undefined;
    filters: ListFilters;
    opening: boolean;
    onOpen: (id: string) => void;
    /** Cambia la vista de la lista (con las abiertas). */
    onView: (view: InboxView) => void;
}) {
    const { t } = useTranslation();
    const state = centerState(list, filters, opening);
    if (state.kind === 'opening' || state.kind === 'loading') {
        return (
            <div className="igr:flex igr:flex-1 igr:items-center igr:justify-center igr:gap-2 igr:bg-muted/20 igr:p-8 igr:text-support igr:text-muted-foreground" role="status">
                {state.kind === 'opening' ? (
                    <>
                        <Loader2 className="igr:size-4 igr:animate-spin" aria-hidden />
                        {t('inbox.newChat.opening')}
                    </>
                ) : null}
            </div>
        );
    }
    const waiting = state.kind === 'waiting';
    const Icon = waiting ? Hand : state.kind === 'empty' ? MessagesSquare : CheckCheck;
    return (
        <div className="igr:flex igr:flex-1 igr:flex-col igr:items-center igr:justify-center igr:gap-2 igr:bg-muted/20 igr:p-8 igr:text-center">
            <span
                className={cn(
                    'igr:mb-1 igr:flex igr:size-12 igr:items-center igr:justify-center igr:rounded-2xl',
                    waiting ? 'igr:bg-warning/12 igr:text-warning' : 'igr:bg-brand-soft igr:text-brand-soft-foreground',
                )}
            >
                <Icon className="igr:size-6" aria-hidden />
            </span>
            {state.kind === 'waiting' ? (
                <>
                    <p className="igr:text-body igr:font-medium igr:text-foreground">{t('inbox.calm.waitingTitle', { count: state.count })}</p>
                    <p className="igr:max-w-sm igr:text-support igr:text-muted-foreground">{t('inbox.calm.waitingHelp')}</p>
                    <div className="igr:mt-2 igr:flex igr:flex-wrap igr:justify-center igr:gap-2">
                        {state.next ? (
                            <Button size="sm" onClick={() => state.next && onOpen(state.next)}>
                                {t('inbox.calm.next')}
                            </Button>
                        ) : null}
                        {filters.view !== 'needs_person' ? (
                            <Button size="sm" variant="outline" onClick={() => onView('needs_person')}>
                                {t('inbox.calm.seeWaiting')}
                            </Button>
                        ) : null}
                    </div>
                </>
            ) : state.kind === 'empty' ? (
                <>
                    <p className="igr:text-body igr:font-medium igr:text-foreground">{t('inbox.pickEmptyTitle')}</p>
                    <p className="igr:max-w-xs igr:text-support igr:text-muted-foreground">{t('inbox.pickEmptyHelp')}</p>
                </>
            ) : (
                <>
                    <p className="igr:text-body igr:font-medium igr:text-foreground">{t('inbox.calm.clearTitle')}</p>
                    <p className="igr:max-w-xs igr:text-support igr:text-muted-foreground">{t('inbox.calm.clearHelp')}</p>
                    {state.unassigned > 0 && filters.view !== 'unassigned' ? (
                        <Button size="sm" variant="outline" className="igr:mt-2" onClick={() => onView('unassigned')}>
                            {t('inbox.calm.seeUnassigned', { count: state.unassigned })}
                        </Button>
                    ) : null}
                </>
            )}
        </div>
    );
}
