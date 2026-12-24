import { Check, EllipsisVertical, Eye, Forward } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { StatusMark } from '../StatusMark';
import { type ClockContext, proposedMinutes, STATUS_CHOICES, statusText } from '../teamStatus';
import { useSetPersonStatus } from './api';
import { FigureButton } from './FigureButton';
import { type Figure, type InboxNow, isFull, type NowPerson, peopleInOrder, peopleShown, waitedFor } from './now';

/** «Quién atiende»: en qué anda cada persona, cuántos chats lleva y cuántos clientes le esperan. Nada de cuánto lleva en pausa (cumplimiento.md §10.10). */
export function PeopleCard({ now, clock, onShow, onHandOver }: { now: InboxNow; clock: ClockContext; onShow: (figure: Figure) => void; onHandOver: (person: NowPerson) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [all, setAll] = useState(false);
    const people = peopleInOrder(now.people, workspace.locale);
    const { shown, more } = peopleShown(people);
    const attending = people.filter((p) => p.status !== null).length;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('inboxNow.people.title')} description={now.online === 0 ? t('inboxNow.people.nobody') : t('inboxNow.people.available', { count: now.online, total: attending })} />
            <ul className={CARD_ROWS}>
                {(all ? people : shown).map((p) => (
                    <Person key={p.id} p={p} max={now.max_open} canSet={now.can.status} clock={clock} onShow={onShow} onHandOver={onHandOver} />
                ))}
            </ul>
            {more > 0 && !all ? (
                <div className="igr:border-t igr:p-1.5 igr:text-center">
                    <Button size="sm" variant="ghost" onClick={() => setAll(true)}>
                        {t('inboxNow.people.more', { count: more })}
                    </Button>
                </div>
            ) : null}
        </Card>
    );
}

function Person({ p, max, canSet, clock, onShow, onHandOver }: { p: NowPerson; max: number | null; canSet: boolean; clock: ClockContext; onShow: (figure: Figure) => void; onHandOver: (person: NowPerson) => void }) {
    const { t } = useTranslation();
    const open = max === null || p.status === null ? t('inboxNow.people.open', { count: p.open }) : t('inboxNow.people.openOf', { open: p.open, max });
    const time = waitedFor(p.since, clock.now);
    const waiting = time === '' ? t('inboxNow.people.waiting', { count: p.waiting }) : t('inboxNow.people.waited', { count: p.waiting, time });
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5 igr:py-3 igr:pr-2 igr:pl-4 igr:sm:pr-3 igr:sm:pl-5">
            <Avatar name={p.name} seed={p.id} />
            <div className="igr:min-w-0 igr:flex-1 igr:sm:basis-44">
                <p className="igr:truncate igr:text-support igr:font-medium igr:text-foreground">
                    {p.name}
                    {p.me ? <span className="igr:font-normal igr:text-muted-foreground"> ({t('inboxNow.people.you')})</span> : null}
                </p>
                <p className="igr:flex igr:items-start igr:gap-1 igr:text-caption igr:text-muted-foreground">
                    <StatusMark status={p.status} online={p.online} />
                    {/* Disponible y con el tope: el reparto no le da más. */}
                    <span className="igr:min-w-0">{[statusText(p, clock), p.online && isFull(p.open, max) ? t('inboxNow.people.full') : ''].filter(Boolean).join(' · ')}</span>
                </p>
            </div>
            {/* En el celular las cifras van en su propio renglón, debajo del nombre. */}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:max-sm:order-last igr:max-sm:w-full igr:max-sm:pb-0.5 igr:max-sm:pl-12">
                <FigureButton empty={p.open === 0} label={t('inboxNow.people.openLabel', { name: p.name, figure: open })} onClick={() => onShow({ of: 'open', person: p })}>
                    {open}
                </FigureButton>
                {p.waiting > 0 ? (
                    <FigureButton late={p.late > 0} label={t('inboxNow.people.waitingLabel', { name: p.name, figure: waiting })} onClick={() => onShow({ of: 'theirs', person: p })}>
                        {waiting}
                    </FigureButton>
                ) : null}
            </div>
            <PersonMenu p={p} canSet={canSet && !p.me && p.status !== null} onShow={onShow} onHandOver={onHandOver} />
        </li>
    );
}

function PersonMenu({ p, canSet, onShow, onHandOver }: { p: NowPerson; canSet: boolean; onShow: (figure: Figure) => void; onHandOver: (person: NowPerson) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useSetPersonStatus(workspace.id);
    // Sin nada que ofrecer queda el espacio, para que las cifras de todas las filas sigan en línea.
    if (p.open === 0 && !canSet) return <span aria-hidden className="igr:size-8 igr:pointer-coarse:size-10" />;
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button size="icon" variant="ghost" className="igr:size-8 igr:text-muted-foreground" aria-label={t('inboxNow.people.menu', { name: p.name })} loading={change.isPending}>
                    <EllipsisVertical aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="igr:w-60">
                {p.open > 0 ? (
                    <>
                        <DropdownMenuItem onSelect={() => onShow({ of: 'open', person: p })}>
                            <Eye aria-hidden />
                            {t(p.me ? 'inboxNow.people.seeMine' : 'inboxNow.people.see')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => onHandOver(p)}>
                            <Forward aria-hidden />
                            {t(p.me ? 'inboxNow.people.handOverMine' : 'inboxNow.people.handOver')}
                        </DropdownMenuItem>
                    </>
                ) : null}
                {p.open > 0 && canSet ? <DropdownMenuSeparator /> : null}
                {canSet ? (
                    <>
                        <DropdownMenuLabel>{t('inboxNow.people.change')}</DropdownMenuLabel>
                        {STATUS_CHOICES.map((status) => {
                            const minutes = proposedMinutes(status);
                            const current = status === p.status;
                            return (
                                <DropdownMenuItem key={status} role="menuitemradio" aria-checked={current} onSelect={() => (current ? undefined : change.mutate({ person: p, status }))}>
                                    <StatusMark status={status} online={status === 'available'} />
                                    <span className="igr:flex-1">{t(`inboxNow.status.${status}`)}</span>
                                    {current ? (
                                        <Check className="igr:text-primary" aria-hidden />
                                    ) : minutes !== null ? (
                                        <span className="igr:text-caption igr:text-muted-foreground">{minutes === 60 ? t('inboxNow.mine.hour') : t('inboxNow.mine.minutes', { count: minutes })}</span>
                                    ) : null}
                                </DropdownMenuItem>
                            );
                        })}
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
