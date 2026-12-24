import { useTranslation } from 'react-i18next';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Callout } from '@/components/ui/callout';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { type ActionDown, type AgentAction, offeredAgain } from './actions';

/*
 * Una acción que se pausó sola porque el sistema del negocio está fallando (0.87.0, docs/diseno/acciones-revisor.md §3.5):
 * su estado en la tarjeta y en el editor, qué revisar y cuándo la vuelve a intentar el agente.
 */

/** Que está fallando o que todavía es un borrador. Si la usa, y cómo, lo dice su permiso (0.90.0, `permissions/`): no hay otra marca que diga otra cosa. */
export function ActionStatusBadge({ a }: { a: Pick<AgentAction, 'status' | 'down'> }) {
    const { t } = useTranslation();
    useNow();
    const down = a.down ?? null;
    if (down === null && a.status !== 'draft') return null;
    return (
        <Badge variant="outline">
            <StatusDot tone={down ? 'warning' : 'muted'} />
            {t(down ? (offeredAgain(down) ? 'agent.actions.down.badgeAgain' : 'agent.actions.down.badge') : 'agent.actions.status.draft')}
        </Badge>
    );
}

/** Desde cuándo falla, qué revisar y qué hace el agente mientras tanto. */
export function DownCallout({ down }: { down: ActionDown }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    useNow();
    const again = offeredAgain(down);
    return (
        <Callout tone="warning" title={t(again ? 'agent.actions.down.titleAgain' : 'agent.actions.down.title', { when: formatRelative(down.since, workspace.locale) })}>
            <p>{down.check}</p>
            <p className="igr:mt-1">{again ? t('agent.actions.down.again') : t('agent.actions.down.waiting', { when: formatRelative(down.until, workspace.locale) })}</p>
        </Callout>
    );
}
