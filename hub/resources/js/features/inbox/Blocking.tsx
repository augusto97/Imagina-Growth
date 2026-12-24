import { Ban } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useBlockChat, useBlockedPeople, useInboxSettings, useSaveReadReceipts } from './api';
import { isGuest } from './mentions/guest';
import type { ConversationDetail } from './types';

/*
 * Bloquear a quien molesta y mostrar o no «Visto» (0.80.0). Donde el canal lo permite (WhatsApp oficial, Messenger e Instagram)
 * la persona ya no puede escribir; en los demás el chat queda en silencio aquí, y se dice.
 */

/** «Bloquear» del menú del chat: pregunta antes y dice qué va a pasar en este canal. */
export function useBlockDialog(c: ConversationDetail) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const { block } = useBlockChat(workspace.id, c.id);
    const channel = t(`inbox.channel.${c.channel}`, { defaultValue: c.channel });
    return {
        open: () => setOpen(true),
        dialog: (
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                tone="danger"
                title={t('inbox.block.ask', { name: c.contact?.name ?? t('inbox.unknownContact') })}
                description={t(c.no_window ? 'inbox.block.askHere' : 'inbox.block.askChannel', { channel })}
                confirmLabel={t('inbox.block.action')}
                loading={block.isPending}
                onConfirm={() =>
                    block.mutate(undefined, {
                        onSuccess: () => {
                            setOpen(false);
                            toast.success(t('inbox.block.done'));
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        ),
    };
}

/** En lugar del editor de un chat bloqueado: hasta dónde llega el bloqueo y «Desbloquear». */
export function BlockedBar({ c, blocked }: { c: ConversationDetail; blocked: NonNullable<ConversationDetail['blocked']> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { unblock } = useBlockChat(workspace.id, c.id);
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:border-t igr:bg-muted/40 igr:px-3 igr:py-3 igr:md:px-4" role="status">
            <Ban className="igr:size-4 igr:shrink-0 igr:text-destructive-icon" aria-hidden />
            <p className="igr:min-w-48 igr:flex-1 igr:text-support">
                <span className="igr:block igr:font-medium">{t('inbox.block.title')}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                    {t(`inbox.block.scope.${blocked.scope}`, { channel: t(`inbox.channel.${c.channel}`, { defaultValue: c.channel }) })}
                </span>
            </p>
            {isGuest(c) ? null : (
                <Button
                    size="sm"
                    variant="outline"
                    className="igr:pointer-coarse:h-10"
                    loading={unblock.isPending}
                    onClick={() => unblock.mutate(undefined, { onSuccess: () => toast.success(t('inbox.block.undone')), onError: (e) => toast.error(errorMessage(e, t)) })}
                >
                    {t('inbox.block.undo')}
                </Button>
            )}
        </div>
    );
}

/** Ajustes de la bandeja: mostrar «Visto» y la lista de personas bloqueadas. */
export function ChatPrivacyCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const settings = useInboxSettings(workspace.id);
    const save = useSaveReadReceipts(workspace.id);
    const people = useBlockedPeople(workspace.id);
    const on = settings.data?.read_receipts;
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('inbox.privacy.title')}</CardTitle>
                <CardDescription>{t('inbox.privacy.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-5">
                {on !== undefined ? (
                    <Switch
                        checked={on}
                        disabled={save.isPending}
                        onCheckedChange={(v) => save.mutate(v, { onSuccess: () => toast.success(t('inbox.settings.saved')), onError: (e) => toast.error(errorMessage(e, t)) })}
                        label={t('inbox.privacy.seen')}
                        description={t('inbox.privacy.seenHelp')}
                    />
                ) : null}
                <div className="igr:space-y-2">
                    <h4 className="igr:text-support igr:font-medium">{t('inbox.privacy.blocked')}</h4>
                    {blockedByError(people) ? (
                        <ErrorState error={people.error} onRetry={() => void people.refetch()} />
                    ) : people.isPending ? (
                        <Skeleton className="igr:h-10" />
                    ) : people.data.length === 0 ? (
                        <p className="igr:text-caption igr:text-muted-foreground">{t('inbox.privacy.none')}</p>
                    ) : (
                        <ul className="igr:-mx-3 igr:max-h-72 igr:divide-y igr:overflow-y-auto">
                            {people.data.map((p) => (
                                <BlockedRow key={p.id} id={p.id} name={p.name} where={[p.account ?? t(`inbox.channel.${p.channel}`), p.at ? formatDate(p.at, workspace.locale, workspace.timezone) : null, p.by].filter(Boolean).join(' · ')} />
                            ))}
                        </ul>
                    )}
                </div>
            </CardContent>
        </Card>
    );
}

function BlockedRow({ id, name, where }: { id: string; name: string; where: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { unblock } = useBlockChat(workspace.id, id);
    return (
        <li className="igr:flex igr:items-center igr:gap-2 igr:px-3 igr:py-2">
            <div className="igr:min-w-0 igr:flex-1">
                <Link to={`/w/${workspace.id}/bandeja/${id}`} className="igr:block igr:truncate igr:text-support igr:font-medium igr:underline-offset-4 igr:hover:underline">
                    {name}
                </Link>
                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{where}</p>
            </div>
            <Button
                size="sm"
                variant="ghost"
                loading={unblock.isPending}
                aria-label={t('inbox.privacy.unblockName', { name })}
                onClick={() => unblock.mutate(undefined, { onSuccess: () => toast.success(t('inbox.block.undone')), onError: (e) => toast.error(errorMessage(e, t)) })}
            >
                {t('inbox.block.undo')}
            </Button>
        </li>
    );
}
