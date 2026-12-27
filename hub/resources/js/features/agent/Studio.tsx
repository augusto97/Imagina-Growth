import {
    BarChart3,
    BotMessageSquare,
    BookOpen,
    Bot,
    Cable,
    Calculator,
    CalendarCheck,
    ChevronRight,
    CircleCheck,
    CircleHelp,
    Clock,
    FlaskConical,
    Gauge,
    History,
    MessageSquareHeart,
    MessageSquareQuote,
    MessageSquareWarning,
    Wand2,
    Gift,
    GraduationCap,
    Hand,
    HandCoins,
    Inbox,
    LifeBuoy,
    Mail,
    ListChecks,
    MessageCircleQuestion,
    MessagesSquare,
    Palette,
    Paperclip,
    PenLine,
    Plug,
    Repeat,
    Search,
    ShoppingCart,
    Sparkles,
    Tags,
    Truck,
    UsersRound,
    type LucideIcon,
} from 'lucide-react';
import type { TFunction } from 'i18next';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_LINK, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { EmptyState } from '@/components/ui/empty-state';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { HelpTip } from '@/components/ui/help-tip';
import { ScrollArrows } from '@/components/ui/hscroll';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { Switch } from '@/components/ui/switch';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { TOUCH_TALL } from '@/components/ui/touch';
import { DetailSheet } from '@/features/home/DetailSheet';
import { formatDuration } from '@/features/inbox/lib';
import { exampleFacts, speaksServices } from '@/features/onboarding/flow';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { useRadioGroup } from '@/hooks/useRadioGroup';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatChange, formatMoney, formatNumber, formatPercent, formatPoints } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { sellsByChat, websCan } from '@/lib/webs';
import { useAgentPerformance } from './api';
import type { Friction } from './frictions';
import { AVATARS, type ReviewCounts, type StudioSection, agentInboxLink, periodChange, personalityPreview, handoffReasons, secondsLabel, sentenceCase, visibleSkills } from './logic';
import { OwnPermissionLine } from './permissions/OwnPermissionLine';
import { type AgentPerformance, type AgentPersonality, type AgentSettings, type AgentSkill } from './types';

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
    conectar: Cable,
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
    ayuda: LifeBuoy,
    personalidad: Palette,
    comentarios: MessageSquareHeart,
    correo: Mail,
    horario: Clock,
    avisos: Hand,
    habilidades: Sparkles,
    acciones: Plug,
    cobros: HandCoins,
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

