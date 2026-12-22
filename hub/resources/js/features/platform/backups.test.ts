import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/backups.json';
import type { BackupsPayload } from './backups-api';
import {
    BACKUP_TYPES,
    changesDestination,
    cleanRegion,
    DESTINATION_ERRORS,
    DRIVE_REASONS,
    driveRequestId,
    driveReturn,
    driveSteps,
    errorKey,
    finishedRequest,
    fixFor,
    formatBytes,
    formFromPayload,
    generatePassphrase,
    hasSavedS3Keys,
    jobTone,
    KNOWN_ERRORS,
    placeKey,
    s3Endpoint,
    S3_LINKS,
    S3_PROVIDERS,
    settingsInput,
    shouldPoll,
    userFromHost,
} from './backups-model';

const payload = (over: Partial<BackupsPayload> = {}): BackupsPayload => ({
    answered: true,
    updated_at: null,
    configured: true,
    managed: true,
    manual_remote: null,
    destination: { type: 'sftp', host: 'u123456.your-storagebox.de', port: 23, user: 'u123456', path: 'imagina-growth', auth: 'key', keep_days: 30 },
    secrets: { password: false, encryption: true, s3: false },
    drive: { app_configured: true, connected: false, account: null, connected_at: null },
    heartbeats: { mariadb: true, clickhouse: false, verify: false },
    timers_enabled: true,
    ssh_key: null,
    host_key: null,
    last_request: null,
    last_test: null,
    jobs: { mariadb: null, clickhouse: null, verify: null },
    schedule: {},
    pending: null,
    busy: false,
    ...over,
});
const job = (state: 'queued' | 'running' | 'succeeded' | 'failed') => ({
    state,
    started_at: null,
    finished_at: null,
    name: null,
    size_bytes: null,
    code: null,
    message: null,
    last_success: null,
});

