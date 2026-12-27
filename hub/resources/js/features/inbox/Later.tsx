import { Bell, Clock, Pencil, Send, X } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { TOUCH_LINE } from '@/components/ui/touch';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import type { AfterSend } from './bulk/afterSend';
import { DoesLater } from './bulk/AfterSendLine';
import { doesText } from './bulk/steps';
import {
    customRange,
    editBody,
    hasLater,
    laterRows,
    type LaterPresetKey,
    type LaterRefusal,
    type LaterReminder,
    type LaterScheduled,
    type LaterWhen,
    offeredPresets,
    REMINDER_NOTE_MAX,
    refusalOf,
    reminderBody,
    scheduleBody,
    scheduledWhat,
    useLater,
    useLaterActions,
    whenBody,
} from './later';
import { mailPlan } from './mail/mailDraft';
import { MailExtras } from './mail/MailParts';
import { personName } from './mail/mailText';
import { isGuest } from './mentions/guest';
import { useNamesInMessage } from './mentions/useNamesInMessage';
import { SendsIn, SendsInStatus } from './SendsIn';
import { sendPlan } from './textParts';
import type { ConversationDetail, InboxUpload, MailAddress } from './types';

/**
 * «Recuérdame» y «Enviar más tarde» (0.32.0, C7). `LaterBar` va sobre el editor con lo programado en el chat (de todos)
 * y los recordatorios propios, con «Enviar ahora», «Editar» (0.78.0) y «Cancelar»; `LaterDialog` elige la hora (sugeridas o una propia, en la
 * hora del negocio). Si a esa hora la ventana de 24 h de WhatsApp ya estará cerrada, el hub lo rechaza y se ofrece una
 * plantilla (`onOfferTemplate`, con la misma hora).
 */
