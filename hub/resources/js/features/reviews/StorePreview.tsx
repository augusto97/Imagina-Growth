import { Monitor, Smartphone } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { SegmentedControl } from '@/components/ui/segmented';
import { useWorkspace } from '@/hooks/useWorkspace';
import { readableOn } from '@/lib/brand';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { ratingRows, type PreviewReview } from './overview';
import type { ReviewSummary, SurveyKind } from './types';

export interface WidgetPreviewData {
    avg: number | null;
    count: number;
    distribution: ReviewSummary['reviews']['distribution'];
    withMedia: number;
    reviews: PreviewReview[];
}

/** Estrellas del sitio: llenas en ámbar oscuro y vacías en gris, como `stars()` de tracker/widgets/lib/dom.ts. */
function SiteStars({ value, size = 14 }: { value: number; size?: number }) {
    const pct = Math.max(0, Math.min(100, (value / 5) * 100));
    return (
        <span aria-hidden className="igr:relative igr:inline-block igr:leading-none igr:tracking-[1px] igr:text-[#d1d5db]" style={{ fontSize: size }}>
            ★★★★★
            <span className="igr:absolute igr:inset-y-0 igr:left-0 igr:overflow-hidden igr:whitespace-nowrap igr:text-[#b45309]" style={{ width: `${pct}%` }}>
                ★★★★★
            </span>
        </span>
    );
}

/** Un número con coma decimal como lo escribe el widget («4,3»). */
function siteDecimal(n: number): string {
    return n.toFixed(1).replace('.', ',');
}

/**
 * La sección de reseñas de la ficha del producto (0.61.0) como la pinta `tracker/widgets/reviews.ts`: el promedio con la
 * distribución, «Lo que dicen los clientes» (si está prendido), «Escribir reseña» (si está prendido), los filtros y las
 * reseñas con sus fotos y la respuesta de la tienda. Los textos son los del sitio.
 */
