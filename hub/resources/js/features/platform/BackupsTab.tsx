import { CheckCircle2, CircleDashed, KeyRound, Loader2, PlayCircle, PlugZap, RefreshCw, XCircle } from 'lucide-react';
import { useEffect, useRef, useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { CopyButton } from '@/features/channels/shared';
import { returnReason } from '@/features/connections/returnReason';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    type BackupAction,
    type BackupJob,
    type BackupJobKey,
    type BackupsPayload,
    type BackupType,
    useBackups,
    useInstallBackupKey,
    useRefreshBackups,
    useRunBackupNow,
    useTestBackupConnection,
} from './backups-api';
import { DestinationCard, type DriveFailure, Field, Notice } from './BackupDestination';
import { FixHelp } from './BackupHelp';
import { KeysHelp, KeysStatus } from './BackupKeys';
import { RestoreCard } from './BackupRestore';
import { BACKUP_JOBS, DRIVE_REASONS, driveRequestId, driveReturn, errorKey, finishedRequest, fixFor, formatBytes, jobTone, placeKey } from './backups-model';

/**
 * Plataforma → Copias de seguridad (docs/despliegue.md §6): el destino (Storage Box, S3 o Google Drive, 0.80.0), prueba de
 * conexión, copia ahora y el resultado de cada copia, sin consola. El panel deja un pedido; lo atiende el servidor (root)
 * y publica el estado. Las contraseñas, las claves y la frase de cifrado solo viajan en el pedido: nunca vuelven.
 */
export function BackupsTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const backups = useBackups();
    const refresh = useRefreshBackups();
    const [sentId, setSentId] = useState<string | null>(null);
    const announced = useRef<string | null>(null);
    const [params, setParams] = useSearchParams();
    // Al volver de Google se queda en su opción, y se avisa cómo terminó el pedido que dejó la vuelta (0.80.0).
    const [cameBack] = useState(() => driveReturn(params));
    const [type, setType] = useState<BackupType | null>(cameBack ? 'drive' : null);
    const data = backups.data;
    const watched = sentId ?? (cameBack?.status === 'ok' ? driveRequestId(data) : null);

    // El resultado del pedido que se mandó desde aquí, una sola vez.
    useEffect(() => {
        const done = finishedRequest(data, watched);
        if (!done || announced.current === done.id) return;
        announced.current = done.id;
        if (done.state === 'succeeded') {
            toast.success(t(`platform.backups.done.${done.action ?? 'refresh'}`, { ...placeOf(t, data), defaultValue: done.message ?? '' }));
        } else {
            toast.error(t('platform.backups.failed'), describeError(t, data, done.code, done.message, done.action));
        }
    }, [data, watched, t]);

    useEffect(() => {
        const back = driveReturn(params);
        if (back === null) return;
        if (back.status === 'cancelled') toast.error(t('platform.backups.drive.cancelled'));
        if (back.status === 'error') toast.error(t('platform.backups.drive.failed'), returnFailure(t, back).message);
        const p = new URLSearchParams(params);
        ['drive', 'motivo', 'detalle'].forEach((k) => p.delete(k));
        setParams(p, { replace: true });
    }, [params, setParams, t]);

    if (blockedByError(backups)) return <ErrorState error={backups.error} onRetry={() => void backups.refetch()} />;
    if (backups.isPending || !data) return <Skeleton className="igr:h-64" />;

    const sent = (p: BackupsPayload) => setSentId(p.pending?.id ?? null);
    // Con Google Drive ya conectado y sin destino, lo que falta está en su opción: se abre ahí (0.81.0).
    const chosen = type ?? (data.destination === null && data.drive.connected ? 'drive' : null);
    const last = data.last_request;
    const driveFailure: DriveFailure | null =
        last?.action === 'connect_drive' && last.state === 'failed'
            ? { code: last.code ?? 'unknown', message: describeError(t, data, last.code, last.message, 'connect_drive') }
            : cameBack?.status === 'error'
              ? returnFailure(t, cameBack)
              : null;
    const onDrive = (chosen ?? data.destination?.type) === 'drive';
    const onError = (e: unknown) => toast.error(t('platform.backups.failed'), isApiError(e) ? e.message : undefined);

    return (
        <div className="igr:space-y-4">
            <StaleLine query={backups} />
            {!data.answered && data.pending === null ? (
                <Notice tone="warning" title={t('platform.backups.notAnswered.title')}>
                    <p>{t('platform.backups.notAnswered.body')}</p>
                    <Button className="igr:mt-2" size="sm" variant="outline" loading={refresh.isPending} onClick={() => refresh.mutate(undefined, { onSuccess: sent, onError })}>
                        <RefreshCw aria-hidden />
                        {t('platform.backups.notAnswered.ask')}
                    </Button>
                </Notice>
            ) : null}
            {data.pending?.stale ? <Notice tone="warning" title={t('platform.backups.stale')} /> : null}
            {data.configured && data.timers_enabled === false ? <Notice tone="warning" title={t('platform.backups.timersOff')} /> : null}
            {data.configured && !data.managed ? <Notice tone="info" title={t('platform.backups.manual', { remote: data.manual_remote ?? '—' })} /> : null}
            <KeysHelp data={data} when={(iso) => formatDateTime(iso, workspace.locale, workspace.timezone)} />
            <StatusCard data={data} onSent={sent} onError={onError} hideDrive={onDrive} />
            <RestoreCard data={data} onSent={sent} onError={onError} place={placeOf(t, data).place} explain={(code, message) => describeError(t, data, code, message)} />
            {/* Cuando root publica un destino nuevo, el formulario vuelve a empezar con lo guardado. */}
            <DestinationCard key={JSON.stringify(data.destination)} data={data} type={chosen} onType={setType} onSent={sent} failure={driveFailure} />
            {(chosen ?? data.destination?.type) === 'sftp' ? <KeyCard data={data} onSent={sent} /> : null}
        </div>
    );
}

