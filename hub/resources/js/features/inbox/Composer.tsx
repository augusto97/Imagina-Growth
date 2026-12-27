import { Bot, ClipboardList, Clock, CreditCard, FileText, FolderOpen, Lock, MessageSquareText, MoreHorizontal, Package, Paperclip, Pencil, Send, Smile, Sparkles, StickyNote, TicketPercent, X } from 'lucide-react';
import { type ClipboardEvent, type DragEvent, lazy, Suspense, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { useMe } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { HelpTip } from '@/components/ui/help-tip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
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
import { blockedByError } from '@/lib/staleQuery';
import { websCan } from '@/lib/webs';
import { useConversationActions, useInboxTemplates, useQuickReplies } from './api';
import { afterBody, type AfterSend, readAfterSend, setAfterSend, usedAfterSend, withWaits } from './bulk/afterSend';
import { AfterSendLine } from './bulk/AfterSendLine';
import { actionOnly, messageOnly } from './bulk/steps';
import { LoadFailed } from './LoadFailed';
import { QuoteBar, useComposerQuote } from './Bubble';
import { startSendPerf, useComposerPremium } from './ChatPremium';
import { ChatActionDialogs, ChatActionsMenu, useOpenAction, useSlashMenu } from './ChatActionsMenu';
import { type ComposerQuote, useChatActionRequests, useComposerText } from './chatBus';
import { signalTyping } from './chatPresence';
import { PendingFiles, useComposerFiles } from './ComposerFiles';
import { insertAt } from './emoji';
import {
    acceptFor,
    accountBlock,
    clientIdFor,
    composerMode,
    draftFor,
    keepDraft,
    sellsOnline,
    sendsOnKey,
    settleAttempt,
} from './lib';
import { LaterDialog } from './Later';
import { useLibrary, WithFiles } from './LibraryFiles';
import { canScheduleDraft, type LaterWhen, type NotYet, notYetOf, refusalOf, templateScheduleBody, useLaterActions } from './later';
import { useChatPrefs } from './prefs';
import { CloseButton } from './outcomes/CloseButton';
import { isGuest } from './mentions/guest';
import { useNaming } from './mentions/useNaming';
import { mailBody, mailPlan, mailText } from './mail/mailDraft';
import { MailTools, useMailComposer } from './mail/MailComposer';
import { ImproveMenu, TypingNotice } from './Premium';
import { PendingPlace, useQuickReplyPicker } from './QuickReplies';
import { QuickReplyMenu } from './QuickReplyMenu';
import { LazyCouponDialog, LazyProductDialog, LazyTemplateDialog } from './LazySellDialogs';
import { pickMax, sendsPhotos } from './sellPhotos';
import { SendsIn, SendsInStatus } from './SendsIn';
import { sendPlan } from './textParts';
import type { AiSuggestion, ConversationDetail, QuickReplyPlace, SendBody, SendResult } from './types';
import { INSTRUCTION_MAX, instructionLeft } from './understanding';
import { dropUnsent, joinText, keepUnsent, putInComposer, restOf, tellUnsentElsewhere, unsentReason } from './unsent';
import { useComposerHold } from './useComposerHold';
import { browserVoice, mediaSendPlan, voiceBlocked } from './voiceNote';
import { useVoiceRecorder, VoiceButton, VoiceRecordingBar } from './VoiceRecorder';
import { WouldAsk } from './WouldAsk';

type Dialog = 'template' | 'product' | 'coupon' | null;

/** El texto de un botón de la barra que en el celular se ve solo con su ícono (y lo sigue leyendo el lector de pantalla). */
const COMPACT_LABEL = 'igr:sr-only igr:sm:not-sr-only';

/** Una herramienta del editor: solo el ícono, cuadrada (su nombre va en el lector de pantalla y en el tooltip). */
const TOOL = 'igr:size-8 igr:shrink-0 igr:px-0 igr:pointer-coarse:size-10';
/** Las que en el celular van en «Más» (0.84.0): a la vista quedan Acciones, Adjuntar, las respuestas rápidas y la IA. */
const DESKTOP_TOOL = cn(TOOL, 'igr:max-md:hidden');
/** «Acciones» lleva su nombre y, en un chat angosto, solo el ícono. */
const ACTIONS = 'igr:shrink-0 igr:gap-1 igr:px-2 igr:text-caption igr:pointer-coarse:h-10 igr:@max-2xl:w-8 igr:@max-2xl:px-0 igr:@max-2xl:pointer-coarse:w-10';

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
 *
 * 0.79.0: «Acciones» (agendar, pedir datos, cobrar…) va primero en la barra y también sale con `/` al principio
 * (`ChatActionsMenu`); con una en curso, el editor avisa que escribir la detiene.
 *
 * 0.84.0: un texto que no sale se queda en su chat como «No salió», con «Reintentar», «Editar» y «Quitar» (`unsent.ts`),
 * aunque ya se haya abierto otro chat; con el dedo los botones miden 40 px y, en el celular, lo menos usado va en «Más».
 *
 * 0.85.0: un texto que no cabe en un mensaje del canal sale en varios, y se dice antes de enviarlo (`SendsIn`, `sendPlan`); si
 * pasa de los que salen seguidos, no se envía y dice cuánto recortar.
 *
 * 0.87.0: «@» saca un archivo de la biblioteca (`useLibrary`), y una sugerencia de la IA lleva los suyos: «Enviar» los manda
 * después del texto y «Editar» los deja adjuntos.
 *
 * 0.88.0: una respuesta rápida puede además etiquetar, pasar, posponer o cerrar el chat (`bulk/afterSend.ts`): se dice arriba de lo escrito,
 * va con lo último que sale y solo se hace si salió.
 * 0.88.0: en una nota, «@» nombra a un compañero o a un equipo (`useNaming`); un nombre del equipo no le llega al cliente. A quien
 * solo entra al chat porque lo nombraron no se le ofrece lo que es de quien lo lleva (`isGuest`).
 * 0.88.0: lo que se escribe aquí espera 5 o 10 segundos en el hub y se puede deshacer (`useComposerHold`); las plantillas, los
 * productos, los cupones y las acciones no esperan: tienen su propia ventana para revisarlos. Con «No esperar», todo sale como antes.
 *
 * 0.96.0: un correo sale en un solo mensaje, con sus archivos adentro, su formato, «Copia a», la firma y «Ver cómo llega» (`mail/MailComposer.tsx`);
 * Enter siempre hace una línea nueva y sale con ⌘ o Ctrl y Enter. No lleva plantillas ni notas de voz.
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
    const navigate = useNavigate();
    const phone = useMedia(PHONE_QUERY);
    const [draft] = useState(() => draftFor(c.id));
    const [text, setText] = useState(draft.text);
    // Lo escrito ahora mismo, para sumarle algo sin pisarlo.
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
    // La acción del chat que está abierta (0.79.0): la abren el botón, `/` y ⌘K.
    const [action, setAction] = useOpenAction(c);
    useChatActionRequests(c.id, (key) => (isGuest(c) ? undefined : setAction({ key })));
    const [templateId, setTemplateId] = useState<string | null>(null);
    // «Enviar más tarde» (0.32.0, C7): el diálogo de la hora y, si a esa hora la ventana estará cerrada, la plantilla
    // que sale a la misma hora (`laterWhen`).
    const [laterOpen, setLaterOpen] = useState(false);
    const [laterWhen, setLaterWhen] = useState<LaterWhen | null>(null);
    // La plantilla que se quiso enviar y tiene que esperar (0.84.0, C22): por qué, y la hora para programarla.
    const [notYet, setNotYet] = useState<NotYet | null>(null);
    const later = useLaterActions(workspace.id, c.id);
    const [sendingFiles, setSendingFiles] = useState(false);
    const [dragging, setDragging] = useState(false);
    const textRef = useRef<HTMLTextAreaElement>(null);
    const caret = useRef<number | null>(null);
    const fileRef = useRef<HTMLInputElement>(null);
    const sendingRef = useRef(false);
    // Las herramientas en una sola línea que se desliza de lado si no cabe (también con la rueda del mouse), 0.59.0.
    const { ref: toolsRef, end: toolsEnd } = useHorizontalScroll<HTMLDivElement>();
    const guest = isGuest(c);
    const instruction = note && forAi && agentOn && !guest;
    /** Lo escrito pasa a ser una nota para el equipo, no para la IA. */
    const teamNote = () => {
        setForAi(false);
        setNote(true);
    };
    // Nombrar a alguien del equipo (0.88.0): solo en una nota; al pasarla a «Responder» el nombre se quita.
    const naming = useNaming(c, {
        text,
        note,
        forAi: instruction,
        getText: () => latestText.current,
        setText: (value) => {
            latestText.current = value;
            setText(value);
        },
        setNote,
        teamNote,
        selection: () => (textRef.current ? { start: textRef.current.selectionStart, end: textRef.current.selectionEnd } : null),
        focus: (cursor) => {
            const el = textRef.current;
            if (cursor !== undefined && el?.value === latestText.current) el.setSelectionRange(cursor, cursor);
            else caret.current = cursor ?? null;
            window.requestAnimationFrame(() => textRef.current?.focus());
        },
    });
    // El cursor queda después del nombre en cuanto cambia el texto: un instante más tarde, otra letra ya caía en otro sitio.
    useLayoutEffect(() => {
        if (caret.current !== null) textRef.current?.setSelectionRange(caret.current, caret.current);
        caret.current = null;
    }, [text]);
    // «Responder a este mensaje» (0.27.0): la cita llega de la burbuja y sale con el siguiente texto o archivo.
    const quote = useComposerQuote(c.id, () => {
        naming.toReply();
        window.requestAnimationFrame(() => textRef.current?.focus());
    });
    // La sugerencia de la IA que se descartó (por su id): no vuelve a aparecer para ese mensaje.
    const [dismissed, setDismissed] = useState<string | null>(null);
    const suggestion = picked ?? (c.ai_suggestion && c.ai_suggestion.id !== dismissed ? c.ai_suggestion : null);
    const suggestionPlan = useMemo(() => (suggestion ? sendPlan(suggestion.text, c.account) : null), [suggestion, c.account]);
    const doneWith = (s: AiSuggestion) => (picked && s.id === picked.id ? onPickedDone?.() : setDismissed(s.id));
    // En pausa o desconectado no sale nada: el editor se cierra y dice por qué; las notas internas siguen (0.75.0).
    const block = accountBlock(c.account, composerMode(c) === 'template');
    const mode = block === 'paused' || block === 'off' ? 'none' : composerMode(c);
    const open = mode === 'free';
    const canType = note || mode === 'free' || mode === 'human';
    const store = sellsOnline(workspace);
    // El cupón se crea en la tienda: sin una web que pueda (0.95.0), no se ofrece.
    const coupons = store && websCan(workspace, 'coupons');
    // Cobros (0.51.0): con Mercado Pago o Wompi conectado, «Cobrar» manda un enlace de pago o anticipo.
    const charges = workspace.connections?.payments === true;
    const isMail = c.channel === 'email';
    const mediaTypes = c.account?.media_types ?? [];
    // Un archivo sale donde sale un texto: también el de una persona en Messenger e Instagram después de 24 horas (0.87.0).
    const writes = open || mode === 'human';
    const canAttach = !note && writes && mediaTypes.length > 0;
    // Lo que deja grabar el navegador (HTTPS, micrófono y MediaRecorder), una vez.
    const voiceBrowser = useMemo(() => browserVoice(), []);
    const left = instruction ? instructionLeft(text) : INSTRUCTION_MAX;
    const submitLabel = instruction ? t('inbox.instructions.save') : note ? t('inbox.notes.add') : t('inbox.composer.send');
    // «La IA sigue» solo tiene sentido si la IA está respondiendo sola en este chat.
    const offerKeepAi = agentOn && c.ai_mode === 'auto' && !note;
    // Fuera de la ventana de WhatsApp lo único que se puede enviar es una plantilla: se muestran sin abrir nada.
    const templates = useInboxTemplates(workspace.id, mode === 'template' && !note, c.id);
    const help = note || block ? null : mode === 'human' ? 'humanAgentHelp' : mode === 'none' ? `closedHelp_${c.channel}` : null;
    const name = c.contact?.name ?? t('inbox.unknownContact');
    const files = useComposerFiles({ mediaTypes, canAttach, mail: isMail, upload: actions.upload.mutateAsync });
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
    // Sin nada que mandar no hay después: si se borró lo escrito, lo que la respuesta rápida hacía con el chat se va con ella (0.88.0).
    const empty = text.trim() === '' && files.files.length === 0 && quick.place === null;
    useEffect(() => {
        if (empty) setAfterSend(c.id, null);
    }, [c.id, empty]);
    const saved = replies.data?.data;
    const quickReplies = useMemo(() => (guest ? messageOnly(saved ?? []) : (saved ?? [])), [guest, saved]);
    // Las que no llevan mensaje sirven también cuando no se puede escribir.
    const usableReplies = quickReplies.filter((r) => canType || actionOnly(r));
    // En cuántos mensajes sale lo que hay en la caja, con la ubicación de una respuesta rápida, que va aparte.
    const plan = useMemo(() => {
        if (note || !canType) return null;
        if (isMail) return mailPlan(mailText(text.trim(), quick.place), c.account);
        const written = sendPlan(text, c.account, files.files.map((f) => f.kind));
        return quick.place ? { ...written, messages: written.messages + 1 } : written;
    }, [note, canType, text, c.account, files.files, quick.place, isMail]);
    const planId = `inbox-composer-sends-${c.id}`;
    const tooLong = plan !== null && plan.over > 0;
    const slash = useSlashMenu(c, {
        id: `inbox-slash-${c.id}`,
        text,
        note,
        replies: quickReplies,
        onAction: guest
            ? undefined
            : (next) => {
                  setText('');
                  setAction(next);
              },
        onReply: quick.pick,
    });
    // «@» (0.87.0): un archivo de la biblioteca queda adjunto; donde solo se puede escribir, su nombre y el enlace.
    const library = useLibrary(c, {
        id: `inbox-library-${c.id}`,
        text,
        enabled: !note && canType,
        canAttach,
        files,
        getText: () => latestText.current,
        setText: (value) => {
            latestText.current = value;
            setText(value);
        },
        focus: () => window.requestAnimationFrame(() => textRef.current?.focus()),
    });
    // Lo que un correo tiene de más (0.96.0).
    const mail = useMailComposer(c, {
        text,
        latest: latestText,
        setText: (value) => {
            latestText.current = value;
            setText(value);
        },
        field: textRef,
        files: files.files,
        off: note || !canType,
        quoteId: quote.quote?.id ?? null,
    });
    // Con la espera puesta (0.88.0), lo que hay en la caja sale por aquí y se puede deshacer.
    const hold = useComposerHold(c, name, {
        text: latestText,
        setText: (value) => {
            latestText.current = value;
            setText(value);
        },
        files,
        quick,
        quote,
        library,
        after: () => stillAfter(),
        keepAi: offerKeepAi && keepAi,
        note,
        copies: () => (mail.on ? mail.copies() : null),
        clearCopies: mail.clear,
        canWrite: mode === 'free' || mode === 'human',
        reply: () => {
            setNote(false);
            window.requestAnimationFrame(() => textRef.current?.focus());
        },
    });
    // Un texto sale al instante (0.10.3): el editor queda libre para el siguiente mientras el servidor confirma; un
    // archivo, una nota o un diálogo sí esperan.
    const busy = actions.note.isPending || sendingFiles || hold.busy;
    const attach = (chosen: File[]) => {
        void files.add(chosen).then((ready) => (ready ? textRef.current?.focus() : undefined));
    };
    // Una nota de voz grabada en el editor (0.37.0): se sube como cualquier audio, marcada como nota de voz.
    const voice = useVoiceRecorder({
        onDone: ({ file, voice: isVoice, then }) => {
            void files.add([file], isVoice).then((ready) => {
                if (!ready) return;
                if (then !== 'send') {
                    textRef.current?.focus();
                    return;
                }
                const go = () => void (hold.on ? hold.send() : sendFiles());
                if (!holdsName('send', go)) go();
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
        if (mail.on) {
            await sendMail(written);
            sendingRef.current = false;
            setSendingFiles(false);
            return;
        }
        const { place } = quick;
        const keys = files.now().map((f) => f.key);
        const captioned = files.now().find((f) => mediaSendPlan(f.kind, written).caption !== undefined)?.key ?? null;
        const textLater = captioned === null && written !== '';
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
            // Lo que se hace con el chat va en lo último: cerrarlo o pasarlo antes de que salga todo sería otra cosa.
            const last = !textLater && place === null && !files.now().some((f) => f.key !== key && keys.includes(f.key));
            const then = last ? stillAfter() : null;
            const outcome = await send({ type: 'media', upload_id: upload.id, text: key === captioned ? written : undefined, ...quoted }, undefined, undefined, { after: then });
            if (outcome !== 'failed') usedAfterSend(c.id, then);
            if (outcome === 'failed') {
                files.patch(key, { status: 'failed' });
                all = false;
                break;
            }
            files.remove(key);
            quoted = {};
            quote.clear();
            if (key === captioned) clearWritten();
            // Salió sin su texto, que quedó en el chat (0.85.0): los demás esperan aquí.
            if (outcome === 'partly') {
                all = false;
                break;
            }
        }
        sendingRef.current = false;
        setSendingFiles(false);
        if (!all) return;
        if (textLater) {
            clearWritten();
            sendText({ type: 'text', text: written }, place, null);
        } else {
            sendPlace(place);
        }
    };

    /** Un correo con sus archivos (0.96.0) sale entero o se queda en la caja como estaba. */
    const sendMail = async (written: string) => {
        const now = files.now();
        const uploads: string[] = [];
        for (const file of now) {
            const upload = await files.store(file);
            if (upload === null) return;
            uploads.push(upload.id);
        }
        const then = stillAfter();
        const { place } = quick;
        const outcome = await send(mailBody(mailText(written, place), uploads, mail.copies(), quote.quote?.id ?? null), undefined, undefined, { after: then });
        if (outcome === 'failed') return;
        usedAfterSend(c.id, then);
        now.forEach((f) => files.remove(f.key));
        if (latestText.current.trim() === written) setText('');
        quick.clearPlace();
        quote.clear();
        mail.clear();
    };

    /** La ubicación de una respuesta rápida, que siempre es lo último. */
    const sendPlace = (place: QuickReplyPlace | null) => {
        if (!place) return;
        const then = stillAfter();
        quick.clearPlace();
        usedAfterSend(c.id, then);
        const back = () => {
            quick.restorePlace(place);
            if (then !== null) setAfterSend(c.id, then);
        };
        void send({ type: 'location', location: place }, undefined, back, { after: then });
    };
    /** El texto y, si hay, la ubicación detrás. */
    const sendText = (body: Omit<SendBody, 'client_id'>, place: QuickReplyPlace | null, quoted: ComposerQuote | null) => {
        const then = place === null ? stillAfter() : null;
        usedAfterSend(c.id, then);
        void send(body, place ? () => sendPlace(place) : undefined, undefined, { quoted, after: then });
    };

    /** `partly` (0.85.0): salió el primero de sus mensajes y otro no; lo que faltó queda en el chat. */
    const send = async (
        body: Omit<SendBody, 'client_id'>,
        onDone?: () => void,
        onFail?: () => void,
        { quoted = null, after: then = null }: { quoted?: ComposerQuote | null; after?: AfterSend | null } = {},
    ): Promise<'sent' | 'partly' | 'failed'> => {
        const clientId = clientIdFor(c.id, body);
        const keep = offerKeepAi && keepAi;
        const isText = body.type === 'text';
        if (isText) startSendPerf(clientId);
        // Lo mismo que no había salido: su burbuja vuelve a estar saliendo.
        dropUnsent(c.id, clientId);
        let result: SendResult;
        try {
            // Con `mutateAsync` cada envío sabe cómo terminó el suyo, aunque salgan varios seguidos (0.78.0).
            result = await actions.send.mutateAsync({ ...body, ...afterBody(then), client_id: clientId, ...(keep ? { keep_ai: true } : {}) });
        } catch (e) {
            settleAttempt(c.id, body, clientId, e);
            const partly = restOf(e) !== null;
            const reason = isText || partly ? withWaits(unsentReason(e, t), then, t) : unsentReason(e, t);
            // El texto se queda en su chat como «No salió» (0.84.0), aunque ya se haya abierto otro.
            if (isText || partly) keepUnsent(c.id, { clientId, body, keepAi: keep, quote: quoted, after: then }, e, reason);
            const elsewhere = tellUnsentElsewhere(c.id, { t, name, reason, open: () => void navigate(`/w/${workspace.id}/bandeja/${c.id}`) });
            if (partly) {
                setDialog(null);
                return 'partly';
            }
            const waits = elsewhere ? null : notYetOf(e, body);
            if (waits) {
                setNotYet(waits);
                setDialog((d) => d ?? 'template'); // si se cerró mientras salía, vuelve con el motivo
            } else if (!elsewhere && !isText) toast.error(reason);
            // El cupón o el pedido ya quedó creado en la tienda (0.78.0): su código o enlace pasa al editor en vez de perderse.
            const made = isApiError(e) ? (e.body as SendResult | null)?.text : null;
            if ((body.type === 'coupon' || body.type === 'payment_link') && made) {
                putInComposer(c.id, made);
                setDialog(null);
                toast.info(t(`inbox.composer.kept.${body.type}`));
            }
            onFail?.();
            return 'failed';
        }
        settleAttempt(c.id, body, clientId, null);
        onDone?.();
        if (then !== null) quick.tell(result.steps ?? null, true);
        return 'sent';
    };
    /** Guarda la nota y dice a quién se le avisó. Si no se pudo, lo escrito se queda en la caja, como nota. */
    const saveNote = (value: string) =>
        actions.note.mutate(instruction ? { body: value, for_ai: true } : { body: value, ...naming.mentions(value) }, {
            onSuccess: (r) => {
                if (latestText.current.trim() === value) setText('');
                if (instruction) toast.success(t('inbox.instructions.saved'));
                else naming.tell(r);
            },
            onError: (e) => {
                if (!instruction) teamNote();
                toast.error(errorMessage(e, t));
            },
        });
    /** Un nombre del equipo no le llega al cliente (0.88.0): antes de que salga algo escrito, se pregunta. true: se detuvo. */
    const holdsName = (kind: 'send' | 'later', go: () => void) =>
        naming.stops({
            kind,
            rest: files.files.length > 0 || quick.place !== null,
            go: (clean) => {
                latestText.current = clean;
                setText(clean);
                go();
            },
            asNote: () => saveNote(latestText.current.trim()),
        });
    const submit = () => {
        const value = latestText.current.trim();
        if (note) {
            if (value === '' || left < 0) return;
            saveNote(value);
            return;
        }
        if (holdsName('send', submit)) return;
        if (files.files.length > 0) {
            void (hold.on ? hold.send() : sendFiles());
            return;
        }
        // La ubicación de una respuesta rápida sale después del texto o del archivo (o sola), 0.32.0.
        const { place } = quick;
        if (mail.on && !hold.on && place !== null) {
            void sendFiles();
            return;
        }
        if (value === '') {
            if (hold.on) void hold.send();
            else sendPlace(place);
            return;
        }
        // Una respuesta de la IA que espera aprobación y se editó: enviarla la aprueba con este texto (0.22.0).
        if (review.submit(value, () => setText(''))) return;
        if (hold.on) {
            void hold.send();
            return;
        }
        // El texto se ve en el chat apenas se envía y el editor queda vacío; si no sale, se queda en el chat para reintentarlo.
        setText('');
        const quoted = quote.quote;
        quote.clear();
        if (mail.on) {
            const body = mailBody(value, [], mail.copies(), quoted?.id ?? null);
            mail.clear();
            sendText(body, null, quoted);
            return;
        }
        sendText({ type: 'text', text: value, ...(quoted ? { reply_to: quoted.id } : {}) }, place, quoted);
    };
    /** Una sugerencia ocupa la caja; si había algo escrito, se puede recuperar (0.84.0). */
    const placeSuggestion = (value: string) => {
        const before = latestText.current;
        setText(value);
        if (before.trim() !== '' && before.trim() !== value.trim()) toast.undo(t('inbox.composer.suggestedOver'), t('inbox.undo.action'), () => setText(before));
    };
    const suggest = () =>
        actions.suggest.mutate(undefined, {
            onSuccess: (r) => {
                if (r.suggestion) placeSuggestion(r.suggestion);
                else toast.info(t('inbox.composer.noSuggestion'));
                r.files?.forEach((file) => void library.add(file));
                // Lo que no sabe (0.87.0): la sugerencia dice que lo confirma y aquí se ve qué falta.
                if (r.asks && r.asks.length > 0) toast.info(t('inbox.question.wouldAsk', { questions: r.asks.join(' ') }));
                // Lo que pediría permiso para hacer (0.90.0): desde aquí no se hace, le toca a la persona.
                if (r.wants && r.wants.length > 0) toast.info(t('inbox.approval.wouldAsk', { what: r.wants.join(' ') }));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    /** La sugerencia sale como cualquier texto y, detrás, sus archivos (0.87.0). El que no salga queda en la caja para reintentarlo. */
    const sendSuggestion = async (s: AiSuggestion) => {
        if (hold.on) return hold.sendSuggestion(s, () => doneWith(s));
        if (mail.on) return sendMailSuggestion(s);
        doneWith(s);
        const said = await send({ type: 'text', text: s.text });
        for (const file of s.files ?? []) {
            if (said !== 'sent') {
                await library.add(file);
                continue;
            }
            const ready = await library.prepare(file.id).catch((e: unknown) => {
                toast.error(errorMessage(e, t));
                return null;
            });
            if (ready === null) continue;
            const { upload } = ready;
            const outcome = await send(upload ? { type: 'media', upload_id: upload.id } : { type: 'text', text: ready.text });
            if (outcome === 'failed' && upload) await files.addLibrary({ ...upload, id: file.id }, () => Promise.resolve(ready));
        }
    };
    /** En un correo, la sugerencia y sus archivos van juntos (0.96.0). Si uno no se puede preparar, sigue a la vista. */
    const sendMailSuggestion = async (s: AiSuggestion) => {
        try {
            const ready = await Promise.all((s.files ?? []).map((file) => library.prepare(file.id)));
            const links = ready.flatMap((r) => (r.upload ? [] : [r.text]));
            doneWith(s);
            await send({ ...mailBody([s.text, ...links].join('\n\n'), ready.flatMap((r) => (r.upload ? [r.upload.id] : [])), [], null), draft_id: s.id });
        } catch (e) {
            toast.error(errorMessage(e, t));
        }
    };
    // R, N y ⌘J (también desde ⌘K y los avisos del celular), 0.19.0.
    const focusEditor = () => window.requestAnimationFrame(() => textRef.current?.focus());
    useComposerPremium(c, {
        reply: () => {
            naming.toReply();
            focusEditor();
        },
        note: () => {
            naming.toNote();
            focusEditor();
        },
        suggest: () => {
            if (open && !actions.suggest.isPending) suggest();
        },
        // Una respuesta que ya está lista y no se pudo dar en 24 horas (0.87.0).
        template: () => {
            if (c.channel === 'whatsapp' && block !== 'paused' && block !== 'off') pickTemplate(null);
        },
        undoSend: () => void hold.undoLast(),
    });
    const review = useComposerReview(c, { setText, focus: focusEditor });
    // Lo que la respuesta rápida hace con el chat (0.88.0). Lo que se escribe para aprobar una respuesta de la IA sale por su propio
    // camino, sin nada detrás.
    const after = note || review.banner !== null ? null : quick.after;
    const afterId = `inbox-composer-after-${c.id}`;
    /** Lo mismo al enviar: lo pudieron quitar mientras salían los archivos. */
    const stillAfter = () => (after !== null && readAfterSend(c.id) !== null ? after : null);
    // Un texto que llega de afuera (el envío de un pedido, lo que no salió, un cupón ya creado) se suma a lo escrito. Una nota
    // a medias no se toca ni se convierte en respuesta (0.84.0).
    useComposerText(c.id, (value) => {
        if ((note && latestText.current.trim() !== '') || (mode !== 'free' && mode !== 'human')) return false;
        const next = joinText(latestText.current, value);
        setNote(false);
        latestText.current = next;
        setText(next);
        focusEditor();
        return true;
    });
    const pickTemplate = (id: string | null) => {
        setTemplateId(id);
        setDialog('template');
    };
    const addEmoji = (emoji: string) => {
        const el = textRef.current;
        const next = insertAt(text, emoji, el?.selectionStart ?? null, el?.selectionEnd ?? null);
        setText(next.text);
        // Sin tomar el foco: el cuadro de emojis sigue abierto para poner otro.
        window.requestAnimationFrame(() => el?.setSelectionRange(next.cursor, next.cursor));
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

    const closeTemplates = () => {
        setDialog(null);
        setLaterWhen(null);
        setNotYet(null);
    };
    const scheduleTemplate = (body: Omit<SendBody, 'client_id'>, when: LaterWhen) => {
        const scheduled = templateScheduleBody(body, when);
        if (!scheduled) return;
        later.schedule.mutate(scheduled, {
            onSuccess: (r) => {
                toast.success(t('inbox.later.scheduled'), r.message);
                closeTemplates();
            },
            onError: (e) => toast.error(refusalOf(e)?.message ?? errorMessage(e, t)),
        });
    };
    const templateDialog = (
        <LazyTemplateDialog
            key={templateId ?? 'todas'}
            initialId={templateId}
            account={c.account}
            conversationId={c.id}
            open={dialog === 'template'}
            onOpenChange={(v) => (v ? setDialog('template') : closeTemplates())}
            notYet={notYet}
            onSchedule={scheduleTemplate}
            onSend={(b) => (laterWhen ? scheduleTemplate(b, laterWhen) : void send(b, closeTemplates))}
            busy={actions.send.isPending || later.schedule.isPending}
        />
    );

    // Las pestañas en una sola línea, sin cortes (0.25.1): «Solo la ve tu equipo» va en el texto del campo y, en el
    // escritorio, al final de la línea; ya no se parte en dos ni se pega a las pestañas en el celular.
    const tabs = (
        <div
            className={cn('igr:flex igr:items-center igr:gap-1 igr:overflow-x-auto igr:px-1.5 igr:pt-1.5 igr:scrollbar-none', plan?.split ? 'igr:shrink-0' : 'igr:min-w-0 igr:flex-1')}
            role="tablist"
            aria-label={t('inbox.composer.modeLabel')}
        >
            <ModeTab active={!note} onClick={naming.toReply} icon={MessageSquareText} label={t('inbox.composer.reply')} />
            <ModeTab active={note} onClick={naming.toNote} icon={StickyNote} label={t('inbox.composer.note')} tone="note" />
            {note && agentOn && !guest ? (
                <button
                    type="button"
                    aria-pressed={forAi}
                    onClick={() => setForAi((v) => !v)}
                    title={t('inbox.instructions.toggleHelp')}
                    className={cn(
                        'igr:ml-0.5 igr:inline-flex igr:h-7 igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-2 igr:text-caption igr:font-medium igr:whitespace-nowrap igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset igr:pointer-coarse:h-9',
                        forAi ? 'igr:bg-card igr:text-ai igr:shadow-xs' : 'igr:text-muted-foreground igr:hover:bg-muted/60 igr:hover:text-foreground',
                    )}
                >
                    <Sparkles className="igr:size-3.5" aria-hidden />
                    {t('inbox.instructions.toggle')}
                </button>
            ) : null}
            {note ? (
                <span
                    className={cn(
                        'igr:ml-auto igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1 igr:pr-1.5 igr:pl-2 igr:text-caption igr:max-md:hidden',
                        instruction ? 'igr:text-ai' : 'igr:text-muted-foreground',
                    )}
                >
                    <Lock className="igr:size-3 igr:shrink-0" aria-hidden />
                    <span className="igr:truncate">{t(instruction ? 'inbox.instructions.help' : 'inbox.composer.noteHelp')}</span>
                </span>
            ) : null}
        </div>
    );
    // Cerrar al alcance del pulgar, solo en el celular (0.88.0). Con el texto partido en varios, ese sitio dice en cuántos sale; y en una
    // nota, «Para la IA» lo necesita entero.
    const closeButton = (plan?.split && !recording) || (note && agentOn) || guest ? null : <CloseButton c={c} className="igr:mt-1.5 igr:mr-1.5" />;

    if (mode === 'template' && !note) {
        const list = templates.data?.data ?? [];
        return (
            <div className="igr:border-t igr:bg-card igr:px-3 igr:pt-1.5 igr:pb-2.5 igr:md:px-4">
                <div className="igr:-mx-1.5 igr:mb-1.5 igr:flex igr:items-end">
                    {tabs}
                    {closeButton}
                    {/* 0.88.0: las respuestas rápidas que no llevan mensaje sirven igual. Aquí arriba, para no quitarle sitio al aviso. */}
                    {usableReplies.length > 0 ? <QuickReplyMenu replies={usableReplies} disabled={quick.loading} hint={t('inboxBulk.reply.closedHint')} className={cn(TOOL, 'igr:mr-3')} onPick={quick.pick} /> : null}
                </div>
                {/* Ventana cerrada (0.59.0): una sola línea con qué pasa, el porqué en el «?» y las plantillas a un clic; antes,
                    un recuadro de tres renglones que le quitaba unos 150 px a los mensajes. */}
                <div className="igr:flex igr:min-h-11 igr:items-center igr:gap-2 igr:rounded-xl igr:border igr:border-warning-line igr:bg-warning-soft igr:py-1.5 igr:pr-1.5 igr:pl-3">
                    <Clock className="igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    <p className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium igr:text-foreground" title={t('inbox.window.closedTitle', { name })}>
                        {t('inbox.window.closedShort')}
                    </p>
                    <HelpTip content={`${t('inbox.window.closedTitle', { name })}. ${t('inbox.window.closedHelp')}`} label={t('inbox.window.explainLabel')} />
                    {templates.isPending ? <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{t('inbox.template.loading')}</span> : null}
                    {list.slice(0, 2).map((tpl) => (
                        <Button key={tpl.id} size="sm" variant="outline" className="igr:max-w-40 igr:shrink-0 igr:px-2 igr:text-caption igr:pointer-coarse:h-10 igr:@max-2xl:hidden" onClick={() => pickTemplate(tpl.id)} title={tpl.name}>
                            <FileText aria-hidden className="igr:size-3.5" />
                            <span className="igr:truncate">{tpl.name}</span>
                        </Button>
                    ))}
                    {list.length > 0 ? (
                        <Button size="sm" className="igr:shrink-0 igr:px-2.5 igr:text-caption igr:pointer-coarse:h-10" onClick={() => pickTemplate(null)}>
                            <FileText aria-hidden className="igr:size-3.5" />
                            {list.length > 2 ? t('inbox.template.seeAll', { count: list.length }) : t('inbox.template.choose')}
                        </Button>
                    ) : null}
                    {blockedByError(templates) ? (
                        <LoadFailed text={t('inbox.template.failed')} onRetry={() => void templates.refetch()} className="igr:shrink-0 igr:text-caption" />
                    ) : !templates.isPending && list.length === 0 ? (
                        canCreateTemplates(workspace) ? (
                            <Button asChild size="sm" variant="outline" className="igr:shrink-0 igr:px-2.5 igr:text-caption igr:pointer-coarse:h-10" title={t('inbox.template.empty')}>
                                <Link to={`/w/${workspace.id}/canales/plantillas-whatsapp`}>{t('inbox.template.create')}</Link>
                            </Button>
                        ) : (
                            <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{t('inbox.template.emptyShort')}</span>
                        )
                    ) : null}
                    {/* 0.79.0: aquí las acciones salen en gris y dicen qué hacer primero. */}
                    {guest ? null : <ChatActionsMenu c={c} className={ACTIONS} onPick={setAction} />}
                </div>
                {templateDialog}
                <ChatActionDialogs c={c} action={action} onChange={setAction} />
            </div>
        );
    }

    const canSend =
        canType && mail.ready && !busy && !recording && !files.uploading && !quick.loading && !library.loading && !naming.loading && left >= 0 && !tooLong && (text.trim() !== '' || (!note && (files.files.length > 0 || quick.place !== null)));
    const voiceBlock = voiceBlocked({ note, open: writes, mediaTypes, busy: busy || files.files.length > 0, browser: voiceBrowser });
    const firstFile = files.files[0];
    // «Enviar más tarde» programa un mensaje: con un archivo ya subido o solo el texto.
    const canSchedule = !tooLong && mail.ready && (mail.on || files.files.length <= 1) && !files.uploading && files.files.every((f) => f.status !== 'failed') && canScheduleDraft({ note, canType, text, hasFile: firstFile !== undefined });
    const scheduleIt = () => {
        if (!holdsName('later', () => setLaterOpen(true))) setLaterOpen(true);
    };
    // En el celular (0.84.0): lo menos usado va con su nombre en «Más», en vez de una fila de íconos que se desliza.
    const extras: { key: string; icon: typeof Send; label: string; disabled: boolean; run: () => void }[] = [
        ...mail.tools.map((tool) => ({ ...tool, disabled: !canType })),
        ...(c.channel === 'whatsapp' ? [{ key: 'template', icon: FileText, label: t('inbox.composer.template'), disabled: false, run: () => pickTemplate(null) }] : []),
        ...(store
            ? [{ key: 'product', icon: Package, label: t('inbox.composer.product'), disabled: !canType, run: () => setDialog('product') }]
            : []),
        ...(coupons
            ? [{ key: 'coupon', icon: TicketPercent, label: t('inbox.composer.coupon'), disabled: !canType, run: () => setDialog('coupon') }]
            : []),
        ...(library.offered
            ? [
                  {
                      key: 'library',
                      icon: FolderOpen,
                      label: t('inbox.composer.library.more'),
                      disabled: false,
                      run: () => setText((now) => (now === '' || /\s$/.test(now) ? `${now}@` : `${now} @`)),
                  },
              ]
            : []),
    ];

    return (
        <div className="igr:border-t igr:bg-card igr:px-3 igr:pt-2 igr:pb-3 igr:md:px-4">
            <TypingNotice conversationId={c.id} me={me} />
            {block && !note ? <AccountBlockNotice block={block} channel={c.channel} message={c.account?.problem?.message} /> : null}
            {help ? (
                <p className="igr:mb-2 igr:rounded-lg igr:bg-warning-soft igr:px-3 igr:py-2 igr:text-support igr:text-warning">
                    {t(`inbox.window.${help}`, { until: c.human_agent_until ? formatDate(c.human_agent_until, workspace.locale, workspace.timezone) : '' })}
                </p>
            ) : null}
            {block ? null : mail.notice}
            {!note ? review.banner : null}
            {suggestion && open && !note && !isReviewSuggestion(c, suggestion) ? (
                <div className="igr:mb-2 igr:rounded-xl igr:border igr:border-ai-line igr:bg-ai-soft igr:p-3">
                    <p className="igr:mb-1 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-ai">
                        <Sparkles className="igr:size-3.5 igr:text-ai-icon" aria-hidden />
                        {t('inbox.composer.suggestionTitle')}
                        {suggestion.flagged ? <span className="igr:font-normal igr:text-warning">· {t('inbox.composer.suggestionFlagged')}</span> : null}
                    </p>
                    {/* Una larga se desliza adentro: en el celular dejaba los botones y la caja fuera de la pantalla. */}
                    <p className="igr:max-h-40 igr:overflow-y-auto igr:text-support igr:break-words igr:whitespace-pre-wrap igr:text-foreground">{suggestion.text}</p>
                    <WithFiles files={suggestion.files} className="igr:mt-2" />
                    <SuggestionSources sources={suggestion.sources} />
                    <WouldAsk asks={suggestion.asks} wants={suggestion.wants} />
                    <SendsIn plan={suggestionPlan} className="igr:mt-1.5 igr:block" />
                    <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                        {suggestion.flagged ? null : (
                            <Button
                                size="sm"
                                className="igr:pointer-coarse:h-10"
                                disabled={(suggestionPlan?.over ?? 0) > 0}
                                loading={hold.busy}
                                // Sale como cualquier texto: si no llega, se queda en el chat para reintentarlo.
                                onClick={() => void sendSuggestion(suggestion)}
                            >
                                <Send aria-hidden />
                                {t('inbox.composer.suggestionSend')}
                            </Button>
                        )}
                        <Button
                            size="sm"
                            variant="outline"
                            className="igr:pointer-coarse:h-10"
                            onClick={() => {
                                placeSuggestion(suggestion.text);
                                suggestion.files?.forEach((file) => void library.add(file));
                                doneWith(suggestion);
                            }}
                        >
                            <Pencil aria-hidden />
                            {t('inbox.composer.suggestionEdit')}
                        </Button>
                        <Button size="sm" variant="ghost" className="igr:pointer-coarse:h-10" onClick={() => doneWith(suggestion)}>
                            <X aria-hidden />
                            {t('inbox.composer.suggestionDismiss')}
                        </Button>
                    </div>
                </div>
            ) : null}
            <div
                className={cn(
                    'igr:relative igr:rounded-xl igr:border igr:shadow-xs igr:transition-[border-color,box-shadow] igr:focus-within:ring-4',
                    instruction
                        ? 'igr:border-ai-line igr:bg-ai-soft igr:focus-within:border-ai-icon igr:focus-within:ring-ai-icon/15'
                        : note
                          ? 'igr:border-warning-line igr:bg-warning-soft igr:focus-within:border-warning-icon igr:focus-within:ring-warning-icon/15'
                          : 'igr:border-border igr:bg-card igr:hover:border-input igr:focus-within:border-ring igr:focus-within:ring-ring/15',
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
                {slash.list}
                {library.list}
                {naming.list}
                {/* En cuántos mensajes sale va al final de las pestañas (0.85.0): aparece sin mover la caja ni las herramientas. En un
                    celular angosto va en dos renglones, para no tapar «Nota interna». */}
                <div className="igr:flex igr:items-center">
                    {tabs}
                    {recording ? null : <SendsIn plan={plan} id={planId} short={phone} className="igr:min-w-0 igr:flex-1 igr:pt-1.5 igr:pr-3 igr:text-right" />}
                    {closeButton}
                </div>
                <SendsInStatus plan={recording ? null : plan} />
                {mail.head}
                {quote.quote && !note ? <QuoteBar quote={quote.quote} replies={c.account?.replies ?? false} onCancel={quote.clear} /> : null}
                {!note ? <PendingFiles files={files.files} onRemove={files.remove} together={mail.on} /> : null}
                {quick.place && !note ? <PendingPlace place={quick.place} onRemove={quick.clearPlace} /> : null}
                {after ? (
                    <AfterSendLine
                        id={afterId}
                        after={after}
                        onSkip={() => {
                            setAfterSend(c.id, null);
                            focusEditor();
                        }}
                    />
                ) : null}
                {c.task?.status === 'running' && !note ? <p className="igr:px-3 igr:pt-1.5 igr:text-caption igr:text-muted-foreground">{t('chatActions.bar.composer')}</p> : null}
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
                        'igr:block igr:max-h-48 igr:min-h-11 igr:w-full igr:resize-none igr:bg-transparent igr:px-3 igr:pt-2 igr:pb-1 igr:text-body igr:outline-none igr:max-sm:text-base igr:[field-sizing:content] igr:disabled:opacity-60',
                        recording && 'igr:hidden',
                        // Un correo se escribe con más espacio (0.96.0).
                        mail.on && !note && 'igr:max-h-[40dvh] igr:min-h-28 igr:md:min-h-36',
                    )}
                    aria-describedby={(instruction ? [`inbox-composer-left-${c.id}`] : [...(plan?.split ? [planId] : []), ...(after ? [afterId] : [])]).join(' ') || undefined}
                    aria-invalid={tooLong || undefined}
                    {...slash.field}
                    {...library.field}
                    {...naming.field}
                    placeholder={
                        instruction
                            ? t('inbox.instructions.placeholder')
                            : note
                              ? t(!naming.offered ? 'inbox.notes.placeholder' : phone ? 'named.placeholderShort' : 'named.placeholder')
                              : canType
                                ? firstFile
                                    ? t(mail.on ? 'inboxEmail.reply.placeholder' : files.files.every((f) => f.kind === 'audio') ? 'inbox.voice.afterPlaceholder' : 'inbox.composer.captionPlaceholder')
                                    : t(mail.on ? 'inboxEmail.reply.placeholder' : phone ? 'inbox.composer.placeholderShort' : library.offered ? 'inbox.composer.library.placeholder' : 'inbox.composer.placeholder')
                                : t(block && block !== 'problem' ? 'inbox.account.placeholder' : 'inbox.composer.placeholderNone')
                    }
                    value={text}
                    onPaste={onPaste}
                    onChange={(e) => {
                        setText(e.target.value);
                        naming.track(e.target);
                        if (!note) signalTyping(c.id);
                    }}
                    onKeyDown={(e) => {
                        if (slash.onKey(e.key) || library.onKey(e.key) || naming.onKey(e.key)) {
                            e.preventDefault();
                        } else if (mail.onKey(e)) {
                            e.preventDefault();
                        } else if (sendsOnKey({ ...e, isComposing: e.nativeEvent.isComposing }, enterSends && (!mail.on || note))) {
                            e.preventDefault();
                            if (canSend) submit();
                        } else if (e.key === 'Escape' && !e.nativeEvent.isComposing) {
                            // Escape sale de la caja (0.84.0): el foco vuelve a su chat en la lista y J, K y los demás atajos sirven.
                            e.preventDefault();
                            e.currentTarget.blur();
                            document.getElementById(`chat-row-${c.id}`)?.focus();
                        }
                    }}
                />
                {recording ? null : naming.line}
                {mail.foot}
                {/* Siempre una sola línea (0.37.1 en el celular, 0.59.0 también en el escritorio): las herramientas son íconos
                    con su nombre en el tooltip y, si no caben, se deslizan de lado (con la rueda o arrastrando; el borde se
                    desvanece para que se note que hay más); las acciones («La IA sigue», el reloj, el micrófono y «Enviar»)
                    quedan fijas a la derecha. */}
                <div className={cn('igr:flex igr:items-center igr:gap-0.5 igr:px-1.5 igr:pb-1.5 igr:max-md:gap-0 igr:max-md:px-1 igr:max-md:pb-1', recording && 'igr:hidden')}>
                    <div
                        ref={toolsRef}
                        className={cn(
                            'igr:-my-1 igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-0.5 igr:overflow-x-auto igr:py-1 igr:scrollbar-none igr:max-md:gap-0',
                            toolsEnd && 'igr:pr-4 igr:[mask-image:linear-gradient(to_right,#000_calc(100%-1.25rem),transparent)]',
                        )}
                    >
                        {note || guest ? null : <ChatActionsMenu c={c} className={ACTIONS} onPick={setAction} />}
                        {naming.button}
                        {/* En el celular los emojis están en el teclado. */}
                        <EmojiPicker disabled={!canType} onPick={addEmoji} onClose={focusEditor} className="igr:max-md:hidden" />
                        {!note ? (
                            <>
                                <input
                                    ref={fileRef}
                                    type="file"
                                    multiple
                                    className="igr:hidden"
                                    accept={acceptFor(mediaTypes, mail.on)}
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
                                    title={mediaTypes.length === 0 ? t('inbox.composer.noFiles') : [t('inbox.composer.attachHelp'), ...(library.offered ? [t('inbox.composer.library.hint')] : [])].join(' ')}
                                >
                                    <Paperclip aria-hidden />
                                    <span className="igr:sr-only">{t('inbox.composer.attach')}</span>
                                </Button>
                                <QuickReplyMenu replies={usableReplies} disabled={!canType && usableReplies.length === 0} className={TOOL} onPick={quick.pick} />
                                <MailTools tools={mail.tools} disabled={!canType} className={DESKTOP_TOOL} />
                                {c.channel === 'whatsapp' ? (
                                    <Button size="sm" variant="ghost" className={DESKTOP_TOOL} onClick={() => pickTemplate(null)} title={t('inbox.composer.template')}>
                                        <FileText aria-hidden />
                                        <span className="igr:sr-only">{t('inbox.composer.template')}</span>
                                    </Button>
                                ) : null}
                                {store ? (
                                    <Button size="sm" variant="ghost" className={DESKTOP_TOOL} disabled={!canType} onClick={() => setDialog('product')} title={t('inbox.composer.product')}>
                                        <Package aria-hidden />
                                        <span className="igr:sr-only">{t('inbox.composer.product')}</span>
                                    </Button>
                                ) : null}
                                {coupons ? (
                                    <Button size="sm" variant="ghost" className={DESKTOP_TOOL} disabled={!canType} onClick={() => setDialog('coupon')} title={t('inbox.composer.coupon')}>
                                        <TicketPercent aria-hidden />
                                        <span className="igr:sr-only">{t('inbox.composer.coupon')}</span>
                                    </Button>
                                ) : null}
                                {/* Formularios de WhatsApp (0.52.0): agendar, cotizar o calificar dentro del chat (número oficial, ventana abierta). */}
                                {c.account?.forms ? (
                                    <Button size="sm" variant="ghost" className={DESKTOP_TOOL} disabled={!open} onClick={() => setAction({ key: 'form' })} title={t('inbox.forms.button')}>
                                        <ClipboardList aria-hidden />
                                        <span className="igr:sr-only">{t('inbox.forms.button')}</span>
                                    </Button>
                                ) : null}
                                {charges && !guest ? (
                                    <Button size="sm" variant="ghost" className={DESKTOP_TOOL} disabled={!canType} onClick={() => setAction({ key: 'charge' })} title={t('payments.card.charge')}>
                                        <CreditCard aria-hidden />
                                        <span className="igr:sr-only">{t('payments.card.charge')}</span>
                                    </Button>
                                ) : null}
                                {/* En el celular, un solo botón de la IA: sugerir con la caja vacía, mejorar con algo escrito. */}
                                <Button size="sm" variant="ghost" className={cn(TOOL, text.trim() !== '' && 'igr:max-md:hidden')} disabled={!open} loading={actions.suggest.isPending} onClick={suggest} title={t('inbox.composer.suggest')}>
                                    <Sparkles aria-hidden className="igr:text-ai-icon" />
                                    <span className="igr:sr-only">{t('inbox.composer.suggest')}</span>
                                </Button>
                                <ImproveMenu conversationId={c.id} text={text} onChange={setText} disabled={!canType} className={cn('igr:pointer-coarse:size-10', text.trim() === '' && 'igr:max-md:hidden')} />
                                {extras.length > 0 ? (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button size="sm" variant="ghost" className={cn(TOOL, 'igr:md:hidden')} title={t('inbox.composer.more')}>
                                                <MoreHorizontal aria-hidden />
                                                <span className="igr:sr-only">{t('inbox.composer.more')}</span>
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="start"
                                            collisionPadding={8}
                                            onCloseAutoFocus={(e) => {
                                                // «Un archivo de la biblioteca» abre la lista de «@»: se sigue en la caja.
                                                if (library.list === null) return;
                                                e.preventDefault();
                                                focusEditor();
                                            }}
                                        >
                                            {extras.map(({ key, icon: Icon, label, disabled, run }) => (
                                                <DropdownMenuItem key={key} disabled={disabled} onSelect={run}>
                                                    <Icon aria-hidden />
                                                    {label}
                                                </DropdownMenuItem>
                                            ))}
                                            {canType ? (
                                                <DropdownMenuItem disabled={!canSchedule} onSelect={scheduleIt}>
                                                    <Clock aria-hidden />
                                                    {t('inbox.later.schedule')}
                                                </DropdownMenuItem>
                                            ) : null}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                ) : null}
                            </>
                        ) : null}
                    </div>
                    <div className="igr:flex igr:shrink-0 igr:items-center igr:gap-0.5">
                        {instruction ? (
                            <span id={`inbox-composer-left-${c.id}`} className={cn('igr:px-1 igr:text-caption igr:tabular-nums', left < 0 ? 'igr:font-medium igr:text-destructive' : 'igr:text-muted-foreground')} aria-live="polite">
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
                                    'igr:inline-flex igr:h-8 igr:items-center igr:justify-center igr:gap-1 igr:rounded-full igr:border igr:px-2.5 igr:text-caption igr:font-medium igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:h-10 igr:pointer-coarse:min-w-10',
                                    keepAi ? 'igr:border-ai-line igr:bg-ai-soft igr:text-ai' : 'igr:border-border igr:text-muted-foreground igr:hover:bg-muted',
                                )}
                            >
                                <Bot className="igr:size-3.5" aria-hidden />
                                <span className={COMPACT_LABEL}>{t('inbox.composer.keepAi')}</span>
                            </button>
                        ) : null}
                        <span className="igr:hidden igr:text-caption igr:text-muted-foreground igr:min-[1800px]:inline">{enterSends && (!mail.on || note) ? t('inbox.composer.hint') : t('inbox.composer.hintCtrl')}</span>
                        {!note && canType ? (
                            <Button
                                size="icon"
                                variant="ghost"
                                className={cn('igr:size-8 igr:pointer-coarse:size-10', extras.length > 0 && 'igr:max-md:hidden')}
                                disabled={!canSchedule}
                                onClick={scheduleIt}
                                aria-label={t('inbox.later.schedule')}
                                title={t('inbox.later.schedule')}
                            >
                                <Clock aria-hidden />
                            </Button>
                        ) : null}
                        {!note && canType && !mail.on ? <VoiceButton blocked={voiceBlock} starting={voice.state === 'starting'} onStart={() => void voice.start()} /> : null}
                        <Button
                            size="sm"
                            variant={note ? 'outline' : 'default'}
                            className="igr:w-8 igr:px-0 igr:sm:w-auto igr:sm:px-3 igr:pointer-coarse:h-10 igr:max-sm:pointer-coarse:w-10"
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
            {templateDialog}
            {mail.dialogs}
            {naming.dialog}
            {laterOpen ? (
                <LaterDialog
                    c={c}
                    mode="schedule"
                    draft={{ text, uploadId: firstFile?.upload?.id ?? null, fileName: firstFile?.name ?? null, fileKind: firstFile?.kind ?? null, keepAi: offerKeepAi && keepAi, after, ...(mail.on ? { more: files.files.slice(1).flatMap((f) => (f.upload ? [f.upload.id] : [])), cc: mail.cc } : {}) }}
                    onClose={() => setLaterOpen(false)}
                    onScheduled={() => {
                        setText('');
                        files.clear();
                        quote.clear();
                        mail.clear();
                        usedAfterSend(c.id, after);
                    }}
                    onOfferTemplate={(when) => {
                        setLaterOpen(false);
                        setLaterWhen(when);
                        pickTemplate(null);
                    }}
                />
            ) : null}
            <ChatActionDialogs c={c} action={action} onChange={setAction} />
            {store ? (
                <LazyProductDialog conversationId={c.id} photos={sendsPhotos(c.account)} max={pickMax(c.account)} open={dialog === 'product'} onOpenChange={(v) => setDialog(v ? 'product' : null)} onSend={(b) => void send(b, () => setDialog(null))} busy={actions.send.isPending} />
            ) : null}
            {coupons ? <LazyCouponDialog open={dialog === 'coupon'} onOpenChange={(v) => setDialog(v ? 'coupon' : null)} onSend={(b) => void send(b, () => setDialog(null))} busy={actions.send.isPending} /> : null}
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
                'igr:inline-flex igr:h-7 igr:shrink-0 igr:items-center igr:gap-1.5 igr:rounded-md igr:px-2.5 igr:text-caption igr:font-medium igr:whitespace-nowrap igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset igr:pointer-coarse:h-9',
                active
                    ? tone === 'note'
                        ? 'igr:bg-card igr:text-warning igr:shadow-xs'
                        : 'igr:bg-muted igr:text-foreground'
                    : 'igr:text-muted-foreground igr:hover:bg-muted/60 igr:hover:text-foreground',
            )}
        >
            <Icon className="igr:size-3.5" aria-hidden />
            {label}
        </button>
    );
}

/** El catálogo pesa: se baja la primera vez que se abre. */
const EmojiPanel = lazy(() => import('./EmojiPanel').then((m) => ({ default: m.EmojiPanel })));

function EmojiPicker({ disabled, onPick, onClose, className }: { disabled: boolean; onPick: (emoji: string) => void; onClose: () => void; className?: string }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild aria-haspopup="dialog">
                <Button size="icon" variant="ghost" className={cn('igr:size-8 igr:shrink-0 igr:pointer-coarse:size-10', className)} disabled={disabled} aria-label={t('inbox.composer.emoji')}>
                    <Smile aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            {/* Es un cuadro con buscador, no un menú: las teclas son suyas (salvo Escape) y al cerrarlo se sigue escribiendo. */}
            <DropdownMenuContent
                align="start"
                role="dialog"
                aria-label={t('inbox.composer.emoji')}
                className="igr:w-[20.5rem] igr:max-w-[calc(100vw-1rem)] igr:p-2"
                collisionPadding={8}
                onCloseAutoFocus={(e) => {
                    e.preventDefault();
                    onClose();
                }}
            >
                <div onKeyDown={(e) => (e.key === 'Escape' ? undefined : e.stopPropagation())}>
                    <Suspense fallback={<div className="igr:flex igr:h-80 igr:items-center igr:justify-center igr:text-caption igr:text-muted-foreground">{t('common.loading')}</div>}>
                        <EmojiPanel onPick={onPick} />
                    </Suspense>
                </div>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Quien hace mensajes puede crear plantillas de WhatsApp (Mensajes › Plantillas). */
function canCreateTemplates(workspace: { abilities: readonly string[] }): boolean {
    return workspace.abilities.includes('manageMarketing');
}
