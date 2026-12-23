import type { UseQueryResult } from '@tanstack/react-query';
import { CalendarDays, CalendarHeart, List, Megaphone } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { HeroCard } from '@/components/ui/hero-card';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useBasicCampaigns } from '@/features/campaigns/api';
import type { BasicCampaigns } from '@/features/campaigns/types';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { useCommercialCalendar } from './api';
import { MOMENT_KINDS, momentKind, type MomentKind } from './kinds';
import { CalendarChannelNotice } from './CalendarChannelNotice';
import { reachText } from './channel';
import { DatesWhatsAppNotice, DateWhatsAppLine } from './DateWhatsApp';
import { MomentRow, momentDate, todayIn, useCreateMomentCampaign } from './MomentCard';
import { calendarView, clampMonth, monthBounds, type CalendarView } from './month';
import { MonthView } from './MonthView';
import { PrepareWhatsAppDialog } from './PrepareWhatsAppDialog';
import type { CalendarMoment, Holiday } from './types';
import { datesToPrepare, type OwnDate } from './whatsapp';

/** Los momentos agrupados por el mes en que ocurren («diciembre de 2026»). */
export function groupMoments(moments: CalendarMoment[]): { month: string; items: CalendarMoment[] }[] {
    const out: { month: string; items: CalendarMoment[] }[] = [];
    for (const m of moments) {
        const month = m.date.slice(0, 7);
        const last = out[out.length - 1];
        if (last && last.month === month) {
            last.items.push(m);
        } else {
            out.push({ month, items: [m] });
        }
    }
    return out;
}

/**
 * Calendario comercial (modulos.md M10, rediseño v2 §11.5): los próximos momentos del país del negocio que le sirven a
 * su tipo de negocio y vertical, cada uno con la campaña sugerida lista para crear en un clic. Se ve como lista o, desde
 * la 0.34.0 (revisión de módulos M13), por mes con las campañas del negocio (`?vista=mes&mes=2027-01`). En la lista, con un número
 * oficial, cada fecha grande dice en qué va el WhatsApp que la nombra y se puede preparar una o todas las que faltan (0.85.0).
 */
export function CalendarPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const [params, setParams] = useSearchParams();
    const view = calendarView(params.get('vista'));
    const calendar = useCommercialCalendar(workspace.id, 365);
    // Las campañas solo hacen falta en el mes, sin sus cifras.
    const campaigns = useBasicCampaigns(workspace.id, { perPage: 500, enabled: view === 'mes' });
    const { run, pending } = useCreateMomentCampaign();
    const [kind, setKind] = useState<MomentKind | 'all'>('all');
    const [preparing, setPreparing] = useState<OwnDate[] | null>(null);
    const next = calendar.data?.data[0] ?? null;
    const [nextOwn] = datesToPrepare(next ? [next] : []);
    // La próxima va arriba, destacada: abajo no se repite (0.84.0).
    const rest = (calendar.data?.data ?? []).slice(1);
    const months = groupMoments(rest.filter((m) => kind === 'all' || momentKind(m.key) === kind));
    const monthName = (ym: string) => new Intl.DateTimeFormat(workspace.locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${ym}-15T12:00:00Z`));
    const country = calendar.data?.country ?? workspace.country;
    const today = todayIn(workspace.timezone);
    const setView = (v: CalendarView) =>
        setParams(
            (p) => {
                const next = new URLSearchParams(p);
                if (v === 'mes') next.set('vista', 'mes');
                else {
                    next.delete('vista');
                    next.delete('mes');
                }
                return next;
            },
            { replace: true },
        );
    const setMonth = (ym: string) =>
        setParams(
            (p) => {
                const next = new URLSearchParams(p);
                next.set('mes', ym);
                return next;
            },
            { replace: true },
        );

    return (
        <>
            <PageHeader
                title={t('campaigns.moments.title')}
                description={t('campaigns.moments.description', { country: t(`campaigns.countries.${country}`, { defaultValue: country }) })}
                actions={
                    <>
                        <SegmentedControl
                            value={view}
                            onChange={setView}
                            label={t('campaigns.moments.view.label')}
                            options={[
                                { value: 'lista', label: t('campaigns.moments.view.list'), icon: List },
                                { value: 'mes', label: t('campaigns.moments.view.month'), icon: CalendarDays },
                            ]}
                        />
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/campanas`}>
                                <Megaphone />
                                {t('campaigns.moments.toCampaigns')}
                            </Link>
                        </Button>
                    </>
                }
            />
            <StaleLine query={calendar} />
            {view === 'mes' ? (
                <MonthSection
                    calendar={calendar}
                    campaigns={campaigns}
                    raw={params.get('mes')}
                    today={today}
                    timeZone={workspace.timezone}
                    onMonth={setMonth}
                />
            ) : blockedByError(calendar) ? (
                <ErrorState error={calendar.error} onRetry={() => void calendar.refetch()} />
            ) : calendar.isPending ? (
                <div className="igr:space-y-6" aria-busy="true">
                    <Skeleton className="igr:h-44 igr:rounded-xl" />
                    <Skeleton className="igr:h-72 igr:rounded-xl" />
                </div>
            ) : next === null ? (
                <EmptyState illustration="messages" title={t('campaigns.moments.empty')} description={t('campaigns.moments.emptyHelp')} />
            ) : (
                <div className="igr:space-y-8">
                    <CalendarChannelNotice sending={calendar.data.sending} />
                    <HeroCard
                        icon={CalendarHeart}
                        eyebrow={t('campaigns.moments.next')}
                        title={next.name}
                        description={
                            next.days_left <= 0
                                ? t('campaigns.moments.heroNow', { date: momentDate(next.send_on, workspace.locale, true) })
                                : next.send_on < today
                                  ? t('campaigns.moments.heroLate', { count: next.days_left })
                                  : t('campaigns.moments.hero', { count: next.days_left, date: momentDate(next.send_on, workspace.locale, true) })
                        }
                        illustration="messages"
                        actions={
                            next.campaign_id ? (
                                <Button asChild>
                                    <Link to={`/w/${workspace.id}/campanas/${next.campaign_id}`}>{t('campaigns.moments.open')}</Link>
                                </Button>
                            ) : canManage && next.campaign.channel !== null ? (
                                <>
                                    <Button variant="brand" loading={pending} onClick={() => run(next)}>
                                        {t('campaigns.moments.createHero')}
                                    </Button>
                                    {nextOwn ? (
                                        <Button variant="outline" onClick={() => setPreparing([nextOwn])}>
                                            {t('campaigns.dateWa.prepare', { of: nextOwn.whatsapp.mention_of })}
                                        </Button>
                                    ) : null}
                                </>
                            ) : null
                        }
                    >
                        <div className="igr:space-y-1.5">
                            <p className="igr:text-support igr:text-muted-foreground">{reachText(t, calendar.data.sending, workspace.locale)}</p>
                            <DateWhatsAppLine moment={next} meanwhile />
                        </div>
                    </HeroCard>
                    <DatesWhatsAppNotice moments={calendar.data.data} onPrepare={setPreparing} />
                    {rest.length > 0 ? (
                    <ChipGroup label={t('campaigns.moments.kindFilter')} scroll>
                        {(['all', ...MOMENT_KINDS] as const).map((k) => {
                            const count = k === 'all' ? rest.length : rest.filter((m) => momentKind(m.key) === k).length;
                            return count === 0 && k !== 'all' ? null : (
                                <Chip key={k} pressed={kind === k} count={count} onClick={() => setKind(k)}>
                                    {k === 'all' ? t('campaigns.moments.kindAll') : t(`campaigns.moments.kindPlural.${k}`)}
                                </Chip>
                            );
                        })}
                    </ChipGroup>
                    ) : null}
                    {months.map(({ month, items }) => (
                        <section key={month} aria-labelledby={`m-${month}`} className="igr:space-y-3">
                            <h2 id={`m-${month}`} className="igr:text-section igr:first-letter:uppercase">
                                {monthName(month)}
                            </h2>
                            <Card>
                                <ul className="igr:divide-y">
                                    {items.map((m) => (
                                        <MomentRow key={`${m.key}-${m.year}`} moment={m} onPrepare={setPreparing} />
                                    ))}
                                </ul>
                            </Card>
                        </section>
                    ))}
                    <UpcomingHolidays holidays={calendar.data.holidays} today={today} />
                </div>
            )}
            {preparing ? <PrepareWhatsAppDialog dates={preparing} onClose={() => setPreparing(null)} /> : null}
        </>
    );
}