export function LaterBar({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const later = useLater(workspace.id, c.id);
    const actions = useLaterActions(workspace.id, c.id);
    const [all, setAll] = useState(false);
    const [editing, setEditing] = useState<LaterScheduled | null>(null);
    const [dropping, setDropping] = useState<LaterScheduled | null>(null);
    const data = later.data;
    if (!data || !hasLater(data)) return null;
    const when = (iso: string) => formatDateTime(iso, workspace.locale, workspace.timezone);
    const fail = (e: unknown) => toast.error(refusalOf(e)?.message ?? errorMessage(e, t));
    // Un recordatorio es corto y solo de quien lo puso: se quita de una vez y se puede volver a poner (0.84.0).
    const forget = (r: LaterReminder) =>
        actions.forget.mutate(r.id, {
            onSuccess: () =>
                toast.undo(t('inbox.later.removed'), t('common.undo'), () => actions.remind.mutate(reminderBody({ at: r.local }, r.cancel_on_reply, r.note ?? ''), { onError: fail })),
            onError: fail,
        });

    return (
        <div role="group" className="igr:space-y-0.5 igr:border-t igr:bg-muted/30 igr:px-3 igr:py-1 igr:md:px-4" aria-label={t('inbox.later.barLabel')}>
            {/* Hasta dos filas a la vista (0.59.0): con más, «Ver N más» las despliega y el chat no pierde alto. */}
            {[
                ...data.scheduled.map((s) => {
                    const what = scheduledWhat(s);
                    return (
                        <div key={s.id} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <Clock className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span className="igr:min-w-0 igr:flex-1 igr:truncate">
                                <span className="igr:font-medium">{t(s.status === 'sending' ? 'inbox.later.sending' : 'inbox.later.scheduledAt', { when: when(s.at) })}</span>
                                <span className="igr:text-muted-foreground"> · {t(what.key, what.values)}</span>
                                <MailExtras inline files={s.more_files} cc={s.cc} />
                                {s.waiting ? <span className="igr:text-muted-foreground"> · {s.waiting}</span> : null}
                                {s.cancel_on_reply ? <span className="igr:text-muted-foreground"> · {t('inbox.later.onReplyBadgeSend')}</span> : null}
                                {!s.mine && s.by.name ? <span className="igr:text-muted-foreground"> · {t('inbox.later.by', { name: s.by.name })}</span> : null}
                                {s.does && s.does.length > 0 ? <span className="igr:text-muted-foreground"> · {t('inboxBulk.after.later', { does: s.does.join(' · ') })}</span> : null}
                            </span>
                            {s.status === 'scheduled' && (s.mine || !isGuest(c)) ? (
                                <>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        className="igr:h-7 igr:shrink-0 igr:px-2 igr:pointer-coarse:h-10"
                                        title={t('inbox.later.sendNow')}
                                        disabled={actions.sendNow.isPending}
                                        onClick={() =>
                                            actions.sendNow.mutate(s.id, {
                                                onSuccess: (r) => (r.message ? toast.info(r.message) : toast.success(t('inbox.later.sentNow'))),
                                                onError: fail,
                                            })
                                        }
                                    >
                                        <Send aria-hidden />
                                        <span className="igr:@max-xl:sr-only">{t('inbox.later.sendNow')}</span>
                                    </Button>
                                    <Button size="icon" variant="ghost" className="igr:size-7 igr:pointer-coarse:size-10" aria-label={t('inbox.later.edit')} title={t('inbox.later.edit')} onClick={() => setEditing(s)}>
                                        <Pencil aria-hidden />
                                    </Button>
                                    <Button
                                        size="icon"
                                        variant="ghost"
                                        className="igr:size-7 igr:pointer-coarse:size-10"
                                        aria-label={t('inbox.later.cancel')}
                                        title={t('inbox.later.cancel')}
                                        onClick={() => setDropping(s)}
                                    >
                                        <X aria-hidden />
                                    </Button>
                                </>
                            ) : null}
                        </div>
                    );
                }),
                ...data.reminders.map((r) => (
                    <div key={r.id} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                        <Bell className="igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        <span className="igr:min-w-0 igr:flex-1 igr:truncate">
                            <span className="igr:font-medium">{t('inbox.later.remindAt', { when: when(r.at) })}</span>
                            {r.note ? <span className="igr:text-muted-foreground"> · {r.note}</span> : null}
                            {r.cancel_on_reply ? <span className="igr:text-muted-foreground"> · {t('inbox.later.onReplyBadge')}</span> : null}
                        </span>
                        <Button
                            size="icon"
                            variant="ghost"
                            className="igr:size-7 igr:pointer-coarse:size-10"
                            aria-label={t('inbox.later.remove')}
                            title={t('inbox.later.remove')}
                            disabled={actions.forget.isPending}
                            onClick={() => forget(r)}
                        >
                            <X aria-hidden />
                        </Button>
                    </div>
                )),
            ].filter((_, i, rows) => all || rows.length <= LATER_ROWS || i < LATER_ROWS - 1)}
            {!all && laterRows(data) > LATER_ROWS ? (
                <button type="button" className="igr:h-7 igr:rounded-sm igr:text-caption igr:font-medium igr:text-primary igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:h-10" onClick={() => setAll(true)}>
                    {t('inbox.later.more', { count: laterRows(data) - (LATER_ROWS - 1) })}
                </button>
            ) : null}
            {editing ? <LaterDialog c={c} mode="edit" editing={editing} onClose={() => setEditing(null)} /> : null}
            {/* Lo que decía no vuelve: cancelarlo pregunta (0.84.0). «Cancelar» a secas aquí diría dos cosas. */}
            <ConfirmDialog
                open={dropping !== null}
                onOpenChange={(next) => (next ? undefined : setDropping(null))}
                title={t('inbox.later.cancelTitle')}
                description={dropping ? t('inbox.later.cancelHelp', { when: when(dropping.at) }) : undefined}
                confirmLabel={t('inbox.later.cancelConfirm')}
                cancelLabel={t('inbox.later.cancelKeep')}
                tone="danger"
                loading={actions.cancel.isPending}
                onConfirm={() => {
                    if (!dropping) return;
                    actions.cancel.mutate(dropping.id, {
                        onSuccess: () => {
                            setDropping(null);
                            toast.success(t('inbox.later.cancelled'));
                        },
                        onError: (e) => {
                            setDropping(null);
                            fail(e);
                        },
                    });
                }}
            >
                {dropping ? <p className="igr:line-clamp-4 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-support igr:break-words">{t(scheduledWhat(dropping).key, scheduledWhat(dropping).values)}</p> : null}
            </ConfirmDialog>
        </div>
    );
}

/** Filas que la barra muestra sin desplegar. */
const LATER_ROWS = 2;

export type LaterMode = 'remind' | 'schedule' | 'edit';

/**
 * Elegir la hora y programar. Solo se monta abierto. En `schedule` manda lo del editor (`draft`); `onScheduled` lo
 * vacía. En `edit` (0.78.0) se cambia uno ya programado (`editing`): su texto y su hora. `onOfferTemplate` abre las plantillas para la misma hora cuando la ventana estará cerrada.
 */
export function LaterDialog({
    c,
    mode,
    draft,
    editing,
    onClose,
    onScheduled,
    onOfferTemplate,
}: {
    c: ConversationDetail;
    mode: LaterMode;
    draft?: { text: string; uploadId: string | null; fileName: string | null; fileKind: InboxUpload['kind'] | null; keepAi: boolean; after?: AfterSend | null; more?: string[]; cc?: MailAddress[] };
    editing?: LaterScheduled;
    onClose: () => void;
    onScheduled?: () => void;
    onOfferTemplate?: (when: LaterWhen) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const later = useLater(workspace.id, c.id);
    const actions = useLaterActions(workspace.id, c.id);
    const phone = useMedia(PHONE_QUERY);
    const [choice, setChoice] = useState<LaterPresetKey | 'custom'>(editing ? 'custom' : 'in_1h');
    const [custom, setCustom] = useState(editing?.local ?? '');
    const [text, setText] = useState(editing?.text ?? '');
    // Un recordatorio se quita de entrada si el cliente escribe; un mensaje programado, solo si se pide (0.84.0).
    const [cancelOnReply, setCancelOnReply] = useState(mode === 'remind' || (editing?.cancel_on_reply ?? false));
    const [note, setNote] = useState('');
    const [refusal, setRefusal] = useState<LaterRefusal | null>(null);
    const data = later.data;
    const timeZone = data?.timezone ?? workspace.timezone;
    const range = customRange(new Date(), timeZone, data?.max_days ?? 30);
    const picked = whenBody(choice, custom);
    const when = picked && mode !== 'remind' && cancelOnReply ? { ...picked, cancel_on_reply: true } : picked;
    const body = mode === 'schedule' && draft && when ? scheduleBody(draft, when) : null;
    const changes = editing && when ? editBody(editing, text, when) : null;
    const pending = actions.remind.isPending || actions.schedule.isPending || actions.edit.isPending;
    // En cuántos mensajes saldrá a esa hora, como en el editor (0.85.0).
    const written = draft ? draft.text : text;
    const file = draft ? draft.fileKind : (editing?.file?.kind ?? null);
    const isMail = c.channel === 'email';
    const plan = useMemo(() => (isMail ? mailPlan(written, c.account) : sendPlan(written, c.account, file ? [file] : [])), [written, c.account, file, isMail]);
    // Un nombre del equipo no le llega al cliente (0.88.0): el del editor ya se preguntó; el de uno programado se quita aquí.
    const names = useNamesInMessage(mode === 'edit' ? text : '', setText);
    const ready = when !== null && (mode === 'remind' || (plan.over === 0 && !names.named && (body !== null || changes !== null)));

    const fail = (e: unknown) => {
        const r = refusalOf(e);
        if (r) setRefusal(r);
        else toast.error(errorMessage(e, t));
    };
    const submit = () => {
        if (!when || !ready) return;
        setRefusal(null);
        if (mode === 'remind') {
            actions.remind.mutate(reminderBody(when, cancelOnReply, note), {
                onSuccess: (r) => {
                    toast.success(t('inbox.later.saved', { when: formatDateTime(r.at, workspace.locale, timeZone) }));
                    onClose();
                },
                onError: fail,
            });
            return;
        }
        if (editing && changes) {
            actions.edit.mutate({ id: editing.id, ...changes }, {
                onSuccess: (r) => {
                    toast.success(t('inbox.later.edited'), r.message);
                    onClose();
                },
                onError: fail,
            });
            return;
        }
        if (!body) return;
        actions.schedule.mutate(body, {
            onSuccess: (r) => {
                toast.success(t('inbox.later.scheduled'), r.message);
                onScheduled?.();
                onClose();
            },
            onError: fail,
        });
    };

    return (
        <Dialog open onOpenChange={(o) => (o ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t(`inbox.later.${mode}Title`)}</DialogTitle>
                    <DialogDescription>{t(`inbox.later.${mode}Help`)}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {mode === 'schedule' && draft ? (
                        <div className="igr:space-y-1">
                            {/* El recorte va adentro: con el relleno en el mismo párrafo se asomaba un cuarto renglón. */}
                            <div className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2">
                                <p className="igr:line-clamp-3 igr:text-support">
                                    {draft.fileName ? <span className="igr:font-medium">{draft.fileName} · </span> : null}
                                    {draft.text.trim()}
                                </p>
                            </div>
                            <MailExtras files={draft.more?.length} cc={draft.cc?.map(personName)} />
                            <SendsIn plan={plan} className="igr:block" />
                            <DoesLater does={doesText(draft.after?.does)} />
                        </div>
                    ) : null}
                    {editing && editing.type !== 'template' ? (
                        <div className="igr:space-y-1">
                            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                <Label htmlFor={`later-text-${c.id}`} className="igr:min-w-0 igr:break-words">
                                    {editing.file ? t('inbox.later.textWithFile', { name: editing.file.name }) : t('inbox.later.text')}
                                </Label>
                                <SendsIn plan={plan} id={`later-sends-${c.id}`} short={phone} className="igr:shrink-0 igr:whitespace-nowrap" />
                            </div>
                            <Textarea
                                id={`later-text-${c.id}`}
                                rows={4}
                                value={text}
                                aria-describedby={plan.split ? `later-sends-${c.id}` : undefined}
                                aria-invalid={plan.over > 0 || undefined}
                                onChange={(e) => setText(e.target.value)}
                            />
                            <SendsInStatus plan={plan} />
                            {names.line}
                        </div>
                    ) : null}
                    <DoesLater does={(editing?.does ?? []).join(' · ')} />
                    <fieldset className="igr:space-y-1.5">
                        <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('inbox.later.pickWhen')}</legend>
                        <div className="igr:grid igr:grid-cols-2 igr:gap-1.5">
                            {offeredPresets(data).map((key) => {
                                const preset = data?.presets.find((p) => p.key === key);
                                return (
                                    <ChoiceButton key={key} active={choice === key} onClick={() => setChoice(key)}>
                                        <span className="igr:block igr:font-medium">{t(`inbox.later.presets.${key}`)}</span>
                                        {preset ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{formatDateTime(preset.at, workspace.locale, timeZone)}</span> : null}
                                    </ChoiceButton>
                                );
                            })}
                            <ChoiceButton active={choice === 'custom'} onClick={() => setChoice('custom')}>
                                <span className="igr:block igr:font-medium">{t('inbox.later.presets.custom')}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('inbox.later.maxDays', { count: data?.max_days ?? 30 })}</span>
                            </ChoiceButton>
                        </div>
                        {choice === 'custom' ? (
                            <div className="igr:space-y-1 igr:pt-1">
                                <Label htmlFor={`later-at-${c.id}`}>{t('inbox.later.customLabel')}</Label>
                                <Input id={`later-at-${c.id}`} type="datetime-local" value={custom} min={range.min} max={range.max} onChange={(e) => setCustom(e.target.value)} />
                            </div>
                        ) : null}
                    </fieldset>
                    <label className={cn('igr:flex igr:items-center igr:gap-2 igr:text-support', TOUCH_LINE)}>
                        <Checkbox checked={cancelOnReply} onChange={(e) => setCancelOnReply(e.target.checked)} />
                        {t(mode === 'remind' ? 'inbox.later.cancelOnReply' : 'inbox.later.cancelOnReplySend')}
                    </label>
                    {mode === 'remind' ? (
                        <div className="igr:space-y-1">
                            <Label htmlFor={`later-note-${c.id}`}>{t('inbox.later.note')}</Label>
                            <Input id={`later-note-${c.id}`} value={note} maxLength={REMINDER_NOTE_MAX} placeholder={t('inbox.later.notePlaceholder')} onChange={(e) => setNote(e.target.value)} />
                        </div>
                    ) : null}
                    {refusal ? (
                        <Callout tone="warning">
                            <p>{refusal.message}</p>
                            {refusal.offer_template && onOfferTemplate && when ? (
                                <Button type="button" size="sm" variant="outline" className="igr:mt-2" onClick={() => onOfferTemplate(when)}>
                                    {t('inbox.later.useTemplate')}
                                </Button>
                            ) : null}
                        </Callout>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!ready} loading={pending}>
                            {mode === 'remind' ? <Bell aria-hidden /> : <Clock aria-hidden />}
                            {t(mode === 'remind' ? 'inbox.later.save' : mode === 'edit' ? 'common.save' : 'inbox.later.program')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function ChoiceButton({ active, onClick, children }: { active: boolean; onClick: () => void; children: ReactNode }) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'igr:rounded-lg igr:border igr:px-3 igr:py-2 igr:text-left igr:text-support igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                active ? 'igr:border-primary/50 igr:bg-brand-soft' : 'igr:border-border igr:hover:bg-muted/60',
            )}
        >
            {children}
        </button>
    );
}

/** «Recuérdame» desde el menú del chat: `open()` y el diálogo para montar al lado del menú. */
export function useRemindDialog(c: ConversationDetail) {
    const [open, setOpen] = useState(false);
    return { open: () => setOpen(true), dialog: open ? <LaterDialog c={c} mode="remind" onClose={() => setOpen(false)} /> : null };
}
