import type { LucideIcon } from 'lucide-react';
import type { MouseEvent, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { shortName } from './chatActions';
import { questionsOf, waitText, wantAnswer } from './teamQuestion';
import type { AiQuestion, ConversationDetail } from './types';

/* Lo común de las tarjetas con las que la IA espera al equipo: la que pregunta (0.87.0) y la que pide permiso (0.90.0). */

/** Tocar un botón de la tarjeta no le quita el cursor a lo que se escribe: en el celular se cerraría el teclado y los botones se moverían. */
export const keepFocus = (e: MouseEvent) => e.preventDefault();

/** Con el dedo, 40 px. */
export const ACTION = 'igr:pointer-coarse:h-10';

/** El nombre corto de quien espera la respuesta; null si no se sabe. */
export const nameOf = (c: ConversationDetail) => shortName(c.contact?.name);

/**
 * Dónde queda el cursor cuando la tarjeta se va porque ya se resolvió: en la siguiente si espera otra o, si no, en su chat en la lista, como
 * con Escape. Quien ya se fue a otra parte sigue ahí. Se llama antes de enviar: después la tarjeta ya no está.
 */
export function nextToAnswer(node: Element | null | undefined, chat: string, question: string): (now: ConversationDetail) => void {
    const card = node?.closest('section') ?? null;
    const inside = card?.contains(document.activeElement) ?? false;
    return (now) => {
        if (!inside || (document.activeElement !== document.body && !card?.contains(document.activeElement))) return;
        if (questionsOf(now).asks.length > 0) wantAnswer(chat, question);
        else document.getElementById(`chat-row-${chat}`)?.focus({ preventScroll: true });
    };
}

/**
 * El recuadro. Si no cabe, se desplaza lo que se lee; lo que se toca (`foot`: el campo y sus botones) queda siempre a la vista, también en
 * los celulares donde el teclado le quita alto a la página (390 × 508, 360 × 420).
 */
export function QuestionFrame({ children, foot }: { children: ReactNode; foot?: ReactNode }) {
    return (
        <div className="igr:flex igr:max-h-[max(60dvh,min(calc(100dvh_-_9rem),22rem))] igr:flex-col igr:rounded-xl igr:border igr:border-warning-line igr:bg-warning-soft">
            <div className={cn('igr:min-h-0 igr:overflow-y-auto igr:overscroll-contain igr:px-3 igr:pt-3', foot ? 'igr:pb-1' : 'igr:pb-3')}>{children}</div>
            {foot ? <div className="igr:shrink-0 igr:px-3 igr:pt-1 igr:pb-3">{foot}</div> : null}
        </div>
    );
}

/** Qué quiere la IA, hasta cuándo espera y cuántas más hay. */
export function QuestionHead({ q, total, icon: Icon, title }: { q: AiQuestion; total: number; icon: LucideIcon; title: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const until = waitText(q.due_at, workspace.locale, workspace.timezone, useNow(), t);
    return (
        <p className="igr:flex igr:items-center igr:gap-x-1.5 igr:text-caption igr:font-medium igr:text-foreground">
            <Icon className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:shrink-0">{title}</span>
            {until !== '' ? (
                <>
                    <span aria-hidden>·</span>
                    <span className="igr:min-w-0 igr:tabular-nums">{until}</span>
                </>
            ) : null}
            {total > 1 ? <span className="igr:ml-auto igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">{t('inbox.question.position', { n: 1, total })}</span> : null}
        </p>
    );
}
