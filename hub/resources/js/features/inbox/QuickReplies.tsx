import { FileText, MapPin, Paperclip, Pencil, Plus, Trash2, X } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { fieldClass, Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useInboxSettings, useQuickReplies, useQuickReplyActions, useQuickReplyUse } from './api';
import { afterSendOf, setAfterSend, useAfterSend, useReplySteps } from './bulk/afterSend';
import { ReplySteps } from './bulk/ReplySteps';
import { actionOnly, blankSteps, sameSteps, stepsBody, type StepsDraft, stepsDraft } from './bulk/steps';
import { StepsEditor } from './bulk/StepsEditor';
import { acceptFor, formatBytes, MAX_UPLOAD_BYTES, uploadKind } from './lib';
import { isGuest } from './mentions/guest';
import {
    blockedKey,
    canSaveReply,
    DEFAULT_VARIABLES,
    insertVariable,
    needsServer,
    parseMapsLink,
    placeBody,
    placeLabel,
    placeReplyText,
    previewBody,
    QUICK_REPLY_KINDS,
    usesVariables,
    variableLabelKey,
} from './quickReplies';
import type { ConversationDetail, InboxUpload, QuickReply, QuickReplyPlace } from './types';

const EMPTY = { shortcut: '', title: '', body: '' };
const NO_PLACE = { link: '', name: '', address: '' };

/**
 * Respuestas rápidas en Ajustes de la bandeja (0.32.0, revisión de módulos C6): el texto con datos de la persona
 * (`{{ contacto.nombre }}`…, botones para ponerlos y vista previa con datos de ejemplo), un archivo guardado (el PDF del
 * catálogo, el QR de pago) y la ubicación del local (un enlace de Google Maps o las coordenadas). Desde la 0.88.0, «Y además»:
 * lo que se hace con el chat después de enviarla (`bulk/StepsEditor`).
 */
