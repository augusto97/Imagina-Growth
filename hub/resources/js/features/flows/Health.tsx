import { CircleCheck, CirclePause, CirclePlay, CircleX, Clock, FileEdit, type LucideIcon, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { IconTone } from '@/components/ui/icon-tile';
import { Tooltip } from '@/components/ui/tooltip';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useAcceptHealth, useFlowOptions } from './api';
import { failingTexts } from './filterText';
import { conditionOf, type FlowCondition } from './listView';
import type { FlowDetail, FlowHealth, FlowStatus, FlowSummary } from './types';

type WithHealth = Pick<FlowSummary, 'status' | 'health'>;

interface Look {
    icon: LucideIcon;
    badge: BadgeProps['variant'];
    tone: IconTone;
    /** El color del dibujo cuando va suelto (los filtros y la franja). */
    color: string;
}

/**
 * Cómo se ve cada estado (0.89.0, docs/diseno/se-mantiene-solo.md §3.1): color y dibujo distintos, y siempre con la palabra. Pausada y borrador
 * van en gris: las dejó así alguien, no hay nada que arreglar.
 */
export const CONDITION_LOOK: Record<FlowCondition, Look> = {
    stopped: { icon: CircleX, badge: 'destructive', tone: 'rose', color: 'igr:text-destructive-icon' },
    review: { icon: TriangleAlert, badge: 'warning', tone: 'amber', color: 'igr:text-warning-icon' },
    working: { icon: CircleCheck, badge: 'success', tone: 'emerald', color: 'igr:text-success-icon' },
    waiting: { icon: Clock, badge: 'info', tone: 'sky', color: 'igr:text-info-icon' },
    paused: { icon: CirclePause, badge: 'secondary', tone: 'slate', color: 'igr:text-muted-foreground' },
    draft: { icon: FileEdit, badge: 'secondary', tone: 'slate', color: 'igr:text-muted-foreground' },
    archived: { icon: FileEdit, badge: 'outline', tone: 'slate', color: 'igr:text-muted-foreground' },
};

/** Activa, pausada, borrador o archivada. La activa dice cómo está con `HealthBadge`. */
export function StatusBadge({ status }: { status: FlowStatus }) {
    const { t } = useTranslation();
    const look = status === 'active' ? { icon: CirclePlay, badge: 'success' as const } : CONDITION_LOOK[status];
    return (
        <Badge variant={look.badge}>
            <look.icon className="igr:size-3" aria-hidden />
            {t(`flows.status.${status}`)}
        </Badge>
    );
}

/** El estado en una palabra: las activas, cómo están; las demás, si están pausadas o en borrador. */
export function HealthBadge({ flow }: { flow: WithHealth }) {
    const { t } = useTranslation();
    const condition = conditionOf(flow);
    if (flow.status !== 'active' || !flow.health) return <StatusBadge status={flow.status} />;
    const look = CONDITION_LOOK[condition];
    return (
        <Badge variant={look.badge}>
            <look.icon className="igr:size-3" aria-hidden />
            {t(`flowsHealth.state.${condition}`)}
        </Badge>
    );
}

/** Hay algo que decir o que arreglar: la causa va a la vista. Null si no está activa o si todo va bien. */
export const troubleOf = (flow: WithHealth): FlowHealth | null => (flow.status === 'active' && flow.health && flow.health.cause !== null ? flow.health : null);

/** Con todo bien basta una frase junto a la palabra: cuánta gente ha entrado o qué espera. */
export const calmText = (flow: WithHealth): string | null => (flow.status === 'active' && flow.health && flow.health.cause === null ? flow.health.message : null);

