import {
    ArrowLeft,
    ArrowRightLeft,
    BellRing,
    BookOpen,
    Bot,
    BotMessageSquare,
    CalendarCheck,
    Check,
    CircleAlert,
    GraduationCap,
    Clock,
    Hand,
    ListChecks,
    MessagesSquare,
    RotateCcw,
    Send,
    Sparkles,
    TicketPercent,
    ThumbsDown,
    UserCheck,
    Wrench,
} from 'lucide-react';
import type { TFunction } from 'i18next';
import { Fragment, lazy, type ReactNode, Suspense, type SyntheticEvent, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { Skeleton, SkeletonCard } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton } from '@/components/ui/stat-card';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { itemVisible, navContext } from '@/components/layout/nav';
import { useActivateStrategy } from '@/features/strategies/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime, formatMoney, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { DEFAULT_HOURS, normalizeHours } from '@/features/settings/hours';
import { agentKeys, useAgentReview, useAgentSettings, useAgentTurn, useReviewTurn, useSandbox, useSaveAgentSettings, useTeachTurn } from './api';
import { LearningSection, RulesPanel } from './Learning';
import { AgentIntro, SummarySection, TodayOrIntro, TodayStrip } from './Summary';
import { useReviewCounts } from './reviewCounts';
import { aiUnavailableNotice } from './aiUnavailable';
import { TestCasesPart } from './TestCases';
import { trainingLink } from './training';
import { sourceTitles } from './knowledge';
import {
    appendSandboxReply,
    attentionSummary,
    chatPieces,
    hoursSummary,
    parseKeywords,
    ATTEND_PARTS,
    KNOW_PARTS,
    reasonKey,
    REVIEW_PARTS,
    reviewTotal,
    SALE_CHOICES,
    saleChoice,
    saleChoicePatch,
    sandboxFallbackText,
    secondsLabel,
    settingsPayload,
    statusBadge,
    STUDIO_SECTIONS,
    type StudioSection,
    studioParams,
    studioPart,
    studioSection,
    studioTarget,
    TEST_PARTS,
    VIEWER_SECTIONS,
} from './logic';
import { ActionsPart, SandboxActionNotes, useActionTools } from './Actions';
import { OrganizePart, SandboxOrganizeNotes } from './Organize';
import { ProceduresPart } from './Procedures';
import { useProcedures } from './proceduresApi';
import { PublishBar } from './Publish';
import { ReviewerSection } from './Reviewer';
import { SectionsEditor } from './Sections';
import { FollowUpSection, PartNav, PersonalitySection, SectionHeader, SkillsCard, StudioNav } from './Studio';
import { type AgentSettings, type AgentSettingsResponse, type AiFailure, type ChatMessage, type ReviewFilter, type SandboxResult, type TurnDetail, type TurnRow } from './types';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';
import { AgentPart, AgentSaveBar, AgentSelector, SharedNotice, useAgentEditor } from './AgentParts';
import { type AgentLookup, agentLabel, MAIN_AGENT, partScope, ROUTE_AGENT, sandboxAgentLines, selectedAgent, withAgent } from './agents';
import { useAgents } from './agentsApi';

// Las secciones que no son el resumen se bajan la primera vez que se abren (`?seccion=`, 0.42.0): «Por revisar», la
// biblioteca, «Entrenar», los agentes y el historial de versiones no van con la primera pantalla del estudio.
const ReviewSection = lazy(() => import('./Review').then((m) => ({ default: m.ReviewSection })));
const ReviewKnowledgeButton = lazy(() => import('./Review').then((m) => ({ default: m.ReviewKnowledgeButton })));
const KnowledgeHealth = lazy(() => import('./Review').then((m) => ({ default: m.KnowledgeHealth })));
const KnowledgeTab = lazy(() => import('./KnowledgeTab').then((m) => ({ default: m.KnowledgeTab })));
const TrainingSection = lazy(() => import('./Training').then((m) => ({ default: m.TrainingSection })));
const AgentsSection = lazy(() => import('./Agents').then((m) => ({ default: m.AgentsSection })));
const HistorySection = lazy(() => import('./History').then((m) => ({ default: m.HistorySection })));

/** Mientras se baja una sección del estudio. */
function SectionLoading() {
    return (
        <div className="igr:space-y-4">
            <Skeleton className="igr:h-9 igr:w-2/3 igr:max-w-md" />
            <SkeletonCard />
        </div>
    );
}

/** Una sección perezosa con su espera. */
function Deferred({ children }: { children: ReactNode }) {
    return <Suspense fallback={<SectionLoading />}>{children}</Suspense>;
}

/**
 * El estudio del agente con IA (0.10.0, ordenado en 0.14.0 y en 0.32.0; inteligencia.md §6.7 a §6.11, modulos.md M11):
 * arriba su identidad, si está atendiendo y «Lo de hoy» (la primera vez, qué hace); a la izquierda siete secciones: el
 * resumen (con su desempeño), «Por revisar» (todo lo que espera tu respuesta y la revisión de sus respuestas con
 * «Corregir y enseñar»), «Lo que sabe» (ficha y biblioteca, reglas, instrucciones), «Cómo atiende» (personalidad,
 * horario, avisos y traspasos, habilidades, seguimiento), los agentes, «Cómo aprende» y la prueba en vivo (con los casos
 * y el historial). Los cambios de los ajustes se guardan juntos con la barra de abajo, en cualquier sección. Quien no
 * administra la bandeja ve lo de hoy, el resumen y la revisión de las respuestas.
 */
export function AgentPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useAgentSettings(workspace.id);
    const [params, setParams] = useSearchParams();
    const canManage = settings.data?.can_manage ?? false;
    const allowed = canManage ? STUDIO_SECTIONS : VIEWER_SECTIONS;
    const section = studioSection(params, allowed);
    const [reviewFilter, setReviewFilter] = useState<ReviewFilter>('all');
    // `sub`: la parte de la sección (`?parte=`) o, en la revisión, el filtro (errores marcados o chats que pasó).
    // El agente elegido (`?agente=`, 0.23.0) se conserva al moverse entre secciones.
    const keepAgent = (next: URLSearchParams) => {
        const agent = params.get('agente');
        if (agent) next.set('agente', agent);
        return next;
    };
    // Los errores marcados y los chats que pasó abren «Por revisar» → «Sus respuestas» con ese filtro (0.32.0).
    const go = (next: StudioSection, sub?: string) => {
        const target = studioTarget(next, sub);
        if (target.filter) setReviewFilter(target.filter);
        setParams(keepAgent(target.params));
        window.scrollTo({ top: 0 });
    };
    // «Probar este procedimiento»: «Pruébalo» con la situación del procedimiento (`?procedimiento=`).
    const testProcedure = (id: string) => {
        setParams(keepAgent(new URLSearchParams({ seccion: 'probar', procedimiento: id })));
        window.scrollTo({ top: 0 });
    };
    // Elegir otro agente: en la misma sección o, desde «Agentes», en «Cómo atiende».
    const pickAgent = (key: string, nextSection?: StudioSection) => {
        setParams(withAgent(nextSection ? studioParams(nextSection) : params, key));
        if (nextSection) window.scrollTo({ top: 0 });
    };

    return (
        <>
            <PageHeader
                title={t('agent.page.title')}
                description={t('agent.page.description')}
                actions={
                    <Button asChild variant="outline" className="igr:max-md:hidden">
                        <Link to={`/w/${workspace.id}/bandeja`}>
                            <ArrowLeft aria-hidden />
                            {t('agent.backToInbox')}
                        </Link>
                    </Button>
                }
            />
            <StrategyPendingSteps screen="agent" />
            {settings.isError ? <ErrorState error={settings.error} onRetry={() => void settings.refetch()} /> : null}
            {settings.isPending ? (
                <div className="igr:space-y-4">
                    <Skeleton className="igr:h-44 igr:rounded-2xl" />
                    <SkeletonCard />
                </div>
            ) : null}
            {settings.data && canManage ? (
                <SettingsStudio
                    // Publicar o descartar cambia lo que se edita: se vuelve a montar con lo que manda el hub.
                    key={`${settings.data.settings.updated_at ?? 'nuevo'}|${settings.data.draft?.version ?? 0}`}
                    data={settings.data}
                    section={section}
                    params={params}
                    onSection={go}
                    onAgent={pickAgent}
                    onTestProcedure={testProcedure}
                    reviewFilter={reviewFilter}
                />
            ) : null}
            {settings.data && !canManage ? (
                <>
                    <StatusSummary data={settings.data} />
                    <div className="igr:grid igr:items-start igr:gap-6 igr:lg:grid-cols-[230px_minmax(0,1fr)]">
                        <StudioNav sections={allowed} value={section} onChange={(next) => go(next)} />
                        <div className="igr:min-w-0">
                            <Suspense fallback={<SectionLoading />}>
                                {section === 'resumen' ? (
                                    <>
                                        <TodayStrip className="igr:mb-5" />
                                        <SummarySection params={params} onGo={go} />
                                    </>
                                ) : null}
                                {section === 'revisar' ? (
                                    <>
                                        <SectionHeader section="revisar" />
                                        <ReviewTab key={reviewFilter} initialFilter={reviewFilter} />
                                    </>
                                ) : null}
                                {section === 'entrenar' ? <TrainingSection /> : null}
                            </Suspense>
                        </div>
                    </div>
                </>
            ) : null}
        </>
    );
}

