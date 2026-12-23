import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PickMenu } from '@/components/ui/pick-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useChatBoards, useSetChatBoard } from './api';
import { COLOR_DOT, chatBoardRows } from './logic';
import type { ChatBoard } from './types';

/**
 * Los tableros en el perfil del chat (0.43.0): un menú por tablero para mover a esta persona de columna, agregarla o quitarla, con
 * «Deshacer» (0.84.0). Con más de tres, primero los suyos y el resto detrás de «Ver más» (0.80.0).
 */
export function ChatBoards({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const boards = useChatBoards(workspace.id, conversationId);
    const set = useSetChatBoard(workspace.id, conversationId);
    const [all, setAll] = useState(false);
    if (!Array.isArray(boards.data) || boards.data.length === 0) return null;

    const change = (board: ChatBoard, column: string | null, undoing = false) => {
        const before = board.card?.column ?? null;
        const label = board.columns.find((c) => c.key === column)?.label ?? '';
        const done = column === null ? t('boards.chat.removed', { board: board.name }) : t('boards.chat.moved', { board: board.name, column: label });
        void set.mutateAsync({ board: board.id, column }).then(
            () => (undoing ? toast.success(done) : toast.undo(done, t('boards.chat.undo'), () => change(board, before, true))),
            (e: unknown) => toast.error(errorMessage(e, t)),
        );
    };
    const { rows, hidden } = chatBoardRows(boards.data, all);

    return (
        <>
            {rows.map((b) => (
                <PickMenu
                    key={b.id}
                    id={`chat-board-${b.id}`}
                    layout="row"
                    label={b.name}
                    value={b.card?.column ?? ''}
                    quiet={!b.card}
                    disabled={set.isPending}
                    options={[
                        ...(b.card ? [] : [{ value: '', label: t('boards.chat.notOn') }]),
                        ...b.columns.map((c) => ({ value: c.key, label: c.label, dot: COLOR_DOT[c.color] })),
                        ...(b.card ? [{ value: '', label: t('boards.chat.takeOut'), apart: true }] : []),
                    ]}
                    onPick={(value) => change(b, value === '' ? null : value)}
                />
            ))}
            {hidden > 0 || all ? (
                <button type="button" className="igr:text-primary igr:hover:underline" aria-expanded={all} onClick={() => setAll((v) => !v)}>
                    {all ? t('boards.chat.less') : t('boards.chat.more', { count: hidden })}
                </button>
            ) : null}
        </>
    );
}
