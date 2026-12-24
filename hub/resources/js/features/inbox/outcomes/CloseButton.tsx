import { CheckCircle2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/api/queries';
import { cn } from '@/lib/cn';
import type { ConversationDetail } from '../types';
import { useCloseChat } from './closing';

/**
 * «Cerrar» al alcance del pulgar (0.88.0): en el celular el estado del chat vive en «Más», y desde ahí cerrar con un resultado eran tres
 * toques. Va al final de las pestañas del editor, donde el dedo ya está; en el computador lo hace el menú del estado.
 */
export function CloseButton({ c, className }: { c: ConversationDetail; className?: string }) {
    const { t } = useTranslation();
    const { start } = useCloseChat(useMe().data?.user.id);
    if (c.status === 'closed') return null;
    return (
        <button
            type="button"
            onClick={() => start(c)}
            aria-label={t('closeChat.buttonHelp')}
            className={cn(
                'igr:inline-flex igr:h-9 igr:shrink-0 igr:items-center igr:gap-1.5 igr:rounded-md igr:px-2.5 igr:text-caption igr:font-medium igr:whitespace-nowrap igr:text-muted-foreground igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset igr:active:bg-muted igr:md:hidden',
                className,
            )}
        >
            <CheckCircle2 className="igr:size-3.5" aria-hidden />
            <span className="igr:max-[22rem]:sr-only">{t('closeChat.button')}</span>
        </button>
    );
}
