import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { LucideIcon } from 'lucide-react';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useTemplatePreview } from './api';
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
    const preview = useTemplatePreview(workspace.id, templateKey, seen);
    const html = preview.data?.html ?? null;
    return (
        <div ref={box} className="igr:relative igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted/40" style={{ height: THUMB_HEIGHT }}>
            {html ? (
                <div role="img" aria-label={t('onsite.gallery.thumbAria', { name })} className="igr:pointer-events-none igr:select-none" inert>
                    <PagePreviewFrame device="desktop" virtualWidth={1024} height={THUMB_HEIGHT} srcDoc={html} sandbox={LIVE_PREVIEW_SANDBOX} title={t('onsite.gallery.thumbAria', { name })} />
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
