import {
    ArrowRight,
    BookOpenCheck,
    CircleCheck,
    CircleDashed,
    Coffee,
    GraduationCap,
    Inbox,
    MessageCircleQuestion,
    Moon,
    ScrollText,
    Search,
    Sparkles,
    TriangleAlert,
    type LucideIcon,
} from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { Progress } from '@/components/ui/progress';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber, formatRelative } from '@/lib/format';
import { agentNeedRows, savedTime } from './api';
import { Figure } from './Figure';
import type { AgentNeeds, FirstWeek, HomeAlert, HomeAway, HomeNight } from './types';

/*
 * Los bloques del Inicio que acompañan a las conversaciones (0.15.0): «Mientras no estabas» (#1), «Mientras dormías»
 * (0.33.0, R10), «Tu agente necesita» (enfoque v3 §4.2), «La primera semana de tu agente» (#7) y lo que frena ventas
 * ahora (#16).
 */

/** «Mientras no estabas»: lo que pasó desde tu visita anterior, cada cifra abre sus chats o sus ventas. */
export function AwayCard({ away, currency, withWaiting = true }: { away: HomeAway; currency: string; withWaiting?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const num = (n: number) => formatNumber(n, workspace.locale);
    const items: { key: string; value: React.ReactNode; show: boolean }[] = [
        {
            key: 'attended',
            show: away.attended > 0,
            value: (
                <Figure metric="attended" period="away" label={t('home.detail.open.attended_away')} className="igr:font-semibold igr:text-foreground">
                    {num(away.attended)}
                </Figure>
            ),
        },
        {
            key: 'resolved',
            show: away.resolved_alone > 0,
            value: (
                <Figure metric="resolved_alone" period="away" label={t('home.detail.open.resolved_away')} className="igr:font-semibold igr:text-foreground">
                    {num(away.resolved_alone)}
                </Figure>
            ),
        },
        {
            key: 'sales',
            show: away.sales.orders > 0,
            value: (
                <Figure metric="conversation_sales" period="away" label={t('home.detail.open.sales_away')} className="igr:font-semibold igr:text-foreground">
                    {formatMoney(away.sales.total, currency, workspace.locale)}
                </Figure>
            ),
        },
        {
            key: 'waiting',
            // Con el bloque de conversaciones a la vista, los que esperan ya salen allí con «Atender» (R5).
            show: withWaiting && away.waiting > 0,
            value: (
                <Figure metric="waiting" period="away" label={t('home.detail.open.waiting')} className="igr:font-semibold igr:text-warning">
                    {num(away.waiting)}
                </Figure>
            ),
        },
    ];
    return (
        <section
            aria-labelledby="home-away"
            className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-5 igr:gap-y-2 igr:rounded-xl igr:border igr:bg-card igr:px-4 igr:py-3 igr:shadow-xs"
        >
            {/* El título no se parte en dos líneas en el celular: el cuándo sigue en la misma línea o baja entero (0.59.0). */}
            <h2 id="home-away" className="igr:flex igr:items-start igr:gap-2 igr:text-support igr:font-semibold igr:text-foreground">
                <Coffee className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <span>
                    <span className="igr:whitespace-nowrap">{t('home.away.title')}</span>{' '}
                    <span className="igr:font-normal igr:text-muted-foreground">· {formatRelative(away.from, workspace.locale)}</span>
                </span>
            </h2>
            <ul className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-5 igr:gap-y-1 igr:text-support igr:text-muted-foreground">
                {items
                    .filter((i) => i.show)
                    .map((i) => (
                        <li key={i.key} className="igr:inline-flex igr:items-baseline igr:gap-1.5">
                            {i.value}
                            <span>
                                {t(`home.away.${i.key}`, {
                                    count: i.key === 'attended' ? away.attended : i.key === 'resolved' ? away.resolved_alone : i.key === 'sales' ? away.sales.orders : away.waiting,
                                })}
                            </span>
                        </li>
                    ))}
                {away.new_chats > 0 && away.attended === 0 ? <li>{t('home.away.newChats', { count: away.new_chats })}</li> : null}
            </ul>
        </section>
    );
}

/** La hora de inicio o fin del tramo, con el día de la semana: «vie., 6:00 p. m.». */
function nightTime(iso: string, locale: string, timeZone?: string): string {
    const date = new Date(iso);
    return Number.isNaN(date.getTime()) ? '—' : new Intl.DateTimeFormat(locale, { weekday: 'short', hour: 'numeric', minute: '2-digit', timeZone }).format(date);
}

/**
 * «Mientras dormías» (0.33.0, R10): lo que atendió, resolvió y vendió la IA en el último tramo fuera del horario del
 * equipo, y el tiempo que le ahorró. Cada cifra abre sus chats o sus ventas de ese tramo.
 */
export function NightCard({ night, currency }: { night: HomeNight; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const num = (n: number) => formatNumber(n, workspace.locale);
    const time = savedTime(night.minutes_saved);
    const items: { key: string; value: React.ReactNode; count: number }[] = [
        {
            key: 'attended',
            count: night.attended,
            value: (
                <Figure metric="attended" period="night" label={t('home.detail.open.attended_night')} className="igr:font-semibold igr:text-foreground">
                    {num(night.attended)}
                </Figure>
            ),
        },
        {
            key: 'resolved',
            count: night.resolved_alone,
            value: (
                <Figure metric="resolved_alone" period="night" label={t('home.detail.open.resolved_night')} className="igr:font-semibold igr:text-foreground">
                    {num(night.resolved_alone)}
                </Figure>
            ),
        },
        {
            key: 'sales',
            count: night.sales.orders,
            value: (
                <Figure metric="ai_sales" period="night" label={t('home.detail.open.sales_night')} className="igr:font-semibold igr:text-foreground">
                    {formatMoney(night.sales.total, currency, workspace.locale)}
                </Figure>
            ),
        },
        {
            key: 'saved',
            count: night.minutes_saved,
            value: (
                <span className="igr:font-semibold igr:text-foreground">
                    {time.hours > 0 ? t('home.saved.hours', { hours: time.hours, minutes: time.minutes }) : t('home.saved.minutes', { count: time.minutes })}
                </span>
            ),
        },
    ];
    return (
        <section
            aria-labelledby="home-night"
            className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-5 igr:gap-y-2 igr:rounded-xl igr:border igr:bg-card igr:px-4 igr:py-3 igr:shadow-xs"
        >
            <h2 id="home-night" className="igr:flex igr:items-start igr:gap-2 igr:text-support igr:font-semibold igr:text-foreground">
                <Moon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <span>
                    <span className="igr:whitespace-nowrap">{t('home.night.title')}</span>{' '}
                    <span className="igr:font-normal igr:text-muted-foreground">
                        · {t('home.night.window', { from: nightTime(night.from, workspace.locale, workspace.timezone), to: nightTime(night.to, workspace.locale, workspace.timezone) })}
                    </span>
                </span>
            </h2>
            <ul className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-5 igr:gap-y-1 igr:text-support igr:text-muted-foreground">
                {items
                    .filter((i) => i.count > 0)
                    .map((i) => (
                        <li key={i.key} className="igr:inline-flex igr:items-baseline igr:gap-1.5">
                            {i.value}
                            <span>{t(`home.night.${i.key}`, { count: i.count })}</span>
                        </li>
                    ))}
            </ul>
        </section>
    );
}

const NEED_ICON: Record<'questions' | 'proposals' | 'lessons' | 'gaps', LucideIcon> = {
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
        <Card className="igr:p-5">
            <div className="igr:mb-3 igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h2 className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold igr:text-foreground">
                    <Sparkles className="igr:size-4 igr:text-brand-2" aria-hidden />
                    {t('home.needs.title')}
                </h2>
                <span className="igr:rounded-full igr:bg-brand-soft igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-brand-soft-foreground igr:tabular-nums">
                    {needs.total}
                </span>
            </div>
            <ul className="igr:space-y-1">
                {rows.map((row) => {
                    const Icon = NEED_ICON[row.key];
                    return (
                        <li key={row.key}>
                            <Link
                                to={`${base}/${row.to}`}
                                className="igr:group igr:-mx-2 igr:flex igr:items-center igr:gap-3 igr:rounded-lg igr:px-2 igr:py-2 igr:transition-colors igr:hover:bg-accent/70 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                            >
                                <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1 igr:text-support igr:text-foreground">{t(`home.needs.${row.key}`, { count: row.count })}</span>
                                <ArrowRight className="igr:size-3.5 igr:text-muted-foreground igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                            </Link>
                        </li>
                    );
                })}
            </ul>
            <Button asChild size="sm" className="igr:mt-3 igr:w-full">
                <Link to={`${base}/bandeja/agente?seccion=revisar`}>
                    <BookOpenCheck aria-hidden />
                    {t('home.needs.cta')}
                </Link>
            </Button>
        </Card>
    );
}

/** «La primera semana de tu agente»: tres pasos con su avance; se esconde al completarla. */
export function FirstWeekCard({ week, base }: { week: FirstWeek; base: string }) {
    const { t } = useTranslation();
    return (
        <Card className="igr:p-5">
            <div className="igr:flex igr:items-center igr:gap-3">
                <IconTile icon={GraduationCap} tone="violet" size="sm" />
                <div className="igr:min-w-0 igr:flex-1">
                    <h2 className="igr:text-body igr:font-semibold igr:text-foreground">{t('home.firstWeek.title')}</h2>
                    <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('home.firstWeek.progress', { done: week.completed, total: week.total })}</p>
                </div>
            </div>
            <Progress value={week.completed / Math.max(1, week.total)} className="igr:mt-3" label={t('home.firstWeek.progress', { done: week.completed, total: week.total })} />
            <ol className="igr:mt-3 igr:space-y-1">
                {week.steps.map((step) => (
                    <li key={step.key}>
                        <Link
                            to={`${base}/${step.to}`}
                            className="igr:-mx-2 igr:flex igr:items-start igr:gap-2.5 igr:rounded-lg igr:px-2 igr:py-2 igr:transition-colors igr:hover:bg-accent/70 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                        >
                            {step.done ? (
                                <CircleCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                            ) : (
                                <CircleDashed className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            )}
                            <span className="igr:min-w-0 igr:flex-1">
                                <span
                                    className={
                                        step.done
                                            ? 'igr:block igr:text-support igr:text-muted-foreground igr:line-through'
                                            : 'igr:block igr:text-support igr:font-medium igr:text-foreground'
                                    }
                                >
                                    {t(`home.firstWeek.steps.${step.key}.title`)}
                                    {step.done ? <span className="igr:sr-only"> · {t('home.firstWeek.done')}</span> : null}
                                </span>
                                {!step.done ? (
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">
                                        {t(`home.firstWeek.steps.${step.key}.body`, { count: step.count ?? 0, target: step.target ?? 0 })}
                                    </span>
                                ) : null}
                            </span>
                        </Link>
                    </li>
                ))}
            </ol>
        </Card>
    );
}

