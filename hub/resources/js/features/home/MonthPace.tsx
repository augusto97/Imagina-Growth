import { useId, useState, type PointerEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { areaPath, dayAt, linePath, monthPace, pacePoints, type MoneyDaily } from './pace';

/** La muestra de la leyenda (la misma de Analítica, aquí para no cargar sus textos en el Inicio). */
function LegendKey({ color, kind }: { color: string; kind: 'line' | 'dashed' }) {
    return <span className="igr:w-4 igr:shrink-0" style={{ borderTop: `2px ${kind === 'dashed' ? 'dashed' : 'solid'} ${color}` }} aria-hidden />;
}

/*
 * «Cómo va el mes» dentro de «Generado este mes» (0.61.0): lo generado este mes acumulado (línea de marca con área
 * tenue, hasta hoy) contra el mes pasado completo (gris punteado), en la misma escala. Al pasar el puntero, el día con
 * las dos cifras. Debajo, la frase: vas por encima o por debajo de lo que llevaba el mes pasado a esta hora
 * (`previousTotal`, la misma cifra de la flecha). SVG propio, sin Recharts,
 * para que el Inicio pinte de una. Va siempre sobre la tarjeta de tinta (v5): la línea es blanca y la del mes pasado, la
 * misma tinta clara más tenue y punteada, así se distinguen sin depender del color.
 */

const W = 300;
const H = 88;

/** Los colores salen de la tarjeta de tinta (`hero-ink`, app.css). */
const LINE = 'var(--foreground)';
const PAST = 'color-mix(in oklab, var(--foreground) 58%, transparent)';
const AXIS = 'var(--border-strong)';

export function MonthPace({ daily, previousTotal, monthStart, currency }: { daily: MoneyDaily | null | undefined; previousTotal: string | number; monthStart: string; currency: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const gradient = useId();
    const [hover, setHover] = useState<number | null>(null);
    const pace = monthPace(daily, Number(previousTotal));
    if (pace === null) {
        return null;
    }
    const money = (v: number) => formatMoney(v, currency, workspace.locale);
    const current = pacePoints(pace.current, pace, W, H);
    const previous = pacePoints(pace.previous, pace, W, H);
    const todayPoint = current.at(-1);
    const dayLabel = (day: number) => {
        const date = new Date(`${monthStart.slice(0, 8)}${String(day).padStart(2, '0')}T12:00:00Z`);
        return Number.isNaN(date.getTime()) ? String(day) : new Intl.DateTimeFormat(workspace.locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(date);
    };
    const onMove = (e: PointerEvent<HTMLDivElement>) => {
        const rect = e.currentTarget.getBoundingClientRect();
        setHover(dayAt(e.clientX - rect.left, rect.width, pace.days));
    };
    const hx = hover !== null ? ((hover - 1) / Math.max(1, pace.days - 1)) * 100 : 0;
    // El 31 se compara con el último día de un mes de 30.
    const sentence =
        pace.lastMonth <= 0
            ? t('home.money.pace.firstMonth')
            : t(`home.money.pace.${pace.trend}`, { diff: money(Math.abs(pace.soFar - pace.sameStretchLastMonth)), then: money(pace.sameStretchLastMonth), day: Math.min(pace.today, pace.previous.length) });

    return (
        <div className="igr:mt-5">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-1">
                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('home.money.pace.title')}</p>
                <ul className="igr:flex igr:items-center igr:gap-3 igr:text-caption igr:text-muted-foreground">
                    <li className="igr:flex igr:items-center igr:gap-1.5">
                        <LegendKey color={LINE} kind="line" />
                        {t('home.money.pace.thisMonth')}
                    </li>
                    {pace.lastMonth > 0 ? (
                        <li className="igr:flex igr:items-center igr:gap-1.5">
                            <LegendKey color={PAST} kind="dashed" />
                            {t('home.money.pace.lastMonth')}
                        </li>
                    ) : null}
                </ul>
            </div>
            <div className="igr:relative igr:mt-2 igr:h-[88px] igr:touch-none" onPointerMove={onMove} onPointerLeave={() => setHover(null)}>
                <svg
                    viewBox={`0 0 ${W} ${H}`}
                    preserveAspectRatio="none"
                    className="igr:block igr:h-full igr:w-full igr:overflow-visible"
                    role="img"
                    aria-label={t('home.money.pace.label', { soFar: money(pace.soFar), lastMonth: money(pace.lastMonth) })}
                >
                    <defs>
                        <linearGradient id={gradient} x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor={LINE} stopOpacity={0.26} />
                            <stop offset="100%" stopColor={LINE} stopOpacity={0} />
                        </linearGradient>
                    </defs>
                    <line x1={0} x2={W} y1={H} y2={H} stroke={AXIS} strokeWidth={1} vectorEffect="non-scaling-stroke" />
                    {pace.lastMonth > 0 ? (
                        <path d={linePath(previous)} fill="none" stroke={PAST} strokeWidth={1.5} strokeDasharray="4 4" vectorEffect="non-scaling-stroke" />
                    ) : null}
                    <path d={areaPath(current, H)} fill={`url(#${gradient})`} stroke="none" />
                    <path d={linePath(current)} fill="none" stroke={LINE} strokeWidth={2} strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
                </svg>
                {todayPoint ? (
                    <span
                        aria-hidden
                        className="igr:absolute igr:size-2.5 igr:-translate-x-1/2 igr:-translate-y-1/2 igr:rounded-full igr:border-2"
                        style={{ left: `${(todayPoint[0] / W) * 100}%`, top: `${(todayPoint[1] / H) * 100}%`, background: LINE, borderColor: 'var(--ink)' }}
                    />
                ) : null}
                {hover !== null ? (
                    <>
                        <span aria-hidden className="igr:pointer-events-none igr:absolute igr:inset-y-0 igr:w-px" style={{ left: `${hx}%`, background: AXIS }} />
                        <div
                            className="igr:pointer-events-none igr:absolute igr:-top-2 igr:z-10 igr:min-w-36 igr:-translate-y-full igr:rounded-lg igr:border igr:bg-popover igr:px-2.5 igr:py-2 igr:text-caption igr:text-popover-foreground igr:shadow-md"
                            style={hx > 60 ? { right: `${100 - hx}%` } : { left: `${hx}%` }}
                        >
                            <p className="igr:mb-1 igr:font-medium">{dayLabel(hover)}</p>
                            {hover <= pace.current.length ? (
                                <p className="igr:flex igr:items-center igr:justify-between igr:gap-4">
                                    <span className="igr:flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                                        <span className="igr:size-2 igr:rounded-full" style={{ background: LINE }} />
                                        {t('home.money.pace.thisMonth')}
                                    </span>
                                    <span className="igr:font-medium igr:tabular-nums">{money(pace.current[hover - 1] ?? 0)}</span>
                                </p>
                            ) : null}
                            {pace.lastMonth > 0 && hover <= pace.previous.length ? (
                                <p className="igr:flex igr:items-center igr:justify-between igr:gap-4">
                                    <span className="igr:flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                                        <LegendKey color={PAST} kind="dashed" />
                                        {t('home.money.pace.lastMonth')}
                                    </span>
                                    <span className="igr:font-medium igr:tabular-nums">{money(pace.previous[hover - 1] ?? 0)}</span>
                                </p>
                            ) : null}
                        </div>
                    </>
                ) : null}
            </div>
            <div className="igr:mt-1 igr:flex igr:justify-between igr:text-caption igr:text-muted-foreground igr:tabular-nums" aria-hidden>
                <span>{dayLabel(1)}</span>
                <span>{dayLabel(pace.days)}</span>
            </div>
            <p className="igr:mt-2 igr:text-caption igr:text-pretty igr:text-muted-foreground">{sentence}</p>
        </div>
    );
}
