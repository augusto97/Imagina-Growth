import { Bot, CheckCircle2, Clock, Loader2, type LucideIcon, MailOpen, MoreHorizontal, Tag, UserCheck, UserRound, Users, UserX, X, Zap } from 'lucide-react';
import { type ComponentProps, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/api/queries';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAgentSettings } from '@/features/agent/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useInboxAgents } from '../api';
import { lazyDialog } from '../lazyDialog';
import { customRange, isLocalDateTime, offeredPresets, useLater } from '../later';
import { teamAvailability, useInboxTeams } from '../routing';
import { useCloseChat } from '../outcomes/closing';
import { OutcomePicker } from '../outcomes/OutcomePicker';
import type { Outcome } from '../outcomes/types';
import { useStatusClock } from '../statusClock';
import { PersonStatusLine } from '../StatusMark';
import { BulkLabels } from './BulkLabels';
import type { BulkReply } from './BulkReply';
import { MAX_PICKS } from './picks';
import { shortTime } from './results';
import type { BulkMenu, PicksControl } from './usePicks';

const LazyBulkReply = lazyDialog<ComponentProps<typeof BulkReply>>(() => import('./BulkReply').then((m) => m.BulkReply));

/**
 * La barra con lo que se les hace a los chats elegidos (0.88.0, docs/diseno/equipo-en-orden.md §2.1). Va al pie de la lista y le quita
 * alto en vez de ponerse encima: no tapa ningún chat ni la barra del celular, y en el computador la lista no se corre bajo el puntero al
 * aparecer. Dos renglones: cuántos van, y las acciones con su nombre.
 */
export function BulkBar({ bulk }: { bulk: PicksControl }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { count, menu, setMenu, run, busy } = bulk;
    const agent = useAgentSettings(workspace.id).data?.settings;
    const agentOn = agent?.enabled === true && agent.default_mode !== 'off';
    // Cerrar uno no cierra el que se abrió desde él («Más» abre las respuestas rápidas).
    const of = (name: BulkMenu) => ({ open: menu === name, onOpenChange: (open: boolean) => setMenu((now) => (open ? name : now === name ? null : now)) });
    return (
        <div role="region" aria-label={t('inboxBulk.bar.label')} aria-busy={busy !== null} className="igr:shrink-0 igr:border-t igr:bg-card igr:px-1.5 igr:pt-1.5 igr:pb-1.5 igr:shadow-[0_-6px_16px_-10px_rgb(0_0_0/0.18)]">
            <div className="igr:flex igr:min-h-9 igr:items-center igr:gap-1 igr:pl-2">
                <p aria-live="polite" className="igr:min-w-0 igr:flex-1">
                    <span className="igr:block igr:truncate igr:text-support igr:font-semibold igr:tabular-nums">{t('inboxBulk.bar.count', { count })}</span>
                    {bulk.hidden > 0 || bulk.full ? (
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{bulk.hidden > 0 ? t('inboxBulk.bar.hidden', { count: bulk.hidden }) : t('inboxBulk.bar.max')}</span>
                    ) : null}
                </p>
                {bulk.canPickAll ? (
                    <Button size="sm" variant="ghost" className="igr:shrink-0 igr:px-2 igr:text-primary igr:hover:text-primary" title={t('inboxBulk.bar.allHelp', { count: MAX_PICKS })} loading={bulk.loadingAll} onClick={() => void bulk.pickAll()}>
                        {t('inboxBulk.bar.all')}
                    </Button>
                ) : null}
                <Button size="icon" variant="ghost" className="igr:size-8 igr:shrink-0 igr:text-muted-foreground" aria-label={t('inboxBulk.bar.clear')} title={t('inboxBulk.bar.clear')} aria-keyshortcuts="Escape" onClick={bulk.clear}>
                    <X aria-hidden />
                </Button>
            </div>
            <div className="igr:grid igr:grid-cols-5 igr:gap-0.5">
                <DropdownMenu {...of('assign')}>
                    <DropdownMenuTrigger asChild>
                        <BarButton icon={UserRound} label={t('inboxBulk.do.assign')} working={busy === 'assign'} />
                    </DropdownMenuTrigger>
                    {menu === 'assign' ? <AssignMenu bulk={bulk} /> : null}
                </DropdownMenu>
                <DropdownMenu {...of('labels')}>
                    <DropdownMenuTrigger asChild aria-haspopup="dialog">
                        <BarButton icon={Tag} label={t('inboxBulk.do.labels')} working={busy === 'labels'} />
                    </DropdownMenuTrigger>
                    {menu === 'labels' ? <BulkLabels bulk={bulk} /> : null}
                </DropdownMenu>
                <SnoozeMenu bulk={bulk} {...of('snooze')} />
                <BarButton icon={CheckCircle2} label={t('inboxBulk.do.close')} aria-haspopup="dialog" working={busy === 'close'} onClick={() => setMenu('close')} />
                <DropdownMenu {...of('more')}>
                    <DropdownMenuTrigger asChild>
                        <BarButton icon={MoreHorizontal} label={t('inboxBulk.do.more')} working={busy === 'read' || busy === 'give_back' || busy === 'quick_reply'} />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" side="top" className="igr:w-64">
                        <DropdownMenuItem onSelect={() => setMenu('reply')}>
                            <Zap aria-hidden />
                            {t('inboxBulk.use.menu')}
                        </DropdownMenuItem>
                        {agentOn ? (
                            <DropdownMenuItem onSelect={() => run({ action: 'give_back' })}>
                                <Bot aria-hidden />
                                {t('inboxBulk.do.giveBack')}
                            </DropdownMenuItem>
                        ) : null}
                        <DropdownMenuItem onSelect={() => run({ action: 'read' })}>
                            <MailOpen aria-hidden />
                            {t('inboxBulk.do.read')}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            <CloseMany bulk={bulk} open={menu === 'close'} onClose={() => setMenu(null)} />
            <LazyBulkReply open={menu === 'reply'} bulk={bulk} onClose={() => setMenu(null)} />
        </div>
    );
}

