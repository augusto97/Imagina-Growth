import { BarChart3, House, MessagesSquare, Users } from 'lucide-react';
import type { CSSProperties } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { brandInitial } from '@/lib/brand';
import { RADII, themeVars, type BrandPalette, type BrandRadius } from '@/lib/brandPalette';
import { cn } from '@/lib/cn';

export interface BrandPreviewProps {
    /** null: los colores de fábrica (manda app.css). */
    palette: BrandPalette | null;
    radius: BrandRadius;
    name: string;
    /** Si el nombre es propio: sin ícono, la marca es su inicial. */
    customName: boolean;
    logoLight: string | null;
    logoDark: string | null;
    icon: string | null;
}

/**
 * La vista previa en vivo de Plataforma → Marca: un trozo del panel (menú, una tarjeta con su campo, botones, insignia
 * y enlace) en claro y en oscuro a la vez, con los tokens que se van a guardar. El modo de cada lado lo pone su clase
 * (`igr-theme-light` o `dark`, app.css) y la marca va en línea (`themeVars`), así no depende del tema del panel.
 */
export function BrandPreview(props: BrandPreviewProps) {
    const { t } = useTranslation();
    return (
        <div className="igr:grid igr:gap-3 igr:2xl:grid-cols-2" data-testid="brand-preview">
            {(['light', 'dark'] as const).map((mode) => (
                <figure key={mode} className="igr:min-w-0 igr:space-y-1.5">
                    <figcaption className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t(`platformBrand.preview.${mode}`)}</figcaption>
                    <PreviewPane mode={mode} {...props} />
                </figure>
            ))}
        </div>
    );
}

function PreviewPane({ mode, palette, radius, name, customName, logoLight, logoDark, icon }: BrandPreviewProps & { mode: 'light' | 'dark' }) {
    const { t } = useTranslation();
    const style = (palette ? themeVars(palette[mode], radius) : { '--radius': RADII[radius] }) as CSSProperties;
    const logo = mode === 'light' ? (logoLight ?? logoDark) : (logoDark ?? logoLight);
    const nav = [
        { key: 'home', Icon: House },
        { key: 'conversations', Icon: MessagesSquare, active: true },
        { key: 'customers', Icon: Users },
        { key: 'results', Icon: BarChart3 },
    ];
    return (
        <div
            className={cn(mode === 'dark' ? 'dark' : 'igr-theme-light', 'igr:overflow-hidden igr:rounded-xl igr:border igr:border-border igr:bg-background igr:text-foreground igr:shadow-xs')}
            style={style}
            data-mode={mode}
            aria-hidden
        >
            <div className="igr:grid igr:grid-cols-[minmax(0,8.5rem)_minmax(0,1fr)]">
                <div className="igr:space-y-3 igr:border-r igr:border-border/70 igr:bg-sidebar igr:p-2.5">
                    <div className="igr:flex igr:h-7 igr:min-w-0 igr:items-center igr:gap-1.5">
                        {logo ? (
                            <img src={logo} alt="" className="igr:h-5 igr:max-w-full igr:object-contain igr:object-left" />
                        ) : (
                            <>
                                <PreviewMark name={name} customName={customName} icon={icon} />
                                <span className="igr:truncate igr:text-caption igr:font-semibold igr:tracking-tight">{name}</span>
                            </>
                        )}
                    </div>
                    <ul className="igr:space-y-0.5">
                        {nav.map(({ key, Icon, active }) => (
                            <li
                                key={key}
                                className={cn(
                                    'igr:flex igr:items-center igr:gap-1.5 igr:rounded-md igr:px-1.5 igr:py-1 igr:text-caption',
                                    active ? 'igr:bg-card igr:font-medium igr:text-foreground igr:shadow-xs' : 'igr:text-muted-foreground',
                                )}
                            >
                                <Icon className={cn('igr:size-3.5 igr:shrink-0', active ? 'igr:text-primary' : null)} />
                                <span className="igr:truncate">{t(`platformBrand.preview.nav.${key}`)}</span>
                                {active ? <span className="igr:ml-auto igr:rounded-full igr:bg-primary igr:px-1.5 igr:text-caption igr:font-semibold igr:leading-4 igr:text-primary-foreground">3</span> : null}
                            </li>
                        ))}
                    </ul>
                </div>
                <div className="igr:min-w-0 igr:space-y-2.5 igr:p-3">
                    <div className="igr:space-y-2.5 igr:rounded-xl igr:border igr:border-border/70 igr:bg-card igr:p-3 igr:shadow-xs">
                        <div className="igr:flex igr:items-start igr:justify-between igr:gap-2">
                            <div className="igr:min-w-0">
                                <p className="igr:truncate igr:text-support igr:font-semibold">{t('platformBrand.preview.cardTitle')}</p>
                                <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{t('platformBrand.preview.cardText')}</p>
                            </div>
                            <Badge variant="brand" className="igr:shrink-0 igr:text-caption">
                                {t('platformBrand.preview.badge')}
                            </Badge>
                        </div>
                        <div className="igr:space-y-1">
                            <span className="igr:text-caption igr:font-medium">{t('platformBrand.preview.field')}</span>
                            <Input
                                readOnly
                                tabIndex={-1}
                                value={t('platformBrand.preview.fieldValue')}
                                className="igr:pointer-events-none igr:h-8 igr:border-ring igr:text-caption igr:ring-4 igr:ring-ring/15 igr:max-sm:text-caption"
                            />
                        </div>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                            <Button type="button" size="sm" tabIndex={-1} className="igr:h-7 igr:px-2.5 igr:text-caption">
                                {t('platformBrand.preview.save')}
                            </Button>
                            <Button type="button" size="sm" variant="soft" tabIndex={-1} className="igr:h-7 igr:px-2.5 igr:text-caption">
                                {t('platformBrand.preview.test')}
                            </Button>
                            <span className="igr:text-caption igr:font-medium igr:text-primary">{t('platformBrand.preview.link')}</span>
                        </div>
                    </div>
                    <div className="igr:hero-surface igr:flex igr:items-center igr:gap-2.5 igr:rounded-xl igr:border igr:border-border/70 igr:p-2.5">
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:text-caption igr:text-muted-foreground">{t('platformBrand.preview.statLabel')}</p>
                            <p className="igr:text-body igr:font-semibold igr:tabular-nums">{t('platformBrand.preview.statValue')}</p>
                        </div>
                        <div className="igr:flex igr:h-8 igr:items-end igr:gap-1" aria-hidden>
                            {[40, 55, 35, 70, 60, 90].map((h, i) => (
                                <span key={i} className={cn('igr:w-1.5 igr:rounded-sm', i === 5 ? 'igr:bg-primary' : 'igr:bg-brand-2/45')} style={{ height: `${h}%` }} />
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}

function PreviewMark({ name, customName, icon }: { name: string; customName: boolean; icon: string | null }) {
    if (icon) return <img src={icon} alt="" className="igr:size-5 igr:shrink-0 igr:rounded-sm igr:object-cover" />;
    if (customName) {
        return (
            <span className="igr:flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-sm igr:bg-primary igr:text-caption igr:font-semibold igr:text-primary-foreground">
                {brandInitial(name) ?? '·'}
            </span>
        );
    }
    return (
        <svg viewBox="0 0 32 32" className="igr:size-5 igr:shrink-0 igr:text-primary-foreground">
            <rect width="32" height="32" rx="8" className="igr:fill-primary" />
            <path d="M9 21.5 14 15l4 3.5 5-7.5" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" />
            <circle cx="23" cy="11" r="2" fill="currentColor" />
        </svg>
    );
}
