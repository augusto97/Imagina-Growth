import { ImageUp, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SaveBar } from '@/components/SaveBar';
import { StaleLine } from '@/components/StaleLine';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardContent, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { serverProblems } from '@/lib/forms';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type AgencyBrandingAccount,
    type BrandingForm,
    type CustomDomain,
    useAddDomain,
    useAgencyBranding,
    useDeleteDomain,
    useDeleteLogo,
    useUpdateBranding,
    useUploadLogo,
    useVerifyDomain,
} from './api';
import { normalizeHost } from './model';

/* Marca blanca y dominios propios (M22). */
export function BrandTab() {
    const { workspace } = useWorkspace();
    const branding = useAgencyBranding(workspace.id);
    if (blockedByError(branding)) {
        return <ErrorState error={branding.error} onRetry={() => void branding.refetch()} />;
    }
    if (branding.isPending) {
        return <Skeleton className="igr:h-64 igr:w-full" />;
    }
    return (
        <div className="igr:space-y-6">
            <StaleLine query={branding} />
            {branding.data.accounts.map((account) => (
                // La llave no lleva el logo: subirlo con algo a medio escribir borraba lo escrito (0.84.0).
                <AccountBrand key={`${account.id}:${JSON.stringify(strip(account.branding))}`} account={account} />
            ))}
        </div>
    );
}

function AccountBrand({ account }: { account: AgencyBrandingAccount }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateBranding(workspace.id);
    const upload = useUploadLogo(workspace.id);
    const removeLogo = useDeleteLogo(workspace.id);
    const file = useRef<HTMLInputElement>(null);
    const saved = strip(account.branding);
    const [form, setForm] = useState(saved);
    const disabled = !account.can_manage;
    const dirty = changed(form, saved);
    const set = <K extends keyof BrandForm>(key: K, value: BrandForm[K]) => setForm((f) => ({ ...f, [key]: value }));
    const onError = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
    const color = form.primary_color && /^#[0-9a-f]{6}$/i.test(form.primary_color) ? form.primary_color : '#4F46E5';
    const problems = serverProblems(update.error, ['brand_name', 'primary_color', 'sender_name', 'sender_email', 'support_email'], t('errors.generic'));
    const save = () => update.mutate({ account: account.id, body: form }, { onSuccess: () => toast.success(t('agency.brand.saved')) });
    useUnsaved(dirty, save, { within: ['tab'] });

    return (
        <div className="igr:space-y-4">
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    save();
                }}
            >
                <Card>
                    <CardHeading title={account.name} description={account.can_manage ? t('agency.brand.intro') : t('agency.brand.owner_only')} />
                    <CardContent className="igr:grid igr:gap-6 igr:lg:grid-cols-[1fr_280px]">
                        <div className="igr:grid igr:content-start igr:gap-4 igr:sm:grid-cols-2">
                            <Field label={t('agency.brand.brand_name')} error={problems.field.brand_name}>
                                {(field) => <Input {...field} value={form.brand_name ?? ''} onChange={(e) => set('brand_name', e.target.value)} disabled={disabled} maxLength={120} />}
                            </Field>
                            <Field label={t('agency.brand.color')} error={problems.field.primary_color}>
                                {(field) => (
                                    <div className="igr:flex igr:items-center igr:gap-2">
                                        <input
                                            type="color"
                                            value={color}
                                            onChange={(e) => set('primary_color', e.target.value.toUpperCase())}
                                            disabled={disabled}
                                            className="igr:h-8 igr:w-10 igr:shrink-0 igr:rounded-md igr:border igr:pointer-coarse:h-10"
                                            aria-label={t('agency.brand.color')}
                                        />
                                        <Input {...field} value={form.primary_color ?? ''} onChange={(e) => set('primary_color', e.target.value)} disabled={disabled} placeholder="#4F46E5" maxLength={7} />
                                    </div>
                                )}
                            </Field>
                            <Field label={t('agency.brand.sender_name')} error={problems.field.sender_name}>
                                {(field) => <Input {...field} value={form.sender_name ?? ''} onChange={(e) => set('sender_name', e.target.value)} disabled={disabled} maxLength={120} />}
                            </Field>
                            <Field label={t('agency.brand.support_email')} error={problems.field.support_email}>
                                {(field) => <Input {...field} type="email" value={form.support_email ?? ''} onChange={(e) => set('support_email', e.target.value)} disabled={disabled} />}
                            </Field>
                            <Field
                                className="igr:sm:col-span-2"
                                label={t('agency.brand.sender_email')}
                                error={problems.field.sender_email}
                                hint={
                                    <>
                                        {t('agency.brand.sender_hint')}
                                        {form.sender_email ? ` ${t('agency.brand.sender_verified', { count: account.sender_verified_in, total: account.workspaces.length })}.` : null}
                                    </>
                                }
                            >
                                {(field) => <Input {...field} type="email" value={form.sender_email ?? ''} onChange={(e) => set('sender_email', e.target.value)} disabled={disabled} />}
                            </Field>
                            <label className="igr:flex igr:items-start igr:gap-2.5 igr:py-1 igr:text-support igr:sm:col-span-2">
                                <input type="checkbox" checked={form.white_label} onChange={(e) => set('white_label', e.target.checked)} disabled={disabled} className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:accent-primary" />
                                {t('agency.brand.white_label')}
                            </label>
                        </div>
                        <div className="igr:space-y-4">
                            <div>
                                <p className="igr:text-support igr:font-medium">{t('agency.brand.preview')}</p>
                                <div className="igr:mt-1.5 igr:rounded-lg igr:bg-muted igr:p-3">
                                    <div className="igr:flex igr:items-center igr:gap-2">
                                        {account.branding.logo_url ? (
                                            <img src={account.branding.logo_url} alt="" className="igr:h-6 igr:max-w-32 igr:object-contain" />
                                        ) : (
                                            <span className="igr:flex igr:size-6 igr:items-center igr:justify-center igr:rounded-md igr:text-caption igr:font-semibold igr:text-white" style={{ background: color }}>
                                                {(form.brand_name || account.name).slice(0, 1).toUpperCase()}
                                            </span>
                                        )}
                                        <span className="igr:min-w-0 igr:truncate igr:text-body igr:font-semibold">{form.brand_name || 'Imagina Growth'}</span>
                                    </div>
                                    <div className="igr:mt-3 igr:h-1.5 igr:rounded-full" style={{ background: color }} />
                                </div>
                            </div>
                            <div>
                                <p className="igr:text-support igr:font-medium">{t('agency.brand.logo')}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">{t('agency.brand.logo_hint')}</p>
                                <input
                                    ref={file}
                                    type="file"
                                    accept="image/png,image/jpeg"
                                    className="igr:hidden"
                                    onChange={(e) => {
                                        const f = e.target.files?.[0];
                                        if (f) {
                                            upload.mutate({ account: account.id, file: f }, { onError });
                                        }
                                        e.target.value = '';
                                    }}
                                />
                                <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-2">
                                    <Button type="button" size="sm" variant="outline" disabled={disabled} loading={upload.isPending} onClick={() => file.current?.click()}>
                                        <ImageUp aria-hidden />
                                        {t('agency.brand.upload')}
                                    </Button>
                                    {account.branding.logo_url ? (
                                        <Button type="button" size="sm" variant="ghost" disabled={disabled} loading={removeLogo.isPending} onClick={() => removeLogo.mutate(account.id, { onError })}>
                                            {t('agency.brand.remove_logo')}
                                        </Button>
                                    ) : null}
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>
                <SaveBar
                    dirty={dirty}
                    saving={update.isPending}
                    hint={problems.general ? <span className="igr:text-destructive">{problems.general}</span> : undefined}
                    onDiscard={() => {
                        update.reset();
                        setForm(saved);
                    }}
                    saveLabel={t('agency.brand.save')}
                />
            </form>
            <Domains account={account} />
        </div>
    );
}

