import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { LucideIcon } from 'lucide-react';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { readableOn } from '@/lib/brand';
import { useTemplatePreview } from './api';
import { useAudience } from './audience';
import { previewPage } from './livePreview';
import { LIVE_PREVIEW_SANDBOX } from './LivePreview';
import { StoreScene } from './StorePreview';
import type { WidgetContent, WidgetDesign, WidgetKind, WidgetTheme } from './types';

/** Alto de la miniatura en la tarjeta de la galería. */
export const THUMB_HEIGHT = 132;

/**
 * La miniatura real de una plantilla (0.34.0, revisión de módulos W11): el widget que crearía «Usar», pintado por el hub
 * con los mismos paquetes del plugin y escalado a la tarjeta. Se pide solo cuando la tarjeta se ve (la galería puede
 * tener una docena) y no se puede tocar: es una imagen, la vista previa que se usa está en el editor. Sin los paquetes
 * en el servidor, o en el chat de la web, queda el ícono de siempre.
 */
export function TemplateThumb({ templateKey, name, icon }: { templateKey: string; name: string; icon: LucideIcon }) {
    // Los de conversión en la tienda (0.55.0) no tienen vista previa del hub (`not_available`): se pintan aquí.
    if (templateKey === 'web_chat') return <ChatThumb name={name} />;
    return templateKey in STORE_THUMBS ? <StoreThumb templateKey={templateKey} name={name} /> : <HubThumb templateKey={templateKey} name={name} icon={icon} />;
}

function HubThumb({ templateKey, name, icon: Icon }: { templateKey: string; name: string; icon: LucideIcon }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const box = useRef<HTMLDivElement>(null);
    const [seen, setSeen] = useState(typeof IntersectionObserver === 'undefined');
    useEffect(() => {
        const el = box.current;
        if (seen || !el) return;
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((e) => e.isIntersecting)) {
                setSeen(true);
                observer.disconnect();
            }
        });
        observer.observe(el);
        return () => observer.disconnect();
    }, [seen]);
    const audience = useAudience();
    const preview = useTemplatePreview(workspace.id, templateKey, seen, previewPage(audience));
    const html = preview.data?.html ?? null;
    const label = t(audience.store ? 'onsite.gallery.thumbAria' : 'onsite.gallery.thumbAriaWeb', { name });
    return (
        <div ref={box} className="igr:relative igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted/40" style={{ height: THUMB_HEIGHT }}>
            {html ? (
                <div role="img" aria-label={label} className="igr:pointer-events-none igr:select-none" inert>
                    <PagePreviewFrame device="desktop" virtualWidth={1024} height={THUMB_HEIGHT} srcDoc={html} sandbox={LIVE_PREVIEW_SANDBOX} title={label} />
                </div>
            ) : preview.isPending && seen ? (
                <Skeleton className="igr:size-full" />
            ) : (
                <div className="igr:flex igr:size-full igr:items-center igr:justify-center igr:text-brand-soft-foreground" data-thumb="icon">
                    <span className="igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-xl igr:bg-brand-soft">
                        <Icon className="igr:size-5" aria-hidden />
                    </span>
                </div>
            )}
        </div>
    );
}

/** Los colores de fábrica de las miniaturas de conversión: la barra oscura con acento amarillo; las tarjetas, claras. */
const STORE_THUMB_THEMES: Record<'bar' | 'card', WidgetTheme> = {
    bar: { background: '#111827', text: '#FFFFFF', accent: '#FACC15', accent_text: '#111827' },
    card: { background: '#FFFFFF', text: '#111827', accent: '#4F46E5', accent_text: '#FFFFFF' },
};

/** Qué pinta cada plantilla de conversión (las llaves de `WidgetTemplates` en el hub). */
const STORE_THUMBS: Record<string, { kind: WidgetKind; mode?: WidgetContent['mode'] }> = {
    free_shipping_progress: { kind: 'store_bar', mode: 'free_shipping' },
    ships_today: { kind: 'store_bar', mode: 'ships_today' },
    countdown_bar: { kind: 'store_bar', mode: 'countdown' },
    sticky_buy: { kind: 'sticky_buy' },
    cart_suggest: { kind: 'cart_suggest' },
    popularity: { kind: 'popularity' },
};

/**
 * La miniatura de una plantilla de conversión (0.55.0): la ficha de ejemplo de `StorePreview` en chico, con los textos de
 * fábrica y cifras de ejemplo. Es una imagen, como las del hub: la vista previa que se usa está en el editor.
 */
