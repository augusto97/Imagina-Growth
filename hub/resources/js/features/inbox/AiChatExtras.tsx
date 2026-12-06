import { AlertTriangle, Hand, ShoppingCart, Sparkles, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useContactPanel, useConversationActions } from './api';
import type { ConversationDetail, SuggestionSource } from './types';
import { headerCart, noReplyFix, sourcesLine, waitingMinutes } from './understanding';

/*
 * Lo nuevo de la barra de la IA y del encabezado del chat (0.16.0): «La IA no respondió» con el motivo y «Tomar el
 * chat», las instrucciones para la IA que rigen en el chat con «Quitar», el carrito activo del cliente y las fuentes de
 * una sugerencia («Según: …»).
 */

/** El cliente escribió y la IA no respondió (`ai_status.no_reply`): por qué, desde cuándo y qué hacer. */
export function NoReplyNotice({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const noReply = c.ai_status?.no_reply;
    if (!noReply) return null;
    const fix = noReplyFix(noReply.reason);
    const minutes = waitingMinutes(noReply.since);
    return (
        <div className="igr:flex igr:w-full igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5 igr:rounded-lg igr:border igr:border-warning/30 igr:bg-warning/8 igr:px-3 igr:py-1.5" role="alert">
            <AlertTriangle className="igr:size-4 igr:shrink-0 igr:text-warning" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:text-xs">
                <p className="igr:font-medium igr:text-foreground">
                    {t('inbox.noReply.title')}
                    {minutes > 0 ? <span className="igr:font-normal igr:text-muted-foreground"> · {t('inbox.noReply.waiting', { count: minutes })}</span> : null}
                </p>
                <p className="igr:text-muted-foreground">{t(`inbox.noReply.reasons.${noReply.reason}`)}</p>
            </div>
            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                <Button size="sm" disabled={actions.take.isPending} onClick={() => actions.take.mutate(undefined, { onError: (e) => toast.error(errorMessage(e, t)) })}>
                    <Hand aria-hidden />
                    {t('inbox.aiBar.take')}
                </Button>
                {fix ? (
                    <Button size="sm" variant="outline" asChild>
                        <Link to={`/w/${workspace.id}/${fix === 'billing' ? 'facturacion' : 'bandeja/agente'}`}>{t(`inbox.noReply.fix.${fix}`)}</Link>
                    </Button>
                ) : null}
            </div>
        </div>
    );
}

/** Las instrucciones para la IA que rigen en este chat, cada una con «Quitar». */
export function ActiveInstructions({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const list = c.ai_instructions ?? [];
    if (list.length === 0) return null;
    return (
        <ul className="igr:w-full igr:space-y-1" aria-label={t('inbox.instructions.listLabel')}>
            {list.map((i) => (
                <li key={i.id} className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:border igr:border-violet-300/50 igr:bg-card igr:px-2.5 igr:py-1.5 igr:text-xs igr:dark:border-violet-400/25">
                    <Sparkles className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-violet-600 igr:dark:text-violet-300" aria-hidden />
                    <p className="igr:min-w-0 igr:flex-1 igr:break-words">
                        <span className="igr:font-medium igr:text-muted-foreground">{t('inbox.instructions.label')} </span>
                        {i.body}
                    </p>
                    <button
                        type="button"
                        disabled={actions.clearInstruction.isPending}
                        onClick={() =>
                            actions.clearInstruction.mutate(i.id, {
                                onSuccess: () => toast.success(t('inbox.instructions.removed')),
                                onError: (e) => toast.error(errorMessage(e, t)),
                            })
                        }
                        className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:py-0.5 igr:font-medium igr:text-muted-foreground igr:outline-none igr:hover:bg-muted igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                    >
                        <X className="igr:size-3" aria-hidden />
                        {t('inbox.instructions.remove')}
                    </button>
                </li>
            ))}
        </ul>
    );
}

/** El carrito activo o abandonado del cliente, a la vista en el encabezado del chat (solo si vende en línea). */
export function HeaderCart({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const cart = headerCart(useContactPanel(workspace.id, conversationId).data);
    if (!cart) return null;
    const total = formatMoney(cart.subtotal, cart.currency ?? workspace.currency, workspace.locale);
    const abandoned = cart.status === 'abandoned';
    return (
        <span
            className={cn(
                'igr:inline-flex igr:max-w-full igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-full igr:border igr:px-2 igr:py-0.5 igr:text-[11px] igr:font-medium',
                abandoned ? 'igr:border-warning/40 igr:bg-warning/10 igr:text-foreground' : 'igr:border-border igr:bg-muted/60 igr:text-foreground',
            )}
            title={cart.items.map((i) => `${i.qty} × ${i.name ?? ''}`).join('\n') || undefined}
        >
            <ShoppingCart className={cn('igr:size-3', abandoned && 'igr:text-warning')} aria-hidden />
            <span className="igr:truncate">
                {t(abandoned ? 'inbox.cart.abandoned' : 'inbox.cart.active')} · {t('inbox.panel.cartSummary', { count: cart.items_count, total })}
            </span>
        </span>
    );
}

/** «Según: Envíos, Garantía y 2 más»: lo que leyó la IA de lo que sabe para sugerir. */
export function SuggestionSources({ sources }: { sources: SuggestionSource[] | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const line = sourcesLine(sources);
    if (!line) return null;
    const names = new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(line.more > 0 ? [...line.titles, t('inbox.composer.sourcesMore', { count: line.more })] : line.titles);
    return (
        <p className="igr:mt-1 igr:text-[11px] igr:text-muted-foreground">
            {t('inbox.composer.sources')} <span className="igr:font-medium igr:text-foreground/80">{names}</span>
        </p>
    );
}
