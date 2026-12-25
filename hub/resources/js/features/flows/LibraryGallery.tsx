import {
    BellRing,
    CalendarCheck,
    ChevronRight,
    CircleAlert,
    Heart,
    Mail,
    MessageCircle,
    MessageSquareReply,
    MessageSquareText,
    PencilRuler,
    Repeat,
    Search,
    SearchX,
    ShoppingCart,
    Sparkles,
    Star,
    Target,
    TimerReset,
    UserPlus,
    type LucideIcon,
} from 'lucide-react';
import { type ReactNode, useId, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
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
import { blockedByError } from '@/lib/staleQuery';
import { websCan } from '@/lib/webs';
import { toast } from '@/stores/toast';
import { useCreateFromLibrary, useFlowLibrary } from './api';
import { businessKind, servesAudience } from './business';
import { libraryFits } from './libraryFits';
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
    attention: { icon: TimerReset, tone: 'teal' },
};

const CHANNEL_ICON = { whatsapp: MessageCircle, email: Mail, sms: MessageSquareText, push: BellRing, chat: MessageSquareReply } as const;

/** Las recomendadas, hasta tres: una al lado de la otra. */
const GRID = 'igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3';

/** El orden de la galería: las recomendadas para la vertical primero, luego las de su tipo de negocio y el número. */
export function sortLibrary(flows: LibraryFlow[], kind: 'store' | 'services' | 'both'): LibraryFlow[] {
    // 0: hecha para este negocio; 1: sirve a los dos; 2: es del otro tipo de negocio.
    const fit = (f: LibraryFlow) => (!servesAudience(kind, f.audience) ? 2 : kind !== 'both' && f.audience === kind ? 0 : 1);
    return [...flows].sort((a, b) => (a.rank ?? 99) - (b.rank ?? 99) || fit(a) - fit(b) || a.number - b.number);
}

/**
 * La biblioteca como galería (rediseño v2 §11.4): por objetivo y para el tipo de negocio (en servicios, primero los de
 * servicios), con «Recomendadas para ti» en tarjetas según la vertical y el resto en filas (0.84.0), la vista previa del
 * recorrido y los mensajes antes de crear y la opción «desde cero». Las que son parte de una estrategia enlazan a ella.
 */
