import { ArrowRight, PlugZap, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { CHANNEL_ICON } from '@/features/campaigns/labels';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { campaignChannelLine } from './channel';
import { DateBadge } from './DateBadge';
import { momentKind } from './kinds';
import { sendOnText, useCreateMomentCampaign } from './MomentCard';
import type { CalendarMoment } from './types';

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
    const kind = momentKind(m.key);
    const Icon = m.campaign.channel === null ? PlugZap : CHANNEL_ICON[m.campaign.channel];

    return (
        <div className={cn('igr:flex igr:min-w-0 igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:transition-colors igr:hover:border-primary/30', className)}>
            <DateBadge ymd={m.date} kind={kind} />
            <div className="igr:min-w-0 igr:flex-1">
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
                    <p className="igr:mt-0.5 igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                        <Icon className="igr:size-3 igr:shrink-0" aria-hidden />
                        <span className="igr:truncate">{campaignChannelLine(t, m.campaign)}</span>
                    </p>
                ) : null}
            </div>
            {m.campaign_id ? (
                <Button asChild size="sm" variant="ghost" className="igr:shrink-0">
                    <Link to={`/w/${workspace.id}/campanas/${m.campaign_id}`} aria-label={t('campaigns.listV2.openMoment', { name: m.name })}>
                        {t('campaigns.moments.open')}
                        <ArrowRight />
                    </Link>
                </Button>
            ) : canManage && m.campaign.channel === null ? (
                <Button asChild size="sm" variant="outline" className="igr:shrink-0">
                    <Link to={`/w/${workspace.id}/conexiones`}>{t('campaigns.calendarWa.connect')}</Link>
                </Button>
            ) : canManage ? (
                <Button size="sm" variant="soft" className="igr:shrink-0" loading={pending && key === m.key} onClick={() => run(m)} aria-label={t('campaigns.listV2.createMoment', { name: m.name })}>
                    <Sparkles />
                    {t('campaigns.listV2.create')}
                </Button>
            ) : null}
        </div>
    );
}
