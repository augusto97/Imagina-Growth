import { useQueryClient } from '@tanstack/react-query';
import { ArrowRight, BadgeCheck, CircleCheck, CircleX, Hourglass, ListOrdered, MoreHorizontal, Plus, Settings2, Sparkles, Workflow } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { leadKeys, useBoard, useCreateStageFlow, useMoveLead } from './api';
import { LeadCard } from './LeadCard';
import { ClosedPeriodSelect } from './LeadList';
import { BOARD_PAGE, boardSummary, closingZones, firstBusyStage, moveCard, moveNeeds } from './logic';
import { MoveDialog } from './MoveDialog';
import { StageRulesDialog } from './StageRulesDialog';
import { columnActions, hasGuide, stageOneByOnePath } from './stageRules';
import type { BoardColumn, BoardResponse, ClosedPeriod, LeadFilters, LeadRow, Stage } from './types';

/**
 * Tablero por etapas del embudo del negocio (las etapas vienen del API: la clínica tiene el de salud). En el escritorio,
 * columnas con arrastrar y soltar; en el celular, una etapa a la vista (chips con su conteo) y «Mover a» en cada tarjeta.
 * Ganado pide el valor y perdido el motivo; el cambio se ve al instante y se deshace si el servidor lo rechaza. Mientras se
 * arrastra, Ganado y Perdido aparecen abajo como zonas para soltar (0.33.0, K9): con muchas etapas sus columnas quedan
 * fuera de la pantalla. Cada columna abierta tiene su menú (0.46.0): «Configurar etapa» (lo que hace la IA ahí),
 * «Escribirles uno por uno» y «Crear automatización al entrar»; el encabezado dice cuántos leads están quietos.
 */
