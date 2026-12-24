import { ArrowLeft, ArrowRight, ExternalLink } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { Trans, useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { FileField } from '@/components/ui/file-field';
import { Input } from '@/components/ui/input';
import { TOUCH_LINE } from '@/components/ui/touch';
import { cn } from '@/lib/cn';
import { isApiError } from '@/lib/api';
import { type FeedRun, running } from './api';
import type { ProductFeedState } from './types';

/** Los que se pueden leer (`Feed\Reader`), también comprimidos. */
const ACCEPT = '.xml,.atom,.rss,.csv,.tsv,.txt,.zip,.gz';
const TIENDANUBE_HELP = 'https://ayuda.tiendanube.com/es_CO/como-configurar-el-feed-de-productos-para-google-shopping';

/**
 * «¿Dónde están tus productos?» (0.95.0): el enlace del archivo que la tienda ya le manda a Google, o el archivo. En Shopify se propone la lista de la
 * tienda; en las demás se dice dónde está. Nada cambia hasta ver la muestra y decir que sí.
 */
export function SourceForm({ state, run, start = 'url', onBack }: { state: ProductFeedState; run: FeedRun; start?: 'url' | 'file'; onBack?: () => void }) {
    const { t } = useTranslation();
    const { platform, suggested_url: suggested } = state;
    const [typing, setTyping] = useState(suggested === null || start === 'file' || onBack !== undefined);
    const [way, setWay] = useState(start);
    const [url, setUrl] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const failed = run.isError && isApiError(run.error) ? run.error : null;
    const back = onBack ? (
        <Button type="button" variant="ghost" onClick={onBack}>
            <ArrowLeft aria-hidden />
            {t('productFeed.use.back')}
        </Button>
    ) : null;

    if (suggested !== null && !typing) {
        return (
            <div className="igr:space-y-3">
                <p className="igr:text-support igr:text-muted-foreground">{t('productFeed.source.shopify')}</p>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button type="button" loading={running(run, 'look')} onClick={() => run.mutate({ do: 'look', url: suggested })}>
                        {t('productFeed.source.shopifyLook')}
                        <ArrowRight aria-hidden />
                    </Button>
                    <Button type="button" variant="ghost" onClick={() => setTyping(true)}>
                        {t('productFeed.source.shopifyOther')}
                    </Button>
                </div>
            </div>
        );
    }

    if (way === 'file') {
        return (
            <form
                noValidate
                className="igr:space-y-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (file) run.mutate({ do: 'upload', file });
                }}
            >
                <Field label={t('productFeed.source.file')} hint={t('productFeed.source.fileHelp')} error={failed?.fieldErrors.file}>
                    {(field) => <FileField id={field.id} file={file} accept={ACCEPT} onChange={setFile} />}
                </Field>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button type="submit" disabled={file === null} loading={running(run, 'upload')}>
                        {t('productFeed.source.upload')}
                        <ArrowRight aria-hidden />
                    </Button>
                    <Button type="button" variant="ghost" onClick={() => setWay('url')}>
                        {t('productFeed.source.haveLink')}
                    </Button>
                    {back}
                </div>
            </form>
        );
    }

    return (
        <form
            noValidate
            className="igr:space-y-3"
            onSubmit={(e) => {
                e.preventDefault();
                run.mutate({ do: 'look', url });
            }}
        >
            <Where platform={platform} />
            <Field label={t('productFeed.source.link')} hint={t('productFeed.source.privacy')} error={failed?.fieldErrors.url}>
                {(field) => (
                    <Input
                        {...field}
                        value={url}
                        onChange={(e) => setUrl(e.target.value)}
                        placeholder={t('productFeed.source.linkPlaceholder')}
                        type="url"
                        inputMode="url"
                        autoComplete="off"
                        autoCapitalize="none"
                        autoCorrect="off"
                        spellCheck={false}
                        maxLength={2048}
                    />
                )}
            </Field>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="submit" loading={running(run, 'look')}>
                    {t('productFeed.source.look')}
                    <ArrowRight aria-hidden />
                </Button>
                <Button type="button" variant="ghost" onClick={() => setWay('file')}>
                    {t('productFeed.source.haveFile')}
                </Button>
                {back}
            </div>
        </form>
    );
}

/** Dónde está el enlace en su plataforma. Lo que no hemos comprobado no se afirma: ahí va el paso general. */
function Where({ platform }: { platform: string }) {
    const { t } = useTranslation();
    const text = 'igr:text-support igr:text-muted-foreground';
    if (platform === 'shopify') return <p className={text}>{t('productFeed.source.shopifyHelp')}</p>;
    if (platform !== 'tiendanube') return <p className={text}>{t('productFeed.source.general')}</p>;
    const step = (key: string): ReactNode => <Trans i18nKey={`productFeed.source.${key}`} components={{ b: <strong className="igr:font-medium igr:text-foreground" /> }} />;
    return (
        <div className={cn('igr:space-y-2', text)}>
            <ol className="igr:list-decimal igr:space-y-1 igr:pl-5">
                <li>{step('tiendanube1')}</li>
                <li>{step('tiendanube2')}</li>
            </ol>
            <p>
                {t('productFeed.source.tiendanubePrice')}{' '}
                <a href={TIENDANUBE_HELP} target="_blank" rel="noopener noreferrer" className={cn('igr:inline-flex igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:underline-offset-2 igr:hover:underline', TOUCH_LINE)}>
                    {t('productFeed.source.tiendanubeHelp')}
                    <ExternalLink className="igr:size-3.5" aria-hidden />
                </a>
            </p>
        </div>
    );
}
