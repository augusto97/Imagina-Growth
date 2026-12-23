import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { InlineFold } from '@/components/ui/fold';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useCreateCalendarCampaign } from './api';
import { DateBadge } from './DateBadge';
import { DateWhatsAppLine } from './DateWhatsApp';
import type { CalendarMoment } from './types';
import type { OwnDate } from './whatsapp';

/** «lunes, 7 de diciembre» de una fecha Y-m-d (sin zona). */
export function momentDate(ymd: string, locale: string, withWeekday = false): string {
    const [y, m, d] = ymd.split('-').map(Number);
    return new Intl.DateTimeFormat(locale, { ...(withWeekday ? { weekday: 'long' as const } : {}), day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(y ?? 2026, (m ?? 1) - 1, d ?? 1, 12)));
}

/** Hoy (Y-m-d) en la zona del espacio de trabajo. */
export function todayIn(timeZone: string): string {
    return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
}

/** «Envíala el sábado, 5 de diciembre» o, si ese día ya pasó, «Envíala cuanto antes». */
export function sendOnText(t: ReturnType<typeof useTranslation>['t'], sendOn: string, locale: string, timeZone: string): string {
    return sendOn < todayIn(timeZone) ? t('campaigns.moments.sendAsap', { date: momentDate(sendOn, locale) }) : t('campaigns.moments.sendOn', { date: momentDate(sendOn, locale, true) });
}

/** Crea la campaña sugerida de un momento en borrador (un clic) y lleva al asistente para revisarla y programarla. */
export function useCreateMomentCampaign() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const create = useCreateCalendarCampaign(workspace.id);
    const run = (moment: CalendarMoment) =>
        create.mutate(
            { key: moment.key, year: moment.year },
            {
                onSuccess: (c) => {
                    toast.success(t('campaigns.moments.created', { name: c.name }), t('campaigns.moments.createdHelp'));
                    void navigate(`/w/${workspace.id}/campanas/${c.id}/editar?paso=review`);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return { run, pending: create.isPending, key: create.variables?.key ?? null };
}

/**
 * Una fecha del calendario en una fila (0.84.0): cuándo es, cuántos días faltan y cuándo conviene enviarla, las ideas y el botón para
 * dejar la campaña lista. Por qué canal sale y a cuántas personas se dice una sola vez, arriba de la lista. Las fechas grandes dicen
 * además en qué va su WhatsApp propio (0.85.0).
 */
export function MomentRow({ moment: m, onPrepare }: { moment: CalendarMoment; onPrepare: (dates: OwnDate[]) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { run, pending, key } = useCreateMomentCampaign();
    const range = m.ends !== m.date ? t('campaigns.moments.range', { from: momentDate(m.date, workspace.locale), to: momentDate(m.ends, workspace.locale) }) : null;
    const now = m.days_left <= 0;

    return (
        <li className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-4 igr:gap-y-3 igr:p-4 igr:sm:flex-nowrap">
            <DateBadge ymd={m.date} />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-48 igr:space-y-0.5">
                <h3 className="igr:text-body igr:font-medium igr:text-foreground">{m.name}</h3>
                <p className="igr:text-support igr:text-muted-foreground">
                    <span className={cn('igr:tabular-nums', now && 'igr:font-medium igr:text-success')}>{now ? t('campaigns.moments.now') : t('campaigns.moments.daysLeft', { count: m.days_left })}</span>
                    {range ? <> · {range}</> : null}
                </p>
                <p className="igr:text-support igr:text-muted-foreground">{sendOnText(t, m.send_on, workspace.locale, workspace.timezone)}</p>
                <DateWhatsAppLine moment={m} onPrepare={onPrepare} />
                {m.ideas.length > 0 ? (
                    <InlineFold className="igr:pt-1" label={<span className="igr:font-medium igr:text-primary">{t('campaigns.moments.ideas', { count: m.ideas.length })}</span>}>
                        <ul className="igr:mt-1 igr:list-disc igr:space-y-0.5 igr:pl-5 igr:text-support igr:text-muted-foreground">
                            {m.ideas.map((idea) => (
                                <li key={idea}>{idea}</li>
                            ))}
                        </ul>
                    </InlineFold>
                ) : null}
            </div>
            <div className="igr:w-full igr:pl-16 igr:sm:w-auto igr:sm:pl-0">
                {m.campaign_id ? (
                    <Button asChild size="sm" variant="ghost">
                        <Link to={`/w/${workspace.id}/campanas/${m.campaign_id}`} aria-label={t('campaigns.listV2.openMoment', { name: m.name })}>
                            {t('campaigns.moments.open')}
                        </Link>
                    </Button>
                ) : canManage && m.campaign.channel !== null ? (
                    <Button size="sm" variant="soft" loading={pending && key === m.key} onClick={() => run(m)} aria-label={t('campaigns.listV2.createMoment', { name: m.name })}>
                        {t('campaigns.moments.create')}
                    </Button>
                ) : null}
            </div>
        </li>
    );
}
