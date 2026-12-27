import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { type ReactNode, type SyntheticEvent, useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { inboxKeys } from './api';
import { ERASE_NOTE_MAX, ERASE_REASONS, erasedKind, type EraseReason } from './erase';
import { channelWord } from './lib';
import type { ChatMessage, ConversationDetail, ErasedKind } from './types';

/** Lo que se sabe antes de borrarlo (`EraseClientFile::preview`). */
interface ErasePreview {
    what: ErasedKind;
    /** `hold`: es el comprobante de un pago por revisar; `check`: hay que decir que ese pago ya se revisó. */
    state: 'free' | 'check' | 'hold';
    state_text: string | null;
    /** Lo que el cliente escribió junto al archivo y si conviene borrarlo también. */
    text: string | null;
    text_too: boolean;
}

/** «Laura borró una foto: documento de identidad», en el lugar donde estaba. */
export function ErasedLine({ m }: { m: ChatMessage }) {
    const { t } = useTranslation();
    const e = m.erased;
    if (!e) return null;
    const why = e.note ?? t(`inboxFile.inLine.${e.reason}`, { defaultValue: t('inboxFile.inLine.other') });
    return (
        <p className="igr-bubble-meta igr:text-caption igr:break-words igr:italic">
            {t(`inboxFile.line.${e.what}`, { name: e.by ?? t('inboxFile.someone') })}: {why}
        </p>
    );
}

/** `ask(m)` abre «Borrar esta foto» sobre ese mensaje; el diálogo se pinta con `dialog`. */
export function useEraseFile(c: ConversationDetail): { ask: (m: ChatMessage) => void; dialog: ReactNode } {
    const [on, setOn] = useState<ChatMessage | null>(null);
    const [open, setOpen] = useState(false);
    const ask = useCallback((m: ChatMessage) => {
        setOn(m);
        setOpen(true);
    }, []);
    return {
        ask,
        dialog: (
            <Dialog open={open} onOpenChange={setOpen}>
                {/* Son dos toques: al cerrar no hay nada que perder. */}
                <DialogContent dirty={false}>{on !== null ? <EraseForm key={on.id} c={c} m={on} onClose={() => setOpen(false)} /> : null}</DialogContent>
            </Dialog>
        ),
    };
}

function EraseForm({ c, m, onClose }: { c: ConversationDetail; m: ChatMessage; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const manages = useCan('manageInbox');
    const qc = useQueryClient();
    const path = `${wsPath(workspace.id)}/inbox/conversations/${c.id}/messages/${m.id}/erase`;
    const chat = inboxKeys.detail(workspace.id, c.id);
    const ask = useQuery({
        queryKey: ['ws', workspace.id, 'inbox', 'erase', m.id],
        queryFn: ({ signal }) => api.get<{ data: ErasePreview }>(path, signal),
        select: (r) => r.data,
        // Un pago se pudo resolver hace un minuto: se pregunta cada vez que se abre.
        staleTime: 0,
        gcTime: 0,
        retry: false,
    });
    const [reason, setReason] = useState<EraseReason | null>(null);
    const [note, setNote] = useState('');
    const [text, setText] = useState<boolean | null>(null);
    const [reviewed, setReviewed] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const info = ask.data;
    const what = info?.what ?? erasedKind(m.type);
    const textToo = text ?? info?.text_too ?? false;
    const erase = useMutation({
        mutationFn: () => api.post<{ data: ChatMessage }>(path, { reason, note: reason === 'other' && note.trim() !== '' ? note.trim() : null, text: info?.text != null && textToo, reviewed }),
        onSuccess: async ({ data }) => {
            qc.setQueryData<ConversationDetail>(chat, (now) => (now ? { ...now, messages: now.messages.map((x) => (x.id === data.id ? data : x)) } : now));
            void qc.invalidateQueries({ queryKey: inboxKeys.lists(workspace.id) });
            // Lo que la IA recordaba de la persona y sus campos también cambiaron.
            void qc.invalidateQueries({ queryKey: inboxKeys.panel(workspace.id, c.id) });
            // Con el chat llega quién lo borró, también para lo que está más arriba (`withoutErased`).
            await qc.invalidateQueries({ queryKey: chat });
            toast.success(t(`inboxFile.done.${what}`));
            onClose();
        },
        onError: (error) => {
            setProblem(errorMessage(error, t));
            // El pago cambió de estado o alguien lo borró mientras se elegía el motivo.
            if (isApiError(error) && error.status === 409) {
                void ask.refetch();
                void qc.invalidateQueries({ queryKey: chat });
            }
        },
    });
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (reason === null) return setProblem(t('inboxFile.pick'));
        if (info?.state === 'check' && !reviewed) return setProblem(t('inboxFile.reviewFirst'));
        setProblem(null);
        erase.mutate();
    };
    const failed = ask.error !== null && info === undefined;
    const held = info?.state === 'hold';
    const where = channelWord(t, c.channel);
    return (
        <form onSubmit={submit} noValidate>
            <DialogHeader>
                <DialogTitle>{t(`inboxFile.title.${what}`)}</DialogTitle>
                <DialogDescription>{t('inboxFile.help')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                {failed ? (
                    <Callout tone="warning">{errorMessage(ask.error, t)}</Callout>
                ) : info === undefined ? (
                    <div className="igr:space-y-2" role="status" aria-label={t('common.loading')}>
                        <Skeleton className="igr:h-11 igr:w-full" />
                        <Skeleton className="igr:h-11 igr:w-full" />
                        <Skeleton className="igr:h-11 igr:w-2/3" />
                    </div>
                ) : held ? (
                    <Callout tone="warning" title={t('inboxFile.holdTitle')}>
                        {info.state_text}
                    </Callout>
                ) : (
                    <>
                        <fieldset>
                            <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('inboxFile.why')}</legend>
                            <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                {ERASE_REASONS.map((r) => (
                                    <ChoiceCard
                                        key={r}
                                        name="reason"
                                        size="sm"
                                        value={r}
                                        checked={reason === r}
                                        onChange={() => {
                                            setReason(r);
                                            setProblem(null);
                                        }}
                                        title={t(`inboxFile.reasons.${r}`)}
                                    />
                                ))}
                            </div>
                        </fieldset>
                        {reason === 'other' ? (
                            <Field label={t('inboxFile.note')} hint={t('inboxFile.noteHelp')} optional>
                                {(p) => <Input {...p} value={note} maxLength={ERASE_NOTE_MAX} onChange={(e) => setNote(e.target.value)} />}
                            </Field>
                        ) : null}
                        {info.text !== null ? (
                            <label className="igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:text-support">
                                <Checkbox className="igr:mt-0.5" checked={textToo} onChange={(e) => setText(e.target.checked)} />
                                <span className="igr:min-w-0">
                                    <span className="igr:block igr:font-medium">{t('inboxFile.text')}</span>
                                    <span className="igr:line-clamp-3 igr:break-words igr:text-muted-foreground">«{info.text}»</span>
                                </span>
                            </label>
                        ) : null}
                        {info.state === 'check' ? (
                            <Callout tone="warning">
                                <p>{info.state_text}</p>
                                <label className="igr:mt-2 igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:font-medium igr:text-foreground">
                                    <Checkbox
                                        className="igr:mt-0.5"
                                        checked={reviewed}
                                        onChange={(e) => {
                                            setReviewed(e.target.checked);
                                            setProblem(null);
                                        }}
                                    />
                                    {t('inboxFile.reviewed')}
                                </label>
                            </Callout>
                        ) : null}
                        <div className="igr:space-y-1 igr:text-support igr:text-muted-foreground">
                            <p>{t('inboxFile.stays', { name: c.contact?.name ?? t('inbox.unknownContact'), where })}</p>
                            {manages ? null : <p>{t('inboxFile.tells')}</p>}
                        </div>
                    </>
                )}
                {problem !== null ? (
                    <p role="alert" className="igr:text-support igr:text-destructive">
                        {problem}
                    </p>
                ) : null}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t(failed || held ? 'common.close' : 'common.cancel')}
                </Button>
                {failed || held ? null : (
                    <Button type="submit" variant="destructive" loading={erase.isPending} disabled={info === undefined}>
                        {t(`inboxFile.submit.${what}`)}
                    </Button>
                )}
            </DialogFooter>
        </form>
    );
}
