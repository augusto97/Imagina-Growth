import { CircleAlert, CircleCheck, Clock, MessageCircle, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { CalendarMoment } from './types';
import { datesToPrepare, dateWhatsAppLine, waitingForMeta, type DateLine, type OwnDate } from './whatsapp';

const LOOK: Record<DateLine['tone'], { Icon: LucideIcon; color: string }> = {
    muted: { Icon: MessageCircle, color: 'igr:text-muted-foreground' },
    warning: { Icon: Clock, color: 'igr:text-warning-icon' },
    danger: { Icon: CircleAlert, color: 'igr:text-destructive-icon' },
    success: { Icon: CircleCheck, color: 'igr:text-success-icon' },
};

/**
 * En qué va el WhatsApp de una fecha, en un renglón (0.85.0): el color va solo en el signo. `onPrepare` ofrece prepararlo ahí mismo; sin
 * ella (la próxima fecha, que lo lleva como botón) solo lo dice. `meanwhile` agrega con qué mensaje saldría su campaña hoy.
 */
export function DateWhatsAppLine({ moment, meanwhile = false, onPrepare }: { moment: CalendarMoment; meanwhile?: boolean; onPrepare?: (dates: OwnDate[]) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const line = dateWhatsAppLine(t, moment, meanwhile);
    if (line === null || !moment.whatsapp) return null;
    const { template_id: template, mention_of: of } = moment.whatsapp;
    const { color } = LOOK[line.tone];
    const Icon = line.action === 'open' ? CircleAlert : LOOK[line.tone].Icon;
    return (
        <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-support igr:text-muted-foreground">
            <Icon className={cn('igr:mt-[3px] igr:size-3.5 igr:shrink-0', color)} aria-hidden />
            <span className="igr:min-w-0">
                {line.text}
                {line.action === 'prepare' && canManage && onPrepare ? (
                    <>
                        {' '}
                        <Button variant="link" className="igr:h-auto igr:p-0 igr:align-baseline" onClick={() => onPrepare(datesToPrepare([moment]))}>
                            {t('campaigns.dateWa.prepare', { of })}
                        </Button>
                    </>
                ) : null}
                {(line.action === 'fix' || line.action === 'open') && template ? (
                    <>
                        {' '}
                        <Link to={`/w/${workspace.id}/plantillas/${template}`} className={cn('igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline', TOUCH_LINE)} aria-label={t(`campaigns.dateWa.${line.action}Named`, { of })}>
                            {t(`campaigns.dateWa.${line.action}`)}
                        </Link>
                    </>
                ) : null}
            </span>
        </p>
    );
}

/** Los WhatsApp que faltan, con un solo botón para prepararlos todos; si ya se enviaron, qué pasa mientras Meta los revisa. */
export function DatesWhatsAppNotice({ moments, onPrepare }: { moments: CalendarMoment[]; onPrepare: (dates: OwnDate[]) => void }) {
    const { t } = useTranslation();
    const canManage = useCan('manageMarketing');
    const missing = datesToPrepare(moments);
    const waiting = waitingForMeta(moments);
    if (canManage && missing.length > 0) {
        return (
            <Callout
                title={t('campaigns.dateWa.notice.title', { count: missing.length })}
                action={
                    <Button size="sm" variant="outline" onClick={() => onPrepare(missing)}>
                        {t('campaigns.dateWa.notice.action', { count: missing.length })}
                    </Button>
                }
            >
                {t('campaigns.dateWa.notice.body')}
            </Callout>
        );
    }
    return waiting > 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.dateWa.notice.waiting', { count: waiting })}</p> : null;
}
