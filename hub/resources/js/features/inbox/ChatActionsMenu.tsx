import { CalendarPlus, CirclePlus, ClipboardList, CreditCard, FileText, LifeBuoy, Link2, ListChecks, type LucideIcon, ShieldCheck, Ticket } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useCaseDoor } from '@/features/cases/door';
import { LazyNewCaseDialog } from '@/features/cases/lazy';
import { LazySellDialogs } from '@/features/packages/LazyPackages';
import { LazyChargeDialog } from '@/features/payments/LazyChargeDialog';
import { useQuoteSheet } from '@/features/sales-quotes/open';
import { warmQuotes } from '@/features/sales-quotes/QuoteHost';
import { blockedByError } from '@/lib/staleQuery';
import { useChatActions } from './api';
import { type ActionItem, actionItems, actionQuery, blockKey, entryId, firstPick, matchActions, nextPick, setItems, slashEntries } from './chatActions';
import { LazyChatFormDialog } from './LazyChatFormDialog';
import { lazyDialog } from './lazyDialog';
import { matchQuickReplies, quickReplyQuery } from './lib';
import { ReplyExtras } from './QuickReplies';
import type { ChatActionBlock, ChatActionKey, ConversationDetail, QuickReply } from './types';

/*
 * Las acciones del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4.1): el botón «Acciones» y `/` al principio del
 * editor. Lo que no se puede sale en gris con el porqué, y se puede leer con el teclado.
 */

const LazyBookingDialog = lazyDialog(() => import('./StartBookingDialog').then((m) => m.StartBookingDialog));
const LazyQuestionsDialog = lazyDialog(() => import('./StartQuestionsDialog').then((m) => m.StartQuestionsDialog));
const LazyAccessLinkDialog = lazyDialog(() => import('./AccessLinkDialog').then((m) => m.AccessLinkDialog));
const LazyIdentityDialog = lazyDialog(() => import('./IdentityDialog').then((m) => m.IdentityDialog));

export const ACTION_ICONS: Record<ChatActionKey, LucideIcon> = { booking: CalendarPlus, questions: ListChecks, charge: CreditCard, quote: FileText, package: Ticket, access_link: Link2, form: ClipboardList, identity: ShieldCheck, case: LifeBuoy };

/** Qué diálogo está abierto y, en «Pedir datos», con qué juego (por su propio atajo). */
export interface OpenAction {
    key: ChatActionKey;
    set?: string | null;
}

/** Qué acción está abierta en este chat. «Cotizar» (0.92.0) no es un diálogo de aquí: abre su hoja, que cuida lo que se escribe. */
export function useOpenAction(c: ConversationDetail): [OpenAction | null, (action: OpenAction | null) => void] {
    const [action, setAction] = useState<OpenAction | null>(null);
    const { start } = useQuoteSheet();
    return [action, (next) => (next?.key === 'quote' ? start({ chat: c.id }) : setAction(next))];
}

/** Las acciones de este chat para el menú, `/` y ⌘K; solo se piden con `enabled`. */
export function useActionItems(c: ConversationDetail, enabled: boolean) {
    const { workspace } = useWorkspace();
    const query = useChatActions(workspace.id, c.id, enabled);
    const canConnect = useCan('manageWorkspace');
    const canSetChat = useCan('manageMarketing');
    // «Comprobar quién es» (0.90.0) se prende en el chat de la web, y ahí dice qué falta para mandar el código.
    const widget = query.data?.identity?.widget;
    const identityFix = canSetChat && widget ? `/w/${workspace.id}/en-el-sitio/${widget}?parte=quien` : null;
    const fixes: Partial<Record<ChatActionBlock, string | null>> = {
        no_payments: canConnect ? `/w/${workspace.id}/conexiones?tarjeta=cobros` : null,
        identity_off: identityFix,
        identity_no_channel: identityFix,
    };
    const quotes = useCan('useLeads') && c.contact !== null;
    const items = actionItems(query.data, { charges: workspace.connections?.payments === true, forms: c.account?.forms === true, quotes, task: c.task })
        .map((item) => ({ ...item, fix: item.reason === null ? null : (fixes[item.reason] ?? null) }))
        // Apagado, solo la ve quien lo puede prender.
        .filter((item) => item.reason !== 'identity_off' || item.fix !== null);
    return {
        items,
        sets: setItems(query.data?.question_sets ?? [], items),
        loading: query.isLoading && query.failureCount === 0,
        failed: blockedByError(query),
        retry: () => void query.refetch(),
    };
}

