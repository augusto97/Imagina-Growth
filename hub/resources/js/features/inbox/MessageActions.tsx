import { BookOpenText, Copy, GraduationCap, Loader2, MessageCircleQuestion, MoreHorizontal, Reply, Sparkles, Trash2 } from 'lucide-react';
import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { copyText } from '@/components/ui/copy-field';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import type { AiFix } from '@/features/agent/reply';
import { cn } from '@/lib/cn';
import { useCan } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { keepable, SaveToLead } from '@/features/leads/close/SaveToLead';
import type { AiReplyStart } from './AiReply';
import { toComposerQuote } from './bubble';
import { sendQuoteToComposer } from './chatBus';
import type { ChatMessage } from './types';

/*
 * Lo que se puede hacer con un mensaje (0.84.0): responderlo, copiarlo, pedirle a la IA una respuesta, corregir a la IA,
 * guardarlo como pregunta o borrar el archivo que trae (0.88.0). Con mouse o teclado, una sola barrita al lado de la burbuja; con el dedo, el menú se abre al
 * mantener presionado el mensaje (`useMessageGestures`), como en WhatsApp, y en el último del cliente se deja ver el botón.
 */

const BUTTON =
    'igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:text-muted-foreground igr:outline-none igr:transition-colors igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring';

/** «Responder a este mensaje»: lo cita en el editor (si el editor está a la vista). */
export function ReplyButton({ m, conversationId, className }: { m: ChatMessage; conversationId: string; className?: string }) {
    const { t } = useTranslation();
    const quote = toComposerQuote(m);
    if (quote === null) return null;
    return (
        <button
            type="button"
            onClick={() => sendQuoteToComposer(conversationId, quote)}
            className={cn(BUTTON, className)}
            aria-label={t('inbox.bubble.reply')}
            aria-describedby={`msg-${m.id}`}
            title={t('inbox.bubble.reply')}
        >
            <Reply className="igr:size-4" aria-hidden />
        </button>
    );
}

