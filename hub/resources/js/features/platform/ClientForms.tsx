import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyField } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Input, Select } from '@/components/ui/input';
import { listOf } from '@/features/team/logic';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { AccessProfileField } from './AccessProfileField';
import { type AccessProfile, DEFAULT_PROFILE, keepProfile, profilesFor } from './accessProfiles';
import {
    COUNTRY_DEFAULTS,
    type ClientDetail,
    type NewClientInput,
    type PlatformPlan,
    type WorkspaceInput,
    countryDefaults,
    useAddClientWorkspace,
    useCreateClient,
    useInviteToClient,
    useUpdateClient,
} from './api';
import { SheetForm, WIDE } from './SheetForm';

/* Los formularios de un cliente en Plataforma: crearlo, editar sus datos, agregarle un negocio e invitar a alguien. */

const COUNTRIES = Object.keys(COUNTRY_DEFAULTS);
const CURRENCIES = ['COP', 'MXN', 'USD', 'PEN', 'CLP', 'ARS', 'EUR', 'VES'];

function useApiErrors() {
    const { t } = useTranslation();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const onError = (e: unknown) => {
        if (isApiError(e) && Object.keys(e.fieldErrors).length > 0) setErrors(e.fieldErrors);
        else toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
    };
    return { errors, onError };
}

/** Campos del negocio: al cambiar el país se sugieren su moneda y su zona horaria. */
function WorkspaceFields({ value, onChange, errors, prefix = '' }: { value: WorkspaceInput; onChange: (v: WorkspaceInput) => void; errors: Record<string, string>; prefix?: string }) {
    const { t } = useTranslation();
    return (
        <>
            <Field className={WIDE} label={t('platform.clients.workspaceName')} hint={t('platform.clients.workspaceHelp')} error={errors[`${prefix}name`]}>
                {(field) => <Input {...field} required value={value.name} onChange={(e) => onChange({ ...value, name: e.target.value })} />}
            </Field>
            <Field label={t('platform.clients.country')} error={errors[`${prefix}country`]}>
                {(field) => (
                    <Select {...field} value={value.country} onChange={(e) => onChange({ ...value, country: e.target.value, ...countryDefaults(e.target.value) })}>
                        {COUNTRIES.map((c) => (
                            <option key={c} value={c}>
                                {t(`platform.clients.countries.${c}`)}
                            </option>
                        ))}
                    </Select>
                )}
            </Field>
            <Field label={t('platform.clients.currency')} error={errors[`${prefix}currency`]}>
                {(field) => (
                    <Select {...field} value={value.currency} onChange={(e) => onChange({ ...value, currency: e.target.value })}>
                        {CURRENCIES.map((c) => (
                            <option key={c} value={c}>
                                {c}
                            </option>
                        ))}
                    </Select>
                )}
            </Field>
        </>
    );
}

function TypeField({ value, onChange, error }: { value: ClientDetail['type']; onChange: (type: ClientDetail['type']) => void; error?: string }) {
    const { t } = useTranslation();
    return (
        <Field label={t('platform.clients.type')} error={error}>
            {(field) => (
                <Select {...field} value={value} onChange={(e) => onChange(e.target.value as ClientDetail['type'])}>
                    <option value="direct">{t('platform.clients.types.direct')}</option>
                    <option value="agency">{t('platform.clients.types.agency')}</option>
                </Select>
            )}
        </Field>
    );
}