/** El mes: espera el calendario y las campañas, y se mueve entre la primera campaña y la última fecha que llegó. */
function MonthSection({
    calendar,
    campaigns,
    raw,
    today,
    timeZone,
    onMonth,
}: {
    calendar: ReturnType<typeof useCommercialCalendar>;
    campaigns: UseQueryResult<BasicCampaigns>;
    raw: string | null;
    today: string;
    timeZone: string;
    onMonth: (ym: string) => void;
}) {
    const moments = calendar.data?.data;
    const list = campaigns.data?.data;
    const bounds = useMemo(() => monthBounds(today, moments ?? [], list ?? [], timeZone), [today, moments, list, timeZone]);
    if (blockedByError(calendar) || blockedByError(campaigns)) {
        const error = blockedByError(calendar) ? calendar.error : campaigns.error;
        return (
            <ErrorState
                error={error}
                onRetry={() => {
                    void calendar.refetch();
                    void campaigns.refetch();
                }}
            />
        );
    }
    if (moments === undefined || list === undefined) {
        return <Skeleton className="igr:h-[32rem] igr:rounded-xl" aria-busy="true" />;
    }
    return (
        <div className="igr:space-y-6">
            <StaleLine query={campaigns} />
            <StaleLine query={calendar} />
            <CalendarChannelNotice sending={calendar.data?.sending} />
            <MonthView month={clampMonth(raw, today, bounds)} today={today} bounds={bounds} moments={moments} campaigns={list} onMonth={onMonth} holidays={calendar.data?.holidays ?? []} />
        </div>
    );
}

/** Los próximos festivos del país (0.61.0): ese día no sale ningún mensaje de marketing (se aplaza al siguiente hábil). */
function UpcomingHolidays({ holidays, today }: { holidays: Holiday[] | undefined; today: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const next = (holidays ?? []).filter((h) => h.date >= today).slice(0, 4);
    if (next.length === 0) return null;
    return (
        <section aria-labelledby="calendar-holidays" className="igr:space-y-1 igr:text-support igr:text-muted-foreground">
            <h2 id="calendar-holidays" className="igr:text-section igr:text-foreground">
                {t('campaigns.moments.holidays')}
            </h2>
            <p>{t('campaigns.moments.holidaysHelp')}</p>
            <ul className="igr:pt-1">
                {next.map((h) => (
                    <li key={h.date}>
                        <span className="igr:text-foreground igr:tabular-nums">{momentDate(h.date, workspace.locale)}</span> · {h.name}
                    </li>
                ))}
            </ul>
        </section>
    );
}