export function QuickRepliesCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const replies = useQuickReplies(workspace.id);
    const actions = useQuickReplyActions(workspace.id);
    const mustSayOutcome = useInboxSettings(workspace.id).data?.close?.mode === 'required';
    const list = replies.data?.data ?? [];
    const variables = replies.data?.meta?.variables ?? [...DEFAULT_VARIABLES];
    const maxBytes = replies.data?.meta?.max_bytes ?? MAX_UPLOAD_BYTES;
    const [editing, setEditing] = useState<string | null>(null);
    // El formulario sale al agregar o editar una (0.84.0): siempre abierto, ocupaba media pantalla de Ajustes.
    const [open, setOpen] = useState(false);
    // La usa todo el equipo y su archivo no vuelve: borrarla pregunta (0.84.0).
    const [removing, setRemoving] = useState<QuickReply | null>(null);
    const [form, setForm] = useState(EMPTY);
    const [file, setFile] = useState<File | null>(null);
    const [placeOn, setPlaceOn] = useState(false);
    const [place, setPlace] = useState(NO_PLACE);
    const [steps, setSteps] = useState<StepsDraft>({});
    const bodyRef = useRef<HTMLTextAreaElement>(null);
    const fileRef = useRef<HTMLInputElement>(null);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    const current = editing ? list.find((r) => r.id === editing) : undefined;
    const coords = placeOn ? parseMapsLink(place.link) : null;
    const placeValue = coords ? placeBody({ ...coords, name: place.name, address: place.address }) : null;
    const placeInvalid = placeOn && place.link.trim() !== '' && coords === null;
    const saving = actions.create.isPending || actions.update.isPending || actions.attach.isPending;
    const canSave =
        canSaveReply(form, file !== null || current?.attachment != null, placeValue !== null, stepsBody(steps).length > 0) && !(placeOn && coords === null) && blankSteps(steps, mustSayOutcome).length === 0;

    const reset = () => {
        setOpen(false);
        setEditing(null);
        setForm(EMPTY);
        setFile(null);
        setPlaceOn(false);
        setPlace(NO_PLACE);
        setSteps({});
    };
    const edit = (r: QuickReply) => {
        setOpen(true);
        setEditing(r.id);
        setForm({ shortcut: r.shortcut, title: r.title, body: r.body });
        setFile(null);
        setPlaceOn(r.location != null);
        setPlace(r.location ? { link: `${r.location.lat}, ${r.location.lng}`, name: r.location.name ?? '', address: r.location.address ?? '' } : NO_PLACE);
        setSteps(stepsDraft(r.steps));
    };
    const pickFile = (picked: File | null | undefined) => {
        if (!picked) return;
        if (uploadKind(picked.type, QUICK_REPLY_KINDS) === null) {
            toast.error(t('inbox.composer.fileType'));
            return;
        }
        if (picked.size > maxBytes) {
            toast.error(t('inbox.composer.fileTooBig'));
            return;
        }
        setFile(picked);
    };
    const addVariable = (variable: string) => {
        const el = bodyRef.current;
        const next = insertVariable(form.body, variable, el?.selectionStart ?? null, el?.selectionEnd ?? null);
        setForm({ ...form, body: next.text });
        window.requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(next.caret, next.caret);
        });
    };
    const save = async () => {
        const input = {
            shortcut: form.shortcut.trim(),
            title: form.title.trim() || form.shortcut.trim(),
            body: form.body,
            location: placeValue,
            ...(sameSteps(steps, current?.steps) ? {} : { steps: stepsBody(steps) }),
        };
        try {
            if (editing) {
                // El archivo primero: así una respuesta que se queda solo con el archivo nuevo se puede guardar.
                if (file) await actions.attach.mutateAsync({ id: editing, file });
                await actions.update.mutateAsync({ id: editing, ...input });
            } else {
                await actions.create.mutateAsync({ ...input, file });
            }
            toast.success(t('inbox.quickReplies.saved'));
            reset();
        } catch (e) {
            fail(e);
        }
    };

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                as="h3"
                title={t('inbox.settings.quickReplies')}
                description={t(list.length === 0 && !replies.isPending ? 'inbox.settings.quickRepliesIdeas' : 'inbox.settings.quickRepliesHelp')}
                action={
                    open ? null : (
                        <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                            <Plus aria-hidden />
                            {t('inbox.settings.addReply')}
                        </Button>
                    )
                }
            />
            <div>
                <ul className={list.length > 0 ? CARD_ROWS : undefined}>
                    {list.map((r) => (
                        <li key={r.id} className={cn(CARD_ROW, 'igr:items-start igr:gap-2 igr:text-caption')}>
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-support igr:font-medium">
                                    /{r.shortcut} · {r.title}
                                </p>
                                {r.body !== '' ? <p className="igr:line-clamp-2 igr:text-muted-foreground">{previewBody(r.body)}</p> : null}
                                <ReplyExtras reply={r} />
                            </div>
                            <Button size="icon" variant="ghost" aria-label={t('inbox.quickReplies.edit', { shortcut: r.shortcut })} onClick={() => edit(r)}>
                                <Pencil aria-hidden />
                            </Button>
                            <Button
                                size="icon"
                                variant="ghost"
                                aria-label={t('inbox.settings.removeReply', { shortcut: r.shortcut })}
                                onClick={() => setRemoving(r)}
                            >
                                <Trash2 aria-hidden />
                            </Button>
                        </li>
                    ))}
                </ul>
                {open ? (
                    <form
                        className="igr:space-y-3 igr:border-t igr:bg-muted/40 igr:p-4 igr:sm:p-5"
                        aria-label={t(editing ? 'inbox.quickReplies.editing' : 'inbox.settings.addReply')}
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (canSave && !saving) void save();
                        }}
                    >
                        {editing ? <p className="igr:text-caption igr:font-medium">{t('inbox.quickReplies.editingNamed', { shortcut: current?.shortcut ?? form.shortcut })}</p> : null}
                        <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                            <div className="igr:space-y-1">
                                <Label htmlFor="qr-shortcut">{t('inbox.settings.shortcut')}</Label>
                                <Input
                                    id="qr-shortcut"
                                    autoFocus
                                    placeholder={t('inbox.settings.shortcutPlaceholder')}
                                    value={form.shortcut}
                                    onChange={(e) => setForm({ ...form, shortcut: e.target.value.toLowerCase() })}
                                />
                            </div>
                            <div className="igr:space-y-1">
                                <Label htmlFor="qr-title">{t('inbox.settings.replyTitle')}</Label>
                                <Input id="qr-title" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} />
                            </div>
                        </div>
                        <div className="igr:space-y-1">
                            <Label htmlFor="qr-body">{t('inbox.settings.replyBody')}</Label>
                            <textarea
                                id="qr-body"
                                ref={bodyRef}
                                rows={3}
                                className={cn(fieldClass, 'igr:min-h-20 igr:py-2 igr:leading-relaxed')}
                                value={form.body}
                                onChange={(e) => setForm({ ...form, body: e.target.value })}
                            />
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1" role="group" aria-label={t('inbox.quickReplies.variables')}>
                                <span className="igr:text-caption igr:text-muted-foreground">{t('inbox.quickReplies.variables')}:</span>
                                {variables.map((v) => (
                                    <button
                                        key={v}
                                        type="button"
                                        className={cn('igr:rounded-full igr:border igr:bg-card igr:px-2 igr:py-0.5 igr:text-caption igr:hover:bg-accent', TOUCH_AROUND)}
                                        onClick={() => addVariable(v)}
                                    >
                                        {t(variableLabelKey(v))}
                                    </button>
                                ))}
                            </div>
                            {usesVariables(form.body) ? (
                                <p className="igr:rounded-md igr:bg-muted/60 igr:px-2 igr:py-1.5 igr:text-caption" data-testid="qr-preview">
                                    <span className="igr:text-muted-foreground">{t('inbox.quickReplies.preview')}: </span>
                                    {previewBody(form.body)}
                                </p>
                            ) : null}
                        </div>
                        <div className="igr:space-y-1">
                            <p className="igr:text-support igr:font-medium">{t('inbox.quickReplies.file')}</p>
                            <input
                                ref={fileRef}
                                type="file"
                                className="igr:hidden"
                                accept={acceptFor(QUICK_REPLY_KINDS)}
                                data-testid="qr-file"
                                onChange={(e) => {
                                    pickFile(e.target.files?.[0]);
                                    e.target.value = '';
                                }}
                            />
                            {file ? (
                                <FileRow name={file.name} size={file.size} onRemove={() => setFile(null)} removeLabel={t('inbox.composer.removeFile')} />
                            ) : current?.attachment ? (
                                <FileRow
                                    name={current.attachment.name}
                                    size={current.attachment.size}
                                    removeLabel={t('inbox.quickReplies.removeFile')}
                                    onRemove={() => actions.detach.mutate(current.id, { onError: fail })}
                                />
                            ) : null}
                            <Button type="button" size="sm" variant="outline" onClick={() => fileRef.current?.click()}>
                                <Paperclip aria-hidden />
                                {t(file || current?.attachment ? 'inbox.quickReplies.changeFile' : 'inbox.quickReplies.addFile')}
                            </Button>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.quickReplies.fileHelp')}</p>
                        </div>
                        <div className="igr:space-y-2">
                            <Switch checked={placeOn} onCheckedChange={setPlaceOn} label={t('inbox.quickReplies.place')} />
                            {placeOn ? (
                                <div className="igr:space-y-2 igr:rounded-md igr:bg-muted/40 igr:p-2">
                                    <div className="igr:space-y-1">
                                        <Label htmlFor="qr-place-link">{t('inbox.quickReplies.placeLink')}</Label>
                                        <Input
                                            id="qr-place-link"
                                            placeholder="https://www.google.com/maps/@5.0689,-75.5174,17z"
                                            value={place.link}
                                            onChange={(e) => setPlace({ ...place, link: e.target.value })}
                                            aria-invalid={placeInvalid}
                                        />
                                        <p className={placeInvalid ? 'igr:text-caption igr:text-destructive' : 'igr:text-caption igr:text-muted-foreground'}>
                                            {coords
                                                ? t('inbox.quickReplies.placeFound', { latitude: coords.lat, longitude: coords.lng })
                                                : t(placeInvalid ? 'inbox.quickReplies.placeInvalid' : 'inbox.quickReplies.placeLinkHelp')}
                                        </p>
                                    </div>
                                    <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                                        <div className="igr:space-y-1">
                                            <Label htmlFor="qr-place-name">{t('inbox.quickReplies.placeName')}</Label>
                                            <Input id="qr-place-name" maxLength={200} value={place.name} onChange={(e) => setPlace({ ...place, name: e.target.value })} />
                                        </div>
                                        <div className="igr:space-y-1">
                                            <Label htmlFor="qr-place-address">{t('inbox.quickReplies.placeAddress')}</Label>
                                            <Input id="qr-place-address" maxLength={200} value={place.address} onChange={(e) => setPlace({ ...place, address: e.target.value })} />
                                        </div>
                                    </div>
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.quickReplies.placeHelp')}</p>
                                </div>
                            ) : null}
                        </div>
                        <StepsEditor key={editing ?? 'nueva'} value={steps} onChange={setSteps} saved={current} />
                        <div className="igr:flex igr:justify-end igr:gap-2">
                            <Button type="button" size="sm" variant="ghost" onClick={reset} disabled={saving}>
                                {t('inbox.quickReplies.cancel')}
                            </Button>
                            <Button type="submit" size="sm" loading={saving} disabled={!canSave}>
                                {t(editing ? 'inbox.quickReplies.saveChanges' : 'inbox.quickReplies.saveNew')}
                            </Button>
                        </div>
                    </form>
                ) : null}
            </div>
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(next) => (next ? undefined : setRemoving(null))}
                title={t('inbox.quickReplies.removeTitle', { shortcut: removing?.shortcut ?? '' })}
                description={t('inbox.quickReplies.removeHelp')}
                confirmLabel={t('inbox.quickReplies.removeConfirm')}
                tone="danger"
                loading={actions.remove.isPending}
                onConfirm={() => {
                    if (!removing) return;
                    actions.remove.mutate(removing.id, {
                        onSuccess: () => {
                            if (editing === removing.id) reset();
                            setRemoving(null);
                            toast.success(t('inbox.quickReplies.removed'));
                        },
                        onError: fail,
                    });
                }}
            />
        </Card>
    );
}

