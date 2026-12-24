import { Shuffle } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { StatusMark } from '../StatusMark';
import { type ClockContext, statusText } from '../teamStatus';
import { useHandOver } from './api';
import { defaultScope, type InboxNow, isFull, type NowPerson, peopleInOrder, type Scope } from './now';

const SHARE = 'share';

/**
 * «Pasar los chats de Laura»: cuáles y a quién, con cuántos queda cada quien. Repartir respeta el tope; a una persona elegida se le puede
 * pasar más, y se dice. Las cifras siguen al día mientras está abierto. Al terminar se puede deshacer (`TransferChats`). `onChoose`: solo
 * algunos, eligiéndolos en la lista (`bulk/BulkBar`).
 */
export function HandOverDialog({ from, now, clock, onChoose, onClose }: { from: NowPerson; now: InboxNow; clock: ClockContext; onChoose: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const move = useHandOver(workspace.id);
    const max = now.max_open;
    const person = now.people.find((p) => p.id === from.id) ?? { ...from, open: 0, waiting: 0 };
    const others = peopleInOrder(now.people.filter((p) => p.id !== from.id && p.status !== null), workspace.locale);
    const online = others.filter((p) => p.online);
    const free = online.filter((p) => !isFull(p.open, max));
    const [picked, setPicked] = useState<Scope>(() => defaultScope(from));
    const [to, setTo] = useState<string | null>(free.length > 0 ? SHARE : null);
    const [problem, setProblem] = useState<string | null>(null);
    // Con los mismos chats en las dos no hay nada que elegir.
    const choose = person.waiting > 0 && person.waiting < person.open;
    const scope: Scope = choose ? picked : 'all';
    const count = scope === 'waiting' ? person.waiting : person.open;
    const pick = (value: string) => {
        setTo(value);
        setProblem(null);
    };
    const submit = () => {
        if (to === null) {
            setProblem(t('inboxNow.move.pick'));
            return;
        }
        move.mutate({ from: from.id, to: to === SHARE ? null : to, scope }, { onSuccess: onClose, onError: (error) => setProblem(errorMessage(error, t)) });
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            {/* Son dos toques: al cerrar no hay nada que perder. */}
            <DialogContent dirty={false}>
                <DialogHeader>
                    <DialogTitle>{from.me ? t('inboxNow.move.titleMine') : t('inboxNow.move.title', { name: from.name })}</DialogTitle>
                    <DialogDescription>{t(from.me ? 'inboxNow.move.heldMine' : 'inboxNow.move.held')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-5">
                    {choose ? (
                        <fieldset>
                            <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('inboxNow.move.which')}</legend>
                            <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                {(['waiting', 'all'] as const).map((value) => (
                                    <ChoiceCard
                                        key={value}
                                        name="scope"
                                        size="sm"
                                        value={value}
                                        checked={picked === value}
                                        onChange={() => setPicked(value)}
                                        title={t(`inboxNow.move.${value}`)}
                                        description={t('inboxNow.move.chats', { count: value === 'waiting' ? person.waiting : person.open })}
                                    />
                                ))}
                            </div>
                        </fieldset>
                    ) : null}
                    {person.open > 1 ? (
                        <div className="igr:-mt-3">
                            <Button type="button" size="sm" variant="link" className="igr:h-auto igr:p-0 igr:whitespace-normal igr:text-left" onClick={onChoose}>
                                {t('inboxNow.move.choose')}
                            </Button>
                        </div>
                    ) : null}
                    <fieldset>
                        <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('inboxNow.move.to')}</legend>
                        {online.length === 0 ? <p className="igr:mb-2 igr:text-support igr:text-muted-foreground">{t('inboxNow.move.nobody')}</p> : null}
                        <div className="igr:space-y-2">
                            {online.length > 0 ? (
                                <ChoiceCard
                                    name="to"
                                    size="sm"
                                    value={SHARE}
                                    checked={to === SHARE}
                                    disabled={free.length === 0}
                                    onChange={pick}
                                    title={t('inboxNow.move.share')}
                                    description={
                                        max === null ? t('inboxNow.move.shareHelpFree', { count: free.length }) : free.length === 0 ? t('inboxNow.move.allFull', { count: max }) : t('inboxNow.move.shareHelp', { count: free.length })
                                    }
                                    leading={
                                        <span aria-hidden className="igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-secondary igr:text-muted-foreground">
                                            <Shuffle className="igr:size-3.5" />
                                        </span>
                                    }
                                />
                            ) : null}
                            {others.map((p) => {
                                const after = p.open + count;
                                return (
                                    <ChoiceCard
                                        key={p.id}
                                        name="to"
                                        size="sm"
                                        value={p.id}
                                        checked={to === p.id}
                                        onChange={pick}
                                        title={p.me ? `${p.name} (${t('inboxNow.people.you')})` : p.name}
                                        description={
                                            <>
                                                <span className="igr:flex igr:items-start igr:gap-1">
                                                    <StatusMark status={p.status} online={p.online} className="igr:mt-px" />
                                                    <span className="igr:min-w-0">{[statusText(p, clock), t('inboxNow.people.open', { count: p.open })].join(' · ')}</span>
                                                </span>
                                                {to === p.id ? (
                                                    <span className={max !== null && after > max ? 'igr:block igr:font-medium igr:text-warning' : 'igr:block'}>
                                                        {max !== null && after > max ? t('inboxNow.move.over', { open: after, max }) : t('inboxNow.move.will', { count: after })}
                                                    </span>
                                                ) : null}
                                            </>
                                        }
                                        leading={<Avatar name={p.name} seed={p.id} size="sm" />}
                                    />
                                );
                            })}
                        </div>
                    </fieldset>
                    {problem !== null ? (
                        <p role="alert" className="igr:text-support igr:text-destructive">
                            {problem}
                        </p>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" loading={move.isPending} disabled={count === 0} onClick={submit}>
                        {count === 0 ? t('inboxNow.move.noneLeft') : t('inboxNow.move.submit', { count })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