function Domains({ account }: { account: AgencyBrandingAccount }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddDomain(workspace.id);
    const verify = useVerifyDomain(workspace.id);
    const remove = useDeleteDomain(workspace.id);
    const [host, setHost] = useState('');
    const [purpose, setPurpose] = useState<CustomDomain['purpose']>('panel');
    const [client, setClient] = useState('');
    const [leaving, setLeaving] = useState<CustomDomain | null>(null);
    const problems = serverProblems(add.error, ['host'], t('errors.generic'));
    const onError = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);

    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('agency.brand.domains')} description={t('agency.brand.domains_hint')} />
            {account.can_manage ? (
                <form
                    className="igr:flex igr:flex-wrap igr:items-end igr:gap-3 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        add.mutate(
                            { account_id: account.id, host: normalizeHost(host), purpose, workspace_id: purpose === 'panel' ? undefined : client || undefined },
                            { onSuccess: () => setHost('') },
                        );
                    }}
                >
                    <Field label={t('agency.brand.host')} id={`host-${account.id}`} className="igr:max-sm:w-full">
                        {(field) => <Input {...field} value={host} onChange={(e) => setHost(e.target.value)} placeholder="panel.tuagencia.com" autoCapitalize="none" spellCheck={false} className="igr:sm:w-64" />}
                    </Field>
                    <Field label={t('agency.brand.purpose')} className="igr:max-sm:w-full">
                        {(field) => (
                            <Select {...field} value={purpose} onChange={(e) => setPurpose(e.target.value as CustomDomain['purpose'])} className="igr:sm:w-52">
                                {(['panel', 'links', 'booking', 'tracking'] as const).map((p) => (
                                    <option key={p} value={p}>
                                        {t(`agency.brand.purposes.${p}`)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                    {purpose !== 'panel' ? (
                        <Field label={t('agency.brand.client')} className="igr:max-sm:w-full">
                            {(field) => (
                                <Select {...field} value={client} onChange={(e) => setClient(e.target.value)} className="igr:sm:w-52">
                                    <option value="">—</option>
                                    {account.workspaces.map((w) => (
                                        <option key={w.id} value={w.id}>
                                            {w.name}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                    ) : null}
                    <Button type="submit" variant="outline" disabled={host.trim() === ''} loading={add.isPending}>
                        {t('agency.brand.add_domain')}
                    </Button>
                    {/* Debajo de la fila: junto a su campo descuadraría los otros dos y el botón. */}
                    <FieldError className="igr:basis-full" htmlFor={`host-${account.id}`} message={problems.field.host ?? problems.general} />
                </form>
            ) : null}
            {account.domains.length === 0 ? null : (
                <ul className={CARD_ROWS}>
                    {account.domains.map((d) => (
                        <li key={d.id} className="igr:px-4 igr:py-3 igr:sm:px-5">
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-4 igr:gap-y-2">
                                <div className="igr:min-w-0 igr:text-support">
                                    <p className="igr:font-medium igr:break-all">{d.host}</p>
                                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-muted-foreground">
                                        <DomainStatus status={d.status} />
                                        <span>
                                            · {t(`agency.brand.purposes.${d.purpose}`)}
                                            {d.workspace ? ` · ${d.workspace}` : ''}
                                        </span>
                                    </p>
                                </div>
                                {account.can_manage ? (
                                    <div className="igr:flex igr:gap-1.5">
                                        <Button size="sm" variant="outline" loading={verify.isPending && verify.variables === d.id} onClick={() => verify.mutate(d.id, { onError })}>
                                            {t('agency.brand.verify')}
                                        </Button>
                                        <Button size="icon" variant="ghost" className="igr:size-8" aria-label={t('agency.brand.remove')} onClick={() => setLeaving(d)}>
                                            <Trash2 aria-hidden />
                                        </Button>
                                    </div>
                                ) : null}
                            </div>
                            {d.last_error ? <p className="igr:mt-1.5 igr:text-support igr:text-destructive">{d.last_error}</p> : null}
                            {d.status !== 'verified' ? (
                                <div className="igr:mt-3 igr:space-y-3">
                                    {d.records.map((r) => (
                                        <div key={`${r.type}:${r.name}`} role="group" aria-label={t('agency.brand.record', { type: r.type })} className="igr:grid igr:gap-x-4 igr:gap-y-2 igr:sm:grid-cols-[4rem_minmax(0,1fr)_minmax(0,1.4fr)]">
                                            <p className="igr:text-support">
                                                <span className="igr:block igr:font-medium">{t('agency.brand.record_type')}</span>
                                                <span className="igr:block igr:sm:mt-2.5">{r.type}</span>
                                            </p>
                                            <CopyField label={t('agency.brand.record_name')} value={r.name} mono />
                                            <CopyField label={t('agency.brand.record_value')} value={r.value} mono />
                                        </div>
                                    ))}
                                </div>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}
            <ConfirmDialog
                open={leaving !== null}
                onOpenChange={(open) => !open && setLeaving(null)}
                tone="danger"
                title={t('agency.brand.removeTitle', { host: leaving?.host })}
                description={leaving ? t(`agency.brand.removeHelp.${leaving.status !== 'verified' ? 'pending' : leaving.purpose === 'panel' ? 'panel' : 'client'}`) : undefined}
                confirmLabel={t('agency.brand.remove')}
                loading={remove.isPending}
                onConfirm={() => leaving && remove.mutate(leaving.id, { onError, onSettled: () => setLeaving(null) })}
            />
        </Card>
    );
}

/** En qué va un dominio: el estado normal, sin insignia de color. */
function DomainStatus({ status }: { status: CustomDomain['status'] }) {
    const { t } = useTranslation();
    return (
        <span className={cn('igr:inline-flex igr:items-center igr:gap-2', status === 'failed' && 'igr:text-warning')}>
            <StatusDot tone={status === 'verified' ? 'success' : status === 'failed' ? 'warning' : 'muted'} />
            {t(`agency.brand.status.${status}`)}
        </span>
    );
}

type BrandForm = Omit<BrandingForm, 'logo_url'>;

function strip(b: BrandingForm): BrandForm {
    return {
        brand_name: b.brand_name,
        primary_color: b.primary_color,
        sender_name: b.sender_name,
        sender_email: b.sender_email,
        support_email: b.support_email,
        white_label: b.white_label,
    };
}

/** ¿Hay algo sin guardar? Un campo vaciado es lo mismo que uno sin llenar. */
function changed(form: BrandForm, saved: BrandForm): boolean {
    return (Object.keys(saved) as (keyof BrandForm)[]).some((k) => (form[k] || null) !== (saved[k] || null));
}
