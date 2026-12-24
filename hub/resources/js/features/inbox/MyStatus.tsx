import { Check, ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { Tooltip } from '@/components/ui/tooltip';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { type MyStatus, useBackDue, useMyStatus, useSetMyStatus } from './myStatus';
import { useStatusClock } from './statusClock';
import { StatusMark } from './StatusMark';
import { clockText, proposedMinutes, STATUS_CHOICES, type StatusChoice, timeText } from './teamStatus';

/** Las esperas que se ofrecen con un toque; cualquier otra, con «Otra hora». */
const WAITS = [15, 30, 60];

/**
 * Mi estado, donde estaba «Disponible» (0.88.0, docs/diseno/equipo-en-orden.md §6): un menú si atienden dos personas o más, y el interruptor
 * de siempre si atiende una sola. Quien no recibe chats de este negocio (el soporte de la agencia) no tiene ninguno.
 */
export function MyStatusControl({ compact = false }: { compact?: boolean }) {
    const { workspace } = useWorkspace();
    const mine = useMyStatus(workspace.id);
    if (mine === undefined) return <Skeleton className="igr:h-6 igr:w-24 igr:rounded-md" />;
    if (!mine.agent) return null;
    return mine.team ? <StatusPicker mine={mine} compact={compact} /> : <AloneSwitch mine={mine} compact={compact} />;
}

/**
 * Con un toque en «Almuerzo» queda puesto por una hora; el menú sigue abierto para cambiarla (15 o 30 minutos, 1 hora u otra). El botón dice
 * en qué estás y a qué hora vuelves; en ámbar si ya es la hora.
 */
function StatusPicker({ mine, compact }: { mine: MyStatus; compact: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const calls = useCan('answerCalls') && workspace.calls?.enabled === true;
    const change = useSetMyStatus(workspace.id);
    const clock = useStatusClock(mine.offset);
    const due = useBackDue(mine);
    const [asking, setAsking] = useState<StatusChoice | null>(null);
    const status = mine.status ?? 'off';
    const name = t(`inboxNow.status.${status}`);
    const timed = proposedMinutes(status) !== null;
    const when = timed && mine.back_at !== null ? clockText(mine.back_at, clock) : '';
    const back = when === '' ? null : t(due ? 'inboxNow.mine.wasBackAt' : 'inboxNow.mine.backAt', { when });
    const label = t('inboxNow.mine.button', { status: when !== '' && !due ? t('inboxNow.mine.back', { status: name, when }) : name });
    const length = (minutes: number) => (minutes === 60 ? t('inboxNow.mine.hour') : t('inboxNow.mine.minutes', { count: minutes }));
    const hint = (choice: StatusChoice) => {
        const minutes = proposedMinutes(choice);
        if (minutes !== null) return choice === status ? back : length(minutes);
        return t(choice === 'off' ? 'inboxNow.mine.off' : calls ? 'inboxNow.mine.availableCalls' : 'inboxNow.mine.available');
    };
    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        size="sm"
                        variant="ghost"
                        className={cn('igr:h-8 igr:min-w-0 igr:gap-1.5 igr:px-2 igr:pointer-coarse:h-10', compact ? 'igr:max-w-40 igr:shrink igr:text-caption' : 'igr:max-w-64')}
                        aria-label={label}
                        title={label}
                    >
                        <StatusMark status={status} online={status === 'available'} alert={due} />
                        <span className="igr:truncate">{name}</span>
                        {when !== '' && !due && !compact ? <span className="igr:font-normal igr:text-muted-foreground igr:tabular-nums igr:max-lg:hidden">{timeText(mine.back_at ?? '', clock)}</span> : null}
                        <ChevronDown className="igr:size-3.5 igr:opacity-60" aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="igr:w-76">
                    <DropdownMenuLabel>{mine.by !== null && mine.status !== null ? t('inboxNow.mine.setBy', { name: mine.by, status: name }) : t('inboxNow.mine.title')}</DropdownMenuLabel>
                    {STATUS_CHOICES.map((choice) => {
                        const current = choice === status;
                        const asksTime = proposedMinutes(choice) !== null;
                        return (
                            <div key={choice}>
                                <DropdownMenuItem
                                    role="menuitemradio"
                                    aria-checked={current}
                                    className="igr:items-start igr:pointer-coarse:py-2.5"
                                    onSelect={(e) => {
                                        // Los que piden hora dejan el menú abierto: ya quedó puesto y ahí mismo se ajusta.
                                        if (asksTime) e.preventDefault();
                                        if (!current || (asksTime && due)) change.mutate({ status: choice });
                                    }}
                                >
                                    <StatusMark status={choice} online={choice === 'available'} alert={current && due} className="igr:mt-0.5" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:font-medium">{t(`inboxNow.status.${choice}`)}</span>
                                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{hint(choice)}</span>
                                    </span>
                                    {current ? <Check className="igr:mt-0.5 igr:text-primary" aria-hidden /> : null}
                                </DropdownMenuItem>
                                {current && asksTime ? (
                                    <div role="group" aria-label={t('inboxNow.mine.until')} className="igr:flex igr:flex-wrap igr:gap-1 igr:pt-0.5 igr:pr-2 igr:pb-2 igr:pl-8">
                                        {WAITS.map((minutes) => (
                                            <DropdownMenuItem
                                                key={minutes}
                                                className={CHIP}
                                                aria-label={length(minutes)}
                                                onSelect={(e) => {
                                                    e.preventDefault();
                                                    change.mutate({ status: choice, minutes });
                                                }}
                                            >
                                                {minutes === 60 ? length(minutes) : t('inboxNow.mine.short', { count: minutes })}
                                            </DropdownMenuItem>
                                        ))}
                                        <DropdownMenuItem className={CHIP} onSelect={() => setAsking(choice)}>
                                            {t('inboxNow.mine.other')}
                                        </DropdownMenuItem>
                                    </div>
                                ) : null}
                            </div>
                        );
                    })}
                    <DropdownMenuSeparator />
                    <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t(calls ? 'inboxNow.mine.helpCalls' : 'inboxNow.mine.help')}</p>
                </DropdownMenuContent>
            </DropdownMenu>
            {asking !== null ? <BackAtDialog status={asking} mine={mine} onClose={() => setAsking(null)} /> : null}
        </>
    );
}