/** Una acción: su nombre, qué hace (o por qué no se puede) y su comando. */
function ActionText({ item }: { item: ActionItem }) {
    const { t } = useTranslation();
    const Icon = ACTION_ICONS[item.key];
    return (
        <span className="igr:flex igr:w-full igr:min-w-0 igr:items-start igr:gap-2.5">
            <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', item.available ? 'igr:text-primary!' : 'igr:text-muted-foreground')} aria-hidden />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                    <span className={cn('igr:min-w-0 igr:font-medium igr:break-words', !item.available && 'igr:text-muted-foreground')}>{item.set?.name ?? t(`chatActions.names.${item.key}`)}</span>
                    <span className="igr:max-w-[45%] igr:shrink-0 igr:truncate igr:text-caption igr:text-muted-foreground">/{item.command}</span>
                </span>
                <span className="igr:block igr:text-caption igr:text-pretty igr:text-muted-foreground">{item.available ? t(`chatActions.help.${item.key}`) : t(blockKey(item), { name: item.by ?? '' })}</span>
                {item.fix ? <span className="igr:block igr:text-caption igr:font-medium igr:text-primary">{t(item.key === 'identity' ? `chatActions.fix.${item.reason}` : 'command.connectCharges')}</span> : null}
            </span>
        </span>
    );
}

