import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { api } from '@/lib/api';
import texts from '@/locales/es-CO/backups.json';
import type { BackupKeys, BackupsPayload } from './backups-api';
import { errorKey } from './backups-model';
import { BackupsTab } from './BackupsTab';

/*
 * Las llaves que abren los datos (0.84.0, docs/despliegue.md §6): una copia sin ellas se restaura, pero nadie la puede leer.
 * El panel dice si viajan con la copia, si se comprobó que se puede leer y, si faltan, cómo guardarlas a mano.
 */

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO' } }) }));

const COMMAND = "sudo grep -E '^(APP_KEY|IGR_BLIND_INDEX_KEY)=' /opt/growth/shared/.env";

function open(keys: Partial<BackupKeys> | null | undefined, over: Partial<BackupsPayload> = {}) {
    const data: BackupsPayload = {
        answered: true,
        updated_at: null,
        configured: true,
        managed: true,
        manual_remote: null,
        destination: { type: 'sftp', host: 'u123456.your-storagebox.de', port: 23, user: 'u123456', path: 'imagina-growth', auth: 'key', keep_days: 30 },
        secrets: { password: false, encryption: true, s3: false },
        drive: { app_configured: true, connected: false, account: null, connected_at: null },
        heartbeats: { mariadb: false, clickhouse: false, verify: false },
        timers_enabled: true,
        ssh_key: null,
        host_key: null,
        last_request: null,
        last_test: null,
        jobs: { mariadb: null, clickhouse: null, verify: null },
        schedule: { mariadb: '2026-12-24T03:15:00Z' },
        pending: null,
        busy: false,
        ...(keys === undefined ? {} : { keys: keys === null ? null : { state: 'saved', saved_at: null, readable_at: null, mismatch: false, ...keys } }),
        ...over,
    };
    vi.spyOn(api, 'get').mockResolvedValue(data);
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/plataforma?pestana=backups']}>
                <BackupsTab />
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('las llaves de los datos', () => {
    it('viajan con la copia y se comprobó que se puede leer: con esta copia se recupera todo', async () => {
        open({ saved_at: '2026-12-20T03:20:00Z', readable_at: '2026-12-20T05:12:00Z' });
        expect(await screen.findByText('Con esta copia se recupera todo')).toBeTruthy();
        expect(screen.getByText(/Esta copia se puede leer.*20 de? ?dic/)).toBeTruthy();
        expect(screen.getByText(/Guarda esa frase fuera de este servidor/)).toBeTruthy();
        expect(screen.queryByText(COMMAND)).toBeNull();
    });

    it('antes de la primera prueba no dice que se puede leer', async () => {
        open({ saved_at: '2026-12-20T03:20:00Z' });
        expect(await screen.findByText('Con esta copia se recupera todo')).toBeTruthy();
        expect(screen.queryByText(/Esta copia se puede leer/)).toBeNull();
        expect(screen.getByText(/cada domingo/i, { selector: '[data-keys-test]' })).toBeTruthy();
    });

    it('recién actualizado: van con la próxima copia, y dice cuándo', async () => {
        open({ state: 'pending' });
        expect(await screen.findByText('Las llaves de tus datos van en la próxima copia')).toBeTruthy();
        expect(screen.queryByText('Con esta copia se recupera todo')).toBeNull();
        expect(screen.queryByText(COMMAND)).toBeNull();
    });

    it('con un destino sin cifrar: faltan, y los pasos exactos para guardarlas', async () => {
        open({ state: 'not_encrypted' }, { managed: false, manual_remote: 'caja:growth', destination: null });
        expect(await screen.findByText('Faltan las llaves: guárdalas así')).toBeTruthy();
        expect(screen.getByText(COMMAND)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Copiar el comando' })).toBeTruthy();
        expect(screen.getByText(/gestor de contraseñas\. No las mandes/)).toBeTruthy();
        // Y la tarjeta de abajo no dice lo contrario.
        expect(screen.getByText(/^Cada noche se copian .* sin cifrar/)).toBeTruthy();
        expect(screen.queryByText(/^Cada noche se copian .* cifrados/)).toBeNull();
        expect(screen.queryByText('Con esta copia se recupera todo')).toBeNull();
    });

    it('si la última copia no las guardó, lo dice y ofrece guardarlas a mano', async () => {
        open({ state: 'failed' });
        expect(await screen.findByText('La última copia no guardó las llaves')).toBeTruthy();
        expect(screen.getByText(COMMAND)).toBeTruthy();
    });

    it('si la prueba no pudo abrir los datos, dice cuál copia sí se pudo leer y cómo volver a las llaves de antes', async () => {
        open({ mismatch: true, saved_at: '2026-12-20T03:20:00Z', readable_at: '2026-12-13T05:10:00Z' });
        expect((await screen.findByRole('alert')).textContent).toContain('Las copias no se podrían leer');
        expect(screen.getByText(/13 de? ?dic/)).toBeTruthy();
        expect(screen.getByText('sudo /opt/growth/current/bin/growth-system reload-env')).toBeTruthy();
        expect(screen.queryByText('Con esta copia se recupera todo')).toBeNull();
    });

    it('sin copias configuradas, o con un servidor que todavía no lo dice, no muestra nada de esto', async () => {
        open(null, { configured: false, managed: false, destination: null });
        expect(await screen.findByText(/elige a dónde van/)).toBeTruthy();
        expect(screen.queryByText(/llaves/)).toBeNull();
        cleanup();
        open(undefined);
        expect(await screen.findByRole('table')).toBeTruthy();
        expect(screen.queryByText('Con esta copia se recupera todo')).toBeNull();
    });

    it('los dos fallos de las llaves tienen su texto', () => {
        expect(errorKey('keys_failed', 's3')).toBe('platform.backups.errors.keys_failed');
        expect(errorKey('keys_mismatch', 'drive')).toBe('platform.backups.errors.keys_mismatch');
        expect(Object.keys(texts.platform.backups.errors)).toEqual(expect.arrayContaining(['keys_failed', 'keys_mismatch']));
    });
});
