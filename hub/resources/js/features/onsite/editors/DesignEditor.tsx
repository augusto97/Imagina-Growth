import { Palette } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Select } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useWorkspace } from '@/hooks/useWorkspace';
import { CORNERS, brandTheme, designPositions, hasBackdrop, hasLayout, lookOf, lookOldSites, usesImage, usesStyle, withLook, withStyle, type LookValues } from '../design';

import type { OnsiteOptions, WidgetDesign, WidgetDraft, WidgetKind, WidgetTheme } from '../types';
import { ThemeColors } from './ContentEditor';
import { ImageField, StylePicker } from './DesignStyle';
import { Check, Field, Section } from './fields';
import { VariantPicker } from './Variants';

interface Props {
    kind: WidgetKind;
    draft: WidgetDraft;
    variant: number;
    onVariant: (index: number) => void;
    onChange: (draft: WidgetDraft) => void;
    options?: OnsiteOptions;
    widgetId?: string;
    canManage?: boolean;
}

/**
 * El diseño de un widget en su propia pestaña (0.59.0): colores (con los de tu marca a un clic), posición e imagen, el
 * estilo y sus ajustes finos (esquinas, botón, sombra, franja y mayúsculas) y, con el plugin 0.1.21, el ancho del cuadro,
 * el fondo de la página, la letra y el título centrado. La vista previa de la derecha lo pinta como la tienda.
 */