/** Para quien no administra la bandeja: el estado del agente en una línea. */
function StatusSummary({ data }: { data: AgentSettingsResponse }) {
    const { t } = useTranslation();
    const s = data.settings;
    const on = s.enabled && s.default_mode !== 'off';
    const live = on && data.ai_available;
    return (
        <Callout
            tone={live ? 'brand' : 'neutral'}
            icon={Bot}
            className="igr:mb-4"
            title={!on ? t('agent.page.state.off') : live ? t(`agent.page.state.${s.default_mode}`) : t('agent.page.state.noAi')}
        >
            {t('agent.page.askAdmin')}
        </Callout>
    );
}

function KnowledgeTabFor() {
    const store = useSellsOnline();
    return (
        <Deferred>
            <KnowledgeTab store={store} />
        </Deferred>
    );
}

/** ¿Vende en línea? Los descuentos, el envío y las devoluciones son de tienda. */
function useSellsOnline(): boolean {
    const { workspace } = useWorkspace();
    return itemVisible({ audience: 'store' }, navContext({ ...workspace, abilities: [] }));
}

/** ¿Atiende servicios? (citas, leads): el agente califica y agenda en el chat. */
function useServesClients(): boolean {
    const { workspace } = useWorkspace();
    return itemVisible({ audience: 'services' }, navContext({ ...workspace, abilities: [] }));
}

function Section({ icon, tone, title, description, children }: { icon: typeof Bot; tone: IconTone; title: ReactNode; description?: ReactNode; children: ReactNode }) {
    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                <IconTile icon={icon} tone={tone} />
                <div className="igr:min-w-0">
                    <CardTitle>{title}</CardTitle>
                    {description ? <CardDescription className="igr:mt-0.5">{description}</CardDescription> : null}
                </div>
            </CardHeader>
            <CardContent className="igr:space-y-4 igr:pt-3">{children}</CardContent>
        </Card>
    );
}

