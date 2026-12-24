import { Ban, CalendarClock, Check, CircleCheck, Eye, Hourglass, LifeBuoy, Lock, type LucideIcon, MessageCircle, Pencil, RotateCcw, Send, Star, StickyNote, UserRound } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/cn';
import { CaseFileList } from './CaseFiles';
import { momentText } from './cases';
import { eventText, eventWho, sentText } from './history';
import type { CaseDetail, CaseEvent } from './types';
import { LongText, useCaseClock } from './words';

const ICONS: Record<CaseEvent['kind'], LucideIcon> = {
    opened: LifeBuoy,
    reviewing: Eye,
    note: StickyNote,
    told: Send,
    added: MessageCircle,
    assigned: UserRound,
    edited: Pencil,
    waiting: Hourglass,
    extended: CalendarClock,
    step: Check,
    resolved: CircleCheck,
    reopened: RotateCcw,
    cancelled: Ban,
    rated: Star,
};

/** De quién es lo que está escrito se ve por el color, igual que en el chat: ámbar es una nota, y esa no la ve el cliente. */
function bubble(e: CaseEvent): string {
    if (e.kind === 'note') return 'igr:border-warning-line igr:bg-warning-soft';
    if (e.actor === 'customer') return 'igr:border-transparent igr:bg-secondary';
    return e.actor === 'agent' ? 'igr:border-ai-line igr:bg-ai-soft' : 'igr:border-primary/15 igr:bg-brand-soft';
}

const SHOWN = 8;

/**
 * Quién hizo qué y cuándo, lo más reciente primero (0.91.0). No se edita. Lo que el cliente agregó desde la última vez que alguien miró
 * (`since`) sale marcado como nuevo.
 */
export function CaseHistory({ c, since }: { c: CaseDetail; since: string | null }) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);
    const items = [...c.history].reverse();
    const shown = all ? items : items.slice(0, SHOWN);
    // La respuesta de hoy ya se lee arriba, completa; la de una vez anterior, solo aquí.
    const answer = c.status === 'resolved' ? items.find((e) => e.kind === 'resolved')?.id : undefined;
    return (
        <>
            <ol className="igr:space-y-3.5">
                {shown.map((e) => (
                    <Step key={e.id} e={e} c={c} fresh={since !== null && e.actor === 'customer' && e.at >= since} above={e.kind === 'opened' || e.id === answer} />
                ))}
            </ol>
            {items.length > shown.length ? (
                <Button variant="ghost" size="sm" className="igr:mt-2 igr:-ml-2.5" onClick={() => setAll(true)}>
                    {t('cases.history.all', { count: items.length - shown.length })}
                </Button>
            ) : null}
        </>
    );
}

/** `above`: lo que dice y sus archivos ya se ven arriba, en «Qué pasó» o en la respuesta. */
function Step({ e, c, fresh, above }: { e: CaseEvent; c: CaseDetail; fresh: boolean; above: boolean }) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    const Icon = ICONS[e.kind];
    const sent = e.sent !== null ? sentText(e.sent, t) : null;
    return (
        <li className="igr:flex igr:gap-2.5">
            <span className={cn('igr:mt-0.5 igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full', e.kind === 'note' ? 'igr:bg-warning-soft igr:text-warning-icon' : 'igr:bg-muted igr:text-muted-foreground')}>
                <Icon className="igr:size-3.5" aria-hidden />
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-support igr:font-medium">
                    {eventText(e, c.via, clock)}
                    {fresh ? <Badge variant="info">{t('cases.history.fresh')}</Badge> : null}
                </p>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {eventWho(e, c, t)} · <time dateTime={e.at}>{momentText(e.at, clock)}</time>
                </p>
                {e.body !== null && !above ? (
                    <div className={cn('igr:mt-1.5 igr:rounded-lg igr:border igr:px-3 igr:py-2 igr:text-support', bubble(e))}>
                        <LongText text={e.body} />
                        {e.kind === 'note' ? (
                            <p className="igr:mt-1 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-warning">
                                <Lock className="igr:size-3" aria-hidden />
                                {t('cases.write.note.only')}
                            </p>
                        ) : null}
                    </div>
                ) : null}
                {above ? null : <CaseFileList id={c.id} files={e.files} className="igr:mt-1.5" />}
                {sent !== null ? (
                    <p className={cn('igr:mt-1 igr:text-caption', sent.tone === 'failed' ? 'igr:font-medium igr:text-destructive' : sent.tone === 'read' ? 'igr:text-info' : 'igr:text-muted-foreground')}>{sent.text}</p>
                ) : null}
            </div>
        </li>
    );
}
