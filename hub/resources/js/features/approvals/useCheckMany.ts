import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { campaignKeys } from '@/features/campaigns/api';
import type { CampaignDetail } from '@/features/campaigns/types';
import { willReceive } from '@/features/campaigns/wizard';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { askOptions } from './api';
import type { AskCampaign } from './types';

/** Lo que quedó por fuera, con su motivo en palabras. */
export type LeftOut = Pick<AskCampaign, 'id' | 'name'> & { problem: string };

export interface Checked {
    ready: string[];
    left: LeftOut[];
}

/**
 * Antes de pedir varias (0.94.0): se revisa cada una, una por una (a cuántas personas les llega y cuánto cuesta), y las que no se pueden pedir
 * quedan por fuera con lo que les falta. Al cerrar termina la que va y no sigue con las demás.
 */
export function useCheckMany() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const closed = useRef(false);
    const [progress, setProgress] = useState<{ done: number; total: number } | null>(null);

    useEffect(() => {
        closed.current = false;
        return () => {
            closed.current = true;
        };
    }, []);

    /** null si cerraron la ventana mientras se revisaban. */
    const check = async (ids: string[]): Promise<Checked | null> => {
        const out: Checked = { ready: [], left: [] };
        setProgress({ done: 0, total: ids.length });
        try {
            const { campaigns } = await api.get<{ campaigns: AskCampaign[] }>(askOptions(workspace.id, ids));
            for (const [i, c] of campaigns.entries()) {
                if (closed.current) return null;
                setProgress({ done: i, total: campaigns.length });
                const problem = c.problem ?? (await reviewed(workspace.id, c.id).then((ok) => (ok ? null : t('approvals.many.nobody')), (e: unknown) => errorMessage(e, t)));
                if (problem === null) out.ready.push(c.id);
                else out.left.push({ id: c.id, name: c.name, problem });
            }
            return out;
        } finally {
            setProgress(null);
            void qc.invalidateQueries({ queryKey: campaignKeys.all(workspace.id) });
        }
    };
    return { progress, check };
}

async function reviewed(ws: string, id: string): Promise<boolean> {
    const { campaign } = await api.post<{ campaign: CampaignDetail }>(`${wsPath(ws)}/campaigns/${encodeURIComponent(id)}/review`);
    return campaign.compliance_check !== null && willReceive(campaign.compliance_check) > 0;
}