function SettingsStudio({
    data,
    section,
    params,
    onSection,
    onAgent,
    onTestProcedure,
    reviewFilter,
}: {
    data: AgentSettingsResponse;
    section: StudioSection;
    params: URLSearchParams;
    onSection: (s: StudioSection, sub?: string) => void;
    onAgent: (key: string, section?: StudioSection) => void;
    onTestProcedure: (id: string) => void;
    reviewFilter: ReviewFilter;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveAgentSettings(workspace.id);
    // Lo que espera tu respuesta: el número de «Por revisar» y las filas del resumen.
    const review = useReviewCounts(true);
    const knowPart = studioPart(params, KNOW_PARTS);
    const attendPart = studioPart(params, ATTEND_PARTS);
    const testPart = studioPart(params, TEST_PARTS);
    const store = useSellsOnline();
    const services = useServesClients();
    const [s, setS] = useState<AgentSettings>(data.settings);
    const [keywords, setKeywords] = useState(data.settings.handoff_rules.keywords.join(', '));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [dirty, setDirty] = useState(false);
    const set = (patch: Partial<AgentSettings>) => {
        setDirty(true);
        setS((prev) => ({ ...prev, ...patch }));
    };
    const attention = s.attention;
    const setAttention = (patch: Partial<AgentSettings['attention']>) => set({ attention: { ...attention, ...patch } });
    const setHandoff = (patch: Partial<AgentSettings['handoff_rules']>) => set({ handoff_rules: { ...s.handoff_rules, ...patch } });
    const bookings = Boolean(data.services?.booking.module && data.services.booking.services > 0);
    const discount = s.discount_rules;
    const setDiscount = (patch: Partial<AgentSettings['discount_rules']>) => set({ discount_rules: { ...discount, ...patch } });
    const on = s.enabled && s.default_mode !== 'off';
    // Prendido pero sin IA no responde (0.26.1): no se muestra como «Está respondiendo solo».
    const live = on && data.ai_available;
    const schedule = data.business_hours ?? DEFAULT_HOURS;
    // Varios agentes (0.23.0): sin agentes, el estudio es el de siempre.
    const agentsQuery = useAgents(workspace.id, 'draft');
    const agentRows = agentsQuery.data?.agents ?? [];
    const hasAgents = agentRows.length > 0;
    const agentKey = selectedAgent(params, agentRows);
    const editor = useAgentEditor(agentKey);
    const lookup: AgentLookup = { agents: agentRows.filter((a) => !a.pending_delete), accounts: agentsQuery.data?.accounts ?? [], main: { key: MAIN_AGENT, name: t('agent.agents.main'), avatar: s.avatar } };
    const part = section === 'conocimiento' ? knowPart : section === 'atiende' ? attendPart : section === 'probar' ? testPart : null;
    const scope = partScope(section, part);
    const forAgent = hasAgents && agentKey !== MAIN_AGENT && scope === 'agent';
    const agentCtx = { principal: s, store, services, bookings };

    const submit = (e?: SyntheticEvent) => {
        e?.preventDefault();
        setErrors({});
        const payload = settingsPayload({ ...s, handoff_rules: { ...s.handoff_rules, keywords: parseKeywords(keywords) } });
        save.mutate(payload, {
            onSuccess: () => {
                setDirty(false);
                toast.success(t('agent.settings.saved'));
            },
            onError: (err) => {
                if (isApiError(err, 'validation')) setErrors(err.fieldErrors);
                toast.error(errorMessage(err, t));
            },
        });
    };
    // Prender sin modo deja al agente respondiendo solo (lo que la persona espera al prenderlo).
    const toggle = (value: boolean) => set({ enabled: value, default_mode: value && s.default_mode === 'off' ? 'auto' : s.default_mode });

    return (
        // No es un <form>: «Lo que sabe» tiene sus propios formularios dentro.
        <div className="igr:space-y-5 igr:pb-20">
            <Notices data={data} on={on} />
            <PublishBar draft={data.draft} dirty={dirty || editor.dirty} />
            {section === 'resumen' ? (
                <section className={cn('igr:overflow-hidden igr:rounded-2xl igr:border igr:shadow-sm', live ? 'igr:hero-surface igr:border-primary/15' : 'igr:bg-card')}>
                    <div className="igr:grid igr:gap-6 igr:p-5 igr:sm:p-7 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
                        <div className="igr:min-w-0">
                            <div className="igr:flex igr:items-center igr:gap-3">
                                <IconTile icon={Bot} tone={live ? 'brand' : 'slate'} size="lg" />
                                <div className="igr:min-w-0">
                                    <p className="igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('agent.page.eyebrow')}</p>
                                    <h2 className="igr:text-section igr:font-semibold igr:tracking-tight">
                                        {!on ? t('agent.page.state.off') : live ? t(`agent.page.state.${s.default_mode}`) : t('agent.page.state.noAi')}
                                    </h2>
                                </div>
                            </div>
                            {live ? (
                                <p className="igr:mt-3 igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-card/70 igr:px-3 igr:py-2 igr:text-support igr:font-medium igr:text-foreground">
                                    <Clock className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                                    {s.default_mode === 'assist' ? t('agent.attention.summary.assist') : attentionSummary(t, attention)}
                                </p>
                            ) : null}
                            {/* La primera vez, qué hace el agente; después, lo de hoy (0.32.0, C5). */}
                            <TodayOrIntro intro={<AgentIntro store={store} />} />
                            <p className="igr:mt-4 igr:flex igr:items-start igr:gap-2 igr:text-support igr:text-muted-foreground">
                                <MessagesSquare className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                                {(data.channels ?? []).length > 0
                                    ? t('agent.page.channels', { list: (data.channels ?? []).map((c) => t(`agent.page.channel.${c}`, { defaultValue: c })).join(', ') })
                                    : t('agent.page.noChannels')}
                            </p>
                        </div>
                        <div className="igr:space-y-4 igr:rounded-xl igr:border igr:bg-card/80 igr:p-4 igr:sm:p-5">
                            <Switch checked={s.enabled} onCheckedChange={toggle} label={t('agent.page.enable')} description={t('agent.page.enableHelp')} />
                            <fieldset disabled={!s.enabled} className="igr:space-y-2 igr:disabled:opacity-60">
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.page.modeTitle')}</legend>
                                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                    {(['auto', 'assist'] as const).map((mode) => (
                                        <label
                                            key={mode}
                                            className={cn(
                                                'igr:flex igr:cursor-pointer igr:gap-2.5 igr:rounded-lg igr:border igr:bg-card igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                                s.default_mode === mode ? 'igr:border-primary igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50',
                                            )}
                                        >
                                            <input type="radio" name="agent-mode" value={mode} checked={s.default_mode === mode} onChange={() => set({ default_mode: mode })} className="igr:mt-0.5 igr:accent-primary" />
                                            <span className="igr:min-w-0">
                                                <span className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                                    {mode === 'auto' ? <Bot className="igr:size-3.5" aria-hidden /> : <Sparkles className="igr:size-3.5" aria-hidden />}
                                                    {t(`agent.page.mode.${mode}`)}
                                                </span>
                                                <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(`agent.page.modeHelp.${mode}`)}</span>
                                            </span>
                                        </label>
                                    ))}
                                </div>
                            </fieldset>
                        </div>
                    </div>
                </section>
            ) : (
                <section className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-3 igr:rounded-2xl igr:border igr:px-4 igr:py-3 igr:shadow-xs', on ? 'igr:hero-surface igr:border-primary/15' : 'igr:bg-card')}>
                    <span className={cn('igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-xl igr:text-xl', on ? 'igr:bg-primary igr:text-primary-foreground' : 'igr:bg-muted igr:text-muted-foreground')} aria-hidden>
                        {s.avatar ?? <Bot className="igr:size-5" />}
                    </span>
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:truncate igr:text-body igr:font-semibold">{s.persona_name?.trim() || t('agent.page.eyebrow')}</p>
                        <p className="igr:truncate igr:text-xs igr:text-muted-foreground">
                            {on ? (s.default_mode === 'assist' ? t('agent.attention.summary.assist') : attentionSummary(t, attention)) : t('agent.page.state.off')}
                        </p>
                    </div>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                        <SegmentedControl
                            size="sm"
                            label={t('agent.page.modeTitle')}
                            value={s.default_mode === 'assist' ? 'assist' : 'auto'}
                            onChange={(mode) => set({ default_mode: mode, enabled: true })}
                            options={(['auto', 'assist'] as const).map((mode) => ({ value: mode, label: t(`agent.page.mode.${mode}`) }))}
                        />
                        <Switch checked={s.enabled} onCheckedChange={toggle} label={s.enabled ? t('agent.studio.on') : t('agent.studio.off')} />
                    </div>
                </section>
            )}

            <div className="igr:grid igr:items-start igr:gap-6 igr:lg:grid-cols-[230px_minmax(0,1fr)]">
                <StudioNav sections={STUDIO_SECTIONS} value={section} onChange={(next) => onSection(next)} badges={{ revisar: review ? reviewTotal(review) : 0 }} />
                <div className="igr:min-w-0">
                    {hasAgents && (section === 'conocimiento' || section === 'atiende' || section === 'probar') ? (
                        <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                            <AgentSelector value={agentKey} main={lookup.main} agents={agentRows.filter((a) => !a.pending_delete)} onChange={(key) => onAgent(key)} onManage={() => onSection('agentes')} />
                            {scope === 'agent' && agentKey !== MAIN_AGENT ? <span className="igr:text-support igr:text-muted-foreground">{t('agent.agents.editing', { name: editor.name })}</span> : null}
                            {scope === 'agent' && agentKey === MAIN_AGENT ? <span className="igr:text-support igr:text-muted-foreground">{t('agent.agents.editingMain')}</span> : null}
                        </div>
                    ) : null}
                    {hasAgents && (scope === 'shared' || section === 'revisar' || section === 'entrenar' || section === 'aprendizaje') ? <SharedNotice className="igr:mb-4" /> : null}
                    {section === 'resumen' ? <SummarySection params={params} onGo={onSection} review={review} /> : null}
                    {section === 'entrenar' ? (
                        <Deferred>
                            <TrainingSection />
                        </Deferred>
                    ) : null}
                    {section === 'agentes' ? (
                        <Deferred>
                            <AgentsSection lookup={lookup} onConfigure={(key) => onAgent(key, 'atiende')} />
                        </Deferred>
                    ) : null}
                    {section === 'revisar' ? (
                        <Deferred>
                            <ReviewSection
                                s={s}
                                part={studioPart(params, REVIEW_PARTS)}
                                onPart={(p) => onSection('revisar', p === 'todo' ? undefined : p)}
                                onGo={onSection}
                                responses={<ReviewTab key={reviewFilter} initialFilter={reviewFilter} />}
                            />
                        </Deferred>
                    ) : null}
                    {section === 'conocimiento' ? (
                        <>
                            <SectionHeader section="conocimiento">
                                <Suspense fallback={null}>
                                    <ReviewKnowledgeButton />
                                </Suspense>
                            </SectionHeader>
                            <div className="igr:mb-4 igr:space-y-3">
                                <Suspense fallback={null}>
                                    <KnowledgeHealth onGo={onSection} />
                                </Suspense>
                                {/* 0.38.0: quien no sabe qué poner en cada lugar lo cuenta en «Entrenar» y el agente lo ordena. */}
                                <Callout
                                    tone="brand"
                                    icon={BotMessageSquare}
                                    title={t('agent.train.knowledgeTitle')}
                                    action={
                                        <Button asChild size="sm" variant="outline">
                                            <Link to={`/w/${workspace.id}/${trainingLink({ begin: 'preguntas' })}`}>{t('agent.train.start.interview')}</Link>
                                        </Button>
                                    }
                                >
                                    {t('agent.train.knowledgeBody')}
                                </Callout>
                            </div>
                            <PartNav section="conocimiento" parts={KNOW_PARTS} value={knowPart} onChange={(p) => onSection('conocimiento', p === 'biblioteca' ? undefined : p)} />
                            {knowPart === 'biblioteca' ? <KnowledgeTabFor /> : null}
                            {knowPart === 'reglas' ? <RulesPanel /> : null}
                            {knowPart === 'instrucciones' && forAgent ? <AgentPart editor={editor} part="instrucciones" ctx={agentCtx} /> : null}
                            {knowPart === 'instrucciones' && !forAgent ? (
                                <div className="igr:max-w-4xl">
                                    <SectionsEditor s={s} set={set} errors={errors} dirty={dirty} shareable={hasAgents} />
                                </div>
                            ) : null}
                            {knowPart === 'procedimientos' ? <ProceduresPart onTest={onTestProcedure} agent={hasAgents ? agentKey : undefined} lookup={hasAgents ? lookup : undefined} /> : null}
                        </>
                    ) : null}
                    {section === 'atiende' ? (
                        <>
                            <SectionHeader section="atiende" />
                            <PartNav section="atiende" parts={ATTEND_PARTS} value={attendPart} onChange={(p) => onSection('atiende', p === 'personalidad' ? undefined : p)} />
                            {forAgent && (attendPart === 'personalidad' || attendPart === 'habilidades' || attendPart === 'acciones' || attendPart === 'seguimiento') ? (
                                <AgentPart editor={editor} part={attendPart} ctx={agentCtx} />
                            ) : null}
                            {attendPart === 'personalidad' && !forAgent ? <PersonalitySection s={s} set={set} /> : null}
                            {attendPart === 'horario' ? (
                                <div className="igr:space-y-5">
                        <Section icon={Clock} tone="sky" title={t('agent.attention.title')} description={t('agent.attention.description')}>
                            <div className="igr:grid igr:gap-2 igr:lg:grid-cols-3" role="radiogroup" aria-label={t('agent.attention.title')}>
                                {(['always', 'no_reply', 'out_of_hours'] as const).map((when) => (
                                    <label
                                        key={when}
                                        className={cn(
                                            'igr:flex igr:cursor-pointer igr:gap-2.5 igr:rounded-lg igr:border igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                            attention.when === when ? 'igr:border-primary igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50',
                                        )}
                                    >
                                        <input type="radio" name="agent-when" checked={attention.when === when} onChange={() => setAttention({ when })} className="igr:mt-0.5 igr:accent-primary" />
                                        <span>
                                            <span className="igr:block igr:text-support igr:font-medium">{t(`agent.attention.when.${when}`)}</span>
                                            <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(`agent.attention.whenHelp.${when}`)}</span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                            {attention.when === 'no_reply' ? (
                                <div className="igr:space-y-3 igr:rounded-lg igr:border igr:bg-muted/30 igr:p-3">
                                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support">
                                        <Label htmlFor="agent-wait">{t('agent.attention.waitLabel')}</Label>
                                        <Select id="agent-wait" className="igr:h-8 igr:w-auto" value={String(attention.wait_minutes)} onChange={(e) => setAttention({ wait_minutes: Number(e.target.value) })}>
                                            {[1, 2, 3, 5, 10, 15, 30, 60].map((m) => (
                                                <option key={m} value={m}>
                                                    {t('agent.attention.minutes', { count: m })}
                                                </option>
                                            ))}
                                        </Select>
                                    </div>
                                    <Switch
                                        checked={attention.instant_out_of_hours}
                                        onCheckedChange={(v) => setAttention({ instant_out_of_hours: v })}
                                        label={t('agent.attention.instantOutOfHours')}
                                        description={t('agent.attention.instantOutOfHoursHelp')}
                                    />
                                </div>
                            ) : null}
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5 igr:text-support">
                                <span>
                                    <span className="igr:font-medium">{t('agent.page.hours.yours')}</span> {hoursSummary(t, schedule)}
                                    {normalizeHours(schedule)?.closed_holidays !== false ? <span> · {t('agent.page.hours.holidaysClosed')}</span> : null}
                                    {data.business_hours ? null : <span className="igr:text-muted-foreground"> · {t('agent.page.hours.notSet')}</span>}
                                </span>
                                <Link to={`/w/${workspace.id}/ajustes#horario`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                    {t('agent.page.hours.change')}
                                </Link>
                            </div>

                            <fieldset className="igr:space-y-2 igr:pt-1">
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.attention.whoTitle')}</legend>
                                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                    {(['everyone', 'new_contacts'] as const).map((who) => (
                                        <label
                                            key={who}
                                            className={cn(
                                                'igr:flex igr:cursor-pointer igr:gap-2.5 igr:rounded-lg igr:border igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                                attention.who === who ? 'igr:border-primary igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50',
                                            )}
                                        >
                                            <input type="radio" name="agent-who" checked={attention.who === who} onChange={() => setAttention({ who })} className="igr:mt-0.5 igr:accent-primary" />
                                            <span>
                                                <span className="igr:block igr:text-support igr:font-medium">{t(`agent.attention.who.${who}`)}</span>
                                                <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(`agent.attention.whoHelp.${who}`)}</span>
                                            </span>
                                        </label>
                                    ))}
                                </div>
                            </fieldset>

                            <div className="igr:pt-1">
                                <Label htmlFor="agent-resume">{t('agent.attention.resumeTitle')}</Label>
                                <p className="igr:mt-0.5 igr:text-xs igr:text-muted-foreground">{t('agent.attention.resumeHelp')}</p>
                                <Select
                                    id="agent-resume"
                                    className="igr:mt-1.5 igr:w-auto igr:min-w-64"
                                    value={attention.resume_hours === null ? 'close' : String(attention.resume_hours)}
                                    onChange={(e) => setAttention({ resume_hours: e.target.value === 'close' ? null : Number(e.target.value) })}
                                >
                                    {[1, 2, 6, 12, 24, 48].map((h) => (
                                        <option key={h} value={h}>
                                            {t('agent.attention.resumeAfter', { count: h })}
                                        </option>
                                    ))}
                                    <option value="close">{t('agent.attention.resumeOnClose')}</option>
                                </Select>
                            </div>
                        </Section>
                                </div>
                            ) : null}
                            {attendPart === 'avisos' ? (
                                <div className="igr:space-y-5">
                                    <NotifySection rules={s.handoff_rules} onChange={setHandoff} store={store} bookings={bookings} />
                                    <Section icon={Hand} tone="amber" title={t('agent.page.handoff.title')} description={t('agent.page.handoff.description')}>
                                        <ul className="igr:grid igr:gap-1.5 igr:text-support igr:sm:grid-cols-2">
                                            {(['asks', 'upset', 'unknown', 'legal'] as const).map((k) => (
                                                <li key={k} className="igr:flex igr:gap-2">
                                                    <UserCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                                    {t(`agent.page.handoff.always.${k}`)}
                                                </li>
                                            ))}
                                        </ul>
                                        <p className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-xs igr:text-muted-foreground">{t('agent.page.handoff.how')}</p>
                            <details className="igr:group igr:rounded-lg igr:border igr:px-3 igr:py-2">
                                <summary className="igr:cursor-pointer igr:text-support igr:font-medium igr:text-muted-foreground igr:outline-none igr:focus-visible:text-foreground">
                                    {t('agent.page.handoff.rulesTitle')}
                                </summary>
                                <div className="igr:mt-3 igr:space-y-4">
                                    <Switch
                                        checked={s.handoff_rules.intents.includes('complaint')}
                                        onCheckedChange={(v) => setHandoff({ intents: v ? ['complaint'] : [] })}
                                        label={t('agent.settings.complaints')}
                                        description={t('agent.page.handoff.complaintsHelp')}
                                    />
                                    <div>
                                        <Label htmlFor="agent-keywords">{t('agent.settings.keywords')}</Label>
                                        <Input
                                            id="agent-keywords"
                                            className="igr:mt-1.5"
                                            value={keywords}
                                            placeholder={t('agent.page.handoff.keywordsPlaceholder')}
                                            onChange={(e) => {
                                                setKeywords(e.target.value);
                                                setDirty(true);
                                            }}
                                        />
                                        <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('agent.settings.keywordsHelp')}</p>
                                    </div>
                                </div>
                            </details>
                                    </Section>
                                    <ReviewerSection value={s.review} onChange={(review) => set({ review })} errors={errors} />
                                </div>
                            ) : null}
                            {attendPart === 'habilidades' && !forAgent ? (
                                <div className="igr:space-y-5">
                                    <SkillsCard s={s} set={set} store={store} services={services} bookings={bookings} />
                                    {store ? (
                        <Section icon={TicketPercent} tone="rose" title={t('agent.settings.discountTitle')} description={t('agent.settings.discountDescription')}>
                            <Switch checked={discount.enabled} onCheckedChange={(v) => setDiscount({ enabled: v })} label={t('agent.settings.discountEnabled')} />
                            {discount.enabled ? (
                                <div className="igr:grid igr:gap-3 igr:md:grid-cols-2">
                                    <div>
                                        <Label htmlFor="agent-coupon">{t('agent.settings.couponCode')}</Label>
                                        <Input id="agent-coupon" className="igr:mt-1.5" maxLength={40} value={discount.coupon_code ?? ''} onChange={(e) => setDiscount({ coupon_code: e.target.value })} />
                                        <FieldError message={errors['discount_rules.coupon_code']} />
                                        <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('agent.settings.couponHelp')}</p>
                                    </div>
                                    <div>
                                        <Label htmlFor="agent-min">{t('agent.settings.minSubtotal')}</Label>
                                        <Input id="agent-min" className="igr:mt-1.5" type="number" min={0} value={discount.min_subtotal ?? ''} onChange={(e) => setDiscount({ min_subtotal: e.target.value })} />
                                    </div>
                                    <div className="igr:md:col-span-2">
                                        <Label htmlFor="agent-discount-desc">{t('agent.settings.discountText')}</Label>
                                        <Input id="agent-discount-desc" className="igr:mt-1.5" maxLength={160} placeholder={t('agent.settings.discountPlaceholder')} value={discount.description ?? ''} onChange={(e) => setDiscount({ description: e.target.value })} />
                                        <FieldError message={errors['discount_rules.description']} />
                                    </div>
                                </div>
                            ) : null}
                        </Section>
                                    ) : null}
                                    {services && data.services ? <ServicesSection data={data} /> : null}
                        <details className="igr:group igr:rounded-xl igr:border igr:bg-card igr:px-5 igr:py-3">
                        <summary className="igr:cursor-pointer igr:text-support igr:font-medium igr:text-muted-foreground igr:outline-none igr:focus-visible:text-foreground">{t('agent.page.advanced')}</summary>
                        <div className="igr:mt-3">
                            <Label htmlFor="agent-steps">{t('agent.settings.maxSteps')}</Label>
                            <Input id="agent-steps" className="igr:mt-1.5 igr:w-24" type="number" min={2} max={10} value={s.max_steps} onChange={(e) => set({ max_steps: Number(e.target.value) })} />
                            <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('agent.settings.maxStepsHelp')}</p>
                        </div>
                    </details>
                                </div>
                            ) : null}
                            {attendPart === 'acciones' && !forAgent ? <ActionsPart s={s} set={set} /> : null}
                            {attendPart === 'ordenar' ? <OrganizePart s={s} set={set} errors={errors} /> : null}
                            {attendPart === 'seguimiento' && !forAgent ? <FollowUpSection s={s} set={set} /> : null}
                        </>
                    ) : null}
                    {section === 'aprendizaje' ? <LearningSection s={s} set={set} onGo={onSection} /> : null}
                    {section === 'probar' ? (
                        <>
                            <SectionHeader section="probar" />
                            <PartNav section="probar" parts={TEST_PARTS} value={testPart} onChange={(p) => onSection('probar', p === 'chat' ? undefined : p)} />
                            {testPart === 'chat' ? (
                                <div className="igr:max-w-3xl">
                                    <SandboxCard
                                        key={hasAgents ? agentKey : MAIN_AGENT}
                                        data={data}
                                        dirty={dirty || editor.dirty}
                                        procedure={params.get('procedimiento')}
                                        onClearProcedure={() => onSection('probar')}
                                        lookup={hasAgents ? lookup : null}
                                        agentKey={agentKey}
                                    />
                                </div>
                            ) : null}
                            {testPart === 'casos' ? <TestCasesPart /> : null}
                            {testPart === 'versiones' ? (
                                <Deferred>
                                    <HistorySection onGo={onSection} />
                                </Deferred>
                            ) : null}
                        </>
                    ) : null}
                </div>
            </div>

            {/* Lo de otro agente se guarda con su propia barra (0.23.0); sube si también hay cambios del principal. */}
            <AgentSaveBar editor={editor} raised={dirty} />
            {/* La barra de guardar queda a la vista (y al alcance del pulgar) mientras hay cambios. */}
            <div className={cn('igr:sticky igr:bottom-3 igr:z-10 igr:flex igr:justify-end', !dirty && 'igr:pointer-events-none igr:opacity-0')} aria-hidden={!dirty}>
                <div className="igr:flex igr:w-full igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:rounded-xl igr:border igr:bg-card igr:px-4 igr:py-3 igr:shadow-lg igr:sm:w-auto">
                    <span className="igr:text-support igr:text-muted-foreground">{t('agent.publish.unsaved')}</span>
                    <Button type="button" onClick={() => submit()} loading={save.isPending} tabIndex={dirty ? undefined : -1}>
                        {t('agent.publish.saveDraft')}
                    </Button>
                </div>
            </div>
        </div>
    );
}

