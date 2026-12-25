import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { keys, wsPath } from '@/api/queries';
import type { Site } from '@/api/types';
import { api } from '@/lib/api';

/** Con el plugin, la web se conecta desde WordPress: aquí se vigila la lista para avisar en cuanto pase. */
export function WatchPlugin({ workspaceId, onConnected }: { workspaceId: string; onConnected: () => void }) {
    const qc = useQueryClient();
    const [session] = useState(() => Date.now());
    const before = useRef<Set<string> | null>(null);
    const sites = useQuery({
        queryKey: ['connect-watch', workspaceId, session],
        queryFn: async ({ signal }) => (await api.get<{ sites: Site[] }>(`${wsPath(workspaceId)}/sites`, signal)).sites,
        refetchInterval: 4000,
        gcTime: 0,
    });
    useEffect(() => {
        if (!sites.data) return;
        const now = new Set(sites.data.filter((s) => s.install === 'plugin' && s.connected_at !== null).map((s) => `${s.id}:${s.connected_at ?? ''}`));
        const old = before.current;
        before.current = now;
        if (old !== null && [...now].some((id) => !old.has(id))) {
            void qc.invalidateQueries({ queryKey: keys.sites(workspaceId) });
            void qc.invalidateQueries({ queryKey: keys.me });
            onConnected();
        }
    }, [sites.data, qc, workspaceId, onConnected]);
    return null;
}
