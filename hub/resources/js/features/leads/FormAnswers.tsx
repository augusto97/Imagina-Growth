import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { SIDE_ACTION, SideSection } from '@/components/ui/side-section';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import type { FormAnswer } from './types';

/**
 * Lo que respondió la persona en los formularios del sitio, de los anuncios y de las páginas de captura (0.75.0), con la
 * pregunta que vio. El más nuevo a la vista; los demás, a un toque. Sin respuestas no ocupa espacio.
 */
export function FormAnswers({ forms, className }: { forms: FormAnswer[] | undefined; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [all, setAll] = useState(false);
    if (forms === undefined || forms.length === 0) return null;
    const older = forms.length - 1;
    return (
        <SideSection title={t('leads.formAnswers.title')} className={className}>
            <div className="igr:space-y-4">
                {(all ? forms : forms.slice(0, 1)).map((form) => (
                    <div key={`${form.source}-${form.at}`}>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {[t(`leads.formAnswers.sources.${form.source}`), form.form, formatDate(form.at, workspace.locale, workspace.timezone)].filter(Boolean).join(' · ')}
                        </p>
                        <dl className="igr:mt-2 igr:space-y-2.5 igr:text-support">
                            {form.answers.map((a, i) => (
                                <div key={i}>
                                    <dt className="igr:text-caption igr:text-muted-foreground">{a.question}</dt>
                                    <dd className="igr:mt-0.5 igr:break-words igr:whitespace-pre-line">{a.answer}</dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                ))}
            </div>
            {older > 0 ? (
                <Button type="button" variant="ghost" size="sm" className={cn(SIDE_ACTION, 'igr:mt-2 igr:-ml-2')} aria-expanded={all} onClick={() => setAll(!all)}>
                    {all ? t('leads.formAnswers.less') : t('leads.formAnswers.more', { count: older })}
                </Button>
            ) : null}
        </SideSection>
    );
}
