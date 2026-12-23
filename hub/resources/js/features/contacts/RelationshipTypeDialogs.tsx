import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { useRadioGroup } from '@/hooks/useRadioGroup';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from './errors';
import { RELATIONSHIP_TYPE_ICONS, relationshipIcon } from './RelationshipMenu';
import { RELATIONSHIP_FLAGS, type RelationshipFlags, type RelationshipType, type RelationshipTypeBody, useRelationshipTypeActions, useRelationshipTypes } from './relationship';

/** Los valores de un tipo nuevo: como alguien que no es cliente (lo más común al crear un tipo: distribuidor, aliado…). */
export const NEW_TYPE: RelationshipTypeBody = { name: '', icon: 'tag', business: false, marketing: false, ai: false, alerts: false };

/** Empezar «como un cliente» o «como alguien personal»: las cuatro opciones de una vez. */
export function presetFlags(preset: 'customer' | 'personal'): RelationshipFlags {
    const on = preset === 'customer';
    return { business: on, marketing: on, ai: on, alerts: on };
}

/**
 * Los tipos de contacto propios (0.11.0): `create` abre el formulario de uno nuevo y, al guardarlo, `onCreated` recibe
 * su clave (el menú marca con él al contacto); `manage` lista los propios para cambiarlos o borrarlos.
 */
