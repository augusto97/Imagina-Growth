import { AlertTriangle, Hand, ShoppingCart, Sparkles, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useContactPanel, useConversationActions } from './api';
import { connectionPath } from './lib';
import { isGuest } from './mentions/guest';
import type { ConversationDetail, InboxChannel, SuggestionSource } from './types';
import { headerCart, noReplyFix, sourcesLine, waitingMinutes } from './understanding';

/*
 * Lo nuevo de la barra de la IA y del encabezado del chat (0.16.0): «La IA no respondió» con el motivo y «Tomar el
 * chat», las instrucciones para la IA que rigen en el chat con «Quitar», el carrito activo del cliente y las fuentes de
 * una sugerencia («Según: …»).
 */

const FIX_PATH = { billing: 'facturacion', agent: 'bandeja/agente', connections: 'conexiones', ai: 'ia' } as const;

/**
 * El cliente escribió y la IA no respondió (`ai_status.no_reply`): por qué, desde cuándo y qué hacer, en una franja
 * delgada bajo la barra de la IA (0.25.1). `showTake` en falso cuando la barra ya ofrece «Tomar el chat».
 */
export function NoReplyNotice({ c, showTake = true }: { c: ConversationDetail; showTake?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const noReply = c.ai_status?.no_reply;
    if (!noReply) return null;
    const fix = noReplyFix(noReply.reason);
    const minutes = waitingMinutes(noReply.since);
    const reason = t(`inbox.noReply.reasons.${noReply.reason}`);
    return (
        <div className="igr:flex igr:min-h-9 igr:items-center igr:gap-1.5 igr:border-t igr:border-warning-line igr:bg-warning-soft igr:px-3 igr:py-1 igr:text-support igr:md:px-4" role="alert">
            <AlertTriangle className="igr:size-4 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate">
                    <span className="igr:font-medium igr:text-foreground">{t('inbox.noReply.title')}</span>
                    {minutes > 0 ? <span className="igr:text-muted-foreground"> · {t('inbox.noReply.waiting', { count: minutes })}</span> : null}
                    <span className="igr:text-muted-foreground igr:max-lg:hidden"> · {reason}</span>
                </p>
                <p className="igr:truncate igr:text-muted-foreground igr:lg:hidden" title={reason}>
                    {reason}
                </p>
            </div>
            {fix ? (
                <Button size="sm" variant="ghost" className="igr:h-7 igr:px-2 igr:text-caption igr:pointer-coarse:h-10" asChild>
                    <Link to={`/w/${workspace.id}/${FIX_PATH[fix]}`}>{t(`inbox.noReply.fix.${fix}`)}</Link>
                </Button>
            ) : null}
            {showTake ? (
                <Button
                    size="sm"
                    className="igr:h-7 igr:gap-1 igr:px-2.5 igr:text-caption igr:pointer-coarse:h-10 igr:[&_svg]:size-3.5"
                    disabled={actions.take.isPending}
                    onClick={() => actions.take.mutate(undefined, { onError: (e) => toast.error(errorMessage(e, t)) })}
                >
                    <Hand aria-hidden />
                    {t('inbox.aiBar.take')}
                </Button>
            ) : null}
        </div>
    );
}

/**
 * El número (o el chat de la web) de esta conversación está en pausa, desconectado o reconectándose (0.75.0): qué pasa y
 * dónde se arregla, sobre el editor. En pausa se sigue recibiendo; reconectándose, lo que se escriba sale solo al volver.
 */
export function AccountBlockNotice({ block, channel, message }: { block: 'paused' | 'reconnecting' | 'off' | 'problem'; channel: InboxChannel; message?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canFix = useCan('manageWorkspace');
    return (
        <p className="igr:mb-2 igr:rounded-lg igr:bg-warning-soft igr:px-3 igr:py-2 igr:text-support igr:text-warning" role="status">
            {/* Con problemas (0.77.0), el motivo lo dice el hub. */}
            {block === 'problem' && message ? message : t(`inbox.account.${block}`)}{' '}
            {block === 'reconnecting' ? null : canFix ? (
                <Link to={connectionPath(workspace.id, channel)} className="igr:font-medium igr:underline igr:underline-offset-2">
                    {t(`inbox.account.fix_${block}`)}
                </Link>
            ) : (
                t('inbox.account.askAdmin')
            )}
        </p>
    );
}

/** Las instrucciones para la IA que rigen en este chat, una por línea delgada con su «Quitar» (0.25.1). */
export function ActiveInstructions({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, c.id);
    const list = c.ai_instructions ?? [];
    if (list.length === 0) return null;
    return (
        <ul className="igr:border-t igr:border-ai-line igr:bg-ai-soft" aria-label={t('inbox.instructions.listLabel')}>
            {list.map((i) => (
                <li key={i.id} className="igr:flex igr:min-h-8 igr:items-center igr:gap-1.5 igr:px-3 igr:text-support igr:md:px-4">
                    <Sparkles className="igr:size-3.5 igr:shrink-0 igr:text-ai-icon" aria-hidden />
                    <p className="igr:min-w-0 igr:flex-1 igr:truncate" title={i.body}>
                        <span className="igr:font-medium igr:text-muted-foreground">{t('inbox.instructions.label')} </span>
                        {i.body}
                    </p>
                    {isGuest(c) ? null : (
                        <button
                            type="button"
                            disabled={actions.clearInstruction.isPending}
                            onClick={() =>
                                actions.clearInstruction.mutate(i.id, {
                                    // Se vuelve a dar igual: es la misma nota para la IA.
                                    onSuccess: () =>
                                        toast.undo(t('inbox.instructions.removed'), t('common.undo'), () =>
                                            actions.note.mutate({ body: i.body, for_ai: true }, { onError: (e) => toast.error(errorMessage(e, t)) }),
                                        ),
                                    onError: (e) => toast.error(errorMessage(e, t)),
                                })
                            }
                            className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:py-0.5 igr:font-medium igr:text-muted-foreground igr:outline-none igr:hover:bg-muted igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                        >
                            <X className="igr:size-3" aria-hidden />
                            {t('inbox.instructions.remove')}
                        </button>
                    )}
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
        // En la línea de debajo del nombre (0.59.0): sin borde y del alto del texto, para que la cabecera sea una sola línea.
        <span
            className={cn(
                'igr:inline-flex igr:h-4 igr:max-w-full igr:min-w-0 igr:items-center igr:gap-1 igr:rounded igr:px-1.5 igr:text-caption igr:leading-4 igr:font-medium',
                abandoned ? 'igr:bg-warning-soft igr:text-foreground' : 'igr:bg-muted igr:text-foreground',
            )}
            title={cart.items.map((i) => `${i.qty} × ${i.name ?? ''}`).join('\n') || undefined}
        >
            <ShoppingCart className={cn('igr:size-3', abandoned && 'igr:text-warning-icon')} aria-hidden />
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
        <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
            {t('inbox.composer.sources')} <span className="igr:font-medium igr:text-foreground/80">{names}</span>
        </p>
    );
}
