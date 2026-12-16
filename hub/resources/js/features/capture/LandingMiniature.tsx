import { Check } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/cn';
import { readableOn } from './model';
import type { LandingTemplate } from './types';

/*
 * La página de captura en chiquito (0.61.0): el diseño, el color, la etiqueta, el título y el botón de verdad, con el
 * formulario a un lado o debajo, pintada a 1024 px para achicarla con `ScaleToFit` en la lista y en la galería de
 * objetivos. No es la página real (esa está en el editor): es su forma, para reconocerla de un vistazo.
 */

export const MINIATURE_WIDTH = 1024;

export interface LandingLook {
    template: LandingTemplate;
    color: string;
    eyebrow: string | null;
    title: string;
    button: string | null;
    /** Hasta tres beneficios; sin ellos, unas líneas grises. */
    benefits?: string[];
    image_src?: string | null;
}

function Lines({ n, light }: { n: number; light?: boolean }) {
    return (
        <span className="igr:block igr:space-y-2.5">
            {Array.from({ length: n }, (_, i) => (
                <span key={i} className={cn('igr:block igr:h-3 igr:rounded-full', light ? 'igr:bg-white/35' : 'igr:bg-slate-200')} style={{ width: `${92 - i * 14}%` }} />
            ))}
        </span>
    );
}

function FormCard({ color, button, wide }: { color: string; button: string; wide?: boolean }) {
    const { t } = useTranslation();
    const fields = [t('capture.miniature.name'), t('capture.miniature.whatsapp'), t('capture.miniature.email')];
    return (
        <span className={cn('igr:block igr:space-y-3 igr:rounded-2xl igr:bg-white igr:p-6 igr:text-slate-900 igr:shadow-xl igr:ring-1 igr:ring-slate-200', wide ? 'igr:w-[440px]' : 'igr:w-[360px]')}>
            {fields.map((f) => (
                <span key={f} className="igr:block igr:space-y-1.5">
                    <span className="igr:block igr:text-[14px] igr:font-medium igr:text-slate-700">{f}</span>
                    <span className="igr:block igr:h-10 igr:rounded-lg igr:border igr:border-slate-300" />
                </span>
            ))}
            <span className="igr:mt-2 igr:flex igr:h-12 igr:items-center igr:justify-center igr:rounded-lg igr:text-[16px] igr:font-semibold" style={{ background: color, color: readableOn(color) }}>
                {button}
            </span>
        </span>
    );
}

function Copy({ look, light }: { look: LandingLook; light?: boolean }) {
    return (
        <span className="igr:block igr:min-w-0 igr:flex-1 igr:space-y-5">
            {look.eyebrow ? (
                <span
                    className={cn('igr:inline-block igr:rounded-full igr:px-3.5 igr:py-1.5 igr:text-[14px] igr:font-semibold', light ? 'igr:bg-white/20 igr:text-white' : '')}
                    style={light ? undefined : { background: `${look.color}1f`, color: look.color }}
                >
                    {look.eyebrow}
                </span>
            ) : null}
            <span className={cn('igr:block igr:text-[44px] igr:leading-[1.1] igr:font-extrabold igr:tracking-tight', light ? 'igr:text-white' : 'igr:text-slate-900')}>{look.title}</span>
            {look.benefits && look.benefits.length > 0 ? (
                <span className="igr:block igr:space-y-2.5">
                    {look.benefits.slice(0, 3).map((b) => (
                        <span key={b} className={cn('igr:flex igr:items-center igr:gap-2.5 igr:text-[17px]', light ? 'igr:text-white/90' : 'igr:text-slate-700')}>
                            <span className="igr:grid igr:size-6 igr:shrink-0 igr:place-items-center igr:rounded-full" style={{ background: light ? 'rgba(255,255,255,.22)' : `${look.color}1f`, color: light ? '#fff' : look.color }}>
                                <Check className="igr:size-4" strokeWidth={3} />
                            </span>
                            {b}
                        </span>
                    ))}
                </span>
            ) : (
                <Lines n={3} light={light} />
            )}
        </span>
    );
}

/** La página entera a 1024 px de ancho: encabezado con el negocio y el diseño elegido. */
export function LandingMiniature({ look, business }: { look: LandingLook; business: string }) {
    const { t } = useTranslation();
    const button = look.button?.trim() || t('capture.miniature.send');
    const header = (light: boolean) => (
        <span className={cn('igr:flex igr:items-center igr:gap-3 igr:px-12 igr:py-6 igr:text-[18px] igr:font-bold', light ? 'igr:text-white' : 'igr:text-slate-900')}>
            <span className="igr:size-9 igr:rounded-xl" style={{ background: light ? 'rgba(255,255,255,.3)' : look.color }} />
            {business}
        </span>
    );
    if (look.template === 'hero') {
        const light = readableOn(look.color) === '#ffffff';
        return (
            <span className="igr:block igr:w-[1024px] igr:bg-slate-50">
                <span className="igr:block igr:pb-16" style={{ background: look.color }}>
                    {header(light)}
                    <span className="igr:flex igr:items-start igr:gap-12 igr:px-12 igr:pt-6">
                        <Copy look={look} light={light} />
                        <FormCard color={look.color} button={button} />
                    </span>
                </span>
                <span className="igr:block igr:px-12 igr:py-10">
                    <Lines n={2} />
                </span>
            </span>
        );
    }
    if (look.template === 'centered') {
        return (
            <span className="igr:block igr:w-[1024px] igr:bg-slate-50 igr:pb-12">
                {header(false)}
                <span className="igr:flex igr:flex-col igr:items-center igr:gap-6 igr:px-24 igr:pt-6 igr:text-center">
                    {look.eyebrow ? (
                        <span className="igr:rounded-full igr:px-3.5 igr:py-1.5 igr:text-[14px] igr:font-semibold" style={{ background: `${look.color}1f`, color: look.color }}>
                            {look.eyebrow}
                        </span>
                    ) : null}
                    <span className="igr:block igr:text-[44px] igr:leading-[1.1] igr:font-extrabold igr:tracking-tight igr:text-slate-900">{look.title}</span>
                    <span className="igr:block igr:w-[60%]">
                        <Lines n={2} />
                    </span>
                    <FormCard color={look.color} button={button} wide />
                </span>
            </span>
        );
    }
    return (
        <span className="igr:block igr:w-[1024px] igr:bg-slate-50 igr:pb-12">
            {header(false)}
            <span className="igr:flex igr:items-start igr:gap-12 igr:px-12 igr:pt-8">
                <span className="igr:block igr:min-w-0 igr:flex-1 igr:space-y-6">
                    <Copy look={look} />
                    {look.image_src ? (
                        <img src={look.image_src} alt="" className="igr:h-40 igr:w-full igr:rounded-2xl igr:object-cover" />
                    ) : null}
                </span>
                <FormCard color={look.color} button={button} />
            </span>
        </span>
    );
}
