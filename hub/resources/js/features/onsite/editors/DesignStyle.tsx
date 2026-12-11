import { ImageUp, Trash2 } from 'lucide-react';
import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input } from '@/components/ui/input';
import { errorMessage } from '@/features/contacts/errors';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useUploadWidgetImage } from '../api';
import { STYLE_SHAPES, STYLES, imageProblem, styleOf, styleOldSites } from '../design';
import type { OnsiteOptions, WidgetDesign, WidgetStyle } from '../types';
import { Field } from './fields';

/*
 * Estilos de diseño e imagen subida (0.34.0, revisión de módulos W11). El estilo cambia la forma (cuadro, botón y
 * campos) con los colores de abajo; la vista previa de la derecha lo pinta igual que la tienda.
 */

/** Cuatro estilos para elegir con una muestra de cada uno, con los colores del widget. */
export function StylePicker({ design, onChange, options, siteId }: { design: WidgetDesign; onChange: (style: WidgetStyle) => void; options?: OnsiteOptions; siteId?: string | null }) {
    const { t } = useTranslation();
    const current = styleOf(design);
    const old = styleOldSites(options, siteId ?? null, current);
    const { theme } = design;
    return (
        <div className="igr:space-y-2">
            <fieldset>
                <legend className="igr:mb-1.5 igr:text-[13px] igr:font-medium">{t('onsite.editor.design.style')}</legend>
                <div role="radiogroup" aria-label={t('onsite.editor.design.style')} className="igr:grid igr:grid-cols-2 igr:gap-2 igr:sm:grid-cols-4">
                    {STYLES.map((style) => {
                        const shape = STYLE_SHAPES[style];
                        const on = style === current;
                        return (
                            <button
                                key={style}
                                type="button"
                                role="radio"
                                aria-checked={on}
                                onClick={() => onChange(style)}
                                className={cn(
                                    'igr:flex igr:flex-col igr:items-stretch igr:gap-1.5 igr:rounded-lg igr:border igr:p-2 igr:text-left igr:transition-colors igr:focus-visible:outline-2 igr:focus-visible:outline-primary',
                                    on ? 'igr:border-primary igr:bg-primary/5' : 'igr:hover:border-primary/40',
                                )}
                            >
                                <span
                                    aria-hidden
                                    className="igr:flex igr:h-16 igr:flex-col igr:justify-end igr:gap-1 igr:overflow-hidden igr:p-2"
                                    style={{
                                        background: theme.background,
                                        borderRadius: Math.min(shape.box, 16),
                                        border: '1px solid rgba(0,0,0,.08)',
                                        borderTop: shape.band ? `4px solid ${theme.accent}` : undefined,
                                        boxShadow: shape.shadow ? '0 4px 10px rgba(0,0,0,.12)' : 'none',
                                    }}
                                >
                                    <span className="igr:h-1.5 igr:w-3/4 igr:rounded-full" style={{ background: theme.text, opacity: 0.7 }} />
                                    <span
                                        className="igr:flex igr:h-4 igr:items-center igr:justify-center igr:text-[8px] igr:font-bold"
                                        style={{ background: theme.accent, color: theme.accent_text, borderRadius: Math.min(shape.button, 999), textTransform: shape.upper ? 'uppercase' : 'none' }}
                                    >
                                        {t('onsite.editor.design.styleSample')}
                                    </span>
                                </span>
                                <span className="igr:text-[12px] igr:font-medium">{t(`onsite.editor.design.styles.${style}`)}</span>
                            </button>
                        );
                    })}
                </div>
            </fieldset>
            <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.editor.design.styleHelp')}</p>
            {old ? (
                <Callout tone="info" title={t('onsite.editor.design.styleOld.title', { version: old.plugin })} action={<PluginDownloadButton size="sm" />}>
                    <p>{t('onsite.editor.design.styleOld.body', { count: old.sites.length, sites: old.sites.map((s) => s.name).join(', ') })}</p>
                </Callout>
            ) : null}
        </div>
    );
}

/** La imagen del widget: un enlace https o una subida desde el computador (el hub la reduce y le quita los metadatos). */
export function ImageField({ value, onChange, widgetId, canUpload }: { value: string | null | undefined; onChange: (url: string | null) => void; widgetId?: string; canUpload: boolean }) {
    const { t } = useTranslation();
    return (
        <Field label={t('onsite.editor.design.image')} help={t('onsite.editor.design.imageHelp')} className="igr:sm:col-span-2">
            {(id) => (
                <div className="igr:space-y-2">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <Input id={id} type="url" className="igr:min-w-0 igr:flex-1" value={value ?? ''} placeholder="https://" onChange={(e) => onChange(e.target.value || null)} />
                        {canUpload && widgetId ? <UploadButton widgetId={widgetId} onUploaded={onChange} /> : null}
                        {value ? (
                            <Button type="button" variant="ghost" size="icon" aria-label={t('onsite.editor.design.imageRemove')} onClick={() => onChange(null)}>
                                <Trash2 aria-hidden />
                            </Button>
                        ) : null}
                    </div>
                    {value && /^https?:\/\//i.test(value) ? <img src={value} alt="" className="igr:h-16 igr:w-28 igr:rounded-md igr:border igr:object-cover" /> : null}
                </div>
            )}
        </Field>
    );
}

/**
 * La foto de una opción del quiz (0.34.0, W12): enlace o subida, en una línea debajo de la opción. Con fotos, el quiz
 * muestra las opciones en tarjetas.
 */
export function OptionImage({ value, onChange, label, widgetId, canUpload }: { value: string | undefined; onChange: (url: string | undefined) => void; label: string; widgetId?: string; canUpload: boolean }) {
    const { t } = useTranslation();
    return (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
            {value && /^https?:\/\//i.test(value) ? <img src={value} alt="" className="igr:size-9 igr:rounded igr:border igr:object-cover" /> : null}
            <Input type="url" className="igr:min-w-0 igr:flex-1" value={value ?? ''} placeholder="https://" aria-label={label} onChange={(e) => onChange(e.target.value || undefined)} />
            {canUpload && widgetId ? <UploadButton widgetId={widgetId} onUploaded={onChange} /> : null}
            {value ? (
                <Button type="button" variant="ghost" size="icon" aria-label={t('onsite.editor.design.imageRemove')} onClick={() => onChange(undefined)}>
                    <Trash2 aria-hidden />
                </Button>
            ) : null}
        </div>
    );
}

function UploadButton({ widgetId, onUploaded }: { widgetId: string; onUploaded: (url: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const upload = useUploadWidgetImage(workspace.id, widgetId);
    const input = useRef<HTMLInputElement>(null);
    const pick = (file: File | undefined) => {
        if (!file) return;
        const problem = imageProblem(file);
        if (problem) {
            toast.error(t(`onsite.editor.design.imageProblem.${problem}`));
            return;
        }
        upload.mutate(file, {
            onSuccess: (r) => {
                onUploaded(r.url);
                toast.success(t('onsite.editor.design.uploaded'));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    };
    return (
        <>
            <input
                ref={input}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="igr:sr-only"
                tabIndex={-1}
                aria-label={t('onsite.editor.design.upload')}
                onChange={(e) => {
                    pick(e.target.files?.[0]);
                    e.target.value = '';
                }}
            />
            <Button type="button" variant="outline" size="sm" loading={upload.isPending} onClick={() => input.current?.click()}>
                <ImageUp aria-hidden />
                {upload.isPending ? t('onsite.editor.design.uploading') : t('onsite.editor.design.upload')}
            </Button>
        </>
    );
}
