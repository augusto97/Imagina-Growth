import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import type { AgencyClient, AgencyOverview } from '../api';
import type { AgencyEarningsAccount, ClientEarnings } from './api';
import { useAgencyEarnings } from './api';
import { EarningsLine, EarningsSkeleton } from './EarningsLine';

export interface ClientMoney {
    /** ¿Quien mira ve lo que gana la agencia? */
    shown: boolean;
    loading: boolean;
    /** Lo de ese cliente; nada en el negocio propio de la agencia o en uno de otra. */
    of: (client: string) => ClientEarnings | undefined;
    accountOf: (client: string) => AgencyEarningsAccount | undefined;
    /** Abre la ficha de esos clientes, una detrás de la otra, con el precio listo para escribir. */
    put: (clients: string[]) => void;
    /** En cuál va, si se están poniendo varios. */
    queue: { n: number; total: number } | null;
    /** Sigue con el que falta; sin más, la ficha queda como estaba (si era uno) o se cierra. */
    next: () => void;
    /** Se cerró la ficha. */
    stop: () => void;
    /** Lo que va debajo de las cifras del mes, una parte por agencia. */
    line: ReactNode;
}

/**
 * Lo que gana la agencia en su panel de clientes (0.94.0): lo de arriba, lo de cada fila y a quién se le está poniendo el precio en la ficha
 * (`open`). Nada de esto se pide ni se ve si el hub no dice que quien mira es dueño de la agencia.
 */
export function useClientEarnings(overview: AgencyOverview | undefined, open: (client: AgencyClient | null) => void): ClientMoney {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const allowed = overview?.accounts.some((a) => a.earnings === true) === true;
    const query = useAgencyEarnings(workspace.id, allowed);
    const [asked, setAsked] = useState<{ clients: string[]; at: number } | null>(null);
    // Dejó de ser dueño con la pantalla abierta: desaparece todo, como para los demás.
    const shown = allowed && !isApiError(query.error, 'forbidden');
    const accounts = shown ? (query.data?.accounts ?? []) : [];
    const accountOf = (client: string) => accounts.find((a) => a.clients.some((c) => c.id === client));
    const file = (id: string | undefined) => overview?.clients.find((c) => c.id === id) ?? null;
    const put = (clients: string[]) => {
        setAsked({ clients, at: 0 });
        open(file(clients[0]));
    };
    const next = () => {
        if (!asked) return;
        const at = asked.at + 1;
        if (at < asked.clients.length) {
            setAsked({ ...asked, at });
            open(file(asked.clients[at]));
            return;
        }
        setAsked(null);
        if (asked.clients.length > 1) open(null);
    };
    const line = !shown ? null : blockedByError(query) ? (
        <div role="alert" className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:border-t igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
            <span>{t('agencyEarnings.error')}</span>
            <Button size="sm" variant="outline" onClick={() => void query.refetch()}>
                {t('common.retry')}
            </Button>
        </div>
    ) : query.isPending ? (
        <EarningsSkeleton />
    ) : (
        accounts.map((a) => <EarningsLine key={a.id} account={a} named={accounts.length > 1} onPrice={put} />)
    );
    return {
        shown,
        loading: shown && query.isPending,
        of: (client) => accountOf(client)?.clients.find((c) => c.id === client),
        accountOf,
        put,
        queue: asked ? { n: asked.at + 1, total: asked.clients.length } : null,
        next,
        stop: () => setAsked(null),
        line,
    };
}