/**
 * Cerrar los elegidos. Lo dice antes (§2.2): a nadie le llega un mensaje. Y si el negocio pregunta cómo terminó cada chat (§4), aquí se elige
 * uno para todos, o ninguno; los de familia, equipo y proveedores no cuentan.
 */
function CloseMany({ bulk, open, onClose }: { bulk: PicksControl; open: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { count, chosen, run, busy } = bulk;
    const { settings, counts } = useCloseChat(useMe().data?.user.id);
    const [outcome, setOutcome] = useState<Outcome | null>(null);
    // Cada vez que se abre, sin ninguno elegido.
    const [was, setWas] = useState(open);
    if (was !== open) {
        setWas(open);
        if (open) setOutcome(null);
    }
    const asks = settings !== undefined && settings.mode !== 'skip' && chosen.some(counts);
    const required = asks && settings.mode === 'required';
    return (
        <ConfirmDialog
            open={open}
            onOpenChange={(next) => (next ? undefined : onClose())}
            title={t('inboxBulk.close.title', { count })}
            description={t('inboxBulk.close.help')}
            confirmLabel={t('inboxBulk.close.confirm', { count })}
            confirmDisabled={required && outcome === null}
            loading={busy === 'close'}
            onConfirm={() => run({ action: 'close', ...(outcome ? { outcome: outcome.key } : {}) }, outcome ? { name: outcome.name } : {})}
        >
            {asks ? (
                <OutcomePicker
                    title={t('inboxBulk.close.outcome', { count })}
                    help={t(required ? 'inboxBulk.close.must' : 'inboxBulk.close.same', { count })}
                    outcomes={settings.outcomes}
                    value={outcome}
                    onChange={setOutcome}
                />
            ) : null}
        </ConfirmDialog>
    );
}

/** Una acción de la barra: el ícono y su nombre debajo, con todo el ancho para el dedo. */
function BarButton({ icon: Icon, label, working, className, ...props }: { icon: LucideIcon; label: string; working: boolean } & ComponentProps<'button'>) {
    return (
        <button
            type="button"
            className={cn(
                'igr:flex igr:h-12 igr:min-w-0 igr:flex-col igr:items-center igr:justify-center igr:gap-0.5 igr:rounded-md igr:text-caption igr:font-medium igr:outline-none igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:data-[state=open]:bg-accent',
                className,
            )}
            {...props}
        >
            {working ? <Loader2 className="igr:size-4.5 igr:shrink-0 igr:animate-spin" aria-hidden /> : <Icon className="igr:size-4.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />}
            <span className="igr:max-w-full igr:truncate igr:px-0.5">{label}</span>
        </button>
    );
}

/** A quién: como en cada chat. Dárselos a otra persona es de quien ve todos los chats. */
function AssignMenu({ bulk }: { bulk: PicksControl }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seesAll = useCan('viewAllContacts');
    const me = useMe().data?.user;
    const agents = useInboxAgents(workspace.id).data?.data ?? [];
    const teams = useInboxTeams(workspace.id).data?.data ?? [];
    const { count, chosen, run } = bulk;
    return (
        <DropdownMenuContent align="start" side="top" className="igr:w-64">
            <DropdownMenuLabel>{t('inboxBulk.assign.title', { count })}</DropdownMenuLabel>
            {me ? (
                <DropdownMenuItem onSelect={() => run({ action: 'assign', user_id: me.id }, { me: true, name: me.name })}>
                    <UserCheck aria-hidden />
                    {t('inboxBulk.assign.me', { count })}
                </DropdownMenuItem>
            ) : null}
            {seesAll
                ? agents
                      .filter((a) => a.id !== me?.id)
                      .map((a) => (
                          <DropdownMenuItem key={a.id} onSelect={() => run({ action: 'assign', user_id: a.id }, { name: a.name })}>
                              <Avatar name={a.name} seed={a.id} size="xs" />
                              <span className="igr:min-w-0 igr:flex-1">
                                  <span className="igr:block igr:truncate">{a.name}</span>
                                  <PersonStatusLine person={a} />
                              </span>
                          </DropdownMenuItem>
                      ))
                : null}
            {teams.length > 0 ? (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuLabel>{t('inbox.teams.passTo')}</DropdownMenuLabel>
                    {teams.map((tm) => (
                        <DropdownMenuItem key={tm.id} onSelect={() => run({ action: 'assign', team_id: tm.id }, { name: tm.name })}>
                            <Users aria-hidden />
                            <span className="igr:min-w-0 igr:flex-1 igr:truncate">{tm.name}</span>
                            <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{t('inbox.teams.onlineShort', { count: teamAvailability(tm).online })}</span>
                        </DropdownMenuItem>
                    ))}
                </>
            ) : null}
            {chosen.some((c) => c.assignee !== null) ? (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem onSelect={() => run({ action: 'assign', user_id: null })}>
                        <UserX aria-hidden />
                        {t('inboxBulk.assign.nobody', { count })}
                    </DropdownMenuItem>
                </>
            ) : null}
        </DropdownMenuContent>
    );
}

/** Hasta cuándo: las horas las pone el hub, en la hora del negocio (las de «Recuérdame», pedidas con el primero de los elegidos). */
function SnoozeMenu({ bulk, open, onOpenChange }: { bulk: PicksControl; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { count, chosen, run, busy } = bulk;
    const [custom, setCustom] = useState(false);
    const clock = useStatusClock();
    const later = useLater(workspace.id, chosen[0]?.id ?? '', open && chosen[0] !== undefined).data;
    const timeZone = later?.timezone ?? workspace.timezone;
    return (
        <>
            <DropdownMenu open={open} onOpenChange={onOpenChange}>
                <DropdownMenuTrigger asChild>
                    <BarButton icon={Clock} label={t('inboxBulk.do.snooze')} working={busy === 'snooze'} />
                </DropdownMenuTrigger>
                <DropdownMenuContent side="top" className="igr:w-64">
                    <DropdownMenuLabel>{t('inboxBulk.snooze.title', { count })}</DropdownMenuLabel>
                    {offeredPresets(later).map((key) => {
                        const at = later?.presets.find((p) => p.key === key)?.at;
                        return (
                            <DropdownMenuItem key={key} onSelect={() => run({ action: 'snooze', preset: key })}>
                                <span className="igr:min-w-0 igr:flex-1">{t(`inbox.later.presets.${key}`)}</span>
                                {at ? <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{shortTime(at, clock)}</span> : null}
                            </DropdownMenuItem>
                        );
                    })}
                    <DropdownMenuItem onSelect={() => setCustom(true)}>{t('inbox.later.presets.custom')}</DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t('inboxBulk.snooze.help', { count })}</p>
                </DropdownMenuContent>
            </DropdownMenu>
            {custom ? <SnoozeAt count={count} maxDays={later?.max_days ?? 30} timeZone={timeZone} onClose={() => setCustom(false)} onSave={(at) => run({ action: 'snooze', at })} /> : null}
        </>
    );
}

/** «Otra fecha y hora». */
function SnoozeAt({ count, maxDays, timeZone, onClose, onSave }: { count: number; maxDays: number; timeZone: string; onClose: () => void; onSave: (at: string) => void }) {
    const { t } = useTranslation();
    const [at, setAt] = useState('');
    const range = customRange(new Date(), timeZone, maxDays);
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent dirty={false} aria-describedby={undefined} className="igr:max-w-sm">
                <DialogHeader>
                    <DialogTitle>{t('inboxBulk.snooze.title', { count })}</DialogTitle>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!isLocalDateTime(at)) return;
                        onSave(at);
                        onClose();
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="bulk-snooze-at">{t('inboxBulk.snooze.field')}</Label>
                        <Input id="bulk-snooze-at" type="datetime-local" autoFocus value={at} min={range.min} max={range.max} onChange={(e) => setAt(e.target.value)} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!isLocalDateTime(at)}>
                            {t('inboxBulk.snooze.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
