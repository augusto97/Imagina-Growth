import { ChevronDown, ChevronUp, Layers } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { TOUCH_AROUND } from './touch';

/**
 * Una corrida de eventos del sistema plegada (0.19.0, `lib/fold.ts`): «3 eventos del sistema» con un toque para verlos;
 * abierta, los eventos con «Ocultar». `children` son los eventos ya pintados (solo se pintan abiertos).
 */
export function FoldedRow({ count, open, onToggle, children, className }: { count: number; open: boolean; onToggle: () => void; children?: ReactNode; className?: string }) {
    const { t } = useTranslation();
    return (
        <div className={cn('igr:flex igr:flex-col', className)}>
            <div className="igr:flex igr:justify-center igr:py-1">
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded={open}
                    className={cn(
                        'igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-full igr:bg-muted igr:px-2.5 igr:py-1 igr:text-caption igr:font-medium igr:text-muted-foreground igr:outline-none igr:transition-colors igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                        TOUCH_AROUND,
                    )}
                >
                    <Layers className="igr:size-3" aria-hidden />
                    {open ? t('ui.fold.hide') : t('ui.fold.systemEvents', { count })}
                    {open ? <ChevronUp className="igr:size-3" aria-hidden /> : <ChevronDown className="igr:size-3" aria-hidden />}
                </button>
            </div>
            {open ? children : null}
        </div>
    );
}