type T = ReturnType<typeof useTranslation>['t'];

/** Por qué no se conectó Google Drive al volver de Google: el texto propio de las copias o el de las conexiones. */
function returnFailure(t: T, back: { reason: string | null; detail: string | null }): DriveFailure {
    const own = [back.detail, back.reason].find((code) => code !== null && DRIVE_REASONS.includes(code));
    return { code: own ?? back.detail ?? back.reason ?? 'unknown', message: own ? t(`platform.backups.drive.reasons.${own}`) : returnReason(t, back.reason, back.detail, 'google') };
}

/** El nombre del destino guardado para los textos: `place` en medio de la frase y `Place` al empezar. */
function placeOf(t: T, data: BackupsPayload | undefined): { place: string; Place: string } {
    const place = t(`platform.backups.places.${placeKey(data?.destination)}`);
    return { place, Place: place.charAt(0).toUpperCase() + place.slice(1) };
}

function describeError(t: T, data: BackupsPayload | undefined, code: string | null, message: string | null, action: BackupAction | null = null): string {
    const d = data?.destination ?? null;
    const key = errorKey(code, action === 'connect_drive' ? 'drive' : (d?.type ?? null));
    return key ? t(key, { ...placeOf(t, data), bucket: d?.type === 's3' ? (d.bucket ?? '') : '' }) : (message ?? t('platform.backups.errors.unknown'));
}

