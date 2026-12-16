import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import type { TemplateIssue } from './types';

/**
 * Lo que impide aprobar una campaña de WhatsApp por su plantilla (0.26.1, revisión E3): Meta no la aprobó todavía,
 * la rechazó, la pausó o no está enlazada. El motivo viene en palabras del hub (`WhatsAppApproval`); con varias
 * variantes se dice cuál es cada una. Desde la 0.62.0 el mensaje es de la campaña: con `onFix`, el botón lleva a «Tu mensaje»
 * del asistente (en la primera versión con problema) en vez de a Plantillas.
 */
export function TemplateIssues({ issues, workspaceId, onFix }: { issues: TemplateIssue[]; workspaceId: string; onFix?: (variant: string) => void }) {
    const { t } = useTranslation();
    if (issues.length === 0) {
        return null;
    }
    const many = issues.length > 1;

    return (
        <Callout
            tone="danger"
            title={t('campaigns.review.templateBlocked')}
            action={
                onFix ? (
                    <Button type="button" size="sm" variant="outline" onClick={() => onFix(issues[0]?.variant ?? 'A')}>
                        {t('campaigns.review.fixMessage')}
                    </Button>
                ) : (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspaceId}/plantillas`}>{t('campaigns.review.goTemplates')}</Link>
                    </Button>
                )
            }
        >
            <ul className="igr:space-y-1">
                {issues.map((issue) => (
                    <li key={issue.variant}>
                        {many ? <span className="igr:font-medium igr:text-foreground">{t('campaigns.content.variant', { key: issue.variant })}: </span> : null}
                        {issue.message}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}
