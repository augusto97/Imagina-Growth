import { Cloud, Loader2, TriangleAlert, Wand2 } from 'lucide-react';
import { useState, type ReactNode, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { IconTile } from '@/components/ui/icon-tile';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { ServiceMark } from '@/components/ui/service-mark';
import { CopyButton, fieldError } from '@/features/channels/shared';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { DriveGuide, FixHelp, S3Guide } from './BackupHelp';
import { type BackupsPayload, type BackupType, useConnectDrive, useSaveBackupSettings } from './backups-api';
import {
    BACKUP_JOBS,
    BACKUP_TYPES,
    type BackupForm,
    changesDestination,
    fixFor,
    formFromPayload,
    generatePassphrase,
    hasSavedS3Keys,
    REGION_REQUIRED,
    S3_PROVIDERS,
    s3Endpoint,
    settingsInput,
    userFromHost,
} from './backups-model';

/*
 * A dónde van las copias (0.80.0): primero se elige entre las tres opciones y después salen solo sus datos. Lo que se
 * escribe de secreto (contraseña, claves, frase) viaja en el pedido y no vuelve: de lo guardado solo se dice que está.
 */

/** El logo de cada opción. «Amazon S3 y compatibles» no es de una sola marca: lleva su ícono, del mismo tamaño. */
const TYPE_MARK: Record<BackupType, ReactNode> = {
    sftp: <ServiceMark service="hetzner" size="sm" />,
    s3: <IconTile icon={Cloud} tone="slate" size="sm" />,
    drive: <ServiceMark service="google_drive" size="sm" />,
};

type SetForm = (patch: Partial<BackupForm>) => void;
type ErrorOf = (field: string) => string | undefined;

/** Lo que falló al volver de Google, ya en palabras, con el código para sus pasos. */
export interface DriveFailure {
    code: string;
    message: string;
}

export function DestinationCard({
    data,
    type,
    onType,
    onSent,
    failure,
}: {
    data: BackupsPayload;
    type: BackupType | null;
    onType: (type: BackupType) => void;
    onSent: (p: BackupsPayload) => void;
    failure: DriveFailure | null;
}) {
    const { t } = useTranslation();
    const save = useSaveBackupSettings();
    const [form, setForm] = useState<BackupForm>(() => formFromPayload(data, type));
    const [confirming, setConfirming] = useState(false);
    const set: SetForm = (patch) => setForm((f) => ({ ...f, ...patch }));
    const err: ErrorOf = (field) => fieldError(save.error, field);

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        setConfirming(true);
    };
    // Sin la cuenta de Google conectada no hay nada que guardar todavía.
    const ready = form.type !== null && (form.type !== 'drive' || data.drive.connected);

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('platform.backups.form.title')}</CardTitle>
                <CardDescription>{t('platform.backups.form.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-4">
                <fieldset>
                    <legend className="igr:sr-only">{t('platform.backups.types.legend')}</legend>
                    <div className="igr:grid igr:gap-2 igr:md:grid-cols-3">
                        {BACKUP_TYPES.map((k) => (
                            <ChoiceCard
                                key={k}
                                name="bk-type"
                                value={k}
                                size="sm"
                                leading={TYPE_MARK[k]}
                                checked={form.type === k}
                                onChange={() => {
                                    set({ type: k });
                                    onType(k);
                                }}
                                title={t(`platform.backups.types.${k}`)}
                                description={t(`platform.backups.types.${k}Help`)}
                            />
                        ))}
                    </div>
                    <FieldError message={err('type')} />
                </fieldset>
                {form.type === 'drive' ? <DrivePanel data={data} failure={failure} /> : null}
                {ready ? (
                    <form className="igr:space-y-4" onSubmit={submit} id="igr-backup-form">
                        {form.type === 'sftp' ? <SftpFields data={data} form={form} set={set} err={err} /> : null}
                        {form.type === 's3' ? <S3Fields data={data} form={form} set={set} err={err} /> : null}
                        {form.type === 'drive' ? (
                            <Field id="bk-drive-path" label={t('platform.backups.drive.path')} hint={t('platform.backups.drive.pathHint')} error={err('path')}>
                                <Input id="bk-drive-path" required maxLength={300} value={form.drive_path} onChange={(e) => set({ drive_path: e.target.value })} />
                            </Field>
                        ) : null}
                        {changesDestination(data, form) ? (
                            <Callout title={t('platform.backups.form.moves')}>{t('platform.backups.form.movesHelp')}</Callout>
                        ) : null}

                        <Field id="bk-encryption" label={t('platform.backups.form.encryption')} hint={data.secrets.encryption ? t('platform.backups.form.encryptionStored') : t('platform.backups.form.encryptionHelp')} error={err('encryption_password')}>
                            <div className="igr:flex igr:gap-2">
                                <Input
                                    id="bk-encryption"
                                    type="text"
                                    autoComplete="off"
                                    spellCheck={false}
                                    className="igr:font-mono"
                                    required={!data.secrets.encryption}
                                    minLength={12}
                                    value={form.encryption_password}
                                    onChange={(e) => set({ encryption_password: e.target.value })}
                                />
                                {form.encryption_password !== '' ? <CopyButton value={form.encryption_password} /> : null}
                                <Button type="button" variant="outline" size="sm" className="igr:shrink-0" onClick={() => set({ encryption_password: generatePassphrase() })}>
                                    <Wand2 aria-hidden />
                                    {t('platform.backups.form.generate')}
                                </Button>
                            </div>
                        </Field>
                        {form.encryption_password !== '' ? <Notice tone="warning" title={t('platform.backups.form.encryptionSave')} /> : null}

                        <Field id="bk-keep" label={t('platform.backups.form.keepDays')} hint={t('platform.backups.form.keepDaysHint')} error={err('keep_days')}>
                            <Input id="bk-keep" required inputMode="numeric" className="igr:w-24" value={form.keep_days} onChange={(e) => set({ keep_days: e.target.value.replace(/\D/g, '') })} />
                        </Field>

                        <fieldset className="igr:space-y-2">
                            <legend className="igr:text-support igr:font-medium">{t('platform.backups.form.heartbeats')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('platform.backups.form.heartbeatsHelp')}</p>
                            {BACKUP_JOBS.map((k) => {
                                const removing = form.clear_heartbeats.includes(k);
                                return (
                                    <div key={k} className="igr:space-y-1">
                                        <Label htmlFor={`bk-hb-${k}`}>
                                            {t(`platform.backups.jobs.${k}`)}
                                            {data.heartbeats[k] && !removing ? <Badge variant="success" className="igr:ml-2">{t('platform.backups.form.heartbeatSet')}</Badge> : null}
                                        </Label>
                                        <div className="igr:flex igr:gap-2">
                                            <Input
                                                id={`bk-hb-${k}`}
                                                type="url"
                                                autoComplete="off"
                                                spellCheck={false}
                                                disabled={removing}
                                                placeholder={data.heartbeats[k] ? t('platform.backups.form.heartbeatKeep') : t('platform.backups.form.heartbeatPlaceholder')}
                                                value={form.heartbeats[k]}
                                                onChange={(e) => set({ heartbeats: { ...form.heartbeats, [k]: e.target.value } })}
                                            />
                                            {data.heartbeats[k] ? (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    className="igr:shrink-0"
                                                    onClick={() => set({ clear_heartbeats: removing ? form.clear_heartbeats.filter((x) => x !== k) : [...form.clear_heartbeats, k] })}
                                                >
                                                    {removing ? t('platform.backups.form.heartbeatUndo') : t('platform.backups.form.heartbeatRemove')}
                                                </Button>
                                            ) : null}
                                        </div>
                                        <FieldError message={err(`heartbeats.${k}`)} />
                                    </div>
                                );
                            })}
                        </fieldset>

                        <Button type="submit" disabled={data.busy} loading={save.isPending}>
                            {t('platform.backups.form.save')}
                        </Button>
                    </form>
                ) : null}
            </CardContent>
            {confirming ? (
                <ConfirmPassword
                    title={t('platform.backups.confirm.title')}
                    body={t('platform.backups.confirm.body')}
                    submit={t('platform.backups.confirm.submit')}
                    pending={save.isPending}
                    onClose={() => setConfirming(false)}
                    onConfirm={(currentPassword, fail) =>
                        save.mutate(settingsInput(form, currentPassword), {
                            onSuccess: (p) => {
                                onSent(p);
                                setConfirming(false);
                                set({ password: '', access_key: '', secret_key: '', encryption_password: '', heartbeats: { mariadb: '', clickhouse: '', verify: '' }, clear_heartbeats: [] });
                            },
                            onError: (e) => {
                                if (isApiError(e) && e.code === 'invalid_password') {
                                    fail(e.message);
                                } else {
                                    setConfirming(false);
                                    toast.error(t('platform.backups.failed'), isApiError(e) ? e.message : undefined);
                                }
                            },
                        })
                    }
                />
            ) : null}
        </Card>
    );
}

