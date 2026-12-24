import { ChevronDown, ChevronUp, Loader2, Search, X } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { errorMessage } from '@/features/contacts/errors';
import { useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { openerNow, returnFocus } from '@/lib/focus';
import { dateTimeFormat } from '@/lib/intlCache';
import { closeSearch, useFoundIn, useSearching, useSearchStore } from './store';
import { SEARCH_MAX, useChatSearch } from './useChatSearch';

/** Cuánto se espera a que la persona termine de escribir. */
const WAIT_MS = 300;

/** «Buscar en este chat» (0.88.0, docs/diseno/equipo-en-orden.md §8.3): se abre desde «Más» o con Ctrl/⌘ F, arriba de los mensajes. */
export function ChatSearchBar({ conversationId }: { conversationId: string }) {
    const open = useSearching(conversationId);
    // Al abrir un chat, la búsqueda que quedó de la vez pasada no vuelve.
    useEffect(() => closeSearch(), [conversationId]);
    return open ? <Bar conversationId={conversationId} /> : null;
}

/**
 * Lo que se busca, en cuál se va y las flechas: arriba, el que sigue hacia lo más viejo; abajo, hacia lo más nuevo. Con el teclado, Enter y
 * Mayús + Enter, o las flechas; Esc la cierra y el cursor vuelve a donde estaba. Debajo, lo que haya que saber: que no hay nada, hasta
 * qué fecha se buscó o qué falló.
 */
function Bar({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const touch = useMedia('(pointer: coarse)');
    const asked = useSearchStore((s) => s.asked);
    const found = useFoundIn(conversationId);
    const { status, said, run, more, retry, step } = useChatSearch(workspace.id, conversationId);
    const [typed, setTyped] = useState('');
    const [opener] = useState(openerNow);
    const input = useRef<HTMLInputElement>(null);
    useEffect(() => {
        input.current?.focus();
        input.current?.select();
    }, [asked]);
    useEffect(() => {
        const timer = window.setTimeout(() => run(typed), WAIT_MS);
        return () => window.clearTimeout(timer);
    }, [typed, run]);

    const close = () => {
        flushSync(() => closeSearch());
        returnFocus(opener);
    };
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.nativeEvent.isComposing) return;
        const to = e.key === 'ArrowUp' || (e.key === 'Enter' && !e.shiftKey) ? 1 : e.key === 'ArrowDown' || e.key === 'Enter' ? -1 : null;
        if (to === null) return;
        e.preventDefault();
        const started = run(typed);
        // En el celular, «Buscar» esconde el teclado para que se vean los mensajes.
        if (touch && e.key === 'Enter') e.currentTarget.blur();
        else if (!started) step(to);
    };

    const total = found?.hits.length ?? 0;
    const index = found?.index ?? 0;
    const { busy, q, until, next } = status;
    const date = until === null ? null : dateTimeFormat(workspace.locale, { day: 'numeric', month: 'long', year: 'numeric', timeZone: workspace.timezone }).format(new Date(until));
    const note =
        q === null
            ? null
            : status.error !== null
              ? `${t('inboxSearch.failed')}. ${errorMessage(status.error, t)}`
              : total === 0
                ? date === null
                    ? t('inboxSearch.none', { q })
                    : t('inboxSearch.noneUntil', { q, date })
                : date === null
                  ? null
                  : t('inboxSearch.until', { date });
    const action = status.error !== null ? { label: t('common.retry'), run: retry } : next !== null ? { label: t('inboxSearch.more'), run: more } : null;

    return (
        <div
            role="search"
            aria-label={t('inboxSearch.title')}
            className="igr:border-b igr:bg-card igr:px-3 igr:py-2 igr:md:px-4"
            onKeyDown={(e) => {
                if (e.key !== 'Escape') return;
                e.stopPropagation();
                close();
            }}
        >
            <div className="igr:flex igr:items-center igr:gap-0.5">
                <div className="igr:relative igr:min-w-0 igr:flex-1">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input
                        ref={input}
                        value={typed}
                        onChange={(e) => setTyped(e.target.value)}
                        onKeyDown={onKeyDown}
                        maxLength={SEARCH_MAX}
                        placeholder={t('inboxSearch.title')}
                        aria-label={t('inboxSearch.title')}
                        autoComplete="off"
                        enterKeyHint="search"
                        className="igr:h-8 igr:pr-20 igr:pl-8 igr:pointer-coarse:h-10"
                    />
                    <span className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:right-2.5 igr:-translate-y-1/2 igr:text-caption igr:text-muted-foreground igr:tabular-nums" aria-hidden>
                        {busy === 'term' ? (
                            <Loader2 className="igr:size-3.5 igr:animate-spin igr:motion-reduce:animate-none" />
                        ) : total > 0 ? (
                            t('inboxSearch.position', { n: index + 1, total })
                        ) : null}
                    </span>
                </div>
                <Arrow label={t('inboxSearch.older')} end={total === 0 || (index + 1 >= total && next === null)} onClick={() => step(1)}>
                    <ChevronUp aria-hidden />
                </Arrow>
                <Arrow label={t('inboxSearch.newer')} end={total === 0 || index === 0} onClick={() => step(-1)}>
                    <ChevronDown aria-hidden />
                </Arrow>
                <Button type="button" size="icon" variant="ghost" className="igr:size-8 igr:pointer-coarse:size-10" onClick={close} aria-label={t('inboxSearch.close')} title={t('inboxSearch.close')}>
                    <X aria-hidden />
                </Button>
            </div>
            <div role="status">
                {note !== null ? (
                    <p className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:text-support igr:text-muted-foreground">
                        <span className="igr:min-w-0 igr:break-words">{note}</span>
                        {action !== null ? (
                            <Button type="button" variant="link" className="igr:h-auto igr:px-0" loading={busy !== null} onClick={action.run}>
                                {action.label}
                            </Button>
                        ) : null}
                    </p>
                ) : null}
                {/* Quien no ve la pantalla oye en cuál va y qué dice, sin salir del campo. */}
                {said !== null && total > 0 ? <p className="igr:sr-only">{t('inboxSearch.said', { ...said })}</p> : null}
            </div>
        </div>
    );
}

/** Al llegar a la punta la flecha se apaga sin desactivarse: así no suelta el foco de quien va con el teclado. */
function Arrow({ label, end, onClick, children }: { label: string; end: boolean; onClick: () => void; children: ReactNode }) {
    return (
        <Button
            type="button"
            size="icon"
            variant="ghost"
            className={cn('igr:size-8 igr:pointer-coarse:size-10', end && 'igr:opacity-40 igr:hover:bg-transparent')}
            aria-disabled={end || undefined}
            onClick={end ? undefined : onClick}
            aria-label={label}
            title={label}
        >
            {children}
        </Button>
    );
}
