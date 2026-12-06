import { CircleAlert, CircleCheck, Hourglass, Lightbulb, MessageCircle, MessagesSquare, MoreHorizontal, Plug, Rocket, TriangleAlert, Users, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { isBlocking, todayLink, useDismissToday } from './api';
import { DISMISS_REASONS, type DismissReason, type Home, type TodayItem, type TodayKind } from './types';

/*
 * «Para hoy» (docs/diseno/rediseno-v2.md §5.3): hasta 5 acciones priorizadas por el servidor (configuración pendiente,
 * estrategias con problemas, conversaciones sin responder, contactos por atender, recomendaciones y la estrategia que
 * más podría generar), cada una con por qué importa y su botón. Lo que bloquea lo demás va con el botón principal.
 * Desde la 0.15.0 (investigación de competencia #12) una recomendación o una estrategia sugerida se descarta por 30 días
 * con su motivo, sin preguntar: sale de la lista y el aviso trae «Deshacer».
 */

const KIND_STYLE: Record<TodayKind, { icon: LucideIcon; tone: IconTone }> = {
    connect_site: { icon: Plug, tone: 'indigo' },
    import_running: { icon: Hourglass, tone: 'sky' },
    import_failed: { icon: TriangleAlert, tone: 'amber' },
    connect_channel: { icon: MessageCircle, tone: 'emerald' },
    strategy_attention: { icon: CircleAlert, tone: 'amber' },
    reply_conversations: { icon: MessagesSquare, tone: 'emerald' },
    contact_leads: { icon: Users, tone: 'rose' },
    insight: { icon: Lightbulb, tone: 'amber' },
    activate_strategy: { icon: Rocket, tone: 'violet' },
};

/** «Descartar» con su motivo: «Ya lo hice», «No aplica a mi negocio» o «Más tarde». */
function DismissMenu({ item, onDismiss }: { item: TodayItem; onDismiss: (item: TodayItem, reason: DismissReason) => void }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" className="igr:size-8 igr:shrink-0 igr:text-muted-foreground" aria-label={t('home.today.dismiss.label', { title: item.title })}>
                    <MoreHorizontal aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>{t('home.today.dismiss.title')}</DropdownMenuLabel>
                {DISMISS_REASONS.map((reason) => (
                    <DropdownMenuItem key={reason} onSelect={() => onDismiss(item, reason)}>
                        {t(`home.today.dismiss.reasons.${reason}`)}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function Row({ item, base, setupOpen, onDismiss }: { item: TodayItem; base: string; setupOpen: boolean; onDismiss: ((item: TodayItem, reason: DismissReason) => void) | null }) {
    const style = KIND_STYLE[item.kind];
    const blocking = isBlocking(item);
    return (
        <li className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2 igr:py-3.5 igr:first:pt-0 igr:last:pb-0">
            <IconTile icon={style.icon} tone={item.kind === 'insight' && item.severity === 'critical' ? 'rose' : style.tone} size="sm" className="igr:mt-0.5" />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-40">
                <p className="igr:text-support igr:font-medium igr:text-foreground">{item.title}</p>
                <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{item.why}</p>
            </div>
            {/* El texto de una recomendación puede ser largo: el botón se acomoda en dos líneas en lugar de desbordar. */}
            <Button
                asChild
                size="sm"
                variant={blocking ? 'default' : 'outline'}
                className="igr:h-auto igr:min-h-8 igr:max-w-full igr:shrink-0 igr:py-1.5 igr:text-left igr:whitespace-normal igr:max-sm:ml-10 igr:max-sm:max-w-[calc(100%-2.5rem)] igr:sm:max-w-56"
            >
                <Link to={`${base}/${todayLink(item, setupOpen)}`}>{item.action}</Link>
            </Button>
            {item.dismissible && onDismiss ? <DismissMenu item={item} onDismiss={onDismiss} /> : null}
        </li>
    );
}

export function ForToday({ home, base, className }: { home: Pick<Home, 'today' | 'setup'>; base: string; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { dismiss, undo } = useDismissToday(workspace.id);
    const onDismiss = (item: TodayItem, reason: DismissReason) =>
        dismiss.mutate(
            { item, reason },
            {
                onSuccess: () => toast.undoable(t('home.today.dismiss.done', { context: reason }), t('home.today.dismiss.undo'), () => undo.mutate(item)),
                onError: () => toast.error(t('home.today.dismiss.failed')),
            },
        );
    return (
        <Card className={cn('igr:flex igr:flex-col igr:p-5', className)}>
            <div className="igr:mb-4 igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                <h2 className="igr:text-body igr:font-semibold igr:text-foreground">{t('home.today.title')}</h2>
                {home.today.length > 0 ? (
                    <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('home.today.count', { count: home.today.length })}</span>
                ) : null}
            </div>
            {home.today.length === 0 ? (
                <div className="igr:flex igr:flex-1 igr:flex-col igr:items-center igr:justify-center igr:py-6 igr:text-center">
                    <span className="igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-full igr:bg-success/12 igr:text-success">
                        <CircleCheck className="igr:size-5" aria-hidden />
                    </span>
                    <p className="igr:mt-3 igr:text-support igr:font-medium igr:text-foreground">{t('home.today.emptyTitle')}</p>
                    <p className="igr:mt-1 igr:max-w-xs igr:text-caption igr:text-muted-foreground">{t('home.today.emptyBody')}</p>
                </div>
            ) : (
                <ul className="igr:divide-y">
                    {home.today.map((item) => (
                        <Row key={item.key} item={item} base={base} setupOpen={home.setup.visible} onDismiss={onDismiss} />
                    ))}
                </ul>
            )}
        </Card>
    );
}
