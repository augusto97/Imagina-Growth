import { useTranslation } from 'react-i18next';
import { Skeleton } from '@/components/ui/skeleton';
import { StrategyPreview } from '@/features/strategies/StrategyPreview';
import { EmailMock, PhoneMock, WaBubble } from '@/features/templates/editor/MessageMock';
import type { FixPreviewData } from './fix';

/** Cómo se llama lo que se ve: un mensaje, una ventana de la web o lo que queda funcionando. */
export function previewTitle(preview: FixPreviewData): string {
    return preview.kind === 'widget' ? 'brief.sheet.previewWidget' : preview.kind === 'summary' ? 'brief.sheet.previewSummary' : 'brief.sheet.preview';
}

/** El arreglo como lo verá el cliente (0.89.0): el correo abierto, el WhatsApp en su celular o los mensajes de la estrategia. */
export function FixPreview({ preview, business, base }: { preview: FixPreviewData; business: string; base: string }) {
    if (preview.kind === 'email') return <EmailMock business={business} subject={preview.subject} preheader={preview.preheader} html={preview.html} htmlHeight={380} />;
    if (preview.kind === 'whatsapp') {
        return (
            <PhoneMock business={business} compact>
                <WaBubble body={preview.text ?? ''} footer={preview.footer} buttons={preview.buttons.map((b) => ({ text: b.text, url: b.type === 'URL', call: b.type === 'VOICE_CALL' }))} />
            </PhoneMock>
        );
    }
    return <StrategyPreview preview={preview} base={base} />;
}

/** Mientras la IA escribe no se muestra un texto que va a cambiar en unos segundos. */
export function WritingPreview() {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-3 igr:rounded-xl igr:border igr:bg-card igr:p-4">
            <p role="status" className="igr:text-support igr:text-muted-foreground">
                {t('brief.sheet.writing')}
            </p>
            <div aria-hidden className="igr:space-y-2.5">
                <Skeleton className="igr:h-4 igr:w-3/5" />
                <Skeleton className="igr:h-3 igr:w-full" />
                <Skeleton className="igr:h-3 igr:w-11/12" />
                <Skeleton className="igr:h-3 igr:w-2/3" />
                <Skeleton className="igr:mt-4 igr:h-8 igr:w-32 igr:rounded-md" />
            </div>
        </div>
    );
}
