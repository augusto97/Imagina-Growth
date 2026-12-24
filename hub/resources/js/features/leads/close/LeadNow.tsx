import { CalendarX2, CircleDashed, MessageSquareQuote } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { listOf } from './asks';
import type { Asks, LeadStatus } from './types';

/** Lo que traen la ficha y el lado del chat. */
export interface LeadNowData {
    status?: LeadStatus | null;
    asks?: Asks | null;
    idle?: boolean;
}

/**
 * En qué quedó la venta, qué le falta de lo que pide su etapa (con «Completar») y si no hay nada pendiente (0.92.0): en la ficha y al lado del chat. Lo
 * que se leyó en la conversación lleva su frase. Sin nada que decir no ocupa lugar.
 */
export function LeadNow({ lead, name, onComplete, inChat = false, className }: { lead: LeadNowData; name: string | null; onComplete?: (asks: Asks) => void; inChat?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Con el chat abierto ya se ve que falta contestarle.
    const status = inChat && lead.status?.kind === 'waiting' ? null : (lead.status ?? null);
    const asks = lead.asks ?? null;
    if (status === null && asks === null && !lead.idle) return null;
    const icon = 'igr:mt-0.5 igr:size-3.5 igr:shrink-0';
    return (
        <ul className={cn('igr:space-y-2 igr:text-support', className)}>
            {status !== null ? (
                <li className="igr:flex igr:items-start igr:gap-1.5" data-testid="lead-status">
                    <MessageSquareQuote className={cn(icon, status.tone === 'cold' ? 'igr:text-warning-icon' : 'igr:text-muted-foreground')} aria-hidden />
                    <span className="igr:min-w-0">
                        <span className={cn('igr:block', status.tone === 'cold' ? 'igr:text-warning' : status.tone === 'today' ? 'igr:font-medium igr:text-primary' : null)}>{status.text}</span>
                        {status.quote ? <span className="igr:block igr:text-caption igr:text-muted-foreground">«{status.quote}»</span> : null}
                    </span>
                </li>
            ) : null}
            {asks !== null ? (
                <li className="igr:flex igr:items-start igr:gap-1.5" data-testid="lead-missing">
                    <CircleDashed className={cn(icon, 'igr:text-warning-icon')} aria-hidden />
                    <span className="igr:min-w-0 igr:flex-1 igr:text-warning">
                        {t('leadClose.missing.line', {
                            list: listOf(
                                asks.fields.map((f) => f.label),
                                workspace.locale,
                            ),
                        })}
                    </span>
                    {onComplete ? (
                        <Button type="button" variant="outline" size="sm" className="igr:-my-1" onClick={() => onComplete(asks)} aria-haspopup="dialog" aria-label={t('leadClose.missing.completeFor', { name: name ?? t('leadClose.ask.someone') })}>
                            {t('leadClose.missing.complete')}
                        </Button>
                    ) : null}
                </li>
            ) : null}
            {lead.idle ? (
                <li className="igr:flex igr:items-start igr:gap-1.5 igr:text-muted-foreground" data-testid="lead-idle">
                    <CalendarX2 className={icon} aria-hidden />
                    {t('leadClose.status.idle')}
                </li>
            ) : null}
        </ul>
    );
}
