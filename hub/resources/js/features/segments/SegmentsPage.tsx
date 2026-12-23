import { Library, Plus, Search, Upload } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Kbd } from '@/components/ui/kbd';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { useBusiness } from '@/features/contacts/business';
import { PANEL_QUERY, useMedia } from '@/hooks/useMedia';
import { isTypingTarget, overlayOpen } from '@/hooks/useShortcuts';
import { blockedByError } from '@/lib/staleQuery';
import { useSegments } from './api';
import { LibraryDialog, StaticSegmentDialog } from './dialogs';
import { GroupIdeas } from './GroupIdeas';
import { computingCount, familyOptions, filterSections, pickSelected, type FamilyFilter } from './listing';
import { appliesTo, familyOf, type GroupFamily } from './look';
import { SegmentList, type UseMode } from './SegmentList';
import { SegmentPeek } from './SegmentPeek';
import type { SegmentSummary } from './types';
import { UseGroupDialog } from './UseGroupDialog';

/** Agrupa por carpeta; las del sistema primero y «Sin carpeta» al final. */
export function groupByFolder(segments: SegmentSummary[]): { folder: string | null; items: SegmentSummary[] }[] {
    const map = new Map<string | null, SegmentSummary[]>();
    for (const s of segments) {
        const key = s.folder ?? null;
        map.set(key, [...(map.get(key) ?? []), s]);
    }
    const systemFirst = (items: SegmentSummary[]) => (items.some((s) => s.is_system) ? 0 : 1);
    return [...map.entries()]
        .map(([folder, items]) => ({ folder, items: [...items].sort((a, b) => a.name.localeCompare(b.name, 'es')) }))
        .sort((a, b) => {
            if (a.folder === null || b.folder === null) {
                return a.folder === null ? 1 : -1;
            }
            return systemFirst(a.items) - systemFirst(b.items) || a.folder.localeCompare(b.folder, 'es');
        });
}

/** El orden de las familias en la página: los propios, los de servicios, los RFM y los listos de la tienda. */
const FAMILIES: GroupFamily[] = ['custom', 'services', 'rfm', 'library'];

/** Los grupos que se ven, por familia, filtrados por el negocio y la búsqueda (RFM en su orden de valor). */
export function groupsByFamily(segments: SegmentSummary[], store: boolean, services: boolean, query: string): { family: GroupFamily; items: SegmentSummary[] }[] {
    const q = query.trim().toLocaleLowerCase('es');
    const visible = segments.filter(
        (s) => appliesTo(s, store, services) && (q === '' || s.name.toLocaleLowerCase('es').includes(q) || (s.description ?? '').toLocaleLowerCase('es').includes(q)),
    );
    const rfmOrder = ['champions', 'loyal', 'cant_lose', 'at_risk', 'potential_loyal', 'new', 'promising', 'need_attention', 'about_to_sleep', 'hibernating', 'lost'];
    return FAMILIES.map((family) => {
        const items = visible.filter((s) => familyOf(s) === family);
        items.sort((a, b) =>
            family === 'rfm' ? rfmOrder.indexOf((a.system_key ?? '').slice(4)) - rfmOrder.indexOf((b.system_key ?? '').slice(4)) : a.name.localeCompare(b.name, 'es'),
        );
        return { family, items };
    });
}

/**
 * Clientes → Grupos de clientes (modulos.md M04). Desde 0.61.0, a lo Klaviyo: una tabla con cada grupo explicado, cuántos
 * son con su variación de 30 días y a cuántos se les puede escribir; en el escritorio ancho, al lado, el grupo elegido
 * con quiénes entran y las acciones. Sin grupos propios, «Ideas para empezar» con cuántas personas entrarían hoy.
 */
