import { useQueryClient } from '@tanstack/react-query';
import { CalendarCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { blockedByError } from '@/lib/staleQuery';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { agendaKeys } from './api';
import { goingOut, unmarkedDays, type Marks } from './unmarked';
import { undoMarks, useMarkVisits, useUnmarked, type UnmarkedVisit } from './unmarkedApi';

/**
 * «¿Quiénes llegaron?» (0.94.0): las citas que ya pasaron y nadie marcó, para marcarlas todas en un minuto. Dice antes de guardar qué le
 * sale a cada quien, y a las de hace más de una semana no se les escribe salvo que se pida.
 */
export function UnmarkedSheet({ onClose }: { onClose: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const unmarked = useUnmarked(workspace.id);
    const mark = useMarkVisits(workspace.id);
    const [marks, setMarks] = useState<Marks>({});
    const [writeOld, setWriteOld] = useState(false);
    const rows = unmarked.data?.data ?? [];
    const chosen = rows.filter((r) => marks[r.id] !== undefined);
    const out = goingOut(chosen, marks, unmarked.data?.sends, writeOld);

    const close = () => {
        dropUnsaved();
        onClose();
    };
    const undo = (token: string) =>
        undoMarks(workspace.id, token)
            .then(({ undone }) => toast.success(t('unmarkedVisits.undone', { count: undone })))
            .catch((error: unknown) => toast.error(t('unmarkedVisits.undoFailed'), isApiError(error) ? error.message : undefined))
            .finally(() => void Promise.all([qc.invalidateQueries({ queryKey: agendaKeys.all(workspace.id) }), qc.invalidateQueries({ queryKey: ['measurement', workspace.id, 'ad-visits'] })]));
    const save = () => {
        if (chosen.length === 0) return;
        const all = chosen.length === (unmarked.data?.total ?? 0);
        mark.mutate(
            { marks: chosen.map((r) => ({ id: r.id, arrived: marks[r.id] === true })), write_old: writeOld },
            {
                onSuccess: (res) => {
                    setMarks({});
                    const notes = [res.skipped > 0 ? t('unmarkedVisits.skipped', { count: res.skipped }) : null, out.arrived.length + out.missed.length > 0 ? t('unmarkedVisits.wait') : null].filter(Boolean).join(' ') || undefined;
                    const { undo: token } = res;
                    if (token === null) toast.info(t('unmarkedVisits.done', { count: res.marked }), notes);
                    else toast.undo(t('unmarkedVisits.done', { count: res.marked }), t('unmarkedVisits.undo'), () => void undo(token), notes);
                    if (all) close();
                },
                onError: (error) => toast.error(t('errors.title'), isApiError(error) ? error.message : undefined),
            },
        );
    };
    useUnsaved(chosen.length > 0, save, { within: ['sin-marcar'] });

    const time = dateTimeFormat(i18n.language, { timeZone: workspace.timezone, hour: 'numeric', minute: '2-digit' });
    const dayTitle = dateTimeFormat(i18n.language, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' });
    const names = (sends: { kind: string; name: string }[]) =>
        new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(sends.map((s) => (s.kind === 'flow' ? t('unmarkedVisits.flow', { name: s.name }) : t(`unmarkedVisits.${s.name}`))));
    const rest = rows.filter((r) => marks[r.id] === undefined);
    const markRest = () => setMarks({ ...marks, ...Object.fromEntries(rest.map((r) => [r.id, true])) });

    return (
        <Sheet open onOpenChange={(open) => (open ? null : close())}>
            <SheetContent side="right" dirty={chosen.length > 0} className="igr:max-w-lg">
                <SheetHeader>
                    <SheetTitle>{t('unmarkedVisits.title')}</SheetTitle>
                    {unmarked.data && unmarked.data.total > 0 ? <SheetDescription>{t('unmarkedVisits.help', { count: unmarked.data.total })}</SheetDescription> : null}
                </SheetHeader>
                <SheetBody className="igr:space-y-4">
                    <StaleLine query={unmarked} className="igr:mb-0" />
                    {blockedByError(unmarked) ? (
                        <ErrorState error={unmarked.error} onRetry={() => void unmarked.refetch()} />
                    ) : unmarked.isPending ? (
                        [0, 1, 2, 3].map((i) => <Skeleton key={i} className="igr:h-14 igr:rounded-lg" />)
                    ) : rows.length === 0 ? (
                        <EmptyState icon={CalendarCheck} title={t('unmarkedVisits.empty')} description={t('unmarkedVisits.emptyHelp')} />
                    ) : (
                        <>
                            <div className="igr:flex igr:flex-wrap igr:gap-2">
                                {rest.length > 0 ? (
                                    <Button size="sm" variant="outline" onClick={markRest}>
                                        <CalendarCheck />
                                        {t(chosen.length > 0 ? 'unmarkedVisits.others' : 'unmarkedVisits.all')}
                                    </Button>
                                ) : null}
                                {chosen.length > 0 ? (
                                    <Button size="sm" variant="ghost" onClick={() => setMarks({})}>
                                        {t('unmarkedVisits.clear')}
                                    </Button>
                                ) : null}
                            </div>
                            {unmarkedDays(rows, workspace.timezone).map(({ day, visits }) => (
                                <section key={day} aria-labelledby={`sin-marcar-${day}`}>
                                    <h3 id={`sin-marcar-${day}`} className="igr:mb-1 igr:text-caption igr:font-medium igr:text-muted-foreground igr:first-letter:uppercase">
                                        {dayTitle.format(new Date(`${day}T12:00:00Z`))}
                                    </h3>
                                    <ul className="igr:divide-y igr:rounded-xl igr:border">
                                        {visits.map((v) => (
                                            <VisitRow key={v.id} visit={v} time={time.format(new Date(v.starts_at))} value={marks[v.id]} onChange={(arrived) => setMarks({ ...marks, [v.id]: arrived })} />
                                        ))}
                                    </ul>
                                </section>
                            ))}
                            {(unmarked.data?.total ?? 0) > rows.length ? <p className="igr:text-support igr:text-muted-foreground">{t('unmarkedVisits.limit', { n: formatNumber(rows.length, workspace.locale) })}</p> : null}
                        </>
                    )}
                </SheetBody>
                {rows.length > 0 ? (
                    <SheetFooter className="igr:flex-col igr:gap-3">
                        {chosen.length > 0 ? (
                            <div className="igr:space-y-3 igr:text-support igr:text-muted-foreground" aria-live="polite">
                                <p>
                                    {[
                                        out.arrived.length > 0 ? t('unmarkedVisits.goesArrived', { what: names(out.arrived) }) : null,
                                        out.missed.length > 0 ? t('unmarkedVisits.goesMissed', { what: names(out.missed) }) : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' ') || t(out.silent ? 'unmarkedVisits.nothingOld' : 'unmarkedVisits.nothing')}
                                </p>
                                {out.askOld ? <Switch checked={writeOld} onCheckedChange={setWriteOld} label={t('unmarkedVisits.writeOld')} description={t('unmarkedVisits.writeOldHelp')} /> : null}
                            </div>
                        ) : null}
                        <div className="igr:flex igr:justify-end igr:gap-2">
                            <Button variant="ghost" onClick={close}>
                                {t('common.cancel')}
                            </Button>
                            <Button onClick={save} disabled={chosen.length === 0} loading={mark.isPending}>
                                {chosen.length === 0 ? t('common.save') : t('unmarkedVisits.save', { count: chosen.length })}
                            </Button>
                        </div>
                    </SheetFooter>
                ) : null}
            </SheetContent>
        </Sheet>
    );
}

function VisitRow({ visit, time, value, onChange }: { visit: UnmarkedVisit; time: string; value: boolean | undefined; onChange: (arrived: boolean) => void }) {
    const { t } = useTranslation();
    const name = visit.contact.name ?? t('unmarkedVisits.someone');
    return (
        <li className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-2 igr:px-3 igr:py-2.5">
            <div className="igr:min-w-0 igr:flex-1 igr:basis-44">
                <p className="igr:text-body igr:font-medium igr:break-words">{name}</p>
                <p className="igr:text-caption igr:text-muted-foreground">{[time, visit.service, visit.staff ? t('unmarkedVisits.with', { staff: visit.staff }) : null].filter(Boolean).join(' · ')}</p>
                {visit.by_app ? <p className="igr:text-caption igr:text-muted-foreground">{t('unmarkedVisits.byApp')}</p> : null}
            </div>
            <SegmentedControl<'arrived' | 'missed' | ''>
                size="sm"
                label={t('unmarkedVisits.ask', { name })}
                value={value === undefined ? '' : value ? 'arrived' : 'missed'}
                onChange={(v) => onChange(v === 'arrived')}
                options={[
                    { value: 'arrived', label: t('unmarkedVisits.arrived') },
                    { value: 'missed', label: t('unmarkedVisits.missed') },
                ]}
            />
        </li>
    );
}
