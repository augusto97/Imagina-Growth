import type { GuideLinkKey, GuideStepStatus } from '@/features/guides/model';
import type { BackupDestination, BackupDestinationInput, BackupJob, BackupJobKey, BackupKeys, BackupSettingsInput, BackupsPayload, BackupType, S3Provider } from './backups-api';

/* Lógica pura de Plataforma → Copias de seguridad (docs/despliegue.md §6), sin React, para probarla sola. */

export const BACKUP_JOBS: BackupJobKey[] = ['mariadb', 'clickhouse', 'verify'];

/** Códigos que root (growth-backup-dispatch y las copias) explica con un texto propio en `platform.backups.errors`. */
export const KNOWN_ERRORS = [
    'not_configured',
    'invalid_request',
    'invalid_type',
    'invalid_host',
    'invalid_port',
    'invalid_user',
    'invalid_path',
    'invalid_auth',
    'invalid_keep_days',
    'invalid_heartbeat',
    'invalid_password',
    'invalid_encryption',
    'password_required',
    'encryption_required',
    'missing_tool',
    'host_not_found',
    'connection_refused',
    'timeout',
    'host_key_changed',
    'auth_failed',
    'permission_denied',
    'no_space',
    'encryption_mismatch',
    'already_running',
    'start_failed',
    'auth_not_key',
    'key_install_failed',
    'internal',
    'bad_config',
    'dump_failed',
    'compress_failed',
    'upload_failed',
    'cleanup_failed',
    'files_failed',
    'download_failed',
    'restore_failed',
    'no_backups',
    'verify_mismatch',
    'keys_failed',
    'keys_mismatch',
    'unknown',
] as const;

/** Los que cambian según el destino (0.80.0): `platform.backups.errorsBy.<tipo>.<código>`; mandan sobre los de arriba. */
export const DESTINATION_ERRORS: Record<BackupType, readonly string[]> = {
    sftp: ['timeout', 'permission_denied'],
    s3: [
        'invalid_provider',
        'invalid_bucket',
        'invalid_region',
        'invalid_endpoint',
        'invalid_s3_keys',
        's3_keys_required',
        's3_key_invalid',
        's3_secret_invalid',
        'bucket_not_found',
        'permission_denied',
        'read_denied',
        'delete_denied',
        'region_wrong',
        'clock_skew',
        'bad_endpoint',
        'gcs_rclone_old',
        'host_not_found',
    ],
    drive: [
        'invalid_path',
        'drive_not_connected',
        'invalid_drive_token',
        'drive_app_invalid',
        'drive_admin_policy',
        'drive_api_off',
        'drive_reconnect',
        'daily_limit',
        'no_space',
        'permission_denied',
        'host_not_found',
    ],
};

/** La clave del texto para un código de error, o null si root mandó uno que el panel no conoce (se muestra su mensaje). */
export function errorKey(code: string | null | undefined, type: BackupType | null = null): string | null {
    if (!code) return null;
    // Un pedido que no se guardó puede ser de otro tipo que el destino actual: se busca primero en el suyo.
    for (const key of [...(type ? [type] : []), 's3', 'drive'] as const) {
        const shared = (KNOWN_ERRORS as readonly string[]).includes(code);
        if (DESTINATION_ERRORS[key].includes(code) && (key === type || !shared)) return `platform.backups.errorsBy.${key}.${code}`;
    }
    return (KNOWN_ERRORS as readonly string[]).includes(code) ? `platform.backups.errors.${code}` : null;
}

/** El único permiso de Google Drive que se pide: los archivos que crea la app. Google no pide verificarlo. */
export const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.file';

/** Dónde se crean el bucket y las claves en cada servicio. En «otro» no hay a dónde enlazar. */
export const S3_LINKS: Record<S3Provider, { bucket: GuideLinkKey[]; keys: GuideLinkKey[] }> = {
    aws: { bucket: ['awsS3'], keys: ['awsIam'] },
    r2: { bucket: ['cloudflareR2'], keys: ['cloudflareR2'] },
    b2: { bucket: ['backblazeBuckets'], keys: ['backblazeKeys'] },
    wasabi: { bucket: ['wasabiConsole'], keys: ['wasabiConsole'] },
    spaces: { bucket: ['digitaloceanSpaces'], keys: ['digitaloceanSpaces'] },
    hetzner: { bucket: ['hetznerConsole'], keys: ['hetznerConsole'] },
    gcs: { bucket: ['gcsSettings'], keys: ['gcsSettings'] },
    other: { bucket: [], keys: [] },
};

