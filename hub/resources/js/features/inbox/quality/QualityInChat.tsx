import { MessageSquareText } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { focusOn } from '@/lib/focus';
import { formatDate } from '@/lib/format';
import { goToMessage } from '../chatBus';
import { lazyDialog } from '../lazyDialog';
import type { ConversationDetail } from '../types';
import { useChangeScore } from './api';
import { LINE_MAX } from './quality';
import { LineForm } from './ScoreItem';
import { NOTE_ID, openScore, useOpenScore } from './store';

const LazyScoreDialog = lazyDialog(() => import('./ScoreDialog').then((m) => m.ScoreDialog));

/** La calidad dentro del chat (0.88.0): el comentario que le dejaron a quien lo abre, arriba de los mensajes, y la nota cuando se pide ver. */
export function QualityInChat({ c }: { c: ConversationDetail }) {
    const score = useOpenScore((s) => s.score);
    // Mientras la ventana se cierra sigue mostrando la misma.
    const [shown, setShown] = useState(score);
    if (score !== null && score !== shown) setShown(score);
    // Al pasar a otro chat no queda abierta la de este.
    useEffect(() => () => openScore(null), [c.id]);
    return (
        <>
            {c.quality_comment ? <NoteForMe key={c.quality_comment.id} c={c} note={c.quality_comment} /> : null}
            <LazyScoreDialog
                id={shown}
                open={score !== null}
                onOpenChange={(open) => (open ? undefined : openScore(null))}
                onGo={(message) => {
                    openScore(null);
                    void goToMessage(c.id, message);
                }}
            />
        </>
    );
}

/** El comentario que espera respuesta: se lee y se contesta aquí, o se dice «Entendido» de un toque. */
function NoteForMe({ c, note }: { c: ConversationDetail; note: NonNullable<ConversationDetail['quality_comment']> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [writing, setWriting] = useState(false);
    const change = useChangeScore(workspace.id);
    const box = useRef<HTMLElement>(null);
    const answered = useRef(false);
    const answer = (text: string) => {
        answered.current = true;
        change.mutate({ row: { id: note.id, comment: note, conversation: { id: c.id } }, change: { do: 'reply', text } }, { onError: () => (answered.current = false) });
    };
    // Contestado, la tarjeta se va: quien usa el teclado sigue en el chat.
    useEffect(() => {
        const chat = box.current?.closest<HTMLElement>('[role="region"]');
        return () => {
            if (answered.current && document.activeElement === document.body) chat?.focus({ preventScroll: true });
        };
    }, []);
    return (
        <section ref={box} id={NOTE_ID} aria-label={t('inboxQuality.note.region')} className="igr:max-h-[50dvh] igr:shrink-0 igr:overflow-y-auto igr:border-b igr:bg-brand-soft igr:px-3 igr:py-2.5 igr:md:px-4">
            <div className="igr:flex igr:items-start igr:gap-2">
                <MessageSquareText className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:text-caption igr:text-muted-foreground">
                        <span className="igr:font-medium igr:text-foreground">{note.by ? t('inboxQuality.note.from', { name: note.by }) : t('inboxQuality.note.fromSomeone')}</span> · {formatDate(note.at, workspace.locale, workspace.timezone)}
                    </p>
                    <p className="igr:mt-0.5 igr:text-support igr:break-words igr:whitespace-pre-line">{note.text}</p>
                    {writing ? (
                        <LineForm
                            className="igr:mt-2 igr:bg-transparent igr:p-0"
                            label={t('inboxQuality.reply.label')}
                            hint={t('inboxQuality.note.who')}
                            max={LINE_MAX}
                            action={t('inboxQuality.reply.send')}
                            busy={change.isPending}
                            onSend={answer}
                            onClose={() => setWriting(false)}
                        />
                    ) : (
                        <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-1.5">
                            <Button size="sm" variant="outline" className="igr:text-caption" onClick={() => setWriting(true)}>
                                {t('inboxQuality.reply.open')}
                            </Button>
                            <Button size="sm" variant="ghost" className="igr:text-caption" loading={change.isPending} onClick={() => answer(t('inboxQuality.reply.ok'))}>
                                {t('inboxQuality.reply.ok')}
                            </Button>
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}

/**
 * Lo que trae la dirección al abrir el chat desde «Calidad» o desde un aviso: `?mensaje=msg_…` lleva a ese mensaje y `?nota=acs_…` abre la nota
 * o, si es el comentario que espera respuesta, lleva a él. Se atiende una vez y se quita. Va después de los mensajes, que tienen que estar.
 */
export function useLinkedQuality(c: ConversationDetail): void {
    const [params, setParams] = useSearchParams();
    const message = params.get('mensaje');
    const score = params.get('nota');
    const waiting = c.quality_comment?.id ?? null;
    useEffect(() => {
        if (message === null && score === null) return;
        if (message !== null) void goToMessage(c.id, message);
        const note = score === waiting ? document.getElementById(NOTE_ID) : null;
        if (note !== null) focusOn(note);
        else if (score?.startsWith('acs_')) openScore(score);
        setParams(
            (now) => {
                const rest = new URLSearchParams(now);
                rest.delete('mensaje');
                rest.delete('nota');
                return rest;
            },
            { replace: true },
        );
    }, [c.id, message, score, waiting, setParams]);
}