interface FieldsProps {
    data: BackupsPayload;
    form: BackupForm;
    set: SetForm;
    err: ErrorOf;
}

function SftpFields({ data, form, set, err }: FieldsProps) {
    const { t } = useTranslation();
    return (
        <>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[1fr_6rem]">
                <Field id="bk-host" label={t('platform.backups.form.host')} hint={t('platform.backups.form.hostHint')} error={err('host')}>
                    <Input
                        id="bk-host"
                        required
                        autoComplete="off"
                        spellCheck={false}
                        value={form.host}
                        placeholder={t('platform.backups.form.hostPlaceholder')}
                        onChange={(e) => set({ host: e.target.value })}
                        onBlur={() => form.user === '' && userFromHost(form.host) && set({ user: userFromHost(form.host) ?? '' })}
                    />
                </Field>
                <Field id="bk-port" label={t('platform.backups.form.port')} hint={t('platform.backups.form.portHint')} error={err('port')}>
                    <Input id="bk-port" required inputMode="numeric" value={form.port} onChange={(e) => set({ port: e.target.value.replace(/\D/g, '') })} />
                </Field>
            </div>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <Field id="bk-user" label={t('platform.backups.form.user')} error={err('user')}>
                    <Input id="bk-user" required autoComplete="off" spellCheck={false} value={form.user} placeholder={t('platform.backups.form.userPlaceholder')} onChange={(e) => set({ user: e.target.value })} />
                </Field>
                <Field id="bk-path" label={t('platform.backups.form.path')} hint={t('platform.backups.form.pathHint')} error={err('path')}>
                    <Input id="bk-path" required spellCheck={false} value={form.path} onChange={(e) => set({ path: e.target.value })} />
                </Field>
            </div>

            <fieldset className="igr:space-y-2">
                <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('platform.backups.form.auth')}</legend>
                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                    {(['key', 'password'] as const).map((a) => (
                        <label key={a} className={cn('igr:flex igr:cursor-pointer igr:gap-2 igr:rounded-lg igr:border igr:p-3', form.auth === a && 'igr:border-primary igr:bg-primary/5')}>
                            <input type="radio" name="bk-auth" value={a} checked={form.auth === a} onChange={() => set({ auth: a })} className="igr:mt-0.5" />
                            <span>
                                <span className="igr:block igr:text-support igr:font-medium">{t(a === 'key' ? 'platform.backups.form.authKey' : 'platform.backups.form.authPassword')}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(a === 'key' ? 'platform.backups.form.authKeyHelp' : 'platform.backups.form.authPasswordHelp')}</span>
                            </span>
                        </label>
                    ))}
                </div>
                <FieldError message={err('auth')} />
            </fieldset>
            {form.auth === 'password' ? (
                <Field id="bk-password" label={t('platform.backups.form.password')} hint={data.secrets.password ? t('platform.backups.form.passwordStored') : undefined} error={err('password')}>
                    <Input id="bk-password" type="password" autoComplete="new-password" required={!data.secrets.password} value={form.password} onChange={(e) => set({ password: e.target.value })} />
                </Field>
            ) : null}
        </>
    );
}

