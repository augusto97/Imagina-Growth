import { Check, Eye, Keyboard, Mic, PenLine, Sparkles, Wand2, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Kbd } from '@/components/ui/kbd';
import { SideSection } from '@/components/ui/side-section';
import { isMacPlatform } from '@/components/layout/Sidebar';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useChatTypers, useChatViewers } from './chatPresence';
import { IMPROVE_MODES, type ContactSuggestion, type ImproveMode, useChatRecap, useContactSuggestions, useImprove, useSuggestionActions } from './premiumApi';
import { namesLine, type PresenceMember } from './presence';
import { INBOX_SHORTCUTS, shortcutOf, shortcutText } from './shortcuts';

/*
 * Bandeja premium (0.19.0, competencia-experiencia.md §3): «Mejorar» en el editor (#21), el resumen al abrir un chat
 * largo (#21), quién más ve o escribe (#23), los datos del contacto que se proponen desde el chat (#26) y la hoja de
 * atajos (#17). Cada pieza vive aquí para tocar lo mínimo `ChatPane` y `Composer`.
 */

const MAX_IMPROVE = 4096;

/** «Mejorar»: más cercano, más corto o corregido, en su lugar y con «Deshacer». No cambia precios, fechas ni enlaces. */
export function ImproveMenu({
    conversationId,
    text,
    onChange,
    disabled,
    className,
}: {
    conversationId: string;
    text: string;
    onChange: (value: string) => void;
    disabled?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const improve = useImprove(workspace.id, conversationId);
    const value = text.trim();
    const run = (mode: ImproveMode) => {
        const before = text;
        improve.mutate(
            { text: value, mode },
            {
                onSuccess: (r) => {
                    onChange(r.text);
                    toast.undo(t(`inbox.improve.done_${mode}`), t('inbox.undo.action'), () => onChange(before));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    size="sm"
                    variant="ghost"
                    className={cn('igr:size-8 igr:shrink-0 igr:px-0', className)}
                    disabled={disabled || value === '' || value.length > MAX_IMPROVE}
                    loading={improve.isPending}
                    title={value === '' ? t('inbox.improve.empty') : value.length > MAX_IMPROVE ? t('inbox.improve.tooLong', { max: formatNumber(MAX_IMPROVE, workspace.locale) }) : t('inbox.improve.help')}
                >
                    <Wand2 aria-hidden className="igr:text-ai-icon" />
                    <span className="igr:sr-only">{t('inbox.improve.button')}</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-64">
                <DropdownMenuLabel>{t('inbox.improve.title')}</DropdownMenuLabel>
                {IMPROVE_MODES.map((mode) => (
                    <DropdownMenuItem key={mode} onSelect={() => run(mode)} className="igr:items-start">
                        <PenLine className="igr:mt-0.5" aria-hidden />
                        <span>
                            <span className="igr:block igr:font-medium">{t(`inbox.improve.modes.${mode}`)}</span>
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`inbox.improve.modesHelp.${mode}`)}</span>
                        </span>
                    </DropdownMenuItem>
                ))}
                <p className="igr:px-2 igr:pt-1 igr:pb-1.5 igr:text-caption igr:text-muted-foreground">{t('inbox.improve.keeps')}</p>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Los chats cuyo resumen ya se cerró en esta pestaña (no vuelve a salir al volver al chat). */
const closedRecaps = new Set<string>();

/**
 * Al abrir un chat de 30 mensajes o más, o uno que se retoma después de horas: qué quiere el cliente y en qué quedó, en
 * dos líneas, para no tener que leer todo. El hub decide si aplica.
 */
export function ChatRecapCard({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [closed, setClosed] = useState(() => closedRecaps.has(conversationId));
    const recap = useChatRecap(workspace.id, conversationId, !closed);
    // Celular (0.81.0): plegado en una línea, para dejarles la pantalla a los mensajes.
    const phone = useMedia(PHONE_QUERY);
    const [open, setOpen] = useState(false);
    const shown = !phone || open;
    const data = recap.data;
    if (closed || !data?.eligible || !data.recap) return null;
    const close = () => {
        closedRecaps.add(conversationId);
        setClosed(true);
    };
    return (
        <div className="igr:border-b igr:px-3 igr:py-1 igr:md:px-4 igr:md:py-2">
            <div className="igr:relative igr:rounded-xl igr:bg-ai-soft igr:px-3 igr:py-1.5 igr:pr-10 igr:text-support igr:md:py-2" role="note" aria-label={t('inbox.recap.title')}>
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-caption igr:font-medium igr:text-ai">
                    <Sparkles className="igr:size-3.5 igr:text-ai-icon" aria-hidden />
                    {t('inbox.recap.title')}
                    <span className="igr:font-normal igr:text-muted-foreground">
                        · {data.reason === 'resumed' ? t('inbox.recap.resumed', { count: data.quiet_hours ?? 0 }) : t('inbox.recap.long', { count: data.messages })}
                    </span>
                    {phone ? (
                        <button
                            type="button"
                            onClick={() => setOpen((v) => !v)}
                            aria-expanded={open}
                            className="igr:relative igr:rounded-sm igr:underline-offset-4 igr:outline-none igr:after:absolute igr:after:-inset-x-2 igr:after:-inset-y-3 igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                        >
                            {t(open ? 'inbox.recap.hide' : 'inbox.recap.show')}
                        </button>
                    ) : null}
                </p>
                {shown ? (
                    <>
                        <p className="igr:mt-1 igr:leading-snug igr:text-foreground">
                            <span className="igr:font-medium">{t('inbox.recap.wants')}: </span>
                            {data.recap.wants}
                        </p>
                        <p className="igr:mt-0.5 igr:leading-snug igr:text-foreground">
                            <span className="igr:font-medium">{t('inbox.recap.status')}: </span>
                            {data.recap.status}
                        </p>
                    </>
                ) : null}
                <button
                    type="button"
                    onClick={close}
                    className="igr:absolute igr:top-1.5 igr:right-1.5 igr:rounded-md igr:p-1 igr:text-muted-foreground igr:outline-none igr:after:absolute igr:after:-inset-2 igr:hover:bg-card igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                    aria-label={t('inbox.recap.close')}
                >
                    <X className="igr:size-3.5" aria-hidden />
                </button>
            </div>
        </div>
    );
}

/** Las caras de quienes también tienen abierto el chat (hasta 3, y «+N»). */
export function ViewersStack({ members, className }: { members: readonly PresenceMember[]; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (members.length === 0) return null;
    const list = (names: string[]) => new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(names);
    const label = t('inbox.presence.viewing', { names: namesLine(members, list, (count) => t('inbox.presence.more', { count })), count: members.length });
    return (
        <span className={cn('igr:inline-flex igr:items-center igr:gap-1', className)} title={label} role="img" aria-label={label}>
            <Eye className="igr:size-3 igr:text-muted-foreground" aria-hidden />
            <span className="igr:flex igr:-space-x-1.5">
                {members.slice(0, 3).map((m) => (
                    <Avatar key={m.id} name={m.name} seed={m.id} size="xs" className="igr:ring-2 igr:ring-card" />
                ))}
            </span>
            {members.length > 3 ? <span className="igr:text-caption igr:text-muted-foreground">+{members.length - 3}</span> : null}
        </span>
    );
}

/** En la cabecera del chat: quién más lo tiene abierto. */
export function ChatViewers({ conversationId, me }: { conversationId: string; me: string | null | undefined }) {
    return <ViewersStack members={useChatViewers(conversationId, me)} className="igr:max-sm:hidden" />;
}

/**
 * Aviso suave arriba del editor: otra persona está escribiendo en este chat (para no responder dos veces), o solo lo
 * tiene abierto.
 */
export function TypingNotice({ conversationId, me }: { conversationId: string; me: string | null | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const typers = useChatTypers(conversationId, me);
    const viewers = useChatViewers(conversationId, me);
    if (typers.length === 0 && viewers.length === 0) return null;
    const list = (names: string[]) => new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(names);
    const more = (count: number) => t('inbox.presence.more', { count });
    const typing = typers.length > 0;
    return (
        <p
            className={cn(
                'igr:mb-2 igr:flex igr:items-center igr:gap-1.5 igr:rounded-lg igr:px-3 igr:py-1.5 igr:text-caption',
                typing ? 'igr:bg-warning-soft igr:text-warning' : 'igr:bg-muted/60 igr:text-muted-foreground',
            )}
            role="status"
        >
            {typing ? (
                <span className="igr:flex igr:gap-0.5" aria-hidden>
                    {[0, 1, 2].map((i) => (
                        <span key={i} className="igr:size-1 igr:rounded-full igr:bg-current igr:motion-safe:animate-bounce" style={{ animationDelay: `${i * 120}ms` }} />
                    ))}
                </span>
            ) : (
                <Eye className="igr:size-3.5" aria-hidden />
            )}
            {typing
                ? t('inbox.presence.typing', { names: namesLine(typers, list, more), count: typers.length })
                : t('inbox.presence.alsoViewing', { names: namesLine(viewers, list, more), count: viewers.length })}
        </p>
    );
}

/**
 * Datos que el cliente dijo en el chat o en una nota de voz (nombre, correo, ciudad, cumpleaños, empresa) y el perfil no
 * tiene: un clic para guardarlos o descartarlos. Nada se guarda sin «Guardar» y nunca se proponen documentos.
 */
export function ContactSuggestions({ conversationId }: { conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useContactSuggestions(workspace.id, conversationId);
    const actions = useSuggestionActions(workspace.id, conversationId);
    const list = query.data?.data ?? [];
    if (list.length === 0) return null;
    const busy = actions.save.isPending || actions.dismiss.isPending;
    const save = (s: ContactSuggestion) =>
        actions.save.mutate(
            { field: s.field, value: s.value },
            { onSuccess: () => toast.success(t('inbox.suggestions.saved', { field: t(`inbox.suggestions.fields.${s.field}`) })), onError: (e) => toast.error(errorMessage(e, t)) },
        );
    const dismiss = (s: ContactSuggestion) => actions.dismiss.mutate({ field: s.field, value: s.value }, { onError: (e) => toast.error(errorMessage(e, t)) });
    return (
        <SideSection title={t('inbox.suggestions.title')} titleId={`suggestions-${conversationId}`}>
            <p className="igr:-mt-1 igr:text-caption igr:text-muted-foreground">{t('inbox.suggestions.help')}</p>
            <ul className="igr:mt-1 igr:divide-y">
                {list.map((s) => (
                    <li key={`${s.field}:${s.value}`} className="igr:py-2.5 igr:last:pb-0">
                        <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                            <span className="igr:text-caption igr:text-muted-foreground">{t(`inbox.suggestions.fields.${s.field}`)}</span>
                            {s.source === 'voice' ? (
                                <span className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                                    <Mic className="igr:size-3" aria-hidden />
                                    {t('inbox.suggestions.voice')}
                                </span>
                            ) : null}
                        </div>
                        <p className="igr:font-medium igr:break-words">{s.value}</p>
                        {s.quote ? <p className="igr:mt-0.5 igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">«{s.quote}»</p> : null}
                        <div className="igr:mt-2 igr:flex igr:gap-1.5">
                            <Button size="sm" variant="soft" className="igr:pointer-coarse:h-10" disabled={busy} onClick={() => save(s)}>
                                <Check aria-hidden />
                                {t('inbox.suggestions.save')}
                            </Button>
                            <Button size="sm" variant="ghost" className="igr:pointer-coarse:h-10" disabled={busy} onClick={() => dismiss(s)}>
                                {t('inbox.suggestions.dismiss')}
                            </Button>
                        </div>
                    </li>
                ))}
            </ul>
        </SideSection>
    );
}

/** La hoja de atajos («?»). */
export function ShortcutSheet({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const mac = isMacPlatform();
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle className="igr:flex igr:items-center igr:gap-2">
                        <Keyboard className="igr:size-4" aria-hidden />
                        {t('inbox.shortcuts.title')}
                    </DialogTitle>
                    <DialogDescription>{t('inbox.shortcuts.help')}</DialogDescription>
                </DialogHeader>
                <dl className="igr:divide-y igr:text-support">
                    {INBOX_SHORTCUTS.map((s) => (
                        <div key={s.action} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:py-2">
                            <dt>{t(`inbox.shortcuts.actions.${s.action}`)}</dt>
                            <dd className="igr:flex igr:gap-1">
                                {s.keys.map((k) => (
                                    <Kbd key={k}>{k === 'mod' ? (mac ? '⌘' : 'Ctrl') : k}</Kbd>
                                ))}
                            </dd>
                        </div>
                    ))}
                </dl>
                <p className="igr:text-caption igr:text-muted-foreground">{t('inboxSearch.again', { keys: shortcutText(shortcutOf('search'), mac) })}</p>
                <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.shortcuts.gestures')}</p>
            </DialogContent>
        </Dialog>
    );
}

/** Una tecla al lado de una acción de un menú (se ve desde la tableta, donde hay teclado). */
export function MenuKbd({ keys }: { keys: readonly string[] }) {
    const mac = isMacPlatform();
    return (
        <span className="igr:ml-auto igr:flex igr:gap-0.5 igr:pl-2 igr:max-md:hidden" aria-hidden>
            {keys.map((k) => (
                <Kbd key={k}>{k === 'mod' ? (mac ? '⌘' : 'Ctrl') : k}</Kbd>
            ))}
        </span>
    );
}