/** La política de IAM del usuario de las copias, con lo justo sobre ese bucket (la misma de infra/backup/README.md). */
export function s3Policy(bucket: string | null | undefined): string {
    const name = bucket?.trim() ? bucket.trim() : 'MI-BUCKET';
    return JSON.stringify(
        {
            Version: '2012-10-17',
            Statement: [
                { Effect: 'Allow', Action: ['s3:ListBucket'], Resource: `arn:aws:s3:::${name}` },
                { Effect: 'Allow', Action: ['s3:GetObject', 's3:PutObject', 's3:PutObjectAcl', 's3:DeleteObject', 's3:AbortMultipartUpload'], Resource: `arn:aws:s3:::${name}/*` },
            ],
        },
        null,
        2,
    );
}

/** Cómo se arregla un error: los pasos (`platform.backups.fix.<key>`), a dónde ir y qué copiar. */
export interface BackupFix {
    key: string;
    links: GuideLinkKey[];
    copy?: 'scope' | 'policy';
    /** El arreglo está en Plataforma → Ajustes → Google. */
    settings?: boolean;
}

const DRIVE_FIXES: Partial<Record<string, BackupFix>> = {
    drive_api_off: { key: 'drive_api_off', links: ['googleDriveApi'] },
    invalid_scope: { key: 'drive_scope', links: ['googleDriveApi', 'googleDataAccess'], copy: 'scope' },
    scopes: { key: 'drive_checkbox', links: [] },
    drive_app_invalid: { key: 'drive_app', links: ['googleClients'], settings: true },
    drive_admin_policy: { key: 'drive_admin', links: ['googleAdmin'] },
    admin_policy_enforced: { key: 'drive_admin', links: ['googleAdmin'] },
    drive_reconnect: { key: 'drive_reconnect', links: ['googleAudience'] },
    no_space: { key: 'drive_space', links: ['googleStorage'] },
};

/**
 * El arreglo de un error según a dónde van las copias, o null si el mensaje ya lo dice todo (un dato mal escrito, esperar)
 * o es un fallo del servidor que no se arregla desde afuera.
 */
export function fixFor(code: string | null | undefined, d: BackupDestination | null, type: BackupType | null = d?.type ?? null): BackupFix | null {
    if (!code || type === null) return null;
    if (type === 'drive') return DRIVE_FIXES[code] ?? null;
    if (type === 's3') {
        const provider = (d?.type === 's3' ? d.provider : null) ?? 'other';
        const { bucket, keys } = S3_LINKS[provider];
        if (code === 'permission_denied' || code === 'read_denied' || code === 'delete_denied') {
            return { key: `s3_permission.${provider}`, links: keys, ...(provider === 'aws' ? { copy: 'policy' as const } : {}) };
        }
        if (code === 's3_key_invalid' || code === 's3_secret_invalid') return { key: 's3_keys', links: keys };
        if (code === 'bucket_not_found' || code === 'region_wrong') return { key: 's3_bucket', links: bucket };
        return code === 'clock_skew' ? { key: 'clock', links: [] } : null;
    }
    const box: GuideLinkKey[] = d?.type === 'sftp' && /\.your-storagebox\.de$/i.test(d.host ?? '') ? ['hetznerConsole'] : [];
    if (code === 'auth_failed') return { key: d?.type === 'sftp' && d.auth === 'password' ? 'sftp_password' : 'sftp_key', links: box };
    return code === 'connection_refused' || code === 'timeout' ? { key: 'sftp_open', links: box } : null;
}

/** Por qué no quedó bien la última conexión de Google Drive, o null si quedó bien. */
export function driveProblem(p: BackupsPayload): string | null {
    const last = p.last_request;
    if (last?.action === 'connect_drive' && last.state === 'failed') return last.code ?? 'unknown';
    return p.destination?.type === 'drive' && p.last_test?.ok === false ? (p.last_test.code ?? 'unknown') : null;
}

