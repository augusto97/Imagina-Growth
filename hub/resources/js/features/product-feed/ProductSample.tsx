import { Package } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { type FeedRun, running } from './api';
import { names } from './logic';
import { PriceQuestion } from './PriceQuestion';
import type { FeedLook, SampleProduct } from './types';

/** Lo que trae el archivo, antes de usarlo: seis con foto y precio, lo que no se entendió y «Usar estos productos». Si falta un dato, primero se pregunta. */
export function ProductSample({ look, address, run, before }: { look: FeedLook; address: string; run: FeedRun; /** Cuántos tiene en uso. */ before: number | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const count = (value: number) => ({ count: value, n: formatNumber(value, workspace.locale) });
    return (
        <div className="igr:space-y-4">
            {look.question !== null ? <PriceQuestion question={look.question} of="draft" run={run} /> : null}
            <ul className="igr:grid igr:gap-x-6 igr:gap-y-3 igr:sm:grid-cols-2 igr:xl:grid-cols-3" aria-label={t('productFeed.title')}>
                {look.sample.map((product, i) => (
                    <Sample key={`${product.url ?? product.name}-${i}`} product={product} asking={look.question !== null} />
                ))}
            </ul>
            {look.other_host !== null ? (
                <Callout tone="warning">{t('productFeed.look.otherHost', { host: look.other_host, address })}</Callout>
            ) : null}
            {look.notes.length > 0 ? (
                <div className="igr:text-support">
                    <p className="igr:font-medium">{t('productFeed.look.notes')}</p>
                    <ul className="igr:mt-1 igr:list-disc igr:space-y-1 igr:pl-5 igr:text-muted-foreground">
                        {look.notes.map((note) => (
                            <li key={note.key}>
                                {t(`productFeed.look.note.${note.key}`, count(note.count))}
                                {note.examples.length > 0 ? ` ${t('productFeed.look.examples', { names: names(note.examples.map((name) => `«${name}»`), workspace.locale) })}` : null}
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
            {before !== null ? <p className="igr:text-support igr:text-muted-foreground">{t('productFeed.look.meanwhile', count(before))}</p> : null}
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                {look.question === null ? (
                    <Button type="button" loading={running(run, 'use')} onClick={() => run.mutate({ do: 'use' })}>
                        {t('productFeed.look.use')}
                    </Button>
                ) : null}
                <Button type="button" variant={look.question === null ? 'ghost' : 'outline'} loading={running(run, 'discard')} onClick={() => run.mutate({ do: 'discard' })}>
                    {t(before !== null ? 'productFeed.look.discardNew' : 'productFeed.look.discard')}
                </Button>
            </div>
        </div>
    );
}

function Sample({ product, asking }: { product: SampleProduct; asking: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (value: string) => formatMoney(value, product.currency ?? workspace.currency, workspace.locale);
    return (
        <li className="igr:flex igr:min-w-0 igr:items-center igr:gap-3">
            <Photo src={product.image} />
            <div className="igr:min-w-0">
                <p className="igr:line-clamp-2 igr:text-support igr:font-medium igr:break-words" title={product.name}>
                    {product.name}
                </p>
                <p className="igr:flex igr:flex-wrap igr:items-baseline igr:gap-x-1.5 igr:text-support igr:tabular-nums">
                    {product.price !== null ? (
                        <span>{money(product.price)}</span>
                    ) : asking ? (
                        <span className="igr:text-muted-foreground">{t('productFeed.look.askingPrice')}</span>
                    ) : (
                        <span className="igr:font-medium igr:text-warning">{t('productFeed.look.noPrice')}</span>
                    )}
                    {product.price !== null && product.regular_price !== null ? (
                        <s className="igr:text-caption igr:text-muted-foreground">
                            <span className="igr:sr-only">{t('productFeed.look.before')} </span>
                            {money(product.regular_price)}
                        </s>
                    ) : null}
                </p>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {t(product.stock === null ? 'productFeed.look.unknownStock' : `productFeed.look.${product.stock}`)}
                    {product.options > 0 ? ` · ${t('productFeed.look.options', { count: product.options })}` : null}
                </p>
            </div>
        </li>
    );
}

/** La foto está en la tienda: puede haberse borrado o no dejarse ver desde otra web. */
function Photo({ src }: { src: string | null }) {
    const [failed, setFailed] = useState<string | null>(null);
    if (src === null || failed === src) {
        return (
            <span className="igr:flex igr:size-16 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted igr:text-muted-foreground" aria-hidden>
                <Package className="igr:size-5" />
            </span>
        );
    }
    return <img src={src} alt="" width={64} height={64} className="igr:size-16 igr:shrink-0 igr:rounded-lg igr:bg-muted igr:object-cover" loading="lazy" referrerPolicy="no-referrer" onError={() => setFailed(src)} />;
}
