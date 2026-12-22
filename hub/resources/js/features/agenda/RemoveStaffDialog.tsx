import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useAgendaMutations } from './api';
import { localDate, localTime } from './model';
import type { HandOverResult, Staff } from './types';

const KEEP = 'keep';

/**
 * Quitar a alguien de la agenda (0.78.0): si tiene citas por atender pregunta quién las recibe, y al terminar dice
 * cuáles no se pudieron pasar y por qué.
 */
export function RemoveStaffDialog({ staff, people, tz, onClose, onRemoved }: { staff: Staff; people: Staff[]; tz: string; onClose: () => void; onRemoved: () => void }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const { deleteStaff } = useAgendaMutations(workspace.id);
    const others = people.filter((p) => p.active && p.id !== staff.id);
    const upcoming = staff.upcoming ?? 0;
    const asks = upcoming > 0 && others.length > 0;
    const [to, setTo] = useState('');
    const [result, setResult] = useState<HandOverResult | null>(null);
    const receiver = others.find((p) => p.id === to)?.name ?? '';

    const remove = () =>
        deleteStaff.mutate(
            { id: staff.id, moveTo: asks && to !== KEEP ? to : null },
            {
                onSuccess: (res) => {
                    if (res !== null && res.left.length > 0) {
                        setResult(res);
                        return;
                    }
                    toast.success(res !== null && res.moved > 0 ? t('agenda.staff.handOver.done', { count: res.moved, name: receiver }) : t('agenda.staff.removed'));
                    onRemoved();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    if (result !== null) {
        return (
            <Dialog open onOpenChange={(o) => !o && onRemoved()}>
                <DialogContent className="igr:max-h-[90dvh] igr:max-w-md igr:overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>{t('agenda.staff.handOver.leftTitle', { count: result.left.length })}</DialogTitle>
                        <DialogDescription>
                            {result.moved > 0 ? `${t('agenda.staff.handOver.done', { count: result.moved, name: receiver })} ` : ''}
                            {t('agenda.staff.handOver.leftHelp', { name: staff.name })}
                        </DialogDescription>
                    </DialogHeader>
                    <ul className="igr:divide-y igr:rounded-lg igr:border igr:text-support">
                        {result.left.map((a) => (
                            <li key={a.id} className="igr:px-3 igr:py-2">
                                <span className="igr:block igr:font-medium">{[a.contact?.name ?? t('agenda.calendar.noContact'), a.service?.name].filter(Boolean).join(' · ')}</span>
                                <span className="igr:block igr:text-muted-foreground">
                                    {new Intl.DateTimeFormat(i18n.language, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${localDate(a.starts_at, tz)}T12:00:00Z`))},{' '}
                                    {localTime(a.starts_at, tz, i18n.language)}
                                </span>
                                <span className="igr:block igr:text-warning">{t(`agenda.staff.handOver.reason.${a.reason}`, { name: receiver })}</span>
                            </li>
                        ))}
                    </ul>
                    <DialogFooter>
                        <Button onClick={onRemoved}>{t('agenda.staff.handOver.close')}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    }

    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={t('agenda.staff.removeTitle', { name: staff.name })}
            description={upcoming > 0 ? (asks ? t('agenda.staff.handOver.help', { count: upcoming }) : t('agenda.staff.handOver.nobody', { count: upcoming })) : t('agenda.staff.removeHelp')}
            confirmLabel={t('agenda.staff.remove')}
            tone="danger"
            loading={deleteStaff.isPending}
            confirmDisabled={asks && to === ''}
            onConfirm={remove}
        >
            {asks ? (
                <div>
                    <Label htmlFor="hand-over">{t('agenda.staff.handOver.label')}</Label>
                    <Select id="hand-over" className="igr:mt-1" value={to} onChange={(e) => setTo(e.target.value)}>
                        <option value="">{t('agenda.staff.handOver.choose')}</option>
                        {others.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                            </option>
                        ))}
                        <option value={KEEP}>{t('agenda.staff.handOver.keep')}</option>
                    </Select>
                    <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t(to === KEEP ? 'agenda.staff.handOver.keepHelp' : 'agenda.staff.handOver.moveHelp', { name: staff.name })}</p>
                </div>
            ) : null}
        </ConfirmDialog>
    );
}