/** Los pasos de Google Drive en orden. Lo que se hace solo en Google queda sin estado hasta que se vea que funciona. */
export function driveSteps(p: BackupsPayload): { id: 'api' | 'scope' | 'production' | 'connect' | 'save'; status: GuideStepStatus }[] {
    const problem = driveProblem(p);
    const { connected } = p.drive;
    const saved = p.destination?.type === 'drive';
    return [
        { id: 'api', status: problem === 'drive_api_off' ? 'todo' : connected && problem === null ? 'done' : 'unknown' },
        { id: 'scope', status: connected ? 'done' : 'unknown' },
        { id: 'production', status: problem === 'drive_reconnect' ? 'todo' : 'unknown' },
        { id: 'connect', status: connected && problem !== 'drive_reconnect' ? 'done' : 'todo' },
        { id: 'save', status: saved && p.last_test?.ok === true ? 'done' : 'todo' },
    ];
}

export const BACKUP_TYPES: BackupType[] = ['sftp', 's3', 'drive'];
export const S3_PROVIDERS: S3Provider[] = ['aws', 'r2', 'b2', 'wasabi', 'spaces', 'hetzner', 'gcs', 'other'];

/** El nombre del destino (`platform.backups.places.<clave>`), para que ningún mensaje diga «Storage Box» si no lo es. */
export function placeKey(d: BackupDestination | null | undefined): string {
    if (!d) return 'manual';
    if (d.type === 'drive') return 'drive';
    if (d.type === 's3') return d.provider ?? 'other';
    return /\.your-storagebox\.de$/i.test(d.host ?? '') ? 'box' : 'sftp';
}

/** Servicios que piden la región; en «otro» es opcional y en los demás no se pregunta. */
export const REGION_REQUIRED: readonly S3Provider[] = ['aws', 'b2', 'wasabi', 'spaces', 'hetzner'];