export function ReviewsWidgetPreview({ data, aiSummary, write, device }: { data: WidgetPreviewData; aiSummary: boolean; write: boolean; device: PreviewDevice }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const mobile = device === 'mobile';
    const rows = ratingRows(data.distribution);
    const avg = data.avg ?? 0;
    return (
        <DeviceFrame device={device} label={t('reviews.preview.region')} url={t('reviews.preview.productUrl')} height={mobile ? 660 : 700}>
            <div
                className="igr:min-h-full igr:bg-white igr:text-[14px] igr:leading-normal igr:text-[#111827]"
                style={{ fontFamily: 'system-ui, -apple-system, Segoe UI, Roboto, sans-serif' }}
                data-testid="reviews-widget-preview"
            >
                <div className="igr:flex igr:items-center igr:justify-between igr:border-b igr:border-[#e5e7eb] igr:px-4 igr:py-3">
                    <span className="igr:truncate igr:text-[14px] igr:font-bold">{workspace.name}</span>
                    <span className="igr:h-2 igr:w-16 igr:rounded igr:bg-[#e5e7eb]" aria-hidden />
                </div>
                <div className={cn('igr:p-4', !mobile && 'igr:px-6')}>
                    <div className="igr:mb-4 igr:flex igr:items-center igr:gap-3" aria-hidden>
                        <div className="igr:size-14 igr:shrink-0 igr:rounded-lg igr:bg-[#f3f4f6]" />
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:truncate igr:text-[15px] igr:font-semibold">{t('reviews.preview.product')}</p>
                            <span className="igr:inline-flex igr:items-center igr:gap-1">
                                <SiteStars value={avg} size={13} />
                                <span className="igr:text-[13px] igr:text-[#4b5563]">({data.count})</span>
                            </span>
                        </div>
                    </div>

                    <section className="igr:border-t igr:border-[#e5e7eb] igr:pt-4">
                        <h2 className="igr:mb-3 igr:text-[17px] igr:font-bold">{t('reviews.preview.sectionTitle')}</h2>
                        <div className="igr:mb-4 igr:flex igr:flex-wrap igr:items-center igr:gap-x-8 igr:gap-y-3">
                            <div>
                                <p className="igr:text-[32px] igr:leading-none igr:font-bold">{siteDecimal(avg)}</p>
                                <span className="igr:mt-1 igr:inline-flex igr:items-center igr:gap-1">
                                    <SiteStars value={avg} />
                                    <span className="igr:text-[13px] igr:text-[#4b5563]">({data.count})</span>
                                </span>
                            </div>
                            <div className="igr:grid igr:gap-0.5 igr:text-[13px]">
                                {rows.map((r) => (
                                    <div key={r.stars} className="igr:grid igr:grid-cols-[32px_minmax(0,120px)_auto] igr:items-center igr:gap-2 igr:px-1.5 igr:py-0.5">
                                        <span>{r.stars} ★</span>
                                        <span className="igr:h-2 igr:overflow-hidden igr:rounded igr:bg-[#e5e7eb]">
                                            <i className="igr:block igr:h-full igr:bg-[#b45309]" style={{ width: `${Math.round(r.share * 100)}%` }} />
                                        </span>
                                        <span>{r.count}</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                        {aiSummary ? (
                            <div className="igr:mb-4 igr:rounded-xl igr:border igr:border-[#e5e7eb] igr:bg-[#f9fafb] igr:p-3.5" data-testid="preview-ai-summary">
                                <h3 className="igr:mb-1 igr:text-[14px] igr:font-semibold">{t('reviews.preview.aiTitle')}</h3>
                                <p className="igr:text-[13.5px]">{t('reviews.preview.aiText')}</p>
                                <p className="igr:mt-1 igr:text-[13.5px]">
                                    <strong>{t('reviews.preview.aiPositives')}</strong>
                                    {t('reviews.preview.aiPositivesList')}
                                </p>
                                <p className="igr:mt-1 igr:text-[13.5px]">
                                    <strong>{t('reviews.preview.aiNegatives')}</strong>
                                    {t('reviews.preview.aiNegativesList')}
                                </p>
                                <p className="igr:mt-1 igr:text-[12.5px] igr:text-[#4b5563]">{t('reviews.preview.aiFoot', { count: Math.max(data.count, 3) })}</p>
                            </div>
                        ) : null}
                        {write ? (
                            <p className="igr:mb-4">
                                <span className="igr:font-medium igr:text-[#1d4ed8] igr:underline" data-testid="preview-write">
                                    {t('reviews.preview.write')}
                                </span>
                            </p>
                        ) : null}
                        <div className="igr:mb-2 igr:flex igr:flex-wrap igr:gap-2 igr:text-[13px]">
                            <span className="igr:rounded-md igr:border igr:border-[#d1d5db] igr:bg-[#f3f4f6] igr:px-3 igr:py-1.5 igr:font-semibold">{t('reviews.preview.all')}</span>
                            {data.withMedia > 0 ? (
                                <span className="igr:rounded-md igr:border igr:border-[#d1d5db] igr:px-3 igr:py-1.5">{t('reviews.preview.withPhotos', { count: data.withMedia })}</span>
                            ) : null}
                        </div>
                        <ul>
                            {data.reviews.map((r) => (
                                <li key={r.id} className="igr:border-t igr:border-[#e5e7eb] igr:py-3.5">
                                    <SiteStars value={r.rating} />
                                    {r.title ? <h3 className="igr:mt-1.5 igr:mb-1 igr:text-[14.5px] igr:font-semibold">{r.title}</h3> : null}
                                    <p className="igr:text-[13px] igr:text-[#4b5563]">
                                        {r.author ?? t('reviews.preview.customer')}
                                        {r.date ? ` · ${formatDate(r.date, workspace.locale, workspace.timezone)}` : ''}
                                        {r.verified ? <span className="igr:font-semibold igr:text-[#047857]">{` · ✓ ${t('reviews.preview.verified')}`}</span> : null}
                                    </p>
                                    {r.body ? <p className="igr:mt-1">{r.body}</p> : null}
                                    {r.media.length > 0 ? (
                                        <div className="igr:my-2 igr:flex igr:flex-wrap igr:gap-2">
                                            {r.media.slice(0, 4).map((src) => (
                                                <img key={src} src={src} alt="" className="igr:size-[72px] igr:rounded-lg igr:bg-[#f3f4f6] igr:object-cover" loading="lazy" decoding="async" />
                                            ))}
                                        </div>
                                    ) : null}
                                    {r.reply ? (
                                        <p className="igr:mt-2 igr:border-l-[3px] igr:border-[#9ca3af] igr:bg-[#f9fafb] igr:px-3 igr:py-2 igr:text-[13.5px]">
                                            <strong>{t('reviews.preview.reply')}</strong>
                                            {r.reply}
                                        </p>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    </section>
                </div>
            </div>
        </DeviceFrame>
    );
}

/** Reseñas de ejemplo para la vista previa cuando la tienda todavía no tiene (con la insignia «Ejemplo»). */
export function useExampleWidget(): WidgetPreviewData {
    const { t } = useTranslation();
    const today = new Date();
    const daysAgo = (n: number) => new Date(today.getTime() - n * 86_400_000).toISOString();
    return {
        avg: 4.6,
        count: 28,
        distribution: { '5': 20, '4': 5, '3': 2, '2': 1, '1': 0 },
        withMedia: 9,
        reviews: [
            {
                id: 'ex1',
                rating: 5,
                title: t('reviews.example.r1Title'),
                body: t('reviews.example.r1Body'),
                author: t('reviews.example.r1Author'),
                verified: true,
                date: daysAgo(3),
                media: [],
                reply: null,
            },
            {
                id: 'ex2',
                rating: 4,
                title: t('reviews.example.r2Title'),
                body: t('reviews.example.r2Body'),
                author: t('reviews.example.r2Author'),
                verified: true,
                date: daysAgo(9),
                media: [],
                reply: t('reviews.example.r2Reply'),
            },
        ],
    };
}

/** El encabezado de una vista previa con el selector de computador o celular. */
export function PreviewShell({
    title,
    description,
    badge,
    device,
    onDevice,
    children,
    toolbar,
}: {
    title: string;
    description?: ReactNode;
    badge?: string;
    device: PreviewDevice;
    onDevice: (d: PreviewDevice) => void;
    children: ReactNode;
    toolbar?: ReactNode;
}) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-3">
            <div>
                <p className="igr:flex igr:items-center igr:gap-2 igr:text-[13px] igr:font-semibold">
                    {title}
                    {badge ? <Badge variant="outline">{badge}</Badge> : null}
                </p>
                {description ? <p className="igr:mt-0.5 igr:text-xs igr:text-muted-foreground">{description}</p> : null}
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                {toolbar ?? <span />}
                <SegmentedControl<PreviewDevice>
                    size="sm"
                    iconOnly
                    label={t('reviews.preview.device')}
                    value={device}
                    onChange={onDevice}
                    options={[
                        { value: 'desktop', label: t('reviews.preview.desktop'), icon: Monitor },
                        { value: 'mobile', label: t('reviews.preview.mobile'), icon: Smartphone },
                    ]}
                />
            </div>
            {children}
        </div>
    );
}

/** Con su propio estado de dispositivo: para usarla de un solo golpe en un panel lateral. */
export function ReviewsWidgetAside({
    title,
    description,
    badge,
    data,
    aiSummary,
    write,
}: {
    title: string;
    description?: ReactNode;
    badge?: string;
    data: WidgetPreviewData;
    aiSummary: boolean;
    write: boolean;
}) {
    const [device, setDevice] = useState<PreviewDevice>('desktop');
    return (
        <PreviewShell title={title} description={description} badge={badge} device={device} onDevice={setDevice}>
            <ReviewsWidgetPreview data={data} aiSummary={aiSummary} write={write} device={device} />
        </PreviewShell>
    );
}

export type SurveyView = 'question' | 'thanks';

/**
 * La página de la encuesta (resources/views/surveys/nps.blade.php) como la ve el cliente: la pregunta, la escala del 0 al
 * 10 (o del 1 al 5), los extremos, el comentario opcional y «Enviar mi respuesta»; o la página de gracias.
 */
export function SurveyPagePreview({
    kind,
    question,
    commentLabel,
    thanks,
    view,
    device,
}: {
    kind: SurveyKind;
    question: string;
    commentLabel: string;
    thanks: string;
    view: SurveyView;
    device: PreviewDevice;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const accent = workspace.brand_kit?.color ?? '#2563eb';
    const ink = readableOn(accent);
    const mobile = device === 'mobile';
    const scale = kind === 'nps' ? Array.from({ length: 11 }, (_, i) => i) : [1, 2, 3, 4, 5];
    const picked = kind === 'nps' ? 9 : 4;
    return (
        <DeviceFrame device={device} label={t('reviews.preview.surveyRegion')} url={`${window.location.host}/r/nps/…`} height={mobile ? 560 : 420}>
            <div
                className="igr:min-h-full igr:bg-[#f6f7f9] igr:px-4 igr:py-5 igr:text-[15px] igr:leading-normal igr:text-[#111827]"
                style={{ fontFamily: 'system-ui, -apple-system, Segoe UI, Roboto, sans-serif' }}
                data-testid="survey-preview"
            >
                <div className={cn('igr:mx-auto', !mobile && 'igr:max-w-[480px]')}>
                    <p className="igr:mb-3 igr:text-[14px] igr:font-bold igr:text-[#6b7280]">{workspace.name}</p>
                    <div className="igr:rounded-2xl igr:border igr:border-[#e5e7eb] igr:bg-white igr:p-5">
                        {view === 'thanks' ? (
                            <>
                                <h1 className="igr:text-[20px] igr:leading-tight igr:font-bold">{thanks.trim() !== '' ? thanks : t('reviews.preview.thanksFallback')}</h1>
                                <p className="igr:mt-1.5 igr:text-[14px] igr:text-[#6b7280]">{t('reviews.preview.closePage')}</p>
                            </>
                        ) : (
                            <>
                                <h1 className="igr:text-[18px] igr:leading-tight igr:font-bold">{question.trim() !== '' ? question : t('reviews.preview.questionFallback')}</h1>
                                <div className={cn('igr:mt-3.5 igr:mb-1.5 igr:grid igr:gap-1.5', kind === 'nps' ? (mobile ? 'igr:grid-cols-6' : 'igr:grid-cols-11') : 'igr:grid-cols-5')}>
                                    {scale.map((n) => (
                                        <span
                                            key={n}
                                            className="igr:flex igr:min-h-10 igr:items-center igr:justify-center igr:rounded-[10px] igr:border igr:border-[#e5e7eb] igr:text-[14px] igr:font-semibold"
                                            style={n === picked ? { background: accent, color: ink, borderColor: accent } : undefined}
                                        >
                                            {n}
                                        </span>
                                    ))}
                                </div>
                                <div className="igr:flex igr:justify-between igr:text-[12.5px] igr:text-[#6b7280]">
                                    <span>{t(kind === 'nps' ? 'reviews.preview.npsLow' : 'reviews.preview.csatLow')}</span>
                                    <span>{t(kind === 'nps' ? 'reviews.preview.npsHigh' : 'reviews.preview.csatHigh')}</span>
                                </div>
                                {commentLabel.trim() !== '' ? (
                                    <>
                                        <p className="igr:mt-4 igr:mb-1.5 igr:text-[14px] igr:font-semibold">
                                            {commentLabel} <span className="igr:font-normal igr:text-[#6b7280]">{t('reviews.preview.optional')}</span>
                                        </p>
                                        <div className="igr:h-16 igr:rounded-[10px] igr:border igr:border-[#e5e7eb]" aria-hidden />
                                    </>
                                ) : null}
                                <span
                                    className="igr:mt-4 igr:flex igr:min-h-11 igr:items-center igr:justify-center igr:rounded-[10px] igr:text-[15px] igr:font-semibold"
                                    style={{ background: accent, color: ink }}
                                >
                                    {t('reviews.preview.send')}
                                </span>
                            </>
                        )}
                    </div>
                    <p className="igr:mt-3 igr:text-center igr:text-[12px] igr:text-[#6b7280]">{t('reviews.preview.secureForm', { brand: workspace.name })}</p>
                </div>
            </div>
        </DeviceFrame>
    );
}
