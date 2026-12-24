import { type LucideIcon, MessageCircleQuestion, ShieldQuestion } from 'lucide-react';
import { useTranslation } from 'react-i18next';

/**
 * Lo que la IA haría con el equipo si atendiera sola: lo que no sabe y le preguntaría (0.87.0) y lo que le pediría permiso para hacer
 * (0.90.0). Sale en una sugerencia y en el resultado de una prueba.
 */
export function WouldAsk({ asks, wants }: { asks: string[] | undefined; wants?: string[] }) {
    const { t } = useTranslation();
    return (
        <>
            {asks && asks.length > 0 ? <Line icon={MessageCircleQuestion}>{t('inbox.question.wouldAsk', { questions: asks.join(' ') })}</Line> : null}
            {wants && wants.length > 0 ? <Line icon={ShieldQuestion}>{t('inbox.approval.wouldAsk', { what: wants.join(' ') })}</Line> : null}
        </>
    );
}

function Line({ icon: Icon, children }: { icon: LucideIcon; children: string }) {
    return (
        <p className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-foreground">
            <Icon className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:min-w-0 igr:break-words">{children}</span>
        </p>
    );
}