function S3Fields({ data, form, set, err }: FieldsProps) {
    const { t } = useTranslation();
    const { provider } = form;
    const hasRegion = REGION_REQUIRED.includes(provider) || provider === 'other';
    const saved = hasSavedS3Keys(data, form);
    const hint = data.destination?.type === 's3' ? data.destination.access_key_hint : null;
    const complete = REGION_REQUIRED.includes(provider) ? form.region.trim() !== '' : provider === 'gcs' || form.address.trim() !== '';
    const endpoint = complete ? s3Endpoint(provider, form.region, form.address) : null;

    return (
        <>
            <Field id="bk-s3-provider" label={t('platform.backups.s3.provider')} error={err('provider')}>
                <Select
                    id="bk-s3-provider"
                    value={provider}
                    // La región, la dirección y las claves son de cada servicio: al cambiarlo se empieza de cero.
                    onChange={(e) => set({ provider: S3_PROVIDERS.find((p) => p === e.target.value) ?? 'other', region: '', address: '', access_key: '', secret_key: '' })}
                >
                    {S3_PROVIDERS.map((p) => (
                        <option key={p} value={p}>
                            {t(`platform.backups.s3.providers.${p}`)}
                        </option>
                    ))}
                </Select>
            </Field>
            <S3Guide key={provider} provider={provider} bucket={form.bucket} open={!saved} />
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <Field id="bk-s3-bucket" label={t('platform.backups.s3.bucket')} hint={t('platform.backups.s3.bucketHint')} error={err('bucket')}>
                    <Input id="bk-s3-bucket" required autoComplete="off" autoCapitalize="none" spellCheck={false} value={form.bucket} onChange={(e) => set({ bucket: e.target.value })} />
                </Field>
                <Field id="bk-s3-path" label={t('platform.backups.s3.path')} hint={t('platform.backups.form.pathHint')} error={err('path')}>
                    <Input id="bk-s3-path" required autoCapitalize="none" spellCheck={false} value={form.s3_path} onChange={(e) => set({ s3_path: e.target.value })} />
                </Field>
                {hasRegion ? (
                    <Field id="bk-s3-region" label={t('platform.backups.s3.region')} hint={t(`platform.backups.s3.regionHint.${provider}`)} error={err('region')}>
                        <Input
                            id="bk-s3-region"
                            required={provider !== 'other'}
                            autoComplete="off"
                            autoCapitalize="none"
                            spellCheck={false}
                            value={form.region}
                            onChange={(e) => set({ region: e.target.value })}
                        />
                    </Field>
                ) : null}
                {provider === 'r2' || provider === 'other' ? (
                    <Field
                        id="bk-s3-address"
                        label={t(provider === 'r2' ? 'platform.backups.s3.account' : 'platform.backups.s3.address')}
                        hint={t(provider === 'r2' ? 'platform.backups.s3.accountHint' : 'platform.backups.s3.addressHint')}
                        error={err('endpoint')}
                    >
                        <Input id="bk-s3-address" required autoComplete="off" autoCapitalize="none" spellCheck={false} value={form.address} onChange={(e) => set({ address: e.target.value })} />
                    </Field>
                ) : null}
            </div>
            {endpoint ? <p className="igr:text-caption igr:break-all igr:text-muted-foreground">{t('platform.backups.s3.endpoint', { value: endpoint })}</p> : null}
            {provider !== 'r2' && provider !== 'other' ? <FieldError message={err('endpoint')} /> : null}
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <Field
                    id="bk-s3-access"
                    label={t('platform.backups.s3.accessKey')}
                    hint={saved ? (hint ? t('platform.backups.s3.savedHint', { hint }) : t('platform.backups.s3.saved')) : undefined}
                    error={err('access_key')}
                >
                    <Input id="bk-s3-access" autoComplete="off" autoCapitalize="none" spellCheck={false} required={!saved || form.secret_key !== ''} value={form.access_key} onChange={(e) => set({ access_key: e.target.value })} />
                </Field>
                <Field id="bk-s3-secret" label={t('platform.backups.s3.secretKey')} hint={saved ? t('platform.backups.s3.saved') : undefined} error={err('secret_key')}>
                    <Input id="bk-s3-secret" type="password" autoComplete="new-password" required={!saved || form.access_key !== ''} value={form.secret_key} onChange={(e) => set({ secret_key: e.target.value })} />
                </Field>
            </div>
        </>
    );
}

