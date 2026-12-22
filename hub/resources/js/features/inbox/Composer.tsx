import { Bot, ClipboardList, Clock, CreditCard, FileText, Lock, MessageSquareText, Package, Paperclip, Pencil, Send, Smile, Sparkles, StickyNote, TicketPercent, X } from 'lucide-react';
import { type ClipboardEvent, type DragEvent, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useMe } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { HelpTip } from '@/components/ui/help-tip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { AccountBlockNotice, SuggestionSources } from './AiChatExtras';
import { useComposerReview } from './AiReview';
import { isReviewSuggestion } from './aiReview';
import { useHorizontalScroll } from '@/hooks/useHorizontalScroll';
import { useConversationActions, useInboxTemplates, useQuickReplies } from './api';
import { QuoteBar, useComposerQuote } from './Bubble';
import { startSendPerf, useComposerPremium } from './ChatPremium';
import { signalTyping } from './chatPresence';
import { PendingFiles, useComposerFiles } from './ComposerFiles';
import { EMOJI_GROUPS, insertAt } from './emoji';
import {
    acceptFor,
    accountBlock,
    clientIdFor,
    composerMode,
    draftFor,
    keepDraft,
    matchQuickReplies,
    quickReplyQuery,
    sellsOnline,
    sendsOnKey,
    settleAttempt,
} from './lib';
import { LaterDialog } from './Later';
import { canScheduleDraft, type LaterWhen, refusalOf, templateScheduleBody, useLaterActions } from './later';
import { useChatPrefs } from './prefs';
import { ImproveMenu, TypingNotice } from './Premium';
import { PendingPlace, ReplyExtras, useQuickReplyPicker } from './QuickReplies';
import { QuickReplyMenu } from './QuickReplyMenu';
import { LazyChatFormDialog } from './LazyChatFormDialog';
import { LazyCouponDialog, LazyProductDialog, LazyTemplateDialog } from './LazySellDialogs';
import { LazyChargeDialog } from '@/features/payments/LazyChargeDialog';
import { pickMax, sendsPhotos } from './sellPhotos';
import type { AiSuggestion, ConversationDetail, SendBody, SendResult } from './types';
import { INSTRUCTION_MAX, instructionLeft } from './understanding';
import { browserVoice, mediaSendPlan, voiceBlocked } from './voiceNote';
import { useVoiceRecorder, VoiceButton, VoiceRecordingBar } from './VoiceRecorder';

type Dialog = 'template' | 'product' | 'coupon' | 'charge' | 'form' | null;

/** El texto de un botón de la barra que en el celular se ve solo con su ícono (y lo sigue leyendo el lector de pantalla). */
const COMPACT_LABEL = 'igr:sr-only igr:sm:not-sr-only';

/** Una herramienta del editor: solo el ícono, cuadrada (su nombre va en el lector de pantalla y en el tooltip). */
const TOOL = 'igr:size-8 igr:shrink-0 igr:px-0';

/**
 * Editor (0.9.0): «Responder» al cliente o «Nota interna» para el equipo (el cliente nunca la ve). Responder: texto
 * libre dentro de la ventana (en WhatsApp no oficial, siempre), archivos (imagen, PDF, video o audio: botón, pegar o
 * arrastrar), emojis, respuestas rápidas (botón o `/atajo`), plantilla aprobada (WhatsApp oficial: fuera de la ventana
 * es lo único que se puede enviar, y se ofrecen a la vista), sugerencia de la IA y, si vende en línea, producto, carrito
 * o enlace de pago y cupón. En Messenger e Instagram, pasadas 24 h, solo una persona escribe (HUMAN_AGENT). Enter
 * envía o hace una línea nueva según «Avisos y apariencia».
 *
 * 0.37.0: el micrófono junto a «Enviar» graba una nota de voz con la voz de quien atiende (sin IA, `VoiceRecorder`):
 * «Enviar» la manda enseguida y «Escuchar antes» la deja lista para revisarla. Un audio no lleva pie: lo escrito sale
 * después, como un texto aparte (`mediaSendPlan`).
 *
 * 0.37.1: en el celular la barra va en una sola línea: «Enviar» (y «Agregar nota» o «Guardar instrucción») y «La IA
 * sigue» muestran solo su ícono (`COMPACT_LABEL`) y las herramientas se deslizan de lado.
 *
 * 0.78.0: varios archivos a la vez, uno por mensaje y en orden (`ComposerFiles`); reenviar por mala señal no repite el
 * mensaje (`clientIdFor`).
 *
 * 0.16.0: en «Nota interna», «Para la IA» deja una instrucción que la IA sigue en este chat (hasta 500 caracteres, hasta
 * que la quiten o se cierre); con la IA atendiendo, «La IA sigue» responde sin pausarla («Responder yo»); la sugerencia
 * dice en qué se basó («Según: …») y puede venir de «Sugerir respuesta» sobre un mensaje (`picked`).
 */