export default function RelationshipTypeDialogs({
    mode,
    onClose,
    onCreated,
}: {
    mode: 'create' | 'manage';
    onClose: () => void;
    onCreated?: (type: RelationshipType) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const types = useRelationshipTypes(workspace.id).data;
    const actions = useRelationshipTypeActions(workspace.id);
    const [editing, setEditing] = useState<RelationshipType | 'new' | null>(mode === 'create' ? 'new' : null);
    const [deleting, setDeleting] = useState<RelationshipType | null>(null);
    const custom = (types?.data ?? []).filter((x) => !x.builtin);

    if (editing !== null) {
        return (
            <TypeFormDialog
                type={editing === 'new' ? null : editing}
                icons={types?.icons ?? Object.keys(RELATIONSHIP_TYPE_ICONS)}
                onClose={() => (mode === 'create' ? onClose() : setEditing(null))}
                onSaved={(saved, created) => {
                    toast.success(t('contacts.relationship.types.saved'));
                    if (created && onCreated) onCreated(saved);
                    else if (mode === 'create') onClose();
                    else setEditing(null);
                }}
            />
        );
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('contacts.relationship.types.title')}</DialogTitle>
                    <DialogDescription>{t('contacts.relationship.types.description')}</DialogDescription>
                </DialogHeader>
                {custom.length === 0 ? (
                    <p className="igr:text-support igr:text-muted-foreground">{t('contacts.relationship.types.empty')}</p>
                ) : (
                    <ul className="igr:divide-y igr:rounded-lg igr:border">
                        {custom.map((type) => {
                            const Icon = relationshipIcon(type.key, types?.data);
                            return (
                                <li key={type.key} className="igr:flex igr:items-start igr:gap-3 igr:p-3">
                                    <span className="igr:mt-0.5 igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted">
                                        <Icon className="igr:size-4" aria-hidden />
                                    </span>
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <p className="igr:font-medium">{type.name}</p>
                                        <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.relationship.types.contacts', { count: type.contacts })}</p>
                                        <FlagSummary flags={type} className="igr:mt-1.5" />
                                    </div>
                                    <div className="igr:flex igr:shrink-0 igr:gap-1">
                                        <Button size="icon" variant="ghost" aria-label={t('contacts.relationship.types.editNamed', { name: type.name })} onClick={() => setEditing(type)}>
                                            <Pencil aria-hidden />
                                        </Button>
                                        <Button size="icon" variant="ghost" aria-label={t('contacts.relationship.types.deleteNamed', { name: type.name })} onClick={() => setDeleting(type)}>
                                            <Trash2 aria-hidden />
                                        </Button>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
                <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.relationship.types.builtinNote')}</p>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('contacts.relationship.types.close')}
                    </Button>
                    <Button onClick={() => setEditing('new')} disabled={custom.length >= (types?.max ?? 20)}>
                        <Plus aria-hidden />
                        {t('contacts.relationship.types.new')}
                    </Button>
                </DialogFooter>
                {deleting ? (
                    <ConfirmDialog
                        open
                        tone="danger"
                        onOpenChange={(open) => !open && setDeleting(null)}
                        title={t('contacts.relationship.types.deleteTitle', { name: deleting.name })}
                        description={deleting.contacts > 0 ? t('contacts.relationship.types.deleteBody', { count: deleting.contacts }) : t('contacts.relationship.types.deleteBodyNone')}
                        confirmLabel={t('contacts.relationship.types.delete')}
                        loading={actions.remove.isPending}
                        onConfirm={() =>
                            actions.remove.mutate(deleting.key, {
                                onSuccess: () => {
                                    toast.success(t('contacts.relationship.types.deleted'));
                                    setDeleting(null);
                                },
                                onError: (e) => toast.error(errorMessage(e, t)),
                            })
                        }
                    />
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

/** Lo que hace un tipo, en insignias cortas: lo encendido con su nombre y lo apagado tachado en palabras. */
export function FlagSummary({ flags, className }: { flags: RelationshipFlags; className?: string }) {
    const { t } = useTranslation();
    return (
        <div className={cn('igr:flex igr:flex-wrap igr:gap-1', className)}>
            {RELATIONSHIP_FLAGS.map((f) => (
                <Badge key={f} variant={flags[f] ? 'secondary' : 'outline'} className={cn(!flags[f] && 'igr:text-muted-foreground')}>
                    {t(`contacts.relationship.types.summary.${f}_${flags[f] ? 'on' : 'off'}`)}
                </Badge>
            ))}
        </div>
    );
}

/** Crear o cambiar un tipo: nombre, ícono y sus cuatro opciones, con atajos para empezar como un cliente o como alguien personal. */
function TypeFormDialog({
    type,
    icons,
    onClose,
    onSaved,
}: {
    type: RelationshipType | null;
    icons: readonly string[];
    onClose: () => void;
    onSaved: (type: RelationshipType, created: boolean) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useRelationshipTypeActions(workspace.id);
    const [form, setForm] = useState<RelationshipTypeBody>(
        type ? { name: type.name ?? '', icon: type.icon ?? 'tag', business: type.business, marketing: type.marketing, ai: type.ai, alerts: type.alerts } : NEW_TYPE,
    );
    const pending = actions.create.isPending || actions.update.isPending;
    const valid = form.name.trim().length >= 2;
    const icon = useRadioGroup({ value: form.icon, options: icons.filter((key) => RELATIONSHIP_TYPE_ICONS[key]), onChange: (key) => setForm({ ...form, icon: key }) });
    const save = () => {
        const options = { onSuccess: (saved: RelationshipType) => onSaved(saved, type === null), onError: (e: unknown) => toast.error(errorMessage(e, t)) };
        if (type) actions.update.mutate({ ...form, key: type.key }, options);
        else actions.create.mutate(form, options);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{type ? t('contacts.relationship.types.editTitle', { name: type.name }) : t('contacts.relationship.types.newTitle')}</DialogTitle>
                    <DialogDescription>{t('contacts.relationship.types.formDescription')}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (valid && !pending) save();
                    }}
                >
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="relationship-type-name">{t('contacts.relationship.types.name')}</Label>
                        <Input
                            id="relationship-type-name"
                            value={form.name}
                            maxLength={60}
                            autoFocus
                            placeholder={t('contacts.relationship.types.namePlaceholder')}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                        />
                    </div>
                    <fieldset className="igr:space-y-1.5">
                        <legend className="igr:text-support igr:font-medium">{t('contacts.relationship.types.icon')}</legend>
                        <div {...icon.group} aria-label={t('contacts.relationship.types.icon')} className="igr:flex igr:flex-wrap igr:gap-1.5">
                            {icons.map((key) => {
                                const Icon = RELATIONSHIP_TYPE_ICONS[key];
                                if (!Icon) return null;
                                const active = form.icon === key;
                                return (
                                    <button
                                        key={key}
                                        {...icon.option(key)}
                                        aria-label={t(`contacts.relationship.types.icons.${key}`)}
                                        title={t(`contacts.relationship.types.icons.${key}`)}
                                        className={cn(
                                            'igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:border igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                            active ? 'igr:border-primary igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                                        )}
                                    >
                                        <Icon className="igr:size-4" aria-hidden />
                                    </button>
                                );
                            })}
                        </div>
                    </fieldset>
                    <fieldset className="igr:space-y-3">
                        <legend className="igr:sr-only">{t('contacts.relationship.types.whatHappens')}</legend>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                            <span aria-hidden className="igr:text-support igr:font-medium">
                                {t('contacts.relationship.types.whatHappens')}
                            </span>
                            <div className="igr:flex igr:flex-wrap igr:gap-2">
                                <Button type="button" size="sm" variant="outline" onClick={() => setForm({ ...form, ...presetFlags('customer') })}>
                                    {t('contacts.relationship.types.likeCustomer')}
                                </Button>
                                <Button type="button" size="sm" variant="outline" onClick={() => setForm({ ...form, ...presetFlags('personal') })}>
                                    {t('contacts.relationship.types.likePersonal')}
                                </Button>
                            </div>
                        </div>
                        {RELATIONSHIP_FLAGS.map((f) => (
                            <Switch
                                key={f}
                                checked={form[f]}
                                onCheckedChange={(v) => setForm({ ...form, [f]: v })}
                                label={t(`contacts.relationship.types.flags.${f}.title`)}
                                description={t(`contacts.relationship.types.flags.${f}.help`)}
                            />
                        ))}
                    </fieldset>
                    {type && type.contacts > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.relationship.types.appliesNow', { count: type.contacts })}</p> : null}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('contacts.relationship.types.cancel')}
                        </Button>
                        <Button type="submit" disabled={!valid} loading={pending}>
                            {type ? t('contacts.relationship.types.save') : t('contacts.relationship.types.create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
