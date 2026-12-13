import {
    ArrowUpRight,
    BarChart3,
    BotMessageSquare,
    BookOpen,
    Bot,
    Calculator,
    CalendarCheck,
    CircleHelp,
    Clock,
    Coins,
    FlaskConical,
    Gauge,
    History,
    MessageSquareWarning,
    Wand2,
    Gift,
    GraduationCap,
    Hand,
    Inbox,
    ListChecks,
    MessageCircleQuestion,
    MessagesSquare,
    Minus,
    Palette,
    PenLine,
    Plug,
    Repeat,
    Search,
    ShoppingCart,
    Sparkles,
    Tags,
    Timer,
    TrendingDown,
    TrendingUp,
    Truck,
    UserRoundCheck,
    UsersRound,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { ScrollArrows } from '@/components/ui/hscroll';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { useAgentPerformance } from './api';
import { AVATARS, type ReviewCounts, type StudioSection, agentInboxLink, periodChange, personalityPreview, reasonKey, reviewTotal, secondsLabel, visibleSkills } from './logic';
import { type AgentPersonality, type AgentSettings, type AgentSkill } from './types';

/* El estudio del agente con IA (0.10.0): navegación por secciones y las secciones nuevas. */

const SECTION_ICON: Record<StudioSection, LucideIcon> = {
    resumen: BarChart3,
    revisar: Inbox,
    entrenar: BotMessageSquare,
    conocimiento: BookOpen,
    atiende: MessagesSquare,
    agentes: UsersRound,
    aprendizaje: GraduationCap,
    probar: FlaskConical,
};

/** Los íconos de las partes de cada sección (0.14.0). */
export const PART_ICON: Record<string, LucideIcon> = {
    todo: Inbox,
    preguntas: CircleHelp,
    orden: Wand2,
    reglas: GraduationCap,
    vacios: MessageCircleQuestion,
    biblioteca: BookOpen,
    instrucciones: PenLine,
    procedimientos: ListChecks,
    personalidad: Palette,
    horario: Clock,
    avisos: Hand,
    habilidades: Sparkles,
    acciones: Plug,
    ordenar: Tags,
    seguimiento: Repeat,
    experiencia: MessageSquareWarning,
    chat: MessagesSquare,
    casos: FlaskConical,
    general: BarChart3,
    desempeno: Gauge,
    respuestas: MessageCircleQuestion,
    versiones: History,
};

/** La navegación del estudio: columna en el escritorio, píldoras que se desplazan en el celular. */
export function StudioNav({
    sections,
    value,
    onChange,
    badges = {},
}: {
    sections: readonly StudioSection[];
    value: StudioSection;
    onChange: (s: StudioSection) => void;
    /** Un número junto a la sección (lo que espera tu respuesta en «Por revisar», 0.14.0). */
    badges?: Partial<Record<StudioSection, number>>;
}) {
    const { t } = useTranslation();
    // Por debajo de `lg` va en una fila que se desplaza de lado: con mouse, también con la rueda y las flechas (0.11.0).
    const { ref, start, end, scrollByPage } = useHorizontalScroll<HTMLUListElement>();
    return (
        <nav aria-label={t('agent.studio.navLabel')} className="igr:relative igr:lg:sticky igr:lg:top-4">
            <ul ref={ref} className="igr:flex igr:gap-1 igr:overflow-x-auto igr:pb-1 igr:scrollbar-none igr:lg:flex-col igr:lg:overflow-visible igr:lg:pb-0">
                {sections.map((s) => {
                    const Icon = SECTION_ICON[s];
                    const active = s === value;
                    return (
                        <li key={s} className="igr:shrink-0">
                            <button
                                type="button"
                                onClick={() => onChange(s)}
                                aria-current={active ? 'page' : undefined}
                                className={cn(
                                    'igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:rounded-lg igr:px-3 igr:py-2 igr:text-left igr:text-support igr:font-medium igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                    active ? 'igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                                    'igr:max-lg:rounded-full igr:max-lg:border igr:max-lg:py-1.5',
                                )}
                            >
                                <Icon className="igr:size-4 igr:shrink-0" aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:whitespace-nowrap">{t(`agent.studio.sections.${s}.title`)}</span>
                                    <span className="igr:hidden igr:text-xs igr:font-normal igr:text-muted-foreground igr:lg:block">{t(`agent.studio.sections.${s}.hint`)}</span>
                                </span>
                                {(badges[s] ?? 0) > 0 ? (
                                    <span className="igr:flex igr:h-5 igr:min-w-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-primary igr:px-1.5 igr:text-[11px] igr:font-semibold igr:text-primary-foreground igr:tabular-nums">
                                        <span aria-hidden>{badges[s]}</span>
                                        <span className="igr:sr-only">{t('agent.studio.navBadge', { count: badges[s] })}</span>
                                    </span>
                                ) : null}
                            </button>
                        </li>
                    );
                })}
            </ul>
            <ScrollArrows start={start} end={end} onScroll={scrollByPage} className="igr:lg:hidden" />
        </nav>
    );
}

/** El encabezado de una sección del estudio (`agent.studio.sections.<clave>`). */
export function SectionHeader({ section, children }: { section: StudioSection; children?: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
            <div className="igr:min-w-0">
                <h2 className="igr:text-section igr:font-semibold igr:tracking-tight">{t(`agent.studio.sections.${section}.title`)}</h2>
                <p className="igr:mt-0.5 igr:max-w-2xl igr:text-support igr:text-muted-foreground">{t(`agent.studio.sections.${section}.description`)}</p>
            </div>
            {children}
        </div>
    );
}

/**
 * Las partes de una sección (0.14.0): una fila de chips que se desplaza de lado, con ícono y, si hay, un número. El
 * nombre de cada parte sale de `agent.studio.parts.<sección>.<parte>`.
 */
export function PartNav<T extends string>({
    section,
    parts,
    value,
    onChange,
    counts = {},
}: {
    section: StudioSection;
    parts: readonly T[];
    value: T;
    onChange: (p: T) => void;
    counts?: Partial<Record<T, number>>;
}) {
    const { t } = useTranslation();
    return (
        <ChipGroup label={t(`agent.studio.parts.${section}.label`)} scroll className="igr:mb-4">
            {parts.map((p) => {
                const key: string = `agent.studio.parts.${section}.${p}`;
                return (
                    <Chip key={p} pressed={p === value} icon={PART_ICON[p]} count={(counts[p] ?? 0) > 0 ? counts[p] : undefined} onClick={() => onChange(p)}>
                        {t(key)}
                    </Chip>
                );
            })}
        </ChipGroup>
    );
}

export function StudioCard({ title, description, children, className }: { title?: ReactNode; description?: ReactNode; children: ReactNode; className?: string }) {
    return (
        <section className={cn('igr:space-y-4 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:sm:p-5', className)}>
            {title ? (
                <div>
                    <h3 className="igr:text-body igr:font-semibold">{title}</h3>
                    {description ? <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{description}</p> : null}
                </div>
            ) : null}
            {children}
        </section>
    );
}

/* ---- Resumen: el desempeño ---- */

function Metric({
    icon: Icon,
    label,
    value,
    hint,
    tone = 'default',
    to,
    change,
}: {
    icon: LucideIcon;
    label: string;
    value: ReactNode;
    hint?: ReactNode;
    tone?: 'default' | 'success' | 'warning';
    /** La bandeja con los chats de la cifra (0.32.0, C5): la cifra se abre. */
    to?: string;
    /** Frente al periodo anterior (0.32.0, C5). */
    change?: ReactNode;
}) {
    const body = (
        <>
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:font-medium igr:text-muted-foreground">
                <Icon className="igr:size-3.5" aria-hidden />
                {label}
                {to ? <ArrowUpRight className="igr:ml-auto igr:size-3.5 igr:opacity-60" aria-hidden /> : null}
            </p>
            <p className={cn('igr:mt-1.5 igr:text-2xl igr:font-semibold igr:tracking-tight igr:tabular-nums', tone === 'success' && 'igr:text-success', tone === 'warning' && 'igr:text-warning')}>{value}</p>
            {hint ? <p className="igr:mt-0.5 igr:text-xs igr:text-muted-foreground">{hint}</p> : null}
            {change}
        </>
    );
    const box = 'igr:block igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs';
    if (to) {
        return (
            <Link to={to} className={cn(box, 'igr:transition-colors igr:hover:border-primary/40 igr:hover:bg-accent/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring')}>
                {body}
            </Link>
        );
    }
    return <div className={box}>{body}</div>;
}

/** «+12 % vs. los 30 días anteriores» debajo de una cifra del resumen (0.32.0, C5); sin nada que comparar, nada. */
export function ChangeLine({ current, previous, days }: { current: number; previous: number | null | undefined; days: number }) {
    const { t } = useTranslation();
    const c = periodChange(current, previous);
    if (c.direction === 'none') return null;
    const Icon = c.direction === 'up' ? TrendingUp : c.direction === 'down' ? TrendingDown : Minus;
    return (
        <p
            className={cn(
                'igr:mt-1.5 igr:flex igr:items-center igr:gap-1 igr:text-xs igr:font-medium',
                c.direction === 'up' || c.direction === 'new' ? 'igr:text-success' : c.direction === 'down' ? 'igr:text-warning' : 'igr:text-muted-foreground',
            )}
        >
            <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
            {t(`agent.studio.compare.${c.direction}`, { pct: Math.abs(c.pct ?? 0), days })}
        </p>
    );
}

/**
 * «Resumen» → «General»: qué hizo el agente, cuánto resolvió solo, por qué pasó chats, cuánto vendió y qué falta
 * enseñarle. Desde la 0.32.0 (C5) el periodo lo elige el resumen (`Summary.tsx`), cada cifra se compara con el periodo
 * anterior (`previous`) y las de chats y ventas abren la bandeja.
 */
export function Overview({
    days,
    onGo,
    review,
}: {
    days: 7 | 30 | 90;
    /** La sección y su parte (o el filtro de la revisión). */
    onGo: (s: StudioSection, sub?: string) => void;
    /** Lo que espera tu respuesta (solo quien administra la bandeja, 0.14.0). */
    review?: ReviewCounts | null;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const perf = useAgentPerformance(workspace.id, days);
    const base = `/w/${workspace.id}/`;
    if (perf.isError) {
        return <ErrorState error={perf.error} onRetry={() => void perf.refetch()} />;
    }
    if (perf.isPending) {
        return (
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                {[0, 1, 2, 3].map((i) => (
                    <Skeleton key={i} className="igr:h-28 igr:rounded-xl" />
                ))}
            </div>
        );
    }
    const p = perf.data;
    const maxReason = Math.max(1, ...p.handoff_reasons.map((r) => r.count));
    const rate = p.resolved_rate === null ? '—' : `${Math.round(p.resolved_rate * 100)} %`;
    const prev = p.previous;
    return (
        <>
            {p.conversations === 0 ? (
                <div className="igr:mb-4 igr:rounded-xl igr:border igr:border-dashed igr:bg-muted/30 igr:p-5 igr:text-center">
                    <Bot className="igr:mx-auto igr:size-6 igr:text-muted-foreground" aria-hidden />
                    <p className="igr:mt-2 igr:text-body igr:font-medium">{t('agent.studio.overview.emptyTitle')}</p>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('agent.studio.overview.emptyBody')}</p>
                    <Button type="button" size="sm" variant="outline" className="igr:mt-3" onClick={() => onGo('probar')}>
                        <FlaskConical aria-hidden />
                        {t('agent.studio.overview.tryIt')}
                    </Button>
                </div>
            ) : null}
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                <Metric
                    icon={MessagesSquare}
                    label={t('agent.studio.overview.conversations')}
                    value={formatNumber(p.conversations, workspace.locale)}
                    hint={t('agent.studio.overview.replies', {
                        count: p.replies,
                    })}
                    to={base + agentInboxLink('attended')}
                    change={<ChangeLine current={p.conversations} previous={prev?.conversations} days={days} />}
                />
                <Metric
                    icon={UserRoundCheck}
                    label={t('agent.studio.overview.resolved')}
                    value={rate}
                    hint={t('agent.studio.overview.resolvedHint', {
                        count: p.resolved_alone,
                    })}
                    tone={p.resolved_rate !== null && p.resolved_rate >= 0.6 ? 'success' : 'default'}
                    change={<ChangeLine current={p.resolved_alone} previous={prev?.resolved_alone} days={days} />}
                />
                <Metric
                    icon={ShoppingCart}
                    label={t('agent.studio.overview.sales')}
                    value={formatMoney(p.sales.revenue, p.sales.currency || workspace.currency, workspace.locale)}
                    hint={t('agent.studio.overview.orders', {
                        count: p.sales.orders,
                    })}
                    to={base + agentInboxLink('sales')}
                    change={<ChangeLine current={Number(p.sales.revenue)} previous={prev ? Number(prev.sales.revenue) : null} days={days} />}
                />
                <Metric
                    icon={Timer}
                    label={t('agent.studio.overview.speed')}
                    value={secondsLabel(p.avg_latency_ms, workspace.locale) ?? '—'}
                    hint={
                        p.cost_usd !== null
                            ? t('agent.studio.overview.cost', {
                                  // En dólares con el formato de la app (0.26.1): «US$ 0,25», no «US$ 0.25».
                                  amount: formatMoney(p.cost_usd, 'USD', workspace.locale),
                              })
                            : t('agent.studio.overview.speedHint')
                    }
                />
            </div>
            <div className="igr:mt-4 igr:grid igr:gap-4 igr:xl:grid-cols-2">
                <StudioCard
                    title={t('agent.studio.overview.reasonsTitle')}
                    description={t('agent.studio.overview.reasonsHelp', {
                        count: p.handoffs,
                    })}
                >
                    {p.handoff_reasons.length === 0 ? (
                        <p className="igr:text-support igr:text-muted-foreground">{t('agent.studio.overview.noHandoffs')}</p>
                    ) : (
                        <ul className="igr:space-y-2.5">
                            {p.handoff_reasons.slice(0, 6).map((r) => (
                                <li key={r.reason}>
                                    <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-support">
                                        <span className="igr:flex igr:items-center igr:gap-1.5">
                                            <Hand className="igr:size-3.5 igr:text-warning" aria-hidden />
                                            {t(`agent.reasons.${reasonKey(r.reason) ?? 'other'}`, {
                                                defaultValue: t('agent.reasons.other'),
                                            })}
                                        </span>
                                        <span className="igr:font-medium igr:tabular-nums">{r.count}</span>
                                    </div>
                                    <div className="igr:mt-1 igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                                        <div
                                            className="igr:h-full igr:rounded-full igr:bg-warning/70"
                                            style={{
                                                width: `${Math.round((r.count / maxReason) * 100)}%`,
                                            }}
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </StudioCard>
                <StudioCard title={t('agent.studio.overview.improveTitle')} description={t('agent.studio.overview.improveHelp')}>
                    {review && reviewTotal(review) === 0 ? (
                        <p className="igr:flex igr:items-center igr:gap-2 igr:rounded-lg igr:bg-success/12 igr:px-3 igr:py-2 igr:text-support igr:text-success">
                            <UserRoundCheck className="igr:size-4 igr:shrink-0" aria-hidden />
                            {t('agent.studio.overview.allClear')}
                        </p>
                    ) : null}
                    <ul className="igr:divide-y igr:text-support">
                        {review && review.orden > 0 ? (
                            <ImproveRow
                                icon={Wand2}
                                count={review.orden}
                                label={t('agent.studio.overview.organize', { count: review.orden })}
                                action={t('agent.studio.overview.review')}
                                onClick={() => onGo('revisar', 'orden')}
                            />
                        ) : null}
                        {(review?.preguntas ?? p.learning?.questions ?? 0) > 0 ? (
                            <ImproveRow
                                icon={CircleHelp}
                                count={review?.preguntas ?? p.learning?.questions ?? 0}
                                label={t('agent.studio.overview.questions', { count: review?.preguntas ?? p.learning?.questions ?? 0 })}
                                action={t('agent.studio.overview.answer')}
                                onClick={() => onGo('revisar', 'preguntas')}
                            />
                        ) : null}
                        <ImproveRow
                            icon={MessageCircleQuestion}
                            count={review?.vacios ?? p.gaps_open}
                            label={t('agent.studio.overview.gaps', {
                                count: review?.vacios ?? p.gaps_open,
                            })}
                            action={t('agent.studio.overview.answer')}
                            onClick={() => onGo('revisar', review ? 'vacios' : 'respuestas')}
                        />
                        <ImproveRow
                            icon={PenLine}
                            count={p.flagged}
                            label={t('agent.studio.overview.flagged', {
                                count: p.flagged,
                            })}
                            action={t('agent.studio.overview.review')}
                            onClick={() => onGo('revisar', 'flagged')}
                        />
                        {p.learning ? (
                            <ImproveRow
                                icon={GraduationCap}
                                count={p.learning.pending}
                                label={
                                    p.learning.pending > 0
                                        ? t('agent.studio.overview.lessonsPending', { count: p.learning.pending })
                                        : t('agent.studio.overview.lessonsLearned', { count: p.learning.learned })
                                }
                                action={t(p.learning.pending > 0 ? 'agent.studio.overview.approve' : 'agent.studio.overview.see')}
                                onClick={() => onGo(p.learning && p.learning.pending > 0 ? 'revisar' : 'conocimiento', 'reglas')}
                                neutral={p.learning.pending === 0}
                            />
                        ) : null}
                        <ImproveRow
                            icon={Repeat}
                            count={p.follow_ups}
                            label={t('agent.studio.overview.followUps', {
                                count: p.follow_ups,
                            })}
                            action={t('agent.studio.overview.configure')}
                            onClick={() => onGo('atiende', 'seguimiento')}
                            neutral
                        />
                    </ul>
                </StudioCard>
            </div>
            {p.procedures && p.procedures.length > 0 ? (
                <StudioCard className="igr:mt-4" title={t('agent.studio.overview.proceduresTitle')} description={t('agent.studio.overview.proceduresHelp', { days })}>
                    <div className="igr:-mx-1 igr:overflow-x-auto">
                        <table className="igr:w-full igr:min-w-[28rem] igr:text-support">
                            <thead>
                                <tr className="igr:text-left igr:text-xs igr:text-muted-foreground">
                                    <th className="igr:px-1 igr:pb-2 igr:font-medium">{t('agent.studio.overview.procedure')}</th>
                                    <th className="igr:px-1 igr:pb-2 igr:text-right igr:font-medium">{t('agent.procedures.stats.chats')}</th>
                                    <th className="igr:px-1 igr:pb-2 igr:text-right igr:font-medium">{t('agent.procedures.stats.handoffs')}</th>
                                    <th className="igr:px-1 igr:pb-2 igr:text-right igr:font-medium">{t('agent.studio.overview.procedureSales')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {p.procedures.map((row) => (
                                    <tr key={row.key} className="igr:border-t">
                                        <td className="igr:px-1 igr:py-2 igr:font-medium">{row.name}</td>
                                        <td className="igr:px-1 igr:py-2 igr:text-right igr:tabular-nums">{formatNumber(row.chats, workspace.locale)}</td>
                                        <td className="igr:px-1 igr:py-2 igr:text-right igr:tabular-nums">{formatNumber(row.handoffs, workspace.locale)}</td>
                                        <td className="igr:px-1 igr:py-2 igr:text-right igr:tabular-nums">
                                            {row.orders > 0 ? formatMoney(row.revenue, p.sales.currency || workspace.currency, workspace.locale) : '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div>
                        <Button type="button" size="sm" variant="outline" onClick={() => onGo('conocimiento', 'procedimientos')}>
                            <ListChecks aria-hidden />
                            {t('agent.studio.overview.seeProcedures')}
                        </Button>
                    </div>
                </StudioCard>
            ) : null}
        </>
    );
}

function ImproveRow({ icon: Icon, count, label, action, onClick, neutral }: { icon: LucideIcon; count: number; label: string; action: string; onClick: () => void; neutral?: boolean }) {
    return (
        <li className="igr:flex igr:items-center igr:gap-3 igr:py-2.5 igr:first:pt-0 igr:last:pb-0">
            <span
                className={cn(
                    'igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg',
                    count > 0 && !neutral ? 'igr:bg-warning/12 igr:text-warning' : 'igr:bg-muted igr:text-muted-foreground',
                )}
            >
                <Icon className="igr:size-4" aria-hidden />
            </span>
            <span className="igr:min-w-0 igr:flex-1">{label}</span>
            <Button type="button" size="sm" variant="ghost" onClick={onClick}>
                {action}
            </Button>
        </li>
    );
}

/* ---- Personalidad ---- */

/** «Personalidad»: nombre y avatar, estilo, trato, emojis, largo, saludo y notas de estilo, con una vista previa. */
export function PersonalitySection({
    s,
    set,
    styleOnly = false,
}: {
    s: AgentSettings;
    set: (patch: Partial<AgentSettings>) => void;
    /** Otro agente (0.23.0): solo el estilo y el saludo (su nombre y su emoji van aparte; las notas del tono son del principal). */
    styleOnly?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const p = s.personality;
    const setP = (patch: Partial<AgentPersonality>) => set({ personality: { ...p, ...patch } });
    const preview = personalityPreview(t, p, s.persona_name?.trim() || null, workspace.name);
    return (
        <>
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
                    {styleOnly ? null : (
                        <StudioCard title={t('agent.studio.personality.identityTitle')} description={t('agent.studio.personality.identityHelp')}>
                            <div className="igr:grid igr:gap-4 igr:sm:grid-cols-[minmax(0,1fr)_auto]">
                                <div>
                                    <Label htmlFor="agent-persona">{t('agent.page.tone.personaName')}</Label>
                                    <Input
                                        id="agent-persona"
                                        className="igr:mt-1.5"
                                        maxLength={40}
                                        placeholder={t('agent.page.tone.personaPlaceholder')}
                                        value={s.persona_name ?? ''}
                                        onChange={(e) => set({ persona_name: e.target.value })}
                                    />
                                    <p className="igr:mt-1.5 igr:text-xs igr:text-muted-foreground">{t('agent.page.tone.personaHelp')}</p>
                                </div>
                            </div>
                            <fieldset>
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.studio.personality.avatar')}</legend>
                                <div className="igr:flex igr:flex-wrap igr:gap-1.5" role="radiogroup" aria-label={t('agent.studio.personality.avatar')}>
                                    {[null, ...AVATARS].map((a) => (
                                        <button
                                            key={a ?? 'none'}
                                            type="button"
                                            role="radio"
                                            aria-checked={(s.avatar ?? null) === a}
                                            aria-label={a ?? t('agent.studio.personality.noAvatar')}
                                            onClick={() => set({ avatar: a })}
                                            className={cn(
                                                'igr:flex igr:size-10 igr:items-center igr:justify-center igr:rounded-xl igr:border igr:bg-card igr:text-xl igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                                (s.avatar ?? null) === a ? 'igr:border-primary igr:bg-brand-soft igr:ring-1 igr:ring-primary' : 'igr:hover:bg-accent',
                                            )}
                                        >
                                            {a ?? <Bot className="igr:size-5 igr:text-muted-foreground" aria-hidden />}
                                        </button>
                                    ))}
                                </div>
                            </fieldset>
                        </StudioCard>
                    )}

                    <StudioCard title={t('agent.studio.personality.styleTitle')} description={t('agent.studio.personality.styleHelp')}>
                        <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2" role="radiogroup" aria-label={t('agent.studio.personality.styleTitle')}>
                            {(['warm', 'professional', 'cheerful', 'direct'] as const).map((style) => (
                                <label
                                    key={style}
                                    className={cn(
                                        'igr:flex igr:cursor-pointer igr:gap-2.5 igr:rounded-lg igr:border igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                        p.style === style ? 'igr:border-primary igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50',
                                    )}
                                >
                                    <input type="radio" name="agent-style" checked={p.style === style} onChange={() => setP({ style })} className="igr:mt-0.5 igr:accent-primary" />
                                    <span>
                                        <span className="igr:block igr:text-support igr:font-medium">{t(`agent.studio.personality.styles.${style}`)}</span>
                                        <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(`agent.studio.personality.stylesHelp.${style}`)}</span>
                                    </span>
                                </label>
                            ))}
                        </div>
                        <div className="igr:space-y-3">
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                <p className="igr:text-support igr:font-medium">{t('agent.studio.personality.address')}</p>
                                <SegmentedControl
                                    size="sm"
                                    label={t('agent.studio.personality.address')}
                                    value={p.address}
                                    onChange={(address) => setP({ address })}
                                    options={(['tu', 'usted'] as const).map((v) => ({
                                        value: v,
                                        label: t(`agent.studio.personality.addresses.${v}`),
                                    }))}
                                />
                            </div>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                <p className="igr:text-support igr:font-medium">{t('agent.studio.personality.emojis')}</p>
                                <SegmentedControl
                                    size="sm"
                                    label={t('agent.studio.personality.emojis')}
                                    value={p.emojis}
                                    onChange={(emojis) => setP({ emojis })}
                                    options={(['none', 'few', 'some'] as const).map((v) => ({
                                        value: v,
                                        label: t(`agent.studio.personality.emojiLevels.${v}`),
                                    }))}
                                />
                            </div>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                <p className="igr:text-support igr:font-medium">{t('agent.studio.personality.length')}</p>
                                <SegmentedControl
                                    size="sm"
                                    label={t('agent.studio.personality.length')}
                                    value={p.length}
                                    onChange={(length) => setP({ length })}
                                    options={(['short', 'normal', 'detailed'] as const).map((v) => ({
                                        value: v,
                                        label: t(`agent.studio.personality.lengths.${v}`),
                                    }))}
                                />
                            </div>
                        </div>
                    </StudioCard>

                    <StudioCard title={t('agent.studio.personality.wordsTitle')} description={t('agent.studio.personality.wordsHelp')}>
                        <div>
                            <Label htmlFor="agent-greeting">{t('agent.studio.personality.greeting')}</Label>
                            <Input
                                id="agent-greeting"
                                className="igr:mt-1.5"
                                maxLength={200}
                                placeholder={t('agent.studio.personality.greetingPlaceholder', { name: workspace.name })}
                                value={p.greeting ?? ''}
                                onChange={(e) => setP({ greeting: e.target.value })}
                            />
                        </div>
                        {styleOnly ? null : (
                        <div>
                            <Label htmlFor="agent-tone">{t('agent.studio.personality.notes')}</Label>
                            <Input
                                id="agent-tone"
                                className="igr:mt-1.5"
                                maxLength={255}
                                placeholder={t('agent.studio.personality.notesPlaceholder')}
                                value={s.tone ?? ''}
                                onChange={(e) => set({ tone: e.target.value })}
                            />
                            <p className="igr:mt-1.5 igr:text-xs igr:text-muted-foreground">{t('agent.studio.personality.notesHelp')}</p>
                        </div>
                        )}
                    </StudioCard>
                </div>
                <aside className="igr:xl:sticky igr:xl:top-4" aria-label={t('agent.studio.personality.previewTitle')}>
                    <StudioCard title={t('agent.studio.personality.previewTitle')} description={t('agent.studio.personality.previewHelp')}>
                        <div className="igr-chat-bg-dots igr:space-y-2 igr:rounded-xl igr:border igr:p-3 igr:text-[13px] igr:leading-5">
                            <div className="igr:flex">
                                <p className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:shadow-xs">{t('agent.studio.personality.previewCustomer')}</p>
                            </div>
                            <div className="igr:flex igr:justify-end">
                                <div className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-br-md igr:border igr:border-violet-200 igr:bg-violet-50 igr:px-3 igr:py-2 igr:shadow-xs igr:dark:border-violet-400/25 igr:dark:bg-violet-400/10">
                                    <p className="igr:mb-0.5 igr:flex igr:items-center igr:gap-1 igr:text-[11px] igr:font-medium igr:text-violet-700 igr:dark:text-violet-200">
                                        <span aria-hidden>{s.avatar ?? '🤖'}</span>
                                        {s.persona_name?.trim() || t('agent.studio.personality.previewName')}
                                    </p>
                                    <p className="igr:whitespace-pre-wrap">{preview}</p>
                                </div>
                            </div>
                        </div>
                        <p className="igr:text-xs igr:text-muted-foreground">{t('agent.studio.personality.previewNote')}</p>
                    </StudioCard>
                </aside>
            </div>
        </>
    );
}

/* ---- Instrucciones y habilidades ---- */

const SKILL_ICON: Record<AgentSkill, LucideIcon> = {
    products: Search,
    cart: ShoppingCart,
    orders: Truck,
    loyalty: Gift,
    booking: CalendarCheck,
    qualification: ListChecks,
    quotes: Calculator,
    knowledge: BookOpen,
};

/** «Habilidades» (en «Cómo atiende», 0.14.0): lo que puede hacer en el chat; pasar a una persona siempre está. */
export function SkillsCard({ s, set, store, services, bookings }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void; store: boolean; services: boolean; bookings: boolean }) {
    const { t } = useTranslation();
    return (
        <StudioCard title={t('agent.studio.skills.title')} description={t('agent.studio.skills.help')}>
            <ul className="igr:divide-y">
                {visibleSkills({ store, services, bookings }).map((skill) => {
                    const Icon = SKILL_ICON[skill];
                    return (
                        <li key={skill} className="igr:flex igr:items-start igr:gap-3 igr:py-3 igr:first:pt-0 igr:last:pb-0">
                            <span className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted igr:text-muted-foreground">
                                <Icon className="igr:size-4" aria-hidden />
                            </span>
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-support igr:font-medium">{t(`agent.studio.skills.items.${skill}.title`)}</p>
                                <p className="igr:text-xs igr:text-muted-foreground">{t(`agent.studio.skills.items.${skill}.help`)}</p>
                            </div>
                            <Switch
                                checked={s.skills[skill]}
                                onCheckedChange={(v) =>
                                    set({
                                        skills: {
                                            ...s.skills,
                                            [skill]: v,
                                        },
                                    })
                                }
                                aria-label={t(`agent.studio.skills.items.${skill}.title`)}
                            />
                        </li>
                    );
                })}
                <li className="igr:flex igr:items-start igr:gap-3 igr:py-3 igr:last:pb-0">
                    <span className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-warning/12 igr:text-warning">
                        <Hand className="igr:size-4" aria-hidden />
                    </span>
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:text-support igr:font-medium">{t('agent.studio.skills.handoffTitle')}</p>
                        <p className="igr:text-xs igr:text-muted-foreground">{t('agent.studio.skills.handoffHelp')}</p>
                    </div>
                    <span className="igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.studio.skills.always')}</span>
                </li>
            </ul>
        </StudioCard>
    );
}

/* ---- Seguimiento ---- */

/** «Seguimiento»: si el cliente deja de responder, la IA retoma la conversación (una o dos veces, de día). */
export function FollowUpSection({ s, set }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void }) {
    const { t } = useTranslation();
    const f = s.follow_up;
    const setF = (patch: Partial<AgentSettings['follow_up']>) => set({ follow_up: { ...f, ...patch } });
    return (
        <>
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                <StudioCard>
                    <Switch checked={f.enabled} onCheckedChange={(enabled) => setF({ enabled })} label={t('agent.studio.followUp.enable')} description={t('agent.studio.followUp.enableHelp')} />
                    <fieldset disabled={!f.enabled} className="igr:grid igr:gap-4 igr:disabled:opacity-60 igr:sm:grid-cols-2">
                        <div>
                            <Label htmlFor="agent-follow-hours">{t('agent.studio.followUp.after')}</Label>
                            <Select
                                id="agent-follow-hours"
                                className="igr:mt-1.5"
                                value={String(f.after_hours)}
                                onChange={(e) =>
                                    setF({
                                        after_hours: Number(e.target.value),
                                    })
                                }
                            >
                                {[1, 2, 4, 8, 12, 20].map((h) => (
                                    <option key={h} value={h}>
                                        {t('agent.studio.followUp.hours', {
                                            count: h,
                                        })}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div>
                            <Label htmlFor="agent-follow-max">{t('agent.studio.followUp.max')}</Label>
                            <Select id="agent-follow-max" className="igr:mt-1.5" value={String(f.max)} onChange={(e) => setF({ max: Number(e.target.value) })}>
                                {[1, 2].map((n) => (
                                    <option key={n} value={n}>
                                        {t('agent.studio.followUp.times', {
                                            count: n,
                                        })}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    </fieldset>
                    <ul className="igr:space-y-1.5 igr:rounded-lg igr:bg-muted/50 igr:p-3 igr:text-support">
                        {(['ai', 'daytime', 'window', 'decides', 'stops'] as const).map((k) => (
                            <li key={k} className="igr:flex igr:gap-2">
                                <span className="igr:mt-2 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" aria-hidden />
                                {t(`agent.studio.followUp.rules.${k}`)}
                            </li>
                        ))}
                    </ul>
                </StudioCard>
                <StudioCard title={t('agent.studio.followUp.exampleTitle')}>
                    <div className="igr-chat-bg-dots igr:space-y-2 igr:rounded-xl igr:border igr:p-3 igr:text-[13px] igr:leading-5">
                        <div className="igr:flex igr:justify-end">
                            <p className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-br-md igr:border igr:border-violet-200 igr:bg-violet-50 igr:px-3 igr:py-2 igr:dark:border-violet-400/25 igr:dark:bg-violet-400/10">
                                {t('agent.studio.followUp.exampleBefore')}
                            </p>
                        </div>
                        <p className="igr:text-center igr:text-[11px] igr:text-muted-foreground">
                            {t('agent.studio.followUp.exampleGap', {
                                count: f.after_hours,
                            })}
                        </p>
                        <div className="igr:flex igr:justify-end">
                            <p className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-br-md igr:border igr:border-violet-200 igr:bg-violet-50 igr:px-3 igr:py-2 igr:dark:border-violet-400/25 igr:dark:bg-violet-400/10">
                                {t('agent.studio.followUp.exampleAfter')}
                            </p>
                        </div>
                    </div>
                    <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                        <Coins className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                        {t('agent.studio.followUp.costNote')}
                    </p>
                </StudioCard>
            </div>
        </>
    );
}
