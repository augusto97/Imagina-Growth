import { Pencil, Plus, Sparkles, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { type ContactField, type ContactFieldBody, type ContactFieldType, FIELD_LIMITS, FIELD_TYPES, fieldProblem, parseOptions, useContactFieldActions, useContactFields } from './fields';

/*
 * «Campos del contacto» (0.24.0): los datos propios del negocio (talla, barrio, mascota…), su tipo y si la IA los puede
 * llenar desde el chat. Se abre desde los datos del perfil y desde «Ordenar el chat» del agente. Cambiar el nombre no
 * cambia la clave; el tipo no cambia.
 */

export default function ContactFieldsDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useContactFields(workspace.id);
    const actions = useContactFieldActions(workspace.id);
    const [editing, setEditing] = useState<ContactField | 'new' | null>(null);
    const [deleting, setDeleting] = useState<ContactField | null>(null);
    const fields = query.data?.data ?? [];
    const canManage = query.data?.can_manage ?? false;

    if (editing !== null) {
        return (
            <FieldFormDialog
                field={editing === 'new' ? null : editing}
                others={fields.filter((f) => editing === 'new' || f.id !== editing.id)}
                onClose={() => setEditing(null)}
                onSaved={() => {
                    toast.success(t('contacts.fields.saved'));
                    setEditing(null);
                }}
            />
        );
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('contacts.fields.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.fields.description')}</DialogDescription>
                </DialogHeader>
                {query.isLoading ? null : fields.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('contacts.fields.empty')}</p>
                ) : (
                    <ul className="igr:max-h-[50vh] igr:divide-y igr:overflow-y-auto igr:rounded-lg igr:border">
                        {fields.map((field) => (
                            <li key={field.id} className="igr:flex igr:items-start igr:gap-3 igr:p-3">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:font-medium">{field.label}</p>
                                    <p className="igr:text-caption igr:text-muted-foreground">
                                        {t(`contacts.fields.types.${field.type}`)}
                                        {field.type === 'enum' && field.options ? ` · ${field.options.join(', ')}` : ''}
                                    </p>
                                    <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-1">
                                        {field.ai_fill ? (
                                            <Badge variant="brand">
                                                <Sparkles className="igr:size-3" aria-hidden />
                                                {t('contacts.fields.aiFills')}
                                            </Badge>
                                        ) : null}
                                        {field.sensitive ? <Badge variant="warning">{t('contacts.fields.sensitiveBadge')}</Badge> : null}
                                    </div>
                                </div>
                                {canManage ? (
                                    <div className="igr:flex igr:shrink-0 igr:gap-1">
                                        <Button size="icon" variant="ghost" aria-label={t('contacts.fields.editNamed', { name: field.label })} onClick={() => setEditing(field)}>
                                            <Pencil aria-hidden />
                                        </Button>
                                        <Button size="icon" variant="ghost" aria-label={t('contacts.fields.deleteNamed', { name: field.label })} onClick={() => setDeleting(field)}>
                                            <Trash2 aria-hidden />
                                        </Button>
                                    </div>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}
                {!canManage && !query.isLoading ? <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.fields.readOnly')}</p> : null}
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('contacts.fields.close')}
                    </Button>
                    {canManage ? (
                        <Button onClick={() => setEditing('new')} disabled={fields.length >= (query.data?.max ?? 50)}>
                            <Plus aria-hidden />
                            {t('contacts.fields.new')}
                        </Button>
                    ) : null}
                </DialogFooter>
                {deleting ? (
                    <ConfirmDialog
                        open
                        tone="danger"
                        onOpenChange={(open) => !open && setDeleting(null)}
                        title={t('contacts.fields.deleteTitle', { name: deleting.label })}
                        description={t('contacts.fields.deleteBody')}
                        confirmLabel={t('contacts.fields.delete')}
                        loading={actions.remove.isPending}
                        onConfirm={() =>
                            actions.remove.mutate(deleting.id, {
                                onSuccess: () => {
                                    toast.success(t('contacts.fields.deleted'));
                                    setDeleting(null);
                                },
                                onError: (e) => {
                                    toast.error(errorMessage(e, t));
                                    setDeleting(null);
                                },
                            })
                        }
                    />
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

/** Crear o cambiar un campo: nombre, tipo (solo al crear), opciones de la lista y lo de la IA. */
function FieldFormDialog({ field, others, onClose, onSaved }: { field: ContactField | null; others: readonly ContactField[]; onClose: () => void; onSaved: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useContactFieldActions(workspace.id);
    const [label, setLabel] = useState(field?.label ?? '');
    const [type, setType] = useState<ContactFieldType>(field?.type ?? 'text');
    const [options, setOptions] = useState((field?.options ?? []).join('\n'));
    const [sensitive, setSensitive] = useState(field?.sensitive ?? false);
    const [aiFill, setAiFill] = useState(field?.ai_fill ?? false);
    const [hint, setHint] = useState(field?.ai_hint ?? '');
    const [touched, setTouched] = useState(false);
    const body: ContactFieldBody = {
        label: label.trim(),
        ...(field ? {} : { type }),
        options: type === 'enum' ? parseOptions(options) : null,
        sensitive,
        ai_fill: sensitive ? false : aiFill,
        ai_hint: hint.trim() || null,
    };
    const problem = fieldProblem({ ...body, type }, others);
    const pending = actions.create.isPending || actions.update.isPending;
    const save = () => {
        setTouched(true);
        if (problem !== null || pending) return;
        const callbacks = { onSuccess: onSaved, onError: (e: unknown) => toast.error(errorMessage(e, t)) };
        if (field) actions.update.mutate({ ...body, id: field.id }, callbacks);
        else actions.create.mutate(body, callbacks);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{field ? t('contacts.fields.editTitle', { name: field.label }) : t('contacts.fields.newTitle')}</DialogTitle>
                    <DialogDescription>{t('contacts.fields.formDescription')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        save();
                    }}
                >
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[minmax(0,1fr)_10rem]">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="contact-field-label">{t('contacts.fields.label')}</Label>
                            <Input
                                id="contact-field-label"
                                value={label}
                                maxLength={FIELD_LIMITS.label}
                                autoFocus
                                placeholder={t('contacts.fields.labelPlaceholder')}
                                aria-invalid={touched && (problem === 'label' || problem === 'duplicate') ? true : undefined}
                                onChange={(e) => setLabel(e.target.value)}
                            />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="contact-field-type">{t('contacts.fields.type')}</Label>
                            <Select id="contact-field-type" value={type} disabled={field !== null} onChange={(e) => setType(e.target.value as ContactFieldType)}>
                                {FIELD_TYPES.map((v) => (
                                    <option key={v} value={v}>
                                        {t(`contacts.fields.types.${v}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    </div>
                    {field ? <p className="igr:-mt-2 igr:text-caption igr:text-muted-foreground">{t('contacts.fields.keyNote', { key: field.key })}</p> : null}
                    {type === 'enum' ? (
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="contact-field-options">{t('contacts.fields.options')}</Label>
                            <Textarea
                                id="contact-field-options"
                                rows={4}
                                value={options}
                                placeholder={t('contacts.fields.optionsPlaceholder')}
                                aria-invalid={touched && problem === 'options' ? true : undefined}
                                onChange={(e) => setOptions(e.target.value)}
                            />
                            <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.fields.optionsHelp', { max: FIELD_LIMITS.options })}</p>
                        </div>
                    ) : null}
                    <div className="igr:space-y-3 igr:rounded-lg igr:border igr:p-3">
                        <Switch
                            size="sm"
                            checked={sensitive ? false : aiFill}
                            disabled={sensitive}
                            onCheckedChange={setAiFill}
                            label={t('contacts.fields.aiFill')}
                            description={t(sensitive ? 'contacts.fields.aiFillSensitive' : 'contacts.fields.aiFillHelp')}
                        />
                        {aiFill && !sensitive ? (
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="contact-field-hint">{t('contacts.fields.hint')}</Label>
                                <Input id="contact-field-hint" value={hint} maxLength={FIELD_LIMITS.hint} placeholder={t('contacts.fields.hintPlaceholder')} onChange={(e) => setHint(e.target.value)} />
                            </div>
                        ) : null}
                        <Switch size="sm" checked={sensitive} onCheckedChange={setSensitive} label={t('contacts.fields.sensitive')} description={t('contacts.fields.sensitiveHelp')} />
                    </div>
                    {touched && problem ? (
                        <p role="alert" className="igr:text-support igr:text-destructive">
                            {t(`contacts.fields.problems.${problem}`)}
                        </p>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={pending}>
                            {t('common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