/** Un cliente nuevo: la empresa, su primer negocio, el plan y la invitación a quien lo va a manejar. */
export function NewClientDialog({ plans, onClose, onCreated }: { plans: PlatformPlan[]; onClose: () => void; onCreated: (id: string, inviteUrl: string) => void }) {
    const { t } = useTranslation();
    const create = useCreateClient();
    const { errors, onError } = useApiErrors();
    const [form, setForm] = useState<NewClientInput>({
        name: '',
        type: 'direct',
        country: 'CO',
        plan_id: null,
        owner_email: '',
        role: DEFAULT_PROFILE,
        workspace: { name: '', country: 'CO', currency: 'COP', timezone: 'America/Bogota' },
    });
    const [wsTouched, setWsTouched] = useState(false);
    const set = (patch: Partial<NewClientInput>) => setForm((f) => ({ ...f, ...patch }));

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        create.mutate(
            { ...form, country: form.workspace.country },
            {
                onSuccess: (r) => {
                    toast.success(t('platform.clients.created', { email: form.owner_email }));
                    onCreated(r.account.id, r.invite_url);
                },
                onError,
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-xl">
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>{t('platform.clients.newTitle')}</DialogTitle>
                        <DialogDescription>{t('platform.clients.newHelp')}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:grid igr:gap-4 igr:py-2 igr:sm:grid-cols-2">
                        <Field className={WIDE} label={t('platform.clients.company')} error={errors.name}>
                            {(field) => (
                                <Input
                                    {...field}
                                    required
                                    value={form.name}
                                    placeholder={t('platform.clients.companyPlaceholder')}
                                    onChange={(e) => set({ name: e.target.value, ...(wsTouched ? {} : { workspace: { ...form.workspace, name: e.target.value } }) })}
                                />
                            )}
                        </Field>
                        <TypeField value={form.type} onChange={(type) => set({ type, role: keepProfile(form.role, type) })} />
                        <Field label={t('platform.clients.plan')} hint={form.plan_id === null ? t('platform.accounts.noPlanHelp') : undefined}>
                            {(field) => (
                                <Select {...field} value={form.plan_id ?? ''} onChange={(e) => set({ plan_id: e.target.value || null })}>
                                    <option value="">{t('platform.accounts.noPlanShort')}</option>
                                    {plans
                                        .filter((p) => !p.archived && !p.no_plan)
                                        .map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name}
                                            </option>
                                        ))}
                                </Select>
                            )}
                        </Field>
                        <Field className={WIDE} label={t('platform.clients.ownerEmail')} hint={t('platform.clients.personHelp')} error={errors.owner_email}>
                            {(field) => <Input {...field} type="email" required value={form.owner_email} onChange={(e) => set({ owner_email: e.target.value })} />}
                        </Field>
                        <div className={WIDE}>
                            <AccessProfileField
                                id="client-role"
                                value={form.role as AccessProfile}
                                options={profilesFor(form.type)}
                                agency={form.type === 'agency'}
                                error={errors.role}
                                onChange={(role) => set({ role })}
                            />
                        </div>
                        <WorkspaceFields
                            prefix="workspace."
                            value={form.workspace}
                            errors={errors}
                            onChange={(workspace) => {
                                setWsTouched(true);
                                set({ workspace });
                            }}
                        />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={create.isPending}>
                            {t('platform.clients.create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function EditClientForm({ client, onDone }: { client: ClientDetail; onDone: () => void }) {
    const { t, i18n } = useTranslation();
    const update = useUpdateClient();
    const { errors, onError } = useApiErrors();
    const [form, setForm] = useState({ name: client.name, legal_name: client.legal_name ?? '', billing_email: client.billing_email ?? '', type: client.type });
    const submit = () =>
        update.mutate(
            { id: client.id, data: { ...form, legal_name: form.legal_name || null, billing_email: form.billing_email || null } },
            {
                onSuccess: () => {
                    toast.success(t('platform.saved'));
                    onDone();
                },
                onError,
            },
        );
    return (
        <SheetForm title={t('platform.clients.edit')} action={t('platform.clients.save')} busy={update.isPending} onSubmit={submit} onCancel={onDone}>
            <Field className={WIDE} label={t('platform.clients.company')} error={errors.name}>
                {(field) => <Input {...field} required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />}
            </Field>
            <Field label={t('platform.clients.legalName')} optional error={errors.legal_name}>
                {(field) => <Input {...field} value={form.legal_name} onChange={(e) => setForm({ ...form, legal_name: e.target.value })} />}
            </Field>
            <Field label={t('platform.clients.billingEmail')} hint={t('platform.clients.billingEmailHelp')} error={errors.billing_email}>
                {(field) => <Input {...field} type="email" value={form.billing_email} onChange={(e) => setForm({ ...form, billing_email: e.target.value })} />}
            </Field>
            <TypeField value={form.type} onChange={(type) => setForm({ ...form, type })} error={errors.type} />
            {client.type === 'agency' && form.type === 'direct' && client.account_users.length > 0 ? (
                <Callout className={WIDE} tone="warning" title={t('platform.clients.leavesAgency.title')}>
                    {t('platform.clients.leavesAgency.help', { count: client.account_users.length, people: listOf(client.account_users.map((u) => u.name), i18n.language) })}
                </Callout>
            ) : null}
        </SheetForm>
    );
}

export function AddWorkspaceForm({ client, onDone }: { client: ClientDetail; onDone: (inviteUrl?: string | null) => void }) {
    const { t } = useTranslation();
    const add = useAddClientWorkspace();
    const { errors, onError } = useApiErrors();
    const [ws, setWs] = useState<WorkspaceInput>({ name: '', country: client.country, ...countryDefaults(client.country) });
    const [owner, setOwner] = useState('');
    const [role, setRole] = useState<AccessProfile>(DEFAULT_PROFILE);
    const submit = () =>
        add.mutate(
            { id: client.id, data: { ...ws, ...(owner ? { owner_email: owner, role } : {}) } },
            {
                onSuccess: (r) => {
                    toast.success(t('platform.clients.workspaceAdded'));
                    onDone(r.invite_url);
                },
                onError,
            },
        );
    return (
        <SheetForm title={t('platform.clients.addWorkspace')} action={t('platform.clients.addWorkspace')} busy={add.isPending} onSubmit={submit} onCancel={() => onDone()}>
            <WorkspaceFields value={ws} onChange={setWs} errors={errors} />
            <Field className={WIDE} label={t('platform.clients.ownerEmail')} optional error={errors.owner_email}>
                {(field) => <Input {...field} type="email" value={owner} onChange={(e) => setOwner(e.target.value)} />}
            </Field>
            {owner ? (
                <div className={WIDE}>
                    <AccessProfileField id="ws-role" value={role} error={errors.role} onChange={setRole} />
                </div>
            ) : null}
        </SheetForm>
    );
}

export function InviteForm({ client, onDone }: { client: ClientDetail; onDone: (inviteUrl?: string | null) => void }) {
    const { t } = useTranslation();
    const invite = useInviteToClient();
    const { errors, onError } = useApiErrors();
    const [form, setForm] = useState({ workspace_id: client.workspaces[0]?.id ?? '', email: '', role: DEFAULT_PROFILE, account_owner: false });
    const submit = () =>
        invite.mutate(
            { id: client.id, ...form },
            {
                onSuccess: (r) => {
                    toast.success(t('platform.clients.invited', { email: form.email }));
                    onDone(r.invite_url);
                },
                onError,
            },
        );
    return (
        <SheetForm title={t('platform.clients.invite')} action={t('platform.clients.sendInvite')} busy={invite.isPending} onSubmit={submit} onCancel={() => onDone()}>
            <Field className={WIDE} label={t('platform.clients.email')} error={errors.email}>
                {(field) => <Input {...field} type="email" required value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} />}
            </Field>
            {client.workspaces.length > 1 ? (
                <Field className={WIDE} label={t('platform.clients.workspace')} error={errors.workspace_id}>
                    {(field) => (
                        <Select {...field} value={form.workspace_id} onChange={(e) => setForm({ ...form, workspace_id: e.target.value })}>
                            {client.workspaces.map((ws) => (
                                <option key={ws.id} value={ws.id}>
                                    {ws.name}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            ) : null}
            <div className={WIDE}>
                <AccessProfileField id="inv-role" value={form.role} error={errors.role} onChange={(role) => setForm({ ...form, role })} />
            </div>
            {client.type === 'agency' ? (
                <label className="igr:flex igr:items-start igr:gap-2.5 igr:sm:col-span-2">
                    <Checkbox checked={form.account_owner} onChange={(e) => setForm({ ...form, account_owner: e.target.checked })} />
                    {t('platform.clients.accountOwner')}
                </label>
            ) : null}
        </SheetForm>
    );
}

/** Enlace de la invitación recién creada: se puede copiar y enviar por WhatsApp si el correo no llega. */
export function InviteLink({ url }: { url: string }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-2 igr:rounded-lg igr:bg-brand-soft igr:p-3.5 igr:text-support">
            <div>
                <p className="igr:font-medium">{t('platform.clients.inviteLinkTitle')}</p>
                <p className="igr:text-muted-foreground">{t('platform.clients.inviteLinkHelp')}</p>
            </div>
            <CopyField value={url} label={t('platform.clients.inviteLinkTitle')} />
        </div>
    );
}