function StoreThumb({ templateKey, name }: { templateKey: string; name: string }) {
    const { t } = useTranslation();
    const scene = STORE_THUMBS[templateKey];
    if (!scene) return null;
    const mode = scene.mode ?? 'free_shipping';
    const content = {
        mode,
        text: scene.kind === 'popularity' ? t('onsite.store.popularity.defaults.sold_30d') : t(`onsite.store.bar.defaults.${mode}.text`),
        cta: scene.kind === 'cart_suggest' ? t('onsite.store.preview.add') : t('onsite.store.preview.addToCart'),
        title: t('onsite.store.preview.suggestTitle'),
        show_price: true,
        limit: 2,
        min: 5,
    } as WidgetContent;
    const design: WidgetDesign = { position: 'top', theme: scene.kind === 'store_bar' ? STORE_THUMB_THEMES.bar : STORE_THUMB_THEMES.card };
    return (
        <div role="img" aria-label={t('onsite.gallery.thumbAria', { name })} data-thumb="store" className="igr:pointer-events-none igr:relative igr:select-none igr:overflow-hidden igr:rounded-lg igr:border" style={{ height: THUMB_HEIGHT }}>
            <div aria-hidden className="igr:h-full">
                <StoreScene kind={scene.kind} design={design} content={content} endsAt={null} mobile={false} compact />
            </div>
        </div>
    );
}

/**
 * La miniatura del chat de la web (0.61.0): el hub no la pinta, y el ícono solo no decía nada. Una página cualquiera con el
 * chat abierto abajo a la derecha: la cabecera en el color de la marca, el saludo, las sugerencias y la caja para escribir.
 */
function ChatThumb({ name }: { name: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { store } = useAudience();
    const color = workspace.brand_kit?.color && /^#[0-9a-f]{6}$/i.test(workspace.brand_kit.color) ? workspace.brand_kit.color : '#4F46E5';
    const suggestions = (t('onsite.editor.webChat.defaults.suggestions', { returnObjects: true }) as string[]).slice(0, 2);
    return (
        <div
            role="img"
            aria-label={t(store ? 'onsite.gallery.thumbAria' : 'onsite.gallery.thumbAriaWeb', { name })}
            data-thumb="chat"
            className="igr:pointer-events-none igr:relative igr:select-none igr:overflow-hidden igr:rounded-lg igr:border igr:bg-white"
            style={{ height: THUMB_HEIGHT }}
        >
            <div aria-hidden className="igr:space-y-2 igr:p-3">
                <div className="igr:flex igr:items-center igr:justify-between">
                    <span className="igr:h-1.5 igr:w-16 igr:rounded-full igr:bg-slate-300" />
                    <span className="igr:flex igr:gap-1.5">
                        <span className="igr:h-1 igr:w-5 igr:rounded-full igr:bg-slate-200" />
                        <span className="igr:h-1 igr:w-5 igr:rounded-full igr:bg-slate-200" />
                        <span className="igr:h-1 igr:w-5 igr:rounded-full igr:bg-slate-200" />
                    </span>
                </div>
                <span className="igr:block igr:h-2.5 igr:w-2/5 igr:rounded-full igr:bg-slate-300" />
                <span className="igr:block igr:h-1.5 igr:w-1/3 igr:rounded-full igr:bg-slate-200" />
                <span className="igr:block igr:h-1.5 igr:w-1/4 igr:rounded-full igr:bg-slate-200" />
                <span className="igr:block igr:h-4 igr:w-16 igr:rounded igr:bg-slate-800" />
            </div>
            <div aria-hidden className="igr:absolute igr:right-2 igr:bottom-2 igr:w-[46%] igr:overflow-hidden igr:rounded-lg igr:border igr:bg-white igr:shadow-md">
                <div className="igr:flex igr:items-center igr:gap-1 igr:px-2 igr:py-1" style={{ background: color, color: readableOn(color) }}>
                    <span className="igr:size-2.5 igr:rounded-full igr:bg-current igr:opacity-60" />
                    <span className="igr:truncate igr:text-[7px] igr:font-semibold">{workspace.name}</span>
                </div>
                <div className="igr:space-y-1 igr:p-1.5 igr:text-[6.5px] igr:leading-tight igr:text-slate-800">
                    <p className="igr:w-fit igr:max-w-[90%] igr:rounded-md igr:rounded-tl-sm igr:bg-slate-100 igr:px-1.5 igr:py-1">{t('onsite.gallery.chatGreeting')}</p>
                    {suggestions.map((text) => (
                        <p key={text} className="igr:ml-auto igr:w-fit igr:max-w-[90%] igr:truncate igr:rounded-full igr:border igr:px-1.5 igr:py-0.5" style={{ borderColor: color, color }}>
                            {text}
                        </p>
                    ))}
                    <p className="igr:rounded-md igr:border igr:px-1.5 igr:py-1 igr:text-slate-400">{t('onsite.gallery.chatInput')}</p>
                </div>
            </div>
        </div>
    );
}

