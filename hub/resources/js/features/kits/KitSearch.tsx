import { Search } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/cn';

/**
 * El buscador de oficios (0.89.0): entiende el oficio, quien lo hace y lo que vende («odontología», «barbero», «zapatos»; `searchKits`).
 * Si no hay uno, lo dice y la lista de siempre sigue debajo. `found`: cuántos hay; null sin nada escrito.
 */
export function KitSearch({ value, onChange, found, className }: { value: string; onChange: (query: string) => void; found: number | null; className?: string }) {
    const { t } = useTranslation();
    return (
        <div className={className}>
            <div className="igr:relative">
                <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                <Input type="search" className="igr:pl-9" value={value} onChange={(e) => onChange(e.target.value)} placeholder={t('kits.search.placeholder')} aria-label={t('kits.search.label')} />
            </div>
            <p role="status" className={cn(found === 0 ? 'igr:mt-2 igr:text-support igr:text-muted-foreground' : 'igr:sr-only')}>
                {found === null ? null : found === 0 ? t('kits.search.none', { query: value.trim() }) : t('kits.search.found', { count: found })}
            </p>
        </div>
    );
}
