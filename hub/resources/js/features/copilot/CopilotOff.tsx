import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useCopilotStatus } from './api';

/*
 * Sin IA se dice una sola vez y primero (0.84.0): qué falta, el botón que lo arregla o a quién pedírselo, y que se puede seguir a mano. Los
 * textos van en `copilot.off` y no se piden los del agente: ese archivo pesa diez veces más y lo cargarían también
 * Campañas, Automatizaciones y Plantillas.
 */

/** Los motivos del hub (`AiAvailability::REASONS`); uno que no se conozca cuenta como apagada. */
const REASONS = ['disabled', 'plan', 'budget', 'own_key', 'own_models', 'own_error', 'own_budget'] as const;
type Reason = (typeof REASONS)[number];

export interface CopilotOffNotice {
    reason: Reason;
    /** Dónde se arregla (relativo a /w/:ws) y el texto del botón; null si quien mira no lo puede arreglar. */
    fix: { to: string; label: 'connect' | 'settings' | 'plan' | 'turnOn' } | null;
    /** Lo arregla quien administra el negocio: a los demás se les dice a quién pedírselo. */
    askOwner: boolean;
}

export function copilotOff(status: { available: boolean; reason?: string | null } | undefined, platformAdmin: boolean, canManage: boolean): CopilotOffNotice | null {
    if (status === undefined || status.available) {
        return null;
    }
    const reason = REASONS.find((r) => r === status.reason) ?? 'disabled';
    if (reason === 'disabled') {
        return { reason, fix: platformAdmin ? { to: 'plataforma?pestana=ajustes&seccion=ai', label: 'turnOn' } : null, askOwner: false };
    }
    if (reason === 'plan' || reason === 'budget') {
        return { reason, fix: { to: 'facturacion', label: 'plan' }, askOwner: false };
    }
    return { reason, fix: canManage ? { to: 'ia', label: reason === 'own_key' ? 'connect' : 'settings' } : null, askOwner: !canManage };
}

/** Si la IA no responde ahora, el motivo y su arreglo; null si sirve o todavía no se sabe. */
export function useCopilotOff(): CopilotOffNotice | null {
    const { workspace, me } = useWorkspace();
    const status = useCopilotStatus(workspace.id, useCan('useAi'));
    return copilotOff(status.data, me.user.is_platform_admin, workspace.abilities.includes('manageWorkspace'));
}

export function CopilotOff({ notice, className }: { notice: CopilotOffNotice; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Callout
            tone="warning"
            className={className}
            title={t(`copilot.off.title.${notice.reason}`)}
            action={
                notice.fix ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/${notice.fix.to}`}>{t(`copilot.off.fix.${notice.fix.label}`)}</Link>
                    </Button>
                ) : undefined
            }
        >
            {t(notice.reason === 'disabled' && notice.fix ? 'copilot.off.body.disabledAdmin' : `copilot.off.body.${notice.reason}`)} {notice.askOwner ? `${t('copilot.off.askOwner')} ` : null}
            {t('copilot.off.manual')}
        </Callout>
    );
}

/** Dónde se hace a mano cada cosa: el asistente de campañas y la biblioteca de automatizaciones. */
export const BY_HAND = { campaign: 'campanas/nueva', flow: 'flujos?tab=biblioteca' } as const;
