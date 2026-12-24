import {
    ArrowRight,
    BookOpenCheck,
    CircleCheck,
    CircleDashed,
    Coffee,
    GraduationCap,
    MessageCircleQuestion,
    Moon,
    Plug,
    ScrollText,
    Search,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber, formatRelative } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { agentNeedRows, savedTime, sameAsNight } from './api';
import { Figure } from './Figure';
import type { AgentNeeds, FirstWeek, HomeAway, HomeNight } from './types';

/*
 * Los bloques del Inicio que acompañan a las conversaciones (0.15.0): lo que pasó sin ti («Mientras dormías», 0.33.0 R10,
 * y «Mientras no estabas», #1; una sola tarjeta desde la v5), «Tu agente necesita» (enfoque v3 §4.2) y «La primera semana
 * de tu agente» (#7). Lo que frena ventas ahora (#16) va en `Notices.tsx`.
 */

interface RecapItem {
    key: string;
    value: ReactNode;
    text?: string;
}

/** Una franja: qué momento fue a la izquierda y sus cifras a la derecha, todas con el mismo peso. */
function RecapRow({ id, icon: Icon, title, when, items }: { id: string; icon: LucideIcon; title: string; when: string; items: RecapItem[] }) {
    return (
        <section aria-labelledby={id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-6 igr:gap-y-2 igr:px-4 igr:py-3.5 igr:sm:px-5">
            {/* El título no se parte en dos líneas en el celular: el cuándo sigue en la misma línea o baja entero (0.59.0). */}
            <h2 id={id} className="igr:flex igr:items-start igr:gap-2.5 igr:text-support igr:font-semibold igr:text-foreground">
                <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <span>
                    <span className="igr:whitespace-nowrap">{title}</span> <span className="igr:font-normal igr:text-muted-foreground">· {when}</span>
                </span>
            </h2>
            <ul className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-6 igr:gap-y-1 igr:text-support igr:text-muted-foreground igr:lg:ml-auto">
                {items.map((i) => (
                    <li key={i.key} className="igr:inline-flex igr:items-baseline igr:gap-1.5">
                        {i.value}
                        {i.text ? <span>{i.text}</span> : null}
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** El tramo con el día de la semana: «vie., 6:00 p. m.» y «sáb., 8:00 a. m.»; el mismo día se dice una sola vez. */
function nightWindow(night: HomeNight, locale: string, timeZone?: string): { from: string; to: string } {
    const show = (iso: string, day: boolean) => {
        const date = new Date(iso);
        return Number.isNaN(date.getTime()) ? '—' : dateTimeFormat(locale, { ...(day ? { weekday: 'short' as const } : {}), hour: 'numeric', minute: '2-digit', timeZone }).format(date);
    };
    const dayOf = (iso: string) => {
        const date = new Date(iso);
        return Number.isNaN(date.getTime()) ? iso : new Intl.DateTimeFormat('en-CA', { timeZone }).format(date);
    };
    return { from: show(night.from, true), to: show(night.to, dayOf(night.from) !== dayOf(night.to)) };
}

/**
 * Lo que pasó sin ti, en una sola tarjeta (v5): «Mientras dormías» (0.33.0, R10), lo que atendió, resolvió y vendió la IA
 * en el último tramo fuera del horario del equipo con el tiempo que ahorró, y «Mientras no estabas», lo que pasó desde tu
 * visita anterior. Cada cifra abre sus chats o sus ventas. La segunda no repite lo que ya dijo la primera: con los mismos
 * chats atendidos solo dice lo que agrega (los chats nuevos, una venta).
 */
export function RecapCard({ night, away, currency, withWaiting = true }: { night: HomeNight | null; away: HomeAway | null; currency: string; withWaiting?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const num = (n: number) => formatNumber(n, workspace.locale);
    const strong = 'igr:font-semibold igr:text-foreground';
    if (night === null && away === null) {
        return null;
    }

    const nightItems: RecapItem[] = [];
    if (night !== null) {
        const time = savedTime(night.minutes_saved);
        if (night.attended > 0) {
            nightItems.push({
                key: 'attended',
                value: (
                    <Figure metric="attended" period="night" label={t('home.detail.open.attended_night')} className={strong}>
                        {num(night.attended)}
                    </Figure>
                ),
                text: t('home.night.attended', { count: night.attended }),
            });
        }
        if (night.resolved_alone > 0) {
            nightItems.push({
                key: 'resolved',
                value: (
                    <Figure metric="resolved_alone" period="night" label={t('home.detail.open.resolved_night')} className={strong}>
                        {num(night.resolved_alone)}
                    </Figure>
                ),
                text: t('home.night.resolved', { count: night.resolved_alone }),
            });
        }
        if (night.sales.orders > 0) {
            nightItems.push({
                key: 'sales',
                value: (
                    <Figure metric="ai_sales" period="night" label={t('home.detail.open.sales_night')} className={strong}>
                        {formatMoney(night.sales.total, currency, workspace.locale)}
                    </Figure>
                ),
                text: t('home.night.sales', { count: night.sales.orders }),
            });
        }
        if (night.minutes_saved > 0) {
            nightItems.push({
                key: 'saved',
                value: (
                    <span className={cn(strong, 'igr:tabular-nums')}>
                        {time.hours > 0 ? t('home.saved.hours', { hours: time.hours, minutes: time.minutes }) : t('home.saved.minutes', { count: time.minutes })}
                    </span>
                ),
                text: t('home.night.saved', { count: night.minutes_saved }),
            });
        }
    }

    const awayItems: RecapItem[] = [];
    if (away !== null) {
        const repeated = sameAsNight(away, night);
        if (away.attended > 0 && !repeated) {
            awayItems.push({
                key: 'attended',
                value: (
                    <Figure metric="attended" period="away" label={t('home.detail.open.attended_away')} className={strong}>
                        {num(away.attended)}
                    </Figure>
                ),
                text: t('home.away.attended', { count: away.attended }),
            });
        }
        if (away.resolved_alone > 0 && !repeated) {
            awayItems.push({
                key: 'resolved',
                value: (
                    <Figure metric="resolved_alone" period="away" label={t('home.detail.open.resolved_away')} className={strong}>
                        {num(away.resolved_alone)}
                    </Figure>
                ),
                text: t('home.away.resolved', { count: away.resolved_alone }),
            });
        }
        if (away.new_chats > 0 && (away.attended === 0 || repeated)) {
            awayItems.push({ key: 'new', value: <span>{t('home.away.newChats', { count: away.new_chats })}</span> });
        }
        if (away.sales.orders > 0) {
            awayItems.push({
                key: 'sales',
                value: (
                    <Figure metric="conversation_sales" period="away" label={t('home.detail.open.sales_away')} className={strong}>
                        {formatMoney(away.sales.total, currency, workspace.locale)}
                    </Figure>
                ),
                text: t('home.away.sales', { count: away.sales.orders }),
            });
        }
        // Con el bloque de conversaciones a la vista, los que esperan ya salen allí con «Atender» (R5).
        if (withWaiting && away.waiting > 0) {
            awayItems.push({
                key: 'waiting',
                value: (
                    <Figure metric="waiting" period="away" label={t('home.detail.open.waiting')} className="igr:font-semibold igr:text-warning">
                        {num(away.waiting)}
                    </Figure>
                ),
                text: t('home.away.waiting', { count: away.waiting }),
            });
        }
    }

    return (
        <div className="igr:divide-y igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
            {night !== null ? (
                <RecapRow
                    id="home-night"
                    icon={Moon}
                    title={t('home.night.title')}
                    when={t('home.night.window', nightWindow(night, workspace.locale, workspace.timezone))}
                    items={nightItems}
                />
            ) : null}
            {away !== null ? <RecapRow id="home-away" icon={Coffee} title={t('home.away.title')} when={formatRelative(away.from, workspace.locale)} items={awayItems} /> : null}
        </div>
    );
}

const NEED_ICON: Record<'actions' | 'questions' | 'proposals' | 'lessons' | 'gaps', LucideIcon> = {
    actions: Plug,
    questions: MessageCircleQuestion,
    proposals: ScrollText,
    lessons: GraduationCap,
    gaps: Search,
};

/** «Tu agente necesita»: lo que espera en «Por revisar», con su número y un botón. No aparece si no hay nada. */
export function AgentNeedsCard({ needs, base }: { needs: AgentNeeds; base: string }) {
    const { t } = useTranslation();
    const rows = agentNeedRows(needs);
    if (rows.length === 0) {
        return null;
    }
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                className="igr:pb-3 igr:sm:pb-3"
                title={t('home.needs.title')}
                action={
                    <span className="igr:rounded-full igr:bg-brand-soft igr:px-2 igr:py-0.5 igr:text-caption igr:font-semibold igr:text-brand-soft-foreground igr:tabular-nums">{needs.total}</span>
                }
            />
            <ul className={CARD_ROWS}>
                {rows.map((row) => {
                    const Icon = NEED_ICON[row.key];
                    return (
                        <li key={row.key}>
                            <Link to={`${base}/${row.to}`} className={cn('igr:group', CARD_ROW, CARD_ROW_LINK)}>
                                <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1 igr:text-support igr:text-foreground">{t(`home.needs.${row.key}`, { count: row.count })}</span>
                                <ArrowRight className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                            </Link>
                        </li>
                    );
                })}
            </ul>
            <div className="igr:border-t igr:p-3 igr:sm:px-5">
                <Button asChild size="sm" variant="soft" className="igr:w-full">
                    <Link to={`${base}/${rows.every((r) => r.key === 'actions') ? 'bandeja/agente?seccion=atiende&parte=acciones' : 'bandeja/agente?seccion=revisar'}`}>
                        <BookOpenCheck aria-hidden />
                        {t('home.needs.cta')}
                    </Link>
                </Button>
            </div>
        </Card>
    );
}

/** «La primera semana de tu agente»: tres pasos con su avance; se esconde al completarla. */
export function FirstWeekCard({ week, base }: { week: FirstWeek; base: string }) {
    const { t } = useTranslation();
    const progress = t('home.firstWeek.progress', { done: week.completed, total: week.total });
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading className="igr:pb-3 igr:sm:pb-3" title={t('home.firstWeek.title')} action={<span className="igr:text-caption igr:leading-6 igr:text-muted-foreground igr:tabular-nums">{progress}</span>} />
            <div className="igr:px-4 igr:pb-4 igr:sm:px-5">
                <Progress value={week.completed / Math.max(1, week.total)} label={progress} />
            </div>
            <ol className={CARD_ROWS}>
                {week.steps.map((step) => (
                    <li key={step.key}>
                        <Link to={`${base}/${step.to}`} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:items-start', step.done && 'igr:py-2.5')}>
                            {step.done ? (
                                <CircleCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                            ) : (
                                <CircleDashed className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                            )}
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className={step.done ? 'igr:block igr:text-support igr:text-muted-foreground' : 'igr:block igr:text-support igr:font-medium igr:text-foreground'}>
                                    {t(`home.firstWeek.steps.${step.key}.title`)}
                                    {step.done ? <span className="igr:sr-only"> · {t('home.firstWeek.done')}</span> : null}
                                </span>
                                {!step.done ? (
                                    <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-pretty igr:text-muted-foreground">
                                        {t(`home.firstWeek.steps.${step.key}.body`, { count: step.count ?? 0, target: step.target ?? 0 })}
                                    </span>
                                ) : null}
                            </span>
                            {!step.done ? <ArrowRight className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden /> : null}
                        </Link>
                    </li>
                ))}
            </ol>
        </Card>
    );
}
