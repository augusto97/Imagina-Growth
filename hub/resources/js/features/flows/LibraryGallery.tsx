import {
    BellRing,
    CalendarCheck,
    CircleAlert,
    Eye,
    Flag,
    Heart,
    Mail,
    MessageCircle,
    MessageSquareText,
    PencilRuler,
    Plus,
    Repeat,
    Rocket,
    Search,
    SearchX,
    ShoppingCart,
    Sparkles,
    Star,
    Target,
    UserPlus,
    type LucideIcon,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useCreateFromLibrary, useFlowLibrary } from './api';
import { businessKind, servesAudience } from './business';
import { eventLabel } from './catalog';
import { plain } from './listView';
import { MiniDiagram } from './MiniDiagram';
import { LibraryPreviewSheet } from './LibraryPreviewSheet';
import type { LibraryFlow, LibraryGoal } from './types';

export const GOAL_ICON: Record<LibraryGoal, { icon: LucideIcon; tone: IconTone }> = {
    recover_sales: { icon: ShoppingCart, tone: 'orange' },
    sell_again: { icon: Repeat, tone: 'indigo' },
    loyalty: { icon: Heart, tone: 'rose' },
    capture: { icon: UserPlus, tone: 'teal' },
    reputation: { icon: Star, tone: 'amber' },
    convert_leads: { icon: Target, tone: 'violet' },
    appointments: { icon: CalendarCheck, tone: 'sky' },
};

const CHANNEL_ICON = { whatsapp: MessageCircle, email: Mail, sms: MessageSquareText, push: BellRing } as const;

/** La rejilla de la galería: dos, tres y, en pantallas anchas, cuatro por fila. */
const GRID = 'igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3 igr:min-[1800px]:grid-cols-4';

/** El orden de la galería: las recomendadas para la vertical primero, luego las de su tipo de negocio y el número. */
export function sortLibrary(flows: LibraryFlow[], kind: 'store' | 'services' | 'both'): LibraryFlow[] {
    // 0: hecha para este negocio; 1: sirve a los dos; 2: es del otro tipo de negocio.
    const fit = (f: LibraryFlow) => (!servesAudience(kind, f.audience) ? 2 : kind !== 'both' && f.audience === kind ? 0 : 1);
    return [...flows].sort((a, b) => (a.rank ?? 99) - (b.rank ?? 99) || fit(a) - fit(b) || a.number - b.number);
}

/**
 * La biblioteca como galería (rediseño v2 §11.4): por objetivo y para el tipo de negocio (en servicios, primero los de
 * servicios), con «Recomendadas para ti» según la vertical, la vista previa del recorrido y los mensajes antes de crear
 * y la opción «desde cero». Las que son parte de una estrategia enlazan a ella.
 */
