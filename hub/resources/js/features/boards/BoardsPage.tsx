import { useQueryClient } from '@tanstack/react-query';
import { MoreHorizontal, Pencil, Plus, Search, UserPlus } from 'lucide-react';
import { Fragment, type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { ErrorState, PageHeader, StaleNotice } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatRelative } from '@/lib/format';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { ChannelIcon } from '@/features/inbox/ChannelIcon';
import { boardKeys, useAddCard, useBoardDetail, useBoards, useMoveCard, useRemoveCard } from './api';
import { AddPersonDialog } from './AddPersonDialog';
import { BoardEditor } from './BoardEditor';
import { BoardTemplates } from './BoardTemplates';
import { BOARD_TOP, cardName, COLOR_DOT, DEFAULT_LIMITS, dropIndex, filterCards, moveCard, type OpenColumns, pickBoard, removeCard, shownCards, visibleColumn } from './logic';
import type { BoardCard, BoardColumn, BoardDetail, BoardDraft, BoardSummary } from './types';

/**
 * Tableros (0.43.0, modulos.md M11): cada asesor arma sus tableros con las columnas que quiera, con el nombre y el orden
 * que decida, y mueve a las personas de columna arrastrando (en el celular, una columna a la vista y «Mover a» en cada
 * tarjeta). Desde el chat se mueven con un desplegable (`ChatBoards`). `?tablero=` elige el tablero.
 */
export function BoardsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const boards = useBoards(workspace.id);
    const [editing, setEditing] = useState<BoardSummary | 'new' | null>(null);
    const [template, setTemplate] = useState<BoardDraft | undefined>(undefined);
    const list = boards.data?.data ?? [];
    const limits = boards.data?.limits ?? DEFAULT_LIMITS;
    const current = pickBoard(list, params.get('tablero'));
    const choose = (id: string | null) => {
        const p = new URLSearchParams(params);
        if (id === null) p.delete('tablero');
        else p.set('tablero', id);
        setParams(p, { replace: true });
    };
    const full = list.length >= limits.boards;
    const picker =
        list.length > 1 ? (
            <ChipGroup label={t('boards.pick')} scroll className="igr:min-w-0">
                {list.map((b) => (
                    <Chip key={b.id} pressed={b.id === current?.id} count={formatNumber(b.total, workspace.locale)} onClick={() => choose(b.id)}>
                        {b.name}
                    </Chip>
                ))}
            </ChipGroup>
        ) : null;

    return (
        <>
            <PageHeader
                title={t('boards.title')}
                description={t('boards.description')}
                actions={
                    list.length > 0 ? (
                        <Button variant="outline" onClick={() => setEditing('new')} disabled={full} title={full ? t('boards.full', { max: limits.boards }) : undefined} aria-haspopup="dialog">
                            <Plus aria-hidden />
                            {t('boards.new')}
                        </Button>
                    ) : null
                }
            />
            {blockedByError(boards) ? <ErrorState error={boards.error} onRetry={() => void boards.refetch()} /> : null}
            {boards.isPending ? <BoardSkeleton /> : null}
            {boards.isSuccess && list.length === 0 ? (
                <BoardTemplates
                    onBlank={() => setEditing('new')}
                    onPick={(draft) => {
                        setTemplate(draft);
                        setEditing('new');
                    }}
                />
            ) : null}
            {current ? <BoardView key={current.id} summary={current} picker={picker} onEdit={() => setEditing(current)} /> : null}
            {editing !== null ? (
                <BoardEditor
                    board={editing === 'new' ? null : editing}
                    initial={editing === 'new' ? template : undefined}
                    limits={limits}
                    onClose={() => {
                        setEditing(null);
                        setTemplate(undefined);
                    }}
                    onSaved={(id) => {
                        setEditing(null);
                        setTemplate(undefined);
                        choose(id);
                    }}
                    onDeleted={() => {
                        setEditing(null);
                        choose(null);
                    }}
                />
            ) : null}
        </>
    );
}

