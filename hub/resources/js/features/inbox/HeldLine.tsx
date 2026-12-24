import { useTranslation } from 'react-i18next';
import { isMacPlatform } from '@/components/layout/Sidebar';
import { type FailedAction, FailedLine, LINE_ACTION } from './FailedMessage';
import type { HeldAction } from './heldSends';
import { ariaShortcut, shortcutOf, shortcutText } from './shortcuts';
import type { HeldMark } from './types';

/**
 * Debajo de la última burbuja de un envío que se puede deshacer (0.88.0): «Enviando… Deshacer» y, si no salió, por qué y qué hacer. Va
 * fuera de la burbuja, como `FailedLine`, para que se lea igual con cualquier color.
 */
export function HeldLine({ mark, canEdit, onAct }: { mark: HeldMark; canEdit: boolean; onAct: (clientId: string, action: HeldAction) => void }) {
    const { t } = useTranslation();
    const act = (action: HeldAction) => () => onAct(mark.send, action);
    if (mark.state === 'failed') {
        const actions: FailedAction[] = [
            { key: 'retry', label: t('inbox.unsent.retry'), onClick: act('retry') },
            ...(canEdit ? [{ key: 'edit', label: t('inbox.unsent.edit'), onClick: act('edit') }] : []),
            { key: 'remove', label: t('inbox.unsent.remove'), onClick: act('remove') },
        ];
        return <FailedLine reason={mark.reason ?? t('inbox.unsent.server')} actions={actions} />;
    }
    if (mark.state !== 'waiting' && mark.state !== 'undoing') return null;
    const mac = isMacPlatform();
    const keys = shortcutOf('undoSend');
    return (
        <div className="igr:flex igr:justify-end">
            <p className="igr:mt-1 igr:flex igr:items-center igr:gap-2 igr:rounded-xl igr:bg-card/90 igr:px-2.5 igr:py-1 igr:text-caption igr:text-muted-foreground">
                {t(mark.state === 'waiting' ? 'inboxSend.sending' : 'inboxSend.undoing')}
                {mark.state === 'waiting' ? (
                    <button type="button" className={LINE_ACTION} onClick={act('undo')} title={shortcutText(keys, mac)} aria-keyshortcuts={ariaShortcut(keys, mac)}>
                        {t('inboxSend.undo')}
                    </button>
                ) : null}
            </p>
        </div>
    );
}
