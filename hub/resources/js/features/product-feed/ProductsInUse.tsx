import { Link2, RefreshCw, Trash2, Upload } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { type FeedRun, running } from './api';
import { isAsk, isDoubt, lastChange } from './logic';
import { PriceQuestion } from './PriceQuestion';
import type { FeedDoubt, FeedInUse } from './types';

/** Los productos que ya usa el agente: qué cambió, si algo falló y lo que el dueño tiene que decidir antes de quitar o cambiar algo. */
export function ProductsInUse({ feed, run, onChange }: { feed: FeedInUse; run: FeedRun; onChange: (way: 'url' | 'file') => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [removing, setRemoving] = useState(false);
    const byFile = feed.source === 'file';
    const last = lastChange(t, feed.history, workspace.locale);
    const again = byFile ? (
        <Button type="button" size="sm" variant="outline" onClick={() => onChange('file')}>
            <Upload aria-hidden />
            {t('productFeed.use.uploadAgain')}
        </Button>
    ) : (
        <Button type="button" size="sm" variant="outline" loading={running(run, 'refresh') || feed.task !== null} onClick={() => run.mutate({ do: 'refresh' })}>
            <RefreshCw aria-hidden />
            {t(feed.task !== null ? 'productFeed.use.refreshing' : 'productFeed.use.refresh')}
        </Button>
    );
    return (
        <div className="igr:space-y-4">
            {feed.question !== null && isDoubt(feed.question) ? <Doubt doubt={feed.question} run={run} busy={feed.task !== null} /> : null}
            {feed.question !== null && isAsk(feed.question) ? <PriceQuestion question={feed.question} of="feed" run={run} /> : null}
            <Trouble feed={feed} />
            <div className="igr:space-y-1 igr:text-support igr:text-muted-foreground">
                {last !== null ? <p>{t('productFeed.history.last', { changes: last })}</p> : null}
                <p>{byFile ? t(feed.filename ? 'productFeed.use.byFile' : 'productFeed.use.byFilePlain', { file: feed.filename }) : t('productFeed.use.auto')}</p>
            </div>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                {again}
                <Button type="button" size="sm" variant="ghost" onClick={() => onChange('url')}>
                    <Link2 aria-hidden />
                    {t(byFile ? 'productFeed.use.link' : 'productFeed.use.changeLink')}
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={() => setRemoving(true)}>
                    <Trash2 aria-hidden />
                    {t('productFeed.use.remove')}
                </Button>
            </div>
            <ConfirmDialog
                open={removing}
                onOpenChange={setRemoving}
                title={t('productFeed.remove.title')}
                description={t('productFeed.remove.body')}
                confirmLabel={t('productFeed.remove.confirm')}
                loading={running(run, 'remove')}
                onConfirm={() => run.mutate({ do: 'remove' }, { onSettled: () => setRemoving(false) })}
            />
        </div>
    );
}

/** No se pudo actualizar, o lleva días sin saber de la tienda: uno de los dos, con qué hacer. */
function Trouble({ feed }: { feed: FeedInUse }): ReactNode {
    const { t } = useTranslation();
    const { problem, stale } = feed;
    if (problem === null && !stale) return null;
    if (problem === null) {
        return (
            <Callout tone="warning" title={t(feed.source === 'file' ? 'productFeed.use.staleFile' : 'productFeed.use.stale')}>
                {t('productFeed.use.staleBody')}
            </Callout>
        );
    }
    return (
        <Callout tone="warning" title={`${t('productFeed.use.problem')}: ${problem.title.charAt(0).toLowerCase()}${problem.title.slice(1)}`}>
            <p>{problem.help}</p>
            <p>{t(stale ? 'productFeed.use.staleBody' : 'productFeed.use.problemKeep')}</p>
        </Callout>
    );
}

/** Vienen muchos menos, o casi todos los precios cambiaron: nada se toca hasta que diga. */
function Doubt({ doubt, run, busy }: { doubt: FeedDoubt; run: FeedRun; busy: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { kind } = doubt;
    const n = { before: formatNumber(doubt.before, workspace.locale), after: formatNumber(doubt.after, workspace.locale) };
    const yes = (label: string, quiet: boolean) => (
        <Button type="button" size="sm" variant={quiet ? 'outline' : 'default'} loading={running(run, 'decide', 'yes')} disabled={busy} onClick={() => run.mutate({ do: 'decide', answer: 'yes' })}>
            {label}
        </Button>
    );
    if (doubt.answered) {
        return (
            <Callout tone="neutral" action={yes(t('productFeed.doubt.change'), true)}>
                {t(kind === 'fewer' ? 'productFeed.doubt.answeredFewer' : 'productFeed.doubt.answeredPrices', n)}
            </Callout>
        );
    }
    return (
        <Callout
            tone="warning"
            title={t(`productFeed.doubt.${kind}`, n)}
            action={
                <>
                    {yes(t(kind === 'fewer' ? 'productFeed.doubt.fewerYes' : 'productFeed.doubt.pricesYes'), false)}
                    <Button type="button" size="sm" variant="outline" loading={running(run, 'decide', 'no')} disabled={busy} onClick={() => run.mutate({ do: 'decide', answer: 'no' })}>
                        {t('productFeed.doubt.no')}
                    </Button>
                </>
            }
        >
            {doubt.examples.length > 0 ? (
                <ul className="igr:tabular-nums">
                    {doubt.examples.map((example) => (
                        <li key={example.name}>
                            {t('productFeed.doubt.example', {
                                name: example.name,
                                from: formatMoney(example.from, example.from_currency, workspace.locale),
                                to: formatMoney(example.to, example.to_currency, workspace.locale),
                            })}
                        </li>
                    ))}
                </ul>
            ) : null}
            <p>{t(kind === 'fewer' ? 'productFeed.doubt.fewerBody' : 'productFeed.doubt.pricesBody', n)}</p>
        </Callout>
    );
}
