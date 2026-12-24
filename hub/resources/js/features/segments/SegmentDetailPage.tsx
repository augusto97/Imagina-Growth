import {
    ArrowLeft,
    Camera,
    Copy,
    Download,
    Lightbulb,
    Lock,
    Mail,
    Megaphone,
    MessageCircle,
    MessagesSquare,
    Pencil,
    RefreshCw,
    Target,
    Trash2,
    Users,
    Workflow,
} from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { CarryItem, CarryNotice } from '@/features/agency-rollout/Carry';
import { useBusiness } from '@/features/contacts/business';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { exportUrl, useSegment, useSegmentAction, useSegmentMembers, useSegmentOptions, useStaticMembers } from './api';
import { BuilderContext } from './builder/context';
import { GroupEditor } from './builder/GroupEditor';
import { isSlow } from './computing';
import { DeleteSegmentDialog, SnapshotDialog } from './dialogs';
import { summarize } from './humanize';
import { explain, lookOf } from './look';
import { SampleTable } from './PreviewPanel';
import { ComputingLabel, TrendChange } from './SegmentList';
import { ReachBar } from './SegmentPeek';
import { SizeChart } from './SizeChart';
import { UseGroupDialog } from './UseGroupDialog';
import { UseInAdsDialog } from './UseInAdsDialog';
import type { DuplicateState } from './SegmentBuilderPage';
import type { SegmentContact, SegmentDetail } from './types';

