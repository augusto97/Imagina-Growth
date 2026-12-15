import { ArrowUpRight, Bot, Check, Hand, ShoppingCart, type LucideIcon } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { useAgentToday } from './api';
import { type ReviewCounts, type StudioSection, SUMMARY_PARTS, agentInboxLink, studioPart } from './logic';
import { QualitySection } from './Quality';
import { Overview, PartNav, SectionHeader } from './Studio';

/*
 * El resumen del estudio (0.32.0, revisión de módulos C5): «Lo de hoy» arriba (atendiendo, esperando y vendido hoy, cada
 * cifra abre sus chats en la bandeja), el texto que explica qué hace el agente solo la primera vez y una sola sección
 * «Resumen» con dos partes y un solo periodo: lo general y el desempeño (antes una sección aparte).
 */

/** La sección «Resumen»: el periodo, sus partes (`?parte=desempeno`) y lo de cada una. */
export function SummarySection({ params, onGo, review }: { params: URLSearchParams; onGo: (s: StudioSection, sub?: string) => void; review?: ReviewCounts | null }) {
    const { t } = useTranslation();
    const [days, setDays] = useState<7 | 30 | 90>(30);
    const part = studioPart(params, SUMMARY_PARTS);
    return (
        <>
            <SectionHeader section="resumen">
                <SegmentedControl
                    size="sm"
                    label={t('agent.studio.overview.period')}
                    value={String(days) as '7' | '30' | '90'}
                    onChange={(v) => setDays(Number(v) as 7 | 30 | 90)}
                    options={(['7', '30', '90'] as const).map((d) => ({ value: d, label: t('agent.studio.overview.days', { count: Number(d) }) }))}
                />
            </SectionHeader>
            <PartNav section="resumen" parts={SUMMARY_PARTS} value={part} onChange={(p) => onGo('resumen', p === 'general' ? undefined : p)} />
            {part === 'general' ? <Overview days={days} onGo={onGo} review={review} /> : <QualitySection days={days} onGo={onGo} />}
        </>
    );
}

/**
 * Lo de arriba del estudio: mientras sea la primera vez del agente (nunca se ha prendido o no sabe nada del negocio,
 * `first_time` de `GET agent/today`), qué hace (`intro`); después, «Lo de hoy».
 */
export function TodayOrIntro({ intro }: { intro: ReactNode }) {
    const { workspace } = useWorkspace();
    const today = useAgentToday(workspace.id);
    if (today.isPending) return <Skeleton className="igr:mt-3 igr:h-20 igr:rounded-xl" />;
    if (today.isError || today.data.first_time) return <>{intro}</>;
    return <TodayStrip className="igr:mt-4" />;
}

/** «Lo de hoy» (0.32.0, C5): tres cifras que abren la bandeja con sus chats. */
export function TodayStrip({ className }: { className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const today = useAgentToday(workspace.id);
    if (today.isPending) return <Skeleton className={cn('igr:h-20 igr:rounded-xl', className)} />;
    if (today.isError) return null;
    const d = today.data;
    const base = `/w/${workspace.id}/`;
    return (
        <section aria-label={t('agent.studio.today.title')} className={className}>
            <p className="igr:mb-2 igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('agent.studio.today.title')}</p>
            <div className="igr:grid igr:grid-cols-3 igr:gap-2">
                <TodayFigure icon={Bot} to={base + agentInboxLink('attending')} value={formatNumber(d.attending, workspace.locale)} label={t('agent.studio.today.attending', { count: d.attending })} open={t('agent.studio.today.openAttending')} />
                <TodayFigure
                    icon={Hand}
                    to={base + agentInboxLink('waiting')}
                    value={formatNumber(d.waiting, workspace.locale)}
                    label={t('agent.studio.today.waiting', { count: d.waiting })}
                    open={t('agent.studio.today.openWaiting')}
                    tone={d.waiting > 0 ? 'warning' : 'default'}
                />
                <TodayFigure
                    icon={ShoppingCart}
                    to={base + agentInboxLink('sales')}
                    value={formatMoney(d.sold.revenue, d.sold.currency || workspace.currency, workspace.locale)}
                    label={t('agent.studio.today.sold', { count: d.sold.orders })}
                    open={t('agent.studio.today.openSold')}
                    tone={Number(d.sold.revenue) > 0 ? 'success' : 'default'}
                />
            </div>
        </section>
    );
}

function TodayFigure({ icon: Icon, to, value, label, open, tone = 'default' }: { icon: LucideIcon; to: string; value: string; label: string; open: string; tone?: 'default' | 'success' | 'warning' }) {
    return (
        <Link
            to={to}
            title={open}
            className="igr:group igr:min-w-0 igr:rounded-lg igr:border igr:bg-card/80 igr:px-3 igr:py-2.5 igr:transition-colors igr:hover:border-primary/40 igr:hover:bg-accent/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
        >
            {/* La cifra arriba y el nombre debajo en hasta dos líneas (0.59.0): en una columna angosta el nombre ya no se corta
                («Chats que aten…»). */}
            <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                <Icon className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <span className={cn('igr:min-w-0 igr:truncate igr:text-lg igr:leading-6 igr:font-semibold igr:tabular-nums', tone === 'success' && 'igr:text-success', tone === 'warning' && 'igr:text-warning')}>{value}</span>
                <ArrowUpRight className="igr:ml-auto igr:size-3 igr:shrink-0 igr:opacity-0 igr:transition-opacity igr:group-hover:opacity-60" aria-hidden />
            </span>
            <span className="igr:mt-0.5 igr:line-clamp-2 igr:text-xs igr:leading-4 igr:text-muted-foreground">{label}</span>
            <span className="igr:sr-only"> · {open}</span>
        </Link>
    );
}

/** Qué hace el agente (el texto de venta del estudio, 0.10.0): solo la primera vez, con `TodayOrIntro`. */
export function AgentIntro({ store }: { store: boolean }) {
    const { t } = useTranslation();
    return (
        <>
            <p className="igr:mt-3 igr:text-body igr:text-muted-foreground">{t(store ? 'agent.page.what' : 'agent.page.whatServices')}</p>
            <ul className="igr:mt-3 igr:space-y-1.5 igr:text-support">
                {(['answers', store ? 'sells' : 'books', 'handoff'] as const).map((k) => (
                    <li key={k} className="igr:flex igr:gap-2">
                        <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                        <span>{t(`agent.page.does.${k}`)}</span>
                    </li>
                ))}
            </ul>
        </>
    );
}
