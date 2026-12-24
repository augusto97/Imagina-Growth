import { MessageSquareQuote } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Textarea } from '@/components/ui/input';
import { QuestionChats, TeamReplies } from '@/features/agent/QuestionParts';
import type { FixSheetData } from './fix';

/**
 * Lo que pregunta el agente, contestado sin salir de «Para hoy» ni de «Cómo va» (0.89.0): la pregunta, de dónde salió y un campo con lo que ya
 * respondió el equipo, si lo hizo. Dónde guardarla lo decide el hub; quien quiera otro lugar la abre en «Por revisar» (`features/agent/Questions.tsx`).
 */
export function FixQuestion({ question, value, onChange, error }: { question: NonNullable<FixSheetData['question']>; value: string; onChange: (value: string) => void; error: string | undefined }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-4">
            <div className="igr:space-y-1">
                <h3 className="igr:text-body igr:font-semibold igr:break-words">{question.question}</h3>
                {question.why ? <p className="igr:text-support igr:text-muted-foreground">{question.why}</p> : null}
                {question.chats > 0 ? (
                    <QuestionChats question={question} />
                ) : question.asks > 1 ? (
                    <p className="igr:text-support igr:font-medium">{t('agent.studio.questions.asks', { count: question.asks })}</p>
                ) : null}
            </div>
            {question.examples.length > 0 || question.team ? (
                <InlineFold
                    label={
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:font-medium igr:text-muted-foreground">
                            <MessageSquareQuote className="igr:size-3.5" aria-hidden />
                            {t('agent.studio.questions.context')}
                        </span>
                    }
                >
                    <dl className="igr:mt-2 igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5">
                        {question.examples.length > 0 ? (
                            <div>
                                <dt className="igr:font-medium">{t('agent.studio.questions.examples')}</dt>
                                {question.examples.map((example, i) => (
                                    <dd key={i} className="igr:whitespace-pre-line igr:break-words igr:text-muted-foreground">
                                        «{example}»
                                    </dd>
                                ))}
                            </div>
                        ) : null}
                        {question.team ? (
                            <div>
                                <dt className="igr:font-medium">{t('agent.studio.questions.team')}</dt>
                                <dd className="igr:whitespace-pre-line igr:break-words igr:text-muted-foreground">{question.team}</dd>
                            </div>
                        ) : null}
                    </dl>
                </InlineFold>
            ) : null}
            <TeamReplies question={question} value={value} onPick={onChange} />
            <Field label={t('agent.studio.questions.yourAnswer')} hint={question.proposed_answer ? t('agent.studio.questions.proposedHelp') : undefined} error={error}>
                {(field) => <Textarea {...field} rows={4} maxLength={question.max} value={value} onChange={(e) => onChange(e.target.value)} placeholder={t('agent.studio.questions.answerPlaceholder')} />}
            </Field>
            {/* Una regla es corta: se avisa cuando ya casi no cabe más. */}
            {value.length > question.max * 0.8 ? (
                <p className="igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('agent.studio.learning.chars', { count: value.length, max: question.max })}</p>
            ) : null}
        </div>
    );
}