export function LibraryGallery({ onFromScratch }: { onFromScratch?: (() => void) | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const library = useFlowLibrary(workspace.id);
    const kind = businessKind(workspace);
    const [goal, setGoal] = useState<LibraryGoal | 'all'>('all');
    const [scope, setScope] = useState<'mine' | 'all'>(kind === 'both' ? 'all' : 'mine');
    const [preview, setPreview] = useState<string | null>(null);
    const [query, setQuery] = useState('');

    const visible = useMemo(() => {
        const flows = library.data?.flows ?? [];
        const q = plain(query);
        return sortLibrary(
            flows.filter(
                (f) =>
                    (scope === 'all' || servesAudience(kind, f.audience)) &&
                    (goal === 'all' || f.goal === goal) &&
                    (q === '' || plain(`${f.name} ${f.description}`).includes(q)),
            ),
            kind,
        );
    }, [library.data, scope, goal, kind, query]);

    if (library.isError) {
        return <ErrorState error={library.error} onRetry={() => void library.refetch()} />;
    }
    if (library.isPending) {
        return (
            <div className="igr:space-y-4" aria-busy="true">
                <Skeleton className="igr:h-9 igr:w-full igr:max-w-2xl" />
                <div className={GRID}>
                    {Array.from({ length: 6 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-80 igr:rounded-xl" />
                    ))}
                </div>
            </div>
        );
    }
    // En un negocio de servicios, primero convertir contactos y las citas.
    const order: LibraryGoal[] = kind === 'services' ? ['convert_leads', 'appointments', ...library.data.meta.goals.filter((g) => g !== 'convert_leads' && g !== 'appointments')] : library.data.meta.goals;
    const goals = order.filter((g) => library.data.flows.some((f) => f.goal === g && (scope === 'all' || servesAudience(kind, f.audience))));
    const searching = plain(query) !== '';
    const recommended = goal === 'all' && !searching ? visible.filter((f) => f.rank !== null).slice(0, 3) : [];
    const inScope = library.data.flows.filter((f) => scope === 'all' || servesAudience(kind, f.audience));
    const rest = visible.filter((f) => !recommended.includes(f));
    const selected = library.data.flows.find((f) => f.key === preview) ?? null;

    return (
        <div className="igr:space-y-5">
            <div className="igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:items-end igr:lg:justify-between">
                <div className="igr:min-w-0">
                    <h2 className="igr:text-section igr:font-semibold">{t('flows.library.title')}</h2>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('flows.library.description', { count: library.data.flows.length })}</p>
                </div>
                {kind !== 'both' ? (
                    <SegmentedControl
                        label={t('flows.library.scope.label')}
                        value={scope}
                        onChange={setScope}
                        className="igr:shrink-0 igr:self-start"
                        options={(['mine', 'all'] as const).map((v) => ({ value: v, label: t(`flows.library.scope.${v}`, { context: v === 'mine' ? kind : undefined }) }))}
                    />
                ) : null}
            </div>
            <div className="igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:items-center igr:lg:justify-between">
                <ChipGroup label={t('flows.library.goalsLabel')} scroll className="igr:min-w-0">
                    {(['all', ...goals] as const).map((g) => {
                        const spec = g === 'all' ? null : GOAL_ICON[g];
                        return (
                            <Chip
                                key={g}
                                pressed={goal === g}
                                icon={spec?.icon ?? Sparkles}
                                count={inScope.filter((f) => g === 'all' || f.goal === g).length}
                                onClick={() => setGoal(g)}
                            >
                                {t(`flows.library.goals.${g}`)}
                            </Chip>
                        );
                    })}
                </ChipGroup>
                <div className="igr:relative igr:w-full igr:shrink-0 igr:lg:w-64">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-2.5 igr:left-3 igr:size-4 igr:text-muted-foreground" aria-hidden />
                    <Input
                        type="search"
                        className="igr:pl-9"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('flows.library.search')}
                        aria-label={t('flows.library.search')}
                    />
                </div>
            </div>
            {!library.data.whatsappConnected ? (
                <Callout
                    tone="info"
                    title={t('flows.library.noWhatsappTitle')}
                    action={
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/conexiones`}>{t('flows.library.connectWhatsapp')}</Link>
                        </Button>
                    }
                >
                    {t('flows.library.noWhatsapp')}
                </Callout>
            ) : null}
            {recommended.length > 0 ? (
                <section aria-labelledby="lib-recommended" className="igr:space-y-2">
                    <h3 id="lib-recommended" className="igr:flex igr:items-center igr:gap-1.5 igr:text-support igr:font-semibold">
                        <Sparkles className="igr:size-3.5 igr:text-primary" aria-hidden />
                        {t('flows.library.recommended')}
                    </h3>
                    <div className={GRID}>
                        {recommended.map((f) => (
                            <LibraryCard key={f.key} flow={f} highlight showAudience={scope === 'all'} onPreview={() => setPreview(f.key)} />
                        ))}
                    </div>
                </section>
            ) : null}
            <section aria-label={t('flows.library.allLabel')} className="igr:space-y-2">
                {recommended.length > 0 ? <h3 className="igr:text-support igr:font-semibold">{t(goal === 'all' ? 'flows.library.moreAll' : 'flows.library.more')}</h3> : null}
                {searching && visible.length === 0 ? (
                    <div className="igr:flex igr:flex-col igr:items-center igr:gap-2 igr:rounded-xl igr:bg-muted/60 igr:px-4 igr:py-10 igr:text-center">
                        <SearchX className="igr:size-6 igr:text-muted-foreground" aria-hidden />
                        <p className="igr:font-medium">{t('flows.library.noMatch', { query: query.trim() })}</p>
                        <Button variant="outline" size="sm" onClick={() => setQuery('')}>
                            {t('flows.library.clearSearch')}
                        </Button>
                    </div>
                ) : null}
                <div className={GRID}>
                    {onFromScratch && !searching ? <FromScratchCard onClick={onFromScratch} /> : null}
                    {rest.map((f) => (
                        <LibraryCard key={f.key} flow={f} showAudience={scope === 'all'} onPreview={() => setPreview(f.key)} />
                    ))}
                </div>
            </section>
            <LibraryPreviewSheet flow={selected} onClose={() => setPreview(null)} />
        </div>
    );
}

function FromScratchCard({ onClick }: { onClick: () => void }) {
    const { t } = useTranslation();
    return (
        <button
            type="button"
            onClick={onClick}
            className="igr:flex igr:min-h-72 igr:flex-col igr:items-center igr:justify-center igr:gap-2 igr:rounded-xl igr:border igr:border-dashed igr:bg-card/60 igr:p-5 igr:text-center igr:transition-colors igr:hover:border-primary/50 igr:hover:bg-brand-soft/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
        >
            <IconTile icon={PencilRuler} tone="slate" />
            <span className="igr:font-semibold igr:text-foreground">{t('flows.library.fromScratch.title')}</span>
            <span className="igr:max-w-60 igr:text-support igr:text-muted-foreground">{t('flows.library.fromScratch.description')}</span>
            <span className="igr:mt-1 igr:inline-flex igr:items-center igr:gap-1 igr:text-support igr:font-medium igr:text-primary">
                <Plus className="igr:size-3.5" aria-hidden />
                {t('flows.library.fromScratch.action')}
            </span>
        </button>
    );
}

/** Crea el flujo de la biblioteca (activo o en borrador para personalizar) y avisa en palabras qué pasó. */
export function useRunLibraryFlow() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateFromLibrary(workspace.id);
    const navigate = useNavigate();
    const run = (flow: Pick<LibraryFlow, 'key'>, activate: boolean, done?: () => void) =>
        create.mutate(
            { key: flow.key, activate },
            {
                onSuccess: (detail) => {
                    done?.();
                    if (activate && detail.activated) {
                        toast.success(t('flows.library.activated', { name: detail.name }));
                        return;
                    }
                    if (activate) {
                        // Sin el canal conectado, el motivo exacto («Conecta WhatsApp en Canales…»).
                        toast.info(t('flows.library.createdDraft', { name: detail.name }), detail.issues.channel?.[0]);
                    }
                    void navigate(`/w/${workspace.id}/flujos/${detail.id}`);
                },
                onError: (error) => toast.error(t('flows.builder.saveFailed'), isApiError(error) ? error.message : undefined),
            },
        );
    return { run, pending: create.isPending, variables: create.variables };
}

export function LibraryCard({ flow: f, onPreview, highlight = false, showAudience = false }: { flow: LibraryFlow; onPreview: () => void; highlight?: boolean; showAudience?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const { run, pending, variables } = useRunLibraryFlow();
    const spec = GOAL_ICON[f.goal];
    const busy = (activate: boolean) => pending && variables?.key === f.key && variables.activate === activate;
    const Goal = spec.icon;

    return (
        <Card className={cn('igr:group igr:flex igr:flex-col igr:overflow-hidden igr:transition-shadow igr:hover:shadow-md', highlight && 'igr:border-primary/30 igr:ring-1 igr:ring-primary/10')}>
            {/* La miniatura del recorrido: abre «Ver recorrido». Las que hace su módulo no tienen pasos aquí. */}
            {f.module ? (
                <div className="igr:relative igr:flex igr:h-28 igr:items-center igr:justify-center igr:gap-3 igr:border-b igr:bg-muted/50 igr:px-4">
                    <IconTile icon={spec.icon} tone={spec.tone} size="lg" />
                    <p className="igr:max-w-44 igr:text-caption igr:text-muted-foreground">{t('flows.library.moduleThumb')}</p>
                </div>
            ) : (
                <button
                    type="button"
                    onClick={onPreview}
                    aria-label={t('flows.library.previewOf', { name: f.name })}
                    className="igr:relative igr:flex igr:h-28 igr:items-center igr:justify-center igr:border-b igr:bg-muted/50 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-muted igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset"
                >
                    <MiniDiagram shape={f.shape} className="igr:max-h-full" />
                    <span className="igr:absolute igr:right-2 igr:bottom-2 igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:bg-card/90 igr:px-1.5 igr:py-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground igr:opacity-0 igr:shadow-xs igr:transition-opacity igr:group-hover:opacity-100">
                        <Eye className="igr:size-3" aria-hidden />
                        {t('flows.library.preview')}
                    </span>
                </button>
            )}
            <div className="igr:flex igr:flex-1 igr:flex-col igr:p-4">
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                    <p className="igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                        <Goal className="igr:size-3.5 igr:shrink-0" aria-hidden />
                        <span className="igr:truncate">{t(`flows.library.goals.${f.goal}`)}</span>
                    </p>
                    {f.created_flow_id ? <Badge variant="success">{t('flows.library.inUse')}</Badge> : f.module ? <Badge variant="outline">{t('flows.library.byModule')}</Badge> : null}
                </div>
                <h4 className="igr:mt-1 igr:font-semibold igr:leading-snug igr:text-foreground">{f.name}</h4>
                <p className="igr:mt-1 igr:line-clamp-2 igr:text-support igr:text-muted-foreground">{f.description}</p>
                <dl className="igr:mt-3 igr:space-y-1 igr:text-caption igr:text-muted-foreground">
                    {f.goal_event ? (
                        <div className="igr:flex igr:items-start igr:gap-1.5">
                            <dt className="igr:sr-only">{t('flows.library.endsLabel')}</dt>
                            <Flag className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                            <dd>{t('flows.library.endsWhen', { event: eventLabel(t, f.goal_event) })}</dd>
                        </div>
                    ) : null}
                    {f.channels.length > 0 ? (
                        <div className="igr:flex igr:items-center igr:gap-1.5">
                            <dt className="igr:sr-only">{t('flows.library.channelsLabel')}</dt>
                            <dd className="igr:inline-flex igr:items-center igr:gap-1.5">
                                {f.channels.map((c) => {
                                    const Icon = CHANNEL_ICON[c];
                                    return <Icon key={c} className="igr:size-3.5" aria-label={t(`flows.channels.${c}`)} role="img" />;
                                })}
                                <span>{t('flows.library.messagesCount', { count: f.messages })}</span>
                                {f.steps > 0 ? <span>· {t('flows.list.steps', { count: f.steps })}</span> : null}
                            </dd>
                        </div>
                    ) : null}
                    {showAudience && f.audience !== 'both' ? <dd>{t(`flows.library.audience.${f.audience}`)}</dd> : null}
                </dl>
                {f.missing_templates.length > 0 && !f.created_flow_id ? (
                    <p className="igr:mt-2 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-warning">
                        <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                        <span>{t('flows.library.missingShort', { count: f.missing_templates.length })}</span>
                    </p>
                ) : null}
                <div className="igr:mt-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:pt-4">
                    {f.module ? (
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/${f.module}`}>{t('flows.library.configure')}</Link>
                        </Button>
                    ) : f.created_flow_id ? (
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/flujos/${f.created_flow_id}`}>{t('flows.library.open')}</Link>
                        </Button>
                    ) : canManage ? (
                        f.missing_templates.length > 0 ? (
                            <Button size="sm" variant="soft" loading={busy(false)} onClick={() => run(f, false)}>
                                {t('flows.library.customize')}
                            </Button>
                        ) : (
                            <Button size="sm" variant="soft" loading={busy(true)} onClick={() => run(f, true)}>
                                {t('flows.library.activate')}
                            </Button>
                        )
                    ) : null}
                    {!f.module ? (
                        <Button size="sm" variant="ghost" onClick={onPreview}>
                            <Eye />
                            {t('flows.library.preview')}
                        </Button>
                    ) : null}
                    {f.strategy ? (
                        <Link
                            to={`/w/${workspace.id}/estrategias/${encodeURIComponent(f.strategy)}`}
                            className="igr:ml-auto igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-primary igr:hover:underline"
                        >
                            <Rocket className="igr:size-3" aria-hidden />
                            {t('flows.library.strategy')}
                        </Link>
                    ) : null}
                </div>
            </div>
        </Card>
    );
}