/** La cuenta de Google de las copias: conectarla, cuál quedó y volver a conectar. Sin la app de Google, qué falta. */
function DrivePanel({ data, failure }: { data: BackupsPayload; failure: DriveFailure | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectDrive();
    const [confirming, setConfirming] = useState(false);
    const { drive } = data;

    if (!drive.app_configured) {
        return (
            <Callout
                tone="warning"
                title={t('platform.backups.drive.missingApp')}
                action={
                    <Button asChild size="sm" variant="outline">
                        <Link to="?pestana=ajustes&seccion=google">{t('platform.backups.drive.openSettings')}</Link>
                    </Button>
                }
            >
                {t('platform.backups.drive.missingAppHelp')}
            </Callout>
        );
    }

    const pending = data.busy && data.pending?.action === 'connect_drive';
    const broken = data.destination?.type === 'drive' && data.last_test?.ok === false;
    // El permiso quedó, pero Google Drive no respondió bien: no se puede decir solo «Conectado».
    const button = (
        <Button type="button" size="sm" variant={drive.connected ? 'outline' : 'default'} disabled={data.busy} loading={connect.isPending} onClick={() => setConfirming(true)}>
            {t(drive.connected ? 'platform.backups.drive.reconnect' : 'platform.backups.drive.connect')}
        </Button>
    );
    return (
        <div className="igr:space-y-3">
            {pending ? (
                <p className="igr:flex igr:items-center igr:gap-2 igr:text-support" aria-live="polite">
                    <Loader2 className="igr:size-4 igr:animate-spin" aria-hidden />
                    {t('platform.backups.drive.pending')}
                </p>
            ) : failure ? (
                <Callout
                    tone="warning"
                    title={drive.connected ? t('platform.backups.drive.connectedProblem', { account: drive.account ?? 'Google' }) : t('platform.backups.drive.failed')}
                    action={button}
                >
                    <p>{failure.message}</p>
                    <FixHelp fix={fixFor(failure.code, data.destination, 'drive')} data={data} />
                </Callout>
            ) : drive.connected ? (
                <Callout
                    tone={broken ? 'warning' : 'success'}
                    title={drive.account ? t('platform.backups.drive.connectedAs', { account: drive.account }) : t('platform.backups.drive.connected')}
                    action={button}
                >
                    {broken
                        ? t('platform.backups.drive.testFailed')
                        : data.destination?.type === 'drive'
                          ? `${drive.connected_at ? `${t('platform.backups.drive.since', { date: formatDateTime(drive.connected_at, workspace.locale, workspace.timezone) })}. ` : ''}${t('platform.backups.drive.otherAccount')}`
                          : t('platform.backups.drive.next')}
                </Callout>
            ) : (
                <Callout tone="neutral" action={button}>
                    {t('platform.backups.drive.intro')}
                </Callout>
            )}
            <DriveGuide data={data} />
            {confirming ? (
                <ConfirmPassword
                    title={t('platform.backups.drive.confirmTitle')}
                    body={t('platform.backups.drive.confirmBody')}
                    submit={t('platform.backups.drive.confirmSubmit')}
                    pending={connect.isPending}
                    onClose={() => setConfirming(false)}
                    onConfirm={(currentPassword, fail) =>
                        connect.mutate({ current_password: currentPassword, workspace: workspace.id || null }, {
                            onSuccess: (res) => window.location.assign(res.url),
                            onError: (e) => fail(isApiError(e) ? e.message : t('errors.title')),
                        })
                    }
                />
            ) : null}
        </div>
    );
}

export function Notice({ tone, title, children }: { tone: 'warning' | 'info'; title: string; children?: ReactNode }) {
    return (
        <div
            role="status"
            className={cn(
                'igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:text-support',
                tone === 'warning' ? 'igr:border-warning-line igr:bg-warning-soft' : 'igr:border-primary/30 igr:bg-primary/5',
            )}
        >
            <TriangleAlert className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', tone === 'warning' ? 'igr:text-warning-icon' : 'igr:text-primary')} aria-hidden />
            <div className="igr:min-w-0">
                <p className="igr:font-medium">{title}</p>
                {children}
            </div>
        </div>
    );
}

function ConfirmPassword({
    title,
    body,
    submit,
    pending,
    onClose,
    onConfirm,
}: {
    title: string;
    body: string;
    submit: string;
    pending: boolean;
    onClose: () => void;
    onConfirm: (password: string, fail: (message: string) => void) => void;
}) {
    const { t } = useTranslation();
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string | null>(null);
    const send = (e?: SyntheticEvent) => {
        e?.preventDefault();
        setError(null);
        onConfirm(password, setError);
    };
    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{body}</DialogDescription>
                </DialogHeader>
                <form id="igr-backup-confirm" className="igr:space-y-2" onSubmit={send}>
                    <Label htmlFor="bk-current">{t('platform.backups.confirm.password')}</Label>
                    <Input
                        id="bk-current"
                        type="password"
                        autoComplete="current-password"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        aria-invalid={error !== null}
                        aria-describedby={error ? 'bk-current-error' : undefined}
                        autoFocus
                    />
                    {error ? (
                        <p id="bk-current-error" className="igr:text-body igr:text-destructive">
                            {error}
                        </p>
                    ) : null}
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form="igr-backup-confirm" disabled={password === ''} loading={pending}>
                        {submit}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function Field({ id, label, hint, error, children }: { id: string; label: string; hint?: string | undefined; error?: string | undefined; children: ReactNode }) {
    return (
        <div className="igr:space-y-1">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {hint ? <p className="igr:text-caption igr:text-muted-foreground">{hint}</p> : null}
            <FieldError message={error} />
        </div>
    );
}
