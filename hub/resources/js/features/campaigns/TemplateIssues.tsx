import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import type { TemplateIssue } from './types';

/**
 * Lo que impide aprobar una campaña de WhatsApp por su plantilla (0.26.1, revisión E3): Meta no la aprobó todavía,
 * la rechazó, la pausó o no está enlazada. El motivo viene en palabras del hub (`WhatsAppApproval`); con varias
 * variantes se dice cuál es cada una.
 */
export function TemplateIssues({ issues, workspaceId }: { issues: TemplateIssue[]; workspaceId: string }) {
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
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspaceId}/plantillas`}>{t('campaigns.review.goTemplates')}</Link>
                </Button>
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