describe('copias de seguridad', () => {
    it('consulta en vivo solo mientras algo está en marcha', () => {
        expect(shouldPoll(payload())).toBe(false);
        expect(shouldPoll(payload({ pending: { id: 'bkp_1', action: 'test', requested_at: null, stale: false } }))).toBe(true);
        // Un pedido que nadie tomó en minutos no se queda consultando cada 2 s.
        expect(shouldPoll(payload({ pending: { id: 'bkp_1', action: 'test', requested_at: null, stale: true } }))).toBe(false);
        expect(shouldPoll(payload({ last_request: { id: 'bkp_1', action: 'test', requested_by: null, state: 'running', code: null, message: null, started_at: null, finished_at: null } }))).toBe(true);
        expect(shouldPoll(payload({ jobs: { mariadb: job('succeeded'), clickhouse: job('queued'), verify: null } }))).toBe(true);
    });

    it('elige el tono de cada copia', () => {
        expect(jobTone(job('succeeded'))).toBe('ok');
        expect(jobTone(job('failed'))).toBe('critical');
        expect(jobTone(job('running'))).toBe('active');
        expect(jobTone(null)).toBe('neutral');
    });

    it('explica los códigos conocidos y deja pasar el mensaje de los demás', () => {
        expect(errorKey('auth_failed')).toBe('platform.backups.errors.auth_failed');
        expect(errorKey('algo_nuevo')).toBeNull();
        expect(errorKey(null)).toBeNull();
    });

    it('muestra tamaños legibles', () => {
        expect(formatBytes(512)).toBe('512 B');
        expect(formatBytes(52428800)).toBe('50 MB');
        expect(formatBytes(1610612736)).toBe('1,5 GB');
        expect(formatBytes(null)).toBe('—');
    });

    it('sugiere el usuario a partir del servidor del Storage Box', () => {
        expect(userFromHost('U123456.your-storagebox.de ')).toBe('u123456');
        expect(userFromHost('u123456-sub2.your-storagebox.de')).toBe('u123456-sub2');
        expect(userFromHost('backup.example.com')).toBeNull();
    });

    it('genera frases de cifrado al azar, largas y sin caracteres confusos', () => {
        const a = generatePassphrase();
        const b = generatePassphrase();
        expect(a).toMatch(/^([a-km-zA-HJ-NP-Z2-9]{5}-){5}[a-km-zA-HJ-NP-Z2-9]{5}$/);
        expect(a).not.toBe(b);
        // Los bytes que sesgarían el reparto se descartan.
        let calls = 0;
        const mixed = (n: number) => new Uint8Array(n).fill(calls++ === 0 ? 250 : 0);
        expect(generatePassphrase(mixed)).toBe('aaaaa-aaaaa-aaaaa-aaaaa-aaaaa-aaaaa');
    });

    it('arma el formulario con lo guardado, sin secretos', () => {
        const form = formFromPayload(payload());
        expect(form).toMatchObject({ host: 'u123456.your-storagebox.de', port: '23', user: 'u123456', auth: 'key', keep_days: '30', password: '', encryption_password: '' });
        expect(formFromPayload(undefined)).toMatchObject({ port: '23', path: 'imagina-growth', auth: 'key', keep_days: '30' });
    });

    it('manda solo lo que cambia: heartbeats escritos o quitados y secretos escritos', () => {
        const form = {
            ...formFromPayload(payload()),
            host: ' u1.your-storagebox.de ',
            path: '/copias/',
            password: 'no-va-con-llave',
            heartbeats: { mariadb: ' https://uptime.betterstack.com/api/v1/heartbeat/abcdefgh ', clickhouse: '', verify: 'https://x' },
            clear_heartbeats: ['verify' as const],
        };
        expect(settingsInput(form, 'clave')).toEqual({
            type: 'sftp',
            host: 'u1.your-storagebox.de',
            port: 23,
            user: 'u123456',
            path: 'copias',
            auth: 'key',
            keep_days: 30,
            heartbeats: { mariadb: 'https://uptime.betterstack.com/api/v1/heartbeat/abcdefgh' },
            clear_heartbeats: ['verify'],
            current_password: 'clave',
        });
        const withSecrets = settingsInput({ ...form, auth: 'password', encryption_password: '  frase  ' }, 'clave');
        expect(withSecrets).toMatchObject({ type: 'sftp', password: 'no-va-con-llave' });
        expect(withSecrets.encryption_password).toBe('  frase  ');
    });

    it('avisa el resultado del pedido que se mandó, una vez terminado', () => {
        const last = { id: 'bkp_1', action: 'test' as const, requested_by: null, state: 'failed' as const, code: 'auth_failed', message: null, started_at: null, finished_at: null };
        const done = payload({ last_request: last });
        expect(finishedRequest(done, 'bkp_1')?.code).toBe('auth_failed');
        expect(finishedRequest(done, 'bkp_2')).toBeNull();
        expect(finishedRequest(payload({ last_request: { ...last, state: 'running' } }), 'bkp_1')).toBeNull();
    });

    it('sin destino no elige por la persona; al volver de Google queda en su opción', () => {
        expect(formFromPayload(payload({ destination: null })).type).toBeNull();
        expect(formFromPayload(payload()).type).toBe('sftp');
        expect(formFromPayload(payload(), 'drive')).toMatchObject({ type: 'drive', drive_path: 'Imagina Growth – Copias' });
    });
});