const CHIP = 'igr:inline-flex igr:h-7 igr:rounded-md igr:border igr:bg-card igr:px-2 igr:py-0 igr:text-caption igr:font-medium igr:pointer-coarse:h-10';

/** «Otra hora»: en la del negocio, que se dice si el aparato está en otra. */
function BackAtDialog({ status, mine, onClose }: { status: StatusChoice; mine: MyStatus; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useSetMyStatus(workspace.id);
    const clock = useStatusClock(mine.offset);
    const [at, setAt] = useState('');
    const [problem, setProblem] = useState<string | undefined>(undefined);
    const now = clock.now.toISOString();
    const elsewhere = timeText(now, clock) !== timeText(now, { locale: clock.locale, timeZone: undefined });
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-sm">
                <form
                    className="igr:contents"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (at === '') {
                            setProblem(t('inboxNow.mine.missing'));
                            return;
                        }
                        change.mutate({ status, at }, { onSuccess: onClose, onError: (error) => setProblem(errorMessage(error, t)) });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{t('inboxNow.mine.dialogTitle')}</DialogTitle>
                        <DialogDescription>{t('inboxNow.mine.dialogHelp')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('inboxNow.mine.time')} error={problem} hint={elsewhere ? t('inboxNow.mine.zone', { time: timeText(now, clock) }) : undefined}>
                        {(field) => (
                            <Input
                                {...field}
                                type="time"
                                value={at}
                                autoFocus
                                className="igr:w-36"
                                onChange={(e) => {
                                    setAt(e.target.value);
                                    setProblem(undefined);
                                }}
                            />
                        )}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={change.isPending}>
                            {t('inboxNow.mine.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Una persona sola: prender y apagar, como antes. Sin nadie más, por qué no está y hasta cuándo no le sirve a nadie. */
function AloneSwitch({ mine, compact }: { mine: MyStatus; compact: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const change = useSetMyStatus(workspace.id);
    const on = mine.status === 'available';
    const control = <Switch size="sm" checked={on} onCheckedChange={(next) => change.mutate({ status: next ? 'available' : 'off' })} aria-label={t('inbox.available')} />;
    if (compact) {
        // Celular: el interruptor con su texto (0.84.0: solo, no se sabía qué prendía).
        return (
            <label className="igr:flex igr:h-8 igr:cursor-pointer igr:items-center igr:gap-1.5 igr:px-1 igr:pointer-coarse:h-10">
                <span className={cn('igr:text-caption igr:font-medium igr:whitespace-nowrap igr:max-[349px]:sr-only', on ? 'igr:text-success' : 'igr:text-muted-foreground')} aria-hidden>
                    {t('inbox.available')}
                </span>
                {control}
            </label>
        );
    }
    return (
        <Tooltip content={t('inbox.availableHelp')} side="bottom">
            <label className="igr:flex igr:h-8 igr:cursor-pointer igr:items-center igr:gap-2 igr:rounded-md igr:px-2 igr:text-caption igr:font-medium igr:text-muted-foreground igr:transition-colors igr:hover:bg-accent">
                {control}
                <span className={cn('igr:whitespace-nowrap igr:max-lg:sr-only', on && 'igr:text-success')}>{t(on ? 'inbox.available' : 'inbox.unavailable')}</span>
            </label>
        </Tooltip>
    );
}
