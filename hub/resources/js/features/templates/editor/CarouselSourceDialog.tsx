import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { plusTax } from '@/lib/plusTax';
import { useEmailCatalog } from '../api';
import { CAROUSEL_SOURCES, type CarouselChoice, type CarouselSource, DEFAULT_CAROUSEL, canPlaceCarousel, catalogParam, sourceCount } from './carousel';

/*
 * De dónde salen los productos del carrusel del correo (modulos.md M08, 0.34.0). Se abre al soltar el bloque en el
 * lienzo; muestra cuántos hay en cada lista y los productos de hoy de la elegida (`GET templates/catalog`). Al enviar,
 * el correo toma los de ese día: lo que se ve aquí es la muestra. Se monta al abrirse (empieza en las novedades).
 */

export function CarouselSourceDialog({
    open,
    onOpenChange,
    onPick,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onPick: (choice: CarouselChoice, title: string | null) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [choice, setChoice] = useState<CarouselChoice>(DEFAULT_CAROUSEL);
    // El resumen (listas y categorías) sale con cualquier lista; la muestra, con la elegida.
    const param = catalogParam(choice);
    const overview = useEmailCatalog(workspace.id, 'novedades', open);
    const sample = useEmailCatalog(workspace.id, param, open && param !== null);
    const catalog = overview.data;
    const categories = catalog?.categories ?? [];

    const pickSource = (source: string) => {
        const next = source as CarouselSource;
        setChoice(next === 'categoria' ? { source: next, category: categories[0]?.id ?? null } : { source: next });
    };
    const categoryName = choice.source === 'categoria' ? (categories.find((c) => c.id === choice.category)?.name ?? null) : null;
    const products = param !== null && sample.data?.list === param ? sample.data.products : [];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('templates.carousel.title')}</DialogTitle>
                    <DialogDescription>{t('templates.carousel.description')}</DialogDescription>
                </DialogHeader>
                {catalog && !catalog.available ? (
                    <Callout tone="warning" title={t('templates.carousel.noStoreTitle')}>
                        {t('templates.carousel.noStore')}
                    </Callout>
                ) : null}
                <fieldset className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                    <legend className="igr:sr-only">{t('templates.carousel.title')}</legend>
                    {CAROUSEL_SOURCES.filter((s) => s !== 'categoria' || categories.length > 0).map((source) => {
                        const count = sourceCount(catalog, source);
                        return (
                            <ChoiceCard
                                key={source}
                                size="sm"
                                name="igr-carousel-source"
                                value={source}
                                checked={choice.source === source}
                                onChange={pickSource}
                                title={t(`templates.carousel.sources.${source}.title`)}
                                description={
                                    count === null
                                        ? t(`templates.carousel.sources.${source}.help`)
                                        : `${t(`templates.carousel.sources.${source}.help`)} ${t(`templates.carousel.count.${source === 'categoria' ? 'categories' : 'products'}`, { count })}`
                                }
                            />
                        );
                    })}
                </fieldset>
                {choice.source === 'categoria' ? (
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="igr-carousel-category">{t('templates.carousel.category')}</Label>
                        <Select id="igr-carousel-category" value={choice.category ?? ''} onChange={(e) => setChoice({ source: 'categoria', category: e.target.value })}>
                            {categories.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {t('templates.carousel.categoryOption', { name: c.name, count: c.count })}
                                </option>
                            ))}
                        </Select>
                    </div>
                ) : null}
                <section aria-label={t('templates.carousel.sample')} className="igr:space-y-2">
                    <p className="igr:text-support igr:font-medium igr:text-foreground">{t('templates.carousel.sample')}</p>
                    {choice.source === 'para_ti' ? <p className="igr:text-caption igr:text-muted-foreground">{t('templates.carousel.forYouSample')}</p> : null}
                    {sample.isLoading || overview.isLoading ? (
                        <div className="igr:flex igr:gap-3">
                            {[0, 1, 2, 3].map((i) => (
                                <Skeleton key={i} className="igr:h-36 igr:w-28 igr:shrink-0" />
                            ))}
                        </div>
                    ) : products.length === 0 ? (
                        <p className="igr:rounded-lg igr:border igr:border-dashed igr:p-4 igr:text-center igr:text-support igr:text-muted-foreground">
                            {catalog?.available === false ? t('templates.carousel.noStoreShort') : t('templates.carousel.empty')}
                        </p>
                    ) : (
                        <ul className="igr:flex igr:gap-3 igr:overflow-x-auto igr:pb-2" data-testid="carousel-sample">
                            {products.map((p) => (
                                <li key={p.id} className="igr:w-28 igr:shrink-0 igr:text-caption">
                                    {p.image ? (
                                        <img src={p.image} alt="" className="igr:mb-1.5 igr:size-28 igr:rounded-md igr:border igr:object-cover" loading="lazy" />
                                    ) : (
                                        <div className="igr:mb-1.5 igr:size-28 igr:rounded-md igr:border igr:bg-muted" aria-hidden />
                                    )}
                                    <span className="igr:line-clamp-2 igr:font-medium igr:text-foreground">{p.name}</span>
                                    <span className="igr:block igr:text-muted-foreground">
                                        {p.on_sale && p.regular_price ? <s className="igr:mr-1">{formatMoney(p.regular_price, p.currency)}</s> : null}
                                        {plusTax(formatMoney(p.price, p.currency), p.plus_tax, p.price)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>
                        {t('templates.carousel.keepDefault')}
                    </Button>
                    <Button
                        type="button"
                        disabled={!canPlaceCarousel(choice)}
                        onClick={() => {
                            onPick(choice, categoryName);
                            onOpenChange(false);
                        }}
                    >
                        {t('templates.carousel.place')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default CarouselSourceDialog;
