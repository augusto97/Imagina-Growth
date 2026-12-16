import { Menu, Search, ShoppingBag, User } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import type { Banner } from './api';

/*
 * La tienda de ejemplo con el banner encima (0.61.0): arriba de la página o dentro de «Mi cuenta», en el escritorio
 * (960 px) o en el celular (390 px). Es la misma escena en la galería, en la lista (achicada con `ScaleToFit`) y en la
 * vista previa del editor. Los colores son los que pinta la tienda (`bannerColors`); el resto, una tienda neutra.
 */

export const SCENE_WIDTH = { desktop: 960, mobile: 390 } as const;
export type SceneDevice = keyof typeof SCENE_WIDTH;

export interface BannerSceneProps {
    placement: Banner['placement'];
    /** El texto ya lleno con los datos de ejemplo, o null si con esta sesión el banner no se muestra. */
    text: string | null;
    /** El texto del botón como lo pinta la tienda (`sceneCta`), o null si no lo muestra. */
    cta: string | null;
    colors: { background: string; color: string };
    device: SceneDevice;
    business: string;
    /** Lo que dice el hueco cuando el banner no se muestra (sin sesión y sin texto público). */
    hiddenLabel?: string;
}

function Bar({ w, className }: { w: string; className?: string }) {
    return <span className={cn('igr:block igr:h-2.5 igr:rounded-full igr:bg-slate-200', className)} style={{ width: w }} />;
}

/**
 * El banner como lo pinta la tienda (`igr-w-commerce.js`, clase `.bn`): el texto y el enlace del botón en una franja
 * centrada que se parte en dos renglones si no cabe. Arriba va pegado al borde con la «×» para cerrarlo; en Mi cuenta, en
 * una caja redondeada.
 */
export function BannerStrip({ text, cta, colors, inset }: { text: string; cta: string | null; colors: { background: string; color: string }; inset: boolean }) {
    return (
        <div
            data-testid="banner-strip"
            className={cn(
                'igr:relative igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:text-center igr:text-[15px] igr:leading-normal',
                inset ? 'igr:rounded-[10px]' : 'igr:pr-[52px]',
            )}
            style={colors}
        >
            <span className="igr:min-w-0 igr:break-words">{text}</span>
            {cta ? <span className="igr:font-bold igr:underline igr:underline-offset-2">{cta}</span> : null}
            {!inset ? (
                <span aria-hidden className="igr:absolute igr:top-1/2 igr:right-2 igr:-translate-y-1/2 igr:px-2.5 igr:text-[22px] igr:leading-none">
                    ×
                </span>
            ) : null}
        </div>
    );
}

function Hidden({ label, inset }: { label: string; inset: boolean }) {
    return (
        <div
            className={cn(
                'igr:flex igr:items-center igr:justify-center igr:border-2 igr:border-dashed igr:border-slate-300 igr:bg-slate-50 igr:px-4 igr:text-center igr:text-[13px] igr:font-medium igr:text-slate-500',
                inset ? 'igr:rounded-xl igr:py-4' : 'igr:py-2.5',
            )}
        >
            {label}
        </div>
    );
}

