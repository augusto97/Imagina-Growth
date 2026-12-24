import {
    BriefcaseBusiness,
    Calculator,
    CalendarCheck,
    CalendarClock,
    Camera,
    FileText,
    FolderInput,
    Globe,
    Hourglass,
    Megaphone,
    MessageCircle,
    MessageSquare,
    MessagesSquare,
    MoreHorizontal,
    PanelTop,
    Plug,
    Search,
    UserPlus,
    type LucideIcon,
} from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { canOpenChat, lastLine, lineText } from '@/features/inbox/chatPeek';
import { chatWithContactPath } from '@/features/inbox/newChat';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney, formatRelative } from '@/lib/format';
import { nextStepOverdue, partlyPaid, waitingFor } from './logic';
import { quietDays } from './stageRules';
import { TemperatureTag } from './TemperatureTag';
import type { LeadRow, Origin, Stage } from './types';

export const ORIGIN_ICONS: Record<Origin, LucideIcon> = {
    form: FileText,
    whatsapp: MessageCircle,
    messenger: MessagesSquare,
    instagram: Camera,
    web_chat: Globe,
    quote: Calculator,
    booking: CalendarCheck,
    manual: UserPlus,
    api: Plug,
    landing: PanelTop,
    meta_lead_ads: Megaphone,
    google_lead_form: Search,
    linkedin_lead_form: BriefcaseBusiness,
    import: FolderInput,
};

/** Los botones de la tarjeta: discretos, y de 40 px donde se toca con el dedo. */
const ACTION = 'igr:size-7 igr:text-muted-foreground igr:hover:text-foreground igr:pointer-coarse:size-10';

/**
 * Tarjeta de un lead (tablero y lista por etapa del celular), en el orden en que se decide a quién atender: quién es y
 * cuánto vale, qué pide, de dónde llegó y hace cuánto, lo que está esperando y lo último que se dijo. Abajo, qué tan
 * interesado está, su chat, «Mover a» (cambia la etapa sin arrastrar) y quién lo atiende.
 */
