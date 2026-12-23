import { CircleHelp } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { Tooltip } from './tooltip';

/**
 * La ayuda corta «?» de cada métrica (rediseño v2 §7). Se abre al pasar el puntero, con el teclado, con un clic o con un toque
 * (0.84.0), y un lector de pantalla la lee sin abrirla. El ícono mide 14 px y se puede tocar en 24, y en 40 con el dedo. `label`
 * nombra lo que explica («Cómo se calcula Ventas»).
 */
export function HelpTip({ content, label, className }: { content: ReactNode; label?: string; className?: string }) {
    const { t } = useTranslation();
    return (
        <Tooltip content={content} press>
            <button
                type="button"
                aria-label={label ?? t('ui.help')}
                aria-description={typeof content === 'string' ? content : undefined}
                className={cn(
                    'igr:relative igr:inline-flex igr:shrink-0 igr:cursor-help igr:rounded-full igr:text-muted-foreground igr:transition-colors igr:after:absolute igr:after:-inset-[5px] igr:hover:text-foreground igr:pointer-coarse:after:-inset-[13px]',
                    className,
                )}
            >
                <CircleHelp className="igr:size-3.5" aria-hidden />
            </button>
        </Tooltip>
    );
}