/**
 * La navegación del estudio: una columna en el escritorio y, por debajo de `lg`, una fila de pestañas que trae a la vista la sección
 * abierta (C33, 0.84.0: en «Pruébalo» no se veía ninguna marcada). Solo nombres: para qué sirve cada una se lee al abrirla.
 */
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
    const { ref, start, end, scrollByPage, fade } = useHorizontalScroll<HTMLUListElement>('[aria-current="page"]');
    return (
        <nav aria-label={t('agent.studio.navLabel')} className="igr:relative igr:min-w-0 igr:lg:sticky igr:lg:top-4">
            <ul
                ref={ref}
                className={cn(
                    'igr:flex igr:gap-1 igr:overflow-x-auto igr:shadow-[inset_0_-1px_0_var(--border)] igr:scrollbar-none igr:lg:flex-col igr:lg:gap-0.5 igr:lg:overflow-visible igr:lg:shadow-none',
                    fade,
                )}
            >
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
                                    'igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:px-3 igr:py-2 igr:text-left igr:text-support igr:font-medium igr:whitespace-nowrap igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset igr:lg:rounded-md',
                                    'igr:max-lg:gap-1.5 igr:max-lg:border-b-2',
                                    TOUCH_TALL,
                                    active
                                        ? 'igr:text-foreground igr:max-lg:border-primary igr:lg:bg-brand-soft igr:lg:text-brand-soft-foreground'
                                        : 'igr:text-muted-foreground igr:hover:text-foreground igr:max-lg:border-transparent igr:lg:hover:bg-accent',
                                )}
                            >
                                <Icon className="igr:size-4 igr:shrink-0 igr:max-lg:hidden" aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1">{t(`agent.studio.sections.${s}.title`)}</span>
                                {(badges[s] ?? 0) > 0 ? (
                                    <span className="igr:flex igr:h-5 igr:min-w-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-primary igr:px-1.5 igr:text-caption igr:font-semibold igr:text-primary-foreground igr:tabular-nums">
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

/**
 * El encabezado de una sección del estudio (`agent.studio.sections.<clave>`): su nombre y una frase; lo demás (`more`), en el «?»
 * (0.84.0). En el celular el nombre lo dice la pestaña marcada y aquí queda solo para el lector de pantalla.
 */
export function SectionHeader({ section, description, children }: { section: StudioSection; description?: string; children?: ReactNode }) {
    const { t } = useTranslation();
    const name = t(`agent.studio.sections.${section}.title`);
    const more = description === undefined ? t(`agent.studio.sections.${section}.more`, { defaultValue: '' }) : '';
    return (
        <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2.5">
            <div className="igr:min-w-0 igr:flex-1 igr:basis-64">
                <h2 className="igr:text-section igr:font-semibold igr:max-lg:sr-only">{name}</h2>
                {/* `text-pretty`: el «?» no se queda solo en un renglón. */}
                <p className="igr:max-w-prose igr:text-support igr:text-pretty igr:text-muted-foreground igr:lg:mt-0.5">
                    {description ?? t(`agent.studio.sections.${section}.description`)}
                    {more !== '' ? <HelpTip content={more} label={t('agent.studio.sectionHelp', { section: name })} className="igr:ml-1.5 igr:align-[-2px]" /> : null}
                </p>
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
                    <h3 className="igr:text-heading igr:font-semibold">{title}</h3>
                    {description ? <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{description}</p> : null}
                </div>
            ) : null}
            {children}
        </section>
    );
}

/* ---- Resumen: el desempeño ---- */

/** Una cifra que abre sus chats en la bandeja (0.32.0, C5): la tarjeta entera es el enlace. */
function StatLink({ to, children }: { to: string; children: ReactNode }) {
    return (
        <Link to={to} className={cn('igr:block igr:min-w-0 igr:rounded-xl igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:[&>div]:h-full', CARD_LINK)}>
            {children}
        </Link>
    );
}

/** De a dos hasta que las cuatro caben con su nombre completo (el estudio deja menos ancho que otras pantallas). */
export const STUDIO_STATS = 'igr:lg:grid-cols-2 igr:xl:grid-cols-4';

/** Lo que falta por hacer (`action` la abre) o un dato del periodo. */
interface ImproveItem {
    key: string;
    icon: LucideIcon;
    label: string;
    action?: string;
    onClick?: () => void;
    /** Un dato: no espera nada de ti. */
    fact?: boolean;
}

/**
 * «Resumen» → «General»: qué hizo el agente, cuánto resolvió solo, por qué pasó chats, cuánto vendió y qué falta
 * enseñarle. Desde la 0.32.0 (C5) el periodo lo elige el resumen (`Summary.tsx`), cada cifra se compara con el periodo
 * anterior (`previous`) y las de chats y ventas abren la bandeja. Desde la 0.84.0 un cero no ocupa un renglón y a quien no
 * administra la bandeja no se le ofrece lo que no puede abrir.
 */
