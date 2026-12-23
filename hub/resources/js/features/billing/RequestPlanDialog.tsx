import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { type BillingCycle, type PlanInfo, useRequestPlan } from './api';

/** Pedirle el plan al equipo de la plataforma. `keep`: es el que ya está probando y quiere quedarse con él (0.84.0). */
export function RequestPlanDialog({ plan, cycle, keep, onClose }: { plan: PlanInfo; cycle: BillingCycle; keep: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const request = useRequestPlan(workspace.id);
    const [note, setNote] = useState('');
    const send = () =>
        request.mutate(
            { plan_id: plan.id, billing_cycle: cycle, ...(note.trim() !== '' ? { note: note.trim() } : {}) },
            {
                onSuccess: () => {
                    toast.success(t('billing.compare.sent'));
                    onClose();
                },
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t(keep ? 'billing.compare.keepTitle' : 'billing.compare.dialogTitle', { plan: plan.name })}</DialogTitle>
                    <DialogDescription>
                        {t(keep ? 'billing.compare.keepBody' : 'billing.compare.dialogBody')}
                        {cycle === 'annual' ? ` ${t('billing.annual.dialog')}` : ''}
                    </DialogDescription>
                </DialogHeader>
                <Field label={t('billing.compare.note')} optional>
                    {(field) => <Textarea {...field} value={note} maxLength={500} rows={3} onChange={(e) => setNote(e.target.value)} />}
                </Field>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button loading={request.isPending} onClick={send}>
                        {t('billing.compare.send')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
