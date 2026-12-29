import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { api } from '@/lib/api';
import texts from '@/locales/es-CO/backups.json';
import type { BackupCopy, BackupsPayload } from './backups-api';
import { restoreCommand, stampIso } from './BackupRestore';
import { BackupsTab } from './BackupsTab';

/*
 * «Volver a una copia» (0.97.0, docs/despliegue.md §6.2): el panel muestra las copias por fecha y el comando para volver a la
 * que se elija. No restaura con un botón.
 */

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO' } }) }));

const words = texts.platform.backups.restore;
const copy = (day: number, over: Partial<BackupCopy> = {}): BackupCopy => {
    const stamp = `202612${String(day).padStart(2, '0')}T031500Z`;
    return { stamp, at: stampIso(stamp), size_bytes: 5 * 1024 * 1024, keys: true, events: true, ...over };
};

function open(over: Partial<BackupsPayload> = {}) {
    const data: BackupsPayload = {
        answered: true,
        updated_at: null,
        configured: true,
        managed: true,
        manual_remote: null,
        destination: { type: 'drive', path: 'Imagina Growth/copias', keep_days: 30 },
        secrets: { password: false, encryption: true, s3: false },
        drive: { app_configured: true, connected: true, account: null, connected_at: null },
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
    };
    vi.spyOn(api, 'get').mockResolvedValue(data);
    const post = vi.spyOn(api, 'post').mockResolvedValue({ ...data, busy: true, pending: { id: 'bkp_1', action: 'list_copies', requested_at: null, stale: false } });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/plataforma?pestana=backups']}>
                <BackupsTab />
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return { post };
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Volver a una copia', () => {
    it('sin lista todavía, la pide al servidor', async () => {
        const { post } = open({ copies: null });
        fireEvent.click(await screen.findByRole('button', { name: words.show }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/platform/backups/copies'));
    });

    it('muestra las copias por fecha y, al elegir una, el comando y lo que se pierde', async () => {
        open({ copies: { updated_at: '2026-12-28T04:00:00Z', items: [copy(28), copy(27, { keys: false }), copy(26, { events: false }), copy(25), copy(24), copy(23), copy(22)], error: null } });
        const picker = within(await screen.findByRole('group', { name: words.pick }));
        const options = picker.getAllByRole('radio');
        expect(options).toHaveLength(5);
        // 03:15 UTC son las 10:15 de la noche anterior en Bogotá.
        expect(screen.getByRole('radio', { name: /^27 .*10:15/ })).toBe(options[0]);
        expect(screen.getByText(words.noKeys)).toBeTruthy();
        expect(screen.getByText(words.noEvents)).toBeTruthy();
        expect(screen.queryByText(/growth-restore/)).toBeNull();

        fireEvent.click(options[0] as HTMLElement);
        expect(screen.getByText('sudo growth-restore restaurar 20261228T031500Z')).toBeTruthy();
        // El comando lleva la hora UTC, que es otro día: se aclara para que nadie crea que es otra copia.
        expect(screen.getByText(/hora UTC.*28 .*3:15/)).toBeTruthy();
        expect(screen.getByText(words.lost.items[0] as string)).toBeTruthy();
        expect(screen.getByText(words.kept.items[0] as string)).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Ver 2 más' }));
        expect(picker.getAllByRole('radio')).toHaveLength(7);
    });

    it('después de restaurar, dice cómo cerrarla o deshacerla', async () => {
        open({ restored: { stamp: '20261228T031500Z', at: '2026-12-28T15:00:00Z' } });
        const box = await screen.findByText(/^La plataforma volvió a la copia/);
        const card = box.closest('[role=status]') as HTMLElement;
        expect(within(card).getByText('sudo growth-restore terminar')).toBeTruthy();
        expect(within(card).getByText('sudo growth-restore volver')).toBeTruthy();
    });

    it('en un servidor nuevo dice cómo llegar a las copias de antes', async () => {
        open({ configured: false, managed: false, destination: null, drive: { app_configured: true, connected: false, account: null, connected_at: null } });
        expect(await screen.findByText(words.lostServer)).toBeTruthy();
        expect(screen.queryByRole('button', { name: words.show })).toBeNull();
    });

    it('si el destino no contesta, dice por qué y no se queda en blanco', async () => {
        open({ copies: { updated_at: null, items: null, error: { code: 'algo_nuevo', message: 'Lo que dijo el servidor', at: null } } });
        expect(await screen.findByText('Lo que dijo el servidor')).toBeTruthy();
    });

    it('con el destino vacío, dice qué revisar', async () => {
        open({ copies: { updated_at: '2026-12-28T04:00:00Z', items: [], error: null } });
        expect(await screen.findByText(/con otra frase, las copias no se ven/)).toBeTruthy();
    });

    it('el comando lleva el nombre exacto de la copia', () => {
        expect(restoreCommand('20261228T031500Z')).toBe('sudo growth-restore restaurar 20261228T031500Z');
        expect(stampIso('20261228T031500Z')).toBe('2026-12-28T03:15:00Z');
    });
});