export function Overview({
    days,
    onGo,
    review,
    aiReady,
    told = [],
    waiting = false,
}: {
    days: 7 | 30 | 90;
    /** La sección y su parte (o el filtro de la revisión). */
    onGo: (s: StudioSection, sub?: string) => void;
    /** Lo que espera tu respuesta (solo quien administra la bandeja, 0.14.0). */
    review?: ReviewCounts | null;
    aiReady: boolean;
    /** Lo que ya se dice arriba en «Lo que más te frena» (0.89.0): aquí no se repite. */
    told?: Friction[];
    /** Lo de arriba todavía no llega. */
    waiting?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const perf = useAgentPerformance(workspace.id, days);
    const [casesOpen, setCasesOpen] = useState(false);
    const manages = workspace.abilities.includes('manageInbox');
    // La lista trae los chats de todos: la abre quien ve los tableros y la bandeja (0.94.0). A los demás les queda la cifra.
    const seesCases = workspace.abilities.includes('viewDashboards') && workspace.abilities.includes('useInbox');
    const base = `/w/${workspace.id}/`;
    if (blockedByError(perf)) {
        return <ErrorState error={perf.error} onRetry={() => void perf.refetch()} />;
    }
    if (perf.isPending || waiting) {
        return (
            <StatGrid className={STUDIO_STATS}>
                {[0, 1, 2, 3].map((i) => (
                    <StatCardSkeleton key={i} />
                ))}
            </StatGrid>
        );
    }
    const p = perf.data;
    const prev = p.previous;
    const quiet = p.conversations === 0 && p.handoffs === 0 && p.sales.orders === 0;
    const todo = improvements(t, p, review, manages, told, onGo);
    const facts = periodFacts(t, p, workspace.locale, manages, onGo, seesCases ? () => setCasesOpen(true) : undefined);
    const vs = t('agent.studio.overview.vs');
    // Sin un periodo anterior con qué comparar, debajo va lo que explica la cifra.
    const compared = (current: number, previous: number | null | undefined, hint: string) => {
        const { pct } = periodChange(current, previous);
        return pct === null ? { hint } : { change: pct / 100, changeLabel: formatChange(pct / 100, workspace.locale), compareLabel: vs };
    };
    const reasons = handoffReasons(p.handoff_reasons);
    const explained = p.handoffs > 0 && reasons.some((r) => r.key !== 'other');
    // «Todo está al día» solo si de verdad no falta nada: con algo por atender arriba, sin más que decir, la tarjeta no sale (0.89.0).
    const clear = todo.length === 0 && told.length === 0;
    const improve = clear || todo.length + facts.length > 0;
    const points = p.resolved_rate !== null && prev?.resolved_rate != null ? p.resolved_rate - prev.resolved_rate : null;
    return (
        <>
            <StaleLine query={perf} />
            {aiReady && manages && p.follow_up && !p.follow_up.enabled && (p.follow_up.waiting ?? 0) > 0 ? (
                <Callout
                    tone="brand"
                    icon={Repeat}
                    className="igr:mb-4"
                    title={t('agent.studio.overview.followUpInvite', { count: p.follow_up.waiting ?? 0 })}
                    action={
                        <Button type="button" size="sm" onClick={() => onGo('atiende', 'seguimiento')}>
                            {t('agent.studio.overview.followUpInviteAction')}
                        </Button>
                    }
                >
                    {t('agent.studio.overview.followUpInviteBody')}
                </Callout>
            ) : null}
            {quiet ? (
                <EmptyState
                    illustration="conversations"
                    title={t('agent.studio.overview.emptyTitle')}
                    description={t('agent.studio.overview.emptyBody')}
                    action={
                        manages ? (
                            <Button type="button" onClick={() => onGo('probar')}>
                                <FlaskConical aria-hidden />
                                {t('agent.studio.overview.tryIt')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <StatGrid className={STUDIO_STATS}>
                    <StatLink to={base + agentInboxLink('attended')}>
                        <StatCard
                            label={t('agent.studio.overview.conversations')}
                            value={formatNumber(p.conversations, workspace.locale)}
                            {...compared(p.conversations, prev?.conversations, t('agent.studio.overview.replies', { count: p.replies }))}
                        />
                    </StatLink>
                    <StatCard
                        label={t('agent.studio.overview.resolved')}
                        value={p.resolved_rate === null ? '—' : formatPercent(p.resolved_rate, workspace.locale)}
                        change={points}
                        changeLabel={points === null ? undefined : t('common.changePoints', { points: formatPoints(points * 100, workspace.locale, 0) })}
                        compareLabel={vs}
                        hint={points === null ? t('agent.studio.overview.resolvedHint', { count: p.conversations - (p.ended_in_case ?? 0), alone: formatNumber(p.resolved_alone, workspace.locale) }) : undefined}
                    />
                    <StatLink to={base + agentInboxLink('sales')}>
                        <StatCard
                            label={t('agent.studio.overview.sales')}
                            value={formatMoney(p.sales.revenue, p.sales.currency || workspace.currency, workspace.locale)}
                            {...compared(Number(p.sales.revenue), prev ? Number(prev.sales.revenue) : null, t('agent.studio.overview.orders', { count: p.sales.orders }))}
                        />
                    </StatLink>
                    <StatCard label={t('agent.studio.overview.speed')} value={secondsLabel(p.avg_latency_ms, workspace.locale) ?? '—'} hint={t('agent.studio.overview.speedHint')} />
                </StatGrid>
            )}
            {(quiet && todo.length === 0) || !(explained || improve) ? null : (
                <div className={cn('igr:mt-4 igr:grid igr:items-start igr:gap-4', explained && improve && 'igr:xl:grid-cols-2')}>
                    {explained ? <HandoffReasons reasons={reasons} handoffs={p.handoffs} /> : null}
                    {improve ? (
                        <Card className="igr:overflow-hidden">
                            <CardHeading as="h3" title={t('agent.studio.overview.improveTitle')} description={todo.length > 0 ? t('agent.studio.overview.improveHelp') : undefined} />
                            {clear ? (
                                <p className="igr:-mt-3 igr:flex igr:items-center igr:gap-2 igr:px-4 igr:pb-4 igr:text-support igr:text-muted-foreground igr:sm:-mt-4 igr:sm:px-5 igr:sm:pb-5">
                                    <CircleCheck className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                                    {t('agent.studio.overview.allClear')}
                                </p>
                            ) : null}
                            {todo.length + facts.length > 0 ? (
                                <ul className={CARD_ROWS}>
                                    {[...todo, ...facts].map((item) => (
                                        <ImproveRow key={item.key} item={item} />
                                    ))}
                                </ul>
                            ) : null}
                        </Card>
                    ) : null}
                </div>
            )}
            <DetailSheet
                ws={workspace.id}
                base={`/w/${workspace.id}`}
                metric={casesOpen ? 'ended_in_case' : null}
                period={`last${days}`}
                can={{ open_chats: true, open_sales: false, see_names: false, manage_agent: manages }}
                onClose={() => setCasesOpen(false)}
            />
            {p.team_questions && p.team_questions.asked > 0 ? <TeamQuestions q={p.team_questions} onSetUp={manages ? () => onGo('atiende', 'avisos') : undefined} /> : null}
            {p.procedures && p.procedures.length > 0 ? (
                <Card className="igr:mt-4 igr:overflow-hidden">
                    <CardHeading
                        as="h3"
                        title={t('agent.studio.overview.proceduresTitle')}
                        description={t('agent.studio.overview.proceduresHelp', { days })}
                        action={
                            manages ? (
                                <Button type="button" size="sm" variant="outline" onClick={() => onGo('conocimiento', 'procedimientos')}>
                                    {t('agent.studio.overview.seeProcedures')}
                                </Button>
                            ) : undefined
                        }
                    />
                    <Table aria-label={t('agent.studio.overview.proceduresTitle')} className="igr:border-t">
                        <THead>
                            <TR>
                                <TH>{t('agent.studio.overview.procedure')}</TH>
                                <TH className="igr:text-right">{t('agent.procedures.stats.chats')}</TH>
                                <TH className="igr:text-right">{t('agent.procedures.stats.handoffs')}</TH>
                                <TH className="igr:text-right">{t('agent.studio.overview.procedureSales')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {p.procedures.map((row) => (
                                <TR key={row.key}>
                                    <TD className="igr:font-medium">{row.name}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatNumber(row.chats, workspace.locale)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatNumber(row.handoffs, workspace.locale)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{row.orders > 0 ? formatMoney(row.revenue, p.sales.currency || workspace.currency, workspace.locale) : '—'}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </Card>
            ) : null}
        </>
    );
}

/** Lo que espera a alguien, de lo más importante a lo menos; lo que está en cero no sale, y lo que ya se dice arriba (`told`) no se repite. */
function improvements(t: TFunction, p: AgentPerformance, review: ReviewCounts | null | undefined, manages: boolean, told: Friction[], onGo: (s: StudioSection, sub?: string) => void): ImproveItem[] {
    const row = (key: string, icon: LucideIcon, count: number, label: string, action: string, sub: string) =>
        count > 0 ? [{ key, icon, label: t(`agent.studio.overview.${label}`, { count }), action: t(`agent.studio.overview.${action}`), onClick: () => onGo('revisar', sub) }] : [];
    const flagged = row('flagged', PenLine, p.flagged, 'flagged', 'review', 'flagged');
    // Quien no administra la bandeja revisa respuestas; lo demás lo decide quien administra.
    if (!manages) return flagged;
    const above = (kind: Friction['kind']) => told.filter((f) => f.kind === kind).length;
    const failing = (p.actions_failing ?? 0) - above('action');
    const asked = above('unknown');
    const questions = (review?.preguntas ?? p.learning?.questions ?? 0) - asked;
    return [
        // El sistema del negocio no contesta bien (0.87.0): ahora mismo el agente no puede hacer eso.
        ...(failing > 0
            ? [{ key: 'actions', icon: Plug, label: t('agent.studio.overview.actionsFailing', { count: failing }), action: t('agent.studio.overview.review'), onClick: () => onGo('atiende', 'acciones') }]
            : []),
        ...row('orden', Wand2, review?.orden ?? 0, 'organize', 'review', 'orden'),
        ...row('preguntas', CircleHelp, questions, 'questions', 'answer', 'preguntas').map((item) => (asked > 0 ? { ...item, label: t('agentFrictions.more', { count: questions }) } : item)),
        ...row('reglas', GraduationCap, review?.reglas ?? p.learning?.pending ?? 0, 'lessonsPending', 'approve', 'reglas'),
        ...row('procedimientos', ListChecks, review?.procedimientos ?? 0, 'proceduresPending', 'approve', 'procedimientos'),
        ...row('experiencia', MessageSquareWarning, review?.experiencia ?? 0, 'experience', 'review', 'experiencia'),
        ...row('vacios', MessageCircleQuestion, review?.vacios ?? p.gaps_open, 'gaps', 'answer', 'vacios'),
        ...flagged,
    ];
}

/** Lo que hizo en el periodo además de responder: aprendió del equipo y retomó chats. */
function periodFacts(t: TFunction, p: AgentPerformance, locale: string, manages: boolean, onGo: (s: StudioSection, sub?: string) => void, onCases?: () => void): ImproveItem[] {
    const facts: ImproveItem[] = [];
    const cases = p.ended_in_case ?? 0;
    if (cases > 0) {
        facts.push({
            key: 'cases',
            icon: LifeBuoy,
            label: t('agent.studio.overview.endedInCase', { count: cases }),
            fact: true,
            ...(onCases ? { action: t('agent.studio.overview.see'), onClick: onCases } : {}),
        });
    }
    const learned = p.learning?.learned ?? 0;
    if (learned > 0) {
        facts.push({
            key: 'learned',
            icon: GraduationCap,
            label: t('agent.studio.overview.lessonsLearned', { count: learned }),
            fact: true,
            ...(manages ? { action: t('agent.studio.overview.see'), onClick: () => onGo('conocimiento', 'reglas') } : {}),
        });
    }
    if (p.follow_ups > 0) {
        const replied = p.follow_up?.results?.replied ?? 0;
        facts.push({
            key: 'followUps',
            icon: Repeat,
            label:
                replied > 0
                    ? t('agent.studio.overview.followUpsReplied', { count: p.follow_ups, replied: formatNumber(replied, locale) })
                    : t('agent.studio.overview.followUps', { count: p.follow_ups }),
            fact: true,
            ...(manages ? { action: t('agent.studio.overview.configure'), onClick: () => onGo('atiende', 'seguimiento') } : {}),
        });
    }
    return facts;
}

/** Una fila de «Para que responda mejor»: toda la fila se abre; sin a dónde ir, es solo el dato. */
function ImproveRow({ item }: { item: ImproveItem }) {
    const Icon = item.icon;
    const body = (
        <>
            <Icon className={cn('igr:size-4 igr:shrink-0', item.fact ? 'igr:text-muted-foreground' : 'igr:text-primary')} aria-hidden />
            <span className="igr:min-w-0 igr:flex-1">{item.label}</span>
        </>
    );
    return (
        <li>
            {item.onClick ? (
                <button type="button" onClick={item.onClick} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:w-full igr:text-left igr:text-support')}>
                    {body}
                    <span className={cn('igr:shrink-0 igr:font-medium', item.fact ? 'igr:text-muted-foreground' : 'igr:text-primary')}>{item.action}</span>
                    <ChevronRight className="igr:-ml-2 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                </button>
            ) : (
                <div className={cn(CARD_ROW, 'igr:text-support')}>{body}</div>
            )}
        </li>
    );
}

/** Por qué pasó chats al equipo: con un solo motivo basta una frase; con varios, cada uno con cuántas veces. */
function HandoffReasons({ reasons, handoffs }: { reasons: { key: string; count: number }[]; handoffs: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const title = t('agent.studio.overview.reasonsTitle');
    const label = (key: string) => t(`agent.reasons.${key}`);
    const only = reasons.length === 1 && reasons[0] ? reasons[0].key : null;
    const most = Math.max(1, ...reasons.map((r) => r.count));
    return (
        <Card>
            <CardHeading as="h3" title={title} description={only !== null ? t('agent.studio.overview.reasonsOne', { count: handoffs, reason: label(only) }) : t('agent.studio.overview.reasonsHelp', { count: handoffs })} />
            {reasons.length > 1 ? (
                <ul aria-label={title} className="igr:-mt-1 igr:space-y-3 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                    {reasons.slice(0, 6).map((r) => (
                        <li key={r.key} className="igr:text-support">
                            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3">
                                <span className="igr:min-w-0">{sentenceCase(label(r.key))}</span>
                                <span className="igr:font-medium igr:tabular-nums">{formatNumber(r.count, workspace.locale)}</span>
                            </div>
                            <div className="igr:mt-1.5 igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                                <div className="igr:h-full igr:rounded-full igr:bg-primary/70" style={{ width: `${Math.round((r.count / most) * 100)}%` }} />
                            </div>
                        </li>
                    ))}
                </ul>
            ) : null}
        </Card>
    );
}

/** Lo que no sabía y le preguntó a tu equipo en vez de pasarte el chat (0.87.0). */
function TeamQuestions({ q, onSetUp }: { q: NonNullable<AgentPerformance['team_questions']>; onSetUp?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const title = t('agent.studio.overview.askedTitle');
    const num = (n: number) => formatNumber(n, workspace.locale);
    return (
        <Card role="region" aria-label={title} className="igr:mt-4 igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={title}
                description={t('agent.studio.overview.askedHelp')}
                action={
                    onSetUp ? (
                        <Button type="button" size="sm" variant="outline" onClick={onSetUp}>
                            {t('agent.studio.overview.configure')}
                        </Button>
                    ) : undefined
                }
            />
            <FigureStrip bleed>
                <FigureItem label={t('agent.studio.overview.asked')} value={num(q.asked)} />
                <FigureItem label={t('agent.studio.overview.askedAnswered')} value={num(q.answered)} />
                <FigureItem label={t('agent.studio.overview.askedTime')} help={t('agent.studio.overview.askedTimeHelp')} value={formatDuration(q.median_minutes === null ? null : Math.round(q.median_minutes * 60))} />
                <FigureItem label={t('agent.studio.overview.askedKept')} value={num(q.kept)} />
            </FigureStrip>
        </Card>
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
    const avatar = useRadioGroup({ value: s.avatar ?? null, options: [null, ...AVATARS], onChange: (a) => set({ avatar: a }) });
    const { price } = exampleFacts(workspace.country, workspace.currency, speaksServices(workspace.business_type));
    const preview = personalityPreview(t, p, s.persona_name?.trim() || null, { business: workspace.name, price: formatMoney(price, workspace.currency, workspace.locale) });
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
                                    <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('agent.page.tone.personaHelp')}</p>
                                </div>
                            </div>
                            <fieldset>
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.studio.personality.avatar')}</legend>
                                <div className="igr:flex igr:flex-wrap igr:gap-1.5" {...avatar.group} aria-label={t('agent.studio.personality.avatar')}>
                                    {[null, ...AVATARS].map((a) => (
                                        <button
                                            key={a ?? 'none'}
                                            {...avatar.option(a)}
                                            aria-label={a ?? t('agent.studio.personality.noAvatar')}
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
                                <ChoiceCard
                                    key={style}
                                    size="sm"
                                    name="agent-style"
                                    value={style}
                                    checked={p.style === style}
                                    onChange={() => setP({ style })}
                                    title={t(`agent.studio.personality.styles.${style}`)}
                                    description={t(`agent.studio.personality.stylesHelp.${style}`)}
                                />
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
                            <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('agent.studio.personality.notesHelp')}</p>
                        </div>
                        )}
                    </StudioCard>
                </div>
                <aside className="igr:xl:sticky igr:xl:top-4" aria-label={t('agent.studio.personality.previewTitle')}>
                    <StudioCard title={t('agent.studio.personality.previewTitle')} description={t('agent.studio.personality.previewHelp')}>
                        <div className="igr-chat-bg-dots igr:space-y-2 igr:rounded-xl igr:border igr:p-3 igr:text-support igr:leading-5">
                            <div className="igr:flex">
                                <p className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:shadow-xs">{t('agent.studio.personality.previewCustomer')}</p>
                            </div>
                            <div className="igr:flex igr:justify-end">
                                <div className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-br-md igr:border igr:border-ai-line igr:bg-ai-soft igr:px-3 igr:py-2 igr:shadow-xs">
                                    <p className="igr:mb-0.5 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-ai">
                                        <span aria-hidden>{s.avatar ?? '🤖'}</span>
                                        {s.persona_name?.trim() || t('agent.studio.personality.previewName')}
                                    </p>
                                    <p className="igr:whitespace-pre-wrap">{preview}</p>
                                </div>
                            </div>
                        </div>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('agent.studio.personality.previewNote')}</p>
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
    files: Paperclip,
    reviews: MessageSquareQuote,
};

/** «Habilidades» (en «Cómo atiende», 0.14.0): lo que puede hacer en el chat; pasar a una persona siempre está. */
export function SkillsCard({ s, set, store, services, bookings }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void; store: boolean; services: boolean; bookings: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const context = sellsByChat(workspace) ? 'byChat' : undefined;
    return (
        <StudioCard title={t('agent.studio.skills.title')} description={t('agent.studio.skills.help')}>
            <ul className="igr:divide-y">
                {visibleSkills({ store, services, bookings, can: (what) => websCan(workspace, what) }).map((skill) => {
                    const Icon = SKILL_ICON[skill];
                    return (
                        <li key={skill} className="igr:flex igr:items-start igr:gap-3 igr:py-3 igr:first:pt-0 igr:last:pb-0">
                            <Icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-support igr:font-medium">{t(`agent.studio.skills.items.${skill}.title`)}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">{t(`agent.studio.skills.items.${skill}.help`, { context })}</p>
                                {skill === 'quotes' && s.skills.quotes ? <OwnPermissionLine what="quote" /> : null}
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
                {/* Abrir casos (0.93.0) se prende en Acciones, con cuándo y a quién le llegan: aquí se dice cómo está. */}
                <li className="igr:flex igr:items-start igr:gap-3 igr:py-3">
                    <LifeBuoy className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:text-support igr:font-medium">{t('casesAgent.elsewhere.title')}</p>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('casesAgent.elsewhere.help')}</p>
                        <OwnPermissionLine what="open_case" />
                    </div>
                </li>
                <li className="igr:flex igr:items-start igr:gap-3 igr:py-3 igr:last:pb-0">
                    <Hand className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:text-support igr:font-medium">{t('agent.studio.skills.handoffTitle')}</p>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('agent.studio.skills.handoffHelp')}</p>
                    </div>
                    <span className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agent.studio.skills.always')}</span>
                </li>
            </ul>
        </StudioCard>
    );
}
