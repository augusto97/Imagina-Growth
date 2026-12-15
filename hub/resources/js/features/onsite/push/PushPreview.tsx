import { BellRing, ChevronDown, Globe, ImageIcon, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DeviceFrame } from '@/components/ui/device-frame';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { brandInitial, readableOn } from '@/lib/brand';
import { formatMoney } from '@/lib/format';
import { BRAND_FALLBACK } from '@/features/onsite/waButton';
import { NOTIFICATION_LIMITS, notificationSample, samplePrice, type PushPrompt } from './push';

/*
 * Vistas previas de los avisos del navegador (0.57.0): la tarjeta que el plugin pinta en el carrito, el botón de
 * «Avísame en este navegador» y el aviso como llega en Android y en la computadora. Los pinta el panel con datos de
 * ejemplo (el paquete `igr-push.js` vive en la tienda); el color es el del kit de marca del negocio, como los widgets.
 */

export type NotificationDevice = 'android' | 'desktop';

/** Las variables de ejemplo para llenar los textos con Liquid (`{{ producto.nombre }}`, `{{ tienda.nombre }}`…). */
export function usePushSampleVars(): Record<string, string> {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const price = samplePrice(workspace.currency);
    const money = (n: number) => formatMoney(n, workspace.currency, workspace.locale);
    return {
        'tienda.nombre': workspace.name,
        'contacto.nombre': t('webPush.sample.customer'),
        'contacto.first_name': t('webPush.sample.customer'),
        'producto.nombre': t('webPush.sample.product'),
        'producto.precio': money(Math.round(price * 0.85)),
        'producto.precio_anterior': money(price),
        'carrito.total': money(price * 2),
    };
}

/** El color de lo que ve el cliente final: el del kit de marca o el de respaldo, con su texto legible. */
function useAccent(): { bg: string; fg: string } {
    const { workspace } = useWorkspace();
    const bg = workspace.brand_kit?.color ?? BRAND_FALLBACK;
    return { bg, fg: readableOn(bg) };
}

/** El aviso del sistema con el título y el texto ya llenos (la vista previa no inventa más que los datos de ejemplo). */
export function NotificationPreview({ title, body, device, image = false }: { title: string; body: string; device: NotificationDevice; image?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const accent = useAccent();
    const initial = brandInitial(workspace.name) ?? '·';
    const icon = (
        <span aria-hidden className="igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-lg igr:text-[15px] igr:font-semibold" style={{ background: accent.bg, color: accent.fg }}>
            {initial}
        </span>
    );
    const picture = image ? (
        <span role="img" aria-label={t('webPush.preview.image')} className="igr:mt-2 igr:grid igr:h-24 igr:place-items-center igr:rounded-lg igr:bg-muted igr:text-muted-foreground">
            <ImageIcon className="igr:size-5" aria-hidden />
        </span>
    ) : null;

    if (device === 'android') {
        return (
            <div data-push-notification="android" className="igr:rounded-2xl igr:bg-muted/70 igr:p-3">
                <div className="igr:rounded-xl igr:bg-card igr:p-3 igr:shadow-sm">
                    <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        <Globe className="igr:size-3.5" aria-hidden />
                        <span className="igr:truncate">
                            {t('webPush.preview.browser')} · {t('webPush.preview.host')} · {t('webPush.preview.now')}
                        </span>
                        <ChevronDown className="igr:ml-auto igr:size-3.5 igr:shrink-0" aria-hidden />
                    </p>
                    <div className="igr:mt-1.5 igr:flex igr:items-start igr:gap-3">
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:text-support igr:font-semibold igr:break-words igr:text-foreground">{title}</p>
                            <p className="igr:text-support igr:break-words igr:text-muted-foreground">{body}</p>
                        </div>
                        {icon}
                    </div>
                    {picture}
                    <p className="igr:mt-2.5 igr:text-caption igr:font-semibold igr:text-primary">{t('webPush.preview.off')}</p>
                </div>
            </div>
        );
    }

    return (
        <div data-push-notification="desktop" className="igr:rounded-2xl igr:bg-muted/70 igr:p-3">
            <div className="igr:ml-auto igr:max-w-sm igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:shadow-md">
                <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                    <Globe className="igr:size-3.5" aria-hidden />
                    {t('webPush.preview.browser')}
                    <X className="igr:ml-auto igr:size-3.5" aria-hidden />
                </p>
                <div className="igr:mt-2 igr:flex igr:items-start igr:gap-3">
                    {icon}
                    <div className="igr:min-w-0 igr:flex-1">
                        <p className="igr:text-support igr:font-semibold igr:break-words igr:text-foreground">{title}</p>
                        <p className="igr:text-support igr:break-words igr:text-muted-foreground">{body}</p>
                        <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('webPush.preview.host')}</p>
                    </div>
                </div>
                {picture}
                <div className="igr:mt-3 igr:grid igr:grid-cols-2 igr:gap-2 igr:text-center igr:text-caption igr:font-medium">
                    <span className="igr:rounded-md igr:bg-muted igr:px-2 igr:py-1.5">{t('webPush.preview.off')}</span>
                    <span className="igr:rounded-md igr:bg-muted igr:px-2 igr:py-1.5">{t('webPush.preview.settings')}</span>
                </div>
            </div>
        </div>
    );
}

