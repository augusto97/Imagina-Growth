import { CircleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';

/** No cargó lo que va aquí (0.81.0): se dice en una línea, con «Reintentar», en vez de quedarse cargando o decir que no hay. */
export function LoadFailed({ text, onRetry, className }: { text: string; onRetry: () => void; className?: string }) {
    const { t } = useTranslation();
    return (
        <p role="alert" className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-0.5 igr:text-support igr:text-muted-foreground', className)}>
            <CircleAlert className="igr:size-4 igr:shrink-0 igr:text-destructive-icon" aria-hidden />
            {text}
            <button
                type="button"
                onClick={onRetry}
                className="igr:rounded-sm igr:py-1 igr:font-medium igr:text-primary igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
            >
                {t('common.retry')}
            </button>
        </p>
    );
}