export function SegmentsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const canOneByOne = seesAll && usesInbox;
    const business = useBusiness();
    const segments = useSegments(workspace.id);
    const wide = useMedia(PANEL_QUERY);
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<FamilyFilter>('all');
    const [selected, setSelected] = useState<string | null>(null);
    const [dialog, setDialog] = useState<'library' | 'static' | null>(null);
    const [using, setUsing] = useState<{ segment: SegmentSummary; mode: 'campaign' | 'flow' } | null>(null);

    // «/» enfoca la búsqueda (sin un diálogo ni un menú abiertos).
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === '/' && !e.metaKey && !e.ctrlKey && !isTypingTarget(e.target) && !overlayOpen()) {
                e.preventDefault();
                document.getElementById('segments-search')?.focus();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const list = segments.data;

    // `?system=rfm_at_risk` (mapa RFM de Analítica, hallazgos): abre ese segmento del sistema.
    const navigate = useNavigate();
    const [params, setParams] = useSearchParams();
    const systemKey = params.get('system');
    useEffect(() => {
        if (systemKey === null || list === undefined) return;
        const target = list.find((s) => s.system_key === systemKey);
        if (target) void navigate(`/w/${workspace.id}/segmentos/${target.id}`, { replace: true });
        else
            setParams(
                (p) => {
                    p.delete('system');
                    return p;
                },
                { replace: true },
            );
    }, [systemKey, list, navigate, setParams, workspace.id]);

    const families = useMemo(() => groupsByFamily(list ?? [], business.store, business.services, query), [list, business.store, business.services, query]);
    const options = useMemo(() => familyOptions(families), [families]);
    const sections = useMemo(() => filterSections(families, filter), [families, filter]);
    const folders = useMemo(() => [...new Set((list ?? []).map((s) => s.folder).filter((f): f is string => f !== null))], [list]);
    const custom = (list ?? []).filter((s) => !s.is_system).length;
    const shown = sections.reduce((n, f) => n + f.items.length, 0);
    const computing = computingCount((list ?? []).filter((s) => appliesTo(s, business.store, business.services)));
    const activeId = wide ? pickSelected(sections, selected) : null;
    const active = activeId ? (list ?? []).find((s) => s.id === activeId) : undefined;
    // Cuándo llegó la lista (se vuelve a pedir mientras calcula): sirve de «ahora» sin leer el reloj al dibujar.
    const now = segments.dataUpdatedAt;

    const onUse =
        canManage || canOneByOne
        ? (segment: SegmentSummary, mode: UseMode) => {
              if (mode === 'oneByOne') void navigate(`/w/${workspace.id}/segmentos/${segment.id}/uno-por-uno`);
              else setUsing({ segment, mode });
          }
        : null;

    return (
        <div>
            <PageHeader
                title={t('segments.title')}
                description={t(business.servicesOnly ? 'segments.list.descriptionServices' : 'segments.list.descriptionStore')}
                actions={
                    <>
                        {/* Una acción principal y las demás en «Más» (0.59.0). */}
                        {business.store || canManage ? (
                            <MoreMenu label={t('segments.list.more')}>
                                {business.store ? (
                                    <DropdownMenuItem onSelect={() => setDialog('library')}>
                                        <Library />
                                        {t('segments.library.action')}
                                    </DropdownMenuItem>
                                ) : null}
                                {canManage ? (
                                    <DropdownMenuItem onSelect={() => setDialog('static')}>
                                        <Upload />
                                        {t('segments.static.action')}
                                    </DropdownMenuItem>
                                ) : null}
                            </MoreMenu>
                        ) : null}
                        {canManage ? (
                            <Button asChild>
                                <Link to="nuevo">
                                    <Plus />
                                    {t('segments.list.create')}
                                </Link>
                            </Button>
                        ) : null}
                    </>
                }
            />

            {custom === 0 && query === '' && canManage && list !== undefined ? <GroupIdeas store={business.store} services={business.services} /> : null}

            <div className="igr:mb-4 igr:flex igr:flex-col igr:gap-3 igr:lg:flex-row igr:lg:items-center igr:lg:justify-between">
                <div className="igr:relative igr:w-full igr:lg:max-w-sm">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input
                        id="segments-search"
                        type="search"
                        className="igr:pr-9 igr:pl-9"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('segments.list.search')}
                        aria-label={t('segments.list.search')}
                    />
                    <Kbd className="igr:absolute igr:top-1/2 igr:right-2 igr:-translate-y-1/2 igr:max-sm:hidden igr:pointer-coarse:hidden">/</Kbd>
                </div>
                {options.length > 2 ? (
                    <SegmentedControl
                        size="sm"
                        label={t('segments.list.filter')}
                        value={options.some((o) => o.value === filter) ? filter : 'all'}
                        onChange={setFilter}
                        options={options.map((o) => ({
                            value: o.value,
                            label: `${t(o.value === 'all' ? 'segments.list.all' : `segments.families.${o.value}.short`)} · ${o.count}`,
                        }))}
                    />
                ) : null}
            </div>

            {computing > 0 ? (
                <Callout tone="info" className="igr:mb-4">
                    {t('segments.list.computingNotice', { count: computing })}
                </Callout>
            ) : null}

            <StaleLine query={segments} />
            {segments.isPending ? (
                <div className="igr:grid igr:gap-5 igr:min-[1440px]:grid-cols-[minmax(0,1fr)_360px]" aria-busy>
                    <Card className="igr:divide-y">
                        {[0, 1, 2, 3, 4, 5, 6].map((i) => (
                            <div key={i} className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3">
                                <Skeleton className="igr:size-8 igr:rounded-lg" />
                                <div className="igr:flex-1 igr:space-y-1.5">
                                    <Skeleton className="igr:h-3.5 igr:w-48" />
                                    <Skeleton className="igr:h-3 igr:w-72 igr:max-w-full" />
                                </div>
                                <Skeleton className="igr:h-4 igr:w-12" />
                                <Skeleton className="igr:hidden igr:h-6 igr:w-24 igr:lg:block" />
                            </div>
                        ))}
                    </Card>
                    <Skeleton className="igr:hidden igr:h-96 igr:rounded-xl igr:xl:block" />
                </div>
            ) : blockedByError(segments) ? (
                <ErrorState error={segments.error} onRetry={() => void segments.refetch()} />
            ) : query !== '' && shown === 0 ? (
                <EmptyState illustration="search" size="compact" title={t('segments.noMatches')} description={t('segments.list.noMatchesHelp')} />
            ) : (
                <div className="igr:grid igr:items-start igr:gap-5 igr:min-[1440px]:grid-cols-[minmax(0,1fr)_360px]">
                    <Card className="igr:overflow-hidden">
                        <SegmentList
                            sections={sections}
                            titled={sections.length > 1}
                            showValue={business.store}
                            selected={activeId}
                            onSelect={wide ? setSelected : null}
                            onUse={onUse}
                            canManage={canManage}
                            canOneByOne={canOneByOne}
                            now={now}
                        />
                    </Card>
                    {wide && active ? (
                        <div className="igr:sticky igr:top-4">
                            <SegmentPeek segment={active} showValue={business.store} onUse={onUse} canManage={canManage} canOneByOne={canOneByOne} now={now} />
                        </div>
                    ) : null}
                </div>
            )}

            <LibraryDialog open={dialog === 'library'} onClose={() => setDialog(null)} />
            {dialog === 'static' ? <StaticSegmentDialog open onClose={() => setDialog(null)} folders={folders} /> : null}
            {using ? <UseGroupDialog segment={using.segment} mode={using.mode} onClose={() => setUsing(null)} /> : null}
        </div>
    );
}
