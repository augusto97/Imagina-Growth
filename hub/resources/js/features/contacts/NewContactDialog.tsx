import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { MANUAL_CHANNELS, type ManualContactResult, type ManualForm, PERMISSION_HOW, type PermissionHow, allowedChannels, emptyManualForm, hasAddress, manualProblem, useAddContact } from './manual';

/**
 * «Nueva persona» (K1, modulos.md M03): nombre, WhatsApp y correo, y si dio permiso para recibir promociones por cada
 * canal, con cómo lo dio. Sin marcar el permiso no se registra ningún consentimiento. Si ya existía, se une con esa
 * persona y así se avisa. Se usa en Personas, «Nueva cita» y «Nuevo lead». Con `onWrite` ofrece «Guardar y escribirle» (0.84.0).
 */
export default function NewContactDialog({
    open,
    onOpenChange,
    initial,
    onSaved,
    onWrite,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    initial?: ManualForm | undefined;
    onSaved: (contact: ManualContactResult) => void;
    /** Abrir su chat. Solo se pasa donde esta persona puede escribir por WhatsApp. */
    onWrite?: ((contact: ManualContactResult) => void) | undefined;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddContact(workspace.id);
    const [form, setForm] = useState<ManualForm>(initial ?? emptyManualForm());
    // Se monta al abrirse (quien lo usa lo pinta solo abierto): `initial` vale para esta vez.
    const [tried, setTried] = useState<'save' | 'write' | null>(null);
    const problem = tried === null ? null : manualProblem(form, tried === 'write');
    const failed = (which: NonNullable<typeof problem>) => (problem === which ? t(`contacts.manual.problems.${which}`) : undefined);
    const set = (patch: Partial<ManualForm>) => setForm((f) => ({ ...f, ...patch }));

    const submit = (then: 'save' | 'write') => {
        setTried(then);
        if (manualProblem(form, then === 'write') !== null || add.isPending) {
            return;
        }
        add.mutate(form, {
            onSuccess: (r) => {
                const skipped = r.skipped.length > 0;
                // En su chat ya se ve que quedó guardada: ahí solo se avisa lo que no se ve.
                if (then === 'save' || !r.created || skipped) {
                    toast.success(t(r.created ? 'contacts.manual.created' : 'contacts.manual.existing', { name: r.name }), skipped ? t('contacts.manual.skipped') : undefined);
                }
                (then === 'write' && onWrite ? onWrite : onSaved)(r);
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
                        submit('save');
                    }}
                >
                    <Field label={t('contacts.manual.name')} error={failed('name')}>
                        {(field) => <Input {...field} autoFocus value={form.name} maxLength={160} autoComplete="off" placeholder={t('contacts.manual.namePlaceholder')} onChange={(e) => set({ name: e.target.value })} />}
                    </Field>
                    <div className="igr:space-y-1.5">
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Field id="manual-phone" label={t('contacts.manual.phone')} error={failed('write')}>
                                {(field) => <Input {...field} type="tel" inputMode="tel" value={form.phone} maxLength={40} autoComplete="off" placeholder="+57 300 123 4567" onChange={(e) => set({ phone: e.target.value })} />}
                            </Field>
                            <Field id="manual-email" label={t('contacts.manual.email')} error={failed('email')}>
                                {(field) => <Input {...field} type="email" inputMode="email" value={form.email} maxLength={190} autoComplete="off" onChange={(e) => set({ email: e.target.value })} />}
                            </Field>
                        </div>
                        <FieldError message={failed('reach')} htmlFor="manual-phone manual-email" />
                        <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.manual.reachHelp')}</p>
                    </div>

                    <fieldset className="igr:space-y-3 igr:border-t igr:pt-4">
                        <legend className="igr:float-left igr:w-full igr:text-body igr:font-medium">{t('contacts.manual.permission.title')}</legend>
                        <p className="igr:clear-both igr:text-caption igr:text-muted-foreground">{t('contacts.manual.permission.help')}</p>
                        <div className="igr:flex igr:flex-wrap igr:gap-x-6 igr:gap-y-2">
                            {MANUAL_CHANNELS.map((channel) => {
                                const available = hasAddress(form, channel);
                                return (
                                    <label key={channel} className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                                        <Checkbox
                                            checked={form.permissions[channel] && available}
                                            disabled={!available}
                                            onChange={(e) => set({ permissions: { ...form.permissions, [channel]: e.target.checked } })}
                                        />
                                        {t(`contacts.manual.permission.${channel}`)}
                                    </label>
                                );
                            })}
                        </div>
                        {allowedChannels(form).length > 0 ? (
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                                <Field label={t('contacts.manual.permission.how')} hint={t('contacts.manual.permission.proof')} error={failed('how')}>
                                    {(field) => (
                                        <Select {...field} value={form.how} onChange={(e) => set({ how: e.target.value as PermissionHow | '' })}>
                                            <option value="">{t('contacts.manual.permission.pick')}</option>
                                            {PERMISSION_HOW.map((how) => (
                                                <option key={how} value={how}>
                                                    {t(`contacts.manual.how.${how}`)}
                                                </option>
                                            ))}
                                        </Select>
                                    )}
                                </Field>
                                <Field label={t('contacts.manual.permission.note')} optional>
                                    {(field) => <Textarea {...field} rows={1} maxLength={500} value={form.note} placeholder={t('contacts.manual.permission.notePlaceholder')} onChange={(e) => set({ note: e.target.value })} />}
                                </Field>
                            </div>
                        ) : null}
                    </fieldset>

                    <FieldError message={add.isError ? errorMessage(add.error, t) : undefined} />
                    <DialogFooter>
                        {/* En el celular no caben los tres: ahí se cierra con la ✕. */}
                        <Button type="button" variant="ghost" className={onWrite ? 'igr:max-sm:hidden' : undefined} onClick={() => onOpenChange(false)}>
                            {t('common.cancel')}
                        </Button>
                        {onWrite ? (
                            <Button type="button" variant="outline" loading={add.isPending && tried === 'write'} disabled={add.isPending} onClick={() => submit('write')}>
                                {t('contacts.manual.submitWrite')}
                            </Button>
                        ) : null}
                        <Button type="submit" loading={add.isPending && tried === 'save'} disabled={add.isPending}>
                            {t('contacts.manual.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
