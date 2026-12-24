import { Ban, CalendarHeart, ChevronLeft, ChevronRight, Megaphone, Send } from 'lucide-react';
import { useMemo, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ApprovalTag } from '@/features/approvals/ApprovalTag';
import type { CampaignSummary } from '@/features/campaigns/types';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { KIND_STYLE, holidaysByDay, momentKind } from './kinds';
import { momentDate, useCreateMomentCampaign } from './MomentCard';
import { MomentTile } from './MomentTile';
import { agenda, monthEvents, monthGrid, shiftMonth, spanStart, weekdayNames, type DayEvents } from './month';
import type { CalendarMoment } from './types';

/** Lo que cabe en un día de la cuadrícula antes de «+2 más». */
const PER_CELL = 3;

const STATUS_VARIANT: Record<CampaignSummary['status'], 'secondary' | 'info' | 'brand' | 'success' | 'warning' | 'destructive'> = {
    draft: 'secondary',
    scheduled: 'info',
    preparing: 'brand',
    sending: 'brand',
    sent: 'success',
    paused: 'warning',
    cancelled: 'destructive',
    awaiting_meta: 'warning',
};

interface Props {
    /** Y-m. */
    month: string;
    today: string;
    bounds: { min: string; max: string };
    moments: readonly CalendarMoment[];
    campaigns: readonly CampaignSummary[];
    onMonth: (month: string) => void;
    /** Los festivos del país (0.61.0): ese día no sale marketing; los domingos tampoco. */
    holidays?: readonly { date: string; name: string }[];
}

/**
 * El calendario por mes (0.34.0, revisión de módulos M13): las fechas comerciales, el día ideal para enviar cada campaña y
 * las campañas del negocio en una cuadrícula de lunes a domingo. En el celular, la misma información como agenda.
 */
