import { LayoutGrid, List, Search, SlidersHorizontal, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useDebounced } from '@/hooks/useDebounced';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { CHANNELS, type TemplateChannel, type TemplateStatus, type TemplateSummary, useArchiveTemplate, useDuplicateTemplate, useRestoreTemplate, useTemplates, useVariableExamples } from './api';
import { filterOptions, isChannel, matches, type TemplateFilter, templatesView, WA_GROUPS } from './listView';
import { type ItemActions, TemplateGrid, TemplateRows } from './TemplateItems';
import { MetaTemplatesSection } from './wa/MetaTemplatesSection';

const STATUSES = ['draft', 'ready', 'archived'] as const;

/** Los filtros viven en la dirección (`?canal=`, `?meta=`, `?estado=`, `?vista=`): al volver de una plantilla, la lista sigue igual. */
function useListFilters() {
    const [params, setParams] = useSearchParams();
    const phone = useMedia(PHONE_QUERY);
    const [q, setQ] = useState('');
    const set = (patch: Record<string, string | null>) =>
        setParams(
            (p) => {
                const next = new URLSearchParams(p);
                for (const [key, value] of Object.entries(patch)) {
                    if (value === null || value === '') next.delete(key);
                    else next.set(key, value);
                }
                return next;
            },
            { replace: true },
        );
    const channel = params.get('canal');
    const meta = params.get('meta');
    const filter: TemplateFilter = CHANNELS.includes(channel as TemplateChannel)
        ? (channel as TemplateChannel)
        : (WA_GROUPS as readonly string[]).includes(meta ?? '')
          ? (meta as TemplateFilter)
          : 'all';
    const status: TemplateStatus | '' = STATUSES.find((s) => s === params.get('estado')) ?? '';
    const view = templatesView(params.get('vista'), phone);
    return {
        phone,
        q,
        setQ,
        search: useDebounced(q.trim()),
        filter,
        setFilter: (value: TemplateFilter) => set({ canal: isChannel(value) ? value : null, meta: value === 'all' || isChannel(value) ? null : value }),
        status,
        setStatus: (value: string) => set({ estado: value }),
        view,
        setView: (value: 'grid' | 'list') => set({ vista: value === templatesView(null, phone) ? null : value === 'list' ? 'lista' : 'cuadricula' }),
        clear: () => {
            setQ('');
            set({ canal: null, meta: null, estado: null });
        },
    };
}

type Filters = ReturnType<typeof useListFilters>;

/** Tus plantillas (modulos.md M08): buscar, filtrar por canal o por lo que dijo Meta, y abrir la que haga falta. */
export function TemplateList({ onGoGallery }: { onGoGallery: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const canEdit = useCan('manageMarketing');
    const filters = useListFilters();
    const { filter, status, search, view } = filters;
    const examples = useVariableExamples(workspace.id);
    // Los conteos salen de la lista sin el filtro de la fila (la búsqueda y el estado sí cuentan).
    const list = useTemplates(workspace.id, { status, q: search });
    const duplicate = useDuplicateTemplate(workspace.id);
    const archive = useArchiveTemplate(workspace.id);
    const restore = useRestoreTemplate(workspace.id);
    const open = (id: string) => void navigate(`/w/${workspace.id}/plantillas/${id}`);
    const failed = { onError: (e: unknown) => void toast.error(errorMessage(e, t)) };
    const actionsFor = (tpl: TemplateSummary): ItemActions => ({
        onOpen: () => open(tpl.id),
        onDuplicate: () => duplicate.mutate(tpl.id, { onSuccess: (c) => (toast.success(t('templates.duplicated')), open(c.id)), ...failed }),
        onArchive: () =>
            archive.mutate(tpl.id, {
                onSuccess: () => toast.undo(t('templates.archived'), t('templates.undo'), () => restore.mutate(tpl.id, failed)),
                ...failed,
            }),
        onRestore: () => restore.mutate(tpl.id, { onSuccess: () => toast.success(t('templates.restored')), ...failed }),
    });

    const all = list.data?.data ?? [];
    const wa = { connected: list.data?.meta?.whatsapp_connected ?? false, textOnly: list.data?.meta?.whatsapp_text_only ?? false };
    const rows = all.filter((tpl) => matches(tpl, filter, wa));
    const chips = filterOptions(all, filter, wa);
    const filtered = filter !== 'all' || status !== '' || search !== '';
    const Items = view === 'grid' ? TemplateGrid : TemplateRows;

    return (
        <div className="igr:space-y-4">
            <div className="igr:space-y-3">
                <Controls filters={filters} />
                {chips.length > 1 ? (
                    <ChipGroup label={t('templates.filters.label')} scroll>
                        {chips.map((c) => (
                            <Chip key={c.value} pressed={filter === c.value} count={c.count} onClick={() => filters.setFilter(c.value)}>
                                {c.value === 'all' ? t('templates.filters.all') : isChannel(c.value) ? t(`templates.channels.${c.value}`) : t(`templates.waGroups.${c.value}`)}
                            </Chip>
                        ))}
                    </ChipGroup>
                ) : null}
            </div>
            <StaleLine query={list} />
            {blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <ListSkeleton view={view} />
            ) : rows.length > 0 ? (
                <Items rows={rows} connected={wa.connected} textOnly={wa.textOnly} canEdit={canEdit} examples={examples} actionsFor={actionsFor} />
            ) : filtered ? (
                <EmptyState
                    size="compact"
                    title={t('templates.empty.filteredTitle')}
                    action={
                        <Button variant="outline" onClick={filters.clear}>
                            {t('templates.filters.clear')}
                        </Button>
                    }
                />
            ) : (
                <EmptyState
                    illustration="messages"
                    title={t('templates.empty.title')}
                    description={t('templates.empty.help')}
                    action={
                        <Button onClick={onGoGallery}>
                            <Sparkles />
                            {t('templates.empty.cta')}
                        </Button>
                    }
                />
            )}
            {filter === 'whatsapp' && !wa.textOnly ? <MetaTemplatesSection /> : null}
        </div>
    );
}