describe('copias en S3 y Google Drive (0.80.0)', () => {
    const s3 = { type: 's3' as const, provider: 'b2' as const, bucket: 'copias', path: 'growth', region: 'us-east-005', endpoint: 's3.us-east-005.backblazeb2.com', access_key_hint: 'WXYZ', keep_days: 30 };
    const cuenta = '0123456789abcdef0123456789abcdef';

    it('arma la dirección de cada servicio', () => {
        expect(s3Endpoint('aws', 'us-east-1', '')).toBeNull();
        expect(s3Endpoint('r2', '', cuenta)).toBe(`${cuenta}.r2.cloudflarestorage.com`);
        // La dirección que muestra Cloudflare, completa y con jurisdicción.
        expect(s3Endpoint('r2', '', ` https://${cuenta}.eu.r2.cloudflarestorage.com/copias `)).toBe(`${cuenta}.eu.r2.cloudflarestorage.com`);
        expect(s3Endpoint('b2', 'us-east-005', '')).toBe('s3.us-east-005.backblazeb2.com');
        expect(s3Endpoint('wasabi', 'us-east-1', '')).toBe('s3.wasabisys.com');
        expect(s3Endpoint('wasabi', 'eu-central-1', '')).toBe('s3.eu-central-1.wasabisys.com');
        expect(s3Endpoint('spaces', 'NYC3', '')).toBe('nyc3.digitaloceanspaces.com');
        expect(s3Endpoint('hetzner', 'nbg1', '')).toBe('nbg1.your-objectstorage.com');
        expect(s3Endpoint('gcs', '', '')).toBe('storage.googleapis.com');
        expect(s3Endpoint('other', '', 'https://S3.ejemplo.com/')).toBe('s3.ejemplo.com');
    });

    it('saca la región aunque se pegue la dirección completa', () => {
        expect(cleanRegion(' US-East-1 ')).toBe('us-east-1');
        expect(cleanRegion('US East (N. Virginia) us-east-1')).toBe('us-east-1');
        expect(cleanRegion('https://s3.us-east-005.backblazeb2.com')).toBe('us-east-005');
        expect(cleanRegion('copias.nyc3.digitaloceanspaces.com')).toBe('nyc3');
        expect(cleanRegion('fsn1.your-objectstorage.com')).toBe('fsn1');
        expect(cleanRegion('fsn1')).toBe('fsn1');
    });

    it('manda solo los datos de la opción elegida', () => {
        const form = { ...formFromPayload(payload()), host: 'no-va', password: 'no-va', type: 's3' as const, provider: 'r2' as const, bucket: ' copias ', s3_path: '/growth/', address: cuenta, access_key: ' AKIA123 ', secret_key: ' secreta1 ' };
        expect(settingsInput(form, 'clave')).toEqual({
            type: 's3',
            provider: 'r2',
            bucket: 'copias',
            path: 'growth',
            region: null,
            endpoint: `${cuenta}.r2.cloudflarestorage.com`,
            access_key: 'AKIA123',
            secret_key: 'secreta1',
            keep_days: 30,
            heartbeats: {},
            clear_heartbeats: [],
            current_password: 'clave',
        });
        expect(settingsInput({ ...form, type: 'drive' }, 'clave')).toEqual({ type: 'drive', path: 'Imagina Growth – Copias', keep_days: 30, heartbeats: {}, clear_heartbeats: [], current_password: 'clave' });
    });

    it('con S3 guardado: vuelve sin claves, sirven para el mismo servicio y no cuenta como cambio', () => {
        const p = payload({ destination: s3, secrets: { password: false, encryption: true, s3: true } });
        const form = formFromPayload(p);
        expect(form).toMatchObject({ type: 's3', provider: 'b2', bucket: 'copias', region: 'us-east-005', access_key: '', secret_key: '' });
        expect(settingsInput(form, 'clave')).not.toHaveProperty('access_key');
        expect(hasSavedS3Keys(p, form)).toBe(true);
        expect(hasSavedS3Keys(p, { ...form, provider: 'aws' })).toBe(false);
        expect(changesDestination(p, form)).toBe(false);
        expect(changesDestination(p, { ...form, keep_days: '7' })).toBe(false);
        expect(changesDestination(p, { ...form, bucket: 'otro' })).toBe(true);
        expect(changesDestination(p, { ...form, type: 'drive' })).toBe(true);
        // Sin destino guardado no hay copias anteriores de qué avisar.
        expect(changesDestination(payload({ destination: null }), form)).toBe(false);
    });

    it('nombra el destino de verdad', () => {
        expect(placeKey(payload().destination)).toBe('box');
        expect(placeKey({ type: 'sftp', host: 'copias.ejemplo.com', port: 22, user: 'x', path: 'x', auth: 'key', keep_days: 30 })).toBe('sftp');
        expect(placeKey(s3)).toBe('b2');
        expect(placeKey({ type: 'drive', path: 'x', keep_days: 30 })).toBe('drive');
        expect(placeKey(null)).toBe('manual');
    });

    it('cada código tiene su texto, y manda el del destino', () => {
        expect(errorKey('permission_denied', 's3')).toBe('platform.backups.errorsBy.s3.permission_denied');
        expect(errorKey('permission_denied', 'drive')).toBe('platform.backups.errorsBy.drive.permission_denied');
        expect(errorKey('permission_denied')).toBe('platform.backups.errors.permission_denied');
        expect(errorKey('upload_failed', 's3')).toBe('platform.backups.errors.upload_failed');
        // Un pedido de S3 que no se guardó, con el destino todavía en el Storage Box.
        expect(errorKey('invalid_bucket', 'sftp')).toBe('platform.backups.errorsBy.s3.invalid_bucket');
        const { errors, errorsBy, places, s3: s3Texts, drive } = texts.platform.backups;
        expect(Object.keys(errors).sort()).toEqual([...KNOWN_ERRORS].sort());
        for (const type of BACKUP_TYPES) expect(Object.keys(errorsBy[type]).sort()).toEqual([...DESTINATION_ERRORS[type]].sort());
        for (const provider of S3_PROVIDERS) {
            expect(places[provider]).toBeTruthy();
            expect(s3Texts.help[provider]).toBeTruthy();
        }
        expect(Object.keys(drive.reasons).sort()).toEqual([...DRIVE_REASONS].sort());
    });

    it('cada arreglo tiene sus pasos, y lo que ya dice el mensaje no los repite (0.81.0)', () => {
        const fixes = texts.platform.backups.fix as Record<string, unknown>;
        const stepsOf = (key: string): unknown => key.split('.').reduce<unknown>((o, k) => (o as Record<string, unknown> | undefined)?.[k], fixes);
        const ftp = { type: 'sftp' as const, host: 'u1234.your-storagebox.de', port: 23, user: 'u1234', auth: 'key' as const, path: 'copias', keep_days: 30 };
        const found = [
            ...S3_PROVIDERS.flatMap((provider) =>
                [...DESTINATION_ERRORS.s3, ...KNOWN_ERRORS].map((code) => fixFor(code, { type: 's3', provider, bucket: 'b', region: null, endpoint: null, access_key_hint: null, path: 'x', keep_days: 30 })),
            ),
            ...[...DESTINATION_ERRORS.drive, ...DRIVE_REASONS, ...KNOWN_ERRORS].map((code) => fixFor(code, null, 'drive')),
            ...KNOWN_ERRORS.flatMap((code) => [fixFor(code, ftp), fixFor(code, { ...ftp, auth: 'password' })]),
        ].filter((f) => f !== null);
        for (const f of found) expect(Array.isArray(stepsOf(f.key)), f.key).toBe(true);
        expect(fixFor('auth_failed', ftp)).toEqual({ key: 'sftp_key', links: ['hetznerConsole'] });
        expect(fixFor('invalid_bucket', null, 's3')).toBeNull();
        expect(fixFor('dump_failed', ftp)).toBeNull();
        // Todos los servicios menos «otro» llevan a su consola.
        for (const p of S3_PROVIDERS) expect(S3_LINKS[p].keys.length > 0, p).toBe(p !== 'other');
    });

    it('los pasos de Google Drive se marcan con lo que ya se ve hecho (0.81.0)', () => {
        const of = (p: Partial<BackupsPayload>) => driveSteps(payload(p)).map((s) => s.status);
        const on = { app_configured: true, connected: true, account: null, connected_at: null };
        const failed = { id: '1', action: 'connect_drive' as const, requested_by: null, state: 'failed' as const, code: 'drive_api_off', message: null, started_at: null, finished_at: null };
        const drive = { type: 'drive' as const, path: 'Copias', keep_days: 30 };
        expect(of({ destination: null, drive: { ...on, connected: false } })).toEqual(['unknown', 'unknown', 'unknown', 'todo', 'todo']);
        expect(of({ destination: null, drive: on, last_request: failed })).toEqual(['todo', 'done', 'unknown', 'done', 'todo']);
        expect(of({ destination: drive, drive: on, last_request: null, last_test: { ok: true, code: null, message: null, at: null, free_bytes: null } })).toEqual(['done', 'done', 'unknown', 'done', 'done']);
        expect(of({ destination: drive, drive: on, last_request: null, last_test: { ok: false, code: 'drive_reconnect', message: null, at: null, free_bytes: null } })).toEqual(['unknown', 'done', 'todo', 'todo', 'todo']);
    });

    it('lee la vuelta de Google y encuentra su pedido', () => {
        expect(driveReturn(new URLSearchParams('pestana=backups'))).toBeNull();
        expect(driveReturn(new URLSearchParams('drive=ok'))).toEqual({ status: 'ok', reason: null, detail: null });
        expect(driveReturn(new URLSearchParams('drive=error&motivo=exchange&detalle=invalid_client'))).toEqual({ status: 'error', reason: 'exchange', detail: 'invalid_client' });
        expect(driveReturn(new URLSearchParams('drive=<b>'))).toBeNull();
        expect(driveRequestId(payload())).toBeNull();
        expect(driveRequestId(payload({ pending: { id: 'bkp_9', action: 'connect_drive', requested_at: null, stale: false } }))).toBe('bkp_9');
    });
});
