import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { messageLabel } from './message';
import type { MessageIssue, TemplateIssue } from './types';

/**
 * Lo que impide aprobar una campaña de WhatsApp por su plantilla (0.26.1, revisión E3): Meta no la aprobó todavía,
 * la rechazó, la pausó o no está enlazada. El motivo viene en palabras del hub (`WhatsAppApproval`); con varias
 * variantes se dice cuál es cada una. Desde la 0.62.0 el mensaje es de la campaña: con `onFix`, el botón lleva a «Tu mensaje»
 * del asistente (en la primera versión con problema) en vez de a Plantillas. Si el problema es el número elegido (0.77.0),
 * `onChangeNumber` lleva a donde se elige: ahí mismo se cambia o se manda la plantilla a revisión con ese número.
 */
export function TemplateIssues({ issues, workspaceId, onFix, onChangeNumber }: { issues: TemplateIssue[]; workspaceId: string; onFix?: (variant: string) => void; onChangeNumber?: () => void }) {
    const { t } = useTranslation();
    if (issues.length === 0) {
        return null;
    }
    // Con un solo problema no hace falta decir de cuál es, salvo que sea del mensaje sin cupón (0.94.0).
    const many = issues.length > 1 || issues[0]?.variant === 'plain';
    const number = issues.every((i) => i.code === 'other_number' || i.code === 'number_gone');

    return (
        <Callout
            tone="danger"
            title={t('campaigns.review.templateBlocked')}
            action={
                number && onChangeNumber ? (
                    <Button type="button" size="sm" variant="outline" onClick={onChangeNumber}>
                        {t('campaigns.review.fixNumber')}
                    </Button>
                ) : onFix ? (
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
                        {many ? <span className="igr:font-medium igr:text-foreground">{messageLabel(t, issue.variant)}: </span> : null}
                        {issue.message}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

/** Lo que le falta al mensaje para poder enviarse (0.78.0): un correo sin asunto o vacío, un SMS sin cómo darse de baja… */
export function MessageIssues({ issues, onFix }: { issues: MessageIssue[]; onFix?: (variant: string) => void }) {
    const { t } = useTranslation();
    if (issues.length === 0) {
        return null;
    }
    const many = new Set(issues.map((i) => i.variant)).size > 1 || issues[0]?.variant === 'plain';

    return (
        <Callout
            tone="danger"
            title={t('campaigns.review.messageBlocked')}
            action={
                onFix ? (
                    <Button type="button" size="sm" variant="outline" onClick={() => onFix(issues[0]?.variant ?? 'A')}>
                        {t('campaigns.review.fixMessage')}
                    </Button>
                ) : undefined
            }
        >
            <ul className="igr:space-y-1">
                {issues.map((issue) => (
                    <li key={`${issue.variant}-${issue.code}`}>
                        {many ? <span className="igr:font-medium igr:text-foreground">{messageLabel(t, issue.variant)}: </span> : null}
                        {issue.message}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}
