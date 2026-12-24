import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import type { AgencyOverview } from '../api';
import type { ClientEarnings } from './api';
import { useAgencyEarnings } from './api';
import { EarningsCard, EarningsSkeleton } from './EarningsCard';
import { PriceSheet } from './PriceSheet';

export interface ClientMoney {
    /** ¿Quien mira ve lo que gana la agencia? */
    shown: boolean;
    loading: boolean;
    /** Lo de ese cliente; nada en el negocio propio de la agencia o en uno de otra. */
    of: (client: string) => ClientEarnings | undefined;
    /** Abre «Lo que le cobras». */
    edit: (client: string) => void;
    /** Una tarjeta por agencia, para arriba del panel. */
    cards: ReactNode;
    sheet: ReactNode;
}

/**
 * Lo que gana la agencia en su panel de clientes (0.94.0): las tarjetas de arriba, lo de cada fila y el cajón para poner el precio. Nada de esto se
 * pide ni se ve si el hub no dice que quien mira es dueño de la agencia.
 */
export function useClientEarnings(overview: AgencyOverview | undefined): ClientMoney {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const allowed = overview?.accounts.some((a) => a.earnings === true) === true;
    const query = useAgencyEarnings(workspace.id, allowed);
    const [pricing, setPricing] = useState<string[] | null>(null);
    // Dejó de ser dueño con la pantalla abierta: desaparece todo, como para los demás.
    const shown = allowed && !isApiError(query.error, 'forbidden');
    const accounts = shown ? (query.data?.accounts ?? []) : [];
    const editing = pricing === null ? undefined : accounts.find((a) => a.clients.some((c) => c.id === pricing[0]));
    return {
        shown,
        loading: shown && query.isPending,
        of: (client) => accounts.flatMap((a) => a.clients).find((c) => c.id === client),
        edit: (client) => setPricing([client]),
        cards: !shown ? null : blockedByError(query) ? (
            <Callout
                tone="danger"
                title={t('agencyEarnings.error')}
                action={
                    <Button size="sm" variant="outline" onClick={() => void query.refetch()}>
                        {t('common.retry')}
                    </Button>
                }
            />
        ) : query.isPending ? (
            <EarningsSkeleton />
        ) : (
            accounts.map((a) => <EarningsCard key={a.id} account={a} named={(overview?.accounts.length ?? 0) > 1} onPrice={setPricing} />)
        ),
        sheet: editing && pricing ? <PriceSheet key={pricing.join()} account={editing} clients={pricing} onClose={() => setPricing(null)} /> : null,
    };
}