/** Mientras carga: la barra del tablero y cuatro columnas con tarjetas, como se verá. */
function BoardSkeleton() {
    return (
        <div aria-busy className="igr:space-y-4">
            <div className="igr:flex igr:items-center igr:gap-2">
                <Skeleton className="igr:h-8 igr:w-40 igr:rounded-full" />
                <Skeleton className="igr:ml-auto igr:h-9 igr:w-56 igr:rounded-lg igr:max-sm:hidden" />
                <Skeleton className="igr:h-9 igr:w-36 igr:rounded-lg" />
            </div>
            <ColumnsSkeleton />
        </div>
    );
}

function ColumnsSkeleton() {
    return (
        <div className="igr:flex igr:gap-3 igr:overflow-hidden" aria-busy>
            {[4, 3, 2, 1].map((n, i) => (
                <div key={i} className="igr:w-60 igr:max-w-80 igr:shrink-0 igr:grow igr:space-y-2 igr:rounded-xl igr:bg-muted/60 igr:p-2">
                    <Skeleton className="igr:h-4 igr:w-28" />
                    {Array.from({ length: n }, (_, k) => (
                        <Skeleton key={k} className="igr:h-16 igr:rounded-lg" />
                    ))}
                </div>
            ))}
        </div>
    );
}

/**
 * Un tablero: arriba cuál es (o el selector, si hay varios) y sus acciones; abajo las columnas, cada una con su propio
 * desplazamiento para no perder de vista los nombres (0.84.0). De cada columna se ven las primeras y «Ver más».
 */
