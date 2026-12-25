import { ArrowRight, ShoppingBag } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { Site } from '@/api/types';
import { Button } from '@/components/ui/button';
import { CARD_ROW } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useProductFeed } from './api';
import { PRODUCTS_ANCHOR } from './ProductsCard';

/** Lo que sigue al conectar una tienda (0.95.0): traer sus productos. Una fila de la lista de pasos; se quita sola cuando ya están. */
export function ProductsStep({ site, onLeave }: { site: Pick<Site, 'id' | 'can'>; /** Al irse a la página de la web: cerrar la ventana donde está. */ onLeave?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const on = useCan('manageSites') && site.can.includes('product_feed');
    const { data } = useProductFeed(workspace.id, site.id, on);
    if (!on || !data?.shop || data.feed !== null) return null;
    return (
        <li className={cn(CARD_ROW, 'igr:flex-wrap')}>
            <IconTile icon={ShoppingBag} tone="amber" size="sm" />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-48">
                <p className="igr:text-support igr:font-medium igr:text-foreground">{t('productFeed.step.title')}</p>
                <p className="igr:text-support igr:text-muted-foreground">{t('productFeed.step.help')}</p>
            </div>
            <div className="igr:max-sm:w-full igr:max-sm:pl-10">
                <Button asChild size="sm" variant="outline">
                    <Link to={`/w/${workspace.id}/sitios/${site.id}#${PRODUCTS_ANCHOR}`} onClick={onLeave}>
                        {t('productFeed.step.action')}
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            </div>
        </li>
    );
}
