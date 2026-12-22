import { useQuery, useQueryClient } from '@tanstack/react-query';
import { LoaderCircle } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { keys, wsPath } from '@/api/queries';
import { Callout } from '@/components/ui/callout';
import { ErrorState } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { formatDate, formatNumber } from '@/lib/format';

/* Cambiar la moneda del negocio (0.76.0, `Commerce\Support\CurrencyChange` en el hub). */

type BlockReason = 'running' | 'rates' | 'payment_account' | 'charges' | 'won_leads' | 'wallet' | 'points' | 'flows';

export interface CurrencyPreview {
    from: string;
    to: string;
    orders: number;
    carts: number;
    typed_leads: number;
    blocked: { reason: BlockReason; count: number; since?: string | null; currency?: string }[];
}

/** Dónde se resuelve cada cosa: la ruta y el nombre de la página en el menú. */
const PAGES: Partial<Record<BlockReason, { to: string; name: string }>> = {
    payment_account: { to: 'conexiones', name: 'nav.connections' },
    won_leads: { to: 'leads', name: 'nav.leads' },
    wallet: { to: 'fidelizacion', name: 'nav.loyalty' },
    points: { to: 'fidelizacion', name: 'nav.loyalty' },
    flows: { to: 'flujos', name: 'nav.flows' },
};

/** Qué pasaría al cambiar a esa moneda. `ready`: ya se sabe y nada lo impide, así que se puede guardar. */
export function useCurrencyPreview(ws: string, from: string, to: string) {
    const changing = to !== from;
    const query = useQuery({
        queryKey: ['ws', ws, 'currency-change', to],
        queryFn: ({ signal }) => api.get<CurrencyPreview>(`${wsPath(ws)}/currency-change?to=${encodeURIComponent(to)}`, signal),
        enabled: changing,
        staleTime: 0,
        gcTime: 0,
    });
    return { changing, query, ready: !changing || (query.data !== undefined && query.data.blocked.length === 0) };
}

/** Antes de guardar: qué se vuelve a calcular y qué no, o qué falta resolver y dónde. */
export function CurrencyPreviewNotice({ preview }: { preview: ReturnType<typeof useCurrencyPreview> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { changing, query } = preview;
    if (!changing) return null;
    if (query.isError) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (!query.data) return <Callout tone="neutral">{t('business.currency.loading')}</Callout>;
    const { from, to, orders, carts, typed_leads: typed, blocked } = query.data;
    if (blocked.length > 0) {
        return (
            <Callout tone="danger" title={t('business.currency.blockedTitle', { to })}>
                <p>{t('business.currency.blockedHelp', { from })}</p>
                <ul className="igr:mt-2 igr:list-disc igr:space-y-1.5 igr:pl-4">
                    {blocked.map((b) => {
                        const page = PAGES[b.reason];
                        const key = b.reason === 'rates' && !b.since ? 'noRates' : b.reason;
                        return (
                            <li key={b.reason + (b.currency ?? '')}>
                                {t(`business.currency.blocked.${key}`, { count: b.count, from, to, currency: b.currency, date: formatDate(b.since, workspace.locale) })}{' '}
                                {page ? (
                                    <Link to={`/w/${workspace.id}/${page.to}`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                                        {t('business.currency.open', { page: t(page.name) })}
                                    </Link>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            </Callout>
        );
    }
    const some = orders + carts > 0;
    return (
        <Callout tone="warning" title={t('business.currency.title', { from, to })}>
            <ul className="igr:list-disc igr:space-y-1 igr:pl-4">
                <li>{some ? t('business.currency.orders', { to, orders: formatNumber(orders, workspace.locale), carts: formatNumber(carts, workspace.locale) }) : t('business.currency.empty')}</li>
                {some ? <li>{t('business.currency.time')}</li> : null}
                {some ? <li>{t('business.currency.quiet')}</li> : null}
                <li>{t('business.currency.typed')}</li>
                {typed > 0 ? <li>{t('business.currency.leads', { count: typed })}</li> : null}
            </ul>
        </Callout>
    );
}

/** Mientras se pasan los montos, en todo el panel: las cifras pueden salir a medias. Al terminar se vuelven a pedir. */
export function CurrencyChangeBanner() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const change = workspace.settings.currency_change as { from: string; to: string; finished_at: string | null } | undefined;
    const running = change !== undefined && change.finished_at === null;
    const before = useRef(running);
    useEffect(() => {
        if (before.current && !running) void qc.invalidateQueries({ queryKey: keys.workspace(workspace.id) });
        before.current = running;
        if (!running) return;
        const timer = window.setInterval(() => void qc.invalidateQueries({ queryKey: keys.me }), 15_000);
        return () => window.clearInterval(timer);
    }, [running, qc, workspace.id]);
    if (!running) return null;
    return (
        <Callout tone="info" icon={LoaderCircle} className="igr:mb-4" title={t('business.currency.running.title', { from: change.from, to: change.to })}>
            {t('business.currency.running.body')}
        </Callout>
    );
}
