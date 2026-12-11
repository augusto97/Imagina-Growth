import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { calendarChannelNotice } from './channel';
import type { CalendarSending } from './types';

/**
 * Por qué canal salen las campañas del calendario cuando no es WhatsApp (0.28.0, revisión de módulos M7): por correo
 * porque falta un número oficial, o ninguno, con la acción para conectar uno. Con WhatsApp no pinta nada.
 */
export function CalendarChannelNotice({ sending, className }: { sending: CalendarSending | undefined; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const view = calendarChannelNotice(t, sending);
    if (view === null) {
        return null;
    }

    return (
        <Callout
            tone={view.tone}
            title={view.title}
            className={className}
            action={
                view.action ? (
                    <Button asChild size="sm" variant={view.tone === 'warning' ? 'default' : 'outline'}>
                        <Link to={`/w/${workspace.id}/${view.action.path}`}>{view.action.label}</Link>
                    </Button>
                ) : null
            }
        >
            {view.body}
        </Callout>
    );
}