/** Lo que frena ventas ahora, arriba de todo y con el botón para resolverlo. */
export function HomeAlerts({ alerts, base }: { alerts: HomeAlert[]; base: string }) {
    const { t } = useTranslation();
    const { me, workspace } = useWorkspace();
    // La IA apagada en la plataforma (0.26.1): solo su administrador la arregla; los demás leen a quién pedírselo. La clave
    // de IA del negocio, quien lo administra (0.81.0).
    const admin = me.user.is_platform_admin;
    const canKey = workspace.abilities.includes('manageWorkspace');
    const mine = (key: HomeAlert['key']) => (key === 'ai_off' ? admin : key.startsWith('ai_own_') ? canKey : true);
    if (alerts.length === 0) {
        return null;
    }
    return (
        <section aria-label={t('home.alerts.label')} className="igr:mb-4 igr:space-y-2">
            {alerts.map((alert) => (
                <div
                    key={alert.key}
                    role="alert"
                    className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:rounded-xl igr:border igr:border-destructive/30 igr:bg-destructive/8 igr:px-4 igr:py-3"
                >
                    <TriangleAlert className="igr:size-4 igr:shrink-0 igr:text-destructive" aria-hidden />
                    <div className="igr:min-w-0 igr:flex-1 igr:basis-60">
                        <p className="igr:text-support igr:font-medium igr:text-foreground">{t(`home.alerts.${alert.key}.title`, { count: alert.count ?? 0 })}</p>
                        <p className="igr:text-caption igr:text-muted-foreground">
                            {t(alert.key === 'ai_off' && admin ? 'home.alerts.ai_off.bodyAdmin' : `home.alerts.${alert.key}.body`)}
                            {alert.key.startsWith('ai_own_') && !canKey ? ` ${t('agent.aiUnavailable.askOwner')}` : null}
                        </p>
                    </div>
                    {mine(alert.key) ? (
                        <Button asChild size="sm" variant="outline" className="igr:shrink-0">
                            <Link to={`${base}/${alert.to}`}>
                                {alert.key === 'whatsapp_down' ? <Inbox aria-hidden /> : null}
                                {t(`home.alerts.${alert.key}.cta`)}
                            </Link>
                        </Button>
                    ) : null}
                </div>
            ))}
        </section>
    );
}