function Controls({ filters }: { filters: Filters }) {
    const { t } = useTranslation();
    const [sheet, setSheet] = useState(false);
    const { phone, status, view } = filters;
    const statuses = (props: { id?: string; className?: string }) => (
        <Select {...props} aria-label={props.id ? undefined : t('templates.filters.status')} value={status} onChange={(e) => filters.setStatus(e.target.value)}>
            <option value="">{t('templates.filters.active')}</option>
            {STATUSES.map((s) => (
                <option key={s} value={s}>
                    {t(`templates.filters.${s}`)}
                </option>
            ))}
        </Select>
    );
    const views = (
        <SegmentedControl
            value={view}
            onChange={filters.setView}
            label={t('templates.view.label')}
            iconOnly={!phone}
            options={[
                { value: 'grid', label: t('templates.view.grid'), icon: LayoutGrid },
                { value: 'list', label: t('templates.view.list'), icon: List },
            ]}
        />
    );
    return (
        <div className="igr:flex igr:items-center igr:gap-2">
            <div className="igr:relative igr:min-w-0 igr:flex-1 igr:sm:max-w-md">
                <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                <Input type="search" className="igr:pl-9" value={filters.q} onChange={(e) => filters.setQ(e.target.value)} placeholder={t('templates.filters.search')} aria-label={t('templates.filters.search')} />
            </div>
            {phone ? (
                <>
                    <Button variant="outline" onClick={() => setSheet(true)} aria-haspopup="dialog">
                        <SlidersHorizontal />
                        {t('templates.filters.open')}
                        {status !== '' ? <Badge variant="brand">1</Badge> : null}
                    </Button>
                    <Sheet open={sheet} onOpenChange={setSheet}>
                        <SheetContent side="bottom" dirty={false}>
                            <SheetHeader>
                                <SheetTitle>{t('templates.filters.open')}</SheetTitle>
                            </SheetHeader>
                            <SheetBody className="igr:space-y-4">
                                <Field label={t('templates.filters.status')}>{(field) => statuses({ id: field.id })}</Field>
                                <div>
                                    <p className="igr:mb-1.5 igr:text-support igr:font-medium">{t('templates.view.label')}</p>
                                    {views}
                                </div>
                            </SheetBody>
                            <SheetFooter>
                                <Button onClick={() => setSheet(false)}>{t('templates.filters.done')}</Button>
                            </SheetFooter>
                        </SheetContent>
                    </Sheet>
                </>
            ) : (
                <div className="igr:ml-auto igr:flex igr:items-center igr:gap-2">
                    {statuses({ className: 'igr:w-auto' })}
                    {views}
                </div>
            )}
        </div>
    );
}

function ListSkeleton({ view }: { view: 'grid' | 'list' }) {
    if (view === 'list') return <Skeleton className="igr:h-96 igr:rounded-xl" />;
    return (
        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:lg:grid-cols-3 igr:2xl:grid-cols-4" aria-busy>
            {Array.from({ length: 9 }, (_, i) => (
                <Skeleton key={i} className="igr:h-[204px] igr:rounded-xl" />
            ))}
        </div>
    );
}
