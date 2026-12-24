import { Download, FileUp, ListTodo, Plus, Search, SlidersHorizontal, SquareKanban } from 'lucide-react';
import { Suspense, lazy, useEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Checkbox, Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { leadsExportUrl, useLeadSettings, useTeam } from './api';
import { Board, BoardPeriod } from './Board';
import { ChatLeadReviewNotice } from './ChatLeadReview';
import { useLostReasons } from './close/api';
import { pickable } from './close/lost';
import { KpisTab } from './KpisTab';
import { LeadDrawer } from './LeadDrawer';
import { LeadList, ListFilters } from './LeadList';
import { activeLeadFilters, CLOSED_PERIODS, leadSearchTerm } from './logic';
import { QualificationTab } from './QualificationTab';
import { SettingsTab } from './SettingsTab';
import { TeamTab } from './TeamTab';
import type { ClosedPeriod, LeadFilters, Temperature } from './types';
import { useSaveToSheet } from '@/features/sheets/useSaveToSheet';
import { StrategyPendingSteps } from '@/features/strategies/PendingSteps';

const NewLeadDialog = lazy(() => import('./NewLeadDialog'));
const QuotesTab = lazy(() => import('@/features/sales-quotes/QuotesTab').then((m) => ({ default: m.QuotesTab })));

const TABS = ['tablero', 'lista', 'cotizaciones', 'indicadores', 'equipo', 'calificacion', 'ajustes'] as const;
type Tab = (typeof TABS)[number];

export const CHANNELS = ['paid_google', 'paid_meta', 'paid_tiktok', 'paid_linkedin', 'ctwa', 'organic_search', 'organic_social', 'whatsapp', 'web_chat', 'email', 'referral', 'direct', 'manual', 'import'];

/**
 * Leads (modulos.md M18): tablero por etapas, lista, indicadores y ajustes. `?lead=` abre el detalle. Arriba del tablero
 * y de la lista, lo que salió de los chats y conviene revisar (lote 0.4.2). Desde la 0.33.0 (K14) se busca por nombre,
 * teléfono o correo (`?q=`) y en el celular los filtros van en una hoja. Desde la 0.54.0, «Equipo» (quien ve todos los
 * contactos) da el informe por asesor. Desde la 0.84.0 el periodo de los ganados y perdidos va con los filtros. Desde la 0.92.0,
 * «Cotizaciones» dice cuánto espera respuesta y cuánto se aceptó (`features/sales-quotes`).
 */
export function LeadsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageServices');
    const canBoards = useCan('useInbox');
    const canTeam = useCan('viewAllContacts');
    const canExport = useCan('exportContacts');
    const [newLead, setNewLead] = useState(false);
    const settings = useLeadSettings(workspace.id);
    const [params, setParams] = useSearchParams();
    const tabs = TABS.filter((k) => (canManage || (k !== 'ajustes' && k !== 'calificacion')) && (canTeam || k !== 'equipo'));
    const raw = params.get('tab');
    const tab: Tab = (tabs as readonly string[]).includes(raw ?? '') ? (raw as Tab) : 'tablero';
    const set = (key: string, value: string | null) => {
        const p = new URLSearchParams(params);
        if (value === null || value === '') p.delete(key);
        else p.set(key, value);
        if (key !== 'lead' && key !== 'page') p.delete('page');
        setParams(p, { replace: key !== 'lead' });
    };
    const filters: LeadFilters = {
        pipeline: params.get('pipeline') ?? '',
        owner: params.get('owner') ?? '',
        temperature: (params.get('temperature') ?? '') as Temperature | '',
        source: params.get('source') ?? '',
        service: params.get('service') ?? '',
        q: params.get('q') ?? '',
        reason: params.get('reason') ?? '',
        idle: params.get('idle') === '1' ? '1' : '',
    };
    const rawClosed = params.get('closed') ?? '';
    const closed = (CLOSED_PERIODS as readonly string[]).includes(rawClosed) ? (rawClosed as ClosedPeriod) : '';
    const listFilters: LeadFilters = {
        ...filters,
        stage: params.get('stage') ?? '',
        status: (params.get('status') ?? '') as LeadFilters['status'],
        closed: closed === 'all' ? '' : closed,
        sort: (params.get('sort') ?? 'recent') as LeadFilters['sort'],
        page: Number(params.get('page') ?? 1),
    };
    // «Guardar en una hoja» (0.90.0): el embudo que se está viendo; sin filtro, el principal.
    const pipeline = filters.pipeline ? filters.pipeline : (settings.data?.pipelines ?? []).find((p) => p.is_default)?.id;
    const sheet = useSaveToSheet({ subject: 'leads', pipeline_id: pipeline ?? null });

    return (
        <>
            <PageHeader
                title={t('leads.title')}
                description={t('leads.description')}
                actions={
                    <>
                        {/* Una acción principal y las demás en «Más» (0.59.0). Tableros (0.43.0): las columnas que arma cada asesor. */}
                        <MoreMenu label={t('leads.more')}>
                            <DropdownMenuItem asChild>
                                <Link to={`/w/${workspace.id}/hoy?ver=embudo`}>
                                    <ListTodo aria-hidden />
                                    {t('leads.today')}
                                </Link>
                            </DropdownMenuItem>
                            {canBoards ? (
                                <DropdownMenuItem asChild>
                                    <Link to={`/w/${workspace.id}/tableros`}>
                                        <SquareKanban aria-hidden />
                                        {t('nav.boards')}
                                    </Link>
                                </DropdownMenuItem>
                            ) : null}
                            {canExport ? (
                                <DropdownMenuItem asChild>
                                    <a href={leadsExportUrl(workspace.id, tab === 'lista' ? listFilters : filters)} download onClick={() => toast.success(t('leads.bulk.exporting'))}>
                                        <Download aria-hidden />
                                        {t('leads.bulk.export')}
                                    </a>
                                </DropdownMenuItem>
                            ) : null}
                            {sheet.item}
                            {/* «Traer mi embudo» de otro programa (0.92.0). */}
                            {canManage ? (
                                <DropdownMenuItem asChild>
                                    <Link to={`/w/${workspace.id}/leads/importar`}>
                                        <FileUp aria-hidden />
                                        {t('leadsImport.open')}
                                    </Link>
                                </DropdownMenuItem>
                            ) : null}
                        </MoreMenu>
                        {/* En «Cotizaciones» lo principal es «Nueva cotización» (0.92.0). */}
                        <Button variant={tab === 'cotizaciones' ? 'outline' : 'default'} onClick={() => setNewLead(true)} aria-haspopup="dialog">
                            <Plus aria-hidden />
                            {t('contacts.manual.lead.open')}
                        </Button>
                    </>
                }
            />
            {newLead ? (
                <Suspense fallback={null}>
                    <NewLeadDialog open onOpenChange={setNewLead} onCreated={(id) => set('lead', id)} pipelines={settings.data?.pipelines ?? []} pipeline={filters.pipeline ?? ''} />
                </Suspense>
            ) : null}
            {sheet.dialog}
            <StrategyPendingSteps screen="leads" />
            {tab === 'tablero' || tab === 'lista' ? <ChatLeadReviewNotice /> : null}
            <Tabs value={tab} onValueChange={(v) => set('tab', v === 'tablero' ? null : v)}>
                <TabsList>
                    {tabs.map((k) => (
                        <TabsTrigger key={k} value={k}>
                            {t(`leads.tabs.${k}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                {tab === 'tablero' || tab === 'lista' || tab === 'indicadores' ? (
                    <FilterBar
                        filters={filters}
                        onChange={set}
                        compact={tab === 'indicadores'}
                        extra={
                            tab === 'lista'
                                ? (stacked) => <ListFilters filters={listFilters} onChange={set} stacked={stacked} />
                                : tab === 'tablero'
                                  ? (stacked) => <BoardPeriod filters={{ ...filters, closed }} onChange={(period) => set('closed', period)} stacked={stacked} />
                                  : undefined
                        }
                        extraCount={tab === 'lista' ? (['stage', 'status'] as const).filter((k) => (listFilters[k] ?? '') !== '').length : closed === '' ? 0 : 1}
                    />
                ) : null}
                <TabsContent value="tablero" className="igr:pt-4">
                    <Board
                        filters={{ ...filters, closed }}
                        onNew={() => setNewLead(true)}
                        onOpen={(id) => set('lead', id)}
                        onSeeAll={(stage, period) => {
                            const p = new URLSearchParams(params);
                            // La lista muestra los mismos que contaba la columna.
                            if (period) p.set('closed', period);
                            else p.delete('closed');
                            p.set('tab', 'lista');
                            p.set('stage', stage);
                            p.delete('page');
                            setParams(p, { replace: true });
                        }}
                    />
                </TabsContent>
                <TabsContent value="lista" className="igr:pt-4">
                    <LeadList filters={listFilters} onOpen={(id) => set('lead', id)} onChange={set} />
                </TabsContent>
                <TabsContent value="cotizaciones" className="igr:pt-4">
                    <Suspense fallback={<Skeleton className="igr:h-96" />}>
                        <QuotesTab />
                    </Suspense>
                </TabsContent>
                <TabsContent value="indicadores" className="igr:mt-3">
                    <KpisTab pipeline={filters.pipeline ?? ''} />
                </TabsContent>
                {canTeam ? (
                    <TabsContent value="equipo" className="igr:mt-3">
                        <TeamTab />
                    </TabsContent>
                ) : null}
                {canManage ? (
                    <TabsContent value="calificacion" className="igr:mt-4">
                        <QualificationTab />
                    </TabsContent>
                ) : null}
                {canManage ? (
                    <TabsContent value="ajustes" className="igr:mt-4">
                        <SettingsTab />
                    </TabsContent>
                ) : null}
            </Tabs>
            <LeadDrawer id={params.get('lead')} onClose={() => set('lead', null)} />
        </>
    );
}

/**
 * Búsqueda y filtros (0.59.0): la búsqueda y el botón «Filtros» siempre a la vista; vendedor, temperatura, fuente y
 * servicio van en la hoja. `extra` son los filtros propios de la pestaña (los de la lista): en fila en el escritorio y
 * dentro de la hoja en el celular, contados en el botón con `extraCount`.
 */
function FilterBar({
    filters,
    onChange,
    compact,
    extra,
    extraCount = 0,
}: {
    filters: LeadFilters;
    onChange: (key: string, value: string | null) => void;
    compact: boolean;
    extra?: (stacked: boolean) => ReactNode;
    extraCount?: number;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const [sheet, setSheet] = useState(false);
    const settings = useLeadSettings(workspace.id);
    const pipelines = settings.data?.pipelines ?? [];
    if (compact) {
        if (pipelines.length <= 1) return null;
        return (
            <div className="igr:mt-4" role="search" aria-label={t('leads.filters.label')}>
                <PipelineField filters={filters} onChange={onChange} pipelines={pipelines} />
            </div>
        );
    }
    const count = activeLeadFilters(filters, phone) + (phone ? extraCount : 0);

    return (
        <div className="igr:mt-4 igr:flex igr:flex-wrap igr:items-center igr:gap-2" role="search" aria-label={t('leads.filters.label')}>
            <LeadSearch value={filters.q ?? ''} onSearch={(q) => onChange('q', q)} phone={phone} />
            {!phone && pipelines.length > 1 ? <PipelineField filters={filters} onChange={onChange} pipelines={pipelines} /> : null}
            <Button variant="outline" onClick={() => setSheet(true)} aria-haspopup="dialog">
                <SlidersHorizontal aria-hidden />
                {t('leads.filters.open')}
                {count > 0 ? (
                    <Badge variant="brand" className="igr:tabular-nums">
                        {count}
                    </Badge>
                ) : null}
            </Button>
            <Sheet open={sheet} onOpenChange={setSheet}>
                <SheetContent side={phone ? 'bottom' : 'right'} dirty={false}>
                    <SheetHeader>
                        <SheetTitle>{t('leads.filters.title')}</SheetTitle>
                        <SheetDescription>{t('leads.filters.help')}</SheetDescription>
                    </SheetHeader>
                    <SheetBody className="igr:space-y-3">
                        {phone && pipelines.length > 1 ? <PipelineField filters={filters} onChange={onChange} pipelines={pipelines} stacked /> : null}
                        <FilterFields filters={filters} onChange={onChange} stacked />
                        {phone ? extra?.(true) : null}
                    </SheetBody>
                    <SheetFooter>
                        {count > 0 ? (
                            <Button
                                variant="ghost"
                                onClick={() => {
                                    for (const key of [...(phone ? ['pipeline', 'stage', 'status', 'closed'] : []), 'owner', 'temperature', 'source', 'service', 'reason', 'idle']) onChange(key, null);
                                }}
                            >
                                {t('leads.filters.clear')}
                            </Button>
                        ) : null}
                        <Button onClick={() => setSheet(false)}>{t('leads.filters.done')}</Button>
                    </SheetFooter>
                </SheetContent>
            </Sheet>
            {phone ? null : extra?.(false)}
        </div>
    );
}

/**
 * Buscar por nombre, teléfono o correo (K14): busca mientras se escribe (300 ms después de la última tecla, desde 2
 * letras). El hub usa el índice ciego de los contactos: el comienzo de las palabras del nombre, el teléfono completo o el
 * correo exacto.
 */
function LeadSearch({ value, onSearch, phone }: { value: string; onSearch: (q: string) => void; phone: boolean }) {
    const { t } = useTranslation();
    const [text, setText] = useState(value);
    const timer = useRef<number | undefined>(undefined);
    useEffect(() => () => window.clearTimeout(timer.current), []);
    return (
        <div className="igr:relative igr:min-w-0 igr:flex-1 igr:basis-56 igr:sm:max-w-64">
            <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
            <Input
                type="search"
                className="igr:h-8 igr:pl-8"
                placeholder={t(phone ? 'leads.search.phone' : 'leads.search.placeholder')}
                aria-label={t('leads.search.label')}
                title={t('leads.search.help')}
                value={text}
                onChange={(e) => {
                    const next = e.target.value;
                    setText(next);
                    window.clearTimeout(timer.current);
                    timer.current = window.setTimeout(() => {
                        const term = leadSearchTerm(next);
                        if (term !== null && term !== value) onSearch(term);
                    }, 300);
                }}
            />
        </div>
    );
}

function PipelineField({
    filters,
    onChange,
    pipelines,
    stacked = false,
}: {
    filters: LeadFilters;
    onChange: (key: string, value: string | null) => void;
    pipelines: { id: string; name: string; is_default: boolean }[];
    stacked?: boolean;
}) {
    const { t } = useTranslation();
    return (
        <label className={stacked ? 'igr:block igr:space-y-1' : undefined}>
            <span className={stacked ? 'igr:text-support igr:font-medium' : 'igr:sr-only'}>{t('leads.filters.pipeline')}</span>
            <Select className={stacked ? 'igr:w-full' : 'igr:h-8 igr:w-full igr:sm:w-44'} value={filters.pipeline ?? ''} onChange={(e) => onChange('pipeline', e.target.value)}>
                {pipelines.map((p) => (
                    <option key={p.id} value={p.is_default ? '' : p.id}>
                        {p.name}
                    </option>
                ))}
            </Select>
        </label>
    );
}

/** Un filtro con su etiqueta: a la vista en la hoja del celular, solo para el lector de pantalla en la fila. */
function FilterField({ id, label, stacked, children }: { id: string; label: string; stacked: boolean; children: ReactNode }) {
    return (
        <div className={stacked ? 'igr:space-y-1' : undefined}>
            <Label htmlFor={id} className={stacked ? undefined : 'igr:sr-only'}>
                {label}
            </Label>
            {children}
        </div>
    );
}

/** Vendedor, temperatura, fuente, servicio, por qué se perdió y los que no tienen próximo paso (0.92.0): en fila en el escritorio y uno debajo del otro en la hoja del celular. */
function FilterFields({ filters, onChange, stacked = false }: { filters: LeadFilters; onChange: (key: string, value: string | null) => void; stacked?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seeAll = useCan('viewAllContacts');
    const team = useTeam(workspace.id);
    const reasons = useLostReasons(workspace.id);
    const field = stacked ? 'igr:w-full' : 'igr:h-8 igr:w-full igr:sm:w-40';
    const prefix = stacked ? 'lead-sheet' : 'lead-filter';

    return (
        <>
            {seeAll ? (
                <FilterField stacked={stacked} id={`${prefix}-owner`} label={t('leads.filters.owner')}>
                    <Select id={`${prefix}-owner`} className={field} value={filters.owner ?? ''} onChange={(e) => onChange('owner', e.target.value)}>
                        <option value="">{t('leads.filters.anyOwner')}</option>
                        <option value="me">{t('leads.filters.mine')}</option>
                        <option value="none">{t('leads.filters.unassigned')}</option>
                        {(team.data?.data ?? []).map((m) => (
                            <option key={m.id} value={m.id}>
                                {m.name}
                            </option>
                        ))}
                    </Select>
                </FilterField>
            ) : null}
            <FilterField stacked={stacked} id={`${prefix}-temperature`} label={t('leads.filters.temperature')}>
                <Select id={`${prefix}-temperature`} className={field} value={filters.temperature ?? ''} onChange={(e) => onChange('temperature', e.target.value)}>
                    <option value="">{t('leads.filters.anyTemperature')}</option>
                    {(['hot', 'warm', 'cold'] as const).map((k) => (
                        <option key={k} value={k}>
                            {t(`leads.temperature.${k}`)}
                        </option>
                    ))}
                </Select>
            </FilterField>
            <FilterField stacked={stacked} id={`${prefix}-source`} label={t('leads.filters.source')}>
                <Select id={`${prefix}-source`} className={field} value={filters.source ?? ''} onChange={(e) => onChange('source', e.target.value)}>
                    <option value="">{t('leads.filters.anySource')}</option>
                    {CHANNELS.map((c) => (
                        <option key={c} value={c}>
                            {t(`leads.channels.${c}`)}
                        </option>
                    ))}
                </Select>
            </FilterField>
            <FilterField stacked={stacked} id={`${prefix}-service`} label={t('leads.filters.service')}>
                <Input
                    id={`${prefix}-service`}
                    className={field}
                    placeholder={t('leads.filters.servicePlaceholder')}
                    defaultValue={filters.service ?? ''}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') onChange('service', e.currentTarget.value.trim());
                    }}
                    onBlur={(e) => onChange('service', e.currentTarget.value.trim())}
                />
            </FilterField>
            {reasons.data?.on || (filters.reason ?? '') !== '' ? (
                <FilterField stacked={stacked} id={`${prefix}-reason`} label={t('leadClose.lost.filter')}>
                    <Select id={`${prefix}-reason`} className={field} value={filters.reason ?? ''} onChange={(e) => onChange('reason', e.target.value)}>
                        <option value="">{t('leadClose.lost.any')}</option>
                        {pickable(reasons.data, filters.reason).map((r) => (
                            <option key={r.key} value={r.key}>
                                {r.label}
                            </option>
                        ))}
                        <option value="none">{t('leadClose.lost.none')}</option>
                    </Select>
                </FilterField>
            ) : null}
            <label className="igr:flex igr:min-h-10 igr:items-center igr:gap-2 igr:text-support">
                <Checkbox checked={filters.idle === '1'} onChange={(e) => onChange('idle', e.target.checked ? '1' : null)} />
                {t('leadClose.idle.filter')}
            </label>
        </>
    );
}
