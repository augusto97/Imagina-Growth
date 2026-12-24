import { Zap } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { searchQuickReplies } from './lib';
import { ReplyExtras } from './QuickReplies';
import type { QuickReply } from './types';

/** Desde cuántas respuestas vale la pena el buscador. */
const SEARCH_FROM = 7;

/**
 * El rayo del editor: todas las respuestas rápidas (0.78.0; antes mostraba 12 y no decía que faltaban), en una lista que se
 * desliza y, si son varias, con un buscador por atajo, título o texto. `hint`: lo que dice arriba, si no están todas (0.88.0).
 */
export function QuickReplyMenu({ replies, disabled, hint, className, onPick }: { replies: QuickReply[]; disabled: boolean; hint?: string; className?: string; onPick: (r: QuickReply) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState('');
    const listRef = useRef<HTMLDivElement>(null);
    const found = searchQuickReplies(replies, q);
    const change = (next: boolean) => {
        setOpen(next);
        if (!next) setQ('');
    };
    return (
        <DropdownMenu open={open} onOpenChange={change}>
            <DropdownMenuTrigger asChild>
                <Button size="sm" variant="ghost" className={className} disabled={disabled} title={t('inbox.composer.quickReplies')}>
                    <Zap aria-hidden />
                    <span className="igr:sr-only">{t('inbox.composer.quickReplies')}</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-80 igr:max-w-[calc(100vw-2rem)]">
                <DropdownMenuLabel>{hint ?? t('inbox.composer.quickRepliesHint')}</DropdownMenuLabel>
                {replies.length >= SEARCH_FROM ? (
                    <div className="igr:px-1 igr:pb-1">
                        <Input
                            type="search"
                            autoFocus
                            className="igr:h-8"
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder={t('inbox.composer.searchQuickReplies')}
                            aria-label={t('inbox.composer.searchQuickReplies')}
                            onKeyDown={(e) => {
                                // El menú usa las letras para saltar de opción: aquí se escriben. Escape sí lo cierra.
                                if (e.key !== 'Escape') e.stopPropagation();
                                if (e.key === 'ArrowDown') {
                                    e.preventDefault();
                                    listRef.current?.querySelector<HTMLElement>('[role="menuitem"]')?.focus();
                                } else if (e.key === 'Enter' && found[0]) {
                                    e.preventDefault();
                                    change(false);
                                    onPick(found[0]);
                                }
                            }}
                        />
                    </div>
                ) : null}
                {replies.length === 0 || found.length === 0 ? (
                    <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t(replies.length === 0 ? 'inbox.composer.noQuickReplies' : 'inbox.composer.noQuickReplyFound')}</p>
                ) : (
                    <div ref={listRef} className="igr:max-h-[min(20rem,45vh)] igr:overflow-y-auto igr:overscroll-contain">
                        {found.map((r) => (
                            <DropdownMenuItem
                                key={r.id}
                                onSelect={() => onPick(r)}
                                // Pasar el puntero no le quita el cursor al buscador.
                                onPointerMove={(e) => e.preventDefault()}
                                onPointerLeave={(e) => e.preventDefault()}
                                className="igr:flex-col igr:items-start igr:gap-0.5 igr:hover:bg-accent"
                            >
                                <span className="igr:text-caption igr:font-medium">
                                    /{r.shortcut} · {r.title}
                                </span>
                                {r.body !== '' ? <span className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{r.body}</span> : null}
                                <ReplyExtras reply={r} />
                            </DropdownMenuItem>
                        ))}
                    </div>
                )}
                {canManage ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem asChild>
                            <Link to={`/w/${workspace.id}/bandeja?tab=ajustes`}>{t('inbox.composer.manageQuickReplies')}</Link>
                        </DropdownMenuItem>
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