export function SegmentDetailPage() {
    const { t } = useTranslation();
    const { segmentId = '' } = useParams();
    const { workspace } = useWorkspace();
    const segment = useSegment(workspace.id, segmentId);

    if (segment.isPending) {
        return (
            <div className="igr:space-y-5" aria-busy>
                <div className="igr:flex igr:items-center igr:gap-3">
                    <Skeleton className="igr:size-10 igr:rounded-xl" />
                    <div className="igr:space-y-2">
                        <Skeleton className="igr:h-6 igr:w-64" />
                        <Skeleton className="igr:h-4 igr:w-96 igr:max-w-full" />
                    </div>
                </div>
                <div className="igr:grid igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                    <div className="igr:space-y-5">
                        <Skeleton className="igr:h-64 igr:rounded-xl" />
                        <Skeleton className="igr:h-80 igr:rounded-xl" />
                    </div>
                    <Skeleton className="igr:h-96 igr:rounded-xl" />
                </div>
            </div>
        );
    }
    if (blockedByError(segment)) {
        // Un enlace viejo o de otro negocio: que lo diga y deje volver (no «Algo salió mal»).
        if (isApiError(segment.error) && segment.error.status === 404) {
            return (
                <EmptyState
                    illustration="search"
                    title={t('segments.detail.notFound')}
                    description={t('segments.detail.notFoundHelp')}
                    action={
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/segmentos`}>
                                <ArrowLeft />
                                {t('segments.detail.backToList')}
                            </Link>
                        </Button>
                    }
                />
            );
        }
        return <ErrorState error={segment.error} onRetry={() => void segment.refetch()} />;
    }
    return (
        <>
            <StaleLine query={segment} />
            <Detail segment={segment.data} now={segment.dataUpdatedAt} />
        </>
    );
}

/**
 * El detalle de un grupo (0.61.0, a lo Klaviyo): a la izquierda cuántos son y cómo ha cambiado su tamaño, y quiénes
 * están; a la derecha qué hacer con él, a cuántos se les puede escribir y sus condiciones. Arriba, la acción principal
 * (enviar una campaña), la automatización y el resto en «Más acciones».
 */
/** `now`: cuándo llegó el grupo (para «está tardando»), sin leer el reloj mientras se dibuja. */
function Detail({ segment, now }: { segment: SegmentDetail; now: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canManage = useCan('manageMarketing');
    const canExport = useCan('exportContacts');
    // «Escribirles uno por uno» (K4): ver toda la base y usar la bandeja, lo mismo que pide el hub.
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const canWriteOneByOne = seesAll && usesInbox;
    // «Usar en anuncios» (K15): crear la audiencia pide manejar el marketing y ver Medición.
    const seesDashboards = useCan('viewDashboards');
    const canUseInAds = canManage && seesDashboards;
    const actions = useSegmentAction(workspace.id, segment.id);
    const business = useBusiness();
    const [dialog, setDialog] = useState<'snapshot' | 'delete' | 'campaign' | 'flow' | 'ads' | null>(null);
    const look = lookOf(segment);
    const { what, todo } = explain(t, segment);
    const dynamic = segment.kind === 'dynamic';
    const computing = dynamic && segment.last_computed_at === null;
    const editable = canManage && dynamic && !segment.is_system;
    const empty = !computing && segment.member_count === 0;
    // Un grupo que tuvo gente conserva su gráfica: dice desde cuándo quedó vacío.
    const hadPeople = (segment.trend?.points ?? []).some((n) => n > 0);
    const total = segment.member_count;
    const share = (n: number | undefined) => (total > 0 ? Math.round(((n ?? 0) / total) * 100) : 0);
    const hasMore = canExport || editable || canManage || (canWriteOneByOne && !computing && !empty);

    const recompute = () =>
        actions.recompute.mutate(undefined, {
            onSuccess: () => toast.success(t('segments.detail.recomputeQueued')),
            onError: (error) => toast.error(t('segments.detail.recomputeFailed'), isApiError(error) ? error.message : undefined),
        });
    const duplicate = () => {
        if (segment.definition) {
            const state: DuplicateState = { duplicate: { name: segment.name, description: segment.description, folder: segment.folder, definition: segment.definition } };
            void navigate(`/w/${workspace.id}/segmentos/nuevo`, { state });
        }
    };

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={segment.name}
                icon={look.icon}
                tone={look.tone}
                meta={
                    <>
                        {segment.is_system ? (
                            <Badge variant="secondary" title={t('segments.badges.systemHelp')}>
                                <Lock className="igr:size-3" />
                                {t('segments.badges.system')}
                            </Badge>
                        ) : null}
                        <Badge variant="outline">{t(`segments.kind.${segment.kind}`)}</Badge>
                    </>
                }
                description={what || undefined}
                actions={
                    <>
                        {hasMore ? (
                            <MoreMenu label={t('segments.detail.more')}>
                                {canWriteOneByOne && !computing && !empty ? (
                                    <DropdownMenuItem asChild>
                                        <Link to="uno-por-uno">
                                            <MessagesSquare />
                                            {t('segments.oneByOne.open')}
                                        </Link>
                                    </DropdownMenuItem>
                                ) : null}
                                {editable ? (
                                    <DropdownMenuItem asChild>
                                        <Link to="editar">
                                            <Pencil />
                                            {t('segments.detail.editConditions')}
                                        </Link>
                                    </DropdownMenuItem>
                                ) : null}
                                {canExport ? (
                                    <DropdownMenuItem asChild>
                                        <a href={exportUrl(workspace.id, segment.id)} download>
                                            <Download />
                                            {t('segments.detail.export')}
                                        </a>
                                    </DropdownMenuItem>
                                ) : null}
                                {canUseInAds ? (
                                    <DropdownMenuItem onSelect={() => setDialog('ads')} disabled={computing}>
                                        <Target />
                                        {t('segments.ads.open')}
                                    </DropdownMenuItem>
                                ) : null}
                                {canManage && dynamic ? (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem onSelect={recompute} disabled={actions.recompute.isPending}>
                                            <RefreshCw />
                                            {t('segments.detail.recompute')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={duplicate}>
                                            <Copy />
                                            {t('segments.detail.duplicate')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onSelect={() => setDialog('snapshot')}>
                                            <Camera />
                                            {t('segments.detail.snapshot')}
                                        </DropdownMenuItem>
                                        {segment.is_system ? null : <CarryItem kind="segment" id={segment.id} />}
                                    </>
                                ) : null}
                                {canManage && !segment.is_system ? (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem onSelect={() => setDialog('delete')} className="igr:text-destructive">
                                            <Trash2 />
                                            {t('segments.detail.delete')}
                                        </DropdownMenuItem>
                                    </>
                                ) : null}
                            </MoreMenu>
                        ) : null}
                        {canManage ? (
                            <>
                                <Button variant="outline" onClick={() => setDialog('flow')}>
                                    <Workflow />
                                    {t('segments.list.automate')}
                                </Button>
                                {empty ? null : (
                                    <Button onClick={() => setDialog('campaign')} disabled={computing}>
                                        <Megaphone />
                                        {t('segments.list.sendCampaign')}
                                    </Button>
                                )}
                            </>
                        ) : null}
                    </>
                }
            />

            {dynamic && !segment.is_system ? <CarryNotice kind="segment" id={segment.id} saved={[segment.name, segment.description, segment.folder, segment.definition]} /> : null}

            {computing ? (
                <Callout tone="info" title={t('segments.detail.computingTitle')}>
                    {t(isSlow(segment, now) ? 'segments.computingSlow' : 'segments.detail.computing')}
                </Callout>
            ) : null}

            <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-5">
                    {empty ? <Nobody segment={segment} editable={editable} /> : null}
                    {empty && !hadPeople ? null : (
                        <Card>
                            <CardContent className="igr:pt-4 igr:sm:pt-5">
                                <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                                    <div>
                                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('segments.detail.people')}</p>
                                        {computing ? (
                                            <div className="igr:mt-2 igr:flex igr:items-center igr:gap-3">
                                                <Skeleton className="igr:h-8 igr:w-24" />
                                                <ComputingLabel slow={isSlow(segment, now)} />
                                            </div>
                                        ) : (
                                            <p className="igr:mt-1 igr:flex igr:items-baseline igr:gap-2.5">
                                                <span className="igr:text-figure igr:leading-none igr:font-semibold igr:tabular-nums">{formatNumber(total, workspace.locale)}</span>
                                                <TrendChange segment={segment} className="igr:text-support" />
                                            </p>
                                        )}
                                    </div>
                                    <p className="igr:text-caption igr:text-muted-foreground">
                                        {computing
                                            ? null
                                            : dynamic
                                              ? t('segments.detail.lastComputedShort', { when: formatDateTime(segment.last_computed_at, workspace.locale, workspace.timezone) })
                                              : t('segments.detail.staticHelp')}
                                    </p>
                                </div>
                                {dynamic && !computing ? (
                                    <SizeChart segment={segment} locale={workspace.locale} />
                                ) : null}
                            </CardContent>
                        </Card>
                    )}

                    {empty ? null : <Members segment={segment} removable={canManage && seesAll && !dynamic && !segment.is_system} />}
                </div>

                <aside className="igr:space-y-4 igr:xl:sticky igr:xl:top-4" aria-label={t('segments.detail.aside')}>
                    {todo ? (
                        <div className="igr:flex igr:gap-2.5 igr:rounded-xl igr:border igr:border-primary/12 igr:bg-brand-soft igr:px-4 igr:py-3.5 igr:text-support">
                            <Lightbulb className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                            <div>
                                <p className="igr:font-medium igr:text-foreground">{t('segments.detail.todoTitle')}</p>
                                <p className="igr:mt-0.5 igr:text-muted-foreground">{todo}</p>
                            </div>
                        </div>
                    ) : null}

                    {empty ? null : (
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('segments.detail.reachTitle')}</CardTitle>
                            </CardHeader>
                            <CardContent className="igr:space-y-4">
                                {computing ? (
                                    <div className="igr:space-y-3">
                                        <Skeleton className="igr:h-8" />
                                        <Skeleton className="igr:h-8" />
                                    </div>
                                ) : (
                                    <dl className="igr:space-y-3">
                                        <ReachBar icon={MessageCircle} tone="igr:bg-success-icon" label={t('segments.peek.whatsapp')} value={segment.channel_counts.whatsapp ?? 0} share={share(segment.channel_counts.whatsapp)} />
                                        <ReachBar icon={Mail} tone="igr:bg-info-icon" label={t('segments.peek.email')} value={segment.channel_counts.email ?? 0} share={share(segment.channel_counts.email)} />
                                        {business.store ? (
                                            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:border-t igr:pt-3 igr:text-support">
                                                <dt className="igr:text-muted-foreground" title={t('segments.detail.valueHelp')}>
                                                    {t('segments.detail.value')}
                                                </dt>
                                                <dd className="igr:font-semibold igr:tabular-nums">{formatMoney(segment.revenue_ws, workspace.currency, workspace.locale)}</dd>
                                            </div>
                                        ) : null}
                                    </dl>
                                )}
                                <p className="igr:text-caption igr:text-muted-foreground">{t('segments.detail.reachHelp')}</p>
                                {canWriteOneByOne && !computing ? (
                                    <Button asChild variant="soft" size="sm" className="igr:w-full">
                                        <Link to="uno-por-uno">
                                            <MessagesSquare />
                                            {t('segments.oneByOne.open')}
                                        </Link>
                                    </Button>
                                ) : null}
                            </CardContent>
                        </Card>
                    )}

                    {segment.definition ? <Definition segment={segment} editable={editable} /> : null}
                </aside>
            </div>

            {dialog === 'snapshot' ? <SnapshotDialog segment={segment} open onClose={() => setDialog(null)} /> : null}
            {dialog === 'campaign' || dialog === 'flow' ? <UseGroupDialog segment={segment} mode={dialog} onClose={() => setDialog(null)} /> : null}
            {dialog === 'delete' ? <DeleteSegmentDialog segment={segment} open onClose={() => setDialog(null)} /> : null}
            {dialog === 'ads' ? <UseInAdsDialog segment={segment} onClose={() => setDialog(null)} /> : null}
        </div>
    );
}

/** Un grupo sin nadie (0.84.0): se dice una vez y con qué se arregla, en lugar de cifras, barras y una lista en cero. */
function Nobody({ segment, editable }: { segment: SegmentDetail; editable: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fixed = segment.kind === 'static';
    return (
        <EmptyState
            illustration="customers"
            title={t(fixed ? 'segments.detail.emptyFixedTitle' : 'segments.detail.emptyTitle')}
            description={t(fixed ? 'segments.detail.emptyFixedHelp' : 'segments.detail.emptyHelp')}
            action={
                fixed ? (
                    <Button asChild variant="outline">
                        <Link to={`/w/${workspace.id}/contactos`}>
                            <Users />
                            {t('segments.detail.goToPeople')}
                        </Link>
                    </Button>
                ) : editable ? (
                    <Button asChild variant="outline">
                        <Link to="editar">
                            <Pencil />
                            {t('segments.detail.editConditions')}
                        </Link>
                    </Button>
                ) : undefined
            }
        />
    );
}

function Definition({ segment, editable }: { segment: SegmentDetail; editable: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const options = useSegmentOptions(workspace.id);
    const [open, setOpen] = useState(false);
    const names: Record<string, string> = {};
    for (const s of options.data?.segments ?? []) {
        names[s.id] = s.name;
    }
    for (const s of options.data?.rfm_segments ?? []) {
        names[s.key] = s.name;
    }
    for (const s of [...(options.data?.flows ?? []), ...(options.data?.campaigns ?? []), ...(options.data?.loyalty_tiers ?? []), ...(options.data?.chat_topics ?? []), ...(options.data?.chat_outcomes ?? [])]) {
        names[s.id] = s.name;
    }
    for (const r of options.data?.relationships ?? []) {
        if (r.name !== null) names[r.key] = r.name;
    }
    for (const a of options.data?.survey_answers ?? []) {
        names[a.key] ??= a.name;
    }
    for (const r of options.data?.lost_reasons ?? []) names[`lost:${r.key}`] = r.name;
    const definition = segment.definition;
    if (definition === null) {
        return null;
    }

    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-center igr:justify-between">
                <CardTitle>{t('segments.detail.definition')}</CardTitle>
                {editable && segment.member_count > 0 ? (
                    <Button asChild variant="ghost" size="sm">
                        <Link to="editar">
                            <Pencil />
                            {t('segments.detail.edit')}
                        </Link>
                    </Button>
                ) : null}
            </CardHeader>
            <CardContent>
                <p className="igr:text-support igr:text-muted-foreground">{summarize(t, definition, names)}</p>
                <Button variant="link" size="sm" className="igr:mt-1 igr:h-auto igr:px-0" onClick={() => setOpen(!open)} aria-expanded={open}>
                    {open ? t('segments.detail.hideConditions') : t('segments.detail.showConditions')}
                </Button>
                {open && options.data ? (
                    <div className="igr:mt-3">
                        <BuilderContext.Provider
                            value={{
                                ws: workspace.id,
                                options: options.data,
                                readOnly: true,
                                errors: {},
                                selfId: segment.id,
                                currency: workspace.currency,
                                locale: workspace.locale,
                            }}
                        >
                            <GroupEditor group={definition} path={[]} root={definition} setRoot={() => undefined} />
                        </BuilderContext.Provider>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}

function Members({ segment, removable }: { segment: SegmentDetail; removable: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const business = useBusiness();
    const [page, setPage] = useState(1);
    const members = useSegmentMembers(workspace.id, segment.id, page, segment.last_computed_at);
    const staticMembers = useStaticMembers(workspace.id, segment.id);
    // Quitar de un grupo fijo (K15): se hace al instante y se puede deshacer, sin pedir confirmación antes.
    const remove = (row: SegmentContact) =>
        staticMembers.remove.mutate([row.id], {
            onSuccess: () =>
                toast.undo(t('segments.members.removed', { name: row.name }), t('segments.members.undo'), () =>
                    staticMembers.restore.mutate([row.id], { onError: () => toast.error(t('segments.members.restoreFailed')) }),
                ),
            onError: (error) => toast.error(t('segments.members.removeFailed'), isApiError(error) ? error.message : undefined),
        });
    const meta = members.data?.meta;
    const pages = meta ? Math.max(1, Math.ceil(meta.total / meta.per_page)) : 1;

    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-center igr:justify-between">
                <CardTitle>{t('segments.members.title')}</CardTitle>
                {meta ? (
                    <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                        {t('segments.members.count', { count: meta.total, formatted: formatNumber(meta.total, workspace.locale) })}
                    </span>
                ) : null}
            </CardHeader>
            <CardContent>
                <StaleLine query={members} />
                {members.isPending ? (
                    <div className="igr:space-y-2">
                        {[0, 1, 2, 3, 4].map((i) => (
                            <Skeleton key={i} className="igr:h-9" />
                        ))}
                    </div>
                ) : blockedByError(members) ? (
                    <ErrorState error={members.error} onRetry={() => void members.refetch()} />
                ) : (
                    <>
                        <SampleTable
                            rows={members.data.data}
                            dense={false}
                            commerce={business.store}
                            onRemove={removable ? remove : undefined}
                            removing={staticMembers.remove.isPending ? (staticMembers.remove.variables[0] ?? null) : null}
                        />
                        {pages > 1 ? (
                            <div className="igr:mt-3 igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-caption igr:text-muted-foreground">
                                <span>{t('segments.members.page', { page, pages })}</span>
                                <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                                    {t('common.previous')}
                                </Button>
                                <Button variant="outline" size="sm" disabled={page >= pages} onClick={() => setPage(page + 1)}>
                                    {t('common.next')}
                                </Button>
                            </div>
                        ) : null}
                    </>
                )}
            </CardContent>
        </Card>
    );
}