/**
 * El aviso con datos de ejemplo y el selector Android / computadora. `title` y `body` van con sus variables Liquid: aquí
 * se llenan y se recortan a lo que cabe en el aviso (60 y 140), como el hub.
 */
export function NotificationPreviewPanel({ title, body, image = false, limits = NOTIFICATION_LIMITS }: { title: string; body: string; image?: boolean; limits?: { title: number; body: number } }) {
    const { t } = useTranslation();
    const vars = usePushSampleVars();
    const [device, setDevice] = useState<NotificationDevice>('android');
    const sample = notificationSample(title, body, vars, limits);
    return (
        <div className="igr:space-y-2">
            <SegmentedControl
                size="sm"
                label={t('webPush.preview.device')}
                value={device}
                onChange={setDevice}
                options={(['android', 'desktop'] as const).map((d) => ({ value: d, label: t(`webPush.preview.devices.${d}`) }))}
            />
            <div role="group" aria-label={t('webPush.preview.notificationLabel', { device: t(`webPush.preview.devices.${device}`) })}>
                <NotificationPreview title={sample.title} body={sample.body} device={device} image={image} />
            </div>
        </div>
    );
}

export type StoreScene = 'cart' | 'watch';

/** La tienda de ejemplo en un celular: el carrito con la tarjeta o la ficha agotada con «Avísame en este navegador». */
export function StorePushPreview({ scene, prompt }: { scene: StoreScene; prompt: PushPrompt }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const accent = useAccent();
    const price = samplePrice(workspace.currency);
    const money = (n: number) => formatMoney(n, workspace.currency, workspace.locale);
    const line = (key: number) => (
        <div key={key} className="igr:flex igr:items-center igr:gap-2.5" aria-hidden>
            <span className="igr:size-11 igr:shrink-0 igr:rounded-md igr:bg-slate-200" />
            <span className="igr:flex-1 igr:space-y-1.5">
                <span className="igr:block igr:h-2.5 igr:w-3/4 igr:rounded igr:bg-slate-200" />
                <span className="igr:block igr:h-2.5 igr:w-1/3 igr:rounded igr:bg-slate-100" />
            </span>
        </div>
    );

    return (
        <DeviceFrame device="mobile" label={t('webPush.preview.storeLabel')} url={t('webPush.preview.host')} height={400}>
            <div className="igr:min-h-full igr:bg-white igr:p-4 igr:text-slate-900">
                {scene === 'cart' ? (
                    <>
                        <p className="igr:text-[16px] igr:font-semibold">{t('webPush.preview.cartPage')}</p>
                        <div className="igr:mt-3 igr:space-y-3">{[0, 1].map(line)}</div>
                        <p className="igr:mt-4 igr:flex igr:justify-between igr:border-t igr:border-slate-200 igr:pt-3 igr:text-[13px]">
                            <span>{t('webPush.preview.subtotal')}</span>
                            <span className="igr:font-semibold igr:tabular-nums">{money(price * 2)}</span>
                        </p>
                        <div data-push-card className="igr:mt-4 igr:flex igr:gap-3 igr:rounded-xl igr:border igr:border-slate-200 igr:bg-white igr:p-3 igr:shadow-sm">
                            <span className="igr:grid igr:size-8 igr:shrink-0 igr:place-items-center igr:rounded-full" style={{ background: `${accent.bg}1a`, color: accent.bg }} aria-hidden>
                                <BellRing className="igr:size-4" />
                            </span>
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-[14px] igr:font-semibold igr:break-words">{prompt.title}</p>
                                <p className="igr:mt-0.5 igr:text-[12.5px] igr:leading-snug igr:break-words igr:text-slate-600">{prompt.body}</p>
                                <div className="igr:mt-2.5 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                    <span className="igr:rounded-md igr:px-3 igr:py-1.5 igr:text-[12.5px] igr:font-semibold" style={{ background: accent.bg, color: accent.fg }}>
                                        {prompt.accept}
                                    </span>
                                    <span className="igr:px-1.5 igr:py-1.5 igr:text-[12.5px] igr:text-slate-600">{prompt.dismiss}</span>
                                </div>
                            </div>
                        </div>
                        <span className="igr:mt-4 igr:block igr:rounded-md igr:py-2.5 igr:text-center igr:text-[13px] igr:font-semibold igr:bg-slate-900 igr:text-white" aria-hidden>
                            {t('webPush.preview.checkout')}
                        </span>
                    </>
                ) : (
                    <>
                        <span className="igr:block igr:aspect-square igr:w-full igr:rounded-lg igr:bg-slate-100" aria-hidden />
                        <p className="igr:mt-3 igr:text-[16px] igr:font-semibold">{t('webPush.sample.product')}</p>
                        <p className="igr:flex igr:items-center igr:gap-2 igr:text-[13px]">
                            <span className="igr:font-semibold igr:tabular-nums">{money(price)}</span>
                            <span className="igr:rounded-full igr:bg-slate-100 igr:px-2 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-slate-700">{t('webPush.preview.outOfStock')}</span>
                        </p>
                        <div data-push-watch className="igr:mt-3 igr:rounded-xl igr:border igr:border-slate-200 igr:p-3">
                            <p className="igr:text-[13px] igr:font-semibold">{t('webPush.preview.watchTitle')}</p>
                            <div className="igr:mt-2 igr:flex igr:gap-2">
                                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:rounded-md igr:border igr:border-slate-300 igr:px-2 igr:py-1.5 igr:text-[12px] igr:text-slate-400">
                                    {t('webPush.preview.watchContact')}
                                </span>
                                <span className="igr:rounded-md igr:bg-slate-900 igr:px-3 igr:py-1.5 igr:text-[12px] igr:font-semibold igr:text-white">{t('webPush.preview.watchSend')}</span>
                            </div>
                            <p className="igr:my-1.5 igr:text-center igr:text-[11px] igr:text-slate-500">{t('webPush.preview.watchOr')}</p>
                            <span
                                className="igr:flex igr:items-center igr:justify-center igr:gap-1.5 igr:rounded-md igr:px-3 igr:py-2 igr:text-[12.5px] igr:font-semibold"
                                style={{ background: accent.bg, color: accent.fg }}
                            >
                                <BellRing className="igr:size-3.5" aria-hidden />
                                {t('webPush.preview.watchBrowser')}
                            </span>
                        </div>
                    </>
                )}
            </div>
        </DeviceFrame>
    );
}
