import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useDeleteBoard, useSaveBoard } from './api';
import { addColumn, BOARD_COLORS, COLOR_DOT, DEFAULT_LIMITS, draftBody, draftFrom, draftProblem, moveColumn, newDraft, removeColumn, removedWithPeople, setColumn } from './logic';
import type { BoardColor, BoardDraft, BoardLimits, BoardSummary } from './types';

/**
 * Crear o editar un tablero (0.43.0): el nombre, si lo ve el equipo y las columnas con el nombre, el color y el orden que
 * quiera quien lo arma. Si quita una columna con personas, elige a cuál pasan.
 */
export function BoardEditor({
    board,
    initial,
    limits = DEFAULT_LIMITS,
    onClose,
    onSaved,
    onDeleted,
}: {
    /** null = tablero nuevo. */
    board: BoardSummary | null;
    /** Un tablero nuevo que llega armado (de una plantilla); sin esto, las columnas sugeridas. */
    initial?: BoardDraft;
    limits?: BoardLimits;
    onClose: () => void;
    onSaved: (id: string) => void;
    onDeleted?: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveBoard(workspace.id);
    const remove = useDeleteBoard(workspace.id);
    const [draft, setDraft] = useState<BoardDraft>(() =>
        board ? draftFrom(board) : (initial ?? newDraft([t('boards.editor.suggested.first'), t('boards.editor.suggested.second'), t('boards.editor.suggested.third')])),
    );
    const [tried, setTried] = useState(false);
    const [confirmDelete, setConfirmDelete] = useState(false);
    const problem = draftProblem(draft, board, limits);
    const removed = removedWithPeople(board, draft);
    const targets = draft.columns.filter((c) => c.key !== null);

    const submit = () => {
        setTried(true);
        if (problem !== null) return;
        save.mutate(
            { id: board?.id ?? null, body: draftBody(draft, board) },
            {
                onSuccess: (saved) => {
                    toast.success(t(board ? 'boards.editor.saved' : 'boards.editor.created', { name: saved.name }));
                    onSaved(saved.id);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:top-[6dvh] igr:max-h-[88dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t(board ? 'boards.editor.editTitle' : 'boards.editor.newTitle')}</DialogTitle>
                    <DialogDescription>{t('boards.editor.description')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <div>
                        <Label htmlFor="board-name">{t('boards.editor.name')}</Label>
                        <Input
                            id="board-name"
                            className="igr:mt-1"
                            value={draft.name}
                            maxLength={limits.name}
                            placeholder={t('boards.editor.namePlaceholder')}
                            onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                        />
                    </div>
                    <Switch
                        checked={draft.shared}
                        onCheckedChange={(shared) => setDraft({ ...draft, shared })}
                        label={t('boards.editor.shared')}
                        description={t(draft.shared ? 'boards.editor.sharedHelp' : 'boards.editor.privateHelp')}
                    />
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:mb-1 igr:text-sm igr:font-medium">{t('boards.editor.columns')}</legend>
                        <p className="igr:text-support igr:text-muted-foreground">{t('boards.editor.columnsHelp')}</p>
                        <ol className="igr:space-y-2">
                            {draft.columns.map((col, i) => (
                                <li key={col.uid} className="igr:flex igr:items-center igr:gap-1.5 igr:max-sm:flex-wrap igr:max-sm:rounded-xl igr:max-sm:border igr:max-sm:p-2.5">
                                    <span aria-hidden className={cn('igr:size-2.5 igr:shrink-0 igr:rounded-full', COLOR_DOT[col.color])} />
                                    <Input
                                        aria-label={t('boards.editor.columnName', { n: i + 1 })}
                                        className="igr:min-w-0 igr:flex-1 igr:max-sm:basis-[calc(100%-1.5rem)]"
                                        value={col.label}
                                        maxLength={limits.label}
                                        placeholder={t('boards.editor.columnPlaceholder')}
                                        onChange={(e) => setDraft(setColumn(draft, i, { label: e.target.value }))}
                                    />
                                    <Select
                                        aria-label={t('boards.editor.columnColor', { n: i + 1 })}
                                        className="igr:w-28 igr:shrink-0 igr:max-sm:mr-auto"
                                        value={col.color}
                                        onChange={(e) => setDraft(setColumn(draft, i, { color: e.target.value as BoardColor }))}
                                    >
                                        {BOARD_COLORS.map((c) => (
                                            <option key={c} value={c}>
                                                {t(`boards.colors.${c}`)}
                                            </option>
                                        ))}
                                    </Select>
                                    <Button type="button" variant="ghost" size="icon" aria-label={t('boards.editor.up', { n: i + 1 })} disabled={i === 0} onClick={() => setDraft(moveColumn(draft, i, -1))}>
                                        <ArrowUp aria-hidden />
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('boards.editor.down', { n: i + 1 })}
                                        disabled={i === draft.columns.length - 1}
                                        onClick={() => setDraft(moveColumn(draft, i, 1))}
                                    >
                                        <ArrowDown aria-hidden />
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('boards.editor.remove', { n: i + 1 })}
                                        disabled={draft.columns.length === 1}
                                        onClick={() => setDraft(removeColumn(draft, i))}
                                    >
                                        <Trash2 aria-hidden />
                                    </Button>
                                </li>
                            ))}
                        </ol>
                        <Button type="button" variant="outline" size="sm" disabled={draft.columns.length >= limits.columns} onClick={() => setDraft(addColumn(draft))}>
                            <Plus aria-hidden />
                            {t('boards.editor.addColumn')}
                        </Button>
                    </fieldset>
                    {removed.length > 0 ? (
                        <fieldset className="igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-3">
                            <legend className="igr:sr-only">{t('boards.editor.moveTitle')}</legend>
                            <p className="igr:text-support igr:font-medium">{t('boards.editor.moveTitle')}</p>
                            {removed.map((c) => (
                                <div key={c.key}>
                                    <Label htmlFor={`move-${c.key}`}>{t('boards.editor.moveFrom', { column: c.label, count: c.count })}</Label>
                                    <Select
                                        id={`move-${c.key}`}
                                        className="igr:mt-1"
                                        value={draft.moveTo[c.key] ?? ''}
                                        onChange={(e) => setDraft({ ...draft, moveTo: { ...draft.moveTo, [c.key]: e.target.value } })}
                                    >
                                        <option value="">{t('boards.editor.movePick')}</option>
                                        {targets.map((to) => (
                                            <option key={to.uid} value={to.key ?? ''}>
                                                {to.label || t('boards.editor.columnPlaceholder')}
                                            </option>
                                        ))}
                                    </Select>
                                </div>
                            ))}
                            {targets.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('boards.editor.moveNeedsOld')}</p> : null}
                        </fieldset>
                    ) : null}
                    {tried && problem !== null ? (
                        <p role="alert" className="igr:text-support igr:text-destructive">
                            {t(`boards.editor.problem.${problem}`, { max: problem === 'too_many' ? limits.columns : problem === 'name_long' ? limits.name : limits.label })}
                        </p>
                    ) : null}
                    <DialogFooter className="igr:gap-2 igr:sm:justify-between">
                        {board && onDeleted ? (
                            <Button type="button" variant="ghost" className="igr:text-destructive" onClick={() => setConfirmDelete(true)}>
                                <Trash2 aria-hidden />
                                {t('boards.editor.delete')}
                            </Button>
                        ) : (
                            <span />
                        )}
                        <div className="igr:flex igr:gap-2">
                            <Button type="button" variant="outline" onClick={onClose}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" loading={save.isPending}>
                                {t(board ? 'common.save' : 'boards.editor.create')}
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
                {board && onDeleted ? (
                    <ConfirmDialog
                        open={confirmDelete}
                        onOpenChange={setConfirmDelete}
                        tone="danger"
                        title={t('boards.editor.deleteTitle', { name: board.name })}
                        description={t('boards.editor.deleteHelp', { count: board.total })}
                        confirmLabel={t('boards.editor.delete')}
                        loading={remove.isPending}
                        onConfirm={() =>
                            remove.mutate(board.id, {
                                onSuccess: () => {
                                    toast.success(t('boards.editor.deleted', { name: board.name }));
                                    setConfirmDelete(false);
                                    onDeleted();
                                },
                                onError: (e) => toast.error(errorMessage(e, t)),
                            })
                        }
                    />
                ) : null}
            </DialogContent>
        </Dialog>
    );
}