function FileRow({ name, size, onRemove, removeLabel }: { name: string; size: number; onRemove: () => void; removeLabel: string }) {
    const { workspace } = useWorkspace();
    return (
        <div className="igr:flex igr:items-center igr:gap-2 igr:rounded-md igr:border igr:px-2 igr:py-1.5 igr:text-caption">
            <FileText className="igr:size-4 igr:text-muted-foreground" aria-hidden />
            <span className="igr:min-w-0 igr:flex-1 igr:truncate">{name}</span>
            <span className="igr:text-muted-foreground">{formatBytes(size, workspace.locale)}</span>
            <Button type="button" size="icon" variant="ghost" className="igr:size-6" onClick={onRemove} aria-label={removeLabel}>
                <X aria-hidden />
            </Button>
        </div>
    );
}

/** El archivo y la ubicación que lleva una respuesta, y lo que hace con el chat (en la lista y en el menú del editor). */
export function ReplyExtras({ reply }: { reply: QuickReply }) {
    return (
        <>
            <ReplyCarries reply={reply} />
            <ReplySteps reply={reply} />
        </>
    );
}

function ReplyCarries({ reply }: { reply: QuickReply }) {
    if (!reply.attachment && !reply.location) return null;
    return (
        <span className="igr:mt-0.5 igr:flex igr:flex-wrap igr:gap-x-2 igr:text-caption igr:text-muted-foreground">
            {reply.attachment ? (
                <span className="igr:inline-flex igr:items-center igr:gap-1">
                    <Paperclip className="igr:size-3" aria-hidden />
                    {reply.attachment.name}
                </span>
            ) : null}
            {reply.location ? (
                <span className="igr:inline-flex igr:items-center igr:gap-1">
                    <MapPin className="igr:size-3" aria-hidden />
                    {placeLabel(reply.location)}
                </span>
            ) : null}
        </span>
    );
}