export function Board({
    filters,
    onOpen,
    onSeeAll,
    onClosed,
    onNew,
}: {
    filters: LeadFilters;
    onOpen: (id: string) => void;
    /** El periodo va solo en una columna de cerrados (0.81.0). */
    onSeeAll: (stage: string, closed: ClosedPeriod | null) => void;
    /** Cambiar el periodo de los ganados y perdidos; sin esto no se ofrece. */
    onClosed?: (period: ClosedPeriod) => void;
    /** «Nuevo lead» desde el tablero vacío (K14). */
    onNew?: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const phone = useMedia(PHONE_QUERY);
    const board = useBoard(workspace.id, filters);
    const move = useMoveLead(workspace.id);
    const [dragId, setDragId] = useState<string | null>(null);
    const [over, setOver] = useState<string | null>(null);
    const [pending, setPending] = useState<{ lead: LeadRow; stage: Stage } | null>(null);
    const [shown, setShown] = useState<Record<string, number>>({});
    const [picked, setPicked] = useState<string | null>(null);
    const [now] = useState(() => Date.now());
    const navigate = useNavigate();
    const createFlow = useCreateStageFlow(workspace.id);
    const [configuring, setConfiguring] = useState<BoardColumn | null>(null);
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const can = { manageServices: useCan('manageServices'), manageMarketing: useCan('manageMarketing'), oneByOne: seesAll && usesInbox };

    if (board.isError) return <ErrorState error={board.error} onRetry={() => void board.refetch()} />;
    if (board.isPending) {
        return (
            <div className="igr:flex igr:gap-3 igr:overflow-hidden" aria-busy>
                {[0, 1, 2, 3, 4].map((i) => (
                    <Skeleton key={i} className="igr:h-80 igr:w-72 igr:shrink-0 igr:rounded-xl" />
                ))}
            </div>
        );
    }
    const data = board.data;
    const total = data.columns.reduce((s, c) => s + c.count, 0);
    const period = data.closed ?? 'all';
    const key = leadKeys.board(workspace.id, filters);
    const stages: Stage[] = data.columns.map(({ key: k, label, kind }) => ({ key: k, label, kind }));

    const commit = (lead: LeadRow, stage: Stage, extra: { value?: string | null; lost_reason?: string | null } = {}) => {
        const before = qc.getQueryData<BoardResponse>(key);
        if (before) qc.setQueryData<BoardResponse>(key, { ...before, columns: moveCard(before.columns, lead.id, stage.key) });
        move.mutate(
            { id: lead.id, stage: stage.key, ...extra },
            {
                onSuccess: () => toast.success(t('leads.move.done', { stage: stage.label })),
                onError: (e) => {
                    if (before) qc.setQueryData(key, before);
                    toast.error(errorMessage(e, t));
                },
            },
        );
    };
    const request = (lead: LeadRow, stage: Stage) => {
        if (lead.stage === stage.key) return;
        if (moveNeeds(stage) !== null) setPending({ lead, stage });
        else commit(lead, stage);
    };
    const dragged = dragId === null ? null : (data.columns.flatMap((c) => c.leads).find((l) => l.id === dragId) ?? null);
    const drop = (stage: Stage) => {
        const lead = dragged;
        setDragId(null);
        setOver(null);
        if (lead) request(lead, stage);
    };
    const limit = (col: BoardColumn) => shown[col.key] ?? BOARD_PAGE;
    const more = (col: BoardColumn) => {
        const visible = Math.min(limit(col), col.leads.length);
        if (visible < col.leads.length) {
            return (
                <Button variant="ghost" size="sm" className="igr:mt-2 igr:w-full" onClick={() => setShown({ ...shown, [col.key]: visible + BOARD_PAGE })}>
                    {t('leads.board.showMore', { count: Math.min(BOARD_PAGE, col.leads.length - visible) })}
                </Button>
            );
        }
        if (col.count > col.leads.length) {
            return (
                <Button variant="ghost" size="sm" className="igr:mt-2 igr:w-full" onClick={() => onSeeAll(col.key, col.kind !== 'open' && period !== 'all' ? period : null)}>
                    {t('leads.board.seeAll', { count: col.count })}
                    <ArrowRight />
                </Button>
            );
        }
        return null;
    };
    const qualified = data.columns.find((c) => c.key === data.qualified_stage) ?? null;
    const startFlow = (col: BoardColumn) =>
        createFlow.mutate(
            { name: t('leads.stageMenu.flowName', { stage: col.label }), pipeline: data.pipeline.id, stage: col.key },
            {
                onSuccess: (f) => void navigate(`/w/${workspace.id}/flujos/${f.id}`),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const menu = (col: BoardColumn) => {
        const actions = columnActions(col, can);
        if (actions.length === 0) return null;
        return (
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button variant="ghost" size="icon" className="igr:-my-1 igr:size-7" aria-label={t('leads.stageMenu.label', { stage: col.label })}>
                        <MoreHorizontal />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    {actions.includes('configure') ? (
                        <DropdownMenuItem onSelect={() => setConfiguring(col)}>
                            <Settings2 aria-hidden />
                            {t('leads.stageMenu.configure')}
                        </DropdownMenuItem>
                    ) : null}
                    {actions.includes('oneByOne') ? (
                        <DropdownMenuItem onSelect={() => void navigate(stageOneByOnePath(workspace.id, data.pipeline.id, col.key))}>
                            <ListOrdered aria-hidden />
                            {t('leads.stageMenu.oneByOne')}
                        </DropdownMenuItem>
                    ) : null}
                    {actions.includes('flow') ? (
                        <DropdownMenuItem disabled={createFlow.isPending} onSelect={() => startFlow(col)}>
                            <Workflow aria-hidden />
                            {t('leads.stageMenu.flow')}
                        </DropdownMenuItem>
                    ) : null}
                </DropdownMenuContent>
            </DropdownMenu>
        );
    };
    const header = (col: BoardColumn) => (
        <header className="igr:mb-2 igr:px-1">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-[13px] igr:font-semibold">
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                    <span
                        aria-hidden
                        className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', col.kind === 'won' ? 'igr:bg-success' : col.kind === 'lost' ? 'igr:bg-muted-foreground/50' : 'igr:bg-primary')}
                    />
                    <span className="igr:truncate">{col.label}</span>
                    {hasGuide(col.rules) ? <Sparkles className="igr:size-3.5 igr:shrink-0 igr:text-primary" role="img" aria-label={t('leads.stageMenu.guided')} /> : null}
                    {col.rules?.qualified ? <BadgeCheck className="igr:size-3.5 igr:shrink-0 igr:text-success" role="img" aria-label={t('leads.stageMenu.qualified')} /> : null}
                </span>
                <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-1">
                    <span className="igr:rounded-full igr:bg-muted igr:px-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground igr:tabular-nums">{formatNumber(col.count, workspace.locale)}</span>
                    {menu(col)}
                </span>
            </div>
            <p className="igr:mt-0.5 igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                {formatMoney(col.value, data.currency, workspace.locale)}
                {col.kind !== 'open' ? <span>{t(`leads.closed.periods.${period}`)}</span> : null}
                {(col.stale ?? 0) > 0 ? (
                    <span className="igr:inline-flex igr:items-center igr:gap-0.5 igr:font-medium igr:text-warning" title={t('leads.stageMenu.staleHelp', { days: col.rules?.stale_days ?? 0 })}>
                        <Hourglass aria-hidden className="igr:size-3" />
                        {t('leads.stageMenu.stale', { count: col.stale ?? 0 })}
                    </span>
                ) : null}
            </p>
        </header>
    );
    const rulesDialog = configuring ? (
        <StageRulesDialog
            key={configuring.key}
            pipelineId={data.pipeline.id}
            stage={configuring}
            rules={configuring.rules}
            qualifiedStage={qualified}
            limits={data.limits}
            onClose={() => setConfiguring(null)}
        />
    ) : null;

    const dialog = pending ? (
        <MoveDialog
            key={pending.lead.id + pending.stage.key}
            stage={pending.stage}
            initialValue={pending.lead.value}
            onCancel={() => setPending(null)}
            onConfirm={(extra) => {
                commit(pending.lead, pending.stage, extra);
                setPending(null);
            }}
        />
    ) : null;
    const searched = (filters.q ?? '') !== '';
    const empty =
        total === 0 && searched ? (
            <EmptyState illustration="search" size="compact" title={t('leads.search.emptyTitle', { q: filters.q })} description={t('leads.search.emptyHelp')} className="igr:mb-4" />
        ) : total === 0 && (data.closed_before ?? 0) === 0 ? (
            <EmptyState
                illustration="customers"
                size="compact"
                title={t('leads.board.emptyTitle')}
                description={t('leads.board.emptyDescription')}
                steps={[t('leads.board.emptyStep1'), t('leads.board.emptyStep2'), t('leads.board.emptyStep3')]}
                action={
                    onNew ? (
                        <Button variant="outline" onClick={onNew} aria-haspopup="dialog">
                            <Plus aria-hidden />
                            {t('contacts.manual.lead.open')}
                        </Button>
                    ) : undefined
                }
                className="igr:mb-4"
            />
        ) : null;

    const summary = (
        <>
            {total > 0 ? <BoardSummary columns={data.columns} currency={data.currency} period={period} /> : null}
            {onClosed && data.closed && (total > 0 || (data.closed_before ?? 0) > 0) ? (
                <label className="igr:mb-3 igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                    {t('leads.closed.label')}
                    <ClosedPeriodSelect className="igr:h-8 igr:w-44" value={period} onChange={onClosed} />
                    {(data.closed_before ?? 0) > 0 ? <span className="igr:text-caption igr:tabular-nums">{t('leads.closed.before', { count: data.closed_before ?? 0 })}</span> : null}
                </label>
            ) : null}
        </>
    );

    if (phone) {
        const activeKey = picked !== null && data.columns.some((c) => c.key === picked) ? picked : firstBusyStage(data.columns);
        const col = data.columns.find((c) => c.key === activeKey) ?? data.columns[0];
        return (
            <>
                {empty}
                {summary}
                <ChipGroup label={t('leads.board.stages')} scroll className="igr:mb-3">
                    {data.columns.map((c) => (
                        <Chip key={c.key} pressed={c.key === col?.key} count={formatNumber(c.count, workspace.locale)} onClick={() => setPicked(c.key)}>
                            {c.label}
                        </Chip>
                    ))}
                </ChipGroup>
                {col ? (
                    <section aria-label={col.label}>
                        {header(col)}
                        {col.leads.length === 0 ? (
                            <p className="igr:rounded-lg igr:border igr:border-dashed igr:px-3 igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('leads.board.emptyStage')}</p>
                        ) : (
                            <ul className="igr:space-y-2">
                                {col.leads.slice(0, limit(col)).map((lead) => (
                                    <li key={lead.id}>
                                        <LeadCard lead={lead} onOpen={() => onOpen(lead.id)} stages={stages} onMove={(s) => request(lead, s)} now={now} />
                                    </li>
                                ))}
                            </ul>
                        )}
                        {more(col)}
                    </section>
                ) : null}
                {dialog}
                {rulesDialog}
            </>
        );
    }

    return (
        <>
            {empty}
            {summary}
            <div className="igr:flex igr:gap-3 igr:overflow-x-auto igr:pb-3" role="region" aria-label={t('leads.board.label')} tabIndex={0}>
                {data.columns.map((col) => (
                    <section
                        key={col.key}
                        aria-label={col.label}
                        onDragOver={(e) => {
                            e.preventDefault();
                            setOver(col.key);
                        }}
                        onDragLeave={() => setOver((o) => (o === col.key ? null : o))}
                        onDrop={(e) => {
                            e.preventDefault();
                            drop(col);
                        }}
                        className={cn(
                            'igr:flex igr:w-72 igr:shrink-0 igr:flex-col igr:rounded-xl igr:border igr:bg-muted/40 igr:p-2 igr:transition-colors',
                            over === col.key && dragId !== null && 'igr:border-primary/40 igr:bg-brand-soft/50',
                        )}
                    >
                        {header(col)}
                        <ul className="igr:flex igr:min-h-24 igr:flex-col igr:gap-2">
                            {col.leads.slice(0, limit(col)).map((lead) => (
                                <li
                                    key={lead.id}
                                    draggable
                                    onDragStart={(e) => {
                                        e.dataTransfer.setData('text/plain', lead.id);
                                        e.dataTransfer.effectAllowed = 'move';
                                        setDragId(lead.id);
                                    }}
                                    onDragEnd={() => {
                                        setDragId(null);
                                        setOver(null);
                                    }}
                                    className="igr:cursor-grab igr:active:cursor-grabbing"
                                >
                                    <LeadCard lead={lead} onOpen={() => onOpen(lead.id)} dragging={dragId === lead.id} stages={stages} onMove={(s) => request(lead, s)} now={now} />
                                </li>
                            ))}
                        </ul>
                        {more(col)}
                    </section>
                ))}
            </div>
            {dragged ? (
                <div role="group" aria-label={t('leads.board.closeZones')} className="igr:pointer-events-none igr:fixed igr:inset-x-0 igr:bottom-6 igr:z-40 igr:flex igr:justify-center igr:gap-3 igr:px-4">
                    {closingZones(stages, dragged.stage).map((stage) => {
                        const won = stage.kind === 'won';
                        const Icon = won ? CircleCheck : CircleX;
                        const zone = `zone:${stage.key}`;
                        return (
                            <div
                                key={stage.key}
                                data-testid={`drop-${stage.key}`}
                                aria-label={t(won ? 'leads.board.dropWon' : 'leads.board.dropLost', { stage: stage.label })}
                                onDragOver={(e) => {
                                    e.preventDefault();
                                    setOver(zone);
                                }}
                                onDragLeave={() => setOver((o) => (o === zone ? null : o))}
                                onDrop={(e) => {
                                    e.preventDefault();
                                    drop(stage);
                                }}
                                className={cn(
                                    'igr:pointer-events-auto igr:flex igr:h-16 igr:w-60 igr:items-center igr:justify-center igr:gap-2 igr:rounded-xl igr:border-2 igr:border-dashed igr:bg-background igr:text-[15px] igr:font-semibold igr:shadow-lg igr:transition-colors',
                                    won ? 'igr:border-success/60 igr:text-success' : 'igr:border-destructive/50 igr:text-destructive',
                                    over === zone && (won ? 'igr:bg-success igr:text-white' : 'igr:bg-destructive igr:text-white'),
                                )}
                            >
                                <Icon aria-hidden className="igr:size-5" />
                                {stage.label}
                            </div>
                        );
                    })}
                </div>
            ) : null}
            {dialog}
            {rulesDialog}
        </>
    );
}

/** Las cifras del embudo en una franja (0.61.0): en proceso, quietos, ganados y perdidos, con su dinero. */
function BoardSummary({ columns, currency, period }: { columns: BoardColumn[]; currency: string; period: ClosedPeriod }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = boardSummary(columns);
    const money = (v: number) => formatMoney(v, currency, workspace.locale);
    const of = t(`leads.closed.periods.${period}`).toLocaleLowerCase(workspace.locale);
    const cell = (label: string, value: string, hint: string | null, tone?: string) => (
        <div className="igr:bg-card igr:px-4 igr:py-3">
            <dt className="igr:text-caption igr:text-muted-foreground">{label}</dt>
            <dd className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-2">
                <span className={cn('igr:text-section igr:font-semibold igr:tabular-nums', tone)}>{value}</span>
                {hint ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{hint}</span> : null}
            </dd>
        </div>
    );
    return (
        <dl className="igr:mb-4 igr:grid igr:grid-cols-2 igr:gap-px igr:overflow-hidden igr:rounded-xl igr:border igr:bg-border igr:lg:grid-cols-4" aria-label={t('leads.board.summary.label')}>
            {cell(t('leads.board.summary.open'), formatNumber(s.open, workspace.locale), money(s.openValue))}
            {cell(t('leads.board.summary.stale'), formatNumber(s.stale, workspace.locale), t('leads.board.summary.staleHint'), s.stale > 0 ? 'igr:text-warning' : undefined)}
            {cell(t('leads.board.summary.won'), formatNumber(s.won, workspace.locale), `${money(s.wonValue)} · ${of}`, s.won > 0 ? 'igr:text-success' : undefined)}
            {cell(t('leads.board.summary.lost'), formatNumber(s.lost, workspace.locale), of)}
        </dl>
    );
}
