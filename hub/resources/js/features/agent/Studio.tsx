import {
    BarChart3,
    BookOpen,
    Bot,
    CalendarCheck,
    CircleHelp,
    Clock,
    Coins,
    FlaskConical,
    Wand2,
    Gift,
    GraduationCap,
    Hand,
    Inbox,
    ListChecks,
    MessageCircleQuestion,
    MessagesSquare,
    Palette,
    PenLine,
    Repeat,
    Search,
    ShoppingCart,
    Sparkles,
    Timer,
    Truck,
    UserRoundCheck,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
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
import { AVATARS, type ReviewCounts, type StudioSection, personalityPreview, reasonKey, reviewTotal, secondsLabel, visibleSkills } from './logic';
import { type AgentPersonality, type AgentSettings, type AgentSkill } from './types';

/* El estudio del agente con IA (0.10.0): navegación por secciones y las secciones nuevas. */

const SECTION_ICON: Record<StudioSection, LucideIcon> = {
    resumen: BarChart3,
    revisar: Inbox,
    conocimiento: BookOpen,
    atiende: MessagesSquare,
    aprendizaje: GraduationCap,
    probar: FlaskConical,
    revision: MessageCircleQuestion,
};

/** Los íconos de las partes de cada sección (0.14.0). */
export const PART_ICON: Record<string, LucideIcon> = {
    todo: Inbox,
    preguntas: CircleHelp,
    orden: Wand2,
    reglas: GraduationCap,
    vacios: MessageCircleQuestion,
    biblioteca: BookOpen,
    instrucciones: ListChecks,
    personalidad: Palette,
    horario: Clock,
    avisos: Hand,
    habilidades: Sparkles,
    seguimiento: Repeat,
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

function Metric({ icon: Icon, label, value, hint, tone = 'default' }: { icon: LucideIcon; label: string; value: ReactNode; hint?: ReactNode; tone?: 'default' | 'success' | 'warning' }) {
    return (
        <div className="igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:font-medium igr:text-muted-foreground">
                <Icon className="igr:size-3.5" aria-hidden />
                {label}
            </p>
            <p className={cn('igr:mt-1.5 igr:text-2xl igr:font-semibold igr:tracking-tight igr:tabular-nums', tone === 'success' && 'igr:text-success', tone === 'warning' && 'igr:text-warning')}>{value}</p>
            {hint ? <p className="igr:mt-0.5 igr:text-xs igr:text-muted-foreground">{hint}</p> : null}
        </div>
    );
}

/** «Resumen»: qué hizo el agente, cuánto resolvió solo, por qué pasó chats, cuánto vendió y qué falta enseñarle. */
export function Overview({
    days,
    onDays,
    onGo,
    review,
}: {
    days: 7 | 30 | 90;
    onDays: (d: 7 | 30 | 90) => void;
    /** La sección y su parte (o el filtro de la revisión). */
    onGo: (s: StudioSection, sub?: string) => void;
    /** Lo que espera tu respuesta (solo quien administra la bandeja, 0.14.0). */
    review?: ReviewCounts | null;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const perf = useAgentPerformance(workspace.id, days);
    const period = (
        <SegmentedControl
            size="sm"
            label={t('agent.studio.overview.period')}
            value={String(days) as '7' | '30' | '90'}
            onChange={(v) => onDays(Number(v) as 7 | 30 | 90)}
            options={(['7', '30', '90'] as const).map((d) => ({
                value: d,
                label: t('agent.studio.overview.days', { count: Number(d) }),
            }))}
        />
    );
    if (perf.isError) {
        return (
            <>
                <SectionHeader section="resumen">{period}</SectionHeader>
                <ErrorState error={perf.error} onRetry={() => void perf.refetch()} />
            </>
        );
    }
    if (perf.isPending) {
        return (
            <>
                <SectionHeader section="resumen">{period}</SectionHeader>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                    {[0, 1, 2, 3].map((i) => (
                        <Skeleton key={i} className="igr:h-28 igr:rounded-xl" />
                    ))}
                </div>
            </>
        );
    }
    const p = perf.data;
    const maxReason = Math.max(1, ...p.handoff_reasons.map((r) => r.count));
    const rate = p.resolved_rate === null ? '—' : `${Math.round(p.resolved_rate * 100)} %`;
    return (
        <>
            <SectionHeader section="resumen">{period}</SectionHeader>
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
                />
                <Metric
                    icon={UserRoundCheck}
                    label={t('agent.studio.overview.resolved')}
                    value={rate}
                    hint={t('agent.studio.overview.resolvedHint', {
                        count: p.resolved_alone,
                    })}
                    tone={p.resolved_rate !== null && p.resolved_rate >= 0.6 ? 'success' : 'default'}
                />
                <Metric
                    icon={ShoppingCart}
                    label={t('agent.studio.overview.sales')}
                    value={formatMoney(p.sales.revenue, p.sales.currency || workspace.currency, workspace.locale)}
                    hint={t('agent.studio.overview.orders', {
                        count: p.sales.orders,
                    })}
                />
                <Metric
                    icon={Timer}
                    label={t('agent.studio.overview.speed')}
                    value={secondsLabel(p.avg_latency_ms, workspace.locale) ?? '—'}
                    hint={
                        p.cost_usd !== null
                            ? t('agent.studio.overview.cost', {
                                  amount: p.cost_usd.toFixed(2),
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
                            onClick={() => onGo(review ? 'revisar' : 'revision', review ? 'vacios' : undefined)}
                        />
                        <ImproveRow
                            icon={PenLine}
                            count={p.flagged}
                            label={t('agent.studio.overview.flagged', {
                                count: p.flagged,
                            })}
                            action={t('agent.studio.overview.review')}
                            onClick={() => onGo('revision', 'flagged')}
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
export function PersonalitySection({ s, set }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const p = s.personality;
    const setP = (patch: Partial<AgentPersonality>) => set({ personality: { ...p, ...patch } });
    const preview = personalityPreview(t, p, s.persona_name?.trim() || null, workspace.name);
    return (
        <>
            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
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
    knowledge: BookOpen,
};

/** Ideas de instrucciones para empezar (un clic las agrega). */
const INSTRUCTION_EXAMPLES = ['valuation', 'deliveryTimes', 'wholesale', 'competition', 'city', 'transfers'] as const;

/** «Instrucciones» (en «Lo que sabe», 0.14.0): lo que el negocio le pide siempre, con ideas para empezar. */
export function InstructionsCard({ s, set, error }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void; error?: string }) {
    const { t } = useTranslation();
    const text = s.instructions ?? '';
    const add = (line: string) =>
        set({
            instructions: text.trim() === '' ? line : `${text.trimEnd()}\n${line}`,
        });
    const exampleList = INSTRUCTION_EXAMPLES.map((k) => t(`agent.studio.instructions.examples.${k}`));
    return (
        <StudioCard title={t('agent.studio.instructions.title')} description={t('agent.studio.instructions.help')}>
            <div>
                <Label htmlFor="agent-instructions" className="igr:sr-only">
                    {t('agent.studio.instructions.title')}
                </Label>
                <textarea
                    id="agent-instructions"
                    rows={7}
                    maxLength={2000}
                    value={text}
                    onChange={(e) => set({ instructions: e.target.value })}
                    placeholder={t('agent.studio.instructions.placeholder')}
                    className="igr:block igr:w-full igr:rounded-lg igr:border igr:border-input igr:bg-background igr:px-3 igr:py-2 igr:text-support igr:leading-6 igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                    aria-describedby="agent-instructions-count"
                    aria-invalid={error !== undefined}
                />
                <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                    <p className="igr:text-xs igr:text-muted-foreground">{t('agent.studio.instructions.rulesWin')}</p>
                    <p id="agent-instructions-count" className={cn('igr:text-xs igr:tabular-nums', text.length > 1800 ? 'igr:text-warning' : 'igr:text-muted-foreground')}>
                        {t('agent.studio.instructions.count', {
                            count: text.length,
                            max: 2000,
                        })}
                    </p>
                </div>
                {error ? <p className="igr:mt-1 igr:text-xs igr:text-destructive">{error}</p> : null}
            </div>
            {exampleList.length > 0 ? (
                <div>
                    <p className="igr:mb-1.5 igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.studio.instructions.examplesTitle')}</p>
                    <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {exampleList.map((e) => (
                            <Button
                                key={e}
                                type="button"
                                size="sm"
                                variant="outline"
                                className="igr:h-auto igr:min-h-7 igr:rounded-full igr:py-1 igr:text-left igr:whitespace-normal"
                                disabled={text.includes(e)}
                                onClick={() => add(e)}
                            >
                                <Sparkles aria-hidden />
                                {e}
                            </Button>
                        ))}
                    </div>
                </div>
            ) : null}
        </StudioCard>
    );
}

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
