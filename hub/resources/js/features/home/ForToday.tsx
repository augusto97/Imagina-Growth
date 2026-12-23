import { CircleAlert, CircleCheck, Hourglass, Lightbulb, MessageCircle, MessagesSquare, MoreHorizontal, Plug, Rocket, TriangleAlert, Users, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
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

/** El color solo dice algo: ámbar lo que está fallando; lo demás va neutro y lo distingue su ícono (v5). */
const KIND_STYLE: Record<TodayKind, { icon: LucideIcon; tone: IconTone }> = {
    connect_site: { icon: Plug, tone: 'slate' },
    import_running: { icon: Hourglass, tone: 'slate' },
    import_failed: { icon: TriangleAlert, tone: 'amber' },
    connect_channel: { icon: MessageCircle, tone: 'slate' },
    strategy_attention: { icon: CircleAlert, tone: 'amber' },
    reply_conversations: { icon: MessagesSquare, tone: 'slate' },
    contact_leads: { icon: Users, tone: 'slate' },
    insight: { icon: Lightbulb, tone: 'slate' },
    activate_strategy: { icon: Rocket, tone: 'slate' },
};

/** «Descartar» con su motivo: «Ya lo hice», «No aplica a mi negocio» o «Más tarde». */
function DismissMenu({ item, onDismiss }: { item: TodayItem; onDismiss: (item: TodayItem, reason: DismissReason) => void }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" className="igr:-mt-1 igr:size-7 igr:shrink-0 igr:text-muted-foreground" aria-label={t('home.today.dismiss.label', { title: item.title })}>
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
        <li className={cn(CARD_ROW, 'igr:items-start igr:py-3.5')}>
            <IconTile icon={style.icon} tone={item.kind === 'insight' && item.severity === 'critical' ? 'rose' : style.tone} size="sm" className="igr:mt-0.5" />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium igr:text-pretty igr:text-foreground">{item.title}</p>
                <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{item.why}</p>
                {/* El botón va debajo, en una sola línea: el texto largo de una recomendación se corta y se lee completo al pasar el cursor (0.59.0). */}
                <Button asChild size="sm" variant={blocking ? 'default' : 'outline'} className="igr:mt-2.5 igr:max-w-full">
                    <Link to={`${base}/${todayLink(item, setupOpen)}`} title={item.action}>
                        <span className="igr:truncate">{item.action}</span>
                    </Link>
                </Button>
            </div>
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
                onSuccess: () => toast.undo(t('home.today.dismiss.done', { context: reason }), t('home.today.dismiss.undo'), () => undo.mutate(item)),
                onError: () => toast.error(t('home.today.dismiss.failed')),
            },
        );
    return (
        <Card className={cn('igr:flex igr:flex-col igr:overflow-hidden', className)}>
            <CardHeading
                className="igr:pb-3 igr:sm:pb-3"
                title={t('home.today.title')}
                action={home.today.length > 0 ? <span className="igr:text-caption igr:leading-6 igr:text-muted-foreground igr:tabular-nums">{t('home.today.count', { count: home.today.length })}</span> : null}
            />
            {home.today.length === 0 ? (
                <div className="igr:flex igr:flex-1 igr:items-center igr:gap-3.5 igr:border-t igr:px-4 igr:py-5 igr:sm:px-5">
                    <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-success-soft igr:text-success-icon">
                        <CircleCheck className="igr:size-4.5" aria-hidden />
                    </span>
                    <div>
                        <p className="igr:text-body igr:font-medium igr:text-foreground">{t('home.today.emptyTitle')}</p>
                        <p className="igr:text-support igr:text-muted-foreground">{t('home.today.emptyBody')}</p>
                    </div>
                </div>
            ) : (
                <ul className={CARD_ROWS}>
                    {home.today.map((item) => (
                        <Row key={item.key} item={item} base={base} setupOpen={home.setup.visible} onDismiss={onDismiss} />
                    ))}
                </ul>
            )}
        </Card>
    );
}
