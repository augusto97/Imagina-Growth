import { ChevronRight, Mail, MousePointerClick } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';

/*
 * La ruta de lo elegido debajo de la barra del lienzo (0.63.0): «Correo › Sección › Columna › Texto». Al pasar el mouse
 * por el correo casi siempre cae en el texto, que llena su columna; con la ruta se elige la sección o la columna que lo
 * contiene con un clic, y «Correo» vuelve al estilo de todo el correo.
 */

export interface PathItem {
    /** El `cid` del componente de GrapesJS. */
    id: string;
    label: string;
}

export function SelectionPath({ items, onPick, onRoot }: { items: PathItem[]; onPick: (id: string) => void; onRoot: () => void }) {
    const { t } = useTranslation();
    return (
        <nav aria-label={t('templates.editor.path.label')} className="igr:flex igr:h-9 igr:shrink-0 igr:items-center igr:gap-0.5 igr:overflow-x-auto igr:border-b igr:bg-muted/30 igr:px-2 igr:text-caption igr:sm:px-3">
            <button
                type="button"
                onClick={onRoot}
                aria-current={items.length === 0 ? 'true' : undefined}
                className={cn(
                    'igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1.5 igr:rounded-md igr:px-1.5 igr:py-1 igr:transition-colors',
                    items.length === 0 ? 'igr:font-medium igr:text-foreground' : 'igr:text-muted-foreground igr:hover:bg-muted igr:hover:text-foreground',
                )}
            >
                <Mail className="igr:size-3.5" aria-hidden />
                {t('templates.editor.path.root')}
            </button>
            {items.map((item, i) => {
                const last = i === items.length - 1;
                return (
                    <span key={item.id} className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-0.5">
                        <ChevronRight className="igr:size-3.5 igr:text-muted-foreground/60" aria-hidden />
                        <button
                            type="button"
                            onClick={() => onPick(item.id)}
                            aria-current={last ? 'true' : undefined}
                            className={cn(
                                'igr:rounded-md igr:px-1.5 igr:py-1 igr:transition-colors',
                                last ? 'igr:bg-brand-soft igr:font-medium igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-muted igr:hover:text-foreground',
                            )}
                        >
                            {item.label}
                        </button>
                    </span>
                );
            })}
            {items.length === 0 ? (
                <span className="igr:ml-2 igr:inline-flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:truncate igr:text-muted-foreground">
                    <MousePointerClick className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    <span className="igr:truncate">{t('templates.editor.path.hint')}</span>
                </span>
            ) : null}
        </nav>
    );
}