/** Una dirección pegada con https:// o con barras, como solo el servidor. */
export function cleanHost(value: string): string {
    return value
        .trim()
        .replace(/^https?:\/\//i, '')
        .replace(/\/.*$/, '')
        .toLowerCase();
}

/** La región, aunque se pegue la dirección completa del bucket (s3.us-east-005.backblazeb2.com) o el texto de Amazon. */
export function cleanRegion(value: string): string {
    const host = cleanHost(value);
    const inHost = /^(?:.*\.)?s3\.([a-z0-9-]+)\.(?:backblazeb2|wasabisys|amazonaws)\.com$/.exec(host) ?? /^(?:.*\.)?([a-z0-9]+)\.(?:digitaloceanspaces|your-objectstorage)\.com$/.exec(host);
    const inText = /\b[a-z]{2}(?:-[a-z]+)+-\d\b/.exec(host);
    return inHost?.[1] ?? inText?.[0] ?? host;
}

/**
 * La dirección del servicio de S3, sin https://; null en Amazon (basta la región). En R2 sale del ID de la cuenta, o de
 * la dirección que muestra Cloudflare si se pega completa (con jurisdicción: <cuenta>.eu.r2.cloudflarestorage.com).
 */
export function s3Endpoint(provider: S3Provider, region: string, address: string): string | null {
    const r = cleanRegion(region);
    const host = cleanHost(address);
    switch (provider) {
        case 'aws':
            return null;
        case 'r2':
            return host === '' ? '' : host.includes('.') ? host : `${host}.r2.cloudflarestorage.com`;
        case 'b2':
            return `s3.${r}.backblazeb2.com`;
        case 'wasabi':
            return r === 'us-east-1' ? 's3.wasabisys.com' : `s3.${r}.wasabisys.com`;
        case 'spaces':
            return `${r}.digitaloceanspaces.com`;
        case 'hetzner':
            return `${r}.your-objectstorage.com`;
        case 'gcs':
            return 'storage.googleapis.com';
        case 'other':
            return host;
    }
}

/** ¿Hay algo en marcha que conviene ver en vivo? Un pedido que espera, uno que root atiende o una copia en curso. */
export function shouldPoll(p: BackupsPayload): boolean {
    if (p.pending !== null && !p.pending.stale) return true;
    if (p.last_request?.state === 'running') return true;
    return BACKUP_JOBS.some((k) => {
        const s = p.jobs[k]?.state;
        return s === 'queued' || s === 'running';
    });
}

/** Qué se dice de las llaves de los datos: lo peor primero. null si no hay copias o el servidor todavía no lo publica. */
export function keysView(p: BackupsPayload): BackupKeys['state'] | 'mismatch' | null {
    if (!p.configured || !p.keys) return null;
    return p.keys.mismatch ? 'mismatch' : p.keys.state;
}

export type Tone = 'ok' | 'critical' | 'active' | 'neutral';

export function jobTone(job: BackupJob | null | undefined): Tone {
    if (!job?.state) return 'neutral';
    if (job.state === 'succeeded') return 'ok';
    if (job.state === 'failed') return 'critical';
    return 'active';
}

/** Tamaño legible (KB, MB, GB, TB) con el formato del espacio de trabajo. */
export function formatBytes(bytes: number | null | undefined, locale = 'es-CO'): string {
    if (bytes === null || bytes === undefined || !Number.isFinite(bytes) || bytes < 0) return '—';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = bytes;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    const digits = unit === 0 || value >= 100 ? 0 : 1;
    return `${new Intl.NumberFormat(locale, { maximumFractionDigits: digits, minimumFractionDigits: 0 }).format(value)} ${units[unit]}`;
}

/** Del servidor de Hetzner sale el usuario: u123456.your-storagebox.de → u123456 (solo para sugerirlo). */
export function userFromHost(host: string): string | null {
    const m = /^(u\d{3,10}(?:-sub\d{1,3})?)\.your-storagebox\.de$/i.exec(host.trim());
    return m?.[1]?.toLowerCase() ?? null;
}

const ALPHABET = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

/**
 * Una frase de cifrado al azar en el navegador (nunca pasa por el servidor hasta guardarla): 6 grupos de 5
 * caracteres sin los que se confunden (l, 1, I, O, 0), unos 170 bits.
 */
export function generatePassphrase(random: (n: number) => Uint8Array = (n) => crypto.getRandomValues(new Uint8Array(n))): string {
    const groups: string[] = [];
    let group = '';
    // Rechazo de los bytes que sesgarían el reparto (256 no es múltiplo del tamaño del alfabeto).
    const limit = 256 - (256 % ALPHABET.length);
    while (groups.length < 6) {
        for (const byte of random(32)) {
            if (byte >= limit) continue;
            group += ALPHABET.charAt(byte % ALPHABET.length);
            if (group.length === 5) {
                groups.push(group);
                group = '';
                if (groups.length === 6) break;
            }
        }
    }
    return groups.join('-');
}

export interface BackupForm {
    /** null: todavía no se ha elegido a dónde van. */
    type: BackupType | null;
    provider: S3Provider;
    bucket: string;
    s3_path: string;
    region: string;
    /** R2: el ID de la cuenta (o la dirección); «otro»: la dirección del servicio. */
    address: string;
    access_key: string;
    secret_key: string;
    drive_path: string;
    host: string;
    port: string;
    user: string;
    path: string;
    auth: 'key' | 'password';
    keep_days: string;
    password: string;
    encryption_password: string;
    heartbeats: Record<BackupJobKey, string>;
    clear_heartbeats: BackupJobKey[];
}

/** El formulario con lo que ya está guardado (los secretos y los heartbeats nunca vuelven: van vacíos). */
export function formFromPayload(p: BackupsPayload | undefined, type: BackupType | null = null): BackupForm {
    const d = p?.destination;
    const sftp = d?.type === 'sftp' ? d : null;
    const s3 = d?.type === 's3' ? d : null;
    return {
        type: type ?? d?.type ?? null,
        provider: s3?.provider ?? 'aws',
        bucket: s3?.bucket ?? '',
        s3_path: s3?.path ?? 'imagina-growth',
        region: s3?.provider === 'r2' ? '' : (s3?.region ?? ''),
        address: s3?.provider === 'r2' || s3?.provider === 'other' ? (s3.endpoint ?? '') : '',
        access_key: '',
        secret_key: '',
        drive_path: (d?.type === 'drive' ? d.path : null) ?? 'Imagina Growth – Copias',
        host: sftp?.host ?? '',
        port: String(sftp?.port ?? 23),
        user: sftp?.user ?? '',
        path: sftp?.path ?? 'imagina-growth',
        auth: sftp?.auth ?? 'key',
        keep_days: String(d?.keep_days ?? 30),
        password: '',
        encryption_password: '',
        heartbeats: { mariadb: '', clickhouse: '', verify: '' },
        clear_heartbeats: [],
    };
}

const cleanPath = (path: string) => path.trim().replace(/^\/+|\/+$/g, '');

function destinationInput(form: BackupForm): BackupDestinationInput {
    if (form.type === 's3') {
        const region = cleanRegion(form.region);
        const access = form.access_key.trim();
        const secret = form.secret_key.trim();
        return {
            type: 's3',
            provider: form.provider,
            bucket: form.bucket.trim(),
            path: cleanPath(form.s3_path),
            region: form.provider === 'r2' || form.provider === 'gcs' || region === '' ? null : region,
            endpoint: s3Endpoint(form.provider, form.region, form.address),
            ...(access !== '' ? { access_key: access } : {}),
            ...(secret !== '' ? { secret_key: secret } : {}),
        };
    }
    if (form.type === 'drive') return { type: 'drive', path: cleanPath(form.drive_path) };
    return {
        type: 'sftp',
        host: form.host.trim(),
        port: Number.parseInt(form.port, 10),
        user: form.user.trim(),
        path: cleanPath(form.path),
        auth: form.auth,
        ...(form.auth === 'password' && form.password !== '' ? { password: form.password } : {}),
    };
}

/** ¿Lo del formulario lleva las copias a otro lado que el guardado? Entonces las anteriores se quedan donde estaban. */
export function changesDestination(p: BackupsPayload, form: BackupForm): boolean {
    const d = p.destination;
    if (!d || form.type === null) return false;
    const next: Record<string, unknown> = { ...destinationInput(form) };
    const saved: Record<string, unknown> = { ...d };
    const keys = { sftp: ['type', 'host', 'port', 'user', 'path'], s3: ['type', 'provider', 'bucket', 'path', 'endpoint'], drive: ['type', 'path'] }[form.type];
    return keys.some((k) => next[k] !== saved[k]);
}

/** ¿Las claves de S3 guardadas sirven para lo que hay en el formulario? Son de un solo servicio. */
export function hasSavedS3Keys(p: BackupsPayload, form: BackupForm): boolean {
    return p.secrets.s3 && p.destination?.type === 's3' && p.destination.provider === form.provider;
}

export interface DriveReturn {
    status: 'ok' | 'cancelled' | 'error';
    reason: string | null;
    detail: string | null;
}

/** La vuelta de Google (`?drive=ok|cancelado|error` y, con error, `motivo` y `detalle`), o null si no viene de ahí. */
export function driveReturn(params: URLSearchParams): DriveReturn | null {
    const raw = params.get('drive');
    if (raw !== 'ok' && raw !== 'cancelado' && raw !== 'error') return null;
    return { status: raw === 'ok' ? 'ok' : raw === 'cancelado' ? 'cancelled' : 'error', reason: params.get('motivo'), detail: params.get('detalle') };
}

/** Motivos de la vuelta con un texto propio aquí (`platform.backups.drive.reasons`); los demás, los de Conexiones. */
export const DRIVE_REASONS: readonly string[] = ['state', 'forbidden', 'scopes', 'busy', 'invalid_scope'];

/** El pedido de conectar Google Drive que quedó en marcha (o recién atendido) al volver, para avisar cómo terminó. */
export function driveRequestId(p: BackupsPayload | undefined): string | null {
    if (p?.pending?.action === 'connect_drive') return p.pending.id;
    return p?.last_request?.action === 'connect_drive' ? p.last_request.id : null;
}

/** Lo que se manda: solo los heartbeats escritos, y los secretos solo si se escribieron (si no, root conserva los suyos). */
export function settingsInput(form: BackupForm, currentPassword: string): BackupSettingsInput {
    const heartbeats: Partial<Record<BackupJobKey, string>> = {};
    for (const k of BACKUP_JOBS) {
        const url = form.heartbeats[k].trim();
        if (url !== '' && !form.clear_heartbeats.includes(k)) heartbeats[k] = url;
    }
    return {
        ...destinationInput(form),
        keep_days: Number.parseInt(form.keep_days, 10),
        heartbeats,
        clear_heartbeats: [...form.clear_heartbeats],
        ...(form.encryption_password !== '' ? { encryption_password: form.encryption_password } : {}),
        current_password: currentPassword,
    };
}

/** ¿El último pedido terminado es el que se acaba de mandar? (para avisar el resultado una sola vez). */
export function finishedRequest(p: BackupsPayload | undefined, id: string | null): BackupsPayload['last_request'] {
    const last = p?.last_request;
    if (!id || !last || last.id !== id || last.state === 'running' || last.state === null) return null;
    return last;
}
