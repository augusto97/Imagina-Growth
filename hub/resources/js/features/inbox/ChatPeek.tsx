import { useQuery } from '@tanstack/react-query';
import { MessageSquare } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { canOpenChat, lineText, peekState, type ChatLine, type ContactChat } from './chatPeek';
import { chatWithContactPath } from './newChat';

/*
 * Del lead y la cita al chat (K2, 0.27.0): los últimos mensajes y «Abrir chat», que va a `bandeja?contacto={id}`. Este
 * archivo no importa nada pesado de la bandeja (lo cargan Leads y la Agenda) y sus textos vienen del espacio de la
 * pantalla que lo usa (el bloque «chat» de Leads o de la Agenda), que ya está cargado ahí.
 */

/**
 * El bloque de textos de la pantalla (el de Leads o el de la Agenda): lo escribe quien lo usa y aquí no se nombra ninguno,
 * así cada pantalla carga solo sus propios textos (app/routeTexts.ts lee los literales del código).
 */
export type PeekTexts = `${string}.chat`;

/** El texto de cada estado sin mensajes (`start` es también la etiqueta del botón: su explicación va aparte). */
const STATE_TEXT = { taken: 'taken', start: 'startHelp', none: 'none' } as const;

/** «Abrir chat» (o «Escribirle» si aún no hay chat): siempre la URL del contrato de C1. */
export function OpenChatLink({ contactId, ns, start = false, className }: { contactId: string; ns: PeekTexts; start?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Button size="sm" variant="outline" asChild className={className}>
            <Link to={chatWithContactPath(workspace.id, contactId)}>
                <MessageSquare />
                {t(start ? `${ns}.start` : `${ns}.open`)}
            </Link>
        </Button>
    );
}

/** Las líneas del chat: quién lo dijo, el texto (o «Archivo») y cuándo. */
export function ChatLines({ lines, ns, className }: { lines: ChatLine[]; ns: PeekTexts; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <ul className={cn('igr:space-y-1.5', className)}>
            {lines.map((line, i) => (
                <li key={`${line.at ?? ''}-${i}`} className={cn('igr:rounded-lg igr:px-2.5 igr:py-1.5 igr:text-support', line.direction === 'in' ? 'igr:bg-muted/60' : 'igr:bg-brand-soft/60')}>
                    <span className="igr:flex igr:items-baseline igr:justify-between igr:gap-2 igr:text-caption igr:text-muted-foreground">
                        <span className="igr:font-medium">{t(line.direction === 'in' ? `${ns}.them` : `${ns}.you`)}</span>
                        {line.at ? <span className="igr:shrink-0">{formatRelative(line.at, workspace.locale)}</span> : null}
                    </span>
                    <span className="igr:line-clamp-2 igr:break-words">{lineText(line) ?? <em className="igr:text-muted-foreground">{t(`${ns}.file`)}</em>}</span>
                </li>
            ))}
        </ul>
    );
}

/** El chat de la persona en un panel: sus últimos mensajes y «Abrir chat», o por qué no se puede. Sin la bandeja, nada. */
export function ChatPeek({ chat, contactId, ns }: { chat: ContactChat | null | undefined; contactId: string; ns: PeekTexts }) {
    const { t } = useTranslation();
    const state = peekState(chat);
    if (state === null || !chat) return null;
    return (
        <section className="igr:space-y-2" aria-label={t(`${ns}.title`)}>
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h3 className="igr:text-body igr:font-semibold">{t(`${ns}.title`)}</h3>
                {canOpenChat(chat) ? <OpenChatLink contactId={contactId} ns={ns} start={state === 'start'} /> : null}
            </div>
            {state === 'chat' ? (
                chat.messages.length > 0 ? <ChatLines lines={chat.messages} ns={ns} /> : <p className="igr:text-support igr:text-muted-foreground">{t(`${ns}.empty`)}</p>
            ) : (
                <p className="igr:text-support igr:text-muted-foreground">{t(`${ns}.${STATE_TEXT[state]}`)}</p>
            )}
        </section>
    );
}

/** El chat de una persona pedido aparte (la cita no lo trae): GET inbox/contacts/{id}/chat. */
export function useContactChat(contactId: string, enabled = true) {
    const { workspace } = useWorkspace();
    return useQuery({
        queryKey: ['ws', workspace.id, 'inbox', 'contact-chat', contactId],
        queryFn: ({ signal }) => api.get<ContactChat>(`${wsPath(workspace.id)}/inbox/contacts/${encodeURIComponent(contactId)}/chat`, signal),
        enabled,
        staleTime: 15_000,
    });
}

/** `ChatPeek` que pide el chat por su cuenta; solo para quien usa la bandeja. */
export function ContactChatPeek({ contactId, ns }: { contactId: string; ns: PeekTexts }) {
    const { t } = useTranslation();
    const canInbox = useCan('useInbox');
    const chat = useContactChat(contactId, canInbox);
    if (!canInbox) return null;
    if (chat.isPending) {
        return (
            <div className="igr:space-y-2" role="status" aria-label={t(`${ns}.loading`)}>
                <Skeleton className="igr:h-4 igr:w-32" />
                <Skeleton className="igr:h-12 igr:w-full" />
            </div>
        );
    }
    if (blockedByError(chat)) return <p className="igr:text-support igr:text-muted-foreground">{t(`${ns}.error`)}</p>;
    return <ChatPeek chat={chat.data} contactId={contactId} ns={ns} />;
}