export function BannerScene({ placement, text, cta, colors, device, business, hiddenLabel }: BannerSceneProps) {
    const { t } = useTranslation();
    const mobile = device === 'mobile';
    const banner = (inset: boolean) =>
        text !== null ? <BannerStrip text={text} cta={cta} colors={colors} inset={inset} /> : hiddenLabel ? <Hidden label={hiddenLabel} inset={inset} /> : null;
    const nav = t('onsiteCommerce.banners.scene.nav', { returnObjects: true }) as string[];
    const accountNav = t('onsiteCommerce.banners.scene.accountNav', { returnObjects: true }) as string[];

    return (
        <div className="igr:min-h-full igr:bg-white igr:font-sans igr:text-slate-900" style={{ width: SCENE_WIDTH[device] }}>
            {placement === 'top' ? banner(false) : null}
            <header className={cn('igr:flex igr:items-center igr:gap-6 igr:border-b igr:border-slate-200', mobile ? 'igr:h-14 igr:px-4' : 'igr:h-16 igr:px-8')}>
                {mobile ? <Menu className="igr:size-5 igr:text-slate-600" /> : null}
                <span className={cn('igr:truncate igr:font-bold igr:tracking-tight', mobile ? 'igr:flex-1 igr:text-[16px]' : 'igr:text-[18px]')}>{business}</span>
                {!mobile ? (
                    <nav className="igr:flex igr:gap-6 igr:text-[14px] igr:text-slate-600">
                        {nav.map((item) => (
                            <span key={item}>{item}</span>
                        ))}
                    </nav>
                ) : null}
                <span className={cn('igr:flex igr:items-center igr:gap-4 igr:text-slate-600', !mobile && 'igr:ml-auto')}>
                    {!mobile ? <Search className="igr:size-[18px]" /> : null}
                    <User className="igr:size-[18px]" />
                    <span className="igr:relative">
                        <ShoppingBag className="igr:size-[18px]" />
                        <span className="igr:absolute igr:-top-1.5 igr:-right-2 igr:grid igr:size-4 igr:place-items-center igr:rounded-full igr:bg-slate-900 igr:text-[9px] igr:font-bold igr:text-white">2</span>
                    </span>
                </span>
            </header>
            {placement === 'top' ? (
                <main className={mobile ? 'igr:space-y-5 igr:p-4' : 'igr:space-y-8 igr:px-8 igr:py-8'}>
                    <section className={cn('igr:flex igr:items-center igr:gap-6 igr:rounded-2xl igr:bg-slate-100', mobile ? 'igr:p-5' : 'igr:p-10')}>
                        <div className="igr:flex-1 igr:space-y-3">
                            <Bar w="70%" className="igr:h-5 igr:bg-slate-300" />
                            <Bar w="50%" />
                            <span className="igr:mt-4 igr:inline-block igr:rounded-lg igr:bg-slate-900 igr:px-4 igr:py-2 igr:text-[13px] igr:font-semibold igr:text-white">{t('onsiteCommerce.banners.scene.shop')}</span>
                        </div>
                        {!mobile ? <span className="igr:aspect-[4/3] igr:w-72 igr:rounded-xl igr:bg-slate-200" /> : null}
                    </section>
                    <section>
                        <p className={cn('igr:mb-3 igr:font-semibold', mobile ? 'igr:text-[15px]' : 'igr:text-[17px]')}>{t('onsiteCommerce.banners.scene.news')}</p>
                        <div className={cn('igr:grid igr:gap-4', mobile ? 'igr:grid-cols-2' : 'igr:grid-cols-4')}>
                            {[0, 1, 2, 3].map((i) => (
                                <div key={i} className="igr:space-y-2">
                                    <span className="igr:block igr:aspect-square igr:rounded-xl igr:bg-slate-100" />
                                    <Bar w="85%" />
                                    <Bar w="40%" className="igr:bg-slate-300" />
                                </div>
                            ))}
                        </div>
                    </section>
                </main>
            ) : (
                <main className={mobile ? 'igr:space-y-4 igr:p-4' : 'igr:px-8 igr:py-8'}>
                    <p className={cn('igr:font-bold igr:tracking-tight', mobile ? 'igr:text-[20px]' : 'igr:mb-6 igr:text-[26px]')}>{t('onsiteCommerce.banners.scene.account')}</p>
                    <div className={mobile ? 'igr:space-y-4' : 'igr:grid igr:grid-cols-[200px_minmax(0,1fr)] igr:gap-8'}>
                        <nav className={cn('igr:text-[14px] igr:text-slate-600', mobile ? 'igr:flex igr:gap-2 igr:overflow-hidden' : 'igr:space-y-1')}>
                            {accountNav.map((item, i) => (
                                <span
                                    key={item}
                                    className={cn(
                                        'igr:block igr:shrink-0 igr:rounded-lg igr:px-3 igr:py-2',
                                        i === 2 ? 'igr:bg-slate-100 igr:font-semibold igr:text-slate-900' : '',
                                        mobile && 'igr:border igr:border-slate-200 igr:py-1.5',
                                    )}
                                >
                                    {item}
                                </span>
                            ))}
                        </nav>
                        <div className="igr:space-y-4">
                            {banner(true)}
                            <p className="igr:text-[16px] igr:font-semibold">{t('onsiteCommerce.banners.scene.rewards')}</p>
                            {[0, 1, 2].map((i) => (
                                <div key={i} className="igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:border-slate-200 igr:p-4">
                                    <span className="igr:size-10 igr:shrink-0 igr:rounded-lg igr:bg-slate-100" />
                                    <span className="igr:flex-1 igr:space-y-2">
                                        <Bar w="60%" />
                                        <Bar w="35%" className="igr:bg-slate-100" />
                                    </span>
                                    <span className="igr:h-8 igr:w-20 igr:rounded-lg igr:bg-slate-100" />
                                </div>
                            ))}
                        </div>
                    </div>
                </main>
            )}
        </div>
    );
}
