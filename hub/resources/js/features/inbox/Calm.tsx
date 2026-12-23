import { CheckCheck, Hand, Loader2, MessagesSquare } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Kbd } from '@/components/ui/kbd';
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
    onShortcuts,
}: {
    list: ConversationList | undefined;
    filters: ListFilters;
    opening: boolean;
    onOpen: (id: string) => void;
    /** Cambia la vista de la lista (con las abiertas). */
    onView: (view: InboxView) => void;
    /** Abre la hoja de atajos (0.59.0: las teclas que más se usan van a la vista debajo). */
    onShortcuts?: () => void;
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
        <div className="igr:relative igr:flex igr:flex-1 igr:flex-col igr:items-center igr:justify-center igr:gap-2 igr:bg-[radial-gradient(circle_at_center,var(--muted)_0,transparent_65%)] igr:p-8 igr:text-center">
            <span
                className={cn(
                    'igr:relative igr:mb-2 igr:flex igr:size-14 igr:items-center igr:justify-center igr:rounded-2xl igr:shadow-sm igr:ring-1',
                    waiting ? 'igr:bg-warning-soft igr:text-warning igr:ring-warning-line' : 'igr:bg-card igr:text-primary igr:ring-border',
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
            {state.kind !== 'empty' && onShortcuts ? <ShortcutHints onShortcuts={onShortcuts} /> : null}
        </div>
    );
}

/** Las teclas que más se usan, a la vista debajo del panel vacío (solo con teclado y mouse). */
function ShortcutHints({ onShortcuts }: { onShortcuts: () => void }) {
    const { t } = useTranslation();
    const hint = (keys: string[], label: string) => (
        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
            <span className="igr:inline-flex igr:gap-0.5">
                {keys.map((k) => (
                    <Kbd key={k}>{k}</Kbd>
                ))}
            </span>
            {label}
        </span>
    );
    return (
        <div className="igr:absolute igr:inset-x-0 igr:bottom-5 igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-x-4 igr:gap-y-1.5 igr:px-6 igr:text-caption igr:text-muted-foreground igr:pointer-coarse:hidden">
            {hint(['J', 'K'], t('inbox.calm.move'))}
            {hint(['R'], t('inbox.shortcuts.actions.reply'))}
            {hint(['N'], t('inbox.calm.noteShort'))}
            <button type="button" onClick={onShortcuts} className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-md igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring">
                <Kbd>?</Kbd>
                {t('inbox.calm.allShortcuts')}
            </button>
        </div>
    );
}
