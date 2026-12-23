import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { SideSection } from '@/components/ui/side-section';
import type { LeadQualification } from './qualification';

/**
 * Las respuestas a las preguntas de calificación del chat (auditoría §5.1 función 3), cada
 * una con la frase del cliente de la que salió, el puntaje y la derivación. Solo lectura:
 * las respuestas salen de lo que escribió el cliente.
 */
export function QualificationCard({ qualification, compact = false }: { qualification: LeadQualification | null | undefined; compact?: boolean }) {
    const { t } = useTranslation();
    if (!qualification) return null;
    const answered = qualification.answers.filter((a) => a.value !== null);

    return (
        <SideSection
            title={t('qualification.card.title')}
            action={
                <Badge variant={qualification.disqualified ? 'warning' : qualification.complete ? 'success' : 'secondary'}>
                    {qualification.disqualified ? t('qualification.card.disqualified') : qualification.complete ? t('qualification.card.complete') : t('qualification.card.inProgress')}
                </Badge>
            }
        >
            {qualification.set ? <p className="igr:-mt-1 igr:mb-2 igr:text-caption igr:text-muted-foreground">{qualification.set.name}</p> : null}
            <ul className="igr:space-y-2.5 igr:text-support">
                {(compact ? answered : qualification.answers).map((a) => (
                    <li key={a.key}>
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{a.question}</span>
                        {a.value !== null ? (
                            <span className="igr:mt-0.5 igr:flex igr:items-start igr:justify-between igr:gap-3">
                                <span className="igr:min-w-0">
                                    <span className="igr:font-medium">{a.value}</span>
                                    {a.disqualifies ? <span className="igr:ml-1.5 igr:text-caption igr:text-warning">{t('qualification.card.disqualifies')}</span> : null}
                                    {a.quote ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('qualification.card.quote', { quote: a.quote })}</span> : null}
                                </span>
                                {a.points ? (
                                    <span className="igr:shrink-0 igr:text-caption igr:leading-5 igr:tabular-nums igr:text-muted-foreground">
                                        {a.points > 0 ? '+' : ''}
                                        {a.points}
                                    </span>
                                ) : null}
                            </span>
                        ) : (
                            <span className="igr:text-muted-foreground">{a.required ? t('qualification.card.pending') : t('qualification.card.optional')}</span>
                        )}
                    </li>
                ))}
            </ul>
            <p className="igr:mt-2.5 igr:text-caption igr:text-muted-foreground">
                {t('qualification.card.score', { score: qualification.score })}
                {qualification.route ? ` · ${t(`qualification.card.routed.${qualification.route.action}`)}` : ''}
            </p>
        </SideSection>
    );
}