export function MonthView({ month, today, bounds, moments, campaigns, onMonth, holidays }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const events = useMemo(() => monthEvents(month, moments, campaigns, workspace.timezone), [month, moments, campaigns, workspace.timezone]);
    const weeks = useMemo(() => monthGrid(month), [month]);
    const days = useMemo(() => weekdayNames(workspace.locale), [workspace.locale]);
    const title = new Intl.DateTimeFormat(workspace.locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${month}-15T12:00:00Z`));
    const festive = useMemo(() => holidaysByDay(holidays, month), [holidays, month]);
    const list = agenda(events, festive);
    // Las fechas de este mes (las que empiezan o siguen en él), para la columna de la derecha.
    const inMonth = moments.filter((m) => m.date.slice(0, 7) <= month && m.ends.slice(0, 7) >= month);

    return (
        <section aria-labelledby="month-title" className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button
                    size="icon"
                    variant="outline"
                    aria-label={t('campaigns.moments.month.prev')}
                    disabled={month <= bounds.min}
                    onClick={() => onMonth(shiftMonth(month, -1))}
                >
                    <ChevronLeft />
                </Button>
                <h2 id="month-title" className="igr:min-w-40 igr:text-center igr:text-section igr:font-semibold igr:first-letter:uppercase" aria-live="polite">
                    {title}
                </h2>
                <Button
                    size="icon"
                    variant="outline"
                    aria-label={t('campaigns.moments.month.next')}
                    disabled={month >= bounds.max}
                    onClick={() => onMonth(shiftMonth(month, 1))}
                >
                    <ChevronRight />
                </Button>
                {month !== today.slice(0, 7) ? (
                    <Button size="sm" variant="ghost" onClick={() => onMonth(today.slice(0, 7))}>
                        {t('campaigns.moments.month.today')}
                    </Button>
                ) : null}
                <Legend holidays={holidays !== undefined} />
            </div>

            <div className="igr:grid igr:gap-4 igr:2xl:grid-cols-[minmax(0,1fr)_340px] igr:2xl:items-start">
            <Card className="igr:hidden igr:overflow-hidden igr:md:block" data-testid="month-grid">
                <div role="grid" aria-labelledby="month-title" className="igr:text-caption">
                    <div role="row" className="igr:grid igr:grid-cols-7 igr:border-b igr:bg-muted/40">
                        {days.map((d) => (
                            <div
                                key={d}
                                role="columnheader"
                                className="igr:px-2 igr:py-1.5 igr:font-medium igr:text-muted-foreground igr:first-letter:uppercase"
                            >
                                {d}
                            </div>
                        ))}
                    </div>
                    {weeks.map((week) => (
                        <div key={week[0]?.date} role="row" className="igr:grid igr:grid-cols-7 igr:border-b igr:last:border-b-0">
                            {week.map((cell) => (
                                <DayCell
                                    key={cell.date}
                                    date={cell.date}
                                    day={cell.day}
                                    outside={cell.outside}
                                    today={cell.date === today}
                                    events={events.get(cell.date)}
                                    holiday={festive.get(cell.date) ?? null}
                                    noSend={holidays !== undefined && (festive.has(cell.date) || isSunday(cell.date))}
                                />
                            ))}
                        </div>
                    ))}
                </div>
            </Card>
            {inMonth.length > 0 ? (
                <aside className="igr:hidden igr:space-y-2 igr:2xl:block" aria-label={t('campaigns.moments.month.thisMonth')}>
                    <h3 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('campaigns.moments.month.thisMonth')}</h3>
                    {inMonth.map((m) => (
                        <MomentTile key={`${m.key}-${m.year}`} moment={m} showChannel />
                    ))}
                    {festive.size > 0 ? (
                        <div className="igr:rounded-xl igr:border igr:border-dashed igr:p-3 igr:text-caption igr:text-muted-foreground">
                            <p className="igr:font-medium igr:text-foreground">{t('campaigns.moments.month.holidaysTitle')}</p>
                            <ul className="igr:mt-1 igr:space-y-0.5">
                                {[...festive.entries()].map(([date, name]) => (
                                    <li key={date}>
                                        {momentDate(date, workspace.locale)} · {name}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                </aside>
            ) : null}
            </div>

            <div className="igr:space-y-3 igr:md:hidden" data-testid="month-agenda">
                {list.length === 0 ? null : (
                    <ol className="igr:space-y-3">
                        {list.map(({ date, events: ev }) => {
                            const holiday = festive.get(date);
                            const noSend = holidays !== undefined && (holiday !== undefined || isSunday(date));
                            return (
                                <li key={date}>
                                    <Card className={cn('igr:p-3', date === today && 'igr:border-primary/40')}>
                                        <h3 className="igr:text-support igr:font-semibold igr:first-letter:uppercase">
                                            {momentDate(date, workspace.locale, true)}
                                        </h3>
                                        {noSend ? (
                                            <p className="igr:mt-1 igr:flex igr:items-start igr:gap-1.5 igr:text-support igr:text-muted-foreground">
                                                <Ban className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                                                {holiday !== undefined ? t('campaigns.moments.month.holidayTitle', { name: holiday }) : t('campaigns.moments.month.sundayNoSend')}
                                            </p>
                                        ) : null}
                                        <DayItems date={date} events={ev} wide />
                                    </Card>
                                </li>
                            );
                        })}
                    </ol>
                )}
            </div>

            {events.size === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('campaigns.moments.month.empty')}</p> : null}
        </section>
    );
}

/** ¿Es domingo? (Y-m-d, sin zona: el día del calendario). */
function isSunday(ymd: string): boolean {
    const [y, m, d] = ymd.split('-').map(Number);
    return new Date(Date.UTC(y ?? 2026, (m ?? 1) - 1, d ?? 1, 12)).getUTCDay() === 0;
}

function Legend({ holidays = false }: { holidays?: boolean }) {
    const { t } = useTranslation();
    return (
        <ul
            className="igr:ml-auto igr:flex igr:flex-wrap igr:gap-x-3 igr:gap-y-1 igr:text-caption igr:text-muted-foreground"
            aria-label={t('campaigns.moments.month.legend')}
        >
            <li className="igr:flex igr:items-center igr:gap-1">
                <CalendarHeart className="igr:size-3.5 igr:text-rose-600" aria-hidden />
                {t('campaigns.moments.month.legendMoment')}
            </li>
            <li className="igr:flex igr:items-center igr:gap-1">
                <Send className="igr:size-3.5 igr:text-primary" aria-hidden />
                {t('campaigns.moments.month.legendSend')}
            </li>
            <li className="igr:flex igr:items-center igr:gap-1">
                <Megaphone className="igr:size-3.5 igr:text-info-icon" aria-hidden />
                {t('campaigns.moments.month.legendCampaign')}
            </li>
            {holidays ? (
                <li className="igr:flex igr:items-center igr:gap-1">
                    <Ban className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                    {t('campaigns.moments.month.legendNoSend')}
                </li>
            ) : null}
        </ul>
    );
}

function DayCell({
    date,
    day,
    outside,
    today,
    events,
    holiday = null,
    noSend = false,
}: {
    date: string;
    day: number;
    outside: boolean;
    today: boolean;
    events: DayEvents | undefined;
    holiday?: string | null;
    noSend?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Una temporada que sigue ese día sin escribir su nombre: el día se marca suave, con el color de su ficha.
    const ongoing = events?.moments.find((m) => !spanStart(m, date));
    return (
        <div
            role="gridcell"
            aria-label={momentDate(date, workspace.locale, true)}
            className={cn(
                'igr:min-h-28 igr:border-r igr:p-1.5 igr:last:border-r-0',
                outside && 'igr:bg-muted/30 igr:text-muted-foreground',
                ongoing && KIND_STYLE[momentKind(ongoing.key)].days,
                // El rayado va encima del color: un domingo dentro de una temporada tampoco envía (0.84.0).
                noSend && !outside && 'igr:bg-[repeating-linear-gradient(135deg,transparent,transparent_6px,var(--border)_6px,var(--border)_7px)]',
            )}
        >
            <div className="igr:flex igr:items-center igr:gap-1">
                <span
                    className={cn(
                        'igr:inline-flex igr:size-6 igr:items-center igr:justify-center igr:rounded-full igr:tabular-nums',
                        today && 'igr:bg-primary igr:font-semibold igr:text-primary-foreground',
                    )}
                    aria-current={today ? 'date' : undefined}
                >
                    {day}
                    {today ? <span className="igr:sr-only"> {t('campaigns.moments.month.isToday')}</span> : null}
                </span>
                {holiday && !outside ? (
                    <span
                        className="igr:line-clamp-2 igr:min-w-0 igr:text-caption igr:leading-tight igr:font-medium igr:text-muted-foreground"
                        title={t('campaigns.moments.month.holidayTitle', { name: holiday })}
                    >
                        {holiday}
                    </span>
                ) : null}
                {noSend && !outside ? <span className="igr:sr-only">{t('campaigns.moments.month.legendNoSend')}</span> : null}
            </div>
            {events && !outside ? <DayItems date={date} events={events} /> : null}
        </div>
    );
}

type Item = { key: string; node: ReactNode };

/** Lo de un día: las fechas que empiezan, el día para enviar (con el botón de crear la campaña) y las campañas. */
function DayItems({ date, events, wide = false }: { date: string; events: DayEvents; wide?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { run, pending, key } = useCreateMomentCampaign();
    // Los nombres no se cortan con «…» (0.61.0): en la celda ocupan hasta dos líneas y el ícono queda en la primera.
    const chip = 'igr:flex igr:min-w-0 igr:items-start igr:gap-1 igr:rounded-md igr:px-1.5 igr:py-0.5 igr:text-left igr:leading-snug';
    const text = cn(!wide && 'igr:line-clamp-2 igr:break-words');
    const items: Item[] = [];

    for (const m of events.moments) {
        if (!spanStart(m, date)) continue;
        const range =
            m.ends !== m.date ? t('campaigns.moments.range', { from: momentDate(m.date, workspace.locale), to: momentDate(m.ends, workspace.locale) }) : null;
        items.push({
            key: `m-${m.key}-${m.year}`,
            node: (
                <span className={cn(chip, KIND_STYLE[momentKind(m.key)].soft, 'igr:text-foreground')} title={range ?? m.name}>
                    <span className={cn('igr:mt-[0.45em] igr:size-1.5 igr:shrink-0 igr:rounded-full', KIND_STYLE[momentKind(m.key)].dot)} aria-hidden />
                    <span className={text}>
                        {m.name}
                        {wide && range ? <span className="igr:text-muted-foreground"> · {range}</span> : null}
                    </span>
                </span>
            ),
        });
    }

    for (const m of events.sendDays) {
        const label = t('campaigns.moments.month.sendDay', { name: m.name });
        const inner = (
            <>
                <Send className="igr:mt-[0.2em] igr:size-3 igr:shrink-0" aria-hidden />
                <span className={text}>{label}</span>
            </>
        );
        const cls = cn(chip, 'igr:bg-brand-soft igr:text-brand-soft-foreground');
        items.push({
            key: `s-${m.key}-${m.year}`,
            node: m.campaign_id ? (
                <Link to={`/w/${workspace.id}/campanas/${m.campaign_id}`} className={cn(cls, 'igr:hover:underline')} title={t('campaigns.moments.open')}>
                    {inner}
                </Link>
            ) : canManage && m.campaign.channel !== null ? (
                <button
                    type="button"
                    className={cn(cls, 'igr:w-full igr:hover:underline igr:disabled:opacity-60')}
                    title={t('campaigns.moments.create')}
                    aria-label={t('campaigns.moments.month.createFor', { name: m.name })}
                    disabled={pending && key === m.key}
                    onClick={() => run(m)}
                >
                    {inner}
                </button>
            ) : (
                <span className={cls} title={label}>
                    {inner}
                </span>
            ),
        });
    }

    for (const c of events.campaigns) {
        items.push({
            key: `c-${c.id}`,
            node: (
                <Link to={`/w/${workspace.id}/campanas/${c.id}`} className={cn(chip, 'igr:bg-info-soft igr:text-foreground igr:hover:underline')} title={c.name}>
                    <Megaphone className="igr:mt-[0.2em] igr:size-3 igr:shrink-0 igr:text-info-icon" aria-hidden />
                    <span className="igr:flex igr:min-w-0 igr:flex-col igr:gap-0.5">
                        <span className={text}>{c.name}</span>
                        <ApprovalTag campaign={c} />
                    </span>
                    {wide ? (
                        <Badge variant={STATUS_VARIANT[c.status]} className="igr:ml-auto">
                            {t(`campaigns.status.${c.status}`)}
                        </Badge>
                    ) : (
                        <span className="igr:sr-only"> · {t(`campaigns.status.${c.status}`)}</span>
                    )}
                </Link>
            ),
        });
    }

    const shown = wide ? items : items.slice(0, PER_CELL);
    const hidden = items.length - shown.length;
    if (items.length === 0) return null;
    return (
        <ul className={cn('igr:space-y-0.5', wide ? 'igr:mt-2 igr:text-support' : 'igr:mt-1')}>
            {shown.map((i) => (
                <li key={i.key}>{i.node}</li>
            ))}
            {hidden > 0 ? <li className="igr:px-1.5 igr:text-muted-foreground">{t('campaigns.moments.month.more', { count: hidden })}</li> : null}
        </ul>
    );
}
