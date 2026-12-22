import { Download } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { downloadUrl } from './api';

/** La copia de los datos de una persona: el PDF que se le entrega y, si la pide para otro sistema, el archivo técnico. */
export function DownloadLinks({ ws, id }: { ws: string; id: string }) {
    const { t } = useTranslation();
    return (
        <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2">
            <Button variant="outline" size="sm" asChild>
                <a href={downloadUrl(ws, id, 'pdf')} download>
                    <Download />
                    {t('privacy.requests.downloadPdf')}
                </a>
            </Button>
            <Button variant="ghost" size="sm" asChild>
                <a href={downloadUrl(ws, id, 'json')} download>
                    {t('privacy.requests.download')}
                </a>
            </Button>
        </span>
    );
}