export function LeadCard({
    lead,
    onOpen,
    dragging,
    stages,
    onMove,
    now,
}: {
    lead: LeadRow;
    onOpen: () => void;
    dragging?: boolean;
    /** Con etapas, la tarjeta lleva el menú «Mover a» (celular y teclado). */
    stages?: Stage[];
    onMove?: (stage: Stage) => void;
    now: number;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const OriginIcon = ORIGIN_ICONS[lead.origin];
    const waiting = waitingFor(lead, now);
    const overdue = nextStepOverdue(lead.next_step_at, now, workspace.timezone);
    const open = lead.won_at === null && lead.lost_at === null;
    // K2 (0.27.0): el último mensaje del chat y «Abrir chat» (con los permisos de la bandeja; sin ella, nada).
    const last = lastLine(lead.chat);
    const part = partlyPaid(lead);

    return (
        <div
            className={cn(
                'igr:relative igr:rounded-lg igr:border igr:bg-card igr:p-3 igr:pb-2 igr:shadow-xs igr:transition-[border-color,box-shadow] igr:hover:border-border-strong igr:hover:shadow-sm',
                dragging && 'igr:opacity-50',
            )}
        >
            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                <button
                    type="button"
                    onClick={onOpen}
                    className="igr:min-w-0 igr:text-left igr:text-support igr:font-semibold igr:outline-none igr:after:absolute igr:after:inset-0 igr:after:rounded-lg igr:focus-visible:after:ring-3 igr:focus-visible:after:ring-ring/30"
                >
                    <span className="igr:block igr:truncate">{lead.contact?.name ?? t('leads.noName')}</span>
                </button>
                {lead.value !== null ? <span className="igr:shrink-0 igr:text-support igr:font-medium igr:tabular-nums">{formatMoney(lead.value, lead.currency, workspace.locale)}</span> : null}
            </div>
            <p className="igr:mt-0.5 igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-caption igr:text-muted-foreground">
                <span className="igr:min-w-0 igr:truncate">{[lead.service ?? lead.need, lead.contact?.city].filter(Boolean).join(' · ') || t('leads.noService')}</span>
                {/* Debajo de lo que vale, lo que va pagado (0.85.0). */}
                {part ? <span className="igr:shrink-0 igr:tabular-nums">{t('leads.payment.part', { paid: formatMoney(part.paid, lead.currency, workspace.locale) })}</span> : null}
            </p>
            <p className="igr:mt-1 igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                <OriginIcon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:truncate" title={t('leads.card.origin')}>
                    {t(`leads.originsShort.${lead.origin}`, { defaultValue: t(`leads.origins.${lead.origin}`) })}
                </span>
                {/* Mientras nadie le responde, la línea de abajo ya dice hace cuánto llegó. */}
                {waiting === null ? <span className="igr:shrink-0">· {formatRelative(lead.last_activity_at ?? lead.created_at, workspace.locale)}</span> : null}
            </p>

            {waiting !== null ? (
                <p className={cn('igr:mt-2 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium', waiting.urgent ? 'igr:text-destructive' : 'igr:text-warning')}>
                    <Hourglass className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    {t('leads.card.waiting', { since: formatRelative(waiting.since, workspace.locale) })}
                </p>
            ) : lead.next_step ? (
                <p className={cn('igr:mt-2 igr:flex igr:items-center igr:gap-1 igr:text-caption', overdue ? 'igr:font-medium igr:text-destructive' : 'igr:text-muted-foreground')}>
                    <CalendarClock className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    <span className="igr:truncate">
                        {lead.next_step_at
                            ? t('leads.card.nextOn', { step: lead.next_step, date: formatDate(lead.next_step_at, workspace.locale, workspace.timezone) })
                            : t('leads.card.next', { step: lead.next_step })}
                    </span>
                </p>
            ) : null}

            {lead.stale && open ? (
                <p className="igr:mt-2 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-warning" data-testid="lead-stale">
                    <Hourglass className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    {t('leads.card.stale', { count: quietDays(lead, now) })}
                </p>
            ) : null}

            {last ? (
                <p className="igr:mt-2 igr:line-clamp-2 igr:border-l-2 igr:pl-2 igr:text-caption igr:text-muted-foreground">
                    <span className="igr:font-medium igr:text-foreground">{t(last.direction === 'in' ? 'leads.chat.them' : 'leads.chat.you')}:</span> {lineText(last) ?? t('leads.chat.file')}
                </p>
            ) : null}

            <div className="igr:mt-1.5 igr:flex igr:min-h-7 igr:items-center igr:gap-2 igr:pointer-coarse:min-h-10">
                {open ? (
                    <TemperatureTag value={lead.temperature} title={t('leads.card.score', { score: lead.score })}>
                        {t(`leads.temperature.${lead.temperature}`)}
                    </TemperatureTag>
                ) : null}
                <div className="igr:relative igr:z-10 igr:ml-auto igr:flex igr:shrink-0 igr:items-center">
                    {lead.contact && canOpenChat(lead.chat) ? (
                        <Button variant="ghost" size="icon" className={ACTION} asChild>
                            <Link to={chatWithContactPath(workspace.id, lead.contact.id)} aria-label={t('leads.chat.openFor', { name: lead.contact.name ?? t('leads.noName') })} title={t('leads.chat.open')}>
                                <MessageSquare />
                            </Link>
                        </Button>
                    ) : null}
                    {stages && onMove ? (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="ghost" size="icon" className={ACTION} aria-label={t('leads.card.moveLabel', { name: lead.contact?.name ?? t('leads.noName') })}>
                                    <MoreHorizontal />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuLabel>{t('leads.card.moveTo')}</DropdownMenuLabel>
                                {stages
                                    .filter((s) => s.key !== lead.stage)
                                    .map((s) => (
                                        <DropdownMenuItem key={s.key} onSelect={() => onMove(s)}>
                                            {s.label}
                                        </DropdownMenuItem>
                                    ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    ) : null}
                    {lead.owner ? (
                        <span className="igr:ml-1.5 igr:inline-flex" title={t('leads.card.owner', { name: lead.owner.name })}>
                            <Avatar name={lead.owner.name} seed={lead.owner.id} size="xs" />
                            <span className="igr:sr-only">{t('leads.card.owner', { name: lead.owner.name })}</span>
                        </span>
                    ) : (
                        <span className="igr:ml-1.5 igr:text-caption igr:text-muted-foreground">{t('leads.unassigned')}</span>
                    )}
                </div>
            </div>
        </div>
    );
}
