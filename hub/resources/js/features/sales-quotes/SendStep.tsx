import { Link2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { copyText } from '@/components/ui/copy-field';
import { DeviceFrame } from '@/components/ui/device-frame';
import { ErrorState } from '@/components/ui/misc';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { SheetBody, SheetFooter } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useQuoteLink, useQuotePreview } from './api';
import { useSending } from './sending';
import type { QuoteDetail, SendVia } from './types';
import { WayPicker } from './WayPicker';

/** Antes de mandarla se ve como la va a ver el cliente, en su celular, y por dónde le llega. */
export function SendStep({ quote, onBack, onSent, onShared }: { quote: QuoteDetail; onBack: () => void; onSent: (via: SendVia, quote: QuoteDetail) => void; onShared: (quote: QuoteDetail) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sending = useSending(workspace.id, quote, 'send', onSent);
    const link = useQuoteLink(workspace.id, quote.id);
    const share = () =>
        link.mutate(undefined, {
            onSuccess: (r) => {
                void copyText(r.url).then((ok) => (ok ? toast.success(t('salesQuotes.link.copied'), t('salesQuotes.link.copiedHelp')) : undefined));
                onShared(r.quote);
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    return (
        <>
            <SheetBody>
                <div className="igr:grid igr:gap-6 igr:lg:grid-cols-[20rem_minmax(0,1fr)] igr:lg:gap-8">
                    <section aria-labelledby="quote-preview" className="igr:space-y-2">
                        <h3 id="quote-preview" className="igr:text-support igr:font-medium">
                            {t('salesQuotes.send.preview')}
                        </h3>
                        <QuotePreview quote={quote} />
                    </section>
                    <section className="igr:max-w-lg">
                        <WayPicker sending={sending} quote={quote} />
                    </section>
                </div>
            </SheetBody>
            <SheetFooter className="igr:items-center">
                <Button type="button" variant="ghost" className="igr:mr-auto" onClick={onBack}>
                    {t('salesQuotes.send.back')}
                </Button>
                <Button type="button" variant={sending.way === null && sending.route.data !== undefined ? 'default' : 'outline'} loading={link.isPending} onClick={share}>
                    <Link2 aria-hidden />
                    {t('salesQuotes.link.copy')}
                </Button>
                {sending.way !== null ? (
                    <Button type="button" loading={sending.sending} disabled={sending.long} onClick={sending.go}>
                        {t(sending.way.via === 'email' ? 'salesQuotes.send.goEmail' : 'salesQuotes.send.go')}
                    </Button>
                ) : null}
            </SheetFooter>
        </>
    );
}

/** La página del cliente en un celular. No corre nada: no se puede aceptar ni pagar desde aquí, y no cuenta como abrirla. */
export function QuotePreview({ quote }: { quote: QuoteDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const tall = useMedia('(min-height: 860px) and (min-width: 1024px)');
    const preview = useQuotePreview(workspace.id, quote);
    const [height] = useState(() => (typeof window === 'undefined' ? 480 : Math.max(300, Math.min(480, Math.round(window.innerHeight * 0.52)))));
    if (blockedByError(preview)) return <ErrorState error={preview.error} onRetry={() => void preview.refetch()} />;
    const h = tall ? 560 : height;
    return (
        <DeviceFrame device="mobile" label={t('salesQuotes.send.preview')} height={h}>
            {preview.data === undefined ? <Skeleton className="igr:h-full igr:w-full igr:rounded-none" /> : <PagePreviewFrame device="mobile" title={t('salesQuotes.send.preview')} height={h} srcDoc={preview.data} />}
        </DeviceFrame>
    );
}
