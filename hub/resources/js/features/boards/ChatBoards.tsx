import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Select } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useChatBoards, useSetChatBoard } from './api';
import { COLOR_DOT, chatBoardRows } from './logic';
import type { ChatBoard } from './types';

/** Una fila de «En qué va»: el nombre a la izquierda y el desplegable a la derecha. */
export const CHAT_ROW = 'igr:grid igr:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] igr:items-center igr:gap-2';

/** En el celular, más alto para tocarlo con el dedo. */
export const CHAT_SELECT = 'igr:h-8 igr:pr-8 igr:pl-2.5 igr:text-xs igr:font-medium igr:max-sm:h-10';

/**
 * Los tableros en el perfil del chat (0.43.0): un desplegable por tablero para mover a esta persona de columna, agregarla
 * o quitarla («Fuera del tablero»). Con más de tres, primero los suyos y el resto detrás de «Ver más» (0.80.0).
 */
export function ChatBoards({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const boards = useChatBoards(workspace.id, conversationId);
    const set = useSetChatBoard(workspace.id, conversationId);
    const [all, setAll] = useState(false);
    if (!Array.isArray(boards.data) || boards.data.length === 0) return null;

    const change = (board: ChatBoard, value: string) => {
        const column = value === '' ? null : value;
        const label = board.columns.find((c) => c.key === column)?.label ?? '';
        set.mutate(
            { board: board.id, column },
            {
                onSuccess: () => toast.success(column === null ? t('boards.chat.removed', { board: board.name }) : t('boards.chat.moved', { board: board.name, column: label })),
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };
    const { rows, hidden } = chatBoardRows(boards.data, all);

    return (
        <>
            {rows.map((b) => {
                const current = b.columns.find((c) => c.key === b.card?.column) ?? null;
                return (
                    <div key={b.id} className={CHAT_ROW}>
                        <label htmlFor={`chat-board-${b.id}`} title={b.name} className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                            <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', current ? COLOR_DOT[current.color] : 'igr:border igr:border-muted-foreground/40')} />
                            <span className="igr:truncate">{b.name}</span>
                        </label>
                        <Select id={`chat-board-${b.id}`} className={cn(CHAT_SELECT, current === null && 'igr:font-normal igr:text-muted-foreground')} value={b.card?.column ?? ''} disabled={set.isPending} onChange={(e) => change(b, e.target.value)}>
                            <option value="">{t(b.card ? 'boards.chat.takeOut' : 'boards.chat.notOn')}</option>
                            {b.columns.map((c) => (
                                <option key={c.key} value={c.key}>
                                    {c.label}
                                </option>
                            ))}
                        </Select>
                    </div>
                );
            })}
            {hidden > 0 || all ? (
                <button type="button" className="igr:text-primary igr:hover:underline" aria-expanded={all} onClick={() => setAll((v) => !v)}>
                    {all ? t('boards.chat.less') : t('boards.chat.more', { count: hidden })}
                </button>
            ) : null}
        </>
    );
}
