import { Check, CheckCircle2, CircleSlash } from 'lucide-react';
import { type MouseEvent, useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { useInboxSettings } from '../api';
import { useOutcomeProposal } from './api';
import { type ClosingChat, useCloseChat, useClosing, useStopAsking } from './closing';
import { OutcomeDot } from './OutcomeDot';
import type { Outcome } from './types';

/** El segundo golpe de un doble toque sobre «Cerrar» cae en la hoja que apenas sube: ese no elige nada. */
const TAP_GUARD_MS = 350;

/**
 * «¿Cómo terminó?» en una hoja de abajo, al alcance del pulgar (0.88.0): dos toques, «Cerrar» y el resultado. Va una sola vez en la
 * bandeja y sirve al botón del editor, a «Más» y al gesto de deslizar una fila; también corrige uno que ya está cerrado.
 */
export function CloseSheet({ me }: { me: string | null | undefined }) {
    const asked = useClosing((s) => (s.asked?.place === 'sheet' ? s.asked.chat : null));
    const done = useClosing((s) => s.done);
    return (
        <Sheet open={asked !== null} onOpenChange={(open) => (open ? undefined : done())}>
            <SheetContent side="bottom" className="igr:mx-auto igr:max-w-lg" onOpenAutoFocus={focusItself}>
                {asked ? <Question key={asked.id} chat={asked} me={me} onLeave={done} /> : null}
            </SheetContent>
        </Sheet>
    );
}

/** Con el foco en el primero, «Vendido» parecería ya elegido. */
function focusItself(e: Event) {
    e.preventDefault();
    if (e.currentTarget instanceof HTMLElement) e.currentTarget.focus({ preventScroll: true });
}

function Question({ chat, me, onLeave }: { chat: ClosingChat; me: string | null | undefined; onLeave: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageInbox');
    const query = useInboxSettings(workspace.id);
    const settings = query.data?.close;
    const { close, correct } = useCloseChat(me);
    const stop = useStopAsking(me);
    const closed = chat.status === 'closed';
    const current = closed ? (chat.outcome ?? null) : null;
    const required = settings?.mode === 'required';
    const { proposed, why, phase } = useOutcomeProposal(workspace.id, chat.id, current === null);
    const opened = useRef(0);
    useEffect(() => {
        opened.current = performance.now();
    }, []);

    const list = settings ? (current && !settings.outcomes.some((o) => o.key === current.key) ? [...settings.outcomes, current] : settings.outcomes) : [];
    const pick = (outcome: Outcome | null) => {
        onLeave();
        if (closed) correct(chat, outcome);
        else close(chat, outcome);
    };
    /** Solo con el dedo: el mouse y el teclado no hacen doble toque sin querer sobre algo que acaba de aparecer. */
    const guarded = (act: () => void) => (e: MouseEvent) => {
        if ((e.nativeEvent as PointerEvent).pointerType === 'touch' && performance.now() - opened.current < TAP_GUARD_MS) return;
        act();
    };
    const help = phase === 'ai' ? t('closeChat.reading') : proposed && why ? t(`closeChat.why.${why}`) : closed ? '' : t('closeChat.pick');

    return (
        <>
            <SheetHeader className="igr:border-b-0 igr:pb-2">
                <SheetTitle>{chat.contact?.name ? t('closeChat.titleOf', { name: chat.contact.name }) : t('closeChat.title')}</SheetTitle>
                {/* Siempre ocupa su renglón: los botones no se mueven debajo del dedo si la propuesta llega después. */}
                <SheetDescription aria-live="polite" className={cn('igr:min-h-5', current && 'igr:sr-only')}>
                    {help}
                </SheetDescription>
            </SheetHeader>
            <SheetBody className="igr:pt-1">
                {settings ? (
                    <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                        {list.map((o) => {
                            const chosen = o.key === (current?.key ?? proposed);
                            return (
                                <Button
                                    key={o.key}
                                    variant="outline"
                                    onClick={guarded(() => pick(o))}
                                    aria-pressed={closed ? o.key === current?.key : undefined}
                                    className={cn('igr:h-12 igr:justify-start igr:gap-2.5 igr:px-3 igr:text-body', chosen && 'igr:border-primary igr:bg-brand-soft/40')}
                                >
                                    <OutcomeDot color={o.color} className="igr:size-2.5" />
                                    <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-left">{o.name}</span>
                                    {closed && chosen ? <Check className="igr:text-primary" aria-hidden /> : null}
                                    {!closed && chosen ? <span className="igr:sr-only">{t('closeChat.proposed')}</span> : null}
                                </Button>
                            );
                        })}
                        {required ? null : (
                            <Button
                                variant="ghost"
                                onClick={guarded(() => pick(null))}
                                aria-pressed={closed ? current === null : undefined}
                                className="igr:col-span-2 igr:h-12 igr:justify-start igr:gap-2.5 igr:px-3 igr:text-body igr:text-muted-foreground"
                            >
                                <CheckCircle2 aria-hidden />
                                {t(closed ? 'closeChat.noResult' : 'closeChat.none')}
                            </Button>
                        )}
                        {canManage && !closed && settings.mode === 'ask' ? (
                            <Button
                                variant="ghost"
                                onClick={guarded(() => {
                                    onLeave();
                                    stop(chat);
                                })}
                                className="igr:col-span-2 igr:h-10 igr:justify-start igr:gap-2.5 igr:px-3 igr:font-normal igr:text-muted-foreground"
                            >
                                <CircleSlash aria-hidden />
                                {t('closeChat.stopAsking')}
                            </Button>
                        ) : null}
                    </div>
                ) : blockedByError(query) ? (
                    <ErrorState error={query.error} onRetry={() => void query.refetch()} />
                ) : (
                    <div className="igr:grid igr:grid-cols-2 igr:gap-2" aria-busy>
                        {[0, 1, 2, 3, 4, 5].map((i) => (
                            <Skeleton key={i} className="igr:h-12 igr:rounded-lg" />
                        ))}
                    </div>
                )}
            </SheetBody>
        </>
    );
}
