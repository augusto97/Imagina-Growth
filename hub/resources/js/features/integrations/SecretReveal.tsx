import { Check, Copy, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { copyText } from '@/components/ui/copy-field';

/** Un secreto que se muestra una sola vez, con botón de copiar y aviso. */
export function SecretReveal({ label, value }: { label: string; value: string }) {
    const { t } = useTranslation();
    const [copied, setCopied] = useState(false);
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-support igr:font-medium">{label}</p>
            <div className="igr:flex igr:items-center igr:gap-2">
                <code data-testid="secret-value" className="igr:min-w-0 igr:flex-1 igr:truncate igr:rounded-md igr:bg-muted igr:px-2.5 igr:py-2 igr:font-mono igr:text-caption">
                    {value}
                </code>
                <Button
                    variant="outline"
                    onClick={() =>
                        void copyText(value).then((ok) => {
                            if (ok) setCopied(true);
                        })
                    }
                >
                    {copied ? <Check aria-hidden /> : <Copy aria-hidden />}
                    {copied ? t('integrations.copied') : t('integrations.copy')}
                </Button>
            </div>
            <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-warning">
                <TriangleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                {t('integrations.shownOnce')}
            </p>
        </div>
    );
}
