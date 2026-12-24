import { Check, Clock } from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import type { AiFix } from '@/features/agent/reply';
import { cn } from '@/lib/cn';
import { LazyReplyDialog } from './LazyReplyDialog';
import type { ChatMessage } from './types';

/*
 * «En qué se basó» y «Corregir» en cada respuesta de la IA, sin salir del chat (0.87.0, inteligencia.md §6.25). La ventana es
 * `features/agent/ReplyDialog`; aquí va cómo se abre desde el chat y cómo se ve en la burbuja.
 */

export type AiReplyStart = 'basis' | 'fix';

const PARAM = 'correccion';

/** Cómo está esa respuesta ahora: lo que se acaba de hacer en la ventana vale hasta que el hub diga algo distinto. */
export function aiFixNow(m: ChatMessage, done: Readonly<Record<string, { fix: AiFix; was: AiFix }>>): AiFix {
    const saved = m.ai_fix ?? null;
    const mine = m.ai_turn ? done[m.ai_turn] : undefined;
    return mine && mine.was === saved ? mine.fix : saved;
}

/**
 * La ventana de un chat: `show` la abre para una respuesta y `fixOf` dice si ya está corregida. Desde un aviso se abre sola
 * (`?correccion=agt_…`, `TellCorrectionResult` del hub).
 */
export function useAiReply(messages: ChatMessage[], customer: string): { show: (turn: string, start: AiReplyStart) => void; fixOf: (m: ChatMessage) => AiFix; dialog: ReactNode } {
    const [at, setAt] = useState<{ turn: string; start: AiReplyStart; fix: AiFix; n: number } | null>(null);
    const [open, setOpen] = useState(false);
    const [done, setDone] = useState<Readonly<Record<string, { fix: AiFix; was: AiFix }>>>({});
    const latest = useRef({ messages, done });
    useEffect(() => {
        latest.current = { messages, done };
    });

    const openAt = useCallback((turn: string, start: AiReplyStart, fix: AiFix) => {
        setAt((now) => ({ turn, start, fix, n: (now?.n ?? 0) + 1 }));
        setOpen(true);
    }, []);
    const show = useCallback(
        (turn: string, start: AiReplyStart) => {
            const m = latest.current.messages.find((x) => x.ai_turn === turn);
            openAt(turn, start, m ? aiFixNow(m, latest.current.done) : null);
        },
        [openAt],
    );
    const onFix = useCallback((turn: string, fix: AiFix) => {
        const was = latest.current.messages.find((x) => x.ai_turn === turn)?.ai_fix ?? null;
        setDone((now) => ({ ...now, [turn]: { fix, was } }));
        setAt((now) => (now?.turn === turn ? { ...now, fix } : now));
    }, []);

    const [params, setParams] = useSearchParams();
    const asked = params.get(PARAM);
    const [opened, setOpened] = useState<string | null>(null);
    if (asked !== opened) {
        setOpened(asked);
        if (asked !== null) openAt(asked, 'fix', 'applied');
    }
    useEffect(() => {
        if (asked === null) return;
        setParams(
            (now) => {
                const rest = new URLSearchParams(now);
                rest.delete(PARAM);
                return rest;
            },
            { replace: true },
        );
    }, [asked, setParams]);

    return {
        show,
        fixOf: (m) => aiFixNow(m, done),
        dialog: at ? <LazyReplyDialog key={at.n} open={open} onOpenChange={setOpen} turn={at.turn} start={at.start} fix={at.fix} customer={customer} onFix={onFix} /> : null,
    };
}

const LINK =
    'igr:relative igr:inline-flex igr:items-center igr:gap-1 igr:rounded-sm igr:text-caption igr:font-medium igr:underline-offset-2 igr:outline-none igr:after:absolute igr:after:-inset-x-1.5 igr:after:-inset-y-3 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:[&_svg]:size-3';

/** Al pie de una respuesta de la IA: en qué se basó y corregirla o, si ya se corrigió, cómo quedó. */
export function AiReplyLinks({ fix, onShow }: { fix: AiFix; onShow: (start: AiReplyStart) => void }) {
    const { t } = useTranslation();
    return (
        <span className="igr:mr-auto igr:flex igr:flex-wrap igr:items-center igr:gap-x-4">
            <button type="button" className={cn(LINK, 'igr:text-ai')} onClick={() => onShow('basis')}>
                {t('agentReply.open.basis')}
            </button>
            <button type="button" className={cn(LINK, fix === 'applied' ? 'igr:text-success' : fix === 'sent' ? 'igr:text-muted-foreground' : 'igr:text-ai')} onClick={() => onShow('fix')}>
                {fix === 'applied' ? <Check aria-hidden /> : fix === 'sent' ? <Clock aria-hidden /> : null}
                {t(fix === 'applied' ? 'agentReply.open.fixed' : fix === 'sent' ? 'agentReply.open.sent' : 'agentReply.open.fix')}
            </button>
        </span>
    );
}
