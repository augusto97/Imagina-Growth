import { UserRound } from 'lucide-react';
import { useQueryClient } from '@tanstack/react-query';
import { type FormEvent, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { SkeletonText } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { Look } from '../bulk/BulkReply';
import { endedWell, endText, refusalOf, sendKeys, useLastSend } from '../bulk/sends';
import { LoadFailed } from '../LoadFailed';
import { insertVariable } from '../quickReplies';
import { ANSWER_MAX, type Incident, useAnswerAll, useAnswerPreview } from './api';

/**
 * «Responderles a todos» los que escriben por lo mismo (0.93.0, docs/diseno/reglas-y-ritmo.md §4): primero qué decirles, con un comienzo escrito si
 * algo falla; después a quién le llega, a quién no y cómo le queda al primero. Sale por la misma fila y con las mismas reglas de una respuesta
 * rápida a varios chats (0.88.0): el avance y «Parar» quedan al pie de la lista.
 */
export function AnswerAllDialog({ open, incident, onClose }: { open: boolean; incident: Incident; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={(next) => (next ? undefined : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('inboxIncidents.dialog.title')}</DialogTitle>
                    <DialogDescription>{incident.title}</DialogDescription>
                </DialogHeader>
                <Steps incident={incident} onClose={onClose} />
            </DialogContent>
        </Dialog>
    );
}

function Steps({ incident, onClose }: { incident: Incident; onClose: () => void }) {
    const [text, setText] = useState(incident.say.people);
    // Lo que se está mirando antes de enviar; null mientras se escribe.
    const [ready, setReady] = useState<string | null>(null);
    return ready === null ? (
        <Write text={text} onText={setText} onNext={() => setReady(text.trim())} onClose={onClose} />
    ) : (
        <Send incident={incident} text={ready} onBack={() => setReady(null)} onClose={onClose} />
    );
}

function Write({ text, onText, onNext, onClose }: { text: string; onText: (text: string) => void; onNext: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const box = useRef<HTMLTextAreaElement>(null);
    const addName = () => {
        const next = insertVariable(text, 'contacto.nombre', box.current?.selectionStart ?? null, box.current?.selectionEnd ?? null);
        onText(next.text);
        window.requestAnimationFrame(() => {
            box.current?.focus();
            box.current?.setSelectionRange(next.caret, next.caret);
        });
    };
    return (
        <form
            onSubmit={(e: FormEvent) => {
                e.preventDefault();
                if (text.trim() !== '') onNext();
            }}
        >
            <Field label={t('inboxIncidents.dialog.text')} hint={t('inboxIncidents.dialog.hint')}>
                {(field) => <Textarea {...field} ref={box} rows={5} autoFocus maxLength={ANSWER_MAX} value={text} onChange={(e) => onText(e.target.value)} />}
            </Field>
            <Button type="button" size="sm" variant="outline" className="igr:mt-2" onClick={addName}>
                <UserRound aria-hidden />
                {t('inboxIncidents.dialog.name')}
            </Button>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" disabled={text.trim() === ''}>
                    {t('inboxIncidents.dialog.next')}
                </Button>
            </DialogFooter>
        </form>
    );
}

function Send({ incident, text, onBack, onClose }: { incident: Incident; text: string; onBack: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const look = useAnswerPreview(workspace.id, incident.id, text);
    const start = useAnswerAll(workspace.id);
    const last = useLastSend(workspace.id);
    const [problem, setProblem] = useState<string | null>(null);
    const p = look.data;
    const running = last && last.finished_at === null ? last : null;

    const send = (version: string) => {
        setProblem(null);
        void start.mutateAsync({ incident: incident.id, text, version }).then(
            ({ send: started }) => {
                if (started.finished_at !== null && endedWell(started)) toast.success(endText(started, t).title);
                onClose();
            },
            (e: unknown) => {
                setProblem(errorMessage(e, t));
                const why = refusalOf(e);
                if (why === 'busy') void qc.invalidateQueries({ queryKey: sendKeys.last(workspace.id) });
                else if (why !== null) void look.refetch(); // ya no hay a quién escribirle: se vuelve a mirar
            },
        );
    };

    const reach =
        p === undefined
            ? undefined
            : p.to === 0
              ? t('inboxIncidents.dialog.reachNone')
              : p.to === p.total
                ? t('inboxIncidents.dialog.reachAll', { count: p.to })
                : t('inboxIncidents.dialog.reachSome', { to: p.to, total: p.total });

    return (
        <>
            <div className="igr:space-y-4 igr:text-support">
                {problem !== null ? <Callout tone="danger">{problem}</Callout> : null}
                {blockedByError(look) ? (
                    <LoadFailed text={errorMessage(look.error, t)} onRetry={() => void look.refetch()} />
                ) : p === undefined ? (
                    <div role="status">
                        <p className="igr:mb-3 igr:text-muted-foreground">{t('inboxBulk.use.looking')}</p>
                        <SkeletonText lines={4} />
                    </div>
                ) : (
                    <Look preview={p} reply={{ body: text }} reach={reach} promo={false} />
                )}
                {running ? <Callout tone="warning">{t('inboxBulk.use.busy', { title: running.title })}</Callout> : null}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onBack} disabled={start.isPending}>
                    {t('common.back')}
                </Button>
                {p !== undefined && p.to > 0 ? (
                    <Button type="button" disabled={look.isFetching || running !== null} loading={start.isPending} onClick={() => send(p.version)}>
                        {t('inboxBulk.use.send', { count: p.to })}
                    </Button>
                ) : null}
            </DialogFooter>
        </>
    );
}
