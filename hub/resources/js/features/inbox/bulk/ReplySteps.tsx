import { ListChecks, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { QuickReply } from '../types';
import { actionOnly, doesText, problemsText } from './steps';

/** Lo que una respuesta rápida hace con el chat, donde se elige y donde se administra (0.88.0); en ámbar, lo que ya no se puede. */
export function ReplySteps({ reply }: { reply: QuickReply }) {
    const { t } = useTranslation();
    const does = doesText(reply.does);
    const why = problemsText(reply.does);
    return (
        <>
            {does !== '' ? (
                <span className="igr:mt-0.5 igr:flex igr:items-start igr:gap-1 igr:text-caption igr:text-muted-foreground">
                    <ListChecks className="igr:mt-0.5 igr:size-3 igr:shrink-0" aria-hidden />
                    <span className="igr:min-w-0 igr:break-words">{t(actionOnly(reply) ? 'inboxBulk.reply.noMessage' : 'inboxBulk.reply.also', { does })}</span>
                </span>
            ) : null}
            {why !== null ? (
                <span className="igr:mt-0.5 igr:flex igr:items-start igr:gap-1 igr:text-caption igr:text-warning">
                    <TriangleAlert className="igr:mt-0.5 igr:size-3 igr:shrink-0" aria-hidden />
                    <span className="igr:min-w-0 igr:break-words">{t('inboxBulk.reply.review', { why })}</span>
                </span>
            ) : null}
        </>
    );
}
