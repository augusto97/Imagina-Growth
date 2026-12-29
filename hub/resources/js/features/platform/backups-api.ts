import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { shouldPoll } from './backups-model';

/* Plataforma → Copias de seguridad (docs/despliegue.md §6). Rutas en App\Domain\Backups\ModuleServiceProvider. */

const base = '/api/platform/backups';

export type BackupJobKey = 'mariadb' | 'clickhouse' | 'verify';
export type BackupJobState = 'queued' | 'running' | 'succeeded' | 'failed';
export type BackupAction = 'configure' | 'test' | 'backup_now' | 'install_key' | 'connect_drive' | 'refresh' | 'list_copies';
/** A dónde van las copias (0.80.0). */
export type BackupType = 'sftp' | 's3' | 'drive';
export type S3Provider = 'aws' | 'r2' | 'b2' | 'wasabi' | 'spaces' | 'hetzner' | 'gcs' | 'other';

export interface BackupJob {
    state: BackupJobState | null;
    started_at: string | null;
    finished_at: string | null;
    name: string | null;
    size_bytes: number | null;
    code: string | null;
    message: string | null;
    last_success: { finished_at: string | null; name: string | null; size_bytes: number | null } | null;
}

/** Las llaves que abren los datos de las copias (0.84.0, `BackupHealth::keys`). Nunca trae una llave. */
export interface BackupKeys {
    /** `saved`: viajan con la copia; `pending`: van con la próxima; `failed`: no se pudieron guardar; `not_encrypted`: el destino no va cifrado. */
    state: 'saved' | 'pending' | 'failed' | 'not_encrypted';
    saved_at: string | null;
    /** La última prueba semanal que abrió un dato con ellas. */
    readable_at: string | null;
    /** La última prueba no pudo abrir los datos. */
    mismatch: boolean;
}

/** Una copia que se puede restaurar (0.97.0): `stamp` es su nombre, el que va en el comando. */
export interface BackupCopy {
    stamp: string;
    at: string;
    size_bytes: number | null;
    /** Trae las llaves que abren sus datos: sirve también en un servidor nuevo. */
    keys: boolean;
    /** Hay una copia de la actividad de los sitios de esos días. */
    events: boolean;
}

interface DestinationBase {
    path: string | null;
    keep_days: number | null;
}

export type BackupDestination =
    | (DestinationBase & { type: 'sftp'; host: string | null; port: number | null; user: string | null; auth: 'key' | 'password' })
    | (DestinationBase & { type: 's3'; provider: S3Provider | null; bucket: string | null; region: string | null; endpoint: string | null; access_key_hint: string | null })
    | (DestinationBase & { type: 'drive' });

export interface BackupRequestState {
    id: string | null;
    action: BackupAction | null;
    requested_by: string | null;
    state: 'running' | 'succeeded' | 'failed' | null;
    code: string | null;
    message: string | null;
    started_at: string | null;
    finished_at: string | null;
}

export interface BackupsPayload {
    /** ¿Root ya publicó su estado alguna vez? Si no, el servidor todavía no tiene el despachador o no respondió. */
    answered: boolean;
    updated_at: string | null;
    configured: boolean;
    /** Configurado desde el panel (si no, a mano en el servidor: `manual_remote`). */
    managed: boolean;
    manual_remote: string | null;
    destination: BackupDestination | null;
    secrets: { password: boolean; encryption: boolean; s3: boolean };
    /** La cuenta de Google conectada para las copias, si la plataforma tiene su app de Google y el número de su proyecto (0.81.0). */
    drive: { app_configured: boolean; connected: boolean; account: string | null; connected_at: string | null; project?: string | null };
    heartbeats: Record<BackupJobKey, boolean>;
    timers_enabled: boolean | null;
    ssh_key: { public: string; fingerprint: string | null; created_at: string | null } | null;
    host_key: { fingerprint: string | null } | null;
    last_request: BackupRequestState | null;
    last_test: { ok: boolean; code: string | null; message: string | null; at: string | null; free_bytes: number | null } | null;
    jobs: Record<BackupJobKey, BackupJob | null>;
    /** null sin copias configuradas; falta mientras el servidor corre una versión anterior. */
    keys?: BackupKeys | null;
    /** Las copias del destino; null (o falta, con una versión anterior) si todavía no se buscaron (0.97.0). */
    copies?: { updated_at: string | null; items: BackupCopy[] | null; error: { code: string | null; message: string | null; at: string | null } | null } | null;
    /** Se restauró una copia y lo de antes sigue guardado en el servidor (0.97.0). */
    restored?: { stamp: string; at: string | null } | null;
    schedule: Partial<Record<BackupJobKey, string | null>>;
    pending: { id: string | null; action: BackupAction | null; requested_at: string | null; stale: boolean } | null;
    busy: boolean;
}

export type BackupDestinationInput =
    | { type: 'sftp'; host: string; port: number; user: string; path: string; auth: 'key' | 'password'; password?: string }
    | { type: 's3'; provider: S3Provider; bucket: string; path: string; region: string | null; endpoint: string | null; access_key?: string; secret_key?: string }
    | { type: 'drive'; path: string };

export type BackupSettingsInput = BackupDestinationInput & {
    keep_days: number;
    /** Solo los que se cambian: los vacíos no se mandan (se conserva el guardado). */
    heartbeats: Partial<Record<BackupJobKey, string>>;
    clear_heartbeats: BackupJobKey[];
    encryption_password?: string;
    current_password: string;
};

const key = ['platform', 'backups'] as const;

/** Mientras hay un pedido o una copia en curso, se consulta cada 2 s; si no, cada minuto. */
export function useBackups() {
    return useQuery({
        queryKey: key,
        queryFn: ({ signal }) => api.get<BackupsPayload>(base, signal),
        refetchInterval: (query) => (query.state.data && shouldPoll(query.state.data) ? 2000 : 60_000),
    });
}

function useBackupMutation<V>(fn: (v: V) => Promise<BackupsPayload>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: fn,
        onSuccess: (data) => qc.setQueryData(key, data),
    });
}

export function useSaveBackupSettings() {
    return useBackupMutation((v: BackupSettingsInput) => api.put<BackupsPayload>(`${base}/settings`, v));
}

export function useTestBackupConnection() {
    return useBackupMutation(() => api.post<BackupsPayload>(`${base}/test`));
}

export function useRunBackupNow() {
    return useBackupMutation(() => api.post<BackupsPayload>(`${base}/run`));
}

export function useRefreshBackups() {
    return useBackupMutation(() => api.post<BackupsPayload>(`${base}/refresh`));
}

/** Que el servidor lea el destino y diga qué copias hay (0.97.0). */
export function useListBackupCopies() {
    return useBackupMutation(() => api.post<BackupsPayload>(`${base}/copies`));
}

export function useInstallBackupKey() {
    return useBackupMutation((v: { password: string; current_password: string }) => api.post<BackupsPayload>(`${base}/install-key`, v));
}

/** Devuelve la dirección de Google para dar el permiso; Google vuelve a esta pantalla con `drive=ok|cancelado|error`. */
export function useConnectDrive() {
    return useMutation({ mutationFn: (v: { current_password: string; workspace: string | null }) => api.post<{ url: string }>(`${base}/drive/connect`, v) });
}
