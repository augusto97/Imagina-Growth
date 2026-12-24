import { useQueryClient } from '@tanstack/react-query';
import { ArrowRight, BadgeCheck, CircleCheck, CircleX, FileUp, Hourglass, ListChecks, ListOrdered, MoreHorizontal, Plus, Settings2, Sparkles, Workflow } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useFollowFocus } from '@/hooks/useFollowFocus';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { compactMoney, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import { leadKeys, useBoard, useCreateStageFlow } from './api';
import { cardButton } from './cardFocus';
import { StageAsksDialog } from './close/StageAsksDialog';
import { LeadCard } from './LeadCard';
import { ClosedPeriodSelect } from './LeadList';
import { BOARD_PAGE, boardSummary, closingZones, firstBusyStage, moveCard } from './logic';
import { StageRulesDialog } from './StageRulesDialog';
import { columnActions, hasGuide, stageOneByOnePath } from './stageRules';
import type { BoardColumn, BoardResponse, ClosedPeriod, LeadFilters, Stage } from './types';
import { useStageMove } from './useStageMove';

/**
 * Tablero por etapas del embudo del negocio (las etapas vienen del API: la clínica tiene el de salud). En el escritorio,
 * columnas con arrastrar y soltar; en el celular, una etapa a la vista (chips con su conteo) y «Mover a» en cada tarjeta.
 * Ganado pide el valor, perdido el motivo y sacar uno ganado se confirma (`useStageMove`); el cambio se ve al instante, trae
 * «Deshacer» y se devuelve si el servidor lo rechaza. Mientras se
 * arrastra, Ganado y Perdido aparecen abajo como zonas para soltar (0.33.0, K9): con muchas etapas sus columnas quedan
 * fuera de la pantalla. Cada columna abierta tiene su menú (0.46.0): «Configurar etapa» (lo que hace la IA ahí),
 * «Escribirles uno por uno» y «Crear automatización al entrar»; el encabezado dice cuántos leads están quietos.
 */
export function Board({
    filters,
    onOpen,
    onSeeAll,
    onNew,
}: {
    filters: LeadFilters;
    onOpen: (id: string) => void;
    /** El periodo va solo en una columna de cerrados (0.81.0). */
    onSeeAll: (stage: string, closed: ClosedPeriod | null) => void;
    /** «Nuevo lead» desde el tablero vacío (K14). */
    onNew?: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const phone = useMedia(PHONE_QUERY);
    const board = useBoard(workspace.id, filters);
    const stages: Stage[] = (board.data?.columns ?? []).map(({ key: k, label, kind }) => ({ key: k, label, kind }));
    const follow = useFollowFocus(board.data?.columns);
    const moving = useStageMove(stages, (lead, stage) => {
        const key = leadKeys.board(workspace.id, filters);
        const before = qc.getQueryData<BoardResponse>(key);
        if (!before) return undefined;
        follow(() => cardButton(lead.id));
        qc.setQueryData<BoardResponse>(key, { ...before, columns: moveCard(before.columns, lead.id, stage.key) });
        return () => {
            follow(() => cardButton(lead.id));
            qc.setQueryData(key, before);
        };
    });
    const [dragId, setDragId] = useState<string | null>(null);
    const [over, setOver] = useState<string | null>(null);
    const [shown, setShown] = useState<Record<string, number>>({});
    const [picked, setPicked] = useState<string | null>(null);
    const [now] = useState(() => Date.now());
    const navigate = useNavigate();
    const createFlow = useCreateStageFlow(workspace.id);
    const [configuring, setConfiguring] = useState<BoardColumn | null>(null);
    const [asking, setAsking] = useState<BoardColumn | null>(null);
    const seesAll = useCan('viewAllContacts');
    const usesInbox = useCan('useInbox');
    const can = { manageServices: useCan('manageServices'), manageMarketing: useCan('manageMarketing'), oneByOne: seesAll && usesInbox };

    if (blockedByError(board)) return <ErrorState error={board.error} onRetry={() => void board.refetch()} />;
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

    const dragged = dragId === null ? null : (data.columns.flatMap((c) => c.leads).find((l) => l.id === dragId) ?? null);
    const drop = (stage: Stage) => {
        const lead = dragged;
        setDragId(null);
        setOver(null);
        if (lead) moving.request(lead, stage);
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
                    {actions.includes('asks') ? (
                        <DropdownMenuItem onSelect={() => setAsking(col)}>
                            <ListChecks aria-hidden />
                            {t('leadClose.stages.menu')}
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
    const marks = (col: BoardColumn) => (
        <>
            {hasGuide(col.rules) ? <Sparkles className="igr:size-3.5 igr:shrink-0 igr:text-primary" role="img" aria-label={t('leads.stageMenu.guided')} /> : null}
            {col.rules?.qualified ? <BadgeCheck className="igr:size-3.5 igr:shrink-0 igr:text-success-icon" role="img" aria-label={t('leads.stageMenu.qualified')} /> : null}
        </>
    );
    const worth = (col: BoardColumn) => (
        <>
            {formatMoney(col.value, data.currency, workspace.locale)}
            {col.kind !== 'open' ? <span>{t(`leads.closed.periods.${period}`)}</span> : null}
            {(col.stale ?? 0) > 0 ? (
                <span className="igr:inline-flex igr:items-center igr:gap-0.5 igr:font-medium igr:text-warning" title={t('leads.stageMenu.staleHelp', { days: col.rules?.stale_days ?? 0 })}>
                    <Hourglass aria-hidden className="igr:size-3" />
                    {t('leads.stageMenu.stale', { count: col.stale ?? 0 })}
                </span>
            ) : null}
        </>
    );
    // En el celular la etapa y cuántos hay ya están en su pestaña: queda cuánto valen, los quietos y su menú (0.84.0).
    const phoneHeader = (col: BoardColumn) => (
        <header className="igr:mb-1 igr:flex igr:min-h-9 igr:items-center igr:justify-between igr:gap-2 igr:px-1">
            <p className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                {marks(col)}
                {worth(col)}
            </p>
            {menu(col)}
        </header>
    );
    const header = (col: BoardColumn) => (
        <header className="igr:mb-2 igr:px-1">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-support igr:font-semibold">
                <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                    <span
                        aria-hidden
                        className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', col.kind === 'won' ? 'igr:bg-success-icon' : col.kind === 'lost' ? 'igr:bg-muted-foreground/50' : 'igr:bg-primary')}
                    />
                    <span className="igr:truncate">{col.label}</span>
                    {marks(col)}
                </span>
                <span className="igr:flex igr:shrink-0 igr:items-center igr:gap-1">
                    <span className="igr:rounded-full igr:bg-muted igr:px-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground igr:tabular-nums">{formatNumber(col.count, workspace.locale)}</span>
                    {menu(col)}
                </span>
            </div>
            <p className="igr:mt-0.5 igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{worth(col)}</p>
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
    ) : asking ? (
        <StageAsksDialog key={asking.key} pipeline={data.pipeline.id} stage={asking} onClose={() => setAsking(null)} />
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
                // Quien viene de otro programa no empieza de cero (0.92.0).
                secondary={
                    can.manageServices ? (
                        <Button variant="ghost" asChild>
                            <Link to={`/w/${workspace.id}/leads/importar`}>
                                <FileUp aria-hidden />
                                {t('leadsImport.open')}
                            </Link>
                        </Button>
                    ) : undefined
                }
                className="igr:mb-4"
            />
        ) : null;

    const summary = total > 0 ? <BoardSummary columns={data.columns} currency={data.currency} period={period} phone={phone} /> : null;

    if (phone) {
        const activeKey = picked !== null && data.columns.some((c) => c.key === picked) ? picked : firstBusyStage(data.columns);
        const col = data.columns.find((c) => c.key === activeKey) ?? data.columns[0];
        return (
            <>
                {empty}
                {summary}
                <ChipGroup label={t('leads.board.stages')} scroll className="igr:mb-2">
                    {data.columns.map((c) => (
                        <Chip key={c.key} pressed={c.key === col?.key} count={formatNumber(c.count, workspace.locale)} onClick={() => setPicked(c.key)}>
                            {c.label}
                        </Chip>
                    ))}
                </ChipGroup>
                {col ? (
                    <section aria-label={col.label}>
                        {phoneHeader(col)}
                        {col.leads.length === 0 ? (
                            <p className="igr:rounded-lg igr:border igr:border-dashed igr:px-3 igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t('leads.board.emptyStage')}</p>
                        ) : (
                            <ul className="igr:space-y-2">
                                {col.leads.slice(0, limit(col)).map((lead) => (
                                    <li key={lead.id}>
                                        <LeadCard lead={lead} onOpen={() => onOpen(lead.id)} stages={stages} onMove={(s) => moving.request(lead, s)} now={now} />
                                    </li>
                                ))}
                            </ul>
                        )}
                        {more(col)}
                    </section>
                ) : null}
                {moving.dialog}
                {rulesDialog}
            </>
        );
    }

    return (
        <>
            <StaleLine query={board} />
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
                                    <LeadCard lead={lead} onOpen={() => onOpen(lead.id)} dragging={dragId === lead.id} stages={stages} onMove={(s) => moving.request(lead, s)} now={now} />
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
                                    'igr:pointer-events-auto igr:flex igr:h-16 igr:w-60 igr:items-center igr:justify-center igr:gap-2 igr:rounded-xl igr:border-2 igr:border-dashed igr:bg-background igr:text-body igr:font-semibold igr:shadow-lg igr:transition-colors',
                                    won ? 'igr:border-success-line igr:text-success' : 'igr:border-destructive-line igr:text-destructive',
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
            {moving.dialog}
            {rulesDialog}
        </>
    );
}

/** Las cifras del embudo en una franja (0.61.0): en proceso, quietos, ganados y perdidos, con su dinero. En el celular, las cuatro en una fila. */
function BoardSummary({ columns, currency, period, phone }: { columns: BoardColumn[]; currency: string; period: ClosedPeriod; phone: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const s = boardSummary(columns);
    const number = (v: number) => formatNumber(v, workspace.locale);
    const money = (v: number) => (v <= 0 ? null : phone ? compactMoney(v, currency, workspace.locale) : formatMoney(v, currency, workspace.locale));
    const of = phone ? null : t(`leads.closed.periods.${period}`).toLocaleLowerCase(workspace.locale);
    const cell = phone ? 'igr:flex-1 igr:px-2.5 igr:py-2.5' : undefined;
    return (
        <FigureStrip label={t('leads.board.summary.label')} className="igr:mb-3">
            <FigureItem className={cell} label={t('leads.board.summary.open')} value={number(s.open)} hint={money(s.openValue)} />
            <FigureItem
                className={cell}
                label={t('leads.board.summary.stale')}
                value={number(s.stale)}
                tone={s.stale > 0 ? 'warning' : undefined}
                hint={phone ? null : t('leads.board.summary.staleHint')}
            />
            <FigureItem className={cell} label={t('leads.board.summary.won')} value={number(s.won)} tone={s.won > 0 ? 'success' : undefined} hint={[money(s.wonValue), of].filter(Boolean).join(' · ')} />
            <FigureItem className={cell} label={t('leads.board.summary.lost')} value={number(s.lost)} hint={of} />
        </FigureStrip>
    );
}

/**
 * De qué periodo son los ganados y perdidos del tablero (0.81.0). Desde la 0.84.0 va con los filtros: a la derecha de la fila en el
 * computador y dentro de la hoja en el celular (`stacked`). Usa la misma consulta que el tablero; un hub de antes no manda el dato.
 */
export function BoardPeriod({ filters, onChange, stacked = false }: { filters: LeadFilters; onChange: (period: ClosedPeriod) => void; stacked?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const board = useBoard(workspace.id, filters);
    const before = board.data?.closed_before ?? 0;
    if (!board.data?.closed || (before === 0 && board.data.columns.every((c) => c.count === 0))) return null;
    const hint = before > 0 ? <span className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('leads.closed.before', { count: before })}</span> : null;
    if (stacked) {
        return (
            <div className="igr:space-y-1">
                <span className="igr:text-support igr:font-medium" aria-hidden>
                    {t('leads.closed.label')}
                </span>
                <ClosedPeriodSelect className="igr:w-full" value={board.data.closed} onChange={onChange} />
                {hint}
            </div>
        );
    }
    return (
        <div className="igr:ml-auto igr:flex igr:items-center igr:gap-2">
            <span className="igr:text-support igr:text-muted-foreground" aria-hidden>
                {t('leads.closed.label')}
            </span>
            <ClosedPeriodSelect className="igr:h-8 igr:w-40" value={board.data.closed} onChange={onChange} />
            {hint}
        </div>
    );
}