export function MessageActions({
    m,
    conversationId,
    open,
    onOpenChange,
    latest,
    onSuggest,
    suggestBusy,
    suggesting,
    onSaveQuestion,
    onAiReply,
    aiFix,
    onErase,
}: {
    m: ChatMessage;
    conversationId: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** El último mensaje del cliente: con el dedo, su botón se deja ver. */
    latest: boolean;
    onSuggest?: (() => void) | undefined;
    suggestBusy: boolean;
    suggesting: boolean;
    onSaveQuestion?: (() => void) | undefined;
    /** Solo en una respuesta de la IA (0.87.0): ver en qué se basó o corregirla. */
    onAiReply?: ((start: AiReplyStart) => void) | undefined;
    aiFix: AiFix;
    /** Solo en una foto o un archivo del cliente (0.88.0). */
    onErase?: (() => void) | undefined;
}) {
    const { t } = useTranslation();
    // Lo que se hace al elegir una opción espera a que el menú cierre: si no, el foco vuelve al botón y no al editor.
    const after = useRef<(() => void) | null>(null);
    const quote = toComposerQuote(m);
    const text = m.type === 'revoked' ? null : m.text;
    // La foto o el documento se puede guardar en la venta de esa persona (0.92.0).
    const useLeads = useCan('useLeads');
    const files = useLeads && m.type !== 'revoked' ? keepable(m.attachments) : [];
    // Con mouse, responder y sugerir ya tienen su botón: el menú sale solo si trae algo más.
    const more = Boolean(text) || files.length > 0 || onAiReply !== undefined || onSaveQuestion !== undefined || onErase !== undefined;
    if (quote === null && !more && !onSuggest) return null;
    return (
        <div
            className={cn(
                'igr:flex igr:shrink-0 igr:items-center igr:rounded-full igr:transition-opacity igr:pointer-fine:border igr:pointer-fine:bg-card igr:pointer-fine:p-0.5 igr:pointer-fine:shadow-xs',
                open || suggesting ? 'igr:opacity-100' : 'igr:opacity-0 igr:group-hover:opacity-100 igr:focus-within:opacity-100',
                // Con el dedo, los demás no se ven ni se tocan sin querer (se mantiene presionado el mensaje); un lector de
                // pantalla sí los encuentra y los abre.
                latest ? 'igr:pointer-coarse:opacity-100' : 'igr:pointer-coarse:pointer-events-none',
            )}
        >
            <ReplyButton m={m} conversationId={conversationId} className="igr:pointer-coarse:hidden" />
            {onSuggest ? (
                <button
                    type="button"
                    onClick={onSuggest}
                    disabled={suggestBusy}
                    className={cn(BUTTON, 'igr:text-ai igr:hover:bg-ai-soft igr:hover:text-ai igr:disabled:cursor-wait', suggesting ? '' : 'igr:pointer-coarse:hidden')}
                    aria-label={t('inbox.composer.suggestFor')}
                    aria-describedby={`msg-${m.id}`}
                    title={t('inbox.composer.suggestFor')}
                >
                    {suggesting ? <Loader2 className="igr:size-4 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden /> : <Sparkles className="igr:size-4" aria-hidden />}
                </button>
            ) : null}
            <DropdownMenu open={open} onOpenChange={onOpenChange}>
                <DropdownMenuTrigger asChild>
                    <button
                        type="button"
                        className={cn(BUTTON, 'igr:data-[state=open]:bg-accent igr:data-[state=open]:text-foreground igr:pointer-coarse:size-10', !more && 'igr:pointer-fine:hidden')}
                        aria-label={t('inbox.chat.messageMenu')}
                        aria-describedby={`msg-${m.id}`}
                        title={t('inbox.chat.messageMenu')}
                    >
                        <MoreHorizontal className="igr:size-4" aria-hidden />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    align={m.direction === 'out' ? 'end' : 'start'}
                    onCloseAutoFocus={(e) => {
                        const run = after.current;
                        if (run === null) return;
                        after.current = null;
                        e.preventDefault();
                        run();
                    }}
                >
                    {quote !== null ? (
                        <DropdownMenuItem onSelect={() => (after.current = () => sendQuoteToComposer(conversationId, quote))}>
                            <Reply aria-hidden />
                            {t('inbox.chat.replyShort')}
                        </DropdownMenuItem>
                    ) : null}
                    {onSuggest ? (
                        <DropdownMenuItem disabled={suggestBusy} onSelect={onSuggest}>
                            <Sparkles aria-hidden />
                            {t('inbox.chat.suggestShort')}
                        </DropdownMenuItem>
                    ) : null}
                    {text ? (
                        <DropdownMenuItem
                            onSelect={() => {
                                void copyText(text).then((ok) => (ok ? toast.success(t('inbox.chat.textCopied')) : null));
                            }}
                        >
                            <Copy aria-hidden />
                            {t('inbox.chat.copyText')}
                        </DropdownMenuItem>
                    ) : null}
                    {files.length > 0 ? <SaveToLead attachments={files} /> : null}
                    {onAiReply ? (
                        <>
                            <DropdownMenuItem onSelect={() => (after.current = () => onAiReply('basis'))}>
                                <BookOpenText aria-hidden />
                                {t('agentReply.open.menuBasis')}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => (after.current = () => onAiReply('fix'))}>
                                <GraduationCap aria-hidden />
                                {t(aiFix === null ? 'agentReply.open.menuFix' : 'agentReply.open.menuFixed')}
                            </DropdownMenuItem>
                        </>
                    ) : null}
                    {onSaveQuestion ? (
                        <DropdownMenuItem onSelect={() => (after.current = onSaveQuestion)}>
                            <MessageCircleQuestion aria-hidden />
                            {t('inbox.chat.saveQuestion')}
                        </DropdownMenuItem>
                    ) : null}
                    {onErase ? (
                        <DropdownMenuItem onSelect={() => (after.current = onErase)}>
                            <Trash2 aria-hidden />
                            {t('inboxFile.menu')}
                        </DropdownMenuItem>
                    ) : null}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}
