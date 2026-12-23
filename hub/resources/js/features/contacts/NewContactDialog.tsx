import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { MANUAL_CHANNELS, type ManualChannel, type ManualContactResult, type ManualForm, PERMISSION_HOW, type PermissionHow, emptyManualForm, hasAddress, manualProblem, useAddContact } from './manual';

/**
 * «Nueva persona» (K1, modulos.md M03): nombre, WhatsApp y correo, y si dio permiso para recibir promociones por cada
 * canal, con cómo lo dio. Sin marcar el permiso no se registra ningún consentimiento. Si ya existía, se une con esa
 * persona y así se avisa. Se usa en Personas, «Nueva cita» y «Nuevo lead».
 */
export default function NewContactDialog({
    open,
    onOpenChange,
    initial,
    onSaved,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    initial?: ManualForm | undefined;
    onSaved: (contact: ManualContactResult) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddContact(workspace.id);
    const [form, setForm] = useState<ManualForm>(initial ?? emptyManualForm());
    // Se monta al abrirse (quien lo usa lo pinta solo abierto): `initial` vale para esta vez.
    const [tried, setTried] = useState(false);
    const problem = manualProblem(form);
    const set = (patch: Partial<ManualForm>) => setForm((f) => ({ ...f, ...patch }));
    const setPermission = (channel: ManualChannel, patch: Partial<ManualForm['permissions'][ManualChannel]>) =>
        setForm((f) => ({ ...f, permissions: { ...f.permissions, [channel]: { ...f.permissions[channel], ...patch } } }));

    const submit = () => {
        setTried(true);
        if (problem !== null || add.isPending) {
            return;
        }
        add.mutate(form, {
            onSuccess: (r) => {
                toast.success(
                    r.created ? t('contacts.manual.created', { name: r.name }) : t('contacts.manual.existing', { name: r.name }),
                    r.skipped.length > 0 ? t('contacts.manual.skipped') : undefined,
                );
                onSaved(r);
                onOpenChange(false);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:top-[6dvh] igr:max-h-[88dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('contacts.manual.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.manual.description')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    noValidate
                    onSubmit={(e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        submit();
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="manual-name">{t('contacts.manual.name')}</Label>
                        <Input id="manual-name" autoFocus value={form.name} maxLength={160} autoComplete="off" placeholder={t('contacts.manual.namePlaceholder')} onChange={(e) => set({ name: e.target.value })} />
                        <FieldError message={tried && problem === 'name' ? t('contacts.manual.problems.name') : undefined} />
                    </div>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="manual-phone">{t('contacts.manual.phone')}</Label>
                            <Input id="manual-phone" type="tel" inputMode="tel" value={form.phone} maxLength={40} autoComplete="off" placeholder="+57 300 123 4567" onChange={(e) => set({ phone: e.target.value })} />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="manual-email">{t('contacts.manual.email')}</Label>
                            <Input id="manual-email" type="email" inputMode="email" value={form.email} maxLength={190} autoComplete="off" onChange={(e) => set({ email: e.target.value })} />
                        </div>
                    </div>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.manual.reachHelp')}</p>
                    <FieldError message={tried && (problem === 'reach' || problem === 'email') ? t(`contacts.manual.problems.${problem}`) : undefined} />

                    <fieldset className="igr:space-y-3 igr:rounded-lg igr:bg-muted/60 igr:p-3">
                        <legend className="igr:float-left igr:w-full igr:text-support igr:font-medium">{t('contacts.manual.permission.title')}</legend>
                        <p className="igr:clear-both igr:text-caption igr:text-muted-foreground">{t('contacts.manual.permission.help')}</p>
                        {MANUAL_CHANNELS.map((channel) => {
                            const p = form.permissions[channel];
                            const available = hasAddress(form, channel);
                            return (
                                <div key={channel} className="igr:space-y-2">
                                    <label className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                                        <Checkbox checked={p.on && available} disabled={!available} onChange={(e) => setPermission(channel, { on: e.target.checked })} />
                                        {t(`contacts.manual.permission.${channel}`)}
                                    </label>
                                    {p.on && available ? (
                                        <div className="igr:grid igr:gap-2 igr:pl-6 igr:sm:grid-cols-2">
                                            <div className="igr:space-y-1">
                                                <Label htmlFor={`manual-how-${channel}`}>{t('contacts.manual.permission.how')}</Label>
                                                <Select id={`manual-how-${channel}`} value={p.how} onChange={(e) => setPermission(channel, { how: e.target.value as PermissionHow | '' })}>
                                                    <option value="">{t('contacts.manual.permission.pick')}</option>
                                                    {PERMISSION_HOW.map((how) => (
                                                        <option key={how} value={how}>
                                                            {t(`contacts.manual.how.${how}`)}
                                                        </option>
                                                    ))}
                                                </Select>
                                            </div>
                                            <div className="igr:space-y-1">
                                                <Label htmlFor={`manual-note-${channel}`}>{t('contacts.manual.permission.note')}</Label>
                                                <Textarea id={`manual-note-${channel}`} rows={1} maxLength={500} value={p.note} placeholder={t('contacts.manual.permission.notePlaceholder')} onChange={(e) => setPermission(channel, { note: e.target.value })} />
                                            </div>
                                        </div>
                                    ) : null}
                                </div>
                            );
                        })}
                        <FieldError message={tried && problem === 'how' ? t('contacts.manual.problems.how') : undefined} />
                    </fieldset>

                    <FieldError message={add.isError ? errorMessage(add.error, t) : undefined} />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={add.isPending}>
                            {t('contacts.manual.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
