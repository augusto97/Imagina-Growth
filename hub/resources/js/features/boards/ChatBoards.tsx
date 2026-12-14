import { SquareKanban } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Select } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useChatBoards, useSetChatBoard } from './api';
import { COLOR_DOT } from './logic';
import type { ChatBoard } from './types';

/**
 * Los tableros en el perfil del chat (0.43.0): un desplegable por tablero para mover a esta persona de columna, agregarla
 * o quitarla («No está en este tablero»). Sin tableros no se muestra nada.
 */
export function ChatBoards({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const boards = useChatBoards(workspace.id, conversationId);
    const set = useSetChatBoard(workspace.id, conversationId);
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

    return (
        <section className="igr:space-y-2 igr:rounded-lg igr:bg-muted/60 igr:p-2.5">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h3 className="igr:text-[11px] igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">{t('boards.chat.title')}</h3>
                <Link to={`/w/${workspace.id}/tableros`} className="igr:inline-flex igr:items-center igr:gap-1 igr:text-primary igr:hover:underline">
                    <SquareKanban className="igr:size-3" aria-hidden />
                    {t('boards.chat.open')}
                </Link>
            </div>
            {boards.data.map((b) => {
                const current = b.columns.find((c) => c.key === b.card?.column) ?? null;
                return (
                    <div key={b.id} className="igr:space-y-1">
                        <label htmlFor={`chat-board-${b.id}`} className="igr:flex igr:items-center igr:gap-1.5 igr:text-muted-foreground">
                            <span aria-hidden className={cn('igr:size-2 igr:shrink-0 igr:rounded-full', current ? COLOR_DOT[current.color] : 'igr:border igr:border-muted-foreground/40')} />
                            {b.name}
                        </label>
                        <Select id={`chat-board-${b.id}`} className="igr:h-8 igr:text-xs" value={b.card?.column ?? ''} disabled={set.isPending} onChange={(e) => change(b, e.target.value)}>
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
        </section>
    );
}