function BoardView({ summary, picker, onEdit }: { summary: BoardSummary; picker: ReactNode; onEdit: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const phone = useMedia(PHONE_QUERY);
    const move = useMoveCard(workspace.id, summary.id);
    const remove = useRemoveCard(workspace.id, summary.id);
    const putBack = useAddCard(workspace.id, summary.id);
    const [q, setQ] = useState('');
    const [adding, setAdding] = useState<{ column: string | null } | null>(null);
    const [drag, setDrag] = useState<{ id: string; from: string } | null>(null);
    const [over, setOver] = useState<{ column: string; before: string | null } | null>(null);
    const [picked, setPicked] = useState<string | null>(null);
    const [open, setOpen] = useState<OpenColumns>({});
    const searching = q.trim() !== '';
    // Lo que mueve otra persona se ve solo (0.78.0); no mientras se arrastra o se guarda un cambio, para no pisarlo.
    const detail = useBoardDetail(workspace.id, summary.id, { live: drag === null && !move.isPending && !remove.isPending, open, all: searching });
    const key = boardKeys.detail(workspace.id, summary.id);
    useNow();

    if (blockedByError(detail)) return <ErrorState error={detail.error} onRetry={() => void detail.refetch()} />;
    if (!detail.data) return <BoardSkeleton />;
    const board = detail.data;
    const columns = filterCards(board.columns, q);
    // Se busca entre todas: mientras llegan las que faltan no se dice «Nadie con ese nombre».
    const whole = board.columns.every((c) => c.cards.length >= c.count);
    const limitOf = (column: string) => open[column] ?? BOARD_TOP;
    const openUpTo = (column: string, n: number) => setOpen((o) => ({ ...o, [column]: Math.min(n, DEFAULT_LIMITS.cards) }));

    const commit = (card: BoardCard, from: string, to: string, before: string | null, viaMenu = false) => {
        const target = board.columns.find((c) => c.key === to);
        if (!target) return;
        // «Al final» es después de la última que se ve, no de las que siguen detrás de «Ver más».
        const index = viaMenu ? 0 : dropIndex(searching ? target.cards : target.cards.slice(0, limitOf(to)), card.id, before, from === to);
        if (index === null || (viaMenu && from === to)) return;
        if (!searching && index >= limitOf(to)) openUpTo(to, index + 1);
        void qc.cancelQueries({ queryKey: key }, { revert: false });
        const snapshot = qc.getQueryData<BoardDetail>(key);
        if (snapshot) qc.setQueryData<BoardDetail>(key, { ...snapshot, columns: moveCard(snapshot.columns, card.id, to, index) });
        move.mutate(
            { card: card.id, column: to, index: viaMenu ? null : index },
            {
                onSuccess: () => {
                    if (from !== to) toast.success(t('boards.moved', { name: cardName(card), column: target.label }));
                },
                onError: (e) => {
                    if (snapshot) qc.setQueryData(key, snapshot);
                    toast.error(errorMessage(e, t));
                },
            },
        );
    };
    const drop = (to: string) => {
        const d = drag;
        const before = over?.column === to ? over.before : null;
        setDrag(null);
        setOver(null);
        if (!d) return;
        const card = board.columns.flatMap((c) => c.cards).find((c) => c.id === d.id);
        if (card) commit(card, d.from, to, before);
    };
    // Sacar a alguien es algo pequeño: se hace y «Deshacer» lo devuelve a su columna y a su lugar (0.84.0).
    const takeOut = (card: BoardCard, column: string) => {
        const index = board.columns.find((c) => c.key === column)?.cards.findIndex((c) => c.id === card.id) ?? 0;
        void qc.cancelQueries({ queryKey: key }, { revert: false });
        const snapshot = qc.getQueryData<BoardDetail>(key);
        if (snapshot) qc.setQueryData<BoardDetail>(key, { ...snapshot, columns: removeCard(snapshot.columns, card.id) });
        remove.mutate(card.id, {
            onSuccess: () =>
                toast.undo(t('boards.removed', { name: cardName(card), board: board.name }), t('common.undo'), () =>
                    putBack.mutate({ contact_id: card.contact.id, column, index }, { onError: (e) => toast.error(errorMessage(e, t)) }),
                ),
            onError: (e) => {
                if (snapshot) qc.setQueryData(key, snapshot);
                toast.error(errorMessage(e, t));
            },
        });
    };
    const fullBoard = board.total >= DEFAULT_LIMITS.cards;

    const toolbar = (
        <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2.5">
            {showingStale(detail) ? <StaleNotice className="igr:w-full igr:rounded-lg" /> : null}
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:basis-64 igr:items-center igr:gap-2">
                <h2 className={picker ? 'igr:sr-only' : 'igr:truncate igr:text-section igr:font-semibold'}>{board.name}</h2>
                {picker}
                {board.shared ? null : <Badge variant="secondary">{t('boards.onlyYou')}</Badge>}
                {board.can_edit ? (
                    <Button variant="ghost" size="icon" className="igr:size-8 igr:shrink-0 igr:text-muted-foreground" onClick={onEdit} aria-haspopup="dialog" aria-label={t('boards.edit')} title={t('boards.edit')}>
                        <Pencil aria-hidden />
                    </Button>
                ) : null}
            </div>
            <div className="igr:flex igr:w-full igr:items-center igr:gap-2 igr:sm:w-auto">
                <div className="igr:relative igr:min-w-0 igr:flex-1 igr:sm:w-56 igr:sm:flex-none">
                    <Search aria-hidden className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" />
                    <Input type="search" aria-label={t('boards.search')} placeholder={t('boards.searchShort')} className="igr:pl-8" value={q} onChange={(e) => setQ(e.target.value)} />
                </div>
                <Button className="igr:shrink-0" onClick={() => setAdding({ column: null })} disabled={fullBoard} aria-haspopup="dialog">
                    <UserPlus aria-hidden />
                    {t('boards.addPerson')}
                </Button>
            </div>
        </div>
    );
    const header = (col: BoardColumn) => (
        <header className="igr:mb-2 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:px-1 igr:text-support igr:font-semibold">
            <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', COLOR_DOT[col.color])} />
                <span className="igr:truncate">{col.label}</span>
            </span>
            <span className="igr:text-caption igr:font-medium igr:text-muted-foreground igr:tabular-nums">{formatNumber(searching ? col.cards.length : col.count, workspace.locale)}</span>
        </header>
    );
    const more = (col: BoardColumn, rest: number) =>
        rest > 0 ? (
            <Button
                variant="ghost"
                size="sm"
                className="igr:w-full igr:shrink-0 igr:text-primary"
                loading={detail.isFetching && col.cards.length < Math.min(limitOf(col.key), col.count) && !searching}
                onClick={() => openUpTo(col.key, limitOf(col.key) + BOARD_TOP)}
            >
                {t('boards.more', { count: Math.min(rest, BOARD_TOP) })}
            </Button>
        ) : null;
    const card = (c: BoardCard, col: BoardColumn) => (
        <CardView card={c} column={col} columns={board.columns} dragging={drag?.id === c.id} onMove={(to) => commit(c, col.key, to, null, true)} onRemove={() => takeOut(c, col.key)} />
    );
    const emptyText = searching ? (whole ? 'boards.noMatch' : 'boards.searching') : phone ? 'boards.emptyColumnPhone' : 'boards.emptyColumn';
    const emptyColumn = <p className="igr:rounded-lg igr:border igr:border-dashed igr:px-3 igr:py-6 igr:text-center igr:text-support igr:text-muted-foreground">{t(emptyText)}</p>;
    const dialogs = adding ? <AddPersonDialog board={board} column={adding.column} onClose={() => setAdding(null)} /> : null;

    if (phone) {
        const col = visibleColumn(columns, picked);
        const list = col ? shownCards(col, limitOf(col.key), searching) : null;
        return (
            <>
                {toolbar}
                <ChipGroup label={t('boards.columns')} scroll className="igr:mb-3">
                    {columns.map((c) => (
                        <Chip key={c.key} pressed={c.key === col?.key} count={formatNumber(searching ? c.cards.length : c.count, workspace.locale)} onClick={() => setPicked(c.key)}>
                            <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', COLOR_DOT[c.color])} />
                            {c.label}
                        </Chip>
                    ))}
                </ChipGroup>
                {col && list ? (
                    <section aria-label={col.label}>
                        {list.cards.length === 0 ? (
                            emptyColumn
                        ) : (
                            <ul className="igr:mb-2 igr:space-y-2">
                                {list.cards.map((c) => (
                                    <li key={c.id}>{card(c, col)}</li>
                                ))}
                            </ul>
                        )}
                        {more(col, list.rest)}
                    </section>
                ) : null}
                {dialogs}
            </>
        );
    }

    return (
        <>
            {toolbar}
            <div className="igr:flex igr:gap-3 igr:overflow-x-auto igr:pb-3" role="region" aria-label={t('boards.label', { board: board.name })} tabIndex={0}>
                {columns.map((col) => {
                    const { cards, rest } = shownCards(col, limitOf(col.key), searching);
                    const marker = (before: string | null) =>
                        drag !== null && over?.column === col.key && over.before === before ? <li aria-hidden className="igr:h-0.5 igr:rounded-full igr:bg-primary" /> : null;
                    return (
                        <section
                            key={col.key}
                            aria-label={col.label}
                            onDragOver={(e) => {
                                if (drag === null) return;
                                e.preventDefault();
                                if (over?.column !== col.key) setOver({ column: col.key, before: null });
                            }}
                            onDrop={(e) => {
                                e.preventDefault();
                                drop(col.key);
                            }}
                            className={cn(
                                'igr:flex igr:w-60 igr:max-w-80 igr:grow igr:shrink-0 igr:flex-col igr:rounded-xl igr:bg-muted/60 igr:p-2 igr:ring-inset igr:transition-colors',
                                over?.column === col.key && drag !== null && 'igr:bg-brand-soft/60 igr:ring-1 igr:ring-primary/40',
                            )}
                        >
                            {header(col)}
                            {/* Cada columna se desplaza sola: su nombre, «Agregar aquí» y la barra de lado quedan siempre a la vista. */}
                            <ul className="igr:-mx-1 igr:flex igr:max-h-[max(18rem,calc(100dvh-18rem))] igr:min-h-24 igr:flex-col igr:gap-2 igr:overflow-y-auto igr:px-1 igr:pb-1">
                                {cards.map((c, i) => (
                                    <Fragment key={c.id}>
                                        {marker(c.id)}
                                        <li
                                            draggable
                                            onDragStart={(e) => {
                                                e.dataTransfer.setData('text/plain', c.id);
                                                e.dataTransfer.effectAllowed = 'move';
                                                setDrag({ id: c.id, from: col.key });
                                            }}
                                            onDragEnd={() => {
                                                setDrag(null);
                                                setOver(null);
                                            }}
                                            onDragOver={(e) => {
                                                if (drag === null) return;
                                                e.preventDefault();
                                                e.stopPropagation();
                                                const box = e.currentTarget.getBoundingClientRect();
                                                const before = e.clientY < box.top + box.height / 2 ? c.id : (cards[i + 1]?.id ?? null);
                                                if (over?.column !== col.key || over.before !== before) setOver({ column: col.key, before });
                                            }}
                                            className="igr:cursor-grab igr:active:cursor-grabbing"
                                        >
                                            {card(c, col)}
                                        </li>
                                    </Fragment>
                                ))}
                                {marker(null)}
                                {cards.length === 0 ? <li>{emptyColumn}</li> : null}
                                {rest > 0 ? <li>{more(col, rest)}</li> : null}
                            </ul>
                            <Button variant="ghost" size="sm" className="igr:mt-1.5 igr:w-full igr:justify-start igr:text-muted-foreground" onClick={() => setAdding({ column: col.key })} disabled={fullBoard}>
                                <Plus aria-hidden />
                                {t('boards.addHere')}
                            </Button>
                        </section>
                    );
                })}
            </div>
            {dialogs}
        </>
    );
}

/**
 * Una persona en el tablero: por dónde escribe, su nombre (abre el chat o, sin uno que puedas abrir, el perfil), si espera
 * respuesta, quién la atiende y desde cuándo está en la columna. Quién la movió va en el menú (0.84.0).
 */
function CardView({
    card,
    column,
    columns,
    dragging,
    onMove,
    onRemove,
}: {
    card: BoardCard;
    column: BoardColumn;
    columns: BoardColumn[];
    dragging: boolean;
    onMove: (to: string) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const name = cardName(card) || t('boards.noName');
    const to = card.chat ? `/w/${workspace.id}/bandeja/${card.chat.id}` : `/w/${workspace.id}/contactos/${card.contact.id}`;
    const moved = card.moved_at ? formatRelative(card.moved_at, workspace.locale) : null;
    const { awaiting = false, assignee = null, channel = null } = card.chat ?? {};
    return (
        <article className={cn('igr:rounded-lg igr:border igr:bg-card igr:px-3 igr:py-2.5 igr:shadow-xs igr:transition-opacity', dragging && 'igr:opacity-50')}>
            <div className="igr:flex igr:items-center igr:gap-1.5">
                {channel ? <ChannelIcon channel={channel} className="igr:size-3.5 igr:shrink-0" /> : null}
                <Link to={to} className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-semibold igr:hover:underline" draggable={false}>
                    {name}
                </Link>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="ghost" size="icon" className="igr:-my-1.5 igr:-mr-2 igr:size-7 igr:shrink-0 igr:text-muted-foreground" aria-label={t('boards.cardMenu', { name })}>
                            <MoreHorizontal aria-hidden />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        {moved && card.moved_by ? (
                            <p className="igr:max-w-56 igr:px-2 igr:pt-1.5 igr:pb-1 igr:text-caption igr:text-muted-foreground">{t('boards.movedAgoBy', { when: moved, name: card.moved_by })}</p>
                        ) : null}
                        <DropdownMenuLabel>{t('boards.moveTo')}</DropdownMenuLabel>
                        {columns
                            .filter((c) => c.key !== column.key)
                            .map((c) => (
                                <DropdownMenuItem key={c.key} onSelect={() => onMove(c.key)}>
                                    <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', COLOR_DOT[c.color])} />
                                    {c.label}
                                </DropdownMenuItem>
                            ))}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={onRemove} className="igr:text-destructive">
                            {t('boards.remove')}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            {awaiting || assignee ? (
                <p className="igr:mt-1 igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                    {awaiting ? <span className="igr:shrink-0 igr:font-medium igr:text-warning">{t('boards.awaiting')}</span> : null}
                    {assignee ? <span className="igr:truncate">{assignee}</span> : null}
                </p>
            ) : null}
            {moved ? <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('boards.movedAgo', { when: moved })}</p> : null}
        </article>
    );
}
