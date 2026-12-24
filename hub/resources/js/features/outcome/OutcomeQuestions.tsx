import { CalendarPlus, Clock, MessageCircle, Phone, X } from 'lucide-react';
import { Fragment, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { hhmmToMinutes, localDate, localToUtc, minutesOfDay, minutesToHhmm } from '@/features/agenda/model';
import { errorMessage } from '@/features/contacts/errors';
import { useTellOutcome } from '@/features/leads/close/api';
import type { OutcomeTold } from '@/features/leads/close/types';
import { chatLink } from '@/features/today/logic';
import { missedInARow, questionOf, whenText, WRITE_AFTER } from './logic';
import { useOutcome, useOutcomePrefs } from './store';
import { OUTCOMES, type OutcomeAsk, type OutcomeKey, type OutcomeNext } from './types';
import { WriteTo } from './WriteTo';

const NOTE_MAX = 200;

/**
 * Dos preguntas de un toque al terminar una llamada o una tarea (0.92.0, docs/diseno/venta-en-el-chat.md §5): cómo te fue y, al contestarla, qué sigue. La
 * primera se guarda al tocarla; la segunda guarda y se cierra. Se puede cerrar sin contestar. De una llamada de WhatsApp ya se sabe si contestaron: solo
 * pregunta qué sigue.
 */
export function OutcomeQuestions({ ask, titleId, onClose, onBusy }: { ask: OutcomeAsk; titleId: string; onClose: () => void; onBusy?: (busy: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const now = useNow();
    const tell = useTellOutcome(workspace.id);
    const setOff = useOutcomePrefs((s) => s.setOff);
    const { say: read, answered } = useOutcome();
    const [outcome, setOutcome] = useState<OutcomeKey | null>(ask.outcome);
    const [note, setNote] = useState('');
    const [part, setPart] = useState<{ kind: 'when' } | { kind: 'write'; task: string } | null>(null);
    // Lo que se dijo primero termina de guardarse antes que lo que sigue: si no, podrían llegar al revés.
    const before = useRef<Promise<unknown>>(Promise.resolve());
    const missed = missedInARow(outcome, ask.misses);
    const writeFirst = missed >= WRITE_AFTER;
    const at = ask.again[outcome ?? 'answered'];
    const bookings = (workspace.modules ?? null) === null || (workspace.modules ?? []).includes('bookings');
    const when = (iso: string) => whenText(iso, workspace.locale, workspace.timezone, now, t);
    const fail = (e: unknown) => {
        toast.error(errorMessage(e, t));
    };
    const say = (body: { outcome?: OutcomeKey; next?: OutcomeNext; at?: string }): Promise<OutcomeTold> => {
        const text = note.trim();
        answered();
        const sent = before.current.then(() => tell.mutateAsync({ key: ask.key, ...(outcome !== null ? { outcome } : {}), ...(text !== '' ? { note: text } : {}), ...body }));
        before.current = sent.catch(() => undefined);
        return sent;
    };
    const pick = (next: OutcomeKey) => {
        if (next === outcome) return;
        const previous = outcome;
        setOutcome(next);
        if (previous === null) read(t('leadClose.outcome.next'));
        say({ outcome: next }).catch((e: unknown) => {
            setOutcome(previous);
            fail(e);
        });
    };
    const callAgain = (iso: string) =>
        void say({ next: 'call', at: iso }).then((r) => {
            onClose();
            const undo = () => void tell.mutateAsync({ key: ask.key, next: 'none' }).then(() => toast.success(t('leadClose.outcome.unscheduled')), fail);
            toast.undo(t('leadClose.outcome.scheduled', { when: when(r.next?.due_at ?? iso) }), t('leadClose.stages.undo'), undo);
        }, fail);
    const write = () => {
        // Sin una venta que esta persona pueda abrir no hay mensaje que proponer: se abre el chat.
        if (ask.lead === null) {
            onClose();
            void navigate(chatLink(workspace.id, ask.person.id));
            return;
        }
        void say({}).then((r) => {
            setPart({ kind: 'write', task: `task:${r.task.id}` });
            onBusy?.(true);
        }, fail);
    };
    const book = () =>
        void say({ next: 'book' }).then(() => {
            onClose();
            void navigate(`/w/${workspace.id}/agenda?nueva=${ask.person.id}`);
        }, fail);
    const nothing = () => {
        if (outcome !== null || note.trim() !== '') void say({ next: 'none' }).catch(fail);
        onClose();
    };
    const stop = () => {
        setOff(true);
        onClose();
        toast.undo(t('leadClose.outcome.stopped'), t('leadClose.stages.undo'), () => setOff(false), t('leadClose.outcome.stoppedHelp'));
    };

    const calls = (
        <Fragment key="call">
            <Button type="button" size="sm" variant="outline" disabled={tell.isPending} onClick={() => callAgain(at)}>
                <Phone aria-hidden />
                {t('leadClose.outcome.call', { when: when(at) })}
            </Button>
            <Button type="button" size="sm" variant="outline" aria-expanded={part?.kind === 'when'} onClick={() => setPart(part?.kind === 'when' ? null : { kind: 'when' })}>
                <Clock aria-hidden />
                {t('leadClose.outcome.otherTime')}
            </Button>
        </Fragment>
    );
    const writes = (
        <Button key="write" type="button" size="sm" variant={writeFirst ? 'default' : 'outline'} disabled={tell.isPending} onClick={write}>
            <MessageCircle aria-hidden />
            {t('leadClose.outcome.write')}
        </Button>
    );

    const shut = t(outcome === null || ask.known ? 'leadClose.outcome.close' : 'common.close');

    return (
        <div className="igr:space-y-3 igr:text-support">
            <div className="igr:flex igr:items-start igr:gap-2">
                <div className="igr:min-w-0 igr:flex-1">
                    <h3 id={titleId} className="igr:font-semibold igr:break-words">
                        {questionOf(ask, t)}
                    </h3>
                    {ask.title ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{ask.title}</p> : null}
                </div>
                <Button type="button" variant="ghost" size="icon" className="igr:-mt-1.5 igr:-mr-1.5" aria-label={shut} title={shut} onClick={onClose}>
                    <X />
                </Button>
            </div>
            {!ask.known ? (
                <ChipGroup label={t('leadClose.outcome.how')} scroll>
                    {OUTCOMES.map((o) => (
                        <Chip key={o} pressed={o === outcome} onClick={() => pick(o)}>
                            {t(`leadClose.outcome.keys.${o}`)}
                        </Chip>
                    ))}
                </ChipGroup>
            ) : null}
            {outcome === 'other' ? (
                <div className="igr:space-y-1">
                    <Label htmlFor={`${titleId}-note`}>{t('leadClose.outcome.note')}</Label>
                    <Input
                        id={`${titleId}-note`}
                        maxLength={NOTE_MAX}
                        value={note}
                        placeholder={t('leadClose.outcome.notePlaceholder')}
                        onChange={(e) => {
                            setNote(e.target.value);
                            onBusy?.(e.target.value.trim() !== '');
                        }}
                    />
                </div>
            ) : null}
            {part?.kind === 'write' ? (
                <WriteTo
                    task={part.task}
                    person={ask.person.id}
                    onBack={() => {
                        setPart(null);
                        onBusy?.(false);
                    }}
                    onSent={() => {
                        void say({ next: 'write' }).catch(() => undefined);
                        onClose();
                    }}
                />
            ) : outcome !== null ? (
                <div className="igr:space-y-1.5">
                    <p className="igr:font-medium">{t('leadClose.outcome.next')}</p>
                    {writeFirst ? <p className="igr:text-muted-foreground">{t('leadClose.outcome.missed', { count: missed, formatted: formatNumber(missed, workspace.locale) })}</p> : null}
                    <div role="group" aria-label={t('leadClose.outcome.next')} className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {writeFirst ? [writes, calls] : [calls, writes]}
                        {bookings ? (
                            <Button type="button" size="sm" variant="outline" disabled={tell.isPending} onClick={book}>
                                <CalendarPlus aria-hidden />
                                {t('leadClose.outcome.book')}
                            </Button>
                        ) : null}
                        <Button type="button" size="sm" variant="ghost" onClick={nothing}>
                            {t('leadClose.outcome.none')}
                        </Button>
                    </div>
                    {part?.kind === 'when' ? <OtherTime start={at} busy={tell.isPending} onPick={callAgain} /> : null}
                </div>
            ) : null}
            <button
                type="button"
                className={cn(
                    'igr:rounded igr:text-caption igr:text-muted-foreground igr:underline-offset-2 igr:hover:text-foreground igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:pointer-coarse:min-h-10',
                    // En el celular, la primera pregunta ocupa lo menos posible para no tapar la siguiente tarea.
                    outcome === null && 'igr:max-sm:hidden',
                )}
                onClick={stop}
            >
                {t('leadClose.outcome.stop')}
            </button>
        </div>
    );
}

/** Otro día u otra hora para volver a llamar. */
function OtherTime({ start, busy, onPick }: { start: string; busy: boolean; onPick: (iso: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tz = workspace.timezone;
    const now = useNow();
    const [day, setDay] = useState(() => localDate(start, tz));
    const [time, setTime] = useState(() => minutesToHhmm(minutesOfDay(start, tz)));
    const iso = day !== '' && time !== '' ? localToUtc(day, hhmmToMinutes(time), tz) : null;
    const past = iso !== null && Date.parse(iso) < now.getTime();
    return (
        <form
            className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5"
            onSubmit={(e) => {
                e.preventDefault();
                if (iso !== null && !past) onPick(iso);
            }}
        >
            <Input type="date" autoFocus className="igr:h-8 igr:w-36" aria-label={t('leadClose.outcome.date')} min={localDate(now.toISOString(), tz)} value={day} onChange={(e) => setDay(e.target.value)} />
            <Input type="time" className="igr:h-8 igr:w-28" aria-label={t('leadClose.outcome.time')} value={time} onChange={(e) => setTime(e.target.value)} />
            <Button type="submit" size="sm" disabled={busy || iso === null || past}>
                {t('leadClose.outcome.save')}
            </Button>
            {past ? <p className="igr:w-full igr:text-caption igr:text-warning">{t('leadClose.outcome.past')}</p> : null}
        </form>
    );
}
