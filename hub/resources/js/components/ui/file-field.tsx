import { FileUp } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';

/**
 * Elegir un archivo (0.84.0): el control del navegador sale en el idioma del equipo y sin el acabado de los demás campos. Este dice qué
 * archivo quedó; el `<input>` sigue ahí para el teclado y el lector de pantalla. Ponle su `<Label htmlFor>`.
 */
export function FileField({
    id,
    file,
    accept,
    disabled,
    className,
    onChange,
}: {
    id: string;
    file: File | null;
    accept?: string;
    disabled?: boolean;
    className?: string;
    onChange: (file: File | null) => void;
}) {
    const { t } = useTranslation();
    return (
        <label
            className={cn(
                'igr:flex igr:min-h-12 igr:cursor-pointer igr:items-center igr:gap-2 igr:rounded-lg igr:border igr:border-dashed igr:border-border-strong igr:px-3 igr:text-support igr:transition-colors igr:hover:bg-accent/50 igr:focus-within:border-primary igr:focus-within:ring-2 igr:focus-within:ring-primary/30 igr:has-disabled:cursor-not-allowed igr:has-disabled:opacity-60',
                className,
            )}
        >
            <FileUp className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <span className={cn('igr:min-w-0 igr:truncate', !file && 'igr:text-muted-foreground')}>{file?.name ?? t('common.chooseFile')}</span>
            <input id={id} type="file" accept={accept} disabled={disabled} className="igr:sr-only" onChange={(e) => onChange(e.target.files?.[0] ?? null)} />
        </label>
    );
}