export function LibraryGallery({
    preview,
    onPreview,
    onFromScratch,
}: {
    /** La automatización que se está viendo antes de crearla (su clave, en la dirección: se puede compartir). */
    preview: string | null;
    onPreview: (key: string | null) => void;
    onFromScratch?: (() => void) | undefined;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const library = useFlowLibrary(workspace.id);
    const kind = businessKind(workspace);
    const [goal, setGoal] = useState<LibraryGoal | 'all'>('all');
    const [scope, setScope] = useState<'mine' | 'all'>(kind === 'both' ? 'all' : 'mine');
    const [query, setQuery] = useState('');

    const visible = useMemo(() => {
        const flows = library.data?.flows ?? [];
        const q = plain(query);
        return sortLibrary(
            flows.filter(
                (f) =>
                    (scope === 'all' || libraryFits(workspace, f)) &&
                    (goal === 'all' || f.goal === goal) &&
                    (q === '' || plain(`${f.name} ${f.description}`).includes(q)),
            ),
            kind,
        );
    }, [library.data, scope, goal, kind, query, workspace]);

    if (blockedByError(library)) {
        return <ErrorState error={library.error} onRetry={() => void library.refetch()} />;
    }
    if (library.isPending) {
        return (
            <div className="igr:space-y-4" aria-busy="true">
                <Skeleton className="igr:h-9 igr:w-full igr:max-w-2xl" />
                <div className={GRID}>
                    {Array.from({ length: 3 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-44 igr:rounded-xl igr:md:h-72" />
                    ))}
                </div>
                <Skeleton className="igr:h-96 igr:rounded-xl" />
            </div>
        );
    }
    // En un negocio de servicios, primero convertir contactos y las citas.
    const order: LibraryGoal[] = kind === 'services' ? ['convert_leads', 'appointments', ...library.data.meta.goals.filter((g) => g !== 'convert_leads' && g !== 'appointments')] : library.data.meta.goals;
    const goals = order.filter((g) => library.data.flows.some((f) => f.goal === g && (scope === 'all' || libraryFits(workspace, f))));
    const searching = plain(query) !== '';
    const recommended = goal === 'all' && !searching ? visible.filter((f) => f.rank !== null).slice(0, 3) : [];
    const inScope = library.data.flows.filter((f) => scope === 'all' || libraryFits(workspace, f));
    const rest = visible.filter((f) => !recommended.includes(f));
    const selected = library.data.flows.find((f) => f.key === preview) ?? null;

    return (
        <div className="igr:space-y-5">
            <StaleLine query={library} />
            <div className="igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:items-center igr:lg:justify-between">
                {/* La pestaña ya dice «Biblioteca»: el título queda para el lector de pantalla. La cuenta es la de lo que se ve. */}
                <h2 className="igr:sr-only">{t('flows.library.title')}</h2>
                <p className="igr:min-w-0 igr:text-support igr:text-muted-foreground">{t('flows.library.description', { count: inScope.length })}</p>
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
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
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
                            <LibraryCard key={f.key} flow={f} highlight showAudience={scope === 'all'} onPreview={() => onPreview(f.key)} />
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
                {rest.length > 0 || (onFromScratch && !searching) ? (
                    <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
                        {onFromScratch && !searching ? (
                            <Row
                                icon={PencilRuler}
                                tone="slate"
                                name={t('flows.library.fromScratch.title')}
                                description={t('flows.library.fromScratch.description')}
                                action={t('flows.library.fromScratch.action')}
                                onClick={onFromScratch}
                            />
                        ) : null}
                        {rest.map((f) => (
                            <LibraryRow key={f.key} flow={f} showAudience={scope === 'all'} onPreview={() => onPreview(f.key)} />
                        ))}
                    </ul>
                ) : null}
            </section>
            <LibraryPreviewSheet flow={selected} onClose={() => onPreview(null)} />
        </div>
    );
}

/**
 * Una fila de la biblioteca (0.84.0, guía v5: filas en vez de tarjetas repetidas). Toda la fila es un solo botón o enlace: en el
 * computador muestra su acción a la derecha y, en el celular, basta con tocarla.
 */
function Row({
    icon,
    tone,
    name,
    badge,
    description,
    meta,
    action,
    to,
    onClick,
}: {
    icon: LucideIcon;
    tone: IconTone;
    name: string;
    badge?: ReactNode;
    description: string;
    meta?: ReactNode;
    action: string;
    /** A dónde lleva; sin él, `onClick`. */
    to?: string | null;
    onClick?: () => void;
}) {
    const id = useId();
    const described = { 'aria-labelledby': `${id}-name ${id}-action`, 'aria-describedby': `${id}-text` };
    const style =
        'igr:group igr:flex igr:w-full igr:items-center igr:gap-3 igr:px-4 igr:py-3.5 igr:text-left igr:transition-colors igr:hover:bg-muted/50 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset';
    const body = (
        <>
            <IconTile icon={icon} tone={tone} className="igr:max-sm:self-start" />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <span id={`${id}-name`} className="igr:font-medium igr:text-foreground">
                        {name}
                    </span>
                    {badge}
                </span>
                <span id={`${id}-text`} className="igr:mt-0.5 igr:block">
                    <span className="igr:line-clamp-2 igr:text-support igr:text-muted-foreground">{description}</span>
                    {meta}
                </span>
            </span>
            <span id={`${id}-action`} className={cn(buttonVariants({ variant: 'soft', size: 'sm' }), 'igr:shrink-0 igr:max-md:hidden')}>
                {action}
            </span>
            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:md:hidden" aria-hidden />
        </>
    );
    return (
        <li>
            {to ? (
                <Link to={to} className={style} {...described}>
                    {body}
                </Link>
            ) : (
                <button type="button" onClick={onClick} className={style} {...described}>
                    {body}
                </button>
            )}
        </li>
    );
}

function LibraryRow({ flow: f, onPreview, showAudience }: { flow: LibraryFlow; onPreview: () => void; showAudience: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const spec = GOAL_ICON[f.goal];
    const own = f.module ? `/w/${workspace.id}/${f.module}` : f.created_flow_id ? `/w/${workspace.id}/flujos/${f.created_flow_id}` : null;
    return (
        <Row
            icon={spec.icon}
            tone={spec.tone}
            name={f.name}
            badge={f.created_flow_id ? <Badge variant="success">{t('flows.library.inUse')}</Badge> : null}
            description={f.description}
            meta={<LibraryMeta flow={f} showAudience={showAudience} className="igr:mt-1" />}
            action={t(f.module ? 'flows.library.configure' : f.created_flow_id ? 'flows.library.open' : canManage && f.trigger?.type !== 'watch' ? 'flows.library.review' : 'flows.library.preview')}
            to={own}
            onClick={onPreview}
        />
    );
}

/** Por dónde escribe, cuántos mensajes, el cupón que da y lo que le falta: igual en la tarjeta y en la fila. */
function LibraryMeta({ flow: f, showAudience, className }: { flow: LibraryFlow; showAudience: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const noOrders = f.needs_orders === true && !websCan(workspace, 'orders');
    const words = [
        f.channels.length > 0 ? t('flows.library.messagesCount', { count: f.messages }) : null,
        // El descuento se dice antes de abrirla: es plata de cada venta (0.84.0).
        f.channels.length > 0 && f.discount !== null ? t('flows.library.givesCoupon', { percent: f.discount }) : null,
        showAudience && f.audience !== 'both' ? t(`flows.library.audience.${f.audience}`) : null,
    ].filter(Boolean);
    const lacks = (f.needs ?? []).filter((n) => !n.ready);
    return (
        <>
            {words.length > 0 ? (
                <span className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-1 igr:text-caption igr:text-muted-foreground', className)}>
                    {f.channels.map((c) => {
                        const Icon = CHANNEL_ICON[c];
                        return <Icon key={c} className="igr:size-3.5" aria-label={t(`flows.channels.${c}`)} role="img" />;
                    })}
                    <span>{words.join(' · ')}</span>
                </span>
            ) : null}
            {/* Lo que no arrancaría nunca (0.95.0) se dice antes de abrirla: esta tienda no manda sus pedidos. */}
            {noOrders ? <Missing>{t('flows.library.needsOrders')}</Missing> : null}
            {f.missing_templates.length > 0 && !f.created_flow_id && !noOrders ? <Missing>{t('flows.library.missingShort', { count: f.missing_templates.length })}</Missing> : null}
            {/* Sin eso se puede dejar lista, pero nadie entra (0.93.0). */}
            {lacks[0] && !f.created_flow_id && !noOrders ? (
                <Missing>{lacks.length === 1 ? t('flowsWaiting.library.missing', { what: lacks[0].text.charAt(0).toLocaleLowerCase() + lacks[0].text.slice(1) }) : t('flowsWaiting.library.missingMore', { count: lacks.length })}</Missing>
            ) : null}
        </>
    );
}

function Missing({ children }: { children: ReactNode }) {
    return (
        <span className="igr:mt-1.5 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-warning">
            <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
            <span>{children}</span>
        </span>
    );
}

/** Crea el flujo de la biblioteca (activo o en borrador para personalizar) y avisa en palabras qué pasó. */
export function useRunLibraryFlow() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateFromLibrary(workspace.id);
    const navigate = useNavigate();
    /** `discount`: el porcentaje que puso la persona (0, sin descuento); null deja el de la biblioteca. */
    const run = (flow: Pick<LibraryFlow, 'key'>, activate: boolean, done?: () => void, discount: number | null = null) =>
        create.mutate(
            { key: flow.key, activate, ...(discount === null ? {} : { discount }) },
            {
                onSuccess: (detail) => {
                    done?.();
                    if (detail.existing) {
                        // La creó otra persona u otra pestaña mientras tanto: se abre esa en vez de dejar dos iguales.
                        toast.info(t(detail.activated ? 'flows.library.alreadyActive' : 'flows.library.already', { name: detail.name }));
                        void navigate(`/w/${workspace.id}/flujos/${detail.id}`);
                        return;
                    }
                    if (activate && detail.activated) {
                        toast.success(t('flows.library.activated', { name: detail.name }));
                        return;
                    }
                    if (activate) {
                        // Sin el canal conectado, el motivo exacto («Conecta WhatsApp en Conexiones…»).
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
    const spec = GOAL_ICON[f.goal];
    const Goal = spec.icon;

    return (
        <Card className={cn('igr:group igr:flex igr:flex-col igr:overflow-hidden igr:transition-shadow igr:hover:shadow-md', highlight && 'igr:border-primary/30 igr:ring-1 igr:ring-primary/10')}>
            {/* La miniatura del recorrido abre lo que va a salir; en el celular basta el botón. Las que hace su módulo no tienen pasos aquí. */}
            {f.module ? (
                <div className="igr:relative igr:flex igr:h-28 igr:items-center igr:justify-center igr:gap-3 igr:border-b igr:bg-muted/50 igr:px-4 igr:max-md:hidden">
                    <IconTile icon={spec.icon} tone={spec.tone} size="lg" />
                    <p className="igr:max-w-44 igr:text-caption igr:text-muted-foreground">{t('flows.library.moduleThumb')}</p>
                </div>
            ) : (
                <button
                    type="button"
                    onClick={onPreview}
                    aria-label={t('flows.library.previewOf', { name: f.name })}
                    className="igr:relative igr:flex igr:h-28 igr:items-center igr:justify-center igr:border-b igr:max-md:hidden igr:bg-muted/50 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-muted igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset"
                >
                    <MiniDiagram shape={f.shape} className="igr:max-h-full" />
                </button>
            )}
            <div className="igr:flex igr:flex-1 igr:flex-col igr:p-4">
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                    <p className="igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                        <Goal className="igr:size-3.5 igr:shrink-0" aria-hidden />
                        <span className="igr:truncate">{t(`flows.library.goals.${f.goal}`)}</span>
                    </p>
                    {f.created_flow_id ? <Badge variant="success">{t('flows.library.inUse')}</Badge> : null}
                </div>
                <h4 className="igr:mt-1 igr:leading-snug igr:font-semibold igr:text-foreground">{f.name}</h4>
                <p className="igr:mt-1 igr:line-clamp-3 igr:text-support igr:text-muted-foreground">{f.description}</p>
                <LibraryMeta flow={f} showAudience={showAudience} className="igr:mt-3" />
                <div className="igr:mt-auto igr:pt-4">
                    {f.module ? (
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/${f.module}`}>{t('flows.library.configure')}</Link>
                        </Button>
                    ) : f.created_flow_id ? (
                        <Button asChild size="sm" variant="outline">
                            <Link to={`/w/${workspace.id}/flujos/${f.created_flow_id}`}>{t('flows.library.open')}</Link>
                        </Button>
                    ) : (
                        // Nunca se activa de un toque: primero se ve qué va a salir, cuándo y con qué descuento (0.84.0, M14).
                        <Button size="sm" variant="soft" onClick={onPreview}>
                            {t(canManage && f.trigger?.type !== 'watch' ? 'flows.library.review' : 'flows.library.preview')}
                        </Button>
                    )}
                </div>
            </div>
        </Card>
    );
}
