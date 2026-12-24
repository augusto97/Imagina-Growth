import { FileDown } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { quotePdfUrl } from './api';

/** «Ver el PDF», en otra pestaña. Nunca con `noreferrer`: el hub reconoce la sesión por la página desde donde se abre y respondería 401. */
export function PdfItem({ quote }: { quote: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <DropdownMenuItem asChild>
            <a href={quotePdfUrl(workspace.id, quote)} target="_blank" rel="noopener">
                <FileDown aria-hidden />
                {t('salesQuotes.do.pdf')}
            </a>
        </DropdownMenuItem>
    );
}
