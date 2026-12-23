import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { enrollableFlows, useEnrollContacts, useEnrollFlows } from './enroll';
import { errorMessage } from './errors';

/**
 * «Agregar a una automatización» (K11) desde el perfil y desde las personas elegidas en la lista: entran a una
 * automatización activa con su reentrada, sus exclusiones y su grupo de control (`EnrollContacts`). Solo con
 * `manageMarketing`; se monta al abrirse.
 */
export default function EnrollFlowDialog({
    open,
    onOpenChange,
    contactIds,
    onDone,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    contactIds: string[];
    onDone?: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const flows = useEnrollFlows(workspace.id);
    const enroll = useEnrollContacts(workspace.id);
    const options = enrollableFlows(flows.data?.data ?? []);
    const [picked, setPicked] = useState('');
    const flowId = picked !== '' ? picked : (options[0]?.id ?? '');
    const count = contactIds.length;
    const formatted = formatNumber(count, workspace.locale);

    const submit = () =>
        enroll.mutate(
            { flowId, contactIds },
            {
                onSuccess: (r) => {
                    const name = options.find((f) => f.id === flowId)?.name ?? '';
                    toast.success(
                        r.entered > 0
                            ? t('contacts.enroll.done', { count: r.entered, formatted: formatNumber(r.entered, workspace.locale), name })
                            : t('contacts.enroll.none', { name }),
                    );
                    onDone?.();
                    onOpenChange(false);
                },
            },
        );

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) enroll.reset();
                onOpenChange(next);
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('contacts.enroll.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.enroll.description', { count, formatted })}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (flowId !== '' && !enroll.isPending) submit();
                    }}
                >
                    {flows.isPending ? (
                        <Skeleton className="igr:h-10" />
                    ) : options.length === 0 ? (
                        <p className="igr:text-support igr:text-muted-foreground">
                            {t('contacts.enroll.empty')}{' '}
                            <Link className="igr:underline" to={`/w/${workspace.id}/flujos`}>
                                {t('contacts.enroll.goFlows')}
                            </Link>
                        </p>
                    ) : (
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="enroll-flow">{t('contacts.enroll.flow')}</Label>
                            <Select id="enroll-flow" value={flowId} onChange={(e) => setPicked(e.target.value)}>
                                {options.map((f) => (
                                    <option key={f.id} value={f.id}>
                                        {f.trigger.type === 'manual' ? t('contacts.enroll.manualFlow', { name: f.name }) : f.name}
                                    </option>
                                ))}
                            </Select>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.enroll.help')}</p>
                        </div>
                    )}
                    <FieldError message={enroll.isError ? errorMessage(enroll.error, t) : blockedByError(flows) ? errorMessage(flows.error, t) : undefined} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={enroll.isPending} disabled={flowId === '' || count === 0}>
                            {t('contacts.enroll.submit', { count, formatted })}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