/**
 * Elegir una respuesta rápida en el editor (0.32.0): sin datos de la persona, archivo ni ubicación se pone tal cual; si
 * no, el hub la prepara para este chat (el texto con los datos de esta persona, el archivo listo para enviar y la
 * ubicación, si el canal la manda) y avisa si el archivo no sale por este canal.
 *
 * 0.88.0: lo que además hace con el chat queda anotado (`after`) y va con lo último que salga; la que no lleva mensaje se hace de una vez.
 */
export function useQuickReplyPicker(
    c: ConversationDetail,
    opts: { getText: () => string; setText: (value: string) => void; setUpload: (upload: InboxUpload) => void; focus: () => void },
) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const use = useQuickReplyUse(workspace.id, c.id);
    const steps = useReplySteps(c);
    const after = useAfterSend(c.id);
    const [place, setPlace] = useState<{ chat: string; place: QuickReplyPlace } | null>(null);
    /** Otra respuesta que no hace nada con el chat no quita lo de la primera: su texto sigue en la caja. */
    const follow = (reply: QuickReply, does = reply.does) => {
        const next = isGuest(c) ? null : afterSendOf(reply, does);
        if (next !== null) setAfterSend(c.id, next);
    };

    const pick = (reply: QuickReply) => {
        if (actionOnly(reply)) {
            opts.setText(placeReplyText(opts.getText(), ''));
            steps.run(reply.id);
            return;
        }
        if (!needsServer(reply)) {
            opts.setText(placeReplyText(opts.getText(), reply.body));
            follow(reply);
            opts.focus();
            return;
        }
        if (use.isPending) return;
        use.mutate(reply.id, {
            onSuccess: (r) => {
                opts.setText(placeReplyText(opts.getText(), r.text));
                if (r.upload) opts.setUpload(r.upload);
                if (r.location) setPlace({ chat: c.id, place: r.location });
                if (r.text !== '' || r.upload || r.location) follow(reply, r.does ?? reply.does);
                const key = blockedKey(r);
                if (key) toast.info(t(key));
                opts.focus();
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    };

    return {
        pick,
        loading: use.isPending || steps.running,
        after,
        /** Lo que hizo con el chat, después de que salió el mensaje. */
        tell: steps.tell,
        place: place?.chat === c.id ? place.place : null,
        clearPlace: () => setPlace(null),
        /** El servidor no la aceptó: vuelve a quedar lista para enviar. */
        restorePlace: (value: QuickReplyPlace) => setPlace({ chat: c.id, place: value }),
    };
}

/** La ubicación lista para enviar después del texto (o sola). */
export function PendingPlace({ place, onRemove }: { place: QuickReplyPlace; onRemove: () => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:items-center igr:gap-3 igr:border-b igr:px-3 igr:py-2">
            <span className="igr:flex igr:size-12 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted igr:text-muted-foreground">
                <MapPin className="igr:size-5" aria-hidden />
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:text-support igr:font-medium">{placeLabel(place)}</p>
                <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.quickReplies.placePending')}</p>
            </div>
            <Button size="icon" variant="ghost" className="igr:size-7 igr:pointer-coarse:size-10" onClick={onRemove} aria-label={t('inbox.quickReplies.removePlace')}>
                <X aria-hidden />
            </Button>
        </div>
    );
}