export function Composer({
    c,
    agentOn = false,
    picked = null,
    onPickedDone,
}: {
    c: ConversationDetail;
    agentOn?: boolean;
    picked?: AiSuggestion | null;
    onPickedDone?: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const me = useMe().data?.user.id;
    const actions = useConversationActions(workspace.id, c.id);
    const replies = useQuickReplies(workspace.id);
    const enterSends = useChatPrefs((s) => s.enterSends);
    const [draft] = useState(() => draftFor(c.id));
    const [text, setText] = useState(draft.text);
    // Lo escrito ahora, para devolver un texto que el servidor rechazó sin pisar lo que se escribió después.
    const latestText = useRef(text);
    useEffect(() => {
        latestText.current = text;
    }, [text]);
    const [note, setNote] = useState(draft.mode !== 'customer');
    // Instrucción para la IA (una nota que la IA lee) y responder sin pausar la IA (0.16.0).
    const [forAi, setForAi] = useState(draft.mode === 'ai');
    // El borrador se guarda con su modo (0.75.0): lo escrito como nota vuelve como nota, nunca como respuesta.
    useEffect(() => {
        keepDraft(c.id, text, !note ? 'customer' : forAi ? 'ai' : 'note');
    }, [c.id, text, note, forAi]);
    const [keepAi, setKeepAi] = useState(false);
    const [dialog, setDialog] = useState<Dialog>(null);
    const [templateId, setTemplateId] = useState<string | null>(null);
    // «Enviar más tarde» (0.32.0, C7): el diálogo de la hora y, si a esa hora la ventana estará cerrada, la plantilla
    // que sale a la misma hora (`laterWhen`).
    const [laterOpen, setLaterOpen] = useState(false);
    const [laterWhen, setLaterWhen] = useState<LaterWhen | null>(null);
    const later = useLaterActions(workspace.id, c.id);
    const [highlight, setHighlight] = useState(0);
    const [sendingFiles, setSendingFiles] = useState(false);
    const [dragging, setDragging] = useState(false);
    const textRef = useRef<HTMLTextAreaElement>(null);
    const fileRef = useRef<HTMLInputElement>(null);
    const sendingRef = useRef(false);
    // Las herramientas en una sola línea que se desliza de lado si no cabe (también con la rueda del mouse), 0.59.0.
    const { ref: toolsRef, end: toolsEnd } = useHorizontalScroll<HTMLDivElement>();
    // «Responder a este mensaje» (0.27.0): la cita llega de la burbuja y sale con el siguiente texto o archivo.
    const quote = useComposerQuote(c.id, () => {
        setNote(false);
        window.requestAnimationFrame(() => textRef.current?.focus());
    });
    // La sugerencia de la IA que se descartó (por su id): no vuelve a aparecer para ese mensaje.
    const [dismissed, setDismissed] = useState<string | null>(null);
    const suggestion = picked ?? (c.ai_suggestion && c.ai_suggestion.id !== dismissed ? c.ai_suggestion : null);
    const doneWith = (s: AiSuggestion) => (picked && s.id === picked.id ? onPickedDone?.() : setDismissed(s.id));
    // En pausa o desconectado no sale nada: el editor se cierra y dice por qué; las notas internas siguen (0.75.0).
    const block = accountBlock(c.account, composerMode(c) === 'template');
    const mode = block === 'paused' || block === 'off' ? 'none' : composerMode(c);
    const open = mode === 'free';
    const canType = note || mode === 'free' || mode === 'human';
    const store = sellsOnline(workspace);
    // Cobros (0.51.0): con Mercado Pago o Wompi conectado, «Cobrar» manda un enlace de pago o anticipo.
    const charges = workspace.connections?.payments === true;
    const mediaTypes = c.account?.media_types ?? [];
    const canAttach = !note && open && mediaTypes.length > 0;
    // Lo que deja grabar el navegador (HTTPS, micrófono y MediaRecorder), una vez.
    const voiceBrowser = useMemo(() => browserVoice(), []);
    const instruction = note && forAi && agentOn;
    const left = instruction ? instructionLeft(text) : INSTRUCTION_MAX;
    const submitLabel = instruction ? t('inbox.instructions.save') : note ? t('inbox.notes.add') : t('inbox.composer.send');
    // «La IA sigue» solo tiene sentido si la IA está respondiendo sola en este chat.
    const offerKeepAi = agentOn && c.ai_mode === 'auto' && !note;
    // Fuera de la ventana de WhatsApp lo único que se puede enviar es una plantilla: se muestran sin abrir nada.
    const templates = useInboxTemplates(workspace.id, mode === 'template' && !note, c.id);
    const help = note || block ? null : mode === 'human' ? 'humanAgentHelp' : mode === 'none' ? `closedHelp_${c.channel}` : null;
    const query = note ? null : quickReplyQuery(text);
    const matches = query !== null ? matchQuickReplies(replies.data?.data ?? [], query) : [];
    const name = c.contact?.name ?? t('inbox.unknownContact');
    // Un texto sale al instante (0.10.3): el editor queda libre para el siguiente mientras el servidor confirma; un
    // archivo, una nota o un diálogo sí esperan.
    const busy = actions.note.isPending || sendingFiles;
    const files = useComposerFiles({ mediaTypes, canAttach, upload: actions.upload.mutateAsync });
    // Respuestas rápidas con datos de la persona, archivo y ubicación (0.32.0, C6).
    const quick = useQuickReplyPicker(c, {
        getText: () => latestText.current,
        setText: (value) => {
            latestText.current = value;
            setText(value);
        },
        setUpload: files.addStored,
        focus: () => window.requestAnimationFrame(() => textRef.current?.focus()),
    });
    const attach = (chosen: File[]) => {
        void files.add(chosen).then((ready) => (ready ? textRef.current?.focus() : undefined));
    };
    // Una nota de voz grabada en el editor (0.37.0): se sube como cualquier audio, marcada como nota de voz.
    const voice = useVoiceRecorder({
        onDone: ({ file, voice: isVoice, then }) => {
            void files.add([file], isVoice).then((ready) => {
                if (!ready) return;
                if (then === 'send') void sendFiles();
                else textRef.current?.focus();
            });
        },
        onError: (key) => (key === 'limit' ? toast.info(t('inbox.voice.errors.limit')) : toast.error(t(`inbox.voice.errors.${key}`))),
    });
    const recording = voice.state === 'recording' || voice.state === 'preparing';

    // Los archivos listos salen de a uno y en orden (0.78.0): lo escrito va como pie del primero que lo admite; si solo hay
    // audios (que no llevan pie), sale después como un texto aparte; la ubicación de una respuesta rápida, al final. Si uno
    // no sale, se queda a la vista con los que faltan y «Enviar» sigue desde ahí.
    const sendFiles = async () => {
        if (sendingRef.current) return;
        sendingRef.current = true;
        setSendingFiles(true);
        const written = latestText.current.trim();
        const place = quick.place;
        const keys = files.now().map((f) => f.key);
        const captioned = files.now().find((f) => mediaSendPlan(f.kind, written).caption !== undefined)?.key ?? null;
        const clearWritten = () => {
            if (latestText.current.trim() === written) setText('');
        };
        let quoted: { reply_to?: string } = quote.body();
        let all = true;
        for (const key of keys) {
            const file = files.now().find((f) => f.key === key);
            if (!file) continue; // la quitaron mientras salían las otras
            const upload = await files.store(file);
            if (upload === null) {
                all = false;
                break;
            }
            files.patch(key, { status: 'sending' });
            if (!(await send({ type: 'media', upload_id: upload.id, text: key === captioned ? written : undefined, ...quoted }))) {
                files.patch(key, { status: 'failed' });
                all = false;
                break;
            }
            files.remove(key);
            quoted = {};
            quote.clear();
            if (key === captioned) clearWritten();
        }
        sendingRef.current = false;
        setSendingFiles(false);
        if (!all) return;
        const sendPlace = () => {
            if (!place) return;
            quick.clearPlace();
            void send({ type: 'location', location: place }, undefined, () => quick.restorePlace(place));
        };
        if (captioned === null && written !== '') {
            clearWritten();
            void send({ type: 'text', text: written }, sendPlace, () => giveBack(written));
        } else {
            sendPlace();
        }
    };
    /** El texto que el servidor no aceptó vuelve al editor, sin pisar lo que se escribió después. */
    const giveBack = (value: string) => {
        if (latestText.current.trim() === '') setText(value);
    };

    const send = async (body: Omit<SendBody, 'client_id'>, onDone?: () => void, onFail?: () => void): Promise<boolean> => {
        const clientId = clientIdFor(c.id, body);
        if (body.type === 'text') startSendPerf(clientId);
        try {
            // Con `mutateAsync` cada envío sabe cómo terminó el suyo, aunque salgan varios seguidos (0.78.0).
            await actions.send.mutateAsync({ ...body, client_id: clientId, ...(offerKeepAi && keepAi ? { keep_ai: true } : {}) });
        } catch (e) {
            settleAttempt(c.id, body, clientId, e);
            const result = isApiError(e) ? (e.body as SendResult | null) : null;
            toast.error(result?.message ?? errorMessage(e, t));
            // El cupón o el pedido ya quedó creado en la tienda (0.78.0): su código o enlace pasa al editor en vez de perderse.
            if ((body.type === 'coupon' || body.type === 'payment_link') && result?.text) {
                setText([latestText.current.trimEnd(), result.text].filter((v) => v !== '').join('\n'));
                setDialog(null);
                toast.info(t(`inbox.composer.kept.${body.type}`));
            }
            onFail?.();
            return false;
        }
        settleAttempt(c.id, body, clientId, null);
        onDone?.();
        return true;
    };
    const submit = () => {
        const value = text.trim();
        if (note) {
            if (value === '' || left < 0) return;
            actions.note.mutate(instruction ? { body: value, for_ai: true } : value, {
                onSuccess: () => {
                    setText('');
                    toast.success(t(instruction ? 'inbox.instructions.saved' : 'inbox.notes.saved'));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            });
            return;
        }
        // La ubicación de una respuesta rápida sale después del texto o del archivo (o sola), 0.32.0.
        const place = quick.place;
        const sendPlace = () => {
            if (!place) return;
            quick.clearPlace();
            void send({ type: 'location', location: place }, undefined, () => quick.restorePlace(place));
        };
        if (files.files.length > 0) {
            void sendFiles();
            return;
        }
        if (value === '') {
            sendPlace();
            return;
        }
        // Una respuesta de la IA que espera aprobación y se editó: enviarla la aprueba con este texto (0.22.0).
        if (review.submit(value, () => setText(''))) return;
        // El texto se ve en el chat apenas se envía y el editor queda vacío; si el servidor lo rechaza, vuelve al editor.
        setText('');
        const quoted = quote.quote;
        quote.clear();
        void send({ type: 'text', text: value, ...(quoted ? { reply_to: quoted.id } : {}) }, place ? sendPlace : undefined, () => {
            giveBack(value);
            if (quoted) quote.set(quoted);
        });
    };
    const suggest = () =>
        actions.suggest.mutate(undefined, {
            onSuccess: (r) => (r.suggestion ? setText(r.suggestion) : toast.info(t('inbox.composer.noSuggestion'))),
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    // R, N y ⌘J (también desde ⌘K y los avisos del celular), 0.19.0.
    const focusEditor = () => window.requestAnimationFrame(() => textRef.current?.focus());
    useComposerPremium(c, {
        reply: () => {
            setNote(false);
            focusEditor();
        },
        note: () => {
            setNote(true);
            focusEditor();
        },
        suggest: () => {
            if (open && !actions.suggest.isPending) suggest();
        },
    });
    const review = useComposerReview(c, { setText, focus: focusEditor });
    const pickTemplate = (id: string | null) => {
        setTemplateId(id);
        setDialog('template');
    };
    const addEmoji = (emoji: string) => {
        const el = textRef.current;
        const next = insertAt(text, emoji, el?.selectionStart ?? null, el?.selectionEnd ?? null);
        setText(next.text);
        window.requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(next.cursor, next.cursor);
        });
    };
    const onPaste = (e: ClipboardEvent<HTMLTextAreaElement>) => {
        const pasted = Array.from(e.clipboardData.files);
        if (pasted.length > 0 && canAttach) {
            e.preventDefault();
            attach(pasted);
        }
    };
    const onDrop = (e: DragEvent<HTMLDivElement>) => {
        setDragging(false);
        const dropped = Array.from(e.dataTransfer.files);
        if (dropped.length > 0) {
            e.preventDefault();
            attach(dropped);
        }
    };

    // Las pestañas en una sola línea, sin cortes (0.25.1): «Solo la ve tu equipo» va en el texto del campo y, en el
    // escritorio, al final de la línea; ya no se parte en dos ni se pega a las pestañas en el celular.
    const tabs = (
        <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-1 igr:overflow-x-auto igr:px-1.5 igr:pt-1.5 igr:scrollbar-none" role="tablist" aria-label={t('inbox.composer.modeLabel')}>
            <ModeTab active={!note} onClick={() => setNote(false)} icon={MessageSquareText} label={t('inbox.composer.reply')} />
            <ModeTab active={note} onClick={() => setNote(true)} icon={StickyNote} label={t('inbox.composer.note')} tone="note" />
            {note && agentOn ? (
                <button
                    type="button"
                    aria-pressed={forAi}
                    onClick={() => setForAi((v) => !v)}
                    title={t('inbox.instructions.toggleHelp')}
                    className={cn(
                        'igr:ml-0.5 igr:inline-flex igr:h-7 igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-2 igr:text-xs igr:font-medium igr:whitespace-nowrap igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                        forAi
                            ? 'igr:bg-violet-100 igr:text-violet-900 igr:dark:bg-violet-400/15 igr:dark:text-violet-100'
                            : 'igr:text-muted-foreground igr:hover:bg-muted/60 igr:hover:text-foreground',
                    )}
                >
                    <Sparkles className="igr:size-3.5" aria-hidden />
                    {t('inbox.instructions.toggle')}
                </button>
            ) : null}
            {note ? (
                <span
                    className={cn(
                        'igr:ml-auto igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1 igr:pr-1.5 igr:pl-2 igr:text-[11px] igr:max-md:hidden',
                        instruction ? 'igr:text-violet-700 igr:dark:text-violet-300' : 'igr:text-muted-foreground',
                    )}
                >
                    <Lock className="igr:size-3 igr:shrink-0" aria-hidden />
                    <span className="igr:truncate">{t(instruction ? 'inbox.instructions.help' : 'inbox.composer.noteHelp')}</span>
                </span>
            ) : null}
        </div>
    );

    if (mode === 'template' && !note) {
        const list = templates.data?.data ?? [];
        return (
            <div className="igr:border-t igr:bg-card igr:px-3 igr:pt-1.5 igr:pb-2.5 igr:md:px-4">
                <div className="igr:-mx-1.5 igr:mb-1.5">{tabs}</div>
                {/* Ventana cerrada (0.59.0): una sola línea con qué pasa, el porqué en el «?» y las plantillas a un clic; antes,
                    un recuadro de tres renglones que le quitaba unos 150 px a los mensajes. */}
                <div className="igr:flex igr:min-h-11 igr:items-center igr:gap-2 igr:rounded-xl igr:border igr:border-warning/30 igr:bg-warning/6 igr:py-1.5 igr:pr-1.5 igr:pl-3">
                    <Clock className="igr:size-4 igr:shrink-0 igr:text-warning" aria-hidden />
                    <p className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-xs igr:font-medium igr:text-foreground" title={t('inbox.window.closedTitle', { name })}>
                        {t('inbox.window.closedShort')}
                    </p>
                    <HelpTip content={`${t('inbox.window.closedTitle', { name })}. ${t('inbox.window.closedHelp')}`} label={t('inbox.window.explainLabel')} />
                    {templates.isPending ? <span className="igr:shrink-0 igr:text-xs igr:text-muted-foreground">{t('inbox.template.loading')}</span> : null}
                    {list.slice(0, 2).map((tpl) => (
                        <Button key={tpl.id} size="sm" variant="outline" className="igr:h-7 igr:max-w-40 igr:shrink-0 igr:px-2 igr:text-xs igr:@max-2xl:hidden" onClick={() => pickTemplate(tpl.id)} title={tpl.name}>
                            <FileText aria-hidden className="igr:size-3.5" />
                            <span className="igr:truncate">{tpl.name}</span>
                        </Button>
                    ))}
                    {list.length > 0 ? (
                        <Button size="sm" className="igr:h-7 igr:shrink-0 igr:px-2.5 igr:text-xs" onClick={() => pickTemplate(null)}>
                            <FileText aria-hidden className="igr:size-3.5" />
                            {list.length > 2 ? t('inbox.template.seeAll', { count: list.length }) : t('inbox.template.choose')}
                        </Button>
                    ) : null}
                    {!templates.isPending && list.length === 0 ? (
                        canCreateTemplates(workspace) ? (
                            <Button asChild size="sm" variant="outline" className="igr:h-7 igr:shrink-0 igr:px-2.5 igr:text-xs" title={t('inbox.template.empty')}>
                                <Link to={`/w/${workspace.id}/canales/plantillas-whatsapp`}>{t('inbox.template.create')}</Link>
                            </Button>
                        ) : (
                            <span className="igr:shrink-0 igr:text-xs igr:text-muted-foreground">{t('inbox.template.emptyShort')}</span>
                        )
                    ) : null}
                </div>
                <LazyTemplateDialog
                    key={templateId ?? 'todas'}
                    initialId={templateId}
                    account={c.account}
                    conversationId={c.id}
                    open={dialog === 'template'}
                    onOpenChange={(v) => setDialog(v ? 'template' : null)}
                    onSend={(b) => void send(b, () => setDialog(null))}
                    busy={actions.send.isPending}
                />
            </div>
        );
    }

    const canSend =
        canType && !busy && !recording && !files.uploading && !quick.loading && left >= 0 && (text.trim() !== '' || (!note && (files.files.length > 0 || quick.place !== null)));
    const voiceBlock = voiceBlocked({ note, open, mediaTypes, busy: busy || files.files.length > 0, browser: voiceBrowser });
    const firstFile = files.files[0];
    // «Enviar más tarde» programa un mensaje: con un archivo ya subido o solo el texto.
    const canSchedule = files.files.length <= 1 && !files.uploading && firstFile?.status !== 'failed' && canScheduleDraft({ note, canType, text, hasFile: firstFile !== undefined });

    return (
        <div className="igr:border-t igr:bg-card igr:px-3 igr:pt-2 igr:pb-3 igr:md:px-4">
            <TypingNotice conversationId={c.id} me={me} />
            {block && !note ? <AccountBlockNotice block={block} channel={c.channel} message={c.account?.problem?.message} /> : null}
            {help ? (
                <p className="igr:mb-2 igr:rounded-lg igr:bg-warning/10 igr:px-3 igr:py-2 igr:text-xs igr:text-warning">
                    {t(`inbox.window.${help}`, { until: c.human_agent_until ? formatDate(c.human_agent_until, workspace.locale, workspace.timezone) : '' })}
                </p>
            ) : null}
            {!note ? review.banner : null}
            {suggestion && open && !note && !isReviewSuggestion(c, suggestion) ? (
                <div className="igr:mb-2 igr:rounded-xl igr:border igr:border-primary/20 igr:bg-brand-soft/50 igr:p-3">
                    <p className="igr:mb-1 igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:font-medium igr:text-primary">
                        <Sparkles className="igr:size-3.5" aria-hidden />
                        {t('inbox.composer.suggestionTitle')}
                        {suggestion.flagged ? <span className="igr:font-normal igr:text-warning">· {t('inbox.composer.suggestionFlagged')}</span> : null}
                    </p>
                    <p className="igr:text-[13px] igr:leading-5 igr:whitespace-pre-wrap igr:text-foreground">{suggestion.text}</p>
                    <SuggestionSources sources={suggestion.sources} />
                    <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                        {suggestion.flagged ? null : (
                            <Button size="sm" loading={actions.send.isPending} onClick={() => void send({ type: 'text', text: suggestion.text }, () => doneWith(suggestion))}>
                                <Send aria-hidden />
                                {t('inbox.composer.suggestionSend')}
                            </Button>
                        )}
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => {
                                setText(suggestion.text);
                                doneWith(suggestion);
                            }}
                        >
                            <Pencil aria-hidden />
                            {t('inbox.composer.suggestionEdit')}
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => doneWith(suggestion)}>
                            <X aria-hidden />
                            {t('inbox.composer.suggestionDismiss')}
                        </Button>
                    </div>
                </div>
            ) : null}
            <div
                className={cn(
                    'igr:relative igr:rounded-xl igr:border igr:transition-shadow igr:focus-within:ring-2',
                    instruction
                        ? 'igr:border-violet-300/50 igr:bg-violet-50/50 igr:focus-within:ring-violet-400/25 igr:dark:border-violet-400/20 igr:dark:bg-violet-400/[0.04]'
                        : note
                          ? // Nota interna: un tinte cálido, sin el borde amarillo grueso de antes (0.25.1).
                            'igr:border-amber-300/45 igr:bg-amber-50/45 igr:focus-within:ring-amber-400/20 igr:dark:border-amber-300/15 igr:dark:bg-amber-300/[0.04]'
                          : 'igr:border-input igr:bg-background igr:focus-within:ring-ring/60',
                    dragging && 'igr:ring-2 igr:ring-primary',
                )}
                onDragOver={(e) => {
                    if (canAttach && Array.from(e.dataTransfer.types).includes('Files')) {
                        e.preventDefault();
                        setDragging(true);
                    }
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={onDrop}
            >
                {dragging ? (
                    <div className="igr:pointer-events-none igr:absolute igr:inset-0 igr:z-10 igr:flex igr:items-center igr:justify-center igr:rounded-xl igr:bg-primary/10 igr:text-support igr:font-medium igr:text-primary">
                        {t('inbox.composer.dropHere')}
                    </div>
                ) : null}
                {matches.length > 0 ? (
                    <ul
                        role="listbox"
                        aria-label={t('inbox.composer.quickReplies')}
                        className="igr:absolute igr:bottom-full igr:left-0 igr:z-10 igr:mb-1.5 igr:max-h-[min(20rem,45vh)] igr:w-80 igr:max-w-full igr:overflow-y-auto igr:overscroll-contain igr:rounded-lg igr:border igr:bg-popover igr:shadow-lg"
                    >
                        {matches.map((r, i) => (
                            <li key={r.id} ref={i === highlight ? keepInView : undefined} role="option" aria-selected={i === highlight}>
                                <button
                                    type="button"
                                    className={`igr:block igr:w-full igr:px-3 igr:py-2 igr:text-left igr:text-xs ${i === highlight ? 'igr:bg-accent' : ''}`}
                                    onMouseDown={(e) => {
                                        e.preventDefault();
                                        quick.pick(r);
                                    }}
                                >
                                    <span className="igr:font-medium">/{r.shortcut}</span> · {r.title}
                                    <span className="igr:mt-0.5 igr:block igr:truncate igr:text-muted-foreground">{r.body}</span>
                                    <ReplyExtras reply={r} />
                                </button>
                            </li>
                        ))}
                    </ul>
                ) : null}
                {tabs}
                {quote.quote && !note ? <QuoteBar quote={quote.quote} replies={c.account?.replies ?? false} onCancel={quote.clear} /> : null}
                {!note ? <PendingFiles files={files.files} onRemove={files.remove} /> : null}
                {quick.place && !note ? <PendingPlace place={quick.place} onRemove={quick.clearPlace} /> : null}
                {recording ? (
                    <VoiceRecordingBar elapsed={voice.elapsed} levels={voice.levels} preparing={voice.state === 'preparing'} onCancel={voice.cancel} onReview={voice.review} onSend={voice.send} />
                ) : null}
                <label htmlFor={`inbox-composer-${c.id}`} className="igr:sr-only">
                    {instruction ? t('inbox.instructions.label') : note ? t('inbox.notes.add') : t('inbox.composer.label')}
                </label>
                <textarea
                    ref={textRef}
                    id={`inbox-composer-${c.id}`}
                    rows={1}
                    disabled={!canType}
                    className={cn(
                        'igr:block igr:max-h-48 igr:min-h-11 igr:w-full igr:resize-none igr:bg-transparent igr:px-3 igr:pt-2 igr:pb-1 igr:text-[13.5px] igr:outline-none igr:[field-sizing:content] igr:disabled:opacity-60',
                        recording && 'igr:hidden',
                    )}
                    aria-describedby={instruction ? `inbox-composer-left-${c.id}` : undefined}
                    placeholder={
                        instruction
                            ? t('inbox.instructions.placeholder')
                            : note
                              ? t('inbox.notes.placeholder')
                              : canType
                                ? firstFile
                                    ? t(files.files.every((f) => f.kind === 'audio') ? 'inbox.voice.afterPlaceholder' : 'inbox.composer.captionPlaceholder')
                                    : t('inbox.composer.placeholder')
                                : t(block && block !== 'problem' ? 'inbox.account.placeholder' : 'inbox.composer.placeholderNone')
                    }
                    value={text}
                    onPaste={onPaste}
                    onChange={(e) => {
                        setText(e.target.value);
                        setHighlight(0);
                        if (!note) signalTyping(c.id);
                    }}
                    onKeyDown={(e) => {
                        if (matches.length > 0 && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
                            e.preventDefault();
                            setHighlight((h) => (h + (e.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length);
                        } else if (matches.length > 0 && (e.key === 'Enter' || e.key === 'Tab')) {
                            e.preventDefault();
                            const pick = matches[highlight];
                            if (pick) quick.pick(pick);
                        } else if (sendsOnKey({ ...e, isComposing: e.nativeEvent.isComposing }, enterSends)) {
                            e.preventDefault();
                            if (canSend) submit();
                        }
                    }}
                />
                {/* Siempre una sola línea (0.37.1 en el celular, 0.59.0 también en el escritorio): las herramientas son íconos
                    con su nombre en el tooltip y, si no caben, se deslizan de lado (con la rueda o arrastrando; el borde se
                    desvanece para que se note que hay más); las acciones («La IA sigue», el reloj, el micrófono y «Enviar»)
                    quedan fijas a la derecha. */}
                <div className={cn('igr:flex igr:items-center igr:gap-0.5 igr:px-1.5 igr:pb-1.5', recording && 'igr:hidden')}>
                    <div
                        ref={toolsRef}
                        className={cn(
                            'igr:-my-1 igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-0.5 igr:overflow-x-auto igr:py-1 igr:scrollbar-none',
                            toolsEnd && 'igr:pr-4 igr:[mask-image:linear-gradient(to_right,#000_calc(100%-1.25rem),transparent)]',
                        )}
                    >
                        <EmojiPicker disabled={!canType} onPick={addEmoji} />
                        {!note ? (
                            <>
                                <input
                                    ref={fileRef}
                                    type="file"
                                    multiple
                                    className="igr:hidden"
                                    accept={acceptFor(mediaTypes)}
                                    onChange={(e) => {
                                        attach(Array.from(e.target.files ?? []));
                                        e.target.value = '';
                                    }}
                                />
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    className={TOOL}
                                    disabled={!canAttach || busy}
                                    onClick={() => fileRef.current?.click()}
                                    title={mediaTypes.length === 0 ? t('inbox.composer.noFiles') : t('inbox.composer.attachHelp')}
                                >
                                    <Paperclip aria-hidden />
                                    <span className="igr:sr-only">{t('inbox.composer.attach')}</span>
                                </Button>
                                <QuickReplyMenu replies={replies.data?.data ?? []} disabled={!canType} className={TOOL} onPick={quick.pick} />
                                {c.channel === 'whatsapp' ? (
                                    <Button size="sm" variant="ghost" className={TOOL} onClick={() => pickTemplate(null)} title={t('inbox.composer.template')}>
                                        <FileText aria-hidden />
                                        <span className="igr:sr-only">{t('inbox.composer.template')}</span>
                                    </Button>
                                ) : null}
                                {store ? (
                                    <>
                                        <Button size="sm" variant="ghost" className={TOOL} disabled={!canType} onClick={() => setDialog('product')} title={t('inbox.composer.product')}>
                                            <Package aria-hidden />
                                            <span className="igr:sr-only">{t('inbox.composer.product')}</span>
                                        </Button>
                                        <Button size="sm" variant="ghost" className={TOOL} disabled={!canType} onClick={() => setDialog('coupon')} title={t('inbox.composer.coupon')}>
                                            <TicketPercent aria-hidden />
                                            <span className="igr:sr-only">{t('inbox.composer.coupon')}</span>
                                        </Button>
                                    </>
                                ) : null}
                                {/* Formularios de WhatsApp (0.52.0): agendar, cotizar o calificar dentro del chat (número oficial, ventana abierta). */}
                                {c.account?.forms ? (
                                    <Button size="sm" variant="ghost" className={TOOL} disabled={!open} onClick={() => setDialog('form')} title={t('inbox.forms.button')}>
                                        <ClipboardList aria-hidden />
                                        <span className="igr:sr-only">{t('inbox.forms.button')}</span>
                                    </Button>
                                ) : null}
                                {charges ? (
                                    <Button size="sm" variant="ghost" className={TOOL} disabled={!canType} onClick={() => setDialog('charge')} title={t('payments.card.charge')}>
                                        <CreditCard aria-hidden />
                                        <span className="igr:sr-only">{t('payments.card.charge')}</span>
                                    </Button>
                                ) : null}
                                <Button size="sm" variant="ghost" className={TOOL} disabled={!open} loading={actions.suggest.isPending} onClick={suggest} title={t('inbox.composer.suggest')}>
                                    <Sparkles aria-hidden className="igr:text-primary" />
                                    <span className="igr:sr-only">{t('inbox.composer.suggest')}</span>
                                </Button>
                                <ImproveMenu conversationId={c.id} text={text} onChange={setText} disabled={!canType} />
                            </>
                        ) : null}
                    </div>
                    <div className="igr:flex igr:shrink-0 igr:items-center igr:gap-0.5">
                        {instruction ? (
                            <span id={`inbox-composer-left-${c.id}`} className={cn('igr:px-1 igr:text-[11px] igr:tabular-nums', left < 0 ? 'igr:font-medium igr:text-destructive' : 'igr:text-muted-foreground')} aria-live="polite">
                                {t('inbox.instructions.left', { count: left })}
                            </span>
                        ) : null}
                        {offerKeepAi ? (
                            <button
                                type="button"
                                aria-pressed={keepAi}
                                onClick={() => setKeepAi((v) => !v)}
                                title={t('inbox.composer.keepAiHelp')}
                                className={cn(
                                    'igr:inline-flex igr:h-7 igr:items-center igr:gap-1 igr:rounded-full igr:border igr:px-2 igr:text-[11px] igr:font-medium igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                    keepAi ? 'igr:border-primary/40 igr:bg-brand-soft igr:text-primary' : 'igr:border-border igr:text-muted-foreground igr:hover:bg-muted',
                                )}
                            >
                                <Bot className="igr:size-3.5" aria-hidden />
                                <span className={COMPACT_LABEL}>{t('inbox.composer.keepAi')}</span>
                            </button>
                        ) : null}
                        <span className="igr:hidden igr:text-[11px] igr:text-muted-foreground igr:min-[1800px]:inline">{enterSends ? t('inbox.composer.hint') : t('inbox.composer.hintCtrl')}</span>
                        {!note && canType ? (
                            <Button
                                size="icon"
                                variant="ghost"
                                className="igr:size-8"
                                disabled={!canSchedule}
                                onClick={() => setLaterOpen(true)}
                                aria-label={t('inbox.later.schedule')}
                                title={t('inbox.later.schedule')}
                            >
                                <Clock aria-hidden />
                            </Button>
                        ) : null}
                        {!note && canType ? <VoiceButton blocked={voiceBlock} starting={voice.state === 'starting'} onStart={() => void voice.start()} /> : null}
                        <Button
                            size="sm"
                            variant={note ? 'outline' : 'default'}
                            className="igr:w-8 igr:px-0 igr:sm:w-auto igr:sm:px-3"
                            disabled={!canSend}
                            loading={busy}
                            onClick={submit}
                            title={submitLabel}
                        >
                            {instruction ? <Sparkles aria-hidden /> : note ? <StickyNote aria-hidden /> : <Send aria-hidden />}
                            <span className={COMPACT_LABEL}>{submitLabel}</span>
                        </Button>
                    </div>
                </div>
            </div>
            <LazyTemplateDialog
                key={templateId ?? 'todas'}
                initialId={templateId}
                account={c.account}
                conversationId={c.id}
                open={dialog === 'template'}
                onOpenChange={(v) => {
                    setDialog(v ? 'template' : null);
                    if (!v) setLaterWhen(null);
                }}
                onSend={(b) => {
                    const scheduled = laterWhen ? templateScheduleBody(b, laterWhen) : null;
                    if (!scheduled) return void send(b, () => setDialog(null));
                    later.schedule.mutate(scheduled, {
                        onSuccess: (r) => {
                            toast.success(t('inbox.later.scheduled'), r.message);
                            setLaterWhen(null);
                            setDialog(null);
                        },
                        onError: (e) => toast.error(refusalOf(e)?.message ?? errorMessage(e, t)),
                    });
                }}
                busy={actions.send.isPending || later.schedule.isPending}
            />
            {laterOpen ? (
                <LaterDialog
                    c={c}
                    mode="schedule"
                    draft={{ text, uploadId: firstFile?.upload?.id ?? null, fileName: firstFile?.name ?? null, keepAi: offerKeepAi && keepAi }}
                    onClose={() => setLaterOpen(false)}
                    onScheduled={() => {
                        setText('');
                        files.clear();
                        quote.clear();
                    }}
                    onOfferTemplate={(when) => {
                        setLaterOpen(false);
                        setLaterWhen(when);
                        pickTemplate(null);
                    }}
                />
            ) : null}
            {c.account?.forms ? <LazyChatFormDialog open={dialog === 'form'} onOpenChange={(v) => setDialog(v ? 'form' : null)} conversationId={c.id} /> : null}
            {charges ? <LazyChargeDialog open={dialog === 'charge'} onOpenChange={(v) => setDialog(v ? 'charge' : null)} source={{ kind: 'chat', id: c.id }} provider={null} currency={null} hasChat /> : null}
            {store ? (
                <>
                    <LazyProductDialog conversationId={c.id} photos={sendsPhotos(c.account)} max={pickMax(c.account)} open={dialog === 'product'} onOpenChange={(v) => setDialog(v ? 'product' : null)} onSend={(b) => void send(b, () => setDialog(null))} busy={actions.send.isPending} />
                    <LazyCouponDialog open={dialog === 'coupon'} onOpenChange={(v) => setDialog(v ? 'coupon' : null)} onSend={(b) => void send(b, () => setDialog(null))} busy={actions.send.isPending} />
                </>
            ) : null}
        </div>
    );
}

function ModeTab({ active, onClick, icon: Icon, label, tone }: { active: boolean; onClick: () => void; icon: typeof Send; label: string; tone?: 'note' }) {
    return (
        <button
            type="button"
            role="tab"
            aria-selected={active}
            onClick={onClick}
            className={cn(
                'igr:inline-flex igr:h-7 igr:shrink-0 igr:items-center igr:gap-1.5 igr:rounded-md igr:px-2.5 igr:text-xs igr:font-medium igr:whitespace-nowrap igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                active
                    ? tone === 'note'
                        ? 'igr:bg-amber-100/80 igr:text-amber-900 igr:dark:bg-amber-300/12 igr:dark:text-amber-100'
                        : 'igr:bg-muted igr:text-foreground'
                    : 'igr:text-muted-foreground igr:hover:bg-muted/60 igr:hover:text-foreground',
            )}
        >
            <Icon className="igr:size-3.5" aria-hidden />
            {label}
        </button>
    );
}

/** Con las flechas, la respuesta elegida no se sale de la lista. */
function keepInView(el: HTMLElement | null) {
    if (el && 'scrollIntoView' in el) el.scrollIntoView({ block: 'nearest' });
}

function EmojiPicker({ disabled, onPick }: { disabled: boolean; onPick: (emoji: string) => void }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button size="icon" variant="ghost" className="igr:size-8" disabled={disabled} aria-label={t('inbox.composer.emoji')}>
                    <Smile aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-72 igr:p-2">
                {EMOJI_GROUPS.map((group) => (
                    <div key={group.key} className="igr:mb-1.5 igr:last:mb-0">
                        <p className="igr:px-1 igr:pb-1 igr:text-[11px] igr:font-medium igr:text-muted-foreground">{t(`inbox.emoji.${group.key}`)}</p>
                        <div className="igr:grid igr:grid-cols-8 igr:gap-0.5">
                            {group.emojis.map((emoji) => (
                                <DropdownMenuItem key={emoji} className="igr:flex igr:size-8 igr:items-center igr:justify-center igr:p-0 igr:text-lg" onSelect={() => onPick(emoji)} aria-label={emoji}>
                                    {emoji}
                                </DropdownMenuItem>
                            ))}
                        </div>
                    </div>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Quien hace mensajes puede crear plantillas de WhatsApp (Mensajes › Plantillas). */
function canCreateTemplates(workspace: { abilities: readonly string[] }): boolean {
    return workspace.abilities.includes('manageMarketing');
}
