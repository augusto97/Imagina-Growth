import { LoaderCircle } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router';
import type { Site } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { LoadFailed } from '@/features/inbox/LoadFailed';
import { useNow } from '@/hooks/useNow';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatDateTime, formatNumber, formatRelative } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type FeedRun, running, useFeedCall, useProductFeed } from './api';
import { entryText } from './logic';
import { ProductSample } from './ProductSample';
import { ProductsInUse } from './ProductsInUse';
import { SourceForm } from './SourceForm';
import type { FeedEntry, ProductFeedState } from './types';

/** A dónde llevan los avisos al equipo (`FeedNotices`) y el paso siguiente al conectar una web. */
export const PRODUCTS_ANCHOR = 'productos';

const BODY = 'igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5';

/**
 * «Tus productos» de una web que no manda su catálogo (0.95.0, docs/diseno/en-cualquier-web.md §4): salen del archivo que la tienda ya le da a Google. Se ve
 * lo que trae y nada cambia hasta decir que sí; después se mantiene al día. Va en la página de cada web que puede (`product_feed`), para quien la maneja.
 */
export function ProductsCard({ site, className }: { site: Pick<Site, 'id' | 'host' | 'can'>; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const on = useCan('manageSites') && site.can.includes('product_feed');
    const query = useProductFeed(workspace.id, site.id, on);
    const run = useFeedCall(workspace.id, site.id, (error) => toast.error(t('productFeed.failed'), errorMessage(error, t)));
    const box = useAnchor(query.data !== undefined);
    if (!on) return null;
    if (blockedByError(query)) return <LoadFailed text={t('productFeed.loadFailed')} onRetry={() => void query.refetch()} className={className} />;
    if (query.data === undefined) return <Skeleton className={cn('igr:h-40 igr:rounded-xl', className)} />;
    return (
        <div ref={box} id={PRODUCTS_ANCHOR} className={cn('igr:scroll-mt-20', className)}>
            <Card className="igr:overflow-hidden">
                <Products state={query.data} run={run} address={site.host} />
            </Card>
        </div>
    );
}

/** Quien llega con `#productos` ve la tarjeta, aunque la página tarde en cargar. */
function useAnchor(ready: boolean) {
    const box = useRef<HTMLDivElement>(null);
    const { hash } = useLocation();
    const wanted = hash === `#${PRODUCTS_ANCHOR}`;
    useEffect(() => {
        if (ready && wanted) box.current?.scrollIntoView({ block: 'start' });
    }, [ready, wanted]);
    return box;
}

function Products({ state, run, address }: { state: ProductFeedState; run: FeedRun; address: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    const { feed, draft, removed } = state;
    // «Cambiar el enlace» o «Subir otro archivo», hasta que haya uno que mirar.
    const [changing, setChanging] = useState<'url' | 'file' | null>(null);
    const [seen, setSeen] = useState(state);
    // Acaba de decir que sí: lo que sigue es verlo en el chat.
    const [ready, setReady] = useState(false);
    if (seen !== state) {
        setSeen(state);
        if (seen.draft === null && draft !== null) setChanging(null);
        if (seen.draft?.task === 'saving' && draft === null && feed !== null) setReady(true);
    }
    const count = (value: number) => ({ count: value, n: formatNumber(value, workspace.locale) });
    const heading = (title: ReactNode, description?: ReactNode) => <CardHeading className="igr:grid-cols-1" title={title} description={description} />;

    if (draft?.look && draft.task === null) {
        return (
            <>
                {heading(t('productFeed.look.title', count(draft.look.products)), t(draft.look.question === null ? 'productFeed.look.body' : 'productFeed.look.bodyAsk'))}
                <div className={BODY}>
                    <ProductSample look={draft.look} address={address} run={run} before={feed?.products ?? null} />
                </div>
            </>
        );
    }
    if (draft !== null && draft.task !== null) {
        return (
            <>
                {heading(t('productFeed.title'))}
                <div className={BODY}>
                    <Working saving={draft.task === 'saving'} run={run} />
                </div>
            </>
        );
    }
    if (feed !== null && draft === null && changing === null) {
        const updated = feed.data_at !== null ? t('productFeed.use.updated', { when: formatRelative(feed.data_at, workspace.locale, now) }) : null;
        return (
            <>
                {heading(t('productFeed.title'), [t('productFeed.use.count', count(feed.products)), updated].filter(Boolean).join(' · '))}
                <div className={BODY}>
                    {ready ? (
                        <Callout tone="success" title={t('productFeed.use.started')} className="igr:mb-4">
                            {t('productFeed.use.startedBody')}
                        </Callout>
                    ) : null}
                    <ProductsInUse feed={feed} run={run} onChange={setChanging} />
                </div>
                {feed.history.length > 0 ? <History entries={feed.history} /> : null}
            </>
        );
    }
    const form = (
        <>
            {draft?.problem ? (
                <Callout tone="warning" title={draft.problem.title}>
                    {draft.problem.help}
                </Callout>
            ) : null}
            <SourceForm
                key={draft?.id ?? changing ?? 'new'}
                state={state}
                run={run}
                start={draft?.source ?? changing ?? 'url'}
                onBack={feed === null ? undefined : () => (draft === null ? setChanging(null) : run.mutate({ do: 'discard' }))}
            />
        </>
    );
    // A quien vende servicios no se le pide nada: está ahí por si también vende productos.
    if (!state.shop && feed === null && draft === null && removed === null) {
        return (
            <Fold label={t('productFeed.services')} hint={t('productFeed.servicesHelp')}>
                <div className={BODY}>{form}</div>
            </Fold>
        );
    }
    return (
        <>
            {heading(t(feed === null ? 'productFeed.title' : 'productFeed.source.another'), t('productFeed.description'))}
            <div className={cn(BODY, 'igr:space-y-4')}>
                {removed !== null && draft === null ? (
                    <Callout
                        tone="neutral"
                        title={t('productFeed.removed.title', count(removed.products))}
                        action={
                            <Button type="button" size="sm" variant="outline" loading={running(run, 'undo')} onClick={() => run.mutate({ do: 'undo' })}>
                                {t('productFeed.removed.undo')}
                            </Button>
                        }
                    >
                        {removed.until !== null ? t('productFeed.removed.body', { date: formatDate(removed.until, workspace.locale) }) : null}
                    </Callout>
                ) : null}
                {form}
            </div>
        </>
    );
}

/** Leer o guardar miles de productos tarda: se dice y no hay que quedarse mirando. */
function Working({ saving, run }: { saving: boolean; run: FeedRun }) {
    const { t } = useTranslation();
    return (
        <div role="status" className="igr:flex igr:flex-wrap igr:items-center igr:gap-3">
            <LoaderCircle className="igr:size-5 igr:shrink-0 igr:animate-spin igr:text-primary" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:text-support">
                <p className="igr:font-medium">{t(saving ? 'productFeed.reading.saving' : 'productFeed.reading.title')}</p>
                <p className="igr:text-muted-foreground">{t(saving ? 'productFeed.reading.savingBody' : 'productFeed.reading.body')}</p>
            </div>
            {saving ? null : (
                <Button type="button" size="sm" variant="ghost" loading={running(run, 'discard')} onClick={() => run.mutate({ do: 'discard' })}>
                    {t('productFeed.reading.cancel')}
                </Button>
            )}
        </div>
    );
}

function History({ entries }: { entries: FeedEntry[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Fold label={t('productFeed.history.title')} className="igr:border-t">
            <ul className="igr:divide-y igr:border-t">
                {entries.map((entry, i) => (
                    <li key={`${entry.at}-${i}`} className="igr:flex igr:flex-wrap igr:gap-x-3 igr:gap-y-0.5 igr:px-4 igr:py-2.5 igr:text-support igr:sm:px-5">
                        <time dateTime={entry.at} className="igr:shrink-0 igr:text-muted-foreground igr:tabular-nums igr:sm:w-48">
                            {formatDateTime(entry.at, workspace.locale)}
                        </time>
                        <span className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:break-words">{entryText(t, entry, workspace.locale)}</span>
                    </li>
                ))}
            </ul>
        </Fold>
    );
}
