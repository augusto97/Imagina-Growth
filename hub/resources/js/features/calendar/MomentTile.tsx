import { ArrowRight, PlugZap, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { CHANNEL_ICON } from '@/features/campaigns/labels';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { campaignChannelLine } from './channel';
import { DateBadge } from './DateBadge';
import { sendOnText, useCreateMomentCampaign } from './MomentCard';
import type { CalendarMoment } from './types';

/**
 * El botón va al lado cuando le deja al texto una columna cómoda, y si no, debajo. «Crear» es corto y cabe antes que «Ver la
 * campaña» o «Conectar». Manda el ancho de la tarjeta, no el de la pantalla: van tres por fila, y al lado quedaban 120 px (0.84.0).
 */
const SHORT = { row: 'igr:@[21rem]:grid-cols-[auto_minmax(0,1fr)_auto] igr:@[21rem]:items-center', action: 'igr:col-start-2 igr:self-end igr:justify-self-start igr:@[21rem]:col-start-3 igr:@[21rem]:self-center' };
const LONG = { row: 'igr:@[27rem]:grid-cols-[auto_minmax(0,1fr)_auto] igr:@[27rem]:items-center', action: 'igr:col-start-2 igr:self-end igr:justify-self-start igr:@[27rem]:col-start-3 igr:@[27rem]:self-center' };

/**
 * Una fecha para vender en una línea (0.61.0): la ficha de la fecha, el nombre, cuántos días faltan y cuándo enviarla, y
 * el botón para dejar la campaña lista (o abrirla si ya existe, o conectar un canal). La usan la lista de campañas, la
 * página para crear una y la vista de lista del calendario.
 */
export function MomentTile({ moment: m, className, showChannel = false }: { moment: CalendarMoment; className?: string; showChannel?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { run, pending, key } = useCreateMomentCampaign();
    const Icon = m.campaign.channel === null ? PlugZap : CHANNEL_ICON[m.campaign.channel];
    const place = m.campaign_id || m.campaign.channel === null ? LONG : SHORT;

    return (
        <div className={cn('igr:@container igr:min-w-0 igr:rounded-xl igr:border igr:bg-card igr:transition-colors igr:hover:border-primary/30', className)}>
            <div className={cn('igr:grid igr:h-full igr:grid-cols-[auto_minmax(0,1fr)] igr:items-start igr:gap-3 igr:p-3', place.row)}>
                <DateBadge ymd={m.date} />
                <div className="igr:min-w-0">
                    <p className="igr:line-clamp-2 igr:font-medium igr:leading-snug igr:text-foreground" title={m.name}>
                        {m.name}
                    </p>
                    {/* Completo, aunque ocupe otra línea: cuándo enviarla es lo que se busca aquí. */}
                    <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">
                        <span className={cn('igr:font-medium igr:tabular-nums', m.days_left <= 14 && 'igr:text-primary')}>
                            {m.days_left <= 0 ? t('campaigns.moments.now') : t('campaigns.moments.daysLeft', { count: m.days_left })}
                        </span>
                        {' · '}
                        {sendOnText(t, m.send_on, workspace.locale, workspace.timezone)}
                    </p>
                    {showChannel ? (
                        <p className="igr:mt-0.5 igr:flex igr:min-w-0 igr:items-start igr:gap-1 igr:text-caption igr:text-muted-foreground">
                            <Icon className="igr:mt-0.5 igr:size-3 igr:shrink-0" aria-hidden />
                            <span className="igr:min-w-0">{campaignChannelLine(t, m.campaign)}</span>
                        </p>
                    ) : null}
                </div>
                {m.campaign_id ? (
                    <Button asChild size="sm" variant="ghost" className={cn(place.action, 'igr:@max-[27rem]:-ml-2.5')}>
                        <Link to={`/w/${workspace.id}/campanas/${m.campaign_id}`} aria-label={t('campaigns.listV2.openMoment', { name: m.name })}>
                            {t('campaigns.moments.open')}
                            <ArrowRight />
                        </Link>
                    </Button>
                ) : canManage && m.campaign.channel === null ? (
                    <Button asChild size="sm" variant="outline" className={place.action}>
                        <Link to={`/w/${workspace.id}/conexiones`}>{t('campaigns.calendarWa.connect')}</Link>
                    </Button>
                ) : canManage ? (
                    <Button size="sm" variant="soft" className={place.action} loading={pending && key === m.key} onClick={() => run(m)} aria-label={t('campaigns.listV2.createMoment', { name: m.name })}>
                        <Sparkles />
                        {t('campaigns.listV2.create')}
                    </Button>
                ) : null}
            </div>
        </div>
    );
}