/** El botón «Acciones» del editor. */
export function ChatActionsMenu({ c, className, onPick }: { c: ConversationDetail; className?: string; onPick: (action: OpenAction) => void }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const navigate = useNavigate();
    const { items, failed, retry } = useActionItems(c, open);
    const quotes = useCan('useLeads');
    return (
        <DropdownMenu
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                if (next && quotes) warmQuotes();
            }}
        >
            <DropdownMenuTrigger asChild>
                <Button size="sm" variant="ghost" className={className} title={t('chatActions.buttonHelp')}>
                    <CirclePlus aria-hidden className="igr:text-primary" />
                    <span className="igr:@max-2xl:sr-only">{t('chatActions.button')}</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-88 igr:max-w-[calc(100vw-1rem)]">
                <DropdownMenuLabel>{t('chatActions.button')}</DropdownMenuLabel>
                {failed ? (
                    <DropdownMenuItem
                        onSelect={(e) => {
                            e.preventDefault();
                            retry();
                        }}
                    >
                        <span className="igr:text-caption igr:text-muted-foreground">
                            {t('chatActions.loadError')} <span className="igr:font-medium igr:text-primary">{t('common.retry')}</span>
                        </span>
                    </DropdownMenuItem>
                ) : null}
                {items.map((item) => (
                    // En gris pero con foco: así el teclado y el lector de pantalla también llegan al porqué.
                    <DropdownMenuItem
                        key={item.key}
                        aria-disabled={(!item.available && !item.fix) || undefined}
                        className="igr:py-2"
                        onSelect={(e) => (item.available ? onPick({ key: item.key }) : item.fix ? void navigate(item.fix) : e.preventDefault())}
                    >
                        <ActionText item={item} />
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Con las flechas, la opción elegida no se sale de la lista. */
function keepInView(el: HTMLElement | null) {
    if (el && 'scrollIntoView' in el) el.scrollIntoView({ block: 'nearest' });
}

/**
 * `/` en el editor. Al principio salen «Acciones» y «Respuestas rápidas»; en medio de una frase, solo las respuestas
 * rápidas, como siempre. Escape cierra la lista y deja lo escrito. Sin `onAction` (a quien solo nombraron en el chat, 0.88.0), solo
 * salen las respuestas rápidas.
 */
export function useSlashMenu(c: ConversationDetail, { id, text, note, replies, onAction, onReply }: { id: string; text: string; note: boolean; replies: QuickReply[]; onAction?: (action: OpenAction) => void; onReply: (reply: QuickReply) => void }) {
    const { t } = useTranslation();
    const [moved, setMoved] = useState<{ text: string; to: string } | null>(null);
    // Escape vale para lo que está escrito: si lo borran y vuelven a escribir «/», la lista se abre otra vez.
    const [closed, setClosed] = useState<string | null>(null);
    if (closed !== null && closed !== text) setClosed(null);
    const navigate = useNavigate();
    const start = note || !onAction ? null : actionQuery(text);
    const query = note ? null : quickReplyQuery(text);
    const { items, sets, loading } = useActionItems(c, start !== null);
    const label = (item: ActionItem) => item.set?.name ?? t(`chatActions.names.${item.key}`);
    const entries =
        query === null || closed === text ? [] : slashEntries(start === null ? [] : matchActions(items, sets, start, label), matchQuickReplies(replies, query));
    // Se recuerda cuál es y no en qué puesto va: la lista puede cambiar cuando llega la respuesta del hub.
    const chosen = moved?.text === text ? entries.findIndex((e) => entryId(e) === moved.to) : -1;
    const highlight = chosen >= 0 ? chosen : firstPick(entries, query ?? '');
    const optionId = (at: number) => `${id}-${at}`;
    const pick = (at: number) => {
        const entry = entries[at];
        if (entry?.type === 'reply') onReply(entry.reply);
        else if (entry?.item.available) onAction?.({ key: entry.item.key, set: entry.item.set?.id ?? null });
        else if (entry?.item.fix) void navigate(entry.item.fix);
    };

    /** Las flechas, Enter, Tab y Escape con la lista abierta. true: la tecla ya hizo lo suyo. */
    const onKey = (key: string): boolean => {
        // El atajo de un juego de preguntas escrito antes de que lleguen: Enter espera en vez de mandárselo al cliente.
        if (entries.length === 0) return key === 'Enter' && start !== null && loading && closed !== text;
        if (key === 'ArrowDown' || key === 'ArrowUp') {
            const next = entries[nextPick(entries, highlight, key === 'ArrowDown' ? 1 : -1)];
            if (next) setMoved({ text, to: entryId(next) });
        } else if (key === 'Enter' || key === 'Tab') pick(highlight);
        else if (key === 'Escape') setClosed(text);
        else return false;
        return true;
    };

    const option = (at: number, disabled: boolean, content: ReactNode) => (
        <li key={at} id={optionId(at)} ref={at === highlight ? keepInView : undefined} role="option" aria-selected={at === highlight} aria-disabled={disabled || undefined}>
            <button
                type="button"
                tabIndex={-1}
                className={cn('igr:block igr:w-full igr:px-3 igr:py-2 igr:text-left igr:text-caption', at === highlight && 'igr:bg-accent', disabled && 'igr:cursor-default')}
                onMouseDown={(e) => {
                    e.preventDefault();
                    pick(at);
                }}
            >
                {content}
            </button>
        </li>
    );
    const rows = entries.map((entry, at) => ({ entry, at }));
    const actions = rows.flatMap(({ entry, at }) => (entry.type === 'action' ? [option(at, !entry.item.available && !entry.item.fix, <ActionText item={entry.item} />)] : []));
    const quick = rows.flatMap(({ entry, at }) =>
        entry.type === 'reply'
            ? [
                  option(
                      at,
                      false,
                      <>
                          <span className="igr:font-medium">/{entry.reply.shortcut}</span> · {entry.reply.title}
                          {entry.reply.body !== '' ? <span className="igr:mt-0.5 igr:block igr:truncate igr:text-muted-foreground">{entry.reply.body}</span> : null}
                          <ReplyExtras reply={entry.reply} />
                      </>,
                  ),
              ]
            : [],
    );
    const group = (name: string, list: ReactNode[]) =>
        list.length > 0 ? (
            <ul role="group" aria-labelledby={`${id}-${name}`}>
                <li role="presentation" id={`${id}-${name}`} className="igr:px-3 igr:pt-2 igr:pb-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                    {t(name === 'actions' ? 'chatActions.button' : 'chatActions.slash.replies')}
                </li>
                {list}
            </ul>
        ) : null;

    const list =
        entries.length > 0 ? (
            <div
                id={id}
                role="listbox"
                aria-label={t(actions.length > 0 ? 'chatActions.slash.label' : 'inbox.composer.quickReplies')}
                className="igr:absolute igr:bottom-full igr:left-0 igr:z-10 igr:mb-1.5 igr:max-h-[min(22rem,45vh)] igr:w-88 igr:max-w-full igr:overflow-y-auto igr:overscroll-contain igr:rounded-lg igr:border igr:bg-popover igr:shadow-lg"
            >
                {group('actions', actions)}
                {/* Con las dos, cada grupo lleva su nombre; solas, la lista ya se llama así. */}
                {actions.length > 0 ? group('replies', quick) : <ul role="presentation">{quick}</ul>}
            </div>
        ) : null;

    return { list, onKey, field: entries.length > 0 ? { 'aria-controls': id, 'aria-activedescendant': highlight >= 0 ? optionId(highlight) : undefined } : {} };
}

/** Los diálogos de las acciones: los abren el botón, `/` y ⌘K. */
export function ChatActionDialogs({ c, action, onChange }: { c: ConversationDetail; action: OpenAction | null; onChange: (action: OpenAction | null) => void }) {
    const { workspace } = useWorkspace();
    const [, look] = useCaseDoor();
    const props = (key: ChatActionKey) => ({ open: action?.key === key, onOpenChange: (open: boolean) => onChange(open ? { key } : null) });
    return (
        <>
            <LazyBookingDialog c={c} onSendLink={() => onChange({ key: 'access_link' })} {...props('booking')} />
            <LazyQuestionsDialog c={c} initialSet={action?.set ?? null} {...props('questions')} />
            <LazyAccessLinkDialog c={c} {...props('access_link')} />
            {c.channel === 'web' ? <LazyIdentityDialog c={c} {...props('identity')} /> : null}
            {c.contact ? <LazySellDialogs mode="sell" chat={c.id} packageId={null} contact={{ id: c.contact.id, name: c.contact.name, email: null, phone: null }} {...props('package')} /> : null}
            {c.account?.forms ? <LazyChatFormDialog conversationId={c.id} {...props('form')} /> : null}
            {workspace.connections?.payments === true ? <LazyChargeDialog source={{ kind: 'chat', id: c.id }} provider={null} currency={null} hasChat {...props('charge')} /> : null}
            {/* Abrirlo no saca del chat (0.91.0): la franja lo muestra y «Verlo» lo abre a un lado. */}
            <LazyNewCaseDialog from={{ conversation: c.id }} onSee={look} {...props('case')} />
        </>
    );
}