/** Avisos que impiden que el agente responda (sin IA, sin datos de la tienda) o que está apagado. */
function Notices({ data, on }: { data: AgentSettingsResponse; on: boolean }) {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const store = useSellsOnline();
    // El motivo en palabras y su acción (0.26.1): al administrador de la plataforma, sus ajustes de IA; a los demás, a quién pedírselo.
    const noAi = aiUnavailableNotice(data.ai_unavailable, me.user.is_platform_admin);
    return (
        <>
            {!data.ai_available ? (
                <Callout
                    tone="warning"
                    title={t('agent.page.notices.noAiTitle')}
                    action={
                        noAi.action ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/${noAi.action.to}`}>{t(noAi.action.label)}</Link>
                            </Button>
                        ) : undefined
                    }
                >
                    {t(noAi.body)}
                </Callout>
            ) : null}
            {store && !data.store_connected ? (
                <Callout tone="warning" title={t('agent.page.notices.noStoreTitle')}>
                    {t('agent.notices.noStore')}
                </Callout>
            ) : null}
            {!on && data.ai_available ? (
                <Callout tone="info" title={t('agent.page.notices.offTitle')}>
                    {t('agent.page.notices.off')}
                </Callout>
            ) : null}
        </>
    );
}

/** Servicios: el agente hace tus preguntas para calificar al cliente y ofrece citas con tu agenda, sin salir del chat. */
/**
 * «Cuándo te avisa y cuándo te pasa el chat» (0.14.0): cuando el cliente decide comprar o contratar, la IA te avisa y
 * sigue atendiendo (lo recomendado), te pasa el chat o sigue sola sin avisarte; cuando agenda una cita, agenda sola (el
 * aviso de la cita te llega igual) o te pasa el chat.
 */
export function NotifySection({
    rules,
    onChange,
    store,
    bookings,
}: {
    rules: AgentSettings['handoff_rules'];
    onChange: (patch: Partial<AgentSettings['handoff_rules']>) => void;
    store: boolean;
    bookings: boolean;
}) {
    const { t } = useTranslation();
    const sale = saleChoice(rules);
    const card = (selected: boolean) =>
        cn(
            'igr:flex igr:cursor-pointer igr:gap-2.5 igr:rounded-lg igr:border igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
            selected ? 'igr:border-primary igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50',
        );
    return (
        <Section icon={BellRing} tone="brand" title={t('agent.notify.title')} description={t('agent.notify.description')}>
            <fieldset className="igr:space-y-2">
                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t(store ? 'agent.notify.sale' : 'agent.notify.saleServices')}</legend>
                <div className="igr:grid igr:gap-2 igr:lg:grid-cols-3">
                    {SALE_CHOICES.map((choice) => (
                        <label key={choice} className={card(sale === choice)}>
                            <input type="radio" name="agent-sale" checked={sale === choice} onChange={() => onChange(saleChoicePatch(choice))} className="igr:mt-0.5 igr:accent-primary" />
                            <span className="igr:min-w-0">
                                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                                    {t(`agent.notify.choices.${choice}`)}
                                    {choice === 'notify' ? <Badge variant="brand">{t('agent.notify.recommended')}</Badge> : null}
                                </span>
                                <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(store ? `agent.notify.choicesHelp.${choice}` : `agent.notify.choicesHelpServices.${choice}`)}</span>
                            </span>
                        </label>
                    ))}
                </div>
            </fieldset>
            {bookings ? (
                <fieldset className="igr:space-y-2">
                    <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.notify.booking')}</legend>
                    <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                        {([false, true] as const).map((handoff) => (
                            <label key={String(handoff)} className={card(rules.on_booking === handoff)}>
                                <input type="radio" name="agent-booking" checked={rules.on_booking === handoff} onChange={() => onChange({ on_booking: handoff })} className="igr:mt-0.5 igr:accent-primary" />
                                <span className="igr:min-w-0">
                                    <span className="igr:block igr:text-support igr:font-medium">{t(handoff ? 'agent.notify.bookingHandoff' : 'agent.notify.bookingAlone')}</span>
                                    <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(handoff ? 'agent.notify.bookingHandoffHelp' : 'agent.notify.bookingAloneHelp')}</span>
                                </span>
                            </label>
                        ))}
                    </div>
                </fieldset>
            ) : null}
            <fieldset className="igr:space-y-2">
                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('agent.notify.media')}</legend>
                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                    {(['ask', 'handoff'] as const).map((choice) => (
                        <label key={choice} className={card((rules.unreadable_media ?? 'ask') === choice)}>
                            <input
                                type="radio"
                                name="agent-media"
                                checked={(rules.unreadable_media ?? 'ask') === choice}
                                onChange={() => onChange({ unreadable_media: choice })}
                                className="igr:mt-0.5 igr:accent-primary"
                            />
                            <span className="igr:min-w-0">
                                <span className="igr:block igr:text-support igr:font-medium">{t(`agent.notify.mediaChoices.${choice}`)}</span>
                                <span className="igr:mt-0.5 igr:block igr:text-xs igr:text-muted-foreground">{t(`agent.notify.mediaHelp.${choice}`)}</span>
                            </span>
                        </label>
                    ))}
                </div>
            </fieldset>
            <p className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-xs igr:text-muted-foreground">
                <BellRing className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                {t('agent.notify.where')}
            </p>
        </Section>
    );
}

function ServicesSection({ data }: { data: AgentSettingsResponse }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const canLeads = useCan('manageServices');
    const activate = useActivateStrategy(workspace.id);
    const q = data.services?.qualification ?? { sets: 0, active: 0 };
    const b = data.services?.booking ?? { module: false, services: 0 };
    const turnOn = () =>
        activate.mutate(
            { key: 'chat_qualification' },
            {
                onSuccess: () => {
                    void qc.invalidateQueries({ queryKey: agentKeys.settings(workspace.id) });
                    toast.success(t('agent.page.services.qualificationOn'));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    return (
        <Section icon={CalendarCheck} tone="teal" title={t('agent.page.services.title')} description={t('agent.page.services.description')}>
            <div className="igr:grid igr:gap-3 igr:md:grid-cols-2">
                <div className="igr:flex igr:flex-col igr:gap-2 igr:rounded-lg igr:border igr:p-3">
                    <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                        <p className="igr:text-support igr:font-medium">{t('agent.page.services.qualification')}</p>
                        <Badge variant={q.active > 0 ? 'success' : 'outline'}>{q.active > 0 ? t('agent.page.services.on') : t('agent.page.services.off')}</Badge>
                    </div>
                    <p className="igr:flex-1 igr:text-xs igr:text-muted-foreground">
                        {q.active > 0 ? t('agent.page.services.qualificationActive', { count: q.active }) : t('agent.page.services.qualificationHelp')}
                    </p>
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {q.active === 0 && canLeads ? (
                            <Button type="button" size="sm" loading={activate.isPending} onClick={turnOn}>
                                {t('agent.page.services.qualificationTurnOn')}
                            </Button>
                        ) : null}
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/leads?tab=calificacion`}>{t(q.sets > 0 ? 'agent.page.services.editQuestions' : 'agent.page.services.writeQuestions')}</Link>
                        </Button>
                    </div>
                </div>
                <div className="igr:flex igr:flex-col igr:gap-2 igr:rounded-lg igr:border igr:p-3">
                    <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                        <p className="igr:text-support igr:font-medium">{t('agent.page.services.booking')}</p>
                        <Badge variant={b.module && b.services > 0 ? 'success' : 'outline'}>{b.module && b.services > 0 ? t('agent.page.services.on') : t('agent.page.services.off')}</Badge>
                    </div>
                    <p className="igr:flex-1 igr:text-xs igr:text-muted-foreground">
                        {!b.module ? t('agent.page.services.bookingNoPlan') : b.services > 0 ? t('agent.page.services.bookingActive', { count: b.services }) : t('agent.page.services.bookingHelp')}
                    </p>
                    <div>
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/${b.module ? 'agenda?pestana=servicios' : 'facturacion'}`}>
                                {t(!b.module ? 'agent.page.services.seePlans' : b.services > 0 ? 'agent.page.services.editServices' : 'agent.page.services.addServices')}
                            </Link>
                        </Button>
                    </div>
                </div>
            </div>
        </Section>
    );
}

function SandboxCard({
    data,
    dirty,
    procedure,
    onClearProcedure,
    lookup = null,
    agentKey = MAIN_AGENT,
}: {
    data: AgentSettingsResponse;
    dirty: boolean;
    procedure: string | null;
    onClearProcedure: () => void;
    /** Con varios agentes (0.23.0): «Probar como» con el agente elegido en el estudio o «Según las reglas». */
    lookup?: AgentLookup | null;
    agentKey?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const store = useSellsOnline();
    const sandbox = useSandbox(workspace.id);
    // Con cambios sin publicar, se prueba el borrador; «Probar lo publicado» muestra lo que ven hoy tus clientes (#32).
    const hasDraft = (data.draft?.pending ?? 0) > 0;
    const [config, setConfig] = useState<'draft' | 'published'>('draft');
    const procedures = useProcedures(workspace.id, procedure !== null);
    const testing = procedure !== null ? procedures.data?.procedures.find((p) => p.id === procedure) : undefined;
    const [history, setHistory] = useState<ChatMessage[]>([]);
    const [draft, setDraft] = useState('');
    const [last, setLast] = useState<SandboxResult | null>(null);
    // Las acciones propias (0.22.0) se nombran como las llamó el dueño.
    const tools = useActionTools([]);
    // Las fuentes de la biblioteca que usó cada respuesta (por su lugar en la conversación).
    const [sourcesAt, setSourcesAt] = useState<Record<number, string[]>>({});
    // Varios agentes (0.23.0): con quién se prueba y, por respuesta, quién respondió, por qué regla y los traspasos.
    const [as, setAs] = useState<string>(agentKey);
    const [agentAt, setAgentAt] = useState<Partial<Record<number, { who: string | null; lines: string[] }>>>({});
    const examples: readonly string[] = store ? ['price', 'shipping', 'human'] : ['price', 'book', 'human'];

    const ask = (text: string) => {
        if (text.trim() === '' || sandbox.isPending) return;
        const next: ChatMessage[] = [...history, { role: 'user', content: text.trim() }];
        setHistory(next);
        setDraft('');
        sandbox.mutate({ messages: next.slice(-20), config: hasDraft ? config : 'draft', procedure, agent: lookup ? as : null }, {
            onSuccess: (r) => {
                setLast(r);
                const titles = sourceTitles(r.sources);
                if (titles.length > 0) setSourcesAt((prev) => ({ ...prev, [next.length]: titles }));
                if (lookup) {
                    const who = r.agent ? agentLabel(r.agent.key === MAIN_AGENT ? lookup.main : r.agent) : null;
                    setAgentAt((prev) => ({ ...prev, [next.length]: { who, lines: sandboxAgentLines(t, r, lookup, as === ROUTE_AGENT) } }));
                }
                setHistory(appendSandboxReply(next, r, sandboxFallbackText(r, t, reasonLabel(t, r.handoff_reason ?? ''))));
            },
            onError: (err) => toast.error(errorMessage(err, t)),
        });
    };

    return (
        <Card className="igr:flex igr:flex-col igr:overflow-hidden">
            <CardHeader className="igr:border-b igr:pb-4">
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <span className="igr:relative igr:flex igr:size-2">
                        <span className="igr:absolute igr:inline-flex igr:size-full igr:animate-ping igr:rounded-full igr:bg-success/60 igr:motion-reduce:animate-none" />
                        <span className="igr:relative igr:inline-flex igr:size-2 igr:rounded-full igr:bg-success" />
                    </span>
                    {t('agent.page.test.title')}
                </CardTitle>
                <CardDescription>{t(store ? 'agent.sandbox.description' : 'agent.page.test.descriptionServices')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:flex igr:flex-1 igr:flex-col igr:gap-3 igr:pt-4">
                {dirty ? (
                    <p className="igr:rounded-md igr:bg-warning/10 igr:px-2.5 igr:py-1.5 igr:text-xs igr:text-warning">{t('agent.page.test.unsaved')}</p>
                ) : null}
                {hasDraft ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                        <SegmentedControl
                            size="sm"
                            label={t('agent.publish.testLabel')}
                            value={config}
                            onChange={setConfig}
                            options={[
                                { value: 'draft', label: t('agent.publish.testDraft') },
                                { value: 'published', label: t('agent.publish.testPublished') },
                            ]}
                        />
                        <span className="igr:text-xs igr:text-muted-foreground">{t(config === 'draft' ? 'agent.publish.testDraftHelp' : 'agent.publish.testPublishedHelp')}</span>
                    </div>
                ) : null}
                {lookup ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <Label htmlFor="sandbox-as" className="igr:text-support">
                            {t('agent.agents.sandbox.as')}
                        </Label>
                        <Select
                            id="sandbox-as"
                            className="igr:h-8 igr:w-auto igr:min-w-40"
                            value={as}
                            onChange={(e) => {
                                setAs(e.target.value);
                                setHistory([]);
                                setLast(null);
                                setSourcesAt({});
                                setAgentAt({});
                            }}
                        >
                            <option value={MAIN_AGENT}>{`${lookup.main.avatar?.trim() || '🤖'} ${t('agent.agents.main')}`}</option>
                            {lookup.agents.map((a) => (
                                <option key={a.key} value={a.key}>
                                    {agentLabel(a)}
                                </option>
                            ))}
                            <option value={ROUTE_AGENT}>{t('agent.agents.sandbox.route')}</option>
                        </Select>
                        {as === ROUTE_AGENT ? <span className="igr:text-xs igr:text-muted-foreground">{t('agent.agents.sandbox.routeHelp')}</span> : null}
                    </div>
                ) : null}
                {procedure !== null ? (
                    <Callout
                        tone="brand"
                        icon={ListChecks}
                        title={t('agent.procedures.testingTitle', { name: testing?.name ?? '…' })}
                        onDismiss={onClearProcedure}
                    >
                        {testing ? <span className="igr:line-clamp-2">{t('agent.procedures.testingBody', { trigger: testing.trigger })}</span> : null}
                    </Callout>
                ) : null}
                <ol className="igr:flex igr:min-h-64 igr:flex-col igr:gap-2 igr:rounded-lg igr:bg-muted/40 igr:p-3 igr:xl:max-h-[50vh] igr:xl:overflow-y-auto" aria-live="polite" aria-label={t('agent.sandbox.conversation')}>
                    {history.length === 0 ? (
                        <li className="igr:m-auto igr:max-w-60 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.page.test.empty')}</li>
                    ) : null}
                    {history.map((m, i) => (
                        <Fragment key={i}>
                        {m.role === 'assistant' && (agentAt[i]?.lines.length ?? 0) > 0 ? (
                            <li className="igr:flex igr:flex-col igr:items-center igr:gap-0.5 igr:self-center igr:text-center igr:text-[11px] igr:text-muted-foreground">
                                {agentAt[i]?.lines.map((line, k) => (
                                    <span key={k} className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:bg-card igr:px-2 igr:py-0.5">
                                        <ArrowRightLeft className="igr:size-3 igr:shrink-0" aria-hidden />
                                        {line}
                                    </span>
                                ))}
                            </li>
                        ) : null}
                        <li
                            className={
                                m.role === 'user'
                                    ? 'igr:max-w-[85%] igr:self-end igr:rounded-2xl igr:rounded-br-md igr:bg-primary igr:px-3 igr:py-2 igr:text-[13px] igr:text-primary-foreground'
                                    : 'igr:max-w-[85%] igr:self-start igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:text-[13px] igr:whitespace-pre-wrap'
                            }
                        >
                            {m.role === 'assistant' && agentAt[i]?.who ? <span className="igr:mb-0.5 igr:block igr:text-[11px] igr:font-medium igr:text-muted-foreground">{agentAt[i].who}</span> : null}
                            {m.role === 'assistant' ? <ChatText text={m.content} /> : m.content}
                            {m.role === 'assistant' && sourcesAt[i] ? (
                                <span className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1 igr:border-t igr:pt-1.5 igr:text-[11px] igr:text-muted-foreground">
                                    <BookOpen className="igr:mt-px igr:size-3 igr:shrink-0" aria-hidden />
                                    {t('agent.knowledge.sandboxSources', { list: sourcesAt[i].join(', ') })}
                                </span>
                            ) : null}
                        </li>
                        </Fragment>
                    ))}
                    {sandbox.isPending ? (
                        <li className="igr:flex igr:items-center igr:gap-1 igr:self-start igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3 igr:py-2.5">
                            <span className="igr:sr-only">{t('agent.sandbox.thinking')}</span>
                            {[0, 150, 300].map((delay) => (
                                <span
                                    key={delay}
                                    aria-hidden
                                    className="igr:size-1.5 igr:animate-bounce igr:rounded-full igr:bg-muted-foreground/60 igr:motion-reduce:animate-none"
                                    style={{ animationDelay: `${delay}ms` }}
                                />
                            ))}
                        </li>
                    ) : null}
                </ol>
                {last ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                        <Badge variant={statusBadge(last.status)}>{t(`agent.status.${last.status}`)}</Badge>
                        {/* Sin respuesta no hay cifras que verificar. */}
                        {last.status !== 'failed' ? (
                            <span className={last.validation?.ok === false || last.flagged ? 'igr:text-destructive' : 'igr:text-success'}>
                                {last.validation?.ok === false || last.flagged ? t('agent.page.test.unverified') : t('agent.page.test.verified')}
                            </span>
                        ) : null}
                        {(last.procedures ?? []).length > 0 ? (
                            <span className="igr:inline-flex igr:items-center igr:gap-1">
                                · <ListChecks className="igr:size-3" aria-hidden />
                                {t('agent.procedures.used', { list: (last.procedures ?? []).map((p) => p.name).join(', ') })}
                            </span>
                        ) : null}
                        {last.tool_calls.length > 0 ? <span>· {t('agent.page.test.used', { list: last.tool_calls.map((c) => tools.label(c.name)).join(', ') })}</span> : null}
                        {secondsLabel(last.latency_ms, workspace.locale) ? <span>· {t('agent.page.test.tookSeconds', { seconds: secondsLabel(last.latency_ms, workspace.locale) })}</span> : null}
                        {last.usage && last.usage.cost_usd !== null ? (
                            <span className="igr:basis-full">
                                {t('agent.page.test.cost', {
                                    cost: last.usage.cost_usd.toLocaleString(workspace.locale, { minimumFractionDigits: 4, maximumFractionDigits: 4 }),
                                    cached: cachedShare(last.usage),
                                })}
                            </span>
                        ) : null}
                    </div>
                ) : null}
                {last ? <SandboxActionNotes last={last} /> : null}
                {last ? <SandboxOrganizeNotes ops={last.organize} /> : null}
                {last?.status === 'failed' && last.error ? <SandboxFailure failure={last.error} /> : null}
                {last?.status === 'handoff' ? (
                    <Callout tone="warning" title={t('agent.sandbox.handoffTitle', { reason: reasonLabel(t, last.handoff_reason ?? '') })}>
                        {last.handoff_summary ? (
                            <>
                                <span className="igr:font-medium">{t('agent.sandbox.handoffSummary')}</span> {last.handoff_summary}
                            </>
                        ) : (
                            t('agent.sandbox.handoffNoSummary')
                        )}
                    </Callout>
                ) : null}
                {last?.team_notified ? (
                    <Callout tone="brand" icon={BellRing} title={t('agent.sandbox.notifiedTitle', { what: t(`agent.sandbox.notified.${last.team_notified}`, { defaultValue: t('agent.sandbox.notified.other') }) })}>
                        {t('agent.sandbox.notifiedBody')}
                    </Callout>
                ) : null}
                {history.length === 0 ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {testing?.example ? (
                            <Button type="button" size="sm" variant="outline" className="igr:h-auto igr:min-h-7 igr:rounded-full igr:py-1 igr:whitespace-normal igr:text-left" disabled={!data.ai_available} onClick={() => ask(testing.example ?? '')}>
                                <ListChecks aria-hidden />
                                {testing.example}
                            </Button>
                        ) : null}
                        {examples.map((k) => (
                            <Button key={k} type="button" size="sm" variant="outline" className="igr:h-auto igr:min-h-7 igr:rounded-full igr:py-1 igr:whitespace-normal igr:text-left" disabled={!data.ai_available} onClick={() => ask(t(`agent.page.test.examples.${store ? 'store' : 'services'}.${k}`))}>
                                {t(`agent.page.test.examples.${store ? 'store' : 'services'}.${k}`)}
                            </Button>
                        ))}
                    </div>
                ) : null}
                <div className="igr:flex igr:gap-2">
                    <Input
                        aria-label={t('agent.sandbox.message')}
                        placeholder={t(store ? 'agent.sandbox.placeholder' : 'agent.page.test.placeholderServices')}
                        value={draft}
                        maxLength={1000}
                        onChange={(e) => setDraft(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                ask(draft);
                            }
                        }}
                        disabled={!data.ai_available}
                    />
                    <Button type="button" size="icon" loading={sandbox.isPending} disabled={!data.ai_available || draft.trim() === ''} onClick={() => ask(draft)} aria-label={t('agent.sandbox.send')}>
                        <Send aria-hidden />
                    </Button>
                    <Button
                        type="button"
                        size="icon"
                        variant="outline"
                        onClick={() => {
                            setHistory([]);
                            setLast(null);
                            setSourcesAt({});
                            setAgentAt({});
                        }}
                        disabled={history.length === 0}
                        aria-label={t('agent.sandbox.reset')}
                    >
                        <RotateCcw aria-hidden />
                    </Button>
                </div>
                {!data.ai_available ? <p className="igr:text-xs igr:text-muted-foreground">{t('agent.page.test.noAi')}</p> : null}
            </CardContent>
        </Card>
    );
}

/** Una respuesta del agente con el formato de WhatsApp (*negrita*, _cursiva_, enlaces), como la ve el cliente (0.6.0). */
function ChatText({ text }: { text: string }) {
    return (
        <>
            {chatPieces(text).map((p, i) => {
                switch (p.kind) {
                    case 'bold':
                        return <strong key={i}>{p.text}</strong>;
                    case 'italic':
                        return <em key={i}>{p.text}</em>;
                    case 'strike':
                        return <s key={i}>{p.text}</s>;
                    case 'mono':
                        return (
                            <code key={i} className="igr:whitespace-pre-wrap igr:font-mono igr:text-[0.92em]">
                                {p.text}
                            </code>
                        );
                    case 'link':
                        return (
                            <a key={i} href={p.text} target="_blank" rel="noreferrer noopener" className="igr:break-all igr:text-primary igr:underline">
                                {p.text}
                            </a>
                        );
                    default:
                        return <span key={i}>{p.text}</span>;
                }
            })}
        </>
    );
}

/** Qué parte de lo que leyó el modelo salió de la caché (lo que más abarata cada respuesta). */
function cachedShare(u: { tokens_in: number; tokens_cached: number }): number {
    const total = u.tokens_in + u.tokens_cached;
    return total > 0 ? Math.round((u.tokens_cached / total) * 100) : 0;
}

/** Por qué el agente no respondió en la prueba (0.5.1): en palabras, con el detalle para el administrador y dónde arreglarlo. */
function SandboxFailure({ failure }: { failure: AiFailure }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fixTo = failure.fix === 'platform_ai' ? `/w/${workspace.id}/plataforma?pestana=ajustes&seccion=ai` : failure.fix === 'plan' ? `/w/${workspace.id}/facturacion` : null;

    return (
        <Callout tone="danger" title={t('agent.sandbox.failedTitle')}>
            <p>{failure.message}</p>
            {failure.detail ? <p className="igr:mt-1 igr:font-mono igr:text-caption igr:break-words igr:text-muted-foreground">{t('agent.sandbox.failedDetail', { detail: failure.detail })}</p> : null}
            {fixTo ? (
                <Button asChild size="sm" variant="outline" className="igr:mt-2">
                    <Link to={fixTo}>{t(failure.fix === 'plan' ? 'agent.sandbox.fixPlan' : 'agent.sandbox.fixAi')}</Link>
                </Button>
            ) : null}
        </Callout>
    );
}

function ReviewTab({ initialFilter = 'all' }: { initialFilter?: ReviewFilter }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const store = useSellsOnline();
    const [filter, setFilter] = useState<ReviewFilter>(initialFilter);
    const [days, setDays] = useState(30);
    const [page, setPage] = useState(1);
    const [open, setOpen] = useState<string | null>(null);
    const review = useAgentReview(workspace.id, filter, days, page);
    const mark = useReviewTurn(workspace.id);
    const locale = workspace.locale;

    if (review.isError) return <ErrorState error={review.error} onRetry={() => void review.refetch()} />;
    const s = review.data?.summary;
    const onMark = (row: TurnRow, status: 'ok' | 'wrong') =>
        mark.mutate({ id: row.id, status }, { onSuccess: () => toast.success(t('agent.review.marked')), onError: (e) => toast.error(errorMessage(e, t)) });

    return (
        <div className="igr:space-y-5">
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-4">
                {s ? (
                    <>
                        <StatCard label={t('agent.review.kpis.conversations')} value={s.conversations.toLocaleString(locale)} hint={t('agent.review.kpis.turns', { count: s.turns })} />
                        <StatCard label={t('agent.review.kpis.replied')} value={s.replied.toLocaleString(locale)} hint={t('agent.review.kpis.suggested', { count: s.suggested })} />
                        <StatCard
                            label={t('agent.review.kpis.handoffRate')}
                            value={s.handoff_rate === null ? '—' : formatPercent(s.handoff_rate, locale, 1)}
                            hint={t('agent.review.kpis.handoffs', { count: s.handoff })}
                            help={t('agent.page.review.handoffHelp')}
                        />
                        {store ? (
                            <StatCard
                                label={t('agent.review.kpis.sales')}
                                value={formatMoney(s.revenue, s.currency, locale)}
                                hint={t('agent.review.kpis.orders', { count: s.orders })}
                                help={t('agent.review.kpis.salesHelp')}
                            />
                        ) : (
                            <StatCard label={t('agent.review.kpis.flagged')} value={s.flagged.toLocaleString(locale)} hint={t('agent.review.kpis.flaggedHint')} />
                        )}
                    </>
                ) : (
                    Array.from({ length: 4 }, (_, i) => <StatCardSkeleton key={i} />)
                )}
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-3">
                <div>
                    <Label htmlFor="agent-filter">{t('agent.review.filter')}</Label>
                    <Select
                        id="agent-filter"
                        className="igr:mt-1.5 igr:w-52"
                        value={filter}
                        onChange={(e) => {
                            setFilter(e.target.value as ReviewFilter);
                            setPage(1);
                        }}
                    >
                        {(['all', 'flagged', 'handoff', 'replied', 'suggested', 'test'] as const).map((f) => (
                            <option key={f} value={f}>
                                {t(`agent.review.filters.${f}`)}
                            </option>
                        ))}
                    </Select>
                </div>
                <div>
                    <Label htmlFor="agent-days">{t('agent.review.period')}</Label>
                    <Select
                        id="agent-days"
                        className="igr:mt-1.5 igr:w-44"
                        value={days}
                        onChange={(e) => {
                            setDays(Number(e.target.value));
                            setPage(1);
                        }}
                    >
                        {[7, 30, 90].map((d) => (
                            <option key={d} value={d}>
                                {t('agent.review.lastDays', { count: d })}
                            </option>
                        ))}
                    </Select>
                </div>
            </div>
            {review.isPending ? (
                <Skeleton className="igr:h-64" />
            ) : review.data.data.length === 0 ? (
                <EmptyState illustration="conversations" title={t('agent.review.emptyTitle')} description={t('agent.review.emptyDescription')} />
            ) : (
                <Card>
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('agent.review.cols.when')}</TH>
                                <TH>{t('agent.review.cols.contact')}</TH>
                                <TH>{t('agent.review.cols.status')}</TH>
                                <TH>{t('agent.review.cols.tools')}</TH>
                                <TH>{t('agent.review.cols.numbers')}</TH>
                                <TH className="igr:text-right">{t('agent.review.cols.review')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {review.data.data.map((row) => (
                                <TR key={row.id}>
                                    <TD className="igr:text-xs igr:whitespace-nowrap igr:text-muted-foreground">{formatDateTime(row.created_at, locale, workspace.timezone)}</TD>
                                    <TD>
                                        <span className="igr:text-[13px]">{row.is_test ? t('agent.review.test') : (row.contact_name ?? '—')}</span>
                                        <span className="igr:ml-1.5 igr:text-xs igr:text-muted-foreground">{t(`agent.modes.${row.mode}`)}</span>
                                    </TD>
                                    <TD>
                                        <Badge variant={statusBadge(row.status)}>{t(`agent.status.${row.status}`)}</Badge>
                                        {row.handoff_reason ? <span className="igr:ml-1.5 igr:text-xs igr:text-muted-foreground">{reasonLabel(t, row.handoff_reason)}</span> : null}
                                    </TD>
                                    <TD className="igr:text-xs igr:text-muted-foreground">{row.tools.length > 0 ? row.tools.map((n) => t(`agent.tools.${n}`, { defaultValue: n })).join(', ') : '—'}</TD>
                                    <TD>
                                        {row.validation_ok ? (
                                            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-xs igr:text-success">
                                                <Check className="igr:size-3.5" aria-hidden />
                                                {t('agent.review.verified')}
                                            </span>
                                        ) : (
                                            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-xs igr:text-destructive">
                                                <CircleAlert className="igr:size-3.5" aria-hidden />
                                                {t('agent.review.unverified')}
                                            </span>
                                        )}
                                    </TD>
                                    <TD className="igr:text-right">
                                        <div className="igr:inline-flex igr:gap-1">
                                            <Button size="sm" variant="ghost" onClick={() => setOpen(row.id)}>
                                                {t('agent.review.details')}
                                            </Button>
                                            {/* «Corregir en el chat» (0.38.0): abre «Entrenar» con esta respuesta. */}
                                            {!row.is_test ? (
                                                <Button asChild size="icon" variant="ghost" title={t('agent.train.correctInChat')}>
                                                    <Link to={`/w/${workspace.id}/${trainingLink({ turn: row.id })}`} aria-label={t('agent.train.correctInChat')}>
                                                        <BotMessageSquare aria-hidden />
                                                    </Link>
                                                </Button>
                                            ) : null}
                                            <Button size="icon" variant={row.review_status === 'ok' ? 'secondary' : 'ghost'} aria-label={t('agent.review.markOk')} onClick={() => onMark(row, 'ok')}>
                                                <Check aria-hidden />
                                            </Button>
                                            <Button size="icon" variant={row.review_status === 'wrong' ? 'secondary' : 'ghost'} aria-label={t('agent.review.markWrong')} onClick={() => onMark(row, 'wrong')}>
                                                <ThumbsDown aria-hidden />
                                            </Button>
                                        </div>
                                    </TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                    {review.data.meta.last_page > 1 ? (
                        <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:p-3 igr:text-xs igr:text-muted-foreground">
                            <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                                {t('agent.review.prev')}
                            </Button>
                            <span>{t('agent.review.page', { page: review.data.meta.page, last: review.data.meta.last_page })}</span>
                            <Button size="sm" variant="outline" disabled={page >= review.data.meta.last_page} onClick={() => setPage(page + 1)}>
                                {t('agent.review.next')}
                            </Button>
                        </div>
                    ) : null}
                </Card>
            )}
            <TurnDialog id={open} onClose={() => setOpen(null)} />
        </div>
    );
}

function reasonLabel(t: TFunction, reason: string): string {
    const key = reasonKey(reason);
    return key === null ? reason : t(`agent.reasons.${key}`);
}

/**
 * «Corregir y enseñar» (0.10.0): lo que debió responder queda en «Lo que sabe» como pregunta frecuente y el agente lo
 * usa desde el siguiente mensaje.
 */
function TeachForm({ id, turn }: { id: string; turn: TurnDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const teach = useTeachTurn(workspace.id);
    const [open, setOpen] = useState(false);
    // Qué le enseñas (0.12.0): un dato (pregunta y respuesta en «Lo que sabe») o cómo responder (una lección).
    const [kind, setKind] = useState<'faq' | 'lesson'>('faq');
    const [question, setQuestion] = useState(turn.customer_text ?? '');
    const [answer, setAnswer] = useState('');
    if (turn.taught_source || turn.taught_lesson) {
        return (
            <p className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:border igr:border-success/30 igr:bg-success/8 igr:px-3 igr:py-2 igr:text-support">
                <GraduationCap className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success" aria-hidden />
                {t(turn.taught_lesson ? 'agent.teach.doneLesson' : 'agent.teach.done')}
            </p>
        );
    }
    if (!open) {
        return (
            <Button type="button" variant="outline" size="sm" onClick={() => setOpen(true)}>
                <GraduationCap aria-hidden />
                {t('agent.teach.open')}
            </Button>
        );
    }
    const lesson = kind === 'lesson';
    return (
        <div className="igr:space-y-3 igr:rounded-xl igr:border igr:border-primary/25 igr:bg-brand-soft/30 igr:p-3">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium">
                <GraduationCap className="igr:size-4 igr:text-primary" aria-hidden />
                {t('agent.teach.title')}
            </p>
            <SegmentedControl
                size="sm"
                label={t('agent.teach.kind')}
                value={kind}
                onChange={setKind}
                options={(['faq', 'lesson'] as const).map((k) => ({ value: k, label: t(`agent.teach.kinds.${k}`) }))}
            />
            <p className="igr:text-xs igr:text-muted-foreground">{t(lesson ? 'agent.teach.helpLesson' : 'agent.teach.help')}</p>
            {lesson ? null : (
                <div>
                    <Label htmlFor={`teach-q-${id}`}>{t('agent.teach.question')}</Label>
                    <Input id={`teach-q-${id}`} className="igr:mt-1" maxLength={500} value={question} onChange={(e) => setQuestion(e.target.value)} />
                </div>
            )}
            <div>
                <Label htmlFor={`teach-a-${id}`}>{t(lesson ? 'agent.teach.lesson' : 'agent.teach.answer')}</Label>
                <textarea
                    id={`teach-a-${id}`}
                    rows={lesson ? 3 : 4}
                    maxLength={lesson ? 280 : 5000}
                    value={answer}
                    onChange={(e) => setAnswer(e.target.value)}
                    placeholder={t(lesson ? 'agent.teach.lessonPlaceholder' : 'agent.teach.answerPlaceholder')}
                    className="igr:mt-1 igr:block igr:w-full igr:rounded-lg igr:border igr:border-input igr:bg-background igr:px-3 igr:py-2 igr:text-support igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                />
            </div>
            <div className="igr:flex igr:justify-end igr:gap-2">
                <Button type="button" variant="ghost" size="sm" onClick={() => setOpen(false)}>
                    {t('agent.teach.cancel')}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    disabled={answer.trim() === '' || (!lesson && question.trim() === '')}
                    loading={teach.isPending}
                    onClick={() =>
                        teach.mutate(
                            { id, kind, question: lesson ? null : question.trim() || null, answer: answer.trim() },
                            { onSuccess: () => toast.success(t(lesson ? 'agent.teach.savedLesson' : 'agent.teach.saved')), onError: (e) => toast.error(errorMessage(e, t)) },
                        )
                    }
                >
                    {t('agent.teach.save')}
                </Button>
            </div>
        </div>
    );
}

function TurnDialog({ id, onClose }: { id: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const turn = useAgentTurn(workspace.id, id);
    const canTeach = workspace.abilities.includes('manageInbox');
    return (
        <Dialog open={id !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('agent.review.detailTitle')}</DialogTitle>
                    <DialogDescription>{t('agent.review.detailDescription')}</DialogDescription>
                </DialogHeader>
                {turn.isPending ? (
                    <Skeleton className="igr:h-40" />
                ) : turn.isError ? (
                    <ErrorState error={turn.error} />
                ) : (
                    <div className="igr:max-h-[70vh] igr:space-y-3 igr:overflow-y-auto igr:text-[13px]">
                        {turn.data.customer_text || turn.data.reply_text ? (
                            <div className="igr-chat-bg-dots igr:space-y-2 igr:rounded-xl igr:border igr:p-3">
                                {turn.data.customer_text ? (
                                    <div className="igr:flex">
                                        <p className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3 igr:py-2 igr:whitespace-pre-wrap">{turn.data.customer_text}</p>
                                    </div>
                                ) : null}
                                {turn.data.reply_text ? (
                                    <div className="igr:flex igr:justify-end">
                                        <p className="igr:max-w-[85%] igr:rounded-2xl igr:rounded-br-md igr:border igr:border-violet-200 igr:bg-violet-50 igr:px-3 igr:py-2 igr:whitespace-pre-wrap igr:dark:border-violet-400/25 igr:dark:bg-violet-400/10">
                                            {turn.data.reply_text}
                                        </p>
                                    </div>
                                ) : null}
                            </div>
                        ) : null}
                        {id !== null && !turn.data.is_test && (turn.data.reply_text || turn.data.suggestion) ? (
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:rounded-lg igr:bg-brand-soft igr:px-3 igr:py-2">
                                <span className="igr:text-support">{t('agent.train.correctHint')}</span>
                                <Button asChild size="sm" variant="outline">
                                    <Link to={`/w/${workspace.id}/${trainingLink({ turn: id })}`}>
                                        <BotMessageSquare aria-hidden />
                                        {t('agent.train.correctInChat')}
                                    </Link>
                                </Button>
                            </div>
                        ) : null}
                        {canTeach && id !== null ? <TeachForm key={id} id={id} turn={turn.data} /> : null}
                        {turn.data.suggestion && !turn.data.reply_text ? (
                            <div>
                                <p className="igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.review.suggestion')}</p>
                                <p className="igr:mt-1 igr:rounded-md igr:bg-muted igr:p-2 igr:whitespace-pre-wrap">{turn.data.suggestion}</p>
                            </div>
                        ) : null}
                        {(turn.data.validation?.attempts ?? []).some((a) => !a.ok) ? (
                            <p className="igr:text-destructive">
                                {t('agent.review.unknownNumbers', {
                                    list:
                                        (turn.data.validation?.attempts ?? [])
                                            .flatMap((a) => a.unknown)
                                            .join(', ') || '—',
                                })}
                            </p>
                        ) : null}
                        {sourceTitles(turn.data.validation?.sources).length > 0 ? (
                            <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-muted-foreground">
                                <BookOpen className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                                {t('agent.knowledge.sandboxSources', { list: sourceTitles(turn.data.validation?.sources).join(', ') })}
                            </p>
                        ) : null}
                        <div>
                            <p className="igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.review.toolCalls')}</p>
                            {turn.data.tool_calls.length === 0 ? (
                                <p className="igr:mt-1 igr:text-muted-foreground">{t('agent.review.noTools')}</p>
                            ) : (
                                <ul className="igr:mt-1 igr:space-y-2">
                                    {turn.data.tool_calls.map((c, i) => (
                                        <li key={`${c.name}-${i}`} className="igr:rounded-md igr:border igr:p-2">
                                            <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                                                <Wrench className="igr:size-3.5" aria-hidden />
                                                {t(`agent.tools.${c.name}`, { defaultValue: c.name })}
                                            </p>
                                            <pre className="igr:mt-1 igr:overflow-x-auto igr:text-[11px] igr:text-muted-foreground">{JSON.stringify(c.input)}</pre>
                                            {c.error ? <p className="igr:mt-1 igr:text-xs igr:text-destructive">{c.error}</p> : <pre className="igr:mt-1 igr:overflow-x-auto igr:text-[11px] igr:whitespace-pre-wrap">{c.output}</pre>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                        <p className="igr:text-xs igr:text-muted-foreground">{t('agent.review.tokens', { input: turn.data.tokens_in, output: turn.data.tokens_out, ms: turn.data.latency_ms ?? 0 })}</p>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
