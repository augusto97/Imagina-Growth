import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { recallSheet } from '@/features/agent/gallery/pending';
import { actionsLink } from '@/features/agent/origin';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Quien vino a conectar Google Sheets vuelve a la acción que estaba armando, como la dejó (0.90.0). */
export function ResumeAction({ className }: { className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const kept = recallSheet(workspace.id);
    if (kept === null) return null;
    const to = `${actionsLink(workspace.id)}&${kept.action === null ? `nueva=${kept.draft.type}` : `accion=${kept.action}`}`;
    return (
        <Callout
            tone="brand"
            className={className}
            title={t('connections.resumeAction.title')}
            action={
                <Button asChild size="sm">
                    <Link to={to}>{t('connections.resumeAction.go')}</Link>
                </Button>
            }
        >
            {t('connections.resumeAction.body')}
        </Callout>
    );
}