function StatusCard({ data, onSent, onError, hideDrive }: { data: BackupsPayload; onSent: (p: BackupsPayload) => void; onError: (e: unknown) => void; hideDrive: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = useTestBackupConnection();
    const run = useRunBackupNow();
    const when = (iso: string | null | undefined) => formatDateTime(iso, workspace.locale, workspace.timezone);
    const working = data.pending !== null && !data.pending.stale ? data.pending.action : data.last_request?.state === 'running' ? data.last_request.action : null;
    const jobRunning = BACKUP_JOBS.some((k) => data.jobs[k]?.state === 'queued' || data.jobs[k]?.state === 'running');
    const lastTest = data.last_test;
    const place = placeOf(t, data);
    const bucket = data.destination?.type === 's3' ? data.destination.bucket : null;

    return (
        <Card>
            <CardHeader className="igr:flex igr:flex-row igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:space-y-1.5">
                    <CardTitle>{t('platform.backups.status.title')}</CardTitle>
                    <CardDescription>
                        {!data.configured
                            ? t('platform.backups.status.descriptionNone')
                            : t(data.keys?.state === 'not_encrypted' ? 'platform.backups.status.descriptionPlain' : 'platform.backups.status.description', place)}
                    </CardDescription>
                </div>
                {/* Sin destino todavía no hay copia que hacer, probar ni mostrar: solo se dice qué sigue. */}
                <div className={cn('igr:flex igr:flex-wrap igr:gap-2', !data.configured && 'igr:hidden')}>
                    <Button size="sm" disabled={!data.configured || data.busy || jobRunning} loading={run.isPending} onClick={() => run.mutate(undefined, { onSuccess: onSent, onError })}>
                        <PlayCircle aria-hidden />
                        {t('platform.backups.status.runNow')}
                    </Button>
                    <Button size="sm" variant="outline" disabled={!data.configured || data.busy} loading={test.isPending} onClick={() => test.mutate(undefined, { onSuccess: onSent, onError })}>
                        <PlugZap aria-hidden />
                        {t('platform.backups.status.testNow')}
                    </Button>
                </div>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {!data.configured ? <p className="igr:text-support igr:text-muted-foreground">{t('platform.backups.status.notConfigured')}</p> : null}
                {working ? (
                    <p className="igr:flex igr:items-center igr:gap-2 igr:text-support" aria-live="polite">
                        <Loader2 className="igr:size-4 igr:animate-spin" aria-hidden />
                        {t(`platform.backups.working.${working}`, { ...place, defaultValue: t('platform.backups.working.refresh') })}
                    </p>
                ) : null}
                <KeysStatus data={data} when={when} />
                <div className="igr:overflow-x-auto" hidden={!data.configured}>
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('platform.backups.status.task')}</TH>
                                <TH>{t('platform.backups.status.result')}</TH>
                                <TH>{t('platform.backups.status.last')}</TH>
                                <TH className="igr:text-right">{t('platform.backups.status.size')}</TH>
                                <TH>{t('platform.backups.status.next')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {BACKUP_JOBS.map((k) => (
                                <JobRow key={k} data={data} job={k} value={data.jobs[k]} next={data.schedule[k] ?? null} when={when} />
                            ))}
                        </TBody>
                    </Table>
                </div>
                <div className="igr:text-support" aria-live="polite">
                    {lastTest === null ? (
                        data.configured ? <p className="igr:text-muted-foreground">{t('platform.backups.status.noTest')}</p> : null
                    ) : lastTest.ok ? (
                        <p className="igr:flex igr:items-center igr:gap-2 igr:text-success">
                            <CheckCircle2 className="igr:size-4" aria-hidden />
                            {t('platform.backups.status.testOk', { date: when(lastTest.at) })}
                            {lastTest.free_bytes !== null ? <span className="igr:text-muted-foreground">· {t('platform.backups.status.free', { ...place, size: formatBytes(lastTest.free_bytes, workspace.locale) })}</span> : null}
                        </p>
                    ) : (
                        <div className="igr:flex igr:items-start igr:gap-2 igr:text-destructive">
                            <XCircle className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:font-medium">{t('platform.backups.status.testFailed', { date: when(lastTest.at) })}</p>
                                <p className="igr:text-foreground">{describeError(t, data, lastTest.code, lastTest.message)}</p>
                                <FixHelp fix={fixFor(lastTest.code, data.destination)} data={data} bucket={bucket} />
                            </div>
                        </div>
                    )}
                    {/* Lo de conectar Google Drive se explica en su propia opción, con los pasos (0.81.0). */}
                    {data.last_request?.state === 'failed' && data.last_request.action !== 'test' && !(hideDrive && data.last_request.action === 'connect_drive') ? (
                        <div className="igr:mt-1">
                            <p className="igr:text-destructive">
                                {t(`platform.backups.lastFailed.${data.last_request.action ?? 'refresh'}`, { defaultValue: t('platform.backups.failed') })}{' '}
                                <span className="igr:text-foreground">{describeError(t, data, data.last_request.code, data.last_request.message, data.last_request.action)}</span>
                            </p>
                            {lastTest?.ok === false && lastTest.code === data.last_request.code ? null : (
                                <FixHelp fix={fixFor(data.last_request.code, data.destination, data.last_request.action === 'connect_drive' ? 'drive' : undefined)} data={data} bucket={bucket} />
                            )}
                        </div>
                    ) : null}
                </div>
            </CardContent>
        </Card>
    );
}

function JobRow({ data, job, value, next, when }: { data: BackupsPayload; job: BackupJobKey; value: BackupJob | null; next: string | null; when: (iso: string | null | undefined) => string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tone = jobTone(value);
    const Icon = tone === 'ok' ? CheckCircle2 : tone === 'critical' ? XCircle : tone === 'active' ? Loader2 : CircleDashed;
    const variant = tone === 'ok' ? 'success' : tone === 'critical' ? 'destructive' : tone === 'active' ? 'default' : 'outline';
    const failed = value?.state === 'failed';
    const shownSize = value?.state === 'succeeded' ? value.size_bytes : (value?.last_success?.size_bytes ?? null);
    return (
        <TR>
            <TD className="igr:align-top">
                <span className="igr:font-medium">{t(`platform.backups.jobs.${job}`)}</span>
                {failed ? (
                    <p className="igr:max-w-md igr:text-caption igr:text-destructive">
                        {describeError(t, data, value.code, value.message)}
                        {value.message && errorKey(value.code, data.destination?.type ?? null) ? <span className="igr:block igr:text-muted-foreground">{t('platform.backups.detail', { message: value.message })}</span> : null}
                        {value.last_success?.finished_at ? <span className="igr:block igr:text-muted-foreground">{t('platform.backups.status.lastGood', { date: when(value.last_success.finished_at) })}</span> : null}
                    </p>
                ) : null}
            </TD>
            <TD className="igr:align-top">
                <Badge variant={variant}>
                    <Icon className={cn('igr:size-3', tone === 'active' && 'igr:animate-spin')} aria-hidden />
                    {t(`platform.backups.states.${value?.state ?? 'never'}`)}
                </Badge>
            </TD>
            <TD className="igr:whitespace-nowrap igr:align-top">{value?.finished_at ?? value?.started_at ? when(value.finished_at ?? value.started_at) : t('platform.backups.status.never')}</TD>
            <TD className="igr:whitespace-nowrap igr:text-right igr:tabular-nums igr:align-top">{job === 'verify' ? '—' : formatBytes(shownSize, workspace.locale)}</TD>
            <TD className="igr:whitespace-nowrap igr:align-top">{next ? when(next) : '—'}</TD>
        </TR>
    );
}

function KeyCard({ data, onSent }: { data: BackupsPayload; onSent: (p: BackupsPayload) => void }) {
    const { t } = useTranslation();
    const [installing, setInstalling] = useState(false);
    const key = data.ssh_key;
    const sftp = data.destination?.type === 'sftp' ? data.destination : null;
    const usesKey = sftp?.auth === 'key';
    // Con las copias todavía en S3 o Drive, la llave es del servidor SFTP que se está por guardar.
    const place = placeOf(t, sftp ? data : undefined);

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <KeyRound className="igr:size-4" aria-hidden />
                    {t('platform.backups.key.title')}
                </CardTitle>
                <CardDescription>{t('platform.backups.key.description', place)}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-3 igr:text-support">
                {key ? (
                    <>
                        <div className="igr:flex igr:items-start igr:gap-2">
                            <code className="igr:block igr:min-w-0 igr:flex-1 igr:break-all igr:rounded-md igr:bg-muted igr:p-2 igr:font-mono igr:text-caption">{key.public}</code>
                            <CopyButton value={key.public} />
                        </div>
                        {key.fingerprint ? <p className="igr:text-caption igr:text-muted-foreground">{t('platform.backups.key.fingerprint', { value: key.fingerprint })}</p> : null}
                        <div>
                            <p className="igr:font-medium">{t('platform.backups.key.stepsTitle')}</p>
                            <ol className="igr:mt-1 igr:list-decimal igr:space-y-1 igr:pl-5 igr:text-muted-foreground">
                                <li>{t('platform.backups.key.step1')}</li>
                                <li>{t('platform.backups.key.step2')}</li>
                                <li>{t('platform.backups.key.step3')}</li>
                            </ol>
                        </div>
                        {usesKey ? (
                            <Button size="sm" variant="outline" disabled={data.busy} onClick={() => setInstalling(true)}>
                                <KeyRound aria-hidden />
                                {t('platform.backups.key.install')}
                            </Button>
                        ) : (
                            <p className="igr:text-muted-foreground">{t(sftp ? 'platform.backups.key.passwordMode' : 'platform.backups.key.saveFirst')}</p>
                        )}
                    </>
                ) : (
                    <p className="igr:text-muted-foreground">{t('platform.backups.key.none')}</p>
                )}
                {data.host_key?.fingerprint ? <p className="igr:text-caption igr:text-muted-foreground">{t('platform.backups.key.hostKey', { value: data.host_key.fingerprint })}</p> : null}
            </CardContent>
            {installing ? <InstallKeyDialog place={place} onClose={() => setInstalling(false)} onSent={onSent} /> : null}
        </Card>
    );
}

function InstallKeyDialog({ place, onClose, onSent }: { place: { place: string }; onClose: () => void; onSent: (p: BackupsPayload) => void }) {
    const { t } = useTranslation();
    const install = useInstallBackupKey();
    const [password, setPassword] = useState('');
    const [current, setCurrent] = useState('');
    const [error, setError] = useState<string | null>(null);
    const submit = (e?: SyntheticEvent) => {
        e?.preventDefault();
        setError(null);
        install.mutate(
            { password, current_password: current },
            {
                onSuccess: (p) => {
                    onSent(p);
                    onClose();
                },
                onError: (err) => setError(isApiError(err) ? (err.fieldErrors.password ?? err.message) : t('errors.title')),
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => (!open ? onClose() : undefined)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('platform.backups.install.title', place)}</DialogTitle>
                    <DialogDescription>{t('platform.backups.install.body', place)}</DialogDescription>
                </DialogHeader>
                <form id="igr-install-key" className="igr:space-y-3" onSubmit={submit}>
                    <Field id="bk-box-password" label={t('platform.backups.install.password', place)}>
                        <Input id="bk-box-password" type="password" autoComplete="off" value={password} onChange={(e) => setPassword(e.target.value)} autoFocus />
                    </Field>
                    <Field id="bk-install-current" label={t('platform.backups.confirm.password')}>
                        <Input id="bk-install-current" type="password" autoComplete="current-password" value={current} onChange={(e) => setCurrent(e.target.value)} />
                    </Field>
                    {error ? <p className="igr:text-body igr:text-destructive">{error}</p> : null}
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form="igr-install-key" disabled={password === '' || current === ''} loading={install.isPending}>
                        {t('platform.backups.install.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
