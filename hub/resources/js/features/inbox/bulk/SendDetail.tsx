import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { errorMessage } from '@/features/contacts/errors';
import { toast } from '@/stores/toast';
import { useStatusClock } from '../statusClock';
import { clockText } from '../teamStatus';
import { endText, type SendGroup, useOneSend } from './sends';

/** Cuántos nombres se ven de una vez por motivo. Si son apenas unos más, se ven todos. */
const PEOPLE_SHOWN = 12;
const A_FEW_MORE = 3;

/** A quién no le llegó una respuesta que se mandó a varios chats, por qué, y lo que no se pudo hacer después (0.88.0). Cada nombre abre su chat. */
export function SendDetail({ open, id, onClose, onOpenChat }: { open: boolean; id: string | null; onClose: () => void; onOpenChat: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clock = useStatusClock();
    const query = useOneSend(workspace.id, id);
    const send = query.data?.send;
    // El enlace de un aviso viejo (o de otra persona), o sin conexión: se dice y no se abre nada.
    const failed = open && send === undefined && query.error !== null ? query.error : null;
    useEffect(() => {
        if (failed === null) return;
        toast.info(isApiError(failed) && failed.status === 404 ? t('inboxBulk.send.gone') : errorMessage(failed, t));
        onClose();
    }, [failed, onClose, t]);
    return (
        <Dialog open={open && send !== undefined} onOpenChange={(next) => (next ? undefined : onClose())}>
            {send ? (
                <DialogContent dirty={false}>
                    <DialogHeader>
                        <DialogTitle>{send.finished_at === null ? t('inboxBulk.send.running', { title: send.title }) : endText(send, t).title}</DialogTitle>
                        <DialogDescription>{t('inboxBulk.send.at', { title: send.title, when: send.created_at !== null ? clockText(send.created_at, clock) : '' })}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:space-y-4 igr:text-support">
                        {send.not.map((group) => (
                            <Group
                                key={`${group.reason}:${group.text}`}
                                group={group}
                                onOpenChat={(chat) => {
                                    onClose();
                                    onOpenChat(chat);
                                }}
                            />
                        ))}
                        {send.missing.length > 0 ? (
                            <div>
                                <p className="igr:font-medium">{t('inboxBulk.send.missing')}</p>
                                <ul className="igr:mt-1 igr:list-disc igr:space-y-0.5 igr:pl-5 igr:text-muted-foreground">
                                    {send.missing.map((m) => (
                                        <li key={m.text}>{t('inboxBulk.send.chats', { text: m.text, count: m.count })}</li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={onClose}>
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            ) : null}
        </Dialog>
    );
}

function Group({ group, onOpenChat }: { group: SendGroup; onOpenChat: (id: string) => void }) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);
    const people = all || group.people.length <= PEOPLE_SHOWN + A_FEW_MORE ? group.people : group.people.slice(0, PEOPLE_SHOWN);
    const rest = group.people.length - people.length;
    return (
        <div>
            <p className="igr:font-medium">{t('inboxBulk.send.no', { count: group.count, why: group.text })}</p>
            {people.length > 0 ? (
                <ul className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    {people.map((person, i) => {
                        const { id } = person;
                        return (
                            <li key={id ?? `${person.name}:${i}`} className="igr:max-w-full">
                                {id !== null ? (
                                    <Button size="sm" variant="outline" className="igr:max-w-full" aria-label={t('inboxBulk.send.openChat', { name: person.name })} onClick={() => onOpenChat(id)}>
                                        <span className="igr:truncate">{person.name}</span>
                                    </Button>
                                ) : (
                                    <span className="igr:px-1 igr:text-muted-foreground">{person.name}</span>
                                )}
                            </li>
                        );
                    })}
                    {rest > 0 ? (
                        <li>
                            <Button size="sm" variant="ghost" onClick={() => setAll(true)}>
                                {t('inboxBulk.send.more', { count: rest })}
                            </Button>
                        </li>
                    ) : null}
                </ul>
            ) : null}
        </div>
    );
}