/** «Es normal» (0.89.0): deja de avisar por esta pausa, también en las que esperan lo mismo, hasta que vuelva a entrar alguien. */
function AcceptButton({ flowId }: { flowId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const accept = useAcceptHealth(workspace.id, flowId);
    return (
        <Tooltip content={t('flowsHealth.accept.help')}>
            <Button
                size="sm"
                variant="ghost"
                loading={accept.isPending}
                onClick={(e) => {
                    e.stopPropagation();
                    accept.mutate(undefined, {
                        onSuccess: ({ accepted }) => toast.success(t('flowsHealth.accept.done'), accepted > 1 ? t('flowsHealth.accept.many', { count: accepted }) : t('flowsHealth.accept.one')),
                        onError: (e) => toast.error(t('flowsHealth.accept.failed'), isApiError(e) ? e.message : undefined),
                    });
                }}
            >
                {t('flowsHealth.accept.action')}
            </Button>
        </Tooltip>
    );
}

/** Lo que pasa, la condición que nadie cumple y qué revisar. */
function HealthWords({ flow, health }: { flow: FlowSummary & Pick<Partial<FlowDetail>, 'pending'>; health: FlowHealth }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useFlowOptions(workspace.id);
    // Con cambios de «Cuándo empieza» sin publicar, las condiciones que se ven no son las que se revisaron.
    const failing = flow.pending?.includes('trigger') ? [] : failingTexts(t, flow.trigger, health.failing, { options: options.data, currency: workspace.currency, locale: workspace.locale });
    return (
        <>
            <p className={cn('igr:font-medium', { stopped: 'igr:text-destructive', review: 'igr:text-warning', working: 'igr:text-foreground', waiting: 'igr:text-foreground' }[health.state])}>{health.message}</p>
            {failing.length > 0 ? <p>{t('flowsHealth.fails', { count: failing.length, list: failing.map((f) => f.charAt(0).toLocaleLowerCase(workspace.locale) + f.slice(1)).join(' · ') })}</p> : null}
            {health.hint ? <p className="igr:text-muted-foreground">{health.hint}</p> : null}
        </>
    );
}

/** El botón que lleva a donde se arregla y, si puede ser normal, «Es normal». */
function HealthActions({ flowId, health, className }: { flowId: string; health: FlowHealth; className?: string }) {
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    if (health.action === null && !(health.can_accept && canManage)) return null;
    return (
        <div className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-1.5', className)}>
            {health.action ? (
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspace.id}/${health.action.path}`} onClick={(e) => e.stopPropagation()}>
                        {health.action.label}
                    </Link>
                </Button>
            ) : null}
            {health.can_accept && canManage ? <AcceptButton flowId={flowId} /> : null}
        </div>
    );
}

/** En la fila de la lista: la causa debajo de lo que hace, con su botón. */
export function HealthNote({ flow }: { flow: FlowSummary }) {
    const health = troubleOf(flow);
    if (health === null) return null;
    return (
        <div className="igr:mt-2 igr:text-support">
            <HealthWords flow={flow} health={health} />
            <HealthActions flowId={flow.id} health={health} className="igr:mt-2" />
        </div>
    );
}

const STRIP: Record<FlowHealth['state'], string> = {
    stopped: 'igr:border-destructive-line igr:bg-destructive-soft',
    review: 'igr:border-warning-line igr:bg-warning-soft',
    waiting: 'igr:border-info-line igr:bg-info-soft',
    working: 'igr:border-info-line igr:bg-info-soft',
};

/**
 * La misma franja dentro de la automatización (0.89.0). Con todo bien no sale: en el constructor el espacio es del recorrido, y la palabra
 * va en la barra. En el celular (`card`) es una tarjeta.
 */
export function HealthStrip({ flow, card = false }: { flow: FlowDetail; card?: boolean }) {
    const { t } = useTranslation();
    const health = troubleOf(flow);
    if (health === null) return null;
    const look = CONDITION_LOOK[health.state];
    return (
        <section
            aria-label={t('flowsHealth.title')}
            className={cn('igr:flex igr:shrink-0 igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2 igr:text-support', card ? 'igr:rounded-xl igr:border igr:p-3.5' : 'igr:border-b igr:px-4 igr:py-2.5', STRIP[health.state])}
        >
            <look.icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', look.color)} aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                <HealthWords flow={flow} health={health} />
            </div>
            <HealthActions flowId={flow.id} health={health} className={card ? 'igr:w-full igr:pl-7' : undefined} />
        </section>
    );
}
