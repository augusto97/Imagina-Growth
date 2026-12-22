import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { api } from '@/lib/api';
import type { BackupsPayload } from './backups-api';
import { BackupsTab } from './BackupsTab';

/*
 * Plataforma → Copias de seguridad: primero se elige a dónde van y salen solo los datos de esa opción (0.80.0,
 * docs/despliegue.md §6.1). Los secretos guardados se ven como «guardada», nunca con su valor.
 */

const { workspace, success, failure } = vi.hoisted(() => ({
    workspace: { id: 'ws_1', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO' },
    success: vi.fn(),
    failure: vi.fn(),
}));

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace }) }));
vi.mock('@/stores/toast', () => ({ toast: { success, error: failure, info: vi.fn() } }));

const payload = (over: Partial<BackupsPayload> = {}): BackupsPayload => ({
    answered: true,
    updated_at: null,
    configured: false,
    managed: false,
    manual_remote: null,
    destination: null,
    secrets: { password: false, encryption: false, s3: false },
    drive: { app_configured: true, connected: false, account: null, connected_at: null },
    heartbeats: { mariadb: false, clickhouse: false, verify: false },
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

const s3Payload = payload({
    configured: true,
    managed: true,
    destination: { type: 's3', provider: 'aws', bucket: 'copias', path: 'growth', region: 'us-east-1', endpoint: null, access_key_hint: 'WXYZ', keep_days: 30 },
    secrets: { password: false, encryption: true, s3: true },
});

function open(data: BackupsPayload, url = '/plataforma?pestana=backups') {
    vi.spyOn(api, 'get').mockResolvedValue(data);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[url]}>
                <BackupsTab />
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const type = (label: string | RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

beforeEach(() => vi.clearAllMocks());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('a dónde van las copias', () => {
    it('sin destino no muestra tablas ni botones que no sirven: solo qué sigue y a dónde pueden ir', async () => {
        open(payload());
        expect(await screen.findByText(/elige a dónde van/)).toBeTruthy();
        expect(screen.queryByRole('table')).toBeNull();
        expect(screen.queryByText('Todavía no se probó la conexión.')).toBeNull();
        expect(screen.getAllByRole('radio')).toHaveLength(3);
        cleanup();
        open(s3Payload);
        expect(await screen.findByRole('table')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Probar conexión' })).toBeTruthy();
    });

    it('primero pregunta a dónde, y después muestra solo los datos de esa opción', async () => {
        open(payload());
        const s3 = await screen.findByRole('radio', { name: /Amazon S3 y compatibles/ });
        expect(screen.getAllByRole('radio')).toHaveLength(3);
        expect(screen.queryByRole('button', { name: 'Guardar destino' })).toBeNull();

        fireEvent.click(s3);
        expect(screen.getByLabelText('Bucket')).toBeTruthy();
        expect(screen.getByLabelText('Región')).toBeTruthy();
        expect(screen.queryByLabelText('Puerto')).toBeNull();
        expect(screen.queryByText('Llave SSH del servidor')).toBeNull();

        fireEvent.click(screen.getByRole('radio', { name: /Storage Box de Hetzner/ }));
        expect(screen.getByLabelText('Puerto')).toBeTruthy();
        expect(screen.getByText('Llave SSH del servidor')).toBeTruthy();
        expect(screen.queryByLabelText('Bucket')).toBeNull();
    });

    it('en Cloudflare R2 pide el ID de la cuenta, no la región, y muestra la dirección', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue(payload());
        open(payload());
        fireEvent.click(await screen.findByRole('radio', { name: /Amazon S3 y compatibles/ }));
        type('Servicio', 'r2');
        expect(screen.queryByLabelText('Región')).toBeNull();
        type('ID de la cuenta de Cloudflare', '0123456789abcdef0123456789abcdef');
        expect(screen.getByText('El servidor se conecta a 0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com')).toBeTruthy();
        type('Bucket', 'copias');
        type('Clave de acceso', 'AKIA123');
        type('Clave secreta', 'secreta1');
        type('Frase de cifrado', 'frase de cifrado larga');
        fireEvent.submit(document.getElementById('igr-backup-form') as HTMLFormElement);
        type('Tu contraseña del panel', 'clave');
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() =>
            expect(put).toHaveBeenCalledWith(
                '/api/platform/backups/settings',
                expect.objectContaining({ type: 's3', provider: 'r2', region: null, endpoint: '0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com', access_key: 'AKIA123', secret_key: 'secreta1' }),
            ),
        );
    });

    it('con S3 guardado dice que las claves están, y al cambiar de destino qué pasa con las copias', async () => {
        open(s3Payload);
        expect((await screen.findByText(/termina en WXYZ/)).textContent).toContain('Ya está guardada');
        expect(screen.getByLabelText<HTMLInputElement>('Clave secreta').value).toBe('');
        expect(screen.getByText(/a Amazon S3, cifrados/)).toBeTruthy();
        expect(screen.queryByText('Las copias que ya tienes se quedan donde están')).toBeNull();
        type('Bucket', 'otro-bucket');
        expect(screen.getByText('Las copias que ya tienes se quedan donde están')).toBeTruthy();
    });

    it('con las copias en S3, la llave SSH no se presenta como la de S3', async () => {
        open({ ...s3Payload, ssh_key: { public: 'ssh-ed25519 AAAA growth', fingerprint: null, created_at: null } });
        fireEvent.click(await screen.findByRole('radio', { name: /Storage Box de Hetzner/ }));
        expect(screen.getByText(/entra a tu destino de copias con esta llave/)).toBeTruthy();
        expect(screen.getByText(/Guarda primero el destino/)).toBeTruthy();
    });

    it('los errores nombran el destino de verdad', async () => {
        const failed = { state: 'failed' as const, started_at: null, finished_at: null, name: null, size_bytes: null, last_success: null };
        open({
            ...s3Payload,
            last_test: { ok: false, code: 'bucket_not_found', message: 'x', at: null, free_bytes: null },
            jobs: { mariadb: { ...failed, code: 'upload_failed', message: null }, clickhouse: null, verify: null },
        });
        expect(await screen.findByText('No existe el bucket «copias» en Amazon S3. Revisa el nombre y la región, o créalo primero.')).toBeTruthy();
        expect(screen.getByText('La copia se hizo, pero no se pudo subir a Amazon S3.')).toBeTruthy();
    });
});

describe('cómo se arregla en S3 y SFTP (0.81.0)', () => {
    const failed = (code: string) => ({ ok: false, code, message: null, at: null, free_bytes: null });

    it('si a la clave de Amazon le falta un permiso, trae la política lista para ese bucket', async () => {
        open({ ...s3Payload, last_test: failed('permission_denied') });
        expect(await screen.findByText('Cómo se arregla')).toBeTruthy();
        const policy = screen.getAllByLabelText('Política para el usuario de IAM')[0]?.textContent ?? '';
        expect(policy).toContain('arn:aws:s3:::copias/*');
        expect(policy).toContain('s3:PutObjectAcl');
        expect(screen.getAllByRole('link', { name: /Usuarios de IAM/ }).length).toBeGreaterThan(0);
    });

    it('cada servicio de S3 trae sus pasos, no un párrafo', async () => {
        open(payload());
        fireEvent.click(await screen.findByRole('radio', { name: /Amazon S3 y compatibles/ }));
        expect(screen.getByText(/Create access key/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Servicio'), { target: { value: 'b2' } });
        expect(screen.getByText(/acceso «Read and Write»/)).toBeTruthy();
        expect(screen.getByRole('link', { name: /Application Keys de Backblaze/ })).toBeTruthy();
    });
});

describe('Google Drive', () => {
    it('sin la app de Google dice qué falta y a dónde ir', async () => {
        open(payload({ drive: { app_configured: false, connected: false, account: null, connected_at: null } }));
        fireEvent.click(await screen.findByRole('radio', { name: /Google Drive/ }));
        expect(screen.getByRole('link', { name: 'Ir a Ajustes → Google' }).getAttribute('href')).toContain('pestana=ajustes&seccion=google');
        expect(screen.queryByRole('button', { name: 'Conectar Google Drive' })).toBeNull();
    });

    it('conecta con la contraseña del panel y lleva a Google', async () => {
        const assign = vi.fn();
        vi.stubGlobal('location', { href: window.location.href, origin: window.location.origin, pathname: window.location.pathname, search: window.location.search, hash: window.location.hash, assign });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ url: 'https://accounts.google.com/o/oauth2/v2/auth?x=1' });
        open(payload());
        fireEvent.click(await screen.findByRole('radio', { name: /Google Drive/ }));
        // Sin la cuenta conectada todavía no hay nada que guardar.
        expect(screen.queryByRole('button', { name: 'Guardar destino' })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Conectar Google Drive' }));
        type('Tu contraseña del panel', 'clave');
        fireEvent.click(screen.getByRole('button', { name: 'Ir a Google' }));
        await waitFor(() => expect(assign).toHaveBeenCalledWith('https://accounts.google.com/o/oauth2/v2/auth?x=1'));
        expect(post).toHaveBeenCalledWith('/api/platform/backups/drive/connect', { current_password: 'clave', workspace: 'ws_1' });
        vi.unstubAllGlobals();
    });

    it('al volver de Google queda en su opción, con la cuenta y lo que falta', async () => {
        const last = { id: 'bkp_9', action: 'connect_drive' as const, requested_by: null, state: 'succeeded' as const, code: null, message: null, started_at: null, finished_at: null };
        open(payload({ last_request: last, drive: { app_configured: true, connected: true, account: 'copias@imagina.test', connected_at: '2026-12-22T10:00:00Z' } }), '/plataforma?pestana=backups&drive=ok');
        expect(await screen.findByText('Conectado con copias@imagina.test')).toBeTruthy();
        expect(screen.getByText(/Falta un paso: guarda el destino/)).toBeTruthy();
        expect(screen.getByLabelText<HTMLInputElement>('Carpeta en tu Drive').value).toBe('Imagina Growth – Copias');
        expect(screen.getByRole('button', { name: 'Volver a conectar' })).toBeTruthy();
        await waitFor(() => expect(success).toHaveBeenCalledWith('Google Drive quedó conectado.'));
        expect(success).toHaveBeenCalledTimes(1);
    });

    it('si Google no conectó, dice por qué', async () => {
        open(payload(), '/plataforma?pestana=backups&drive=error&motivo=scopes');
        await waitFor(() => expect(failure).toHaveBeenCalledWith('No se pudo conectar Google Drive', 'Faltó aceptar el permiso de Google Drive.'));
        expect(failure).toHaveBeenCalledTimes(1);
        // El aviso se va en unos segundos; el motivo y cómo se arregla se quedan en la pantalla (0.81.0).
        expect(await screen.findByText('Cómo se arregla')).toBeTruthy();
        expect(screen.getByText(/marca la casilla de Google Drive antes de continuar/)).toBeTruthy();
    });

    // El caso real de la 0.80.0: el permiso quedó, pero nadie decía qué activar ni dónde.
    it('con Google Drive API apagada dice qué es, cómo se habilita y abre ese proyecto', async () => {
        const last = { id: 'bkp_9', action: 'connect_drive' as const, requested_by: null, state: 'failed' as const, code: 'drive_api_off', message: null, started_at: null, finished_at: null };
        open(payload({ last_request: last, drive: { app_configured: true, connected: true, account: 'copias@imagina.test', connected_at: null, project: '123456789012' } }));
        // Aunque se entre de nuevo a la pantalla, se abre en Google Drive y no dice que todo está bien.
        expect(await screen.findByText('Conectado con copias@imagina.test, pero falta algo en Google')).toBeTruthy();
        expect(screen.getAllByText(/Google Drive API está apagada/)).toHaveLength(1);
        expect(screen.getByText('Pulsa «Habilitar» («Enable»).')).toBeTruthy();
        const links = screen.getAllByRole('link', { name: /Google Drive API/ });
        expect(links.length).toBeGreaterThan(0);
        for (const a of links) expect(a.getAttribute('href')).toBe('https://console.cloud.google.com/apis/library/drive.googleapis.com?project=123456789012');
    });

    it('si el destino guardado falla la prueba, no dice que todo está bien', async () => {
        open(
            payload({
                configured: true,
                managed: true,
                destination: { type: 'drive', path: 'Copias', keep_days: 30 },
                drive: { app_configured: true, connected: true, account: 'copias@imagina.test', connected_at: null, project: '123456789012' },
                last_test: { ok: false, code: 'drive_reconnect', message: null, at: null, free_bytes: null },
            }),
        );
        expect(await screen.findByText('La última prueba falló: arriba dice por qué y cómo se arregla.')).toBeTruthy();
        expect(screen.getAllByText('Cómo se arregla')).toHaveLength(1);
        expect(screen.getByText(/Si vence cada semana, la app de Google está en «Prueba»/)).toBeTruthy();
    });

    it('la guía está a la vista antes de conectar, con los cinco pasos', async () => {
        open(payload());
        fireEvent.click(await screen.findByRole('radio', { name: /Google Drive/ }));
        for (const step of ['Habilita Google Drive API', 'Agrega el permiso de Drive', 'Revisa que la app esté en producción', 'Conecta la cuenta', 'Guarda el destino']) {
            expect(screen.getByText(step)).toBeTruthy();
        }
        expect(screen.getByText('https://www.googleapis.com/auth/drive.file')).toBeTruthy();
    });
});
