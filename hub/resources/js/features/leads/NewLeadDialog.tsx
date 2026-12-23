import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { serverProblems } from '@/lib/forms';
import { toast } from '@/stores/toast';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { leadKeys } from './api';
import { FunnelFields, openStages } from './FunnelFields';
import type { LeadDetail, Pipeline } from './types';

/**
 * «Nuevo lead» (K1, modulos.md M18): la persona (una que ya está o una nueva, agregada ahí mismo), el servicio y el valor
 * estimado. Entra al embudo con origen «manual» (`POST leads`). Con más de un embudo (0.78.0) se elige a cuál y en qué
 * etapa; viene marcado el que se estaba mirando.
 */
export default function NewLeadDialog({
    open,
    onOpenChange,
    onCreated,
    pipelines = [],
    pipeline = '',
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onCreated: (leadId: string) => void;
    pipelines?: Pipeline[];
    /** El embudo que se está mirando; vacío es el principal. */
    pipeline?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const [contact, setContact] = useState<ContactHit | null>(null);
    const [service, setService] = useState('');
    const [value, setValue] = useState('');
    const viewed = pipelines.find((p) => p.id === pipeline) ?? pipelines.find((p) => p.is_default) ?? pipelines[0];
    const [funnel, setFunnel] = useState<{ pipeline: string; stage: string } | null>(null);
    const into = funnel ?? { pipeline: viewed?.id ?? '', stage: openStages(viewed)[0]?.key ?? '' };
    const several = pipelines.length > 1;
    const create = useMutation({
        mutationFn: () =>
            api.post<LeadDetail>(`${wsPath(workspace.id)}/leads`, {
                contact_id: contact?.id,
                service: service.trim() === '' ? undefined : service.trim(),
                value: value === '' ? undefined : Number(value),
                ...(several ? into : {}),
            }),
        onSuccess: (lead) => {
            void qc.invalidateQueries({ queryKey: leadKeys.all(workspace.id) });
            if (lead.already_open) toast.info(t('contacts.manual.lead.already'));
            else toast.success(t('contacts.manual.lead.done'));
            onCreated(lead.id);
            onOpenChange(false);
        },
    });
    const problems = serverProblems(create.error, ['service', 'value'], t('errors.generic'));

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:top-[6dvh] igr:max-h-[88dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('contacts.manual.lead.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.manual.lead.description')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (contact !== null && !create.isPending) {
                            create.mutate();
                        }
                    }}
                >
                    <div>
                        <Label htmlFor="new-lead-contact">{t('contacts.manual.lead.person')}</Label>
                        <ContactPicker id="new-lead-contact" value={contact} onChange={setContact} canAdd />
                    </div>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="new-lead-service">{t('contacts.manual.lead.service')}</Label>
                            <Input id="new-lead-service" value={service} maxLength={160} placeholder={t('contacts.manual.lead.servicePlaceholder')} onChange={(e) => setService(e.target.value)} />
                            <FieldError message={problems.field.service} />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="new-lead-value">{t('contacts.manual.lead.value', { currency: workspace.currency })}</Label>
                            <MoneyInput id="new-lead-value" currency={workspace.currency} locale={workspace.locale} value={value} maxLength={15} onValueChange={setValue} />
                            <FieldError message={problems.field.value} />
                        </div>
                    </div>
                    {several ? <FunnelFields id="new-lead" pipelines={pipelines} pipeline={into.pipeline} stage={into.stage} onChange={(p, stage) => setFunnel({ pipeline: p, stage })} /> : null}
                    <FieldError message={problems.general} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={create.isPending} disabled={contact === null}>
                            {t('contacts.manual.lead.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
