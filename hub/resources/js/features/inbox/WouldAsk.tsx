import { MessageCircleQuestion } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/** Lo que la IA no sabe y, si atendiera sola, le preguntaría al equipo (0.87.0): en una sugerencia y en el resultado de una prueba. */
export function WouldAsk({ asks }: { asks: string[] | undefined }) {
    const { t } = useTranslation();
    if (!asks || asks.length === 0) return null;
    return (
        <p className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-foreground">
            <MessageCircleQuestion className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:min-w-0 igr:break-words">{t('inbox.question.wouldAsk', { questions: asks.join(' ') })}</span>
        </p>
    );
}
