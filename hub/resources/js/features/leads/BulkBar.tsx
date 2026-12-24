import { UserRound, UsersRound, Waypoints, X } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { type BulkResult, type LeadSelection, useBulkLeads, useTeam } from './api';
import { useLostReasons } from './close/api';
import { BulkLeft } from './close/BulkLeft';
import { lostBody, lostStart } from './close/lost';
import { LostReasonField } from './close/LostReasonField';
import type { Stage } from './types';

/** Leads por cambio (`LeadBulkController::MAX`). */
export const MAX_BULK_LEADS = 500;

/**
 * Lo que se puede hacer con los leads elegidos en la lista (0.78.0): cambiar de etapa o de vendedor. «Todos los que
 * cumplen los filtros» se ofrece hasta el tope del hub. Si la etapa pide datos (0.92.0), pasan los completos y se ve cuáles quedaron y qué
 * les falta (`BulkLeft`).
 */
export function BulkBar({
    selection,
    count,
    total,
    canSelectAll,
    stages,
    onSelectAll,
    onClear,
}: {
    selection: LeadSelection;
    count: number;
    total: number;
    canSelectAll: boolean;
    stages: Stage[];
    onSelectAll: () => void;
    onClear: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canReassign = useCan('viewAllContacts');
    const [change, setChange] = useState<'stage' | 'owner' | null>(null);
    const n = (value: number) => ({ count: value, formatted: formatNumber(value, workspace.locale) });
    return (
        <div
            role="region"
            aria-label={t('leads.bulk.label')}
            className="igr:sticky igr:bottom-3 igr:z-10 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:rounded-xl igr:border igr:bg-popover igr:px-3 igr:py-2 igr:shadow-lg"
        >
            <span className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-medium igr:tabular-nums">
                <UsersRound className="igr:size-4 igr:text-primary" aria-hidden />
                {t('leads.bulk.selected', n(count))}
            </span>
            {canSelectAll && total <= MAX_BULK_LEADS ? (
                <Button variant="link" size="sm" onClick={onSelectAll}>
                    {t('leads.bulk.selectAll', n(total))}
                </Button>
            ) : null}
            <div className="igr:ml-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button variant="outline" size="sm" onClick={() => setChange('stage')} aria-haspopup="dialog">
                    <Waypoints />
                    {t('leads.bulk.stage')}
                </Button>
                {canReassign ? (
                    <Button variant="outline" size="sm" onClick={() => setChange('owner')} aria-haspopup="dialog">
                        <UserRound />
                        {t('leads.bulk.owner')}
                    </Button>
                ) : null}
                <Button variant="ghost" size="icon" className="igr:size-8" onClick={onClear} aria-label={t('leads.bulk.clear')}>
                    <X />
                </Button>
            </div>
            {change !== null ? <BulkDialog change={change} selection={selection} count={count} stages={stages} onClose={() => setChange(null)} onDone={onClear} /> : null}
        </div>
    );
}

function BulkDialog({
    change,
    selection,
    count,
    stages,
    onClose,
    onDone,
}: {
    change: 'stage' | 'owner';
    selection: LeadSelection;
    count: number;
    stages: Stage[];
    onClose: () => void;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useBulkLeads(workspace.id);
    const team = useTeam(workspace.id);
    // «Ganado» se marca uno por uno: cada venta pide su valor.
    const targets = stages.filter((s) => s.kind !== 'won');
    const [value, setValue] = useState('');
    const [reason, setReason] = useState(() => lostStart(null));
    const [result, setResult] = useState<BulkResult | null>(null);
    const reasons = useLostReasons(workspace.id, change === 'stage');
    const id = useId();
    const target = change === 'stage' ? targets.find((s) => s.key === value) : undefined;
    const lost = target?.kind === 'lost';
    const n = (amount: number) => ({ count: amount, formatted: formatNumber(amount, workspace.locale) });

    const submit = (anyway = false) =>
        save.mutate(
            change === 'stage'
                ? { selection, to_stage: value, ...(lost ? lostBody(reason, reasons.data) : { lost_reason: null }), ...(anyway ? { anyway } : {}) }
                : { selection, owner_id: value === 'none' ? null : value },
            {
                onSuccess: (r) => {
                    if ((r.left_count ?? 0) > 0) {
                        setResult(r);
                        return;
                    }
                    toast.success(t('leads.bulk.done', n(r.changed)), r.won > 0 ? t('leads.bulk.wonKept', n(r.won)) : undefined);
                    onClose();
                    onDone();
                },
            },
        );

    if (result !== null) {
        // Los completos ya se movieron: al cerrar, la selección que queda es de la que faltó.
        const leave = () => {
            onClose();
            onDone();
        };
        return (
            <Dialog open onOpenChange={(open) => (!open ? leave() : undefined)}>
                <DialogContent>
                    <BulkLeft result={result} stage={target?.label ?? ''} busy={save.isPending} error={save.isError ? errorMessage(save.error, t) : undefined} onAnyway={() => submit(true)} onClose={leave} />
                </DialogContent>
            </Dialog>
        );
    }

    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t(change === 'stage' ? 'leads.bulk.stageTitle' : 'leads.bulk.ownerTitle')}</DialogTitle>
                    <DialogDescription>{t(change === 'stage' ? 'leads.bulk.stageHelp' : 'leads.bulk.ownerHelp', n(count))}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (value !== '' && !save.isPending) {
                            submit();
                        }
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${id}-value`}>{t(change === 'stage' ? 'leads.bulk.toStage' : 'leads.drawer.owner')}</Label>
                        <Select id={`${id}-value`} value={value} onChange={(e) => setValue(e.target.value)}>
                            <option value="" disabled>
                                {t('leads.bulk.pick')}
                            </option>
                            {change === 'stage' ? (
                                targets.map((s) => (
                                    <option key={s.key} value={s.key}>
                                        {s.label}
                                    </option>
                                ))
                            ) : (
                                <>
                                    <option value="none">{t('leads.unassigned')}</option>
                                    {(team.data?.data ?? []).map((m) => (
                                        <option key={m.id} value={m.id}>
                                            {m.name}
                                        </option>
                                    ))}
                                </>
                            )}
                        </Select>
                    </div>
                    {lost ? <LostReasonField value={reason} onChange={setReason} /> : null}
                    <FieldError message={save.isError ? errorMessage(save.error, t) : undefined} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending} disabled={value === ''}>
                            {t('leads.bulk.submit', n(count))}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
