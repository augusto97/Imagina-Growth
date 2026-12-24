import { MessagesSquare } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { useFrictionLink } from './frictions';
import type { AgentQuestion } from './types';

/*
 * Lo que «Lo que más te frena» le suma a una pregunta del agente (0.89.0), igual en «Cómo va», en «Te pregunta» y en «Para hoy»: en cuántos chats
 * se quedó sin respuesta y, si el equipo dijo cosas distintas, cada una.
 */

/** En cuántos chats fue, con la misma cifra en todas partes, y el enlace para verlos. */
export function QuestionChats({ question }: { question: AgentQuestion }) {
    const { t } = useTranslation();
    const link = useFrictionLink();
    if (question.chats === 0) return null;
    return (
        <Button asChild variant="link" size="sm" className="igr:h-auto igr:p-0 igr:text-left igr:whitespace-normal">
            <Link {...link(question.id, true)}>
                <MessagesSquare aria-hidden />
                {t('agentFrictions.chats.count', { count: question.chats })}
            </Link>
        </Button>
    );
}

/** Lo que respondió el equipo cuando no dijo siempre lo mismo. Ninguna viene elegida: tocar una la deja en el campo para corregirla. */
export function TeamReplies({ question, value, onPick }: { question: AgentQuestion; value: string; onPick: (text: string) => void }) {
    const { t } = useTranslation();
    const id = useId();
    if (!question.differ) return null;
    return (
        <fieldset aria-describedby={`${id}-help`} className="igr:min-w-0">
            <legend className="igr:text-support igr:font-semibold igr:text-foreground">{t('agentFrictions.replies.title')}</legend>
            <p id={`${id}-help`} className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">
                {t('agentFrictions.replies.help')}
            </p>
            <div className="igr:mt-2 igr:space-y-2">
                {question.replies.map((reply) => (
                    <ChoiceCard
                        key={reply.text}
                        size="sm"
                        name={id}
                        value={reply.text}
                        checked={value === reply.text}
                        onChange={onPick}
                        title={<span className="igr:font-medium igr:break-words igr:whitespace-pre-line">{reply.text}</span>}
                        description={t('agentFrictions.replies.times', { count: reply.times })}
                    />
                ))}
            </div>
        </fieldset>
    );
}