export function DesignEditor({ kind, draft, variant, onVariant, onChange, options, widgetId, canManage = false }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const current = draft.variants[variant] ?? draft.variants[0];
    if (!current) return null;
    const design = current.design;
    const setDesign = (next: WidgetDesign) => onChange({ ...draft, variants: draft.variants.map((v, i) => (i === variant ? { ...v, design: next } : v)) });
    const patch = (p: Partial<WidgetDesign>) => setDesign({ ...design, ...p });
    const setTheme = (p: Partial<WidgetTheme>) => patch({ theme: { ...design.theme, ...p } });
    const brand = workspace.brand_kit?.color ?? null;
    const positions = designPositions(kind);
    const styled = usesStyle(kind, options);
    const look = lookOf(design);
    const set = <K extends keyof LookValues>(key: K, value: LookValues[K]) => setDesign(withLook(design, key, value));
    const old = lookOldSites(options, draft.site_id, design);
    const modal = hasBackdrop(kind, design);
    // Incrustado, el cuadro toma el ancho de donde lo pongas: no hay tamaño que elegir.
    const sized = kind !== 'embedded_form' && design.display !== 'embedded';

    return (
        <div className="igr:space-y-5">
            <VariantPicker variants={draft.variants} variant={variant} onVariant={onVariant} />

            <Section title={t('onsite.design.colors')}>
                <ThemeColors theme={design.theme} onChange={setTheme} />
                {brand ? (
                    <Button type="button" variant="ghost" size="sm" className="igr:-ml-2" onClick={() => patch({ theme: brandTheme(design.theme, brand) })}>
                        <Palette />
                        {t('onsite.design.useBrand')}
                    </Button>
                ) : null}
            </Section>

            {positions.length > 0 || kind === 'quiz' || hasLayout(kind) ? (
                <Section title={t('onsite.design.place')}>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        {positions.length > 0 ? (
                            <Field label={t('onsite.editor.design.position')}>
                                {(id) => (
                                    <Select id={id} value={design.position ?? positions[0]} onChange={(e) => patch({ position: e.target.value })}>
                                        {positions.map((p) => (
                                            <option key={p} value={p}>
                                                {t(`onsite.editor.design.positions.${p}`)}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </Field>
                        ) : null}
                        {kind === 'quiz' ? (
                            <Field label={t('onsite.editor.design.display')} help={t('onsite.editor.design.displayHelp')}>
                                {(id) => (
                                    <Select id={id} value={design.display ?? 'popup'} onChange={(e) => patch({ display: e.target.value === 'embedded' ? 'embedded' : 'popup' })}>
                                        <option value="popup">{t('onsite.editor.design.displays.popup')}</option>
                                        <option value="embedded">{t('onsite.editor.design.displays.embedded')}</option>
                                    </Select>
                                )}
                            </Field>
                        ) : null}
                        {hasLayout(kind) ? (
                            <Field label={t('onsite.editor.design.layout')}>
                                {(id) => (
                                    <Select id={id} value={design.layout ?? 'text_only'} onChange={(e) => patch({ layout: e.target.value as WidgetDesign['layout'] })}>
                                        {(['text_only', 'image_top', 'image_left'] as const).map((l) => (
                                            <option key={l} value={l}>
                                                {t(`onsite.editor.design.layouts.${l}`)}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </Field>
                        ) : null}
                    </div>
                    {hasLayout(kind) && usesImage(kind, options) && design.layout !== 'text_only' ? (
                        <ImageField value={design.image_url} onChange={(image_url) => patch({ image_url })} widgetId={widgetId} canUpload={canManage} />
                    ) : null}
                </Section>
            ) : null}

            {styled ? (
                <Section title={t('onsite.design.shape')}>
                    <StylePicker design={design} options={options} siteId={draft.site_id} onChange={(style) => setDesign(withStyle(design, style))} />
                    <div className="igr:grid igr:gap-x-4 igr:gap-y-3 igr:sm:grid-cols-2">
                        <Field label={t('onsite.design.corners', { px: look.corners })}>
                            {(id) => (
                                <input
                                    id={id}
                                    type="range"
                                    min={CORNERS.min}
                                    max={CORNERS.max}
                                    step={2}
                                    value={look.corners}
                                    onChange={(e) => set('corners', Number(e.target.value))}
                                    className="igr:h-8 igr:w-full igr:accent-primary"
                                />
                            )}
                        </Field>
                        <LookChoice label={t('onsite.design.button')} value={look.button} values={['match', 'pill', 'square']} prefix="buttons" onChange={(v) => set('button', v)} />
                        <LookChoice label={t('onsite.design.shadow')} value={look.shadow} values={['none', 'soft', 'normal', 'strong']} prefix="shadows" onChange={(v) => set('shadow', v)} />
                        <div className="igr:flex igr:flex-col igr:justify-end igr:gap-1.5 igr:pb-1">
                            <Check checked={look.stripe} onChange={(v) => set('stripe', v)}>
                                {t('onsite.design.stripe')}
                            </Check>
                            <Check checked={look.caps} onChange={(v) => set('caps', v)}>
                                {t('onsite.design.caps')}
                            </Check>
                        </div>
                    </div>
                </Section>
            ) : null}

            {styled ? (
                <Section title={sized || modal ? t('onsite.design.size') : t('onsite.design.text')} description={options?.design_styles?.look_plugin && options.design_styles.look_old_sites?.length ? t('onsite.design.sizeHelp', { version: options.design_styles.look_plugin }) : undefined}>
                    <div className="igr:grid igr:gap-x-4 igr:gap-y-3 igr:sm:grid-cols-2">
                        {sized ? (
                            <LookChoice label={t('onsite.design.width')} value={look.width} values={['narrow', 'normal', 'wide']} prefix="widths" onChange={(v) => set('width', v)} />
                        ) : null}
                        {modal ? (
                            <LookChoice label={t('onsite.design.backdrop')} value={look.backdrop} values={['none', 'light', 'normal', 'dark']} prefix="backdrops" onChange={(v) => set('backdrop', v)} />
                        ) : null}
                        <Field label={t('onsite.design.font')}>
                            {(id) => (
                                <Select id={id} value={look.font} onChange={(e) => set('font', e.target.value as LookValues['font'])}>
                                    {(['site', 'system', 'serif'] as const).map((f) => (
                                        <option key={f} value={f}>
                                            {t(`onsite.design.fonts.${f}`)}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                        <LookChoice label={t('onsite.design.align')} value={look.align} values={['start', 'center']} prefix="aligns" onChange={(v) => set('align', v)} />
                    </div>
                    {old ? (
                        <Callout tone="info" title={t('onsite.design.oldPlugin', { version: old.plugin })} action={<PluginDownloadButton size="sm" />}>
                            <p>{t('onsite.design.oldPluginBody', { count: old.sites.length, sites: old.sites.map((s) => s.name).join(', ') })}</p>
                        </Callout>
                    ) : null}
                </Section>
            ) : null}
        </div>
    );
}

function LookChoice<T extends string>({ label, value, values, prefix, onChange }: { label: string; value: T; values: readonly T[]; prefix: string; onChange: (v: T) => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-1.5">
            <p className="igr:text-support igr:font-medium">{label}</p>
            <SegmentedControl size="sm" label={label} value={value} onChange={onChange} options={values.map((v) => ({ value: v, label: t(['onsite.design', prefix, v].join('.')) }))} className="igr:w-full" />
        </div>
    );
}
